import { AiContent } from '@/components/ai/AiContent';
import { AiMarkdown } from '@/components/ai/AiMarkdown';
import { AiProcessing } from '@/components/ai/AiProcessing';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent } from '@/components/ui/dialog';
import { notifyError, notifySuccess } from '@/components/ui/flash';
import { Input } from '@/components/ui/input';
import { Notice } from '@/components/ui/notice';
import AppLayout from '@/layouts/AppLayout';
import { useFormatters } from '@/lib/format';
import { useTranslations } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import {
    AlertTriangle,
    ArrowUpRight,
    BookOpen,
    Check,
    Copy,
    FileText,
    GitCompare,
    Landmark,
    MessageSquare,
    PanelLeft,
    Plus,
    Scale,
    Search,
    SendHorizontal,
    ShieldCheck,
    SlidersHorizontal,
    Sparkles,
    Trash2,
    X,
} from 'lucide-react';
import { type FormEvent, type KeyboardEvent, useCallback, useEffect, useMemo, useRef, useState } from 'react';

type ConversationSummary = {
    id: string;
    title: string;
    last_message_at: string | null;
    message_count: number;
};

type Citation = {
    id: string;
    document_id: string;
    document_slug: string | null;
    document_title: string | null;
    page_number: number | null;
    section_heading?: string | null;
    section_number?: string | null;
    quote: string | null;
    similarity?: number | null;
    citation_number?: string | null;
    legislative_status?: string | null;
    lifecycle_warning?: string | null;
    url: string | null;
};

type ChatMessage = {
    id: string;
    role: 'user' | 'assistant';
    content: string;
    citations?: Citation[];
    insufficient_evidence?: boolean;
};

type FilterOptions = {
    document_types: Array<{ value: string; label: string }>;
    years: number[];
    documents: Array<{ slug: string; title: string; reference_number: string | null }>;
};

type Props = {
    conversations: ConversationSummary[];
    filter_options?: FilterOptions;
    can: {
        search: boolean;
        compare: boolean;
        consistency: boolean;
    };
};

type ConversationGroupKey = 'today' | 'week' | 'older';

function getCsrfToken(): string {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
}

function classifyConversationDate(isoDate: string | null): ConversationGroupKey {
    if (!isoDate) {
        return 'older';
    }

    const parsed = new Date(isoDate);
    if (Number.isNaN(parsed.getTime())) {
        return 'older';
    }

    const now = new Date();
    const startOfToday = new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime();
    const startOfSevenDaysAgo = startOfToday - 6 * 86_400_000;
    const timestamp = parsed.getTime();

    if (timestamp >= startOfToday) {
        return 'today';
    }

    if (timestamp >= startOfSevenDaysAgo) {
        return 'week';
    }

    return 'older';
}

export default function AiIndex({ conversations: initialConversations, filter_options, can }: Props) {
    const { t } = useTranslations();
    const { formatRelative } = useFormatters();

    const [conversations, setConversations] = useState(initialConversations);
    const [activeConversationId, setActiveConversationId] = useState<string | null>(null);
    const [messages, setMessages] = useState<ChatMessage[]>([]);
    const [question, setQuestion] = useState('');
    const [searchQuery, setSearchQuery] = useState('');
    const [loading, setLoading] = useState(false);
    const [asking, setAsking] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [copiedMessageId, setCopiedMessageId] = useState<string | null>(null);
    const [deleteTarget, setDeleteTarget] = useState<ConversationSummary | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [mobileSidebarOpen, setMobileSidebarOpen] = useState(false);
    const [filtersOpen, setFiltersOpen] = useState(false);
    const [documentTypeFilter, setDocumentTypeFilter] = useState('');
    const [legislativeStatusFilter, setLegislativeStatusFilter] = useState('all');
    const [seriesYearFilter, setSeriesYearFilter] = useState('');
    const [focusDocumentSlug, setFocusDocumentSlug] = useState('');

    const activeFilterCount =
        (documentTypeFilter ? 1 : 0) +
        (legislativeStatusFilter !== 'all' ? 1 : 0) +
        (seriesYearFilter ? 1 : 0) +
        (focusDocumentSlug ? 1 : 0);

    function clearScopeFilters() {
        setDocumentTypeFilter('');
        setLegislativeStatusFilter('all');
        setSeriesYearFilter('');
        setFocusDocumentSlug('');
    }

    const threadRef = useRef<HTMLDivElement>(null);
    const composerRef = useRef<HTMLTextAreaElement>(null);
    const busy = loading || asking;

    const activeConversation = useMemo(
        () => conversations.find((item) => item.id === activeConversationId) ?? null,
        [conversations, activeConversationId],
    );

    const filteredConversations = useMemo(() => {
        const query = searchQuery.trim().toLowerCase();
        if (!query) {
            return conversations;
        }

        return conversations.filter((item) => item.title.toLowerCase().includes(query));
    }, [conversations, searchQuery]);

    const groupedConversations = useMemo(() => {
        const groups: Record<ConversationGroupKey, ConversationSummary[]> = {
            today: [],
            week: [],
            older: [],
        };

        for (const item of filteredConversations) {
            groups[classifyConversationDate(item.last_message_at)].push(item);
        }

        return [
            { key: 'today' as const, label: t('ai.group_today'), items: groups.today },
            { key: 'week' as const, label: t('ai.group_week'), items: groups.week },
            { key: 'older' as const, label: t('ai.group_older'), items: groups.older },
        ].filter((group) => group.items.length > 0);
    }, [filteredConversations, t]);

    const starters = useMemo(
        () => [
            {
                id: 'ordinances',
                icon: Scale,
                title: t('ai.starter_1_title'),
                prompt: t('ai.starter_1_prompt'),
            },
            {
                id: 'committees',
                icon: FileText,
                title: t('ai.starter_2_title'),
                prompt: t('ai.starter_2_prompt'),
            },
            {
                id: 'budget',
                icon: Landmark,
                title: t('ai.starter_3_title'),
                prompt: t('ai.starter_3_prompt'),
            },
            {
                id: 'amendments',
                icon: BookOpen,
                title: t('ai.starter_4_title'),
                prompt: t('ai.starter_4_prompt'),
            },
        ],
        [t],
    );

    useEffect(() => {
        const thread = threadRef.current;
        if (!thread) {
            return;
        }

        thread.scrollTo({ top: thread.scrollHeight, behavior: 'smooth' });
    }, [asking, messages]);

    const resizeComposer = useCallback((element: HTMLTextAreaElement | null) => {
        if (!element) {
            return;
        }
        element.style.height = 'auto';
        element.style.height = `${Math.min(element.scrollHeight, 160)}px`;
    }, []);

    const loadConversation = useCallback(
        async (conversationId: string) => {
            setLoading(true);
            setError(null);
            setMobileSidebarOpen(false);

            try {
                const response = await fetch(`/ai/conversations/${conversationId}`, {
                    headers: { Accept: 'application/json' },
                });

                if (!response.ok) {
                    throw new Error(t('ai.load_error'));
                }

                const payload = await response.json();
                setActiveConversationId(conversationId);
                setMessages(payload.conversation.messages ?? []);
            } catch (loadError) {
                setError(loadError instanceof Error ? loadError.message : t('ai.load_error'));
            } finally {
                setLoading(false);
            }
        },
        [t],
    );

    const submitQuestion = useCallback(
        async (rawQuestion: string) => {
            const trimmed = rawQuestion.trim();
            if (trimmed.length < 3 || busy) {
                return;
            }

            setAsking(true);
            setError(null);

            const userMessage: ChatMessage = {
                id: `local-${Date.now()}`,
                role: 'user',
                content: trimmed,
            };

            setMessages((current) => [...current, userMessage]);
            setQuestion('');
            if (composerRef.current) {
                composerRef.current.style.height = 'auto';
            }

            try {
                const response = await fetch('/ai/ask', {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': getCsrfToken(),
                    },
                    body: JSON.stringify({
                        question: trimmed,
                        conversation_id: activeConversationId,
                        document_slug: focusDocumentSlug || undefined,
                        filters: {
                            document_type: documentTypeFilter || undefined,
                            legislative_status: legislativeStatusFilter !== 'all' ? legislativeStatusFilter : undefined,
                            series_year: seriesYearFilter ? Number(seriesYearFilter) : undefined,
                        },
                    }),
                });

                if (!response.ok) {
                    throw new Error(t('ai.ask_error'));
                }

                const payload = await response.json();
                setActiveConversationId(payload.conversation_id);

                const assistantMessage: ChatMessage = {
                    id: payload.message.id,
                    role: 'assistant',
                    content: payload.message.content,
                    citations: payload.message.citations ?? [],
                    insufficient_evidence: payload.message.insufficient_evidence,
                };

                setMessages((current) => [...current, assistantMessage]);

                const nowIso = new Date().toISOString();
                setConversations((current) => {
                    const existing = current.find((item) => item.id === payload.conversation_id);

                    if (existing) {
                        const updated = {
                            ...existing,
                            title: existing.title || trimmed.slice(0, 80),
                            message_count: existing.message_count + 2,
                            last_message_at: nowIso,
                        };

                        return [updated, ...current.filter((item) => item.id !== payload.conversation_id)];
                    }

                    return [
                        {
                            id: payload.conversation_id,
                            title: trimmed.slice(0, 80),
                            message_count: 2,
                            last_message_at: nowIso,
                        },
                        ...current,
                    ];
                });
            } catch (askError) {
                setError(askError instanceof Error ? askError.message : t('ai.ask_error'));
                setMessages((current) => current.filter((message) => message.id !== userMessage.id));
                setQuestion(trimmed);
            } finally {
                setAsking(false);
            }
        },
        [activeConversationId, busy, documentTypeFilter, focusDocumentSlug, legislativeStatusFilter, seriesYearFilter, t],
    );

    function handleFormSubmit(event: FormEvent) {
        event.preventDefault();
        void submitQuestion(question);
    }

    function handleComposerKeyDown(event: KeyboardEvent<HTMLTextAreaElement>) {
        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            void submitQuestion(question);
        }
    }

    function startNewConversation() {
        setActiveConversationId(null);
        setMessages([]);
        setError(null);
        setMobileSidebarOpen(false);
        composerRef.current?.focus();
    }

    async function copyAnswer(messageId: string, content: string) {
        try {
            await navigator.clipboard.writeText(content);
            setCopiedMessageId(messageId);
            notifySuccess(t('ai.answer_copied'));
            window.setTimeout(() => {
                setCopiedMessageId((current) => (current === messageId ? null : current));
            }, 1800);
        } catch {
            notifyError(t('ai.copy_failed'));
        }
    }

    async function confirmDeleteConversation() {
        if (!deleteTarget || deleting) {
            return;
        }

        const targetId = deleteTarget.id;
        setDeleting(true);

        try {
            const response = await fetch(`/ai/conversations/${targetId}`, {
                method: 'DELETE',
                headers: {
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': getCsrfToken(),
                },
            });

            if (!response.ok) {
                throw new Error(t('ai.delete_error'));
            }

            setConversations((current) => current.filter((item) => item.id !== targetId));

            if (activeConversationId === targetId) {
                setActiveConversationId(null);
                setMessages([]);
                setError(null);
            }

            setDeleteTarget(null);
            notifySuccess(t('ai.deleted_toast'));
        } catch (deleteErr) {
            notifyError(deleteErr instanceof Error ? deleteErr.message : t('ai.delete_error'));
        } finally {
            setDeleting(false);
        }
    }

    const sidebarBody = (
        <div className="flex h-full flex-col">
            <div className="space-y-3 border-b border-line p-3.5">
                <div className="flex items-center justify-between gap-2">
                    <div className="flex items-center gap-2">
                        <span className="flex size-7 items-center justify-center rounded-[var(--radius-sm)] border border-[var(--color-machine-line)] bg-[var(--color-machine-surface)] text-[var(--color-machine-ink)]">
                            <Sparkles aria-hidden="true" className="size-3.5" strokeWidth={2} />
                        </span>
                        <h1 className="text-sm font-semibold text-ink">{t('ai.title')}</h1>
                    </div>

                    <Button
                        type="button"
                        variant="ghost"
                        size="icon-sm"
                        className="lg:hidden"
                        aria-label={t('actions.close')}
                        onClick={() => setMobileSidebarOpen(false)}
                    >
                        <X aria-hidden="true" strokeWidth={1.75} />
                    </Button>
                </div>

                <Button
                    type="button"
                    variant="secondary"
                    size="sm"
                    className="w-full justify-start"
                    onClick={startNewConversation}
                >
                    <Plus aria-hidden="true" strokeWidth={1.75} />
                    {t('ai.new_chat')}
                </Button>

                <div className="relative">
                    <Search
                        aria-hidden="true"
                        className="pointer-events-none absolute top-1/2 left-2.5 size-3.5 -translate-y-1/2 text-ink-faint"
                        strokeWidth={1.75}
                    />
                    <Input
                        value={searchQuery}
                        onChange={(event) => setSearchQuery(event.target.value)}
                        placeholder={t('ai.search_conversations')}
                        aria-label={t('ai.search_conversations')}
                        className="h-8 pr-7 pl-8 text-xs"
                    />
                    {searchQuery ? (
                        <button
                            type="button"
                            onClick={() => setSearchQuery('')}
                            aria-label={t('actions.close')}
                            className="absolute top-1/2 right-2 -translate-y-1/2 rounded-[var(--radius-xs)] p-0.5 text-ink-faint hover:text-ink"
                        >
                            <X aria-hidden="true" className="size-3" strokeWidth={2} />
                        </button>
                    ) : null}
                </div>
            </div>

            <div className="flex-1 overflow-y-auto px-2 py-2.5">
                {conversations.length === 0 ? (
                    <div className="flex flex-col items-center gap-2 px-3 py-10 text-center">
                        <MessageSquare aria-hidden="true" className="size-5 text-ink-faint" strokeWidth={1.5} />
                        <p className="text-xs text-ink-muted">{t('ai.no_conversations')}</p>
                    </div>
                ) : groupedConversations.length === 0 ? (
                    <p className="px-3 py-8 text-center text-xs text-ink-muted">{t('ai.no_matching_conversations')}</p>
                ) : (
                    <div className="space-y-4">
                        {groupedConversations.map((group) => (
                            <section key={group.key} aria-label={group.label}>
                                <h2 className="label-eyebrow px-2.5 pb-1.5">{group.label}</h2>
                                <ul className="space-y-0.5">
                                    {group.items.map((conversation) => {
                                        const isActive = activeConversationId === conversation.id;

                                        return (
                                            <li
                                                key={conversation.id}
                                                className={cn(
                                                    'group relative flex items-start gap-1.5 rounded-[var(--radius-md)] border px-2.5 py-2 transition-colors',
                                                    isActive
                                                        ? 'border-line bg-surface shadow-[var(--shadow-xs)]'
                                                        : 'border-transparent hover:bg-canvas-sunk/80',
                                                )}
                                            >
                                                <button
                                                    type="button"
                                                    onClick={() => void loadConversation(conversation.id)}
                                                    className="min-w-0 flex-1 text-left focus-visible:outline-none"
                                                >
                                                    <p className="line-clamp-2 text-xs font-medium text-ink">
                                                        {conversation.title}
                                                    </p>
                                                    <p className="mt-1 flex items-center gap-1.5 text-2xs text-ink-subtle">
                                                        <span className="tabular">
                                                            {t('ai.message_count', {
                                                                count: conversation.message_count,
                                                            })}
                                                        </span>
                                                        {conversation.last_message_at ? (
                                                            <>
                                                                <span aria-hidden="true">·</span>
                                                                <span>{formatRelative(conversation.last_message_at)}</span>
                                                            </>
                                                        ) : null}
                                                    </p>
                                                </button>

                                                <button
                                                    type="button"
                                                    aria-label={t('ai.delete_conversation')}
                                                    onClick={(event) => {
                                                        event.stopPropagation();
                                                        setDeleteTarget(conversation);
                                                    }}
                                                    className={cn(
                                                        'mt-0.5 shrink-0 rounded-[var(--radius-xs)] p-1 text-ink-faint transition-opacity hover:bg-critical-soft hover:text-critical focus-visible:opacity-100',
                                                        isActive
                                                            ? 'opacity-100'
                                                            : 'opacity-0 group-focus-within:opacity-100 group-hover:opacity-100',
                                                    )}
                                                >
                                                    <Trash2 aria-hidden="true" className="size-3.5" strokeWidth={1.75} />
                                                </button>
                                            </li>
                                        );
                                    })}
                                </ul>
                            </section>
                        ))}
                    </div>
                )}
            </div>

            {can.compare ? (
                <div className="border-t border-line p-2.5">
                    <Button variant="ghost" size="sm" className="w-full justify-between text-ink-muted" asChild>
                        <Link href="/ai/compare">
                            <span className="inline-flex items-center gap-2">
                                <GitCompare aria-hidden="true" className="size-4" strokeWidth={1.75} />
                                {t('ai.compare_link')}
                            </span>
                            <ArrowUpRight aria-hidden="true" className="size-3.5" strokeWidth={1.75} />
                        </Link>
                    </Button>
                </div>
            ) : null}
        </div>
    );

    return (
        <AppLayout title={t('ai.title')}>
            <div className="relative flex h-[calc(100vh-8.5rem)] min-h-[540px] overflow-hidden rounded-[var(--radius-xl)] border border-line bg-surface shadow-[var(--shadow-sm)]">
                {/* Desktop sidebar */}
                <aside className="hidden w-72 shrink-0 border-r border-line bg-surface-alt/70 lg:block">{sidebarBody}</aside>

                {/* Mobile slide-over sidebar */}
                {mobileSidebarOpen ? (
                    <div className="absolute inset-0 z-30 flex lg:hidden">
                        <div
                            aria-hidden="true"
                            className="fixed inset-0 bg-[var(--color-scrim)]"
                            onClick={() => setMobileSidebarOpen(false)}
                        />
                        <aside className="relative z-10 h-full w-72 max-w-[85vw] border-r border-line bg-surface-alt shadow-[var(--shadow-lg)]">
                            {sidebarBody}
                        </aside>
                    </div>
                ) : null}

                {/* Main chat workspace */}
                <section className="flex min-w-0 flex-1 flex-col bg-surface">
                    <header className="flex items-center justify-between gap-3 border-b border-line px-4 py-3 sm:px-5">
                        <div className="flex min-w-0 items-center gap-2.5">
                            <Button
                                type="button"
                                variant="ghost"
                                size="icon-sm"
                                className="lg:hidden"
                                aria-label={t('ai.toggle_sidebar')}
                                onClick={() => setMobileSidebarOpen(true)}
                            >
                                <PanelLeft aria-hidden="true" strokeWidth={1.75} />
                            </Button>

                            <h2 className="truncate text-sm font-semibold text-ink">
                                {activeConversation?.title ?? t('ai.ask_title')}
                            </h2>

                            <Badge variant="secondary" className="hidden gap-1 sm:inline-flex">
                                <ShieldCheck aria-hidden="true" className="size-3 text-accent" strokeWidth={2} />
                                {t('ai.permission_pill')}
                            </Badge>
                        </div>

                        {activeConversation ? (
                            <div className="flex shrink-0 items-center gap-1.5">
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="sm"
                                    onClick={startNewConversation}
                                    className="hidden sm:inline-flex"
                                >
                                    <Plus aria-hidden="true" strokeWidth={1.75} />
                                    {t('ai.new_conversation')}
                                </Button>
                                <Button
                                    type="button"
                                    variant="ghost"
                                    size="icon-sm"
                                    aria-label={t('ai.delete_conversation')}
                                    onClick={() => setDeleteTarget(activeConversation)}
                                    className="text-ink-muted hover:bg-critical-soft hover:text-critical"
                                >
                                    <Trash2 aria-hidden="true" strokeWidth={1.75} />
                                </Button>
                            </div>
                        ) : null}
                    </header>

                    <div ref={threadRef} className="flex-1 overflow-y-auto px-4 py-6 sm:px-6">
                        <div className="mx-auto w-full max-w-3xl space-y-5">
                            {loading ? (
                                <AiProcessing />
                            ) : messages.length === 0 && !asking ? (
                                <div className="py-6 sm:py-10">
                                    <div className="mx-auto flex max-w-xl flex-col items-center text-center">
                                        <span className="flex size-12 items-center justify-center rounded-[var(--radius-lg)] border border-[var(--color-machine-line)] bg-[var(--color-machine-surface)] text-[var(--color-machine-ink)] shadow-[var(--shadow-xs)]">
                                            <Sparkles aria-hidden="true" className="size-5" strokeWidth={1.75} />
                                        </span>
                                        <h3 className="mt-4 text-lg font-bold tracking-tight text-ink">{t('ai.ask_title')}</h3>
                                        <p className="mt-1.5 text-sm leading-relaxed text-ink-muted">{t('ai.ask_subtitle')}</p>
                                    </div>

                                    <div className="mt-7 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                        {starters.map((starter) => {
                                            const StarterIcon = starter.icon;

                                            return (
                                                <button
                                                    key={starter.id}
                                                    type="button"
                                                    disabled={busy}
                                                    onClick={() => void submitQuestion(starter.prompt)}
                                                    className="group flex flex-col items-start gap-1.5 rounded-[var(--radius-md)] border border-line bg-surface-alt/60 p-3.5 text-left transition-all hover:border-line-strong hover:bg-surface hover:shadow-[var(--shadow-xs)]"
                                                >
                                                    <div className="flex w-full items-center justify-between gap-2">
                                                        <span className="inline-flex items-center gap-1.5 text-xs font-semibold text-ink">
                                                            <StarterIcon
                                                                aria-hidden="true"
                                                                className="size-3.5 text-accent"
                                                                strokeWidth={1.75}
                                                            />
                                                            {starter.title}
                                                        </span>
                                                        <ArrowUpRight
                                                            aria-hidden="true"
                                                            className="size-3.5 text-ink-faint transition-transform group-hover:translate-x-0.5 group-hover:-translate-y-0.5 group-hover:text-accent"
                                                            strokeWidth={1.75}
                                                        />
                                                    </div>
                                                    <p className="line-clamp-2 text-xs leading-relaxed text-ink-muted">
                                                        {starter.prompt}
                                                    </p>
                                                </button>
                                            );
                                        })}
                                    </div>
                                </div>
                            ) : (
                                messages.map((message) => (
                                    <div
                                        key={message.id}
                                        className={cn('animate-rise-in', message.role === 'user' && 'flex justify-end')}
                                    >
                                        {message.role === 'user' ? (
                                            <div className="max-w-[85%] rounded-[var(--radius-lg)] bg-canvas-sunk px-4 py-2.5 text-sm leading-relaxed whitespace-pre-wrap text-ink">
                                                {message.content}
                                            </div>
                                        ) : (
                                            <AiContent>
                                                <div className="space-y-4">
                                                    {message.insufficient_evidence ? (
                                                        <Badge variant="warning">{t('ai.insufficient_evidence')}</Badge>
                                                    ) : null}

                                                    <AiMarkdown content={message.content} />

                                                    {message.citations && message.citations.length > 0 ? (
                                                        <div className="space-y-2.5 border-t border-[var(--color-machine-line)]/60 pt-3">
                                                            <div className="flex items-center gap-2">
                                                                <p className="label-eyebrow">{t('ai.citations')}</p>
                                                                <Badge variant="secondary" className="tabular">
                                                                    {message.citations.length}
                                                                </Badge>
                                                            </div>

                                                            <ul className="grid grid-cols-1 gap-2 sm:grid-cols-2">
                                                                {message.citations.map((citation, index) => (
                                                                    <li
                                                                        key={citation.id}
                                                                        className="rounded-[var(--radius-sm)] border border-line bg-surface p-3 transition-colors hover:border-accent-line"
                                                                    >
                                                                        <div className="flex items-start gap-2">
                                                                            <span className="mt-0.5 flex size-4.5 shrink-0 items-center justify-center rounded-full bg-accent-soft font-mono text-2xs font-semibold text-accent">
                                                                                {index + 1}
                                                                            </span>
                                                                            <div className="min-w-0 flex-1">
                                                                                {citation.url ? (
                                                                                    <a
                                                                                        href={citation.url}
                                                                                        className="inline-flex items-start gap-1 text-xs font-semibold text-accent hover:underline"
                                                                                    >
                                                                                        <span className="line-clamp-2">
                                                                                            {citation.document_title ??
                                                                                                t('ai.citations')}
                                                                                        </span>
                                                                                        <ArrowUpRight
                                                                                            aria-hidden="true"
                                                                                            className="mt-0.5 size-3 shrink-0"
                                                                                            strokeWidth={2}
                                                                                        />
                                                                                    </a>
                                                                                ) : (
                                                                                    <p className="text-xs font-semibold text-ink">
                                                                                        {citation.document_title ??
                                                                                            t('ai.citations')}
                                                                                    </p>
                                                                                )}

                                                                                {citation.citation_number ||
                                                                                citation.legislative_status ||
                                                                                citation.page_number ||
                                                                                citation.section_number ? (
                                                                                    <div className="mt-1 flex flex-wrap gap-1.5">
                                                                                        {citation.citation_number ? (
                                                                                            <Badge variant="secondary">
                                                                                                {citation.citation_number}
                                                                                            </Badge>
                                                                                        ) : null}
                                                                                        {citation.legislative_status ? (
                                                                                            <Badge
                                                                                                variant={
                                                                                                    citation.lifecycle_warning
                                                                                                        ? 'warning'
                                                                                                        : 'outline'
                                                                                                }
                                                                                            >
                                                                                                {citation.legislative_status}
                                                                                            </Badge>
                                                                                        ) : null}
                                                                                        {citation.page_number ? (
                                                                                            <Badge variant="outline">
                                                                                                {t('ai.page', {
                                                                                                    number: citation.page_number,
                                                                                                })}
                                                                                            </Badge>
                                                                                        ) : null}
                                                                                        {citation.section_number ? (
                                                                                            <Badge variant="outline">
                                                                                                {t('ai.section', {
                                                                                                    number: citation.section_number,
                                                                                                })}
                                                                                            </Badge>
                                                                                        ) : null}
                                                                                    </div>
                                                                                ) : null}

                                                                                {citation.lifecycle_warning ? (
                                                                                    <p className="mt-1.5 inline-flex items-center gap-1 text-2xs font-medium text-warning">
                                                                                        <AlertTriangle
                                                                                            aria-hidden="true"
                                                                                            className="size-3 shrink-0"
                                                                                            strokeWidth={2}
                                                                                        />
                                                                                        <span>{citation.lifecycle_warning}</span>
                                                                                    </p>
                                                                                ) : null}

                                                                                {citation.quote ? (
                                                                                    <p className="mt-1.5 line-clamp-3 border-l-2 border-line pl-2 text-xs leading-relaxed text-ink-muted italic">
                                                                                        {citation.quote}
                                                                                    </p>
                                                                                ) : null}
                                                                            </div>
                                                                        </div>
                                                                    </li>
                                                                ))}
                                                            </ul>
                                                        </div>
                                                    ) : null}

                                                    <div className="flex items-center justify-end border-t border-[var(--color-machine-line)]/50 pt-2">
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="sm"
                                                            onClick={() => void copyAnswer(message.id, message.content)}
                                                            className="h-7 px-2 text-xs text-ink-muted"
                                                        >
                                                            {copiedMessageId === message.id ? (
                                                                <Check
                                                                    aria-hidden="true"
                                                                    className="size-3.5 text-success"
                                                                    strokeWidth={2}
                                                                />
                                                            ) : (
                                                                <Copy
                                                                    aria-hidden="true"
                                                                    className="size-3.5"
                                                                    strokeWidth={1.75}
                                                                />
                                                            )}
                                                            {t('ai.copy_answer')}
                                                        </Button>
                                                    </div>
                                                </div>
                                            </AiContent>
                                        )}
                                    </div>
                                ))
                            )}

                            {asking ? <AiProcessing /> : null}

                            {error ? <Notice tone="danger">{error}</Notice> : null}
                        </div>
                    </div>

                    <footer className="border-t border-line bg-surface px-4 py-3 sm:px-6">
                        <form onSubmit={handleFormSubmit} className="mx-auto w-full max-w-3xl">
                            {filtersOpen ? (
                                <div className="mb-2.5 grid grid-cols-1 gap-2 rounded-[var(--radius-md)] border border-line bg-surface-alt/70 p-3 sm:grid-cols-2 lg:grid-cols-4">
                                    <label className="flex flex-col gap-1">
                                        <span className="text-2xs font-medium text-ink-muted">{t('ai.filter_status')}</span>
                                        <select
                                            value={legislativeStatusFilter}
                                            onChange={(event) => setLegislativeStatusFilter(event.target.value)}
                                            className="h-8 rounded-[var(--radius-sm)] border border-line-control bg-surface px-2 text-xs text-ink focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent"
                                        >
                                            <option value="all">{t('ai.filter_status_all')}</option>
                                            <option value="enacted_or_adopted">{t('ai.filter_status_enacted')}</option>
                                            <option value="draft">{t('ai.filter_status_draft')}</option>
                                        </select>
                                    </label>

                                    <label className="flex flex-col gap-1">
                                        <span className="text-2xs font-medium text-ink-muted">{t('ai.filter_type')}</span>
                                        <select
                                            value={documentTypeFilter}
                                            onChange={(event) => setDocumentTypeFilter(event.target.value)}
                                            className="h-8 rounded-[var(--radius-sm)] border border-line-control bg-surface px-2 text-xs text-ink focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent"
                                        >
                                            <option value="">{t('ai.filter_type_all')}</option>
                                            {(filter_options?.document_types ?? []).map((item) => (
                                                <option key={item.value} value={item.value}>
                                                    {item.label}
                                                </option>
                                            ))}
                                        </select>
                                    </label>

                                    <label className="flex flex-col gap-1">
                                        <span className="text-2xs font-medium text-ink-muted">{t('ai.filter_year')}</span>
                                        <select
                                            value={seriesYearFilter}
                                            onChange={(event) => setSeriesYearFilter(event.target.value)}
                                            className="h-8 rounded-[var(--radius-sm)] border border-line-control bg-surface px-2 text-xs text-ink focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent"
                                        >
                                            <option value="">{t('ai.filter_year_all')}</option>
                                            {(filter_options?.years ?? []).map((year) => (
                                                <option key={year} value={String(year)}>
                                                    {year}
                                                </option>
                                            ))}
                                        </select>
                                    </label>

                                    <label className="flex flex-col gap-1">
                                        <span className="text-2xs font-medium text-ink-muted">
                                            {t('ai.filter_focus_document')}
                                        </span>
                                        <select
                                            value={focusDocumentSlug}
                                            onChange={(event) => setFocusDocumentSlug(event.target.value)}
                                            className="h-8 rounded-[var(--radius-sm)] border border-line-control bg-surface px-2 text-xs text-ink focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-accent"
                                        >
                                            <option value="">{t('ai.filter_focus_none')}</option>
                                            {(filter_options?.documents ?? []).map((doc) => (
                                                <option key={doc.slug} value={doc.slug}>
                                                    {doc.reference_number ? `${doc.reference_number} · ${doc.title}` : doc.title}
                                                </option>
                                            ))}
                                        </select>
                                    </label>
                                </div>
                            ) : null}

                            <div className="mb-1.5 flex items-center justify-between gap-2">
                                <div className="flex items-center gap-2">
                                    <Button
                                        type="button"
                                        variant="ghost"
                                        size="sm"
                                        onClick={() => setFiltersOpen((current) => !current)}
                                        aria-expanded={filtersOpen}
                                        className="h-7 px-2 text-xs text-ink-muted"
                                    >
                                        <SlidersHorizontal aria-hidden="true" className="size-3.5" strokeWidth={1.75} />
                                        {t('ai.scope_filters')}
                                        {activeFilterCount > 0 ? (
                                            <Badge variant="default" className="tabular ml-0.5 px-1.5 py-0 text-2xs">
                                                {activeFilterCount}
                                            </Badge>
                                        ) : null}
                                    </Button>

                                    {activeFilterCount > 0 ? (
                                        <Button
                                            type="button"
                                            variant="ghost"
                                            size="sm"
                                            onClick={clearScopeFilters}
                                            className="h-7 px-2 text-xs text-ink-subtle hover:text-ink"
                                        >
                                            <X aria-hidden="true" className="size-3" strokeWidth={2} />
                                            {t('ai.filter_clear')}
                                        </Button>
                                    ) : null}
                                </div>
                            </div>

                            <div className="flex items-end gap-2 rounded-[var(--radius-lg)] border border-line-control bg-surface-alt/50 p-2 transition-all focus-within:border-accent focus-within:ring-2 focus-within:ring-accent/15">
                                <textarea
                                    ref={composerRef}
                                    rows={1}
                                    value={question}
                                    onChange={(event) => {
                                        setQuestion(event.target.value);
                                        resizeComposer(event.target);
                                    }}
                                    onKeyDown={handleComposerKeyDown}
                                    placeholder={t('ai.question_placeholder')}
                                    aria-label={t('ai.question_placeholder')}
                                    disabled={busy}
                                    className="max-h-40 min-h-9 flex-1 resize-none bg-transparent px-2 py-1.5 text-sm text-ink placeholder:text-ink-subtle focus:outline-none disabled:opacity-50"
                                />
                                <Button
                                    type="submit"
                                    variant="primary"
                                    size="sm"
                                    disabled={busy || question.trim().length < 3}
                                    className="shrink-0"
                                >
                                    <SendHorizontal aria-hidden="true" strokeWidth={1.75} />
                                    {asking ? t('ai.asking') : t('ai.ask')}
                                </Button>
                            </div>
                            <p className="mt-1.5 px-1 text-2xs text-ink-faint">{t('ai.composer_hint')}</p>
                        </form>
                    </footer>
                </section>
            </div>

            <Dialog
                open={deleteTarget !== null}
                onOpenChange={(open) => {
                    if (!open && !deleting) {
                        setDeleteTarget(null);
                    }
                }}
            >
                <DialogContent
                    title={t('ai.delete_confirm_title')}
                    description={t('ai.delete_confirm_description')}
                    footer={
                        <div className="flex items-center justify-end gap-2 border-t border-line bg-surface-alt px-4 py-3">
                            <Button
                                type="button"
                                variant="secondary"
                                size="sm"
                                disabled={deleting}
                                onClick={() => setDeleteTarget(null)}
                            >
                                {t('ai.cancel')}
                            </Button>
                            <Button
                                type="button"
                                variant="danger"
                                size="sm"
                                disabled={deleting}
                                onClick={() => void confirmDeleteConversation()}
                            >
                                <Trash2 aria-hidden="true" strokeWidth={1.75} />
                                {deleting ? t('ai.deleting') : t('ai.delete_confirm_action')}
                            </Button>
                        </div>
                    }
                >
                    {deleteTarget ? (
                        <div className="rounded-[var(--radius-md)] border border-line bg-canvas-sunk px-3 py-2.5 text-sm font-medium text-ink">
                            {deleteTarget.title}
                        </div>
                    ) : null}
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
