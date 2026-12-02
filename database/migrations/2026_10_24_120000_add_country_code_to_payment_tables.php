<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TABLES = ['payment_intents', 'payments'];

    /** @var array<string, array<string, list<string>>> */
    private const INDEXES = [
        'payment_intents' => ['payment_intents_created_country_idx' => ['created_at', 'country_code']],
        'payments' => ['payments_status_paid_at_country_idx' => ['status', 'paid_at', 'country_code']],
    ];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasColumn($table, 'country_code')) {
                Schema::table($table, function (Blueprint $blueprint): void {
                    $blueprint->char('country_code', 2)->nullable()->after('geoip_context');
                });
            }

            // Guarded per statement: a block guarded only on the column leaves the index
            // permanently uncreated after a partial failure.
            foreach (self::INDEXES[$table] as $name => $columns) {
                if (! Schema::hasIndex($table, $name)) {
                    Schema::table($table, function (Blueprint $blueprint) use ($name, $columns): void {
                        $blueprint->index($columns, $name);
                    });
                }
            }

            $this->backfillFromGeoContext($table);
        }

        $this->backfillPaymentsFromIntents();
    }

    public function down(): void
    {
        throw new RuntimeException('The purchase-country migration is forward-only: dropping the column discards the only copy of a country a payment inherited from an intent whose link may since have been severed, and the live write path sets the column on every insert.');
    }

    private function backfillFromGeoContext(string $table): void
    {
        DB::table($table)
            ->whereNull('country_code')
            ->whereNotNull('geoip_context')
            ->select(['id', 'geoip_context'])
            ->chunkById(500, function (iterable $rows) use ($table): void {
                $ids = [];

                foreach ($rows as $row) {
                    $code = $this->countryOf($row->geoip_context);

                    if ($code !== null) {
                        $ids[$code][] = $row->id;
                    }
                }

                $this->stamp($table, $ids);
            });
    }

    /**
     * A payment created without a request of its own carries the country of the intent it
     * belongs to, so a re-run restores what the capture established.
     */
    private function backfillPaymentsFromIntents(): void
    {
        DB::table('payments')
            ->whereNull('country_code')
            ->whereNotNull('payment_intent_id')
            ->select(['id', 'payment_intent_id', 'user_id'])
            ->chunkById(500, function (iterable $rows): void {
                $rows = collect($rows);

                $intents = DB::table('payment_intents')
                    ->whereIn('id', $rows->pluck('payment_intent_id')->all())
                    ->whereNotNull('country_code')
                    ->get(['id', 'user_id', 'country_code'])
                    ->keyBy('id');

                $ids = [];

                foreach ($rows as $row) {
                    $intent = $intents[$row->payment_intent_id] ?? null;
                    $code = $intent !== null && (int) $intent->user_id === (int) $row->user_id
                        ? $this->normalize($intent->country_code)
                        : null;

                    if ($code !== null) {
                        $ids[$code][] = $row->id;
                    }
                }

                $this->stamp('payments', $ids);
            });
    }

    /** @param array<string, list<mixed>> $idsByCode */
    private function stamp(string $table, array $idsByCode): void
    {
        foreach ($idsByCode as $code => $ids) {
            DB::table($table)
                ->whereIn('id', $ids)
                ->whereNull('country_code')
                ->update(['country_code' => $code]);
        }
    }

    private function countryOf(mixed $geoipContext): ?string
    {
        if (! is_string($geoipContext)) {
            return null;
        }

        $decoded = json_decode($geoipContext, true);

        if (! is_array($decoded)) {
            return null;
        }

        // A context marked `gateway_source` geolocates the provider callback that created the row,
        // never the payer, so a replay of this back-fill must not re-stamp what
        // `2026_10_25_220000_clear_gateway_purchase_country` cleared (db-review-04 DB-02).
        if (($decoded['gateway_source'] ?? false) === true) {
            return null;
        }

        return $this->normalize($decoded['country_code'] ?? null);
    }

    private function normalize(mixed $code): ?string
    {
        $value = strtoupper(trim((string) $code));

        return preg_match('/^[A-Z]{2}$/', $value) === 1 ? $value : null;
    }
};
