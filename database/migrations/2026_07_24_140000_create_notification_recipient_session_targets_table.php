<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('notification_recipient_session_targets')) {
            Schema::create('notification_recipient_session_targets', function (Blueprint $table): void {
                $table->unsignedBigInteger('notification_recipient_id');
                $table->unsignedBigInteger('user_device_id');

                $table->primary(
                    ['notification_recipient_id', 'user_device_id'],
                    'notification_recipient_session_targets_pk',
                );
                $table->index('user_device_id', 'notification_session_targets_device_idx');

                // Explicit short constraint names: the auto-generated
                // "<table>_<column>_foreign" identifiers exceed MySQL's 64-char limit.
                $table->foreign('notification_recipient_id', 'nrst_recipient_fk')
                    ->references('id')
                    ->on('notification_recipients')
                    ->cascadeOnDelete();
                $table->foreign('user_device_id', 'nrst_device_fk')
                    ->references('id')
                    ->on('user_devices')
                    ->cascadeOnDelete();
            });

            return;
        }

        $this->completePartialTable();
    }

    private function completePartialTable(): void
    {
        if (! $this->indexExists('notification_session_targets_device_idx')) {
            Schema::table('notification_recipient_session_targets', function (Blueprint $table): void {
                $table->index('user_device_id', 'notification_session_targets_device_idx');
            });
        }

        if (! $this->foreignKeyExists('nrst_recipient_fk')) {
            Schema::table('notification_recipient_session_targets', function (Blueprint $table): void {
                $table->foreign('notification_recipient_id', 'nrst_recipient_fk')
                    ->references('id')
                    ->on('notification_recipients')
                    ->cascadeOnDelete();
            });
        }

        if (! $this->foreignKeyExists('nrst_device_fk')) {
            Schema::table('notification_recipient_session_targets', function (Blueprint $table): void {
                $table->foreign('user_device_id', 'nrst_device_fk')
                    ->references('id')
                    ->on('user_devices')
                    ->cascadeOnDelete();
            });
        }
    }

    private function indexExists(string $index): bool
    {
        return DB::table('information_schema.STATISTICS')
            ->where('TABLE_SCHEMA', DB::raw('DATABASE()'))
            ->where('TABLE_NAME', 'notification_recipient_session_targets')
            ->where('INDEX_NAME', $index)
            ->exists();
    }

    private function foreignKeyExists(string $constraint): bool
    {
        return DB::table('information_schema.TABLE_CONSTRAINTS')
            ->where('TABLE_SCHEMA', DB::raw('DATABASE()'))
            ->where('TABLE_NAME', 'notification_recipient_session_targets')
            ->where('CONSTRAINT_NAME', $constraint)
            ->where('CONSTRAINT_TYPE', 'FOREIGN KEY')
            ->exists();
    }

    public function down(): void
    {
        throw new RuntimeException('The notification session targets migration is forward-only and cannot be rolled back.');
    }
};
