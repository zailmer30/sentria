<?php

use App\Services\Documents\DocumentTextExtractor;

it('formats pdftotext form-feed page breaks into page markers', function (): void {
    $extractor = app(DocumentTextExtractor::class);

    $raw = "First page ordinance text.\x0C   \x0CThird page penalty schedule.";
    $formatted = $extractor->formatPdfPages($raw);

    expect($formatted)->toContain("--- Page 1 ---\nFirst page ordinance text.")
        ->and($formatted)->not->toContain('--- Page 2 ---')
        ->and($formatted)->toContain("--- Page 3 ---\nThird page penalty schedule.");
});

it('preserves table cell and row boundaries when extracting docx xml', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'sentria-docx-').'.docx';

    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?>'
        .'<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
        .'<w:body>'
        .'<w:p><w:r><w:t>Schedule of Fees</w:t></w:r></w:p>'
        .'<w:tbl><w:tr><w:tc><w:p><w:r><w:t>Permit Type</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>Amount</w:t></w:r></w:p></w:tc></w:tr>'
        .'<w:tr><w:tc><w:p><w:r><w:t>Market Stall</w:t></w:r></w:p></w:tc><w:tc><w:p><w:r><w:t>PHP 500</w:t></w:r></w:p></w:tc></w:tr></w:tbl>'
        .'</w:body></w:document>');
    $zip->close();

    try {
        $result = app(DocumentTextExtractor::class)->extractWithMethod(
            $path,
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        );

        expect($result['method'])->toBe('docx')
            ->and($result['text'])->toContain('Schedule of Fees')
            ->and($result['text'])->toContain('Permit Type | Amount')
            ->and($result['text'])->toContain('Market Stall | PHP 500');
    } finally {
        @unlink($path);
    }
});

it('extracts sheet names and rows from xlsx spreadsheets', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'sentria-xlsx-').'.xlsx';

    $zip = new ZipArchive;
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('xl/sharedStrings.xml', '<?xml version="1.0" encoding="UTF-8"?>'
        .'<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        .'<si><t>Office</t></si><si><t>Allocation</t></si><si><t>Health Office</t></si>'
        .'</sst>');
    $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>'
        .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        .'<sheets><sheet name="Annual Budget" sheetId="1"/></sheets></workbook>');
    $zip->addFromString('xl/worksheets/sheet1.xml', '<?xml version="1.0" encoding="UTF-8"?>'
        .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        .'<sheetData>'
        .'<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c></row>'
        .'<row r="2"><c r="A2" t="s"><v>2</v></c><c r="B2"><v>2500000</v></c></row>'
        .'</sheetData></worksheet>');
    $zip->close();

    try {
        $result = app(DocumentTextExtractor::class)->extractWithMethod(
            $path,
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        );

        expect($result['method'])->toBe('xlsx')
            ->and($result['text'])->toContain('--- Sheet: Annual Budget ---')
            ->and($result['text'])->toContain('Office | Allocation')
            ->and($result['text'])->toContain('Health Office | 2500000');
    } finally {
        @unlink($path);
    }
});
