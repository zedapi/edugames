<?php

namespace App\Services\Games;

use App\Services\Games\Support\ContentHasher;
use App\Support\Localization;
use Illuminate\Support\Facades\Cache;

class TugOfWarDemoCatalog
{
    /**
     * TTL for the cached demo catalog (entries + question counts). The catalog
     * file mtime is part of the cache key, so edits invalidate it immediately.
     */
    private const DEMO_CATALOG_CACHE_TTL_SECONDS = 3600;

    private ?array $tugOfWarDemoCatalogCache = null;

    /** @var array<int, array<string, mixed>>|null */
    private ?array $tugOfWarDemoCatalogEntriesCache = null;

    /** @var array<string, array<int, array<string, mixed>>> */
    private array $tugOfWarDemoQuestionsCache = [];

    public function __construct(
        private readonly ContentHasher $hasher,
    ) {}

    public function catalog(?string $locale = null): array
    {
        return collect($this->tugOfWarDemoCatalogEntries())
            ->map(function (array $entry) use ($locale): array {
                $slug = trim((string) ($entry['slug'] ?? ''));
                $source = trim((string) ($entry['source'] ?? $slug)) ?: $slug;

                return [
                    'slug' => $slug,
                    'source' => $source,
                    'mode' => trim((string) ($entry['mode'] ?? 'quiz')) ?: 'quiz',
                    'aliases' => $this->demoEntryAliases($entry),
                    'title' => $this->resolveDemoLocalizedValue($entry['title'] ?? '', $locale),
                    'description' => $this->resolveDemoLocalizedValue($entry['description'] ?? '', $locale),
                    'image' => trim((string) ($entry['image'] ?? '')),
                    'language' => $this->resolveDemoLocalizedValue($entry['language'] ?? 'UZ', $locale, 'UZ'),
                    'badge' => $this->resolveDemoLocalizedValue($entry['badge'] ?? 'Demo', $locale, 'Demo'),
                    'questions_count' => max(0, (int) ($entry['questions_count'] ?? 0)),
                    'plays_count' => 0,
                    'locale' => Localization::normalize($locale) ?? app()->getLocale(),
                ];
            })
            ->filter(fn (array $entry): bool => $entry['slug'] !== '' && $entry['title'] !== '')
            ->values()
            ->all();
    }

    public function demo(string $slug, ?string $locale = null): ?array
    {
        $normalizedSlug = trim($slug);
        if ($normalizedSlug === '') {
            return null;
        }

        return collect($this->catalog($locale))
            ->first(fn (array $entry): bool => $this->demoEntryMatchesSlug($entry, $normalizedSlug));
    }

    public function roundQuestions(string $slug, ?string $locale = null): array
    {
        return collect($this->questionBank($slug, $locale))
            ->shuffle()
            ->take(12)
            ->values()
            ->all();
    }

    public function sampleQuestions(string $slug, ?string $locale = null): array
    {
        return array_slice($this->questionBank($slug, $locale), 0, 12);
    }

    private function questionBank(string $slug, ?string $locale = null): array
    {
        $normalizedSlug = trim($slug);
        if ($normalizedSlug === '') {
            return [];
        }

        $entry = $this->findTugOfWarDemoCatalogEntry($normalizedSlug);
        if (! $entry || trim((string) ($entry['mode'] ?? 'quiz')) === 'math') {
            return [];
        }

        $source = trim((string) ($entry['source'] ?? '')) ?: trim((string) ($entry['slug'] ?? ''));

        if ($source === '') {
            return [];
        }

        $locale = Localization::normalize($locale) ?? app()->getLocale();
        $cacheKey = $source.'|'.$locale;

        if (array_key_exists($cacheKey, $this->tugOfWarDemoQuestionsCache)) {
            return $this->tugOfWarDemoQuestionsCache[$cacheKey];
        }

        $raw = $this->readDemoJsonFile($this->tugOfWarDemoQuestionsFile($source, $locale));

        $questions = collect($raw)
            ->filter(fn ($item): bool => is_array($item)
                && (! array_key_exists('locales', $item) || in_array($locale, (array) $item['locales'], true)))
            ->map(fn (array $item): ?array => $this->normalizeDemoQuestion($item))
            ->filter()
            ->values()
            ->all();

        $this->tugOfWarDemoQuestionsCache[$cacheKey] = $questions;

        return $questions;
    }

    private function tugOfWarDemoCatalogEntries(): array
    {
        if ($this->tugOfWarDemoCatalogEntriesCache !== null) {
            return $this->tugOfWarDemoCatalogEntriesCache;
        }

        $file = $this->tugOfWarDemoCatalogFile();
        $version = is_file($file) ? (string) filemtime($file) : '0';

        $entries = Cache::remember(
            sprintf('games:tug-of-war:demo-catalog:v%s', $version),
            now()->addSeconds(self::DEMO_CATALOG_CACHE_TTL_SECONDS),
            fn (): array => array_map(
                fn (array $entry): array => [
                    ...$entry,
                    'questions_count' => $this->resolveDemoQuestionsCount($entry),
                ],
                $this->readTugOfWarDemoCatalog(),
            ),
        );

        return $this->tugOfWarDemoCatalogEntriesCache = $entries;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function resolveDemoQuestionsCount(array $entry): int
    {
        if (array_key_exists('questions_count', $entry) && $entry['questions_count'] !== null) {
            return max(0, (int) $entry['questions_count']);
        }

        $slug = trim((string) ($entry['slug'] ?? ''));
        $source = trim((string) ($entry['source'] ?? $slug)) ?: $slug;
        $mode = trim((string) ($entry['mode'] ?? 'quiz')) ?: 'quiz';

        if ($slug === '' || $mode === 'math') {
            return 0;
        }

        return count($this->sampleQuestions($source));
    }

    private function tugOfWarDemoCatalogFile(): string
    {
        return base_path('resources/data/tug-of-war-demo/catalog.json');
    }

    private function tugOfWarDemoQuestionsFile(string $source, string $locale): string
    {
        if (Localization::isEnabled($locale)) {
            $localized = base_path('resources/data/tug-of-war-demo/questions/'.$locale.'/'.$source.'.json');

            if (is_file($localized)) {
                return $localized;
            }
        }

        return base_path('resources/data/tug-of-war-demo/questions/'.$source.'.json');
    }

    private function readTugOfWarDemoCatalog(): array
    {
        if ($this->tugOfWarDemoCatalogCache !== null) {
            return $this->tugOfWarDemoCatalogCache;
        }

        $catalog = $this->readDemoJsonFile($this->tugOfWarDemoCatalogFile());

        $this->tugOfWarDemoCatalogCache = array_values(array_filter(
            array_map(fn ($item): ?array => is_array($item) ? $this->normalizeDemoCatalogEntry($item) : null, $catalog),
        ));

        return $this->tugOfWarDemoCatalogCache;
    }

    private function readDemoJsonFile(string $file): array
    {
        if (! is_file($file)) {
            return [];
        }

        $json = (string) file_get_contents($file);
        $json = preg_replace('/^\xEF\xBB\xBF/', '', $json) ?? '';

        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return [];
        }

        return is_array($decoded) ? $this->sanitizeDemoJson($decoded) : [];
    }

    private function normalizeDemoCatalogEntry(array $entry): ?array
    {
        $slug = trim((string) ($entry['slug'] ?? ''));
        $title = $this->resolveDemoLocalizedValue($entry['title'] ?? '', 'uz');

        if ($slug === '' || $title === '') {
            return null;
        }

        $aliases = $this->normalizeDemoAliases($entry['aliases'] ?? []);
        if (! in_array($slug, $aliases, true)) {
            $aliases[] = $slug;
        }

        return [
            'slug' => $slug,
            'source' => trim((string) ($entry['source'] ?? $slug)) ?: $slug,
            'mode' => trim((string) ($entry['mode'] ?? 'quiz')) ?: 'quiz',
            'aliases' => array_values(array_unique($aliases)),
            'questions_count' => array_key_exists('questions_count', $entry)
                ? (int) $entry['questions_count']
                : null,
            'title' => $this->normalizeDemoLocalizedField($entry['title'] ?? ''),
            'description' => $this->normalizeDemoLocalizedField($entry['description'] ?? ''),
            'image' => trim((string) ($entry['image'] ?? '')),
            'language' => $this->normalizeDemoLocalizedField($entry['language'] ?? 'UZ', 'UZ'),
            'badge' => $this->normalizeDemoLocalizedField($entry['badge'] ?? 'Demo', 'Demo'),
        ];
    }

    private function findTugOfWarDemoCatalogEntry(string $slug): ?array
    {
        $normalizedSlug = trim($slug);
        if ($normalizedSlug === '') {
            return null;
        }

        foreach ($this->readTugOfWarDemoCatalog() as $entry) {
            if ($this->demoEntryMatchesSlug($entry, $normalizedSlug)) {
                return $entry;
            }
        }

        return null;
    }

    private function demoEntryMatchesSlug(array $entry, string $slug): bool
    {
        return in_array($slug, $this->demoEntryAliases($entry), true);
    }

    private function demoEntryAliases(array $entry): array
    {
        $aliases = $this->normalizeDemoAliases($entry['aliases'] ?? []);
        $slug = trim((string) ($entry['slug'] ?? ''));
        $source = trim((string) ($entry['source'] ?? ''));

        foreach ([$slug, $source] as $value) {
            if ($value !== '' && ! in_array($value, $aliases, true)) {
                $aliases[] = $value;
            }
        }

        return array_values(array_unique($aliases));
    }

    private function normalizeDemoAliases(mixed $value): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn ($item): string => trim((string) $item),
            $value,
        )));
    }

    private function normalizeDemoLocalizedField(mixed $value, string $fallback = ''): string|array
    {
        if (is_array($value)) {
            $out = [];

            foreach ($value as $locale => $text) {
                $localeKey = trim((string) $locale);
                $normalizedText = trim((string) $text);

                if ($localeKey !== '' && $normalizedText !== '') {
                    $out[$localeKey] = $normalizedText;
                }
            }

            if ($out !== []) {
                return $out;
            }
        }

        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : $fallback;
    }

    private function resolveDemoLocalizedValue(mixed $value, ?string $locale = null, string $fallback = ''): string
    {
        if (is_array($value)) {
            $normalizedLocale = Localization::normalize($locale) ?? app()->getLocale();
            $fallbackLocale = Localization::defaultLocale();

            foreach ([$normalizedLocale, $fallbackLocale, 'uz', 'en', 'ru'] as $candidate) {
                $candidateKey = trim((string) $candidate);
                $candidateValue = trim((string) ($value[$candidateKey] ?? ''));

                if ($candidateKey !== '' && $candidateValue !== '') {
                    return $candidateValue;
                }
            }

            foreach ($value as $item) {
                $candidateValue = trim((string) $item);
                if ($candidateValue !== '') {
                    return $candidateValue;
                }
            }
        }

        $normalized = trim((string) $value);

        return $normalized !== '' ? $normalized : $fallback;
    }

    private function normalizeDemoQuestion(array $item): ?array
    {
        $question = trim((string) ($item['question'] ?? ''));
        $options = collect($item['options'] ?? [])
            ->map(fn ($option): string => trim((string) $option))
            ->filter(fn (string $option): bool => $option !== '')
            ->unique()
            ->values()
            ->all();

        if ($question === '' || count($options) < 2) {
            return null;
        }

        $answer = trim((string) ($item['answer'] ?? ''));
        if (! in_array($answer, $options, true)) {
            return null;
        }

        $payload = [
            'question' => $question,
            'h' => $this->hasher->fastHash($answer),
            'options' => $options,
        ];

        $imageUrl = trim((string) ($item['imageUrl'] ?? ''));
        if ($imageUrl !== '') {
            $payload['imageUrl'] = $imageUrl;
        }

        return $payload;
    }

    /**
     * Single source of truth for the mojibake punctuation repairs applied to
     * the demo JSON files.
     */
    private function normalizeDemoText(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        return str_replace(
            ['вЂ', 'вЂ', 'вЂњ', 'вЂќ', 'вЂ“', 'вЂ”'],
            ["'", "'", '"', '"', '-', '-'],
            $value,
        );
    }

    private function sanitizeDemoJson(mixed $value): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($item) => $this->sanitizeDemoJson($item), $value);
        }

        if (! is_string($value) || $value === '') {
            return $value;
        }

        $normalized = $this->normalizeDemoText($value);

        $fixed = $normalized;

        for ($attempt = 0; $attempt < 3; $attempt++) {
            if (! $this->looksLikeWindows1251Mojibake($fixed)) {
                break;
            }

            $candidate = @iconv('UTF-8', 'Windows-1251//IGNORE', $fixed);

            if (! is_string($candidate) || $candidate === '' || $candidate === $fixed) {
                break;
            }

            $fixed = $candidate;
        }

        if ($fixed !== $normalized && preg_match('/[А-Яа-яЁё]/u', $fixed) === 1) {
            return $fixed;
        }

        return $normalized;
    }

    private function looksLikeWindows1251Mojibake(string $value): bool
    {
        return preg_match('/[ЃЉЊЋЌЎЏђѓєѕіїјљњћќўџ]/u', $value) === 1;
    }
}
