<?php

namespace App\Services\AI;

use App\Models\AgendaItem;
use App\Models\LegislativeSession;
use App\Models\Transcript;
use App\Services\Sessions\TranscriptService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class AgendaTranscriptSlicer
{
    public function __construct(
        private readonly TranscriptService $transcripts,
    ) {}

    /**
     * Map agenda item ids to usable speech turns for discussion summaries.
     *
     * @return array<string, list<array{text: string, speaker: string|null, attributed: bool, language: string|null}>>
     */
    public function speechByItem(LegislativeSession $session): array
    {
        $chamber = $this->transcripts->chamberForSession($session);

        if ($chamber !== null) {
            return $this->sliceChamber($session, $chamber);
        }

        return $this->sliceTaggedUploads($session);
    }

    /**
     * @return list<array{text: string, speaker: string|null, attributed: bool, language: string|null}>
     */
    public function speechForItem(LegislativeSession $session, AgendaItem $item): array
    {
        return $this->speechByItem($session)[(string) $item->getKey()] ?? [];
    }

    /**
     * Resolve each segment index in a transcript to its agenda item ID.
     * Explicit segment `agenda_item_id` takes precedence over timestamp windows.
     *
     * @return array<int, string|null>
     */
    public function resolveSegmentAgendaMap(LegislativeSession $session, Transcript $transcript): array
    {
        $session->loadMissing('agendaItems');
        $validItemIds = $session->agendaItems
            ->mapWithKeys(static fn (AgendaItem $item): array => [(string) $item->getKey() => true])
            ->all();

        $windows = $transcript->source === 'chamber_channels'
            ? $this->itemWindows($session)
            : [];
        $fallbackUploadItemId = is_string($transcript->agenda_item_id) && isset($validItemIds[$transcript->agenda_item_id])
            ? $transcript->agenda_item_id
            : null;

        /** @var list<array<string, mixed>> $segments */
        $segments = is_array($transcript->segments) ? $transcript->segments : [];
        $map = [];

        foreach ($this->transcripts->sortSegments($segments) as $segment) {
            $index = (int) ($segment['index'] ?? 0);
            $explicit = $segment['agenda_item_id'] ?? null;

            if (is_string($explicit) && $explicit !== '' && isset($validItemIds[$explicit])) {
                $map[$index] = $explicit;

                continue;
            }

            if ($transcript->source === 'chamber_channels') {
                $window = $windows !== []
                    ? $this->windowForOffset($windows, (float) ($segment['start'] ?? 0))
                    : null;
                $map[$index] = $window['item_id'] ?? null;

                continue;
            }

            $map[$index] = $fallbackUploadItemId;
        }

        return $map;
    }

    /**
     * Latest `edited_at` ISO timestamp per agenda item for staleness badges.
     *
     * @return array<string, string>
     */
    public function latestEditTimestampsByItem(LegislativeSession $session, Transcript $transcript): array
    {
        $agendaMap = $this->resolveSegmentAgendaMap($session, $transcript);
        /** @var list<array<string, mixed>> $segments */
        $segments = is_array($transcript->segments) ? $transcript->segments : [];
        $latest = [];

        foreach ($segments as $segment) {
            $editedAt = $segment['edited_at'] ?? null;

            if (! is_string($editedAt) || trim($editedAt) === '') {
                continue;
            }

            $index = (int) ($segment['index'] ?? 0);
            $itemId = $agendaMap[$index] ?? null;

            if ($itemId === null) {
                continue;
            }

            if (! isset($latest[$itemId]) || strcmp($editedAt, $latest[$itemId]) > 0) {
                $latest[$itemId] = $editedAt;
            }
        }

        return $latest;
    }

    /**
     * @return array<string, list<array{text: string, speaker: string|null, attributed: bool, language: string|null}>>
     */
    private function sliceChamber(LegislativeSession $session, Transcript $transcript): array
    {
        $agendaMap = $this->resolveSegmentAgendaMap($session, $transcript);
        $byItem = [];

        foreach ($this->usableSegments($transcript) as $segment) {
            $index = (int) ($segment['index'] ?? 0);
            $itemId = $agendaMap[$index] ?? null;

            if ($itemId === null) {
                continue;
            }

            $byItem[$itemId][] = $this->turnFromSegment($segment);
        }

        return $byItem;
    }

    /**
     * @return array<string, list<array{text: string, speaker: string|null, attributed: bool, language: string|null}>>
     */
    private function sliceTaggedUploads(LegislativeSession $session): array
    {
        $uploads = Transcript::query()
            ->where('session_id', $session->getKey())
            ->where('source', '!=', 'chamber_channels')
            ->whereNotNull('agenda_item_id')
            ->orderByDesc('created_at')
            ->get();

        $byItem = [];

        foreach ($uploads as $transcript) {
            $itemId = (string) $transcript->agenda_item_id;

            if ($itemId === '' || isset($byItem[$itemId])) {
                continue;
            }

            $turns = [];

            foreach ($this->usableSegments($transcript) as $segment) {
                $turns[] = $this->turnFromSegment($segment);
            }

            if ($turns === [] && is_string($transcript->full_text) && trim($transcript->full_text) !== '') {
                $turns[] = [
                    'text' => trim($transcript->full_text),
                    'speaker' => null,
                    'attributed' => false,
                    'language' => $transcript->language,
                ];
            }

            if ($turns !== []) {
                $byItem[$itemId] = $turns;
            }
        }

        return $byItem;
    }

    /**
     * @return list<array{item_id: string, start: float, end: float, started_at: Carbon}>
     */
    private function itemWindows(LegislativeSession $session): array
    {
        $epoch = $session->actual_start_at ?? $session->created_at;

        if (! $epoch instanceof Carbon) {
            return [];
        }

        $sittingEnd = $session->adjourned_at ?? $session->actual_end_at;
        /** @var Collection<int, AgendaItem> $items */
        $items = $session->agendaItems->values();
        $windows = [];

        foreach ($items as $index => $item) {
            if (! $item->started_at instanceof Carbon) {
                continue;
            }

            $endAt = $item->completed_at;

            if (! $endAt instanceof Carbon) {
                foreach ($items->slice($index + 1) as $candidate) {
                    if ($candidate->started_at instanceof Carbon) {
                        $endAt = $candidate->started_at;
                        break;
                    }
                }
            }

            if (! $endAt instanceof Carbon) {
                $endAt = $sittingEnd;
            }

            if (! $endAt instanceof Carbon) {
                continue;
            }

            $start = (float) ($item->started_at->getTimestamp() - $epoch->getTimestamp());
            $end = (float) ($endAt->getTimestamp() - $epoch->getTimestamp());

            if ($end <= $start) {
                continue;
            }

            $windows[] = [
                'item_id' => (string) $item->getKey(),
                'start' => $start,
                'end' => $end,
                'started_at' => $item->started_at,
            ];
        }

        return $windows;
    }

    /**
     * @param  list<array{item_id: string, start: float, end: float, started_at: Carbon}>  $windows
     * @return array{item_id: string, start: float, end: float, started_at: Carbon}|null
     */
    private function windowForOffset(array $windows, float $offset): ?array
    {
        $matches = array_values(array_filter(
            $windows,
            static fn (array $window): bool => $offset >= $window['start'] && $offset < $window['end'],
        ));

        if ($matches === []) {
            return null;
        }

        usort(
            $matches,
            static fn (array $left, array $right): int => $right['started_at']->getTimestamp() <=> $left['started_at']->getTimestamp(),
        );

        return $matches[0];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function usableSegments(Transcript $transcript): array
    {
        /** @var list<array<string, mixed>> $segments */
        $segments = is_array($transcript->segments) ? $transcript->segments : [];
        $usable = [];

        foreach ($this->transcripts->sortSegments($segments) as $segment) {
            $text = trim((string) ($segment['text'] ?? ''));

            if ($text === '') {
                continue;
            }

            if ($this->isLowConfidence($segment['confidence'] ?? null) && ! $this->isHumanEdited($segment)) {
                continue;
            }

            $usable[] = $segment;
        }

        return $usable;
    }

    /**
     * @param  array<string, mixed>  $segment
     */
    private function isHumanEdited(array $segment): bool
    {
        if (isset($segment['edited_at']) && is_string($segment['edited_at']) && trim($segment['edited_at']) !== '') {
            return true;
        }

        return array_key_exists('original_text', $segment)
            && trim((string) ($segment['text'] ?? '')) !== trim((string) $segment['original_text']);
    }

    /**
     * @param  array<string, mixed>  $segment
     * @return array{text: string, speaker: string|null, attributed: bool, language: string|null}
     */
    private function turnFromSegment(array $segment): array
    {
        $speaker = isset($segment['speaker']) && is_string($segment['speaker']) && $segment['speaker'] !== ''
            ? $segment['speaker']
            : null;

        return [
            'text' => trim((string) ($segment['text'] ?? '')),
            'speaker' => $speaker,
            'attributed' => array_key_exists('attributed', $segment)
                ? (bool) $segment['attributed']
                : $speaker !== null,
            'language' => isset($segment['language']) && is_string($segment['language']) && $segment['language'] !== ''
                ? $segment['language']
                : null,
        ];
    }

    private function isLowConfidence(mixed $confidence): bool
    {
        if (! is_numeric($confidence)) {
            return false;
        }

        $threshold = (float) config('sentria.transcription.low_confidence', 0.4);

        return (float) $confidence < $threshold;
    }
}
