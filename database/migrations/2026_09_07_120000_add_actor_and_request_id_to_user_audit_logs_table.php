<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive and idempotent: closes ARCH-04 and ARCH-10 of
     * `reports/audit-logging-standards/2026-09-07-audit.md`. The trail recorded one
     * account per row, so an action taken inside an impersonated session was stored
     * as the impersonated user's own, and two rows written by one request could not
     * be tied to each other or to a log line.
     */
    public function up(): void
    {
        if (! Schema::hasTable('user_audit_logs')) {
            return;
        }

        if (! Schema::hasColumn('user_audit_logs', 'actor_user_id')) {
            Schema::table('user_audit_logs', function (Blueprint $table): void {
                $table->foreignId('actor_user_id')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('users')
                    ->nullOnDelete();
            });
        }

        if (! Schema::hasColumn('user_audit_logs', 'request_id')) {
            Schema::table('user_audit_logs', function (Blueprint $table): void {
                $table->uuid('request_id')->nullable()->after('status_code');
            });
        }

        if (! Schema::hasIndex('user_audit_logs', 'user_audit_logs_request_idx')) {
            Schema::table('user_audit_logs', function (Blueprint $table): void {
                $table->index(['request_id'], 'user_audit_logs_request_idx');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The audit actor and correlation migration is forward-only and cannot be rolled back.');
    }
};
