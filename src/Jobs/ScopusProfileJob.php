<?php

namespace Mgknetcom\Scopus\Jobs;

use DateTimeInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\RateLimited;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Mgknetcom\Scopus\Exceptions\ScopusApiException;
use Mgknetcom\Scopus\Exceptions\ScopusConfigurationException;
use Mgknetcom\Scopus\Models\ScopusProfile;
use Mgknetcom\Scopus\Services\ScopusIntegration;

/**
 * Shared queue behaviour for the per-profile Scopus jobs.
 *
 * Attempts are bounded by time ({@see retryUntil()}) and by thrown exceptions
 * ({@see $maxExceptions}) rather than by a fixed number of tries: the shared
 * rate limiter and Scopus' own Retry-After responses release jobs back onto
 * the queue, and each release would otherwise use up an attempt.
 */
abstract class ScopusProfileJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $maxExceptions = 3;

    public int $uniqueFor = 3600;

    public int $timeout = 60;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 900];

    public function __construct(public readonly int $profileId)
    {
        $this->onConnection(config('scopus-laravel.queue.connection'));
        $this->onQueue(config('scopus-laravel.queue.name', 'default'));
    }

    abstract protected function overlapKey(): string;

    abstract protected function run(ScopusIntegration $integration, ScopusProfile $profile): void;

    public function uniqueId(): string
    {
        return (string) $this->profileId;
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(max(1, (int) config('scopus-laravel.queue.retry_for_minutes', 360)));
    }

    /** @return array<int, object> */
    public function middleware(): array
    {
        return [
            new RateLimited('scopus-laravel'),
            (new WithoutOverlapping($this->overlapKey().'-'.$this->profileId))
                ->releaseAfter(60)
                ->expireAfter(3600),
        ];
    }

    public function handle(ScopusIntegration $integration): void
    {
        $profile = ScopusProfile::query()->find($this->profileId);
        if ($profile === null) {
            return;
        }

        try {
            $this->run($integration, $profile);
        } catch (ScopusApiException $exception) {
            if ($exception->retryable && $exception->retryAfterSeconds !== null) {
                $this->release($exception->retryAfterSeconds);

                return;
            }

            if (! $exception->retryable) {
                $this->failWithoutRetrying($exception);

                return;
            }

            throw $exception;
        } catch (ScopusConfigurationException $exception) {
            $this->failWithoutRetrying($exception);
        }
    }

    /**
     * Retrying a rejected credential, a missing record or a misconfiguration only
     * spends API quota, so such a job fails at once. Outside a queue worker (a
     * direct handle() call) there is no job to fail and the exception propagates.
     */
    private function failWithoutRetrying(ScopusApiException|ScopusConfigurationException $exception): void
    {
        if ($this->job === null) {
            throw $exception;
        }

        $this->fail($exception);
    }
}
