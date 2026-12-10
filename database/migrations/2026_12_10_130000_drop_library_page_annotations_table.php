<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A drawing is a reading aid, not stored content: the owner asked for it to live in
     * the reader's own tab, so the table and its per-page requests go (owner, 2026-12-10).
     */
    public function up(): void
    {
        Schema::dropIfExists('library_page_annotations');
    }

    public function down(): void
    {
        Schema::create('library_page_annotations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('book_id')->constrained('library_books')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('page');
            $table->json('strokes');
            $table->unsignedInteger('revision')->default(1);
            $table->timestamps();
            $table->unique(['book_id', 'user_id', 'page'], 'library_annotations_owner_page_unique');
        });
    }
};
