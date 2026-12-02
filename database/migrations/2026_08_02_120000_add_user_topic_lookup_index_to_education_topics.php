<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'education_topics_user_subject_grade_slug_idx';

    /**
     * The topic merge replaced the exact-match index with one led by the generated
     * `owner_key` column. MySQL only substitutes a generated column when the query
     * expression matches its definition, so EducationCatalogService's per-create
     * `where user_id = ? and subject_id = ? and grade_id = ? and slug = ?` lookup
     * lost its index. Additive: nothing is dropped.
     */
    public function up(): void
    {
        if ($this->hasIndex()) {
            return;
        }

        Schema::table('education_topics', function (Blueprint $table): void {
            $table->index(['user_id', 'subject_id', 'grade_id', 'slug'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! $this->hasIndex()) {
            return;
        }

        Schema::table('education_topics', function (Blueprint $table): void {
            $table->dropIndex(self::INDEX);
        });
    }

    private function hasIndex(): bool
    {
        if (! Schema::hasTable('education_topics')) {
            return false;
        }

        foreach (Schema::getIndexes('education_topics') as $index) {
            if ((string) $index['name'] === self::INDEX) {
                return true;
            }
        }

        return false;
    }
};
