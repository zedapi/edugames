<?php

namespace App\Http\Requests;

use App\Services\Search\UserRecentSearchService;
use App\Support\Localization;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecentSearchIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'locale' => Localization::normalize($this->nullableTrim($this->input('locale'))),
        ]);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'locale' => ['nullable', 'string', Rule::in(Localization::enabledLocales())],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.UserRecentSearchService::MAX_LIMIT],
        ];
    }

    public function searchLocale(): string
    {
        $locale = $this->validated('locale');

        return Localization::isEnabled($locale) ? $locale : app()->getLocale();
    }

    public function searchLimit(): int
    {
        return max(1, min(UserRecentSearchService::MAX_LIMIT, (int) $this->validated('limit', UserRecentSearchService::DEFAULT_LIMIT)));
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
