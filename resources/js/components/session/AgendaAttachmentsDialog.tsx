import { DocumentPdfViewer } from '@/components/documents/DocumentPdfViewer';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogFooter } from '@/components/ui/dialog';
import { Field, fieldAria } from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import { StatusChip } from '@/components/ui/status';
import { useTranslations } from '@/lib/i18n';
import {
    formatFileSize,
    iconForMediaKind,
    type AgendaAttachmentItem,
    type ChamberMediaItem,
} from '@/lib/mediaAttachments';
import { cn } from '@/lib/utils';
import { Link, router, useForm } from '@inertiajs/react';
import {
    Check,
    ChevronDown,
    ChevronUp,
    Download,
    Eye,
    Library,
    Pencil,
    Plus,
    Trash2,
    Upload,
    X,
} from 'lucide-react';
import { FormEvent, useState } from 'react';

type Props = {
    sessionId: string;
    agendaItemId: string;
    agendaItemTitle: string;
    agendaItemCategory?: string | null;
    attachments: AgendaAttachmentItem[];
    libraryItems: ChamberMediaItem[];
    editable: boolean;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    maxKilobytes?: number;
};

export function AgendaAttachmentsDialog({
    sessionId,
    agendaItemId,
    agendaItemTitle,
    agendaItemCategory,
    attachments,
    libraryItems,
    editable,
    open,
    onOpenChange,
    maxKilobytes = 256000,
}: Props) {
    const { t } = useTranslations();
    const [tab, setTab] = useState<'upload' | 'library'>('upload');
    const [preview, setPreview] = useState<AgendaAttachmentItem | null>(null);
    const [editingId, setEditingId] = useState<string | null>(null);
    const [editingTitle, setEditingTitle] = useState('');
    const [attachingLibraryId, setAttachingLibraryId] = useState<string | null>(null);

    const uploadForm = useForm<{
        file: File | null;
        title: string;
        save_to_library: boolean;
        auto_attach_category: string;
    }>({
        file: null,
        title: '',
        save_to_library: false,
        auto_attach_category: '',
    });

    const isInvocation = agendaItemCategory === 'convocation';
    const maxMb = Math.round(maxKilobytes / 1024);

    function handleUpload(event: FormEvent) {
        event.preventDefault();

        if (!uploadForm.data.file) {
            return;
        }

        uploadForm.post(`/sessions/${sessionId}/agenda/${agendaItemId}/attachments`, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                uploadForm.reset();
            },
        });
    }

    function attachLibraryItem(media: ChamberMediaItem) {
        setAttachingLibraryId(media.id);
        router.post(
            `/sessions/${sessionId}/agenda/${agendaItemId}/attachments`,
            {
                chamber_media_id: media.id,
                title: media.title,
            },
            {
                preserveScroll: true,
                onFinish: () => setAttachingLibraryId(null),
            },
        );
    }

    function moveAttachment(index: number, direction: -1 | 1) {
        const swap = index + direction;

        if (swap < 0 || swap >= attachments.length) {
            return;
        }

        const next = [...attachments];
        const a = next[index];
        const b = next[swap];

        if (!a || !b) {
            return;
        }

        next[index] = b;
        next[swap] = a;

        router.post(
            `/sessions/${sessionId}/agenda/${agendaItemId}/attachments/reorder`,
            { ordered_ids: next.map((row) => row.id) },
            { preserveScroll: true },
        );
    }

    function saveRename(attachmentId: string) {
        const trimmed = editingTitle.trim();

        if (!trimmed) {
            setEditingId(null);

            return;
        }

        router.put(
            `/sessions/${sessionId}/agenda/${agendaItemId}/attachments/${attachmentId}`,
            { title: trimmed },
            {
                preserveScroll: true,
                onSuccess: () => setEditingId(null),
            },
        );
    }

    function deleteAttachment(attachmentId: string) {
        router.delete(`/sessions/${sessionId}/agenda/${agendaItemId}/attachments/${attachmentId}`, {
            preserveScroll: true,
        });
    }

    return (
        <>
            <Dialog open={open} onOpenChange={onOpenChange}>
                <DialogContent
                    title={`${t('sessions.attachments.title')} — ${agendaItemTitle}`}
                    size="lg"
                >
                    <div className="flex flex-col gap-5">
                        {/* Existing ordered attachments */}
                        <div>
                            {attachments.length === 0 ? (
                                <p className="rounded-md border border-dashed border-border bg-surface-muted/40 px-4 py-6 text-center text-sm text-ink-muted">
                                    {t('sessions.attachments.empty')}
                                </p>
                            ) : (
                                <ul className="divide-y divide-border rounded-md border border-border bg-surface">
                                    {attachments.map((att, index) => {
                                        const Icon = iconForMediaKind(att.media_kind);
                                        const isEditing = editingId === att.id;

                                        return (
                                            <li
                                                key={att.id}
                                                className="flex flex-wrap items-center justify-between gap-2 px-3 py-2.5"
                                            >
                                                <div className="flex min-w-0 flex-1 items-center gap-2.5">
                                                    {editable && attachments.length > 1 ? (
                                                        <div className="flex flex-col">
                                                            <button
                                                                type="button"
                                                                disabled={index === 0}
                                                                onClick={() => moveAttachment(index, -1)}
                                                                className="rounded p-0.5 text-ink-faint hover:bg-surface-muted hover:text-ink disabled:opacity-30"
                                                                aria-label="Move up"
                                                            >
                                                                <ChevronUp className="size-3.5" />
                                                            </button>
                                                            <button
                                                                type="button"
                                                                disabled={index === attachments.length - 1}
                                                                onClick={() => moveAttachment(index, 1)}
                                                                className="rounded p-0.5 text-ink-faint hover:bg-surface-muted hover:text-ink disabled:opacity-30"
                                                                aria-label="Move down"
                                                            >
                                                                <ChevronDown className="size-3.5" />
                                                            </button>
                                                        </div>
                                                    ) : null}

                                                    <span className="flex size-8 shrink-0 items-center justify-center rounded bg-surface-muted text-accent">
                                                        <Icon className="size-4" strokeWidth={1.75} />
                                                    </span>

                                                    <div className="min-w-0 flex-1">
                                                        {isEditing ? (
                                                            <div className="flex items-center gap-1.5">
                                                                <Input
                                                                    value={editingTitle}
                                                                    onChange={(e) => setEditingTitle(e.target.value)}
                                                                    className="h-8 text-sm"
                                                                    autoFocus
                                                                />
                                                                <Button
                                                                    type="button"
                                                                    size="sm"
                                                                    onClick={() => saveRename(att.id)}
                                                                >
                                                                    <Check className="size-3.5" />
                                                                </Button>
                                                                <Button
                                                                    type="button"
                                                                    size="sm"
                                                                    variant="ghost"
                                                                    onClick={() => setEditingId(null)}
                                                                >
                                                                    <X className="size-3.5" />
                                                                </Button>
                                                            </div>
                                                        ) : (
                                                            <>
                                                                <div className="flex flex-wrap items-center gap-1.5">
                                                                    <span className="text-xs font-mono text-ink-faint">
                                                                        {index + 1}.
                                                                    </span>
                                                                    <span className="truncate text-sm font-medium text-ink">
                                                                        {att.title}
                                                                    </span>
                                                                    <StatusChip tone="draft">
                                                                        {t(`sessions.attachments.kind.${att.media_kind}`)}
                                                                    </StatusChip>
                                                                </div>
                                                                <p className="truncate text-xs text-ink-muted">
                                                                    {att.original_filename} · {formatFileSize(att.file_size)}
                                                                </p>
                                                            </>
                                                        )}
                                                    </div>
                                                </div>

                                                <div className="flex shrink-0 items-center gap-1">
                                                    {att.can_project ? (
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="ghost"
                                                            onClick={() => setPreview(att)}
                                                            aria-label={t('sessions.attachments.preview')}
                                                        >
                                                            <Eye className="size-4" strokeWidth={1.75} />
                                                        </Button>
                                                    ) : null}

                                                    <a
                                                        href={att.download_url}
                                                        className="inline-flex size-8 items-center justify-center rounded-md text-ink-muted hover:bg-surface-muted hover:text-ink"
                                                        aria-label={t('sessions.attachments.download')}
                                                    >
                                                        <Download className="size-4" strokeWidth={1.75} />
                                                    </a>

                                                    {editable && !isEditing ? (
                                                        <>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="ghost"
                                                                onClick={() => {
                                                                    setEditingId(att.id);
                                                                    setEditingTitle(att.title);
                                                                }}
                                                                aria-label={t('common.edit')}
                                                            >
                                                                <Pencil className="size-3.5" strokeWidth={1.75} />
                                                            </Button>
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="ghost"
                                                                onClick={() => deleteAttachment(att.id)}
                                                                aria-label={t('common.delete')}
                                                            >
                                                                <Trash2 className="size-4 text-danger" strokeWidth={1.75} />
                                                            </Button>
                                                        </>
                                                    ) : null}
                                                </div>
                                            </li>
                                        );
                                    })}
                                </ul>
                            )}
                        </div>

                        {/* Add attachment controls */}
                        {editable ? (
                            <div className="rounded-md border border-border bg-surface-muted/30 p-4">
                                <div className="mb-4 flex items-center justify-between gap-2 border-b border-border pb-2">
                                    <div className="flex gap-2">
                                        <button
                                            type="button"
                                            onClick={() => setTab('upload')}
                                            className={cn(
                                                'inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-semibold transition',
                                                tab === 'upload'
                                                    ? 'bg-accent text-white'
                                                    : 'text-ink-muted hover:bg-surface-muted hover:text-ink',
                                            )}
                                        >
                                            <Upload className="size-3.5" />
                                            {t('sessions.attachments.upload_tab')}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setTab('library')}
                                            className={cn(
                                                'inline-flex items-center gap-1.5 rounded-md px-3 py-1.5 text-xs font-semibold transition',
                                                tab === 'library'
                                                    ? 'bg-accent text-white'
                                                    : 'text-ink-muted hover:bg-surface-muted hover:text-ink',
                                            )}
                                        >
                                            <Library className="size-3.5" />
                                            {t('sessions.attachments.library_tab')} ({libraryItems.length})
                                        </button>
                                    </div>

                                    <Link
                                        href="/settings/chamber-media"
                                        className="text-xs font-medium text-accent hover:underline"
                                    >
                                        {t('sessions.attachments.manage_library')}
                                    </Link>
                                </div>

                                {tab === 'upload' ? (
                                    <form onSubmit={handleUpload} className="grid gap-3 md:grid-cols-2">
                                        <Field
                                            id={`attachment-file-${agendaItemId}`}
                                            label={t('sessions.attachments.upload_tab')}
                                            hint={`Video, audio, image, PDF, or Office file (max ${maxMb} MB)`}
                                            error={uploadForm.errors.file}
                                            required
                                        >
                                            <input
                                                type="file"
                                                onChange={(e) => {
                                                    const picked = e.target.files?.[0] ?? null;
                                                    uploadForm.setData('file', picked);
                                                    if (picked && !uploadForm.data.title) {
                                                        uploadForm.setData(
                                                            'title',
                                                            picked.name.replace(/\.[^.]+$/, '').replace(/[_-]+/g, ' '),
                                                        );
                                                    }
                                                }}
                                                className="block w-full rounded-md border border-border bg-surface px-2.5 py-1.5 text-xs text-ink file:mr-2.5 file:rounded file:border-0 file:bg-accent/10 file:px-2.5 file:py-1 file:text-xs file:font-semibold file:text-accent"
                                                {...fieldAria(`attachment-file-${agendaItemId}`, {
                                                    error: uploadForm.errors.file,
                                                })}
                                            />
                                        </Field>

                                        <Field
                                            id={`attachment-title-${agendaItemId}`}
                                            label={t('sessions.attachments.display_title')}
                                            error={uploadForm.errors.title}
                                        >
                                            <Input
                                                id={`attachment-title-${agendaItemId}`}
                                                value={uploadForm.data.title}
                                                onChange={(e) => uploadForm.setData('title', e.target.value)}
                                                placeholder={t('sessions.attachments.display_title_placeholder')}
                                            />
                                        </Field>

                                        <div className="flex flex-col gap-2 md:col-span-2">
                                            <label className="inline-flex items-center gap-2 text-xs text-ink">
                                                <input
                                                    type="checkbox"
                                                    checked={uploadForm.data.save_to_library}
                                                    onChange={(e) => {
                                                        uploadForm.setData('save_to_library', e.target.checked);
                                                        if (!e.target.checked) {
                                                            uploadForm.setData('auto_attach_category', '');
                                                        }
                                                    }}
                                                    className="size-4 rounded border-border text-accent"
                                                />
                                                <span>{t('sessions.attachments.save_to_library')}</span>
                                            </label>

                                            {uploadForm.data.save_to_library && isInvocation ? (
                                                <label className="ml-6 inline-flex items-center gap-2 text-xs text-ink-muted">
                                                    <input
                                                        type="checkbox"
                                                        checked={uploadForm.data.auto_attach_category === 'convocation'}
                                                        onChange={(e) =>
                                                            uploadForm.setData(
                                                                'auto_attach_category',
                                                                e.target.checked ? 'convocation' : '',
                                                            )
                                                        }
                                                        className="size-4 rounded border-border text-accent"
                                                    />
                                                    <span>{t('sessions.attachments.auto_attach_invocation')}</span>
                                                </label>
                                            ) : null}
                                        </div>

                                        {uploadForm.progress ? (
                                            <div className="md:col-span-2">
                                                <div className="h-1.5 w-full overflow-hidden rounded-full bg-surface-muted">
                                                    <div
                                                        className="h-full bg-accent transition-all"
                                                        style={{ width: `${uploadForm.progress.percentage ?? 0}%` }}
                                                    />
                                                </div>
                                            </div>
                                        ) : null}

                                        <div className="flex justify-end md:col-span-2">
                                            <Button
                                                type="submit"
                                                size="sm"
                                                disabled={uploadForm.processing || !uploadForm.data.file}
                                            >
                                                <Upload className="size-3.5" />
                                                {uploadForm.processing
                                                    ? t('sessions.attachments.uploading')
                                                    : t('sessions.attachments.upload_button')}
                                            </Button>
                                        </div>
                                    </form>
                                ) : libraryItems.length === 0 ? (
                                    <p className="py-4 text-center text-xs text-ink-muted">
                                        {t('sessions.attachments.library_empty')}
                                    </p>
                                ) : (
                                    <ul className="max-h-56 divide-y divide-border overflow-y-auto rounded border border-border bg-surface">
                                        {libraryItems.map((media) => {
                                            const Icon = iconForMediaKind(media.media_kind);

                                            return (
                                                <li
                                                    key={media.id}
                                                    className="flex items-center justify-between gap-2 px-3 py-2"
                                                >
                                                    <div className="flex min-w-0 items-center gap-2.5">
                                                        <Icon className="size-4 shrink-0 text-accent" strokeWidth={1.75} />
                                                        <div className="min-w-0">
                                                            <p className="truncate text-sm font-medium text-ink">
                                                                {media.title}
                                                            </p>
                                                            <p className="truncate text-xs text-ink-muted">
                                                                {media.original_filename} · {formatFileSize(media.file_size)}
                                                            </p>
                                                        </div>
                                                    </div>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="secondary"
                                                        disabled={attachingLibraryId === media.id}
                                                        onClick={() => attachLibraryItem(media)}
                                                    >
                                                        <Plus className="size-3.5" />
                                                        {t('sessions.attachments.attach_from_library')}
                                                    </Button>
                                                </li>
                                            );
                                        })}
                                    </ul>
                                )}
                            </div>
                        ) : null}
                    </div>

                    <DialogFooter>
                        <Button type="button" variant="secondary" onClick={() => onOpenChange(false)}>
                            {t('common.close')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <Dialog open={Boolean(preview)} onOpenChange={(isOpen) => !isOpen && setPreview(null)}>
                <DialogContent
                    title={preview?.title ?? ''}
                    description={preview?.original_filename ?? ''}
                    size="lg"
                >
                    {preview ? (
                        <div className="flex max-h-[70vh] flex-col items-center justify-center overflow-auto rounded-md bg-surface-muted/40 p-2">
                            {preview.media_kind === 'video' ? (
                                <video
                                    src={preview.stream_url}
                                    controls
                                    className="max-h-[64vh] w-full rounded bg-black"
                                />
                            ) : preview.media_kind === 'audio' ? (
                                <audio src={preview.stream_url} controls className="w-full" />
                            ) : preview.media_kind === 'image' ? (
                                <img
                                    src={preview.stream_url}
                                    alt={preview.title}
                                    className="max-h-[64vh] max-w-full rounded object-contain"
                                />
                            ) : preview.preview_url ? (
                                <div className="h-[64vh] w-full">
                                    <DocumentPdfViewer
                                        src={preview.preview_url}
                                        presentation
                                        className="h-full"
                                    />
                                </div>
                            ) : null}
                        </div>
                    ) : null}
                    <DialogFooter>
                        <Button type="button" variant="secondary" onClick={() => setPreview(null)}>
                            {t('common.close')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
