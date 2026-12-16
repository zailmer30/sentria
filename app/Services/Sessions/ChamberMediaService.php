<?php

namespace App\Services\Sessions;

use App\Jobs\ConvertAttachmentPreviewJob;
use App\Models\ChamberMedia;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ChamberMediaService
{
    /** @var list<string> */
    public const CONVERTIBLE_EXTENSIONS = [
        'ppt',
        'pptx',
        'doc',
        'docx',
        'xls',
        'xlsx',
        'odp',
        'odt',
        'ods',
        'rtf',
    ];

    /** @var list<string> */
    public const CONVERTIBLE_MIMES = [
        'application/vnd.ms-powerpoint',
        'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'application/msword',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'application/vnd.ms-excel',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'application/vnd.oasis.opendocument.presentation',
        'application/vnd.oasis.opendocument.text',
        'application/vnd.oasis.opendocument.spreadsheet',
        'application/rtf',
        'text/rtf',
    ];

    public function __construct(
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{title?: string|null, description?: string|null, auto_attach_category?: string|null, duration_seconds?: int|null}  $meta
     */
    public function store(UploadedFile $file, array $meta, User $actor): ChamberMedia
    {
        $diskName = (string) config('sentria.media.disk', config('filesystems.default', 'local'));
        $originalName = $file->getClientOriginalName() ?: 'attachment';
        $mimeType = $file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream';
        $extension = strtolower($file->getClientOriginalExtension() ?: pathinfo($originalName, PATHINFO_EXTENSION));
        $mediaKind = $this->classifyMediaKind($mimeType, $extension);
        $needsConversion = $this->needsOfficePreviewConversion($mediaKind, $mimeType, $extension);

        $id = (string) Str::ulid();
        $safeBase = Str::slug(pathinfo($originalName, PATHINFO_FILENAME)) ?: 'file';
        $storedName = $extension !== '' ? $safeBase.'.'.$extension : $safeBase;
        $directory = 'chamber-media/'.$id;

        $storedPath = $file->storeAs($directory, $storedName, ['disk' => $diskName]);

        if (! is_string($storedPath) || $storedPath === '') {
            throw new \RuntimeException('Failed to store chamber media file.');
        }

        $title = trim((string) ($meta['title'] ?? ''));

        if ($title === '') {
            $title = pathinfo($originalName, PATHINFO_FILENAME) ?: $originalName;
        }

        $autoCategory = $this->normalizeAutoAttachCategory($meta['auto_attach_category'] ?? null);
        $nextPosition = (int) ChamberMedia::query()->max('default_position') + 1;

        $media = ChamberMedia::query()->create([
            'title' => Str::limit($title, 255, ''),
            'description' => isset($meta['description']) && trim((string) $meta['description']) !== ''
                ? trim((string) $meta['description'])
                : null,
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
            'auto_attach_category' => $autoCategory,
            'default_position' => $nextPosition,
            'uploaded_by' => $actor->getKey(),
        ]);

        if ($needsConversion) {
            ConvertAttachmentPreviewJob::dispatch('chamber_media', $media->getKey());
        }

        $this->audit->record(
            event: 'chamber_media.created',
            category: 'session',
            auditable: $media,
            actor: $actor,
            new: [
                'title' => $media->title,
                'media_kind' => $media->media_kind,
                'auto_attach_category' => $media->auto_attach_category,
            ],
            message: 'Chamber media added to library.',
        );

        return $media;
    }

    /**
     * @param  array{title?: string, description?: string|null, auto_attach_category?: string|null}  $attributes
     */
    public function update(ChamberMedia $media, array $attributes, User $actor): ChamberMedia
    {
        $old = [
            'title' => $media->title,
            'description' => $media->description,
            'auto_attach_category' => $media->auto_attach_category,
        ];

        $updates = [];

        if (array_key_exists('title', $attributes)) {
            $updates['title'] = Str::limit(trim((string) $attributes['title']), 255, '');
        }

        if (array_key_exists('description', $attributes)) {
            $desc = trim((string) ($attributes['description'] ?? ''));
            $updates['description'] = $desc === '' ? null : $desc;
        }

        if (array_key_exists('auto_attach_category', $attributes)) {
            $updates['auto_attach_category'] = $this->normalizeAutoAttachCategory($attributes['auto_attach_category']);
        }

        if ($updates !== []) {
            $media->update($updates);
        }

        $this->audit->record(
            event: 'chamber_media.updated',
            category: 'session',
            auditable: $media,
            actor: $actor,
            old: $old,
            new: [
                'title' => $media->title,
                'description' => $media->description,
                'auto_attach_category' => $media->auto_attach_category,
            ],
            message: 'Chamber media library entry updated.',
        );

        return $media->fresh() ?? $media;
    }

    /**
     * @param  list<string>  $orderedIds
     */
    public function reorder(array $orderedIds): void
    {
        DB::transaction(function () use ($orderedIds): void {
            foreach (array_values($orderedIds) as $index => $id) {
                ChamberMedia::query()
                    ->whereKey($id)
                    ->update(['default_position' => $index + 1]);
            }
        });
    }

    public function delete(ChamberMedia $media, User $actor): void
    {
        $this->audit->record(
            event: 'chamber_media.deleted',
            category: 'session',
            auditable: $media,
            actor: $actor,
            old: ['title' => $media->title],
            message: 'Chamber media removed from library.',
        );

        $media->delete();
    }

    public function classifyMediaKind(string $mimeType, string $extension): string
    {
        $mime = strtolower($mimeType);
        $ext = strtolower($extension);

        if (str_starts_with($mime, 'video/') || in_array($ext, ['mp4', 'webm', 'mov', 'm4v', 'ogv'], true)) {
            return ChamberMedia::KIND_VIDEO;
        }

        if (str_starts_with($mime, 'audio/') || in_array($ext, ['mp3', 'wav', 'm4a', 'ogg', 'aac', 'flac'], true)) {
            return ChamberMedia::KIND_AUDIO;
        }

        if (str_starts_with($mime, 'image/') || in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg'], true)) {
            return ChamberMedia::KIND_IMAGE;
        }

        if ($mime === 'application/pdf' || $ext === 'pdf') {
            return ChamberMedia::KIND_PDF;
        }

        return ChamberMedia::KIND_FILE;
    }

    public function needsOfficePreviewConversion(string $mediaKind, string $mimeType, string $extension): bool
    {
        if ($mediaKind !== ChamberMedia::KIND_FILE) {
            return false;
        }

        return in_array(strtolower($extension), self::CONVERTIBLE_EXTENSIONS, true)
            || in_array(strtolower($mimeType), self::CONVERTIBLE_MIMES, true);
    }

    public function diskPathExists(string $disk, ?string $path): bool
    {
        return is_string($path) && $path !== '' && Storage::disk($disk)->exists($path);
    }

    private function normalizeAutoAttachCategory(?string $category): ?string
    {
        if (! is_string($category) || trim($category) === '') {
            return null;
        }

        $trimmed = trim($category);

        return $trimmed === 'convocation' ? 'convocation' : null;
    }
}
