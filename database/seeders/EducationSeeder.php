<?php

namespace Database\Seeders;

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Support\EducationCatalogSqlImporter;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class EducationSeeder extends Seeder
{
    public function run(): void
    {
        $importer = EducationCatalogSqlImporter::make();

        // The imported catalog is the state this guard protects; the dump's presence on disk only
        // co-occurs with it, and cutover step 11 re-runs this seeder on a host that holds no dump.
        $hasImportedCatalog = Schema::hasTable('education_topics')
            && DB::table('education_subjects')->count() >= 20
            && DB::table('education_topics')->count() > 0;

        if ($hasImportedCatalog) {
            return;
        }

        if (
            $importer->exists()
            && Schema::hasTable('education_subject_levels')
            && Schema::hasColumn('education_topics', 'grade_id')
        ) {
            if (! $hasImportedCatalog) {
                try {
                    $stats = $importer->import(clearExisting: true);
                    $hasImportedCatalog = ($stats['grades'] ?? 0) > 0
                        && ($stats['subjects'] ?? 0) > 0;
                } catch (RuntimeException) {
                    $hasImportedCatalog = false;
                }
            }

            if ($hasImportedCatalog) {
                return;
            }
        }

        $gradeModels = [];

        foreach (range(0, 11) as $grade) {
            $name = $grade.'-sinf';
            $payload = [
                'name' => $name,
                'sort_order' => $grade,
            ];

            if (Schema::hasColumn('education_grades', 'number')) {
                $payload['number'] = $grade;
            }

            if (Schema::hasColumn('education_grades', 'code')) {
                $payload['code'] = (string) $grade;
            }

            if (Schema::hasColumn('education_grades', 'is_active')) {
                $payload['is_active'] = true;
            }

            $gradeModels[$grade] = EducationGrade::query()->updateOrCreate(
                ['name' => $name],
                $payload,
            );
        }

        $subjects = [
            'Ona tili',
            'Adabiyot',
            'Matematika',
            'Ingliz tili',
            'Rus tili',
            'Tarix',
            'Geografiya',
            'Biologiya',
            'Kimyo',
            'Fizika',
            'Informatika',
            'Tarbiya',
        ];

        $subjectModels = [];

        foreach ($subjects as $index => $subject) {
            $payload = [
                'grade_id' => null,
                'name' => $subject,
                'sort_order' => $index + 1,
            ];

            if (Schema::hasColumn('education_subjects', 'is_active')) {
                $payload['is_active'] = true;
            }

            $subjectModels[$subject] = EducationSubject::query()->updateOrCreate(
                ['slug' => Str::slug($subject)],
                $payload,
            );
        }

        if (! Schema::hasTable('education_subject_levels')) {
            return;
        }

        $subjectLevels = [
            'Ona tili' => range(0, 11),
            'Adabiyot' => range(5, 11),
            'Matematika' => range(0, 11),
            'Ingliz tili' => range(1, 11),
            'Rus tili' => range(1, 11),
            'Tarix' => range(5, 11),
            'Geografiya' => range(5, 11),
            'Biologiya' => range(5, 11),
            'Kimyo' => range(7, 11),
            'Fizika' => range(6, 11),
            'Informatika' => range(2, 11),
            'Tarbiya' => range(0, 11),
        ];

        foreach ($subjectLevels as $subjectName => $grades) {
            $subject = $subjectModels[$subjectName] ?? null;

            if (! $subject) {
                continue;
            }

            foreach ($grades as $gradeNumber) {
                $grade = $gradeModels[$gradeNumber] ?? null;

                if (! $grade) {
                    continue;
                }

                DB::table('education_subject_levels')->updateOrInsert(
                    [
                        'subject_id' => $subject->getKey(),
                        'grade_id' => $grade->getKey(),
                    ],
                    [
                        'grade_number' => $gradeNumber,
                        'hours_per_week' => 0,
                        'created_at' => now(),
                        'updated_at' => now(),
                    ],
                );
            }
        }
    }
}
