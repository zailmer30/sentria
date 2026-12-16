<?php

namespace App\Services\Sessions;

use App\Jobs\ConvertAttachmentPreviewJob;
use App\Models\AgendaItem;
use App\Models\AgendaItemAttachment;
use App\Models\ChamberMedia;
use App\Models\LegislativeSession;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AgendaAttachmentService
{
    public function __construct(
        private readonly ChamberMediaService $media,
        private readonly HallDisplayService $hall,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{title?: string|null, save_to_library?: bool, auto_attach_category?: string|null, duration_seconds?: int|null}  $meta
     */
    public function attachUploadedFile(
        LegislativeSession $session,
        AgendaItem $agendaItem,
        UploadedFile $file,
        array $meta,
        User $actor,
    ): AgendaItemAttachment {
        abort_unless($agendaItem->session_id === $session->getKey(), 404);

        if (! empty($meta['save_to_library'])) {
            $libraryItem = $this->media->store($file, [
                'title' => $meta['title'] ?? null,
                'auto_attach_category' => $meta['auto_attach_category'] ?? null,
                'duration_seconds' => $meta['duration_seconds'] ?? null,
            ], $actor);

            return $this->attachFromLibrary($session, $agendaItem, $libraryItem, $meta['title'] ?? null, $actor);
        }

        $diskName = (string) config('sentria.media.disk', config('filesystems.default', 'local'));
        $originalName = $file->getClientOriginalName() ?: 'attachment';
        $mimeType = $file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream';
        $extension = strtolower($file->getClientOriginalExtension() ?: pathinfo($originalName, PATHINFO_EXTENSION));
        $mediaKind = $this->media->classifyMediaKind($mimeType, $extension);
        $needsConversion = $this->media->needsOfficePreviewConversion($mediaKind, $mimeType, $extension);

        $id = (string) Str::ulid();
        $safeBase = Str::slug(pathinfo($originalName, PATHINFO_FILENAME)) ?: 'file';
        $storedName = $extension !== '' ? $safeBase.'.'.$extension : $safeBase;
        $directory = 'session-attachments/'.$session->getKey().'/'.$agendaItem->getKey().'/'.$id;

        $storedPath = $file->storeAs($directory, $storedName, ['disk' => $diskName]);

        if (! is_string($storedPath) || $storedPath === '') {
            throw new \RuntimeException('Failed to store agenda attachment file.');
        }

        $title = trim((string) ($meta['title'] ?? ''));

        if ($title === '') {
            $title = pathinfo($originalName, PATHINFO_FILENAME) ?: $originalName;
        }

        $nextPosition = (int) $agendaItem->attachments()->max('position') + 1;

        $attachment = AgendaItemAttachment::query()->create([
            'agenda_item_id' => $agendaItem->getKey(),
            'chamber_media_id' => null,
            'title' => Str::limit($title, 255, ''),
            'position' => $nextPosition,
            'media_kind' => $mediaKind,
            'disk' => $diskName,
            'storage_path' => $storedPath,
            'preview_pdf_path' => null,
            'preview_status' => $needsConversion
                ? ChamberMedia::PREVIEW_PENDING
                : ($mediaKind === ChamberMedia::KIND_FILE ? ChamberMedia::PREVIEW_UNAVAILABLE : ChamberMedia::PREVIEW_READY),
            'original_filename' => Str::limit($originalName, 255, ''),
            'mime_type' => Str::limit($mimeType, 150, ''),
            'file_size' => (int) ($file->getSize() ?: 0),
            'duration_seconds' => isset($meta['duration_seconds']) ? max(0, (int) $meta['duration_seconds']) : null,
            'uploaded_by' => $actor->getKey(),
        ]);

        if ($needsConversion) {
            ConvertAttachmentPreviewJob::dispatch('agenda_attachment', $attachment->getKey());
        }

        $this->audit->record(
            event: 'agenda_attachment.created',
            category: 'session',
            auditable: $attachment,
            actor: $actor,
            new: [
                'agenda_item_id' => $agendaItem->getKey(),
                'title' => $attachment->title,
                'media_kind' => $attachment->media_kind,
            ],
            message: 'Attachment uploaded to agenda item.',
        );

        return $attachment;
    }

    public function attachFromLibrary(
        LegislativeSession $session,
        AgendaItem $agendaItem,
        ChamberMedia $media,
        ?string $title,
        ?User $actor = null,
    ): AgendaItemAttachment {
        abort_unless($agendaItem->session_id === $session->getKey(), 404);

        $resolvedTitle = trim((string) ($title ?? ''));

        if ($resolvedTitle === '') {
            $resolvedTitle = $media->title;
        }

        $nextPosition = (int) $agendaItem->attachments()->max('position') + 1;

        $attachment = AgendaItemAttachment::query()->create([
            'agenda_item_id' => $agendaItem->getKey(),
            'chamber_media_id' => $media->getKey(),
            'title' => Str::limit($resolvedTitle, 255, ''),
            'position' => $nextPosition,
            'media_kind' => $media->media_kind,
            'disk' => $media->disk,
            'storage_path' => $media->storage_path,
            'preview_pdf_path' => $media->preview_pdf_path,
            'preview_status' => $media->preview_status,
            'original_filename' => $media->original_filename,
            'mime_type' => $media->mime_type,
            'file_size' => $media->file_size,
            'duration_seconds' => $media->duration_seconds,
            'uploaded_by' => $actor?->getKey() ?? $media->uploaded_by,
        ]);

        if ($actor instanceof User) {
            $this->audit->record(
                event: 'agenda_attachment.linked_library',
                category: 'session',
                auditable: $attachment,
                actor: $actor,
                new: [
                    'agenda_item_id' => $agendaItem->getKey(),
                    'chamber_media_id' => $media->getKey(),
                    'title' => $attachment->title,
                ],
                message: 'Chamber media library asset attached to agenda item.',
            );
        }

        return $attachment;
    }

    public function autoAttachDefaultsForItem(LegislativeSession $session, AgendaItem $agendaItem): void
    {
        if (! is_string($agendaItem->category) || $agendaItem->category === '') {
            return;
        }

        $defaults = ChamberMedia::query()
            ->where('auto_attach_category', $agendaItem->category)
            ->orderBy('default_position')
            ->orderBy('created_at')
            ->get();

        foreach ($defaults as $media) {
            $this->attachFromLibrary($session, $agendaItem, $media, $media->title, null);
        }
    }

    public function rename(AgendaItemAttachment $attachment, string $title, User $actor): AgendaItemAttachment
    {
        $oldTitle = $attachment->title;
        $attachment->update(['title' => Str::limit(trim($title), 255, '')]);

        $this->audit->record(
            event: 'agenda_attachment.updated',
            category: 'session',
            auditable: $attachment,
            actor: $actor,
            old: ['title' => $oldTitle],
            new: ['title' => $attachment->title],
            message: 'Agenda attachment renamed.',
        );

        return $attachment->fresh() ?? $attachment;
    }

    /**
     * @param  list<string>  $orderedIds
     */
    public function reorder(AgendaItem $agendaItem, array $orderedIds): void
    {
        DB::transaction(function () use ($agendaItem, $orderedIds): void {
            foreach (array_values($orderedIds) as $index => $id) {
                AgendaItemAttachment::query()
                    ->where('agenda_item_id', $agendaItem->getKey())
                    ->whereKey($id)
                    ->update(['position' => $index + 1]);
            }
        });
    }

    public function delete(LegislativeSession $session, AgendaItemAttachment $attachment, User $actor): void
    {
        $hallState = $session->hallDisplayState();

        if ($hallState['stage'] === HallDisplayService::STAGE_ATTACHMENT && $hallState['attachment_id'] === $attachment->getKey()) {
            $this->hall->showItem($session, $actor);
        }

        $this->audit->record(
            event: 'agenda_attachment.deleted',
            category: 'session',
            auditable: $attachment,
            actor: $actor,
            old: ['title' => $attachment->title, 'agenda_item_id' => $attachment->agenda_item_id],
            message: 'Agenda attachment removed.',
        );

        $attachment->delete();
    }
}
