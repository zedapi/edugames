<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lesson_daily_stats')) {
            Schema::create('lesson_daily_stats', function (Blueprint $table): void {
                $table->id();
                $table->date('stat_date');
                $table->unsignedBigInteger('lesson_id');
                $table->string('metric', 16);
                $table->unsignedBigInteger('total')->default(0);
            });
        }

        if (! Schema::hasIndex('lesson_daily_stats', 'lesson_daily_stats_day_unique')) {
            Schema::table('lesson_daily_stats', function (Blueprint $table): void {
                $table->unique(['stat_date', 'lesson_id', 'metric'], 'lesson_daily_stats_day_unique');
            });
        }

        $keyed = collect(Schema::getForeignKeys('lesson_daily_stats'))->flatMap(fn (array $key): array => (array) $key['columns']);

        if (! $keyed->contains('lesson_id')) {
            Schema::table('lesson_daily_stats', function (Blueprint $table): void {
                $table->foreign('lesson_id', 'lesson_daily_stats_lesson_id_fk')
                    ->references('id')->on('lessons')->cascadeOnDelete();
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is forward-only.');
    }
};
