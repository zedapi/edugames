<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notification_recipient_session_audiences')) {
            Schema::create('notification_recipient_session_audiences', function (Blueprint $table): void {
                $table->unsignedBigInteger('notification_recipient_id');
                $table->primary('notification_recipient_id', 'notification_session_audience_pk');
            });
        }

        if (! Schema::hasIndex(
            'notification_recipient_session_audiences',
            ['notification_recipient_id'],
            'primary',
        )) {
            Schema::table('notification_recipient_session_audiences', function (Blueprint $table): void {
                $table->primary('notification_recipient_id', 'notification_session_audience_pk');
            });
        }

        $foreignExists = collect(Schema::getForeignKeys('notification_recipient_session_audiences'))
            ->contains(fn (array $foreignKey): bool => ($foreignKey['name'] ?? null) === 'nrsa_recipient_fk');

        if (! $foreignExists) {
            Schema::table('notification_recipient_session_audiences', function (Blueprint $table): void {
                $table->foreign('notification_recipient_id', 'nrsa_recipient_fk')
                    ->references('id')
                    ->on('notification_recipients')
                    ->cascadeOnDelete();
            });
        }

        DB::table('notification_recipient_session_audiences')->insertOrIgnoreUsing(
            ['notification_recipient_id'],
            DB::table('notification_recipients')
                ->select('id')
                ->whereNotNull('origin_user_device_id'),
        );
    }

    public function down(): void
    {
        throw new RuntimeException('The notification session audience migration is forward-only and cannot be rolled back.');
    }
};
