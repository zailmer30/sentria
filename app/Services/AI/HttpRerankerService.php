<?php

namespace App\Services\AI;

use App\Contracts\AI\RerankerService;
use App\DTO\AI\SearchHit;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class HttpRerankerService implements RerankerService
{
    public function __construct(
        private readonly LegislativeHeuristicReranker $fallback,
    ) {}

    /**
     * @param  list<SearchHit>  $candidates
     * @return list<SearchHit>
     */
    public function rerank(string $query, array $candidates, int $limit, ?string $focusDocumentId = null): array
    {
        if ($candidates === [] || $limit <= 0) {
            return [];
        }

        $baseUrl = rtrim((string) config('sentria.ai.reranker.base_url', ''), '/');
        $apiKey = (string) config('sentria.ai.reranker.api_key', '');
        $model = (string) config('sentria.ai.reranker.model', 'rerank-v3.5');
        $timeout = max(2, (int) config('sentria.ai.reranker.timeout', 15));

        if ($baseUrl === '' || $apiKey === '') {
            return $this->fallback->rerank($query, $candidates, $limit, $focusDocumentId);
        }

        $documents = array_map(
            static fn (SearchHit $hit): string => $hit->contextHeader !== null && $hit->contextHeader !== ''
                ? $hit->contextHeader."\n\n".$hit->chunkText
                : $hit->chunkText,
            $candidates,
        );

        try {
            $response = Http::withToken($apiKey)
                ->timeout($timeout)
                ->post("{$baseUrl}/rerank", [
                    'model' => $model,
                    'query' => $query,
                    'documents' => $documents,
                    'top_n' => count($candidates),
                ])
                ->throw();

            /** @var list<array{index?: int, relevance_score?: float|int}> $results */
            $results = $response->json('results') ?? [];

            if ($results === []) {
                return $this->fallback->rerank($query, $candidates, $limit, $focusDocumentId);
            }

            $scored = [];
            $seen = [];

            foreach ($results as $row) {
                $idx = $row['index'] ?? null;
                if (! is_int($idx) || ! isset($candidates[$idx]) || isset($seen[$idx])) {
                    continue;
                }

                $seen[$idx] = true;
                $hit = $candidates[$idx];
                $relevance = (float) ($row['relevance_score'] ?? 0.0);
                $score = $relevance * $hit->lifecycleRankMultiplier;

                if ($focusDocumentId !== null && $hit->documentId === $focusDocumentId) {
                    $score *= 1.1;
                }

                $scored[] = $hit->withRerankScore($score);
            }

            if ($scored === []) {
                return $this->fallback->rerank($query, $candidates, $limit, $focusDocumentId);
            }

            return $this->fallback->applyDiversityCap($scored, $limit, $focusDocumentId);
        } catch (Throwable $exception) {
            Log::warning('HTTP reranker failed; falling back to heuristic reranker.', [
                'error' => $exception->getMessage(),
            ]);

            return $this->fallback->rerank($query, $candidates, $limit, $focusDocumentId);
        }
    }
}
