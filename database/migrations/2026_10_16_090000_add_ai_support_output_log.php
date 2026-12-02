<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ai_support_runs', function (Blueprint $table): void {
            if (! Schema::hasColumn('ai_support_runs', 'output_log')) {
                $table->longText('output_log')->nullable()->after('price_table_version');
            }
        });

        Schema::table('ai_support_attempts', function (Blueprint $table): void {
            if (! Schema::hasColumn('ai_support_attempts', 'diagnostics')) {
                $table->json('diagnostics')->nullable()->after('risk');
            }
        });

        Schema::table('ai_support_sessions', function (Blueprint $table): void {
            if (! Schema::hasColumn('ai_support_sessions', 'human_owned_notice_at')) {
                $table->timestamp('human_owned_notice_at')->nullable()->after('handoff_at');
            }

            if (! Schema::hasColumn('ai_support_sessions', 'ai_disclosed_at')) {
                $table->timestamp('ai_disclosed_at')->nullable()->after('last_ai_message_at');
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The AI support log columns are forward-only and cannot be rolled back.');
    }
};
