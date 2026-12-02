<?php

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\EducationTopic;
use App\Models\User;
use App\Support\EducationCatalogSqlImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function educationDumpPath(): string
{
    $path = storage_path('framework/testing/education-catalog-'.Str::uuid().'.sql');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<'SQL'
INSERT INTO `edu_grades` (`id`, `number`, `code`, `name_uz`, `name_ru`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES
('11111111-1111-4111-8111-111111111111', 1, 'grade-1', '1-sinf', '1 класс', 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `edu_subjects` (`id`, `code`, `category`, `name_uz`, `name_ru`, `name_en`, `description_uz`, `description_ru`, `icon`, `color`, `sort_order`, `created_at`, `updated_at`) VALUES
('22222222-2222-4222-8222-222222222222', 'math', 'exact', 'Matematika', 'Математика', 'Mathematics', NULL, NULL, NULL, NULL, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `edu_subject_levels` (`subject_id`, `grade_id`, `grade_number`, `hours_per_week`, `created_at`, `updated_at`) VALUES
('22222222-2222-4222-8222-222222222222', '11111111-1111-4111-8111-111111111111', 1, 4, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `edu_topics` (`id`, `subject_id`, `grade_id`, `grade_number`, `quarter`, `week`, `name_uz`, `name_ru`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES
('44444444-4444-4444-8444-444444444444', '22222222-2222-4222-8222-222222222222', '11111111-1111-4111-8111-111111111111', 1, 1, 1, 'Natural sonlar', 'Натуральные числа', 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
SQL);

    return $path;
}

it('keeps user-owned topics when the catalog is replaced', function (): void {
    $grade = EducationGrade::query()->create([
        'number' => 1,
        'code' => 'grade-1',
        'name' => '1-sinf',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $subject = EducationSubject::query()->create([
        'grade_id' => $grade->getKey(),
        'code' => 'math',
        'name' => 'Matematika',
        'slug' => 'math',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $user = User::factory()->create();

    $userTopic = EducationTopic::query()->create([
        'user_id' => $user->getKey(),
        'subject_id' => $subject->getKey(),
        'grade_id' => $grade->getKey(),
        'grade_number' => 1,
        'name' => 'Shaxsiy mavzu',
        'slug' => 'shaxsiy-mavzu',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $path = educationDumpPath();

    EducationCatalogSqlImporter::make($path)->import(true);

    File::delete($path);

    expect(EducationTopic::query()->whereKey($userTopic->getKey())->exists())->toBeTrue()
        ->and(EducationTopic::query()->ownedBy($user->getKey())->count())->toBe(1)
        ->and(EducationTopic::query()->catalog()->where('slug', 'natural-sonlar')->count())->toBe(1);
});

it('keeps catalog rows a user topic still references and prunes unreferenced ones', function (): void {
    $keptGrade = EducationGrade::query()->create([
        'number' => 9,
        'code' => 'grade-9',
        'name' => '9-sinf',
        'is_active' => true,
        'sort_order' => 9,
    ]);

    $keptSubject = EducationSubject::query()->create([
        'grade_id' => $keptGrade->getKey(),
        'code' => 'retired-subject',
        'name' => 'Bekor qilingan fan',
        'slug' => 'retired-subject',
        'is_active' => true,
        'sort_order' => 9,
    ]);

    $prunedGrade = EducationGrade::query()->create([
        'number' => 11,
        'code' => 'grade-11',
        'name' => '11-sinf',
        'is_active' => true,
        'sort_order' => 11,
    ]);

    $prunedSubject = EducationSubject::query()->create([
        'grade_id' => $prunedGrade->getKey(),
        'code' => 'unused-subject',
        'name' => 'Ishlatilmagan fan',
        'slug' => 'unused-subject',
        'is_active' => true,
        'sort_order' => 11,
    ]);

    $user = User::factory()->create();

    $userTopic = EducationTopic::query()->create([
        'user_id' => $user->getKey(),
        'subject_id' => $keptSubject->getKey(),
        'grade_id' => $keptGrade->getKey(),
        'grade_number' => 9,
        'name' => 'Shaxsiy mavzu',
        'slug' => 'shaxsiy-mavzu',
        'is_active' => true,
        'sort_order' => 1,
    ]);

    $path = educationDumpPath();

    EducationCatalogSqlImporter::make($path)->import(true);

    File::delete($path);

    $survivor = EducationTopic::query()->find($userTopic->getKey());

    expect($survivor)->not->toBeNull()
        ->and((int) $survivor?->subject_id)->toBe($keptSubject->getKey())
        ->and((int) $survivor?->grade_id)->toBe($keptGrade->getKey())
        ->and(EducationSubject::query()->whereKey($keptSubject->getKey())->exists())->toBeTrue()
        ->and(EducationGrade::query()->whereKey($keptGrade->getKey())->exists())->toBeTrue()
        ->and(EducationSubject::query()->whereKey($prunedSubject->getKey())->exists())->toBeFalse()
        ->and(EducationGrade::query()->whereKey($prunedGrade->getKey())->exists())->toBeFalse();
});
