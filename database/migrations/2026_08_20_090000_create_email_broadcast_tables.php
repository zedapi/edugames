<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('user_email_preferences')) {
            Schema::create('user_email_preferences', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('category', 32);
                $table->string('state', 16);
                // No default: `profile` is the most-trusted provenance there is, and a
                // row that fell back to it would read as the account holder's own click
                // and permanently refuse an administrator re-subscribe. Every writer
                // states the source, so an absent one is a bug and must fail loudly.
                $table->string('source', 32);
                // Where an opt-in that the account holder did not click came from. A
                // subscription recorded by an administrator is only honest if the row
                // carries the evidence the administrator acted on.
                $table->string('note', 255)->nullable();
                $table->foreignId('recorded_by_id')->nullable()->constrained('users')->nullOnDelete();
                // Distinct from `updated_at`, which any later write moves.
                $table->timestamp('accepted_at')->nullable();
                $table->timestamps();

                $table->unique(['user_id', 'category'], 'user_email_preference_unique');
                $table->index(['category', 'state'], 'user_email_preference_state_idx');
            });
        }

        if (! Schema::hasTable('email_suppressions')) {
            // Addresses are stored hashed: a suppression list is a permanent
            // record and must not become a second copy of the user table.
            Schema::create('email_suppressions', function (Blueprint $table): void {
                $table->id();
                $table->string('email_hash', 64)->unique();
                // Kept alongside the hash so the audience query can exclude a
                // suppressed account without hashing in SQL, which no portable
                // expression can do across MySQL and SQLite.
                $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
                $table->string('reason', 32);
                // The default is explicit on purpose. This is the first TIMESTAMP column
                // in the table, and under `explicit_defaults_for_timestamp=OFF` MySQL
                // attaches `DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP` to
                // exactly that column when it declares neither — which would silently
                // extend the retention window every time the row is touched.
                $table->timestamp('suppressed_at')->useCurrent();
                $table->string('note', 255)->nullable();
                $table->timestamps();

                $table->index(['reason', 'suppressed_at'], 'email_suppression_reason_idx');
                // The retention sweep ranges on this column alone; the index above leads
                // on `reason`, so without this one the nightly delete scans and row-locks
                // the whole table while the feedback webhook writes it.
                $table->index('suppressed_at', 'email_suppression_retention_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The e-mail broadcast tables are forward-only and cannot be rolled back.');
    }
};
