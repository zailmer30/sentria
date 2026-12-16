<?php

use App\DTO\AI\SearchHit;
use App\Services\AI\LegislativeHeuristicReranker;

it('prioritizes enacted records over repealed records and enforces per-document diversity cap', function (): void {
    config([
        'sentria.ai.retrieval_max_chunks_per_document' => 2,
        'sentria.ai.retrieval_focus_slots' => 4,
    ]);

    $candidates = [
        new SearchHit('e1', 'doc-repealed', 'v1', 'Repealed chunk', 0.9, rrfScore: 0.030, lifecycleRankMultiplier: 0.72),
        new SearchHit('e2', 'doc-enacted', 'v2', 'Enacted chunk 1', 0.9, rrfScore: 0.029, lifecycleRankMultiplier: 1.08),
        new SearchHit('e3', 'doc-enacted', 'v2', 'Enacted chunk 2', 0.85, rrfScore: 0.028, lifecycleRankMultiplier: 1.08),
        new SearchHit('e4', 'doc-enacted', 'v2', 'Enacted chunk 3 (capped)', 0.84, rrfScore: 0.027, lifecycleRankMultiplier: 1.08),
    ];

    $ranked = app(LegislativeHeuristicReranker::class)->rerank('curfew', $candidates, 4);

    expect(array_map(static fn (SearchHit $hit): string => $hit->embeddingId, $ranked))
        ->toBe(['e2', 'e3', 'e1']);
});

it('allows extra slots for a focused document above the default per-document cap', function (): void {
    config([
        'sentria.ai.retrieval_max_chunks_per_document' => 1,
        'sentria.ai.retrieval_focus_slots' => 3,
    ]);

    $candidates = [
        new SearchHit('f1', 'focus-doc', 'v1', 'Focus 1', 0.9, rrfScore: 0.03),
        new SearchHit('f2', 'focus-doc', 'v1', 'Focus 2', 0.88, rrfScore: 0.028),
        new SearchHit('f3', 'focus-doc', 'v1', 'Focus 3', 0.86, rrfScore: 0.026),
        new SearchHit('o1', 'other-doc', 'v2', 'Other 1', 0.85, rrfScore: 0.025),
    ];

    $ranked = app(LegislativeHeuristicReranker::class)->rerank('budget', $candidates, 4, 'focus-doc');

    expect(collect($ranked)->where('documentId', 'focus-doc')->count())->toBe(3);
});
