<?php

/**
 * lang/ru/admin.php, lang/ru/seo.php, lang/de/seo.php and lang/es/seo.php were
 * all shipped as mojibake (UTF-8 read as CP1251 and re-saved), and the de/es
 * files additionally carried a BOM. These assertions keep any of that from
 * coming back unnoticed: broken bytes look like ordinary text in a diff.
 */
/**
 * Placeholders a locale may use that English does not, each verified against
 * the call site that supplies the value.
 */
const PLACEHOLDER_EXCEPTIONS = [];

/**
 * Groups a locale is allowed not to translate. The admin panel is staff-only and
 * ships in English/Uzbek by product decision, so ru/de/es have no file at all.
 */
const UNTRANSLATED_GROUPS = [
    'ru' => ['admin.php'],
    'de' => ['admin.php'],
    'es' => ['admin.php'],
];

const TRANSLATED_LOCALES = ['uz', 'ru', 'de', 'es'];

/**
 * English keys each locale file that merges over lang/en still inherits rather
 * than translates, measured on 2026-09-15. The parity assertion below sees an
 * inherited key as present, so this count is the only one that can grow.
 * Every key still counted here is a brand name, a format token or a word the
 * target language spells the same way.
 */
const INHERITED_ALLOWANCE = [
    'uz/materials.php' => 0,
    'uz/online-quiz.php' => 1,
    'ru/baraban.php' => 0,
    'ru/games.php' => 2,
    'ru/jeopardy.php' => 0,
    'ru/materials.php' => 0,
    'ru/online-game.php' => 0,
    'de/baraban.php' => 0,
    'de/games.php' => 6,
    'de/jeopardy.php' => 0,
    'de/materials.php' => 1,
    'de/online-game.php' => 0,
    'es/baraban.php' => 0,
    'es/games.php' => 2,
    'es/jeopardy.php' => 0,
    'es/materials.php' => 1,
    'es/online-game.php' => 0,
];

/**
 * Every PHP file under lang/, including nested vendor overrides — those render
 * to users too and were previously invisible to the encoding assertions.
 */
function langFiles(): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(base_path('lang'), FilesystemIterator::SKIP_DOTS),
    );

    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }

    sort($files);

    return $files;
}

function flattenLang(array $items, string $prefix = ''): array
{
    $flat = [];

    foreach ($items as $key => $value) {
        $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

        if (is_array($value)) {
            $flat += flattenLang($value, $path);

            continue;
        }

        $flat[$path] = $value;
    }

    return $flat;
}

/**
 * The distinct :placeholders a string interpolates, order-independent.
 */
function placeholderSet(string $value): array
{
    preg_match_all('/:[a-zA-Z_]+/', $value, $matches);

    $unique = array_unique($matches[0]);
    sort($unique);

    return $unique;
}

/**
 * A value is mojibake iff encoding it BACK to CP1251 succeeds and yields valid
 * UTF-8 containing real letters: that is the exact inverse of how the damage
 * was done, so only damaged text round-trips. Correct text fails the check
 * because its CP1251 bytes are not valid UTF-8.
 */
function looksLikeMojibake(string $value): bool
{
    if ($value === '' || ! preg_match('/[^\x00-\x7F]/', $value)) {
        return false;
    }

    $decoded = @iconv('UTF-8', 'CP1251', $value);

    if ($decoded === false || ! mb_check_encoding($decoded, 'UTF-8')) {
        return false;
    }

    return (bool) preg_match('/[\x{0400}-\x{04FF}\x{00C0}-\x{017F}]/u', $decoded);
}

it('ships no language file with a BOM or CRLF endings', function (): void {
    $offenders = [];

    foreach (langFiles() as $file) {
        $raw = (string) file_get_contents($file);
        $problems = [];

        // A BOM is emitted before the response body: these files are require()d.
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $problems[] = 'BOM';
        }

        if (str_contains($raw, "\r\n")) {
            $problems[] = 'CRLF';
        }

        if ($problems !== []) {
            $offenders[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file).': '.implode('+', $problems);
        }
    }

    expect($offenders)->toBe([]);
});

it('ships no mojibake in any language file', function (): void {
    $offenders = [];

    foreach (langFiles() as $file) {
        foreach (flattenLang(require $file) as $key => $value) {
            if (is_string($value) && looksLikeMojibake($value)) {
                $offenders[] = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file).' → '.$key;
            }
        }
    }

    expect($offenders)->toBe([]);
});

it('ships a translation file for every English group', function (string $locale): void {
    $absent = [];

    foreach (glob(base_path('lang/en/*.php')) ?: [] as $reference) {
        $group = basename($reference);

        if (in_array($group, UNTRANSLATED_GROUPS[$locale] ?? [], true)) {
            continue;
        }

        if (! is_file(base_path("lang/{$locale}/{$group}"))) {
            $absent[] = "{$locale}/{$group}";
        }
    }

    // A deleted file used to slip through: the parity check skipped it silently.
    expect($absent)->toBe([]);
})->with(TRANSLATED_LOCALES);

it('keeps a deliberately untranslated group out of the locale entirely', function (): void {
    // The exclusion list must describe reality, or it silently hides real gaps.
    $stale = [];

    foreach (UNTRANSLATED_GROUPS as $locale => $groups) {
        foreach ($groups as $group) {
            if (is_file(base_path("lang/{$locale}/{$group}"))) {
                $stale[] = "{$locale}/{$group} is translated but still listed as excluded";
            }
        }
    }

    expect($stale)->toBe([]);
});

it('keeps every non-primary locale in step with the English key set', function (string $locale): void {
    $missingKeys = [];
    $orphans = [];
    $addedPlaceholders = [];
    $droppedPlaceholders = [];

    foreach (glob(base_path('lang/en/*.php')) ?: [] as $reference) {
        $group = basename($reference);
        $translated = base_path("lang/{$locale}/{$group}");

        if (! is_file($translated)) {
            continue;
        }

        $en = flattenLang(require $reference);
        $target = flattenLang(require $translated);

        foreach (array_keys(array_diff_key($target, $en)) as $key) {
            $orphans[] = "{$locale}/{$group} → {$key}";
        }

        foreach ($en as $key => $value) {
            if (! array_key_exists($key, $target)) {
                $missingKeys[] = "{$locale}/{$group} → {$key}";

                continue;
            }

            $exceptions = PLACEHOLDER_EXCEPTIONS[$locale.'/'.$group.'/'.$key] ?? [];
            $english = placeholderSet((string) $value);
            $localized = placeholderSet((string) $target[$key]);

            // A placeholder English does not have is unsupplied and renders
            // literally as ":id" to the user.
            $added = array_diff($localized, $english, $exceptions);

            if ($added !== []) {
                $addedPlaceholders[] = "{$locale}/{$group} → {$key} adds ".implode(', ', $added);
            }

            // A placeholder English has but the translation drops silently loses
            // the value the caller passed — a name, a count, a date.
            $dropped = array_diff($english, $localized, $exceptions);

            if ($dropped !== []) {
                $droppedPlaceholders[] = "{$locale}/{$group} → {$key} drops ".implode(', ', $dropped);
            }
        }
    }

    // A key the English file does not define can never be reached.
    expect($orphans)->toBe([]);

    // A key English defines but the locale omits renders the raw key.
    expect($missingKeys)->toBe([]);

    expect($addedPlaceholders)->toBe([]);
    expect($droppedPlaceholders)->toBe([]);
})->with(TRANSLATED_LOCALES);

it('pins the English keys each merging locale file still inherits', function (): void {
    $measured = [];

    foreach (TRANSLATED_LOCALES as $locale) {
        foreach (glob(base_path("lang/{$locale}/*.php")) ?: [] as $translated) {
            $source = (string) file_get_contents($translated);

            if (! str_contains($source, "require __DIR__.'/../en/")) {
                continue;
            }

            $file = "{$locale}/".basename($translated);
            $stubbed = (string) preg_replace("~require __DIR__\.'/\.\./en/[a-z0-9_-]+\.php'~", '[]', $source, -1, $replacements);

            // A regex miss would evaluate the real merge and read as fully translated.
            expect($replacements)->toBe(1, "{$file} merges English in a form this test cannot stub");

            $own = flattenLang((array) eval('?>'.$stubbed));
            $en = flattenLang(require base_path('lang/en/'.basename($translated)));

            $measured[$file] = count(array_diff_key($en, $own));
        }
    }

    // A merging file without an allowance, or an allowance without a file, hides debt.
    expect(array_keys($measured))->toEqualCanonicalizing(array_keys(INHERITED_ALLOWANCE));

    $overflow = [];

    foreach ($measured as $file => $inherited) {
        if ($inherited > INHERITED_ALLOWANCE[$file]) {
            $overflow[] = "{$file} inherits {$inherited} English keys, allowance ".INHERITED_ALLOWANCE[$file];
        }
    }

    // A key added to lang/en without a translation in a merging file lands here.
    expect($overflow)->toBe([]);
});

/**
 * Every static translation key the application asks for, split by the helper used.
 * Dynamic keys (concatenation, variables) are skipped — they cannot be resolved here.
 *
 * @return array{plain: array<string, string>, choice: array<string, string>}
 */
function translationCallSites(): array
{
    $plain = [];
    $choice = [];

    foreach ([base_path('app'), base_path('resources')] as $root) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        );

        foreach ($iterator as $file) {
            if (! $file->isFile() || ! in_array($file->getExtension(), ['php', 'js'], true)) {
                continue;
            }

            $source = (string) file_get_contents($file->getPathname());
            $relative = str_replace(base_path().DIRECTORY_SEPARATOR, '', $file->getPathname());

            preg_match_all("/(?:__|trans|@lang)\(\s*'([a-z0-9_]+\.[a-z0-9_.-]*[a-z0-9_])'\s*[,)]/i", $source, $plainMatches);
            foreach ($plainMatches[1] as $key) {
                $plain[$key] ??= $relative;
            }

            preg_match_all("/trans_choice\(\s*'([a-z0-9_]+\.[a-z0-9_.-]*[a-z0-9_])'\s*,/i", $source, $choiceMatches);
            foreach ($choiceMatches[1] as $key) {
                $choice[$key] ??= $relative;
            }
        }
    }

    return ['plain' => array_diff_key($plain, $choice), 'choice' => $choice];
}

it('resolves every static translation key the application asks for', function (): void {
    $unresolved = [];

    foreach (translationCallSites() as $keys) {
        foreach ($keys as $key => $origin) {
            [$group] = explode('.', $key, 2);

            if (in_array($group, UNTRANSLATED_GROUPS, true) || ! is_file(base_path('lang/en/'.$group.'.php'))) {
                continue;
            }

            if (! Lang::has($key, 'en')) {
                $unresolved[] = "{$key} ({$origin})";
            }
        }
    }

    // A key no locale defines renders as the raw dot-path to the user.
    expect($unresolved)->toBe([]);
});

it('keeps plural forms and the helper that reads them in agreement', function (): void {
    $callSites = translationCallSites();
    $missingPlural = [];
    $leakedPlural = [];

    foreach (TRANSLATED_LOCALES + [0 => 'en'] as $locale) {
        foreach ($callSites['choice'] as $key => $origin) {
            [$group] = explode('.', $key, 2);

            if (! is_file(base_path("lang/{$locale}/{$group}.php")) || ! Lang::has($key, $locale)) {
                continue;
            }

            $value = Lang::get($key, [], $locale);

            // trans_choice on a single-segment string always returns that one form,
            // so "1 questions" ships to the user.
            if (is_string($value) && ! str_contains($value, '|')) {
                $missingPlural[] = "{$locale}/{$key} ({$origin})";
            }
        }

        foreach ($callSites['plain'] as $key => $origin) {
            [$group] = explode('.', $key, 2);

            if (! is_file(base_path("lang/{$locale}/{$group}.php")) || ! Lang::has($key, $locale)) {
                continue;
            }

            $value = Lang::get($key, [], $locale);

            // __() never selects a form, so the markers reach the page verbatim.
            if (is_string($value) && preg_match('/(\{\d+\}|\[\d+,)/', $value) === 1) {
                $leakedPlural[] = "{$locale}/{$key} ({$origin})";
            }
        }
    }

    expect($missingPlural)->toBe([]);
    expect($leakedPlural)->toBe([]);
});

it('keeps configured game and UI language labels readable', function (): void {
    $contentLanguages = require base_path('config/content_languages.php');
    $localization = require base_path('config/localization.php');
    $flags = app(\App\Services\Games\FlagGameDatasetService::class)->forLocale('ru');
    $kosovo = collect($flags)->firstWhere('code', 'xk');

    expect($contentLanguages['ru']['native'])->toBe('Русский')
        ->and($contentLanguages['es']['native'])->toBe('Español')
        ->and($localization['enabled']['ru']['native'])->toBe('Русский')
        ->and($localization['enabled']['es']['native'])->toBe('Español')
        ->and($kosovo['name'] ?? null)->toBe('Косово');
});
