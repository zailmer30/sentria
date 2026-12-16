import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useTranslations } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { RefreshCw, Sparkles } from 'lucide-react';
import { Fragment, type ReactNode } from 'react';

export type MinutesHeading = {
    id: string;
    text: string;
};

export type MinutesAgendaItemRef = {
    id: string;
    item_number: string | null;
    title: string;
};

type BulletItem = {
    text: string;
    children: BulletItem[];
};

type OrderedItem = {
    number: string;
    text: string;
    children: BulletItem[];
};

const DISCUSSION_PREFIX = 'Discussion (AI-suggested):';

type Block =
    | { type: 'h1'; text: string }
    | { type: 'h2'; id: string; text: string }
    | { type: 'h3'; text: string }
    | { type: 'hr' }
    | { type: 'blockquote'; lines: string[] }
    | { type: 'ul'; items: BulletItem[]; section?: string }
    | { type: 'ol'; items: OrderedItem[]; section?: string }
    | { type: 'paragraph'; text: string };

function slugifyHeading(text: string): string {
    const base = text
        .toLowerCase()
        .trim()
        .replace(/[^a-z0-9\s-]/g, '')
        .replace(/\s+/g, '-')
        .replace(/-+/g, '-');

    return base || 'section';
}

function normalizeText(value: string): string {
    return value.replace(/\s+/g, ' ').trim().toLowerCase();
}

function parseMarkdownBlocks(content: string): { blocks: Block[]; headings: MinutesHeading[] } {
    const lines = content.replace(/\r\n?/g, '\n').split('\n');
    const blocks: Block[] = [];
    const headings: MinutesHeading[] = [];
    const slugCounts = new Map<string, number>();

    let index = 0;
    let currentSection = '';

    const isBlockBoundary = (line: string): boolean => {
        const trimmed = line.trim();

        return (
            trimmed === '' ||
            /^#{1,3}\s+/.test(trimmed) ||
            /^(-{3,}|\*{3,}|_{3,})$/.test(trimmed) ||
            /^>\s?/.test(trimmed) ||
            /^[-*]\s+/.test(trimmed) ||
            /^\d+\.\s+/.test(trimmed)
        );
    };

    while (index < lines.length) {
        const line = lines[index] ?? '';
        const trimmed = line.trim();

        if (trimmed === '') {
            index += 1;
            continue;
        }

        if (/^(-{3,}|\*{3,}|_{3,})$/.test(trimmed)) {
            blocks.push({ type: 'hr' });
            index += 1;
            continue;
        }

        const h1Match = trimmed.match(/^#\s+(.+)$/);
        if (h1Match?.[1]) {
            blocks.push({ type: 'h1', text: h1Match[1].trim() });
            index += 1;
            continue;
        }

        const h2Match = trimmed.match(/^##\s+(.+)$/);
        if (h2Match?.[1]) {
            const text = h2Match[1].trim();
            const base = slugifyHeading(text);
            const seen = (slugCounts.get(base) ?? 0) + 1;
            slugCounts.set(base, seen);
            const id = seen === 1 ? base : `${base}-${seen}`;

            headings.push({ id, text });
            blocks.push({ type: 'h2', id, text });
            currentSection = text;
            index += 1;
            continue;
        }

        const h3Match = trimmed.match(/^###\s+(.+)$/);
        if (h3Match?.[1]) {
            blocks.push({ type: 'h3', text: h3Match[1].trim() });
            index += 1;
            continue;
        }

        if (/^>\s?/.test(trimmed)) {
            const quoteLines: string[] = [];

            while (index < lines.length) {
                const current = (lines[index] ?? '').trim();
                if (!/^>\s?/.test(current)) {
                    break;
                }
                const stripped = current.replace(/^>\s?/, '').trim();
                if (stripped !== '') {
                    quoteLines.push(stripped);
                }
                index += 1;
            }

            if (quoteLines.length > 0) {
                blocks.push({ type: 'blockquote', lines: quoteLines });
            }
            continue;
        }

        if (/^[-*]\s+/.test(trimmed)) {
            const items: BulletItem[] = [];

            while (index < lines.length) {
                const rawLine = lines[index] ?? '';
                const indentedMatch = rawLine.match(/^\s+[-*]\s+(.+)$/);
                if (indentedMatch?.[1]) {
                    const lastItem = items[items.length - 1];
                    if (lastItem) {
                        lastItem.children.push({ text: indentedMatch[1].trim(), children: [] });
                    } else {
                        items.push({ text: indentedMatch[1].trim(), children: [] });
                    }
                    index += 1;
                    continue;
                }

                const match = rawLine.match(/^[-*]\s+(.+)$/);
                if (!match?.[1]) {
                    break;
                }
                items.push({ text: match[1].trim(), children: [] });
                index += 1;
            }

            if (items.length > 0) {
                blocks.push({ type: 'ul', items, section: currentSection });
            }
            continue;
        }

        if (/^\d+\.\s+/.test(trimmed)) {
            const items: OrderedItem[] = [];
            let baseChildIndent: number | null = null;

            while (index < lines.length) {
                const rawLine = lines[index] ?? '';
                const indentedMatch = rawLine.match(/^(\s+)[-*]\s+(.+)$/);

                if (indentedMatch?.[1] && indentedMatch[2]) {
                    const indentLen = indentedMatch[1].length;
                    const childText = indentedMatch[2].trim();
                    const lastTop = items[items.length - 1];

                    if (lastTop) {
                        if (baseChildIndent === null) {
                            baseChildIndent = indentLen;
                        }

                        const lastChild = lastTop.children[lastTop.children.length - 1];
                        if (indentLen > baseChildIndent && lastChild) {
                            lastChild.children.push({ text: childText, children: [] });
                        } else {
                            lastTop.children.push({ text: childText, children: [] });
                        }
                    }

                    index += 1;
                    continue;
                }

                const match = rawLine.trim().match(/^(\d+)\.\s+(.+)$/);
                if (!match?.[1] || !match[2]) {
                    break;
                }

                baseChildIndent = null;
                items.push({ number: match[1], text: match[2].trim(), children: [] });
                index += 1;
            }

            if (items.length > 0) {
                blocks.push({ type: 'ol', items, section: currentSection });
            }
            continue;
        }

        const paragraphLines: string[] = [trimmed];
        index += 1;

        while (index < lines.length && !isBlockBoundary(lines[index] ?? '')) {
            paragraphLines.push((lines[index] ?? '').trim());
            index += 1;
        }

        blocks.push({ type: 'paragraph', text: paragraphLines.join(' ') });
    }

    return { blocks, headings };
}

/**
 * Extracts `## ` section headings with deterministic slug IDs matching the
 * rendered document anchors so the inspector outline can jump directly to them.
 */
export function extractMinutesHeadings(content: string): MinutesHeading[] {
    return parseMarkdownBlocks(content).headings;
}

/**
 * Safely converts inline Markdown (`**bold**`, `*italic*`, `` `code` ``) into
 * React nodes without HTML string interpolation.
 */
function renderInline(text: string): ReactNode {
    const pattern = /(\*\*[^*]+\*\*|\*[^*]+\*|`[^`]+`)/g;
    const parts = text.split(pattern);

    if (parts.length === 1) {
        return text;
    }

    return parts.map((part, idx) => {
        if (part.startsWith('**') && part.endsWith('**') && part.length > 4) {
            return (
                <strong key={idx} className="font-semibold text-ink">
                    {part.slice(2, -2)}
                </strong>
            );
        }

        if (part.startsWith('*') && part.endsWith('*') && part.length > 2) {
            return (
                <em key={idx} className="italic">
                    {part.slice(1, -1)}
                </em>
            );
        }

        if (part.startsWith('`') && part.endsWith('`') && part.length > 2) {
            return (
                <code
                    key={idx}
                    className="rounded-[var(--radius-xs)] border border-line bg-surface-alt px-1.5 py-0.5 font-mono text-xs text-ink"
                >
                    {part.slice(1, -1)}
                </code>
            );
        }

        return <Fragment key={idx}>{part}</Fragment>;
    });
}

type KeyValueEntry = {
    label: string;
    value: string;
};

function tryParseKeyValueList(items: BulletItem[]): KeyValueEntry[] | null {
    if (items.length < 2 || items.some((item) => item.children.length > 0)) {
        return null;
    }

    const parsed: KeyValueEntry[] = [];

    for (const item of items) {
        const match = item.text.match(/^([^:]{1,40}):\s+(.+)$/);
        if (!match?.[1] || !match[2]) {
            return null;
        }
        parsed.push({
            label: match[1].trim(),
            value: match[2].trim(),
        });
    }

    return parsed;
}

type AttendanceEntry = {
    name: string;
    status: string;
    note: string;
};

function tryParseAttendanceList(items: BulletItem[]): AttendanceEntry[] | null {
    if (items.length === 0 || items.some((item) => item.children.length > 0)) {
        return null;
    }

    const parsed: AttendanceEntry[] = [];

    for (const item of items) {
        const match = item.text.match(/^(.+?)\s+[—–-]\s+(present|absent|excused|late|on leave)\b(.*)$/i);
        if (!match?.[1] || !match[2]) {
            return null;
        }
        parsed.push({
            name: match[1].trim(),
            status: match[2].trim(),
            note: (match[3] ?? '').replace(/^[\s—–-]+/, '').trim(),
        });
    }

    return parsed;
}

function matchAgendaItem(lineText: string, agendaItems: MinutesAgendaItemRef[]): MinutesAgendaItemRef | undefined {
    const clean = lineText.replace(/:\s*$/, '').trim();

    for (const item of agendaItems) {
        const number = item.item_number?.trim();
        if (number && (clean.endsWith(`${number}. ${item.title}`) || clean === `${number} ${item.title}`)) {
            return item;
        }
    }

    return agendaItems.find((item) => clean.endsWith(item.title));
}

function tryParseGroupedAttendance(
    items: BulletItem[],
    section?: string,
): Array<{ name: string; role: string }> | null {
    if ((section ?? '').trim().toLowerCase() !== 'attendance' || items.length === 0) {
        return null;
    }

    const parsed: Array<{ name: string; role: string }> = [];

    for (const item of items) {
        if (item.children.length > 0) {
            return null;
        }

        const parts = item.text.split(/\s+[—–]\s+/);
        if (parts.length !== 2 || !parts[0]?.trim() || !parts[1]?.trim()) {
            return null;
        }

        parsed.push({ name: parts[0].trim(), role: parts[1].trim() });
    }

    return parsed;
}

function attendanceVariant(status: string): 'success' | 'warning' | 'secondary' {
    const normalized = status.toLowerCase();

    if (normalized === 'present') {
        return 'success';
    }

    if (normalized === 'excused' || normalized === 'late' || normalized === 'on leave') {
        return 'warning';
    }

    return 'secondary';
}

type MinutesDocumentRendererProps = {
    content: string;
    aiBanner?: string;
    hideDuplicateBanner?: boolean;
    className?: string;
    agendaItems?: MinutesAgendaItemRef[];
    staleAgendaIds?: Set<string>;
    agendaIdsWithSpeech?: Set<string>;
    canRegenerateSummary?: boolean;
    regeneratingAgendaId?: string | null;
    onRegenerateAgendaSummary?: (agendaItemId: string) => void;
};

/**
 * Renders legislative minutes Markdown into structured typography, metadata
 * grids, nested agenda discussion callouts, and attendance rosters using Sentria tokens.
 */
export function MinutesDocumentRenderer({
    content,
    aiBanner,
    hideDuplicateBanner = true,
    className,
    agendaItems = [],
    staleAgendaIds,
    agendaIdsWithSpeech,
    canRegenerateSummary = false,
    regeneratingAgendaId = null,
    onRegenerateAgendaSummary,
}: MinutesDocumentRendererProps) {
    const { t } = useTranslations();
    const { blocks } = parseMarkdownBlocks(content);
    const normalizedBanner = aiBanner ? normalizeText(aiBanner) : null;

    function renderAgendaBadgeAndButton(matchedAgenda: MinutesAgendaItemRef | undefined) {
        if (!matchedAgenda) {
            return null;
        }

        const isStale = Boolean(staleAgendaIds?.has(matchedAgenda.id));
        const hasSpeech = Boolean(agendaIdsWithSpeech?.has(matchedAgenda.id));
        const canRegen = Boolean(canRegenerateSummary && hasSpeech && onRegenerateAgendaSummary);
        const isRegenerating = regeneratingAgendaId === matchedAgenda.id;

        if (!isStale && !canRegen) {
            return null;
        }

        return (
            <span className="inline-flex shrink-0 flex-wrap items-center gap-1.5">
                {isStale ? (
                    <Badge variant="warning">{t('minutes.transcript_edited_badge')}</Badge>
                ) : null}
                {canRegen ? (
                    <Button
                        type="button"
                        size="sm"
                        variant="ghost"
                        disabled={regeneratingAgendaId !== null}
                        onClick={() => onRegenerateAgendaSummary?.(matchedAgenda.id)}
                        className="h-6 px-2 text-xs text-ink-muted hover:text-ink"
                    >
                        <RefreshCw
                            aria-hidden="true"
                            className={cn('size-3', isRegenerating && 'animate-spin')}
                        />
                        {isRegenerating ? t('minutes.regenerating_summary') : t('minutes.regenerate_agenda_summary')}
                    </Button>
                ) : null}
            </span>
        );
    }

    function renderNestedChildren(children: BulletItem[], isProceedings: boolean) {
        if (children.length === 0) {
            return null;
        }

        const discussionChildren = children.filter((child) => child.text.startsWith(DISCUSSION_PREFIX));
        const otherChildren = children.filter((child) => !child.text.startsWith(DISCUSSION_PREFIX));

        return (
            <>
                {discussionChildren.map((child, childIdx) => {
                    const summaryBody = child.text.slice(DISCUSSION_PREFIX.length).trim();

                    return (
                        <div
                            key={`disc-${childIdx}`}
                            className="rounded-[var(--radius-md)] border border-[var(--color-machine-line)] bg-[var(--color-machine-soft)] px-3.5 py-2.5 text-sm leading-relaxed text-ink"
                        >
                            <div className="mb-1 flex items-center gap-1.5 font-mono text-2xs font-medium tracking-[0.04em] text-[var(--color-machine-ink)] uppercase">
                                <Sparkles aria-hidden="true" className="size-3" strokeWidth={1.75} />
                                <span>{t('minutes.discussion_summary_label')}</span>
                            </div>
                            <p className="text-sm leading-relaxed text-ink">{renderInline(summaryBody)}</p>
                        </div>
                    );
                })}

                {otherChildren.length > 0 ? (
                    <ul className="list-disc space-y-2 pl-5 text-xs leading-relaxed text-ink-muted">
                        {otherChildren.map((child, childIdx) => {
                            const isSubItem = /^\d+\.\d+\b/.test(child.text);
                            const matchedSubAgenda =
                                isProceedings && isSubItem && agendaItems.length > 0
                                    ? matchAgendaItem(child.text, agendaItems)
                                    : undefined;

                            return (
                                <li
                                    key={`child-${childIdx}`}
                                    className={cn('space-y-1.5', isSubItem && 'list-none -ml-5 text-sm text-ink')}
                                >
                                    <div className="flex flex-wrap items-start justify-between gap-2">
                                        <span className={cn(isSubItem && 'font-medium text-ink')}>
                                            {renderInline(child.text)}
                                        </span>
                                        {renderAgendaBadgeAndButton(matchedSubAgenda)}
                                    </div>
                                    {renderNestedChildren(child.children, isProceedings)}
                                </li>
                            );
                        })}
                    </ul>
                ) : null}
            </>
        );
    }

    return (
        <article className={cn('text-base leading-7 text-ink', className)}>
            {blocks.map((block, index) => {
                if (block.type === 'h1') {
                    return (
                        <h2
                            key={index}
                            className="mb-5 border-b border-line pb-3 text-xl font-bold tracking-tight text-ink"
                        >
                            {renderInline(block.text)}
                        </h2>
                    );
                }

                if (block.type === 'h2') {
                    return (
                        <h3
                            key={index}
                            id={block.id}
                            className="mt-8 mb-3 scroll-mt-24 border-b border-line pb-2 text-base font-semibold text-ink first:mt-0"
                        >
                            {renderInline(block.text)}
                        </h3>
                    );
                }

                if (block.type === 'h3') {
                    return (
                        <h4 key={index} className="mt-5 mb-2 text-sm font-semibold text-ink">
                            {renderInline(block.text)}
                        </h4>
                    );
                }

                if (block.type === 'hr') {
                    return <hr key={index} className="my-6 border-line" />;
                }

                if (block.type === 'blockquote') {
                    const combined = normalizeText(block.lines.join(' '));
                    if (hideDuplicateBanner && normalizedBanner && combined === normalizedBanner) {
                        return null;
                    }

                    return (
                        <blockquote
                            key={index}
                            className="my-4 rounded-[var(--radius-md)] border-l-2 border-[var(--color-machine-line)] bg-surface-alt px-4 py-2.5 text-sm text-ink-muted"
                        >
                            {block.lines.map((line, lineIdx) => (
                                <p key={lineIdx} className={lineIdx > 0 ? 'mt-1.5' : undefined}>
                                    {renderInline(line)}
                                </p>
                            ))}
                        </blockquote>
                    );
                }

                if (block.type === 'ul') {
                    const keyValues = tryParseKeyValueList(block.items);
                    if (keyValues) {
                        return (
                            <dl
                                key={index}
                                className="my-3 grid grid-cols-1 gap-x-6 gap-y-2.5 rounded-[var(--radius-md)] border border-line bg-surface-alt/60 p-4 sm:grid-cols-2"
                            >
                                {keyValues.map((entry, itemIdx) => (
                                    <div key={itemIdx} className="min-w-0">
                                        <dt className="text-xs font-medium text-ink-subtle">{entry.label}</dt>
                                        <dd className="mt-0.5 text-sm font-medium text-ink">
                                            {renderInline(entry.value)}
                                        </dd>
                                    </div>
                                ))}
                            </dl>
                        );
                    }

                    const attendance = tryParseAttendanceList(block.items);
                    if (attendance) {
                        return (
                            <ul
                                key={index}
                                className="my-3 divide-y divide-line rounded-[var(--radius-md)] border border-line bg-surface-alt/40"
                            >
                                {attendance.map((entry, itemIdx) => (
                                    <li
                                        key={itemIdx}
                                        className="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5 text-sm"
                                    >
                                        <div className="min-w-0">
                                            <span className="font-medium text-ink">{entry.name}</span>
                                            {entry.note ? (
                                                <span className="ml-2 text-xs text-ink-muted">{entry.note}</span>
                                            ) : null}
                                        </div>
                                        <Badge variant={attendanceVariant(entry.status)} className="capitalize">
                                            {entry.status}
                                        </Badge>
                                    </li>
                                ))}
                            </ul>
                        );
                    }

                    const groupedAttendance = tryParseGroupedAttendance(block.items, block.section);
                    if (groupedAttendance) {
                        return (
                            <ul
                                key={index}
                                className="my-2 divide-y divide-line rounded-[var(--radius-md)] border border-line bg-surface-alt/40"
                            >
                                {groupedAttendance.map((entry, itemIdx) => (
                                    <li
                                        key={itemIdx}
                                        className="flex flex-wrap items-center justify-between gap-2 px-4 py-2 text-sm"
                                    >
                                        <span className="font-medium text-ink">{entry.name}</span>
                                        <span className="text-xs text-ink-muted">{entry.role}</span>
                                    </li>
                                ))}
                            </ul>
                        );
                    }

                    const isProceedings = (block.section ?? '').trim().toLowerCase() === 'proceedings';

                    return (
                        <ul key={index} className="my-3 list-disc space-y-2.5 pl-5 text-sm leading-relaxed text-ink">
                            {block.items.map((item, itemIdx) => {
                                const matchedAgenda = isProceedings && agendaItems.length > 0
                                    ? matchAgendaItem(item.text, agendaItems)
                                    : undefined;

                                return (
                                    <li key={itemIdx} className="space-y-2">
                                        <div className="flex flex-wrap items-start justify-between gap-2">
                                            <span className={cn(isProceedings && 'font-medium text-ink')}>
                                                {renderInline(item.text)}
                                            </span>
                                            {renderAgendaBadgeAndButton(matchedAgenda)}
                                        </div>
                                        {renderNestedChildren(item.children, isProceedings)}
                                    </li>
                                );
                            })}
                        </ul>
                    );
                }

                if (block.type === 'ol') {
                    const isProceedings = (block.section ?? '').trim().toLowerCase() === 'proceedings';

                    return (
                        <ol key={index} className="my-3 space-y-3 pl-1 text-sm leading-relaxed text-ink">
                            {block.items.map((item, itemIdx) => {
                                const matchedAgenda =
                                    isProceedings && agendaItems.length > 0
                                        ? matchAgendaItem(`${item.number}. ${item.text}`, agendaItems)
                                        : undefined;

                                return (
                                    <li key={itemIdx} className="space-y-2">
                                        <div className="flex flex-wrap items-start justify-between gap-2">
                                            <span className={cn(isProceedings && 'font-medium text-ink')}>
                                                <span className="mr-1.5 font-semibold tabular-nums">{item.number}.</span>
                                                {renderInline(item.text)}
                                            </span>
                                            {renderAgendaBadgeAndButton(matchedAgenda)}
                                        </div>
                                        {item.children.length > 0 ? (
                                            <div className="pl-5">
                                                {renderNestedChildren(item.children, isProceedings)}
                                            </div>
                                        ) : null}
                                    </li>
                                );
                            })}
                        </ol>
                    );
                }

                return (
                    <p key={index} className="my-3 text-sm leading-7 text-ink first:mt-0">
                        {renderInline(block.text)}
                    </p>
                );
            })}
        </article>
    );
}
