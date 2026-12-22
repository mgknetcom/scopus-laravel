<?php

use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Mgknetcom\Scopus\Contracts\PublicationMatcher;
use Mgknetcom\Scopus\Contracts\SuggestionImporter;
use Mgknetcom\Scopus\Data\PublicationReference;
use Mgknetcom\Scopus\Data\ScopusWork;
use Mgknetcom\Scopus\Enums\SuggestionStatus;
use Mgknetcom\Scopus\Enums\SyncStatus;
use Mgknetcom\Scopus\Events\WorkDiscovered;
use Mgknetcom\Scopus\Models\ScopusProfile;
use Mgknetcom\Scopus\Models\ScopusSuggestion;
use Mgknetcom\Scopus\Models\ScopusSyncRun;
use Mgknetcom\Scopus\Services\ScopusIntegration;

/** @param list<array<string, mixed>> $entries */
function fakeSearch(array $entries): void
{
    Http::fake([
        'https://api.elsevier.com/content/search/scopus*' => Http::response([
            'search-results' => ['opensearch:totalResults' => (string) count($entries), 'entry' => $entries],
        ]),
        'https://api.elsevier.com/content/abstract/eid/*' => Http::response([
            'abstracts-retrieval-response' => ['coredata' => []],
        ]),
    ]);
}

function bindMatcher(?PublicationReference $reference): void
{
    app()->instance(PublicationMatcher::class, new class($reference) implements PublicationMatcher
    {
        public function __construct(private readonly ?PublicationReference $reference) {}

        public function match(ScopusProfile $profile, ScopusWork $work): ?PublicationReference
        {
            return $this->reference;
        }
    });
}

it('keeps an administrator decision when the host matcher later finds the work', function (SuggestionStatus $decision): void {
    Event::fake([WorkDiscovered::class]);
    bindMatcher(new PublicationReference('App\\Models\\Publication', 900, 'Matched by DOI'));
    fakeSearch([['eid' => '2-s2.0-decided', 'dc:title' => 'Refreshed title', 'citedby-count' => '9']]);

    $profile = ScopusProfile::query()->create(['author_id' => '57212345610']);
    $suggestion = ScopusSuggestion::query()->create([
        'scopus_profile_id' => $profile->id,
        'eid' => '2-s2.0-decided',
        'title' => 'Original title',
        'publisher' => 'Kept publisher',
        'mapped_type' => 'other',
        'status' => $decision,
        'match_reason' => 'Decided by an administrator',
        'imported_model_type' => 'App\\Models\\Publication',
        'imported_model_id' => 15,
        'discovered_at' => now()->subMonth(),
        'resolved_at' => now()->subMonth(),
    ]);

    $result = app(ScopusIntegration::class)->discover($profile);
    $suggestion->refresh();

    expect($result->matched)->toBe(1)
        ->and($suggestion->status)->toBe($decision)
        ->and($suggestion->imported_model_id)->toBe(15)
        ->and($suggestion->match_reason)->toBe('Decided by an administrator')
        ->and($suggestion->title)->toBe('Refreshed title')
        ->and($suggestion->citation_count)->toBe(9)
        ->and($suggestion->publisher)->toBe('Kept publisher')
        ->and($suggestion->resolved_at->isSameDay(now()->subMonth()))->toBeTrue();

    Event::assertDispatched(WorkDiscovered::class, fn (WorkDiscovered $event): bool => $event->suggestion->is($suggestion));
})->with([
    'imported' => [SuggestionStatus::Imported],
    'ignored' => [SuggestionStatus::Ignored],
]);

it('turns a pending suggestion into a match once the host matcher finds it', function (): void {
    bindMatcher(new PublicationReference('App\\Models\\Publication', 901));
    fakeSearch([['eid' => '2-s2.0-pending-match', 'dc:title' => 'Pending work']]);

    $profile = ScopusProfile::query()->create(['author_id' => '57212345611']);
    $suggestion = ScopusSuggestion::query()->create([
        'scopus_profile_id' => $profile->id,
        'eid' => '2-s2.0-pending-match',
        'title' => 'Pending work',
        'mapped_type' => 'other',
        'status' => SuggestionStatus::Pending,
        'discovered_at' => now()->subWeek(),
    ]);

    app(ScopusIntegration::class)->discover($profile);
    $suggestion->refresh();

    expect($suggestion->status)->toBe(SuggestionStatus::Matched)
        ->and($suggestion->imported_model_id)->toBe(901)
        ->and($suggestion->match_reason)->toBe('Matched by host application')
        ->and($suggestion->discovered_at->isSameDay(now()->subWeek()))->toBeTrue();
});

it('announces automatically imported works with their final status', function (): void {
    Event::fake([WorkDiscovered::class]);
    config()->set('scopus-laravel.discovery.auto_import', true);
    app()->instance(SuggestionImporter::class, new class implements SuggestionImporter
    {
        public function import(ScopusSuggestion $suggestion): PublicationReference
        {
            return new PublicationReference('App\\Models\\Publication', 5);
        }
    });
    fakeSearch([['eid' => '2-s2.0-announced', 'dc:title' => 'Announced work']]);

    app(ScopusIntegration::class)->discover(ScopusProfile::query()->create(['author_id' => '57212345612']));

    Event::assertDispatched(
        WorkDiscovered::class,
        fn (WorkDiscovered $event): bool => $event->created && $event->suggestion->status === SuggestionStatus::Imported,
    );
});

it('stores works whose metadata exceeds the column widths', function (): void {
    fakeSearch([[
        'eid' => '2-s2.0-long',
        'dc:title' => str_repeat('Very long title ', 40),
        'prism:publicationName' => str_repeat('Proceedings ', 40),
    ]]);

    $result = app(ScopusIntegration::class)->discover(ScopusProfile::query()->create(['author_id' => '57212345613']));
    $suggestion = ScopusSuggestion::query()->firstOrFail();

    expect($result->created)->toBe(1)
        ->and(mb_strlen($suggestion->title))->toBeLessThanOrEqual(255)
        ->and(mb_strlen($suggestion->source_title))->toBeLessThanOrEqual(255);
});

it('records a successful empty run for an author without publications', function (): void {
    fakeSearch([]);
    $profile = ScopusProfile::query()->create(['author_id' => '57212345614']);

    $result = app(ScopusIntegration::class)->discover($profile);
    $run = ScopusSyncRun::query()->sole();

    expect([$result->found, $result->created, $result->updated, $result->matched])->toBe([0, 0, 0, 0])
        ->and($run->status)->toBe(SyncStatus::Success)
        ->and($run->operation)->toBe('discovery')
        ->and($profile->fresh()->discovery_cursor)->toBeNull();
});

it('keeps synchronizing a profile after its owner is deleted', function (): void {
    Http::fake([
        'https://api.elsevier.com/content/author/author_id/*' => Http::response([
            'author-retrieval-response' => [['coredata' => ['citation-count' => '7']]],
        ]),
    ]);

    // Any Eloquent model can own a profile; another profile keeps the fixture small.
    $owner = ScopusProfile::query()->create(['author_id' => '57212345616']);
    $profile = ScopusProfile::query()->create([
        'author_id' => '57212345615',
        'owner_type' => ScopusProfile::class,
        'owner_id' => $owner->id,
    ]);
    $owner->delete();

    app(ScopusIntegration::class)->syncProfile($profile);

    expect($profile->fresh()->citation_count)->toBe(7)
        ->and($profile->fresh()->sync_status)->toBe(SyncStatus::Success);
});
