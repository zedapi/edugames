<?php

namespace App\Services\Admin;

use App\Support\TextEncoding;
use Composer\CaBundle\CaBundle;
use DOMDocument;
use DOMNode;
use DOMText;
use DOMXPath;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

class AdminTranslationAutofillService
{
    /**
     * @var array<string, string>
     */
    private array $requestCache = [];

    public function hasSourceContent(array $translations, string $sourceLocale, array $fieldTypes): bool
    {
        $source = $translations[$sourceLocale] ?? null;

        if (! is_array($source)) {
            return false;
        }

        foreach (array_keys($fieldTypes) as $field) {
            $value = $this->normalizeFieldValue($source[$field] ?? null);

            if ($value !== '' && trim(strip_tags($value)) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $translations
     * @param  array<int, string>  $targetLocales
     * @param  array<string, 'text'|'html'>  $fieldTypes
     * @return array{translations: array<string, mixed>, translated_locales: array<int, string>, errors: array<string, array<int, string>>}
     */
    public function autofill(
        array $translations,
        string $sourceLocale,
        array $targetLocales,
        array $fieldTypes,
        bool $overwriteExisting = false,
    ): array {
        $source = $translations[$sourceLocale] ?? [];

        if (! is_array($source)) {
            $source = [];
        }

        $translatedLocales = [];
        $errors = [];

        foreach ($targetLocales as $locale) {
            $locale = strtolower(trim($locale));

            if ($locale === '' || $locale === $sourceLocale) {
                continue;
            }

            $row = $translations[$locale] ?? [];

            if (! is_array($row)) {
                $row = [];
            }

            $rowChanged = false;

            foreach ($fieldTypes as $field => $type) {
                $sourceValue = $this->normalizeFieldValue($source[$field] ?? null);

                if ($sourceValue === '') {
                    continue;
                }

                $existingValue = $this->normalizeFieldValue($row[$field] ?? null);

                if ($existingValue !== '' && (! $overwriteExisting)) {
                    continue;
                }

                try {
                    $translated = $type === 'html'
                        ? $this->translateHtml($sourceValue, $locale, $sourceLocale)
                        : $this->translateText($sourceValue, $locale, $sourceLocale);
                } catch (Throwable) {
                    $errors[$locale][] = $field;

                    continue;
                }

                if ($translated === '') {
                    continue;
                }

                $row[$field] = $translated;
                $rowChanged = true;
            }

            if ($rowChanged) {
                $translations[$locale] = array_merge(
                    is_array($translations[$locale] ?? null) ? $translations[$locale] : [],
                    $row,
                );
                $translatedLocales[] = $locale;
            }
        }

        return [
            'translations' => $translations,
            'translated_locales' => array_values(array_unique($translatedLocales)),
            'errors' => $errors,
        ];
    }

    private function translateHtml(string $html, string $to, string $from): string
    {
        if (trim(strip_tags($html)) === '') {
            return $html;
        }

        if (strip_tags($html) === $html) {
            return $this->translateText($html, $to, $from);
        }

        $dom = new DOMDocument('1.0', 'UTF-8');
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadHTML(
            '<?xml encoding="utf-8" ?><div id="translation-root">'.$html.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD,
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return $html;
        }

        $xpath = new DOMXPath($dom);
        $root = $xpath->query('//*[@id="translation-root"]')->item(0);

        if (! $root instanceof DOMNode) {
            return $html;
        }

        foreach ($xpath->query('.//text()', $root) ?: [] as $textNode) {
            if (! $textNode instanceof DOMText) {
                continue;
            }

            if (! $this->shouldTranslateNode($textNode)) {
                continue;
            }

            $original = (string) $textNode->nodeValue;
            $trimmed = trim($original);

            if ($trimmed === '') {
                continue;
            }

            $leading = preg_match('/^\s+/u', $original, $matches) ? $matches[0] : '';
            $trailing = preg_match('/\s+$/u', $original, $matches) ? $matches[0] : '';
            $translated = $this->translateText($trimmed, $to, $from);

            $textNode->nodeValue = $leading.$translated.$trailing;
        }

        return $this->innerHtml($root);
    }

    private function translateText(string $text, string $to, string $from): string
    {
        $text = $this->normalizeFieldValue($text);

        if ($text === '') {
            return '';
        }

        if ($to === $from) {
            return $text;
        }

        $cacheKey = $from.'|'.$to.'|'.$text;

        if (array_key_exists($cacheKey, $this->requestCache)) {
            return $this->requestCache[$cacheKey];
        }

        $response = Http::acceptJson()
            ->asForm()
            ->withOptions($this->httpOptions())
            ->connectTimeout(max(1, (int) config('edugames.admin_translation.connect_timeout', 3)))
            ->timeout(max(3, (int) config('edugames.admin_translation.timeout', 12)))
            ->retry(2, 200, null, false)
            ->post($this->endpoint(), [
                'text' => $text,
                'to' => $to,
                'from' => $from,
            ]);

        if (! $response->ok()) {
            throw new RuntimeException('translation api request failed');
        }

        $payload = $response->json();

        if (! is_array($payload) || ($payload['ok'] ?? false) !== true) {
            throw new RuntimeException('translation api returned invalid payload');
        }

        $translated = TextEncoding::normalize(data_get($payload, 'result.text')) ?? '';
        $translated = trim($translated);

        if ($translated === '') {
            throw new RuntimeException('translation api returned empty text');
        }

        return $this->requestCache[$cacheKey] = $translated;
    }

    private function endpoint(): string
    {
        if (! (bool) config('edugames.admin_translation.enabled', true)) {
            throw new RuntimeException('admin translation is disabled');
        }

        $url = trim((string) config('edugames.admin_translation.url'));

        if ($url === '') {
            throw new RuntimeException('admin translation url is not configured');
        }

        return $url;
    }

    /**
     * @return array<string, mixed>
     */
    private function httpOptions(): array
    {
        $caBundle = CaBundle::getSystemCaRootBundlePath();

        return $caBundle !== ''
            ? ['verify' => $caBundle]
            : [];
    }

    private function shouldTranslateNode(DOMText $node): bool
    {
        $value = trim((string) $node->nodeValue);

        if ($value === '') {
            return false;
        }

        $parent = $node->parentNode;

        while ($parent instanceof DOMNode) {
            $name = strtolower((string) $parent->nodeName);

            if (in_array($name, ['code', 'pre', 'script', 'style'], true)) {
                return false;
            }

            $parent = $parent->parentNode;
        }

        return true;
    }

    private function innerHtml(DOMNode $root): string
    {
        $html = '';

        foreach ($root->childNodes as $child) {
            $html .= $root->ownerDocument?->saveHTML($child) ?? '';
        }

        return $html;
    }

    private function normalizeFieldValue(mixed $value): string
    {
        if (! is_string($value)) {
            return '';
        }

        return trim(TextEncoding::normalize($value) ?? $value);
    }
}
