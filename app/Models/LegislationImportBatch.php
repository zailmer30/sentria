<?php

namespace App\Models;

use App\Enums\LegislationKind;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property LegislationKind $kind
 * @property string $status
 * @property string|null $committed_by
 * @property array<string, mixed>|null $preview
 * @property array<string, mixed>|null $overrides
 * @property array<string, mixed>|null $result
 * @property int $total_count
 * @property int $processed_count
 * @property int $created_count
 * @property int $failed_count
 * @property string|null $error_message
 * @property Carbon|null $committed_at
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 */
class LegislationImportBatch extends Model
{
    use HasUlids;

    /** @var list<string> */
    protected $guarded = ['id'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => LegislationKind::class,
            'preview' => 'array',
            'overrides' => 'array',
            'result' => 'array',
            'total_count' => 'integer',
            'processed_count' => 'integer',
            'created_count' => 'integer',
            'failed_count' => 'integer',
            'committed_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** @return BelongsTo<User, $this> */
    public function committer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'committed_by');
    }

    public function isPreviewed(): bool
    {
        return $this->status === 'previewed';
    }

    public function isQueued(): bool
    {
        return $this->status === 'queued';
    }

    public function isProcessing(): bool
    {
        return $this->status === 'processing';
    }

    public function isRunning(): bool
    {
        return $this->isQueued() || $this->isProcessing();
    }

    public function isCommitted(): bool
    {
        return $this->status === 'committed';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    public function progressPercent(): int
    {
        if ($this->isCommitted()) {
            return 100;
        }

        if ($this->total_count <= 0) {
            return 0;
        }

        return min(100, (int) round(($this->processed_count / $this->total_count) * 100));
    }
}
