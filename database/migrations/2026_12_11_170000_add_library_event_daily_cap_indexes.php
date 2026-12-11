<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The guest preview counts today's distinct opens per browser binding and per address.
 * Neither count has an index it can use: `library_book_events` carries
 * `(identity_key, book_id, created_at)` but no `event_type`/`event_date`, and nothing at
 * all on `ip_hash`. Both counts run on every guest open, including the credential
 * renewal, so without these two the cap reads the whole table.
 *
 * Additive on purpose: no column changes, and the 2026-08-21 create migration is not
 * rewritten. The widest key here is 428 bytes on utf8mb4, far inside InnoDB's 3072.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('library_book_events')) {
            return;
        }

        Schema::table('library_book_events', function (Blueprint $table): void {
            if (! $this->hasIndex('library_book_events_ip_daily_idx')) {
                // `user_id` sits before `book_id` because the per-address count is
                // guests only: an account's opens from a school address must not spend
                // the guest ceiling.
                $table->index(
                    ['ip_hash', 'event_type', 'event_date', 'user_id', 'book_id'],
                    'library_book_events_ip_daily_idx',
                );
            }

            if (! $this->hasIndex('library_book_events_identity_daily_idx')) {
                $table->index(
                    ['identity_key', 'event_type', 'event_date', 'book_id'],
                    'library_book_events_identity_daily_idx',
                );
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('library_book_events')) {
            return;
        }

        Schema::table('library_book_events', function (Blueprint $table): void {
            if ($this->hasIndex('library_book_events_ip_daily_idx')) {
                $table->dropIndex('library_book_events_ip_daily_idx');
            }

            if ($this->hasIndex('library_book_events_identity_daily_idx')) {
                $table->dropIndex('library_book_events_identity_daily_idx');
            }
        });
    }

    private function hasIndex(string $name): bool
    {
        return Schema::getConnection()
            ->getSchemaBuilder()
            ->hasIndex('library_book_events', $name);
    }
};
