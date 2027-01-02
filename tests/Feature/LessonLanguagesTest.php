<?php

use App\Models\Lesson;
use App\Services\Lessons\LessonImporter;
use App\Services\Lessons\LessonNotation;
use App\Services\Lessons\LessonValidator;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Tests\Support\InventedLesson;
use Tests\Support\LanguageLesson;
use Tests\Support\StoredLesson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->root = StoredLesson::files();
});

afterEach(fn () => File::deleteDirectory($this->root));

/**
 * @return list<string>
 */
function languageProblems(string $language, array $changes = []): array
{
    $document = $language === 'uz' ? InventedLesson::document() : LanguageLesson::document($language);

    foreach ($changes as $at => $value) {
        $value === null ? Arr::forget($document, $at) : Arr::set($document, $at, $value);
    }

    return app(LessonValidator::class)->validate($document, host: false)['problems'];
}

it('accepts a lesson of each language in the canonical notation', function (string $language): void {
    expect(languageProblems($language))->toBe([]);
})->with(LessonNotation::LANGUAGES);

it('refuses what belongs to another language and names the slide', function (string $language, array $changes, string $problem): void {
    expect(implode("\n", languageProblems($language, $changes)))->toContain($problem);
})->with([
    'the sign of another notation' => ['en', ['slides.3.math' => '3 × 4 + 2 = 14'], 'slides.3.math'],
    'the division sign of another notation' => ['es', ['slides.10.homework.0' => '`34 ÷ 8 = ?`'], 'slides.10.homework.0'],
    'the remainder of another notation' => ['en', ['slides.7.right' => '11 : 3 = 3 R 2'], 'slides.7.right'],
    'division without spaces' => ['de', ['slides.7.right' => '11:3 = 3 (qold. 2)'], 'slides.7.right: division is written with a space on both sides of :'],
    'division without spaces that looks like no time' => ['ru', ['slides.10.homework.0' => '`34:8 = ?`'], 'slides.10.homework.0: division is written'],
    'division without one space' => ['en', ['slides.10.homework.0' => '`34 :8 = ?`'], 'slides.10.homework.0: division is written'],
    'an Uzbek unit in English' => ['en', ['slides.3.lines.0' => 'We waited 2 soat.'], 'slides.3.lines.0: soat is not a unit of the language en'],
    'Uzbek centners in English' => ['en', ['slides.3.lines.0' => 'That is 5 s of apples.'], 'slides.3.lines.0: s is not a unit of the language en'],
    'a Latin unit in Russian' => ['ru', ['slides.4.lines.0' => '`5 · 3 = 15 cm²`'], 'slides.4.lines.0: cm² is not a unit of the language ru'],
    'a Russian unit in Uzbek' => ['uz', ['slides.3.lines.0' => '5 см'], 'slides.3.lines.0: см is not a unit of the language uz'],
    'decimetres in German' => ['de', ['slides.3.lines.0' => '5 dm'], 'slides.3.lines.0: dm is not a unit of the language de'],
    'decimetres of a scene in English' => ['en', ['slides.4.scene.unit' => 'dm'], 'slides.4.scene: dm is not a unit of the language en'],
    'a Latin letter in Russian' => ['ru', ['slides.3.lines.0' => 'Мы cчитаем.'], 'slides.3.lines.0: Latin letters are refused in the language ru'],
    'a Latin letter in the other name of a picture' => ['ru', ['art.one.alt' => 'Дети и lampa'], 'art.one.alt: Latin letters are refused in the language ru'],
    'a Cyrillic letter in German' => ['de', ['slides.3.lines.0' => 'Wir zаhlen.'], 'slides.3.lines.0: Cyrillic letters are refused in the language de'],
    'the other order of equal groups in English' => ['en', ['slides.2.lines.0' => '`4 · 3 = 12`'], 'slides.2.lines.0: 4 · 3 must be written 3 · 4 in the language en'],
    'the other order of equal groups in Russian' => ['ru', ['slides.2.lines.0' => '`3 · 4 = 12`'], 'slides.2.lines.0: 3 · 4 must be written 4 · 3 in the language ru'],
    'the other order of an area in Spanish' => ['es', ['slides.4.lines.0' => '`5 cm · 3 cm = 15 cm²`'], 'slides.4.lines.0: 5 · 3 must be written 3 · 5 in the language es'],
    'the other order of jumps in German' => ['de', ['slides.5.steps.1.math' => '4 · 3 = 12'], 'slides.5.steps.1.math: 4 · 3 must be written 3 · 4 in the language de'],
    'a quarter in English' => ['en', ['quarter' => 2], 'quarter: is refused in the language en'],
    'a quarter in German' => ['de', ['quarter' => 2], 'quarter: is refused in the language de'],
    'a quarter in Spanish' => ['es', ['quarter' => 2], 'quarter: is refused in the language es'],
    'no quarter in Russian' => ['ru', ['quarter' => null], 'quarter'],
    'a maths article outside Uzbek' => ['ru', ['article' => 'sinov-mavzu'], 'article: is refused in the language ru'],
    'a counterpart in Uzbek' => ['uz', ['counterpart' => LanguageLesson::BASE], 'counterpart: is refused in the language uz'],
    'a counterpart that is not Uzbek' => ['en', ['counterpart' => 'lesson-ru-g3-sample'], 'counterpart'],
    'a large number in English' => ['en', ['slides.3.lines.0' => 'We counted 1000 dots.'], 'slides.3.lines.0: numbers go up to 999 in the language en'],
    'a large number of a scene in Spanish' => ['es', ['slides.1.scene' => ['type' => 'round', 'n' => 1234, 'to' => 100]], 'slides.1.scene: numbers go up to 999 in the language es'],
    'a decimal number in German' => ['de', ['slides.3.lines.0' => 'Das sind 1,5 Punkte.'], 'slides.3.lines.0: decimal numbers are refused in the language de'],
    'a question without its first mark' => ['es', ['slides.3.lines.0' => 'Cuántos hay?'], 'slides.3.lines.0: ¿ and ? must stand in pairs'],
    'a call without its first mark' => ['es', ['slides.3.lines.0' => 'Muy bien!'], 'slides.3.lines.0: ¡ and ! must stand in pairs'],
    'a calculation in the title' => ['en', ['title' => 'Learn 3 + 4'], 'title: may hold no sign of a calculation'],
    'a calculation in the summary' => ['de', ['summary' => 'Wir rechnen 12 : 4 zusammen.'], 'summary: may hold no sign of a calculation'],
]);

it('accepts what the language writes that way', function (string $language, array $changes): void {
    expect(languageProblems($language, $changes))->toBe([]);
})->with([
    'the time of a clock' => ['en', ['slides.3.lines.0' => 'We start at 3:30.']],
    'hours and minutes' => ['de', ['slides.3.lines.0' => 'Wir warten 1 h 20 min.']],
    'hours and minutes that are counted' => ['en', ['slides.3.math' => '1 h 20 min = 80 min']],
    'Russian hours that are counted' => ['ru', ['slides.3.math' => '1 ч 20 мин = 80 мин']],
    'numbers in the plural' => ['en', ['slides.3.lines.0' => 'Four 25s make 100.']],
    'decimetres in Russian' => ['ru', ['slides.3.math' => '1 дм 2 см = 12 см']],
    'a large number in Russian' => ['ru', ['slides.3.math' => '1200 + 300 = 1500']],
    'a place in the order of German' => ['de', ['slides.3.lines.0' => 'Am 3. Tag zählen wir.']],
    'a question mark of a calculation in Spanish' => ['es', ['slides.8.items.0.text' => 'Cuenta: `25 : 7 = ?`']],
    'a lesson that was carried over from none' => ['es', ['counterpart' => null]],
]);

it('keeps the two orders apart only where a scene shows equal groups', function (): void {
    expect(languageProblems('en', ['slides.3.math' => '4 · 3 + 2 = 14']))->toBe([])
        ->and(languageProblems('en', ['slides.3.lines.0' => '`5 · 3 = 15`']))->toBe([]);
});

it('reads the end of a sentence in a passage as its language does', function (string $language, string $line, bool $one): void {
    $document = InventedLesson::languageLesson(function (array &$lesson) use ($language, $line): void {
        $lesson['language'] = $language;
        unset($lesson['quarter']);
        $lesson['slides'][1]['lines'][0] = $line;
    });
    $problems = app(LessonValidator::class)->validate($document, host: false)['problems'];
    $split = array_filter($problems, fn (string $problem): bool => str_starts_with($problem, 'slides.1.lines.0') && str_contains($problem, 'sentence'));

    expect($split === [])->toBe($one);
})->with([
    'a German date' => ['de', 'Am 3. Mai kommt der Zug.', true],
    'two German sentences' => ['de', 'Der Zug kommt. Er ist blau.', false],
    'an English name' => ['en', 'Then Mrs. Brown opened the door.', true],
    'a Spanish name' => ['es', 'La Sra. Ruiz abre la puerta.', true],
    'a number at the end in English' => ['en', 'The box has 4. She counts them.', false],
    'a German quotation' => ['de', 'Oma sagt „Komm her! Es regnet.“ zu ihm.', true],
    'an English quotation' => ['en', 'Tom said “Come here! It is raining.” to him.', true],
    'two Spanish sentences with a question' => ['es', 'Llega el tren. ¿Quién baja?', false],
]);

it('writes one calculation in the form of each language', function (string $language, string $shown, string $written, string $hours): void {
    $notation = LessonNotation::of($language);

    expect($notation->shown('`14 : 4 = 3 (qold. 2)`, 3:30, (1 + 2) · 4'))->toBe($shown)
        ->and($notation->written('5 · 3 = 15 cm²'))->toBe($written)
        ->and($notation->written('2 soat 15 min'))->toBe($hours);
})->with([
    ['uz', '`14 : 4 = 3 (qold. 2)`, 3:30, (1 + 2) · 4', '5 · 3 = 15 cm²', '2 soat 15 min'],
    ['ru', '`14 : 4 = 3 (ост. 2)`, 3:30, (1 + 2) · 4', '5 · 3 = 15 см²', '2 ч 15 мин'],
    ['en', '`14 ÷ 4 = 3 R 2`, 3:30, (1 + 2) × 4', '3 × 5 = 15 cm²', '2 h 15 min'],
    ['de', '`14 : 4 = 3 Rest 2`, 3:30, (1 + 2) · 4', '3 · 5 = 15 cm²', '2 h 15 min'],
    ['es', '`14 ÷ 4 = 3 (residuo 2)`, 3:30, (1 + 2) × 4', '3 × 5 = 15 cm²', '2 h 15 min'],
]);

it('imports lessons of every language and keeps one counterpart for a language', function (): void {
    StoredLesson::subject();
    $import = function (string $language, ?Closure $break = null): array {
        $importer = app(LessonImporter::class);
        $plan = $importer->plan(json_encode(LanguageLesson::document($language, $break), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $importer->apply($plan);

        return $plan['problems'];
    };

    expect($import('en'))->toBe(['counterpart: '.LanguageLesson::BASE.' is not a stored lesson']);
    StoredLesson::create('namuna', ['source' => LanguageLesson::BASE]);

    expect($import('en'))->toBe([])
        ->and($import('en'))->toBe([])
        ->and($import('ru'))->toBe([])
        ->and(Lesson::query()->where('language', '!=', 'uz')->orderBy('language')->get()->map(fn (Lesson $lesson): array => [$lesson->language, $lesson->quarter, $lesson->counterpart])->all())
        ->toBe([['en', null, LanguageLesson::BASE], ['ru', 2, LanguageLesson::BASE]]);

    $second = function (array &$lesson): void {
        $lesson['source'] = 'lesson-en-g4-sample-two';
        $lesson['slug'] = 'sample-two';
    };

    expect($import('en', $second))->toBe(['counterpart: '.LanguageLesson::BASE.' is taken by lesson-en-g3-sample'])
        ->and(Lesson::query()->count())->toBe(3)
        ->and(fn () => LanguageLesson::create('en', 'twin', ['counterpart' => LanguageLesson::BASE]))->toThrow(QueryException::class);
});

it('adds the language fields to a table with lessons and never rolls back', function (): void {
    $migration = require database_path('migrations/2027_01_02_120000_add_languages_to_lessons_table.php');
    $stored = StoredLesson::create();
    Schema::table('lessons', fn (Blueprint $table) => $table->dropUnique('lessons_counterpart_language_unique'));
    Schema::table('lessons', fn (Blueprint $table) => $table->dropColumn('counterpart'));
    Schema::table('lessons', fn (Blueprint $table) => $table->unsignedTinyInteger('quarter')->nullable(false)->change());
    expect(collect(Schema::getColumns('lessons'))->firstWhere('name', 'quarter')['nullable'])->toBeFalse();

    $migration->up();
    $migration->up();
    $columns = collect(Schema::getColumns('lessons'))->keyBy('name');
    LanguageLesson::create('en', 'sample');

    expect($columns['quarter']['nullable'])->toBeTrue()
        ->and($columns['counterpart']['nullable'])->toBeTrue()
        ->and(DB::table('lessons')->where('language', 'en')->value('quarter'))->toBeNull()
        ->and($stored->fresh()?->only(['slug', 'quarter', 'counterpart']))->toBe(['slug' => 'sinov-darsi', 'quarter' => 1, 'counterpart' => null])
        ->and(fn () => $migration->down())->toThrow(RuntimeException::class, 'This migration is forward-only.');
});
