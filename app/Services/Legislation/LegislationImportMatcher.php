<?php

namespace App\Services\Legislation;

use App\DTO\Legislation\LegislationImportCsvRow;
use App\DTO\Legislation\LegislationImportPreview;
use App\DTO\Legislation\LegislationImportZipEntry;
use App\Enums\LegislationKind;
use App\Models\Ordinance;
use App\Models\Resolution;
use Illuminate\Support\Carbon;

class LegislationImportMatcher
{
    public function __construct(private readonly LegislationCitationNormalizer $normalizer) {}

    /**
     * @param  list<LegislationImportCsvRow>  $rows
     * @param  list<LegislationImportZipEntry>  $files
     * @param  array<int, string>  $manualPairings
     */
    public function match(
        LegislationKind $kind,
        array $rows,
        array $files,
        array $manualPairings = [],
    ): LegislationImportPreview {
        $existing = $this->existingKeys($kind);
        $filesByKey = [];
        $filesByEntry = [];
        $claimedEntries = [];

        foreach ($files as $file) {
            $filesByEntry[$file->entryName] = $file;

            if ($file->key === null) {
                continue;
            }

            $key = $file->key->value();

            if (! isset($filesByKey[$key])) {
                $filesByKey[$key] = $file;
            }
        }

        $matched = [];
        $unmatchedRows = [];
        $duplicates = [];
        $invalid = [];

        foreach ($rows as $row) {
            if (! $row->isValid() || $row->key === null) {
                $invalid[] = [
                    'line' => $row->line,
                    'number' => $row->number,
                    'series_year' => $row->year > 0 ? $row->year : null,
                    'title' => $row->title,
                    'status' => $row->status,
                    'reason' => $row->error ?? 'invalid',
                    'fields' => $row->fields,
                ];

                continue;
            }

            $key = $row->key->value();
            $warnings = $this->rowWarnings($kind, $row);
            $author = is_string($row->fields['author'] ?? null) ? $row->fields['author'] : null;
            $coAuthors = is_array($row->fields['co_authors'] ?? null) ? $row->fields['co_authors'] : [];

            if (isset($existing[$key])) {
                $autoFile = $filesByKey[$key] ?? null;

                $duplicates[] = [
                    'line' => $row->line,
                    'number' => $row->number,
                    'series_year' => $row->year,
                    'title' => $row->title,
                    'existing_number' => $existing[$key],
                    'filename' => $autoFile?->basename,
                    'key' => $key,
                ];

                if ($autoFile !== null) {
                    $claimedEntries[$autoFile->entryName] = true;
                }

                continue;
            }

            $file = null;
            $pairedManually = false;
            $manualEntry = $manualPairings[$row->line] ?? null;

            if (is_string($manualEntry) && $manualEntry !== '' && isset($filesByEntry[$manualEntry]) && ! isset($claimedEntries[$manualEntry])) {
                $file = $filesByEntry[$manualEntry];
                $pairedManually = true;
            } elseif (isset($filesByKey[$key]) && ! isset($claimedEntries[$filesByKey[$key]->entryName])) {
                $file = $filesByKey[$key];
            }

            if ($file === null) {
                $unmatchedRows[] = [
                    'line' => $row->line,
                    'number' => $row->number,
                    'series_year' => $row->year,
                    'title' => $row->title,
                    'status' => $row->status,
                    'author' => $author,
                    'co_authors' => $coAuthors,
                    'warnings' => $warnings,
                    'reason' => 'no_file',
                    'key' => $key,
                    'fields' => $row->fields,
                ];

                continue;
            }

            $claimedEntries[$file->entryName] = true;

            $matched[] = [
                'key' => $key,
                'line' => $row->line,
                'number' => $row->number,
                'series_year' => $row->year,
                'title' => $row->title,
                'status' => $row->status,
                'author' => $author,
                'co_authors' => $coAuthors,
                'warnings' => $warnings,
                'manually_paired' => $pairedManually,
                'filename' => $file->basename,
                'entry' => $file->entryName,
                'fields' => $row->fields,
            ];
        }

        $unmatchedFiles = [];

        foreach ($files as $file) {
            if (isset($claimedEntries[$file->entryName])) {
                continue;
            }

            if ($file->key === null) {
                $unmatchedFiles[] = [
                    'filename' => $file->basename,
                    'entry' => $file->entryName,
                    'reason' => 'unparsed',
                ];

                continue;
            }

            $key = $file->key->value();
            $primary = $filesByKey[$key] ?? null;

            if ($primary !== null && $primary->entryName !== $file->entryName) {
                $unmatchedFiles[] = [
                    'filename' => $file->basename,
                    'entry' => $file->entryName,
                    'reason' => 'duplicate_file',
                    'key' => $key,
                ];

                continue;
            }

            $unmatchedFiles[] = [
                'filename' => $file->basename,
                'entry' => $file->entryName,
                'reason' => 'no_row',
                'key' => $key,
            ];
        }

        return new LegislationImportPreview(
            matched: $matched,
            unmatchedRows: $unmatchedRows,
            unmatchedFiles: $unmatchedFiles,
            duplicates: $duplicates,
            invalid: $invalid,
        );
    }

    /**
     * @return list<string>
     */
    private function rowWarnings(LegislationKind $kind, LegislationImportCsvRow $row): array
    {
        $warnings = [];
        $primaryColumn = $kind === LegislationKind::Ordinance ? 'enacted_on' : 'adopted_on';
        $primaryRaw = $row->fields[$primaryColumn] ?? null;
        $effectivityRaw = $row->fields['effectivity_date'] ?? null;

        $primaryDate = null;

        if (is_string($primaryRaw) && $primaryRaw !== '') {
            try {
                $primaryDate = Carbon::parse($primaryRaw);

                if ($primaryDate->year !== $row->year) {
                    $warnings[] = 'year_mismatch';
                }
            } catch (\Throwable) {
                $primaryDate = null;
            }
        }

        if ($primaryDate !== null && is_string($effectivityRaw) && $effectivityRaw !== '') {
            try {
                $effectivityDate = Carbon::parse($effectivityRaw);

                if ($effectivityDate->lt($primaryDate)) {
                    $warnings[] = 'effectivity_before_enactment';
                }
            } catch (\Throwable) {
                // Invalid dates are caught in CSV parser validation.
            }
        }

        return $warnings;
    }

    /**
     * @return array<string, string>
     */
    private function existingKeys(LegislationKind $kind): array
    {
        $existing = [];

        if ($kind === LegislationKind::Ordinance) {
            foreach (Ordinance::query()->get(['ordinance_number', 'series_year']) as $ordinance) {
                $key = $this->normalizer->fromRegister(
                    $kind,
                    (string) $ordinance->ordinance_number,
                    (int) $ordinance->series_year,
                );

                if ($key !== null) {
                    $existing[$key->value()] = (string) $ordinance->ordinance_number;
                }
            }

            return $existing;
        }

        foreach (Resolution::query()->get(['resolution_number', 'series_year']) as $resolution) {
            $key = $this->normalizer->fromRegister(
                $kind,
                (string) $resolution->resolution_number,
                (int) $resolution->series_year,
            );

            if ($key !== null) {
                $existing[$key->value()] = (string) $resolution->resolution_number;
            }
        }

        return $existing;
    }
}
