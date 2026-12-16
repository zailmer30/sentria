<?php

namespace App\Services\AI;

use App\Contracts\AI\EmbeddingService;
use App\Contracts\AI\LegislativeSearchService;
use App\Contracts\AI\RerankerService;
use App\DTO\AI\SearchFilters;
use App\DTO\AI\SearchHit;
use App\DTO\AI\SearchResults;
use App\Models\Document;
use App\Models\DocumentEmbedding;
use App\Models\User;
use App\Services\Documents\DocumentAccessService;
use App\States\Document\Archive;
use App\States\Document\Rejected;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Pgvector\Laravel\Distance;

class HybridLegislativeSearchService implements LegislativeSearchService
{
    /** @var list<string> */
    private const STOPWORDS = [
        // English
        'a', 'an', 'and', 'are', 'as', 'at', 'be', 'been', 'being', 'by', 'can', 'could',
        'did', 'do', 'does', 'for', 'from', 'had', 'has', 'have', 'how', 'if', 'in', 'into',
        'is', 'it', 'its', 'may', 'might', 'not', 'of', 'on', 'onto', 'or', 'shall', 'should',
        'that', 'the', 'their', 'there', 'these', 'they', 'this', 'those', 'to', 'under', 'was',
        'were', 'what', 'when', 'where', 'which', 'who', 'whom', 'why', 'will', 'with', 'would',
        'about', 'say', 'says', 'tell', 'explain', 'summarize', 'summary', 'record', 'records',
        // Filipino / Tagalog
        'ang', 'at', 'ay', 'bakit', 'ito', 'iyan', 'iyon', 'kailan', 'ko', 'kung', 'may',
        'mayroon', 'mga', 'mula', 'na', 'ng', 'nito', 'niyan', 'niyon', 'paano', 'para',
        'po', 'sa', 'saan', 'sino', 'tungkol', 'yung', 'ano', 'hindi', 'wala',
    ];

    public function __construct(
        private readonly EmbeddingService $embeddings,
        private readonly DocumentAccessService $access,
        private readonly RerankerService $reranker,
        private readonly LegislativeLifecycleResolver $lifecycleResolver,
    ) {}

    public function search(
        User $user,
        string $query,
        int $limit = 8,
        ?SearchFilters $filters = null,
    ): SearchResults {
        $query = trim($query);

        if ($query === '' || $limit <= 0) {
            return new SearchResults(query: $query, hits: []);
        }

        if (! $user->can('documents.view')) {
            return new SearchResults(query: $query, hits: []);
        }

        $vector = $this->embeddings->embed([$query])[0] ?? [];
        $isHashEmbeddings = $this->embeddings->modelName() === 'hash-local';

        $focusDocumentId = $filters?->focusDocumentId;

        if ($focusDocumentId !== null && ! $this->isDocumentVisible($user, $focusDocumentId, $filters)) {
            $focusDocumentId = null;
        }

        if ($focusDocumentId !== null) {
            $focusSlots = min($limit, max(1, (int) config('sentria.ai.retrieval_focus_slots', 5)));
            $focusCandidates = $this->retrievePool(
                user: $user,
                query: $query,
                vector: $vector,
                isHashEmbeddings: $isHashEmbeddings,
                filters: $filters,
                onlyDocumentId: $focusDocumentId,
                excludeDocumentId: null,
                poolLimit: $limit,
                focusDocumentId: $focusDocumentId,
            );

            $corpusCandidates = $this->retrievePool(
                user: $user,
                query: $query,
                vector: $vector,
                isHashEmbeddings: $isHashEmbeddings,
                filters: $filters,
                onlyDocumentId: null,
                excludeDocumentId: $focusDocumentId,
                poolLimit: $limit,
                focusDocumentId: $focusDocumentId,
            );

            $focusUsed = array_slice($focusCandidates, 0, min($focusSlots, count($focusCandidates)));
            $remainingSlots = max(0, $limit - count($focusUsed));
            $corpusUsed = array_slice($corpusCandidates, 0, $remainingSlots);
            $merged = [...$focusUsed, ...$corpusUsed];

            // Backfill from remaining focus hits if corpus yielded fewer than expected.
            if (count($merged) < $limit && count($focusCandidates) > count($focusUsed)) {
                $needed = $limit - count($merged);
                $extraFocus = array_slice($focusCandidates, count($focusUsed), $needed);
                $merged = [...$merged, ...$extraFocus];
            }

            $expanded = $this->expandNeighbors($merged);

            return new SearchResults(query: $query, hits: array_values($expanded));
        }

        $hits = $this->retrievePool(
            user: $user,
            query: $query,
            vector: $vector,
            isHashEmbeddings: $isHashEmbeddings,
            filters: $filters,
            onlyDocumentId: null,
            excludeDocumentId: null,
            poolLimit: $limit,
            focusDocumentId: null,
        );

        $expanded = $this->expandNeighbors($hits);

        return new SearchResults(query: $query, hits: array_values($expanded));
    }

    /**
     * @param  list<float>  $vector
     * @return list<SearchHit>
     */
    private function retrievePool(
        User $user,
        string $query,
        array $vector,
        bool $isHashEmbeddings,
        ?SearchFilters $filters,
        ?string $onlyDocumentId,
        ?string $excludeDocumentId,
        int $poolLimit,
        ?string $focusDocumentId,
    ): array {
        $candidateLimit = max($poolLimit * 4, (int) config('sentria.ai.retrieval_candidates', 32));
        $rrfK = max(1, (int) config('sentria.ai.retrieval_rrf_k', 60));
        $minSimilarity = (float) config('sentria.ai.retrieval_min_similarity', 0.25);

        $visibleDocIds = $this->scopedDocumentIdsQuery($user, $filters, $onlyDocumentId, $excludeDocumentId);

        // 1. Dense pgvector branch
        /** @var array<string, array{row: DocumentEmbedding, similarity: float, rank: int}> $denseMap */
        $denseMap = [];

        if ($vector !== []) {
            $denseRows = $this->baseEmbeddingQuery($visibleDocIds)
                ->nearestNeighbors('document_embeddings.embedding', $vector, Distance::Cosine)
                ->limit($candidateLimit)
                ->get();

            foreach ($denseRows as $rankIdx => $row) {
                /** @var DocumentEmbedding $row */
                $distance = (float) ($row->neighbor_distance ?? 1.0);
                $similarity = max(0.0, 1.0 - $distance);
                $denseMap[(string) $row->getKey()] = [
                    'row' => $row,
                    'similarity' => $similarity,
                    'rank' => $rankIdx + 1,
                ];
            }
        }

        // 2. Lexical FTS branch (chunk_tsv)
        /** @var array<string, array{row: DocumentEmbedding, score: float, rank: int}> $lexicalMap */
        $lexicalMap = [];
        $tsQuery = $this->buildOrTsQuery($query);

        if ($tsQuery !== null) {
            $lexicalRows = $this->baseEmbeddingQuery($visibleDocIds)
                ->select('document_embeddings.*')
                ->selectRaw(
                    "ts_rank_cd(chunk_tsv, (to_tsquery('english', ?) || to_tsquery('simple', ?)), 32) AS lexical_score",
                    [$tsQuery, $tsQuery],
                )
                ->whereRaw(
                    "chunk_tsv @@ (to_tsquery('english', ?) || to_tsquery('simple', ?))",
                    [$tsQuery, $tsQuery],
                )
                ->orderByDesc('lexical_score')
                ->limit($candidateLimit)
                ->get();

            foreach ($lexicalRows as $rankIdx => $row) {
                /** @var DocumentEmbedding $row */
                $lexicalMap[(string) $row->getKey()] = [
                    'row' => $row,
                    'score' => (float) ($row->getAttribute('lexical_score') ?? 0.0),
                    'rank' => $rankIdx + 1,
                ];
            }
        }

        // 3. Exact citation / identifier branch
        /** @var array<string, array{row: DocumentEmbedding, rank: int}> $citationMap */
        $citationMap = $this->exactCitationMatches($query, $visibleDocIds, $candidateLimit);

        // Merge candidates via RRF and apply relevance threshold
        $allIds = array_values(array_unique([
            ...array_keys($denseMap),
            ...array_keys($lexicalMap),
            ...array_keys($citationMap),
        ]));

        if ($allIds === []) {
            return [];
        }

        /** @var array<string, DocumentEmbedding> $rowById */
        $rowById = [];
        $documentIds = [];

        foreach ($allIds as $id) {
            $row = $denseMap[$id]['row']
                ?? $lexicalMap[$id]['row']
                ?? $citationMap[$id]['row'];
            $rowById[$id] = $row;
            $documentIds[] = (string) $row->document_id;
        }

        /** @var Collection<string, Document> $documents */
        $documents = Document::query()
            ->with(LegislativeLifecycleResolver::RELATIONS)
            ->whereIn('id', array_values(array_unique($documentIds)))
            ->get()
            ->keyBy('id');

        $candidates = [];

        foreach ($allIds as $id) {
            $dense = $denseMap[$id] ?? null;
            $lexical = $lexicalMap[$id] ?? null;
            $citation = $citationMap[$id] ?? null;

            $similarity = $dense['similarity'] ?? 0.0;
            $lexicalScore = $lexical['score'] ?? 0.0;
            $hasLexicalOrCitation = $lexical !== null || $citation !== null;

            $passesDense = $isHashEmbeddings
                ? $similarity >= 0.85
                : $similarity >= $minSimilarity;

            if (! $hasLexicalOrCitation && ! $passesDense) {
                continue;
            }

            $rrfScore = ($dense !== null ? 1.0 / ($rrfK + $dense['rank']) : 0.0)
                + ($lexical !== null ? 1.15 / ($rrfK + $lexical['rank']) : 0.0)
                + ($citation !== null ? 1.5 / ($rrfK + $citation['rank']) : 0.0);

            $row = $rowById[$id];
            $document = $documents->get((string) $row->document_id);
            $lifecycle = $document instanceof Document ? $this->lifecycleResolver->resolve($document) : null;

            $candidates[] = new SearchHit(
                embeddingId: $id,
                documentId: (string) $row->document_id,
                documentVersionId: (string) $row->document_version_id,
                chunkText: (string) $row->chunk_text,
                similarity: $similarity,
                pageNumber: $row->page_number,
                sectionHeading: $row->section_heading,
                sectionNumber: $row->section_number,
                chunkIndex: $row->chunk_index,
                contextHeader: $row->context_header,
                lexicalScore: $lexicalScore > 0.0 ? $lexicalScore : null,
                rrfScore: $rrfScore,
                citationNumber: $lifecycle?->citationNumber,
                legislativeStatusLabel: $lifecycle?->statusLabel,
                lifecycleWarning: $lifecycle?->warning,
                lifecycleRankMultiplier: $lifecycle !== null ? $lifecycle->rankMultiplier : 1.0,
            );
        }

        if ($candidates === []) {
            return [];
        }

        return $this->reranker->rerank($query, $candidates, $poolLimit, $focusDocumentId);
    }

    /**
     * @return Builder<Document>
     */
    private function scopedDocumentIdsQuery(
        User $user,
        ?SearchFilters $filters,
        ?string $onlyDocumentId,
        ?string $excludeDocumentId,
    ): Builder {
        $query = Document::query()
            ->select('documents.id')
            ->tap(fn (Builder $builder) => $this->access->scopeVisibleTo($builder, $user));

        if ($onlyDocumentId !== null) {
            $query->where('documents.id', $onlyDocumentId);
        }

        if ($excludeDocumentId !== null) {
            $query->where('documents.id', '!=', $excludeDocumentId);
        }

        if ($filters?->documentType !== null && $filters->documentType !== '') {
            $query->where('documents.document_type', $filters->documentType);
        }

        if ($filters?->committeeId !== null && $filters->committeeId !== '') {
            $query->where('documents.committee_id', $filters->committeeId);
        }

        if ($filters?->seriesYear !== null) {
            $year = $filters->seriesYear;
            $query->where(function (Builder $yearQuery) use ($year): void {
                $yearQuery->whereHas('ordinance', fn (Builder $ord) => $ord->where('series_year', $year))
                    ->orWhereHas('resolution', fn (Builder $res) => $res->where('series_year', $year))
                    ->orWhereRaw('EXTRACT(YEAR FROM COALESCE(documents.submitted_at, documents.created_at)) = ?', [$year]);
            });
        }

        if ($filters?->legislativeStatus !== null && $filters->legislativeStatus !== '' && $filters->legislativeStatus !== 'all') {
            $this->applyLegislativeStatusFilter($query, $filters->legislativeStatus);
        }

        return $query;
    }

    /**
     * @param  Builder<Document>  $query
     */
    private function applyLegislativeStatusFilter(Builder $query, string $status): void
    {
        if (in_array($status, ['enacted_or_adopted', 'active'], true)) {
            $query->where(function (Builder $q): void {
                $q->whereHas('ordinance', fn (Builder $ord) => $ord
                    ->whereNull('repealed_by_ordinance_id')
                    ->where('status', '!=', 'vetoed')
                    ->where('status', '!=', 'repealed'))
                    ->orWhereHas('resolution', fn (Builder $res) => $res
                        ->whereNotIn('status', ['repealed', 'superseded', 'vetoed']));
            });

            return;
        }

        if ($status === 'enacted') {
            $query->whereHas('ordinance', fn (Builder $ord) => $ord
                ->whereNull('repealed_by_ordinance_id')
                ->whereNotIn('status', ['vetoed', 'repealed']));

            return;
        }

        if ($status === 'adopted') {
            $query->whereHas('resolution', fn (Builder $res) => $res
                ->whereNotIn('status', ['repealed', 'superseded', 'vetoed']));

            return;
        }

        if ($status === 'draft') {
            $query->whereDoesntHave('ordinance')
                ->whereDoesntHave('resolution')
                ->whereNotIn('status', [Rejected::$name, Archive::$name]);
        }
    }

    /**
     * @param  Builder<Document>  $visibleDocIds
     * @return Builder<DocumentEmbedding>
     */
    private function baseEmbeddingQuery(Builder $visibleDocIds): Builder
    {
        return DocumentEmbedding::query()
            ->whereIn('document_embeddings.document_id', $visibleDocIds)
            ->whereExists(function (\Illuminate\Database\Query\Builder $sub): void {
                $sub->selectRaw('1')
                    ->from('document_versions')
                    ->whereColumn('document_versions.id', 'document_embeddings.document_version_id')
                    ->where('document_versions.is_current', true);
            });
    }

    private function isDocumentVisible(User $user, string $documentId, ?SearchFilters $filters): bool
    {
        return $this->scopedDocumentIdsQuery($user, $filters, $documentId, null)->exists();
    }

    private function buildOrTsQuery(string $query): ?string
    {
        preg_match_all('/[a-z0-9]+(?:-[a-z0-9]+)*/iu', mb_strtolower($query, 'UTF-8'), $matches);
        $rawTokens = $matches[0] ?? [];

        if ($rawTokens === []) {
            return null;
        }

        $filtered = [];

        foreach ($rawTokens as $token) {
            if (in_array($token, self::STOPWORDS, true)) {
                continue;
            }

            if (str_contains($token, '-')) {
                foreach (explode('-', $token) as $part) {
                    $cleanPart = preg_replace('/[^a-z0-9]/i', '', $part) ?? '';
                    if ($cleanPart !== '' && ! in_array($cleanPart, self::STOPWORDS, true)) {
                        $filtered[] = $cleanPart;
                    }
                }
            } else {
                $clean = preg_replace('/[^a-z0-9]/i', '', $token) ?? '';
                if ($clean !== '') {
                    $filtered[] = $clean;
                }
            }
        }

        if ($filtered === []) {
            foreach ($rawTokens as $token) {
                $clean = preg_replace('/[^a-z0-9]/i', '', $token) ?? '';
                if ($clean !== '') {
                    $filtered[] = $clean;
                }
            }
        }

        $unique = array_values(array_slice(array_unique($filtered), 0, 16));

        if ($unique === []) {
            return null;
        }

        return implode(' | ', $unique);
    }

    /**
     * @param  Builder<Document>  $visibleDocIds
     * @return array<string, array{row: DocumentEmbedding, rank: int}>
     */
    private function exactCitationMatches(string $query, Builder $visibleDocIds, int $limit): array
    {
        $codes = [];

        if (preg_match_all('/\b[A-Z]{2,5}-\d{4}-\d{1,6}\b/i', $query, $refMatches) > 0) {
            foreach ($refMatches[0] as $ref) {
                $codes[] = $ref;
            }
        }

        if (preg_match_all('/\b(?:Ordinance|Ord\.?|Resolution|Res\.?)\s*(?:No\.?\s*)?([A-Z0-9]+(?:-[A-Z0-9]+)+|\d{1,5})\b/i', $query, $numMatches) > 0) {
            foreach ($numMatches[1] as $num) {
                $codes[] = $num;
            }
        }

        $sectionNumber = null;
        if (preg_match('/\b(?:Section|Sec\.?)\s+([0-9]+[A-Z]?)\b/i', $query, $secMatch) === 1) {
            $sectionNumber = $secMatch[1];
        }

        $codes = array_values(array_unique(array_filter($codes, static fn (string $c): bool => strlen($c) >= 2)));

        if ($codes === []) {
            return [];
        }

        $matchingDocIds = Document::query()
            ->select('documents.id')
            ->whereIn('documents.id', $visibleDocIds)
            ->where(function (Builder $docQuery) use ($codes): void {
                foreach ($codes as $code) {
                    $like = '%'.$code.'%';
                    $docQuery->orWhere('documents.reference_number', 'ilike', $like)
                        ->orWhereHas('ordinance', fn (Builder $ord) => $ord->where('ordinance_number', 'ilike', $like))
                        ->orWhereHas('resolution', fn (Builder $res) => $res->where('resolution_number', 'ilike', $like));
                }
            });

        $embeddingQuery = $this->baseEmbeddingQuery($matchingDocIds)
            ->select('document_embeddings.*');

        if ($sectionNumber !== null) {
            $embeddingQuery->orderByRaw(
                'CASE WHEN LOWER(COALESCE(section_number, \'\')) = LOWER(?) THEN 0 ELSE 1 END',
                [$sectionNumber],
            );
        }

        $rows = $embeddingQuery
            ->orderBy('chunk_index')
            ->limit($limit)
            ->get();

        $result = [];

        foreach ($rows as $rankIdx => $row) {
            /** @var DocumentEmbedding $row */
            $result[(string) $row->getKey()] = [
                'row' => $row,
                'rank' => $rankIdx + 1,
            ];
        }

        return $result;
    }

    /**
     * @param  list<SearchHit>  $hits
     * @return list<SearchHit>
     */
    private function expandNeighbors(array $hits): array
    {
        if ($hits === [] || ! config('sentria.ai.retrieval_neighbor_expansion', true)) {
            return $hits;
        }

        $maxChars = max(1200, (int) config('sentria.ai.retrieval_neighbor_max_chars', 4500));
        $neededKeys = [];

        foreach ($hits as $hit) {
            if ($hit->chunkIndex === null || mb_strlen($hit->chunkText, 'UTF-8') >= 1200) {
                continue;
            }

            if ($hit->chunkIndex > 0) {
                $neededKeys[$hit->documentVersionId][] = $hit->chunkIndex - 1;
            }
            $neededKeys[$hit->documentVersionId][] = $hit->chunkIndex + 1;
        }

        if ($neededKeys === []) {
            return $hits;
        }

        /** @var array<string, array<int, DocumentEmbedding>> $neighborLookup */
        $neighborLookup = [];

        $neighborRows = DocumentEmbedding::query()
            ->where(function (Builder $query) use ($neededKeys): void {
                foreach ($neededKeys as $versionId => $indices) {
                    $query->orWhere(function (Builder $sub) use ($versionId, $indices): void {
                        $sub->where('document_version_id', $versionId)
                            ->whereIn('chunk_index', array_values(array_unique($indices)));
                    });
                }
            })
            ->get(['id', 'document_version_id', 'chunk_index', 'chunk_text', 'section_number']);

        foreach ($neighborRows as $row) {
            /** @var DocumentEmbedding $row */
            $neighborLookup[(string) $row->document_version_id][(int) $row->chunk_index] = $row;
        }

        $expanded = [];

        foreach ($hits as $hit) {
            if ($hit->chunkIndex === null || mb_strlen($hit->chunkText, 'UTF-8') >= 1200) {
                $expanded[] = $hit;

                continue;
            }

            $versionNeighbors = $neighborLookup[$hit->documentVersionId] ?? [];
            $text = $hit->chunkText;

            $prev = $versionNeighbors[$hit->chunkIndex - 1] ?? null;
            if ($prev instanceof DocumentEmbedding && $prev->section_number === $hit->sectionNumber) {
                $candidate = $this->mergeAdjacentTexts((string) $prev->chunk_text, $text);
                if (mb_strlen($candidate, 'UTF-8') <= $maxChars) {
                    $text = $candidate;
                }
            }

            $next = $versionNeighbors[$hit->chunkIndex + 1] ?? null;
            if ($next instanceof DocumentEmbedding && $next->section_number === $hit->sectionNumber) {
                $candidate = $this->mergeAdjacentTexts($text, (string) $next->chunk_text);
                if (mb_strlen($candidate, 'UTF-8') <= $maxChars) {
                    $text = $candidate;
                }
            }

            $expanded[] = $text === $hit->chunkText ? $hit : $hit->withChunkText($text);
        }

        return $expanded;
    }

    private function mergeAdjacentTexts(string $earlier, string $later): string
    {
        $earlierTrimmed = trim($earlier);
        $laterTrimmed = trim($later);

        if ($earlierTrimmed === '') {
            return $laterTrimmed;
        }

        if ($laterTrimmed === '') {
            return $earlierTrimmed;
        }

        $earlierParas = explode("\n\n", $earlierTrimmed);
        $laterParas = explode("\n\n", $laterTrimmed);

        while ($laterParas !== [] && in_array($laterParas[0], $earlierParas, true)) {
            array_shift($laterParas);
        }

        if ($laterParas === []) {
            return $earlierTrimmed;
        }

        return $earlierTrimmed."\n\n".implode("\n\n", $laterParas);
    }
}
