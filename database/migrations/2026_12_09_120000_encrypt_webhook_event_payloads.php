<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('webhook_events') || ! Schema::hasColumn('webhook_events', 'payload')) {
            return;
        }

        // MySQL's baseline uses JSON, while Laravel's encrypted cast writes an opaque
        // ciphertext string. Convert the column before the first encrypted value is
        // written; SQLite already represents this column as text.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('webhook_events', function (Blueprint $table): void {
                $table->longText('payload')->change();
            });
        }

        DB::table('webhook_events')
            ->select(['id', 'payload'])
            ->orderBy('id')
            ->chunkById(100, function ($rows): void {
                foreach ($rows as $row) {
                    $raw = (string) $row->payload;

                    if ($this->isEncryptedPayload($raw)) {
                        continue;
                    }

                    $payload = json_decode($raw, true);

                    if (! is_array($payload)) {
                        throw new RuntimeException('Cannot encrypt webhook event '.$row->id.': payload is not a JSON object.');
                    }

                    DB::table('webhook_events')
                        ->where('id', $row->id)
                        ->update([
                            'payload' => Crypt::encryptString(json_encode(
                                $payload,
                                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
                            )),
                        ]);
                }
            });
    }

    public function down(): void
    {
        throw new RuntimeException('Webhook payload encryption is forward-only. Restore from a backup to roll back.');
    }

    private function isEncryptedPayload(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        try {
            json_decode(Crypt::decryptString($value), true, 16, JSON_THROW_ON_ERROR);

            return true;
        } catch (Throwable) {
            return false;
        }
    }
};
