<?php

use App\Models\ContentSet;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Lessons\LessonAccess;
use App\Services\Lessons\LessonScenes;
use App\Services\Lessons\LessonValidator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MarkedLesson;
use Tests\Support\NumberLesson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.lessons.enabled', true);
    EducationSubject::query()->updateOrCreate(['slug' => 'matematika'], ['code' => 'matematika', 'name' => 'Matematika']);
});

function numberLessonProblems(?Closure $break = null): array
{
    return app(LessonValidator::class)->validate(NumberLesson::document($break))['problems'];
}

function numberLessonMarkup(): string
{
    config()->set('edugames.lessons.rating_enabled', false);
    MarkedLesson::store(NumberLesson::document());
    app()->instance(LessonAccess::class, new class extends LessonAccess
    {
        public function hasFull(?User $user): bool
        {
            return true;
        }
    });
    $html = (string) test()->get('/uz/lessons/'.NumberLesson::SLUG.'/present')->assertOk()->getContent();
    $html = str_replace([url('/').'/', str_replace('/', '\\/', url('/')).'\\/'], ['/', '\\/'], (string) preg_replace('/ nonce="[^"]*"/', ' nonce="harness"', $html));
    preg_match('/<main id="main-content".*<\/main>/s', $html, $deck);
    preg_match('/<article class="lesson-plan">.*<\/article>/s', $html, $plan);

    return ($deck[0] ?? '').($plan[0] ?? '');
}

it('accepts fractions, units and large numbers, and lists what it did not check', function (): void {
    expect(app(LessonValidator::class)->validate(NumberLesson::document()))->toBe([
        'problems' => [],
        'warnings' => [],
        'unchecked' => [
            'cards: kartalar: `2/15 + 9/15 = ?` – 11/15; 28 ning `1/7` qismi – 4; `6 kg = ? g` – 6000; `1/6` va `1/3` – <; Dars qachon? – 8:30; `60000 : 2 = ?` – 30000',
            'sort: savat: Katta: `8/9`, `6/7`; Kichik: `1/8`, `2/11`',
        ],
    ]);
});

it('refuses a wrong or misplaced number', function (Closure $break, string $problem): void {
    expect(numberLessonProblems($break))->toContain($problem);
})->with([
    'a bare fraction in a text' => [fn (array &$l) => $l['slides'][2]['items'][0] = 'Bugun 1/7 ni olamiz.', 'slides.2.items.0: a fraction must stand between backticks'],
    'a bare fraction in a title' => [fn (array &$l) => $l['slides'][2]['title'] = '1/7 haqida', 'slides.2.title: a fraction must stand between backticks'],
    'a bare fraction on the front of a card' => [fn (array &$l) => $l['slides'][10]['items'][1]['text'] = '28 ning 1/7 qismi', 'slides.10.items.1.text: a fraction must stand between backticks'],
    'a zero under the bar' => [fn (array &$l) => $l['slides'][2]['items'][0] = '`3/0` ni olamiz.', 'slides.2.items.0: a fraction is two whole numbers from 1 to 100, written 3/4'],
    'more than a hundred' => [fn (array &$l) => $l['slides'][13]['homework'][0] = '8/130 − 2/130', 'slides.13.homework.0: a fraction is two whole numbers from 1 to 100, written 3/4'],
    'spaces in a fraction' => [fn (array &$l) => $l['slides'][4]['math'] = '2 / 13 + 5/13 = 7/13', 'slides.4.math: a fraction is two whole numbers from 1 to 100, written 3/4'],
    'a question inside a fraction' => [fn (array &$l) => $l['slides'][8]['text'] = '`3/11 + 5/11 = ?/11`', 'slides.8.text: a fraction is two whole numbers from 1 to 100, written 3/4'],
    'a wrong sum of fractions' => [fn (array &$l) => $l['slides'][4]['math'] = '2/13 + 5/13 = 7/26', "slides.4.math: '2/13 + 5/13 = 7/26' is not true"],
    'a wrong option marked right' => [function (array &$l): void {
        unset($l['slides'][8]['options'][1]['correct']);
        $l['slides'][8]['options'][0]['correct'] = true;
    }, "slides.8.options.0: '8/22' in place of ? is not true, but marked correct"],
    'two options of one value' => [fn (array &$l) => $l['slides'][8]['options'][0]['text'] = '16/22', "slides.8.options.0: '16/22' in place of ? is true, but not marked correct"],
    'a wrong number of grams on a card' => [fn (array &$l) => $l['slides'][10]['items'][2]['answer'] = '600', "slides.10.items.2.answer: '600' does not make '6 kg = ? g' true"],
    'a wrong number of grams in a quiz' => [function (array &$l): void {
        unset($l['slides'][9]['options'][0]['correct']);
        $l['slides'][9]['options'][1]['correct'] = true;
    }, "slides.9.options.1: '450' in place of ? is not true, but marked correct"],
    'a wrong hour' => [fn (array &$l) => $l['slides'][5]['math'] = '1 soat = 100 min', "slides.5.math: '1 soat = 100 min' is not true"],
    'two kinds of unit' => [fn (array &$l) => $l['slides'][3]['lines'][0] = '`6 kg = 6000 m`', "slides.3.lines.0: '6 kg = 6000 m' cannot be read as a calculation"],
    'a question of two kinds' => [fn (array &$l) => $l['slides'][13]['homework'][1] = '`3 t = ? km`', "slides.13.homework.1: '3 t = ? km' cannot be read as a calculation"],
    'a time between backticks' => [fn (array &$l) => $l['slides'][5]['lines'][0] = 'Soat `8:30` da.', "slides.5.lines.0: '8:30' looks like a time, which stands without backticks"],
    'a rounded value between backticks' => [fn (array &$l) => $l['slides'][5]['lines'][1] = '`682 ≈ 700`', "slides.5.lines.1: '682 ≈ 700' cannot be read as a calculation"],
]);

it('reads a question whose answer brings its own unit', function (string $question, string $right, string $wrong): void {
    $problems = fn (string $option): array => numberLessonProblems(function (array &$l) use ($question, $option): void {
        $l['slides'][9]['text'] = "`{$question}`";
        $l['slides'][9]['options'] = [['text' => $option, 'correct' => true, 'why' => 'Ha.'], ['text' => '999 g', 'why' => "Yo'q."]];
    });

    expect($problems($right))->toBe([])->and($problems($wrong))->not->toBe([]);
})->with([
    ['6 kg 45 g = ?', '6045 g', '6450 g'],
    ['6 kg 45 g = ?', '6045 g', '6045'],
    ['9 kg − ? = 2 kg', '7 kg', '7'],
]);

it('does not take the digits of a fraction for the sum of a scene', function (string $calculation, bool $agrees): void {
    $check = new ReflectionMethod(LessonScenes::class, 'agrees');

    expect($check->invoke(app(LessonScenes::class), [$calculation], ['8+3'], 11, 8))->toBe($agrees);
})->with([
    ['8 + 3 = 11', true],
    ['2/8 + 3 = 13/4', false],
    ['8 + 3/5 = 43/5', false],
]);

it('tells two sums of fractions apart when it compares them with the questions', function (): void {
    $expressions = new ReflectionMethod(LessonValidator::class, 'expressions');
    $read = fn (string $text): array => $expressions->invoke(app(LessonValidator::class), $text);

    expect($read('2/8 + 3/8 = ?'))->toBe(['2/8+3/8'])
        ->and($read('4/8 + 3/8 = ?'))->toBe(['4/8+3/8'])
        ->and(ContentSet::query()->count())->toBe(0);
});

it('keeps fractions out of a language lesson except between backticks', function (): void {
    $problems = function (string $task): string {
        $lesson = MarkedLesson::words();
        $lesson['slides'][count($lesson['slides']) - 1]['homework'] = [$task];

        return implode("\n", app(LessonValidator::class)->validate($lesson)['problems']);
    };

    expect($problems('Kitobning 1/2 qismi'))->toContain('homework.0: a fraction must stand between backticks')
        ->and($problems('Kitobning `1/2` qismi'))->not->toContain('fraction');
});

it('draws a fraction in every place and keeps the file as it was', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $markup = numberLessonMarkup();
    $path = base_path('tests/browser/support/lesson-numbers.fixture.json');
    $plain = (string) preg_replace('/<script.*?<\/script>|<span class="ls-frac"><span>\d+\/\d+<\/span>|<[^>]*>/s', ' ', $markup);

    if (getenv('LESSON_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode(['entries' => ['resources/css/lessons.css', 'resources/js/lessons/present.js'], 'numbers' => $markup], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    expect($plain)->not->toMatch('/\d\/\d/')->not->toMatch('/\d{5}/')
        ->and($markup)->toContain("48\u{202F}000 ta mix")
        ->and(json_decode((string) file_get_contents($path), true)['numbers'] ?? null)->toBe($markup)
        ->and(json_encode(NumberLesson::document(), JSON_UNESCAPED_UNICODE))->not->toContain("\u{202F}");
});
