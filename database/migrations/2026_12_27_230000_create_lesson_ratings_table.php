<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lesson_ratings')) {
            Schema::create('lesson_ratings', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('lesson_id');
                $table->unsignedBigInteger('user_id');
                $table->unsignedTinyInteger('stars');
                $table->string('comment', 200)->nullable();
                $table->timestamps();
            });
        }

        if (! Schema::hasIndex('lesson_ratings', 'lesson_ratings_lesson_user_unique')) {
            Schema::table('lesson_ratings', function (Blueprint $table): void {
                $table->unique(['lesson_id', 'user_id'], 'lesson_ratings_lesson_user_unique');
            });
        }

        $keyed = collect(Schema::getForeignKeys('lesson_ratings'))->flatMap(fn (array $key): array => (array) $key['columns']);

        foreach (['lesson_id' => 'lessons', 'user_id' => 'users'] as $column => $parent) {
            if (! $keyed->contains($column)) {
                Schema::table('lesson_ratings', function (Blueprint $table) use ($column, $parent): void {
                    $table->foreign($column, "lesson_ratings_{$column}_fk")
                        ->references('id')->on($parent)->cascadeOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is forward-only.');
    }
};
