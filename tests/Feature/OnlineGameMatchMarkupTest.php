<?php

use Illuminate\Support\Arr;

const MATCH_LOCALES = ['uz', 'ru', 'en', 'de', 'es'];

function matchMarkup(string $locale, string $part = 'match', string $screen = 'room'): string
{
    app()->setLocale($locale);

    return str_replace(rtrim(url('/'), '/').'/', '/', view("pages.games.online.partials.{$part}", ['screen' => $screen])->render());
}

function matchNodes(string $html, string $query): DOMNodeList
{
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="utf-8">'.$html);
    libxml_clear_errors();

    return (new DOMXPath($document))->query($query);
}

function matchFixture(): array
{
    $fixture = [
        'cookie' => view('partials.cookie-consent', ['cspNonce' => ''])->render(),
        'notes' => view('pages.games.online.partials.messages')->render(),
    ];

    foreach (MATCH_LOCALES as $locale) {
        $fixture['match'][$locale] = matchMarkup($locale);
        $fixture['watch'][$locale] = matchMarkup($locale, screen: 'watch');
        $fixture['result'][$locale] = matchMarkup($locale, 'result');
        $fixture['messages'][$locale] = [
            'screens' => collect(['match', 'result', 'watch', 'settings'])
                ->mapWithKeys(fn (string $screen): array => [$screen => __("online-game.screens.{$screen}", [], $locale)])
                ->all(),
            'reasons' => __('online-game.reasons', [], $locale),
            'errors' => __('online-game.errors', [], $locale),
        ];
    }

    return $fixture;
}

beforeEach(function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');
});

it('marks every part the broadcast shows or hides', function (): void {
    $html = matchMarkup('uz');

    foreach (['bar', 'clock', 'arena', 'scores', 'question', 'answers'] as $part) {
        expect(matchNodes($html, "//*[@data-part='{$part}']")->length)->toBe(1, $part);
    }

    expect(matchNodes($html, "//header//button[not(ancestor-or-self::*[@data-part='private'])]")->length)->toBe(0)
        ->and(matchNodes($html, "//*[@data-part='answers']//button[@data-answer]")->length)->toBe(4)
        ->and(matchNodes($html, '//*[@data-side]//i[@data-step]')->length)->toBe(12);
});

it('gives every control and region of the match a name in the language of the page', function (string $locale): void {
    $html = matchMarkup($locale).matchMarkup($locale, screen: 'watch').matchMarkup($locale, 'result');

    expect($html)->not->toContain('online-game.screens');

    foreach (matchNodes($html, '//*[@data-t-label]') as $node) {
        $key = 'online-game.'.$node->getAttribute('data-t-label');

        expect($node->getAttribute('aria-label'))->toBe(__($key, [], $locale))->not->toBe($key);
    }

    foreach (matchNodes($html, '//*[@data-t]') as $node) {
        $key = 'online-game.'.$node->getAttribute('data-t');

        expect($node->textContent)->toBe(__($key, [], $locale))->not->toBe($key);
    }

    foreach (matchNodes($html, '//header//button') as $button) {
        expect($button->getAttribute('aria-label') ?: trim($button->textContent))->not->toBe('');
    }
})->with(MATCH_LOCALES);

it('gives a viewer fields to read instead of buttons, and one named choice whose questions he sees', function (): void {
    $html = matchMarkup('uz', screen: 'watch');

    expect(matchNodes($html, "//*[@data-part='answers']//*[@data-answer]")->length)->toBe(4)
        ->and(matchNodes($html, "//*[@data-part='answers']//button")->length)->toBe(0)
        ->and(matchNodes($html, "//header//input[@type='radio'][@data-follow]")->length)->toBe(3)
        ->and(matchNodes($html, "//header//*[@role='radiogroup'][@aria-labelledby='ogFollow'][@data-part='private']")->length)->toBe(1)
        ->and(matchNodes($html, '//*[@data-turn]')->length)->toBe(1)
        ->and(matchNodes($html, '//*[@aria-keyshortcuts] | //*[@data-spent] | //*[@data-sending]')->length)->toBe(0)
        ->and(matchNodes(matchMarkup('uz'), '//button[@data-answer][@aria-keyshortcuts]')->length)->toBe(4)
        ->and(matchNodes(matchMarkup('uz'), '//*[@data-follow] | //*[@data-turn] | //*[@data-viewer]')->length)->toBe(0);
});

it('has the same texts and the same places for names in five languages', function (): void {
    $texts = collect(MATCH_LOCALES)->mapWithKeys(fn (string $locale): array => [$locale => collect(['match', 'result', 'watch', 'settings'])
        ->flatMap(fn (string $screen): array => Arr::prependKeysWith(__("online-game.screens.{$screen}", [], $locale), "{$screen}."))
        ->all()]);
    $places = static fn (string $text): array => collect(preg_match_all('/:[a-z]+/', $text, $found) ? $found[0] : [])->unique()->sort()->values()->all();

    foreach ($texts as $locale => $lines) {
        expect(array_keys($lines))->toBe(array_keys($texts['uz']), $locale);

        foreach ($lines as $key => $line) {
            expect($line)->not->toBe('')
                ->and(str_contains($line, '!'))->toBe($key === 'result.won', "{$locale}.{$key}")
                ->and($places($line))->toBe($places($texts['uz'][$key]), "{$locale}.{$key}");
        }
    }
});

it('keeps the markup of the browser harness equal to the views', function (): void {
    $path = base_path('tests/browser/support/online-tug-match.fixture.json');
    $current = json_encode(matchFixture(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n";

    if (getenv('UPDATE_MATCH_FIXTURE') === '1') {
        file_put_contents($path, $current);
    }

    expect(file_get_contents($path))->toBe($current);
});
