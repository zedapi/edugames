<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('imports the education catalog without clearing unrelated existing rows', function (): void {
    // The schema baseline migration seeds a reference catalog; start from an
    // empty catalog so the import command's own writes are what is measured.
    DB::table('education_topics')->delete();
    DB::table('education_subject_levels')->delete();
    DB::table('education_subjects')->delete();
    DB::table('education_grades')->delete();

    $path = storage_path('framework/testing/legacy-education-'.Str::uuid().'.sql');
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

    DB::table('education_grades')->insert([
        'source_uuid' => null,
        'number' => 99,
        'code' => 'keep',
        'name' => 'Keep row',
        'is_active' => true,
        'sort_order' => 99,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ]);

    $this->artisan('legacy:import-education', ['source' => $path])
        ->expectsOutputToContain('PREVIEW')
        ->assertSuccessful();

    expect(DB::table('education_subjects')->count())->toBe(0)
        ->and(DB::table('education_grades')->where('code', 'keep')->exists())->toBeTrue();

    $this->artisan('legacy:import-education', ['source' => $path, '--apply' => true])
        ->expectsConfirmation('Apply the legacy education catalog import (upsert-only)?', 'yes')
        ->expectsOutputToContain('APPLIED')
        ->assertSuccessful();

    expect(DB::table('education_grades')->where('code', 'keep')->exists())->toBeTrue()
        ->and(DB::table('education_grades')->where('code', '1')->exists())->toBeTrue()
        ->and(DB::table('education_subjects')->where('code', 'math')->exists())->toBeTrue()
        ->and(DB::table('education_subject_levels')->count())->toBe(1)
        ->and(DB::table('education_topics')->where('slug', 'natural-sonlar')->exists())->toBeTrue();

    File::delete($path);
});
