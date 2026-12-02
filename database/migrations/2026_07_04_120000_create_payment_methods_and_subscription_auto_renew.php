<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payment_methods')) {
            Schema::create('payment_methods', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('user_id')->constrained()->cascadeOnDelete();
                $table->foreignId('provider_id')->nullable()->constrained('payment_providers')->nullOnDelete();
                $table->string('provider', 40)->default('click_card');
                // Provider card token (Click card_token) — encrypted at rest via the model cast.
                $table->text('card_token');
                $table->string('card_number_masked', 32)->nullable();
                $table->string('card_type', 24)->nullable();
                $table->string('phone_masked', 32)->nullable();
                $table->string('status', 24)->default('pending_verification');
                $table->boolean('is_default')->default(false);
                $table->timestamp('verified_at')->nullable();
                $table->timestamp('last_used_at')->nullable();
                $table->timestamp('expires_at')->nullable();
                $table->json('metadata')->nullable();
                $table->timestamps();
                $table->softDeletes();
                $table->index(['user_id', 'status']);
            });
        }

        Schema::table('subscriptions', function (Blueprint $table): void {
            // Soft references only (no ALTER-time FK — SQLite cannot add FKs to existing tables).
            if (! Schema::hasColumn('subscriptions', 'auto_renew')) {
                $table->boolean('auto_renew')->default(false)->after('cancel_at_period_end');
            }
            if (! Schema::hasColumn('subscriptions', 'payment_method_id')) {
                $table->unsignedBigInteger('payment_method_id')->nullable()->after('auto_renew');
                $table->index('payment_method_id');
            }
            if (! Schema::hasColumn('subscriptions', 'auto_renew_failures')) {
                $table->unsignedSmallInteger('auto_renew_failures')->default(0)->after('payment_method_id');
            }
            if (! Schema::hasColumn('subscriptions', 'auto_renew_last_attempt_at')) {
                $table->timestamp('auto_renew_last_attempt_at')->nullable()->after('auto_renew_failures');
            }
        });
    }

    public function down(): void
    {
        Schema::table('subscriptions', function (Blueprint $table): void {
            foreach (['auto_renew_last_attempt_at', 'auto_renew_failures', 'payment_method_id', 'auto_renew'] as $column) {
                if (Schema::hasColumn('subscriptions', $column)) {
                    if ($column === 'payment_method_id') {
                        // best-effort drop of the soft-reference index
                        try {
                            $table->dropIndex(['payment_method_id']);
                        } catch (\Throwable) {
                        }
                    }
                    $table->dropColumn($column);
                }
            }
        });

        Schema::dropIfExists('payment_methods');
    }
};
