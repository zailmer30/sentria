import { cn } from '@/lib/utils';
import { Fragment, type ReactNode } from 'react';

type MarkdownBlock =
    | { type: 'h1'; text: string }
    | { type: 'h2'; text: string }
    | { type: 'h3'; text: string }
    | { type: 'hr' }
    | { type: 'code'; language: string; code: string }
    | { type: 'blockquote'; lines: string[] }
    | { type: 'ul'; items: string[] }
    | { type: 'ol'; items: string[] }
    | { type: 'paragraph'; text: string };

function isBoundary(line: string): boolean {
    const trimmed = line.trim();

    return (
        trimmed === '' ||
        /^#{1,3}\s+/.test(trimmed) ||
        /^```/.test(trimmed) ||
        /^(-{3,}|\*{3,}|_{3,})$/.test(trimmed) ||
        /^>\s?/.test(trimmed) ||
        /^[-*]\s+/.test(trimmed) ||
        /^\d+\.\s+/.test(trimmed)
    );
}

function parseBlocks(content: string): MarkdownBlock[] {
    const lines = content.replace(/\r\n?/g, '\n').split('\n');
    const blocks: MarkdownBlock[] = [];
    let index = 0;

    while (index < lines.length) {
        const raw = lines[index] ?? '';
        const trimmed = raw.trim();

        if (trimmed === '') {
            index += 1;
            continue;
        }

        if (/^```/.test(trimmed)) {
            const language = trimmed.slice(3).trim();
            const codeLines: string[] = [];
            index += 1;

            while (index < lines.length) {
                const current = lines[index] ?? '';
                if (/^```/.test(current.trim())) {
                    index += 1;
                    break;
                }
                codeLines.push(current);
                index += 1;
            }

            blocks.push({ type: 'code', language, code: codeLines.join('\n') });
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
            blocks.push({ type: 'h2', text: h2Match[1].trim() });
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
            const items: string[] = [];

            while (index < lines.length) {
                const current = (lines[index] ?? '').trim();
                const match = current.match(/^[-*]\s+(.+)$/);
                if (!match?.[1]) {
                    break;
                }
                items.push(match[1].trim());
                index += 1;
            }

            if (items.length > 0) {
                blocks.push({ type: 'ul', items });
            }
            continue;
        }

        if (/^\d+\.\s+/.test(trimmed)) {
            const items: string[] = [];

            while (index < lines.length) {
                const current = (lines[index] ?? '').trim();
                const match = current.match(/^\d+\.\s+(.+)$/);
                if (!match?.[1]) {
                    break;
                }
                items.push(match[1].trim());
                index += 1;
            }

            if (items.length > 0) {
                blocks.push({ type: 'ol', items });
            }
            continue;
        }

        const paragraphLines: string[] = [trimmed];
        index += 1;

        while (index < lines.length && !isBoundary(lines[index] ?? '')) {
            paragraphLines.push((lines[index] ?? '').trim());
            index += 1;
        }

        blocks.push({ type: 'paragraph', text: paragraphLines.join(' ') });
    }

    return blocks;
}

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
                    className="rounded-[var(--radius-xs)] border border-line bg-surface px-1.5 py-0.5 font-mono text-xs text-ink"
                >
                    {part.slice(1, -1)}
                </code>
            );
        }

        return <Fragment key={idx}>{part}</Fragment>;
    });
}

type AiMarkdownProps = {
    content: string;
    className?: string;
};

/**
 * Lightweight, XSS-safe Markdown renderer for Ask Legislative AI answers.
 */
export function AiMarkdown({ content, className }: AiMarkdownProps) {
    const blocks = parseBlocks(content);

    return (
        <div className={cn('space-y-3 text-sm leading-6 text-ink', className)}>
            {blocks.map((block, index) => {
                if (block.type === 'h1') {
                    return (
                        <h3 key={index} className="text-base font-bold tracking-tight text-ink">
                            {renderInline(block.text)}
                        </h3>
                    );
                }

                if (block.type === 'h2') {
                    return (
                        <h4 key={index} className="pt-1 text-sm font-semibold text-ink">
                            {renderInline(block.text)}
                        </h4>
                    );
                }

                if (block.type === 'h3') {
                    return (
                        <h5 key={index} className="text-sm font-medium text-ink">
                            {renderInline(block.text)}
                        </h5>
                    );
                }

                if (block.type === 'hr') {
                    return <hr key={index} className="border-line" />;
                }

                if (block.type === 'code') {
                    return (
                        <pre
                            key={index}
                            className="overflow-x-auto rounded-[var(--radius-md)] border border-line bg-surface p-3 font-mono text-xs leading-5 text-ink"
                        >
                            <code>{block.code}</code>
                        </pre>
                    );
                }

                if (block.type === 'blockquote') {
                    return (
                        <blockquote
                            key={index}
                            className="rounded-[var(--radius-sm)] border-l-2 border-[var(--color-machine-line)] bg-surface/80 px-3 py-2 text-xs leading-5 text-ink-muted"
                        >
                            {block.lines.map((line, lineIdx) => (
                                <p key={lineIdx} className={lineIdx > 0 ? 'mt-1' : undefined}>
                                    {renderInline(line)}
                                </p>
                            ))}
                        </blockquote>
                    );
                }

                if (block.type === 'ul') {
                    return (
                        <ul key={index} className="list-disc space-y-1 pl-5">
                            {block.items.map((item, itemIdx) => (
                                <li key={itemIdx}>{renderInline(item)}</li>
                            ))}
                        </ul>
                    );
                }

                if (block.type === 'ol') {
                    return (
                        <ol key={index} className="list-decimal space-y-1 pl-5">
                            {block.items.map((item, itemIdx) => (
                                <li key={itemIdx}>{renderInline(item)}</li>
                            ))}
                        </ol>
                    );
                }

                return <p key={index}>{renderInline(block.text)}</p>;
            })}
        </div>
    );
}
