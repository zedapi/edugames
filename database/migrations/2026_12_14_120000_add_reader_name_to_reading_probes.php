<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('reading_probes', function (Blueprint $table): void {
            $table->string('reader_name', 80)->nullable()->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('reading_probes', function (Blueprint $table): void {
            $table->dropColumn('reader_name');
        });
    }
};
