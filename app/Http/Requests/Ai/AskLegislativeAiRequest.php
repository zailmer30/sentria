<?php

namespace App\Http\Requests\Ai;

use App\Enums\DocumentType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class AskLegislativeAiRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('ai.use') ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'min:3', 'max:2000'],
            'conversation_id' => ['nullable', 'string', 'ulid'],
            'document_slug' => ['nullable', 'string', 'max:255'],
            'filters' => ['nullable', 'array'],
            'filters.document_type' => [
                'nullable',
                'string',
                Rule::in(array_map(static fn (DocumentType $type): string => $type->value, DocumentType::cases())),
            ],
            'filters.legislative_status' => [
                'nullable',
                'string',
                Rule::in(['all', 'enacted_or_adopted', 'enacted', 'adopted', 'draft']),
            ],
            'filters.series_year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
        ];
    }
}
