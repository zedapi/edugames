<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('online_quiz_subject_deletions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->timestamp('subject_created_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'subject_created_at'], 'oq_subject_deletions_user_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('online_quiz_subject_deletions');
    }
};
