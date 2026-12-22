<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Mgknetcom\Scopus\Contracts\PublicationMatcher;
use Mgknetcom\Scopus\Contracts\SuggestionImporter;
use Mgknetcom\Scopus\ScopusServiceProvider;
use Mgknetcom\Scopus\Support\NullPublicationMatcher;
use Mgknetcom\Scopus\Support\NullSuggestionImporter;

it('merges the package configuration with safe defaults', function (): void {
    expect(config('scopus-laravel.discovery.auto_import'))->toBeFalse()
        ->and(config('scopus-laravel.discovery.store_raw_payloads'))->toBeFalse()
        ->and(config('scopus-laravel.queue.retry_for_minutes'))->toBe(360)
        ->and(config('scopus-laravel.endpoints.search'))->toStartWith('https://api.elsevier.com/');
});

it('binds the null integrations by default', function (): void {
    expect(app(PublicationMatcher::class))->toBeInstanceOf(NullPublicationMatcher::class)
        ->and(app(SuggestionImporter::class))->toBeInstanceOf(NullSuggestionImporter::class);
});

it('registers the package commands', function (string $command): void {
    expect(Artisan::all())->toHaveKey($command);
})->with(['scopus:profiles:sync', 'scopus:works:discover', 'scopus:prune']);

it('publishes the configuration and the migration under their own tags', function (): void {
    $config = ServiceProvider::pathsToPublish(ScopusServiceProvider::class, 'scopus-laravel-config');
    $migrations = ServiceProvider::pathsToPublish(ScopusServiceProvider::class, 'scopus-laravel-migrations');

    expect($config)->toHaveCount(1)
        ->and(array_key_first($config))->toEndWith('config/scopus-laravel.php')
        ->and(file_exists((string) array_key_first($config)))->toBeTrue()
        ->and($migrations)->toHaveCount(1)
        ->and(file_exists((string) array_key_first($migrations)))->toBeTrue()
        ->and(reset($migrations))->toEndWith('_create_scopus_laravel_tables.php');
});

it('defines the shared Scopus rate limiter from configuration', function (): void {
    config()->set('scopus-laravel.queue.requests_per_minute', 7);

    $limit = RateLimiter::limiter('scopus-laravel')(new stdClass);

    expect($limit->maxAttempts)->toBe(7)
        ->and($limit->decaySeconds)->toBe(60)
        ->and($limit->key)->toBe('scopus-laravel');
});

it('never configures a rate limit below one request per minute', function (): void {
    config()->set('scopus-laravel.queue.requests_per_minute', 0);

    expect(RateLimiter::limiter('scopus-laravel')(new stdClass)->maxAttempts)->toBe(1);
});
