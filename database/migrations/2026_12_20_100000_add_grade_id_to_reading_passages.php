<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Every fallible step is guarded on its own object: MySQL does not roll DDL back, and
        // the backfill below can fail after both statements have run, so one guard over the
        // block would leave a retry dying on the column or the key it already created.
        $grades = $this->gradesByNumber();

        if (! Schema::hasColumn('reading_passages', 'grade_id')) {
            Schema::table('reading_passages', function (Blueprint $table): void {
                $table->unsignedBigInteger('grade_id')->nullable()->after('grade_label');
            });
        }

        // Matched on the column, not the name: SQLite reports a foreign key with a null name,
        // so a name-only guard would be a no-op there and the coverage could not reach it.
        $hasForeignKey = collect(Schema::getForeignKeys('reading_passages'))
            ->contains(fn (array $foreignKey): bool => in_array('grade_id', (array) ($foreignKey['columns'] ?? []), true));

        if (! $hasForeignKey) {
            Schema::table('reading_passages', function (Blueprint $table): void {
                $table->foreign('grade_id', 'reading_passages_grade_id_foreign')
                    ->references('id')
                    ->on('education_grades')
                    ->nullOnDelete();
            });
        }

        $counts = $this->backfill($grades);

        echo sprintf(
            'reading_passages.grade_id: %d resolved, %d left null.'.PHP_EOL,
            $counts['resolved'],
            $counts['unresolved'],
        );
    }

    /**
     * @param  array<int, int>|null  $grades
     * @return array{resolved: int, unresolved: int}
     */
    public function backfill(?array $grades = null): array
    {
        $grades ??= $this->gradesByNumber();
        $resolved = 0;
        $unresolved = 0;

        // Soft-deleted drafts are included: a restored draft keeps the grade its label named.
        DB::table('reading_passages')
            ->select(['id', 'grade_label'])
            ->orderBy('id')
            ->chunk(200, function ($rows) use ($grades, &$resolved, &$unresolved): void {
                foreach ($rows as $row) {
                    $number = $this->gradeNumber((string) ($row->grade_label ?? ''));

                    if ($number === null || ! array_key_exists($number, $grades)) {
                        $unresolved++;

                        continue;
                    }

                    DB::table('reading_passages')->where('id', $row->id)->update(['grade_id' => $grades[$number]]);
                    $resolved++;
                }
            });

        return ['resolved' => $resolved, 'unresolved' => $unresolved];
    }

    public function down(): void
    {
        Schema::table('reading_passages', function (Blueprint $table): void {
            $table->dropForeign(['grade_id']);
            $table->dropColumn('grade_id');
        });
    }

    /**
     * @return array<int, int>
     */
    private function gradesByNumber(): array
    {
        $grades = [];

        foreach (DB::table('education_grades')->get(['id', 'code', 'name', 'number']) as $grade) {
            $number = $this->gradeNumber((string) ($grade->code ?? ''))
                ?? $this->gradeNumber((string) ($grade->name ?? ''));

            if ($number === null) {
                continue;
            }

            if (array_key_exists($number, $grades)) {
                throw new RuntimeException(sprintf(
                    'education_grades carries more than one row for grade %d; resolve the duplicate before this migration runs.',
                    $number,
                ));
            }

            $grades[$number] = (int) $grade->id;
        }

        return $grades;
    }

    private function gradeNumber(string $value): ?int
    {
        if (preg_match('/\d+/', $value, $match) !== 1) {
            return null;
        }

        $number = (int) $match[0];

        return $number >= 0 && $number <= 11 ? $number : null;
    }
};
