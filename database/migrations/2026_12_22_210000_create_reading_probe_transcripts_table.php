<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // MySQL does not roll DDL back and the migration is recorded only after up()
        // returns, so one guard over the block would let a retry after a partial failure
        // return early and leave the table marked Ran without its 1:1 key or its cascade.
        // Each object is guarded on its own, and every guard matches on the column rather
        // than the index name: a host that ran an earlier spelling of this file carries the
        // same objects under other names, and a name-only guard would add a second one.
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

        $indexes = collect(Schema::getIndexes('reading_probe_transcripts'));

        $indexesOn = fn (string $column): \Illuminate\Support\Collection => $indexes
            ->filter(fn (array $index): bool => in_array($column, (array) ($index['columns'] ?? []), true));

        // The unique key precedes the foreign key: InnoDB requires an index on the
        // referencing column and creates its own when none exists, so the other order
        // leaves a fresh host with two indexes where this one leaves it with one.
        if ($indexesOn('reading_probe_id')->doesntContain(fn (array $index): bool => (bool) ($index['unique'] ?? false))) {
            Schema::table('reading_probe_transcripts', function (Blueprint $table): void {
                $table->unique('reading_probe_id', 'reading_probe_transcripts_probe_id_unique');
            });
        }

        $hasForeignKey = collect(Schema::getForeignKeys('reading_probe_transcripts'))
            ->contains(fn (array $foreignKey): bool => in_array('reading_probe_id', (array) ($foreignKey['columns'] ?? []), true));

        if (! $hasForeignKey) {
            Schema::table('reading_probe_transcripts', function (Blueprint $table): void {
                // cascadeOnDelete, not a bare constrained(): a bare one is RESTRICT, and
                // profile:erase-closed-accounts hard-deletes the probe rows of a closed
                // account, so RESTRICT would fail that sweep instead of carrying the
                // transcript out with the probe.
                $table->foreign('reading_probe_id', 'reading_probe_transcripts_probe_id_foreign')
                    ->references('id')
                    ->on('reading_probes')
                    ->cascadeOnDelete();
            });
        }

        if ($indexesOn('created_at')->isEmpty()) {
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
