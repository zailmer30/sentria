<?php

namespace App\Services\AI;

use App\DTO\AI\LegislativeLifecycle;
use App\Models\Document;
use App\Models\Ordinance;
use App\Models\Resolution;
use App\States\Document\Approved;
use App\States\Document\Archive;
use App\States\Document\PublicPublication;
use App\States\Document\Rejected;

class LegislativeLifecycleResolver
{
    /** @var list<string> */
    public const RELATIONS = [
        'ordinance.repealedBy',
        'ordinance.amendments',
        'resolution',
        'committee',
    ];

    public function resolve(Document $document): LegislativeLifecycle
    {
        $ordinance = $document->relationLoaded('ordinance') ? $document->ordinance : null;
        $resolution = $document->relationLoaded('resolution') ? $document->resolution : null;

        if ($ordinance instanceof Ordinance) {
            return $this->fromOrdinance($document, $ordinance);
        }

        if ($resolution instanceof Resolution) {
            return $this->fromResolution($document, $resolution);
        }

        return $this->fromWorkflowDocument($document);
    }

    private function fromOrdinance(Document $document, Ordinance $ordinance): LegislativeLifecycle
    {
        $citation = 'Ordinance No. '.$ordinance->ordinance_number;
        $status = strtolower((string) $ordinance->status);
        $repealedBy = $ordinance->relationLoaded('repealedBy') ? $ordinance->repealedBy : null;

        if ($ordinance->repealed_by_ordinance_id !== null || $status === 'repealed') {
            $warning = $repealedBy instanceof Ordinance
                ? "Repealed by Ordinance No. {$repealedBy->ordinance_number}"
                : 'Repealed ordinance — no longer in force';

            return new LegislativeLifecycle(
                citationNumber: $citation,
                statusLabel: 'Repealed',
                warning: $warning,
                rankMultiplier: 0.72,
                isEnactedOrAdopted: false,
            );
        }

        if ($status === 'vetoed') {
            return new LegislativeLifecycle(
                citationNumber: $citation,
                statusLabel: 'Vetoed',
                warning: 'Vetoed ordinance — not in force',
                rankMultiplier: 0.72,
                isEnactedOrAdopted: false,
            );
        }

        $amendments = $ordinance->relationLoaded('amendments') ? $ordinance->amendments : collect();

        if ($status === 'amended' || $amendments->isNotEmpty()) {
            $latestAmendment = $amendments->sortByDesc('series_year')->first();
            $warning = $latestAmendment instanceof Ordinance
                ? "Amended by Ordinance No. {$latestAmendment->ordinance_number}"
                : 'Amended ordinance — verify latest amending text';

            return new LegislativeLifecycle(
                citationNumber: $citation,
                statusLabel: 'Amended',
                warning: $warning,
                rankMultiplier: 1.0,
                isEnactedOrAdopted: true,
            );
        }

        if ($status === 'enacted' || $ordinance->enacted_on !== null) {
            return new LegislativeLifecycle(
                citationNumber: $citation,
                statusLabel: 'Enacted',
                warning: null,
                rankMultiplier: 1.08,
                isEnactedOrAdopted: true,
            );
        }

        return new LegislativeLifecycle(
            citationNumber: $citation,
            statusLabel: ucfirst($status !== '' ? $status : $document->status->label()),
            warning: null,
            rankMultiplier: 1.0,
            isEnactedOrAdopted: true,
        );
    }

    private function fromResolution(Document $document, Resolution $resolution): LegislativeLifecycle
    {
        $citation = 'Resolution No. '.$resolution->resolution_number;
        $status = strtolower((string) $resolution->status);

        if (in_array($status, ['repealed', 'superseded', 'vetoed'], true)) {
            return new LegislativeLifecycle(
                citationNumber: $citation,
                statusLabel: ucfirst($status),
                warning: ucfirst($status).' resolution — verify current force',
                rankMultiplier: 0.72,
                isEnactedOrAdopted: false,
            );
        }

        if ($status === 'adopted' || $resolution->adopted_on !== null) {
            return new LegislativeLifecycle(
                citationNumber: $citation,
                statusLabel: 'Adopted',
                warning: null,
                rankMultiplier: 1.08,
                isEnactedOrAdopted: true,
            );
        }

        return new LegislativeLifecycle(
            citationNumber: $citation,
            statusLabel: ucfirst($status !== '' ? $status : $document->status->label()),
            warning: null,
            rankMultiplier: 1.0,
            isEnactedOrAdopted: true,
        );
    }

    private function fromWorkflowDocument(Document $document): LegislativeLifecycle
    {
        $citation = $document->reference_number ?: null;
        $workflowState = $document->status;
        $label = $workflowState->label();

        if ($workflowState instanceof Rejected) {
            return new LegislativeLifecycle(
                citationNumber: $citation,
                statusLabel: 'Rejected',
                warning: 'Rejected measure — not enacted',
                rankMultiplier: 0.72,
                isEnactedOrAdopted: false,
            );
        }

        if ($workflowState instanceof Approved || $workflowState instanceof PublicPublication || $workflowState instanceof Archive) {
            return new LegislativeLifecycle(
                citationNumber: $citation,
                statusLabel: $label,
                warning: null,
                rankMultiplier: 1.0,
                isEnactedOrAdopted: false,
            );
        }

        if ($document->document_type->isMeasure()) {
            return new LegislativeLifecycle(
                citationNumber: $citation,
                statusLabel: "Draft ({$label})",
                warning: "Pending draft ({$label}) — not yet enacted",
                rankMultiplier: 0.85,
                isEnactedOrAdopted: false,
            );
        }

        return new LegislativeLifecycle(
            citationNumber: $citation,
            statusLabel: $label,
            warning: null,
            rankMultiplier: 1.0,
            isEnactedOrAdopted: false,
        );
    }
}
