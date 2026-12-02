<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_support_rollout', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->string('mode', 16)->default('off');
            $table->unsignedTinyInteger('percentage')->default(0);
            $table->json('categories_live')->nullable();
            $table->unsignedInteger('rollout_epoch')->default(0);
            $table->boolean('fallback_enabled')->default(false);
            $table->date('counsel_approved_at')->nullable();
            $table->string('updated_by', 120)->nullable();
            $table->timestamps();
        });

        DB::table('ai_support_rollout')->insert([
            'id' => 1,
            'mode' => 'off',
            'percentage' => 0,
            'categories_live' => '[]',
            'rollout_epoch' => 0,
            'fallback_enabled' => false,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Schema::create('ai_support_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_id')->unique()->constrained('support_tickets')->restrictOnDelete();
            $table->string('path', 24);
            $table->string('state', 24);
            $table->unsignedSmallInteger('turns')->default(0);
            $table->unsignedInteger('opened_epoch')->default(0);
            $table->string('terminal_reason', 48)->nullable();
            $table->timestamp('last_ai_message_at')->nullable();
            $table->timestamp('staff_notified_at')->nullable();
            $table->timestamp('awaiting_ai_since')->nullable();
            $table->timestamp('handoff_at')->nullable();
            $table->timestamps();

            $table->index(['state', 'awaiting_ai_since'], 'ai_support_sessions_state_awaiting_idx');
        });

        Schema::create('ai_support_attempts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('ticket_id')->nullable()->constrained('support_tickets')->nullOnDelete();
            $table->foreignId('message_id')->nullable()->constrained('support_messages')->nullOnDelete();
            $table->string('purpose', 16);
            $table->char('agent_version', 64);
            $table->char('answered_agent_version', 64)->nullable();
            $table->char('knowledge_version', 64)->nullable();
            $table->unsignedInteger('rollout_epoch');
            $table->string('status', 16)->default('queued');
            $table->unsignedSmallInteger('attempt_no')->default(0);
            $table->uuid('lease_token')->nullable();
            $table->timestamp('lease_expires_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('error_code', 48)->nullable();
            $table->string('superseded_reason', 32)->nullable();
            $table->unsignedBigInteger('snapshot_latest_message_id')->nullable();
            $table->char('snapshot_message_hash', 64)->nullable();
            $table->foreignId('output_message_id')->nullable()->constrained('support_messages')->nullOnDelete();
            $table->unsignedBigInteger('adopted_by_message_id')->nullable();
            $table->string('action', 16)->nullable();
            $table->string('intent', 32)->nullable();
            $table->string('risk', 8)->nullable();
            $table->timestamps();

            $table->unique(['message_id', 'purpose'], 'ai_support_attempts_message_purpose_unique');
            $table->index(['status', 'lease_expires_at'], 'ai_support_attempts_status_lease_idx');
            $table->index(['status', 'created_at'], 'ai_support_attempts_status_created_idx');
            $table->index('created_at', 'ai_support_attempts_created_idx');
            $table->index(['ticket_id', 'created_at'], 'ai_support_attempts_ticket_created_idx');
        });

        Schema::create('ai_support_runs', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('attempt_id')->constrained('ai_support_attempts')->cascadeOnDelete();
            $table->string('model', 64);
            $table->char('agent_version', 64);
            $table->char('knowledge_version', 64)->nullable();
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->string('stop_reason', 32)->nullable();
            $table->string('refusal_category', 64)->nullable();
            $table->string('error_code', 48)->nullable();
            $table->unsignedInteger('latency_ms')->nullable();
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cache_read_input_tokens')->default(0);
            $table->unsignedInteger('cache_creation_5m_tokens')->default(0);
            $table->unsignedInteger('cache_creation_1h_tokens')->default(0);
            $table->boolean('usage_estimated')->default(false);
            $table->unsignedBigInteger('cost_usd_micros')->default(0);
            $table->string('price_table_version', 16);
            $table->timestamp('created_at')->nullable();

            $table->index('created_at', 'ai_support_runs_created_idx');
        });

        Schema::create('ai_support_daily_usage', function (Blueprint $table): void {
            $table->date('day')->primary();
            $table->unsignedBigInteger('cost_usd_micros')->default(0);
            $table->unsignedInteger('runs')->default(0);
            $table->timestamp('breaker_alerted_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_support_knowledge_snapshots', function (Blueprint $table): void {
            $table->id();
            $table->char('knowledge_version', 64)->unique();
            $table->json('facts_hashes');
            $table->longText('content');
            $table->timestamp('created_at')->nullable();

            $table->index('created_at', 'ai_support_knowledge_snapshots_created_idx');
        });

        Schema::create('ai_support_knowledge_pointer', function (Blueprint $table): void {
            $table->unsignedTinyInteger('id')->primary();
            $table->foreignId('snapshot_id')->constrained('ai_support_knowledge_snapshots')->restrictOnDelete();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('ai_support_eval_runs', function (Blueprint $table): void {
            $table->id();
            $table->char('agent_version', 64);
            $table->string('model', 64);
            $table->char('knowledge_version', 64)->nullable();
            $table->char('manifest_hash', 64);
            $table->unsignedSmallInteger('cases_total');
            $table->boolean('passed');
            $table->json('metrics')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['agent_version', 'passed'], 'ai_support_eval_runs_version_passed_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The AI support tables are forward-only and cannot be rolled back.');
    }
};
