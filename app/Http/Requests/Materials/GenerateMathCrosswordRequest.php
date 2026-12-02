<?php

namespace App\Http\Requests\Materials;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GenerateMathCrosswordRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'operations' => ['required', 'array', 'min:1', 'max:4'],
            'operations.*' => ['required', 'string', 'distinct', Rule::in(['addition', 'subtraction', 'multiplication', 'division'])],
            'digits' => ['required', 'integer', Rule::in([1, 2, 3])],
            'question_count' => ['required', 'integer', Rule::in([15, 20, 25, 30])],
            'hide_mode' => ['required', Rule::in(['random', 'all'])],
        ];
    }
}
