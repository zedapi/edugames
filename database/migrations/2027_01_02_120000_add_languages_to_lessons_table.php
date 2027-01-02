<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('lessons', 'counterpart')) {
            Schema::table('lessons', function (Blueprint $table): void {
                $table->string('counterpart', 100)->nullable()->after('article');
            });
        }

        if (! Schema::hasIndex('lessons', 'lessons_counterpart_language_unique')) {
            Schema::table('lessons', function (Blueprint $table): void {
                $table->unique(['counterpart', 'language'], 'lessons_counterpart_language_unique');
            });
        }

        if (collect(Schema::getColumns('lessons'))->firstWhere('name', 'quarter')['nullable'] !== true) {
            Schema::table('lessons', function (Blueprint $table): void {
                $table->unsignedTinyInteger('quarter')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is forward-only.');
    }
};
