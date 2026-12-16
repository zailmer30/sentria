<?php

use App\DTO\Documents\DocumentChunk;
use App\Enums\DocumentType;
use App\Models\Document;
use App\Models\Ordinance;
use App\Services\AI\LegislativeLifecycleResolver;
use App\Services\Documents\ContextualChunkBuilder;

it('builds deterministic contextual headers with ordinance number, status, and repeal notice', function (): void {
    $repealingDoc = Document::factory()->create([
        'title' => 'New Curfew Ordinance',
        'document_type' => DocumentType::Ordinance->value,
    ]);
    $repealingOrdinance = Ordinance::factory()->create([
        'document_id' => $repealingDoc->getKey(),
        'ordinance_number' => '2026-009',
        'series_year' => 2026,
        'status' => 'enacted',
    ]);

    $oldDoc = Document::factory()->create([
        'title' => 'Old Curfew Ordinance',
        'document_type' => DocumentType::Ordinance->value,
        'reference_number' => 'ORD-2020-0001',
    ]);
    Ordinance::factory()->create([
        'document_id' => $oldDoc->getKey(),
        'ordinance_number' => '2020-001',
        'series_year' => 2020,
        'status' => 'repealed',
        'repealed_by_ordinance_id' => $repealingOrdinance->getKey(),
    ]);

    $oldDoc->load(LegislativeLifecycleResolver::RELATIONS);

    $chunk = new DocumentChunk(
        text: 'Violation carries a fine of PHP 500.',
        index: 0,
        sectionHeading: 'SECTION 4. Penalties.',
        sectionNumber: '4',
        pageNumber: 2,
    );

    $built = app(ContextualChunkBuilder::class)->build($oldDoc, $chunk);

    expect($built['header'])->toContain('Ordinance No. 2020-001 (Series 2020)')
        ->and($built['header'])->toContain('Status: Repealed')
        ->and($built['header'])->toContain('Notice: Repealed by Ordinance No. 2026-009')
        ->and($built['header'])->toContain('Section: SECTION 4. Penalties.')
        ->and($built['embedding_input'])->toEndWith('Violation carries a fine of PHP 500.')
        ->and(strlen($built['content_hash']))->toBe(64);
});
