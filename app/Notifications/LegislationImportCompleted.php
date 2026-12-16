<?php

namespace App\Notifications;

use App\Enums\LegislationKind;
use App\Models\LegislationImportBatch;

class LegislationImportCompleted extends Notification
{
    public function __construct(
        public LegislationImportBatch $batch,
        public int $createdCount,
        public int $skippedCount,
        public int $failedCount,
    ) {
        parent::__construct();
    }

    public function category(): string
    {
        return 'legislation';
    }

    public function priority(): string
    {
        return $this->failedCount > 0 ? 'high' : 'normal';
    }

    public function actionUrl(): ?string
    {
        $routeName = $this->batch->kind === LegislationKind::Ordinance
            ? 'ordinances.import.show'
            : 'resolutions.import.show';

        return route($routeName, $this->batch, absolute: false);
    }

    public function titleKey(): string
    {
        return 'notifications.legislation_import_completed_title';
    }

    public function bodyKey(): string
    {
        return 'notifications.legislation_import_completed_body';
    }

    /**
     * @return array<string, string|int|null>
     */
    public function titleParams(): array
    {
        return [
            'kind' => $this->batch->kind->value,
        ];
    }

    /**
     * @return array<string, string|int|null>
     */
    public function bodyParams(): array
    {
        return [
            'created' => $this->createdCount,
            'skipped' => $this->skippedCount,
            'failed' => $this->failedCount,
            'filename' => $this->batch->csv_filename,
        ];
    }
}
