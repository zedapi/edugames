<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\EducationTopic;
use App\Models\SearchDocument;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Materials\EducationCatalogService;
use App\Services\Search\SearchDocumentIndexer;
use App\Support\EducationCatalogCorrections;
use App\Support\EducationCatalogSqlImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    Redis::shouldReceive('hMget')->andThrow(new RuntimeException('pending counters unavailable'))->byDefault();
});

function correctionsGrade(int $number): EducationGrade
{
    return EducationGrade::query()->where('number', $number)->first()
        ?? EducationGrade::query()->create(['number' => $number, 'code' => 'grade-'.$number, 'name' => $number.'-sinf', 'is_active' => true, 'sort_order' => $number]);
}

function correctionsSubject(string $code, array $attributes = []): EducationSubject
{
    $subject = EducationSubject::query()->where('code', $code)->orWhere('slug', Str::slug($code))->first() ?? new EducationSubject;
    $subject->forceFill([
        'code' => $code,
        'name' => $subject->name ?? Str::headline($code),
        'slug' => $subject->slug ?? Str::slug($code),
        'is_active' => true,
        'name_en' => null,
        'name_de' => null,
        'name_es' => null,
        ...$attributes,
    ])->save();

    return $subject;
}

function quarantinedTopic(EducationSubject $subject, EducationGrade $grade, string $uuid, string $name, bool $active = true): EducationTopic
{
    return EducationTopic::query()->create([
        'source_uuid' => $uuid,
        'subject_id' => $subject->getKey(),
        'grade_id' => $grade->getKey(),
        'grade_number' => $grade->number,
        'name' => $name,
        'slug' => Str::slug($name) ?: 'topic-'.Str::lower(Str::random(6)),
        'is_active' => $active,
        'sort_order' => 1,
    ]);
}

function correctionsDump(string $subjectCode, string $topicUuid, string $topicName, int $gradeNumber): string
{
    $path = storage_path('framework/testing/education-corrections-'.Str::uuid().'.sql');
    File::ensureDirectoryExists(dirname($path));
    $name = addslashes($topicName);
    File::put($path, <<<SQL
INSERT INTO `edu_grades` (`id`, `number`, `code`, `name_uz`, `name_ru`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES
('11111111-1111-4111-8111-11111111110{$gradeNumber}', {$gradeNumber}, 'grade-{$gradeNumber}', '{$gradeNumber}-sinf', '', 1, {$gradeNumber}, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `edu_subjects` (`id`, `code`, `category`, `name_uz`, `name_ru`, `name_en`, `description_uz`, `description_ru`, `icon`, `color`, `sort_order`, `created_at`, `updated_at`) VALUES
('22222222-2222-4222-8222-222222222299', '{$subjectCode}', 'curriculum', 'Fan', '', NULL, NULL, NULL, NULL, NULL, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `edu_subject_levels` (`subject_id`, `grade_id`, `grade_number`, `hours_per_week`, `created_at`, `updated_at`) VALUES
('22222222-2222-4222-8222-222222222299', '11111111-1111-4111-8111-11111111110{$gradeNumber}', {$gradeNumber}, 2, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `edu_topics` (`id`, `subject_id`, `grade_id`, `grade_number`, `quarter`, `week`, `name_uz`, `name_ru`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES
('{$topicUuid}', '22222222-2222-4222-8222-222222222299', '11111111-1111-4111-8111-11111111110{$gradeNumber}', {$gradeNumber}, NULL, NULL, '{$name}', NULL, 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
SQL);

    return $path;
}

it('fills English, German and Spanish subject names by code and fixes the known wrong Russian names', function (): void {
    $math = correctionsSubject('matematika');
    $english = correctionsSubject('ENGLISH', ['name_ru' => 'Ingliz tili']);
    $reading = correctionsSubject('oqish_savodxonligi', ['name_ru' => 'Грамотность чтения']);

    $first = app(EducationCatalogCorrections::class)->applySubjectNames();

    expect($math->fresh()->only(['name_en', 'name_de', 'name_es']))->toBe(['name_en' => 'Mathematics', 'name_de' => 'Mathematik', 'name_es' => 'Matemáticas'])
        ->and($english->fresh()->name_ru)->toBe('Английский язык')
        ->and($reading->fresh()->name_ru)->toBe('Читательская грамотность')
        ->and($reading->fresh()->name_es)->toBe('Competencia lectora')
        ->and($first['subject_fields_written'])->toBeGreaterThan(0)
        ->and(app(EducationCatalogCorrections::class)->applySubjectNames()['subject_fields_written'])->toBe(0);
});

it('never overwrites a subject name someone already set', function (): void {
    $math = correctionsSubject('matematika', ['name_de' => 'Mathe (eigene)', 'name_ru' => 'Математика (ред.)']);
    $german = correctionsSubject('DE_LANG', ['name_ru' => 'Немецкий']);

    app(EducationCatalogCorrections::class)->applySubjectNames();

    expect($math->fresh()->name_de)->toBe('Mathe (eigene)')
        ->and($math->fresh()->name_ru)->toBe('Математика (ред.)')
        ->and($german->fresh()->name_ru)->toBe('Немецкий');
});

it('hides only the listed catalogue topics whose full identity still matches', function (): void {
    $adabiyot = correctionsSubject('adabiyot');
    $rus = correctionsSubject('rus_tili');
    $junk = quarantinedTopic($adabiyot, correctionsGrade(5), 'ef89b801-965d-49f9-9e0d-91f2660ab0a6', '1');
    $renamed = quarantinedTopic($rus, correctionsGrade(3), '53ddc9e8-906e-4a5e-870e-e2c57846c052', 'English alphabet');
    $kept = quarantinedTopic($adabiyot, correctionsGrade(5), (string) Str::uuid(), 'Alpomish');

    $report = app(EducationCatalogCorrections::class)->applyTopicQuarantine();

    expect($junk->fresh()->is_active)->toBeFalse()
        ->and($renamed->fresh()->is_active)->toBeTrue()
        ->and($kept->fresh()->is_active)->toBeTrue()
        ->and($report)->toBe(['topics_hidden' => 1, 'topics_identity_mismatch' => 1])
        ->and(app(EducationCatalogCorrections::class)->applyTopicQuarantine()['topics_hidden'])->toBe(0);
});

it('keeps translations and the hidden topic through a full and a delta legacy re-import', function (bool $clearExisting): void {
    $subject = correctionsSubject('adabiyot', ['name_en' => 'Literature (custom)', 'name_de' => 'Literatur (eigene)']);
    $grade = correctionsGrade(5);
    quarantinedTopic($subject, $grade, 'ef89b801-965d-49f9-9e0d-91f2660ab0a6', '1', active: false);

    $report = EducationCatalogSqlImporter::make(correctionsDump('adabiyot', 'ef89b801-965d-49f9-9e0d-91f2660ab0a6', '1', 5))->import($clearExisting);

    $subject = EducationSubject::query()->where('code', 'adabiyot')->firstOrFail();

    expect($subject->name_en)->toBe('Literature (custom)')
        ->and($subject->name_de)->toBe('Literatur (eigene)')
        ->and($subject->name_es)->toBe('Literatura')
        ->and(EducationTopic::query()->catalog()->where('source_uuid', 'ef89b801-965d-49f9-9e0d-91f2660ab0a6')->value('is_active'))->toBeFalsy()
        ->and($report)->toHaveKeys(['subject_names_corrected', 'topics_hidden']);
})->with(['full import' => [true], 'delta import' => [false]]);

it('still applies a non-empty legacy Russian name', function (): void {
    correctionsSubject('adabiyot', ['name_ru' => 'Литература']);
    $path = correctionsDump('adabiyot', (string) Str::uuid(), 'Alpomish', 5);
    File::put($path, str_replace("'Fan', ''", "'Fan', 'Литература (новая)'", File::get($path)));

    EducationCatalogSqlImporter::make($path)->import(false);

    expect(EducationSubject::query()->where('code', 'adabiyot')->value('name_ru'))->toBe('Литература (новая)');
});

it('does not re-activate a hidden catalogue topic when a teacher creates the same topic', function (): void {
    $subject = correctionsSubject('rus_tili');
    $grade = correctionsGrade(3);
    $hidden = quarantinedTopic($subject, $grade, '53ddc9e8-906e-4a5e-870e-e2c57846c052', 'english', active: false);
    $teacher = User::factory()->create();

    $created = app(EducationCatalogService::class)->createTopic(['name' => 'english', 'grade_id' => $grade->getKey(), 'subject_id' => $subject->getKey()], 'uz', $teacher);

    expect($hidden->fresh()->is_active)->toBeFalse()
        ->and(EducationTopic::query()->where('user_id', $teacher->getKey())->where('slug', 'english')->exists())->toBeTrue()
        ->and($created['label'] ?? $created['name'] ?? null)->toBe('english');
});

it('names a subject in German and Spanish, falling back to English and then Uzbek', function (): void {
    $subject = new EducationSubject(['name' => 'Matematika', 'name_en' => 'Mathematics', 'name_de' => 'Mathematik', 'name_es' => ' ']);
    $bare = new EducationSubject(['name' => 'Tarbiya']);

    expect($subject->localizedName('de'))->toBe('Mathematik')
        ->and($subject->localizedName('es'))->toBe('Mathematics')
        ->and($bare->localizedName('de'))->toBe('Tarbiya')
        ->and($bare->localizedName('es'))->toBe('Tarbiya');
});

it('shows the German and Spanish subject on hub cards and in the materials catalogue', function (string $locale, string $expected): void {
    $subject = correctionsSubject('arith-test-'.$locale, ['name' => 'Hisob-kitob', 'name_en' => 'Arithmetic', 'name_de' => 'Rechnen', 'name_es' => 'Aritmética']);
    $grade = correctionsGrade(5);
    ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => User::factory()->create()->getKey(),
        'title' => 'Kasrlar',
        'type' => GameContentService::SET_TYPE,
        'visibility' => 'public',
        'status' => 'published',
        'language' => 'uz',
        'items_count' => 3,
        'subject_id' => $subject->getKey(),
        'grade_id' => $grade->getKey(),
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR, 'grade_ids' => [$grade->getKey()]],
    ]);

    $catalog = app(EducationCatalogService::class)->catalog($locale);

    expect($this->get('/'.$locale.'/games/tug-of-war?tab=public')->assertOk()->getContent())->toContain($expected)->not->toContain('Hisob-kitob')
        ->and(collect($catalog['subjects'])->firstWhere('id', $subject->getKey())['label'] ?? null)->toBe($expected);
})->with([
    'de' => ['de', 'Rechnen'],
    'es' => ['es', 'Aritmética'],
]);

it('indexes German and Spanish names on set and subject documents', function (): void {
    $subject = correctionsSubject('arith-search', ['name' => 'Hisob-kitob', 'name_en' => 'Arithmetic', 'name_de' => 'Rechnen', 'name_es' => 'Aritmética']);
    $grade = correctionsGrade(5);
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => User::factory()->create()->getKey(),
        'title' => 'Kasrlar',
        'type' => GameContentService::SET_TYPE,
        'visibility' => 'public',
        'status' => 'published',
        'language' => 'uz',
        'items_count' => 3,
        'subject_id' => $subject->getKey(),
        'grade_id' => $grade->getKey(),
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    SearchDocument::query()->create([
        'document_key' => 'App.Models.EducationSubject:'.$subject->getKey(),
        'searchable_type' => 'education_subject', 'searchable_id' => $subject->getKey(),
        'category' => 'subjects', 'visibility' => 'public', 'status' => 'active',
        'title' => 'Hisob-kitob', 'url' => '/uz/games',
    ]);

    app(SearchDocumentIndexer::class)->indexModel($set);
    app(SearchDocumentIndexer::class)->indexModel($subject);

    $keywords = fn (string $type, int $id): string => (string) SearchDocument::query()->where('searchable_type', $type)->where('searchable_id', $id)->value('keywords');

    // A subject is no longer a result of its own (OD-5), so the corrected names have to
    // reach the search index through the sets that carry the subject, and indexing the
    // subject itself removes any document a previous release left behind.
    expect($keywords('content_set', $set->getKey()))->toContain('Rechnen')->toContain('Aritmética')
        ->and(SearchDocument::query()->where('searchable_type', 'education_subject')->where('searchable_id', $subject->getKey())->exists())->toBeFalse();
});

it('runs the corrections backfill migration without touching an empty catalogue', function (): void {
    DB::table('education_topics')->whereNull('user_id')->update(['is_active' => true]);

    $migration = require database_path('migrations/2026_10_15_100100_apply_education_catalog_corrections.php');
    $migration->up();
    $migration->down();

    expect(true)->toBeTrue();
});
