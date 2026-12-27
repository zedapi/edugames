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

    return Lesson::query()->where('source', InventedLesson::SOURCE)->sole();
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
    'another language' => [fn (array &$l) => $l['language'] = 'en', 'language: must be "uz"'],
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
    'part without corner' => [fn (array &$l) => $l['slides'][4]['steps'][0]['part'] = 1, 'slides.4.steps.0.part: part exists only beside a corner scene'],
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

    'corner' => [fn (array &$l) => $l['slides'][4]['scene'] = ['type' => 'corner', 'all' => 14, 'by' => 4], 'slides.4.scene.type: corner is not supported yet'],
    'pile outside think' => [fn (array &$l) => $l['slides'][2]['scene'] = ['type' => 'pile', 'total' => 14, 'item' => 'apple'], 'slides.2.scene.type: must be one of groups, jumps on this slide'],
    'groups on think' => [fn (array &$l) => $l['slides'][1]['scene'] = $l['slides'][2]['scene'], 'slides.1.scene.type: must be one of pile on this slide'],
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
    'fraction' => [fn (array &$l) => $l['slides'][3]['notes'] = '1/2 qism', 'slides.3.notes: fractions are not supported'],
    'spaced thousands' => [fn (array &$l) => $l['slides'][3]['notes'] = '12 000 ta', 'slides.3.notes: thousands are written without a space'],
    'lone backtick' => [fn (array &$l) => $l['slides'][3]['notes'] = 'Bir ` ikki', 'slides.3.notes: a backtick has no pair'],

    'unknown article' => [fn (array &$l) => $l['article'] = 'boshqa-mavzu', 'article: boshqa-mavzu is not in the maths content'],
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

it('refuses an address that differs from the stored one', function (): void {
    $lesson = importLesson(InventedLesson::json());
    [$code, $output] = runLessonImport(InventedLesson::json(fn (array &$l) => $l['slug'] = 'boshqa-manzil'));

    expect($output)->toContain('  - slug: the stored lesson keeps its address uz/sinov-darsi')->and($code)->toBe(1)
        ->and($lesson->fresh()->slug)->toBe('sinov-darsi');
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
