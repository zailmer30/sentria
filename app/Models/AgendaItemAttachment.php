<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Auditable as AuditableTrait;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property string $id
 * @property string $agenda_item_id
 * @property string|null $chamber_media_id
 * @property string $title
 * @property int $position
 * @property string $media_kind
 * @property string|null $disk
 * @property string|null $storage_path
 * @property string|null $preview_pdf_path
 * @property string $preview_status
 * @property string $original_filename
 * @property string $mime_type
 * @property int $file_size
 * @property int|null $duration_seconds
 * @property string|null $uploaded_by
 */
class AgendaItemAttachment extends Model implements Auditable
{
    use AuditableTrait;
    use HasUlids;
    use SoftDeletes;

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'position' => 'integer',
            'file_size' => 'integer',
            'duration_seconds' => 'integer',
        ];
    }

    /** @return BelongsTo<AgendaItem, $this> */
    public function agendaItem(): BelongsTo
    {
        return $this->belongsTo(AgendaItem::class, 'agenda_item_id');
    }

    /** @return BelongsTo<ChamberMedia, $this> */
    public function chamberMedia(): BelongsTo
    {
        return $this->belongsTo(ChamberMedia::class, 'chamber_media_id');
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    public function resolvedDisk(): string
    {
        if ($this->chamberMedia instanceof ChamberMedia) {
            return $this->chamberMedia->disk;
        }

        return $this->disk ?? (string) config('sentria.media.disk', config('filesystems.default', 'local'));
    }

    public function resolvedStoragePath(): ?string
    {
        if ($this->chamberMedia instanceof ChamberMedia) {
            return $this->chamberMedia->storage_path;
        }

        return $this->storage_path;
    }

    public function resolvedPreviewPdfPath(): ?string
    {
        if ($this->chamberMedia instanceof ChamberMedia) {
            return $this->chamberMedia->preview_pdf_path;
        }

        return $this->preview_pdf_path;
    }

    public function resolvedPreviewStatus(): string
    {
        if ($this->chamberMedia instanceof ChamberMedia) {
            return $this->chamberMedia->preview_status;
        }

        return $this->preview_status;
    }

    public function isPlayableMedia(): bool
    {
        return in_array($this->media_kind, [ChamberMedia::KIND_VIDEO, ChamberMedia::KIND_AUDIO], true);
    }

    public function isNativePreviewable(): bool
    {
        return in_array($this->media_kind, [
            ChamberMedia::KIND_VIDEO,
            ChamberMedia::KIND_AUDIO,
            ChamberMedia::KIND_IMAGE,
            ChamberMedia::KIND_PDF,
        ], true);
    }

    public function hasPdfPreview(): bool
    {
        if ($this->media_kind === ChamberMedia::KIND_PDF) {
            return true;
        }

        $previewPath = $this->resolvedPreviewPdfPath();

        return $this->resolvedPreviewStatus() === ChamberMedia::PREVIEW_READY
            && is_string($previewPath)
            && $previewPath !== '';
    }

    public function canProjectOnHall(): bool
    {
        return $this->isNativePreviewable() || $this->hasPdfPreview();
    }
}
