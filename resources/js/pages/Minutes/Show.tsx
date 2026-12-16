import { AiContent } from '@/components/ai/AiContent';
import {
    extractMinutesHeadings,
    MinutesDocumentRenderer,
} from '@/components/minutes/MinutesDocumentRenderer';
import {
    type DiscussionSummaryMeta,
    MinutesTranscriptPanel,
    type MinutesTranscriptAgendaItem,
    type MinutesTranscriptData,
    type SpeakerOptions,
} from '@/components/minutes/MinutesTranscriptPanel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { EmptyState } from '@/components/ui/empty-state';
import { notifyError, notifySuccess } from '@/components/ui/flash';
import { Notice } from '@/components/ui/notice';
import { Panel, PanelBody, PanelHead, PanelTitle } from '@/components/ui/panel';
import { StatusChip, toneForState } from '@/components/ui/status';
import { Tabs, TabsList, TabsTrigger } from '@/components/ui/tabs';
import AppLayout from '@/layouts/AppLayout';
import { EMPTY_VALUE, useFormatters } from '@/lib/format';
import { useTranslations } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import {
    Archive,
    ArrowUpRight,
    AudioLines,
    Check,
    CheckCircle2,
    ClipboardCheck,
    Copy,
    Download,
    FileText,
    Link2,
    List,
    MoreHorizontal,
    Pencil,
    RefreshCw,
    Sparkles,
    Stamp,
    Vote,
    type LucideIcon,
} from 'lucide-react';
import { type ReactNode, useMemo, useState } from 'react';

type VoteTally = {
    agenda_item_id: string | null;
    title: string;
    voting_round: number;
    yes: number;
    no: number;
    abstain: number;
    inhibit?: number;
};

type AiSuggestion = {
    id: string;
    text: string;
    type?: string;
    confirmed: boolean;
};

type AiActionItem = {
    id: string;
    text: string;
    confirmed: boolean;
};

type MinutesDetail = {
    id: string;
    status: string;
    status_label: string;
    revision: number;
    content: string | null;
    ai_draft: string | null;
    ai_banner: string;
    ai_metadata: {
        vote_tallies?: VoteTally[];
        suggestions?: AiSuggestion[];
        action_items?: AiActionItem[];
        discussion_summaries_skipped?: boolean;
        discussion_summaries_reason?: string | null;
        discussion_summaries?: Record<string, DiscussionSummaryMeta>;
    };
    session: { id: string; session_number: string; title: string } | null;
    preparer: string | null;
    reviewer: string | null;
    approver: string | null;
    updated_at?: string | null;
    reviewed_at?: string | null;
    finalized_at?: string | null;
    archived_at?: string | null;
    has_ai_draft: boolean;
    is_ai_draft_status: boolean;
    allows_draft_generation?: boolean;
};

type Props = {
    minutes: MinutesDetail;
    can: Record<string, boolean>;
    transcript?: MinutesTranscriptData | null;
    agenda_items?: MinutesTranscriptAgendaItem[];
    segment_agenda_map?: Record<number, string | null>;
    agenda_edit_timestamps?: Record<string, string>;
    speaker_options?: SpeakerOptions;
};

type PrimaryAction = {
    key: 'accept-draft' | 'review' | 'approve' | 'finalize' | 'generate-draft';
    label: string;
    icon: LucideIcon;
};

const WORKFLOW_STAGES = [
    { key: 'draft', labelKey: 'minutes.stage_draft' },
    { key: 'ai-draft', labelKey: 'minutes.stage_ai_draft' },
    { key: 'secretariat', labelKey: 'minutes.stage_secretariat' },
    { key: 'reviewed', labelKey: 'minutes.stage_reviewed' },
    { key: 'approved', labelKey: 'minutes.stage_approved' },
    { key: 'final', labelKey: 'minutes.stage_final' },
] as const;

function resolveStageIndex(status: string): number {
    const normalized = status.toLowerCase().replaceAll('_', '-');

    if (normalized === 'ai-draft') {
        return 1;
    }

    if (normalized === 'secretariat-review' || normalized === 'edit') {
        return 2;
    }

    if (normalized === 'review') {
        return 3;
    }

    if (normalized === 'approval') {
        return 4;
    }

    if (normalized === 'final-minutes' || normalized === 'archive') {
        return 5;
    }

    return 0;
}

function DetailRow({ label, children }: { label: string; children: ReactNode }) {
    return (
        <div className="flex items-start justify-between gap-4 border-b border-line py-2.5 last:border-b-0">
            <dt className="shrink-0 text-xs text-ink-subtle">{label}</dt>
            <dd className="min-w-0 text-right text-xs font-medium text-ink">{children}</dd>
        </div>
    );
}

function WorkflowStepper({ status, statusLabel }: { status: string; statusLabel: string }) {
    const { t } = useTranslations();
    const isArchived = status.toLowerCase().replaceAll('_', '-') === 'archive';
    const currentIndex = resolveStageIndex(status);

    return (
        <nav
            aria-label={t('minutes.workflow_progress')}
            className="rounded-[var(--radius-lg)] border border-line bg-surface px-4 py-3 shadow-[var(--shadow-xs)]"
        >
            <div className="flex flex-wrap items-center justify-between gap-3">
                <ol className="flex flex-1 flex-wrap items-center gap-y-2">
                    {WORKFLOW_STAGES.map((stage, index) => {
                        const completed = isArchived || index < currentIndex;
                        const active = !isArchived && index === currentIndex;

                        return (
                            <li
                                key={stage.key}
                                className={cn(
                                    'flex items-center gap-2',
                                    index < WORKFLOW_STAGES.length - 1 && 'min-w-0 flex-1',
                                )}
                            >
                                <div className="flex shrink-0 items-center gap-2">
                                    <span
                                        aria-hidden="true"
                                        className={cn(
                                            'flex size-5 items-center justify-center rounded-full border text-2xs font-semibold tabular-nums transition-colors',
                                            completed && 'border-success bg-success text-ink-inverse',
                                            active && 'border-accent bg-accent-soft text-accent ring-2 ring-accent/20',
                                            !completed && !active && 'border-line-strong bg-surface text-ink-faint',
                                        )}
                                    >
                                        {completed ? <Check className="size-3" strokeWidth={2.5} /> : index + 1}
                                    </span>
                                    <span
                                        className={cn(
                                            'text-xs whitespace-nowrap',
                                            active && 'font-semibold text-ink',
                                            completed && 'font-medium text-ink-muted',
                                            !completed && !active && 'text-ink-faint',
                                        )}
                                    >
                                        {t(stage.labelKey)}
                                    </span>
                                </div>
                                {index < WORKFLOW_STAGES.length - 1 ? (
                                    <span
                                        aria-hidden="true"
                                        className={cn(
                                            'mx-2 hidden h-px min-w-4 flex-1 sm:block',
                                            completed ? 'bg-success/50' : 'bg-line',
                                        )}
                                    />
                                ) : null}
                            </li>
                        );
                    })}
                </ol>
                {isArchived ? (
                    <StatusChip tone="closed" size="sm">
                        {statusLabel}
                    </StatusChip>
                ) : null}
            </div>
        </nav>
    );
}

function SuggestionPanel({
    title,
    items,
    canConfirm,
    disabled,
    onConfirm,
}: {
    title: string;
    items: Array<AiSuggestion | AiActionItem>;
    canConfirm: boolean;
    disabled: boolean;
    onConfirm: (id: string) => void;
}) {
    const { t } = useTranslations();
    const pendingCount = items.filter((item) => !item.confirmed).length;

    return (
        <Panel>
            <PanelHead sunk>
                <div className="flex items-center gap-2">
                    <Sparkles aria-hidden="true" className="size-4 text-[var(--color-machine-ink)]" strokeWidth={1.75} />
                    <PanelTitle>{title}</PanelTitle>
                </div>
                {pendingCount > 0 ? (
                    <Badge variant="secondary">{t('minutes.pending_count', { count: pendingCount })}</Badge>
                ) : null}
            </PanelHead>
            <PanelBody className="p-0">
                <AiContent showBadge={false} className="rounded-none border-0">
                    <ul className="-mx-3 -my-3 divide-y divide-[var(--color-machine-line)]/50">
                        {items.map((item) => (
                            <li
                                key={item.id}
                                className="flex flex-wrap items-start justify-between gap-3 px-4 py-3 text-sm"
                            >
                                <div className="min-w-0 flex-1 space-y-1">
                                    <span className="inline-block font-mono text-2xs font-medium tracking-[0.04em] text-[var(--color-machine-ink)] uppercase">
                                        {t('minutes.ai_suggested_label')}
                                    </span>
                                    <p className="leading-relaxed text-ink">{item.text}</p>
                                </div>
                                <div className="shrink-0 self-center">
                                    {item.confirmed ? (
                                        <Badge variant="success">
                                            <Check aria-hidden="true" strokeWidth={2.25} />
                                            {t('minutes.confirmed_badge')}
                                        </Badge>
                                    ) : canConfirm ? (
                                        <Button
                                            size="sm"
                                            variant="secondary"
                                            disabled={disabled}
                                            onClick={() => onConfirm(item.id)}
                                        >
                                            {t('minutes.confirm_suggestion')}
                                        </Button>
                                    ) : null}
                                </div>
                            </li>
                        ))}
                    </ul>
                </AiContent>
            </PanelBody>
        </Panel>
    );
}

export default function MinutesShow({
    minutes,
    can,
    transcript = null,
    agenda_items = [],
    segment_agenda_map = {},
    agenda_edit_timestamps = {},
    speaker_options = { members: [], guests: [] },
}: Props) {
    const { t } = useTranslations();
    const { formatDateTime, formatNumber } = useFormatters();
    const [mainTab, setMainTab] = useState<'record' | 'transcript'>('record');
    const [viewMode, setViewMode] = useState<'formatted' | 'raw'>('formatted');
    const [processingAction, setProcessingAction] = useState<string | null>(null);
    const [regeneratingAgendaId, setRegeneratingAgendaId] = useState<string | null>(null);
    const [copiedText, setCopiedText] = useState(false);

    const voteTallies = minutes.ai_metadata.vote_tallies ?? [];
    const suggestions = minutes.ai_metadata.suggestions ?? [];
    const actionItems = minutes.ai_metadata.action_items ?? [];
    const discussionSummaries = useMemo(
        () => minutes.ai_metadata.discussion_summaries ?? {},
        [minutes.ai_metadata.discussion_summaries],
    );
    const discussionSkipped = Boolean(minutes.ai_metadata.discussion_summaries_skipped);
    const discussionSkipReason = minutes.ai_metadata.discussion_summaries_reason ?? null;
    const showAiBanner = minutes.has_ai_draft || minutes.is_ai_draft_status;
    const isBusy = processingAction !== null || regeneratingAgendaId !== null;
    const transcriptCount = transcript?.segments.length ?? 0;

    const agendaIdsWithSpeech = useMemo(() => {
        const ids = new Set<string>();
        Object.values(segment_agenda_map).forEach((itemId) => {
            if (itemId) {
                ids.add(itemId);
            }
        });
        (transcript?.segments ?? []).forEach((segment) => {
            if (segment.agenda_item_id) {
                ids.add(segment.agenda_item_id);
            }
        });
        return ids;
    }, [segment_agenda_map, transcript?.segments]);

    const staleAgendaIds = useMemo(() => {
        const ids = new Set<string>();
        for (const item of agenda_items) {
            const editedAt = agenda_edit_timestamps[item.id];
            if (!editedAt) {
                continue;
            }
            const summarizedAt = discussionSummaries[item.id]?.summarized_at;
            if (!summarizedAt || new Date(editedAt).getTime() > new Date(summarizedAt).getTime()) {
                ids.add(item.id);
            }
        }
        return ids;
    }, [agenda_edit_timestamps, agenda_items, discussionSummaries]);

    const wordCount = useMemo(() => {
        if (!minutes.content) {
            return 0;
        }
        const trimmed = minutes.content.trim();
        return trimmed === '' ? 0 : trimmed.split(/\s+/).length;
    }, [minutes.content]);

    const headings = useMemo(() => {
        if (!minutes.content) {
            return [];
        }
        return extractMinutesHeadings(minutes.content);
    }, [minutes.content]);

    function transition(path: string) {
        router.post(
            `/minutes/${minutes.id}/${path}`,
            {},
            {
                preserveScroll: true,
                onStart: () => setProcessingAction(path),
                onFinish: () => setProcessingAction(null),
            },
        );
    }

    function archiveMinutes() {
        if (!window.confirm(t('minutes.archive_confirm'))) {
            return;
        }
        transition('archive');
    }

    function confirmSuggestion(id: string, type: 'motion' | 'action_item') {
        router.post(
            `/minutes/${minutes.id}/confirm-suggestion`,
            { suggestion_id: id, type },
            {
                preserveScroll: true,
                onStart: () => setProcessingAction(`confirm-${id}`),
                onFinish: () => setProcessingAction(null),
            },
        );
    }

    function regenerateAgendaSummary(agendaItemId: string) {
        router.post(
            `/minutes/${minutes.id}/agenda/${agendaItemId}/regenerate-summary`,
            {},
            {
                preserveScroll: true,
                onStart: () => setRegeneratingAgendaId(agendaItemId),
                onFinish: () => setRegeneratingAgendaId(null),
            },
        );
    }

    async function copyLink() {
        try {
            await navigator.clipboard.writeText(window.location.href);
            notifySuccess(t('documents.link_copied'));
        } catch {
            notifyError(t('minutes.copy_failed'));
        }
    }

    async function copyText() {
        if (!minutes.content) {
            return;
        }
        try {
            await navigator.clipboard.writeText(minutes.content);
            setCopiedText(true);
            notifySuccess(t('minutes.text_copied'));
            window.setTimeout(() => setCopiedText(false), 1800);
        } catch {
            notifyError(t('minutes.copy_failed'));
        }
    }

    let primaryAction: PrimaryAction | null = null;
    if (can.acceptDraft) {
        primaryAction = { key: 'accept-draft', label: t('minutes.accept_draft'), icon: CheckCircle2 };
    } else if (can.review) {
        primaryAction = { key: 'review', label: t('minutes.mark_reviewed'), icon: ClipboardCheck };
    } else if (can.approve) {
        primaryAction = { key: 'approve', label: t('minutes.approve'), icon: CheckCircle2 };
    } else if (can.finalize) {
        primaryAction = { key: 'finalize', label: t('minutes.finalize'), icon: Stamp };
    } else if (can.generateDraft && !minutes.has_ai_draft) {
        primaryAction = { key: 'generate-draft', label: t('minutes.generate_draft'), icon: Sparkles };
    }

    const showOverflowGenerate = Boolean(can.generateDraft && primaryAction?.key !== 'generate-draft');
    const showOverflowReview = Boolean(can.review && primaryAction?.key !== 'review');
    const showOverflowApprove = Boolean(can.approve && primaryAction?.key !== 'approve');
    const showOverflowFinalize = Boolean(can.finalize && primaryAction?.key !== 'finalize');

    const toggleClass = (active: boolean) =>
        cn(
            'inline-flex h-7 items-center rounded-[var(--radius-sm)] px-2.5 text-xs transition-all',
            active
                ? 'bg-surface font-medium text-ink shadow-[var(--shadow-xs)]'
                : 'text-ink-muted hover:text-ink',
        );

    return (
        <AppLayout title={minutes.session?.title ?? t('minutes.title')}>
            <div className="mx-auto flex max-w-6xl flex-col gap-5">
                <header className="flex flex-col gap-4">
                    <p className="text-eyebrow text-ink-faint">
                        <Link href="/minutes" className="hover:text-ink">
                            {t('nav.minutes')}
                        </Link>
                        <span aria-hidden="true"> / </span>
                        <span>{minutes.session?.session_number ?? t('minutes.title')}</span>
                    </p>

                    <div className="flex flex-wrap items-start justify-between gap-x-6 gap-y-4">
                        <div className="min-w-0 max-w-3xl">
                            <div className="flex flex-wrap items-center gap-2.5">
                                <h1 className="text-2xl font-bold tracking-tight text-ink">
                                    {minutes.session?.title ?? t('minutes.title')}
                                </h1>
                                <StatusChip tone={toneForState(minutes.status)}>{minutes.status_label}</StatusChip>
                                <Badge variant="secondary">{t('minutes.revision', { number: minutes.revision })}</Badge>
                            </div>

                            <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1 text-sm text-ink-muted">
                                {minutes.session ? (
                                    <Link
                                        href={`/sessions/${minutes.session.id}`}
                                        className="inline-flex items-center gap-1 font-medium text-ink hover:text-accent"
                                    >
                                        <span className="font-mono text-xs">{minutes.session.session_number}</span>
                                        <ArrowUpRight aria-hidden="true" className="size-3.5" strokeWidth={1.75} />
                                    </Link>
                                ) : null}

                                {minutes.updated_at ? (
                                    <>
                                        {minutes.session ? (
                                            <span aria-hidden="true" className="text-ink-faint">
                                                ·
                                            </span>
                                        ) : null}
                                        <span>
                                            {t('minutes.updated_at')}: {formatDateTime(minutes.updated_at)}
                                        </span>
                                    </>
                                ) : null}

                                {wordCount > 0 ? (
                                    <>
                                        <span aria-hidden="true" className="text-ink-faint">
                                            ·
                                        </span>
                                        <span className="tabular">
                                            {t('minutes.word_count', { count: formatNumber(wordCount) })}
                                        </span>
                                    </>
                                ) : null}
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            {can.update ? (
                                <Button variant="secondary" size="sm" asChild>
                                    <Link href={`/minutes/${minutes.id}/edit`}>
                                        <Pencil aria-hidden="true" strokeWidth={1.75} />
                                        {t('minutes.edit')}
                                    </Link>
                                </Button>
                            ) : null}

                            {can.download ? (
                                <Button variant="secondary" size="sm" asChild>
                                    <a href={`/minutes/${minutes.id}/pdf`}>
                                        <Download aria-hidden="true" strokeWidth={1.75} />
                                        {t('minutes.download_pdf')}
                                    </a>
                                </Button>
                            ) : null}

                            {primaryAction ? (
                                <Button
                                    variant="primary"
                                    size="sm"
                                    disabled={isBusy}
                                    onClick={() => transition(primaryAction.key)}
                                >
                                    <primaryAction.icon aria-hidden="true" strokeWidth={1.75} />
                                    {primaryAction.label}
                                </Button>
                            ) : null}

                            <DropdownMenu>
                                <DropdownMenuTrigger asChild>
                                    <Button
                                        variant="secondary"
                                        size="icon-sm"
                                        aria-label={t('minutes.more_actions')}
                                        disabled={isBusy}
                                    >
                                        <MoreHorizontal aria-hidden="true" strokeWidth={1.75} />
                                    </Button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end">
                                    {showOverflowGenerate ? (
                                        <DropdownMenuItem onSelect={() => transition('generate-draft')}>
                                            {minutes.has_ai_draft ? (
                                                <RefreshCw aria-hidden="true" strokeWidth={1.75} />
                                            ) : (
                                                <Sparkles aria-hidden="true" strokeWidth={1.75} />
                                            )}
                                            {minutes.has_ai_draft
                                                ? t('minutes.regenerate_draft')
                                                : t('minutes.generate_draft')}
                                        </DropdownMenuItem>
                                    ) : null}

                                    {showOverflowReview ? (
                                        <DropdownMenuItem onSelect={() => transition('review')}>
                                            <ClipboardCheck aria-hidden="true" strokeWidth={1.75} />
                                            {t('minutes.mark_reviewed')}
                                        </DropdownMenuItem>
                                    ) : null}

                                    {showOverflowApprove ? (
                                        <DropdownMenuItem onSelect={() => transition('approve')}>
                                            <CheckCircle2 aria-hidden="true" strokeWidth={1.75} />
                                            {t('minutes.approve')}
                                        </DropdownMenuItem>
                                    ) : null}

                                    {showOverflowFinalize ? (
                                        <DropdownMenuItem onSelect={() => transition('finalize')}>
                                            <Stamp aria-hidden="true" strokeWidth={1.75} />
                                            {t('minutes.finalize')}
                                        </DropdownMenuItem>
                                    ) : null}

                                    {(showOverflowGenerate ||
                                        showOverflowReview ||
                                        showOverflowApprove ||
                                        showOverflowFinalize) ? (
                                        <DropdownMenuSeparator />
                                    ) : null}

                                    <DropdownMenuItem onSelect={() => void copyLink()}>
                                        <Link2 aria-hidden="true" strokeWidth={1.75} />
                                        {t('minutes.copy_link')}
                                    </DropdownMenuItem>

                                    {can.archive ? (
                                        <>
                                            <DropdownMenuSeparator />
                                            <DropdownMenuItem onSelect={archiveMinutes}>
                                                <Archive aria-hidden="true" strokeWidth={1.75} />
                                                {t('minutes.archive')}
                                            </DropdownMenuItem>
                                        </>
                                    ) : null}
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </div>
                    </div>

                    <WorkflowStepper status={minutes.status} statusLabel={minutes.status_label} />
                </header>

                <div className="grid grid-cols-1 items-start gap-6 lg:grid-cols-[minmax(0,1fr)_320px]">
                    <div className="min-w-0 space-y-5">
                        {showAiBanner ? (
                            <AiContent>
                                <p className="font-medium">{minutes.ai_banner}</p>
                            </AiContent>
                        ) : null}

                        {discussionSkipped ? (
                            <Notice tone="caution">
                                <p className="font-medium">{t('minutes.discussion_skipped_title')}</p>
                                <p className="mt-1">
                                    {discussionSkipReason === 'chat_unavailable'
                                        ? t('minutes.discussion_skipped_unavailable')
                                        : t('minutes.discussion_skipped_failed')}
                                </p>
                            </Notice>
                        ) : null}

                        {can.draftLocked ? <Notice tone="info">{t('minutes.regenerate_locked')}</Notice> : null}

                        {can.viewTranscript && minutes.session ? (
                            <div className="flex flex-wrap items-center justify-between gap-3">
                                <Tabs
                                    value={mainTab}
                                    onValueChange={(value) =>
                                        setMainTab(value === 'transcript' ? 'transcript' : 'record')
                                    }
                                    className="gap-0"
                                >
                                    <TabsList>
                                        <TabsTrigger value="record">
                                            <FileText aria-hidden="true" strokeWidth={1.75} />
                                            {t('minutes.tab_record')}
                                        </TabsTrigger>
                                        <TabsTrigger value="transcript">
                                            <AudioLines aria-hidden="true" strokeWidth={1.75} />
                                            {t('minutes.tab_transcript')}
                                            <Badge variant="secondary" className="ml-0.5 tabular">
                                                {transcriptCount}
                                            </Badge>
                                        </TabsTrigger>
                                    </TabsList>
                                </Tabs>

                                {staleAgendaIds.size > 0 ? (
                                    <Badge variant="warning">
                                        {t('minutes.stale_summaries_count', { count: staleAgendaIds.size })}
                                    </Badge>
                                ) : null}
                            </div>
                        ) : null}

                        {mainTab === 'transcript' && can.viewTranscript && minutes.session ? (
                            <Panel>
                                <PanelHead sunk>
                                    <div className="flex items-center gap-2">
                                        <AudioLines aria-hidden="true" className="size-4 text-ink-muted" strokeWidth={1.75} />
                                        <PanelTitle>{t('minutes.tab_transcript')}</PanelTitle>
                                        {transcriptCount > 0 ? (
                                            <Badge variant="secondary" className="tabular">
                                                {transcriptCount}
                                            </Badge>
                                        ) : null}
                                    </div>
                                </PanelHead>
                                <PanelBody className="p-0">
                                    <MinutesTranscriptPanel
                                        sessionId={minutes.session.id}
                                        transcript={transcript}
                                        agendaItems={agenda_items}
                                        segmentAgendaMap={segment_agenda_map}
                                        agendaEditTimestamps={agenda_edit_timestamps}
                                        discussionSummaries={discussionSummaries}
                                        speakerOptions={speaker_options}
                                        canCorrect={Boolean(can.correctTranscript)}
                                        canRegenerateSummary={Boolean(can.regenerateAgendaSummary)}
                                        regeneratingAgendaId={regeneratingAgendaId}
                                        onRegenerateAgendaSummary={regenerateAgendaSummary}
                                    />
                                </PanelBody>
                            </Panel>
                        ) : (
                        <Panel>
                            <PanelHead sunk>
                                <div className="flex items-center gap-2">
                                    <FileText aria-hidden="true" className="size-4 text-ink-muted" strokeWidth={1.75} />
                                    <PanelTitle>{t('minutes.form_record')}</PanelTitle>
                                    {wordCount > 0 ? (
                                        <Badge variant="secondary" className="tabular">
                                            {t('minutes.word_count', { count: formatNumber(wordCount) })}
                                        </Badge>
                                    ) : null}
                                </div>

                                {minutes.content ? (
                                    <div className="flex items-center gap-2">
                                        <div
                                            role="group"
                                            aria-label={t('minutes.form_record')}
                                            className="inline-flex items-center gap-0.5 rounded-[var(--radius-md)] border border-line bg-canvas-sunk p-0.5"
                                        >
                                            <button
                                                type="button"
                                                onClick={() => setViewMode('formatted')}
                                                aria-pressed={viewMode === 'formatted'}
                                                className={toggleClass(viewMode === 'formatted')}
                                            >
                                                {t('minutes.view_formatted')}
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setViewMode('raw')}
                                                aria-pressed={viewMode === 'raw'}
                                                className={toggleClass(viewMode === 'raw')}
                                            >
                                                {t('minutes.view_raw')}
                                            </button>
                                        </div>

                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            onClick={() => void copyText()}
                                        >
                                            {copiedText ? (
                                                <Check aria-hidden="true" className="text-success" strokeWidth={2} />
                                            ) : (
                                                <Copy aria-hidden="true" strokeWidth={1.75} />
                                            )}
                                            <span className="hidden sm:inline">{t('minutes.copy_text')}</span>
                                        </Button>
                                    </div>
                                ) : null}
                            </PanelHead>

                            <PanelBody className="p-6 sm:p-8">
                                {minutes.content ? (
                                    viewMode === 'formatted' ? (
                                        <MinutesDocumentRenderer
                                            content={minutes.content}
                                            aiBanner={showAiBanner ? minutes.ai_banner : undefined}
                                            agendaItems={agenda_items}
                                            staleAgendaIds={staleAgendaIds}
                                            agendaIdsWithSpeech={agendaIdsWithSpeech}
                                            canRegenerateSummary={Boolean(can.regenerateAgendaSummary)}
                                            regeneratingAgendaId={regeneratingAgendaId}
                                            onRegenerateAgendaSummary={regenerateAgendaSummary}
                                        />
                                    ) : (
                                        <pre className="overflow-x-auto rounded-[var(--radius-md)] border border-line bg-surface-alt p-4 font-mono text-xs leading-6 whitespace-pre-wrap text-ink">
                                            {minutes.content}
                                        </pre>
                                    )
                                ) : (
                                    <EmptyState
                                        bare
                                        icon={FileText}
                                        title={t('minutes.no_content')}
                                        description={t('minutes.no_content_hint')}
                                    />
                                )}
                            </PanelBody>
                        </Panel>
                        )}

                        {suggestions.length > 0 ? (
                            <SuggestionPanel
                                title={t('minutes.ai_suggested_motions')}
                                items={suggestions}
                                canConfirm={Boolean(can.update)}
                                disabled={isBusy}
                                onConfirm={(id) => confirmSuggestion(id, 'motion')}
                            />
                        ) : null}

                        {actionItems.length > 0 ? (
                            <SuggestionPanel
                                title={t('minutes.ai_action_items')}
                                items={actionItems}
                                canConfirm={Boolean(can.update)}
                                disabled={isBusy}
                                onConfirm={(id) => confirmSuggestion(id, 'action_item')}
                            />
                        ) : null}
                    </div>

                    <aside className="space-y-4 lg:sticky lg:top-6">
                        {voteTallies.length > 0 ? (
                            <Panel>
                                <PanelHead sunk>
                                    <div className="flex items-center gap-2">
                                        <Vote aria-hidden="true" className="size-4 text-ink-muted" strokeWidth={1.75} />
                                        <PanelTitle>{t('minutes.official_vote_tallies')}</PanelTitle>
                                    </div>
                                    <Badge variant="secondary" className="tabular">
                                        {voteTallies.length}
                                    </Badge>
                                </PanelHead>
                                <PanelBody className="divide-y divide-line p-0">
                                    {voteTallies.map((tally) => {
                                        const inhibit = tally.inhibit ?? 0;
                                        const total = tally.yes + tally.no + tally.abstain + inhibit;
                                        const pct = (value: number) => (total > 0 ? `${(value / total) * 100}%` : '0%');

                                        return (
                                            <div
                                                key={`${tally.agenda_item_id ?? 'item'}-${tally.voting_round}-${tally.title}`}
                                                className="space-y-3 px-5 py-4"
                                            >
                                                <div className="flex items-start justify-between gap-2">
                                                    <h3 className="text-sm font-semibold text-ink">{tally.title}</h3>
                                                    <span className="shrink-0 font-mono text-2xs text-ink-faint">
                                                        {t('minutes.vote_round', { number: tally.voting_round })}
                                                    </span>
                                                </div>

                                                <div
                                                    aria-hidden="true"
                                                    className="flex h-1.5 w-full overflow-hidden rounded-full bg-canvas-sunk"
                                                >
                                                    {tally.yes > 0 ? (
                                                        <span
                                                            className="bg-success"
                                                            style={{ width: pct(tally.yes) }}
                                                        />
                                                    ) : null}
                                                    {tally.no > 0 ? (
                                                        <span
                                                            className="bg-critical"
                                                            style={{ width: pct(tally.no) }}
                                                        />
                                                    ) : null}
                                                    {tally.abstain > 0 ? (
                                                        <span
                                                            className="bg-line-strong"
                                                            style={{ width: pct(tally.abstain) }}
                                                        />
                                                    ) : null}
                                                    {inhibit > 0 ? (
                                                        <span
                                                            className="bg-[var(--color-vote-inhibit)]"
                                                            style={{ width: pct(inhibit) }}
                                                        />
                                                    ) : null}
                                                </div>

                                                <dl className="grid grid-cols-4 gap-1.5 text-center">
                                                    <div className="rounded-[var(--radius-sm)] bg-success-soft px-1.5 py-1.5">
                                                        <dt className="text-2xs font-medium text-success">
                                                            {t('minutes.vote_yes')}
                                                        </dt>
                                                        <dd className="tabular mt-0.5 text-sm font-bold text-success">
                                                            {tally.yes}
                                                        </dd>
                                                    </div>
                                                    <div className="rounded-[var(--radius-sm)] bg-critical-soft px-1.5 py-1.5">
                                                        <dt className="text-2xs font-medium text-critical">
                                                            {t('minutes.vote_no')}
                                                        </dt>
                                                        <dd className="tabular mt-0.5 text-sm font-bold text-critical">
                                                            {tally.no}
                                                        </dd>
                                                    </div>
                                                    <div className="rounded-[var(--radius-sm)] bg-canvas-sunk px-1.5 py-1.5">
                                                        <dt className="text-2xs font-medium text-ink-muted">
                                                            {t('minutes.vote_abstain')}
                                                        </dt>
                                                        <dd className="tabular mt-0.5 text-sm font-bold text-ink">
                                                            {tally.abstain}
                                                        </dd>
                                                    </div>
                                                    <div className="rounded-[var(--radius-sm)] bg-[var(--color-vote-inhibit-soft)] px-1.5 py-1.5">
                                                        <dt className="text-2xs font-medium text-[var(--color-vote-inhibit)]">
                                                            {t('minutes.vote_inhibit')}
                                                        </dt>
                                                        <dd className="tabular mt-0.5 text-sm font-bold text-[var(--color-vote-inhibit)]">
                                                            {inhibit}
                                                        </dd>
                                                    </div>
                                                </dl>
                                            </div>
                                        );
                                    })}
                                </PanelBody>
                            </Panel>
                        ) : null}

                        {headings.length >= 2 && viewMode === 'formatted' ? (
                            <Panel>
                                <PanelHead sunk>
                                    <div className="flex items-center gap-2">
                                        <List aria-hidden="true" className="size-4 text-ink-muted" strokeWidth={1.75} />
                                        <PanelTitle>{t('minutes.outline')}</PanelTitle>
                                    </div>
                                </PanelHead>
                                <PanelBody className="py-2.5">
                                    <nav aria-label={t('minutes.outline')} className="space-y-0.5">
                                        {headings.map((heading) => (
                                            <a
                                                key={heading.id}
                                                href={`#${heading.id}`}
                                                className="block border-l-2 border-transparent py-1.5 pl-3 text-xs font-medium text-ink-muted transition-colors hover:border-accent hover:text-ink"
                                            >
                                                {heading.text}
                                            </a>
                                        ))}
                                    </nav>
                                </PanelBody>
                            </Panel>
                        ) : null}

                        <Panel>
                            <PanelHead sunk>
                                <PanelTitle>{t('minutes.record_details')}</PanelTitle>
                            </PanelHead>
                            <PanelBody className="py-1.5">
                                <dl>
                                    <DetailRow label={t('minutes.session')}>
                                        {minutes.session ? (
                                            <Link
                                                href={`/sessions/${minutes.session.id}`}
                                                className="inline-flex items-center gap-1 font-mono text-accent hover:underline"
                                            >
                                                {minutes.session.session_number}
                                                <ArrowUpRight aria-hidden="true" className="size-3" strokeWidth={1.75} />
                                            </Link>
                                        ) : (
                                            EMPTY_VALUE
                                        )}
                                    </DetailRow>
                                    <DetailRow label={t('minutes.revision_column')}>
                                        {t('minutes.revision', { number: minutes.revision })}
                                    </DetailRow>
                                    <DetailRow label={t('minutes.prepared_by')}>
                                        {minutes.preparer ?? EMPTY_VALUE}
                                    </DetailRow>
                                    <DetailRow label={t('minutes.reviewed_by')}>
                                        {minutes.reviewer ? (
                                            <div>
                                                <div>{minutes.reviewer}</div>
                                                {minutes.reviewed_at ? (
                                                    <div className="mt-0.5 text-2xs font-normal text-ink-subtle">
                                                        {formatDateTime(minutes.reviewed_at)}
                                                    </div>
                                                ) : null}
                                            </div>
                                        ) : (
                                            EMPTY_VALUE
                                        )}
                                    </DetailRow>
                                    <DetailRow label={t('minutes.approved_by')}>
                                        {minutes.approver ?? EMPTY_VALUE}
                                    </DetailRow>
                                    {minutes.finalized_at ? (
                                        <DetailRow label={t('minutes.finalized_at')}>
                                            {formatDateTime(minutes.finalized_at)}
                                        </DetailRow>
                                    ) : null}
                                    {minutes.archived_at ? (
                                        <DetailRow label={t('minutes.archived_at')}>
                                            {formatDateTime(minutes.archived_at)}
                                        </DetailRow>
                                    ) : null}
                                    <DetailRow label={t('minutes.updated_at')}>
                                        {formatDateTime(minutes.updated_at)}
                                    </DetailRow>
                                </dl>
                            </PanelBody>
                        </Panel>
                    </aside>
                </div>
            </div>
        </AppLayout>
    );
}
