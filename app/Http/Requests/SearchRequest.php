<?php

namespace App\Http\Requests;

use App\Services\Search\SearchService;
use App\Support\Localization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SearchRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'q' => $this->nullableTrim($this->input('q')),
            'type' => $this->nullableTrim($this->input('type')) ?: 'all',
            'locale' => Localization::normalize($this->nullableTrim($this->input('locale'))),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'q' => ['nullable', 'string', 'min:2', 'max:100'],
            'type' => ['nullable', 'string', Rule::in(SearchService::TYPES)],
            'locale' => ['nullable', 'string', Rule::in(Localization::enabledLocales())],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20'],
            'page' => ['nullable', 'integer'],
            'layout' => ['nullable', Rule::in(['blocks', 'flat'])],
        ];
    }

    public function searchQuery(): ?string
    {
        $query = $this->validated('q');

        return is_string($query) ? $query : null;
    }

    public function searchType(): string
    {
        $type = $this->validated('type', 'all');

        return is_string($type) ? $type : 'all';
    }

    public function searchLocale(): string
    {
        $locale = $this->validated('locale');

        return Localization::isEnabled($locale) ? $locale : app()->getLocale();
    }

    public function searchLimit(): int
    {
        return max(1, min(20, (int) $this->validated('limit', 12)));
    }

    public function searchPage(): int
    {
        return (int) $this->validated('page', 1);
    }

    public function searchLayout(string $default): string
    {
        return (string) ($this->validated('layout') ?? $default);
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
