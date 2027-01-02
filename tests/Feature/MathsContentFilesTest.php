<?php

use App\Services\Games\GameContentService;
use App\Support\MathsCalculation;
use Illuminate\Support\Facades\File;

function mathsShape(): array
{
    $line = ['text' => 'text', 'math?' => 'text'];
    $table = ['caption?' => 'text', 'head' => ['text'], 'rows' => [['text']]];
    $items = [['task' => 'text', 'answer' => 'text', 'reason' => 'text', 'older?' => 'bool']];

    return [
        'slug' => 'text',
        'published' => 'bool',
        'published_at' => 'date',
        'updated_at' => 'date',
        'grades' => ['int'],
        'quarter?' => 'int',
        'title' => 'text',
        'description' => 'text',
        'heading' => 'text',
        'answer' => ['text'],
        'hero' => [
            'heading?' => 'text',
            'equation?' => [['text' => 'text', 'tone?' => 'tone']],
            'picture' => 'picture',
            'caption' => 'text',
        ],
        'cover' => 'covers',
        'note?' => 'text',
        'example' => [
            'task' => 'text',
            'steps' => [$line + ['picture?' => 'picture']],
            'result' => 'text',
            'table?' => $table,
        ],
        'faded' => [
            'task' => 'text',
            'picture?' => 'picture',
            'steps' => [$line],
            'question' => 'text',
            'answer' => 'text',
            'reason' => 'text',
        ],
        'own' => ['task' => 'text', 'picture?' => 'picture', 'hint' => 'text', 'answer' => 'text', 'reason' => 'text'],
        'mistake' => [
            'task' => 'text',
            'wrong' => 'text',
            'right' => 'text',
            'why' => 'text',
            'rule' => 'text',
            'picture?' => 'picture',
        ],
        'exercises' => ['intro?' => 'text', 'picture?' => 'picture', 'items' => $items],
        'games' => [['game?' => 'text', 'source' => 'text', 'questions' => 'int', 'label' => 'text']],
        'teacher' => ['text'],
        'parent' => ['text'],
        'later' => ['intro?' => 'text', 'table?' => $table, 'items' => $items],
        'strips?' => 'strips',
    ];
}

function mathsSceneShapes(): array
{
    return [
        'groups' => ['type' => 'text', 'art' => 'art', 'total' => 'int', 'size' => 'int', 'made' => 'int', 'hint?' => 'bool'],
        'jumps' => ['type' => 'text', 'art' => 'art', 'to' => 'int', 'step' => 'int', 'max' => 'int'],
        'bars' => [
            'type' => 'text',
            'art' => 'art',
            'unit' => 'text',
            'step' => 'int',
            'max' => 'int',
            'bars' => [['name' => 'text', 'value' => 'int', 'icon?' => 'icon']],
            'guide?' => 'text',
            'compare?' => ['text'],
        ],
    ];
}

function mathsStripProblems(mixed $strips, string $at): array
{
    if (! is_array($strips) || $strips === [] || array_is_list($strips)) {
        return ["{$at} is not a non-empty object"];
    }

    $problems = [];

    foreach ($strips as $part => $strip) {
        if (! in_array($part, ['namuna', 'oxirgi-qadam', 'ozingiz', 'xato', 'mashqlar', 'oyin', 'keyinroq', 'oqituvchi', 'ota-ona'], true)) {
            $problems[] = "{$at}.{$part} names no part of the page";

            continue;
        }

        $shape = ['file' => 'text', 'scene' => ['type' => 'strip', 'art' => 'art', 'top?' => 'int', 'height?' => 'int'], 'side?' => 'side'];
        array_push($problems, ...mathsShapeProblems($strip, $shape, "{$at}.{$part}"));
    }

    return $problems;
}

function mathsShapeProblems(mixed $value, mixed $shape, string $at): array
{
    if ($shape === 'strips') {
        return mathsStripProblems($value, $at);
    }

    if ($shape === 'covers') {
        $drawn = isset($value['scene']['chart'])
            ? ['chart' => ['step' => 'int', 'max' => 'int', 'values' => ['int']]]
            : ['text' => 'text'];

        return mathsShapeProblems($value, ['file' => 'text', 'scene' => ['type' => 'cover', 'art' => 'art'] + $drawn], $at);
    }

    if ($shape === 'picture') {
        $problems = mathsShapeProblems($value, ['file' => 'text', 'alt' => 'text', 'scene' => 'scene'], $at);

        if ($problems !== []) {
            return $problems;
        }

        $scene = mathsSceneShapes()[$value['scene']['type'] ?? ''] ?? null;

        return $scene === null ? ["{$at}.scene has an unknown type"] : mathsShapeProblems($value['scene'], $scene, "{$at}.scene");
    }

    if (is_string($shape)) {
        $fits = match ($shape) {
            'text' => is_string($value) && trim($value) !== '',
            'int' => is_int($value),
            'bool' => is_bool($value),
            'date' => is_string($value) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $day) === 1
                && checkdate((int) $day[2], (int) $day[3], (int) $day[1]),
            'tone' => in_array($value, ['main', 'rest'], true),
            'art' => is_string($value) && is_file(resource_path('data/maths/art/'.$value.'.webp')),
            'icon' => in_array($value, ['apple', 'grapes', 'pomegranate'], true),
            'strip', 'cover' => $value === $shape,
            'side' => in_array($value, ['left', 'right'], true),
            'scene' => is_array($value),
        };

        return $fits ? [] : ["{$at} is not a valid {$shape}"];
    }

    if (! is_array($value)) {
        return ["{$at} is not a list or object"];
    }

    $problems = [];

    if (array_is_list($shape)) {
        if (! array_is_list($value) || $value === []) {
            return ["{$at} is not a non-empty list"];
        }

        foreach ($value as $index => $entry) {
            $problems = [...$problems, ...mathsShapeProblems($entry, $shape[0], "{$at}.{$index}")];
        }

        return $problems;
    }

    $allowed = [];

    foreach ($shape as $key => $inner) {
        $name = rtrim($key, '?');
        $allowed[] = $name;

        if (array_key_exists($name, $value)) {
            $problems = [...$problems, ...mathsShapeProblems($value[$name], $inner, "{$at}.{$name}")];
        } elseif (! str_ends_with($key, '?')) {
            $problems[] = "{$at}.{$name} is missing";
        }
    }

    foreach (array_diff(array_keys($value), $allowed) as $unknown) {
        $problems[] = "{$at}.{$unknown} is unknown";
    }

    return $problems;
}

function mathsStrings(array $node, string $at = ''): array
{
    $strings = [];

    foreach ($node as $key => $value) {
        $path = ltrim($at.'.'.$key, '.');

        if (is_array($value)) {
            $strings += mathsStrings($value, $path);
        } elseif (is_string($value)) {
            $strings[$path] = $value;
        }
    }

    return $strings;
}

function mathsCalculations(array $lesson): array
{
    $pieces = [];

    foreach (mathsStrings($lesson) as $path => $value) {
        preg_match_all('/`([^`]*)`/u', $value, $ticked);

        foreach ($ticked[1] as $piece) {
            $pieces[] = [$path, $piece];
        }

        if (preg_match('/(^|\.)(math|result|right)$|\.answer$/', $path) === 1) {
            $pieces[] = [$path, $value];
        }
    }

    if (isset($lesson['hero']['equation'])) {
        $pieces[] = ['hero.equation', implode('', array_column($lesson['hero']['equation'], 'text'))];
    }

    return $pieces;
}

function mathsExpressions(string $text): array
{
    $text = strtr($text, ['×' => '·', '÷' => ':', '-' => '−']);
    preg_match_all('/\(*\d+(?:[\/,]\d+)?\)*(?:\s*[+−·:]\s*\(*\d+(?:[\/,]\d+)?\)*)+/u', $text, $found);

    return array_map(fn (string $expression): string => preg_replace('/\s+/u', '', $expression), $found[0]);
}

function mathsSceneProblems(array $picture, string $at): array
{
    $scene = $picture['scene'];
    $problems = [];

    if ($scene['type'] === 'groups' && ($scene['size'] < 1 || $scene['made'] < 0 || $scene['total'] < $scene['made'] * $scene['size'])) {
        $problems[] = "{$at}: groups do not fit the total";
    }

    if ($scene['type'] === 'jumps' && ($scene['step'] < 1 || $scene['to'] < 0 || $scene['to'] > $scene['max'])) {
        $problems[] = "{$at}: jumps leave the line";
    }

    if ($scene['type'] !== 'bars') {
        return $problems;
    }

    $values = [];

    foreach ($scene['bars'] as $bar) {
        $values[mb_strtolower($bar['name'])] = $bar['value'];
    }

    if ($scene['step'] < 1 || $scene['max'] % $scene['step'] !== 0 || count($values) !== count($scene['bars'])
        || min($values) < 0 || max($values) > $scene['max']) {
        return ["{$at}: the bar scale is wrong"];
    }

    $guide = isset($scene['guide']) ? ($values[mb_strtolower($scene['guide'])] ?? null) : null;
    $compare = array_map(fn (string $name): ?int => $values[mb_strtolower($name)] ?? null, $scene['compare'] ?? []);

    if ((isset($scene['guide']) && $guide === null)
        || (isset($scene['compare']) && (count($compare) !== 2 || in_array(null, $compare, true) || $compare[0] >= $compare[1]))) {
        return ["{$at}: guide or compare names a wrong bar"];
    }

    $alt = mb_strtolower($picture['alt']);
    $rest = $alt;

    foreach (array_keys($values) as $name) {
        preg_match_all('/'.preg_quote($name, '/').' ustuni (\d+)/u', $alt, $said);

        foreach ($said[1] as $number) {
            if ((int) $number !== $values[$name]) {
                $problems[] = "{$at}: alt gives {$name} the value {$number}";
            }
        }

        if ($guide === null && $compare === [] && $said[1] === []) {
            $problems[] = "{$at}: alt does not give the value of {$name}";
        }

        $rest = str_replace($name, '', $rest);
    }

    preg_match_all('/\d+/', $rest, $numbers);
    $numbers = array_map('intval', $numbers[0]);
    $allowed = [0, $scene['max'], $scene['step'], ...array_values($values)];

    if ($compare !== []) {
        $allowed[] = intdiv($compare[1] - $compare[0], $scene['step']);
    }

    foreach (array_diff($numbers, $allowed) as $number) {
        $problems[] = "{$at}: alt names {$number}, which the chart does not show";
    }

    $required = match (true) {
        $guide !== null => [$guide],
        $compare !== [] => $compare,
        default => [$scene['max'], $scene['step']],
    };

    foreach (array_diff($required, $numbers) as $number) {
        $problems[] = "{$at}: alt leaves out {$number}";
    }

    return $problems;
}

function mathsPictures(array $node, string $at = ''): array
{
    $pictures = [];

    foreach ($node as $key => $value) {
        $path = ltrim($at.'.'.$key, '.');

        if (is_array($value)) {
            if (isset($value['file'], $value['scene'])) {
                $pictures[$path] = $value;
            } else {
                $pictures += mathsPictures($value, $path);
            }
        }
    }

    return $pictures;
}

function mathsTextProblems(array $lesson): array
{
    $problems = [];

    foreach (mathsStrings($lesson) as $path => $value) {
        if (preg_match('/(^|\.)(slug|file|source|published_at|updated_at)$/', $path) === 1) {
            continue;
        }

        if (preg_match('/[\x{2018}\x{2019}\x{02BB}\x{02BC}\x{00B4}\x{2032}]/u', $value) === 1) {
            $problems[] = "{$path}: only the plain apostrophe is allowed";
        }

        if (preg_match('/\d\s*[-–]\s*\d|\s[-]\s|(^|[\s(`=])-\d/u', $value) === 1) {
            $problems[] = "{$path}: minus is written −";
        }

        if ($path !== 'note' && preg_match('/[×÷]/u', $value) === 1) {
            $problems[] = "{$path}: × and ÷ belong to the note only";
        }

        if (preg_match('/(?<![\p{L}\'])sm(?![\p{L}\'])/u', $value) === 1) {
            $problems[] = "{$path}: write cm";
        }
    }

    if (mb_strlen($lesson['title']) > 60) {
        $problems[] = 'title is longer than 60';
    }

    if (mb_strlen($lesson['description']) < 110 || mb_strlen($lesson['description']) > 160) {
        $problems[] = 'description is not 110 to 160 long';
    }

    return $problems;
}

function mathsLessonProblems(array $lesson, string $sets, string $manifest): array
{
    $problems = mathsShapeProblems($lesson, mathsShape(), 'lesson');

    if ($problems !== []) {
        return $problems;
    }

    $problems = mathsTextProblems($lesson);
    $expressions = [];

    if ($lesson['updated_at'] < $lesson['published_at']) {
        $problems[] = 'updated_at is before published_at';
    }

    if (count($lesson['grades']) !== 1) {
        $problems[] = 'grades must hold one grade';
    }

    foreach (mathsCalculations($lesson) as [$path, $piece]) {
        array_push($expressions, ...mathsExpressions($piece));

        if (preg_match('/[=<>]/', $piece) !== 1) {
            continue;
        }

        try {
            if (! MathsCalculation::holds($piece)) {
                $problems[] = "{$path}: '{$piece}' is not true";
            }
        } catch (InvalidArgumentException $exception) {
            $problems[] = "{$path}: '{$piece}' cannot be read, {$exception->getMessage()}";
        }
    }

    try {
        if (MathsCalculation::holds($lesson['mistake']['wrong'])) {
            $problems[] = 'mistake.wrong is true';
        }
    } catch (InvalidArgumentException $exception) {
        $problems[] = 'mistake.wrong cannot be read, '.$exception->getMessage();
    }

    $drawn = is_file($manifest) ? (array) json_decode((string) file_get_contents($manifest), true) : [];

    foreach (mathsPictures($lesson) as $path => $picture) {
        $problems = [...$problems, ...mathsSceneProblems($picture, $path)];

        if ($path === 'cover') {
            if (! array_key_exists($picture['file'], $drawn) || ! is_file(public_path('images/maths/'.$picture['file']))) {
                $problems[] = "cover: {$picture['file']} is not drawn";
            }

            continue;
        }

        if ($lesson['published'] && ! array_key_exists($picture['file'], $drawn)) {
            $problems[] = "{$path}: {$picture['file']} is not in the picture manifest";
        }
    }

    foreach ($lesson['games'] as $game) {
        $key = $game['game'] ?? GameContentService::GAME_TUG_OF_WAR;

        if (! in_array($key, [GameContentService::GAME_TUG_OF_WAR, GameContentService::GAME_JEOPARDY], true)) {
            $problems[] = "games: {$game['source']} asks for an unknown game";

            continue;
        }

        $file = $sets.'/'.$game['source'].'.json';

        if (! is_file($file)) {
            if ($lesson['published']) {
                $problems[] = "games: {$game['source']} has no set file";
            }

            continue;
        }

        $set = (array) json_decode((string) file_get_contents($file), true);
        $questions = (array) ($set['questions'] ?? []);
        $asked = [
            'source' => $game['source'],
            'game_key' => $key,
            'language' => 'uz',
            'subject_code' => 'matematika',
        ];
        $grades = (array) ($set['grades'] ?? []);
        $held = $key === GameContentService::GAME_JEOPARDY
            ? in_array($lesson['grades'][0], $grades, true)
            : $grades === [$lesson['grades'][0]];

        if (! $held) {
            $problems[] = "games: {$game['source']} has another grades";
        }

        foreach ($asked as $key => $value) {
            if (($set[$key] ?? null) !== $value) {
                $problems[] = "games: {$game['source']} has another {$key}";
            }
        }

        if (count($questions) !== $game['questions']) {
            $problems[] = "games: {$game['source']} has another number of questions";
        }

        foreach ($questions as $question) {
            foreach (array_intersect(mathsExpressions((string) ($question['prompt'] ?? '')), $expressions) as $shared) {
                $problems[] = "games: {$game['source']} repeats {$shared} from the lesson";
            }
        }
    }

    return $problems;
}

function mathsContentProblems(string $content, string $sets, string $manifest): array
{
    $index = json_decode((string) file_get_contents($content.'/index.json'), true);
    $files = array_map(fn (string $file): string => basename($file, '.json'), glob($content.'/topics/*.json'));
    $problems = [];

    if (! is_array($index) || array_keys($index) !== ['published', 'topics'] || ! is_array($index['topics'])) {
        return ['index.json must hold published and topics only'];
    }

    if (! is_bool($index['published'])) {
        $problems[] = 'index.json: published is not a boolean';
    }

    foreach (array_unique(array_diff_assoc($index['topics'], array_unique($index['topics']))) as $slug) {
        $problems[] = "{$slug} is in index.json twice";
    }

    foreach (preg_grep('/^\d+-sinf$/', $index['topics']) as $slug) {
        $problems[] = "{$slug} is the address of a grade";
    }

    foreach (array_diff($index['topics'], $files) as $slug) {
        $problems[] = "{$slug} is in index.json without a file";
    }

    foreach (array_diff($files, $index['topics']) as $slug) {
        $problems[] = "{$slug} has a file but is not in index.json";
    }

    $pictures = [];
    $public = [];

    foreach ($files as $slug) {
        $lesson = json_decode((string) file_get_contents($content.'/topics/'.$slug.'.json'), true);

        if (! is_array($lesson)) {
            $problems[] = "{$slug}: not valid JSON";

            continue;
        }

        if (($lesson['slug'] ?? null) !== $slug) {
            $problems[] = "{$slug}: slug differs from the file name";
        }

        if (($lesson['published'] ?? null) === true) {
            $public[] = $slug;
        }

        foreach (mathsLessonProblems($lesson, $sets, $manifest) as $problem) {
            $problems[] = "{$slug}: {$problem}";
        }

        foreach (mathsPictures($lesson) as $picture) {
            $scene = json_encode($picture['scene'] ?? null);

            if (($pictures[$picture['file']] ??= $scene) !== $scene) {
                $problems[] = "{$slug}: {$picture['file']} has two scenes";
            }
        }
    }

    if ($index['published'] === true && $public === []) {
        $problems[] = 'index.json is public without a public topic';
    }

    if ($index['published'] !== true && $public !== []) {
        $problems[] = implode(', ', $public).' is public in a closed list';
    }

    return $problems;
}

function mathsRealProblems(string $content): array
{
    return mathsContentProblems($content, database_path('official-sets/uz'), resource_path('data/maths/pictures.json'));
}

function mathsBrokenIndex(Closure $break): array
{
    $copy = sys_get_temp_dir().'/maths-content-'.bin2hex(random_bytes(6));
    File::copyDirectory(resource_path('data/maths/uz'), $copy);
    $index = json_decode((string) file_get_contents($copy.'/index.json'), true);
    $break($index, $copy);
    file_put_contents($copy.'/index.json', json_encode($index, JSON_UNESCAPED_UNICODE));

    try {
        return mathsRealProblems($copy);
    } finally {
        File::deleteDirectory($copy);
    }
}

function mathsBrokenCopy(string $slug, Closure $break): array
{
    $copy = sys_get_temp_dir().'/maths-content-'.bin2hex(random_bytes(6));
    File::copyDirectory(resource_path('data/maths/uz'), $copy);
    $file = $copy.'/topics/'.$slug.'.json';
    $lesson = json_decode((string) file_get_contents($file), true);
    $break($lesson);
    file_put_contents($file, json_encode($lesson, JSON_UNESCAPED_UNICODE));

    try {
        return mathsRealProblems($copy);
    } finally {
        File::deleteDirectory($copy);
    }
}

it('accepts every real lesson file', function (): void {
    expect(mathsRealProblems(resource_path('data/maths/uz')))->toBe([]);
});

it('reads the calculations of the real lessons', function (): void {
    foreach (glob(resource_path('data/maths/uz/topics/*.json')) as $file) {
        $read = array_filter(
            mathsCalculations(json_decode((string) file_get_contents($file), true)),
            fn (array $calculation): bool => preg_match('/[=<>]/', $calculation[1]) === 1,
        );

        expect(count($read))->toBeGreaterThan(10);
    }
});

it('judges a calculation', function (string $calculation, bool $holds): void {
    expect(MathsCalculation::holds($calculation))->toBe($holds);
})->with([
    ['17 : 5 = 3 (qold. 2)', true],
    ['17 : 5 = 3 (qold. 3)', false],
    ['17 : 4 = 3 (qold. 5)', false],
    ['5 · 3 + 2 = 17', true],
    ['2 · (3 + 4) = 14', true],
    ['1,5 + 2,25 = 3,75', true],
    ['17 : 5 = 3', false],
    ['10 − 6 = 2', false],
    ['2 < 5', true],
    ['5 > 6', false],
    ['64 − 38 = ?', true],
]);

it('refuses broken content in a copy', function (string $slug, Closure $break, string $problem): void {
    expect(implode("\n", mathsBrokenCopy($slug, $break)))->toContain($problem);
})->with([
    'wrong remainder' => ['qoldiqli-bolish', function (array &$lesson): void {
        $lesson['example']['result'] = '17 : 5 = 3 (qold. 3)';
    }, "'17 : 5 = 3 (qold. 3)' is not true"],
    'unknown key' => ['qoldiqli-bolish', function (array &$lesson): void {
        $lesson['extra'] = 'x';
    }, 'lesson.extra is unknown'],
    'missing key' => ['qoldiqli-bolish', function (array &$lesson): void {
        unset($lesson['own']['hint']);
    }, 'lesson.own.hint is missing'],
    'curly apostrophe' => ['qoldiqli-bolish', function (array &$lesson): void {
        $lesson['heading'] = "Bo\u{2018}lish";
    }, 'only the plain apostrophe'],
    'hyphen minus' => ['qoldiqli-bolish', function (array &$lesson): void {
        $lesson['own']['hint'] = '29 - 24';
    }, 'minus is written'],
    'wrong that is right' => ['qoldiqli-bolish', function (array &$lesson): void {
        $lesson['mistake']['wrong'] = $lesson['mistake']['right'];
    }, 'mistake.wrong is true'],
    'alt off the chart' => ['jadval-va-diagramma', function (array &$lesson): void {
        $lesson['hero']['picture']['scene']['bars'][0]['value'] = 8;
    }, 'alt gives 1-guruh the value 6'],
    'groups over the total' => ['qoldiqli-bolish', function (array &$lesson): void {
        $lesson['hero']['picture']['scene']['made'] = 4;
    }, 'groups do not fit the total'],
    'published without its set' => ['qoldiqli-bolish', function (array &$lesson): void {
        $lesson['published'] = true;
        $lesson['games'][0]['source'] = 'math-uz-g3-absent';
    }, 'math-uz-g3-absent has no set file'],
    'unknown game' => ['jadval-va-diagramma', function (array &$lesson): void {
        $lesson['games'][0]['game'] = 'baraban';
    }, 'games: math-uz-picture-board-charts asks for an unknown game'],
    'board without the grade' => ['jadval-va-diagramma', function (array &$lesson): void {
        $lesson['grades'] = [6];
    }, 'games: math-uz-picture-board-charts has another grades'],
    'art that is not there' => ['qoldiqli-bolish', function (array &$lesson): void {
        $lesson['hero']['picture']['scene']['art'] = 'absent-table';
    }, 'lesson.hero.picture.scene.art is not a valid art'],
    'scene without art' => ['qoldiqli-bolish', function (array &$lesson): void {
        unset($lesson['hero']['picture']['scene']['art']);
    }, 'lesson.hero.picture.scene.art is missing'],
    'unknown icon' => ['jadval-va-diagramma', function (array &$lesson): void {
        $lesson['faded']['picture']['scene']['bars'][0]['icon'] = 'pear';
    }, 'lesson.faded.picture.scene.bars.0.icon is not a valid icon'],
    'two grades in one topic' => ['jadval-va-diagramma', function (array &$lesson): void {
        $lesson['grades'] = [3, 4];
    }, 'grades must hold one grade'],
    'no cover' => ['qoldiqli-bolish', function (array &$lesson): void {
        unset($lesson['cover']);
    }, 'lesson.cover is missing'],
    'cover nobody drew' => ['qoldiqli-bolish', function (array &$lesson): void {
        $lesson['cover']['file'] = 'absent-cover-v1.webp';
    }, 'cover: absent-cover-v1.webp is not drawn'],
    'strip on no part' => ['qoldiqli-bolish', function (array &$lesson): void {
        $lesson['strips']['boshqa'] = $lesson['strips']['oyin'];
    }, 'lesson.strips.boshqa names no part of the page'],
    'strip with an alt' => ['qoldiqli-bolish', function (array &$lesson): void {
        $lesson['strips']['oyin']['alt'] = 'x';
    }, 'lesson.strips.oyin.alt is unknown'],
    'strip with a side that is none' => ['qoldiqli-bolish', function (array &$lesson): void {
        $lesson['strips']['ozingiz']['side'] = 'top';
    }, 'lesson.strips.ozingiz.side is not a valid side'],
    'strip with another type' => ['qoldiqli-bolish', function (array &$lesson): void {
        $lesson['strips']['oyin']['scene']['type'] = 'bars';
    }, 'lesson.strips.oyin.scene.type is not a valid strip'],
]);

it('refuses a broken list in a copy', function (Closure $break, string $problem): void {
    expect(implode("\n", mathsBrokenIndex($break)))->toContain($problem);
})->with([
    'another key' => [function (array &$index): void {
        $index['title'] = 'Matematika';
    }, 'index.json must hold published and topics only'],
    'no flag' => [function (array &$index): void {
        unset($index['published']);
    }, 'index.json must hold published and topics only'],
    'flag that is a word' => [function (array &$index): void {
        $index['published'] = 'false';
    }, 'index.json: published is not a boolean'],
    'repeated slug' => [function (array &$index): void {
        $index['topics'][] = 'qoldiqli-bolish';
    }, 'qoldiqli-bolish is in index.json twice'],
    'slug of a grade' => [function (array &$index, string $copy): void {
        $index['topics'][] = '3-sinf';
        $topic = json_decode((string) file_get_contents($copy.'/topics/qoldiqli-bolish.json'), true);
        file_put_contents($copy.'/topics/3-sinf.json', json_encode(array_replace($topic, ['slug' => '3-sinf']), JSON_UNESCAPED_UNICODE));
    }, '3-sinf is the address of a grade'],
    'public topic in a closed list' => [function (array &$index, string $copy): void {
        $topic = json_decode((string) file_get_contents($copy.'/topics/qoldiqli-bolish.json'), true);
        file_put_contents($copy.'/topics/qoldiqli-bolish.json', json_encode(array_replace($topic, ['published' => true]), JSON_UNESCAPED_UNICODE));
    }, 'qoldiqli-bolish is public in a closed list'],
    'public list without a public topic' => [function (array &$index): void {
        $index['published'] = true;
    }, 'index.json is public without a public topic'],
]);

it('refuses a set that repeats a calculation of its lesson', function (): void {
    $sets = sys_get_temp_dir().'/maths-sets-'.bin2hex(random_bytes(6));
    File::makeDirectory($sets);
    file_put_contents($sets.'/math-uz-g3-remainder.json', json_encode(['questions' => [['prompt' => '23 : 4 = ?']]]));

    try {
        expect(implode("\n", mathsContentProblems(resource_path('data/maths/uz'), $sets, $sets.'/none.json')))
            ->toContain('math-uz-g3-remainder repeats 23:4');
    } finally {
        File::deleteDirectory($sets);
    }
});

it('refuses a date that is no calendar day or an update before the publication', function (string $published, string $updated, string $problem): void {
    $problems = mathsBrokenCopy('qoldiqli-bolish', function (array &$lesson) use ($published, $updated): void {
        $lesson['published_at'] = $published;
        $lesson['updated_at'] = $updated;
    });

    expect(implode("\n", $problems))->toContain($problem);
})->with([
    'no such month' => ['2026-13-45', '2026-12-27', 'lesson.published_at is not a valid date'],
    'no such day' => ['2026-12-27', '2027-02-30', 'lesson.updated_at is not a valid date'],
    'updated first' => ['2026-12-27', '2026-12-26', 'updated_at is before published_at'],
]);

function mathsSetFileProblems(array $overrides): array
{
    $sets = sys_get_temp_dir().'/maths-sets-'.bin2hex(random_bytes(6));
    File::makeDirectory($sets);
    file_put_contents($sets.'/math-uz-g3-remainder.json', json_encode(array_replace([
        'source' => 'math-uz-g3-remainder',
        'game_key' => 'tug_of_war',
        'language' => 'uz',
        'subject_code' => 'matematika',
        'grades' => [3],
        'questions' => array_fill(0, 30, ['prompt' => '101 : 9 = ?']),
    ], $overrides)));

    try {
        return mathsContentProblems(resource_path('data/maths/uz'), $sets, resource_path('data/maths/pictures.json'));
    } finally {
        File::deleteDirectory($sets);
    }
}

it('accepts the set file that is what a closed lesson asks for', function (): void {
    expect(mathsSetFileProblems([]))->toBe([]);
});

it('refuses a set file that is not what a closed lesson asks for', function (array $overrides, string $problem): void {
    expect(mathsSetFileProblems($overrides))->toBe(["qoldiqli-bolish: games: math-uz-g3-remainder {$problem}"]);
})->with([
    'source' => [['source' => 'math-uz-g3-mixed'], 'has another source'],
    'game' => [['game_key' => 'baraban'], 'has another game_key'],
    'language' => [['language' => 'ru'], 'has another language'],
    'subject' => [['subject_code' => 'ona-tili'], 'has another subject_code'],
    'grade' => [['grades' => [4]], 'has another grades'],
    'two grades' => [['grades' => [3, 4]], 'has another grades'],
    'count' => [['questions' => [['prompt' => '101 : 9 = ?']]], 'has another number of questions'],
]);
