<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Five additive tables for the Kutubxona module. Every table is guarded on its own —
     * an early return on the first one that exists abandons the rest and leaves a
     * half-created schema the next run will not finish, because the migration is already
     * recorded.
     */
    public function up(): void
    {
        if (! Schema::hasTable('library_books')) {
            Schema::create('library_books', function (Blueprint $table): void {
                $table->id();
                $table->char('public_id', 26);
                $table->string('slug');
                // Mirror of `slug`, nulled on soft delete: `unique('slug')` plus soft
                // deletes burns a slug permanently on the first delete. Scoped by
                // language, because the Uzbek and the Russian edition of one title
                // legitimately share it.
                $table->string('active_slug')->nullable();

                $table->string('book_type', 24);
                // No default: an absent value must resolve to the restrictive level, and a
                // column default means the absent case can never occur to be resolved.
                $table->string('access_level', 24);
                $table->string('language', 16);

                $table->foreignId('subject_id')->nullable()
                    ->constrained('education_subjects')->nullOnDelete();
                $table->foreignId('topic_id')->nullable()
                    ->constrained('education_topics')->nullOnDelete();

                $table->string('title');
                $table->text('description')->nullable();
                $table->json('authors')->nullable();
                $table->string('publisher')->nullable();
                $table->unsignedSmallInteger('publish_year')->nullable();
                $table->string('isbn', 20)->nullable();

                $table->string('source_url', 500)->nullable();
                $table->text('rights_note')->nullable();

                $table->foreignId('pdf_media_id')->nullable()
                    ->constrained('media_assets')->nullOnDelete();
                $table->foreignId('cover_media_id')->nullable()
                    ->constrained('media_assets')->nullOnDelete();
                // Null means unknown, never zero-as-unknown: a book whose length nobody
                // knows cannot be published and clamps nothing.
                $table->unsignedSmallInteger('pages_count')->nullable();

                $table->unsignedBigInteger('views_count')->default(0);
                $table->unsignedBigInteger('downloads_count')->default(0);

                $table->boolean('is_active')->default(false);
                $table->unsignedSmallInteger('sort_order')->default(0);
                $table->foreignId('created_by_id')->nullable()
                    ->constrained('users')->nullOnDelete();

                $table->timestamps();
                $table->softDeletes();

                $table->unique('public_id', 'library_books_public_id_unique');
                $table->unique(['language', 'active_slug'], 'library_books_language_slug_unique');
                // `language` leads every catalogue index: the catalogue filters to the
                // request locale by default, and adding that predicate afterwards would
                // rebuild all four.
                $table->index(['language', 'is_active', 'deleted_at', 'created_at', 'id'], 'library_books_recent_idx');
                $table->index(['language', 'is_active', 'deleted_at', 'views_count', 'id'], 'library_books_popular_idx');
                $table->index(['language', 'is_active', 'deleted_at', 'subject_id', 'created_at', 'id'], 'library_books_subject_idx');
                $table->index(['language', 'is_active', 'deleted_at', 'book_type', 'created_at', 'id'], 'library_books_type_idx');
            });
        }

        if (! Schema::hasTable('library_book_grades')) {
            Schema::create('library_book_grades', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('book_id')->constrained('library_books')->cascadeOnDelete();
                $table->foreignId('grade_id')->constrained('education_grades')->cascadeOnDelete();
                // Denormalised from the grade row at save time — one writer. Nullable
                // because `education_grades.number` is, and a NOT NULL column fed from a
                // nullable source is an invariant nothing enforces.
                $table->unsignedSmallInteger('grade_number')->nullable();

                $table->unique(['book_id', 'grade_id'], 'library_book_grades_book_grade_unique');
                $table->index(['grade_number', 'book_id'], 'library_book_grades_number_idx');
            });
        }

        if (! Schema::hasTable('library_book_events')) {
            Schema::create('library_book_events', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('book_id')->constrained('library_books')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                // Never a raw session identifier: that is a session-hijack kit sitting in
                // an analytics table. `u:<id>` or `g:<hash of the durable guest cookie>`.
                $table->string('identity_key', 80);
                $table->string('event_type', 24);
                $table->date('event_date')->nullable();
                $table->unsignedSmallInteger('page_number')->nullable();
                $table->string('ip_hash', 64)->nullable();
                $table->string('user_agent_hash', 64)->nullable();
                // Written from PHP, never from the database clock: `useCurrent()` stamps
                // the MySQL session zone while `event_date` is the application's, and the
                // two disagree across midnight.
                $table->timestamp('created_at');

                // The de-duplication mechanism itself, not an optimisation: a read-then-write
                // window de-duplicates nothing under concurrency.
                $table->unique(
                    ['book_id', 'identity_key', 'event_type', 'event_date'],
                    'library_book_events_dedup_unique',
                );
                $table->index(['book_id', 'event_type', 'created_at'], 'library_book_events_book_type_idx');
                $table->index(['identity_key', 'book_id', 'created_at'], 'library_book_events_identity_idx');
                $table->index('created_at', 'library_book_events_created_idx');
            });
        }

        if (! Schema::hasTable('library_book_saves')) {
            Schema::create('library_book_saves', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('book_id')->constrained('library_books')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('identity_key', 80);
                $table->timestamp('created_at');

                $table->unique(['book_id', 'identity_key'], 'library_book_saves_book_identity_unique');
                // The pair unique leads on `book_id`, so it cannot serve "this reader's
                // bookmarks, newest first" — the only query this table has.
                $table->index(['identity_key', 'created_at', 'book_id'], 'library_book_saves_identity_idx');
            });
        }

        if (! Schema::hasTable('library_reading_progress')) {
            Schema::create('library_reading_progress', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('book_id')->constrained('library_books')->cascadeOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                // `UNIQUE(user_id, book_id)` cannot hold: both MySQL and SQLite treat NULLs
                // in a unique index as distinct, so every guest upsert would insert a row.
                $table->string('identity_key', 80);
                $table->unsignedSmallInteger('last_page');
                $table->timestamps();

                $table->unique(['book_id', 'identity_key'], 'library_reading_progress_book_identity_unique');
                $table->index(['identity_key', 'updated_at', 'book_id'], 'library_reading_progress_recent_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The library tables are forward-only and cannot be rolled back.');
    }
};
