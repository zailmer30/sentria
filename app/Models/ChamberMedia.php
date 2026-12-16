<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Auditable as AuditableTrait;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property string $id
 * @property string $title
 * @property string|null $description
 * @property string $media_kind
 * @property string $disk
 * @property string $storage_path
 * @property string|null $preview_pdf_path
 * @property string $preview_status
 * @property string $original_filename
 * @property string $mime_type
 * @property int $file_size
 * @property int|null $duration_seconds
 * @property string|null $auto_attach_category
 * @property int $default_position
 * @property string|null $uploaded_by
 */
class ChamberMedia extends Model implements Auditable
{
    use AuditableTrait;
    use HasUlids;
    use SoftDeletes;

    public const KIND_VIDEO = 'video';

    public const KIND_AUDIO = 'audio';

    public const KIND_IMAGE = 'image';

    public const KIND_PDF = 'pdf';

    public const KIND_FILE = 'file';

    public const PREVIEW_READY = 'ready';

    public const PREVIEW_PENDING = 'pending';

    public const PREVIEW_UNAVAILABLE = 'unavailable';

    public const PREVIEW_FAILED = 'failed';

    protected $table = 'chamber_media';

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'file_size' => 'integer',
            'duration_seconds' => 'integer',
            'default_position' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** @return HasMany<AgendaItemAttachment, $this> */
    public function agendaAttachments(): HasMany
    {
        return $this->hasMany(AgendaItemAttachment::class, 'chamber_media_id');
    }

    public function isPlayableMedia(): bool
    {
        return in_array($this->media_kind, [self::KIND_VIDEO, self::KIND_AUDIO], true);
    }

    public function isNativePreviewable(): bool
    {
        return in_array($this->media_kind, [
            self::KIND_VIDEO,
            self::KIND_AUDIO,
            self::KIND_IMAGE,
            self::KIND_PDF,
        ], true);
    }

    public function hasPdfPreview(): bool
    {
        return $this->media_kind === self::KIND_PDF
            || ($this->preview_status === self::PREVIEW_READY && is_string($this->preview_pdf_path) && $this->preview_pdf_path !== '');
    }

    public function canProjectOnHall(): bool
    {
        return $this->isNativePreviewable() || $this->hasPdfPreview();
    }
}
