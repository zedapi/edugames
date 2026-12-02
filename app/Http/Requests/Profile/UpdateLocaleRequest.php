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
        $this->merge([
            'locale' => Localization::normalize($this->input('locale')),
        ]);
    }
}
