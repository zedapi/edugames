<?php

use App\Models\EducationGrade;
use App\Models\ReadingPassage;
use App\Models\User;
use App\Services\Reading\ReadingPassageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ReadingPassageEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
});

function readingGrades(): array
{
    $grades = [];

    foreach (range(0, 4) as $number) {
        $grades[$number] = EducationGrade::query()->firstOrCreate(
            ['number' => $number],
            [
                'source_uuid' => 'grade-reading-'.$number,
                'code' => 'grade-'.$number,
                'name' => $number.'-sinf',
                'name_ru' => $number.' класс',
                'is_active' => true,
                'sort_order' => $number,
            ],
        );
    }

    return $grades;
}

function readingPassageRow(array $overrides = []): ReadingPassage
{
    return ReadingPassage::query()->create(array_merge([
        'public_id' => (string) Str::uuid(),
        'title' => 'Kuzgi bog',
        'language' => 'uz',
        'body' => "Kuzda bog sarg'ayadi va daraxtlar barglarini to'kadi. Bolalar bog ichida yurib, barglarni yig'ishadi.",
        'word_count' => 15,
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ], $overrides));
}

it('resolves a grade label into the bound row and leaves an unreadable one null', function (): void {
    $grades = readingGrades();

    readingPassageRow(['grade_label' => '3-sinf', 'title' => 'Uchinchi']);
    readingPassageRow(['grade_label' => '4', 'title' => 'Tortinchi']);
    readingPassageRow(['grade_label' => '3 класс', 'title' => 'Tretiy', 'language' => 'ru']);
    readingPassageRow(['grade_label' => null, 'title' => 'Yorliqsiz']);
    readingPassageRow(['grade_label' => 'boshlangich', 'title' => 'Matnli yorliq']);
    $trashed = readingPassageRow(['grade_label' => '2-sinf', 'title' => 'Ochirilgan']);
    $trashed->delete();

    DB::table('reading_passages')->update(['grade_id' => null]);

    $migration = require database_path('migrations/2026_12_20_100000_add_grade_id_to_reading_passages.php');
    $counts = $migration->backfill();

    expect($counts)->toBe(['resolved' => 4, 'unresolved' => 2]);
    expect(ReadingPassage::query()->where('title', 'Uchinchi')->value('grade_id'))->toBe($grades[3]->getKey());
    expect(ReadingPassage::query()->where('title', 'Tortinchi')->value('grade_id'))->toBe($grades[4]->getKey());
    expect(ReadingPassage::query()->where('title', 'Tretiy')->value('grade_id'))->toBe($grades[3]->getKey());
    expect(ReadingPassage::query()->where('title', 'Yorliqsiz')->value('grade_id'))->toBeNull();
    expect(ReadingPassage::query()->where('title', 'Matnli yorliq')->value('grade_id'))->toBeNull();
    expect(ReadingPassage::withTrashed()->where('title', 'Ochirilgan')->value('grade_id'))->toBe($grades[2]->getKey());
});

it('refuses to backfill when two rows claim one grade', function (): void {
    readingGrades();
    EducationGrade::query()->create([
        'source_uuid' => 'grade-reading-duplicate',
        'number' => 3,
        'code' => 'grade-3-again',
        'name' => '3-sinf (nusxa)',
        'is_active' => true,
        'sort_order' => 3,
    ]);

    $migration = require database_path('migrations/2026_12_20_100000_add_grade_id_to_reading_passages.php');

    expect(fn () => $migration->backfill())->toThrow(RuntimeException::class);
});

it('files a passage under the grade the form picked and keeps the label in step', function (): void {
    $grades = readingGrades();
    $user = User::factory()->create();

    $passage = app(ReadingPassageService::class)->create($user, [
        'title' => 'Mening mushukchim',
        'language' => 'uz',
        'grade_id' => $grades[2]->getKey(),
        'body' => "Mening mushukchim kichkina va oq. U har kuni men bilan o'ynaydi va sut ichadi.",
        'visibility' => 'public',
    ]);

    expect($passage->grade_id)->toBe($grades[2]->getKey());
    expect($passage->grade_label)->toBe('2-sinf');
});

it('files a generated passage under the grade its label names', function (): void {
    $grades = readingGrades();

    $passage = app(ReadingPassageService::class)->create(null, [
        'title' => 'Qish fasli',
        'language' => 'uz',
        'grade_label' => '1-sinf',
        'body' => 'Qishda qor yogadi va bolalar qorbobo yasashadi. Havo sovuq, shuning uchun issiq kiyim kerak.',
        'visibility' => 'public',
        'source' => ReadingPassage::SOURCE_AI,
    ]);

    expect($passage->grade_id)->toBe($grades[1]->getKey());
});

it('filters the catalogue by the grade row id the hub link carries', function (): void {
    $grades = readingGrades();

    readingPassageRow(['grade_label' => '3-sinf', 'grade_id' => $grades[3]->getKey(), 'title' => 'Uchinchi sinf matni']);
    readingPassageRow(['grade_label' => '4-sinf', 'grade_id' => $grades[4]->getKey(), 'title' => 'Tortinchi sinf matni']);

    // The parameter is a grade row id, as it is on the nine hubs sharing this picker, so
    // the fixture's ids and numbers are deliberately one apart: passing the number would
    // select the grade below the one it names.
    expect((int) $grades[3]->getKey())->not->toBe(3);

    $this->get('/uz/games/speed-reading?grade='.$grades[3]->getKey())
        ->assertOk()
        ->assertSee('Uchinchi sinf matni')
        ->assertDontSee('Tortinchi sinf matni');

    // An id outside the bound vocabulary filters to nothing rather than to everything.
    $this->get('/uz/games/speed-reading?grade=9999')
        ->assertOk()
        ->assertDontSee('Uchinchi sinf matni')
        ->assertDontSee('Tortinchi sinf matni');

    // A link bookmarked before the vocabulary landed still resolves.
    $this->get('/uz/games/speed-reading?grade=4-sinf')
        ->assertOk()
        ->assertSee('Tortinchi sinf matni')
        ->assertDontSee('Uchinchi sinf matni');
});

it('offers only the grades the listed passages use, and never an other option', function (): void {
    $grades = readingGrades();

    readingPassageRow(['grade_label' => '3-sinf', 'grade_id' => $grades[3]->getKey()]);
    readingPassageRow(['grade_label' => '1-sinf', 'grade_id' => $grades[1]->getKey(), 'language' => 'en']);

    $options = app(ReadingPassageService::class)->gradeOptions(null, null, ReadingPassageService::SCOPE_PUBLIC, 'uz');

    expect($options)->toBe([
        ['id' => (string) $grades[1]->getKey(), 'name' => '1-sinf'],
        ['id' => (string) $grades[3]->getKey(), 'name' => '3-sinf'],
    ]);

    $scoped = app(ReadingPassageService::class)->gradeOptions(null, 'en', ReadingPassageService::SCOPE_PUBLIC, 'uz');

    expect($scoped)->toBe([['id' => (string) $grades[1]->getKey(), 'name' => '1-sinf']]);

    $html = (string) $this->get('/uz/games/speed-reading')->assertOk()->getContent();

    expect($html)
        ->toContain('allowGradeOther: false')
        ->not->toContain('grade_other');
});

it('lists every grade of the vocabulary on the authoring form, grade zero included', function (): void {
    readingGrades();

    $vocabulary = app(ReadingPassageService::class)->gradeVocabulary('uz');

    expect(collect($vocabulary)->pluck('number')->all())->toBe(range(0, 11));
    expect($vocabulary[0]['number'])->toBe(0);
});

it('renders the card badge from the bound grade rather than the stored label', function (): void {
    $grades = readingGrades();

    readingPassageRow([
        'grade_label' => 'eski yorliq',
        'grade_id' => $grades[3]->getKey(),
        'title' => 'Badge matni',
    ]);

    $this->get('/uz/games/speed-reading')
        ->assertOk()
        ->assertSee('3-sinf')
        ->assertDontSee('eski yorliq');
});

it('keeps an applied grade in the picker when the chosen language does not hold it', function (): void {
    $grades = readingGrades();

    readingPassageRow(['grade_label' => '3-sinf', 'grade_id' => $grades[3]->getKey(), 'title' => 'Uzbekcha matn']);
    readingPassageRow(['grade_label' => '1-sinf', 'grade_id' => $grades[1]->getKey(), 'language' => 'en', 'title' => 'English text']);

    $options = app(ReadingPassageService::class)->gradeOptions(
        null,
        'en',
        ReadingPassageService::SCOPE_PUBLIC,
        'uz',
        (string) $grades[3]->getKey(),
    );

    expect($options)->toBe([
        ['id' => (string) $grades[1]->getKey(), 'name' => '1-sinf'],
        ['id' => (string) $grades[3]->getKey(), 'name' => '3-sinf'],
    ]);

    // An applied id the vocabulary does not hold adds nothing rather than widening the list.
    $unbound = app(ReadingPassageService::class)->gradeOptions(
        null,
        'en',
        ReadingPassageService::SCOPE_PUBLIC,
        'uz',
        '9999',
    );

    expect($unbound)->toBe([['id' => (string) $grades[1]->getKey(), 'name' => '1-sinf']]);
});

it('keeps a free-text grade label a write does not name', function (): void {
    $owner = User::factory()->create();
    $passage = ReadingPassage::query()->create([
        'public_id' => (string) Str::uuid(),
        'user_id' => $owner->getKey(),
        'title' => 'Eski matn',
        'language' => 'uz',
        'grade_label' => "Boshlang'ich",
        'body' => "Bir kuni kichkina quyon o'rmonga chiqdi va do'stlarini chaqirdi.",
        'word_count' => 10,
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ]);

    app(ReadingPassageService::class)->update($passage, $owner, [
        'revision' => ReadingPassageEdit::revision($passage),
        'title' => 'Yangi sarlavha',
        'language' => 'uz',
        'body' => $passage->body,
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
    ]);

    expect($passage->fresh()->grade_label)->toBe("Boshlang'ich");

    app(ReadingPassageService::class)->update($passage, $owner, [
        'revision' => ReadingPassageEdit::revision($passage),
        'title' => 'Yangi sarlavha',
        'language' => 'uz',
        'body' => $passage->body,
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'grade_id' => '',
    ]);

    expect($passage->fresh()->grade_label)->toBeNull();
});

it('refuses to add the grade column when the vocabulary carries a duplicate', function (): void {
    EducationGrade::query()->create([
        'code' => 'grade-3',
        'name' => '3-sinf',
        'number' => 3,
        'position' => 90,
    ]);

    // The column is already there from the suite's own migration run, so the duplicate
    // guard is what refuses here only while it is read before the DDL; afterwards the
    // first error would be the column, and MySQL would keep it.
    $migration = require database_path('migrations/2026_12_20_100000_add_grade_id_to_reading_passages.php');

    expect(fn () => $migration->up())
        ->toThrow(RuntimeException::class, 'education_grades carries more than one row');
});
