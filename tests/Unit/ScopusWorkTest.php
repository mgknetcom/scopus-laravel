<?php

use Mgknetcom\Scopus\Data\ScopusWork;
use Mgknetcom\Scopus\Enums\ScopusDocumentType;

/** @param array<string, mixed> $overrides */
function scopusWork(array $overrides = []): ScopusWork
{
    return new ScopusWork(...$overrides + [
        'eid' => '2-s2.0-1',
        'scopusId' => '1',
        'title' => 'A paper',
        'doi' => null,
        'authors' => null,
        'documentType' => 'Article',
        'mappedType' => ScopusDocumentType::Article,
        'year' => 2024,
        'isbn' => null,
        'issn' => null,
        'pages' => null,
        'publisher' => null,
        'conference' => null,
        'sourceTitle' => null,
        'citationCount' => 3,
    ]);
}

it('maps every field to a suggestion column', function (): void {
    expect(scopusWork(['rawPayload' => ['eid' => '2-s2.0-1']])->suggestionAttributes())->toBe([
        'eid' => '2-s2.0-1',
        'scopus_id' => '1',
        'doi' => null,
        'title' => 'A paper',
        'authors' => null,
        'document_type' => 'Article',
        'mapped_type' => 'article',
        'year' => 2024,
        'isbn' => null,
        'issn' => null,
        'pages' => null,
        'publisher' => null,
        'conference' => null,
        'source_title' => null,
        'citation_count' => 3,
        'raw_payload' => ['eid' => '2-s2.0-1'],
    ]);
});

it('cuts free-text values to their column width without splitting multibyte characters', function (): void {
    $attributes = scopusWork([
        'title' => str_repeat('Ж', 300),
        'sourceTitle' => str_repeat('s', 254).'  tail',
        'conference' => str_repeat('c', 400),
        'publisher' => str_repeat('p', 400),
        'documentType' => str_repeat('d', 100),
        'scopusId' => str_repeat('9', 50),
        'authors' => str_repeat('a', 1000),
    ])->suggestionAttributes();

    expect(mb_strlen($attributes['title']))->toBe(255)
        ->and(mb_check_encoding($attributes['title'], 'UTF-8'))->toBeTrue()
        ->and($attributes['source_title'])->toBe(str_repeat('s', 254))
        ->and(mb_strlen($attributes['conference']))->toBe(255)
        ->and(mb_strlen($attributes['publisher']))->toBe(255)
        ->and(mb_strlen($attributes['document_type']))->toBe(80)
        ->and(mb_strlen($attributes['scopus_id']))->toBe(40)
        // authors is a TEXT column and is kept whole.
        ->and(mb_strlen($attributes['authors']))->toBe(1000);
});
