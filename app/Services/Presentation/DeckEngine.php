<?php

declare(strict_types=1);

/**
 * AI presentation API.
 *
 * The file is intentionally framework-free so it can be mounted behind
 * edugames.uz later without coupling the deck engine to Laravel. The browser
 * only receives the normalized deck; the OpenAI key never leaves this process.
 */
const DECK_TEMPLATE_FALLBACK = 'chalkboard';

const DECK_TEMPLATE_IDS = [
    'chalkboard', 'notebook', 'kids', 'periodic', 'microscope', 'oscillo',
    'euclid', 'herbarium', 'clinic', 'sport', 'bauhaus', 'paper',
];

const DECK_SLIDE_COUNTS = [6, 8, 10, 15];

const DECK_FALLBACK_LANGUAGES = ['uz', 'ru', 'en', 'ky'];

const DECK_LAYOUTS = [
    'title', 'goals', 'definition', 'formula', 'cards', 'steps', 'two-col',
    'timeline', 'table', 'fact', 'bullets', 'quiz', 'summary', 'closing',
];

const DECK_ALL_CORRECT_OPTIONS = [
    "barchasi to'g'ri", "barcha javoblar to'g'ri", "hammasi to'g'ri", "hamma javoblar to'g'ri",
    'все ответы верны', 'все ответы правильные', 'все варианты верны', 'все перечисленное', 'всё перечисленное',
    'all of the above', 'all of these', 'all answers are correct',
    'бардыгы туура', 'баары туура',
    'все вышеперечисленное', 'всё вышеперечисленное', 'все варианты правильные', 'все варианты правильны', 'все ответы правильны',
    'yuqoridagilarning barchasi', 'yuqoridagilarning hammasi', "barcha variantlar to'g'ri", "hamma variantlar to'g'ri",
    'all of the above are correct', 'all options are correct',
    'alle antworten sind richtig', 'alle genannten', 'alle oben genannten',
    'todas las anteriores', 'todas son correctas', 'todas las respuestas son correctas',
    "yuqoridagilarning barchasi to'g'ri", "yuqoridagilarning hammasi to'g'ri", "barcha javob to'g'ri", 'barchasi',
    'все перечисленные', 'бардык жооптор туура', 'жогорудагылардын баары',
    'alle antworten sind korrekt', 'todas las anteriores son correctas',
];

require_once __DIR__.'/DeckScriptMap.php';

final class DeckValidationException extends RuntimeException {}
class DeckUpstreamException extends RuntimeException {}
final class DeckTransportException extends DeckUpstreamException {}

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
            'OPENAI_DECK_MODEL' => config('edugames.openai.deck_model'),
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

/**
 * The viewer draws plain text with its own index markup, so a model that answers in
 * LaTeX would paint the backslashes. Every macro it reaches for is rewritten into
 * something the slide can show, and an unknown one loses its backslash rather than
 * its word.
 */
function deck_plain_math(string $text): string
{
    if (! str_contains($text, '\\')) {
        return $text;
    }

    for ($round = 0; $round < 3; $round++) {
        $text = preg_replace('/\\\\[dt]?frac\s*\{((?:[^{}]|\{[^{}]*\})*)\}\s*\{((?:[^{}]|\{[^{}]*\})*)\}/u', '$1 / $2', $text) ?? $text;
    }

    $text = preg_replace('/\\\\sqrt\s*\{((?:[^{}]|\{[^{}]*\})*)\}/u', '√$1', $text) ?? $text;
    $text = preg_replace('/\\\\(left|right|big{1,2}|Big{1,2})\s*/ui', '', $text) ?? $text;
    $text = preg_replace('/\\\\[()\[\]]/u', '', $text) ?? $text;
    $text = str_replace('\\\\', ' ', $text);

    $symbols = [
        '\\angle' => '∠', '\\cdot' => '·', '\\times' => '×', '\\div' => '÷',
        '\\pm' => '±', '\\mp' => '∓', '\\leq' => '≤', '\\le' => '≤',
        '\\geq' => '≥', '\\ge' => '≥', '\\neq' => '≠', '\\ne' => '≠',
        '\\approx' => '≈', '\\sim' => '∼', '\\infty' => '∞', '\\degree' => '°',
        '\\circ' => '°', '\\pi' => 'π', '\\alpha' => 'α', '\\beta' => 'β',
        '\\gamma' => 'γ', '\\theta' => 'θ', '\\Delta' => 'Δ', '\\delta' => 'δ',
        '\\lambda' => 'λ', '\\mu' => 'μ', '\\rightarrow' => '→', '\\to' => '→',
        '\\Rightarrow' => '⇒', '\\perp' => '⊥', '\\parallel' => '∥', '\\%' => '%',
    ];

    $text = strtr($text, $symbols);

    return preg_replace('/\\\\([a-zA-Z]+)/u', '$1', $text) ?? $text;
}

/**
 * A ratio or a fraction is one token to a reader, and the slide has no fraction
 * bar to hold it together: `AB / A'B' = BC / B'C'` wrapped between `BC /` and
 * `B'C'` and printed half a ratio on each line. The operands are tied to their
 * operator with a no-break space, which leaves `=` as the only place a formula
 * may break.
 */
function deck_bind_operands(string $formula): string
{
    $bound = preg_replace('/\s*([\/:])\s*/u', "\u{00A0}$1\u{00A0}", $formula);

    return $bound ?? $formula;
}

function deck_is_all_correct_option(string $option): bool
{
    $phrase = trim(str_replace(['**', '=='], '', $option));
    $phrase = preg_replace('/^\(?[\p{L}\d][).:]\s*/u', '', $phrase) ?? $phrase;
    $phrase = preg_replace('/[\s.!?…;,:]+$/u', '', $phrase) ?? $phrase;
    $phrase = str_replace(['‘', '’', 'ʻ', 'ʼ', '`', '´'], "'", mb_strtolower($phrase));

    return in_array($phrase, DECK_ALL_CORRECT_OPTIONS, true);
}

function deck_clean_text(mixed $value, int $max = 500): string
{
    if (! is_string($value) && ! is_numeric($value)) {
        return '';
    }

    $text = deck_plain_math(strip_tags((string) $value));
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

    return $items;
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

function deck_template_ids(): array
{
    if (function_exists('config')) {
        $ids = array_values(array_filter(
            (array) config('presentation_templates.ids', []),
            fn ($id): bool => is_string($id) && $id !== '',
        ));

        if ($ids !== []) {
            return $ids;
        }
    }

    return DECK_TEMPLATE_IDS;
}

function deck_template_fallback(): string
{
    if (function_exists('config')) {
        $fallback = config('presentation_templates.default');

        if (is_string($fallback) && $fallback !== '') {
            return $fallback;
        }
    }

    return DECK_TEMPLATE_FALLBACK;
}

function deck_slide_counts(): array
{
    return DECK_SLIDE_COUNTS;
}

function deck_language_codes(): array
{
    if (function_exists('config')) {
        $codes = array_keys((array) config('content_languages', []));

        if ($codes !== []) {
            return array_map('strval', $codes);
        }
    }

    return DECK_FALLBACK_LANGUAGES;
}

function deck_normalize_request(array $input): array
{
    $topic = deck_text($input['topic'] ?? null, 200);
    if ($topic === null) {
        throw new DeckValidationException('topic is required');
    }
    if ((function_exists('mb_strlen') ? mb_strlen($topic) : strlen($topic)) < 3) {
        throw new DeckValidationException('topic must be at least 3 characters');
    }

    $level = deck_clean_text($input['level'] ?? 'school', 20);
    $lang = deck_clean_text($input['lang'] ?? 'uz', 8);
    $requestedTheme = deck_clean_text($input['theme'] ?? deck_template_fallback(), 40);
    // Absent stays 15: non-HTTP callers (tests, the smoke script) pass partial
    // arrays, and a strict set with no default turns every one of them into a throw.
    $slideCount = (int) ($input['slide_count'] ?? 15);

    if (! in_array($level, ['school', 'college', 'university'], true)) {
        throw new DeckValidationException('level must be school, college, or university');
    }
    if (! in_array($lang, deck_language_codes(), true)) {
        throw new DeckValidationException('lang must be a supported content language');
    }
    if (! in_array($slideCount, deck_slide_counts(), true)) {
        throw new DeckValidationException('slide_count must be one of '.implode(', ', deck_slide_counts()));
    }

    return [
        'topic' => $topic,
        'subject' => deck_text($input['subject'] ?? null, 100) ?? '',
        'grade' => deck_text($input['grade'] ?? null, 80) ?? '',
        'level' => $level,
        'lang' => $lang,
        'brief' => deck_text($input['brief'] ?? null, 600) ?? '',
        'theme_requested' => $requestedTheme,
        'theme' => in_array($requestedTheme, deck_template_ids(), true) ? $requestedTheme : deck_template_fallback(),
        'images' => 0,
        'slide_count' => $slideCount,
    ];
}

function deck_layout_guide(): string
{
    return <<<'GUIDE'
Return one JSON object: {"slides":[...]}. Every slide carries a `layout` from the catalogue below and content only — never HTML, CSS, image URLs or design instructions.
Fields per layout. `title` is required everywhere; `kicker` is optional on every layout except title and closing; a bracketed range is the allowed item count.
title: kicker, title, subtitle, note
goals: items[2-6]
definition: term, definition, examples[2-3]
formula: formula (plain text, ratios with `:`, like `S_{1} : S = k^{2}`), caption, legend[1-6 {symbol, meaning}, one row per symbol, never the same meaning twice]
cards: lead, cards[3-4 {icon (one emoji), heading, text}]
steps: steps[3-6], task, result
two-col: lead, left{heading, items[], text}, right{heading, items[], text}
timeline: events[4-6 {date, text}]
table: lead, columns[2-8], rows[2-8 arrays matching columns], note
fact: value, label, text
bullets: lead, items[2-6]
summary: points[2-6]
quiz: questions[3-5], shaped as
{"layout":"quiz","title":"...","questions":[{"question":"...","options":["birinchi variant","ikkinchi variant","uchinchi variant","to'rtinchi variant"],"answer":"ikkinchi variant","explanation":"..."},{"question":"...","options":null,"answer":"...","explanation":"..."}]}
closing: title, subtitle, homework[2-3]

Rules:
- Return exactly the planned number of slides, in the planned order. Slide 1 is title, the last slide is closing. Never stop early and never merge two planned slides into one.
- `answer` repeats one option word for word, never a letter.
- The closing slide needs all three: `title` a short thank-you line in the deck language, `subtitle` one sentence carrying the lesson's idea and not a repeat of the title, `homework` 2 to 3 items.
- Short classroom text: one sentence per bullet, normally 3-6 list items.
- Every slide carries teachable substance: a rule, a formula, concrete numbers or a worked case. Never restate the title; an example that names letters without values is worthless.
- `definition.examples` are concrete instances with values or names.
- A relation between quantities goes on a `formula` slide with every symbol in its `legend`, and one `steps` slide solves a numbered task: `task` gives the values, the steps carry the arithmetic, `result` the answer.
- Indices and powers use the markup: S_{1}, k^{2}, CO_{2}. No TeX commands, no math delimiters.
- Every slide but title and closing carries a short `kicker` naming its section, in the deck language.
- Only verified facts; omit uncertain dates, names, numbers and formulas.
- Write in the requested language and in that language's own alphabet. Uzbek is Latin with ASCII apostrophes: o'simliklar, g'oya, ta'rif. Never leave a word cut off.
- Quiz options are plausible answers from the same school subject; only one is correct.
- Inline markup allowed only: **bold**, ==highlight==, CO_{2}, x^{2}. No links, citations, markdown lists or images.
- Quiz questions carry four options unless the brief asks for another number; if the brief asks for a test, add a quiz slide of 3-5 questions and make one of them open (options: null).
- If the brief asks for a survey or questions, include a bullets slide of 4-6 discussion questions.
GUIDE;
}

function deck_slide_roles(int $slideCount): array
{
    // Layout names, not teaching roles. The earlier plan named roles the catalogue
    // never mentions ("concept", "significance"), and a geometry deck came back
    // without one formula on it.
    $plans = [
        6 => ['title', 'goals', 'definition', 'steps', 'summary', 'closing'],
        8 => ['title', 'goals', 'definition', 'formula or fact', 'steps', 'quiz', 'summary', 'closing'],
        10 => ['title', 'goals', 'definition', 'formula or fact', 'steps', 'table or two-col', 'cards or bullets', 'quiz', 'summary', 'closing'],
        15 => ['title', 'goals', 'definition', 'formula or fact', 'steps', 'table or two-col', 'cards or bullets', 'definition or timeline', 'formula or steps', 'table or fact', 'steps', 'bullets', 'quiz', 'summary', 'closing'],
    ];

    if (isset($plans[$slideCount])) {
        return $plans[$slideCount];
    }

    $middle = ['definition', 'formula or fact', 'steps', 'table or two-col', 'cards or bullets', 'quiz'];
    $roles = ['title', 'goals'];

    for ($index = 0; $index < max(0, $slideCount - 4); $index++) {
        $roles[] = $middle[$index % count($middle)];
    }

    $roles[] = 'summary';
    $roles[] = 'closing';

    return $roles;
}

function deck_slide_plan(int $slideCount): string
{
    $roles = deck_slide_roles($slideCount);
    $count = count($roles);
    $lines = [];

    foreach ($roles as $index => $role) {
        $lines[] = ($index + 1).'. '.$role;
    }

    return "The deck is exactly $count slides. Build them one by one against this plan:\n"
        .implode("\n", $lines)."\n"
        ."A slot naming two layouts takes the first one unless the topic cannot carry it.\n"
        ."Before answering, count the objects in `slides`: there must be exactly $count, no more and no fewer. "
        .'A deck of any other length is rejected by the server and the teacher sees an error.';
}

function deck_language_name(string $code): string
{
    $named = [
        'uz' => 'Uzbek (Latin)',
        'ru' => 'Russian',
        'en' => 'English',
        'ky' => 'Kyrgyz',
        'kg' => 'Kyrgyz',
    ];

    if (isset($named[$code])) {
        return $named[$code];
    }

    if (function_exists('config')) {
        $english = config('content_languages.'.$code.'.english');

        if (is_string($english) && $english !== '') {
            return $english;
        }
    }

    return 'Uzbek (Latin)';
}

/**
 * Structured Outputs schema for the deck call. `strict` mode requires every property
 * to be listed in `required` and expresses an optional field as a nullable type;
 * `anyOf` is refused at the root only, so the layout union sits under `slides.items`.
 * The normalizer stays the authority: this only shortens the road to a valid deck.
 *
 * @return array<string, mixed>
 */
function deck_json_schema(): array
{
    $string = ['type' => 'string'];
    $nullable = ['type' => ['string', 'null']];
    $list = ['type' => 'array', 'items' => $string];

    $object = static function (array $properties): array {
        return [
            'type' => 'object',
            'properties' => $properties,
            'required' => array_keys($properties),
            'additionalProperties' => false,
        ];
    };

    $layout = static fn (string $name): array => ['type' => 'string', 'enum' => [$name]];
    $column = $object(['heading' => $string, 'items' => $list, 'text' => $nullable]);

    $variants = [
        $object(['layout' => $layout('title'), 'kicker' => $nullable, 'title' => $string, 'subtitle' => $nullable, 'note' => $nullable]),
        $object(['layout' => $layout('goals'), 'kicker' => $nullable, 'title' => $string, 'items' => $list]),
        $object(['layout' => $layout('definition'), 'kicker' => $nullable, 'title' => $string, 'term' => $string, 'definition' => $string, 'examples' => $list]),
        $object(['layout' => $layout('formula'), 'kicker' => $nullable, 'title' => $string, 'formula' => $string, 'caption' => $nullable, 'legend' => [
            'type' => 'array',
            'items' => $object(['symbol' => $string, 'meaning' => $string]),
        ]]),
        $object(['layout' => $layout('cards'), 'kicker' => $nullable, 'title' => $string, 'lead' => $nullable, 'cards' => [
            'type' => 'array',
            'items' => $object(['icon' => $string, 'heading' => $string, 'text' => $string]),
        ]]),
        $object(['layout' => $layout('steps'), 'kicker' => $nullable, 'title' => $string, 'steps' => $list, 'task' => $nullable, 'result' => $nullable]),
        $object(['layout' => $layout('two-col'), 'kicker' => $nullable, 'title' => $string, 'lead' => $nullable, 'left' => $column, 'right' => $column]),
        $object(['layout' => $layout('timeline'), 'kicker' => $nullable, 'title' => $string, 'events' => [
            'type' => 'array',
            'items' => $object(['date' => $string, 'text' => $string]),
        ]]),
        $object(['layout' => $layout('table'), 'kicker' => $nullable, 'title' => $string, 'lead' => $nullable, 'columns' => $list, 'rows' => [
            'type' => 'array',
            'items' => $list,
        ], 'note' => $nullable]),
        $object(['layout' => $layout('fact'), 'kicker' => $nullable, 'title' => $string, 'value' => $string, 'label' => $nullable, 'text' => $nullable]),
        $object(['layout' => $layout('bullets'), 'kicker' => $nullable, 'title' => $string, 'lead' => $nullable, 'items' => $list]),
        $object(['layout' => $layout('summary'), 'kicker' => $nullable, 'title' => $string, 'points' => $list]),
        $object(['layout' => $layout('quiz'), 'kicker' => $nullable, 'title' => $string, 'questions' => [
            'type' => 'array',
            'items' => $object([
                'question' => $string,
                'options' => ['type' => ['array', 'null'], 'items' => $string],
                'answer' => $string,
                'explanation' => $nullable,
            ]),
        ]]),
        $object(['layout' => $layout('closing'), 'title' => $string, 'subtitle' => $string, 'homework' => $list]),
    ];

    return [
        'name' => 'deck',
        'strict' => true,
        'schema' => $object(['slides' => ['type' => 'array', 'items' => ['anyOf' => $variants]]]),
    ];
}

function deck_build_prompt(array $request, ?string $repair = null): array
{
    $language = deck_language_name((string) $request['lang']);

    $system = "You are an experienced methodologist and classroom teacher. Build a clear, fact-checked lesson presentation for teachers. Output language: $language.\n\n"
        .deck_layout_guide()."\n\n"
        .deck_slide_plan((int) $request['slide_count']);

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

function deck_normalize_slide(array $raw, bool $repairAllCorrect = false): array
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

            return $common + ['layout' => 'formula', 'formula' => deck_bind_operands(deck_required_text($raw, 'formula', 220)), 'caption' => deck_text($raw['caption'] ?? null, 320), 'legend' => array_slice($legend, 0, 6)];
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
            $answersAll = [];
            foreach ((array) ($raw['questions'] ?? []) as $item) {
                $item = deck_object($item);
                $question = deck_text($item['question'] ?? null, 280);
                $answer = deck_text($item['answer'] ?? null, 320);
                if ($question === null || $answer === null) {
                    continue;
                }
                $offered = deck_text_list($item['options'] ?? [], PHP_INT_MAX, 180);
                $options = array_slice($offered, 0, 4);
                $explanation = deck_text($item['explanation'] ?? null, 320);
                if (count($options) !== 4) {
                    $options = null;
                } else {
                    [$answer, $explanation, $options] = deck_repair_quiz_answer($answer, $explanation, $options);
                }
                $allIsAnswer = $repairAllCorrect && deck_is_all_correct_option($answer);
                if ($repairAllCorrect && ! $allIsAnswer && array_filter($offered, deck_is_all_correct_option(...)) !== []) {
                    $options = null;
                }
                $answersAll[] = $allIsAnswer;
                $questions[] = ['question' => $question, 'options' => $options, 'answer' => $answer, 'explanation' => $explanation];
            }
            $questions = deck_skip_all_correct_answers($questions, $answersAll);
            if (count($questions) < 3) {
                throw new DeckValidationException('quiz needs 3-5 valid questions');
            }

            return $common + ['layout' => 'quiz', 'questions' => array_slice($questions, 0, 5)];
    }
}

function deck_skip_all_correct_answers(array $questions, array $answersAll): array
{
    $spare = max(0, 3 - count(array_keys($answersAll, false, true)));
    $kept = [];
    $skippedOpen = null;

    foreach ($questions as $index => $question) {
        if (! $answersAll[$index] || $spare-- > 0) {
            $kept[$index] = $question;
        } elseif ($question['options'] === null) {
            $skippedOpen ??= $index;
        }
    }

    $open = array_filter(array_slice($kept, 0, 5), fn (array $question): bool => $question['options'] === null);
    if ($open === [] && $skippedOpen !== null) {
        $kept[$skippedOpen] = $questions[$skippedOpen];
        ksort($kept);
    }

    return array_values($kept);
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
    $lang = (string) ($request['lang'] ?? 'uz');
    $topic = (string) ($request['topic'] ?? '');

    $homework = match ($lang) {
        'ru' => ['Кратко запишите тему в тетрадь', 'Составьте один вопрос по новому материалу'],
        'en' => ['Write a short note about the topic', 'Write one question about the new material'],
        'ky', 'kg' => ['Теманы дептерге кыскача жазыңыз', 'Жаңы материал боюнча бир суроо түзүңүз'],
        default => ['Mavzuni daftaringizga qisqacha yozing', 'Yangi tushuncha boʻyicha bitta savol tuzing'],
    };

    return [
        'layout' => 'closing',
        'title' => $topic,
        'subtitle' => deck_closing_subtitle($lang, $topic),
        'homework' => $homework,
    ];
}

/**
 * A closing slide that reaches storage without a takeaway line is repaired, never
 * stored as null: the padding path in deck_fit_requested_count and a model that
 * omitted the field both land here.
 */
function deck_closing_subtitle(string $lang, string $title): string
{
    $title = trim($title) === '' ? '' : trim($title);

    return match ($lang) {
        'ru' => $title === '' ? 'Повторите главную мысль урока.' : 'Главная мысль урока: '.$title.'.',
        'en' => $title === '' ? 'Review the main idea of the lesson.' : 'The main idea of the lesson: '.$title.'.',
        'ky', 'kg' => $title === '' ? 'Сабактын негизги оюн кайталаңыз.' : 'Сабактын негизги ою: '.$title.'.',
        default => $title === '' ? 'Darsning asosiy gʻoyasini takrorlang.' : 'Darsning asosiy gʻoyasi: '.$title.'.',
    };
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

function deck_normalize_slides(array $raw, array $request, bool $repairAllCorrect = false): array
{
    $sourceSlides = is_array($raw['slides'] ?? null) ? $raw['slides'] : [];
    $slides = [];
    $dropped = 0;
    $reasons = [];

    foreach ($sourceSlides as $slide) {
        try {
            if (is_array($slide)) {
                $slides[] = deck_normalize_slide($slide, $repairAllCorrect);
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

    $last = count($slides) - 1;
    if (($slides[$last]['layout'] ?? null) === 'closing' && deck_text($slides[$last]['subtitle'] ?? null, 320) === null) {
        $slides[$last]['subtitle'] = deck_closing_subtitle(
            (string) ($request['lang'] ?? 'uz'),
            (string) ($slides[$last]['title'] ?? $request['topic'] ?? ''),
        );
    }

    return $slides;
}

/**
 * Advisory only (OD-P9, 2026-12-08). A finished deck is never thrown away over its
 * alphabet: the caller re-asks once on a mismatch and delivers the second answer
 * whatever its script. Returns null when nothing is worth noting.
 *
 * @return array{reason: string, lang: string, expected: array<int, string>, found: string|null, slide: int}|null
 */
function deck_script_advisory(array $slides, array $request): ?array
{
    $lang = (string) ($request['lang'] ?? 'uz');
    $expected = DECK_SCRIPT_FAMILIES[$lang] ?? ['Latin'];

    foreach ($slides as $index => $slide) {
        $text = deck_flatten_text($slide);
        $found = deck_dominant_script($text);

        if ($found !== null && ! in_array($found, $expected, true)) {
            return [
                'reason' => 'script_mismatch',
                'lang' => $lang,
                'expected' => $expected,
                'found' => $found,
                'slide' => (int) $index,
            ];
        }

        if ($lang === 'uz' && preg_match('/(?<![\p{L}\'])Olar\b/u', $text) === 1) {
            return [
                'reason' => 'cut_off_word',
                'lang' => $lang,
                'expected' => $expected,
                'found' => null,
                'slide' => (int) $index,
            ];
        }
    }

    return null;
}

function deck_advisory_repair_hint(array $advisory): string
{
    if ($advisory['reason'] === 'cut_off_word') {
        return 'a word was cut off; rewrite every word in full Uzbek Latin';
    }

    return 'the text was written in the '.(string) $advisory['found'].' script; rewrite the whole deck in the '
        .implode(' or ', $advisory['expected']).' script of the requested language';
}

function deck_flatten_text(mixed $value): string
{
    if (is_string($value)) {
        return $value.' ';
    }

    if (! is_array($value)) {
        return '';
    }

    $text = '';
    foreach ($value as $child) {
        $text .= deck_flatten_text($child);
    }

    return $text;
}

function deck_dominant_script(string $text): ?string
{
    $best = null;
    $bestCount = 0;

    foreach (DECK_SCRIPT_CANDIDATES as $family) {
        $count = preg_match_all('/\p{'.$family.'}/u', $text) ?: 0;

        if ($count > $bestCount) {
            $best = $family;
            $bestCount = $count;
        }
    }

    return $bestCount > 0 ? $best : null;
}

function deck_build_envelope(array $request, array $slides, float $startedAt, ?array $advisory = null): array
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
        'script_advisory' => $advisory === null ? null : $advisory['reason'],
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
