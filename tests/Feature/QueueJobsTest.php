<?php

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Mgknetcom\Scopus\Exceptions\ScopusApiException;
use Mgknetcom\Scopus\Exceptions\ScopusConfigurationException;
use Mgknetcom\Scopus\Jobs\DiscoverScopusWorks;
use Mgknetcom\Scopus\Jobs\ScopusProfileJob;
use Mgknetcom\Scopus\Jobs\SyncScopusProfile;
use Mgknetcom\Scopus\Models\ScopusProfile;
use Mgknetcom\Scopus\Services\ScopusIntegration;

function profileJob(string $class, int $profileId): ScopusProfileJob
{
    $job = new $class($profileId);
    assert($job instanceof ScopusProfileJob);

    return $job;
}

dataset('jobs', [
    'metric synchronization' => [SyncScopusProfile::class, 'scopus-profile', 60],
    'publication discovery' => [DiscoverScopusWorks::class, 'scopus-discovery', 900],
]);

it('bounds retries by time and thrown exceptions instead of a fixed try count', function (string $class): void {
    config()->set('scopus-laravel.queue.retry_for_minutes', 90);
    Carbon::setTestNow(now());

    $job = profileJob($class, 5);

    expect($job->retryUntil()->getTimestamp())->toBe(now()->addMinutes(90)->getTimestamp())
        ->and($job->maxExceptions)->toBe(3)
        ->and(property_exists($job, 'tries'))->toBeFalse();
})->with('jobs');

it('never computes a retry window shorter than one minute', function (string $class): void {
    config()->set('scopus-laravel.queue.retry_for_minutes', 0);
    Carbon::setTestNow(now());

    expect(profileJob($class, 5)->retryUntil()->getTimestamp())->toBe(now()->addMinute()->getTimestamp());
})->with('jobs');

it('rate limits and prevents overlapping runs per profile', function (string $class, string $key, int $timeout): void {
    $job = profileJob($class, 12);
    [$rateLimited, $overlap] = $job->middleware();
    assert($overlap instanceof WithoutOverlapping);

    expect($rateLimited)->toBeInstanceOf(RateLimited::class)
        ->and($overlap->key)->toBe($key.'-12')
        ->and($overlap->releaseAfter)->toBe(60)
        ->and($overlap->expiresAfter)->toBe(3600)
        ->and($job->timeout)->toBe($timeout)
        ->and($job->uniqueId())->toBe('12');
})->with('jobs');

it('dispatches onto the configured queue connection and name', function (string $class): void {
    config()->set('scopus-laravel.queue.connection', 'redis');
    config()->set('scopus-laravel.queue.name', 'scopus');
    Queue::fake();

    /** @var class-string<ScopusProfileJob> $class */
    $class::dispatch(3);

    Queue::assertPushedOn('scopus', $class, fn (ScopusProfileJob $job): bool => $job->connection === 'redis' && $job->profileId === 3);
})->with('jobs');

it('fails at once without retrying when Scopus rejects the request', function (string $class): void {
    Http::fake(['*' => Http::response([], 401)]);
    $profile = ScopusProfile::query()->create(['author_id' => '57212345601']);

    $job = profileJob($class, $profile->id)->withFakeQueueInteractions();
    $job->handle(app(ScopusIntegration::class));

    $job->assertFailedWith(ScopusApiException::class)->assertNotReleased();
})->with('jobs');

it('fails at once without contacting Scopus when the API key is missing', function (string $class): void {
    config()->set('scopus-laravel.api_key', '');
    Http::fake();
    $profile = ScopusProfile::query()->create(['author_id' => '57212345602']);

    $job = profileJob($class, $profile->id)->withFakeQueueInteractions();
    $job->handle(app(ScopusIntegration::class));

    $job->assertFailedWith(ScopusConfigurationException::class);
    Http::assertNothingSent();
})->with('jobs');

it('rethrows retryable errors without a provider delay so the queue backoff applies', function (string $class): void {
    Http::fake(['*' => Http::response([], 503)]);
    $profile = ScopusProfile::query()->create(['author_id' => '57212345603']);

    $job = profileJob($class, $profile->id)->withFakeQueueInteractions();

    expect(fn () => $job->handle(app(ScopusIntegration::class)))
        ->toThrow(ScopusApiException::class, 'HTTP 503');

    $job->assertNotFailed()->assertNotReleased();
})->with('jobs');

it('releases a quota-exhausted job until Elsevier resets the quota', function (string $class): void {
    Carbon::setTestNow(now());
    Http::fake(['*' => Http::response([], 429, ['X-RateLimit-Reset' => (string) (now()->getTimestamp() + 120)])]);
    $profile = ScopusProfile::query()->create(['author_id' => '57212345604']);

    $job = profileJob($class, $profile->id)->withFakeQueueInteractions();
    $job->handle(app(ScopusIntegration::class));

    $job->assertReleased(delay: 120);
})->with('jobs');

it('still rethrows when handled outside a queue worker', function (string $class): void {
    config()->set('scopus-laravel.api_key', null);
    $profile = ScopusProfile::query()->create(['author_id' => '57212345605']);

    expect(fn () => profileJob($class, $profile->id)->handle(app(ScopusIntegration::class)))
        ->toThrow(ScopusConfigurationException::class, 'SCOPUS_API_KEY');
})->with('jobs');

it('survives repeated rate-limit releases in a real database queue worker', function (string $class): void {
    Schema::create('jobs', function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    config()->set('queue.connections.scopus-test', [
        'driver' => 'database', 'connection' => 'testing', 'table' => 'jobs',
        'queue' => 'default', 'retry_after' => 120,
    ]);
    config()->set('scopus-laravel.queue.requests_per_minute', 100);
    Http::fake(['*' => Http::response([], 429, ['Retry-After' => '0'])]);
    $profile = ScopusProfile::query()->create(['author_id' => '57212345606']);
    Queue::connection('scopus-test')->push(profileJob($class, $profile->id));

    $payload = json_decode(DB::table('jobs')->value('payload'), true, flags: JSON_THROW_ON_ERROR);
    expect($payload['maxTries'])->toBeNull()
        ->and($payload['maxExceptions'])->toBe(3)
        ->and($payload['retryUntil'])->toBeGreaterThan(now()->getTimestamp());

    for ($attempt = 1; $attempt <= 4; $attempt++) {
        expect(Artisan::call('queue:work', ['connection' => 'scopus-test', '--once' => true, '--tries' => 3]))->toBe(0)
            ->and(DB::table('jobs')->value('attempts'))->toBe($attempt);
    }

    Http::assertSentCount(4);
})->with('jobs');
