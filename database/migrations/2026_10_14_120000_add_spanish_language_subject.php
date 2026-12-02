<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CODE = 'ES_LANG';

    private const REFERENCING_TABLES = ['content_sets', 'education_topics', 'education_user_topics', 'library_books'];

    public function up(): void
    {
        $subjectId = DB::table('education_subjects')->where('code', self::CODE)->value('id');

        if (! $subjectId) {
            $subjectId = DB::table('education_subjects')->insertGetId([
                'source_uuid' => '1f2ae864-7435-4f76-a4ea-4cceaf1ba2e8',
                'code' => self::CODE,
                'category' => 'curriculum',
                'name' => 'Ispan tili (Español)',
                'name_ru' => 'Испанский язык',
                'name_en' => 'Spanish',
                'icon' => 'solar:chat-round-line-bold-duotone',
                'color' => '#EF4444',
                'is_active' => true,
                'slug' => 'es-lang',
                'sort_order' => 5,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        DB::table('education_grades')->whereBetween('number', [1, 11])->get(['id', 'number'])
            ->each(fn (object $grade) => DB::table('education_subject_levels')->insertOrIgnore([
                'subject_id' => $subjectId,
                'grade_id' => $grade->id,
                'grade_number' => $grade->number,
                'created_at' => now(),
                'updated_at' => now(),
            ]));
    }

    public function down(): void
    {
        $subjectId = DB::table('education_subjects')->where('code', self::CODE)->value('id');

        if (! $subjectId) {
            return;
        }

        foreach (self::REFERENCING_TABLES as $table) {
            if (Schema::hasTable($table) && DB::table($table)->where('subject_id', $subjectId)->exists()) {
                Log::warning('ES_LANG subject kept on rollback: rows still reference it.', ['subject_id' => $subjectId, 'table' => $table]);

                return;
            }
        }

        DB::table('education_subjects')->where('id', $subjectId)->delete();
    }
};
