<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * The legacy catalog gives `grade_0` ("0-sinf") `number = 1`, colliding with `1-sinf`.
 * `number` and `name` are not unique, so the weak-key lookup adopted the row already claimed
 * by the other grade and folded the two into one — losing `1-sinf` and relabelling its topics
 * "0-sinf". The code states the grade number, so the code wins.
 */
it('keeps grade_0 and 1-sinf apart when the source gives both the same number', function (): void {
    DB::table('education_topics')->delete();
    DB::table('education_subject_levels')->delete();
    DB::table('education_subjects')->delete();
    DB::table('education_grades')->delete();

    $path = storage_path('framework/testing/legacy-education-collision-'.Str::uuid().'.sql');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<'SQL'
INSERT INTO `edu_grades` (`id`, `number`, `code`, `name_uz`, `name_ru`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES
('grade-zero', 1, 'grade_0', '0-sinf', '0 klass', 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00'),
('grade-one', 1, '1', '1-sinf', '1 klass', 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `edu_subjects` (`id`, `code`, `category`, `name_uz`, `name_ru`, `name_en`, `description_uz`, `description_ru`, `icon`, `color`, `sort_order`, `created_at`, `updated_at`) VALUES
('subject-1', 'math', 'science', 'Matematika', 'Matematika', 'Mathematics', NULL, NULL, NULL, NULL, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
INSERT INTO `edu_topics` (`id`, `subject_id`, `grade_id`, `grade_number`, `quarter`, `week`, `name_uz`, `name_ru`, `is_active`, `sort_order`, `created_at`, `updated_at`) VALUES
('topic-1', 'subject-1', 'grade-one', 1, 1, 1, 'Natural sonlar', 'Natural sonlar', 1, 1, '2026-01-01 00:00:00', '2026-01-01 00:00:00');
SQL);

    $this->artisan('legacy:import-education', ['source' => $path, '--apply' => true])
        ->expectsConfirmation('Apply the legacy education catalog import (upsert-only)?', 'yes')
        ->assertSuccessful();

    $grades = DB::table('education_grades')->orderBy('number')->get();

    expect($grades)->toHaveCount(2);

    $zero = $grades->firstWhere('source_uuid', 'grade-zero');
    $one = $grades->firstWhere('source_uuid', 'grade-one');

    expect($zero)->not->toBeNull()
        ->and((int) $zero->number)->toBe(0)
        ->and($zero->code)->toBe('grade_0')
        ->and($zero->name)->toBe('0-sinf')
        ->and((int) $zero->sort_order)->toBe(0);

    expect($one)->not->toBeNull()
        ->and((int) $one->number)->toBe(1)
        ->and($one->code)->toBe('1')
        ->and($one->name)->toBe('1-sinf');

    $topic = DB::table('education_topics')->where('source_uuid', 'topic-1')->first();

    expect($topic)->not->toBeNull()
        ->and((int) $topic->grade_id)->toBe((int) $one->id);

    File::delete($path);
});
