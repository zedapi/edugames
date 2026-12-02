<?php

use App\Services\Billing\Webhooks\WebhookSourceGate;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clears the purchase country on rows stamped from a provider callback's own address, which is the
 * gateway's and not the payer's. Forward-only: a restored value could not be told from a measured
 * one. `client_ip` and `geoip_context` are kept. One row per table on production, both `UZ`
 * (`reports/geo-paid-teacher-tier-20261024/2026-10-25-code-review-02.md` CR-01).
 */
return new class extends Migration
{
    private const TABLES = ['payment_intents', 'payments'];

    public function up(): void
    {
        $gate = app(WebhookSourceGate::class);

        foreach (self::TABLES as $table) {
            if (! Schema::hasColumn($table, 'country_code')) {
                continue;
            }

            $cleared = 0;

            DB::table($table)
                ->whereNotNull('country_code')
                ->whereNotNull('client_ip')
                ->select(['id', 'client_ip', 'geoip_context'])
                ->chunkById(500, function (iterable $rows) use ($table, $gate, &$cleared): void {
                    foreach ($rows as $row) {
                        if (! $gate->isProviderAddress($row->client_ip)) {
                            continue;
                        }

                        // The mark goes onto the row, not into filename order: the context still
                        // holds the gateway's code, and the back-fill that derives the column from
                        // it is idempotent, so without the mark a replay of that migration alone
                        // would re-stamp exactly these rows
                        // (`reports/geo-paid-teacher-tier-20261024/2026-10-25-db-review-04.md` DB-02).
                        $context = json_decode((string) $row->geoip_context, true);
                        $context = is_array($context) ? $context : [];
                        $context['gateway_source'] = true;

                        $cleared += DB::table($table)
                            ->where('id', $row->id)
                            ->whereNotNull('country_code')
                            ->update([
                                'country_code' => null,
                                'geoip_context' => json_encode($context),
                            ]);
                    }
                });

            // Printed because the run is forward-only and unrepeatable: without a count, "cleared
            // the rows" and "matched nothing, because the allowlist no longer holds the network the
            // gateway used then" are the same successful run (db-review-04 DB-05).
            echo sprintf('clear_gateway_purchase_country: %s cleared %d row(s)', $table, $cleared).PHP_EOL;
        }
    }

    public function down(): void
    {
        throw new RuntimeException('Clearing a gateway-derived purchase country is forward-only: the cleared value was the gateway\'s country, and restoring it would reinstate a measurement that reads as the payer\'s.');
    }
};
