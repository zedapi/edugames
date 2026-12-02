<?php

namespace App\Http\Requests\Materials;

use Illuminate\Foundation\Http\FormRequest;

class GenerateCrosswordRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('wordCount') && ! $this->has('word_count')) {
            $this->merge(['word_count' => $this->input('wordCount')]);
        }

        if ($this->has('customWords') && ! $this->has('custom_words')) {
            $this->merge(['custom_words' => $this->input('customWords')]);
        }
    }

    public function rules(): array
    {
        return [
            'topic' => ['required', 'string', 'max:180'],
            'word_count' => ['required', 'integer', 'min:5', 'max:15'],
            'custom_words' => ['nullable', 'array', 'max:15'],
            'custom_words.*.word' => ['nullable', 'string', 'max:80'],
            'custom_words.*.clue' => ['nullable', 'string', 'max:180'],
        ];
    }
}
