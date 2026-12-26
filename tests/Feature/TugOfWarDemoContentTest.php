<?php

use App\Services\Games\GameContentService;
use App\Services\Games\Support\ContentHasher;
use App\Services\Games\TugOfWarDemoCatalog;

function demoVisibleWords(string $html): array
{
    $body = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
    $text = mb_strtolower(strip_tags($body));
    $words = preg_split('/[^\p{L}\p{N}\']+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

    return array_unique(array_filter($words, static fn (string $w): bool => mb_strlen($w) > 1));
}

function demoCatalogCall(string $method, mixed ...$arguments): mixed
{
    return (new ReflectionMethod(TugOfWarDemoCatalog::class, $method))
        ->invoke(app(TugOfWarDemoCatalog::class), ...$arguments);
}

function demoBankFile(string $file): array
{
    return json_decode((string) file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
}

it('renders the subject description and sample questions on a demo page', function (): void {
    $html = $this->get('/uz/games/tug-of-war/chemistry')->assertOk()->getContent();

    $demo = app(GameContentService::class)->tugOfWarDemo('chemistry', 'uz');
    $questions = app(GameContentService::class)->tugOfWarDemoSampleQuestions('chemistry', 'uz');

    expect($questions)->not->toBeEmpty()
        ->and($html)->toContain('demo-about')
        ->and($html)->toContain(e((string) $demo['description']))
        ->and($html)->toContain(e((string) $questions[0]['question']));
});

it('never prints the answer hash beside a rendered demo question', function (): void {
    $html = $this->get('/uz/games/tug-of-war/chemistry')->assertOk()->getContent();
    $questions = app(GameContentService::class)->tugOfWarDemoSampleQuestions('chemistry', 'uz');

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

it('shows ten math samples without giving the generator a question list', function (): void {
    $html = $this->get('/uz/games/tug-of-war/math')->assertOk()->getContent();
    $document = new DOMDocument;
    @$document->loadHTML('<?xml encoding="utf-8"?>'.$html);
    $xpath = new DOMXPath($document);
    $samples = [];

    foreach ($xpath->query('//details[@id="demoAboutSamplesBlock"]//li') as $item) {
        $samples[] = trim($item->textContent);
    }

    expect($samples)->toBe(array_column(require resource_path('data/tug-of-war-demo/tug-math-samples.php'), 'expression'))
        ->and($samples)->toHaveCount(10)
        ->and(app(GameContentService::class)->tugOfWarDemoSampleQuestions('math'))->toBe([])
        ->and(app(GameContentService::class)->tugOfWarDemoRoundQuestions('math'))->toBe([])
        ->and(app(GameContentService::class)->tugOfWarDemoSampleQuestions('no-such-demo'))->toBe([])
        ->and(app(GameContentService::class)->tugOfWarDemoRoundQuestions('no-such-demo'))->toBe([])
        ->and($html)->toContain('questionsUrl: null')
        ->and($html)->toContain(e(trans('games.demo_about.how_title', [], 'uz')))
        ->and($html)->toContain(e(trans('games.demo_about.how', [], 'uz')))
        ->and($html)->toContain(e(trans('games.demo_about.guest', [], 'uz')))
        ->and($html)->not->toContain('id="demoAboutMeta"');
});

it('writes every math sample with its right answer', function (): void {
    $samples = require resource_path('data/tug-of-war-demo/tug-math-samples.php');
    $operations = ['add' => '+', 'subtract' => '−', 'multiply' => '×', 'divide' => '÷'];
    $wrong = [];

    foreach ($samples as $sample) {
        $expression = $sample['expression'];

        if ($sample['operation'] === 'compare') {
            $correct = preg_match('/^(\d+) ([<>=]) (\d+)$/u', $expression, $parts) === 1
                && $parts[2] === ['<', '=', '>'][((int) $parts[1] <=> (int) $parts[3]) + 1];
        } else {
            $correct = preg_match('/^(\d+) (\S+) (\d+) = (\d+)$/u', $expression, $parts) === 1
                && $parts[2] === $operations[$sample['operation']]
                && (int) $parts[4] === match ($sample['operation']) {
                    'add' => (int) $parts[1] + (int) $parts[3],
                    'subtract' => (int) $parts[1] - (int) $parts[3],
                    'multiply' => (int) $parts[1] * (int) $parts[3],
                    'divide' => (int) $parts[1] % (int) $parts[3] === 0 ? intdiv((int) $parts[1], (int) $parts[3]) : null,
                };
        }

        if (! $correct) {
            $wrong[] = $expression;
        }
    }

    expect($wrong)->toBe([])
        ->and(array_count_values(array_column($samples, 'operation')))
        ->toBe(['add' => 2, 'subtract' => 2, 'multiply' => 2, 'divide' => 2, 'compare' => 2]);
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

it('lets every served demo question be answered by exactly one of its options', function (string $locale): void {
    $games = app(GameContentService::class);
    $hasher = app(ContentHasher::class);
    $broken = [];

    foreach ($games->tugOfWarDemoCatalog($locale) as $demo) {
        if ($demo['mode'] === 'math') {
            continue;
        }

        expect($games->tugOfWarDemoSampleQuestions($demo['slug'], $locale))->toHaveCount(12);

        foreach (demoCatalogCall('questionBank', $demo['slug'], $locale) as $index => $question) {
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
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('keeps every demo bank file large, unique, answerable and free of mojibake', function (): void {
    $directory = resource_path('data/tug-of-war-demo/questions');
    $files = [...glob($directory.'/*.json') ?: [], ...glob($directory.'/*/*.json') ?: []];
    $broken = [];

    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        $questions = demoBankFile($file);
        $name = str_replace($directory.'/', '', $file);

        if ($name !== 'matematika.json' && count($questions) < 20) {
            $broken[] = $name.' size';
        }

        if (! str_contains($name, '/') && preg_match('/[\x{2018}\x{2019}\x{02BB}]/u', (string) file_get_contents($file)) === 1) {
            $broken[] = $name.' curly apostrophe';
        }

        $texts = array_map(static function (array $question): string {
            $options = $question['options'] ?? [];
            sort($options);

            return trim((string) ($question['question'] ?? '')).'|'.implode('|', $options);
        }, $questions);

        if (count(array_unique($texts)) !== count($texts)) {
            $broken[] = $name.' duplicate';
        }

        foreach ($questions as $index => $question) {
            $label = $name.'#'.($index + 1);
            $options = array_map(static fn ($option): string => trim((string) $option), $question['options'] ?? []);

            if (count(array_keys($options, trim((string) ($question['answer'] ?? '')), true)) !== 1) {
                $broken[] = $label.' answer';
            }

            if (count(array_unique($options)) < 4) {
                $broken[] = $label.' options';
            }

            if (preg_match('/В«|В»|в†|В°|Â|Ã|�/u', (string) json_encode($question, JSON_UNESCAPED_UNICODE)) === 1) {
                $broken[] = $label.' mojibake';
            }
        }
    }

    expect($broken)->toBe([]);
});

it('ships a localized bank for every translated source and locale', function (): void {
    $missing = [];

    foreach (['en', 'ru', 'de', 'es'] as $locale) {
        foreach (['geografiya', 'informatika', 'fizika', 'biologiya', 'kimyo', 'tarix', 'adabiyot', 'turk-tili'] as $source) {
            $file = 'data/tug-of-war-demo/questions/'.$locale.'/'.$source.'.json';

            if (! is_file(resource_path($file))) {
                $missing[] = $file;
            }
        }
    }

    expect($missing)->toBe([]);
});

it('never serves an uzbek bank question outside the uzbek demo', function (string $locale): void {
    $uzbek = [];

    foreach (glob(resource_path('data/tug-of-war-demo/questions/*.json')) ?: [] as $file) {
        $foreignLanguageBank = in_array(basename($file, '.json'), ['rus-tili', 'ingliz-tili'], true);

        foreach (demoBankFile($file) as $question) {
            if (! $foreignLanguageBank || ($question['locales'] ?? null) === ['uz']) {
                $uzbek[trim((string) $question['question'])] = true;
            }
        }
    }

    $leaked = [];

    foreach (app(GameContentService::class)->tugOfWarDemoCatalog($locale) as $demo) {
        if ($demo['slug'] === 'uz') {
            continue;
        }

        foreach (demoCatalogCall('questionBank', $demo['slug'], $locale) as $question) {
            if (isset($uzbek[$question['question']])) {
                $leaked[$demo['slug']] = ($leaked[$demo['slug']] ?? 0) + 1;
            }
        }
    }

    expect($leaked)->toBe([]);
})->with(['en', 'ru', 'de', 'es']);

it('writes every localized bank in the language of its folder', function (string $locale): void {
    $functionWords = [
        'uz' => ['qaysi', 'nima', 'qanday', 'uchun', 'emas', 'bilan', 'kim', 'necha', 'qancha', 'nechta'],
        'en' => ['the', 'which', 'what', 'is', 'of', 'who', 'does', 'how'],
        'ru' => ['какой', 'как', 'что', 'кто', 'какая', 'какое', 'из', 'в', 'на'],
        'de' => ['der', 'die', 'das', 'welche', 'welches', 'was', 'wer', 'ist', 'wie', 'ein'],
        'es' => ['el', 'la', 'qué', 'cuál', 'es', 'de', 'los', 'quién', 'una'],
    ];
    $broken = [];

    foreach (glob(resource_path('data/tug-of-war-demo/questions/'.$locale.'/*.json')) ?: [] as $file) {
        $questions = demoBankFile($file);
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower(implode(' ', array_column($questions, 'question'))), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $score = array_map(static fn (array $list): int => count(array_intersect($words, $list)), $functionWords);

        if (array_search(max($score), $score, true) !== $locale) {
            $broken[] = basename($file).' language';
        }

        foreach ($questions as $index => $question) {
            $text = mb_strtolower(implode(' ', [$question['question'], ...$question['options']]));

            if (preg_match('/\b(?:'.implode('|', $functionWords['uz']).')\b/u', $text) === 1) {
                $broken[] = basename($file).'#'.($index + 1).' uzbek';
            }

            if ($locale === 'ru' && preg_match('/\p{Cyrillic}/u', $question['question']) !== 1) {
                $broken[] = basename($file).'#'.($index + 1).' script';
            }
        }
    }

    expect($broken)->toBe([]);
})->with(['en', 'ru', 'de', 'es']);

it('serves a question restricted to uzbek only on uzbek pages', function (): void {
    $restricted = [];

    foreach (demoBankFile(resource_path('data/tug-of-war-demo/questions/ingliz-tili.json')) as $question) {
        if (($question['locales'] ?? null) === ['uz']) {
            $restricted[] = trim((string) $question['question']);
        }
    }

    $served = fn (string $locale): array => array_column(demoCatalogCall('questionBank', 'en', $locale), 'question');

    expect($restricted)->not->toBeEmpty()
        ->and(array_diff($restricted, $served('uz')))->toBe([]);

    foreach (['en', 'ru', 'de', 'es'] as $locale) {
        expect(array_intersect($restricted, $served($locale)))->toBe([], $locale);
    }
});

it('draws a fresh round from the bank of the page locale and keeps the page sample stable', function (string $locale): void {
    $source = $locale === 'uz' ? 'geografiya' : $locale.'/geografiya';
    $bank = array_column(demoBankFile(resource_path('data/tug-of-war-demo/questions/'.$source.'.json')), 'question');
    $hasher = app(ContentHasher::class);
    $seen = [];

    for ($draw = 0; $draw < 20; $draw++) {
        $questions = $this->getJson('/'.$locale.'/games/tug-of-war/geography/questions')->assertOk()->json();

        expect($questions)->toHaveCount(12)
            ->and(array_diff(array_column($questions, 'question'), $bank))->toBe([]);

        foreach ($questions as $question) {
            $matches = array_filter(
                $question['options'],
                static fn (string $option): bool => $hasher->fastHash($option) === $question['h'],
            );

            expect($matches)->toHaveCount(1)
                ->and(count($question['options']))->toBeGreaterThanOrEqual(4);

            $seen[$question['question']] = true;
        }
    }

    expect(count($seen))->toBeGreaterThan(12);

    $sample = function () use ($locale): string {
        $html = $this->get('/'.$locale.'/games/tug-of-war/geography')->assertOk()->getContent();
        preg_match('/<ol class="demo-about__list"[^>]*>.*?<\/ol>/s', $html, $matches);

        return (string) ($matches[0] ?? '');
    };

    $first = $sample();

    expect($first)->toContain(e($bank[0]))
        ->and($sample())->toBe($first);
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('asks only subject demo pages for a fresh draw each round', function (): void {
    expect($this->get('/uz/games/tug-of-war/geography')->assertOk()->getContent())
        ->toContain('freshQuestionsEachRound: true')
        ->toContain('demoSlug: "geography"')
        ->and($this->get('/uz/games/tug-of-war/math')->assertOk()->getContent())
        ->toContain('freshQuestionsEachRound: false');
});

it('keeps the option zero and turkish letters in a demo question', function (): void {
    $question = demoCatalogCall('normalizeDemoQuestion', ['question' => '1 - 1', 'answer' => '0', 'options' => ['0', '1', '2', '', '3']]);

    expect($question['options'] ?? null)->toBe(['0', '1', '2', '3'])
        ->and(demoCatalogCall('sanitizeDemoJson', ['kâğıt', 'Âşık']))->toBe(['kâğıt', 'Âşık']);
});

it('labels a demo with the language of the bank served on the page', function (string $locale, string $slug, string $language, string $name): void {
    $html = $this->get('/'.$locale.'/games/tug-of-war/'.$slug)->assertOk()->getContent();
    $demo = app(GameContentService::class)->tugOfWarDemo($slug, $locale);
    $card = view('pages.games.partials.tug-demo-card', ['demo' => $demo])->render();

    preg_match('/__TUG_DEMO_I18N__ = (.*);\R/', $html, $matches);
    preg_match('/JSON\.parse\(\'(.*)\'\)/s', (string) ($matches[1] ?? ''), $parsed);
    $dictionaries = isset($parsed[1])
        ? json_decode((string) json_decode('"'.$parsed[1].'"'), true, 512, JSON_THROW_ON_ERROR)
        : json_decode((string) ($matches[1] ?? ''), true, 512, JSON_THROW_ON_ERROR);

    expect($demo['language'])->toBe($language)
        ->and($html)->toContain(e(trans('games.demo_about.meta', ['count' => 12, 'language' => $name], $locale)))
        ->and($card)->toMatch('/>\s*'.$language.'\s*<\/span>/')
        ->and($html)->toContain('questionLang: "'.strtolower($language).'"')
        ->toContain('<ol class="demo-about__list" lang="'.strtolower($language).'">');

    foreach ($dictionaries as $dictionaryLocale => $dictionary) {
        expect($dictionary['demoAboutMeta'])
            ->toBe(trans('games.demo_about.meta', ['count' => 12, 'language' => $name], $dictionaryLocale));
    }
})->with([
    ['uz', 'geography', 'UZ', "O'zbekcha"],
    ['en', 'geography', 'EN', 'English'],
    ['de', 'geography', 'DE', 'Deutsch'],
    ['es', 'geography', 'ES', 'Español'],
    ['uz', 'ru', 'RU', 'Русский'],
    ['en', 'uz', 'UZ', "O'zbekcha"],
]);

it('keeps the committed demo banks in step with the official sets', function (): void {
    exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg(base_path('scripts/build-demo-question-banks.php')).' --check 2>&1', $output, $status);

    expect($status)->toBe(0, implode("\n", $output));
});

it('labels the math demo card as generated instead of a fixed question count', function (): void {
    $games = app(GameContentService::class);
    $card = view('pages.games.partials.tug-demo-card', ['demo' => $games->tugOfWarDemo('math', 'uz')])->render();
    $quizCard = view('pages.games.partials.tug-demo-card', ['demo' => $games->tugOfWarDemo('chemistry', 'uz')])->render();

    expect($quizCard)->toContain(trans_choice('games.questions_count', 12, ['count' => 12], 'uz'))
        ->and($card)->toContain(e(trans('games.questions_generated', [], 'uz')))
        ->and($card)->not->toContain(trans_choice('games.questions_count', 12, ['count' => 12], 'uz'));
});
