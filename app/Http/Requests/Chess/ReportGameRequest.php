<?php

namespace App\Http\Requests\Chess;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class ReportGameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'reason' => ['required', 'string', Rule::in((array) config('chess.report_reasons'))],
        ];
    }
}
