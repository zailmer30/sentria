import { DocumentPdfViewer, type HallDocumentView } from '@/components/documents/DocumentPdfViewer';
import { Button } from '@/components/ui/button';
import { Panel, PanelBody, PanelHead, PanelTitle } from '@/components/ui/panel';
import { StatusChip } from '@/components/ui/status';
import { useTranslations } from '@/lib/i18n';
import {
    formatDuration,
    formatFileSize,
    iconForMediaKind,
    type HallMediaState,
} from '@/lib/mediaAttachments';
import type { FloorProps, ReadingPackItem } from '@/pages/Sessions/Floor/shared';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import {
    Monitor,
    MonitorOff,
    Pause,
    Play,
    RotateCcw,
    SkipBack,
    SkipForward,
    Volume2,
    VolumeX,
    ZoomIn,
    ZoomOut,
} from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

type Props = {
    sessionId: string;
    currentPackItem: ReadingPackItem | null;
    projectedPackItem: ReadingPackItem | null;
    hallDisplay: NonNullable<FloorProps['hall_display']>;
    canControlHall: boolean;
};

function csrfToken(): string {
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

export function ConsoleHallAttachmentPanel({
    sessionId,
    currentPackItem,
    projectedPackItem,
    hallDisplay,
    canControlHall,
}: Props) {
    const { t } = useTranslations();
    const previewVideoRef = useRef<HTMLVideoElement | null>(null);
    const previewAudioRef = useRef<HTMLAudioElement | null>(null);

    const isAttachmentStage = hallDisplay.stage === 'attachment' && Boolean(hallDisplay.attachment_id);
    const activePack = isAttachmentStage ? (projectedPackItem ?? currentPackItem) : currentPackItem;
    const attachments = activePack?.attachments ?? [];
    const projectedAttachment = isAttachmentStage
        ? (attachments.find((att) => att.id === hallDisplay.attachment_id) ?? null)
        : null;

    const [media, setMedia] = useState<HallMediaState>(() =>
        hallDisplay.media ?? {
            playing: false,
            position_seconds: 0,
            updated_at: new Date().toISOString(),
            muted: false,
        },
    );
    const [duration, setDuration] = useState<number>(projectedAttachment?.duration_seconds ?? 0);
    const [localTime, setLocalTime] = useState<number>(hallDisplay.media?.position_seconds ?? 0);
    const [imageZoom, setImageZoom] = useState<number>(hallDisplay.view?.zoom ?? 1);

    useEffect(() => {
        if (hallDisplay.media) {
            setMedia(hallDisplay.media);
            setLocalTime(hallDisplay.media.position_seconds);
        }
    }, [hallDisplay.attachment_id, hallDisplay.media]);

    useEffect(() => {
        setImageZoom(hallDisplay.view?.zoom ?? 1);
    }, [hallDisplay.attachment_id, hallDisplay.view?.zoom]);

    // Keep local muted preview in sync with console play/pause/seek state.
    useEffect(() => {
        const el =
            projectedAttachment?.media_kind === 'video'
                ? previewVideoRef.current
                : projectedAttachment?.media_kind === 'audio'
                  ? previewAudioRef.current
                  : null;

        if (!el) {
            return;
        }

        el.muted = true;

        if (Math.abs(el.currentTime - media.position_seconds) > 0.8) {
            try {
                el.currentTime = media.position_seconds;
            } catch {
                // Ignore until metadata loads.
            }
        }

        if (media.playing) {
            el.play().catch(() => undefined);
        } else {
            el.pause();
        }
    }, [projectedAttachment?.id, projectedAttachment?.media_kind, media]);

    if (attachments.length === 0 && !projectedAttachment) {
        return null;
    }

    function projectAttachment(agendaItemId: string, attachmentId: string) {
        router.post(
            `/sessions/${sessionId}/hall/attachment`,
            { agenda_item_id: agendaItemId, attachment_id: attachmentId },
            { preserveScroll: true },
        );
    }

    function returnToItem() {
        router.post(`/sessions/${sessionId}/hall/item`, {}, { preserveScroll: true });
    }

    async function sendMediaControl(patch: Partial<Pick<HallMediaState, 'playing' | 'position_seconds' | 'muted'>>) {
        const optimistic: HallMediaState = {
            ...media,
            ...patch,
            updated_at: new Date().toISOString(),
        };
        setMedia(optimistic);

        if (typeof patch.position_seconds === 'number') {
            setLocalTime(patch.position_seconds);
        }

        try {
            const response = await fetch(`/sessions/${sessionId}/hall/media`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify(patch),
            });

            if (response.ok) {
                const json = (await response.json()) as { media?: HallMediaState };
                if (json.media) {
                    setMedia(json.media);
                }
            }
        } catch {
            // Keep optimistic UI; next WebSocket/reload reconciles.
        }
    }

    async function sendView(view: HallDocumentView) {
        try {
            await fetch(`/sessions/${sessionId}/hall/view`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Content-Type': 'application/json',
                    Accept: 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                },
                body: JSON.stringify(view),
            });
        } catch {
            // Best-effort sync.
        }
    }

    const projectableList = attachments.filter((att) => att.can_project);
    const currentIndex = projectedAttachment
        ? projectableList.findIndex((att) => att.id === projectedAttachment.id)
        : -1;
    const prevAttachment = currentIndex > 0 ? projectableList[currentIndex - 1] ?? null : null;
    const nextAttachment =
        currentIndex >= 0 && currentIndex < projectableList.length - 1
            ? projectableList[currentIndex + 1] ?? null
            : null;

    return (
        <Panel>
            <PanelHead>
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <PanelTitle>
                        {t('sessions.attachments.title')} ({attachments.length})
                    </PanelTitle>
                    {isAttachmentStage && canControlHall ? (
                        <Button type="button" size="sm" variant="secondary" onClick={returnToItem}>
                            <MonitorOff className="size-3.5" strokeWidth={1.75} />
                            {t('sessions.hall.hide_attachment')}
                        </Button>
                    ) : null}
                </div>
            </PanelHead>
            <PanelBody className="flex flex-col gap-4">
                {/* Playlist of attachments for the current agenda item */}
                <ul className="divide-y divide-border rounded-md border border-border bg-surface">
                    {attachments.map((att, index) => {
                        const Icon = iconForMediaKind(att.media_kind);
                        const isProjected = isAttachmentStage && hallDisplay.attachment_id === att.id;

                        return (
                            <li
                                key={att.id}
                                className={cn(
                                    'flex flex-wrap items-center justify-between gap-2 px-3 py-2',
                                    isProjected && 'bg-accent/5',
                                )}
                            >
                                <div className="flex min-w-0 flex-1 items-center gap-2.5">
                                    <span className="flex size-7 shrink-0 items-center justify-center rounded bg-surface-muted text-accent">
                                        <Icon className="size-3.5" strokeWidth={1.75} />
                                    </span>
                                    <div className="min-w-0 flex-1">
                                        <div className="flex flex-wrap items-center gap-1.5">
                                            <span className="text-xs font-mono text-ink-faint">{index + 1}.</span>
                                            <span className="truncate text-sm font-medium text-ink">{att.title}</span>
                                            <StatusChip tone="draft" size="sm">
                                                {t(`sessions.attachments.kind.${att.media_kind}`)}
                                            </StatusChip>
                                            {isProjected ? (
                                                <StatusChip tone="moving" size="sm">
                                                    {t('sessions.hall.on_screen')}
                                                </StatusChip>
                                            ) : null}
                                        </div>
                                        <p className="truncate text-xs text-ink-muted">
                                            {att.original_filename} · {formatFileSize(att.file_size)}
                                        </p>
                                    </div>
                                </div>

                                {canControlHall && att.can_project && activePack ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant={isProjected ? 'primary' : 'secondary'}
                                        onClick={() =>
                                            isProjected
                                                ? returnToItem()
                                                : projectAttachment(activePack.id, att.id)
                                        }
                                    >
                                        <Monitor className="size-3.5" strokeWidth={1.75} />
                                        {isProjected
                                            ? t('sessions.hall.on_screen')
                                            : t('sessions.hall.project_attachment')}
                                    </Button>
                                ) : null}
                            </li>
                        );
                    })}
                </ul>

                {/* Live remote controls when an attachment is on the Hall TV */}
                {projectedAttachment && canControlHall ? (
                    <div className="rounded-lg border border-border bg-surface-muted/40 p-3.5">
                        <div className="mb-3 flex flex-wrap items-center justify-between gap-2">
                            <span className="text-xs font-semibold tracking-wider text-ink-muted uppercase">
                                {t('sessions.hall.media_remote')} — {projectedAttachment.title}
                            </span>
                            {projectableList.length > 1 && activePack ? (
                                <div className="flex items-center gap-1.5">
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        disabled={!prevAttachment}
                                        onClick={() =>
                                            prevAttachment && projectAttachment(activePack.id, prevAttachment.id)
                                        }
                                    >
                                        <SkipBack className="size-3.5" />
                                        {t('sessions.hall.previous_attachment')}
                                    </Button>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        disabled={!nextAttachment}
                                        onClick={() =>
                                            nextAttachment && projectAttachment(activePack.id, nextAttachment.id)
                                        }
                                    >
                                        {t('sessions.hall.next_attachment')}
                                        <SkipForward className="size-3.5" />
                                    </Button>
                                </div>
                            ) : null}
                        </div>

                        {projectedAttachment.is_playable ? (
                            <div className="flex flex-col gap-3">
                                {/* Local muted console preview so secretariat sees the exact frame */}
                                {projectedAttachment.media_kind === 'video' ? (
                                    <video
                                        ref={previewVideoRef}
                                        key={projectedAttachment.id}
                                        src={projectedAttachment.stream_url}
                                        muted
                                        playsInline
                                        preload="metadata"
                                        onLoadedMetadata={(e) => {
                                            if (Number.isFinite(e.currentTarget.duration)) {
                                                setDuration(e.currentTarget.duration);
                                            }
                                        }}
                                        onTimeUpdate={(e) => setLocalTime(e.currentTarget.currentTime)}
                                        className="max-h-56 w-full rounded bg-black object-contain"
                                    />
                                ) : (
                                    <audio
                                        ref={previewAudioRef}
                                        key={projectedAttachment.id}
                                        src={projectedAttachment.stream_url}
                                        muted
                                        preload="metadata"
                                        onLoadedMetadata={(e) => {
                                            if (Number.isFinite(e.currentTarget.duration)) {
                                                setDuration(e.currentTarget.duration);
                                            }
                                        }}
                                        onTimeUpdate={(e) => setLocalTime(e.currentTarget.currentTime)}
                                    />
                                )}

                                {/* Timeline scrubber */}
                                <div className="flex items-center gap-3">
                                    <span className="w-12 font-mono text-xs text-ink-muted">
                                        {formatDuration(localTime)}
                                    </span>
                                    <input
                                        type="range"
                                        min={0}
                                        max={Math.max(1, Math.floor(duration || 1))}
                                        step={1}
                                        value={Math.min(Math.floor(localTime), Math.max(1, Math.floor(duration || 1)))}
                                        onChange={(e) => {
                                            const nextSec = Number(e.target.value);
                                            setLocalTime(nextSec);
                                            void sendMediaControl({ position_seconds: nextSec });
                                        }}
                                        className="h-2 flex-1 cursor-pointer accent-accent"
                                    />
                                    <span className="w-12 text-right font-mono text-xs text-ink-muted">
                                        {formatDuration(duration)}
                                    </span>
                                </div>

                                {/* Transport buttons */}
                                <div className="flex flex-wrap items-center gap-2">
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="primary"
                                        onClick={() =>
                                            void sendMediaControl({
                                                playing: !media.playing,
                                                position_seconds: localTime,
                                            })
                                        }
                                    >
                                        {media.playing ? (
                                            <>
                                                <Pause className="size-3.5" />
                                                {t('sessions.hall.pause')}
                                            </>
                                        ) : (
                                            <>
                                                <Play className="size-3.5" />
                                                {t('sessions.hall.play')}
                                            </>
                                        )}
                                    </Button>

                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        onClick={() =>
                                            void sendMediaControl({
                                                playing: true,
                                                position_seconds: 0,
                                            })
                                        }
                                    >
                                        <RotateCcw className="size-3.5" />
                                        {t('sessions.hall.restart')}
                                    </Button>

                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        onClick={() => void sendMediaControl({ muted: !media.muted })}
                                    >
                                        {media.muted ? (
                                            <>
                                                <Volume2 className="size-3.5" />
                                                {t('sessions.hall.unmute_tv')}
                                            </>
                                        ) : (
                                            <>
                                                <VolumeX className="size-3.5" />
                                                {t('sessions.hall.mute_tv')}
                                            </>
                                        )}
                                    </Button>
                                </div>
                            </div>
                        ) : projectedAttachment.media_kind === 'image' ? (
                            <div className="flex flex-col gap-3">
                                <div className="flex items-center justify-center rounded bg-black/5 p-2">
                                    <img
                                        src={projectedAttachment.stream_url}
                                        alt={projectedAttachment.title}
                                        className="max-h-56 rounded object-contain"
                                    />
                                </div>
                                <div className="flex items-center gap-2">
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        onClick={() => {
                                            const next = Math.max(0.5, Number((imageZoom - 0.25).toFixed(2)));
                                            setImageZoom(next);
                                            void sendView({ zoom: next, page: 1, relative_x: 0.5, relative_y: 0.5 });
                                        }}
                                    >
                                        <ZoomOut className="size-3.5" />
                                    </Button>
                                    <span className="font-mono text-xs text-ink-muted">
                                        {Math.round(imageZoom * 100)}%
                                    </span>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="secondary"
                                        onClick={() => {
                                            const next = Math.min(4, Number((imageZoom + 0.25).toFixed(2)));
                                            setImageZoom(next);
                                            void sendView({ zoom: next, page: 1, relative_x: 0.5, relative_y: 0.5 });
                                        }}
                                    >
                                        <ZoomIn className="size-3.5" />
                                    </Button>
                                </div>
                            </div>
                        ) : projectedAttachment.preview_url ? (
                            <div className="h-[26rem] w-full overflow-hidden rounded border border-border">
                                <DocumentPdfViewer
                                    src={projectedAttachment.preview_url}
                                    presentation
                                    syncRole="driver"
                                    view={hallDisplay.view ?? null}
                                    onViewChange={(nextView) => void sendView(nextView)}
                                    className="h-full"
                                />
                            </div>
                        ) : null}
                    </div>
                ) : null}
            </PanelBody>
        </Panel>
    );
}
