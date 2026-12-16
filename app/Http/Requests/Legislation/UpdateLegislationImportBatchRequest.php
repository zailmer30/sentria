<?php

namespace App\Http\Requests\Legislation;

use App\Enums\LegislationKind;
use App\Models\Ordinance;
use App\Models\Resolution;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateLegislationImportBatchRequest extends FormRequest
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

        return [
            'line' => ['required', 'integer', 'min:2'],
            'paired_entry' => ['nullable', 'string', 'max:500'],
            'update_pairing' => ['sometimes', 'boolean'],
            'fields' => ['sometimes', 'array'],
            'fields.number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'fields.ordinance_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'fields.resolution_number' => ['sometimes', 'nullable', 'string', 'max:60'],
            'fields.series_year' => ['sometimes', 'nullable', 'integer', 'min:1900', 'max:2100'],
            'fields.title' => ['sometimes', 'nullable', 'string', 'max:500'],
            'fields.status' => ['sometimes', 'nullable', 'string', Rule::in($kind->statuses())],
            'fields.purpose' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'fields.author' => ['sometimes', 'nullable', 'string', 'max:255'],
            'fields.co_authors' => ['sometimes', 'nullable'],
            'fields.enacted_on' => ['sometimes', 'nullable', 'date'],
            'fields.adopted_on' => ['sometimes', 'nullable', 'date'],
            'fields.effectivity_date' => ['sometimes', 'nullable', 'date'],
            'fields.approving_authority' => ['sometimes', 'nullable', 'string', 'max:255'],
            'fields.category' => ['sometimes', 'nullable', 'string', 'max:40'],
            'fields.transmitted_on' => ['sometimes', 'nullable', 'date'],
            'fields.transmitted_to' => ['sometimes', 'nullable', 'string', 'max:255'],
        ];
    }

    private function kind(): LegislationKind
    {
        return $this->routeIs('ordinances.import.*')
            ? LegislationKind::Ordinance
            : LegislationKind::Resolution;
    }
}
