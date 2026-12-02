<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('telegram_connections')) {
            return;
        }

        if (! Schema::hasColumn('telegram_connections', 'active_identity')) {
            Schema::table('telegram_connections', function (Blueprint $table): void {
                $table->string('active_identity', 72)->nullable()->after('telegram_chat_id');
            });
        }

        // A revoked row keeps its Telegram ids for audit but releases the
        // identity, so uniqueness moves to a key that is NULL once revoked.
        // Ids are collected up front: paging with each() while the update removes
        // rows from the result set makes every chunk after the first skip ahead.
        $pending = DB::table('telegram_connections')
            ->whereNull('revoked_at')
            ->whereNull('active_identity')
            ->orderBy('id')
            ->get(['id', 'telegram_user_id', 'telegram_chat_id']);

        foreach ($pending as $row) {
            DB::table('telegram_connections')
                ->where('id', $row->id)
                ->update(['active_identity' => $row->telegram_user_id.':'.$row->telegram_chat_id]);
        }

        if (Schema::hasIndex('telegram_connections', 'telegram_connections_identity_unique')) {
            Schema::table('telegram_connections', function (Blueprint $table): void {
                $table->dropUnique('telegram_connections_identity_unique');
            });
        }

        if (! Schema::hasIndex('telegram_connections', 'telegram_connections_identity_idx')) {
            Schema::table('telegram_connections', function (Blueprint $table): void {
                $table->index(['telegram_user_id', 'telegram_chat_id'], 'telegram_connections_identity_idx');
            });
        }

        if (! Schema::hasIndex('telegram_connections', 'telegram_connections_active_identity_unique')) {
            Schema::table('telegram_connections', function (Blueprint $table): void {
                $table->unique('active_identity', 'telegram_connections_active_identity_unique');
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The Telegram connection active identity migration is forward-only and cannot be rolled back.');
    }
};
