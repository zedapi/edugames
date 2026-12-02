<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('legacy_redirects')) {
            return;
        }

        Schema::create('legacy_redirects', function (Blueprint $table): void {
            $table->id();
            $table->string('legacy_path', 191)->unique();
            $table->string('target_path', 255);
            $table->unsignedSmallInteger('status_code')->default(301);
            $table->string('source', 32);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The legacy redirect map is forward-only and cannot be rolled back.');
    }
};
