<?php

namespace Mgknetcom\Scopus\Data;

use Mgknetcom\Scopus\Enums\ScopusDocumentType;

final readonly class ScopusWork
{
    /** @param array<string, mixed>|null $rawPayload */
    public function __construct(
        public string $eid,
        public ?string $scopusId,
        public string $title,
        public ?string $doi,
        public ?string $authors,
        public ?string $documentType,
        public ScopusDocumentType $mappedType,
        public ?int $year,
        public ?string $isbn,
        public ?string $issn,
        public ?string $pages,
        public ?string $publisher,
        public ?string $conference,
        public ?string $sourceTitle,
        public int $citationCount,
        public ?array $rawPayload = null,
    ) {}

    /**
     * Attributes for a scopus_suggestions row. Free-text values are cut to the
     * width of their column so an unusually long title or source name cannot
     * abort a whole discovery run on databases that enforce VARCHAR lengths.
     *
     * @return array<string, mixed>
     */
    public function suggestionAttributes(): array
    {
        return [
            'eid' => $this->eid,
            'scopus_id' => self::limit($this->scopusId, 40),
            'doi' => self::limit($this->doi, 255),
            'title' => self::limit($this->title, 255),
            'authors' => $this->authors,
            'document_type' => self::limit($this->documentType, 80),
            'mapped_type' => $this->mappedType->value,
            'year' => $this->year,
            'isbn' => self::limit($this->isbn, 255),
            'issn' => self::limit($this->issn, 255),
            'pages' => self::limit($this->pages, 255),
            'publisher' => self::limit($this->publisher, 255),
            'conference' => self::limit($this->conference, 255),
            'source_title' => self::limit($this->sourceTitle, 255),
            'citation_count' => $this->citationCount,
            'raw_payload' => $this->rawPayload,
        ];
    }

    /** @return ($value is null ? null : string) */
    private static function limit(?string $value, int $length): ?string
    {
        return $value === null ? null : rtrim(mb_substr($value, 0, $length));
    }
}
