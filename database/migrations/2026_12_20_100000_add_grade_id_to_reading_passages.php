<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The vocabulary is read before the column is added: MySQL does not roll DDL back,
        // so a duplicate grade found afterwards would leave a column this migration can
        // neither re-run over nor roll back.
        $grades = $this->gradesByNumber();

        Schema::table('reading_passages', function (Blueprint $table): void {
            $table->foreignId('grade_id')
                ->nullable()
                ->after('grade_label')
                ->constrained('education_grades')
                ->nullOnDelete();
        });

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
