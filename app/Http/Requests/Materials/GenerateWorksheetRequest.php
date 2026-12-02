<?php

namespace App\Http\Requests\Materials;

use App\Services\Materials\WorksheetGeneratorService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GenerateWorksheetRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (! $this->has('operations') && $this->filled('operation')) {
            $this->merge([
                'operations' => [$this->input('operation')],
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'operation' => ['nullable', Rule::in(['addition', 'subtraction', 'multiplication', 'division', 'compare', 'fraction'])],
            'operations' => ['required', 'array', 'min:1', 'max:6'],
            'operations.*' => ['required', 'string', 'distinct', Rule::in(['addition', 'subtraction', 'multiplication', 'division', 'compare', 'fraction'])],
            'first_digits' => ['required', 'integer', 'min:1', 'max:'.WorksheetGeneratorService::MAX_DIGITS],
            'second_digits' => ['required', 'integer', 'min:1', 'max:'.WorksheetGeneratorService::MAX_DIGITS],
            'problem_count' => ['required', 'integer', 'min:12', 'max:25'],
        ];
    }
}
