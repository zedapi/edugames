<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('organization_leads') || Schema::hasColumn('organization_leads', 'consent_accepted_at')) {
            return;
        }

        Schema::table('organization_leads', function (Blueprint $table): void {
            $table->string('consent_document', 16)->nullable()->after('submitted_ip');
            $table->string('consent_version', 32)->nullable()->after('consent_document');
            $table->timestamp('consent_accepted_at')->nullable()->after('consent_version');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The organization lead consent columns are forward-only and cannot be rolled back.');
    }
};
