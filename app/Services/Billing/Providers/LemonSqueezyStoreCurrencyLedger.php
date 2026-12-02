<?php

namespace App\Services\Billing\Providers;

use App\Models\AppSetting;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * What the provider itself last said a store's currency is. The configured value is the unit
 * `custom_price` is read in, while at the provider the currency is one store-wide setting an
 * operator can change without touching this platform, so the two parting company charges the
 * wrong unit. Only an observed disagreement refuses a checkout: an absent or unreadable
 * observation never does, because a provider outage may not close a live rail.
 */
final class LemonSqueezyStoreCurrencyLedger
{
    private const GROUP = 'billing';

    private const KEY = 'lemon_squeezy_store_currency';

    public function observe(string $storeKey, string $currency): void
    {
        $storeKey = trim($storeKey);
        $currency = strtoupper(trim($currency));

        if ($storeKey === '' || $currency === '') {
            return;
        }

        try {
            DB::transaction(function () use ($storeKey, $currency): void {
                $row = AppSetting::query()
                    ->where('group', self::GROUP)
                    ->where('key', self::KEY)
                    ->lockForUpdate()
                    ->first();

                $observed = $this->map($row);
                $observed[$storeKey] = $currency;

                AppSetting::query()->updateOrCreate(
                    ['group' => self::GROUP, 'key' => self::KEY],
                    ['type' => 'json', 'value' => $observed],
                );
            });
        } catch (QueryException $exception) {
            // Two writers racing this row is survivable: the next hourly run records the
            // answer again, while letting the exception out would abort the check before it
            // reported any other rail's state.
            Log::warning('billing.lemon_squeezy.store_currency_unrecorded', [
                'store_key' => $storeKey,
                'error_type' => $exception::class,
            ]);
        }
    }

    public function observed(string $storeKey): ?string
    {
        $currency = $this->map(
            AppSetting::query()
                ->where('group', self::GROUP)
                ->where('key', self::KEY)
                ->first()
        )[trim($storeKey)] ?? '';

        return $currency === '' ? null : $currency;
    }

    /**
     * The observed currency when it contradicts the configured one, and null in every other
     * case — including no observation at all, which is not evidence of a disagreement.
     */
    public function contradiction(string $storeKey): ?string
    {
        $observed = $this->observed($storeKey);

        return $observed !== null && $observed !== LemonSqueezyStores::currency($storeKey) ? $observed : null;
    }

    /**
     * @return array<string, string>
     */
    private function map(?AppSetting $row): array
    {
        if (! $row instanceof AppSetting) {
            return [];
        }

        // The stored string is decoded here rather than through the model's cast, which
        // throws on malformed JSON: the column is `json` in production, so only a hand
        // written row is malformed, and it must read as no observation rather than throw
        // out of a checkout — this class refuses nothing without evidence.
        $raw = $row->getRawOriginal('value');
        $value = is_string($raw) ? json_decode($raw, true) : null;

        if (! is_array($value)) {
            if (is_string($raw) && trim($raw) !== '') {
                Log::warning('billing.lemon_squeezy.store_currency_unreadable');
            }

            return [];
        }

        $map = [];

        foreach ($value as $key => $currency) {
            if (is_string($currency) && trim($currency) !== '') {
                $map[(string) $key] = strtoupper(trim($currency));
            }
        }

        return $map;
    }
}
