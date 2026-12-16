<?php

namespace App\Contracts\AI;

use App\DTO\AI\SearchHit;

interface RerankerService
{
    /**
     * @param  list<SearchHit>  $candidates
     * @return list<SearchHit>
     */
    public function rerank(string $query, array $candidates, int $limit, ?string $focusDocumentId = null): array;
}
