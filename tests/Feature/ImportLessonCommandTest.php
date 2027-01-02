<?php

use App\Console\Commands\ImportLessonCommand;
use App\Models\AdminAuditLog;
use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Lessons\LessonImporter;
use App\Services\Lessons\LessonScenes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Support\InventedLesson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/lesson-import-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->root.'/public/images/lessons', 0755, true);
    File::makeDirectory($this->root.'/maths/topics', 0755, true);
    app()->usePublicPath($this->root.'/public');

    foreach (InventedLesson::PICTURES as $picture) {
        File::put($this->root.'/public/images/lessons/'.$picture, 'x');
    }

    File::put($this->root.'/maths/index.json', json_encode(['topics' => [InventedLesson::ARTICLE]]));
    File::put($this->root.'/maths/topics/'.InventedLesson::ARTICLE.'.json', json_encode(['slug' => InventedLesson::ARTICLE]));
    config()->set('edugames.maths.content_path', $this->root.'/maths');

    $this->subject = EducationSubject::query()->updateOrCreate(['slug' => 'matematika'], ['code' => 'matematika', 'name' => 'Matematika']);
});

afterEach(fn () => File::deleteDirectory($this->root));

function runLessonImport(string $contents, array $options = []): array
{
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $contents);
    rewind($stream);

    $input = new ArrayInput($options);
    $input->setStream($stream);
    $output = new BufferedOutput;
    $command = app(ImportLessonCommand::class);
    $command->setLaravel(app());

    return [$command->run($input, $output), $output->fetch()];
}

function lessonDigest(string $contents): string
{
    [$code, $output] = runLessonImport($contents);

    expect($code)->toBe(0)->and(preg_match('/^Digest: ([0-9a-f]{64})$/m', $output, $match))->toBe(1);

    return $match[1];
}

function importLesson(string $contents): Lesson
{
    [$code, $output] = runLessonImport($contents, ['--apply' => true, '--digest' => lessonDigest($contents)]);

    expect($code)->toBe(0)->and($output)->toContain('Imported: ');

    return Lesson::query()->where('source', json_decode($contents, true)['source'])->sole();
}

function lessonGame(array $values = [], array $prompts = []): ContentSet
{
    $owner = User::query()->find((int) config('edugames.official_sets.owner_id'))
        ?? User::factory()->create(['id' => (int) config('edugames.official_sets.owner_id')]);
    $grade = $values['grade'] ?? 3;
    $game = $values['game'] ?? 'tug_of_war';
    unset($values['grade'], $values['game']);

    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'subject_id' => test()->subject->getKey(),
        'type' => 'game_questions',
        'title' => 'Sinov',
        'language' => 'uz',
        'visibility' => 'public',
        'status' => 'published',
        'items_count' => 10,
        'config' => [
            'game_key' => $game,
            'official_source' => InventedLesson::GAME,
            'grade_ids' => [EducationGrade::query()->where('number', $grade)->sole()->getKey()],
        ],
        ...$values,
    ]);

    foreach ($prompts as $order => $prompt) {
        ContentItem::query()->create(['set_id' => $set->getKey(), 'type' => 'question', 'prompt' => $prompt, 'sort_order' => $order]);
    }

    return $set;
}

it('reports a dry run without writing anything', function (): void {
    lessonGame(prompts: ['81 : 9 = ?']);
    $contents = InventedLesson::json();
    [$code, $output] = runLessonImport($contents);

    expect($code)->toBe(0)
        ->and($output)->toContain('Action: create')
        ->toContain('Slides: 12')
        ->toContain('File: '.hash('sha256', $contents))
        ->toContain('Digest: ')
        ->toContain('A person must check the quiz: '.InventedLesson::UNCHECKED)
        ->not->toContain('quiz: sinov-savol')
        ->not->toContain('Warning')
        ->toContain('Dry run: nothing was written.')
        ->and(Lesson::query()->count())->toBe(0);
});

it('stores a valid lesson as a draft', function (): void {
    $contents = InventedLesson::json();
    $lesson = importLesson($contents);

    expect($lesson->only(['slug', 'language', 'quarter', 'title', 'summary', 'minutes', 'slides_count', 'article', 'position', 'status', 'content_hash']))->toBe([
        'slug' => 'sinov-darsi',
        'language' => 'uz',
        'quarter' => 1,
        'title' => 'Sinov darsi',
        'summary' => 'Bu dars faqat sinov uchun yozilgan.',
        'minutes' => 30,
        'slides_count' => 12,
        'article' => InventedLesson::ARTICLE,
        'position' => 7,
        'status' => Lesson::STATUS_DRAFT,
        'content_hash' => hash('sha256', $contents),
    ])
        ->and($lesson->published_at)->toBeNull()
        ->and($lesson->subject->code)->toBe('matematika')
        ->and((int) $lesson->grade->number)->toBe(3)
        ->and($lesson->document)->toBe(InventedLesson::document())
        ->and(AdminAuditLog::query()->count())->toBe(0);
});

it('stores a lesson without its optional fields', function (): void {
    $lesson = importLesson(InventedLesson::json(function (array &$lesson): void {
        unset($lesson['article'], $lesson['position']);
    }));

    expect($lesson->article)->toBeNull()->and($lesson->position)->toBeNull();
});

it('does not compare a scene with a slide that holds no division', function (): void {
    [$code] = runLessonImport(InventedLesson::json(function (array &$l): void {
        $l['slides'][2]['lines'] = ['`4 · 3 = 12`'];
        $l['slides'][4]['title'] = 'Sanaymiz';
    }));

    expect($code)->toBe(0);
});

it('lists a quiz whose options are whole calculations for a person', function (): void {
    [$code, $output] = runLessonImport(InventedLesson::json(function (array &$l): void {
        $l['slides'][6]['options'][0]['text'] = '6 · 4 = 28';
        $l['slides'][6]['options'][1]['text'] = '6 · 4 = 24';
    }));

    expect($output)->toContain('A person must check the quiz: '.InventedLesson::UNCHECKED)->and($code)->toBe(0);
});

it('refuses a broken lesson and writes nothing', function (Closure $break, string $problem): void {
    [$code, $output] = runLessonImport(InventedLesson::json($break), ['--apply' => true, '--digest' => str_repeat('0', 64)]);

    expect($output)->toContain('  - '.$problem)->not->toContain('Digest: ')
        ->and($code)->toBe(1)
        ->and(Lesson::query()->count())->toBe(0);
})->with([
    'another format' => [fn (array &$l) => $l['format'] = 2, 'format: must be 1'],
    'source form' => [fn (array &$l) => $l['source'] = 'sinov', 'source: is not in the allowed form'],
    'source with a line end' => [fn (array &$l) => $l['source'] .= "\n", 'source: is not in the allowed form'],
    'slug form' => [fn (array &$l) => $l['slug'] = 'Sinov', 'slug: is not in the allowed form'],
    'slug length' => [fn (array &$l) => $l['slug'] = str_repeat('a', 81), 'slug: is not in the allowed form'],
    'a language the site does not have' => [fn (array &$l) => $l['language'] = 'fr', 'language: must be "uz" or "ru" or "en" or "de" or "es"'],
    'another subject' => [fn (array &$l) => $l['subject'] = 'fizika', 'subject: must be "matematika"'],
    'grade range' => [fn (array &$l) => $l['grade'] = 12, 'grade: must be a whole number from 1 to 11'],
    'grade type' => [fn (array &$l) => $l['grade'] = '3', 'grade: must be a whole number from 1 to 11'],
    'quarter' => [fn (array &$l) => $l['quarter'] = 0, 'quarter: must be a whole number from 1 to 4'],
    'minutes' => [fn (array &$l) => $l['minutes'] = 91, 'minutes: must be a whole number from 10 to 90'],
    'title length' => [fn (array &$l) => $l['title'] = str_repeat('a', 33), 'title: must be 3 to 32 characters, has 33'],
    'title type' => [fn (array &$l) => $l['title'] = 5, 'title: must be text'],
    'summary length' => [fn (array &$l) => $l['summary'] = 'Qisqa', 'summary: must be 20 to 160 characters, has 5'],
    'position low' => [fn (array &$l) => $l['position'] = 0, 'position: must be a whole number from 1 to 250'],
    'position high' => [fn (array &$l) => $l['position'] = 251, 'position: must be a whole number from 1 to 250'],
    'position type' => [fn (array &$l) => $l['position'] = null, 'position: must be a whole number from 1 to 250'],
    'two sections' => [function (array &$l): void {
        array_pop($l['sections']);
    }, 'sections: must hold 3 to 6 entries, has 2'],
    'sections as an object' => [fn (array &$l) => $l['sections'] = ['a' => 'Birinchi'], 'sections: must be a list'],
    'missing field' => [function (array &$l): void {
        unset($l['minutes']);
    }, 'minutes: is missing'],
    'unknown field' => [fn (array &$l) => $l['extra'] = 1, 'extra: is unknown'],
    'unknown slide field' => [fn (array &$l) => $l['slides'][0]['answer'] = 'Yopiq', 'slides.0.answer: is unknown'],
    'unknown option field' => [fn (array &$l) => $l['slides'][5]['options'][0]['hint'] = 'a', 'slides.5.options.0.hint: is unknown'],
    'option as a list' => [fn (array &$l) => $l['slides'][5]['options'][0] = ['a'], 'slides.5.options.0: must be an object'],
    'option as text' => [fn (array &$l) => $l['slides'][5]['options'][0] = 'a', 'slides.5.options.0: must be an object'],
    'seven slides' => [function (array &$l): void {
        array_splice($l['slides'], 1, 5);
    }, 'slides: must hold 8 to 24 entries, has 7'],
    'unknown kind' => [fn (array &$l) => $l['slides'][0]['kind'] = 'video', 'slides.0.kind: must be one of cover'],
    'slide text length' => [fn (array &$l) => $l['slides'][0]['text'] = str_repeat('a', 51), 'slides.0.text: must be 1 to 50 characters, has 51'],
    'scene without alt' => [function (array &$l): void {
        unset($l['slides'][2]['alt']);
    }, 'slides.2: scene and alt must stand together'],
    'correct is false' => [fn (array &$l) => $l['slides'][5]['options'][1]['correct'] = false, 'slides.5.options.1.correct: must be true'],
    'part of a step' => [fn (array &$l) => $l['slides'][4]['steps'][0]['part'] = 1, 'slides.4.steps.0.part: is unknown'],
    'art as a list' => [fn (array &$l) => $l['art'] = [], 'art: must be an object'],
    'art key form' => [fn (array &$l) => $l['art']['Rasm'] = $l['art']['sinov-bir'], 'art.Rasm: is not a usable picture key'],
    'too many pictures' => [function (array &$l): void {
        foreach (range(1, 23) as $n) {
            $l['art']['rasm-'.$n] = $l['art']['sinov-bir'];
        }
    }, 'art: must hold at most 24 pictures'],
    'art file form' => [fn (array &$l) => $l['art']['sinov-bir']['file'] = '../sinov-v1.webp', 'art.sinov-bir.file: is not in the allowed form'],
    'art surface' => [fn (array &$l) => $l['art']['sinov-bir']['on'] = 'wall', 'art.sinov-bir.on: must be "card" or "board" or "paper"'],
    'free number' => [fn (array &$l) => $l['art']['sinov-bir']['free'][0] = -1, 'art.sinov-bir.free.0: must be a number from 0 to 100'],

    'double slide id' => [fn (array &$l) => $l['slides'][1]['id'] = 'sinov-muqova', 'slides.1.id: sinov-muqova is used twice'],
    'section outside the list' => [fn (array &$l) => $l['slides'][11]['section'] = 3, 'slides.11.section: 3 is not in sections'],
    'falling section' => [fn (array &$l) => $l['slides'][4]['section'] = 0, 'slides.4.section: sections must rise'],
    'first slide' => [fn (array &$l) => $l['slides'][0] = [...$l['slides'][9], 'id' => 'a', 'section' => 0], 'slides.0.kind: the first slide must be cover'],
    'last slide' => [function (array &$l): void {
        array_pop($l['slides']);
    }, 'slides.10.kind: the last slide must be finish'],
    'no quiz' => [function (array &$l): void {
        array_splice($l['slides'], 5, 2);
    }, 'slides: at least one quiz is needed'],
    'no practice' => [function (array &$l): void {
        array_splice($l['slides'], 8, 1);
    }, 'slides: at least one practice is needed'],

    'wrong sum in a field' => [fn (array &$l) => $l['slides'][3]['math'] = '4 · 3 + 2 = 15', "slides.3.math: '4 · 3 + 2 = 15' is not true"],
    'wrong sum in a step' => [fn (array &$l) => $l['slides'][4]['steps'][1]['math'] = '14 − 12 = 3', "slides.4.steps.1.math: '14 − 12 = 3' is not true"],
    'wrong sum in right' => [fn (array &$l) => $l['slides'][7]['right'] = '11 : 3 = 3 (qold. 1)', "slides.7.right: '11 : 3 = 3 (qold. 1)' is not true"],
    'wrong sum in an answer' => [fn (array &$l) => $l['slides'][8]['items'][1]['answer'] = '33 : 8 = 4 (qold. 2)', "slides.8.items.1.answer: '33 : 8 = 4 (qold. 2)' is not true"],
    'wrong sum in text' => [fn (array &$l) => $l['slides'][5]['options'][0]['why'] = '`5 · 4 = 22`', "slides.5.options.0.why: '5 · 4 = 22' is not true"],
    'wrong sum in notes' => [fn (array &$l) => $l['slides'][3]['notes'] = '`2 + 2 = 5`', "slides.3.notes: '2 + 2 = 5' is not true"],
    'true mistake' => [fn (array &$l) => $l['slides'][7]['wrong'] = '11 : 3 = 3 (qold. 2)', "slides.7.wrong: '11 : 3 = 3 (qold. 2)' is true, but must be wrong"],
    'field without a sign' => [fn (array &$l) => $l['slides'][3]['math'] = '4 · 3 + 2', 'slides.3.math: must hold one of =, < or >'],
    'unsolved answer' => [fn (array &$l) => $l['slides'][8]['items'][0]['answer'] = '25 : 7 = ?', 'slides.8.items.0.answer: must be solved, without ?'],
    'unreadable field' => [fn (array &$l) => $l['slides'][3]['math'] = '4 x 3 = 12', "slides.3.math: '4 x 3 = 12' cannot be read as a calculation"],
    'unreadable text' => [fn (array &$l) => $l['slides'][3]['notes'] = '`4 x 3 = 12`', "slides.3.notes: '4 x 3 = 12' cannot be read as a calculation"],
    'unreadable expression' => [fn (array &$l) => $l['slides'][3]['notes'] = '`4 ta`', "slides.3.notes: '4 ta' cannot be read as a calculation"],
    'numbers past the reader' => [fn (array &$l) => $l['slides'][3]['notes'] = '`99999999999999999999 = 99999999999999999998`', "slides.3.notes: '99999999999999999999 = 99999999999999999998' cannot be read"],
    'a product past the reader' => [fn (array &$l) => $l['slides'][3]['notes'] = '`999999999 · 999999999 · 999999999 = 1`', "slides.3.notes: '999999999 · 999999999 · 999999999 = 1' cannot be read"],
    'question outside its place' => [fn (array &$l) => $l['slides'][3]['lines'][0] = '`14 : 4 = ?`', "slides.3.lines.0: '14 : 4 = ?' may not hold ? here"],
    'question in an explanation' => [fn (array &$l) => $l['slides'][5]['options'][0]['why'] = '`14 : 4 = ?`', "slides.5.options.0.why: '14 : 4 = ?' may not hold ? here"],
    'question without a sign' => [fn (array &$l) => $l['slides'][11]['homework'][0] = '`34 : ?`', "slides.11.homework.0: '34 : ?' must hold one ? and one of"],
    'two questions in one' => [fn (array &$l) => $l['slides'][11]['homework'][0] = '`? + ? = 9`', "slides.11.homework.0: '? + ? = 9' must hold one ? and one of"],
    'unreadable question' => [fn (array &$l) => $l['slides'][11]['homework'][0] = '`34 : 0 = ?`', "slides.11.homework.0: '34 : 0 = ?' cannot be read"],
    'calculation without backticks' => [fn (array &$l) => $l['slides'][3]['lines'][0] = '4 + 4 = 9', 'slides.3.lines.0: a calculation must stand between backticks'],
    'answer to another task' => [fn (array &$l) => $l['slides'][8]['items'][0]['answer'] = '26 : 7 = 3 (qold. 5)', "slides.8.items.0.answer: must be '25 : 7 = ?' with the ? filled in"],
    'answer that repeats the task' => [fn (array &$l) => $l['slides'][8]['items'][0]['answer'] = '25 : 7 = 25 : 7', "slides.8.items.0.answer: must be '25 : 7 = ?' with the ? filled in"],
    'expression inside a sum' => [function (array &$l): void {
        $l['slides'][8]['items'][0] = ['text' => '`5 · ? = 12`', 'answer' => '5 · 2 + 2 = 12'];
    }, "slides.8.items.0.answer: must be '5 · ? = 12' with the ? filled in"],
    'two tasks in one' => [fn (array &$l) => $l['slides'][8]['items'][0]['text'] = '`25 : 7 = ?` `8 : 2 = ?`', 'slides.8.items.0.text: must ask one calculation'],
    'two right options' => [fn (array &$l) => $l['slides'][6]['options'][0]['correct'] = true, 'slides.6.options: exactly one must be correct, 2 are'],
    'no right option' => [function (array &$l): void {
        unset($l['slides'][6]['options'][1]['correct']);
    }, 'slides.6.options: exactly one must be correct, 0 are'],
    'right option does not hold' => [fn (array &$l) => $l['slides'][5]['options'][0]['text'] = '4 (qold. 1)', "slides.5.options.0: '4 (qold. 1)' in place of ? is not true, but marked correct"],
    'other option holds' => [fn (array &$l) => $l['slides'][5]['options'][1]['text'] = '`22 : 5`', "slides.5.options.1: '22 : 5' in place of ? is true, but not marked correct"],
    'option with a word' => [fn (array &$l) => $l['slides'][5]['options'][1]['text'] = '3 ta', "slides.5.options.1: '3 ta' in place of ? cannot be read"],
    'option read without its brackets' => [function (array &$l): void {
        $l['slides'][5]['text'] = '`5 · ? = 12`';
        $l['slides'][5]['options'] = [['text' => '2 + 2', 'correct' => true, 'why' => 'A'], ['text' => '3', 'why' => 'B']];
    }, "slides.5.options.0: '2 + 2' in place of ? is not true, but marked correct"],

    'corner' => [fn (array &$l) => $l['slides'][4]['scene'] = ['type' => 'corner', 'all' => 14, 'by' => 4], 'slides.4.scene.type: must be one of groups, jumps, '.implode(', ', LessonScenes::LIVE).' on this slide'],
    'pile outside think' => [fn (array &$l) => $l['slides'][2]['scene'] = ['type' => 'pile', 'total' => 14, 'item' => 'apple'], 'slides.2.scene.type: must be one of groups, jumps, '.implode(', ', LessonScenes::LIVE).' on this slide'],
    'groups on think' => [fn (array &$l) => $l['slides'][1]['scene'] = $l['slides'][2]['scene'], 'slides.1.scene.type: must be one of pile, '.implode(', ', LessonScenes::LIVE).' on this slide'],
    'pile total' => [fn (array &$l) => $l['slides'][1]['scene']['total'] = 37, 'slides.1.scene.total: must be a whole number from 2 to 36'],
    'unknown item' => [fn (array &$l) => $l['slides'][1]['scene']['item'] = 'pear', 'slides.1.scene.item: must be "apple" or "flower"'],
    'unknown item in groups' => [fn (array &$l) => $l['slides'][2]['scene']['item'] = 'pear', 'slides.2.scene.item: must be "apple" or "flower"'],
    'group size' => [fn (array &$l) => $l['slides'][2]['scene']['size'] = 11, 'slides.2.scene.size: must be a whole number from 1 to 10'],
    'too many groups' => [fn (array &$l) => $l['slides'][2]['scene'] = ['type' => 'groups', 'total' => 13, 'size' => 3, 'made' => 4], 'slides.2.scene.made: at most 3 groups of 3 can be drawn'],
    'too many groups with a hint' => [fn (array &$l) => $l['slides'][7]['scene'] = ['type' => 'groups', 'total' => 14, 'size' => 3, 'made' => 3, 'hint' => true], 'slides.7.scene.made: at most 2 groups of 3 can be drawn'],
    'rest is a whole group' => [fn (array &$l) => $l['slides'][2]['scene']['total'] = 16, 'slides.2.scene: the rest must be from 0 to size − 1'],
    'groups past the total' => [fn (array &$l) => $l['slides'][2]['scene']['total'] = 11, 'slides.2.scene: the rest must be from 0 to size − 1'],
    'hint without a group in the rest' => [fn (array &$l) => $l['slides'][7]['scene']['total'] = 8, 'slides.7.scene: the rest must be from size to 2 · size − 1'],
    'hint with two groups in the rest' => [fn (array &$l) => $l['slides'][7]['scene']['total'] = 12, 'slides.7.scene: the rest must be from size to 2 · size − 1'],
    'too many loose things' => [fn (array &$l) => $l['slides'][2]['scene'] = ['type' => 'groups', 'total' => 15, 'size' => 8, 'made' => 1], 'slides.2.scene: at most 6 loose things can be drawn'],
    'hint outside a mistake' => [function (array &$l): void {
        $l['slides'][2]['lines'] = ['Sanaymiz.'];
        $l['slides'][2]['scene'] = $l['slides'][7]['scene'];
    }, 'slides.2.scene.hint: is allowed only on a mistake slide'],
    'groups against the slide' => [fn (array &$l) => $l['slides'][2]['scene']['total'] = 15, 'slides.2.scene: no division on the slide is 15 : 4 = 3 with the rest 3'],
    'hint against wrong' => [fn (array &$l) => $l['slides'][7]['wrong'] = '11 : 3 = 1 (qold. 8)', 'slides.7.scene: wrong must be 11 : 3 = 2 with the rest 5'],
    'hint against right' => [fn (array &$l) => $l['slides'][7]['right'] = '3 · 3 + 2 = 11', 'slides.7.scene: right must be 11 : 3 = 3 with the rest 2'],
    'jump past the line' => [fn (array &$l) => $l['slides'][4]['scene']['max'] = 13, 'slides.4.scene.to: must lie on the line, at most 13'],
    'crowded line' => [function (array &$l): void {
        $l['slides'][4]['title'] = '14 : 1 ni sanaymiz';
        $l['slides'][4]['scene']['step'] = 1;
    }, 'slides.4.scene.step: the numbers under the line would overlap'],
    'jumps against the slide' => [fn (array &$l) => $l['slides'][4]['scene']['step'] = 5, 'slides.4.scene: no division on the slide is 14 : 5'],

    'unused picture' => [fn (array &$l) => $l['slides'][3]['art'] = 'sinov-bir', 'art.sinov-ikki: is used by no slide'],
    'unknown picture' => [fn (array &$l) => $l['slides'][0]['art'] = 'sinov-uch', 'slides.0.art: sinov-uch is not in art'],
    'absent file' => [fn (array &$l) => $l['art']['sinov-bir']['file'] = 'sinov-bir-v2.webp', 'art.sinov-bir.file: sinov-bir-v2.webp is not in public/images/lessons'],
    'free past the right edge' => [fn (array &$l) => $l['art']['sinov-bir']['free'] = [55, 5, 50, 80], 'art.sinov-bir.free: must lie inside the slide'],
    'free past the lower edge' => [fn (array &$l) => $l['art']['sinov-bir']['free'] = [5, 25, 50, 80], 'art.sinov-bir.free: must lie inside the slide'],
    'free without height' => [fn (array &$l) => $l['art']['sinov-bir']['free'] = [5, 5, 50, 0], 'art.sinov-bir.free: must lie inside the slide'],
    'free too narrow' => [fn (array &$l) => $l['art']['sinov-bir']['free'] = [5, 5, 39.5, 80], 'art.sinov-bir.free: must be at least 40 percent wide'],

    'html tag' => [fn (array &$l) => $l['slides'][0]['text'] = 'Sinov <b matni', 'slides.0.text: HTML is not allowed'],
    'html end tag' => [fn (array &$l) => $l['slides'][0]['text'] = 'Sinov </ matni', 'slides.0.text: HTML is not allowed'],
    'html comment' => [fn (array &$l) => $l['summary'] = 'Bu dars faqat <!-- sinov uchun.', 'summary: HTML is not allowed'],
    'curly apostrophe' => [fn (array &$l) => $l['art']['sinov-bir']['alt'] = "Birinchi bo\u{2018}lak rasmi", 'art.sinov-bir.alt: only the plain apostrophe is allowed'],
    'double space' => [fn (array &$l) => $l['slides'][0]['title'] = 'Sinov  matni', 'slides.0.title: has a double space or a space at an end'],
    'space at the end' => [fn (array &$l) => $l['sections'][0] = 'Birinchi ', 'sections.0: has a double space or a space at an end'],
    'line break' => [fn (array &$l) => $l['slides'][3]['notes'] = "Bir\nikki", 'slides.3.notes: has a line break or an invisible character'],
    'invisible character' => [fn (array &$l) => $l['slides'][3]['notes'] = "Bir\u{200B}ikki", 'slides.3.notes: has a line break or an invisible character'],
    'hyphen for minus' => [fn (array &$l) => $l['slides'][3]['notes'] = '9 - 4', 'slides.3.notes: minus is written −'],
    'cross for multiplication' => [fn (array &$l) => $l['slides'][3]['notes'] = '9 × 4', 'slides.3.notes: multiplication is written · and division :'],
    'fraction' => [fn (array &$l) => $l['slides'][3]['notes'] = '1/2 qism', 'slides.3.notes: a fraction must stand between backticks'],
    'spaced thousands' => [fn (array &$l) => $l['slides'][3]['notes'] = '12 000 ta', 'slides.3.notes: thousands are written without a space'],
    'lone backtick' => [fn (array &$l) => $l['slides'][3]['notes'] = 'Bir ` ikki', 'slides.3.notes: a backtick has no pair'],

    'unknown article' => [fn (array &$l) => $l['article'] = 'boshqa-mavzu', 'article: boshqa-mavzu is not in the maths content'],
]);

it('refuses words in a maths lesson and writes nothing', function (Closure $break, string $problem): void {
    [$code, $output] = runLessonImport(InventedLesson::json($break), ['--apply' => true, '--digest' => str_repeat('0', 64)]);

    expect($output)->toContain('  - '.$problem."\n")->not->toContain('Digest: ')
        ->and($code)->toBe(1)
        ->and(Lesson::query()->count())->toBe(0);
})->with([
    'passage' => [fn (array &$l) => $l['slides'][3] = InventedLesson::languageLesson()['slides'][1], 'slides.3.kind: passage is allowed only in a language lesson'],
    'example beside math on a rule' => [fn (array &$l) => $l['slides'][3]['example'] = 'quti', 'slides.3.example: is allowed only in a language lesson'],
    'example in a step' => [fn (array &$l) => $l['slides'][4]['steps'][0]['example'] = 'quti', 'slides.4.steps.0.example: is allowed only in a language lesson'],
    'proof' => [fn (array &$l) => $l['slides'][5]['proof'] = ['slide' => 'sinov-muqova', 'line' => 1], 'slides.5.proof: is allowed only in a language lesson'],
    'rule without math' => [function (array &$l): void {
        unset($l['slides'][3]['math']);
    }, 'slides.3.math: is missing'],
    'question longer than a maths question' => [fn (array &$l) => $l['slides'][6]['text'] = str_repeat('a', 61), 'slides.6.text: must be 3 to 60 characters, has 61'],
    'option longer than a maths option' => [fn (array &$l) => $l['slides'][6]['options'][0]['text'] = str_repeat('a', 21), 'slides.6.options.0.text: must be 1 to 20 characters, has 21'],
    'mistake longer than a calculation' => [fn (array &$l) => $l['slides'][7]['wrong'] = str_repeat('a', 29), 'slides.7.wrong: must be 3 to 28 characters, has 29'],
    'mistake in words' => [fn (array &$l) => $l['slides'][7]['wrong'] = 'quti', 'slides.7.wrong: must hold one of =, < or >'],
    'answer longer than a calculation' => [fn (array &$l) => $l['slides'][8]['items'][0]['answer'] = str_repeat('a', 29), 'slides.8.items.0.answer: must be 3 to 28 characters, has 29'],
    'answer in words' => [fn (array &$l) => $l['slides'][8]['items'][1]['answer'] = 'quti', 'slides.8.items.1.answer: must hold one of =, < or >'],
    'homework longer than a calculation' => [fn (array &$l) => $l['slides'][11]['homework'][0] = str_repeat('a', 29), 'slides.11.homework.0: must be 3 to 28 characters, has 29'],
    'sort in place of practice' => [fn (array &$l) => $l['slides'][8] = InventedLesson::languageLesson()['slides'][8], 'slides: at least one practice is needed'],
    'wrong sum in a sort' => [fn (array &$l) => $l['slides'][9] = [...InventedLesson::languageLesson()['slides'][9], 'items' => [['text' => '`2 + 2 = 5`'], ['text' => '`5 · 2 = 10`'], ['text' => '`10 − 1 = 9`']]], "slides.9.items.0.text: '2 + 2 = 5' is not true"],
    'open question in a sort' => [fn (array &$l) => $l['slides'][9] = [...InventedLesson::languageLesson()['slides'][9], 'items' => [['text' => '`2 + 2 = ?`'], ['text' => 'ikki'], ['text' => 'uch']]], "slides.9.items.0.text: '2 + 2 = ?' may not hold ? here"],
]);

it('accepts a sort and walnuts in a maths lesson and lists the sort for a person', function (): void {
    $contents = InventedLesson::json(function (array &$l): void {
        $l['slides'][1]['scene']['item'] = 'walnut';
        $l['slides'][2]['scene']['item'] = 'walnut';
        $l['slides'][9] = [...InventedLesson::languageLesson()['slides'][7], 'section' => 2];
    });
    [$code, $output] = runLessonImport($contents);

    expect($output)->toContain("A person must check the sort: sinov-savat: Narsa: quti, qalam; Rang: ko'k, yashil\n")
        ->toContain('A person must check the quiz: '.InventedLesson::UNCHECKED."\n")
        ->not->toContain('quiz: sinov-savol')
        ->not->toContain('mistake: ')
        ->not->toContain('practice: ')
        ->and($code)->toBe(0)
        ->and(importLesson($contents)->slides_count)->toBe(12);
});

it('compares the sums of a sort with the game set', function (): void {
    lessonGame(prompts: ['45 + 38 = ?']);
    [$code, $output] = runLessonImport(InventedLesson::json(fn (array &$l) => $l['slides'][9] = [
        ...InventedLesson::languageLesson()['slides'][9],
        'items' => [['text' => '`45 + 38 = 83`'], ['text' => 'ikki'], ['text' => 'uch']],
    ]));

    expect($output)->toContain('  - slides.10.game: sinov-toplam repeats 45+38 from the lesson')->and($code)->toBe(1);
});

it('stores a language lesson as a draft and lists every answer for a person', function (string $code, string $slug): void {
    $subject = EducationSubject::query()->updateOrCreate(['slug' => $slug], ['code' => $code, 'name' => 'Sinov']);
    $break = fn (array &$l) => $l['subject'] = $code;
    $contents = InventedLesson::languageLessonJson($break);
    [$exit, $output] = runLessonImport($contents);
    preg_match_all('/^A person must check the (.+)$/m', $output, $listed);

    expect($exit)->toBe(0)
        ->and($output)->not->toContain('Warning')
        ->and($listed[1])->toBe([
            "quiz: sinov-savol: osmon rangiga o'xshash ko'k (in the text: Stolda ko'k quti turibdi.)",
            "mistake: sinov-xato: Qutida to'rtta qalam bor ekan. (wrong: Qutida beshta qalam bor ekan.)",
            "sort: sinov-savat: Narsa: quti, qalam; Rang: ko'k, yashil",
            'sort: sinov-juft: quti – qutilar; stol – stollar; gap – gaplar',
            'sort: sinov-tartib: stol; quti; qalam',
            "practice: sinov-mashq: Qutida to'rtta qalam bor.; Stolda.",
        ])
        ->and(Lesson::query()->count())->toBe(0);

    $lesson = importLesson($contents);

    expect($lesson->subject_id)->toBe($subject->getKey())
        ->and($lesson->article)->toBeNull()
        ->and($lesson->status)->toBe(Lesson::STATUS_DRAFT)
        ->and($lesson->document)->toBe(InventedLesson::languageLesson($break));
})->with([['ona_tili', 'ona-tili'], ['oqish_savodxonligi', 'oqish-savodxonligi']]);

it('prints an answer as it stands in the file', function (): void {
    [$code, $output] = runLessonImport(InventedLesson::languageLessonJson(fn (array &$l) => $l['slides'][9]['items'][0]['text'] = '<info>stol</info>'));

    expect($output)->toContain('A person must check the sort: sinov-tartib: <info>stol</info>; quti; qalam')->and($code)->toBe(1);
});

it('refuses a language subject the site does not hold', function (string $subject): void {
    EducationSubject::query()->where('code', $subject)->update(['code' => 'boshqa']);
    [$code, $output] = runLessonImport(InventedLesson::languageLessonJson(fn (array &$l) => $l['subject'] = $subject));

    expect($output)->toContain("  - subject: {$subject} must match exactly one subject")->and($code)->toBe(1);
})->with(['ona_tili', 'oqish_savodxonligi']);

it('accepts a language lesson at its limits', function (Closure $change): void {
    EducationSubject::query()->updateOrCreate(['slug' => 'oqish-savodxonligi'], ['code' => 'oqish_savodxonligi', 'name' => 'Sinov']);
    [$code, $output] = runLessonImport(InventedLesson::languageLessonJson($change));

    expect($output)->toContain('Digest: ')->and($code)->toBe(0);
})->with([
    'longest words' => [function (array &$l): void {
        $l['slides'][1]['lines'][0] = str_repeat('a', 110);
        $l['slides'][3]['example'] = str_repeat('a', 40);
        $l['slides'][4]['steps'][1]['example'] = str_repeat('a', 32);
        $l['slides'][5]['text'] = str_repeat('a', 80);
        $l['slides'][5]['options'][0]['text'] = str_repeat('a', 32);
        $l['slides'][6]['wrong'] = str_repeat('a', 40);
        $l['slides'][6]['right'] = str_repeat('b', 40);
        $l['slides'][7]['text'] = str_repeat('a', 60);
        $l['slides'][7]['why'] = str_repeat('a', 100);
        $l['slides'][7]['baskets'][0] = str_repeat('a', 18);
        $l['slides'][7]['items'][0]['text'] = str_repeat('a', 40);
        $l['slides'][8]['items'][0] = ['text' => str_repeat('a', 40), 'match' => str_repeat('b', 40)];
        $l['slides'][9]['items'][0]['text'] = str_repeat('a', 40);
        $l['slides'][10]['items'][0]['answer'] = str_repeat('a', 60);
        $l['slides'][12]['homework'][0] = str_repeat('a', 60);
    }],
    'shortest words' => [function (array &$l): void {
        $l['slides'][6]['wrong'] = 'a';
        $l['slides'][6]['right'] = 'b';
        $l['slides'][10]['items'][0]['answer'] = 'a';
    }],
    'most entries' => [function (array &$l): void {
        $l['slides'][1]['lines'] = array_fill(0, 7, 'Quti turibdi.');
        $l['slides'][5]['proof']['line'] = 7;
        $l['slides'][7]['baskets'][] = 'Son';
        $l['slides'][7]['items'] = array_map(fn (int $n): array => ['text' => 'narsa '.$n, 'to' => $n % 3], range(1, 8));
        $l['slides'][8]['items'] = array_map(fn (int $n): array => ['text' => 'chap '.$n, 'match' => "o'ng ".$n], range(1, 5));
        $l['slides'][9]['items'] = array_map(fn (int $n): array => ['text' => 'narsa '.$n], range(1, 6));
    }],
    'a sort without a practice' => [function (array &$l): void {
        array_splice($l['slides'], 10, 1);
    }],
    'a practice without a sort' => [function (array &$l): void {
        array_splice($l['slides'], 7, 3);
    }],
    'an initial and a quoted sentence in one line' => [fn (array &$l) => $l['slides'][1]['lines'] = ['Matnni A. Sinovchi yozdi.', '«Kel! Qutini och», dedi u.']],
    'a proof whose slide id holds numbers' => [function (array &$l): void {
        $l['slides'][1]['id'] = $l['slides'][5]['proof']['slide'] = 'matn-1-2';
    }],
    'a dash that is not a word' => [fn (array &$l) => $l['slides'][1]['lines'] = [str_repeat('a ', 38).'– a', 'quti –', '– – –']],
]);

it('caps the words of a passage by grade', function (int $grade, int $most): void {
    EducationSubject::query()->updateOrCreate(['slug' => 'oqish-savodxonligi'], ['code' => 'oqish_savodxonligi', 'name' => 'Sinov']);
    $with = fn (int $words): string => InventedLesson::languageLessonJson(function (array &$l) use ($grade, $words): void {
        $l['grade'] = $grade;
        $l['slides'][1]['lines'] = array_map(fn (array $line): string => implode(' ', $line), array_chunk(array_fill(0, $words, 'soz'), 20));
    });

    [$code, $output] = runLessonImport($with($most));
    [$refused, $refusal] = runLessonImport($with($most + 1));

    expect($output)->toContain('Digest: ')->and($code)->toBe(0)
        ->and($refusal)->toContain("  - slides.1.lines: must hold at most {$most} words in grade {$grade}, has ".($most + 1))->and($refused)->toBe(1);
})->with([[1, 25], [2, 40], [3, 55], [4, 70], [5, 90], [11, 90]]);

it('refuses a broken language lesson and writes nothing', function (Closure $break, string $problem): void {
    EducationSubject::query()->updateOrCreate(['slug' => 'oqish-savodxonligi'], ['code' => 'oqish_savodxonligi', 'name' => 'Sinov']);
    [$code, $output] = runLessonImport(InventedLesson::languageLessonJson($break), ['--apply' => true, '--digest' => str_repeat('0', 64)]);

    expect($output)->toContain('  - '.$problem."\n")->not->toContain('Digest: ')
        ->and($code)->toBe(1)
        ->and(Lesson::query()->count())->toBe(0);
})->with([
    'article' => [fn (array &$l) => $l['article'] = InventedLesson::ARTICLE, 'article: is allowed only in a maths lesson'],
    'game' => [fn (array &$l) => $l['slides'][11] = InventedLesson::document()['slides'][10], 'slides.11.kind: game is allowed only in a maths lesson'],
    'scene on think' => [fn (array &$l) => $l['slides'][11] += ['scene' => ['type' => 'pile', 'total' => 4, 'item' => 'apple'], 'alt' => "To'rtta olma"], 'slides.11.scene: is allowed only in a maths lesson'],
    'scene on explain' => [fn (array &$l) => $l['slides'][2] += ['scene' => ['type' => 'groups', 'total' => 4, 'size' => 2, 'made' => 2], 'alt' => 'Ikkita guruh'], 'slides.2.scene: is allowed only in a maths lesson'],
    'scene on steps' => [fn (array &$l) => $l['slides'][4] += ['scene' => ['type' => 'groups', 'total' => 4, 'size' => 2, 'made' => 2], 'alt' => 'Ikkita guruh'], 'slides.4.scene: is allowed only in a maths lesson'],
    'scene on a mistake' => [fn (array &$l) => $l['slides'][6] += ['scene' => ['type' => 'groups', 'total' => 4, 'size' => 2, 'made' => 2], 'alt' => 'Ikkita guruh'], 'slides.6.scene: is allowed only in a maths lesson'],
    'math on a rule' => [fn (array &$l) => $l['slides'][3]['math'] = '2 + 2 = 4', 'slides.3.math: is allowed only in a maths lesson'],
    'rule without an example' => [function (array &$l): void {
        unset($l['slides'][3]['example']);
    }, 'slides.3.example: is missing'],
    'example length' => [fn (array &$l) => $l['slides'][3]['example'] = str_repeat('a', 41), 'slides.3.example: must be 1 to 40 characters, has 41'],
    'math in a step' => [fn (array &$l) => $l['slides'][4]['steps'][0]['math'] = '2 + 2 = 4', 'slides.4.steps.0.math: is allowed only in a maths lesson'],
    'step example length' => [fn (array &$l) => $l['slides'][4]['steps'][1]['example'] = str_repeat('a', 33), 'slides.4.steps.1.example: must be 1 to 32 characters, has 33'],
    'question length' => [fn (array &$l) => $l['slides'][5]['text'] = str_repeat('a', 81), 'slides.5.text: must be 3 to 80 characters, has 81'],
    'option length' => [fn (array &$l) => $l['slides'][5]['options'][1]['text'] = str_repeat('a', 33), 'slides.5.options.1.text: must be 1 to 32 characters, has 33'],
    'two right options' => [fn (array &$l) => $l['slides'][5]['options'][1]['correct'] = true, 'slides.5.options: exactly one must be correct, 2 are'],
    'equal wrong and right' => [fn (array &$l) => $l['slides'][6]['wrong'] = $l['slides'][6]['right'], 'slides.6: wrong and right must differ'],
    'wrong length' => [fn (array &$l) => $l['slides'][6]['wrong'] = str_repeat('a', 41), 'slides.6.wrong: must be 1 to 40 characters, has 41'],
    'right length' => [fn (array &$l) => $l['slides'][6]['right'] = str_repeat('a', 41), 'slides.6.right: must be 1 to 40 characters, has 41'],
    'answer length' => [fn (array &$l) => $l['slides'][10]['items'][0]['answer'] = str_repeat('a', 61), 'slides.10.items.0.answer: must be 1 to 60 characters, has 61'],
    'homework length' => [fn (array &$l) => $l['slides'][12]['homework'][0] = str_repeat('a', 61), 'slides.12.homework.0: must be 3 to 60 characters, has 61'],
    'no practice and no sort' => [function (array &$l): void {
        array_splice($l['slides'], 7, 4);
    }, 'slides: at least one practice or sort is needed'],
    'no quiz' => [function (array &$l): void {
        array_splice($l['slides'], 5, 1);
    }, 'slides: at least one quiz is needed'],

    'proof without a line' => [function (array &$l): void {
        unset($l['slides'][5]['proof']['line']);
    }, 'slides.5.proof.line: is missing'],
    'proof slide form' => [fn (array &$l) => $l['slides'][5]['proof']['slide'] = 'Matn', 'slides.5.proof.slide: is not in the allowed form'],
    'proof line zero' => [fn (array &$l) => $l['slides'][5]['proof']['line'] = 0, 'slides.5.proof.line: must be a whole number from 1 to 7'],
    'proof line eight' => [fn (array &$l) => $l['slides'][5]['proof']['line'] = 8, 'slides.5.proof.line: must be a whole number from 1 to 7'],
    'proof past the last line' => [fn (array &$l) => $l['slides'][5]['proof']['line'] = 4, 'slides.5.proof.line: sinov-matn has only 3 lines, not 4'],
    'proof to nothing' => [fn (array &$l) => $l['slides'][5]['proof']['slide'] = 'sinov-boshqa', 'slides.5.proof.slide: sinov-boshqa is not an earlier passage'],
    'proof to another kind' => [fn (array &$l) => $l['slides'][5]['proof']['slide'] = 'sinov-izoh', 'slides.5.proof.slide: sinov-izoh is not an earlier passage'],
    'proof to a later passage' => [function (array &$l): void {
        $passage = array_splice($l['slides'], 1, 1);
        array_splice($l['slides'], 5, 0, [[...$passage[0], 'section' => 1]]);
    }, 'slides.4.proof.slide: sinov-matn is not an earlier passage'],

    'passage of one line' => [fn (array &$l) => $l['slides'][1]['lines'] = ['Quti turibdi.'], 'slides.1.lines: must hold 2 to 7 entries, has 1'],
    'passage of eight lines' => [fn (array &$l) => $l['slides'][1]['lines'] = array_fill(0, 8, 'Quti turibdi.'), 'slides.1.lines: must hold 2 to 7 entries, has 8'],
    'passage line length' => [fn (array &$l) => $l['slides'][1]['lines'][0] = str_repeat('a', 111), 'slides.1.lines.0: must be 3 to 110 characters, has 111'],
    'two sentences in a line' => [fn (array &$l) => $l['slides'][1]['lines'][1] = 'Quti turibdi. Qalam ham bor.', 'slides.1.lines.1: must hold one sentence'],
    'curly apostrophe in a passage' => [fn (array &$l) => $l['slides'][1]['lines'][0] = "Ko\u{2018}k quti turibdi.", 'slides.1.lines.0: only the plain apostrophe is allowed'],

    'sort without a mode' => [function (array &$l): void {
        unset($l['slides'][7]['mode']);
    }, 'slides.7.mode: must be one of baskets, pairs, order'],
    'unknown sort mode' => [fn (array &$l) => $l['slides'][7]['mode'] = 'drag', 'slides.7.mode: must be one of baskets, pairs, order'],
    'sort text length' => [fn (array &$l) => $l['slides'][7]['text'] = str_repeat('a', 61), 'slides.7.text: must be 3 to 60 characters, has 61'],
    'sort reason length' => [fn (array &$l) => $l['slides'][7]['why'] = str_repeat('a', 101), 'slides.7.why: must be 1 to 100 characters, has 101'],
    'one basket' => [fn (array &$l) => $l['slides'][7]['baskets'] = ['Narsa'], 'slides.7.baskets: must hold 2 to 3 entries, has 1'],
    'four baskets' => [fn (array &$l) => $l['slides'][7]['baskets'] = ['Bir', 'Ikki', 'Uch', "To'rt"], 'slides.7.baskets: must hold 2 to 3 entries, has 4'],
    'basket name length' => [fn (array &$l) => $l['slides'][7]['baskets'][0] = str_repeat('a', 19), 'slides.7.baskets.0: must be 1 to 18 characters, has 19'],
    'three basket items' => [function (array &$l): void {
        array_pop($l['slides'][7]['items']);
    }, 'slides.7.items: must hold 4 to 8 entries, has 3'],
    'nine basket items' => [fn (array &$l) => $l['slides'][7]['items'] = array_fill(0, 9, ['text' => 'quti', 'to' => 0]), 'slides.7.items: must hold 4 to 8 entries, has 9'],
    'basket item length' => [fn (array &$l) => $l['slides'][7]['items'][0]['text'] = str_repeat('a', 41), 'slides.7.items.0.text: must be 1 to 40 characters, has 41'],
    'item without a basket' => [function (array &$l): void {
        unset($l['slides'][7]['items'][0]['to']);
    }, 'slides.7.items.0.to: is missing'],
    'basket number as text' => [fn (array &$l) => $l['slides'][7]['items'][0]['to'] = '0', 'slides.7.items.0.to: must be a whole number from 0 to 2'],
    'basket outside the list' => [fn (array &$l) => $l['slides'][7]['items'][2]['to'] = 2, 'slides.7.items.2.to: 2 is not in baskets'],
    'empty basket' => [fn (array &$l) => $l['slides'][7]['baskets'][] = 'Son', 'slides.7.baskets.2: Son stays empty'],
    'two pairs' => [function (array &$l): void {
        array_pop($l['slides'][8]['items']);
    }, 'slides.8.items: must hold 3 to 5 entries, has 2'],
    'six pairs' => [fn (array &$l) => $l['slides'][8]['items'] = array_fill(0, 6, ['text' => 'quti', 'match' => 'qutilar']), 'slides.8.items: must hold 3 to 5 entries, has 6'],
    'pair text length' => [fn (array &$l) => $l['slides'][8]['items'][0]['text'] = str_repeat('a', 41), 'slides.8.items.0.text: must be 1 to 40 characters, has 41'],
    'pair match length' => [fn (array &$l) => $l['slides'][8]['items'][0]['match'] = str_repeat('a', 41), 'slides.8.items.0.match: must be 1 to 40 characters, has 41'],
    'pair without a match' => [function (array &$l): void {
        unset($l['slides'][8]['items'][0]['match']);
    }, 'slides.8.items.0.match: is missing'],
    'pairs with baskets' => [fn (array &$l) => $l['slides'][8]['baskets'] = ['Bir', 'Ikki'], 'slides.8.baskets: is unknown'],
    'left text twice' => [fn (array &$l) => $l['slides'][8]['items'][2]['text'] = 'quti', "slides.8.items.2.text: 'quti' is used twice"],
    'right text twice' => [fn (array &$l) => $l['slides'][8]['items'][2]['match'] = 'qutilar', "slides.8.items.2.match: 'qutilar' is used twice"],
    'text in both columns' => [fn (array &$l) => $l['slides'][8]['items'][2]['match'] = 'quti', "slides.8.items.2.match: 'quti' is used twice"],
    'two things in order' => [function (array &$l): void {
        array_pop($l['slides'][9]['items']);
    }, 'slides.9.items: must hold 3 to 6 entries, has 2'],
    'seven things in order' => [fn (array &$l) => $l['slides'][9]['items'] = array_fill(0, 7, ['text' => 'quti']), 'slides.9.items: must hold 3 to 6 entries, has 7'],
    'order item length' => [fn (array &$l) => $l['slides'][9]['items'][0]['text'] = str_repeat('a', 41), 'slides.9.items.0.text: must be 1 to 40 characters, has 41'],
    'order text twice' => [fn (array &$l) => $l['slides'][9]['items'][2]['text'] = 'stol', "slides.9.items.2.text: 'stol' is used twice"],
    'order with a basket' => [fn (array &$l) => $l['slides'][9]['items'][0]['to'] = 0, 'slides.9.items.0.to: is unknown'],
]);

it('refuses a file that is not one JSON object', function (string $contents, string $problem): void {
    [$code, $output] = runLessonImport($contents);

    expect($output)->toContain($problem)->and($code)->toBe(1);
})->with([
    'empty' => [" \n", 'Pass the lesson file on standard input'],
    'broken' => ['{', 'Invalid JSON'],
    'a list' => ['[1]', 'The file must contain a JSON object.'],
    'a number' => ['5', 'The file must contain a JSON object.'],
]);

it('refuses a grade or a subject the site does not hold exactly once', function (Closure $break, string $problem): void {
    $break($this->subject);
    [$code, $output] = runLessonImport(InventedLesson::json());

    expect($output)->toContain($problem)->and($code)->toBe(1);
})->with([
    'no grade' => [fn () => EducationGrade::query()->where('number', 3)->update(['number' => null]), 'grade: 3 must match exactly one grade'],
    'two grades' => [fn () => EducationGrade::query()->create(['number' => 3, 'code' => 'ikkinchi', 'name' => 'Ikkinchi']), 'grade: 3 must match exactly one grade'],
    'no subject' => [fn (EducationSubject $subject) => $subject->update(['code' => 'boshqa']), 'subject: matematika must match exactly one subject'],
]);

it('warns when the game set is not on the host', function (): void {
    [$code, $output] = runLessonImport(InventedLesson::json());

    expect($output)->toContain('Warning: slides.10.game: sinov-toplam is not on this host')->toContain('Digest: ')->and($code)->toBe(0);
});

it('warns when the game set is not open to visitors', function (): void {
    lessonGame(['visibility' => 'private']);
    [$code, $output] = runLessonImport(InventedLesson::json());

    expect($output)->toContain('Warning: slides.10.game: sinov-toplam is not open to visitors')->toContain('Digest: ')->and($code)->toBe(0);
});

it('refuses a game set that does not belong to the lesson', function (array $values, array $prompts, string $problem): void {
    lessonGame($values, $prompts);
    [$code, $output] = runLessonImport(InventedLesson::json());

    expect($output)->toContain('  - slides.10.game: sinov-toplam '.$problem)->and($code)->toBe(1);
})->with([
    'another game' => [['game' => 'jeopardy'], [], 'has another game'],
    'another language' => [['language' => 'ru'], [], 'has another language'],
    'another subject' => [['subject_id' => null], [], 'has another subject'],
    'another grade' => [['grade' => 4], [], 'has another grade'],
    'another count' => [['items_count' => 11], [], 'has another number of questions'],
    'a calculation of the lesson' => [[], ['81 : 9 = ?', '25 : 7 = ?'], 'repeats 25:7 from the lesson'],
]);

it('refuses a question in words that asks a calculation of the lesson', function (string $prompt, string $answer, ?string $shared): void {
    $item = ContentItem::query()->create(['set_id' => lessonGame()->getKey(), 'type' => 'question', 'prompt' => $prompt, 'sort_order' => 0]);
    $item->options()->create(['text' => '1', 'is_correct' => false, 'sort_order' => 0]);
    $item->options()->create(['text' => $answer, 'is_correct' => true, 'sort_order' => 1]);
    [$code, $output] = runLessonImport(InventedLesson::json(fn (array &$l) => $l['slides'][9] = [
        ...InventedLesson::languageLesson()['slides'][9],
        'items' => [['text' => '`45 − 38 = 7`'], ['text' => '`45 + 38 = 83`'], ['text' => 'uch']],
    ]));

    $shared === null
        ? expect($output)->not->toContain('repeats')->and($code)->toBe(0)
        : expect($output)->toContain("sinov-toplam repeats {$shared} from the lesson")->and($code)->toBe(1);
})->with([
    'less than' => ['38 soni 45 dan nechta kam?', '7', '45−38'],
    'more than' => ['45 dan 38 ta ko\'p son qaysi?', '83', '45+38'],
    'another question with the same numbers' => ['45 va 38 ning kattasi qaysi?', '45', null],
    'another calculation' => ['45 soni 39 dan nechta ko\'p?', '6', null],
]);

it('reads no more than a megabyte and shows no control characters', function (): void {
    $lesson = json_decode(InventedLesson::json(), true);
    $full = str_pad(json_encode($lesson), 1_048_576);
    [$code, $output] = runLessonImport($full);
    expect($output)->toContain('Digest: ')->and($code)->toBe(0);

    [$code, $output] = runLessonImport($full.' ');
    expect($output)->toContain('The file is larger than 1048576 bytes; nothing was written.')->not->toContain('Lesson: ')->and($code)->toBe(1);

    [$code, $output] = runLessonImport(json_encode([...$lesson, "sir\u{1B}[2J\u{202E}\nsoxta" => 1]));
    expect($output)->toContain('sir [2J soxta: is unknown')->not->toMatch('/[^\P{C}\n]/u')->and($code)->toBe(1);
});

it('refuses a source that names two sets', function (): void {
    lessonGame();
    lessonGame();
    [$code, $output] = runLessonImport(InventedLesson::json());

    expect($output)->toContain('  - slides.10.game: sinov-toplam names more than one set')->and($code)->toBe(1);
});

it('applies only with a well-formed approved digest', function (array $options, string $refusal): void {
    [$code, $output] = runLessonImport(InventedLesson::json(), ['--apply' => true, ...$options]);

    expect($output)->toContain($refusal)->and($code)->toBe(1)->and(Lesson::query()->count())->toBe(0);
})->with([
    'none' => [[], 'must hold 64 hex characters'],
    'short' => [['--digest' => 'abc'], 'must hold 64 hex characters'],
    'another' => [['--digest' => str_repeat('0', 64)], 'does not match the approved digest'],
]);

it('refuses the old digest when the file changed', function (): void {
    $digest = lessonDigest(InventedLesson::json());
    $changed = InventedLesson::json(fn (array &$l) => $l['title'] = 'Boshqa sinov');
    [$code, $output] = runLessonImport($changed, ['--apply' => true, '--digest' => $digest]);

    expect($output)->toContain('does not match the approved digest')->and($code)->toBe(1)->and(Lesson::query()->count())->toBe(0);
});

it('refuses the old digest when the stored lesson changed', function (array $change): void {
    $lesson = importLesson(InventedLesson::json());
    $next = InventedLesson::json(fn (array &$l) => $l['title'] = 'Boshqa sinov');
    $digest = lessonDigest($next);
    $lesson->update($change);
    [$code, $output] = runLessonImport($next, ['--apply' => true, '--digest' => $digest]);

    expect($output)->toContain('does not match the approved digest')->and($code)->toBe(1)->and($lesson->fresh()->title)->toBe('Sinov darsi');
})->with([
    'content' => [['content_hash' => str_repeat('b', 64)]],
    'status' => [['status' => Lesson::STATUS_WITHDRAWN]],
]);

it('refuses a row that changed between the plan and the write', function (): void {
    $lesson = importLesson(InventedLesson::json());
    $importer = app(LessonImporter::class);
    $plan = $importer->plan(InventedLesson::json(fn (array &$l) => $l['title'] = 'Boshqa sinov'));
    $lesson->update(['status' => Lesson::STATUS_WITHDRAWN]);

    expect(fn () => $importer->apply($plan))->toThrow(RuntimeException::class, 'The stored lesson changed after the plan was made.')
        ->and($lesson->fresh()->title)->toBe('Sinov darsi');
});

it('writes nothing when an unchanged file is imported again', function (): void {
    $contents = InventedLesson::json();
    $first = lessonDigest($contents);
    $lesson = importLesson($contents);
    $this->travel(5)->minutes();

    [$refused, $refusal] = runLessonImport($contents, ['--apply' => true, '--digest' => $first]);
    $digest = lessonDigest($contents);
    $writes = [];
    DB::listen(function ($query) use (&$writes): void {
        if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
            $writes[] = $query->sql;
        }
    });
    [$code, $output] = runLessonImport($contents, ['--apply' => true, '--digest' => $digest]);

    expect($refused)->toBe(1)->and($refusal)->toContain('does not match the approved digest')
        ->and($code)->toBe(0)
        ->and($output)->toContain('Action: unchanged')->toContain('already holds this file; nothing was written')
        ->and($writes)->toBe([])
        ->and($lesson->fresh()->updated_at->equalTo($lesson->updated_at))->toBeTrue();
});

it('updates a stored lesson and keeps its status, publication time and identity', function (string $status, int $audited): void {
    lessonGame();
    $lesson = importLesson(InventedLesson::json());
    $lesson->update(['status' => $status, 'published_at' => '2026-12-01 10:00:00']);
    $next = InventedLesson::json(function (array &$l): void {
        $l['title'] = 'Boshqa sinov';
        $l['position'] = 9;
        array_splice($l['slides'], 9, 1);
    });
    $updated = importLesson($next);

    expect($updated->only(['id', 'uuid', 'slug', 'status', 'title', 'position', 'slides_count', 'content_hash']))->toBe([
        'id' => $lesson->id,
        'uuid' => $lesson->uuid,
        'slug' => 'sinov-darsi',
        'status' => $status,
        'title' => 'Boshqa sinov',
        'position' => 9,
        'slides_count' => 11,
        'content_hash' => hash('sha256', $next),
    ])
        ->and($updated->published_at->toDateTimeString())->toBe('2026-12-01 10:00:00')
        ->and(AdminAuditLog::query()->count())->toBe($audited);

    if ($audited === 1) {
        $entry = AdminAuditLog::query()->sole();

        expect($entry->action)->toBe('content.lesson_updated')
            ->and($entry->before)->toBe(['content_hash' => $lesson->content_hash, 'slides_count' => 12])
            ->and($entry->after)->toBe(['content_hash' => hash('sha256', $next), 'slides_count' => 11])
            ->and($entry->context)->toBe(['lesson_id' => $lesson->id, 'source' => InventedLesson::SOURCE]);
    }
})->with([
    'draft' => [Lesson::STATUS_DRAFT, 0],
    'withdrawn' => [Lesson::STATUS_WITHDRAWN, 0],
    'published' => [Lesson::STATUS_PUBLISHED, 1],
]);

it('refuses another address for a lesson that was published once', function (string $status): void {
    $lesson = importLesson(InventedLesson::json());
    $lesson->update(['status' => $status, 'published_at' => now()]);
    [$code, $output] = runLessonImport(InventedLesson::json(fn (array &$l) => $l['slug'] = 'boshqa-manzil'));

    expect($output)->toContain('  - slug: the stored lesson keeps its address uz/sinov-darsi')->and($code)->toBe(1)
        ->and($lesson->fresh()->slug)->toBe('sinov-darsi');
})->with([Lesson::STATUS_PUBLISHED, Lesson::STATUS_WITHDRAWN]);

it('corrects the address of a draft that was never published', function (): void {
    $lesson = importLesson(InventedLesson::json());
    $corrected = importLesson(InventedLesson::json(fn (array &$l) => $l['slug'] = 'boshqa-manzil'));

    expect($corrected->getKey())->toBe($lesson->getKey())
        ->and($corrected->slug)->toBe('boshqa-manzil')
        ->and(Lesson::query()->count())->toBe(1);
});

it('refuses an address that belongs to another lesson', function (): void {
    importLesson(InventedLesson::json());
    [$code, $output] = runLessonImport(InventedLesson::json(fn (array &$l) => $l['source'] = 'lesson-uz-g3-boshqa'));

    expect($output)->toContain('  - slug: sinov-darsi belongs to another lesson')->and($code)->toBe(1)
        ->and(Lesson::query()->count())->toBe(1);
});

it('refuses to update a published lesson whose game set is not on the host', function (): void {
    importLesson(InventedLesson::json())->update(['status' => Lesson::STATUS_PUBLISHED, 'published_at' => now()]);
    [$code, $output] = runLessonImport(InventedLesson::json(fn (array &$l) => $l['title'] = 'Boshqa sinov'));

    expect($output)->toContain('  - slides.10.game: sinov-toplam is not on this host')->and($code)->toBe(1);
});

it('refuses to write while another import holds the lock', function (): void {
    $contents = InventedLesson::json();
    $digest = lessonDigest($contents);
    $lock = Cache::lock(ImportLessonCommand::LOCK_KEY, 60);
    expect($lock->get())->toBeTrue();
    [$code, $output] = runLessonImport($contents, ['--apply' => true, '--digest' => $digest]);
    $lock->release();

    expect($output)->toContain('Another lesson import is running')->and($code)->toBe(1)->and(Lesson::query()->count())->toBe(0);

    importLesson($contents);
    expect(Cache::lock(ImportLessonCommand::LOCK_KEY, 60)->get())->toBeTrue();
});

it('shows no lesson text when the database refuses the write', function (): void {
    $contents = InventedLesson::json(fn (array &$l) => $l['slides'][3]['notes'] = 'yopiq belgi');
    $digest = lessonDigest($contents);
    DB::statement("create trigger lessons_refuse before insert on lessons begin select raise(abort, 'refused'); end");
    [$code, $output] = runLessonImport($contents, ['--apply' => true, '--digest' => $digest]);

    expect($output)->toContain('The database refused the lesson (SQLSTATE ')->not->toContain('yopiq belgi')
        ->and($code)->toBe(1)
        ->and(Lesson::query()->count())->toBe(0);
});
