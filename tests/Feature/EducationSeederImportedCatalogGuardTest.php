<?php

use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * DB-01 of `reports/full-audit/2026-09-24-db-review.md`: cutover step 11 re-runs the seeder after
 * the legacy import, on a host where the dump is not at the seeder's default path. The imported
 * catalog is the state the guard protects; the dump's presence is only something that co-occurs
 * with it (retro-30).
 */
it('leaves an imported catalog untouched when the legacy dump is not on disk', function (): void {
    File::partialMock()
        ->shouldReceive('isFile')
        ->with(base_path('tmp/edugames.sql'))
        ->andReturn(false);

    // The baseline migration already ran this seeder: from the dump where one exists, from the
    // defaults where none does (CI). Only the imported catalog below may be in place.
    foreach (['education_topics', 'education_subject_levels', 'education_subjects', 'education_grades'] as $table) {
        DB::table($table)->delete();
    }

    $gradeId = DB::table('education_grades')->insertGetId([
        'source_uuid' => (string) Str::uuid(),
        'name' => '7-sinf',
        'code' => 'legacy-7',
        'number' => 7,
        'sort_order' => 7,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    foreach (range(1, 20) as $index) {
        $subjectId = DB::table('education_subjects')->insertGetId([
            'source_uuid' => (string) Str::uuid(),
            'code' => 'legacy-'.$index,
            'name' => 'Fan '.$index,
            'slug' => 'legacy-fan-'.$index,
            'sort_order' => $index,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        if ($index === 1) {
            DB::table('education_topics')->insert([
                'source_uuid' => (string) Str::uuid(),
                'subject_id' => $subjectId,
                'grade_id' => $gradeId,
                'grade_number' => 7,
                'name' => 'Mavzu',
                'slug' => 'mavzu',
                'sort_order' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    $subjectsBefore = DB::table('education_subjects')->count();
    $gradesBefore = DB::table('education_grades')->count();
    $levelsBefore = DB::table('education_subject_levels')->count();

    $this->seed(EducationSeeder::class);

    expect(DB::table('education_subjects')->count())->toBe($subjectsBefore)
        ->and(DB::table('education_grades')->count())->toBe($gradesBefore)
        ->and(DB::table('education_subject_levels')->count())->toBe($levelsBefore)
        ->and(DB::table('education_subjects')->where('slug', 'matematika')->whereNull('source_uuid')->exists())->toBeFalse();
});
