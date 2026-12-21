<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reading_passages', function (Blueprint $table): void {
            $table->boolean('syllable_split')->default(false)->after('body');
        });
    }

    public function down(): void
    {
        Schema::table('reading_passages', function (Blueprint $table): void {
            $table->dropColumn('syllable_split');
        });
    }
};
