<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('notification_recipients', 'session_targeted')) {
            Schema::table('notification_recipients', function (Blueprint $table): void {
                $table->boolean('session_targeted')->default(false)->after('origin_user_device_id');
            });
        }

        if (! Schema::hasTable('notification_recipient_session_audiences')) {
            return;
        }

        DB::table('notification_recipients')
            ->whereIn(
                'id',
                DB::table('notification_recipient_session_audiences')->select('notification_recipient_id'),
            )
            ->update(['session_targeted' => true]);
    }

    public function down(): void
    {
        throw new RuntimeException('The session-targeted flag migration is forward-only; rolling back would lose the backfilled audience markers.');
    }
};
