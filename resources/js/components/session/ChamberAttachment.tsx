import { DocumentPdfViewer, type HallDocumentView } from '@/components/documents/DocumentPdfViewer';
import { useTranslations } from '@/lib/i18n';
import { formatDuration, type AgendaAttachmentItem, type HallMediaState } from '@/lib/mediaAttachments';
import { Volume2, VolumeX } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';

type ChamberAttachmentProps = {
    attachment: AgendaAttachmentItem;
    itemNumber?: string | null;
    itemTitle: string;
    view?: HallDocumentView | null;
    media?: HallMediaState | null;
};

function targetPositionSeconds(media: HallMediaState | null | undefined): number {
    if (!media) {
        return 0;
    }

    if (!media.playing) {
        return Math.max(0, media.position_seconds);
    }

    const updatedMs = Date.parse(media.updated_at);

    if (Number.isNaN(updatedMs)) {
        return Math.max(0, media.position_seconds);
    }

    const elapsedSec = Math.max(0, (Date.now() - updatedMs) / 1000);

    return Math.max(0, media.position_seconds + elapsedSec);
}

export function ChamberAttachment({
    attachment,
    itemNumber,
    itemTitle,
    view = null,
    media = null,
}: ChamberAttachmentProps) {
    const { t } = useTranslations();
    const videoRef = useRef<HTMLVideoElement | null>(null);
    const audioRef = useRef<HTMLAudioElement | null>(null);
    const [autoplayBlocked, setAutoplayBlocked] = useState(false);
    const [currentTime, setCurrentTime] = useState(0);
    const [duration, setDuration] = useState(attachment.duration_seconds ?? 0);

    useEffect(() => {
        const element = attachment.media_kind === 'video' ? videoRef.current : audioRef.current;

        if (!element || !media) {
            return;
        }

        element.muted = Boolean(media.muted);

        const desired = targetPositionSeconds(media);

        if (Math.abs(element.currentTime - desired) > 0.75) {
            try {
                element.currentTime = desired;
            } catch {
                // Element metadata may not be loaded yet; onLoadedMetadata will re-sync.
            }
        }

        if (media.playing) {
            const playPromise = element.play();

            if (playPromise) {
                playPromise
                    .then(() => setAutoplayBlocked(false))
                    .catch(() => {
                        setAutoplayBlocked(true);
                    });
            }
        } else {
            element.pause();
            setAutoplayBlocked(false);
        }
    }, [attachment.id, attachment.media_kind, media]);

    function handleLoadedMetadata() {
        const element = attachment.media_kind === 'video' ? videoRef.current : audioRef.current;

        if (!element) {
            return;
        }

        if (Number.isFinite(element.duration) && element.duration > 0) {
            setDuration(element.duration);
        }

        if (media) {
            element.muted = Boolean(media.muted);
            const desired = targetPositionSeconds(media);
            if (Math.abs(element.currentTime - desired) > 0.75) {
                element.currentTime = desired;
            }
            if (media.playing) {
                element.play().catch(() => setAutoplayBlocked(true));
            }
        }
    }

    function unlockAudio() {
        const element = attachment.media_kind === 'video' ? videoRef.current : audioRef.current;

        if (!element) {
            return;
        }

        element.muted = Boolean(media?.muted);
        element
            .play()
            .then(() => setAutoplayBlocked(false))
            .catch(() => undefined);
    }

    const headerLabel = itemNumber ? `${itemNumber} · ${itemTitle}` : itemTitle;

    return (
        <div className="relative flex min-h-0 flex-1 flex-col overflow-hidden rounded-xl border border-white/10 bg-[#0b1328] text-white shadow-2xl">
            {/* Compact header strip */}
            <div className="flex shrink-0 items-center justify-between gap-4 border-b border-white/10 bg-black/30 px-5 py-3">
                <div className="min-w-0">
                    <p className="truncate text-xs font-semibold tracking-wider text-white/60 uppercase">
                        {headerLabel}
                    </p>
                    <h2 className="truncate text-lg font-semibold text-white">{attachment.title}</h2>
                </div>

                {attachment.is_playable ? (
                    <div className="flex shrink-0 items-center gap-2 text-xs text-white/75">
                        {media?.muted ? (
                            <VolumeX className="size-4 text-amber-300" />
                        ) : (
                            <Volume2 className="size-4 text-emerald-300" />
                        )}
                        <span className="font-mono">
                            {formatDuration(currentTime)} / {formatDuration(duration)}
                        </span>
                    </div>
                ) : null}
            </div>

            {/* Stage content */}
            <div className="relative flex min-h-0 flex-1 items-center justify-center overflow-hidden bg-black">
                {attachment.media_kind === 'video' ? (
                    <video
                        ref={videoRef}
                        key={attachment.id}
                        src={attachment.stream_url}
                        playsInline
                        preload="auto"
                        onLoadedMetadata={handleLoadedMetadata}
                        onTimeUpdate={(e) => setCurrentTime(e.currentTarget.currentTime)}
                        className="h-full w-full object-contain"
                    />
                ) : attachment.media_kind === 'audio' ? (
                    <div className="flex h-full w-full flex-col items-center justify-center gap-6 bg-gradient-to-b from-[#132042] to-[#0b1328] px-8 text-center">
                        <div className="flex size-24 items-center justify-center rounded-full border border-white/15 bg-white/5 shadow-lg">
                            {media?.muted ? (
                                <VolumeX className="size-11 text-amber-300" strokeWidth={1.5} />
                            ) : (
                                <Volume2 className="size-11 text-white" strokeWidth={1.5} />
                            )}
                        </div>
                        <div className="max-w-2xl">
                            <p className="text-3xl font-semibold tracking-tight text-white">{attachment.title}</p>
                            <p className="mt-2 text-sm text-white/70">{attachment.original_filename}</p>
                        </div>
                        <div className="w-full max-w-xl">
                            <div className="h-2 w-full overflow-hidden rounded-full bg-white/15">
                                <div
                                    className="h-full bg-white transition-all duration-300"
                                    style={{
                                        width: duration > 0 ? `${Math.min(100, (currentTime / duration) * 100)}%` : '0%',
                                    }}
                                />
                            </div>
                            <div className="mt-2 flex justify-between font-mono text-xs text-white/60">
                                <span>{formatDuration(currentTime)}</span>
                                <span>{formatDuration(duration)}</span>
                            </div>
                        </div>
                        <audio
                            ref={audioRef}
                            key={attachment.id}
                            src={attachment.stream_url}
                            preload="auto"
                            onLoadedMetadata={handleLoadedMetadata}
                            onTimeUpdate={(e) => setCurrentTime(e.currentTarget.currentTime)}
                        />
                    </div>
                ) : attachment.media_kind === 'image' ? (
                    <div className="flex h-full w-full items-center justify-center overflow-hidden bg-black p-4">
                        <img
                            src={attachment.stream_url}
                            alt={attachment.title}
                            className="max-h-full max-w-full object-contain transition-transform duration-150"
                            style={
                                view && view.zoom !== 1
                                    ? {
                                          transform: `scale(${view.zoom})`,
                                          transformOrigin: `${view.relative_x * 100}% ${view.relative_y * 100}%`,
                                      }
                                    : undefined
                            }
                        />
                    </div>
                ) : attachment.preview_url ? (
                    <div className="h-full w-full bg-surface">
                        <DocumentPdfViewer
                            src={attachment.preview_url}
                            presentation
                            syncRole="follower"
                            view={view}
                            className="h-full"
                        />
                    </div>
                ) : (
                    <p className="text-sm text-white/70">{t('sessions.attachments.download_only')}</p>
                )}

                {autoplayBlocked && attachment.is_playable ? (
                    <button
                        type="button"
                        onClick={unlockAudio}
                        className="absolute inset-0 flex flex-col items-center justify-center gap-3 bg-black/75 text-white backdrop-blur-sm transition hover:bg-black/65"
                    >
                        <span className="flex size-16 items-center justify-center rounded-full bg-white/15">
                            <Volume2 className="size-8" />
                        </span>
                        <span className="text-lg font-semibold">{t('sessions.hall.tap_enable_audio')}</span>
                    </button>
                ) : null}
            </div>
        </div>
    );
}
