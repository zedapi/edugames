<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reading_passages', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('title');
            $table->string('language', 12);
            $table->string('grade_label', 32)->nullable();
            $table->text('body');
            $table->unsignedInteger('word_count')->default(0);
            $table->string('visibility', 16)->default('private');
            $table->string('source', 16)->default('manual');
            $table->foreignId('cover_media_id')->nullable()->constrained('media_assets')->nullOnDelete();
            $table->foreignId('ai_material_attempt_id')->nullable()->constrained('ai_material_attempts')->nullOnDelete();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['visibility', 'language'], 'reading_passages_catalogue_index');
            $table->index(['user_id', 'created_at'], 'reading_passages_owner_index');
        });

        Schema::create('reading_probes', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('reading_passage_id')->constrained('reading_passages')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedInteger('words_read');
            $table->unsignedInteger('errors_count');
            $table->unsignedInteger('correct_count');
            $table->unsignedInteger('elapsed_seconds');
            $table->unsignedInteger('wcpm');
            $table->unsignedTinyInteger('accuracy');
            $table->json('marks');
            $table->timestamp('started_at');
            $table->timestamp('submitted_at');
            $table->timestamps();
            $table->index(['user_id', 'created_at'], 'reading_probes_owner_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reading_probes');
        Schema::dropIfExists('reading_passages');
    }
};
