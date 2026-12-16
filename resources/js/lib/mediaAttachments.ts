import { File, FileAudio, FileImage, FileText, Film, type LucideIcon } from 'lucide-react';

export type MediaKind = 'video' | 'audio' | 'image' | 'pdf' | 'file';

export type HallMediaState = {
    playing: boolean;
    position_seconds: number;
    updated_at: string;
    muted: boolean;
};

export type AgendaAttachmentItem = {
    id: string;
    agenda_item_id: string;
    chamber_media_id: string | null;
    title: string;
    position: number;
    media_kind: MediaKind;
    original_filename: string;
    mime_type: string;
    file_size: number;
    duration_seconds: number | null;
    preview_status: 'ready' | 'pending' | 'unavailable' | 'failed';
    can_project: boolean;
    is_playable: boolean;
    stream_url: string;
    preview_url: string | null;
    download_url: string;
};

export type ChamberMediaItem = {
    id: string;
    title: string;
    description: string | null;
    media_kind: MediaKind;
    original_filename: string;
    mime_type: string;
    file_size: number;
    duration_seconds: number | null;
    preview_status: 'ready' | 'pending' | 'unavailable' | 'failed';
    can_project: boolean;
    auto_attach_category: string | null;
    default_position: number;
    uploaded_by_name?: string | null;
    stream_url: string;
    preview_url: string | null;
    download_url: string;
    created_at?: string | null;
};

export function iconForMediaKind(kind: MediaKind | string): LucideIcon {
    switch (kind) {
        case 'video':
            return Film;
        case 'audio':
            return FileAudio;
        case 'image':
            return FileImage;
        case 'pdf':
            return FileText;
        default:
            return File;
    }
}

export function formatFileSize(bytes: number): string {
    if (!Number.isFinite(bytes) || bytes <= 0) {
        return '0 B';
    }

    const units = ['B', 'KB', 'MB', 'GB'];
    let value = bytes;
    let index = 0;

    while (value >= 1024 && index < units.length - 1) {
        value /= 1024;
        index++;
    }

    return `${value >= 10 || index === 0 ? value.toFixed(0) : value.toFixed(1)} ${units[index]}`;
}

export function formatDuration(seconds: number | null | undefined): string {
    if (typeof seconds !== 'number' || !Number.isFinite(seconds) || seconds < 0) {
        return '0:00';
    }

    const total = Math.floor(seconds);
    const hrs = Math.floor(total / 3600);
    const mins = Math.floor((total % 3600) / 60);
    const secs = total % 60;

    if (hrs > 0) {
        return `${hrs}:${String(mins).padStart(2, '0')}:${String(secs).padStart(2, '0')}`;
    }

    return `${mins}:${String(secs).padStart(2, '0')}`;
}
