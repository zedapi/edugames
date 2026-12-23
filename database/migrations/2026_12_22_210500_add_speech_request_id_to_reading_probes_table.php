<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reading_probes') || Schema::hasColumn('reading_probes', 'speech_request_id')) {
            return;
        }

        Schema::table('reading_probes', function (Blueprint $table): void {
            // The opaque id of the archived recognition request. Without it nothing
            // connects a stored reading to the recording it was scored from.
            $table->string('speech_request_id', 64)->nullable()->after('marking_mode')->instant();
        });
    }

    public function down(): void
    {
        // The driver is read before the schema, so the refusal needs no connection: a
        // rollback on a real host must stop here, not after a metadata query.
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            // Dropping this severs every stored reading from its recording on the service,
            // and the live release still writes the column.
            throw new RuntimeException('speech_request_id down() is for sqlite/:memory: only; a forward migration repairs production.');
        }

        if (! Schema::hasColumn('reading_probes', 'speech_request_id')) {
            return;
        }

        Schema::table('reading_probes', function (Blueprint $table): void {
            $table->dropColumn('speech_request_id');
        });
    }
};
