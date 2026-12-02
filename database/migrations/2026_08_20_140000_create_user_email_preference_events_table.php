<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_email_preference_events')) {
            return;
        }

        // Append-only, mirroring `user_consents`: the preferences table holds the
        // current state so the audience query stays one index lookup, and this
        // table is the evidence of who decided what, when, and on what basis.
        Schema::create('user_email_preference_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('category', 32);
            $table->string('state', 16);
            $table->string('source', 32);
            $table->string('note', 255)->nullable();
            $table->foreignId('recorded_by_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('locale', 8)->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->timestamp('accepted_at');
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'category', 'id'], 'user_email_preference_event_idx');
            // The history read is `where user_id = ? order by id desc` with no category.
            // In the index above `category` sits between the ref column and the sort
            // column, so it cannot serve that order and the read filesorts.
            $table->index(['user_id', 'id'], 'user_email_preference_event_recent_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The e-mail preference event log is forward-only and cannot be rolled back.');
    }
};
