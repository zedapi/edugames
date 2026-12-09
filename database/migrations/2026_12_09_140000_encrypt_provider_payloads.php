<?php

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** @var array<string, bool> */
    private const COLUMNS = ['webhook_events' => false, 'payment_transactions' => true];

    public function up(): void
    {
        foreach (self::COLUMNS as $table => $nullable) {
            if (! Schema::hasColumn($table, 'payload')) {
                continue;
            }

            $this->widen($table, $nullable);
            $this->rewrite($table, fn (string $raw): ?string => $this->encrypted($raw));
        }
    }

    /**
     * The column keeps its text type: a row this cannot decrypt stays as it is, and
     * re-imposing `json` would reject it and abort the reversal half-done.
     */
    public function down(): void
    {
        foreach (array_keys(self::COLUMNS) as $table) {
            if (! Schema::hasColumn($table, 'payload')) {
                continue;
            }

            $this->rewrite($table, fn (string $raw): ?string => $this->plaintext($raw));
        }
    }

    private function widen(string $table, bool $nullable): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'mariadb') {
            // MariaDB keeps a json_valid() CHECK behind its JSON type, which MODIFY COLUMN
            // does not drop, so ciphertext would be rejected row by row.
            throw new RuntimeException('Provider payload encryption has no MariaDB path; run it on MySQL or add the constraint drop first.');
        }

        if ($driver !== 'mysql') {
            return;
        }

        Schema::table($table, function (Blueprint $blueprint) use ($nullable): void {
            $blueprint->longText('payload')->nullable($nullable)->change();
        });
    }

    private function rewrite(string $table, callable $convert): void
    {
        DB::table($table)
            ->select(['id', 'payload'])
            ->whereNotNull('payload')
            ->orderBy('id')
            ->chunkById(100, function ($rows) use ($table, $convert): void {
                foreach ($rows as $row) {
                    $converted = $convert((string) $row->payload);

                    if ($converted === null) {
                        continue;
                    }

                    DB::table($table)->where('id', $row->id)->update(['payload' => $converted]);
                }
            });
    }

    /**
     * A row the conversion cannot read is left exactly as it is: the cast reads either
     * form, so a single unreadable row may not abort the whole table.
     */
    private function encrypted(string $raw): ?string
    {
        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return null;
        }

        return Crypt::encryptString((string) json_encode(
            $decoded,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        ));
    }

    private function plaintext(string $raw): ?string
    {
        try {
            return Crypt::decryptString($raw);
        } catch (DecryptException) {
            return null;
        }
    }
};
