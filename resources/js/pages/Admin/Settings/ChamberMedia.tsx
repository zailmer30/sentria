import { DocumentPdfViewer } from '@/components/documents/DocumentPdfViewer';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogFooter } from '@/components/ui/dialog';
import { EmptyState } from '@/components/ui/empty-state';
import { Field, fieldAria } from '@/components/ui/field';
import { IndexHeader } from '@/components/ui/index-header';
import { Input, Textarea } from '@/components/ui/input';
import { Panel, PanelBody, PanelHead, PanelTitle } from '@/components/ui/panel';
import { StatusChip } from '@/components/ui/status';
import AppLayout from '@/layouts/AppLayout';
import { useTranslations } from '@/lib/i18n';
import {
    formatFileSize,
    iconForMediaKind,
    type ChamberMediaItem,
} from '@/lib/mediaAttachments';
import { Link, router, useForm } from '@inertiajs/react';
import {
    ArrowLeft,
    ChevronDown,
    ChevronUp,
    Download,
    Eye,
    Film,
    Sparkles,
    Trash2,
    Upload,
} from 'lucide-react';
import { FormEvent, useState } from 'react';

type Props = {
    media_items: ChamberMediaItem[];
    max_kilobytes: number;
    soffice_available: boolean;
};

export default function ChamberMediaSettings({ media_items, max_kilobytes }: Props) {
    const { t } = useTranslations();
    const [previewItem, setPreviewItem] = useState<ChamberMediaItem | null>(null);

    const form = useForm<{
        file: File | null;
        title: string;
        description: string;
        auto_attach_category: string;
    }>({
        file: null,
        title: '',
        description: '',
        auto_attach_category: 'convocation',
    });

    function handleUpload(event: FormEvent) {
        event.preventDefault();

        if (!form.data.file) {
            return;
        }

        form.post('/settings/chamber-media', {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                form.setData('auto_attach_category', 'convocation');
            },
        });
    }

    function toggleAutoAttach(item: ChamberMediaItem) {
        router.put(
            `/settings/chamber-media/${item.id}`,
            {
                title: item.title,
                description: item.description ?? '',
                auto_attach_category: item.auto_attach_category === 'convocation' ? null : 'convocation',
            },
            { preserveScroll: true },
        );
    }

    function moveItem(index: number, direction: -1 | 1) {
        const swap = index + direction;

        if (swap < 0 || swap >= media_items.length) {
            return;
        }

        const next = [...media_items];
        const a = next[index];
        const b = next[swap];

        if (!a || !b) {
            return;
        }

        next[index] = b;
        next[swap] = a;

        router.post(
            '/settings/chamber-media/reorder',
            { ordered_ids: next.map((row) => row.id) },
            { preserveScroll: true },
        );
    }

    function removeItem(item: ChamberMediaItem) {
        router.delete(`/settings/chamber-media/${item.id}`, { preserveScroll: true });
    }

    const maxMb = Math.round(max_kilobytes / 1024);

    return (
        <AppLayout title={t('settings.chamber_media.title')}>
            <div className="flex flex-col gap-5">
                <div>
                    <Link
                        href="/settings"
                        className="inline-flex items-center gap-1.5 text-sm font-medium text-ink-muted hover:text-ink"
                    >
                        <ArrowLeft aria-hidden className="size-4" strokeWidth={1.75} />
                        {t('settings.title')}
                    </Link>
                </div>

                <IndexHeader
                    eyebrow={t('index.eyebrow.administration')}
                    title={t('settings.chamber_media.title')}
                    description={t('settings.chamber_media.intro')}
                />

                <Panel>
                    <PanelHead>
                        <PanelTitle>{t('settings.chamber_media.upload_heading')}</PanelTitle>
                    </PanelHead>
                    <PanelBody>
                        <form onSubmit={handleUpload} className="grid gap-4 md:grid-cols-2">
                            <Field
                                id="chamber-media-file"
                                label={t('sessions.attachments.upload_tab')}
                                hint={`Video, audio, image, PDF, or Office file (max ${maxMb} MB)`}
                                error={form.errors.file}
                                required
                            >
                                <input
                                    type="file"
                                    onChange={(e) => {
                                        const picked = e.target.files?.[0] ?? null;
                                        form.setData('file', picked);
                                        if (picked && !form.data.title) {
                                            form.setData(
                                                'title',
                                                picked.name.replace(/\.[^.]+$/, '').replace(/[_-]+/g, ' '),
                                            );
                                        }
                                    }}
                                    className="block w-full rounded-md border border-border bg-surface px-3 py-2 text-sm text-ink file:mr-3 file:rounded file:border-0 file:bg-accent/10 file:px-3 file:py-1 file:text-xs file:font-semibold file:text-accent hover:file:bg-accent/15"
                                    {...fieldAria('chamber-media-file', { error: form.errors.file })}
                                />
                            </Field>

                            <Field
                                id="chamber-media-title"
                                label={t('sessions.attachments.display_title')}
                                error={form.errors.title}
                            >
                                <Input
                                    id="chamber-media-title"
                                    value={form.data.title}
                                    onChange={(e) => form.setData('title', e.target.value)}
                                    placeholder={t('sessions.attachments.display_title_placeholder')}
                                />
                            </Field>

                            <div className="md:col-span-2">
                                <Field
                                    id="chamber-media-description"
                                    label={t('settings.chamber_media.description')}
                                    error={form.errors.description}
                                >
                                    <Textarea
                                        id="chamber-media-description"
                                        rows={2}
                                        value={form.data.description}
                                        onChange={(e) => form.setData('description', e.target.value)}
                                    />
                                </Field>
                            </div>

                            <div className="flex flex-wrap items-center justify-between gap-3 md:col-span-2">
                                <label className="inline-flex items-center gap-2 text-sm text-ink">
                                    <input
                                        type="checkbox"
                                        checked={form.data.auto_attach_category === 'convocation'}
                                        onChange={(e) =>
                                            form.setData('auto_attach_category', e.target.checked ? 'convocation' : '')
                                        }
                                        className="size-4 rounded border-border text-accent focus:ring-accent"
                                    />
                                    <span>{t('settings.chamber_media.toggle_auto_invocation')}</span>
                                </label>

                                <Button type="submit" disabled={form.processing || !form.data.file}>
                                    <Upload aria-hidden className="size-4" strokeWidth={1.75} />
                                    {form.processing
                                        ? t('sessions.attachments.uploading')
                                        : t('settings.chamber_media.upload_heading')}
                                </Button>
                            </div>

                            {form.progress ? (
                                <div className="md:col-span-2">
                                    <div className="h-2 w-full overflow-hidden rounded-full bg-surface-muted">
                                        <div
                                            className="h-full bg-accent transition-all"
                                            style={{ width: `${form.progress.percentage ?? 0}%` }}
                                        />
                                    </div>
                                </div>
                            ) : null}
                        </form>
                    </PanelBody>
                </Panel>

                <Panel>
                    <PanelHead>
                        <PanelTitle>{t('settings.chamber_media.library_heading')}</PanelTitle>
                    </PanelHead>
                    <PanelBody className="p-0">
                        {media_items.length === 0 ? (
                            <div className="p-6">
                                <EmptyState
                                    bare
                                    icon={Film}
                                    title={t('settings.chamber_media.title')}
                                    description={t('settings.chamber_media.empty')}
                                />
                            </div>
                        ) : (
                            <ul className="divide-y divide-border">
                                {media_items.map((item, index) => {
                                    const Icon = iconForMediaKind(item.media_kind);
                                    const isAutoInvocation = item.auto_attach_category === 'convocation';

                                    return (
                                        <li
                                            key={item.id}
                                            className="flex flex-wrap items-center justify-between gap-3 px-4 py-3"
                                        >
                                            <div className="flex min-w-0 flex-1 items-center gap-3">
                                                <div className="flex flex-col gap-0.5">
                                                    <button
                                                        type="button"
                                                        disabled={index === 0}
                                                        onClick={() => moveItem(index, -1)}
                                                        className="rounded p-0.5 text-ink-faint hover:bg-surface-muted hover:text-ink disabled:opacity-30"
                                                        aria-label="Move up"
                                                    >
                                                        <ChevronUp className="size-3.5" />
                                                    </button>
                                                    <button
                                                        type="button"
                                                        disabled={index === media_items.length - 1}
                                                        onClick={() => moveItem(index, 1)}
                                                        className="rounded p-0.5 text-ink-faint hover:bg-surface-muted hover:text-ink disabled:opacity-30"
                                                        aria-label="Move down"
                                                    >
                                                        <ChevronDown className="size-3.5" />
                                                    </button>
                                                </div>

                                                <span className="flex size-9 shrink-0 items-center justify-center rounded-md bg-surface-muted text-accent">
                                                    <Icon className="size-4" strokeWidth={1.75} />
                                                </span>

                                                <div className="min-w-0 flex-1">
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <span className="truncate text-sm font-semibold text-ink">
                                                            {item.title}
                                                        </span>
                                                        <StatusChip tone="draft">
                                                            {t(`sessions.attachments.kind.${item.media_kind}`)}
                                                        </StatusChip>
                                                        {isAutoInvocation ? (
                                                            <StatusChip tone="moving">
                                                                {t('settings.chamber_media.auto_invocation_badge')}
                                                            </StatusChip>
                                                        ) : null}
                                                    </div>
                                                    <p className="truncate text-xs text-ink-muted">
                                                        {item.original_filename} · {formatFileSize(item.file_size)}
                                                        {item.description ? ` · ${item.description}` : ''}
                                                    </p>
                                                </div>
                                            </div>

                                            <div className="flex shrink-0 flex-wrap items-center gap-1.5">
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant={isAutoInvocation ? 'primary' : 'secondary'}
                                                    onClick={() => toggleAutoAttach(item)}
                                                >
                                                    <Sparkles aria-hidden className="size-3.5" strokeWidth={1.75} />
                                                    {t('settings.chamber_media.auto_invocation_badge')}
                                                </Button>

                                                {item.can_project ? (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="secondary"
                                                        onClick={() => setPreviewItem(item)}
                                                    >
                                                        <Eye aria-hidden className="size-3.5" strokeWidth={1.75} />
                                                        {t('sessions.attachments.preview')}
                                                    </Button>
                                                ) : null}

                                                <a
                                                    href={item.download_url}
                                                    className="inline-flex h-8 items-center gap-1.5 rounded-md border border-border bg-surface px-2.5 text-xs font-medium text-ink hover:bg-surface-muted"
                                                >
                                                    <Download aria-hidden className="size-3.5" strokeWidth={1.75} />
                                                    {t('sessions.attachments.download')}
                                                </a>

                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="ghost"
                                                    onClick={() => removeItem(item)}
                                                    aria-label={t('common.delete')}
                                                >
                                                    <Trash2 aria-hidden className="size-4 text-danger" strokeWidth={1.75} />
                                                </Button>
                                            </div>
                                        </li>
                                    );
                                })}
                            </ul>
                        )}
                    </PanelBody>
                </Panel>
            </div>

            <Dialog open={Boolean(previewItem)} onOpenChange={(open) => !open && setPreviewItem(null)}>
                <DialogContent
                    title={previewItem?.title ?? ''}
                    description={previewItem?.original_filename ?? ''}
                    size="lg"
                >
                    {previewItem ? (
                        <div className="flex max-h-[70vh] flex-col items-center justify-center overflow-auto rounded-md bg-surface-muted/40 p-2">
                            {previewItem.media_kind === 'video' ? (
                                <video
                                    src={previewItem.stream_url}
                                    controls
                                    className="max-h-[64vh] w-full rounded bg-black"
                                />
                            ) : previewItem.media_kind === 'audio' ? (
                                <audio src={previewItem.stream_url} controls className="w-full" />
                            ) : previewItem.media_kind === 'image' ? (
                                <img
                                    src={previewItem.stream_url}
                                    alt={previewItem.title}
                                    className="max-h-[64vh] max-w-full rounded object-contain"
                                />
                            ) : previewItem.preview_url ? (
                                <div className="h-[64vh] w-full">
                                    <DocumentPdfViewer
                                        src={previewItem.preview_url}
                                        presentation
                                        className="h-full"
                                    />
                                </div>
                            ) : null}
                        </div>
                    ) : null}
                    <DialogFooter>
                        <Button type="button" variant="secondary" onClick={() => setPreviewItem(null)}>
                            {t('common.close')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </AppLayout>
    );
}
