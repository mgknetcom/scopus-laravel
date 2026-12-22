<?php

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mgknetcom\Scopus\Contracts\SuggestionImporter;
use Mgknetcom\Scopus\Enums\ScopusDocumentType;
use Mgknetcom\Scopus\Enums\SuggestionStatus;
use Mgknetcom\Scopus\Exceptions\ScopusConfigurationException;
use Mgknetcom\Scopus\Models\ScopusProfile;
use Mgknetcom\Scopus\Models\ScopusSuggestion;
use Mgknetcom\Scopus\Models\ScopusSyncRun;
use Mgknetcom\Scopus\Support\NullSuggestionImporter;

it('requires owner type and ID together', function (array $owner): void {
    expect(fn () => ScopusProfile::query()->create(array_merge([
        'author_id' => '57212345690',
    ], $owner)))->toThrow(ValidationException::class, 'provided together');
})->with([
    'type only' => [['owner_type' => ScopusProfile::class]],
    'ID only' => [['owner_id' => 1]],
]);

it('rejects invalid and missing owner models', function (string $ownerType, int $ownerId, string $message): void {
    expect(fn () => ScopusProfile::query()->create([
        'author_id' => '57212345691',
        'owner_type' => $ownerType,
        'owner_id' => $ownerId,
    ]))->toThrow(ValidationException::class, $message);
})->with([
    'invalid model class' => [stdClass::class, 1, 'model class is invalid'],
    'missing model row' => [ScopusProfile::class, 999999, 'does not exist'],
]);

it('resolves profile relations and readable owner labels', function (): void {
    $profile = ScopusProfile::query()->create(['author_id' => '57212345692']);
    $run = ScopusSyncRun::query()->create([
        'scopus_profile_id' => $profile->id,
        'operation' => 'profile',
        'status' => 'success',
        'started_at' => now(),
    ]);

    $namedOwner = new class extends Model {};
    $namedOwner->setAttribute('name', 'Readable owner');
    $profile->setRelation('owner', $namedOwner);

    expect($profile->syncRuns()->sole()->is($run))->toBeTrue()
        ->and($profile->ownerLabel())->toBe('Readable owner');

    $fallbackOwner = new class extends Model {};
    $fallbackOwner->setAttribute('id', 42);
    $profile->setRelation('owner', $fallbackOwner);

    expect($profile->ownerLabel())->toEndWith(' #42');
});

it('resolves suggestion and sync run model helpers', function (): void {
    $profile = ScopusProfile::query()->create(['author_id' => '57212345693']);
    $imported = ScopusProfile::query()->create(['author_id' => '57212345694']);
    $suggestion = ScopusSuggestion::query()->create([
        'scopus_profile_id' => $profile->id,
        'eid' => '2-s2.0-model-contract',
        'title' => 'Model contract',
        'mapped_type' => 'other',
        'status' => 'pending',
        'imported_model_type' => ScopusProfile::class,
        'imported_model_id' => $imported->id,
        'discovered_at' => now(),
    ]);
    $run = ScopusSyncRun::query()->create([
        'scopus_profile_id' => $profile->id,
        'operation' => 'discovery',
        'status' => 'success',
        'started_at' => now(),
    ]);

    expect($suggestion->importedModel()->first()->is($imported))->toBeTrue()
        ->and($suggestion->isPending())->toBeTrue()
        ->and($run->profile()->first()->is($profile))->toBeTrue()
        ->and(ScopusDocumentType::fromDescription('Book'))->toBe(ScopusDocumentType::Book);

    $suggestion->update(['status' => SuggestionStatus::Ignored]);
    expect($suggestion->fresh()->isPending())->toBeFalse();
});

it('the null importer explains the missing host integration', function (): void {
    $suggestion = new ScopusSuggestion;

    expect(fn () => (new NullSuggestionImporter)->import($suggestion))
        ->toThrow(ScopusConfigurationException::class, 'Bind '.SuggestionImporter::class);
});

it('trims the Scopus author ID before saving', function (): void {
    $profile = ScopusProfile::query()->create(['author_id' => "  57212345720\n"]);

    expect($profile->fresh()->author_id)->toBe('57212345720');
});

it('validates the owner again when it changes on an existing profile', function (): void {
    $profile = ScopusProfile::query()->create(['author_id' => '57212345721']);

    expect(fn () => $profile->update(['owner_type' => ScopusProfile::class, 'owner_id' => 999999]))
        ->toThrow(ValidationException::class, 'does not exist');
});

it('cascades profile deletion to suggestions and sync runs', function (): void {
    $profile = ScopusProfile::query()->create(['author_id' => '57212345722']);
    ScopusSuggestion::query()->create([
        'scopus_profile_id' => $profile->id,
        'eid' => '2-s2.0-cascade',
        'title' => 'Cascade',
        'mapped_type' => 'other',
        'status' => 'pending',
        'discovered_at' => now(),
    ]);
    ScopusSyncRun::query()->create([
        'scopus_profile_id' => $profile->id,
        'operation' => 'profile',
        'status' => 'success',
        'started_at' => now(),
    ]);

    DB::statement('PRAGMA foreign_keys = ON');
    $profile->delete();

    expect(ScopusSuggestion::query()->count())->toBe(0)
        ->and(ScopusSyncRun::query()->count())->toBe(0);
});

it('rejects a second profile for the same Scopus author', function (): void {
    ScopusProfile::query()->create(['author_id' => '57212345723']);

    expect(fn () => ScopusProfile::query()->create(['author_id' => ' 57212345723 ']))
        ->toThrow(UniqueConstraintViolationException::class);
});
