<?php

namespace App\Console\Commands;

use App\Contracts\AI\EmbeddingService;
use App\Jobs\Documents\ChunkAndEmbedDocumentJob;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Services\Documents\DocumentSearchIndexer;
use App\Services\Documents\DocumentTextStore;
use Illuminate\Console\Command;
use Throwable;

class ReindexEmbeddingsCommand extends Command
{
    protected $signature = 'sentria:reindex-embeddings
        {--document= : Reindex a single document by ID or slug}
        {--only-outdated : Only reindex current versions missing embeddings, wrong model, or outdated chunk_version}
        {--force : Reindex even if current embeddings match}
        {--sync : Run synchronously instead of dispatching to the queue}
        {--with-search-index : Also refresh document_search_indexes}';

    protected $description = 'Re-chunk and re-embed current document versions for hybrid RAG retrieval';

    public function handle(
        EmbeddingService $embeddings,
        DocumentTextStore $textStore,
        DocumentSearchIndexer $searchIndexer,
    ): int {
        $documentArg = $this->option('document');
        $onlyOutdated = (bool) $this->option('only-outdated');
        $force = (bool) $this->option('force');
        $sync = (bool) $this->option('sync');
        $withSearchIndex = (bool) $this->option('with-search-index');

        $targetSchema = (int) config('sentria.ai.chunk_schema_version', 2);
        $targetModel = $embeddings->modelName();

        $query = DocumentVersion::query()
            ->with(['document', 'embeddings:id,document_version_id,model,chunk_version'])
            ->where('is_current', true)
            ->whereHas('document');

        if (is_string($documentArg) && trim($documentArg) !== '') {
            $needle = trim($documentArg);
            $document = Document::query()
                ->where('id', $needle)
                ->orWhere('slug', $needle)
                ->first();

            if (! $document instanceof Document) {
                $this->error("Document not found: {$needle}");

                return self::FAILURE;
            }

            $query->where('document_id', $document->getKey());
        }

        $processed = 0;
        $skipped = 0;
        $failed = 0;

        foreach ($query->lazy(100) as $version) {
            /** @var DocumentVersion $version */
            $text = trim((string) $textStore->get($version));

            if ($text === '') {
                $skipped++;

                continue;
            }

            if ($onlyOutdated && ! $force && ! $this->isOutdated($version, $targetModel, $targetSchema)) {
                $skipped++;

                continue;
            }

            try {
                if ($withSearchIndex) {
                    $searchIndexer->upsert($version, $text);
                }

                if ($sync) {
                    ChunkAndEmbedDocumentJob::dispatchSync($version->getKey());
                } else {
                    ChunkAndEmbedDocumentJob::dispatch($version->getKey());
                }

                $processed++;
            } catch (Throwable $exception) {
                $failed++;
                $this->warn("Failed version {$version->getKey()}: {$exception->getMessage()}");
            }
        }

        $this->info("Reindex finished: processed={$processed}, skipped={$skipped}, failed={$failed}");

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function isOutdated(DocumentVersion $version, string $targetModel, int $targetSchema): bool
    {
        $existing = $version->embeddings;

        if ($existing->isEmpty()) {
            return true;
        }

        return $existing->contains(
            static fn ($embedding): bool => $embedding->model !== $targetModel
                || (int) $embedding->chunk_version < $targetSchema,
        );
    }
}
