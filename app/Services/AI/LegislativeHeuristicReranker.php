<?php

namespace App\Services\AI;

use App\Contracts\AI\RerankerService;
use App\DTO\AI\SearchHit;

class LegislativeHeuristicReranker implements RerankerService
{
    /**
     * @param  list<SearchHit>  $candidates
     * @return list<SearchHit>
     */
    public function rerank(string $query, array $candidates, int $limit, ?string $focusDocumentId = null): array
    {
        if ($candidates === [] || $limit <= 0) {
            return [];
        }

        $scored = [];

        foreach ($candidates as $hit) {
            $base = $hit->rrfScore ?? $hit->similarity;
            $lexicalBonus = ($hit->lexicalScore ?? 0.0) > 0.0 ? min(0.015, ($hit->lexicalScore ?? 0.0) * 0.01) : 0.0;
            $score = ($base + $lexicalBonus) * $hit->lifecycleRankMultiplier;

            if ($focusDocumentId !== null && $hit->documentId === $focusDocumentId) {
                $score *= 1.1;
            }

            $scored[] = $hit->withRerankScore($score);
        }

        return $this->applyDiversityCap($scored, $limit, $focusDocumentId);
    }

    /**
     * @param  list<SearchHit>  $scored
     * @return list<SearchHit>
     */
    public function applyDiversityCap(array $scored, int $limit, ?string $focusDocumentId = null): array
    {
        usort(
            $scored,
            static fn (SearchHit $left, SearchHit $right): int => ($right->rerankScore ?? 0.0) <=> ($left->rerankScore ?? 0.0),
        );

        $defaultMaxPerDoc = max(1, (int) config('sentria.ai.retrieval_max_chunks_per_document', 3));
        $focusMaxPerDoc = max($defaultMaxPerDoc, (int) config('sentria.ai.retrieval_focus_slots', 5));

        $countsByDocument = [];
        $selected = [];

        foreach ($scored as $hit) {
            $docId = $hit->documentId;
            $cap = ($focusDocumentId !== null && $docId === $focusDocumentId) ? $focusMaxPerDoc : $defaultMaxPerDoc;
            $used = $countsByDocument[$docId] ?? 0;

            if ($used >= $cap) {
                continue;
            }

            $countsByDocument[$docId] = $used + 1;
            $selected[] = $hit;

            if (count($selected) >= $limit) {
                break;
            }
        }

        return $selected;
    }
}
