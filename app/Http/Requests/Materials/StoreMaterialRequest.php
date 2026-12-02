<?php

namespace App\Http\Requests\Materials;

use App\Models\SavedItem;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreMaterialRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'item_type' => ['required', Rule::in(['crossword', 'worksheet', 'topic', 'math-crossword'])],
            'title' => ['nullable', 'string', 'max:180'],
            'payload' => ['required', 'array'],
            'saved_id' => ['nullable', 'integer'],
            'saved_uuid' => ['nullable', 'uuid'],
            'visibility' => ['nullable', Rule::in([SavedItem::VISIBILITY_PRIVATE, SavedItem::VISIBILITY_PUBLIC])],
            'status' => ['nullable', Rule::in([SavedItem::STATUS_DRAFT, SavedItem::STATUS_PUBLISHED, SavedItem::STATUS_ARCHIVED])],
            'folder' => ['nullable', 'string', 'max:120'],
            'tags' => ['nullable', 'array', 'max:16'],
            'tags.*' => ['string', 'max:32'],
        ];
    }
}
