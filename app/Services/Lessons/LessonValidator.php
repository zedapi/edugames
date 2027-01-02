<?php

namespace App\Services\Lessons;

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Services\Games\GameContentService;
use App\Services\Games\OfficialSetImporter;
use App\Services\Home\HomeCardPools;
use App\Services\Maths\MathsContent;
use App\Support\LessonMeasures;
use App\Support\LessonText;
use App\Support\MathsCalculation;
use InvalidArgumentException;
use LogicException;
use TypeError;

class LessonValidator
{
    public const ITEMS = ['apple', 'flower', 'walnut'];

    public const LANGUAGE_SUBJECTS = ['ona_tili', 'oqish_savodxonligi'];

    private const SLUG = '/\A[a-z0-9]+(-[a-z0-9]+)*\z/';

    private const ART_KEY = '/\A[a-z0-9-]{2,40}\z/';

    private const ALT = ['text', 10, 200];

    private const MATHS_ONLY = ['refused', 'is allowed only in a maths lesson'];

    private const LANGUAGE_ONLY = ['refused', 'is allowed only in a language lesson'];

    private const PASSAGE_WORDS = [1 => 25, 2 => 40, 3 => 55, 4 => 70];

    private const PASSAGE_WORDS_ABOVE = 90;

    private const DRAWN_SCENES = ['scene', ['groups', 'jumps', ...LessonScenes::LIVE]];

    private const CARDS = [
        'text' => ['text', 3, 60],
        'items' => ['list', 4, 8, ['object', [
            'text' => ['text', 1, 20],
            'answer' => ['text', 1, 16],
        ]]],
    ];

    private const HEAD = [
        'format' => ['one', [1]],
        'source' => ['code', '/\Alesson-[a-z0-9-]{3,90}\z/', 97],
        'slug' => ['code', self::SLUG, 80],
        'language' => ['one', LessonNotation::LANGUAGES],
        'subject' => ['one', ['matematika', ...self::LANGUAGE_SUBJECTS]],
        'grade' => ['int', 1, 11],
        'quarter' => ['int', 1, 4],
        'minutes' => ['int', 10, 90],
        'title' => ['text', 3, 32],
        'summary' => ['text', 20, 160],
        'article?' => ['code', self::SLUG, 80],
        'counterpart?' => ['code', '/\Alesson-uz-[a-z0-9-]{3,}\z/', 97],
        'position?' => ['int', 1, 250],
        'sections' => ['list', 3, 6, ['text', 3, 28]],
        'art' => ['art'],
        'slides' => ['list', 8, 24, ['slide', self::KINDS]],
    ];

    private const LANGUAGE_HEAD = [
        'article?' => self::MATHS_ONLY,
        'slides' => ['list', 8, 24, ['slide', self::LANGUAGE_KINDS]],
    ] + self::HEAD;

    private const ART = [
        'file' => ['code', '/\A[a-z0-9-]{2,60}-v[0-9]{1,3}\.webp\z/', 70],
        'alt' => self::ALT,
        'free' => ['list', 4, 4, ['number', 0, 100]],
        'on?' => ['one', ['card', 'board', 'paper']],
    ];

    private const SLIDE = [
        'id' => ['code', self::SLUG, 80],
        'kind' => ['text', 1, 20],
        'section' => ['int', 0, 5],
        'title' => ['text', 2, 32],
        'art' => ['code', self::ART_KEY, 40],
        'notes?' => ['text', 1, 400],
    ];

    private const KINDS = [
        'cover' => ['text' => ['text', 1, 50]],
        'think' => [
            'text' => ['text', 3, 110],
            'answer' => ['text', 1, 100],
            'scene?' => ['scene', ['pile', ...LessonScenes::LIVE]],
            'alt?' => self::ALT,
        ],
        'goals' => ['items' => ['list', 2, 3, ['text', 1, 60]]],
        'explain' => [
            'lines' => ['list', 1, 3, ['text', 1, 56]],
            'scene?' => self::DRAWN_SCENES,
            'alt?' => self::ALT,
        ],
        'rule' => [
            'math' => ['text', 3, 26],
            'example?' => self::LANGUAGE_ONLY,
            'lines' => ['list', 1, 3, ['text', 1, 72]],
        ],
        'steps' => [
            'steps' => ['list', 2, 4, ['object', [
                'text' => ['text', 1, 70],
                'math?' => ['text', 3, 20],
                'example?' => self::LANGUAGE_ONLY,
                'at?' => ['int', 0, 40],
            ]]],
            'scene?' => self::DRAWN_SCENES,
            'alt?' => self::ALT,
        ],
        'quiz' => [
            'text' => ['text', 3, 60],
            'options' => ['list', 2, 4, ['object', [
                'text' => ['text', 1, 20],
                'correct?' => ['one', [true]],
                'why' => ['text', 1, 66],
            ]]],
            'proof?' => self::LANGUAGE_ONLY,
        ],
        'mistake' => [
            'text' => ['text', 3, 50],
            'wrong' => ['text', 3, 28],
            'right' => ['text', 3, 28],
            'why' => ['text', 1, 100],
            'scene?' => self::DRAWN_SCENES,
            'alt?' => self::ALT,
        ],
        'practice' => [
            'items' => ['list', 1, 3, ['object', [
                'text' => ['text', 3, 96],
                'answer' => ['text', 3, 28],
            ]]],
        ],
        'task' => [
            'text' => ['text', 3, 110],
            'minutes' => ['int', 1, 15],
        ],
        'game' => [
            'text' => ['text', 3, 80],
            'game' => ['object', [
                'source' => ['code', '/\A[a-z0-9-]{3,90}\z/', 90],
                'questions' => ['int', 1, 60],
            ]],
        ],
        'finish' => [
            'items' => ['list', 1, 3, ['text', 1, 58]],
            'homework?' => ['list', 1, 3, ['text', 3, 28]],
        ],
        'passage' => self::LANGUAGE_ONLY,
        'sort' => ['sort'],
        'build' => [
            'text' => ['text', 3, 90],
            'scene' => ['scene', LessonScenes::LIVE],
            'alt' => self::ALT,
            'why' => ['text', 1, 100],
        ],
        'cards' => self::CARDS,
    ];

    private const LANGUAGE_KINDS = [
        'think' => ['scene?' => self::MATHS_ONLY] + self::KINDS['think'],
        'explain' => ['scene?' => self::MATHS_ONLY] + self::KINDS['explain'],
        'rule' => [
            'example' => ['text', 1, 40],
            'math?' => self::MATHS_ONLY,
            'lines' => self::KINDS['rule']['lines'],
        ],
        'steps' => [
            'steps' => ['list', 2, 4, ['object', [
                'text' => ['text', 1, 70],
                'example?' => ['text', 1, 32],
                'math?' => self::MATHS_ONLY,
                'at?' => self::MATHS_ONLY,
            ]]],
            'scene?' => self::MATHS_ONLY,
        ] + self::KINDS['steps'],
        'quiz' => [
            'text' => ['text', 3, 80],
            'options' => ['list', 2, 4, ['object', [
                'text' => ['text', 1, 32],
                'correct?' => ['one', [true]],
                'why' => ['text', 1, 66],
            ]]],
            'proof?' => ['object', [
                'slide' => ['code', self::SLUG, 80],
                'line' => ['int', 1, 7],
            ]],
        ],
        'mistake' => [
            'wrong' => ['text', 1, 40],
            'right' => ['text', 1, 40],
            'scene?' => self::MATHS_ONLY,
        ] + self::KINDS['mistake'],
        'practice' => [
            'items' => ['list', 1, 3, ['object', [
                'text' => ['text', 3, 96],
                'answer' => ['text', 1, 60],
            ]]],
        ],
        'game' => self::MATHS_ONLY,
        'build' => self::MATHS_ONLY,
        'finish' => ['homework?' => ['list', 1, 3, ['text', 3, 60]]] + self::KINDS['finish'],
        'passage' => ['lines' => ['list', 2, 7, ['text', 3, 110]]],
    ] + self::KINDS;

    private const SORT = [
        'mode' => ['text', 1, 10],
        'text' => ['text', 3, 60],
        'hint?' => ['text', 3, 44],
        'why?' => ['text', 1, 100],
    ];

    private const SORT_MODES = [
        'baskets' => [
            'baskets' => ['list', 2, 3, ['text', 1, 18]],
            'items' => ['list', 4, 8, ['object', [
                'text' => ['text', 1, 40],
                'to' => ['int', 0, 2],
            ]]],
        ],
        'pairs' => [
            'items' => ['list', 3, 5, ['object', [
                'text' => ['text', 1, 40],
                'match' => ['text', 1, 40],
            ]]],
        ],
        'order' => [
            'items' => ['list', 3, 6, ['object', ['text' => ['text', 1, 40]]]],
        ],
    ];

    private const SCENES = [
        'groups' => [
            'type' => ['one', ['groups']],
            'total' => ['int', 1, 40],
            'size' => ['int', 1, 10],
            'made' => ['int', 1, 4],
            'hint?' => ['one', [true, false]],
            'item?' => ['one', self::ITEMS],
        ],
        'jumps' => [
            'type' => ['one', ['jumps']],
            'to' => ['int', 1, 40],
            'step' => ['int', 1, 10],
            'max' => ['int', 1, 40],
        ],
        'pile' => [
            'type' => ['one', ['pile']],
            'total' => ['int', 2, 36],
            'item' => ['one', self::ITEMS],
        ],
    ];

    private const CODE_FIELDS = ['source', 'slug', 'language', 'subject', 'article', 'file', 'on', 'id', 'kind', 'art', 'type', 'item', 'slide', 'sign', 'way', 'model', 'ask', 'mode', 'shape', 'show', 'unit', 'units', 'counterpart'];

    private const UNREADABLE = 'cannot be read as a calculation';

    private const QUOTATION = '/«[^»]*»|„[^“”]*[“”]|“[^”]*”/u';

    private const SHORTENED = '/(?<!\p{L})(Mr|Mrs|Ms|Dr|Sr|Sra)\./u';

    private LessonNotation $notation;

    public function __construct(
        private readonly MathsContent $maths,
        private readonly HomeCardPools $pools,
        private readonly LessonScenes $scenes,
    ) {
        $this->notation = LessonNotation::of(LessonNotation::BASE);
    }

    /**
     * @param  array<array-key, mixed>  $lesson
     * @return array{problems: list<string>, warnings: list<string>, unchecked: list<string>}
     */
    public function validate(array $lesson, bool $host = true): array
    {
        $words = in_array($lesson['subject'] ?? null, self::LANGUAGE_SUBJECTS, true);
        $language = $lesson['language'] ?? null;
        $this->notation = LessonNotation::of(is_string($language) ? $language : LessonNotation::BASE);
        $problems = $this->shapeProblems($lesson, ['object', $this->head($words)], '');

        if ($problems !== []) {
            return ['problems' => $problems, 'warnings' => [], 'unchecked' => []];
        }

        $problems = [
            ...$this->headProblems($lesson, $host),
            ...$this->artProblems($lesson),
            ...$this->orderProblems($lesson, $words),
        ];

        foreach ($this->texts($lesson) as $at => $text) {
            $problems = [...$problems, ...$this->textProblems($text, $at), ...$this->languageProblems($text, $at)];
        }

        $problems = [...$problems, ...$this->calculationProblems($lesson, $words)];
        $warnings = [];
        $unchecked = [];

        foreach ($lesson['slides'] as $index => $slide) {
            $at = "slides.{$index}";

            if (isset($slide['scene'])) {
                $problems = [...$problems, ...$this->sceneProblems($slide, $at), ...$this->notationProblems($slide, $at)];
            }

            if ($slide['kind'] === 'steps') {
                $problems = [...$problems, ...$this->stepProblems($slide, $at)];
            }

            if ($slide['kind'] === 'practice') {
                $problems = [...$problems, ...$this->practiceProblems($slide, $at)];
            }

            if ($slide['kind'] === 'cards') {
                [$found, $checked] = $this->cardProblems($slide, $at);
                $problems = [...$problems, ...$found];

                if (! $checked || $words) {
                    $unchecked[] = "cards: {$slide['id']}: {$this->answer($slide, $lesson['slides'])}";
                }
            }

            if ($slide['kind'] === 'quiz') {
                [$found, $checked] = $this->quizProblems($slide, $at);
                $problems = [...$problems, ...$found];

                if (! $checked && ! $words) {
                    $unchecked[] = "quiz: {$slide['id']}";
                }
            }

            if (isset($slide['proof'])) {
                $problems = [...$problems, ...$this->proofProblems($lesson['slides'], $index, "{$at}.proof")];
            }

            if ($slide['kind'] === 'mistake' && $slide['wrong'] === $slide['right']) {
                $problems[] = "{$at}: wrong and right must differ";
            }

            if ($slide['kind'] === 'passage') {
                $problems = [...$problems, ...$this->passageProblems($slide, $lesson['grade'], $at)];
            }

            if ($slide['kind'] === 'sort') {
                $problems = [...$problems, ...$this->sortProblems($slide, $at)];
            }

            if ($slide['kind'] === 'sort' || ($words && in_array($slide['kind'], ['quiz', 'mistake', 'practice'], true))) {
                $unchecked[] = "{$slide['kind']}: {$slide['id']}: {$this->answer($slide, $lesson['slides'])}";
            }

            if ($host && $slide['kind'] === 'game') {
                [$found, $warned] = $this->gameProblems($lesson, $slide['game'], "{$at}.game");
                $problems = [...$problems, ...$found];
                $warnings = [...$warnings, ...$warned];
            }
        }

        return ['problems' => $problems, 'warnings' => $warnings, 'unchecked' => $unchecked];
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    private function head(bool $words): array
    {
        $language = $this->notation->language;
        $head = $words ? self::LANGUAGE_HEAD : self::HEAD;
        $refused = ['refused', "is refused in the language {$language}"];

        if (! $this->notation->quarters) {
            unset($head['quarter']);
            $head['quarter?'] = $refused;
        }

        $head[$language === LessonNotation::BASE ? 'counterpart?' : 'article?'] = $refused;

        return $head;
    }

    /**
     * @param  array<int, mixed>  $shape
     * @return list<string>
     */
    private function shapeProblems(mixed $value, array $shape, string $at): array
    {
        return match ($shape[0]) {
            'text' => $this->textShapeProblems($value, $shape[1], $shape[2], $at),
            'code' => is_string($value) && strlen($value) <= $shape[2] && preg_match($shape[1], $value) === 1
                ? [] : ["{$at}: is not in the allowed form"],
            'int' => is_int($value) && $value >= $shape[1] && $value <= $shape[2]
                ? [] : ["{$at}: must be a whole number from {$shape[1]} to {$shape[2]}"],
            'number' => (is_int($value) || is_float($value)) && $value >= $shape[1] && $value <= $shape[2]
                ? [] : ["{$at}: must be a number from {$shape[1]} to {$shape[2]}"],
            'one' => in_array($value, $shape[1], true)
                ? [] : ["{$at}: must be ".implode(' or ', array_map(fn (mixed $allowed): string => (string) json_encode($allowed, JSON_UNESCAPED_UNICODE), $shape[1]))],
            'refused' => ["{$at}: {$shape[1]}"],
            'weight' => $value === 'x' || (is_int($value) && $value >= 1 && $value <= 20)
                ? [] : ["{$at}: must be a whole number from 1 to 20 or \"x\""],
            'list' => $this->listProblems($value, $shape[1], $shape[2], $shape[3], $at),
            'object' => $this->objectProblems($value, $shape[1], $at),
            'art' => $this->artShapeProblems($value, $at),
            'slide' => $this->slideShapeProblems($value, $shape[1], $at),
            'scene' => $this->sceneShapeProblems($value, $shape[1], $at),
            default => throw new LogicException('unknown shape'),
        };
    }

    /**
     * @return list<string>
     */
    private function textShapeProblems(mixed $value, int $least, int $most, string $at): array
    {
        if (! is_string($value)) {
            return ["{$at}: must be text"];
        }

        $length = mb_strlen($value);

        return $length < $least || $length > $most ? ["{$at}: must be {$least} to {$most} characters, has {$length}"] : [];
    }

    /**
     * @param  array<int, mixed>  $shape
     * @return list<string>
     */
    private function listProblems(mixed $value, int $least, int $most, array $shape, string $at): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return ["{$at}: must be a list"];
        }

        $count = count($value);
        $problems = $count < $least || $count > $most ? ["{$at}: must hold {$least} to {$most} entries, has {$count}"] : [];

        foreach ($value as $index => $entry) {
            $problems = [...$problems, ...$this->shapeProblems($entry, $shape, "{$at}.{$index}")];
        }

        return $problems;
    }

    /**
     * @param  array<string, array<int, mixed>>  $fields
     * @return list<string>
     */
    private function objectProblems(mixed $value, array $fields, string $at): array
    {
        if (! is_array($value) || array_is_list($value)) {
            return [($at === '' ? 'lesson' : $at).': must be an object'];
        }

        $problems = [];
        $known = [];
        $prefix = $at === '' ? '' : "{$at}.";

        foreach ($fields as $field => $shape) {
            $name = rtrim($field, '?');
            $known[] = $name;

            if (array_key_exists($name, $value)) {
                $problems = [...$problems, ...$this->shapeProblems($value[$name], $shape, $prefix.$name)];
            } elseif (! str_ends_with($field, '?')) {
                $problems[] = "{$prefix}{$name}: is missing";
            }
        }

        foreach (array_diff(array_map('strval', array_keys($value)), $known) as $unknown) {
            $problems[] = "{$prefix}{$unknown}: is unknown";
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function artShapeProblems(mixed $value, string $at): array
    {
        if (! is_array($value) || array_is_list($value)) {
            return ["{$at}: must be an object"];
        }

        $problems = count($value) > 24 ? ["{$at}: must hold at most 24 pictures"] : [];

        foreach ($value as $key => $picture) {
            if (preg_match(self::ART_KEY, (string) $key) !== 1) {
                $problems[] = "{$at}.{$key}: is not a usable picture key";
            }

            $problems = [...$problems, ...$this->objectProblems($picture, self::ART, "{$at}.{$key}")];
        }

        return $problems;
    }

    /**
     * @param  array<string, array<array-key, mixed>>  $kinds
     * @return list<string>
     */
    private function slideShapeProblems(mixed $value, array $kinds, string $at): array
    {
        $kind = is_array($value) ? ($value['kind'] ?? null) : null;

        if (! is_string($kind) || ! isset($kinds[$kind])) {
            return ["{$at}.kind: must be one of ".implode(', ', array_keys(self::KINDS))];
        }

        $fields = $kinds[$kind];

        if (($fields[0] ?? null) === 'refused') {
            return ["{$at}.kind: {$kind} {$fields[1]}"];
        }

        if ($kind === 'sort') {
            $mode = $value['mode'] ?? null;

            if (! is_string($mode) || ! isset(self::SORT_MODES[$mode])) {
                return ["{$at}.mode: must be one of ".implode(', ', array_keys(self::SORT_MODES))];
            }

            $fields = self::SORT + self::SORT_MODES[$mode];
        }

        $problems = $this->objectProblems($value, self::SLIDE + $fields, $at);

        if (isset($value['scene']) !== isset($value['alt'])) {
            $problems[] = "{$at}: scene and alt must stand together";
        }

        return $problems;
    }

    /**
     * @param  list<string>  $types
     * @return list<string>
     */
    private function sceneShapeProblems(mixed $value, array $types, string $at): array
    {
        $type = is_array($value) ? ($value['type'] ?? null) : null;

        if (! is_string($type) || ! in_array($type, $types, true)) {
            return ["{$at}.type: must be one of ".implode(', ', $types).' on this slide'];
        }

        return $this->objectProblems($value, self::SCENES[$type] ?? $this->scenes->fields($type), $at);
    }

    /**
     * @param  array<string, mixed>  $lesson
     * @return list<string>
     */
    private function headProblems(array $lesson, bool $host): array
    {
        $problems = [];

        if ($host && EducationGrade::query()->where('number', $lesson['grade'])->count() !== 1) {
            $problems[] = "grade: {$lesson['grade']} must match exactly one grade";
        }

        if ($host && EducationSubject::query()->where('code', $lesson['subject'])->count() !== 1) {
            $problems[] = "subject: {$lesson['subject']} must match exactly one subject";
        }

        if (isset($lesson['article']) && $this->maths->topic($lesson['article']) === null) {
            $problems[] = "article: {$lesson['article']} is not in the maths content";
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $lesson
     * @return list<string>
     */
    private function artProblems(array $lesson): array
    {
        $problems = [];
        $used = array_column($lesson['slides'], 'art');

        foreach ($lesson['art'] as $key => $picture) {
            $at = "art.{$key}";
            [$left, $top, $width, $height] = $picture['free'];

            if (! in_array((string) $key, $used, true)) {
                $problems[] = "{$at}: is used by no slide";
            }

            if (! is_file(public_path('images/lessons/'.$picture['file']))) {
                $problems[] = "{$at}.file: {$picture['file']} is not in public/images/lessons";
            }

            if (round($left + $width, 6) > 100 || round($top + $height, 6) > 100 || $height <= 0) {
                $problems[] = "{$at}.free: must lie inside the slide";
            }

            if ($width < 40) {
                $problems[] = "{$at}.free: must be at least 40 percent wide";
            }
        }

        foreach ($lesson['slides'] as $index => $slide) {
            if (! isset($lesson['art'][$slide['art']])) {
                $problems[] = "slides.{$index}.art: {$slide['art']} is not in art";
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $lesson
     * @return list<string>
     */
    private function orderProblems(array $lesson, bool $words): array
    {
        $slides = $lesson['slides'];
        $kinds = array_column($slides, 'kind');
        $problems = [];
        $seen = [];
        $before = 0;

        if ($kinds[0] !== 'cover') {
            $problems[] = 'slides.0.kind: the first slide must be cover';
        }

        if ($kinds[count($kinds) - 1] !== 'finish') {
            $problems[] = 'slides.'.(count($kinds) - 1).'.kind: the last slide must be finish';
        }

        foreach ([['quiz'], $words ? ['practice', 'sort'] : ['practice']] as $needed) {
            if (array_intersect($needed, $kinds) === []) {
                $problems[] = 'slides: at least one '.implode(' or ', $needed).' is needed';
            }
        }

        foreach ($slides as $index => $slide) {
            if (isset($seen[$slide['id']])) {
                $problems[] = "slides.{$index}.id: {$slide['id']} is used twice";
            }

            if ($slide['section'] >= count($lesson['sections'])) {
                $problems[] = "slides.{$index}.section: {$slide['section']} is not in sections";
            }

            if ($slide['section'] < $before) {
                $problems[] = "slides.{$index}.section: sections must rise";
            }

            $seen[$slide['id']] = true;
            $before = $slide['section'];
        }

        return $problems;
    }

    /**
     * @param  array<array-key, mixed>  $node
     * @return array<string, string>
     */
    private function texts(array $node, string $at = ''): array
    {
        $texts = [];

        foreach ($node as $key => $value) {
            $path = ltrim("{$at}.{$key}", '.');

            if (is_array($value)) {
                $texts += $this->texts($value, $path);
            } elseif (is_string($value) && ! in_array($key, self::CODE_FIELDS, true)) {
                $texts[$path] = $value;
            }
        }

        return $texts;
    }

    /**
     * @return list<string>
     */
    private function textProblems(string $text, string $at): array
    {
        $rules = [
            '/<[\p{L}\/!]/u' => 'HTML is not allowed',
            '/[\x{2018}\x{2019}\x{201B}\x{02BB}\x{02BC}\x{00B4}\x{2032}]/u' => 'only the plain apostrophe is allowed',
            '/  |\A | \z/' => 'has a double space or a space at an end',
            '/[^\S ]|\p{C}/u' => 'has a line break or an invisible character',
            '/\d\s*[-–]\s*\d|\s[-]\s|(^|[\s(`=])-\d/u' => 'minus is written −',
            '/[×÷]/u' => 'multiplication is written · and division :',
            '/(?<!\d)\d{1,3}( \d{3})+(?!\d)/' => 'thousands are written without a space',
        ];
        $problems = [];

        foreach ($rules as $pattern => $message) {
            if (preg_match($pattern, $text) === 1) {
                $problems[] = "{$at}: {$message}";
            }
        }

        if (substr_count($text, '`') % 2 !== 0) {
            $problems[] = "{$at}: a backtick has no pair";
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function languageProblems(string $text, string $at): array
    {
        $notation = $this->notation;
        $foreign = '/\d(?!s\b)\s*('.LessonNotation::either($notation->foreignUnits()).')(?![\p{L}\p{N}\'²])/u';
        $problems = preg_match($foreign, $text, $unit) === 1 ? ["{$at}: {$unit[1]} is not a unit of the language {$notation->language}"] : [];

        if ($notation->language === LessonNotation::BASE) {
            return $problems;
        }

        if (in_array($at, ['title', 'summary'], true) && preg_match('/[+−·×÷=<>]|\d\s*:\s*\d/u', $text) === 1) {
            $problems[] = "{$at}: may hold no sign of a calculation";
        }

        if ($notation->largest !== null && preg_match('/\d[.,]\d/', $text) === 1) {
            $problems[] = "{$at}: decimal numbers are refused in the language {$notation->language}";
        }

        if ($notation->largest !== null && array_filter($this->numbers($text), fn (string $number): bool => (int) $number > $notation->largest) !== []) {
            $problems[] = "{$at}: numbers go up to {$notation->largest} in the language {$notation->language}";
        }

        if (preg_match('/[\d)?]\s*:[\d(?]/', (string) preg_replace('/(?<!\d)([01]?\d|2[0-3]):[0-5]\d(?!\d)/', '', $text)) === 1) {
            $problems[] = "{$at}: division is written with a space on both sides of :";
        }

        if (preg_match('/\.scene\.(?!names\.)/', $at) === 1) {
            return $problems;
        }

        $russian = $notation->language === 'ru';

        if (preg_match($russian ? '/\p{Latin}/u' : '/\p{Cyrillic}/u', (string) preg_replace('/'.LessonNotation::REMAINDER.'/u', '', $text)) === 1) {
            $problems[] = "{$at}: ".($russian ? 'Latin' : 'Cyrillic')." letters are refused in the language {$notation->language}";
        }

        $prose = (string) preg_replace('/`[^`]*`/', '', $text);

        foreach ($notation->language === 'es' ? ['¿' => '?', '¡' => '!'] : [] as $opens => $closes) {
            if (substr_count($prose, $opens) !== substr_count($prose, $closes)) {
                $problems[] = "{$at}: {$opens} and {$closes} must stand in pairs";
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function numbers(string $text): array
    {
        preg_match_all('/\d+/', $text, $found);

        return $found[0];
    }

    /**
     * @param  array<string, mixed>  $slide
     * @return list<string>
     */
    private function notationProblems(array $slide, string $at): array
    {
        [$language, $largest] = [$this->notation->language, $this->notation->largest];
        $scene = $slide['scene'];
        $problems = [];

        if ($language !== LessonNotation::BASE) {
            $units = explode(' ', (string) ($scene['units'] ?? $scene['unit'] ?? ''));

            foreach (array_diff($units, ['', ...array_keys($this->notation->units)]) as $unit) {
                $problems[] = "{$at}.scene: {$unit} is not a unit of the language {$language}";
            }
        }

        array_walk_recursive($scene, function (mixed $value) use ($at, $largest, $language, &$problems): void {
            if ($largest !== null && is_int($value) && abs($value) > $largest) {
                $problems[] = "{$at}.scene: numbers go up to {$largest} in the language {$language}";
            }
        });

        $pair = match (true) {
            $scene['type'] === 'groups' => [$scene['size'], $scene['made']],
            $scene['type'] === 'jumps' => [$scene['step'], intdiv($scene['to'], $scene['step'])],
            $scene['type'] === 'grid' && $scene['show'] === 'area' => [$scene['w'], $scene['h']],
            $scene['type'] === 'bar' && $scene['model'] === 'times' => [$scene['one'] ?? 0, $scene['times'] ?? 0],
            default => [0, 0],
        };
        [$size, $times] = $pair;

        if ($size === $times) {
            return $problems;
        }

        $right = array_map('strval', $this->notation->timesFirst ? [$times, $size] : [$size, $times]);

        foreach ($this->texts($slide) as $field => $text) {
            preg_match_all('/(?<![\d,\/])(?=(\d+)(?:\s*[\p{L}²]+)?\s*·\s*(\d+)(?![\d,\/]))/u', $text, $found, PREG_SET_ORDER);

            foreach ($found as [, $first, $second]) {
                if ([$second, $first] === $right) {
                    $problems[] = "{$at}.{$field}: {$first} · {$second} must be written ".implode(' · ', $right)." in the language {$language}";
                }
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $lesson
     * @return list<string>
     */
    private function calculationProblems(array $lesson, bool $words): array
    {
        [$fields, $asking, $options] = $this->calculationPlaces($lesson['slides'], $words);
        $problems = [];

        foreach ($this->texts($lesson) as $at => $text) {
            $bare = ! $words && (array_key_exists($at, $fields) || in_array($at, $options, true) || preg_match('/\.homework\.\d+\z/', $at) === 1);
            $problems = [...$problems, ...$this->fractionProblems($text, $bare, $at)];

            if (array_key_exists($at, $fields)) {
                $problems = [...$problems, ...$this->fieldProblems($text, $fields[$at], $at)];

                continue;
            }

            foreach ($this->pieces($text) as $piece) {
                $problems = [...$problems, ...$this->pieceProblems($piece, in_array($at, $asking, true), $at)];
            }

            if (! in_array($at, $options, true) && preg_match('/[=<>]/', (string) preg_replace('/`[^`]*`/', '', $text)) === 1) {
                $problems[] = "{$at}: a calculation must stand between backticks";
            }
        }

        return $problems;
    }

    /**
     * @return list<string>
     */
    private function fractionProblems(string $text, bool $bare, string $at): array
    {
        if (! $bare && preg_match('/\d\s*\/\s*\d/', (string) preg_replace('/`[^`]*`/', '`', $text)) === 1) {
            return ["{$at}: a fraction must stand between backticks"];
        }

        $rest = (string) preg_replace('/'.LessonText::FRACTION.'/', '', $bare ? $text : implode(' ', $this->pieces($text)));

        return preg_match('/[\d?]\s*\/\s*[\d?]/', $rest) === 1
            ? ["{$at}: a fraction is two whole numbers from 1 to 100, written 3/4"] : [];
    }

    /**
     * @param  list<array<string, mixed>>  $slides
     * @return array{array<string, bool>, list<string>, list<string>}
     */
    private function calculationPlaces(array $slides, bool $words): array
    {
        $fields = [];
        $asking = [];
        $options = [];

        foreach ($slides as $index => $slide) {
            $at = "slides.{$index}";

            if ($slide['kind'] === 'rule') {
                $fields["{$at}.math"] = true;
            }

            if ($slide['kind'] === 'mistake' && ! $words) {
                $fields["{$at}.wrong"] = false;
                $fields["{$at}.right"] = true;
            }

            foreach ($slide['steps'] ?? [] as $step => $entry) {
                $fields["{$at}.steps.{$step}.math"] = true;
            }

            if (in_array($slide['kind'], ['quiz', 'think', 'build'], true)) {
                $asking[] = "{$at}.text";
            }

            if ($slide['kind'] === 'cards') {
                foreach ($slide['items'] as $item => $entry) {
                    $asking[] = "{$at}.items.{$item}.text";
                    $options[] = "{$at}.items.{$item}.answer";
                }
            }

            foreach ($slide['options'] ?? [] as $option => $entry) {
                $options[] = "{$at}.options.{$option}.text";
            }

            if ($slide['kind'] === 'practice') {
                foreach ($slide['items'] as $item => $entry) {
                    if (! $words) {
                        $fields["{$at}.items.{$item}.answer"] = true;
                    }

                    $asking[] = "{$at}.items.{$item}.text";
                }
            }

            foreach ($slide['homework'] ?? [] as $line => $entry) {
                $asking[] = "{$at}.homework.{$line}";
            }
        }

        return [$fields, $asking, $options];
    }

    /**
     * @return list<string>
     */
    private function fieldProblems(string $text, bool $expected, string $at): array
    {
        if (preg_match('/[=<>]/', $text) !== 1) {
            return ["{$at}: must hold one of =, < or >"];
        }

        if (str_contains($text, '?')) {
            return ["{$at}: must be solved, without ?"];
        }

        return match ($this->holds($text)) {
            null => ["{$at}: '{$text}' ".self::UNREADABLE],
            $expected => [],
            default => ["{$at}: '{$text}' is ".($expected ? 'not true' : 'true, but must be wrong')],
        };
    }

    /**
     * @return list<string>
     */
    private function pieceProblems(string $piece, bool $mayAsk, string $at): array
    {
        $signed = preg_match('/[=<>]/', $piece) === 1;

        if (preg_match('/(?<!\d)\d{1,2}:\d{2}(?!\d)/', $piece) === 1) {
            return ["{$at}: '{$piece}' looks like a time, which stands without backticks"];
        }

        if (str_contains($piece, '?')) {
            if (! $mayAsk) {
                return ["{$at}: '{$piece}' may not hold ? here"];
            }

            if (! $signed || substr_count($piece, '?') !== 1) {
                return ["{$at}: '{$piece}' must hold one ? and one of =, < or >"];
            }

            $tried = ['7', ...array_map(fn (string $unit): string => "7 {$unit}", LessonMeasures::units($this->notation->canonical(str_replace('?', '7', $piece))))];
            $read = array_filter($tried, fn (string $number): bool => $this->holds(str_replace('?', $number, $piece)) !== null);

            return $read === [] ? ["{$at}: '{$piece}' ".self::UNREADABLE] : [];
        }

        if (! $signed) {
            return $this->holds("{$piece} = {$piece}") === null ? ["{$at}: '{$piece}' ".self::UNREADABLE] : [];
        }

        return match ($this->holds($piece)) {
            null => ["{$at}: '{$piece}' ".self::UNREADABLE],
            true => [],
            false => ["{$at}: '{$piece}' is not true"],
        };
    }

    private function filled(string $asked, string $answer): string
    {
        $plain = preg_match('/\A\d+([\/,]\d+)?(\s*\(qold\.\s*\d+\))?\z/', $answer) === 1;

        return str_replace('?', $plain ? $answer : "({$answer})", $asked);
    }

    private function holds(string $calculation): ?bool
    {
        try {
            $plain = LessonMeasures::plain($this->notation->canonical($calculation));

            if (preg_match('/\d{10}/', implode(' ', $plain)) === 1) {
                return null;
            }

            return ! in_array(false, array_map(MathsCalculation::holds(...), $plain), true);
        } catch (InvalidArgumentException|TypeError) {
            return null;
        }
    }

    /**
     * @return list<string>
     */
    private function pieces(string $text): array
    {
        preg_match_all('/`([^`]*)`/', $text, $found);

        return $found[1];
    }

    /**
     * @return list<string>
     */
    private function questions(string $text): array
    {
        return array_values(array_filter($this->pieces($text), fn (string $piece): bool => str_contains($piece, '?')));
    }

    /**
     * @param  array<string, mixed>  $slide
     * @return list<string>
     */
    private function practiceProblems(array $slide, string $at): array
    {
        $problems = [];

        foreach ($slide['items'] as $index => $item) {
            $asked = $this->questions($item['text']);

            if (count($asked) > 1) {
                $problems[] = "{$at}.items.{$index}.text: must ask one calculation";
            }

            if (count($asked) === 1 && ! $this->answers($asked[0], $item['answer'])) {
                $problems[] = "{$at}.items.{$index}.answer: must be '{$asked[0]}' with the ? filled in";
            }
        }

        return $problems;
    }

    private function answers(string $asked, string $answer): bool
    {
        $asked = str_replace(' ', '', $asked);
        [$before, $after] = explode('?', $asked, 2);
        $pattern = '/\A'.preg_quote($before, '/').'([^=<>]+)'.preg_quote($after, '/').'\z/u';

        if (preg_match($pattern, str_replace(' ', '', $answer), $match) !== 1) {
            return false;
        }

        if (preg_match('/\A\d+([\/,]\d+)?(\(qold\.\d+\))?\z/', $match[1]) === 1) {
            return true;
        }

        $sides = (array) preg_split('/[=<>]/', $asked);

        return in_array('?', $sides, true) && ! in_array($match[1], $sides, true);
    }

    /**
     * @param  array<string, mixed>  $slide
     * @return array{list<string>, bool}
     */
    private function quizProblems(array $slide, string $at): array
    {
        $right = count(array_filter($slide['options'], fn (array $option): bool => isset($option['correct'])));
        $problems = $right === 1 ? [] : ["{$at}.options: exactly one must be correct, {$right} are"];
        $asked = $this->questions($slide['text']);

        if (count($asked) !== 1) {
            return [$problems, false];
        }

        foreach ($slide['options'] as $index => $option) {
            $text = trim(str_replace('`', '', $option['text']));
            $holds = $this->holds($this->filled($asked[0], $text));
            $correct = isset($option['correct']);

            if ($holds === null) {
                $problems[] = "{$at}.options.{$index}: '{$text}' in place of ? ".self::UNREADABLE;
            } elseif ($holds !== $correct) {
                $problems[] = "{$at}.options.{$index}: '{$text}' in place of ? is ".($holds ? 'true, but not marked correct' : 'not true, but marked correct');
            }
        }

        return [$problems, true];
    }

    /**
     * @param  list<array<string, mixed>>  $slides
     * @return list<string>
     */
    private function proofProblems(array $slides, int $index, string $at): array
    {
        ['slide' => $id, 'line' => $line] = $slides[$index]['proof'];
        $earlier = array_column(array_slice($slides, 0, $index), null, 'id');

        if (($earlier[$id]['kind'] ?? null) !== 'passage') {
            return ["{$at}.slide: {$id} is not an earlier passage"];
        }

        $count = count($earlier[$id]['lines']);

        return $line > $count ? ["{$at}.line: {$id} has only {$count} lines, not {$line}"] : [];
    }

    /**
     * @param  array<string, mixed>  $slide
     * @return list<string>
     */
    private function passageProblems(array $slide, int $grade, string $at): array
    {
        $most = self::PASSAGE_WORDS[$grade] ?? self::PASSAGE_WORDS_ABOVE;
        $count = (int) preg_match_all('/[^\s]*[\p{L}\p{N}][^\s]*/u', implode(' ', $slide['lines']));
        $problems = $count > $most ? ["{$at}.lines: must hold at most {$most} words in grade {$grade}, has {$count}"] : [];

        $counted = $this->notation->language === 'de' ? '(?<!\d)' : '';

        foreach ($slide['lines'] as $index => $line) {
            $unquoted = (string) preg_replace([self::QUOTATION, self::SHORTENED], ['«»', '$1'], $line);

            if (preg_match('/(?<![\s.]\p{Lu})(?<!\A\p{Lu})(?:'.$counted.'\.|[!?…])\s+[«–¿¡]*\s*\p{Lu}/u', $unquoted) === 1) {
                $problems[] = "{$at}.lines.{$index}: must hold one sentence";
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $slide
     * @return list<string>
     */
    private function sortProblems(array $slide, string $at): array
    {
        $problems = [];

        if ($slide['mode'] === 'baskets') {
            foreach ($slide['items'] as $index => $item) {
                if (! isset($slide['baskets'][$item['to']])) {
                    $problems[] = "{$at}.items.{$index}.to: {$item['to']} is not in baskets";
                }
            }

            foreach (array_diff_key($slide['baskets'], array_flip(array_column($slide['items'], 'to'))) as $index => $name) {
                $problems[] = "{$at}.baskets.{$index}: {$name} stays empty";
            }

            return $problems;
        }

        $seen = [];

        foreach ($slide['items'] as $index => $item) {
            foreach ($item as $field => $text) {
                if (in_array($text, $seen, true)) {
                    $problems[] = "{$at}.items.{$index}.{$field}: '{$text}' is used twice";
                }

                $seen[] = $text;
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $slide
     * @param  list<array<string, mixed>>  $slides
     */
    private function answer(array $slide, array $slides): string
    {
        return match ($slide['kind']) {
            'quiz' => implode(', ', array_column(array_filter($slide['options'], fn (array $option): bool => isset($option['correct'])), 'text')).$this->quotation($slide, $slides),
            'mistake' => "{$slide['right']} (wrong: {$slide['wrong']})",
            'practice' => implode('; ', array_column($slide['items'], 'answer')),
            'cards' => implode('; ', array_map(fn (array $item): string => "{$item['text']} – {$item['answer']}", $slide['items'])),
            default => $this->sorted($slide),
        };
    }

    /**
     * @param  array<string, mixed>  $slide
     * @param  list<array<string, mixed>>  $slides
     */
    private function quotation(array $slide, array $slides): string
    {
        $proof = $slide['proof'] ?? null;
        $line = $proof === null ? null : (array_column($slides, null, 'id')[$proof['slide']]['lines'][$proof['line'] - 1] ?? null);

        return $line === null ? '' : " (in the text: {$line})";
    }

    /**
     * @param  array<string, mixed>  $slide
     */
    private function sorted(array $slide): string
    {
        return match ($slide['mode']) {
            'baskets' => implode('; ', array_map(
                fn (string $name, int $basket): string => "{$name}: ".implode(', ', array_column(array_filter($slide['items'], fn (array $item): bool => $item['to'] === $basket), 'text')),
                $slide['baskets'],
                array_keys($slide['baskets']),
            )),
            'pairs' => implode('; ', array_map(fn (array $item): string => "{$item['text']} – {$item['match']}", $slide['items'])),
            default => implode('; ', array_column($slide['items'], 'text')),
        };
    }

    /**
     * @param  array<string, mixed>  $slide
     * @return list<string>
     */
    private function sceneProblems(array $slide, string $at): array
    {
        return match ($slide['scene']['type']) {
            'groups' => $this->groupsProblems($slide, "{$at}.scene"),
            'jumps' => $this->jumpsProblems($slide, "{$at}.scene"),
            'pile' => [],
            default => $this->scenes->problems($slide, $this->calculations($slide), "{$at}.scene"),
        };
    }

    /**
     * @param  array<string, mixed>  $slide
     * @return list<string>
     */
    private function calculations(array $slide): array
    {
        unset($slide['wrong'], $slide['scene']);
        $fields = array_filter([$slide['right'] ?? '', ...array_column($slide['steps'] ?? [], 'math')]);
        $pieces = array_merge([], ...array_map($this->pieces(...), $this->slideTexts($slide)));

        return array_map($this->notation->canonical(...), array_values(array_filter([...$fields, ...$pieces], fn (string $piece): bool => preg_match('/[+−·:=<>]/u', $piece) === 1)));
    }

    /**
     * @param  array<string, mixed>  $slide
     * @return list<string>
     */
    private function stepProblems(array $slide, string $at): array
    {
        $type = $slide['scene']['type'] ?? null;
        $live = in_array($type, LessonScenes::LIVE, true);
        $most = $type === 'jumps' ? (int) ceil($slide['scene']['to'] / $slide['scene']['step']) : null;
        $stops = array_filter(array_column($slide['steps'], 'at'), 'is_int');
        $problems = [];
        $before = 0;

        if ($live && $stops === []) {
            $problems[] = "{$at}.steps: at least one step must hold at, or the scene never moves";
        }

        foreach ($slide['steps'] as $index => $step) {
            if (! isset($step['at'])) {
                continue;
            }

            if (! $live && $most === null) {
                $problems[] = "{$at}.steps.{$index}.at: needs a scene of jumps, ".implode(', ', LessonScenes::LIVE);
            } elseif ($most !== null && $step['at'] > $most) {
                $problems[] = "{$at}.steps.{$index}.at: the scene has only {$most} jumps";
            } elseif ($step['at'] < $before) {
                $problems[] = "{$at}.steps.{$index}.at: must not fall, {$before} stands before it";
            }

            $before = max($before, $step['at']);
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $slide
     * @return array{list<string>, bool}
     */
    private function cardProblems(array $slide, string $at): array
    {
        $problems = count($slide['items']) % 2 === 0 ? [] : ["{$at}.items: must hold 4, 6 or 8 cards, has ".count($slide['items'])];
        $checked = true;

        foreach ($slide['items'] as $index => $item) {
            $asked = $this->questions($item['text']);

            if (count($asked) > 1) {
                $problems[] = "{$at}.items.{$index}.text: must ask one calculation";

                continue;
            }

            if ($asked === []) {
                $checked = false;

                continue;
            }

            $answer = trim(str_replace('`', '', $item['answer']));
            $holds = preg_match('/[=<>]/', $answer) === 1
                ? $this->answers($asked[0], $answer) && $this->holds($answer) === true
                : $this->holds($this->filled($asked[0], $answer)) === true;

            if (! $holds) {
                $problems[] = "{$at}.items.{$index}.answer: '{$answer}' does not make '{$asked[0]}' true";
            }
        }

        return [$problems, $checked];
    }

    /**
     * @param  array<string, mixed>  $slide
     * @return list<string>
     */
    private function groupsProblems(array $slide, string $at): array
    {
        ['total' => $total, 'size' => $size, 'made' => $made] = $slide['scene'];
        $hint = $slide['scene']['hint'] ?? false;
        $rest = $total - $made * $size;
        $loose = $hint ? $rest - $size : $rest;
        $most = ($hint ? 2 : 3) + (in_array($size, [2, 4, 6], true) ? 1 : 0);
        $problems = [];

        if ($made > $most) {
            $problems[] = "{$at}.made: at most {$most} groups of {$size} can be drawn";
        }

        if ($loose < 0 || $loose >= $size) {
            $problems[] = $hint
                ? "{$at}: the rest must be from size to 2 · size − 1"
                : "{$at}: the rest must be from 0 to size − 1";
        }

        if ($loose > 6) {
            $problems[] = "{$at}: at most 6 loose things can be drawn";
        }

        if ($hint && $slide['kind'] !== 'mistake') {
            $problems[] = "{$at}.hint: is allowed only on a mistake slide";
        }

        if ($problems !== [] || $this->divisions($this->slideTexts($slide)) === []) {
            return $problems;
        }

        if (! $hint) {
            return $this->hasDivision($this->slideTexts($slide), $total, $size, $made, $rest)
                ? [] : ["{$at}: no division on the slide is {$total} : {$size} = {$made} with the rest {$rest}"];
        }

        if (! $this->hasDivision([$slide['wrong']], $total, $size, $made, $rest)) {
            $problems[] = "{$at}: wrong must be {$total} : {$size} = {$made} with the rest {$rest}";
        }

        if (! $this->hasDivision([$slide['right']], $total, $size, $made + 1, $loose)) {
            $problems[] = "{$at}: right must be {$total} : {$size} = ".($made + 1)." with the rest {$loose}";
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $slide
     * @return list<string>
     */
    private function jumpsProblems(array $slide, string $at): array
    {
        ['to' => $to, 'step' => $step, 'max' => $max] = $slide['scene'];
        $divisions = $this->divisions($this->slideTexts($slide));
        $problems = [];

        if ($to > $max) {
            $problems[] = "{$at}.to: must lie on the line, at most {$max}";
        }

        if ($step * 1040 / $max < 80) {
            $problems[] = "{$at}.step: the numbers under the line would overlap";
        }

        if ($divisions !== [] && ! in_array([(string) $to, (string) $step], array_map(fn (array $division): array => array_slice($division, 0, 2), $divisions), true)) {
            $problems[] = "{$at}: no division on the slide is {$to} : {$step}";
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $slide
     * @return list<string>
     */
    private function slideTexts(array $slide): array
    {
        unset($slide['notes'], $slide['alt']);

        return array_values($this->texts($slide));
    }

    /**
     * @param  list<string>  $texts
     * @return list<array{string, string, string|null, string}>
     */
    private function divisions(array $texts): array
    {
        $divisions = [];

        foreach ($texts as $text) {
            preg_match_all('/(?<![\d,\/])(\d+(?:,\d+)?)\s*:\s*(\d+(?:,\d+)?)(?:\s*=\s*(\d+(?:,\d+)?)(?:\s*\(qold\.\s*(\d+)\))?)?/u', $text, $found, PREG_SET_ORDER);

            foreach ($found as $division) {
                $divisions[] = [$division[1], $division[2], $division[3] ?? null, $division[4] ?? '0'];
            }
        }

        return $divisions;
    }

    /**
     * @param  list<string>  $texts
     */
    private function hasDivision(array $texts, int $total, int $size, int $made, int $rest): bool
    {
        return in_array([(string) $total, (string) $size, (string) $made, (string) $rest], $this->divisions($texts), true);
    }

    /**
     * @param  array<string, mixed>  $lesson
     * @param  array{source: string, questions: int}  $game
     * @return array{list<string>, list<string>}
     */
    private function gameProblems(array $lesson, array $game, string $at): array
    {
        $source = $game['source'];
        $sets = ContentSet::query()
            ->where('owner_id', (int) config('edugames.official_sets.owner_id'))
            ->where('config->'.OfficialSetImporter::SOURCE_KEY, $source)
            ->with('subject:id,code')
            ->get();

        if ($sets->isEmpty()) {
            return [[], ["{$at}: {$source} is not on this host, so its questions were not compared and the lesson cannot be published"]];
        }

        if ($sets->count() > 1) {
            return [["{$at}: {$source} names more than one set"], []];
        }

        $set = $sets->first();
        $grades = EducationGrade::query()->whereIn('id', $set->selectedGradeIds())->pluck('number')->map(fn (mixed $number): int => (int) $number)->all();
        $same = [
            'game' => data_get($set->config, 'game_key') === GameContentService::GAME_TUG_OF_WAR,
            'language' => $set->language === $lesson['language'],
            'subject' => $set->subject?->code === $lesson['subject'],
            'grade' => $grades === [$lesson['grade']],
            'number of questions' => $set->items_count === $game['questions'],
        ];
        $problems = [];

        foreach (array_keys($same, false, true) as $name) {
            $problems[] = "{$at}: {$source} has another {$name}";
        }

        $taught = array_merge(...array_map($this->expressions(...), array_values($this->texts($lesson))));

        foreach ($set->items()->with('options:id,item_id,text,is_correct')->get(['id', 'set_id', 'prompt']) as $item) {
            $asked = [...$this->expressions((string) $item->prompt), ...$this->meant((string) $item->prompt, (string) $item->options->firstWhere('is_correct', true)?->text)];

            foreach (array_unique(array_intersect($asked, $taught)) as $shared) {
                $problems[] = "{$at}: {$source} repeats {$shared} from the lesson";
            }
        }

        $open = $this->pools->offerable(GameContentService::GAME_TUG_OF_WAR, $lesson['language'], [$source])->exists();

        return [$problems, $problems !== [] || $open ? [] : ["{$at}: {$source} is not open to visitors on this host, so the lesson cannot be published"]];
    }

    /**
     * @return list<string>
     */
    private function meant(string $prompt, string $answer): array
    {
        preg_match_all('/\d+/', $prompt, $found);

        if (count($found[0]) !== 2 || preg_match('/\A\d+/', $answer, $right) !== 1 || preg_match('/\d[\/,:]\d/', $prompt.' '.$answer) === 1) {
            return [];
        }

        [$first, $second] = $found[0];
        [$large, $small] = (int) $first >= (int) $second ? [$first, $second] : [$second, $first];

        return array_keys(array_filter([
            "{$first}+{$second}" => (int) $first + (int) $second,
            "{$large}−{$small}" => (int) $large - (int) $small,
            "{$first}·{$second}" => (int) $first * (int) $second,
            "{$large}:{$small}" => (int) $small === 0 ? -1 : (int) $large / (int) $small,
        ], fn (int|float $value): bool => (float) $value === (float) $right[0]));
    }

    /**
     * @return list<string>
     */
    private function expressions(string $text): array
    {
        $text = strtr($text, ['×' => '·', '÷' => ':', '-' => '−']);
        preg_match_all('/\(*\d+(?:[\/,]\d+)?\)*(?:\s*[+−·:]\s*\(*\d+(?:[\/,]\d+)?\)*)+/u', $text, $found);

        return array_map(fn (string $expression): string => (string) preg_replace('/\s+/u', '', $expression), $found[0]);
    }
}
