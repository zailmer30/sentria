<?php

namespace App\Http\Controllers;

use App\Contracts\AI\MinutesGenerationService;
use App\Http\Requests\Minutes\ConfirmMinutesSuggestionRequest;
use App\Http\Requests\Minutes\StoreMinutesRequest;
use App\Http\Requests\Minutes\UpdateMinutesRequest;
use App\Models\AgendaItem;
use App\Models\LegislativeSession;
use App\Models\Minutes;
use App\Models\Transcript;
use App\Models\User;
use App\Services\AI\AgendaTranscriptSlicer;
use App\Services\AI\LegislativeMinutesGenerator;
use App\Services\Audit\AuditLogger;
use App\Services\Minutes\MinutesPdf;
use App\Services\Sessions\TranscriptService;
use App\Services\Workflow\GuardedStateTransition;
use App\States\Minutes\AiDraft;
use App\States\Minutes\Approval;
use App\States\Minutes\Archive;
use App\States\Minutes\Edit;
use App\States\Minutes\FinalMinutes;
use App\States\Minutes\Review;
use App\States\Minutes\SecretariatReview;
use App\States\Minutes\SessionCompleted;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

class MinutesController extends Controller
{
    public function __construct(
        private readonly AuditLogger $audit,
        private readonly GuardedStateTransition $transitions,
        private readonly MinutesGenerationService $generator,
        private readonly LegislativeMinutesGenerator $agendaGenerator,
        private readonly MinutesPdf $pdfs,
        private readonly TranscriptService $transcripts,
        private readonly AgendaTranscriptSlicer $transcriptSlicer,
    ) {}

    public function index(Request $request): Response
    {
        $this->authorize('viewAny', Minutes::class);

        $query = Minutes::query()->with(['session', 'preparer']);

        $this->applyIndexFilters($query, $request);

        $query->latest('updated_at');

        $summary = $this->summarizeIndex($query);

        $minutes = $query->paginate(20)->withQueryString();

        return Inertia::render('Minutes/Index', [
            'minutes' => $minutes->through(fn (Minutes $record): array => $this->summary($record)),
            'summary' => $summary,
            'filters' => [
                'search' => $request->string('search')->toString() ?: null,
                'phase' => $request->string('phase')->toString() ?: null,
            ],
            'can' => [
                'create' => $request->user()?->can('create', Minutes::class) ?? false,
            ],
        ]);
    }

    public function show(Request $request, Minutes $minute): Response
    {
        $this->authorize('view', $minute);
        $minute->load(['session', 'preparer', 'reviewer', 'approver']);
        $user = $this->requireUser($request);
        $workspace = $this->transcriptWorkspaceProps($minute, $user);

        return Inertia::render('Minutes/Show', [
            'minutes' => $this->detail($minute),
            'can' => $this->abilities($minute, $workspace['_transcript']),
            ...$workspace['props'],
        ]);
    }

    public function pdf(Request $request, Minutes $minute): HttpResponse
    {
        $this->authorize('view', $minute);
        abort_unless(trim((string) $minute->content) !== '', 404);

        $this->audit->record(
            event: 'minutes.download',
            category: 'minutes',
            auditable: $minute,
            actor: $this->requireUser($request),
            message: 'Minutes PDF downloaded.',
        );

        return $this->pdfs->download($minute);
    }

    public function create(Request $request): Response
    {
        $this->authorize('create', Minutes::class);

        $sessions = LegislativeSession::query()
            ->whereDoesntHave('minutes')
            ->latest('scheduled_start_at')
            ->limit(50)
            ->get(['id', 'session_number', 'title']);

        return Inertia::render('Minutes/Create', [
            'sessions' => $sessions->map(fn (LegislativeSession $s): array => [
                'id' => $s->getKey(),
                'session_number' => $s->session_number,
                'title' => $s->title,
            ])->values()->all(),
        ]);
    }

    public function store(StoreMinutesRequest $request): RedirectResponse
    {
        $actor = $this->requireUser($request);

        $minutes = Minutes::query()->create([
            'session_id' => $request->validated('session_id'),
            'status' => SessionCompleted::$name,
            'content' => $request->validated('content'),
            'prepared_by' => $actor->getKey(),
        ]);

        $this->audit->record(
            event: 'minutes.created',
            category: 'session',
            auditable: $minutes,
            actor: $actor,
            new: ['status' => SessionCompleted::$name],
            message: 'Minutes record created manually.',
        );

        return redirect()
            ->route('minutes.show', $minutes)
            ->with('success', 'minutes.created');
    }

    public function edit(Request $request, Minutes $minute): Response
    {
        $this->authorize('update', $minute);
        $minute->load(['session', 'preparer', 'reviewer', 'approver']);
        $user = $this->requireUser($request);
        $workspace = $this->transcriptWorkspaceProps($minute, $user);

        return Inertia::render('Minutes/Edit', [
            'minutes' => $this->detail($minute),
            'can' => $this->abilities($minute, $workspace['_transcript']),
            ...$workspace['props'],
        ]);
    }

    public function update(UpdateMinutesRequest $request, Minutes $minute): RedirectResponse
    {
        $actor = $this->requireUser($request);

        if ($minute->status instanceof SecretariatReview || $minute->status instanceof AiDraft) {
            $this->transitions->transition($minute, Edit::class, $actor);
            $minute->refresh();
        }

        $minute->update([
            ...$request->validated(),
            'revision' => $minute->revision + 1,
        ]);

        $this->audit->record(
            event: 'minutes.updated',
            category: 'session',
            auditable: $minute,
            actor: $actor,
            new: ['revision' => $minute->revision],
            message: 'Minutes content edited.',
        );

        return redirect()
            ->route('minutes.show', $minute)
            ->with('success', 'minutes.updated');
    }

    public function generateDraft(Request $request, Minutes $minute): RedirectResponse
    {
        $this->authorize('generateDraft', $minute);

        $minute->load('session');
        $session = $minute->session;
        abort_unless($session !== null, 404);

        try {
            $this->generator->draftFromSession($this->requireUser($request), $session);
        } catch (InvalidArgumentException $exception) {
            return back()->with('error', $exception->getMessage());
        }

        return back()->with('success', 'minutes.draft_generated');
    }

    public function acceptDraft(Request $request, Minutes $minute): RedirectResponse
    {
        $this->authorize('update', $minute);

        if ($minute->status instanceof AiDraft) {
            $this->transitions->transition($minute, SecretariatReview::class, $this->requireUser($request));
        }

        return back()->with('success', 'minutes.draft_accepted');
    }

    public function review(Request $request, Minutes $minute): RedirectResponse
    {
        $this->authorize('review', $minute);
        $actor = $this->requireUser($request);

        if ($minute->status instanceof Edit || $minute->status instanceof SecretariatReview) {
            $this->transitions->transition($minute, Review::class, $actor);
        }

        $minute->update([
            'reviewed_by' => $actor->getKey(),
            'reviewed_at' => now(),
        ]);

        $this->audit->record(
            event: 'minutes.reviewed',
            category: 'session',
            auditable: $minute,
            actor: $actor,
            new: ['status' => Review::$name],
            message: 'Minutes marked as reviewed.',
        );

        return back()->with('success', 'minutes.reviewed');
    }

    public function approve(Request $request, Minutes $minute): RedirectResponse
    {
        $this->authorize('approve', $minute);
        $actor = $this->requireUser($request);

        $this->transitions->transition($minute, Approval::class, $actor);

        $minute->update([
            'approved_by' => $actor->getKey(),
            'approved_at' => now(),
        ]);

        $this->audit->record(
            event: 'minutes.approved',
            category: 'session',
            auditable: $minute,
            actor: $actor,
            new: ['status' => Approval::$name],
            message: 'Minutes approved for finalization.',
        );

        return back()->with('success', 'minutes.approved');
    }

    public function finalize(Request $request, Minutes $minute): RedirectResponse
    {
        $this->authorize('finalize', $minute);
        $actor = $this->requireUser($request);

        $this->transitions->transition($minute, FinalMinutes::class, $actor);

        $minute->update([
            'approved_by' => $minute->approved_by ?? $actor->getKey(),
            'approved_at' => $minute->approved_at ?? now(),
            'finalized_at' => now(),
        ]);

        $this->audit->record(
            event: 'minutes.finalized',
            category: 'session',
            auditable: $minute,
            actor: $actor,
            new: ['status' => FinalMinutes::$name],
            message: 'Minutes finalized as official record.',
        );

        return back()->with('success', 'minutes.finalized');
    }

    public function archive(Request $request, Minutes $minute): RedirectResponse
    {
        $this->authorize('archive', $minute);
        $actor = $this->requireUser($request);

        $this->transitions->transition($minute, Archive::class, $actor);

        $minute->update(['archived_at' => now()]);

        $this->audit->record(
            event: 'minutes.archived',
            category: 'session',
            auditable: $minute,
            actor: $actor,
            new: ['status' => Archive::$name],
            message: 'Minutes archived.',
        );

        return back()->with('success', 'minutes.archived');
    }

    public function confirmSuggestion(ConfirmMinutesSuggestionRequest $request, Minutes $minute): RedirectResponse
    {
        $this->authorize('update', $minute);

        /** @var array<string, mixed> $metadata */
        $metadata = is_array($minute->ai_metadata) ? $minute->ai_metadata : [];
        $suggestionId = $request->validated('suggestion_id');
        $type = $request->validated('type');

        if ($type === 'motion') {
            /** @var list<array<string, mixed>> $suggestions */
            $suggestions = is_array($metadata['suggestions'] ?? null) ? $metadata['suggestions'] : [];

            foreach ($suggestions as $index => $item) {
                if (($item['id'] ?? null) === $suggestionId) {
                    $suggestions[$index]['confirmed'] = true;
                    $note = "\n\n[Confirmed AI Suggested Motion] ".$item['text'];
                    $minute->update(['content' => trim((string) $minute->content).$note]);
                }
            }

            $metadata['suggestions'] = $suggestions;
        } else {
            /** @var list<array<string, mixed>> $actionItems */
            $actionItems = is_array($metadata['action_items'] ?? null) ? $metadata['action_items'] : [];

            foreach ($actionItems as $index => $item) {
                if (($item['id'] ?? null) === $suggestionId) {
                    $actionItems[$index]['confirmed'] = true;
                    $note = "\n\n[Confirmed AI Action Item] ".$item['text'];
                    $minute->update(['content' => trim((string) $minute->content).$note]);
                }
            }

            $metadata['action_items'] = $actionItems;
        }

        $minute->update(['ai_metadata' => $metadata]);

        return back()->with('success', 'minutes.suggestion_confirmed');
    }

    public function regenerateAgendaSummary(
        Request $request,
        Minutes $minute,
        AgendaItem $agendaItem,
    ): RedirectResponse|JsonResponse {
        $this->authorize('update', $minute);
        $minute->loadMissing('session');
        $session = $minute->session;

        abort_unless($session instanceof LegislativeSession && $agendaItem->session_id === $session->getKey(), 404);

        try {
            $result = $this->agendaGenerator->regenerateAgendaSummary(
                $this->requireUser($request),
                $minute,
                $agendaItem,
            );
        } catch (InvalidArgumentException $exception) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $exception->getMessage()], 422);
            }

            return back()->with('error', $exception->getMessage());
        }

        $messageKey = match ($result['status']) {
            'updated' => 'minutes.agenda_summary_updated',
            'not_found' => 'minutes.agenda_section_not_found',
            default => match ($result['reason']) {
                'no_speech' => 'minutes.agenda_summary_no_speech',
                'chat_unavailable' => 'minutes.agenda_summary_unavailable',
                'chat_failed' => 'minutes.agenda_summary_failed',
                default => 'minutes.agenda_summary_insufficient',
            },
        };

        if ($request->expectsJson()) {
            return response()->json([
                'status' => $result['status'],
                'reason' => $result['reason'],
                'summary' => $result['summary'],
                'message_key' => $messageKey,
                'minutes' => $this->detail($result['minutes']),
            ], $result['status'] === 'updated' ? 200 : 422);
        }

        return $result['status'] === 'updated'
            ? back()->with('success', $messageKey)
            : back()->with('error', $messageKey);
    }

    /**
     * @return array<string, mixed>
     */
    private function summary(Minutes $minutes): array
    {
        return [
            'id' => $minutes->getKey(),
            'status' => $minutes->status->getValue(),
            'status_label' => $minutes->status->label(),
            'revision' => $minutes->revision,
            'session' => $minutes->session ? [
                'id' => $minutes->session->getKey(),
                'session_number' => $minutes->session->session_number,
                'title' => $minutes->session->title,
            ] : null,
            'preparer' => $minutes->preparer?->display_name,
            'updated_at' => $minutes->updated_at?->toIso8601String(),
        ];
    }

    /**
     * @param  Builder<Minutes>  $query
     */
    private function applyIndexFilters(Builder $query, Request $request): void
    {
        if ($request->filled('search')) {
            $term = '%'.$request->string('search')->toString().'%';
            $query->where(function (Builder $inner) use ($term): void {
                $inner->whereHas('session', function (Builder $session) use ($term): void {
                    $session->where('title', 'ilike', $term)
                        ->orWhere('session_number', 'ilike', $term);
                });
            });
        }

        $phase = $request->string('phase')->toString();

        match ($phase) {
            'drafting' => $query->whereIn('status', [
                SessionCompleted::$name,
                AiDraft::$name,
                SecretariatReview::$name,
                Edit::$name,
            ]),
            'review' => $query->whereIn('status', [Review::$name, Approval::$name]),
            'final' => $query->whereIn('status', [FinalMinutes::$name, Archive::$name]),
            default => null,
        };
    }

    /**
     * @param  Builder<Minutes>  $query
     * @return array{matching: int, drafting: int, review: int, final: int}
     */
    private function summarizeIndex(Builder $query): array
    {
        return [
            'matching' => (clone $query)->toBase()->getCountForPagination(),
            'drafting' => (clone $query)->whereIn('status', [
                SessionCompleted::$name,
                AiDraft::$name,
                SecretariatReview::$name,
                Edit::$name,
            ])->count(),
            'review' => (clone $query)->whereIn('status', [Review::$name, Approval::$name])->count(),
            'final' => (clone $query)->whereIn('status', [FinalMinutes::$name, Archive::$name])->count(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detail(Minutes $minutes): array
    {
        $metadata = $minutes->ai_metadata ?? [];

        return [
            ...$this->summary($minutes),
            'content' => $minutes->content,
            'content_html' => $minutes->content_html,
            'ai_draft' => $minutes->ai_draft,
            'ai_banner' => ($metadata['banner'] ?? null) ?: LegislativeMinutesGenerator::DRAFT_BANNER,
            'ai_metadata' => $metadata,
            'preparer' => $minutes->preparer?->display_name,
            'reviewer' => $minutes->reviewer?->display_name,
            'approver' => $minutes->approver?->display_name,
            'reviewed_at' => $minutes->reviewed_at?->toIso8601String(),
            'finalized_at' => $minutes->finalized_at?->toIso8601String(),
            'archived_at' => $minutes->archived_at?->toIso8601String(),
            'has_ai_draft' => $minutes->ai_draft !== null,
            'is_ai_draft_status' => $minutes->status instanceof AiDraft,
            'allows_draft_generation' => $minutes->allowsDraftGeneration(),
        ];
    }

    /**
     * @return array{
     *     _transcript: Transcript|null,
     *     props: array{
     *         transcript: array<string, mixed>|null,
     *         agenda_items: list<array<string, mixed>>,
     *         segment_agenda_map: array<int, string|null>,
     *         agenda_edit_timestamps: array<string, string>,
     *         speaker_options: array{
     *             members: list<array{id: string, display_name: string, role: string|null}>,
     *             guests: list<array{id: string, name: string, organization: string|null}>
     *         }
     *     }
     * }
     */
    private function transcriptWorkspaceProps(Minutes $minute, ?User $user): array
    {
        $session = $minute->session;

        if (! $session instanceof LegislativeSession) {
            return [
                '_transcript' => null,
                'props' => [
                    'transcript' => null,
                    'agenda_items' => [],
                    'segment_agenda_map' => [],
                    'agenda_edit_timestamps' => [],
                    'speaker_options' => ['members' => [], 'guests' => []],
                ],
            ];
        }

        $session->loadMissing([
            'agendaItems',
            'attendance.user',
            'presidingOfficer',
            'secretary',
            'guests',
        ]);

        $transcript = $this->transcripts->preferredForMinutes($session);
        $canViewTranscript = $transcript instanceof Transcript
            ? ($user?->can('view', $transcript) ?? false)
            : ($user?->can('viewTranscript', $session) ?? false);
        $canCorrectTranscript = $transcript instanceof Transcript
            && ($user?->can('correct', $transcript) ?? false);

        return [
            '_transcript' => $transcript,
            'props' => [
                'transcript' => $canViewTranscript && $transcript instanceof Transcript
                    ? $this->transcripts->serializeForUi($transcript, $user)
                    : null,
                'agenda_items' => array_values($session->agendaItems->map(static fn (AgendaItem $item): array => [
                    'id' => (string) $item->getKey(),
                    'item_number' => $item->item_number,
                    'title' => $item->title,
                    'category' => $item->category,
                    'status' => $item->status,
                    'started_at' => $item->started_at instanceof Carbon ? $item->started_at->toIso8601String() : null,
                    'completed_at' => $item->completed_at instanceof Carbon ? $item->completed_at->toIso8601String() : null,
                ])->all()),
                'segment_agenda_map' => $canViewTranscript && $transcript instanceof Transcript
                    ? $this->transcriptSlicer->resolveSegmentAgendaMap($session, $transcript)
                    : [],
                'agenda_edit_timestamps' => $canViewTranscript && $transcript instanceof Transcript
                    ? $this->transcriptSlicer->latestEditTimestampsByItem($session, $transcript)
                    : [],
                'speaker_options' => $canCorrectTranscript
                    ? $this->transcripts->speakerOptionsForSession($session)
                    : ['members' => [], 'guests' => []],
            ],
        ];
    }

    /**
     * @return array<string, bool>
     */
    private function abilities(Minutes $minutes, ?Transcript $transcript = null): array
    {
        $user = request()->user();
        $session = $minutes->session;
        $mayGenerate = $user?->can('generateDraft', $minutes) ?? false;
        $locked = $mayGenerate
            && ! $minutes->allowsDraftGeneration()
            && ! ($minutes->status instanceof FinalMinutes)
            && ! ($minutes->status instanceof Archive);

        $canViewTranscript = $transcript instanceof Transcript
            ? ($user?->can('view', $transcript) ?? false)
            : ($session instanceof LegislativeSession ? ($user?->can('viewTranscript', $session) ?? false) : false);
        $canCorrectTranscript = $transcript instanceof Transcript
            && ($user?->can('correct', $transcript) ?? false);
        $canUpdate = $user?->can('update', $minutes) ?? false;

        return [
            'update' => $canUpdate,
            'generateDraft' => $mayGenerate && $minutes->allowsDraftGeneration(),
            'draftLocked' => $locked,
            'acceptDraft' => $canUpdate && $minutes->status instanceof AiDraft,
            'review' => $user?->can('review', $minutes) ?? false,
            'approve' => $user?->can('approve', $minutes) ?? false,
            'finalize' => $user?->can('finalize', $minutes) ?? false,
            'archive' => $user?->can('archive', $minutes) ?? false,
            'download' => trim((string) $minutes->content) !== '',
            'viewTranscript' => $canViewTranscript,
            'correctTranscript' => $canCorrectTranscript,
            'regenerateAgendaSummary' => $canUpdate && $transcript instanceof Transcript,
        ];
    }
}
