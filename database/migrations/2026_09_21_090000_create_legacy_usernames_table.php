<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('legacy_usernames')) {
            return;
        }

        Schema::create('legacy_usernames', function (Blueprint $table): void {
            $table->id();
            $table->string('old_username', 60)->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('source', 32);
            $table->unsignedSmallInteger('matched_slugs');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The recovered legacy username map is forward-only and cannot be rolled back.');
    }
};
