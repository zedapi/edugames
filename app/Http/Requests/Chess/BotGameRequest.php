<?php

namespace App\Http\Requests\Chess;

use Illuminate\Foundation\Http\FormRequest;

class BotGameRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'level' => ['required', 'integer', 'between:1,6'],
            'color' => ['required', 'string', 'in:white,black,random'],
        ];
    }
}
