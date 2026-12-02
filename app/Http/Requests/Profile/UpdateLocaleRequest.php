<?php

namespace App\Http\Requests\Profile;

use App\Support\Localization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateLocaleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    public function rules(): array
    {
        return [
            'locale' => ['required', 'string', Rule::in(Localization::enabledLocales())],
        ];
    }

    protected function prepareForValidation(): void
    {
        $locale = $this->input('locale');

        $this->merge([
            'locale' => is_string($locale) ? Localization::normalize($locale) : $locale,
        ]);
    }
}
