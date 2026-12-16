<?php

namespace App\Notifications;

use App\Enums\LegislationKind;
use App\Models\LegislationImportBatch;

class LegislationImportFailed extends Notification
{
    public function __construct(
        public LegislationImportBatch $batch,
        public ?string $error = null,
    ) {
        parent::__construct();
    }

    public function category(): string
    {
        return 'legislation';
    }

    public function priority(): string
    {
        return 'high';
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
        return 'notifications.legislation_import_failed_title';
    }

    public function bodyKey(): string
    {
        return 'notifications.legislation_import_failed_body';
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
            'filename' => $this->batch->csv_filename,
            'error' => $this->error ?? 'Unknown error',
        ];
    }
}
