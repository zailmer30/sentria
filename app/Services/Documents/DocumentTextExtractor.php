<?php

namespace App\Services\Documents;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;
use Illuminate\Http\UploadedFile;
use Symfony\Component\Process\Process;
use ZipArchive;

class DocumentTextExtractor
{
    public function extract(UploadedFile $file, string $mimeType): string
    {
        return $this->extractFromPath($file->getRealPath() ?: '', $mimeType);
    }

    /**
     * @return array{text: string, method: string|null, page_count: int|null}
     */
    public function extractWithMethod(string $absolutePath, string $mimeType): array
    {
        if ($absolutePath === '' || ! is_readable($absolutePath)) {
            return ['text' => '', 'method' => null, 'page_count' => null];
        }

        if (str_starts_with($mimeType, 'text/')) {
            $contents = file_get_contents($absolutePath);

            return [
                'text' => is_string($contents) ? trim($contents) : '',
                'method' => 'plaintext',
                'page_count' => null,
            ];
        }

        return match ($mimeType) {
            'application/pdf' => $this->extractPdfWithMethod($absolutePath),
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => [
                'text' => $this->extractDocxText($absolutePath),
                'method' => 'docx',
                'page_count' => null,
            ],
            'application/msword' => [
                'text' => $this->extractDocText($absolutePath),
                'method' => 'docx',
                'page_count' => null,
            ],
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => [
                'text' => $this->extractXlsxText($absolutePath),
                'method' => 'xlsx',
                'page_count' => null,
            ],
            default => ['text' => '', 'method' => null, 'page_count' => null],
        };
    }

    public function extractFromPath(string $absolutePath, string $mimeType): string
    {
        return $this->extractWithMethod($absolutePath, $mimeType)['text'];
    }

    public function formatPdfPages(string $rawOutput): string
    {
        if (trim($rawOutput, " \t\n\r\0\x0B\x0C") === '') {
            return '';
        }

        $pages = explode("\x0C", $rawOutput);

        if (count($pages) === 1) {
            $trimmed = trim($pages[0], " \t\n\r\0\x0B");

            return $trimmed === '' ? '' : "--- Page 1 ---\n".$trimmed;
        }

        $formatted = [];

        foreach ($pages as $index => $pageText) {
            $trimmed = trim($pageText, " \t\n\r\0\x0B");

            if ($trimmed === '') {
                continue;
            }

            $formatted[] = '--- Page '.($index + 1)." ---\n".$trimmed;
        }

        return implode("\n\n", $formatted);
    }

    public function isSuspiciouslySparse(string $text, ?int $pageCount): bool
    {
        $trimmed = trim($text);

        if ($trimmed === '') {
            return true;
        }

        $alnum = preg_replace('/[^A-Za-z0-9]/u', '', $trimmed) ?? '';
        $pages = max(1, $pageCount ?? 1);
        $threshold = (int) config('sentria.documents.min_chars_per_page', 50);

        return (int) (mb_strlen($alnum) / $pages) < $threshold;
    }

    public function extractDocxText(string $path): string
    {
        if ($path === '' || ! class_exists(ZipArchive::class)) {
            return '';
        }

        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            return '';
        }

        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        if ($xml === false) {
            return '';
        }

        $normalized = preg_replace('/<\/w:p>\s*<\/w:tc>/i', ' | ', $xml) ?? $xml;
        $normalized = str_replace(
            ['</w:tc>', '</w:tr>', '</w:p>', '<w:tab/>', '<w:br/>', '<w:br />'],
            [' | ', "\n", "\n", "\t", "\n", "\n"],
            $normalized,
        );

        $decoded = html_entity_decode(strip_tags($normalized), ENT_QUOTES | ENT_XML1, 'UTF-8');
        $lines = preg_split('/\R/u', $decoded) ?: [];
        $cleaned = [];

        foreach ($lines as $line) {
            $line = preg_replace('/\s*\|\s*/u', ' | ', $line) ?? $line;
            $line = preg_replace('/(?:\s*\|\s*)+$/u', '', $line) ?? $line;
            $line = preg_replace('/^[ \t]+|[ \t]+$/u', '', $line) ?? $line;
            $cleaned[] = $line;
        }

        $text = implode("\n", $cleaned);
        $text = preg_replace('/\n{3,}/', "\n\n", $text) ?? $text;

        return trim($text);
    }

    public function extractXlsxText(string $path): string
    {
        if ($path === '' || ! class_exists(ZipArchive::class)) {
            return '';
        }

        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            return '';
        }

        try {
            $sharedStrings = $this->parseXlsxSharedStrings($zip->getFromName('xl/sharedStrings.xml'));
            $sheetNames = $this->parseXlsxSheetNames($zip->getFromName('xl/workbook.xml'));

            $sheetEntries = [];
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = $zip->getNameIndex($i);
                if (is_string($name) && preg_match('#^xl/worksheets/sheet(\d+)\.xml$#i', $name, $match) === 1) {
                    $sheetEntries[(int) $match[1]] = $name;
                }
            }

            ksort($sheetEntries);

            $sections = [];

            foreach ($sheetEntries as $index => $entryName) {
                $xml = $zip->getFromName($entryName);
                if (! is_string($xml) || $xml === '') {
                    continue;
                }

                $rows = $this->parseXlsxWorksheetRows($xml, $sharedStrings);
                if ($rows === []) {
                    continue;
                }

                $label = $sheetNames[$index - 1] ?? ('Sheet '.$index);
                $sections[] = "--- Sheet: {$label} ---\n".implode("\n", $rows);
            }

            return trim(implode("\n\n", $sections));
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array{text: string, method: string|null, page_count: int|null}
     */
    private function extractPdfWithMethod(string $path): array
    {
        $pdftotext = $this->runPdftotext($path);

        if ($pdftotext['raw'] !== '' && ! $this->isSuspiciouslySparse($pdftotext['raw'], $pdftotext['page_count'])) {
            $formatted = $this->formatPdfPages($pdftotext['raw']);

            if ($formatted !== '') {
                return [
                    'text' => $formatted,
                    'method' => 'pdftotext',
                    'page_count' => $pdftotext['page_count'],
                ];
            }
        }

        // Sparse or empty — caller should fall through to OCR.
        return [
            'text' => '',
            'method' => null,
            'page_count' => $pdftotext['page_count'],
        ];
    }

    /**
     * @return array{raw: string, page_count: int|null}
     */
    private function runPdftotext(string $path): array
    {
        $binary = (string) config('sentria.documents.pdftotext_bin', '/usr/bin/pdftotext');

        if (! is_executable($binary)) {
            return ['raw' => '', 'page_count' => $this->pdfPageCount($path)];
        }

        $process = new Process([$binary, '-layout', '-enc', 'UTF-8', $path, '-']);
        $process->setTimeout(120);
        $process->run();

        if (! $process->isSuccessful()) {
            return ['raw' => '', 'page_count' => $this->pdfPageCount($path)];
        }

        $output = $process->getOutput();
        $stripped = trim($output, " \t\n\r\0\x0B\x0C");

        return [
            'raw' => $stripped === '' ? '' : $output,
            'page_count' => $this->pdfPageCount($path),
        ];
    }

    private function pdfPageCount(string $path): ?int
    {
        $binary = (string) config('sentria.documents.pdfinfo_bin', '/usr/bin/pdfinfo');

        if (! is_executable($binary)) {
            return null;
        }

        $process = new Process([$binary, $path]);
        $process->setTimeout(30);
        $process->run();

        if (! $process->isSuccessful()) {
            return null;
        }

        if (preg_match('/^Pages:\s+(\d+)/m', $process->getOutput(), $match) === 1) {
            return (int) $match[1];
        }

        return null;
    }

    private function extractDocText(string $path): string
    {
        if ($path === '' || ! is_readable($path)) {
            return '';
        }

        $content = file_get_contents($path);

        if (! is_string($content)) {
            return '';
        }

        $text = preg_replace('/[^\x20-\x7E\r\n\t]/', ' ', $content);

        return trim(preg_replace('/\s+/', ' ', $text ?? '') ?? '');
    }

    /**
     * @return list<string>
     */
    private function parseXlsxSharedStrings(string|false $xml): array
    {
        if (! is_string($xml) || $xml === '') {
            return [];
        }

        $dom = new DOMDocument;
        if (! @$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query('//*[local-name()="si"]');

        if ($nodes === false) {
            return [];
        }

        $strings = [];

        foreach ($nodes as $si) {
            if (! $si instanceof DOMNode) {
                continue;
            }

            $parts = [];
            $textNodes = $xpath->query('.//*[local-name()="t"]', $si);

            if ($textNodes !== false) {
                foreach ($textNodes as $tNode) {
                    if ($tNode instanceof DOMNode) {
                        $parts[] = $tNode->textContent;
                    }
                }
            }

            $strings[] = trim(implode('', $parts));
        }

        return $strings;
    }

    /**
     * @return list<string>
     */
    private function parseXlsxSheetNames(string|false $xml): array
    {
        if (! is_string($xml) || $xml === '') {
            return [];
        }

        $dom = new DOMDocument;
        if (! @$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $nodes = $xpath->query('//*[local-name()="sheet"]');

        if ($nodes === false) {
            return [];
        }

        $names = [];

        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $name = trim($node->getAttribute('name'));
                if ($name !== '') {
                    $names[] = $name;
                }
            }
        }

        return $names;
    }

    /**
     * @param  list<string>  $sharedStrings
     * @return list<string>
     */
    private function parseXlsxWorksheetRows(string $xml, array $sharedStrings): array
    {
        $dom = new DOMDocument;
        if (! @$dom->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return [];
        }

        $xpath = new DOMXPath($dom);
        $rowNodes = $xpath->query('//*[local-name()="sheetData"]/*[local-name()="row"]');

        if ($rowNodes === false) {
            return [];
        }

        $rows = [];

        foreach ($rowNodes as $rowNode) {
            if (! $rowNode instanceof DOMNode) {
                continue;
            }

            $cellNodes = $xpath->query('./*[local-name()="c"]', $rowNode);

            if ($cellNodes === false) {
                continue;
            }

            $cells = [];

            foreach ($cellNodes as $cell) {
                if (! $cell instanceof DOMElement) {
                    continue;
                }

                $type = $cell->getAttribute('t');
                $value = '';

                if ($type === 's') {
                    $vNodes = $xpath->query('./*[local-name()="v"]', $cell);
                    $vNode = $vNodes !== false ? $vNodes->item(0) : null;
                    $idx = $vNode instanceof DOMNode ? (int) $vNode->textContent : -1;
                    $value = $sharedStrings[$idx] ?? '';
                } elseif ($type === 'inlineStr') {
                    $tNodes = $xpath->query('.//*[local-name()="t"]', $cell);
                    if ($tNodes !== false) {
                        $parts = [];
                        foreach ($tNodes as $tNode) {
                            if ($tNode instanceof DOMNode) {
                                $parts[] = $tNode->textContent;
                            }
                        }
                        $value = implode('', $parts);
                    }
                } else {
                    $vNodes = $xpath->query('./*[local-name()="v"]', $cell);
                    $vNode = $vNodes !== false ? $vNodes->item(0) : null;
                    $value = $vNode instanceof DOMNode ? (string) $vNode->textContent : '';
                }

                $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
                if ($value !== '') {
                    $cells[] = $value;
                }
            }

            if ($cells !== []) {
                $rows[] = implode(' | ', $cells);
            }
        }

        return $rows;
    }
}
