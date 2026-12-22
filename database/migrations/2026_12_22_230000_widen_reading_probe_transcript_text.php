<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A host that ran the first spelling of 2026_12_22_210000 carries `text`, whose
        // 65535 bytes the 19200-character submit overflows under utf8mb4; the corrected
        // create reaches only hosts that never ran it. `migrate` never re-runs a recorded
        // migration, so the widening has to arrive forward, as its own step.
        if (! Schema::hasTable('reading_probe_transcripts')) {
            return;
        }

        if ($this->storedTextType() !== 'text') {
            return;
        }

        Schema::table('reading_probe_transcripts', function (Blueprint $table): void {
            $table->mediumText('text')->change();
        });
    }

    public function down(): void
    {
        // Narrowing back would truncate a stored transcript, which is the defect this
        // repairs; the column is left wide.
    }

    private function storedTextType(): ?string
    {
        $column = collect(Schema::getColumns('reading_probe_transcripts'))
            ->first(fn (array $column): bool => ($column['name'] ?? null) === 'text');

        return $column === null ? null : strtolower((string) ($column['type_name'] ?? ''));
    }
};
