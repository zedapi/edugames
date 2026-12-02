<?php

namespace App\Services\Billing\Webhooks;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The one place that decides whether a provider callback may be read, and the one place that says
 * what is wrong with the list it decides from. Both handlers spelled the production empty-list rule
 * themselves and `billing:open-rail` spelled a third copy, so the gate and the readiness check that
 * reports on the gate could disagree about the same config key.
 */
class WebhookSourceGate
{
    /**
     * `lemon_squeezy` is absent deliberately: it authenticates by signature and ships no allowlist.
     * A code outside this list has no policy: `fault()` has nothing to report on it and `refuses()`
     * refuses it in production, so a rail must be listed here before its handler calls the gate.
     */
    private const KEYS = [
        'click' => 'edugames.payments.click.allowed_ips',
        'click_card' => 'edugames.payments.click.allowed_ips',
        'paynet' => 'edugames.payments.paynet.allowed_ips',
    ];

    /**
     * An empty list in production is a total refusal, taken before the `webhook_events` write.
     * Outside production an empty list means "unconfigured", so a local callback still works.
     */
    public function refuses(string $code, ?string $ip): bool
    {
        $entries = $this->entries($code);

        if ($entries === []) {
            return app()->isProduction();
        }

        return ! IpUtils::checkIp((string) $ip, $entries);
    }

    /**
     * Why the configured list is not a gate, for the operator command. Reported, never enforced at
     * request time, and the asymmetry is the point:
     *
     * - a `/0` costs the source layer but not the rail — Click still verifies its signature and
     *   Paynet its basic-auth pair, which is checked first — while refusing on it would drop every
     *   capture, the SEC-01 outage this gate exists to prevent;
     * - a malformed entry needs no request-time rule at all: `IpUtils` matches nothing against it,
     *   so `refuses()` already fails closed on one.
     */
    public function fault(string $code): ?string
    {
        if (! isset(self::KEYS[$code]) || ! app()->isProduction()) {
            return null;
        }

        $entries = $this->entries($code);

        if ($entries === []) {
            return 'EMPTY';
        }

        foreach ($entries as $entry) {
            [$address, $prefix] = array_pad(explode('/', $entry, 2), 2, null);

            if (! IpUtils::checkIp((string) $address, [$entry])) {
                return 'UNUSABLE ('.$entry.')';
            }

            if ($prefix !== null && (int) $prefix === 0) {
                return 'OPEN TO EVERY ADDRESS ('.$entry.')';
            }
        }

        return null;
    }

    /**
     * Whether an address is a provider's own callback network, which geolocates to the gateway and
     * never to the payer. Asked over every configured list, because the caller holds a stored
     * address and not the rail that sent it (`reports/geo-paid-teacher-tier-20261024/2026-10-25-code-review-02.md` CR-01).
     */
    public function isProviderAddress(?string $ip): bool
    {
        $ip = trim((string) $ip);

        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        foreach (array_unique(array_values(self::KEYS)) as $key) {
            // A zero prefix is skipped here although `refuses()` tolerates it: there, an open list
            // only costs the source layer, while here it would call every address a gateway's and
            // withhold - or clear - every purchase country
            // (`reports/geo-paid-teacher-tier-20261024/2026-10-25-security-02.md` SEC-01).
            $entries = array_values(array_filter(array_map(
                static fn (mixed $entry): string => trim((string) $entry),
                (array) config($key, []),
            ), static function (string $entry): bool {
                if ($entry === '') {
                    return false;
                }

                [, $prefix] = array_pad(explode('/', $entry, 2), 2, null);

                return $prefix === null || (int) $prefix !== 0;
            }));

            if ($entries !== [] && IpUtils::checkIp($ip, $entries)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The address as it may be recorded. Raw client addresses are never written to application
     * logs (`docs/ai/auth-session-security.md` → Data Boundaries); the network is what an operator
     * needs anyway, because an allowlist is edited in blocks and O-130's Paynet entry is a `/24`.
     */
    public function network(?string $ip): string
    {
        $ip = trim((string) $ip);

        // `anonymize()` feeds the value straight to `inet_pton()`, which returns false on anything
        // that is not an address and takes the whole refusal down with a TypeError. This runs on
        // the refusal path, so a malformed forwarded value must not turn a 200 into a 500.
        return filter_var($ip, FILTER_VALIDATE_IP) === false ? 'unknown' : IpUtils::anonymize($ip);
    }

    /**
     * @return array<int, string>
     */
    private function entries(string $code): array
    {
        $key = self::KEYS[$code] ?? null;

        if ($key === null) {
            return [];
        }

        return array_values(array_filter(array_map(
            static fn (mixed $entry): string => trim((string) $entry),
            (array) config($key, []),
        ), static fn (string $entry): bool => $entry !== ''));
    }
}
