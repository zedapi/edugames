<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('organization_invites', 'mail_blocked_at')) {
            return;
        }

        Schema::table('organization_invites', function (Blueprint $table) {
            $table->timestamp('mail_blocked_at')->nullable()->after('expires_at');
        });
    }

    public function down(): void
    {
        throw new RuntimeException('The invite mail-blocked column is forward-only and cannot be rolled back.');
    }
};
