<?php

namespace App\Http\Controllers;

use App\Http\Requests\Transcripts\CorrectTranscriptSegmentRequest;
use App\Http\Requests\Transcripts\StoreTranscriptRequest;
use App\Models\LegislativeSession;
use App\Models\Transcript;
use App\Services\Audit\AuditLogger;
use App\Services\Sessions\TranscriptService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class TranscriptController extends Controller
{
    public function __construct(
        private readonly TranscriptService $transcripts,
        private readonly AuditLogger $audit,
    ) {}

    public function show(Request $request, LegislativeSession $session): Response
    {
        $this->authorize('viewTranscript', $session);

        $transcript = $this->transcripts->primaryForSession($session);
        $user = $this->requireUser($request);

        if ($transcript !== null) {
            $this->authorize('view', $transcript);
            $transcript->load('agendaItem');
        }

        $speakerOptions = $this->transcripts->speakerOptionsForSession($session);

        return Inertia::render('Sessions/Transcript', [
            'session' => [
                'id' => $session->getKey(),
                'session_number' => $session->session_number,
                'title' => $session->title,
                'status' => $session->status->getValue(),
                'status_label' => $session->status->label(),
                'recording_enabled' => (bool) $session->recording_enabled,
            ],
            'transcript' => $transcript ? $this->transcripts->serializeForUi($transcript, $user) : null,
            'roster' => $speakerOptions['members'],
            'guests' => $speakerOptions['guests'],
            'agenda_items' => $session->agendaItems()->orderBy('position')->get(['id', 'item_number', 'title'])->map(
                fn ($item): array => [
                    'id' => $item->getKey(),
                    'item_number' => $item->item_number,
                    'title' => $item->title,
                ],
            )->values()->all(),
            'can' => [
                'manage' => $user->can('manageTranscript', $session),
                'transcribe' => $user->can('transcribeSession', $session),
                'correct' => $transcript ? $user->can('correct', $transcript) : false,
                'view' => $user->can('viewTranscript', $session),
            ],
            'highlight_seconds' => $request->integer('t'),
        ]);
    }

    public function store(StoreTranscriptRequest $request, LegislativeSession $session): RedirectResponse
    {
        $actor = $this->requireUser($request);

        $agendaItem = null;
        if ($request->filled('agenda_item_id')) {
            $agendaItem = $this->agendaItemForSession($session, $request->string('agenda_item_id')->value());
        }

        $transcript = $this->transcripts->createFromUpload(
            $actor,
            $session,
            $request->file('audio'),
            $agendaItem,
        );

        $this->audit->record(
            event: 'transcript.uploaded',
            category: 'session',
            auditable: $transcript,
            actor: $actor,
            context: [
                'session_id' => $session->getKey(),
                'agenda_item_id' => $agendaItem?->getKey(),
            ],
        );

        return redirect()
            ->route('sessions.transcript.show', $session)
            ->with('success', 'transcripts.uploaded');
    }

    public function correct(
        CorrectTranscriptSegmentRequest $request,
        LegislativeSession $session,
        Transcript $transcript,
        int $segmentIndex,
    ): JsonResponse {
        abort_unless($transcript->session_id === $session->getKey(), 404);

        $validated = $request->validated();
        $assigning = array_key_exists('speaker_id', $validated)
            || array_key_exists('speaker_guest_id', $validated)
            || array_key_exists('speaker_name', $validated)
            || $request->boolean('gallery')
            || $request->boolean('unassign_speaker');
        $actor = $this->requireUser($request);
        $before = $this->segmentSnapshot($transcript, $segmentIndex);

        $patch = [
            'text' => $validated['text'],
            'speaker_id' => $validated['speaker_id'] ?? null,
            'speaker_guest_id' => $validated['speaker_guest_id'] ?? null,
            'speaker_name' => $validated['speaker_name'] ?? null,
            'gallery' => $request->boolean('gallery'),
            'unassign_speaker' => $request->boolean('unassign_speaker'),
        ];

        if (array_key_exists('agenda_item_id', $validated)) {
            $patch['agenda_item_id'] = $validated['agenda_item_id'];
        }

        $updated = $this->transcripts->correctSegment(
            $transcript,
            $segmentIndex,
            $patch,
            $actor,
        );

        $after = $this->segmentSnapshot($updated, $segmentIndex);

        $this->audit->record(
            event: $assigning ? 'transcript.speaker_assigned' : 'transcript.segment_corrected',
            category: 'session',
            auditable: $updated,
            actor: $actor,
            old: $before,
            new: $after,
            context: [
                'segment_index' => $segmentIndex,
                'speaker_id' => $validated['speaker_id'] ?? null,
                'speaker_guest_id' => $validated['speaker_guest_id'] ?? null,
                'speaker_name' => $validated['speaker_name'] ?? null,
                'gallery' => $request->boolean('gallery'),
                'unassign_speaker' => $request->boolean('unassign_speaker'),
                'agenda_item_id' => $validated['agenda_item_id'] ?? null,
            ],
        );

        return response()->json([
            'transcript' => $this->transcripts->serializeForUi($updated, $actor),
        ]);
    }

    public function segmentEdits(
        LegislativeSession $session,
        Transcript $transcript,
        int $segmentIndex,
    ): JsonResponse {
        abort_unless($transcript->session_id === $session->getKey(), 404);
        $this->authorize('correct', $transcript);

        return response()->json([
            'edits' => $this->transcripts->segmentEdits($transcript, $segmentIndex),
        ]);
    }

    public function search(Request $request, LegislativeSession $session): JsonResponse
    {
        $transcript = $this->transcripts->primaryForSession($session);
        abort_unless($transcript instanceof Transcript, 404);

        $this->authorize('view', $transcript);

        $query = $request->string('query')->trim()->value();
        $results = $this->transcripts->search($transcript, $query);

        $this->audit->record(
            event: 'transcript.searched',
            category: 'session',
            auditable: $transcript,
            actor: $this->requireUser($request),
            context: [
                'query' => $query,
                'result_count' => count($results),
            ],
        );

        return response()->json(['results' => $results]);
    }

    /**
     * @return array{text: string, speaker: string|null, speaker_id: string|null, speaker_guest_id: string|null, attributed: bool, agenda_item_id: string|null}|null
     */
    private function segmentSnapshot(Transcript $transcript, int $segmentIndex): ?array
    {
        /** @var mixed $raw */
        $raw = $transcript->segments;
        $segments = is_array($raw) ? $raw : [];

        foreach ($segments as $segment) {
            if (! is_array($segment) || (int) ($segment['index'] ?? -1) !== $segmentIndex) {
                continue;
            }

            return [
                'text' => (string) ($segment['text'] ?? ''),
                'speaker' => isset($segment['speaker']) ? (string) $segment['speaker'] : null,
                'speaker_id' => isset($segment['speaker_id']) ? (string) $segment['speaker_id'] : null,
                'speaker_guest_id' => isset($segment['speaker_guest_id']) ? (string) $segment['speaker_guest_id'] : null,
                'attributed' => array_key_exists('attributed', $segment) ? (bool) $segment['attributed'] : true,
                'agenda_item_id' => isset($segment['agenda_item_id']) ? (string) $segment['agenda_item_id'] : null,
            ];
        }

        return null;
    }
}
