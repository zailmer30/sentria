import { DocumentPdfViewer } from '@/components/documents/DocumentPdfViewer';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogFooter } from '@/components/ui/dialog';
import { StatusChip } from '@/components/ui/status';
import { useTranslations } from '@/lib/i18n';
import {
    formatFileSize,
    iconForMediaKind,
    type AgendaAttachmentItem,
} from '@/lib/mediaAttachments';
import { cn } from '@/lib/utils';
import { Download, Maximize2, Monitor, VolumeX } from 'lucide-react';
import { useEffect, useState } from 'react';

type MemberAttachmentsSectionProps = {
    attachments: AgendaAttachmentItem[];
    activeHallAttachmentId?: string | null;
    className?: string;
};

export function MemberAttachmentsSection({
    attachments,
    activeHallAttachmentId = null,
    className,
}: MemberAttachmentsSectionProps) {
    const { t } = useTranslations();
    const [selectedId, setSelectedId] = useState<string | null>(() => attachments[0]?.id ?? null);
    const [expandedImage, setExpandedImage] = useState<AgendaAttachmentItem | null>(null);

    useEffect(() => {
        if (!selectedId || !attachments.some((item) => item.id === selectedId)) {
            setSelectedId(attachments[0]?.id ?? null);
        }
    }, [attachments, selectedId]);

    if (attachments.length === 0) {
        return null;
    }

    const selected = attachments.find((item) => item.id === selectedId) ?? attachments[0] ?? null;
    const tvAttachment = activeHallAttachmentId
        ? attachments.find((item) => item.id === activeHallAttachmentId) ?? null
        : null;
    const hasPlayable = attachments.some((item) => item.is_playable);

    return (
        <section className={cn('border-t border-border px-5 py-4', className)}>
            <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                    <h3 className="text-xs font-semibold tracking-wider text-ink-muted uppercase">
                        {t('sessions.attachments.title')} ({attachments.length})
                    </h3>
                    {tvAttachment && selected?.id !== tvAttachment.id ? (
                        <Button
                            type="button"
                            size="sm"
                            variant="secondary"
                            onClick={() => setSelectedId(tvAttachment.id)}
                            className="h-7 gap-1.5 px-2.5 text-xs"
                        >
                            <Monitor className="size-3.5 text-accent" />
                            {t('sessions.hall.jump_to_tv')}: {tvAttachment.title}
                        </Button>
                    ) : null}
                </div>

                {hasPlayable ? (
                    <span className="inline-flex items-center gap-1.5 text-xs text-ink-muted">
                        <VolumeX className="size-3.5 shrink-0" />
                        {t('sessions.attachments.muted_notice')}
                    </span>
                ) : null}
            </div>

            {/* Attachment selector strip */}
            {attachments.length > 1 ? (
                <div className="mb-3 flex flex-wrap gap-1.5">
                    {attachments.map((att, index) => {
                        const Icon = iconForMediaKind(att.media_kind);
                        const isSelected = selected?.id === att.id;
                        const isOnTv = activeHallAttachmentId === att.id;

                        return (
                            <button
                                key={att.id}
                                type="button"
                                onClick={() => setSelectedId(att.id)}
                                className={cn(
                                    'inline-flex items-center gap-1.5 rounded-md border px-2.5 py-1.5 text-xs font-medium transition',
                                    isSelected
                                        ? 'border-accent bg-accent/10 text-accent'
                                        : 'border-border bg-surface text-ink-muted hover:bg-surface-muted hover:text-ink',
                                )}
                            >
                                <Icon className="size-3.5 shrink-0" strokeWidth={1.75} />
                                <span className="max-w-[16rem] truncate">
                                    {index + 1}. {att.title}
                                </span>
                                {isOnTv ? (
                                    <span className="ml-1 inline-flex items-center gap-1 rounded bg-accent px-1.5 py-0.5 text-[10px] font-semibold text-white">
                                        <Monitor className="size-2.5" />
                                        TV
                                    </span>
                                ) : null}
                            </button>
                        );
                    })}
                </div>
            ) : null}

            {/* Active attachment viewer */}
            {selected ? (
                <div className="overflow-hidden rounded-lg border border-border bg-surface">
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border bg-surface-muted/40 px-3.5 py-2">
                        <div className="flex min-w-0 items-center gap-2">
                            <span className="truncate text-sm font-semibold text-ink">{selected.title}</span>
                            <StatusChip tone="draft" size="sm">
                                {t(`sessions.attachments.kind.${selected.media_kind}`)}
                            </StatusChip>
                            {activeHallAttachmentId === selected.id ? (
                                <StatusChip tone="moving" size="sm">
                                    {t('sessions.hall.now_on_tv')}
                                </StatusChip>
                            ) : null}
                        </div>

                        <div className="flex shrink-0 items-center gap-1.5">
                            {selected.media_kind === 'image' ? (
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="ghost"
                                    onClick={() => setExpandedImage(selected)}
                                >
                                    <Maximize2 className="size-3.5" />
                                </Button>
                            ) : null}
                            <a
                                href={selected.download_url}
                                className="inline-flex h-7 items-center gap-1.5 rounded-md border border-border bg-surface px-2.5 text-xs font-medium text-ink hover:bg-surface-muted"
                            >
                                <Download className="size-3.5" strokeWidth={1.75} />
                                {t('sessions.attachments.download')} ({formatFileSize(selected.file_size)})
                            </a>
                        </div>
                    </div>

                    <div className="p-3">
                        {selected.media_kind === 'video' ? (
                            <video
                                key={selected.id}
                                src={selected.stream_url}
                                controls
                                muted
                                playsInline
                                preload="metadata"
                                className="max-h-[26rem] w-full rounded bg-black"
                            />
                        ) : selected.media_kind === 'audio' ? (
                            <audio
                                key={selected.id}
                                src={selected.stream_url}
                                controls
                                muted
                                preload="metadata"
                                className="w-full"
                            />
                        ) : selected.media_kind === 'image' ? (
                            <div className="flex justify-center rounded bg-surface-muted/40 p-2">
                                <img
                                    src={selected.stream_url}
                                    alt={selected.title}
                                    onClick={() => setExpandedImage(selected)}
                                    className="max-h-[26rem] cursor-zoom-in rounded object-contain"
                                />
                            </div>
                        ) : selected.preview_url ? (
                            <div className="h-[28rem] w-full">
                                <DocumentPdfViewer
                                    src={selected.preview_url}
                                    presentation
                                    className="h-full"
                                />
                            </div>
                        ) : (
                            <div className="flex flex-col items-center justify-center gap-2 py-8 text-center">
                                <p className="text-sm text-ink-muted">
                                    {selected.preview_status === 'pending'
                                        ? t('sessions.attachments.converting_preview')
                                        : t('sessions.attachments.download_only')}
                                </p>
                                <a
                                    href={selected.download_url}
                                    className="inline-flex items-center gap-1.5 rounded-md bg-accent px-3 py-1.5 text-xs font-semibold text-white hover:opacity-90"
                                >
                                    <Download className="size-3.5" />
                                    {t('sessions.attachments.download')} {selected.original_filename}
                                </a>
                            </div>
                        )}
                    </div>
                </div>
            ) : null}

            <Dialog open={Boolean(expandedImage)} onOpenChange={(open) => !open && setExpandedImage(null)}>
                <DialogContent
                    title={expandedImage?.title ?? ''}
                    description={expandedImage?.original_filename ?? ''}
                    size="lg"
                >
                    {expandedImage ? (
                        <div className="flex max-h-[75vh] items-center justify-center overflow-auto bg-black/5 p-2">
                            <img
                                src={expandedImage.stream_url}
                                alt={expandedImage.title}
                                className="max-h-[70vh] max-w-full object-contain"
                            />
                        </div>
                    ) : null}
                    <DialogFooter>
                        <Button type="button" variant="secondary" onClick={() => setExpandedImage(null)}>
                            {t('common.close')}
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </section>
    );
}
