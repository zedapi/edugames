<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('reading_probe_transcripts')) {
            return;
        }

        Schema::create('reading_probe_transcripts', function (Blueprint $table): void {
            $table->id();

            // cascadeOnDelete, not a bare constrained(): deleting an account whose probe
            // carries a transcript would throw under RESTRICT.
            $table->foreignId('reading_probe_id')->unique()->constrained('reading_probes')->cascadeOnDelete();
            $table->text('text');
            $table->timestamps();

            // The prune reads this table's own created_at, so the index is on it alone.
            $table->index('created_at', 'reading_probe_transcripts_created_index');
        });
    }

    public function down(): void
    {
        // Dropping this loses every stored transcript; the probe rows and their scores
        // are untouched.
        Schema::dropIfExists('reading_probe_transcripts');
    }
};
