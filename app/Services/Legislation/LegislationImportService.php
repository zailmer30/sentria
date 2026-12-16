<?php

namespace App\Services\Legislation;

use App\DTO\Legislation\LegislationImportPreview;
use App\Enums\Confidentiality;
use App\Enums\LegislationKind;
use App\Jobs\Legislation\CommitLegislationImportJob;
use App\Models\LegislationImportBatch;
use App\Models\Ordinance;
use App\Models\Resolution;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Documents\DocumentVersionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;

class LegislationImportService
{
    public function __construct(
        private readonly LegislationImportCsvParser $csv,
        private readonly LegislationImportZipReader $zip,
        private readonly LegislationImportMatcher $matcher,
        private readonly DocumentVersionService $versions,
        private readonly LegislativeSignedCopyService $signedCopies,
        private readonly AuditLogger $audit,
    ) {}

    public function start(
        User $actor,
        LegislationKind $kind,
        UploadedFile $csvFile,
        UploadedFile $zipFile,
    ): LegislationImportBatch {
        $batch = LegislationImportBatch::query()->create([
            'kind' => $kind,
            'status' => 'previewed',
            'uploaded_by' => $actor->getKey(),
            'disk' => 'local',
            'csv_path' => '',
            'csv_filename' => $csvFile->getClientOriginalName(),
            'zip_path' => '',
            'zip_filename' => $zipFile->getClientOriginalName(),
        ]);

        $folder = 'legislation-imports/'.$batch->getKey();
        $csvPath = $folder.'/register.csv';
        $zipPath = $folder.'/files.zip';

        Storage::disk('local')->putFileAs($folder, $csvFile, 'register.csv');
        Storage::disk('local')->putFileAs($folder, $zipFile, 'files.zip');

        $batch->forceFill([
            'csv_path' => $csvPath,
            'zip_path' => $zipPath,
        ])->save();

        $preview = $this->preview($batch);

        $batch->forceFill([
            'preview' => $preview->toArray(),
            'total_count' => count($preview->matched),
        ])->save();

        $this->audit->record(
            event: 'legislation.import.preview',
            category: 'legislation',
            auditable: $batch,
            actor: $actor,
            new: $preview->toArray()['counts'],
            message: 'Historical legislation import previewed.',
        );

        return $batch->refresh();
    }

    public function preview(LegislationImportBatch $batch): LegislationImportPreview
    {
        $csvPath = Storage::disk($batch->disk)->path($batch->csv_path);
        $zipPath = Storage::disk($batch->disk)->path($batch->zip_path);

        $overrides = is_array($batch->overrides) ? $batch->overrides : [];
        $rawRowOverrides = is_array($overrides['rows'] ?? null) ? $overrides['rows'] : [];
        $rawPairings = is_array($overrides['pairings'] ?? null) ? $overrides['pairings'] : [];

        $rowOverrides = [];

        foreach ($rawRowOverrides as $line => $fields) {
            if (is_array($fields)) {
                $rowOverrides[(int) $line] = $fields;
            }
        }

        $manualPairings = [];

        foreach ($rawPairings as $line => $entry) {
            if (is_string($entry) && $entry !== '') {
                $manualPairings[(int) $line] = $entry;
            }
        }

        $rows = $this->csv->parse($csvPath, $batch->kind, $rowOverrides);
        $files = $this->zip->list($zipPath, $batch->kind);

        return $this->matcher->match($batch->kind, $rows, $files, $manualPairings);
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    public function updateOverrides(
        LegislationImportBatch $batch,
        User $actor,
        int $line,
        array $fields = [],
        ?string $pairedEntry = null,
        bool $updatePairing = false,
    ): LegislationImportBatch {
        if ($batch->isCommitted() || $batch->isRunning()) {
            throw new InvalidArgumentException('This import cannot be edited while running or after it is committed.');
        }

        $overrides = is_array($batch->overrides) ? $batch->overrides : [];
        $rows = is_array($overrides['rows'] ?? null) ? $overrides['rows'] : [];
        $pairings = is_array($overrides['pairings'] ?? null) ? $overrides['pairings'] : [];

        if ($fields !== []) {
            $existingRow = is_array($rows[(string) $line] ?? null) ? $rows[(string) $line] : [];
            $rows[(string) $line] = array_merge($existingRow, $fields);
        }

        if ($updatePairing) {
            if (is_string($pairedEntry) && $pairedEntry !== '') {
                foreach ($pairings as $otherLine => $otherEntry) {
                    if ($otherEntry === $pairedEntry) {
                        unset($pairings[$otherLine]);
                    }
                }

                $pairings[(string) $line] = $pairedEntry;
            } else {
                unset($pairings[(string) $line]);
            }
        }

        $batch->forceFill([
            'overrides' => [
                'rows' => $rows,
                'pairings' => $pairings,
            ],
        ])->save();

        $preview = $this->preview($batch);

        $batch->forceFill([
            'preview' => $preview->toArray(),
            'total_count' => count($preview->matched),
        ])->save();

        $this->audit->record(
            event: 'legislation.import.update',
            category: 'legislation',
            auditable: $batch,
            actor: $actor,
            new: [
                'line' => $line,
                'counts' => $preview->toArray()['counts'],
            ],
            message: 'Historical legislation import preview updated.',
        );

        return $batch->refresh();
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    public function importSingle(
        User $actor,
        LegislationKind $kind,
        array $validated,
        UploadedFile $pdf,
    ): Ordinance|Resolution {
        $year = (int) $validated['series_year'];
        $number = trim((string) $validated[$kind->numberColumn()]);
        $slugNumber = Str::slug($number) ?: 'record';
        $safeName = sprintf('%s-%d-%s.pdf', $kind->value, $year, $slugNumber);
        $sourcePath = $pdf->getRealPath();

        if (! is_string($sourcePath) || $sourcePath === '') {
            throw new InvalidArgumentException('The uploaded PDF could not be read.');
        }

        $upload = new UploadedFile($sourcePath, $safeName, 'application/pdf', UPLOAD_ERR_OK, true);
        $author = isset($validated['author']) && is_string($validated['author']) && trim($validated['author']) !== ''
            ? trim($validated['author'])
            : null;
        $coAuthors = $this->normalizeCoAuthors(
            is_array($validated['co_authors'] ?? null) ? $validated['co_authors'] : [],
        );

        return DB::transaction(function () use ($actor, $kind, $validated, $year, $number, $safeName, $sourcePath, $upload, $author, $coAuthors): Ordinance|Resolution {
            $document = $this->versions->createBackfile(
                $actor,
                [
                    'title' => (string) $validated['title'],
                    'document_type' => $kind->documentType()->value,
                    'confidentiality' => Confidentiality::Internal->value,
                    'abstract' => $validated['purpose'] ?? null,
                    'external_author' => $author,
                    'co_authors' => $coAuthors,
                    'reference_year' => $year,
                ],
                $upload,
                sprintf('Uploaded historical record (%s).', $safeName),
            );

            $fields = [
                $kind->numberColumn() => $number,
                'series_year' => $year,
                'title' => (string) $validated['title'],
                'purpose' => $validated['purpose'] ?? null,
                'status' => (string) $validated['status'],
                'effectivity_date' => $validated['effectivity_date'] ?? null,
                'enacted_on' => $validated['enacted_on'] ?? null,
                'approving_authority' => $validated['approving_authority'] ?? null,
                'category' => $validated['category'] ?? null,
                'adopted_on' => $validated['adopted_on'] ?? null,
                'transmitted_on' => $validated['transmitted_on'] ?? null,
                'transmitted_to' => $validated['transmitted_to'] ?? null,
            ];

            if ($kind === LegislationKind::Ordinance) {
                $record = Ordinance::query()->create($this->ordinanceAttributes($document->getKey(), $actor, $fields));
            } else {
                $record = Resolution::query()->create($this->resolutionAttributes($document->getKey(), $actor, $fields));
            }

            $this->signedCopies->storeFromPath($record, $actor, $sourcePath, $safeName);

            $this->audit->record(
                event: 'legislation.import.single',
                category: 'legislation',
                auditable: $record,
                actor: $actor,
                new: [
                    'number' => $number,
                    'series_year' => $year,
                    'document_id' => $document->getKey(),
                ],
                message: 'Single historical legislative record uploaded.',
            );

            return $record;
        });
    }

    public function queueCommit(LegislationImportBatch $batch, User $actor): LegislationImportBatch
    {
        if ($batch->isCommitted()) {
            throw new InvalidArgumentException('This import has already been committed.');
        }

        if ($batch->isRunning()) {
            throw new InvalidArgumentException('This import is already running.');
        }

        $preview = $this->preview($batch);
        $total = count($preview->matched);

        $batch->forceFill([
            'status' => 'queued',
            'committed_by' => $actor->getKey(),
            'preview' => $preview->toArray(),
            'total_count' => $total,
            'processed_count' => 0,
            'created_count' => 0,
            'failed_count' => 0,
            'error_message' => null,
            'started_at' => null,
            'finished_at' => null,
        ])->save();

        CommitLegislationImportJob::dispatch($batch->getKey(), $actor->getKey());

        return $batch->refresh();
    }

    /**
     * @return array{created: int, skipped: int, failed: list<array<string, mixed>>}
     */
    public function commit(LegislationImportBatch $batch, User $actor): array
    {
        if ($batch->isCommitted()) {
            throw new InvalidArgumentException('This import has already been committed.');
        }

        $preview = $this->preview($batch);
        $total = count($preview->matched);

        $batch->forceFill([
            'status' => 'processing',
            'committed_by' => $actor->getKey(),
            'total_count' => $total,
            'processed_count' => 0,
            'created_count' => 0,
            'failed_count' => 0,
            'error_message' => null,
            'started_at' => now(),
            'finished_at' => null,
        ])->save();

        $created = 0;
        $processed = 0;
        $failed = [];

        try {
            $extracted = $this->zip->extract(
                Storage::disk($batch->disk)->path($batch->zip_path),
                $batch->disk,
                'legislation-imports/'.$batch->getKey().'/extracted',
            );

            foreach ($preview->matched as $pair) {
                $entry = (string) $pair['entry'];
                $relative = $extracted[$entry] ?? null;

                if ($relative === null) {
                    $failed[] = [
                        'number' => $pair['number'],
                        'reason' => 'missing_file',
                    ];
                } else {
                    try {
                        DB::transaction(function () use ($batch, $actor, $pair, $relative): void {
                            $this->commitPair($batch, $actor, $pair, $relative);
                        });
                        $created++;
                    } catch (\Throwable $exception) {
                        $failed[] = [
                            'number' => $pair['number'],
                            'reason' => 'commit_failed',
                            'message' => $exception->getMessage(),
                        ];
                    }
                }

                $processed++;

                $batch->forceFill([
                    'processed_count' => $processed,
                    'created_count' => $created,
                    'failed_count' => count($failed),
                ])->save();
            }
        } catch (\Throwable $fatal) {
            $batch->forceFill([
                'status' => 'failed',
                'error_message' => $fatal->getMessage(),
                'finished_at' => now(),
            ])->save();

            throw $fatal;
        }

        $result = [
            'created' => $created,
            'skipped' => count($preview->duplicates) + count($preview->unmatchedRows) + count($preview->invalid),
            'failed' => $failed,
            'counts' => $preview->toArray()['counts'],
        ];

        $batch->forceFill([
            'status' => 'committed',
            'committed_at' => now(),
            'finished_at' => now(),
            'preview' => $preview->toArray(),
            'result' => $result,
        ])->save();

        $this->audit->record(
            event: 'legislation.import.commit',
            category: 'legislation',
            auditable: $batch,
            actor: $actor,
            new: [
                'created' => $created,
                'failed' => count($failed),
            ],
            message: 'Historical legislation import committed.',
        );

        return $result;
    }

    /**
     * @return list<string>
     */
    public function templateHeaders(LegislationKind $kind): array
    {
        return match ($kind) {
            LegislationKind::Ordinance => [
                'ordinance_number',
                'series_year',
                'title',
                'status',
                'author',
                'co_authors',
                'purpose',
                'enacted_on',
                'effectivity_date',
                'approving_authority',
            ],
            LegislationKind::Resolution => [
                'resolution_number',
                'series_year',
                'title',
                'status',
                'author',
                'co_authors',
                'purpose',
                'category',
                'adopted_on',
                'effectivity_date',
                'transmitted_on',
                'transmitted_to',
            ],
        };
    }

    public function templateCsv(LegislationKind $kind): string
    {
        $headers = $this->templateHeaders($kind);
        $example = match ($kind) {
            LegislationKind::Ordinance => [
                '012',
                '2019',
                'Provincial Scholarship Ordinance',
                'enacted',
                'Hon. Maria Santos',
                'Hon. Pedro Reyes; Hon. Elena Cruz',
                '',
                '2019-03-12',
                '',
                '',
            ],
            LegislationKind::Resolution => [
                '045',
                '2020',
                'Commendation Resolution',
                'adopted',
                'Hon. Maria Santos',
                'Hon. Pedro Reyes; Hon. Elena Cruz',
                '',
                '',
                '2020-06-01',
                '',
                '',
                '',
            ],
        };

        return $this->toCsv([$headers, $example]);
    }

    /**
     * @param  array<string, mixed>  $pair
     */
    private function commitPair(LegislationImportBatch $batch, User $actor, array $pair, string $relativePath): void
    {
        $absolutePath = Storage::disk($batch->disk)->path($relativePath);
        $kind = $batch->kind;
        $fields = $pair['fields'];
        $safeName = sprintf('%s-%d-%d.pdf', $kind->value, $pair['series_year'], $this->sequenceFromKey((string) $pair['key']));
        $upload = new UploadedFile($absolutePath, $safeName, 'application/pdf', UPLOAD_ERR_OK, true);
        $author = is_string($fields['author'] ?? null) ? $fields['author'] : null;
        $coAuthors = $this->normalizeCoAuthors(
            is_array($fields['co_authors'] ?? null) ? $fields['co_authors'] : [],
        );

        $document = $this->versions->createBackfile(
            $actor,
            [
                'title' => (string) $fields['title'],
                'document_type' => $kind->documentType()->value,
                'confidentiality' => Confidentiality::Internal->value,
                'abstract' => $fields['purpose'] ?? null,
                'external_author' => $author,
                'co_authors' => $coAuthors,
                'reference_year' => (int) $pair['series_year'],
            ],
            $upload,
            sprintf('Imported historical record (%s).', $pair['filename']),
        );

        if ($kind === LegislationKind::Ordinance) {
            $record = Ordinance::query()->create($this->ordinanceAttributes($document->getKey(), $actor, $fields));
        } else {
            $record = Resolution::query()->create($this->resolutionAttributes($document->getKey(), $actor, $fields));
        }

        $this->signedCopies->storeFromPath($record, $actor, $absolutePath, $safeName);

        $this->audit->record(
            event: 'legislation.import.record',
            category: 'legislation',
            auditable: $record,
            actor: $actor,
            new: [
                'number' => $pair['number'],
                'filename' => $pair['filename'],
                'document_id' => $document->getKey(),
            ],
            message: 'Historical legislative record imported.',
        );
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function ordinanceAttributes(string $documentId, User $actor, array $fields): array
    {
        return [
            'document_id' => $documentId,
            'ordinance_number' => $fields['ordinance_number'],
            'series_year' => (int) $fields['series_year'],
            'title' => $fields['title'],
            'purpose' => $fields['purpose'] ?? null,
            'status' => $fields['status'],
            'enacted_on' => $fields['enacted_on'] ?? null,
            'approving_authority' => $fields['approving_authority'] ?? null,
            'effectivity_date' => $fields['effectivity_date'] ?? null,
            'imported_at' => now(),
            'imported_by' => $actor->getKey(),
        ];
    }

    /**
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private function resolutionAttributes(string $documentId, User $actor, array $fields): array
    {
        return [
            'document_id' => $documentId,
            'resolution_number' => $fields['resolution_number'],
            'series_year' => (int) $fields['series_year'],
            'title' => $fields['title'],
            'purpose' => $fields['purpose'] ?? null,
            'category' => $fields['category'] ?? null,
            'status' => $fields['status'],
            'adopted_on' => $fields['adopted_on'] ?? null,
            'effectivity_date' => $fields['effectivity_date'] ?? null,
            'transmitted_on' => $fields['transmitted_on'] ?? null,
            'transmitted_to' => $fields['transmitted_to'] ?? null,
            'imported_at' => now(),
            'imported_by' => $actor->getKey(),
        ];
    }

    /**
     * @param  array<mixed>  $raw
     * @return list<string>
     */
    private function normalizeCoAuthors(array $raw): array
    {
        $seen = [];
        $names = [];

        foreach ($raw as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            $trimmed = trim($entry);

            if ($trimmed === '') {
                continue;
            }

            $lower = mb_strtolower($trimmed);

            if (isset($seen[$lower])) {
                continue;
            }

            $seen[$lower] = true;
            $names[] = $trimmed;
        }

        return $names;
    }

    private function sequenceFromKey(string $key): int
    {
        $parts = explode(':', $key);

        return (int) ($parts[2] ?? 0);
    }

    /**
     * @param  list<list<string>>  $rows
     */
    private function toCsv(array $rows): string
    {
        $handle = fopen('php://temp', 'r+b');

        if ($handle === false) {
            return '';
        }

        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }

        rewind($handle);
        $csv = stream_get_contents($handle) ?: '';
        fclose($handle);

        return $csv;
    }
}
