<?php

namespace App\Http\Requests\Materials;

use App\Services\Materials\SavedMaterialService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class BulkSavedMaterialsRequest extends FormRequest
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
            'action' => ['required', Rule::in(SavedMaterialService::BULK_ACTIONS)],
            'selection_scope' => ['required', Rule::in(['items', 'filtered'])],
            'uuids' => ['nullable', 'array', 'max:2000'],
            'uuids.*' => ['string', 'uuid'],
            'filters' => ['nullable', 'array'],
            'folder' => ['nullable', 'string', 'max:120'],
            'tags' => ['nullable', 'array', 'max:16'],
            'tags.*' => ['string', 'max:32'],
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
