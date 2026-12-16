<?php

use App\Services\Documents\DocumentChunker;

it('preserves multi-byte UTF-8 characters and splits on legislative boundaries', function (): void {
    config([
        'sentria.ai.chunk_size_tokens' => 80,
        'sentria.ai.chunk_overlap_tokens' => 15,
        'sentria.ai.chunk_min_tokens' => 20,
    ]);

    $text = implode("\n\n", [
        'WHEREAS, the Sangguniang Bayan recognizes local market vendors in Barangay Población;',
        str_repeat('Additional justification clause with ₱15,000 allocation for market stalls. ', 12),
        "SECTION 2-A. Penalties.\nAny violator shall pay ₱2,500.00 in fines. ".str_repeat('Repeated enforcement detail for ₱2,500 fine. ', 10),
        'RESOLVED, that copies be furnished to the Municipal Treasurer.',
    ]);

    $chunks = app(DocumentChunker::class)->chunk($text);

    expect($chunks)->not->toBeEmpty();

    foreach ($chunks as $chunk) {
        expect(mb_check_encoding($chunk->text, 'UTF-8'))->toBeTrue();
    }

    $penaltyChunk = collect($chunks)->first(fn ($chunk): bool => $chunk->sectionNumber === '2-A');
    expect($penaltyChunk)->not->toBeNull()
        ->and($penaltyChunk->sectionHeading)->toContain('SECTION 2-A');

    $whereasChunk = collect($chunks)->first(fn ($chunk): bool => $chunk->sectionNumber === 'WHEREAS');
    expect($whereasChunk)->not->toBeNull();

    $resolvedChunk = collect($chunks)->first(fn ($chunk): bool => $chunk->sectionNumber === 'RESOLVED');
    expect($resolvedChunk)->not->toBeNull();
});

it('tracks page numbers from page markers and omits bare marker lines from chunk text', function (): void {
    $text = "--- Page 1 ---\nSECTION 1. Title.\nFirst page provision.\n\n--- Page 2 ---\nSECTION 2. Budget.\nSecond page appropriation.";

    $chunks = app(DocumentChunker::class)->chunk($text);

    expect($chunks)->toHaveCount(2)
        ->and($chunks[0]->pageNumber)->toBe(1)
        ->and($chunks[0]->text)->not->toContain('--- Page 1 ---')
        ->and($chunks[1]->pageNumber)->toBe(2)
        ->and($chunks[1]->text)->not->toContain('--- Page 2 ---');
});

it('merges tiny trailing fragments into the preceding chunk within the same section', function (): void {
    config([
        'sentria.ai.chunk_size_tokens' => 60, // 240 chars
        'sentria.ai.chunk_overlap_tokens' => 0,
        'sentria.ai.chunk_min_tokens' => 40, // 160 chars
    ]);

    $text = "SECTION 1. Implementation.\n"
        .str_repeat('This provision regulates municipal permits and inspections. ', 4)
        ."\n\n"
        .'Final short clause.';

    $chunks = app(DocumentChunker::class)->chunk($text);

    expect($chunks)->toHaveCount(1)
        ->and($chunks[0]->text)->toContain('Final short clause.');
});
