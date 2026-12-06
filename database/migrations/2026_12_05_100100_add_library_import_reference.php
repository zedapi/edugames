<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('library_books')) {
            return;
        }

        Schema::table('library_books', function (Blueprint $table): void {
            if (! Schema::hasColumn('library_books', 'import_reference')) {
                $table->string('import_reference')->nullable();
                $table->unique(['language', 'import_reference'], 'library_books_language_import_reference_unique');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('library_books') || ! Schema::hasColumn('library_books', 'import_reference')) {
            return;
        }

        Schema::table('library_books', function (Blueprint $table): void {
            $table->dropUnique('library_books_language_import_reference_unique');
            $table->dropColumn('import_reference');
        });
    }
};
