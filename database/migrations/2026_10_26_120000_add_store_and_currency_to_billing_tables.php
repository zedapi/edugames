<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const PROVIDER_CODE = 'lemon_squeezy';

    private const DEFAULT_STORE_KEY = 'default';

    public function up(): void
    {
        if (! Schema::hasColumn('plan_provider_prices', 'price_minor')) {
            Schema::table('plan_provider_prices', function (Blueprint $blueprint): void {
                $blueprint->unsignedBigInteger('price_minor')->nullable();
            });
        }

        if (! Schema::hasColumn('plan_provider_prices', 'currency')) {
            Schema::table('plan_provider_prices', function (Blueprint $blueprint): void {
                $blueprint->char('currency', 3)->nullable();
            });
        }

        // Not nullable: every existing row is sold by the live store, and a reader that had
        // to decide what NULL means would answer differently in each of its five places.
        if (! Schema::hasColumn('plan_provider_prices', 'store_key')) {
            Schema::table('plan_provider_prices', function (Blueprint $blueprint): void {
                $blueprint->string('store_key', 64)->default(self::DEFAULT_STORE_KEY);
            });
        }

        if (! Schema::hasColumn('subscriptions', 'price_currency')) {
            Schema::table('subscriptions', function (Blueprint $blueprint): void {
                $blueprint->char('price_currency', 3)->nullable();
            });
        }

        if (! Schema::hasColumn('subscriptions', 'store_key')) {
            Schema::table('subscriptions', function (Blueprint $blueprint): void {
                $blueprint->string('store_key', 64)->nullable();
            });
        }

        if (! Schema::hasColumn('subscriptions', 'provider_variant_id')) {
            Schema::table('subscriptions', function (Blueprint $blueprint): void {
                $blueprint->string('provider_variant_id', 64)->nullable();
            });
        }

        if (! Schema::hasColumn('payments', 'store_key')) {
            Schema::table('payments', function (Blueprint $blueprint): void {
                $blueprint->string('store_key', 64)->nullable();
            });
        }

        $this->backfillSubscriptionCurrency();
        $this->backfillSubscriptionVariant();
    }

    public function down(): void
    {
        throw new RuntimeException('The store-and-currency migration is forward-only: dropping these columns discards the currency a live subscription renews in and the variant its drift detector compares against, neither of which can be derived again once a second store sells anything.');
    }

    /**
     * Every subscription this rail already renews was sold in soum, and the renewal path
     * reads this column rather than a payment: leaving it NULL would make the first
     * renewal after the price change compare against nothing.
     */
    private function backfillSubscriptionCurrency(): void
    {
        $providerId = $this->providerId();

        if ($providerId === null) {
            return;
        }

        $stamped = 0;

        DB::table('subscriptions')
            ->whereNull('price_currency')
            ->whereNotNull('provider_subscription_id')
            ->whereExists(fn ($query) => $query
                ->select(DB::raw(1))
                ->from('payments')
                ->whereColumn('payments.subscription_id', 'subscriptions.id')
                ->where('payments.provider_id', $providerId))
            ->select(['id'])
            ->chunkById(500, function (iterable $rows) use (&$stamped): void {
                $ids = collect($rows)->pluck('id')->all();

                if ($ids !== []) {
                    $stamped += DB::table('subscriptions')
                        ->whereIn('id', $ids)
                        ->whereNull('price_currency')
                        ->update(['price_currency' => 'UZS', 'store_key' => self::DEFAULT_STORE_KEY]);
                }
            });

        $this->report('subscriptions.price_currency', $stamped);
    }

    /**
     * `payment_intents.subscription_id` is written by the original checkout, by every later
     * plan change and by every renewal, so the newest paid intent carrying a binding is the
     * variant the provider is renewing on. A row whose intents carry none stays NULL and
     * the detector keeps reading the price row, which is today's behaviour.
     */
    private function backfillSubscriptionVariant(): void
    {
        $providerId = $this->providerId();

        if ($providerId === null) {
            return;
        }

        $stamped = 0;
        $withoutBinding = 0;

        DB::table('subscriptions')
            ->whereNull('provider_variant_id')
            ->whereNotNull('provider_subscription_id')
            ->select(['id'])
            ->chunkById(500, function (iterable $rows) use ($providerId, &$stamped, &$withoutBinding): void {
                foreach ($rows as $row) {
                    $variantId = $this->variantOfNewestPaidIntent((int) $row->id, $providerId);

                    if ($variantId === null) {
                        $withoutBinding++;

                        continue;
                    }

                    $stamped += DB::table('subscriptions')
                        ->where('id', $row->id)
                        ->whereNull('provider_variant_id')
                        ->update(['provider_variant_id' => $variantId]);
                }
            });

        $this->report('subscriptions.provider_variant_id', $stamped, $withoutBinding);
    }

    /**
     * A silent backfill is indistinguishable from one that matched nothing, and the second
     * count is the size of the set the drift detector keeps reading the price row for.
     */
    private function report(string $column, int $stamped, ?int $skipped = null): void
    {
        $line = 'add_store_and_currency: '.$column.' stamped '.$stamped.' row(s)';

        if ($skipped !== null) {
            $line .= ', '.$skipped.' row(s) carry no variant binding';
        }

        echo $line.PHP_EOL;
    }

    private function variantOfNewestPaidIntent(int $subscriptionId, int $providerId): ?string
    {
        // Only a hosted checkout writes `provider_binding.variant_id`; a renewal intent
        // carries none, and a long-lived subscription can hold many more renewals than
        // checkouts, so the candidates are narrowed in SQL rather than by a row cap that
        // would silently stop before reaching the one checkout that has it.
        $intents = DB::table('payment_intents')
            ->where('subscription_id', $subscriptionId)
            ->where('provider_id', $providerId)
            ->where('status', 'paid')
            ->where('metadata', 'like', '%variant_id%')
            ->orderByDesc('id')
            ->get(['metadata']);

        foreach ($intents as $intent) {
            if (! is_string($intent->metadata)) {
                continue;
            }

            $decoded = json_decode($intent->metadata, true);
            $variantId = is_array($decoded)
                ? trim((string) data_get($decoded, 'provider_binding.variant_id'))
                : '';

            if ($variantId !== '') {
                return $variantId;
            }
        }

        return null;
    }

    private function providerId(): ?int
    {
        $providerId = DB::table('payment_providers')->where('code', self::PROVIDER_CODE)->value('id');

        return $providerId === null ? null : (int) $providerId;
    }
};
