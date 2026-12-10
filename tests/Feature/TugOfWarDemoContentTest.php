<?php

use App\Services\Games\GameContentService;
use App\Services\Games\Support\ContentHasher;

function demoVisibleWords(string $html): array
{
    $body = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
    $text = mb_strtolower(strip_tags($body));
    $words = preg_split('/[^\p{L}\p{N}\']+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

    return array_unique(array_filter($words, static fn (string $w): bool => mb_strlen($w) > 1));
}

it('renders the subject description and sample questions on a demo page', function (): void {
    $html = $this->get('/uz/games/tug-of-war/chemistry')->assertOk()->getContent();

    $demo = app(GameContentService::class)->tugOfWarDemo('chemistry', 'uz');
    $questions = app(GameContentService::class)->tugOfWarDemoQuestions('chemistry');

    expect($questions)->not->toBeEmpty()
        ->and($html)->toContain('demo-about')
        ->and($html)->toContain(e((string) $demo['description']))
        ->and($html)->toContain(e((string) $questions[0]['question']));
});

it('never prints the answer hash beside a rendered demo question', function (): void {
    $html = $this->get('/uz/games/tug-of-war/chemistry')->assertOk()->getContent();
    $questions = app(GameContentService::class)->tugOfWarDemoQuestions('chemistry');

    $section = mb_substr($html, (int) mb_strpos($html, 'demo-about'));
    $hash = $questions[0]['h'];

    expect(is_string($hash) ? $hash : $hash[0])->toBeString()
        ->and($section)->not->toContain(is_string($hash) ? $hash : $hash[0]);
});

it('makes two subject demos distinguishable to a crawler', function (): void {
    $first = demoVisibleWords($this->get('/uz/games/tug-of-war/chemistry')->assertOk()->getContent());
    $second = demoVisibleWords($this->get('/uz/games/tug-of-war/history')->assertOk()->getContent());

    $shared = count(array_intersect($first, $second));
    $union = count(array_unique(array_merge($first, $second)));
    $similarity = $union > 0 ? $shared / $union : 1.0;

    // Near-identical bodies are what put 553 legacy pages into "duplicate, Google
    // chose a different canonical"; the rendered questions are what separate them.
    expect(count(array_diff($first, $second)))->toBeGreaterThan(30)
        ->and($similarity)->toBeLessThan(0.75);
});

it('keeps the math demo working when it has no question list', function (): void {
    $html = $this->get('/uz/games/tug-of-war/math')->assertOk()->getContent();

    expect(app(GameContentService::class)->tugOfWarDemoQuestions('math'))->toBe([])
        ->and($html)->toContain('demo-about')
        ->and($html)->not->toContain('demo-about__list')
        ->and($html)->not->toContain('id="demoAboutMeta"');
});

it('keeps demo details available but collapsed until requested', function (): void {
    foreach (['math', 'chemistry'] as $slug) {
        $html = $this->get('/uz/games/tug-of-war/'.$slug)->assertOk()->getContent();
        $document = new DOMDocument;
        @$document->loadHTML($html);
        $xpath = new DOMXPath($document);
        $details = $xpath->query('//details[contains(concat(" ", normalize-space(@class), " "), " demo-about ")]')->item(0);

        expect($details)->not->toBeNull()
            ->and($details->hasAttribute('open'))->toBeFalse()
            ->and($xpath->query('./summary//*[@id="demoAboutTitle"]', $details)->length)->toBe(1)
            ->and($xpath->query('.//*[@id="demoAboutLead"]', $details)->length)->toBe(1);

        if ($slug === 'chemistry') {
            expect($xpath->query('.//*[@id="demoAboutMeta"]', $details)->length)->toBe(1)
                ->and($xpath->query('.//details[contains(@class, "demo-about__samples")]', $details)->length)->toBe(1);
        }
    }
});

it('carries the demo explainer in every supported locale', function (string $locale): void {
    $html = $this->get('/'.$locale.'/games/tug-of-war/chemistry')->assertOk()->getContent();

    expect($html)->toContain(e(trans('games.demo_about.samples', [], $locale)));
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('does not autoplay the hidden win videos', function (): void {
    $html = $this->get('/uz/games/tug-of-war/chemistry')->assertOk()->getContent();

    preg_match_all('/<video[^>]*id="(blueWinVideo|redWinVideo)"[^>]*>/', $html, $matches);

    expect($matches[0])->toHaveCount(2);

    foreach ($matches[0] as $tag) {
        // autoplay overrides preload="none", so the browser fetched both videos on
        // load; showWinVideo() already calls play() when a round ends.
        expect($tag)->not->toContain('autoplay')
            ->and($tag)->toContain('preload="none"');
    }
});

it('carries every demo title and description in all five locales', function (): void {
    $catalog = json_decode(
        (string) file_get_contents(resource_path('data/tug-of-war-demo/catalog.json')),
        true,
        512,
        JSON_THROW_ON_ERROR,
    );
    $missing = [];

    foreach ($catalog as $entry) {
        foreach (['title', 'description'] as $field) {
            foreach (['uz', 'ru', 'en', 'de', 'es'] as $locale) {
                if (trim((string) ($entry[$field][$locale] ?? '')) === '') {
                    $missing[] = $entry['slug'].'.'.$field.'.'.$locale;
                }
            }
        }
    }

    expect($catalog)->toHaveCount(12)
        ->and($missing)->toBe([]);
});

it('describes a demo in the page locale instead of falling back to uzbek', function (string $locale): void {
    $games = app(GameContentService::class);
    $uzbek = $games->tugOfWarDemo('chemistry', 'uz');
    $localized = $games->tugOfWarDemo('chemistry', $locale);

    expect($localized['description'])->not->toBe($uzbek['description'])
        ->and($localized['title'])->not->toBe($uzbek['title']);
})->with(['ru', 'en', 'de', 'es']);

it('lets every served demo question be answered by exactly one of its options', function (): void {
    $games = app(GameContentService::class);
    $hasher = app(ContentHasher::class);
    $broken = [];

    foreach ($games->tugOfWarDemoCatalog('uz') as $demo) {
        if ($demo['mode'] === 'math') {
            continue;
        }

        $questions = $games->tugOfWarDemoQuestions($demo['slug']);
        expect($questions)->toHaveCount(12);

        foreach ($questions as $index => $question) {
            $matches = array_filter(
                $question['options'],
                static fn (string $option): bool => $hasher->fastHash($option) === $question['h'],
            );

            if (count($matches) !== 1 || count($question['options']) < 4) {
                $broken[] = $demo['slug'].'#'.($index + 1);
            }
        }
    }

    expect($broken)->toBe([]);
});

it('stores every demo answer as one of its own options without mojibake', function (): void {
    $broken = [];

    foreach (glob(resource_path('data/tug-of-war-demo/questions/*.json')) ?: [] as $file) {
        $questions = json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);

        foreach ($questions as $index => $question) {
            $text = json_encode($question, JSON_UNESCAPED_UNICODE);
            $label = basename($file, '.json').'#'.($index + 1);

            if (array_key_exists('options', $question) && ! in_array($question['answer'] ?? null, $question['options'], true)) {
                $broken[] = $label.' answer';
            }

            if (preg_match('/В«|В»|в†|В°|Â|Ã|�/u', (string) $text) === 1) {
                $broken[] = $label.' mojibake';
            }
        }
    }

    expect($broken)->toBe([]);
});

it('labels the math demo card as generated instead of a fixed question count', function (): void {
    $games = app(GameContentService::class);
    $card = view('pages.games.partials.tug-demo-card', ['demo' => $games->tugOfWarDemo('math', 'uz')])->render();
    $quizCard = view('pages.games.partials.tug-demo-card', ['demo' => $games->tugOfWarDemo('chemistry', 'uz')])->render();

    expect($quizCard)->toContain(trans_choice('games.questions_count', 12, ['count' => 12], 'uz'))
        ->and($card)->toContain(e(trans('games.questions_generated', [], 'uz')))
        ->and($card)->not->toContain(trans_choice('games.questions_count', 12, ['count' => 12], 'uz'));
});
