<?php

namespace App\Services\Legal;

use App\Support\LegalDocuments;
use App\Support\Localization;
use Illuminate\Support\Facades\Lang;
use RuntimeException;

class LegalDocumentRenderer
{
    /**
     * The published text of one document in every enabled locale, keyed by locale and sorted,
     * so the hash of the snapshot depends on the text and never on the order the locales
     * happen to sit in `config/localization.php`.
     *
     * @return array<string, array<string, mixed>>
     */
    public function renderAllLocales(string $document): array
    {
        $rendered = [];

        foreach (Localization::enabledLocales() as $locale) {
            $rendered[(string) $locale] = $this->render($document, (string) $locale);
        }

        if ($rendered === []) {
            throw new RuntimeException('No locales are enabled, so there is no published text to snapshot.');
        }

        ksort($rendered);

        return $rendered;
    }

    /**
     * @return array{title: string, description: string, sections: array<int, array{title: string, body: string, items: array<int, string>}>}
     */
    public function render(string $document, string $locale): array
    {
        $page = Lang::get('legal.pages.'.$document, [], $locale, false);

        if (! is_array($page)) {
            throw new RuntimeException(sprintf('The %s document has no published text in %s.', $document, $locale));
        }

        $placeholders = LegalDocuments::placeholders($locale);

        $title = $this->substitute($page['title'] ?? '', $placeholders);
        $sections = [];

        foreach (is_array($page['sections'] ?? null) ? $page['sections'] : [] as $section) {
            if (! is_array($section)) {
                continue;
            }

            $items = [];

            foreach (is_array($section['items'] ?? null) ? $section['items'] : [] as $item) {
                $items[] = $this->substitute($item, $placeholders);
            }

            $sections[] = [
                'title' => $this->substitute($section['title'] ?? '', $placeholders),
                'body' => $this->substitute($section['body'] ?? '', $placeholders),
                'items' => $items,
            ];
        }

        // An untranslated or half-translated document must not be archived as the text the
        // subject accepted: an empty snapshot is evidence of nothing.
        if ($title === '' || $sections === []) {
            throw new RuntimeException(sprintf('The %s document has no published text in %s.', $document, $locale));
        }

        return [
            'title' => $title,
            'description' => $this->substitute($page['description'] ?? '', $placeholders),
            'sections' => $sections,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $content
     */
    public function hash(array $content): string
    {
        return hash('sha256', $this->canonical($content));
    }

    /**
     * @param  array<string, array<string, mixed>>  $content
     */
    public function canonical(array $content): string
    {
        return (string) json_encode(
            $this->sortDeep($content),
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    /**
     * MySQL stores a `json` column normalized and hands the keys back in its own order, so a digest
     * over insertion order cannot be recomputed from the archived row — the seal would verify only
     * against the locale files, the mutable source the archive exists to outlive. Sorting every
     * object's keys makes the digest reproducible from the snapshot on any driver. List order is
     * meaning here (sections and items are sequenced), so only string-keyed maps are sorted.
     */
    private function sortDeep(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(fn (mixed $item): mixed => $this->sortDeep($item), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * @param  array<string, string>  $placeholders
     */
    private function substitute(mixed $value, array $placeholders): string
    {
        $text = strtr(is_string($value) ? $value : '', $placeholders);

        // A token the map does not define renders literally to the reader, and archiving it
        // would freeze the defect into the evidence.
        foreach (array_keys($placeholders) as $token) {
            if (str_contains($text, $token)) {
                throw new RuntimeException(sprintf('The published text still carries the %s placeholder.', $token));
            }
        }

        return $text;
    }
}
