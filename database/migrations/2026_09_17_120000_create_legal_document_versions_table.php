<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The published legal text is overwritten in place in the locale files, so
     * `user_consents.version` is today the only record of what an account accepted
     * (O-109). The snapshot lives in the row rather than under `storage/`: the database
     * dump is the artefact that is backed up and restored, and a row pointing at a file
     * can outlive the file it names.
     */
    public function up(): void
    {
        if (Schema::hasTable('legal_document_versions')) {
            return;
        }

        Schema::create('legal_document_versions', function (Blueprint $table): void {
            $table->id();
            $table->string('document', 16);
            $table->string('version', 32);
            $table->timestamp('effective_at');
            $table->timestamp('published_at');
            // O-100's tiers are stated by the publishing operator, never inferred: a bare
            // version bump re-asks nobody, so both default to the tier that does not.
            $table->boolean('material_change')->default(false);
            $table->boolean('requires_reacceptance')->default(false);
            $table->json('change_summary')->nullable();
            $table->json('content');
            $table->char('content_hash', 64);
            $table->timestamps();

            $table->unique(['document', 'version'], 'legal_document_versions_unique');
            $table->index(['document', 'effective_at'], 'legal_document_versions_archive_idx');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The legal document version archive is forward-only and cannot be rolled back.');
    }
};
