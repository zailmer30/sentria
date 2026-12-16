import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { EmptyState } from '@/components/ui/empty-state';
import { notifyError, notifySuccess } from '@/components/ui/flash';
import { Input, Textarea } from '@/components/ui/input';
import { SimpleSelect } from '@/components/ui/select';
import { UserAvatar } from '@/components/users/UserAvatar';
import type { TranscriptSegment } from '@/lib/echo';
import { EMPTY_VALUE, useFormatters } from '@/lib/format';
import { useTranslations } from '@/lib/i18n';
import { isLowConfidence, useLowConfidenceThreshold } from '@/lib/transcriptConfidence';
import { diffWords } from '@/lib/transcriptDiff';
import { isSegmentAttributed, segmentIsEdited, segmentSpeakerLabel } from '@/lib/transcriptSpeaker';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { ArrowUpRight, Check, History, Pencil, RefreshCw, RotateCcw, Search, X } from 'lucide-react';
import { useMemo, useState } from 'react';
import { Link } from '@inertiajs/react';

export type MinutesTranscriptAgendaItem = {
    id: string;
    item_number: string | null;
    title: string;
    category?: string | null;
    status?: string | null;
};

export type MinutesTranscriptData = {
    id: string;
    status: string;
    source: string;
    started_at: string | null;
    segments: TranscriptSegment[];
};

export type SpeakerOptions = {
    members: Array<{ id: string; display_name: string; role: string | null }>;
    guests: Array<{ id: string; name: string; organization: string | null }>;
};

export type DiscussionSummaryMeta = {
    summarized_at?: string | null;
    model?: string | null;
};

type SegmentEditRecord = {
    id: string;
    field: 'text' | 'speaker' | 'agenda_item' | string;
    old_value: string | null;
    new_value: string | null;
    user_name: string | null;
    created_at: string | null;
};

type Props = {
    sessionId: string;
    transcript: MinutesTranscriptData | null;
    agendaItems: MinutesTranscriptAgendaItem[];
    segmentAgendaMap: Record<number, string | null>;
    agendaEditTimestamps: Record<string, string>;
    discussionSummaries?: Record<string, DiscussionSummaryMeta>;
    speakerOptions: SpeakerOptions;
    canCorrect: boolean;
    canRegenerateSummary?: boolean;
    regeneratingAgendaId?: string | null;
    onRegenerateAgendaSummary?: (agendaItemId: string) => void;
    compact?: boolean;
};

type QuickFilter = 'all' | 'unassigned' | 'edited';

function formatTimestamp(seconds: number): string {
    const mins = Math.floor(seconds / 60);
    const secs = Math.floor(seconds % 60);

    return `${mins}:${secs.toString().padStart(2, '0')}`;
}

function segmentClock(
    startedAt: string | null,
    offsetSeconds: number,
    formatTime: (value: string | null | undefined) => string,
): string {
    if (!startedAt) {
        return formatTimestamp(offsetSeconds);
    }

    const start = new Date(startedAt);

    if (Number.isNaN(start.getTime())) {
        return formatTimestamp(offsetSeconds);
    }

    return formatTime(new Date(start.getTime() + offsetSeconds * 1000).toISOString());
}

function isAgendaSummaryStale(
    editTimestamp: string | undefined,
    summaryMeta: DiscussionSummaryMeta | undefined,
): boolean {
    if (!editTimestamp) {
        return false;
    }

    if (!summaryMeta?.summarized_at) {
        return true;
    }

    return new Date(editTimestamp).getTime() > new Date(summaryMeta.summarized_at).getTime();
}

export function MinutesTranscriptPanel({
    sessionId,
    transcript,
    agendaItems,
    segmentAgendaMap,
    agendaEditTimestamps,
    discussionSummaries = {},
    speakerOptions,
    canCorrect,
    canRegenerateSummary = false,
    regeneratingAgendaId = null,
    onRegenerateAgendaSummary,
    compact = false,
}: Props) {
    const { t } = useTranslations();
    const { formatTime, formatDateTime } = useFormatters();
    const lowConfidenceThreshold = useLowConfidenceThreshold();

    const [query, setQuery] = useState('');
    const [speakerFilter, setSpeakerFilter] = useState('');
    const [quickFilter, setQuickFilter] = useState<QuickFilter>('all');

    const [editingIndex, setEditingIndex] = useState<number | null>(null);
    const [editText, setEditText] = useState('');
    const [speakerMode, setSpeakerMode] = useState('');
    const [customSpeakerName, setCustomSpeakerName] = useState('');
    const [editAgendaId, setEditAgendaId] = useState('');
    const [saving, setSaving] = useState(false);

    const [showHistory, setShowHistory] = useState(false);
    const [editHistory, setEditHistory] = useState<SegmentEditRecord[]>([]);
    const [historyLoading, setHistoryLoading] = useState(false);

    const segments = useMemo(() => transcript?.segments ?? [], [transcript?.segments]);

    const annotated = useMemo(
        () =>
            segments.map((segment) => {
                const resolvedAgendaId =
                    segmentAgendaMap[segment.index] !== undefined
                        ? segmentAgendaMap[segment.index]
                        : (segment.agenda_item_id ?? null);

                return {
                    ...segment,
                    resolvedAgendaId,
                    speakerName: segmentSpeakerLabel(segment, t('transcripts.unattributed')),
                    unassignedSpeaker: !isSegmentAttributed(segment),
                    lowConfidence: isLowConfidence(segment.confidence, lowConfidenceThreshold),
                    edited: segmentIsEdited(segment),
                };
            }),
        [lowConfidenceThreshold, segmentAgendaMap, segments, t],
    );

    const speakerFilterItems = useMemo(() => {
        const names = new Set<string>();

        annotated.forEach((segment) => {
            if (segment.speaker?.trim()) {
                names.add(segment.speaker.trim());
            }
        });

        return [...names]
            .sort((a, b) => a.localeCompare(b))
            .map((name) => ({ value: name, label: name }));
    }, [annotated]);

    const visibleSegments = useMemo(() => {
        const needle = query.trim().toLowerCase();

        return annotated.filter((segment) => {
            if (quickFilter === 'unassigned' && !segment.unassignedSpeaker) {
                return false;
            }

            if (quickFilter === 'edited' && !segment.edited) {
                return false;
            }

            if (speakerFilter && segment.speakerName !== speakerFilter) {
                return false;
            }

            if (!needle) {
                return true;
            }

            return (
                segment.text.toLowerCase().includes(needle) ||
                segment.speakerName.toLowerCase().includes(needle)
            );
        });
    }, [annotated, query, quickFilter, speakerFilter]);

    const grouped = useMemo(() => {
        const byAgenda = new Map<string, typeof visibleSegments>();
        const unassigned: typeof visibleSegments = [];

        for (const segment of visibleSegments) {
            if (segment.resolvedAgendaId) {
                const list = byAgenda.get(segment.resolvedAgendaId) ?? [];
                list.push(segment);
                byAgenda.set(segment.resolvedAgendaId, list);
            } else {
                unassigned.push(segment);
            }
        }

        const groups: Array<{
            id: string | null;
            label: string;
            segments: typeof visibleSegments;
        }> = [];

        for (const item of agendaItems) {
            const list = byAgenda.get(item.id);
            if (!list || list.length === 0) {
                continue;
            }

            const num = item.item_number?.trim();
            groups.push({
                id: item.id,
                label: num ? `${num}. ${item.title}` : item.title,
                segments: list,
            });
        }

        if (unassigned.length > 0) {
            groups.push({
                id: null,
                label: t('minutes.transcript_outside_agenda'),
                segments: unassigned,
            });
        }

        return groups;
    }, [agendaItems, t, visibleSegments]);

    const speakerSelectItems = useMemo(() => {
        const items: Array<{ value: string; label: string }> = [
            { value: '__unassigned__', label: t('transcripts.unattributed') },
            { value: '__gallery__', label: t('transcripts.gallery') },
            { value: '__custom__', label: t('transcripts.custom_speaker_option') },
        ];

        for (const member of speakerOptions.members) {
            const roleSuffix =
                member.role === 'presiding_officer'
                    ? ` (${t('transcripts.role_presiding_officer')})`
                    : member.role === 'secretary'
                      ? ` (${t('transcripts.role_secretary')})`
                      : '';
            items.push({
                value: `member:${member.id}`,
                label: `${member.display_name}${roleSuffix}`,
            });
        }

        for (const guest of speakerOptions.guests) {
            const orgSuffix = guest.organization ? ` (${guest.organization})` : '';
            items.push({
                value: `guest:${guest.id}`,
                label: `${t('transcripts.guest_prefix')}: ${guest.name}${orgSuffix}`,
            });
        }

        return items;
    }, [speakerOptions.guests, speakerOptions.members, t]);

    const agendaSelectItems = useMemo(
        () =>
            agendaItems.map((item) => ({
                value: item.id,
                label: item.item_number?.trim() ? `${item.item_number}. ${item.title}` : item.title,
            })),
        [agendaItems],
    );

    function startInlineEdit(segment: (typeof annotated)[number]) {
        setEditingIndex(segment.index);
        setEditText(segment.text);
        setEditAgendaId(segment.resolvedAgendaId ?? '');
        setShowHistory(false);
        setEditHistory([]);

        if (!isSegmentAttributed(segment)) {
            setSpeakerMode('__unassigned__');
            setCustomSpeakerName('');
        } else if (segment.speaker_id) {
            setSpeakerMode(`member:${segment.speaker_id}`);
            setCustomSpeakerName('');
        } else if (segment.speaker_guest_id) {
            setSpeakerMode(`guest:${segment.speaker_guest_id}`);
            setCustomSpeakerName('');
        } else if (segment.speaker && segment.speaker === t('transcripts.gallery')) {
            setSpeakerMode('__gallery__');
            setCustomSpeakerName('');
        } else if (segment.speaker?.trim()) {
            setSpeakerMode('__custom__');
            setCustomSpeakerName(segment.speaker.trim());
        } else {
            setSpeakerMode('__unassigned__');
            setCustomSpeakerName('');
        }
    }

    function cancelInlineEdit() {
        setEditingIndex(null);
        setShowHistory(false);
        setEditHistory([]);
    }

    function toggleHistory(segmentIndex: number) {
        if (!transcript) {
            return;
        }

        if (showHistory) {
            setShowHistory(false);

            return;
        }

        setShowHistory(true);
        setHistoryLoading(true);

        void fetch(`/sessions/${sessionId}/transcript/${transcript.id}/segments/${segmentIndex}/edits`, {
            headers: { Accept: 'application/json' },
        })
            .then(async (response) => {
                if (!response.ok) {
                    return;
                }
                const data = (await response.json()) as { edits: SegmentEditRecord[] };
                setEditHistory(data.edits);
            })
            .finally(() => setHistoryLoading(false));
    }

    async function saveInlineEdit(segment: (typeof annotated)[number], overrideText?: string) {
        if (!transcript) {
            return;
        }

        const nextText = (overrideText ?? editText).trim();
        if (!nextText) {
            notifyError(t('transcripts.text_required'));

            return;
        }

        if (speakerMode === '__custom__' && customSpeakerName.trim() === '') {
            notifyError(t('transcripts.custom_speaker_required'));

            return;
        }

        setSaving(true);

        const body: Record<string, string | boolean | null> = {
            text: nextText,
            agenda_item_id: editAgendaId || null,
        };

        if (speakerMode === '__gallery__') {
            body.gallery = true;
        } else if (speakerMode === '__unassigned__') {
            body.unassign_speaker = true;
        } else if (speakerMode === '__custom__') {
            body.speaker_name = customSpeakerName.trim();
        } else if (speakerMode.startsWith('member:')) {
            body.speaker_id = speakerMode.slice('member:'.length);
        } else if (speakerMode.startsWith('guest:')) {
            body.speaker_guest_id = speakerMode.slice('guest:'.length);
        }

        try {
            const response = await fetch(
                `/sessions/${sessionId}/transcript/${transcript.id}/segments/${segment.index}`,
                {
                    method: 'PATCH',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN':
                            document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '',
                    },
                    body: JSON.stringify(body),
                },
            );

            if (!response.ok) {
                const payload = (await response.json().catch(() => null)) as { message?: string } | null;
                notifyError(payload?.message ?? t('transcripts.save_failed'));

                return;
            }

            setEditingIndex(null);
            notifySuccess(t('transcripts.segment_saved'));
            router.reload({
                only: ['transcript', 'segment_agenda_map', 'agenda_edit_timestamps'],
            });
        } catch {
            notifyError(t('transcripts.save_failed'));
        } finally {
            setSaving(false);
        }
    }

    if (!transcript || segments.length === 0) {
        return (
            <div className="p-6">
                <EmptyState
                    bare
                    title={t('transcripts.empty')}
                    description={t('minutes.transcript_empty_hint')}
                    action={
                        <Button variant="secondary" size="sm" asChild>
                            <Link href={`/sessions/${sessionId}/transcript`}>
                                {t('transcripts.open_full')}
                                <ArrowUpRight aria-hidden="true" className="size-3.5" />
                            </Link>
                        </Button>
                    }
                />
            </div>
        );
    }

    return (
        <div className="flex flex-col">
            <div className={cn('space-y-3 border-b border-line', compact ? 'p-4' : 'px-5 py-4')}>
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="flex flex-wrap items-center gap-1.5">
                        <FilterChip
                            active={quickFilter === 'all'}
                            onClick={() => setQuickFilter('all')}
                            label={`${t('transcripts.kind_all')} (${annotated.length})`}
                        />
                        <FilterChip
                            active={quickFilter === 'unassigned'}
                            onClick={() => setQuickFilter('unassigned')}
                            label={`${t('minutes.transcript_filter_unassigned')} (${annotated.filter((s) => s.unassignedSpeaker).length})`}
                        />
                        <FilterChip
                            active={quickFilter === 'edited'}
                            onClick={() => setQuickFilter('edited')}
                            label={`${t('transcripts.edited')} (${annotated.filter((s) => s.edited).length})`}
                        />
                    </div>
                    <Link
                        href={`/sessions/${sessionId}/transcript`}
                        className="inline-flex items-center gap-1 text-xs font-medium text-accent hover:underline"
                    >
                        {t('transcripts.open_full')}
                        <ArrowUpRight aria-hidden="true" className="size-3" />
                    </Link>
                </div>

                <div className={cn('flex gap-2', compact ? 'flex-col' : 'flex-col sm:flex-row')}>
                    <div className="relative min-w-0 flex-1">
                        <Search
                            aria-hidden="true"
                            className="pointer-events-none absolute top-1/2 left-3 size-3.5 -translate-y-1/2 text-ink-faint"
                        />
                        <Input
                            type="search"
                            value={query}
                            onChange={(event) => setQuery(event.target.value)}
                            placeholder={t('transcripts.search_placeholder')}
                            className="h-8 pl-8 text-xs"
                        />
                    </div>
                    <SimpleSelect
                        value={speakerFilter}
                        onValueChange={setSpeakerFilter}
                        noneLabel={t('transcripts.all_speakers')}
                        placeholder={t('transcripts.all_speakers')}
                        aria-label={t('transcripts.all_speakers')}
                        className={compact ? 'h-8 w-full text-xs' : 'h-8 text-xs sm:w-48'}
                        items={speakerFilterItems}
                    />
                </div>
            </div>

            {grouped.length === 0 ? (
                <div className="p-6">
                    <EmptyState bare title={t('transcripts.no_matching')} />
                </div>
            ) : (
                <div className={cn('divide-y divide-line', compact && 'max-h-[70vh] overflow-y-auto')}>
                    {grouped.map((group) => {
                        const isStale =
                            group.id !== null &&
                            isAgendaSummaryStale(
                                agendaEditTimestamps[group.id],
                                discussionSummaries[group.id],
                            );
                        const isRegenerating = group.id !== null && regeneratingAgendaId === group.id;

                        return (
                            <section key={group.id ?? 'unassigned'} className="divide-y divide-line">
                                <header className="sticky top-0 z-[1] flex flex-wrap items-center justify-between gap-2 bg-canvas-sunk/95 px-4 py-2.5 backdrop-blur-xs">
                                    <div className="flex min-w-0 flex-wrap items-center gap-2">
                                        <h3 className="truncate text-xs font-semibold text-ink">
                                            {group.label}
                                        </h3>
                                        <Badge variant="secondary">{group.segments.length}</Badge>
                                        {isStale ? (
                                            <Badge variant="warning">
                                                {t('minutes.transcript_edited_badge')}
                                            </Badge>
                                        ) : null}
                                    </div>
                                    {group.id !== null && canRegenerateSummary && onRegenerateAgendaSummary ? (
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="secondary"
                                            disabled={regeneratingAgendaId !== null}
                                            onClick={() => onRegenerateAgendaSummary(group.id!)}
                                            className="h-7 px-2.5 text-xs"
                                        >
                                            <RefreshCw
                                                aria-hidden="true"
                                                className={cn('size-3', isRegenerating && 'animate-spin')}
                                            />
                                            {isRegenerating
                                                ? t('minutes.regenerating_summary')
                                                : t('minutes.regenerate_agenda_summary')}
                                        </Button>
                                    ) : null}
                                </header>

                                <ul className="divide-y divide-line">
                                    {group.segments.map((segment) => {
                                        const isEditing = editingIndex === segment.index;
                                        const clock = segmentClock(
                                            transcript.started_at,
                                            segment.start,
                                            formatTime,
                                        );

                                        return (
                                            <li
                                                key={segment.index}
                                                className={cn(
                                                    'px-4 py-3.5 transition-colors',
                                                    isEditing && 'bg-surface-alt/70',
                                                    segment.lowConfidence &&
                                                        !segment.edited &&
                                                        'border-l-2 border-l-warning bg-warning-soft/30',
                                                )}
                                            >
                                                <div className="flex items-start gap-2.5">
                                                    <UserAvatar name={segment.speakerName} className="mt-0.5 size-7" />

                                                    <div className="min-w-0 flex-1">
                                                        <div className="flex flex-wrap items-center justify-between gap-2">
                                                            <div className="flex min-w-0 flex-wrap items-center gap-1.5">
                                                                <span
                                                                    className={cn(
                                                                        'text-xs font-semibold',
                                                                        segment.unassignedSpeaker
                                                                            ? 'text-ink-muted italic'
                                                                            : 'text-ink',
                                                                    )}
                                                                >
                                                                    {segment.speakerName}
                                                                </span>
                                                                <time
                                                                    dateTime={`PT${Math.floor(segment.start)}S`}
                                                                    className="font-mono text-2xs text-ink-faint"
                                                                >
                                                                    {clock}
                                                                </time>
                                                                {segment.edited ? (
                                                                    <Badge className="border-[var(--color-info-line)] bg-info-soft text-info">
                                                                        {t('transcripts.edited')}
                                                                    </Badge>
                                                                ) : null}
                                                                {segment.lowConfidence && !segment.edited ? (
                                                                    <Badge variant="warning">
                                                                        {t('transcripts.low_confidence')}
                                                                    </Badge>
                                                                ) : null}
                                                            </div>

                                                            {canCorrect && !isEditing ? (
                                                                <Button
                                                                    type="button"
                                                                    variant="ghost"
                                                                    size="sm"
                                                                    onClick={() => startInlineEdit(segment)}
                                                                    className="h-7 px-2 text-xs text-ink-muted hover:text-ink"
                                                                >
                                                                    <Pencil aria-hidden="true" className="size-3" />
                                                                    {t('minutes.edit_segment_inline')}
                                                                </Button>
                                                            ) : null}
                                                        </div>

                                                        {!isEditing ? (
                                                            <p className="mt-1.5 text-sm leading-6 text-ink">
                                                                {segment.text}
                                                            </p>
                                                        ) : (
                                                            <div className="mt-3 space-y-3 rounded-[var(--radius-md)] border border-line bg-surface p-3 shadow-[var(--shadow-xs)]">
                                                                <div
                                                                    className={cn(
                                                                        'grid gap-2.5',
                                                                        compact ? 'grid-cols-1' : 'sm:grid-cols-2',
                                                                    )}
                                                                >
                                                                    <label className="block">
                                                                        <span className="mb-1 block text-2xs font-medium text-ink-subtle">
                                                                            {t('transcripts.assign_speaker')}
                                                                        </span>
                                                                        <SimpleSelect
                                                                            value={speakerMode}
                                                                            onValueChange={setSpeakerMode}
                                                                            items={speakerSelectItems}
                                                                            className="h-8 text-xs"
                                                                        />
                                                                    </label>

                                                                    <label className="block">
                                                                        <span className="mb-1 block text-2xs font-medium text-ink-subtle">
                                                                            {t('transcripts.agenda_item')}
                                                                        </span>
                                                                        <SimpleSelect
                                                                            value={editAgendaId}
                                                                            onValueChange={setEditAgendaId}
                                                                            noneLabel={t('transcripts.no_agenda')}
                                                                            items={agendaSelectItems}
                                                                            className="h-8 text-xs"
                                                                        />
                                                                    </label>
                                                                </div>

                                                                {speakerMode === '__custom__' ? (
                                                                    <label className="block">
                                                                        <span className="mb-1 block text-2xs font-medium text-ink-subtle">
                                                                            {t('transcripts.custom_speaker_label')}
                                                                        </span>
                                                                        <Input
                                                                            value={customSpeakerName}
                                                                            onChange={(event) =>
                                                                                setCustomSpeakerName(event.target.value)
                                                                            }
                                                                            placeholder={t(
                                                                                'transcripts.custom_speaker_placeholder',
                                                                            )}
                                                                            className="h-8 text-xs"
                                                                        />
                                                                    </label>
                                                                ) : null}

                                                                <label className="block">
                                                                    <span className="mb-1 block text-2xs font-medium text-ink-subtle">
                                                                        {t('transcripts.current_text')}
                                                                    </span>
                                                                    <Textarea
                                                                        value={editText}
                                                                        onChange={(event) => setEditText(event.target.value)}
                                                                        rows={3}
                                                                        className="text-sm leading-6"
                                                                    />
                                                                </label>

                                                                {typeof segment.original_text === 'string' &&
                                                                editText !== segment.original_text ? (
                                                                    <div className="space-y-1.5 rounded-[var(--radius-sm)] border border-line bg-canvas-sunk/50 p-2.5">
                                                                        <div className="flex items-center justify-between gap-2">
                                                                            <span className="text-2xs font-medium text-ink-subtle">
                                                                                {t('transcripts.word_diff')}
                                                                            </span>
                                                                            <button
                                                                                type="button"
                                                                                onClick={() =>
                                                                                    void saveInlineEdit(
                                                                                        segment,
                                                                                        segment.original_text,
                                                                                    )
                                                                                }
                                                                                disabled={saving}
                                                                                className="inline-flex items-center gap-1 text-2xs font-medium text-accent hover:underline"
                                                                            >
                                                                                <RotateCcw className="size-3" />
                                                                                {t('transcripts.restore_original')}
                                                                            </button>
                                                                        </div>
                                                                        <InlineWordDiff
                                                                            original={segment.original_text}
                                                                            current={editText}
                                                                        />
                                                                    </div>
                                                                ) : null}

                                                                <div className="flex flex-wrap items-center justify-between gap-2 pt-1">
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => toggleHistory(segment.index)}
                                                                        className="inline-flex items-center gap-1 text-xs text-ink-muted hover:text-ink"
                                                                    >
                                                                        <History className="size-3.5" />
                                                                        {t('transcripts.edit_history')}
                                                                    </button>

                                                                    <div className="flex items-center gap-2">
                                                                        <Button
                                                                            type="button"
                                                                            variant="ghost"
                                                                            size="sm"
                                                                            disabled={saving}
                                                                            onClick={cancelInlineEdit}
                                                                            className="h-7 px-2.5 text-xs"
                                                                        >
                                                                            <X className="size-3.5" />
                                                                            {t('transcripts.cancel')}
                                                                        </Button>
                                                                        <Button
                                                                            type="button"
                                                                            variant="primary"
                                                                            size="sm"
                                                                            disabled={saving}
                                                                            onClick={() => void saveInlineEdit(segment)}
                                                                            className="h-7 px-3 text-xs"
                                                                        >
                                                                            <Check className="size-3.5" />
                                                                            {saving
                                                                                ? t('transcripts.saving')
                                                                                : t('transcripts.save_correction')}
                                                                        </Button>
                                                                    </div>
                                                                </div>

                                                                {showHistory ? (
                                                                    <div className="border-t border-line pt-2.5">
                                                                        {historyLoading ? (
                                                                            <p className="text-xs text-ink-faint">
                                                                                {t('transcripts.saving')}
                                                                            </p>
                                                                        ) : editHistory.length === 0 ? (
                                                                            <p className="text-xs text-ink-faint">
                                                                                {t('transcripts.edit_history_empty')}
                                                                            </p>
                                                                        ) : (
                                                                            <ol className="space-y-1.5">
                                                                                {editHistory.map((edit) => (
                                                                                    <li
                                                                                        key={edit.id}
                                                                                        className="border-l-2 border-line pl-2.5 text-xs text-ink-muted"
                                                                                    >
                                                                                        <p className="font-medium text-ink">
                                                                                            {t(
                                                                                                `transcripts.edit_field_${edit.field}`,
                                                                                            )}
                                                                                            {edit.user_name
                                                                                                ? ` · ${edit.user_name}`
                                                                                                : ''}
                                                                                        </p>
                                                                                        <p className="font-mono text-2xs text-ink-faint">
                                                                                            {formatDateTime(
                                                                                                edit.created_at,
                                                                                            )}
                                                                                        </p>
                                                                                        <p className="mt-0.5">
                                                                                            {edit.old_value || EMPTY_VALUE}{' '}
                                                                                            →{' '}
                                                                                            {edit.new_value || EMPTY_VALUE}
                                                                                        </p>
                                                                                    </li>
                                                                                ))}
                                                                            </ol>
                                                                        )}
                                                                    </div>
                                                                ) : null}
                                                            </div>
                                                        )}
                                                    </div>
                                                </div>
                                            </li>
                                        );
                                    })}
                                </ul>
                            </section>
                        );
                    })}
                </div>
            )}
        </div>
    );
}

function FilterChip({ active, onClick, label }: { active: boolean; onClick: () => void; label: string }) {
    return (
        <button
            type="button"
            onClick={onClick}
            aria-pressed={active}
            className={cn(
                'rounded-full border px-2.5 py-0.5 text-2xs font-medium transition-colors',
                active
                    ? 'border-ink bg-ink text-ink-inverse'
                    : 'border-line bg-surface text-ink-muted hover:bg-canvas-sunk hover:text-ink',
            )}
        >
            {label}
        </button>
    );
}

function InlineWordDiff({ original, current }: { original: string; current: string }) {
    const tokens = diffWords(original, current);

    return (
        <p className="text-xs leading-5 text-ink">
            {tokens.map((token, index) => {
                if (token.type === 'equal') {
                    return <span key={`${token.type}-${index}`}>{token.value}</span>;
                }

                if (token.type === 'removed') {
                    return (
                        <del
                            key={`${token.type}-${index}`}
                            className="rounded-sm bg-critical-soft text-critical line-through decoration-critical"
                        >
                            {token.value}
                        </del>
                    );
                }

                return (
                    <ins
                        key={`${token.type}-${index}`}
                        className="rounded-sm bg-success-soft text-success no-underline"
                    >
                        {token.value}
                    </ins>
                );
            })}
        </p>
    );
}
