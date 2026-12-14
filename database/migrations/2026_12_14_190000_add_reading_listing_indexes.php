<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The two lists this game renders sort by time inside a scope, and neither scope had an
 * index that could serve the sort, so both pages were a filesort.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reading_probes', function (Blueprint $table): void {
            $table->index(['user_id', 'submitted_at'], 'reading_probes_history_index');
        });

        Schema::table('reading_passages', function (Blueprint $table): void {
            $table->index(['visibility', 'language', 'created_at'], 'reading_passages_catalogue_sorted_index');
        });
    }

    public function down(): void
    {
        Schema::table('reading_probes', function (Blueprint $table): void {
            $table->dropIndex('reading_probes_history_index');
        });

        Schema::table('reading_passages', function (Blueprint $table): void {
            $table->dropIndex('reading_passages_catalogue_sorted_index');
        });
    }
};
