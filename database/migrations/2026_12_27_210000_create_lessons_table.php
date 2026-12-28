<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('lessons')) {
            Schema::create('lessons', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid');
                $table->string('source', 100);
                $table->string('slug', 80);
                $table->string('language', 8);
                $table->unsignedBigInteger('subject_id');
                $table->unsignedBigInteger('grade_id');
                $table->unsignedTinyInteger('quarter');
                $table->string('title', 100);
                $table->string('summary', 255);
                $table->unsignedSmallInteger('minutes');
                $table->unsignedSmallInteger('slides_count');
                $table->string('article', 80)->nullable();
                $table->string('status', 16)->default('draft');
                $table->unsignedSmallInteger('position')->nullable();
                $table->json('document');
                $table->char('content_hash', 64);
                $table->timestamp('published_at')->nullable();
                $table->timestamps();
            });
        }

        $indexes = [
            'lessons_uuid_unique' => [['uuid'], true],
            'lessons_source_unique' => [['source'], true],
            'lessons_language_slug_unique' => [['language', 'slug'], true],
            'lessons_status_language_idx' => [['status', 'language'], false],
            'lessons_article_idx' => [['article'], false],
        ];

        foreach ($indexes as $name => [$columns, $unique]) {
            if (! Schema::hasIndex('lessons', $name)) {
                Schema::table('lessons', function (Blueprint $table) use ($name, $columns, $unique): void {
                    $unique ? $table->unique($columns, $name) : $table->index($columns, $name);
                });
            }
        }

        $keyed = collect(Schema::getForeignKeys('lessons'))->flatMap(fn (array $key): array => (array) $key['columns']);

        foreach (['subject_id' => 'education_subjects', 'grade_id' => 'education_grades'] as $column => $parent) {
            if (! $keyed->contains($column)) {
                Schema::table('lessons', function (Blueprint $table) use ($column, $parent): void {
                    $table->foreign($column, "lessons_{$column}_fk")
                        ->references('id')->on($parent)->restrictOnDelete();
                });
            }
        }
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is forward-only.');
    }
};
