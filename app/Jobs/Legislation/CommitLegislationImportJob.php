<?php

namespace App\Jobs\Legislation;

use App\Models\LegislationImportBatch;
use App\Models\User;
use App\Notifications\LegislationImportCompleted;
use App\Notifications\LegislationImportFailed;
use App\Services\Legislation\LegislationImportService;
use App\Services\Notifications\InAppNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class CommitLegislationImportJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1;

    public int $timeout = 600;

    public function __construct(
        public string $batchId,
        public string $actorId,
    ) {}

    public function handle(LegislationImportService $imports, InAppNotifier $notifier): void
    {
        $batch = LegislationImportBatch::query()->find($this->batchId);
        $actor = User::query()->find($this->actorId);

        if (! $batch instanceof LegislationImportBatch || ! $actor instanceof User) {
            return;
        }

        if ($batch->isCommitted()) {
            return;
        }

        $result = $imports->commit($batch, $actor);

        $notifier->send(
            $actor,
            new LegislationImportCompleted(
                $batch->refresh(),
                $result['created'],
                $result['skipped'],
                count($result['failed']),
            ),
        );
    }

    public function failed(?Throwable $exception): void
    {
        $batch = LegislationImportBatch::query()->find($this->batchId);
        $actor = User::query()->find($this->actorId);

        if (! $batch instanceof LegislationImportBatch || $batch->isCommitted()) {
            return;
        }

        $message = $exception?->getMessage() ?: 'The import failed unexpectedly.';

        if (! $batch->isFailed()) {
            $batch->forceFill([
                'status' => 'failed',
                'error_message' => $message,
                'finished_at' => now(),
            ])->save();
        }

        if ($actor instanceof User) {
            app(InAppNotifier::class)->send(
                $actor,
                new LegislationImportFailed($batch->refresh(), $message),
            );
        }
    }
}
