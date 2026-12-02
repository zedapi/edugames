<?php

namespace App\Http\Requests\Materials;

use App\Services\Materials\SavedMaterialService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class IndexSavedMaterialsRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'search' => ['nullable', 'string', 'max:180'],
            'type' => ['nullable', Rule::in(array_merge(['all'], SavedMaterialService::TYPES))],
            'status' => ['nullable', Rule::in(array_merge(['all', 'trash'], SavedMaterialService::STATUSES))],
            'visibility' => ['nullable', Rule::in(array_merge(['all'], SavedMaterialService::VISIBILITIES))],
            'subject' => ['nullable', 'string', 'max:160'],
            'grade' => ['nullable', 'string', 'max:120'],
            'folder' => ['nullable', 'string', 'max:120'],
            'date_range' => ['nullable', Rule::in(SavedMaterialService::DATE_RANGES)],
            'sort' => ['nullable', Rule::in(SavedMaterialService::SORTS)],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', Rule::in(SavedMaterialService::PER_PAGE_OPTIONS)],
        ];
    }
}
