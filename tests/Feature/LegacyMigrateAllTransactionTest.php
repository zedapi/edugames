<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('rolls back earlier apply steps when a later selected step fails', function (): void {
    DB::table('education_topics')->delete();
    DB::table('education_subject_levels')->delete();
    DB::table('education_subjects')->delete();
    DB::table('education_grades')->delete();

    $path = storage_path('framework/testing/legacy-migrate-all-'.Str::uuid().'.sql');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<'SQL'
INSERT INTO `edu_grades` (`id`, `number`, `code`, `name_uz`, `name_ru`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES
('grade-1', 1, '1', '1-sinf', '1 klass', 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `edu_subjects` (`id`, `code`, `category`, `name_uz`, `name_ru`, `name_en`, `description_uz`, `description_ru`, `icon`, `color`, `sort_order`, `created_at`, `updated_at`) VALUES
('subject-1', 'math', 'science', 'Matematika', 'Matematika', 'Mathematics', NULL, NULL, NULL, NULL, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `edu_subject_levels` (`subject_id`, `grade_id`, `grade_number`, `hours_per_week`, `created_at`, `updated_at`) VALUES
('subject-1', 'grade-1', 1, 4, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `edu_topics` (`id`, `subject_id`, `grade_id`, `grade_number`, `quarter`, `week`, `name_uz`, `name_ru`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES
('topic-1', 'subject-1', 'grade-1', 1, 1, 1, 'Natural sonlar', 'Natural sonlar', 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `users` (`id`) VALUES
(1);
SQL);

    try {
        $this->artisan('legacy:migrate-all', [
            '--source' => $path,
            '--only' => ['education', 'users'],
            '--apply' => true,
        ])
            ->expectsConfirmation('Apply every selected step now?', 'yes')
            ->expectsOutputToContain("Step 'users' failed")
            ->assertFailed();

        expect(DB::table('education_grades')->where('code', '1')->exists())->toBeFalse()
            ->and(DB::table('education_subjects')->where('code', 'math')->exists())->toBeFalse()
            ->and(DB::table('education_subject_levels')->count())->toBe(0)
            ->and(DB::table('education_topics')->where('slug', 'natural-sonlar')->exists())->toBeFalse();
    } finally {
        File::delete($path);
    }
});

it('replaces baseline education links during the full orchestrated apply', function (): void {
    DB::table('education_topics')->delete();
    DB::table('education_subject_levels')->delete();
    DB::table('education_subjects')->delete();
    DB::table('education_grades')->delete();

    $legacyGradeId = DB::table('education_grades')->insertGetId([
        'source_uuid' => 'old-grade',
        'number' => 1,
        'code' => 'old-1',
        'name' => 'Old grade',
        'is_active' => true,
        'sort_order' => 1,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ]);
    $legacySubjectId = DB::table('education_subjects')->insertGetId([
        'source_uuid' => 'old-subject',
        'code' => 'old-math',
        'category' => 'science',
        'name' => 'Old subject',
        'slug' => 'old-math',
        'is_active' => true,
        'sort_order' => 1,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ]);
    DB::table('education_subject_levels')->insert([
        'subject_id' => $legacySubjectId,
        'grade_id' => $legacyGradeId,
        'grade_number' => 99,
        'hours_per_week' => 1,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ]);

    $path = storage_path('framework/testing/legacy-migrate-all-education-'.Str::uuid().'.sql');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<'SQL'
INSERT INTO `edu_grades` (`id`, `number`, `code`, `name_uz`, `name_ru`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES
('grade-1', 1, '1', '1-sinf', '1 klass', 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `edu_subjects` (`id`, `code`, `category`, `name_uz`, `name_ru`, `name_en`, `description_uz`, `description_ru`, `icon`, `color`, `sort_order`, `created_at`, `updated_at`) VALUES
('subject-1', 'math', 'science', 'Matematika', 'Matematika', 'Mathematics', NULL, NULL, NULL, NULL, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `edu_subject_levels` (`subject_id`, `grade_id`, `grade_number`, `hours_per_week`, `created_at`, `updated_at`) VALUES
('subject-1', 'grade-1', 1, 4, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `edu_topics` (`id`, `subject_id`, `grade_id`, `grade_number`, `quarter`, `week`, `name_uz`, `name_ru`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES
('topic-1', 'subject-1', 'grade-1', 1, 1, 1, 'Natural sonlar', 'Natural sonlar', 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
SQL);

    try {
        $this->artisan('legacy:migrate-all', [
            '--source' => $path,
            '--only' => ['education'],
            '--apply' => true,
        ])
            ->expectsConfirmation('Apply every selected step now?', 'yes')
            ->expectsOutputToContain('Apply committed.')
            ->assertSuccessful();

        expect(DB::table('education_subject_levels')->count())->toBe(1)
            ->and(DB::table('education_subject_levels')->where('grade_number', 99)->exists())->toBeFalse()
            ->and(DB::table('education_topics')->count())->toBe(1)
            ->and(DB::table('education_topics')->where('slug', 'natural-sonlar')->exists())->toBeTrue();
    } finally {
        File::delete($path);
    }
});
