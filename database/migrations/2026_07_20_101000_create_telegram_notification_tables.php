<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('telegram_connections')) {
            Schema::create('telegram_connections', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('telegram_user_id', 32);
                $table->string('telegram_chat_id', 32);
                $table->string('locale', 10)->nullable();
                $table->json('categories')->nullable();
                $table->timestamp('linked_at')->nullable();
                $table->timestamp('last_success_at')->nullable();
                $table->timestamp('last_failure_at')->nullable();
                $table->timestamp('disabled_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->string('failure_code', 80)->nullable();
                $table->timestamps();

                $table->unique('user_id', 'telegram_connections_user_unique');
                $table->unique(['telegram_user_id', 'telegram_chat_id'], 'telegram_connections_identity_unique');
                $table->index(['revoked_at', 'disabled_at'], 'telegram_connections_active_idx');
            });
        }

        if (! Schema::hasTable('telegram_link_challenges')) {
            Schema::create('telegram_link_challenges', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->string('purpose', 40);
                $table->string('token_hash', 64)->unique();
                $table->string('code_hash', 64)->unique();
                $table->unsignedSmallInteger('attempts')->default(0);
                $table->timestamp('expires_at');
                $table->timestamp('consumed_at')->nullable();
                $table->timestamp('revoked_at')->nullable();
                $table->string('audit_correlation_id', 64)->nullable();
                $table->timestamps();

                $table->index(['user_id', 'purpose', 'revoked_at', 'expires_at'], 'telegram_challenges_active_idx');
            });
        }

        if (! Schema::hasTable('telegram_updates')) {
            Schema::create('telegram_updates', function (Blueprint $table): void {
                $table->id();
                $table->string('update_id', 32)->unique();
                $table->string('state', 32)->default('received');
                $table->string('result_code', 80)->nullable();
                $table->timestamp('processed_at')->nullable();
                $table->timestamps();
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The Telegram notification tables migration is forward-only and cannot be rolled back.');
    }
};
