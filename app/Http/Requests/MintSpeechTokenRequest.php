<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class MintSpeechTokenRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'passage' => ['required', 'uuid'],
            'play_token' => ['required', 'string', 'size:40'],
            'language' => ['required', 'string', Rule::in((array) config('speech.languages'))],
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'language' => strtolower(trim((string) $this->input('language'))),
        ]);
    }
}
