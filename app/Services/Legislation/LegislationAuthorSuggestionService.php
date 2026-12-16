<?php

namespace App\Services\Legislation;

use App\Models\Document;
use App\Models\User;

class LegislationAuthorSuggestionService
{
    /**
     * Distinct author names from existing users and historical documents.
     *
     * @return list<string>
     */
    public function suggestions(): array
    {
        $seen = [];
        $names = [];

        $add = static function (?string $raw) use (&$seen, &$names): void {
            if ($raw === null) {
                return;
            }

            $trimmed = trim($raw);

            if ($trimmed === '') {
                return;
            }

            $lower = mb_strtolower($trimmed);

            if (isset($seen[$lower])) {
                return;
            }

            $seen[$lower] = true;
            $names[] = $trimmed;
        };

        $users = User::query()->get([
            'display_name',
            'first_name',
            'middle_name',
            'last_name',
            'name_suffix',
            'honorific',
        ]);

        foreach ($users as $user) {
            $add($user->name);
        }

        Document::query()
            ->whereNotNull('external_author')
            ->distinct()
            ->pluck('external_author')
            ->each(function ($author) use ($add): void {
                if (is_string($author)) {
                    $add($author);
                }
            });

        Document::query()
            ->whereNotNull('co_authors')
            ->pluck('co_authors')
            ->each(function ($coAuthors) use ($add): void {
                if (! is_array($coAuthors)) {
                    return;
                }

                foreach ($coAuthors as $coAuthor) {
                    if (is_string($coAuthor)) {
                        $add($coAuthor);
                    }
                }
            });

        natcasesort($names);

        return array_values($names);
    }
}
