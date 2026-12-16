<?php

namespace App\Services\Documents;

use App\DTO\Documents\DocumentChunk;
use App\Models\Committee;
use App\Models\Document;
use App\Models\Ordinance;
use App\Models\Resolution;
use App\Services\AI\LegislativeLifecycleResolver;

class ContextualChunkBuilder
{
    public function __construct(
        private readonly LegislativeLifecycleResolver $lifecycleResolver,
    ) {}

    /**
     * @return array{header: string, embedding_input: string, content_hash: string}
     */
    public function build(Document $document, DocumentChunk $chunk): array
    {
        $lifecycle = $this->lifecycleResolver->resolve($document);
        $parts = [];

        if ($lifecycle->citationNumber !== null) {
            $seriesYear = $this->resolveSeriesYear($document);
            $parts[] = $seriesYear !== null
                ? "{$lifecycle->citationNumber} (Series {$seriesYear})"
                : $lifecycle->citationNumber;
        }

        $parts[] = 'Type: '.$document->document_type->label();
        $parts[] = 'Status: '.$lifecycle->statusLabel;

        if ($lifecycle->warning !== null) {
            $parts[] = 'Notice: '.$lifecycle->warning;
        }

        $parts[] = 'Title: '.$document->title;

        if ($document->reference_number !== null && $document->reference_number !== '' && $document->reference_number !== $lifecycle->citationNumber) {
            $parts[] = 'Ref: '.$document->reference_number;
        }

        $committee = $document->relationLoaded('committee') ? $document->committee : null;
        if ($committee instanceof Committee) {
            $parts[] = 'Committee: '.$committee->name;
        }

        if ($chunk->sectionHeading !== null && $chunk->sectionHeading !== '') {
            $parts[] = 'Section: '.$chunk->sectionHeading;
        } elseif ($chunk->sectionNumber !== null && $chunk->sectionNumber !== '') {
            $parts[] = 'Section: '.$chunk->sectionNumber;
        }

        $header = implode(' | ', $parts);
        $embeddingInput = $header."\n\n".$chunk->text;

        return [
            'header' => $header,
            'embedding_input' => $embeddingInput,
            'content_hash' => hash('sha256', $embeddingInput),
        ];
    }

    private function resolveSeriesYear(Document $document): ?int
    {
        $ordinance = $document->relationLoaded('ordinance') ? $document->ordinance : null;
        if ($ordinance instanceof Ordinance) {
            return (int) $ordinance->series_year;
        }

        $resolution = $document->relationLoaded('resolution') ? $document->resolution : null;
        if ($resolution instanceof Resolution) {
            return (int) $resolution->series_year;
        }

        return null;
    }
}
