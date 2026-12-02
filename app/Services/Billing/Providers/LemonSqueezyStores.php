<?php

namespace App\Services\Billing\Providers;

/**
 * One provider code, several stores. A stanza whose three credentials are all empty is
 * absent rather than incomplete: the configuration carries an empty stanza for a store
 * that is not wired yet, and reading that as incomplete would close the live rail.
 */
final class LemonSqueezyStores
{
    public const STATE_COMPLETE = 'complete';

    public const STATE_INCOMPLETE = 'incomplete';

    public const STATE_ABSENT = 'absent';

    public const LIVE_STORE_KEY = 'default';

    private const CREDENTIALS = ['api_key', 'signing_secret', 'store_id'];

    /**
     * A store whose checkout address is unknown is incomplete, not complete: its hosted
     * checkout would be created at the provider and then refused by `isProviderLink()`,
     * which takes the buyer's money as far as a page this platform will not follow. Either
     * field satisfies it, because that guard accepts either.
     */
    private const DOMAINS = ['checkout_domain', 'store_domain'];

    private const INHERITED_FIELDS = ['api_key', 'signing_secret', 'store_id', 'checkout_domain', 'store_domain'];

    /**
     * The live store, always. A configurable default would split the meaning of "default"
     * in two — the flat keys inherit to this literal store, and every legacy subscription,
     * payment and price row names it — so repointing it would have sent a refund, an
     * invoice link or a cancellation to another store's credentials.
     */
    public static function defaultKey(): string
    {
        return self::LIVE_STORE_KEY;
    }

    /**
     * @return array<int, string>
     */
    public static function keys(): array
    {
        $stores = config('edugames.payments.lemon_squeezy.stores');
        $configured = is_array($stores) ? array_map('strval', array_keys($stores)) : [];

        return array_values(array_unique([self::defaultKey(), ...$configured]));
    }

    /**
     * @return array<int, string>
     */
    public static function configured(): array
    {
        return array_values(array_filter(
            self::keys(),
            fn (string $key): bool => self::state($key) === self::STATE_COMPLETE,
        ));
    }

    /**
     * @return array<int, string>
     */
    public static function incomplete(): array
    {
        return array_values(array_filter(
            self::keys(),
            fn (string $key): bool => self::state($key) === self::STATE_INCOMPLETE,
        ));
    }

    public static function state(string $key): string
    {
        $present = 0;

        foreach (self::CREDENTIALS as $field) {
            if (self::value($key, $field) !== '') {
                $present++;
            }
        }

        $hasDomain = false;

        foreach (self::DOMAINS as $field) {
            if (self::value($key, $field) !== '') {
                $hasDomain = true;
            }
        }

        return match (true) {
            $present === count(self::CREDENTIALS) && $hasDomain => self::STATE_COMPLETE,
            $present === 0 => self::STATE_ABSENT,
            default => self::STATE_INCOMPLETE,
        };
    }

    /**
     * The flat keys are the **live** store's, the one literally named `default`, and no
     * configuration renames it: a renameable default would hand the live store's api key to
     * a stanza configured as dollars.
     */
    public static function value(string $key, string $field): string
    {
        if ($key === self::LIVE_STORE_KEY && in_array($field, self::INHERITED_FIELDS, true)) {
            $flat = trim((string) config('edugames.payments.lemon_squeezy.'.$field));

            if ($flat !== '') {
                return $flat;
            }
        }

        return trim((string) config('edugames.payments.lemon_squeezy.stores.'.$key.'.'.$field));
    }

    /**
     * The hosted-checkout floor for one currency at one store. An absent entry refuses the
     * rail: a numeric fallback here would silently reduce the floor to the smallest unit and
     * delete the proration-residual protection it exists for.
     */
    public static function minAmountMinor(string $key, string $currency): ?int
    {
        $map = config('edugames.payments.lemon_squeezy.stores.'.$key.'.min_amount_minor');

        if (! is_array($map)) {
            return null;
        }

        $value = $map[strtoupper(trim($currency))] ?? null;

        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    public static function currency(string $key): string
    {
        $currency = strtoupper(self::value($key, 'currency'));

        return $currency === '' ? 'UZS' : $currency;
    }

    /**
     * @return array<string, string>
     */
    public static function secrets(): array
    {
        $secrets = [];

        foreach (self::configured() as $key) {
            $secrets[$key] = self::value($key, 'signing_secret');
        }

        return $secrets;
    }

    public static function keyForStoreId(string $storeId): ?string
    {
        $storeId = trim($storeId);

        if ($storeId === '') {
            return null;
        }

        foreach (self::configured() as $key) {
            if (hash_equals(self::value($key, 'store_id'), $storeId)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @return array<int, string>
     */
    public static function domains(): array
    {
        $domains = [];

        foreach (self::configured() as $key) {
            foreach (self::DOMAINS as $field) {
                $domain = strtolower(self::value($key, $field));

                if ($domain !== '') {
                    $domains[] = $domain;
                }
            }
        }

        return array_values(array_unique($domains));
    }
}
