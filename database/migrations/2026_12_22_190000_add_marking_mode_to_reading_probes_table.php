<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('reading_probes') || Schema::hasColumn('reading_probes', 'marking_mode')) {
            return;
        }

        // Every row that exists was marked by hand, read-aloud having existed nowhere, so
        // the default backfills them correctly and no data migration follows it.
        // algorithm=instant, so the server refuses the statement rather than copying the
        // table while readings are being submitted.
        Schema::table('reading_probes', function (Blueprint $table): void {
            $table->string('marking_mode', 16)->default('tap')->instant();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('reading_probes') || ! Schema::hasColumn('reading_probes', 'marking_mode')) {
            return;
        }

        // Reversible in the schema only: this column is the only provenance a probe has,
        // so dropping it loses which readings the recognizer marked, and a later up()
        // defaults every one of them back to tap.
        Schema::table('reading_probes', function (Blueprint $table): void {
            $table->dropColumn('marking_mode');
        });
    }
};
