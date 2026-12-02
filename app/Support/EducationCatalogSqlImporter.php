<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;

class EducationCatalogSqlImporter
{
    private const GRADE_COLUMNS = ['id', 'number', 'code', 'name_uz', 'name_ru', 'is_active', 'sort_order', 'created_at', 'updated_at'];

    private const SUBJECT_COLUMNS = ['id', 'code', 'category', 'name_uz', 'name_ru', 'name_en', 'description_uz', 'description_ru', 'icon', 'color', 'sort_order', 'created_at', 'updated_at'];

    private const SUBJECT_LEVEL_COLUMNS = ['subject_id', 'grade_id', 'grade_number', 'hours_per_week', 'created_at', 'updated_at'];

    private const TOPIC_COLUMNS = ['id', 'subject_id', 'grade_id', 'grade_number', 'quarter', 'week', 'name_uz', 'name_ru', 'is_active', 'sort_order', 'created_at', 'updated_at'];

    private array $columnCache = [];

    public function __construct(
        private readonly string $sqlPath,
    ) {}

    public static function make(?string $sqlPath = null): self
    {
        return new self(LegacySqlDumpReader::resolvePath($sqlPath, 'tmp/edugames.sql'));
    }

    public function exists(): bool
    {
        return File::isFile($this->sqlPath);
    }

    public function preview(): array
    {
        [$grades, $subjects, $levels, $topics] = $this->loadRows();

        return $this->report($grades, $subjects, $levels, $topics);
    }

    public function import(bool $clearExisting = false): array
    {
        if (! $this->exists()) {
            throw new RuntimeException("Education SQL dump not found: {$this->sqlPath}");
        }

        [$grades, $subjects, $levels, $topics] = $this->loadRows();

        return DB::transaction(function () use ($clearExisting, $grades, $subjects, $levels, $topics): array {
            $replacingCatalog = $clearExisting && $grades !== [];

            if ($replacingCatalog) {
                $this->clearReplacedCatalogRows();
            }

            $gradeIds = $grades !== []
                ? $this->importGrades($grades)
                : $this->existingGradeIds($levels, $topics);
            $subjectIds = $this->importSubjects($subjects);

            if ($replacingCatalog) {
                $this->pruneReplacedCatalog($subjectIds, $gradeIds);
            }

            $this->importSubjectLevels($levels, $subjectIds, $gradeIds);
            $importedTopics = $this->importTopics($topics, $subjectIds, $gradeIds);
            $corrections = app(EducationCatalogCorrections::class)->apply();

            return [
                'grades' => count($gradeIds),
                'subjects' => count($subjectIds),
                'subject_levels' => Schema::hasTable('education_subject_levels')
                    ? DB::table('education_subject_levels')->count()
                    : 0,
                'topics' => $importedTopics,
                'subject_names_corrected' => $corrections['subject_fields_written'],
                'topics_hidden' => $corrections['topics_hidden'],
            ];
        });
    }

    /**
     * @return array{0: list<array<string, mixed>>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>, 3: list<array<string, mixed>>}
     */
    private function loadRows(): array
    {
        $reader = new LegacySqlDumpReader($this->sqlPath);
        $reader->assertReadable('Education SQL dump');

        $grades = iterator_to_array($reader->rows('edu_grades', self::GRADE_COLUMNS), false);
        $subjects = iterator_to_array($reader->rows('edu_subjects', self::SUBJECT_COLUMNS), false);
        $levels = iterator_to_array($reader->rows('edu_subject_levels', self::SUBJECT_LEVEL_COLUMNS), false);
        $topics = iterator_to_array($reader->rows('edu_topics', self::TOPIC_COLUMNS), false);

        if ($subjects === []) {
            throw new RuntimeException('Education SQL dump does not contain edu_subjects data.');
        }

        return [$grades, $subjects, $levels, $topics];
    }

    /**
     * @param  list<array<string, mixed>>  $grades
     * @param  list<array<string, mixed>>  $subjects
     * @param  list<array<string, mixed>>  $levels
     * @param  list<array<string, mixed>>  $topics
     * @return array<string, int>
     */
    private function report(array $grades, array $subjects, array $levels, array $topics): array
    {
        return [
            'grades' => count($grades),
            'subjects' => count($subjects),
            'subject_levels' => count($levels),
            'topics' => count($topics),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $keys
     * @return array<string, mixed>
     */
    private function withoutBlankKeys(array $payload, array $keys): array
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $payload) && (! is_string($payload[$key]) || trim($payload[$key]) === '')) {
                unset($payload[$key]);
            }
        }

        return $payload;
    }

    private function clearReplacedCatalogRows(): void
    {
        if (Schema::hasTable('education_topics')) {
            DB::table('education_topics')
                ->when(
                    $this->tableHasColumn('education_topics', 'user_id'),
                    fn ($query) => $query->whereNull('user_id'),
                )
                ->delete();
        }

        if (Schema::hasTable('education_subject_levels')) {
            DB::table('education_subject_levels')->delete();
        }

    }

    /**
     * @param  array<string, int>  $subjectIds
     * @param  array<string, int>  $gradeIds
     */
    private function pruneReplacedCatalog(array $subjectIds, array $gradeIds): void
    {
        $this->pruneCatalogTable('education_subjects', 'subject_id', $subjectIds);
        $this->pruneCatalogTable('education_grades', 'grade_id', $gradeIds);
    }

    /**
     * @param  array<string, int>  $importedIds
     */
    private function pruneCatalogTable(string $table, string $topicColumn, array $importedIds): void
    {
        if (! Schema::hasTable($table)) {
            return;
        }

        $keptIds = $this->retainedCatalogIds($topicColumn, $importedIds);

        if ($keptIds === []) {
            return;
        }

        $staleIds = DB::table($table)
            ->whereNotIn('id', $keptIds)
            ->pluck('id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        if ($staleIds === []) {
            return;
        }

        $this->detachContentSets($topicColumn, $staleIds);

        DB::table($table)->whereIn('id', $staleIds)->delete();
    }

    /**
     * @param  array<string, int>  $importedIds
     * @return list<int>
     */
    private function retainedCatalogIds(string $topicColumn, array $importedIds): array
    {
        $ids = array_map(static fn (mixed $id): int => (int) $id, array_values($importedIds));

        if (Schema::hasTable('education_topics') && $this->tableHasColumn('education_topics', 'user_id')) {
            $ids = array_merge($ids, DB::table('education_topics')
                ->whereNotNull('user_id')
                ->whereNotNull($topicColumn)
                ->distinct()
                ->pluck($topicColumn)
                ->map(fn (mixed $id): int => (int) $id)
                ->all());
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<int>  $ids
     */
    private function detachContentSets(string $column, array $ids): void
    {
        if (! Schema::hasTable('content_sets') || ! Schema::hasColumn('content_sets', $column)) {
            return;
        }

        DB::table('content_sets')->whereIn($column, $ids)->update([$column => null]);
    }

    private function importGrades(array $grades): array
    {
        $ids = [];

        usort($grades, fn (array $a, array $b): int => [
            (int) ($a['sort_order'] ?? 0),
            $this->gradeNumber($a) ?? 0,
            (string) ($a['code'] ?? ''),
        ] <=> [
            (int) ($b['sort_order'] ?? 0),
            $this->gradeNumber($b) ?? 0,
            (string) ($b['code'] ?? ''),
        ]);

        foreach ($grades as $grade) {
            $number = $this->gradeNumber($grade);
            $declared = isset($grade['number']) ? (int) $grade['number'] : null;

            $payload = $this->onlyExistingColumns('education_grades', [
                'source_uuid' => $grade['id'] ?? null,
                'number' => $number,
                'code' => $grade['code'] ?? null,
                'name' => $grade['name_uz'] ?? $grade['code'] ?? null,
                'name_ru' => $grade['name_ru'] ?? null,
                'is_active' => (bool) ($grade['is_active'] ?? true),
                'sort_order' => $number !== null && $number !== $declared
                    ? $number
                    : (int) ($grade['sort_order'] ?? $number ?? 0),
                'created_at' => $this->timestamp($grade['created_at'] ?? null),
                'updated_at' => $this->timestamp($grade['updated_at'] ?? null),
            ]);

            $existingId = $this->findExistingEducationGradeId($grade);

            if ($existingId !== null) {
                DB::table('education_grades')
                    ->where('id', $existingId)
                    ->update($this->withoutBlankKeys($payload, ['name_ru']));
                $ids[(string) $grade['id']] = $existingId;

                continue;
            }

            $ids[(string) $grade['id']] = DB::table('education_grades')->insertGetId($payload);
        }

        return $ids;
    }

    private function importSubjects(array $subjects): array
    {
        $ids = [];
        $slugs = [];

        usort($subjects, fn (array $a, array $b): int => [
            (int) ($a['sort_order'] ?? 0),
            (string) ($a['name_uz'] ?? ''),
        ] <=> [
            (int) ($b['sort_order'] ?? 0),
            (string) ($b['name_uz'] ?? ''),
        ]);

        foreach ($subjects as $subject) {
            $slug = $this->uniqueSlug(
                Str::slug((string) ($subject['code'] ?? $subject['name_uz'] ?? 'subject')),
                $slugs,
                'subject'
            );
            $slugs[$slug] = true;

            $payload = $this->onlyExistingColumns('education_subjects', [
                'source_uuid' => $subject['id'] ?? null,
                'grade_id' => null,
                'code' => $subject['code'] ?? null,
                'category' => $subject['category'] ?? null,
                'name' => $subject['name_uz'] ?? $subject['code'] ?? null,
                'slug' => $slug,
                'name_ru' => $subject['name_ru'] ?? null,
                'name_en' => $subject['name_en'] ?? null,
                'description_uz' => $this->blankToNull($subject['description_uz'] ?? null),
                'description_ru' => $this->blankToNull($subject['description_ru'] ?? null),
                'icon' => $this->blankToNull($subject['icon'] ?? null),
                'color' => $this->blankToNull($subject['color'] ?? null),
                'is_active' => true,
                'sort_order' => (int) ($subject['sort_order'] ?? 0),
                'created_at' => $this->timestamp($subject['created_at'] ?? null),
                'updated_at' => $this->timestamp($subject['updated_at'] ?? null),
            ]);

            $existingId = $this->findExistingEducationSubjectId($subject);

            if ($existingId !== null) {
                DB::table('education_subjects')
                    ->where('id', $existingId)
                    ->update($this->withoutBlankKeys($payload, ['name_ru', 'name_en', 'name_de', 'name_es']));
                $ids[(string) $subject['id']] = $existingId;

                continue;
            }

            $ids[(string) $subject['id']] = DB::table('education_subjects')->insertGetId($payload);
        }

        return $ids;
    }

    private function importSubjectLevels(array $levels, array $subjectIds, array $gradeIds): void
    {
        if (! Schema::hasTable('education_subject_levels')) {
            return;
        }

        foreach ($levels as $level) {
            $subjectId = $subjectIds[(string) ($level['subject_id'] ?? '')] ?? null;
            $gradeId = $gradeIds[(string) ($level['grade_id'] ?? '')] ?? null;

            if (! $subjectId || ! $gradeId) {
                continue;
            }

            DB::table('education_subject_levels')->updateOrInsert(
                [
                    'subject_id' => $subjectId,
                    'grade_id' => $gradeId,
                ],
                [
                    'grade_number' => (int) ($level['grade_number'] ?? 0),
                    'hours_per_week' => (int) ($level['hours_per_week'] ?? 0),
                    'created_at' => $this->timestamp($level['created_at'] ?? null),
                    'updated_at' => $this->timestamp($level['updated_at'] ?? null),
                ],
            );
        }
    }

    private function importTopics(array $topics, array $subjectIds, array $gradeIds): int
    {
        $usedSlugs = [];
        $count = 0;

        usort($topics, fn (array $a, array $b): int => [
            (int) ($a['grade_number'] ?? 0),
            (int) ($a['quarter'] ?? 0),
            (int) ($a['week'] ?? 0),
            (int) ($a['sort_order'] ?? 0),
            (string) ($a['name_uz'] ?? ''),
        ] <=> [
            (int) ($b['grade_number'] ?? 0),
            (int) ($b['quarter'] ?? 0),
            (int) ($b['week'] ?? 0),
            (int) ($b['sort_order'] ?? 0),
            (string) ($b['name_uz'] ?? ''),
        ]);

        foreach ($topics as $topic) {
            $subjectId = $subjectIds[(string) ($topic['subject_id'] ?? '')] ?? null;

            if (! $subjectId) {
                continue;
            }

            $gradeId = $gradeIds[(string) ($topic['grade_id'] ?? '')] ?? null;
            $slugGroup = $subjectId.'|'.($gradeId ?: 0);
            $slug = $this->uniqueSlug(
                Str::slug((string) ($topic['name_uz'] ?? 'topic')),
                $usedSlugs[$slugGroup] ?? [],
                'topic'
            );
            $usedSlugs[$slugGroup][$slug] = true;

            $payload = $this->onlyExistingColumns('education_topics', [
                'source_uuid' => $topic['id'] ?? null,
                'subject_id' => $subjectId,
                'grade_id' => $gradeId,
                'grade_number' => $topic['grade_number'] ?? null,
                'quarter' => $topic['quarter'] ?? null,
                'week' => $topic['week'] ?? null,
                'name' => $topic['name_uz'] ?? null,
                'slug' => $slug,
                'name_ru' => $topic['name_ru'] ?? null,
                'is_active' => (bool) ($topic['is_active'] ?? true),
                'sort_order' => (int) ($topic['sort_order'] ?? 0),
                'created_at' => $this->timestamp($topic['created_at'] ?? null),
                'updated_at' => $this->timestamp($topic['updated_at'] ?? null),
            ]);

            $match = [];
            if (($payload['source_uuid'] ?? null) !== null && $this->tableHasColumn('education_topics', 'source_uuid')) {
                $match['source_uuid'] = $payload['source_uuid'];
            } else {
                $match = [
                    'subject_id' => $subjectId,
                    'grade_id' => $gradeId,
                    'slug' => $slug,
                ];
            }

            if ($this->tableHasColumn('education_topics', 'user_id')) {
                $match['user_id'] = null;
                $payload['user_id'] = null;
            }

            DB::table('education_topics')->updateOrInsert($match, $this->withoutBlankKeys($payload, ['name_ru']));

            $count++;
        }

        return $count;
    }

    private function existingGradeIds(array $levels, array $topics): array
    {
        if (! Schema::hasTable('education_grades')) {
            return [];
        }

        $gradesByNumber = DB::table('education_grades')
            ->get(['id', 'number', 'code', 'name'])
            ->reduce(function (array $carry, object $grade): array {
                if ($grade->number !== null) {
                    $carry['number:'.(int) $grade->number] = (int) $grade->id;
                }

                $code = trim((string) ($grade->code ?? ''));
                if ($code !== '') {
                    $carry['code:'.$code] = (int) $grade->id;
                }

                $name = trim((string) ($grade->name ?? ''));
                if ($name !== '') {
                    $carry['name:'.$name] = (int) $grade->id;
                }

                return $carry;
            }, []);

        $map = [];

        foreach (array_merge($levels, $topics) as $row) {
            $legacyGradeId = trim((string) ($row['grade_id'] ?? ''));
            if ($legacyGradeId === '' || isset($map[$legacyGradeId])) {
                continue;
            }

            $gradeNumber = isset($row['grade_number']) ? (int) $row['grade_number'] : null;
            $resolvedId = $gradeNumber !== null ? ($gradesByNumber['number:'.$gradeNumber] ?? null) : null;

            if ($resolvedId === null) {
                continue;
            }

            $map[$legacyGradeId] = $resolvedId;
        }

        return $map;
    }

    private function onlyExistingColumns(string $table, array $payload): array
    {
        $columns = $this->columnCache[$table] ??= Schema::getColumnListing($table);

        return collect($payload)
            ->filter(fn (mixed $value, string $column): bool => in_array($column, $columns, true))
            ->all();
    }

    private function tableHasColumn(string $table, string $column): bool
    {
        return in_array($column, $this->columnCache[$table] ??= Schema::getColumnListing($table), true);
    }

    /**
     * The source's `code` is the grade's identity — it is the unique key in the target —
     * while `number` is a denormalized copy of it. This dump proves the two can disagree:
     * `grade_0` ("0-sinf") declares `number = 1` and collides with `1-sinf`. Where the code
     * states the grade number, it wins.
     *
     * @param  array<string, mixed>  $grade
     */
    private function gradeNumber(array $grade): ?int
    {
        $code = trim((string) ($grade['code'] ?? ''));

        if (preg_match('/^(?:grade_)?(\d{1,2})$/', $code, $matches) === 1) {
            return (int) $matches[1];
        }

        return isset($grade['number']) ? (int) $grade['number'] : null;
    }

    private function findExistingEducationGradeId(array $grade): ?int
    {
        if (! Schema::hasTable('education_grades')) {
            return null;
        }

        $queries = [];
        $sourceUuid = trim((string) ($grade['id'] ?? ''));
        $code = trim((string) ($grade['code'] ?? ''));
        $number = $this->gradeNumber($grade);
        $name = trim((string) ($grade['name_uz'] ?? ''));
        $hasSourceColumn = $this->tableHasColumn('education_grades', 'source_uuid');

        if ($sourceUuid !== '' && $hasSourceColumn) {
            $queries[] = ['source_uuid', $sourceUuid, false];
        }
        if ($code !== '' && $this->tableHasColumn('education_grades', 'code')) {
            $queries[] = ['code', $code, false];
        }
        if ($number !== null && $this->tableHasColumn('education_grades', 'number')) {
            $queries[] = ['number', $number, true];
        }
        if ($name !== '' && $this->tableHasColumn('education_grades', 'name')) {
            $queries[] = ['name', $name, true];
        }

        foreach ($queries as [$column, $value, $weak]) {
            $lookup = DB::table('education_grades')->where($column, '=', $value);

            // `number` and `name` are not unique, so they can name a row that already
            // belongs to a different source grade. Adopting it merges two grades into one
            // and loses the second — silently. A row carrying another source_uuid is never
            // the same grade; only an unclaimed row may be adopted on a weak key.
            if ($weak && $sourceUuid !== '' && $hasSourceColumn) {
                $lookup->where(function ($candidate) use ($sourceUuid): void {
                    $candidate->whereNull('source_uuid')->orWhere('source_uuid', $sourceUuid);
                });
            }

            $id = $lookup->value('id');
            if ($id !== null) {
                return (int) $id;
            }
        }

        return null;
    }

    private function findExistingEducationSubjectId(array $subject): ?int
    {
        if (! Schema::hasTable('education_subjects')) {
            return null;
        }

        $sourceUuid = trim((string) ($subject['id'] ?? ''));
        $code = trim((string) ($subject['code'] ?? ''));
        $name = trim((string) ($subject['name_uz'] ?? ''));
        $slug = Str::slug((string) ($subject['code'] ?? $subject['name_uz'] ?? ''));

        $queries = [];

        if ($sourceUuid !== '' && $this->tableHasColumn('education_subjects', 'source_uuid')) {
            $queries[] = ['source_uuid', '=', $sourceUuid];
        }
        if ($code !== '' && $this->tableHasColumn('education_subjects', 'code')) {
            $queries[] = ['code', '=', $code];
        }
        if ($slug !== '' && $this->tableHasColumn('education_subjects', 'slug')) {
            $queries[] = ['slug', '=', $slug];
        }
        if ($name !== '' && $this->tableHasColumn('education_subjects', 'name')) {
            $queries[] = ['name', '=', $name];
        }

        foreach ($queries as [$column, $operator, $value]) {
            $id = DB::table('education_subjects')->where($column, $operator, $value)->value('id');
            if ($id !== null) {
                return (int) $id;
            }
        }

        return null;
    }

    private function uniqueSlug(string $base, array $used, string $fallback): string
    {
        $base = trim($base) !== '' ? trim($base) : $fallback;
        $slug = $base;
        $suffix = 2;

        while (isset($used[$slug])) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }

    private function timestamp(mixed $value): string
    {
        return is_string($value) && trim($value) !== '' ? $value : now()->toDateTimeString();
    }

    private function blankToNull(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
