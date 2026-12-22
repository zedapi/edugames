<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Schema::create compiles to four statements here: the table, then an ALTER for the
        // foreign key, the index and the unique key. MySQL does not roll DDL back and the
        // migration is recorded only after up() returns, so one guard over the block would
        // let a retry after a partial failure return early and leave the table marked Ran
        // without its 1:1 key or its cascade. Each object is guarded on its own.
        if (! Schema::hasTable('reading_probe_transcripts')) {
            Schema::create('reading_probe_transcripts', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('reading_probe_id');

                // mediumtext, not text: the submit is capped at 19200 characters, which
                // reaches 76800 bytes under utf8mb4 and overflows text's 65535.
                $table->mediumText('text');
                $table->timestamps();
            });
        }

        // Matched on the column, not the name: SQLite reports a foreign key with a null name,
        // so a name-only guard would be a no-op there and the coverage could not reach it.
        $hasForeignKey = collect(Schema::getForeignKeys('reading_probe_transcripts'))
            ->contains(fn (array $foreignKey): bool => in_array('reading_probe_id', (array) ($foreignKey['columns'] ?? []), true));

        if (! $hasForeignKey) {
            Schema::table('reading_probe_transcripts', function (Blueprint $table): void {
                // cascadeOnDelete, not a bare constrained(): a bare one is RESTRICT, and a
                // probe row deleted by any future path would throw instead of taking its
                // transcript with it. No path deletes one today.
                $table->foreign('reading_probe_id', 'reading_probe_transcripts_probe_id_foreign')
                    ->references('id')
                    ->on('reading_probes')
                    ->cascadeOnDelete();
            });
        }

        $indexes = collect(Schema::getIndexes('reading_probe_transcripts'))
            ->pluck('name')
            ->map(fn (?string $name): string => (string) $name);

        if (! $indexes->contains('reading_probe_transcripts_probe_id_unique')) {
            Schema::table('reading_probe_transcripts', function (Blueprint $table): void {
                $table->unique('reading_probe_id', 'reading_probe_transcripts_probe_id_unique');
            });
        }

        if (! $indexes->contains('reading_probe_transcripts_created_index')) {
            Schema::table('reading_probe_transcripts', function (Blueprint $table): void {
                // The prune reads this table's own created_at. InnoDB appends the primary
                // key to every secondary index, so this already is (created_at, id).
                $table->index('created_at', 'reading_probe_transcripts_created_index');
            });
        }
    }

    public function down(): void
    {
        // Dropping this loses every stored transcript; the probe rows and their scores
        // are untouched. It runs on sqlite/:memory: only and is never the recovery plan.
        if (Schema::getConnection()->getDriverName() !== 'sqlite') {
            throw new RuntimeException('reading_probe_transcripts down() is for sqlite/:memory: only; a forward migration repairs production.');
        }

        Schema::dropIfExists('reading_probe_transcripts');
    }
};
