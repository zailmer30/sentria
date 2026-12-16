<?php

namespace App\DTO\AI;

final readonly class SearchHit
{
    public function __construct(
        public string $embeddingId,
        public string $documentId,
        public string $documentVersionId,
        public string $chunkText,
        public float $similarity,
        public ?int $pageNumber = null,
        public ?string $sectionHeading = null,
        public ?string $sectionNumber = null,
        public ?int $chunkIndex = null,
        public ?string $contextHeader = null,
        public ?float $lexicalScore = null,
        public ?float $rrfScore = null,
        public ?float $rerankScore = null,
        public ?string $citationNumber = null,
        public ?string $legislativeStatusLabel = null,
        public ?string $lifecycleWarning = null,
        public float $lifecycleRankMultiplier = 1.0,
    ) {}

    public function withRerankScore(float $score): self
    {
        return new self(
            embeddingId: $this->embeddingId,
            documentId: $this->documentId,
            documentVersionId: $this->documentVersionId,
            chunkText: $this->chunkText,
            similarity: $this->similarity,
            pageNumber: $this->pageNumber,
            sectionHeading: $this->sectionHeading,
            sectionNumber: $this->sectionNumber,
            chunkIndex: $this->chunkIndex,
            contextHeader: $this->contextHeader,
            lexicalScore: $this->lexicalScore,
            rrfScore: $this->rrfScore,
            rerankScore: $score,
            citationNumber: $this->citationNumber,
            legislativeStatusLabel: $this->legislativeStatusLabel,
            lifecycleWarning: $this->lifecycleWarning,
            lifecycleRankMultiplier: $this->lifecycleRankMultiplier,
        );
    }

    public function withChunkText(string $chunkText): self
    {
        return new self(
            embeddingId: $this->embeddingId,
            documentId: $this->documentId,
            documentVersionId: $this->documentVersionId,
            chunkText: $chunkText,
            similarity: $this->similarity,
            pageNumber: $this->pageNumber,
            sectionHeading: $this->sectionHeading,
            sectionNumber: $this->sectionNumber,
            chunkIndex: $this->chunkIndex,
            contextHeader: $this->contextHeader,
            lexicalScore: $this->lexicalScore,
            rrfScore: $this->rrfScore,
            rerankScore: $this->rerankScore,
            citationNumber: $this->citationNumber,
            legislativeStatusLabel: $this->legislativeStatusLabel,
            lifecycleWarning: $this->lifecycleWarning,
            lifecycleRankMultiplier: $this->lifecycleRankMultiplier,
        );
    }
}
