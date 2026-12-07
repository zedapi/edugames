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
            if (! Schema::hasColumn('library_books', 'takedown_outcome')) {
                $table->string('takedown_outcome', 32)->nullable();
            }

            if (! Schema::hasColumn('library_books', 'takedown_attempted_at')) {
                $table->timestamp('takedown_attempted_at')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('library_books')) {
            return;
        }

        Schema::table('library_books', function (Blueprint $table): void {
            if (Schema::hasColumn('library_books', 'takedown_attempted_at')) {
                $table->dropColumn('takedown_attempted_at');
            }

            if (Schema::hasColumn('library_books', 'takedown_outcome')) {
                $table->dropColumn('takedown_outcome');
            }
        });
    }
};
