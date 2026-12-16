<?php

namespace App\Http\Requests\Legislation;

use App\Enums\LegislationKind;
use App\Models\Ordinance;
use App\Models\Resolution;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreSingleHistoricalLegislationRequest extends FormRequest
{
    public function authorize(): bool
    {
        if ($this->kind() === LegislationKind::Ordinance) {
            return $this->user()?->can('create', Ordinance::class) ?? false;
        }

        return $this->user()?->can('create', Resolution::class) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $kind = $this->kind();
        $maxPdfKb = (int) config('sentria.documents.max_upload_size_kb', 51200);
        $table = $kind === LegislationKind::Ordinance ? 'ordinances' : 'resolutions';
        $numberColumn = $kind->numberColumn();

        $rules = [
            'file' => ['required', 'file', 'mimetypes:application/pdf', 'max:'.$maxPdfKb],
            $numberColumn => ['required', 'string', 'max:60', Rule::unique($table, $numberColumn)],
            'series_year' => ['required', 'integer', 'min:1900', 'max:2100'],
            'title' => ['required', 'string', 'max:500'],
            'status' => ['required', 'string', Rule::in($kind->statuses())],
            'author' => ['nullable', 'string', 'max:255'],
            'co_authors' => ['nullable', 'array'],
            'co_authors.*' => ['string', 'max:255'],
            'purpose' => ['nullable', 'string', 'max:5000'],
            'effectivity_date' => ['nullable', 'date'],
        ];

        if ($kind === LegislationKind::Ordinance) {
            $rules['enacted_on'] = ['nullable', 'date'];
            $rules['approving_authority'] = ['nullable', 'string', 'max:255'];
        } else {
            $rules['category'] = ['nullable', 'string', 'max:40'];
            $rules['adopted_on'] = ['nullable', 'date'];
            $rules['transmitted_on'] = ['nullable', 'date'];
            $rules['transmitted_to'] = ['nullable', 'string', 'max:255'];
        }

        return $rules;
    }

    private function kind(): LegislationKind
    {
        return $this->routeIs('ordinances.import.*')
            ? LegislationKind::Ordinance
            : LegislationKind::Resolution;
    }
}
