<?php

declare(strict_types=1);

/**
 * AI presentation API.
 *
 * The file is intentionally framework-free so it can be mounted behind
 * edugames.uz later without coupling the deck engine to Laravel. The browser
 * only receives the normalized deck; the OpenAI key never leaves this process.
 */
const DECK_THEMES = [
    'chalkboard' => "Bo'r doska",
    'notebook' => 'Daftar',
    'kids' => "Boshlang'ich sinf",
    'periodic' => 'Mendeleyev jadvali',
    'microscope' => 'Mikroskop',
    'oscillo' => 'Ossillograf',
    'euclid' => 'Evklid',
    'herbarium' => 'Gerbariy',
    'clinic' => 'Tibbiyot',
    'sport' => 'Sport',
    'bauhaus' => 'Bauhaus',
    'paper' => "Qog'oz",
];

const DECK_LAYOUTS = [
    'title', 'goals', 'definition', 'formula', 'cards', 'steps', 'two-col',
    'timeline', 'table', 'fact', 'bullets', 'quiz', 'summary', 'closing',
];

final class DeckValidationException extends RuntimeException {}
final class DeckUpstreamException extends RuntimeException {}

function deck_env(string $key, ?string $default = null): ?string
{
    $value = getenv($key);

    if (($value === false || trim($value) === '') && isset($_ENV[$key])) {
        $value = $_ENV[$key];
    }

    if (($value === false || trim((string) $value) === '') && function_exists('config')) {
        $value = match ($key) {
            'OPENAI_API_KEY' => config('edugames.openai.topic_key'),
            'OPENAI_MODEL' => config('edugames.openai.model'),
            'OPENAI_HTTP_VERIFY' => config('edugames.openai.http_verify'),
            'OPENAI_CA_BUNDLE' => config('edugames.openai.ca_bundle'),
            default => null,
        };
    }

    if ($value === false || trim((string) $value) === '') {
        return $default;
    }

    return trim((string) $value);
}

function deck_clean_text(mixed $value, int $max = 500): string
{
    if (! is_string($value) && ! is_numeric($value)) {
        return '';
    }

    $text = strip_tags((string) $value);
    $text = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $text) ?? '';
    $text = preg_replace('/\s+/u', ' ', trim($text)) ?? trim($text);

    return function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
}

function deck_text_list(mixed $value, int $maxItems, int $maxLength = 260): array
{
    if (! is_array($value)) {
        return [];
    }

    $items = [];
    foreach ($value as $item) {
        $text = deck_clean_text($item, $maxLength);
        if ($text !== '') {
            $items[] = $text;
        }
        if (count($items) >= $maxItems) {
            break;
        }
    }

    return array_values($items);
}

function deck_text(mixed $value, int $max = 500): ?string
{
    $text = deck_clean_text($value, $max);

    return $text === '' ? null : $text;
}

function deck_required_text(array $slide, string $key, int $max = 500): string
{
    $value = deck_text($slide[$key] ?? null, $max);
    if ($value === null) {
        throw new DeckValidationException("$key is required");
    }

    return $value;
}

function deck_object(mixed $value): array
{
    return is_array($value) ? $value : [];
}

function deck_normalize_request(array $input): array
{
    $topic = deck_text($input['topic'] ?? null, 200);
    if ($topic === null) {
        throw new DeckValidationException('topic is required');
    }

    $level = deck_clean_text($input['level'] ?? 'school', 20);
    $lang = deck_clean_text($input['lang'] ?? 'uz', 8);
    $requestedTheme = deck_clean_text($input['theme'] ?? 'chalkboard', 40);
    $images = max(0, min(10, (int) ($input['images'] ?? 0)));
    $slideCount = max(8, min(20, (int) ($input['slide_count'] ?? 15)));

    if (! in_array($level, ['school', 'college', 'university'], true)) {
        throw new DeckValidationException('level must be school, college, or university');
    }
    if (! in_array($lang, ['uz', 'ru', 'en', 'kg'], true)) {
        throw new DeckValidationException('lang must be uz, ru, en, or kg');
    }

    return [
        'topic' => $topic,
        'subject' => deck_text($input['subject'] ?? null, 100) ?? '',
        'grade' => deck_text($input['grade'] ?? null, 80) ?? '',
        'level' => $level,
        'lang' => $lang,
        'brief' => deck_text($input['brief'] ?? null, 600) ?? '',
        'theme_requested' => $requestedTheme,
        'theme' => array_key_exists($requestedTheme, DECK_THEMES) ? $requestedTheme : 'chalkboard',
        'images' => $images,
        'slide_count' => $slideCount,
    ];
}

function deck_layout_guide(): string
{
    return <<<'GUIDE'
Return exactly one JSON object: {"slides":[...]}.
Every slide must have a layout from this catalogue and only content/structure, never HTML, CSS, image URLs, or design instructions.
Required shape examples:
title: {"layout":"title","kicker":"...","title":"...","subtitle":"...","note":"..."}
goals: {"layout":"goals","kicker":"...","title":"...","items":["...","...","...","..."]}
definition: {"layout":"definition","kicker":"...","title":"...","term":"...","definition":"...","examples":["...","...","..."]}
formula: {"layout":"formula","kicker":"...","title":"...","formula":"...","caption":"...","legend":[{"symbol":"...","meaning":"..."}]}
cards: {"layout":"cards","kicker":"...","title":"...","lead":"...","cards":[{"icon":"☀️","heading":"...","text":"..."},{"icon":"💧","heading":"...","text":"..."},{"icon":"🧪","heading":"...","text":"..."}]}
steps: {"layout":"steps","kicker":"...","title":"...","steps":["...","...","..."],"task":"...","result":"..."}
two-col: {"layout":"two-col","kicker":"...","title":"...","lead":"...","left":{"heading":"...","items":["..."],"text":"..."},"right":{"heading":"...","items":["..."],"text":"..."}}
timeline: {"layout":"timeline","kicker":"...","title":"...","events":[{"date":"...","text":"..."},{"date":"...","text":"..."},{"date":"...","text":"..."},{"date":"...","text":"..."}]}
table: {"layout":"table","kicker":"...","title":"...","lead":"...","columns":["...","..."],"rows":[["...","..."],["...","..."]],"note":"..."}
fact: {"layout":"fact","kicker":"...","title":"...","value":"≈21 %","label":"...","text":"..."}
bullets: {"layout":"bullets","kicker":"...","title":"...","lead":"...","items":["...","...","...","..."]}
quiz: {"layout":"quiz","kicker":"...","title":"...","questions":[{"question":"...","options":["birinchi variant jumlasi","ikkinchi variant jumlasi","uchinchi variant jumlasi","to'rtinchi variant jumlasi"],"answer":"ikkinchi variant jumlasi","explanation":"..."},{"question":"...","options":null,"answer":"...","explanation":"..."}]}
`answer` must repeat one option word for word. Never answer with a letter.
summary: {"layout":"summary","kicker":"...","title":"...","points":["...","...","...","...","..."]}
closing: {"layout":"closing","title":"...","subtitle":"...","homework":["...","..."]}

Rules:
- Return the exact requested slide count. Slide 1 is title, the last slide is closing.
- Short classroom-ready text: one sentence per bullet, at least 2 and normally 3–6 list items.
- Use only verified facts; omit uncertain dates, names, numbers, and formulas.
- Write in the requested language, in its normal alphabet only. Uzbek is Latin with ASCII apostrophes: o'simliklar, g'oya, bo'ladi, ta'rif. Never use Chinese, Japanese, Korean, or Cyrillic in Uzbek or English. Never leave a cut-off word such as Olar.
- Quiz options must be plausible answers from the same school subject. Never use unrelated objects.
- Inline markup allowed only: **bold**, ==highlight==, CO_{2}, x^{2}.
- No HTML, links, citations, markdown lists, or images. Emoji only in cards.icon.
- If brief asks for a test, include a quiz slide with 3–5 questions, including one open question.
- If brief asks for a survey, questions, or soʻrovnoma, include a bullets slide containing 4–6 discussion questions.
GUIDE;
}

function deck_build_prompt(array $request, ?string $repair = null): array
{
    $language = [
        'uz' => 'Uzbek (Latin)',
        'ru' => 'Russian',
        'en' => 'English',
        'kg' => 'Kyrgyz',
    ][$request['lang']] ?? 'Uzbek (Latin)';

    $system = "You are an experienced methodologist and classroom teacher. Build a clear, fact-checked lesson presentation for teachers. Output language: $language.\n\n".
        deck_layout_guide();

    $context = [
        'topic' => $request['topic'],
        'subject' => $request['subject'],
        'grade' => $request['grade'],
        'level' => $request['level'],
        'brief' => $request['brief'],
        'theme' => $request['theme'],
        'slide_count' => $request['slide_count'],
    ];

    if ($repair !== null) {
        $context['previous_output_issue'] = $repair;
        $system .= "\nThe previous draft failed server validation. Correct this issue and return a complete replacement deck: $repair";
    }

    return [
        ['role' => 'system', 'content' => $system],
        ['role' => 'user', 'content' => json_encode($context, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)],
    ];
}

function deck_normalize_slide(array $raw): array
{
    $layout = deck_clean_text($raw['layout'] ?? '', 40);
    if (! in_array($layout, DECK_LAYOUTS, true)) {
        throw new DeckValidationException('unknown layout');
    }

    $common = [];
    if ($layout !== 'closing' && $layout !== 'title') {
        $common['kicker'] = deck_text($raw['kicker'] ?? null, 120);
    }
    if ($layout !== 'title' && $layout !== 'closing') {
        $common['title'] = deck_required_text($raw, 'title', 220);
    }

    switch ($layout) {
        case 'title':
            return ['layout' => 'title', 'kicker' => deck_text($raw['kicker'] ?? null, 120), 'title' => deck_required_text($raw, 'title', 220), 'subtitle' => deck_text($raw['subtitle'] ?? null, 320), 'note' => deck_text($raw['note'] ?? null, 500)];
        case 'closing':
            $homework = deck_text_list($raw['homework'] ?? [], 3, 240);
            if (count($homework) < 1) {
                throw new DeckValidationException('closing homework needs at least 1 item');
            }

            return ['layout' => 'closing', 'title' => deck_required_text($raw, 'title', 240), 'subtitle' => deck_text($raw['subtitle'] ?? null, 320), 'homework' => $homework];
        case 'goals':
            $items = deck_text_list($raw['items'] ?? [], 6, 220);
            if (count($items) < 2) {
                throw new DeckValidationException('goals needs 2-6 items');
            }

            return $common + ['layout' => 'goals', 'items' => $items];
        case 'definition':
            $examples = deck_text_list($raw['examples'] ?? [], 3, 220);
            if (count($examples) < 2) {
                throw new DeckValidationException('definition needs 2-3 examples');
            }

            return $common + ['layout' => 'definition', 'term' => deck_required_text($raw, 'term', 160), 'definition' => deck_required_text($raw, 'definition', 520), 'examples' => $examples];
        case 'formula':
            $legend = [];
            foreach ((array) ($raw['legend'] ?? []) as $item) {
                $item = deck_object($item);
                $symbol = deck_text($item['symbol'] ?? null, 80);
                $meaning = deck_text($item['meaning'] ?? null, 220);
                if ($symbol !== null && $meaning !== null) {
                    $legend[] = ['symbol' => $symbol, 'meaning' => $meaning];
                }
            }
            if ($legend === []) {
                throw new DeckValidationException('formula needs a legend');
            }

            return $common + ['layout' => 'formula', 'formula' => deck_required_text($raw, 'formula', 220), 'caption' => deck_text($raw['caption'] ?? null, 320), 'legend' => array_slice($legend, 0, 6)];
        case 'cards':
            $cards = [];
            foreach ((array) ($raw['cards'] ?? []) as $item) {
                $item = deck_object($item);
                $heading = deck_text($item['heading'] ?? null, 100);
                $text = deck_text($item['text'] ?? null, 260);
                if ($heading !== null && $text !== null) {
                    $cards[] = ['icon' => deck_text($item['icon'] ?? null, 12) ?? '•', 'heading' => $heading, 'text' => $text];
                }
            }
            if (count($cards) < 3) {
                throw new DeckValidationException('cards needs 3-4 cards');
            }

            return $common + ['layout' => 'cards', 'lead' => deck_text($raw['lead'] ?? null, 320), 'cards' => array_slice($cards, 0, 4)];
        case 'steps':
            $steps = deck_text_list($raw['steps'] ?? [], 6, 250);
            if (count($steps) < 3) {
                throw new DeckValidationException('steps needs 3-6 steps');
            }

            return $common + ['layout' => 'steps', 'steps' => $steps, 'task' => deck_text($raw['task'] ?? null, 300), 'result' => deck_text($raw['result'] ?? null, 300)];
        case 'two-col':
            $left = deck_normalize_column($raw['left'] ?? null);
            $right = deck_normalize_column($raw['right'] ?? null);
            if ($left === null || $right === null) {
                throw new DeckValidationException('two-col needs left and right columns');
            }

            return $common + ['layout' => 'two-col', 'lead' => deck_text($raw['lead'] ?? null, 320), 'left' => $left, 'right' => $right];
        case 'timeline':
            $events = [];
            foreach ((array) ($raw['events'] ?? []) as $item) {
                $item = deck_object($item);
                $date = deck_text($item['date'] ?? null, 60);
                $text = deck_text($item['text'] ?? null, 220);
                if ($date !== null && $text !== null) {
                    $events[] = ['date' => $date, 'text' => $text];
                }
            }
            if (count($events) < 4) {
                throw new DeckValidationException('timeline needs 4-6 events');
            }

            return $common + ['layout' => 'timeline', 'events' => array_slice($events, 0, 6)];
        case 'table':
            $columns = deck_text_list($raw['columns'] ?? [], 8, 100);
            $rows = [];
            foreach ((array) ($raw['rows'] ?? []) as $row) {
                $cells = deck_text_list($row, count($columns), 180);
                if (count($columns) > 0 && count($cells) === count($columns)) {
                    $rows[] = $cells;
                }
            }
            if (count($columns) < 2 || count($rows) < 2) {
                throw new DeckValidationException('table needs columns and matching rows');
            }

            return $common + ['layout' => 'table', 'lead' => deck_text($raw['lead'] ?? null, 320), 'columns' => $columns, 'rows' => array_slice($rows, 0, 8), 'note' => deck_text($raw['note'] ?? null, 260)];
        case 'fact':
            return $common + ['layout' => 'fact', 'value' => deck_required_text($raw, 'value', 80), 'label' => deck_text($raw['label'] ?? null, 180), 'text' => deck_text($raw['text'] ?? null, 360)];
        case 'bullets':
            $items = deck_text_list($raw['items'] ?? [], 6, 240);
            if (count($items) < 2) {
                throw new DeckValidationException('bullets needs 2-6 items');
            }

            return $common + ['layout' => 'bullets', 'lead' => deck_text($raw['lead'] ?? null, 320), 'items' => $items];
        case 'summary':
            $points = deck_text_list($raw['points'] ?? [], 6, 240);
            if (count($points) < 2) {
                throw new DeckValidationException('summary needs 2-6 points');
            }

            return $common + ['layout' => 'summary', 'points' => $points];
        case 'quiz':
            $questions = [];
            foreach ((array) ($raw['questions'] ?? []) as $item) {
                $item = deck_object($item);
                $question = deck_text($item['question'] ?? null, 280);
                $answer = deck_text($item['answer'] ?? null, 320);
                if ($question === null || $answer === null) {
                    continue;
                }
                $options = deck_text_list($item['options'] ?? [], 4, 180);
                $explanation = deck_text($item['explanation'] ?? null, 320);
                if (count($options) !== 4) {
                    $options = null;
                } else {
                    [$answer, $explanation, $options] = deck_repair_quiz_answer($answer, $explanation, $options);
                }
                $questions[] = ['question' => $question, 'options' => $options, 'answer' => $answer, 'explanation' => $explanation];
            }
            if (count($questions) < 3) {
                throw new DeckValidationException('quiz needs 3-5 valid questions');
            }

            return $common + ['layout' => 'quiz', 'questions' => array_slice($questions, 0, 5)];
    }

    throw new DeckValidationException('unsupported layout');
}

function deck_normalize_column(mixed $raw): ?array
{
    $column = deck_object($raw);
    $heading = deck_text($column['heading'] ?? null, 120);
    $items = deck_text_list($column['items'] ?? [], 6, 220);
    $text = deck_text($column['text'] ?? null, 260);

    return $heading !== null && ($items !== [] || $text !== null)
        ? ['heading' => $heading, 'items' => $items, 'text' => $text]
        : null;
}

function deck_max_tokens(int $slideCount): int
{
    // gpt-4o-mini documents 16,384 max output tokens; 20 slides asked for 17,000.
    return max(6000, min(16384, $slideCount * 850));
}

function deck_repair_quiz_answer(string $answer, ?string $explanation, array $options): array
{
    $normalizedAnswer = function_exists('mb_strtolower') ? mb_strtolower($answer) : strtolower($answer);

    // A bare option letter is the model's most common answer shape. Without this
    // the question falls through to the last branch, loses every option and then
    // passes the open-question check as if the teacher had asked for it.
    if (preg_match('/^\s*([a-dA-D])\s*[).:-]?\s*$/', $answer, $letter) === 1) {
        $index = ord(strtolower($letter[1])) - ord('a');
        if (isset($options[$index])) {
            return [$options[$index], $explanation, $options];
        }
    }

    foreach ($options as $option) {
        $normalizedOption = function_exists('mb_strtolower') ? mb_strtolower($option) : strtolower($option);
        if ($normalizedAnswer === $normalizedOption) {
            return [$option, $explanation, $options];
        }
    }

    foreach ($options as $option) {
        $pattern = '/^'.preg_quote($option, '/').'\s*(?:[-—–:;,.]\s*|\s+)(.+)$/u';
        if (preg_match($pattern, $answer, $matches) === 1) {
            $explanation = $explanation ?: deck_text($matches[1], 320);

            return [$option, $explanation, $options];
        }
    }

    return [$answer, $explanation, null];
}

function deck_fallback_closing(array $request): array
{
    $homework = match ($request['lang'] ?? 'uz') {
        'ru' => ['Кратко запишите тему в тетрадь', 'Составьте один вопрос по новому материалу'],
        'en' => ['Write a short note about the topic', 'Write one question about the new material'],
        'kg' => ['Теманы дептерге кыскача жазыңыз', 'Жаңы материал боюнча бир суроо түзүңүз'],
        default => ['Mavzuni daftaringizga qisqacha yozing', 'Yangi tushuncha boʻyicha bitta savol tuzing'],
    };

    return [
        'layout' => 'closing',
        'title' => $request['topic'],
        'subtitle' => null,
        'homework' => $homework,
    ];
}

function deck_fit_requested_count(array $slides, array $request): array
{
    $titleIndex = null;
    foreach ($slides as $index => $slide) {
        if ($slide['layout'] === 'title') {
            $titleIndex = $index;
            break;
        }
    }
    if ($titleIndex !== null && $titleIndex !== 0) {
        $title = $slides[$titleIndex];
        array_splice($slides, $titleIndex, 1);
        array_unshift($slides, $title);
    }

    $closingIndex = null;
    foreach ($slides as $index => $slide) {
        if ($slide['layout'] === 'closing') {
            $closingIndex = $index;
        }
    }
    if ($closingIndex !== null && $closingIndex !== count($slides) - 1) {
        $closing = $slides[$closingIndex];
        array_splice($slides, $closingIndex, 1);
        $slides[] = $closing;
    }
    if ($closingIndex === null) {
        $slides[] = deck_fallback_closing($request);
    }

    $wanted = (int) $request['slide_count'];
    while (count($slides) > $wanted && count($slides) > 2) {
        array_splice($slides, count($slides) - 2, 1);
    }

    return $slides;
}

function deck_normalize_slides(array $raw, array $request): array
{
    $sourceSlides = is_array($raw['slides'] ?? null) ? $raw['slides'] : [];
    $slides = [];
    $dropped = 0;
    $reasons = [];

    foreach ($sourceSlides as $slide) {
        try {
            if (is_array($slide)) {
                $slides[] = deck_normalize_slide($slide);
            } else {
                $dropped++;
            }
        } catch (DeckValidationException $exception) {
            $dropped++;
            if (count($reasons) < 4) {
                $reasons[] = $exception->getMessage();
            }
        }
    }

    $reasonText = $reasons === [] ? '' : ': '.implode('; ', $reasons);

    if (count($slides) < (int) ceil($request['slide_count'] * 0.6)) {
        throw new DeckValidationException("too many slides dropped ($dropped)".$reasonText);
    }

    $slides = deck_fit_requested_count($slides, $request);
    $wanted = (int) $request['slide_count'];
    $got = count($slides);
    $endsOk = ($slides[0]['layout'] ?? null) === 'title'
        && ($slides[$got - 1]['layout'] ?? null) === 'closing';
    $shortButUsable = $endsOk && $got < $wanted && $got >= max(6, $wanted - 2);

    if ($got !== $wanted && ! $shortButUsable) {
        throw new DeckValidationException('model did not return the requested slide count (got '.$got.', need '.$wanted.')'.$reasonText);
    }
    if (! $endsOk) {
        throw new DeckValidationException('slide order must start with title and end with closing');
    }

    $brief = function_exists('mb_strtolower') ? mb_strtolower($request['brief']) : strtolower($request['brief']);
    $needsQuiz = str_contains($brief, 'test') || str_contains($brief, 'quiz');
    $needsSurvey = str_contains($brief, "so'rov") || str_contains($brief, 'soʻrov') || str_contains($brief, 'survey') || str_contains($brief, 'savol') || str_contains($brief, 'question');

    $quizIndex = null;
    $hasOpenQuestion = false;
    $hasBullets = false;
    foreach ($slides as $index => $slide) {
        if ($slide['layout'] === 'quiz') {
            $quizIndex = $index;
            foreach ($slide['questions'] as $question) {
                if ($question['options'] === null) {
                    $hasOpenQuestion = true;
                }
            }
        }
        if ($slide['layout'] === 'bullets') {
            $hasBullets = true;
        }
    }

    if ($needsQuiz && ($quizIndex === null || ! $hasOpenQuestion)) {
        throw new DeckValidationException('test brief requires a quiz with one open question');
    }
    if ($needsSurvey && ! $hasBullets) {
        throw new DeckValidationException('survey brief requires a discussion-question bullets slide');
    }

    foreach ($slides as $index => &$slide) {
        $slide['id'] = 's'.($index + 1);
    }
    unset($slide);

    deck_assert_lesson_script($slides, $request);

    return $slides;
}

function deck_assert_lesson_script(array $slides, array $request): void
{
    $lang = (string) ($request['lang'] ?? 'uz');
    $foreign = in_array($lang, ['ru', 'kg'], true)
        ? '/\p{Han}|\p{Hiragana}|\p{Katakana}|\p{Hangul}/u'
        : '/\p{Han}|\p{Hiragana}|\p{Katakana}|\p{Hangul}|\p{Cyrillic}/u';

    $walk = function (mixed $value) use (&$walk, $foreign, $lang): void {
        if (is_string($value)) {
            if (preg_match($foreign, $value) === 1) {
                throw new DeckValidationException('text uses a script outside the requested language');
            }
            if ($lang === 'uz' && preg_match('/(?<![\p{L}\'])Olar\b/u', $value) === 1) {
                throw new DeckValidationException('a word was cut off; rewrite every word in full Uzbek Latin');
            }

            return;
        }
        if (! is_array($value)) {
            return;
        }
        foreach ($value as $child) {
            $walk($child);
        }
    };

    $walk($slides);
}

function deck_build_envelope(array $request, array $slides, float $startedAt): array
{
    $title = $slides[0]['title'];
    $now = gmdate('c');
    $id = random_int(1000, 999999);

    return [
        'id' => $id,
        'title' => $title,
        'topic' => $request['topic'],
        'subject' => $request['subject'],
        'grade' => $request['grade'],
        'level' => $request['level'],
        'lang' => $request['lang'],
        'brief' => $request['brief'],
        'theme' => $request['theme'],
        'theme_requested' => $request['theme_requested'],
        'images_requested' => $request['images'],
        'images_planned' => 0,
        'images_done' => 0,
        'status' => 'ready',
        'error_code' => null,
        'edited' => false,
        'slide_count' => count($slides),
        'cover_image' => null,
        'created_at' => $now,
        'started_at' => $now,
        'finished_at' => gmdate('c'),
        'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
        'deck' => [
            'meta' => [
                'id' => 'd'.$id,
                'title' => $title,
                'subject' => $request['subject'],
                'grade' => $request['grade'],
                'level' => $request['level'],
                'lang' => $request['lang'],
                'theme' => $request['theme'],
            ],
            'slides' => $slides,
        ],
        'edits' => null,
        'feedback' => null,
    ];
}

function deck_openai(array $request, string $apiKey, ?string $repair = null): array
{
    $timeout = function_exists('config')
        ? (int) config($repair === null
            ? 'ai_generation.presentation_deadline_seconds'
            : 'ai_generation.presentation_repair_seconds', $repair === null ? 90 : 20)
        : ($repair === null ? 90 : 20);

    return app(\App\Services\Presentation\DeckProviderClient::class)->call($request, max(1, $timeout), $repair);
}

function deck_generate(array $request): array
{
    return app(\App\Services\Presentation\PresentationDeckGenerator::class)->generate($request, microtime(true));
}
