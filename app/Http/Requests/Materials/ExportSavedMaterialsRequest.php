<?php

namespace App\Http\Requests\Materials;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ExportSavedMaterialsRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (! $this->has('selection_scope')) {
            $this->merge(['selection_scope' => 'items']);
        }
    }

    public function rules(): array
    {
        return [
            'selection_scope' => ['required', Rule::in(['items', 'filtered'])],
            'uuids' => ['nullable', 'array', 'max:2000'],
            'uuids.*' => ['string', 'uuid'],
            'filters' => ['nullable', 'array'],
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator): void {
            if ($this->input('selection_scope') === 'items' && empty($this->input('uuids'))) {
                $validator->errors()->add('uuids', __('materials.saved_dashboard.errors.selection_required'));
            }
        });
    }
}
