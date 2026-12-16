import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Field, fieldAria } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { useTranslations } from '@/lib/i18n';
import { Plus, X } from 'lucide-react';
import { KeyboardEvent, useId, useState } from 'react';

type AuthorFieldsProps = {
    author: string;
    coAuthors: string[];
    suggestions: string[];
    onAuthorChange: (value: string) => void;
    onCoAuthorsChange: (value: string[]) => void;
    authorError?: string;
    coAuthorsError?: string;
    idPrefix?: string;
    compact?: boolean;
};

export function AuthorFields({
    author,
    coAuthors,
    suggestions,
    onAuthorChange,
    onCoAuthorsChange,
    authorError,
    coAuthorsError,
    idPrefix = 'legislation',
    compact = false,
}: AuthorFieldsProps) {
    const { t } = useTranslations();
    const listId = useId();
    const [draft, setDraft] = useState('');

    const authorId = `${idPrefix}_author`;
    const coAuthorId = `${idPrefix}_co_authors`;

    function addNames(raw: string) {
        const parts = raw
            .split(';')
            .map((part) => part.trim())
            .filter(Boolean);

        if (parts.length === 0) {
            return;
        }

        const seen = new Set(coAuthors.map((name) => name.toLowerCase()));
        const next = [...coAuthors];

        for (const name of parts) {
            const lower = name.toLowerCase();

            if (!seen.has(lower)) {
                seen.add(lower);
                next.push(name);
            }
        }

        onCoAuthorsChange(next);
        setDraft('');
    }

    function removeCoAuthor(index: number) {
        onCoAuthorsChange(coAuthors.filter((_, currentIndex) => currentIndex !== index));
    }

    function handleDraftKeyDown(event: KeyboardEvent<HTMLInputElement>) {
        if (event.key === 'Enter' || event.key === ';') {
            event.preventDefault();
            addNames(draft);
        } else if (event.key === 'Backspace' && draft === '' && coAuthors.length > 0) {
            removeCoAuthor(coAuthors.length - 1);
        }
    }

    return (
        <div className={compact ? 'grid gap-3 sm:grid-cols-2' : 'grid gap-4 sm:grid-cols-2'}>
            <datalist id={listId}>
                {suggestions.map((name) => (
                    <option key={name} value={name} />
                ))}
            </datalist>

            <Field
                id={authorId}
                label={t('legislation.principal_author')}
                hint={compact ? undefined : t('legislation.principal_author_hint')}
                error={authorError}
            >
                <Input
                    {...fieldAria(authorId, {
                        hint: compact ? undefined : t('legislation.principal_author_hint'),
                        error: authorError,
                    })}
                    list={listId}
                    value={author}
                    onChange={(event) => onAuthorChange(event.target.value)}
                    placeholder={t('legislation.principal_author_placeholder')}
                    autoComplete="off"
                />
            </Field>

            <Field
                id={coAuthorId}
                label={t('legislation.co_authors')}
                hint={compact ? undefined : t('legislation.co_authors_hint')}
                error={coAuthorsError}
            >
                <div className="flex gap-2">
                    <Input
                        {...fieldAria(coAuthorId, {
                            hint: compact ? undefined : t('legislation.co_authors_hint'),
                            error: coAuthorsError,
                        })}
                        list={listId}
                        value={draft}
                        onChange={(event) => setDraft(event.target.value)}
                        onKeyDown={handleDraftKeyDown}
                        onBlur={() => {
                            if (draft.trim() !== '') {
                                addNames(draft);
                            }
                        }}
                        placeholder={t('legislation.co_authors_placeholder')}
                        autoComplete="off"
                    />
                    <Button
                        type="button"
                        variant="secondary"
                        onClick={() => addNames(draft)}
                        disabled={draft.trim() === ''}
                        aria-label={t('legislation.add_co_author')}
                    >
                        <Plus aria-hidden="true" strokeWidth={1.75} />
                    </Button>
                </div>

                {coAuthors.length > 0 ? (
                    <div className="mt-2 flex flex-wrap gap-1.5">
                        {coAuthors.map((name, index) => (
                            <Badge key={`${name}-${index}`} variant="secondary" className="gap-1 py-1 pr-1 pl-2 text-xs">
                                <span>{name}</span>
                                <button
                                    type="button"
                                    onClick={() => removeCoAuthor(index)}
                                    className="rounded-xs p-0.5 text-ink-muted hover:bg-surface hover:text-ink"
                                    aria-label={t('legislation.remove_co_author', { name })}
                                >
                                    <X aria-hidden="true" className="size-3" />
                                </button>
                            </Badge>
                        ))}
                    </div>
                ) : null}
            </Field>
        </div>
    );
}
