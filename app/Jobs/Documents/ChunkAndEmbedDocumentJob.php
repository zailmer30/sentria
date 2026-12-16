<?php

namespace App\Jobs\Documents;

use App\Contracts\AI\EmbeddingService;
use App\DTO\Documents\DocumentChunk;
use App\Models\Document;
use App\Models\DocumentEmbedding;
use App\Models\DocumentVersion;
use App\Services\AI\LegislativeLifecycleResolver;
use App\Services\Documents\ContextualChunkBuilder;
use App\Services\Documents\DocumentChunker;
use App\Services\Documents\DocumentTextStore;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Pgvector\Laravel\Vector;
use RuntimeException;

class ChunkAndEmbedDocumentJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public function __construct(
        public string $documentVersionId,
    ) {}

    public function handle(
        DocumentChunker $chunker,
        EmbeddingService $embeddings,
        DocumentTextStore $textStore,
        ContextualChunkBuilder $contextBuilder,
    ): void {
        $version = DocumentVersion::query()
            ->with(array_map(
                static fn (string $rel): string => 'document.'.$rel,
                LegislativeLifecycleResolver::RELATIONS,
            ))
            ->find($this->documentVersionId);

        if ($version === null) {
            return;
        }

        $text = trim((string) $textStore->get($version));

        if ($text === '') {
            throw new RuntimeException('Cannot chunk document version without extracted text.');
        }

        $document = $version->document;

        if (! $document instanceof Document) {
            throw new RuntimeException('Document missing for version.');
        }

        $chunks = $chunker->chunk($text);

        if ($chunks === []) {
            throw new RuntimeException('Chunker produced no chunks.');
        }

        $schemaVersion = (int) config('sentria.ai.chunk_schema_version', 2);
        $modelName = $embeddings->modelName();
        $expectedDimensions = $embeddings->dimensions();

        $existingByHash = DocumentEmbedding::query()
            ->where('document_version_id', $version->getKey())
            ->where('model', $modelName)
            ->where('chunk_version', $schemaVersion)
            ->get()
            ->keyBy('content_hash');

        /** @var array<int, array{chunk: DocumentChunk, context: array{header: string, embedding_input: string, content_hash: string}}> $prepared */
        $prepared = [];
        /** @var array<int, list<float>> $vectorsByOffset */
        $vectorsByOffset = [];
        $toEmbedIndices = [];
        $toEmbedTexts = [];

        foreach ($chunks as $offset => $chunk) {
            $context = $contextBuilder->build($document, $chunk);
            $reusable = $existingByHash->get($context['content_hash']);
            $reusableVector = $reusable?->embedding instanceof Vector ? $reusable->embedding->toArray() : null;

            $prepared[$offset] = [
                'chunk' => $chunk,
                'context' => $context,
            ];

            if (is_array($reusableVector) && count($reusableVector) === $expectedDimensions) {
                $vectorsByOffset[$offset] = array_map('floatval', $reusableVector);
            } else {
                $toEmbedIndices[] = $offset;
                $toEmbedTexts[] = $context['embedding_input'];
            }
        }

        if ($toEmbedTexts !== []) {
            $batchSize = max(1, (int) config('sentria.ai.embedding_batch_size', 32));
            $batches = array_chunk($toEmbedTexts, $batchSize);
            $embeddedVectors = [];

            foreach ($batches as $batch) {
                foreach ($embeddings->embed($batch) as $vector) {
                    $embeddedVectors[] = $vector;
                }
            }

            foreach ($toEmbedIndices as $position => $offset) {
                $vector = $embeddedVectors[$position] ?? null;

                if (! is_array($vector) || count($vector) !== $expectedDimensions) {
                    throw new RuntimeException(
                        'Embedding dimension mismatch: expected '.$expectedDimensions.', got '.count($vector ?? []),
                    );
                }

                $vectorsByOffset[$offset] = $vector;
            }
        }

        DB::transaction(function () use ($version, $document, $prepared, $vectorsByOffset, $modelName, $schemaVersion): void {
            DocumentEmbedding::query()
                ->where('document_version_id', $version->getKey())
                ->delete();

            foreach ($prepared as $offset => $item) {
                $chunk = $item['chunk'];
                $context = $item['context'];
                $vector = $vectorsByOffset[$offset] ?? null;

                if (! is_array($vector)) {
                    throw new RuntimeException('Missing embedding vector for chunk.');
                }

                DocumentEmbedding::query()->create([
                    'document_id' => $version->document_id,
                    'document_version_id' => $version->getKey(),
                    'chunk_index' => $chunk->index,
                    'chunk_text' => $chunk->text,
                    'context_header' => $context['header'],
                    'token_count' => (int) round(str_word_count($chunk->text) * 1.3),
                    'page_number' => $chunk->pageNumber,
                    'section_heading' => $chunk->sectionHeading !== null
                        ? Str::limit($chunk->sectionHeading, 255, '')
                        : null,
                    'section_number' => $chunk->sectionNumber !== null
                        ? Str::limit($chunk->sectionNumber, 255, '')
                        : null,
                    'char_start' => $chunk->charStart,
                    'char_end' => $chunk->charEnd,
                    'content_hash' => $context['content_hash'],
                    'model' => $modelName,
                    'chunk_version' => $schemaVersion,
                    'confidentiality' => $document->confidentiality->value,
                    'is_public' => (bool) $document->is_public,
                    'embedding' => new Vector($vector),
                ]);
            }

            DB::update(
                <<<'SQL'
                UPDATE document_embeddings
                SET chunk_tsv =
                    setweight(to_tsvector('english', coalesce(context_header, '')), 'A')
                    || setweight(to_tsvector('simple', coalesce(context_header, '')), 'A')
                    || setweight(to_tsvector('english', coalesce(section_heading, '')), 'B')
                    || setweight(to_tsvector('english', coalesce(chunk_text, '')), 'C')
                    || setweight(to_tsvector('simple', coalesce(chunk_text, '')), 'C')
                WHERE document_version_id = ?
                SQL,
                [$version->getKey()],
            );
        });
    }
}
