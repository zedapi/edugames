<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const INDEX = 'user_consents_act_idx';

    public function up(): void
    {
        if (! Schema::hasTable('user_consents')) {
            return;
        }

        Schema::table('user_consents', function (Blueprint $table): void {
            // Nullable because SQLite cannot add a NOT NULL column without a default, and an
            // empty-string default would be a seal that verifies nothing. Every writer fills
            // both columns; `ConsentService` refuses the act rather than leaving either empty.
            if (! Schema::hasColumn('user_consents', 'consent_event_id')) {
                $table->char('consent_event_id', 26)->nullable()->after('version');
            }

            if (! Schema::hasColumn('user_consents', 'content_hash')) {
                $table->char('content_hash', 64)->nullable()->after('consent_event_id');
            }
        });

        if ($this->missingIndex()) {
            Schema::table('user_consents', function (Blueprint $table): void {
                $table->index('consent_event_id', self::INDEX);
            });
        }
    }

    public function down(): void
    {
        throw new RuntimeException('The consent migration is forward-only and cannot be rolled back.');
    }

    private function missingIndex(): bool
    {
        foreach (Schema::getIndexes('user_consents') as $index) {
            if (($index['name'] ?? '') === self::INDEX) {
                return false;
            }
        }

        return true;
    }
};
