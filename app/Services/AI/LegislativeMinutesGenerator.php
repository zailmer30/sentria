<?php

namespace App\Services\AI;

use App\Contracts\AI\MinutesGenerationService;
use App\DTO\AI\MinutesDiscussionResult;
use App\Enums\AttendanceStatus;
use App\Models\AgendaItem;
use App\Models\AuditLog;
use App\Models\LegislativeSession;
use App\Models\Minutes;
use App\Models\Motion;
use App\Models\SessionGuest;
use App\Models\User;
use App\Models\Vote;
use App\Services\Audit\AuditLogger;
use App\Services\Workflow\GuardedStateTransition;
use App\States\Minutes\AiDraft;
use App\States\Minutes\SessionCompleted;
use App\States\Session\Adjourned;
use App\States\Session\MinutesForReview;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use InvalidArgumentException;

class LegislativeMinutesGenerator implements MinutesGenerationService
{
    public const DRAFT_BANNER = 'AI-GENERATED DRAFT — REQUIRES SECRETARIAT REVIEW';

    public const DISPLAY_TIMEZONE = 'Asia/Manila';

    public const TIME_NOT_RECORDED = 'time not recorded';

    public const SECRETARIAT_MINUTES_HEADING = '## Secretariat Minutes';

    public const INVITED_GUESTS_HEADING = '## Invited guests';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly GuardedStateTransition $transitions,
        private readonly AgendaTranscriptSlicer $transcriptSlicer,
        private readonly MinutesDiscussionSummarizer $discussions,
    ) {}

    public function draftFromSession(User $actor, LegislativeSession $session): Minutes
    {
        if (! $actor->can('minutes.generateDraft')) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        if (! $this->sessionEligible($session)) {
            throw new InvalidArgumentException('Minutes draft generation requires an adjourned session.');
        }

        $session->loadMissing([
            'agendaItems',
            'agendaItems.minutesCorrections',
            'attendance.user',
            'guests',
            'motions.mover',
            'motions.seconder',
            'votes.agendaItem',
            'secretary',
            'presidingOfficer',
        ]);

        $minutes = Minutes::query()->firstOrCreate(
            ['session_id' => $session->getKey()],
            [
                'status' => SessionCompleted::$name,
                'revision' => 1,
                'prepared_by' => $actor->getKey(),
            ],
        );

        if (! $minutes->allowsDraftGeneration()) {
            throw new InvalidArgumentException('minutes.regenerate_refused');
        }

        $voteWindows = $this->resolveAndBackfillVoteWindows($session);
        $voteTallies = $this->officialVoteTallies($session, $voteWindows);
        $discussion = $this->discussions->summarize(
            $session,
            $this->transcriptSlicer->speechByItem($session),
        );
        $draft = $this->buildStructuredDraft($session, $voteTallies, $voteWindows, $discussion);

        $generatedAt = now();
        $discussionSummaries = [];

        foreach (array_keys($discussion->paragraphs) as $itemId) {
            $discussionSummaries[(string) $itemId] = [
                'summarized_at' => $generatedAt->toIso8601String(),
                'model' => $discussion->chatModel,
            ];
        }

        $metadata = [
            'banner' => self::DRAFT_BANNER,
            'source' => 'official-records',
            'requires_human_verification' => true,
            'vote_tallies' => $voteTallies,
            'discussion_summaries_skipped' => $discussion->skipped,
            'discussion_summaries' => $discussionSummaries,
        ];

        if ($discussion->skipReason !== null) {
            $metadata['discussion_summaries_reason'] = $discussion->skipReason;
        }

        if ($discussion->chatModel !== null) {
            $metadata['discussion_chat_model'] = $discussion->chatModel;
        }

        $minutes->update([
            'ai_draft' => $draft,
            'content' => $draft,
            'ai_generated_at' => now(),
            'ai_model' => 'official-records-minutes',
            'ai_metadata' => $metadata,
            'prepared_by' => $minutes->prepared_by ?? $actor->getKey(),
        ]);

        $minutes->refresh();

        if ($minutes->status instanceof SessionCompleted) {
            $this->transitions->transition($minutes, AiDraft::class, $actor);
        }

        $minutes = $minutes->fresh();
        abort_unless($minutes instanceof Minutes, 500, 'Minutes record missing after draft generation.');

        $this->audit->record(
            event: 'ai.minutes.draft',
            category: 'ai',
            auditable: $minutes,
            actor: $actor,
            new: [
                'session_id' => $session->getKey(),
                'status' => $minutes->status->getValue(),
                'vote_tally_count' => count($voteTallies),
                'discussion_summaries_skipped' => $discussion->skipped,
                'discussion_summaries_reason' => $discussion->skipReason,
                'discussion_paragraph_count' => count($discussion->paragraphs),
            ],
            message: 'AI draft minutes generated from official session records.',
        );

        return $minutes;
    }

    /**
     * Re-summarize a single agenda item from current transcript speech and update
     * only its discussion line inside the minutes without disturbing other edits.
     *
     * @return array{minutes: Minutes, summary: string|null, status: 'updated'|'skipped'|'not_found', reason: string|null}
     */
    public function regenerateAgendaSummary(User $actor, Minutes $minutes, AgendaItem $agendaItem): array
    {
        if (! $actor->can('update', $minutes)) {
            throw new AuthorizationException('This action is unauthorized.');
        }

        $minutes->loadMissing('session');
        $session = $minutes->session;

        if (! $session instanceof LegislativeSession || $agendaItem->session_id !== $session->getKey()) {
            throw new InvalidArgumentException('Agenda item does not belong to this minutes session.');
        }

        $session->loadMissing('agendaItems');
        $turns = $this->transcriptSlicer->speechForItem($session, $agendaItem);
        $result = $this->discussions->summarizeItem($agendaItem, $turns);

        if ($result['paragraph'] === null) {
            return [
                'minutes' => $minutes,
                'summary' => null,
                'status' => 'skipped',
                'reason' => $result['reason'],
            ];
        }

        $updatedContent = $this->replaceAgendaDiscussionLine(
            (string) $minutes->content,
            $agendaItem,
            $result['paragraph'],
        );

        if ($updatedContent === null) {
            return [
                'minutes' => $minutes,
                'summary' => $result['paragraph'],
                'status' => 'not_found',
                'reason' => 'agenda_section_not_found',
            ];
        }

        $wasUntouchedDraft = $minutes->status instanceof AiDraft
            && (string) $minutes->content === (string) $minutes->ai_draft;

        /** @var array<string, mixed> $metadata */
        $metadata = is_array($minutes->ai_metadata) ? $minutes->ai_metadata : [];
        /** @var array<string, mixed> $summaries */
        $summaries = is_array($metadata['discussion_summaries'] ?? null) ? $metadata['discussion_summaries'] : [];
        $summaries[(string) $agendaItem->getKey()] = [
            'summarized_at' => now()->toIso8601String(),
            'model' => $result['model'],
        ];
        $metadata['discussion_summaries'] = $summaries;
        $metadata['discussion_summaries_skipped'] = false;
        unset($metadata['discussion_summaries_reason']);

        if ($result['model'] !== null) {
            $metadata['discussion_chat_model'] = $result['model'];
        }

        if ($wasUntouchedDraft) {
            $minutes->update([
                'content' => $updatedContent,
                'ai_draft' => $updatedContent,
                'ai_metadata' => $metadata,
            ]);
        } else {
            $minutes->update([
                'content' => $updatedContent,
                'ai_metadata' => $metadata,
                'revision' => $minutes->revision + 1,
            ]);
        }

        $fresh = $minutes->fresh() ?? $minutes;

        $this->audit->record(
            event: 'ai.minutes.agenda_summary_regenerated',
            category: 'ai',
            auditable: $fresh,
            actor: $actor,
            new: [
                'agenda_item_id' => $agendaItem->getKey(),
                'model' => $result['model'],
            ],
            message: 'Agenda item discussion summary regenerated from transcript.',
        );

        return [
            'minutes' => $fresh,
            'summary' => $result['paragraph'],
            'status' => 'updated',
            'reason' => null,
        ];
    }

    private function replaceAgendaDiscussionLine(string $content, AgendaItem $item, string $paragraph): ?string
    {
        if (trim($content) === '') {
            return null;
        }

        $normalized = str_replace(["\r\n", "\r"], "\n", $content);
        $lines = explode("\n", $normalized);
        $inProceedings = false;
        $targetIndex = null;
        $targetIndent = '  ';
        $itemNumber = trim((string) ($item->item_number ?? ''));
        $title = trim($item->title);

        foreach ($lines as $index => $line) {
            $trimmed = trim($line);

            if (preg_match('/^##\s+(.+)$/', $trimmed, $match) === 1) {
                if (strcasecmp(trim($match[1]), 'Proceedings') === 0) {
                    $inProceedings = true;

                    continue;
                }

                if ($inProceedings) {
                    break;
                }
            }

            if (! $inProceedings) {
                continue;
            }

            $isSubBullet = preg_match('/^(\s+)-\s+'.preg_quote($itemNumber, '/').'\s+'.preg_quote($title, '/').'$/u', $line, $subMatch) === 1;
            if ($itemNumber !== '' && $isSubBullet) {
                $targetIndex = $index;
                $targetIndent = $subMatch[1].'  ';
                break;
            }

            $isNumberedTop = preg_match('/^'.preg_quote($itemNumber, '/').'\.\s+'.preg_quote($title, '/').':?$/u', $line) === 1;
            if ($itemNumber !== '' && $isNumberedTop) {
                $targetIndex = $index;
                $targetIndent = str_repeat(' ', strlen($itemNumber.'. '));
                break;
            }

            $isLegacyBullet = str_starts_with($line, '- ')
                && ($itemNumber !== ''
                    ? preg_match('/^- .*?\s'.preg_quote($itemNumber.'. '.$title, '/').'$/u', $line) === 1
                    : preg_match('/^- .*?\s'.preg_quote($title, '/').'$/u', $line) === 1);
            if ($isLegacyBullet) {
                $targetIndex = $index;
                $targetIndent = '  ';
                break;
            }

            if (preg_match('/^(?:\d+\.\s+|- .*?\s)'.preg_quote($title, '/').':?$/u', $line) === 1) {
                $targetIndex = $index;
                $targetIndent = preg_match('/^(\d+\.\s+)/', $line, $numPrefix) === 1
                    ? str_repeat(' ', strlen($numPrefix[1]))
                    : '  ';
                break;
            }
        }

        if ($targetIndex === null) {
            return null;
        }

        $newChildLine = $targetIndent.'- '.$paragraph;
        $childIndex = $targetIndex + 1;
        $replaced = false;
        $parentIndentLen = strlen($targetIndent);

        while ($childIndex < count($lines)) {
            $childLine = $lines[$childIndex];

            if (! preg_match('/^(\s+)[-*]\s+/', $childLine, $indentMatch)) {
                break;
            }

            if (strlen($indentMatch[1]) < $parentIndentLen) {
                break;
            }

            if (str_starts_with(ltrim($childLine), '- '.MinutesDiscussionSummarizer::PREFIX)) {
                $lines[$childIndex] = $newChildLine;
                $replaced = true;
                break;
            }

            $childIndex++;
        }

        if (! $replaced) {
            array_splice($lines, $targetIndex + 1, 0, [$newChildLine]);
        }

        return implode("\n", $lines);
    }

    private function sessionEligible(LegislativeSession $session): bool
    {
        return $session->status instanceof Adjourned
            || $session->status instanceof MinutesForReview;
    }

    /**
     * @return array<string, array<int, array{opened: Carbon|null, closed: Carbon|null}>>
     */
    private function resolveAndBackfillVoteWindows(LegislativeSession $session): array
    {
        $itemIds = $session->agendaItems->map(fn (AgendaItem $item): string => (string) $item->getKey())->all();
        $windows = [];

        if ($itemIds !== []) {
            $logs = AuditLog::query()
                ->where('auditable_type', (new AgendaItem)->getMorphClass())
                ->whereIn('auditable_id', $itemIds)
                ->whereIn('event', ['voting.opened', 'voting.closed'])
                ->orderBy('occurred_at')
                ->get();

            foreach ($logs as $log) {
                $itemId = (string) $log->auditable_id;
                $values = is_array($log->new_values) ? $log->new_values : [];
                $round = (int) ($values['voting_round'] ?? 0);

                if ($round < 1) {
                    continue;
                }

                if ($log->event === 'voting.opened') {
                    $windows[$itemId][$round] ??= ['opened' => null, 'closed' => null];
                    $windows[$itemId][$round]['opened'] = $log->occurred_at instanceof Carbon ? $log->occurred_at : null;
                } else {
                    $windows[$itemId][$round] ??= ['opened' => null, 'closed' => null];
                    $windows[$itemId][$round]['closed'] = $log->occurred_at instanceof Carbon ? $log->occurred_at : null;
                }
            }
        }

        foreach ($session->agendaItems as $item) {
            $itemId = (string) $item->getKey();
            $round = (int) $item->voting_round;

            if ($round < 1) {
                continue;
            }

            $fromAuditOpened = $windows[$itemId][$round]['opened'] ?? null;
            $fromAuditClosed = $windows[$itemId][$round]['closed'] ?? null;
            $dirty = [];

            if ($item->voting_opened_at === null && $fromAuditOpened instanceof Carbon) {
                $dirty['voting_opened_at'] = $fromAuditOpened;
            }

            if ($item->voting_closed_at === null && $fromAuditClosed instanceof Carbon) {
                $dirty['voting_closed_at'] = $fromAuditClosed;
            }

            if ($dirty !== []) {
                $item->update($dirty);
                $item->refresh();
            }

            $windows[$itemId][$round] = [
                'opened' => $item->voting_opened_at ?? ($fromAuditOpened instanceof Carbon ? $fromAuditOpened : null),
                'closed' => $item->voting_closed_at ?? ($fromAuditClosed instanceof Carbon ? $fromAuditClosed : null),
            ];
        }

        return $windows;
    }

    /**
     * @param  array<string, array<int, array{opened: Carbon|null, closed: Carbon|null}>>  $voteWindows
     * @return list<array{agenda_item_id: string|null, title: string, voting_round: int, yes: int, no: int, abstain: int, inhibit: int, opened_at: string|null, closed_at: string|null}>
     */
    private function officialVoteTallies(LegislativeSession $session, array $voteWindows): array
    {
        $votes = Vote::query()
            ->where('session_id', $session->getKey())
            ->with('agendaItem')
            ->get();

        $grouped = $votes->groupBy(fn (Vote $vote): string => ($vote->agenda_item_id ?? 'none').':'.$vote->voting_round);
        $seen = [];
        $tallies = [];

        foreach ($grouped as $key => $ballots) {
            /** @var Vote $first */
            $first = $ballots->first();
            $parts = explode(':', (string) $key);
            $round = (int) ($parts[1] ?? 1);
            $agendaItem = $first->agendaItem;
            $itemId = $first->agenda_item_id;
            $window = $itemId !== null ? ($voteWindows[(string) $itemId][$round] ?? []) : [];

            $seen[(string) $key] = true;
            $tally = Vote::tallyLatest($ballots);
            $tallies[] = $this->tallyRow(
                agendaItemId: $itemId,
                title: $agendaItem !== null ? $agendaItem->title : 'Unassigned',
                round: $round,
                yes: $tally['yes'],
                no: $tally['no'],
                abstain: $tally['abstain'],
                inhibit: $tally['inhibit'],
                openedAt: $window['opened'] ?? null,
                closedAt: $window['closed'] ?? null,
                position: $agendaItem !== null ? $agendaItem->position : PHP_INT_MAX,
            );
        }

        foreach ($session->agendaItems as $item) {
            $round = (int) $item->voting_round;

            if ($round < 1) {
                continue;
            }

            $key = $item->getKey().':'.$round;

            if (isset($seen[$key])) {
                continue;
            }

            $window = $voteWindows[(string) $item->getKey()][$round] ?? [];

            if (($window['opened'] ?? null) === null && ($window['closed'] ?? null) === null && $item->voting_opened_at === null && $item->voting_closed_at === null) {
                continue;
            }

            $tallies[] = $this->tallyRow(
                agendaItemId: $item->getKey(),
                title: $item->title,
                round: $round,
                yes: 0,
                no: 0,
                abstain: 0,
                inhibit: 0,
                openedAt: $window['opened'] ?? $item->voting_opened_at,
                closedAt: $window['closed'] ?? $item->voting_closed_at,
                position: $item->position,
            );
        }

        usort($tallies, function (array $a, array $b): int {
            $position = ($a['_position'] ?? 0) <=> ($b['_position'] ?? 0);

            if ($position !== 0) {
                return $position;
            }

            return $a['voting_round'] <=> $b['voting_round'];
        });

        return array_map(function (array $tally): array {
            unset($tally['_position']);

            return $tally;
        }, $tallies);
    }

    /**
     * @return array{agenda_item_id: string|null, title: string, voting_round: int, yes: int, no: int, abstain: int, inhibit: int, opened_at: string|null, closed_at: string|null, _position: int}
     */
    private function tallyRow(
        ?string $agendaItemId,
        string $title,
        int $round,
        int $yes,
        int $no,
        int $abstain,
        int $inhibit,
        ?Carbon $openedAt,
        ?Carbon $closedAt,
        int $position,
    ): array {
        return [
            'agenda_item_id' => $agendaItemId,
            'title' => $title,
            'voting_round' => $round,
            'yes' => $yes,
            'no' => $no,
            'abstain' => $abstain,
            'inhibit' => $inhibit,
            'opened_at' => $openedAt?->toIso8601String(),
            'closed_at' => $closedAt?->toIso8601String(),
            '_position' => $position,
        ];
    }

    /**
     * @return list<string>
     */
    private function attendanceLines(LegislativeSession $session): array
    {
        if ($session->attendance->isEmpty()) {
            return ['- No attendance records.'];
        }

        $present = [];
        $officialBusiness = [];
        $excused = [];
        $absent = [];

        $records = $session->attendance->sortBy(function ($record) use ($session): string {
            $isPresiding = $record->user_id === $session->presiding_officer_id ? '0' : '1';
            $name = $record->user !== null ? $record->user->display_name : 'Member';

            return $isPresiding.':'.$name;
        });

        foreach ($records as $record) {
            $status = (string) $record->status;
            $line = $this->formatAttendanceEntry($session, $record->user, $status, $record->checked_in_at, $record->remarks);

            match ($status) {
                AttendanceStatus::Present->value, AttendanceStatus::Late->value => $present[] = $line,
                AttendanceStatus::OnOfficialBusiness->value => $officialBusiness[] = $line,
                AttendanceStatus::Excused->value => $excused[] = $line,
                AttendanceStatus::Absent->value => $absent[] = $line,
                default => $present[] = $line,
            };
        }

        $lines = ['### PRESENT:'];
        array_push($lines, ...($present !== [] ? $present : ['- None']));

        if ($officialBusiness !== []) {
            $lines[] = '';
            $lines[] = '### ON OFFICIAL BUSINESS:';
            array_push($lines, ...$officialBusiness);
        }

        if ($excused !== []) {
            $lines[] = '';
            $lines[] = '### EXCUSED:';
            array_push($lines, ...$excused);
        }

        $lines[] = '';
        $lines[] = '### ABSENT:';
        array_push($lines, ...($absent !== [] ? $absent : ['- None']));

        return $lines;
    }

    private function formatAttendanceEntry(
        LegislativeSession $session,
        ?User $user,
        string $status,
        ?Carbon $checkedInAt,
        ?string $remarks,
    ): string {
        $name = $this->formatOfficialName($user);
        $designation = $this->memberDesignation($session, $user);
        $line = sprintf('- %s — %s', $name, $designation);

        if ($status === AttendanceStatus::Late->value && $checkedInAt !== null) {
            $line .= ' (late, checked in '.$this->clock($checkedInAt).')';
        } elseif ($status !== AttendanceStatus::Present->value) {
            $cleanRemarks = trim((string) $remarks);

            if ($cleanRemarks !== '') {
                $line .= ' ('.$cleanRemarks.')';
            }
        }

        return $line;
    }

    private function formatOfficialName(?User $user): string
    {
        if (! $user instanceof User) {
            return 'Honorable MEMBER';
        }

        $rawName = trim((string) $user->display_name);

        if ($rawName === '') {
            $rawName = $user->fullName();
        }

        $stripped = preg_replace('/^(?:Honorable|Hon\.?)\s+/i', '', $rawName) ?? $rawName;
        $stripped = trim($stripped);

        if ($stripped === '') {
            return 'Honorable MEMBER';
        }

        return 'Honorable '.mb_strtoupper($stripped, 'UTF-8');
    }

    private function memberDesignation(LegislativeSession $session, ?User $user): string
    {
        if ($user instanceof User && is_string($user->position_title) && trim($user->position_title) !== '') {
            return trim($user->position_title);
        }

        if ($user instanceof User && $user->getKey() === $session->presiding_officer_id) {
            return 'Presiding Officer';
        }

        return 'Member';
    }

    /**
     * @param  list<array{agenda_item_id: string|null, title: string, voting_round: int, yes: int, no: int, abstain: int, inhibit: int, opened_at: string|null, closed_at: string|null}>  $voteTallies
     * @param  array<string, array<int, array{opened: Carbon|null, closed: Carbon|null}>>  $voteWindows
     */
    private function buildStructuredDraft(
        LegislativeSession $session,
        array $voteTallies,
        array $voteWindows,
        MinutesDiscussionResult $discussion,
    ): string {
        $lines = [
            '# Minutes — '.$session->title,
            '',
            '> '.self::DRAFT_BANNER,
            '',
            '## Session Information',
            '- Session number: '.$session->session_number,
            '- Date: '.$this->calendarDate($session->adjourned_at ?? $session->actual_start_at ?? $session->scheduled_start_at),
            '- Venue: '.($session->venue ?? 'N/A'),
            '- Presiding Officer: '.($session->presidingOfficer !== null ? $session->presidingOfficer->display_name : 'N/A'),
            '- Secretary: '.($session->secretary !== null ? $session->secretary->display_name : 'N/A'),
            '- Actual start: '.$this->clock($session->actual_start_at),
            '- Adjournment: '.$this->clock($session->adjourned_at ?? $session->actual_end_at),
            '',
            '## Attendance',
        ];

        $lines = array_merge($lines, $this->attendanceLines($session));

        $guestLines = $session->guests
            ->map(fn (SessionGuest $guest): string => $guest->minutesLine())
            ->all();

        if ($guestLines !== []) {
            $lines[] = '';
            $lines[] = self::INVITED_GUESTS_HEADING;
            array_push($lines, ...$guestLines);
        }

        $lines[] = '';
        $lines[] = '## Proceedings';
        $lines = array_merge($lines, $this->proceedingsLines($session, $voteTallies, $voteWindows, $discussion->paragraphs));

        if ($voteTallies !== []) {
            $lines[] = '';
            $lines[] = '## Official Vote Results (authoritative)';
            $lines = array_merge($lines, $this->voteAnnexLines($voteTallies));
        }

        $pending = $session->agendaItems
            ->where('status', '!=', 'completed')
            ->values();

        if ($pending->isNotEmpty()) {
            $lines[] = '';
            $lines[] = '## Pending matters';

            foreach ($pending as $item) {
                $lines[] = sprintf(
                    '- %s. %s (%s)',
                    $item->item_number ?? '-',
                    $item->title,
                    $item->status,
                );
            }
        }

        if ($session->notes !== null && trim($session->notes) !== '') {
            $lines[] = '';
            $lines[] = '## Secretariat Notes';
            $lines[] = trim($session->notes);
        }

        return $this->applySecretariatMinutesToDraft(implode("\n", $lines), $session->secretariat_minutes);
    }

    /**
     * Fold (or remove) the clerk-typed minutes into a generated draft. The
     * section is always last so a later save can replace it without touching
     * the official-record body above it.
     */
    public function applySecretariatMinutesToDraft(string $draft, ?string $manual): string
    {
        $stripped = preg_replace(
            '/(?:\R)*'.preg_quote(self::SECRETARIAT_MINUTES_HEADING, '/').'\R.*\z/s',
            '',
            $draft,
        );

        if (! is_string($stripped)) {
            $stripped = $draft;
        }

        $manual = trim((string) $manual);

        if ($manual === '') {
            return rtrim($stripped);
        }

        return rtrim($stripped)."\n\n".self::SECRETARIAT_MINUTES_HEADING."\n".$manual;
    }

    /**
     * @param  list<array{agenda_item_id: string|null, title: string, voting_round: int, yes: int, no: int, abstain: int, inhibit: int, opened_at: string|null, closed_at: string|null}>  $voteTallies
     * @param  array<string, array<int, array{opened: Carbon|null, closed: Carbon|null}>>  $voteWindows
     * @param  array<string, string>  $discussionParagraphs
     * @return list<string>
     */
    private function proceedingsLines(
        LegislativeSession $session,
        array $voteTallies,
        array $voteWindows,
        array $discussionParagraphs,
    ): array {
        $lines = [];
        $motionsByItem = $session->motions->groupBy(fn (Motion $motion): string => (string) ($motion->agenda_item_id ?? 'none'));
        $talliesByItem = [];

        foreach ($voteTallies as $tally) {
            $key = $tally['agenda_item_id'] ?? 'none';
            $talliesByItem[$key][] = $tally;
        }

        if ($session->agendaItems->isEmpty()) {
            $lines[] = '- No agenda items.';
        }

        $items = $session->agendaItems->values();
        $parentIds = $items
            ->pluck('parent_id')
            ->filter(static fn (mixed $id): bool => is_string($id) && $id !== '')
            ->flip()
            ->all();

        $topIndent = '   ';

        foreach ($items as $index => $item) {
            $itemId = (string) $item->getKey();
            $itemNumber = trim((string) ($item->item_number ?? ($index + 1)));
            $isChild = $item->parent_id !== null || str_contains($itemNumber, '.');
            $hasChildren = isset($parentIds[$itemId]) || $items->contains(
                static fn (AgendaItem $candidate): bool => $candidate->getKey() !== $item->getKey()
                    && is_string($candidate->item_number)
                    && str_starts_with($candidate->item_number, $itemNumber.'.'),
            );

            $discussion = $discussionParagraphs[$itemId] ?? null;
            /** @var Collection<int, Motion> $motions */
            $motions = $motionsByItem->get($itemId, collect());
            $itemTallies = $talliesByItem[$itemId] ?? [];

            if ($isChild) {
                $childIndent = $topIndent.'  ';
                $lines[] = sprintf('%s- %s %s', $topIndent, $itemNumber, $item->title);

                if (is_string($discussion) && $discussion !== '') {
                    $lines[] = $childIndent.'- '.$discussion;
                }

                foreach ($motions as $motion) {
                    $lines[] = $childIndent.'- '.$this->formatMotionSentence($motion);
                }

                foreach ($itemTallies as $tally) {
                    $lines[] = $childIndent.'- '.$this->formatInlineVoteSummary($item, $tally, $voteWindows);
                }

                continue;
            }

            $topIndent = str_repeat(' ', strlen($itemNumber.'. '));
            $lines[] = $this->formatTopLevelAgendaLine(
                $session,
                $item,
                $itemNumber,
                $hasChildren,
                $motions->isNotEmpty() || $itemTallies !== [] || (is_string($discussion) && $discussion !== ''),
            );

            if (is_string($discussion) && $discussion !== '') {
                $lines[] = $topIndent.'- '.$discussion;
            }

            if ($item->category === 'approval-minutes' && $item->document_id !== null) {
                $corrections = $item->minutesCorrections ?? collect();

                foreach ($corrections as $correction) {
                    $page = $correction->page_number !== null ? ' p.'.$correction->page_number : '';
                    $lines[] = $topIndent.'- Correction'.$page.': "'.$correction->as_written.'" should read "'.$correction->should_read.'"';
                }
            }

            foreach ($motions as $motion) {
                $lines[] = $topIndent.'- '.$this->formatMotionSentence($motion);
            }

            foreach ($itemTallies as $tally) {
                $lines[] = $topIndent.'- '.$this->formatInlineVoteSummary($item, $tally, $voteWindows);
            }
        }

        $unassignedMotions = $motionsByItem->get('none', collect());
        $unassignedTallies = $talliesByItem['none'] ?? [];

        if ($unassignedMotions->isNotEmpty() || $unassignedTallies !== []) {
            $lines[] = '- '.self::TIME_NOT_RECORDED.' Unassigned';

            foreach ($unassignedMotions as $motion) {
                $lines[] = '  - '.$this->formatMotionSentence($motion);
            }

            foreach ($unassignedTallies as $tally) {
                $lines[] = sprintf(
                    '  - Official Vote (Round %d): YES: %d NO: %d ABSTAIN: %d INHIBIT: %d',
                    $tally['voting_round'],
                    $tally['yes'],
                    $tally['no'],
                    $tally['abstain'],
                    $tally['inhibit'],
                );
            }
        }

        return $lines;
    }

    private function formatTopLevelAgendaLine(
        LegislativeSession $session,
        AgendaItem $item,
        string $itemNumber,
        bool $hasChildren,
        bool $hasDetails,
    ): string {
        $prefix = $itemNumber.'. ';

        if ($item->category === 'call-to-order') {
            $at = $item->started_at ?? $session->actual_start_at;

            if ($at instanceof Carbon) {
                return $prefix.'The session was called to order at '.$this->clock12($at).'.';
            }
        }

        if ($item->category === 'roll-call') {
            $quorum = $session->quorum_declared_at !== null
                ? 'The Chair declared a quorum.'
                : 'Quorum was not declared.';

            return $prefix.'The roll call was conducted. '.$quorum;
        }

        if ($item->category === 'privilege-hour' && ! $hasChildren && ! $hasDetails) {
            return $prefix.'Privilege Hour: None.';
        }

        if ($item->category === 'adjournment') {
            $adjourned = $session->adjourned_at ?? $session->actual_end_at;

            if ($adjourned instanceof Carbon) {
                return $prefix.'Adjournment: The Chairman declared the session adjourned at '.$this->clock12($adjourned).'.';
            }
        }

        $title = trim($item->title);

        if ($hasChildren && ! str_ends_with($title, ':')) {
            $title .= ':';
        }

        return $prefix.$title;
    }

    private function formatMotionSentence(Motion $motion): string
    {
        $mover = $motion->mover !== null ? $this->shortHonName($motion->mover) : 'a member';
        $sentence = 'The '.$mover.' moved: '.trim($motion->text);

        if ($motion->seconded_at !== null && $motion->seconder !== null) {
            $sentence .= ' (seconded by the '.$this->shortHonName($motion->seconder).')';
        } elseif ($motion->seconded_at !== null) {
            $sentence .= ' (seconded)';
        }

        $sentence .= '. '.$this->motionDispositionSentence((string) $motion->status);

        return $sentence;
    }

    private function shortHonName(User $user): string
    {
        $name = trim((string) $user->display_name);

        if ($name === '') {
            $name = $user->fullName();
        }

        if (preg_match('/^(?:Hon\.|Honorable)\s+/i', $name) === 1) {
            return $name;
        }

        return 'Hon. '.$name;
    }

    private function motionDispositionSentence(string $status): string
    {
        return match ($status) {
            'carried', 'approved' => 'The motion was carried.',
            'defeated', 'lost', 'rejected' => 'The motion was not carried.',
            'withdrawn' => 'The motion was withdrawn.',
            'tabled' => 'The motion was laid on the table.',
            default => ucfirst(str_replace('_', ' ', $status)).'.',
        };
    }

    /**
     * @param  array{agenda_item_id: string|null, title: string, voting_round: int, yes: int, no: int, abstain: int, inhibit: int, opened_at: string|null, closed_at: string|null}  $tally
     * @param  array<string, array<int, array{opened: Carbon|null, closed: Carbon|null}>>  $voteWindows
     */
    private function formatInlineVoteSummary(AgendaItem $item, array $tally, array $voteWindows): string
    {
        $itemId = (string) $item->getKey();
        $round = $tally['voting_round'];
        $window = $voteWindows[$itemId][$round] ?? [];
        $opened = $window['opened'] ?? ($item->voting_round === $round ? $item->voting_opened_at : null);
        $closed = $window['closed'] ?? ($item->voting_round === $round ? $item->voting_closed_at : null);

        $span = ($opened !== null || $closed !== null)
            ? ', '.$this->clock($opened).'–'.$this->clock($closed)
            : '';

        return sprintf(
            'Official Vote (Round %d%s): YES: %d NO: %d ABSTAIN: %d INHIBIT: %d',
            $round,
            $span,
            $tally['yes'],
            $tally['no'],
            $tally['abstain'],
            $tally['inhibit'],
        );
    }

    private function clock12(Carbon $at): string
    {
        return $at->copy()->setTimezone(self::DISPLAY_TIMEZONE)->format('g:i A');
    }

    /**
     * @param  list<array{agenda_item_id: string|null, title: string, voting_round: int, yes: int, no: int, abstain: int, inhibit: int, opened_at: string|null, closed_at: string|null}>  $voteTallies
     * @return list<string>
     */
    private function voteAnnexLines(array $voteTallies): array
    {
        if ($voteTallies === []) {
            return ['- No official electronic votes recorded.'];
        }

        $lines = [];

        foreach ($voteTallies as $tally) {
            $lines[] = sprintf('### %s (Round %d)', $tally['title'], $tally['voting_round']);
            $lines[] = 'Vote opened: '.$this->clockIso($tally['opened_at']);
            $lines[] = 'Vote closed: '.$this->clockIso($tally['closed_at']);
            $lines[] = sprintf(
                'YES: %d NO: %d ABSTAIN: %d INHIBIT: %d',
                $tally['yes'],
                $tally['no'],
                $tally['abstain'],
                $tally['inhibit'],
            );
            $lines[] = '';
        }

        return $lines;
    }

    private function clock(?Carbon $at): string
    {
        if ($at === null) {
            return self::TIME_NOT_RECORDED;
        }

        return $at->copy()->setTimezone(self::DISPLAY_TIMEZONE)->format('H:i');
    }

    private function clockIso(?string $iso): string
    {
        if ($iso === null || $iso === '') {
            return self::TIME_NOT_RECORDED;
        }

        return $this->clock(Carbon::parse($iso));
    }

    private function calendarDate(?Carbon $at): string
    {
        if ($at === null) {
            return 'N/A';
        }

        return $at->copy()->setTimezone(self::DISPLAY_TIMEZONE)->toDateString();
    }
}
