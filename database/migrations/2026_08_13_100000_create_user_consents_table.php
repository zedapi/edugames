<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('user_consents')) {
            return;
        }

        Schema::create('user_consents', function (Blueprint $table): void {
            $table->id();
            // The row is the only evidence that acceptance was obtained and the deletion
            // service deliberately keeps it, so a hard delete of the account must be
            // refused rather than silently take the evidence with it.
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('document', 16);
            $table->string('version', 32);
            $table->timestamp('accepted_at');
            $table->string('accepted_via', 24);
            $table->char('locale', 5);
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'document', 'version'], 'user_consents_unique');
            $table->index(['user_id', 'accepted_at'], 'user_consents_recent_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The consent migration is forward-only and cannot be rolled back.');
    }
};
