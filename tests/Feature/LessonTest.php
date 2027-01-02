<?php

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\Lesson;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function storedLesson(string $slug, array $values = []): Lesson
{
    return Lesson::query()->create([
        'source' => 'lesson-'.$slug,
        'slug' => $slug,
        'language' => 'uz',
        'subject_id' => EducationSubject::query()->firstOrCreate(['slug' => 'matematika'], ['code' => 'matematika', 'name' => 'Matematika'])->getKey(),
        'grade_id' => EducationGrade::query()->where('number', 3)->sole()->getKey(),
        'quarter' => 1,
        'title' => 'Sinov',
        'summary' => 'Sinov uchun yozilgan dars.',
        'minutes' => 30,
        'slides_count' => 8,
        'document' => ['slides' => [['title' => 'yopiq-belgi']]],
        'content_hash' => str_repeat('a', 64),
        ...$values,
    ]);
}

function lessonsConfigured(array $values): array
{
    $before = [];

    foreach ($values as $key => $value) {
        $before[$key] = [$_ENV[$key] ?? null, $_SERVER[$key] ?? null];
        unset($_ENV[$key], $_SERVER[$key]);

        if ($value !== null) {
            $_ENV[$key] = $_SERVER[$key] = $value;
        }
    }

    try {
        return (require base_path('config/edugames.php'))['lessons'];
    } finally {
        foreach ($before as $key => [$env, $server]) {
            unset($_ENV[$key], $_SERVER[$key]);

            if ($env !== null) {
                $_ENV[$key] = $env;
            }

            if ($server !== null) {
                $_SERVER[$key] = $server;
            }
        }
    }
}

it('keeps the document out of every serialised lesson', function (): void {
    $lesson = storedLesson('sinov');

    expect($lesson->fresh()->document)->toBe(['slides' => [['title' => 'yopiq-belgi']]])
        ->and($lesson->fresh()->toJson())->toContain('"slug":"sinov"')->not->toContain('document')->not->toContain('yopiq-belgi')
        ->and(Str::isUuid($lesson->uuid))->toBeTrue()
        ->and($lesson->fresh()->status)->toBe(Lesson::STATUS_DRAFT);
});

it('lists only lessons that were published', function (): void {
    storedLesson('qoralama');
    storedLesson('olingan', ['status' => Lesson::STATUS_WITHDRAWN, 'published_at' => now()]);
    storedLesson('vaqtsiz', ['status' => Lesson::STATUS_PUBLISHED]);
    storedLesson('ochiq', ['status' => Lesson::STATUS_PUBLISHED, 'published_at' => now()]);

    expect(Lesson::query()->published()->pluck('slug')->all())->toBe(['ochiq']);
});

it('lists the lessons of one language', function (): void {
    storedLesson('bir');
    storedLesson('ikki', ['language' => 'en']);

    expect(Lesson::query()->forLanguage('uz')->pluck('slug')->all())->toBe(['bir']);
});

it('stores one lesson for a source and for an address', function (array $values): void {
    storedLesson('sinov');

    expect(fn () => storedLesson('sinov', $values))->toThrow(UniqueConstraintViolationException::class);
})->with([
    'source' => [['slug' => 'boshqa']],
    'address' => [['source' => 'lesson-boshqa']],
]);

it('creates the lessons table with its indexes and never rolls it back', function (): void {
    $migration = require database_path('migrations/2026_12_27_210000_create_lessons_table.php');
    $migration->up();

    $indexes = collect(Schema::getIndexes('lessons'))->mapWithKeys(fn (array $index): array => [$index['name'] => [$index['columns'], $index['unique']]]);
    $keys = collect(Schema::getForeignKeys('lessons'))->mapWithKeys(fn (array $key): array => [$key['columns'][0] => [$key['foreign_table'], $key['on_delete']]]);

    expect($indexes->except('primary')->sortKeys()->all())->toBe([
        'lessons_article_idx' => [['article'], false],
        'lessons_counterpart_language_unique' => [['counterpart', 'language'], true],
        'lessons_language_slug_unique' => [['language', 'slug'], true],
        'lessons_source_unique' => [['source'], true],
        'lessons_status_language_idx' => [['status', 'language'], false],
        'lessons_uuid_unique' => [['uuid'], true],
    ])
        ->and($keys->sortKeys()->all())->toBe(['grade_id' => ['education_grades', 'restrict'], 'subject_id' => ['education_subjects', 'restrict']])
        ->and(fn () => $migration->down())->toThrow(RuntimeException::class, 'This migration is forward-only.')
        ->and(Schema::hasTable('lessons'))->toBeTrue();
});

it('keeps the section and the rating closed and four slides open by default', function (): void {
    expect(lessonsConfigured(['LESSONS_ENABLED' => null, 'LESSONS_OPEN_SLIDES' => null, 'LESSONS_RATING_ENABLED' => null]))
        ->toBe(['enabled' => false, 'open_slides' => 4, 'rating_enabled' => false])
        ->and(lessonsConfigured(['LESSONS_RATING_ENABLED' => 'true'])['rating_enabled'])->toBeTrue();
});

it('keeps the open slides between one and eight', function (string $value, int $open): void {
    expect(lessonsConfigured(['LESSONS_OPEN_SLIDES' => $value])['open_slides'])->toBe($open);
})->with([['0', 1], ['-3', 1], ['5', 5], ['99', 8], ['abc', 4]]);
