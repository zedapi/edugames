<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const SOURCE_PREFIX = 'user-topic-';

    public function up(): void
    {
        if (! Schema::hasColumn('education_topics', 'user_id')) {
            Schema::table('education_topics', function (Blueprint $table): void {
                $table->foreignId('user_id')->nullable()->after('source_uuid')
                    ->constrained('users')->cascadeOnDelete();
            });
        }

        if (! Schema::hasColumn('education_topics', 'owner_key')) {
            Schema::table('education_topics', function (Blueprint $table): void {
                $table->unsignedBigInteger('owner_key')->virtualAs('coalesce(user_id, 0)')->after('user_id');
            });
        }

        $indexes = array_map(
            static fn (array $index): string => (string) $index['name'],
            Schema::getIndexes('education_topics'),
        );

        if (! in_array('education_topics_owner_slug_unique', $indexes, true)) {
            Schema::table('education_topics', function (Blueprint $table): void {
                $table->unique(
                    ['owner_key', 'subject_id', 'grade_id', 'slug'],
                    'education_topics_owner_slug_unique',
                );
            });
        }

        if (in_array('education_topics_subject_grade_slug_unique', $indexes, true)) {
            Schema::table('education_topics', function (Blueprint $table): void {
                $table->dropUnique('education_topics_subject_grade_slug_unique');
            });
        }

        $this->backfillUserTopics();
    }

    public function down(): void
    {
        throw new RuntimeException('The education topic merge is forward-only; rolling back would lose user topics created after the backfill.');
    }

    private function backfillUserTopics(): void
    {
        if (! Schema::hasTable('education_user_topics')) {
            return;
        }

        DB::table('education_user_topics')
            ->chunkById(500, function ($rows): void {
                $payload = $rows
                    ->map(static fn ($row): array => [
                        'source_uuid' => self::SOURCE_PREFIX.$row->id,
                        'user_id' => $row->user_id,
                        'subject_id' => $row->subject_id,
                        'grade_id' => $row->grade_id,
                        'grade_number' => $row->grade_number,
                        'quarter' => $row->quarter,
                        'week' => $row->week,
                        'name' => $row->name,
                        'name_ru' => $row->name_ru,
                        'slug' => $row->slug,
                        'is_active' => $row->is_active,
                        'sort_order' => $row->sort_order,
                        'created_at' => $row->created_at,
                        'updated_at' => $row->updated_at,
                    ])
                    ->all();

                if ($payload !== []) {
                    DB::table('education_topics')->insertOrIgnore($payload);
                }
            });

        $expected = DB::table('education_user_topics')->count();
        $migrated = DB::table('education_topics')
            ->where('source_uuid', 'like', self::SOURCE_PREFIX.'%')
            ->count();

        if ($migrated !== $expected) {
            throw new RuntimeException(sprintf(
                'User topic backfill did not reach parity: %d source rows, %d migrated rows.',
                $expected,
                $migrated,
            ));
        }
    }
};
