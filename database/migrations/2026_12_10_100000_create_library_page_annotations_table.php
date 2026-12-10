<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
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

    public function down(): void
    {
        Schema::dropIfExists('library_page_annotations');
    }
};
