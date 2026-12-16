<?php

namespace App\DTO\AI;

final readonly class SearchFilters
{
    public function __construct(
        public ?string $focusDocumentId = null,
        public ?string $documentType = null,
        public ?string $legislativeStatus = null,
        public ?int $seriesYear = null,
        public ?string $committeeId = null,
    ) {}

    public function withFocusDocument(?string $documentId): self
    {
        if ($documentId === null || $documentId === $this->focusDocumentId) {
            return $this;
        }

        return new self(
            focusDocumentId: $documentId,
            documentType: $this->documentType,
            legislativeStatus: $this->legislativeStatus,
            seriesYear: $this->seriesYear,
            committeeId: $this->committeeId,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_filter([
            'focus_document_id' => $this->focusDocumentId,
            'document_type' => $this->documentType,
            'legislative_status' => $this->legislativeStatus,
            'series_year' => $this->seriesYear,
            'committee_id' => $this->committeeId,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }
}
