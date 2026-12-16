<?php

namespace App\Http\Controllers;

use App\Enums\LegislationKind;
use App\Http\Requests\Legislation\StoreLegislationImportRequest;
use App\Http\Requests\Legislation\StoreSingleHistoricalLegislationRequest;
use App\Http\Requests\Legislation\UpdateLegislationImportBatchRequest;
use App\Models\LegislationImportBatch;
use App\Models\Ordinance;
use App\Models\Resolution;
use App\Services\Legislation\LegislationAuthorSuggestionService;
use App\Services\Legislation\LegislationImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use InvalidArgumentException;

class LegislationImportController extends Controller
{
    public function __construct(
        private readonly LegislationImportService $imports,
        private readonly LegislationAuthorSuggestionService $authors,
    ) {}

    public function createOrdinance(): InertiaResponse
    {
        return $this->create(LegislationKind::Ordinance);
    }

    public function createResolution(): InertiaResponse
    {
        return $this->create(LegislationKind::Resolution);
    }

    public function templateOrdinance(): Response
    {
        $this->authorize('create', Ordinance::class);

        return $this->template(LegislationKind::Ordinance);
    }

    public function templateResolution(): Response
    {
        $this->authorize('create', Resolution::class);

        return $this->template(LegislationKind::Resolution);
    }

    public function storeOrdinance(StoreLegislationImportRequest $request): RedirectResponse
    {
        return $this->store($request, LegislationKind::Ordinance);
    }

    public function storeResolution(StoreLegislationImportRequest $request): RedirectResponse
    {
        return $this->store($request, LegislationKind::Resolution);
    }

    public function storeSingleOrdinance(StoreSingleHistoricalLegislationRequest $request): RedirectResponse
    {
        return $this->storeSingle($request, LegislationKind::Ordinance);
    }

    public function storeSingleResolution(StoreSingleHistoricalLegislationRequest $request): RedirectResponse
    {
        return $this->storeSingle($request, LegislationKind::Resolution);
    }

    public function showOrdinance(LegislationImportBatch $batch): InertiaResponse
    {
        return $this->show($batch, LegislationKind::Ordinance);
    }

    public function showResolution(LegislationImportBatch $batch): InertiaResponse
    {
        return $this->show($batch, LegislationKind::Resolution);
    }

    public function statusOrdinance(LegislationImportBatch $batch): JsonResponse
    {
        return $this->status($batch, LegislationKind::Ordinance);
    }

    public function statusResolution(LegislationImportBatch $batch): JsonResponse
    {
        return $this->status($batch, LegislationKind::Resolution);
    }

    public function updateOrdinance(UpdateLegislationImportBatchRequest $request, LegislationImportBatch $batch): RedirectResponse
    {
        return $this->updateBatch($request, $batch, LegislationKind::Ordinance);
    }

    public function updateResolution(UpdateLegislationImportBatchRequest $request, LegislationImportBatch $batch): RedirectResponse
    {
        return $this->updateBatch($request, $batch, LegislationKind::Resolution);
    }

    public function commitOrdinance(Request $request, LegislationImportBatch $batch): RedirectResponse
    {
        return $this->commit($request, $batch, LegislationKind::Ordinance);
    }

    public function commitResolution(Request $request, LegislationImportBatch $batch): RedirectResponse
    {
        return $this->commit($request, $batch, LegislationKind::Resolution);
    }

    private function create(LegislationKind $kind): InertiaResponse
    {
        $this->authorizeCreate($kind);

        return Inertia::render('Legislation/Import', [
            'kind' => $kind->value,
            'batch' => null,
            'preview' => null,
            'result' => null,
            'recentBatches' => $this->recentBatches($kind),
            'authorSuggestions' => $this->authors->suggestions(),
            ...$this->importLimits(),
            'templateUrl' => $kind === LegislationKind::Ordinance
                ? route('ordinances.import.template')
                : route('resolutions.import.template'),
            'storeUrl' => $kind === LegislationKind::Ordinance
                ? route('ordinances.import.store')
                : route('resolutions.import.store'),
            'singleStoreUrl' => $kind === LegislationKind::Ordinance
                ? route('ordinances.import.single')
                : route('resolutions.import.single'),
            'indexUrl' => $kind === LegislationKind::Ordinance
                ? route('ordinances.index')
                : route('resolutions.index'),
        ]);
    }

    private function store(StoreLegislationImportRequest $request, LegislationKind $kind): RedirectResponse
    {
        $this->authorizeCreate($kind);

        $csv = $request->file('csv');
        $zip = $request->file('zip');

        abort_unless($csv !== null && $zip !== null, Response::HTTP_UNPROCESSABLE_ENTITY);

        $batch = $this->imports->start($this->requireUser($request), $kind, $csv, $zip);

        $show = $kind === LegislationKind::Ordinance
            ? route('ordinances.import.show', $batch)
            : route('resolutions.import.show', $batch);

        return redirect()->to($show);
    }

    private function storeSingle(StoreSingleHistoricalLegislationRequest $request, LegislationKind $kind): RedirectResponse
    {
        $this->authorizeCreate($kind);

        $pdf = $request->file('file');

        abort_unless($pdf !== null, Response::HTTP_UNPROCESSABLE_ENTITY);

        $record = $this->imports->importSingle(
            $this->requireUser($request),
            $kind,
            $request->validated(),
            $pdf,
        );

        $destination = $kind === LegislationKind::Ordinance
            ? route('ordinances.show', $record)
            : route('resolutions.show', $record);

        $flash = $kind === LegislationKind::Ordinance
            ? 'legislation.ordinance_created'
            : 'legislation.resolution_created';

        return redirect()
            ->to($destination)
            ->with('success', $flash);
    }

    private function show(LegislationImportBatch $batch, LegislationKind $kind): InertiaResponse
    {
        $this->authorizeCreate($kind);
        $this->assertKind($batch, $kind);

        $preview = is_array($batch->preview) ? $batch->preview : $this->imports->preview($batch)->toArray();

        return Inertia::render('Legislation/Import', [
            'kind' => $kind->value,
            'batch' => $this->batchPayload($batch),
            'preview' => $preview,
            'result' => $batch->result,
            'recentBatches' => $this->recentBatches($kind),
            'authorSuggestions' => $this->authors->suggestions(),
            ...$this->importLimits(),
            'templateUrl' => $kind === LegislationKind::Ordinance
                ? route('ordinances.import.template')
                : route('resolutions.import.template'),
            'storeUrl' => $kind === LegislationKind::Ordinance
                ? route('ordinances.import.store')
                : route('resolutions.import.store'),
            'singleStoreUrl' => $kind === LegislationKind::Ordinance
                ? route('ordinances.import.single')
                : route('resolutions.import.single'),
            'statusUrl' => $kind === LegislationKind::Ordinance
                ? route('ordinances.import.status', $batch)
                : route('resolutions.import.status', $batch),
            'updateUrl' => $kind === LegislationKind::Ordinance
                ? route('ordinances.import.update', $batch)
                : route('resolutions.import.update', $batch),
            'commitUrl' => $kind === LegislationKind::Ordinance
                ? route('ordinances.import.commit', $batch)
                : route('resolutions.import.commit', $batch),
            'indexUrl' => $kind === LegislationKind::Ordinance
                ? route('ordinances.index')
                : route('resolutions.index'),
        ]);
    }

    private function status(LegislationImportBatch $batch, LegislationKind $kind): JsonResponse
    {
        $this->authorizeCreate($kind);
        $this->assertKind($batch, $kind);

        return response()->json([
            ...$this->batchPayload($batch),
            'result' => $batch->result,
        ]);
    }

    private function updateBatch(
        UpdateLegislationImportBatchRequest $request,
        LegislationImportBatch $batch,
        LegislationKind $kind,
    ): RedirectResponse {
        $this->authorizeCreate($kind);
        $this->assertKind($batch, $kind);

        $validated = $request->validated();

        try {
            $this->imports->updateOverrides(
                $batch,
                $this->requireUser($request),
                (int) $validated['line'],
                is_array($validated['fields'] ?? null) ? $validated['fields'] : [],
                isset($validated['paired_entry']) && is_string($validated['paired_entry']) ? $validated['paired_entry'] : null,
                (bool) ($validated['update_pairing'] ?? false),
            );
        } catch (InvalidArgumentException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }

        $show = $kind === LegislationKind::Ordinance
            ? route('ordinances.import.show', $batch)
            : route('resolutions.import.show', $batch);

        return redirect()->to($show);
    }

    private function commit(Request $request, LegislationImportBatch $batch, LegislationKind $kind): RedirectResponse
    {
        $this->authorizeCreate($kind);
        $this->assertKind($batch, $kind);

        try {
            $batch = $this->imports->queueCommit($batch, $this->requireUser($request));
        } catch (InvalidArgumentException $exception) {
            return redirect()
                ->back()
                ->with('error', $exception->getMessage());
        }

        $show = $kind === LegislationKind::Ordinance
            ? route('ordinances.import.show', $batch)
            : route('resolutions.import.show', $batch);

        $flash = $batch->isCommitted()
            ? 'legislation.import_committed'
            : 'legislation.import_queued';

        return redirect()
            ->to($show)
            ->with('success', $flash);
    }

    private function template(LegislationKind $kind): Response
    {
        $filename = $kind->value.'-import-template.csv';
        $csv = $this->imports->templateCsv($kind);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$filename.'"',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function batchPayload(LegislationImportBatch $batch): array
    {
        return [
            'id' => $batch->getKey(),
            'status' => $batch->status,
            'csv_filename' => $batch->csv_filename,
            'zip_filename' => $batch->zip_filename,
            'total_count' => $batch->total_count,
            'processed_count' => $batch->processed_count,
            'created_count' => $batch->created_count,
            'failed_count' => $batch->failed_count,
            'progress_percent' => $batch->progressPercent(),
            'error_message' => $batch->error_message,
            'started_at' => $batch->started_at?->toIso8601String(),
            'finished_at' => $batch->finished_at?->toIso8601String(),
            'committed_at' => $batch->committed_at?->toIso8601String(),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function recentBatches(LegislationKind $kind): array
    {
        $showRoute = $kind === LegislationKind::Ordinance
            ? 'ordinances.import.show'
            : 'resolutions.import.show';

        return array_values(
            LegislationImportBatch::query()
                ->where('kind', $kind->value)
                ->latest()
                ->limit(5)
                ->get()
                ->map(fn (LegislationImportBatch $item): array => [
                    'id' => $item->getKey(),
                    'status' => $item->status,
                    'csv_filename' => $item->csv_filename,
                    'zip_filename' => $item->zip_filename,
                    'total_count' => $item->total_count,
                    'processed_count' => $item->processed_count,
                    'created_count' => $item->created_count,
                    'failed_count' => $item->failed_count,
                    'progress_percent' => $item->progressPercent(),
                    'created_at' => $item->created_at?->toIso8601String(),
                    'show_url' => route($showRoute, $item),
                ])
                ->all(),
        );
    }

    /**
     * @return array{maxCsvKb: int, maxZipKb: int, maxPdfKb: int}
     */
    private function importLimits(): array
    {
        return [
            'maxCsvKb' => (int) config('sentria.legislation.import_csv_max_kb', 2048),
            'maxZipKb' => (int) config('sentria.legislation.import_zip_max_kb', 204800),
            'maxPdfKb' => (int) config('sentria.documents.max_upload_size_kb', 51200),
        ];
    }

    private function authorizeCreate(LegislationKind $kind): void
    {
        $this->authorize('create', $kind === LegislationKind::Ordinance ? Ordinance::class : Resolution::class);
    }

    private function assertKind(LegislationImportBatch $batch, LegislationKind $kind): void
    {
        abort_unless($batch->kind === $kind, 404);
    }
}
