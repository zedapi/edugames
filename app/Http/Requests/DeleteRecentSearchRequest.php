<?php

namespace App\Http\Requests;

use App\Support\Localization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DeleteRecentSearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'query' => $this->nullableTrim($this->input('query')),
            'locale' => Localization::normalize($this->nullableTrim($this->input('locale'))),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'query' => ['required', 'string', 'min:2', 'max:100'],
            'locale' => ['nullable', 'string', Rule::in(Localization::enabledLocales())],
        ];
    }

    public function searchQuery(): ?string
    {
        $query = $this->validated('query');

        return is_string($query) ? $query : null;
    }

    public function searchLocale(): string
    {
        $locale = $this->validated('locale');

        return Localization::isEnabled($locale) ? $locale : app()->getLocale();
    }

    private function nullableTrim(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }

        $value = trim((string) $value);

        return $value !== '' ? $value : null;
    }
}
