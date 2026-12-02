<?php

namespace App\Http\Requests\Materials;

use App\Models\SavedItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateSavedMaterialRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'title' => ['sometimes', 'string', 'min:2', 'max:160'],
            'visibility' => ['sometimes', Rule::in([
                SavedItem::VISIBILITY_PRIVATE,
                SavedItem::VISIBILITY_PUBLIC,
            ])],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if (! $this->hasAny(['title', 'visibility'])) {
                $validator->errors()->add('material', __('materials.saved_manager.errors.no_changes'));
            }
        });
    }
}
