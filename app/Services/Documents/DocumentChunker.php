<?php

namespace App\Services\Documents;

use App\DTO\Documents\DocumentChunk;

class DocumentChunker
{
    private const SECTION_PATTERN = '/^\s*(?:SECTION|SEC\.|Sec\.|ARTICLE|Article|CHAPTER|Chapter|TITLE|Title|PART|Part|RULE|Rule|SUBSECTION|Subsection)\s+[A-Z0-9IVXLCM-]+/u';

    private const CLAUSE_PATTERN = '/^\s*(?:WHEREAS,|NOW,\s*THEREFORE,|BE\s+IT\s+ORDAINED|RESOLVED,|FURTHER\s+RESOLVED)/iu';

    private const MARKDOWN_HEADING_PATTERN = '/^#{1,6}\s+.+/u';

    private const PAGE_MARKER_PATTERN = '/^---\s*Page\s+(\d+)\s*---$/i';

    /**
     * @return list<DocumentChunk>
     */
    public function chunk(string $text): array
    {
        $normalized = trim(str_replace(["\r\n", "\r"], "\n", $text));

        if ($normalized === '') {
            return [];
        }

        $chunkSizeTokens = max(50, (int) config('sentria.ai.chunk_size_tokens', 550));
        $overlapTokens = max(0, (int) config('sentria.ai.chunk_overlap_tokens', 90));
        $minTokens = max(0, (int) config('sentria.ai.chunk_min_tokens', 80));

        $targetChars = (int) round($chunkSizeTokens * 4);
        $overlapChars = min((int) floor($targetChars * 0.5), (int) round($overlapTokens * 4));
        $minChars = (int) round($minTokens * 4);

        $sections = $this->splitSections($normalized);
        $chunks = [];
        $index = 0;

        foreach ($sections as $section) {
            $sectionChunks = $this->splitSectionToChunks($section['text'], $targetChars, $overlapChars, $minChars);

            foreach ($sectionChunks as $piece) {
                $charStart = $section['char_start'] + $piece['local_start'];
                $charEnd = $section['char_start'] + $piece['local_end'];

                $chunks[] = new DocumentChunk(
                    text: $piece['text'],
                    index: $index,
                    sectionHeading: $section['heading'],
                    sectionNumber: $section['number'],
                    pageNumber: $piece['page_number'] ?? $section['page_number'],
                    charStart: $charStart,
                    charEnd: $charEnd,
                );

                $index++;
            }
        }

        return $chunks;
    }

    /**
     * @return list<array{text: string, heading: ?string, number: ?string, page_number: ?int, char_start: int}>
     */
    private function splitSections(string $text): array
    {
        $hasPageMarkers = preg_match('/^---\s*Page\s+\d+\s*---$/mi', $text) === 1;
        $currentPage = $hasPageMarkers ? 1 : null;

        $lines = explode("\n", $text);
        $sections = [];
        $currentHeading = null;
        $currentNumber = null;
        $sectionPage = $currentPage;
        $buffer = [];
        $charOffset = 0;
        $sectionStart = 0;

        foreach ($lines as $line) {
            $lineLength = mb_strlen($line, 'UTF-8') + 1;

            if (preg_match(self::PAGE_MARKER_PATTERN, trim($line), $pageMatch) === 1) {
                $currentPage = (int) $pageMatch[1];

                if ($buffer === []) {
                    $sectionPage = $currentPage;
                    $sectionStart = $charOffset + $lineLength;
                } else {
                    // Preserve page-number association inline for unit splitting, stripped before output.
                    $buffer[] = $line;
                }

                $charOffset += $lineLength;

                continue;
            }

            $isHeading = $this->isSectionHeading($line);

            if ($isHeading && $this->bufferHasContent($buffer)) {
                $sections[] = [
                    'text' => implode("\n", $buffer),
                    'heading' => $currentHeading,
                    'number' => $currentNumber,
                    'page_number' => $sectionPage,
                    'char_start' => $sectionStart,
                ];
                $buffer = [];
                $sectionStart = $charOffset;
                $sectionPage = $currentPage;
            } elseif ($buffer === []) {
                $sectionStart = $charOffset;
                $sectionPage = $currentPage;
            }

            if ($isHeading) {
                $currentHeading = trim($line);
                $currentNumber = $this->extractSectionNumber($line);
            }

            $buffer[] = $line;
            $charOffset += $lineLength;
        }

        if ($this->bufferHasContent($buffer)) {
            $sections[] = [
                'text' => implode("\n", $buffer),
                'heading' => $currentHeading,
                'number' => $currentNumber,
                'page_number' => $sectionPage,
                'char_start' => $sectionStart,
            ];
        }

        return $sections;
    }

    /**
     * @param  list<string>  $lines
     */
    private function bufferHasContent(array $lines): bool
    {
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed !== '' && preg_match(self::PAGE_MARKER_PATTERN, $trimmed) !== 1) {
                return true;
            }
        }

        return false;
    }

    private function isSectionHeading(string $line): bool
    {
        return preg_match(self::SECTION_PATTERN, $line) === 1
            || preg_match(self::CLAUSE_PATTERN, $line) === 1
            || preg_match(self::MARKDOWN_HEADING_PATTERN, $line) === 1;
    }

    private function extractSectionNumber(string $line): ?string
    {
        $trimmed = trim($line);

        if (preg_match('/^(?:SECTION|SEC\.|Sec\.|ARTICLE|Article|CHAPTER|Chapter|TITLE|Title|PART|Part|RULE|Rule|SUBSECTION|Subsection)\s+([A-Z0-9IVXLCM-]+)/iu', $trimmed, $matches) === 1) {
            return rtrim($matches[1], '.:');
        }

        if (preg_match('/^#{1,6}\s+(.+)/u', $trimmed, $matches) === 1) {
            return trim($matches[1]);
        }

        if (preg_match('/^(WHEREAS|NOW,\s*THEREFORE|BE\s+IT\s+ORDAINED|RESOLVED|FURTHER\s+RESOLVED)/iu', $trimmed, $matches) === 1) {
            return strtoupper(preg_replace('/\s+/u', ' ', $matches[1]) ?? $matches[1]);
        }

        return null;
    }

    /**
     * @return list<array{text: string, local_start: int, local_end: int, page_number: ?int}>
     */
    private function splitSectionToChunks(string $sectionText, int $targetChars, int $overlapChars, int $minChars): array
    {
        $units = $this->extractUnits($sectionText, $targetChars);

        if ($units === []) {
            return [];
        }

        /** @var list<array{units: list<array{text: string, start: int, end: int, page: ?int}>}> $buckets */
        $buckets = [];
        $currentUnits = [];
        $currentLen = 0;

        foreach ($units as $unit) {
            $unitLen = mb_strlen($unit['text'], 'UTF-8');
            $separatorLen = $currentUnits === [] ? 0 : 2;

            if ($currentUnits !== [] && ($currentLen + $separatorLen + $unitLen) > $targetChars) {
                $buckets[] = ['units' => $currentUnits];

                $overlapUnits = [];
                $overlapLen = 0;

                if ($overlapChars > 0) {
                    foreach (array_reverse($currentUnits) as $prevUnit) {
                        $prevLen = mb_strlen($prevUnit['text'], 'UTF-8');
                        $sep = $overlapUnits === [] ? 0 : 2;

                        if ($overlapLen + $sep + $prevLen > $overlapChars && $overlapUnits !== []) {
                            break;
                        }

                        if ($overlapLen + $sep + $prevLen > $targetChars - $unitLen) {
                            break;
                        }

                        array_unshift($overlapUnits, $prevUnit);
                        $overlapLen += $sep + $prevLen;
                    }
                }

                $currentUnits = $overlapUnits;
                $currentLen = $overlapLen;
            }

            $currentUnits[] = $unit;
            $currentLen += ($currentUnits === [$unit] ? 0 : 2) + $unitLen;
        }

        $buckets[] = ['units' => $currentUnits];

        $chunks = [];

        foreach ($buckets as $bucket) {
            $bucketUnits = $bucket['units'];
            if ($bucketUnits === []) {
                continue;
            }

            $text = trim(implode("\n\n", array_column($bucketUnits, 'text')));

            if ($text === '') {
                continue;
            }

            $first = $bucketUnits[0];
            $last = $bucketUnits[count($bucketUnits) - 1];
            $page = null;

            foreach ($bucketUnits as $item) {
                if ($item['page'] !== null) {
                    $page = $item['page'];
                    break;
                }
            }

            $chunks[] = [
                'text' => $text,
                'local_start' => $first['start'],
                'local_end' => $last['end'],
                'page_number' => $page,
            ];
        }

        if (count($chunks) >= 2 && $minChars > 0) {
            $maxMergedChars = (int) round($targetChars * 1.25);
            $merged = [];

            foreach ($chunks as $chunk) {
                $count = count($merged);

                if ($count > 0) {
                    $prev = $merged[$count - 1];
                    $prevLen = mb_strlen($prev['text'], 'UTF-8');
                    $currLen = mb_strlen($chunk['text'], 'UTF-8');

                    if (($prevLen < $minChars || $currLen < $minChars) && ($prevLen + 2 + $currLen) <= $maxMergedChars) {
                        $merged[$count - 1] = [
                            'text' => $this->mergeWithoutOverlap($prev['text'], $chunk['text']),
                            'local_start' => $prev['local_start'],
                            'local_end' => max($prev['local_end'], $chunk['local_end']),
                            'page_number' => $prev['page_number'] ?? $chunk['page_number'],
                        ];

                        continue;
                    }
                }

                $merged[] = $chunk;
            }

            $chunks = $merged;
        }

        return $chunks;
    }

    /**
     * @return list<array{text: string, start: int, end: int, page: ?int}>
     */
    private function extractUnits(string $sectionText, int $targetChars): array
    {
        $lines = explode("\n", $sectionText);
        $blocks = [];
        $currentBlock = [];
        $currentPage = null;
        $blockPage = null;
        $offset = 0;
        $blockStart = 0;

        foreach ($lines as $line) {
            $lineLen = mb_strlen($line, 'UTF-8') + 1;
            $trimmed = trim($line);

            if (preg_match(self::PAGE_MARKER_PATTERN, $trimmed, $pageMatch) === 1) {
                $currentPage = (int) $pageMatch[1];

                if ($currentBlock !== []) {
                    $blocks[] = [
                        'text' => implode("\n", $currentBlock),
                        'start' => $blockStart,
                        'end' => $offset,
                        'page' => $blockPage,
                    ];
                    $currentBlock = [];
                }

                $offset += $lineLen;
                $blockStart = $offset;

                continue;
            }

            if ($trimmed === '') {
                if ($currentBlock !== []) {
                    $blocks[] = [
                        'text' => implode("\n", $currentBlock),
                        'start' => $blockStart,
                        'end' => $offset,
                        'page' => $blockPage,
                    ];
                    $currentBlock = [];
                }

                $offset += $lineLen;
                $blockStart = $offset;

                continue;
            }

            if ($currentBlock === []) {
                $blockStart = $offset;
                $blockPage = $currentPage;
            }

            $currentBlock[] = $line;
            $offset += $lineLen;
        }

        if ($currentBlock !== []) {
            $blocks[] = [
                'text' => implode("\n", $currentBlock),
                'start' => $blockStart,
                'end' => $offset,
                'page' => $blockPage,
            ];
        }

        $units = [];

        foreach ($blocks as $block) {
            $text = trim($block['text']);
            if ($text === '') {
                continue;
            }

            if (mb_strlen($text, 'UTF-8') <= $targetChars) {
                $units[] = $block;

                continue;
            }

            foreach ($this->splitOversizedBlock($text, $targetChars, $block['start'], $block['page']) as $sub) {
                $units[] = $sub;
            }
        }

        return $units;
    }

    /**
     * @return list<array{text: string, start: int, end: int, page: ?int}>
     */
    private function splitOversizedBlock(string $text, int $targetChars, int $baseStart, ?int $page): array
    {
        $lines = preg_split('/\n+/u', $text) ?: [$text];
        $units = [];
        $cursor = $baseStart;

        foreach ($lines as $line) {
            $trimmedLine = trim($line);
            $lineLen = mb_strlen($line, 'UTF-8') + 1;

            if ($trimmedLine === '') {
                $cursor += $lineLen;

                continue;
            }

            if (mb_strlen($trimmedLine, 'UTF-8') <= $targetChars) {
                $units[] = [
                    'text' => $trimmedLine,
                    'start' => $cursor,
                    'end' => $cursor + mb_strlen($trimmedLine, 'UTF-8'),
                    'page' => $page,
                ];
                $cursor += $lineLen;

                continue;
            }

            $sentences = preg_split('/(?<=[.!?])\s+/u', $trimmedLine) ?: [$trimmedLine];

            foreach ($sentences as $sentence) {
                $trimmedSentence = trim($sentence);
                if ($trimmedSentence === '') {
                    continue;
                }

                if (mb_strlen($trimmedSentence, 'UTF-8') <= $targetChars) {
                    $units[] = [
                        'text' => $trimmedSentence,
                        'start' => $cursor,
                        'end' => $cursor + mb_strlen($trimmedSentence, 'UTF-8'),
                        'page' => $page,
                    ];
                    $cursor += mb_strlen($trimmedSentence, 'UTF-8') + 1;

                    continue;
                }

                foreach ($this->splitByWords($trimmedSentence, $targetChars, $cursor, $page) as $wordPart) {
                    $units[] = $wordPart;
                    $cursor = $wordPart['end'] + 1;
                }
            }
        }

        return $units;
    }

    /**
     * @return list<array{text: string, start: int, end: int, page: ?int}>
     */
    private function splitByWords(string $text, int $targetChars, int $baseStart, ?int $page): array
    {
        $words = preg_split('/\s+/u', $text) ?: [$text];
        $parts = [];
        $buffer = '';
        $partStart = $baseStart;
        $cursor = $baseStart;

        foreach ($words as $word) {
            if ($word === '') {
                continue;
            }

            $wordLen = mb_strlen($word, 'UTF-8');

            if ($wordLen > $targetChars) {
                if ($buffer !== '') {
                    $parts[] = [
                        'text' => $buffer,
                        'start' => $partStart,
                        'end' => $partStart + mb_strlen($buffer, 'UTF-8'),
                        'page' => $page,
                    ];
                    $buffer = '';
                }

                for ($offset = 0; $offset < $wordLen; $offset += $targetChars) {
                    $slice = mb_substr($word, $offset, $targetChars, 'UTF-8');
                    $sliceLen = mb_strlen($slice, 'UTF-8');
                    $parts[] = [
                        'text' => $slice,
                        'start' => $cursor,
                        'end' => $cursor + $sliceLen,
                        'page' => $page,
                    ];
                    $cursor += $sliceLen;
                }

                $partStart = $cursor + 1;

                continue;
            }

            $candidate = $buffer === '' ? $word : $buffer.' '.$word;

            if (mb_strlen($candidate, 'UTF-8') > $targetChars && $buffer !== '') {
                $parts[] = [
                    'text' => $buffer,
                    'start' => $partStart,
                    'end' => $partStart + mb_strlen($buffer, 'UTF-8'),
                    'page' => $page,
                ];
                $partStart = $cursor;
                $buffer = $word;
            } else {
                $buffer = $candidate;
            }

            $cursor += $wordLen + 1;
        }

        if ($buffer !== '') {
            $parts[] = [
                'text' => $buffer,
                'start' => $partStart,
                'end' => $partStart + mb_strlen($buffer, 'UTF-8'),
                'page' => $page,
            ];
        }

        return $parts;
    }

    private function mergeWithoutOverlap(string $first, string $second): string
    {
        $firstParts = explode("\n\n", $first);
        $secondParts = explode("\n\n", $second);

        while ($secondParts !== [] && in_array($secondParts[0], $firstParts, true)) {
            array_shift($secondParts);
        }

        if ($secondParts === []) {
            return $first;
        }

        return $first."\n\n".implode("\n\n", $secondParts);
    }
}
