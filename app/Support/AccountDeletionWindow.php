<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

class AccountDeletionWindow
{
    public static function enabled(): bool
    {
        return (bool) config('edugames.account_deletion.enabled', false);
    }

    public static function windowDays(): int
    {
        return max(1, (int) config('edugames.account_deletion.window_days', 30));
    }

    public static function closedBefore(?Carbon $now = null): Carbon
    {
        return ($now ?? now())->copy()->subDays(self::windowDays());
    }

    public static function effectiveFrom(): ?Carbon
    {
        $value = trim((string) config('edugames.account_deletion.effective_from', ''));

        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            // An unparsable date reads as no date at all, and no date drops the cut-off that
            // keeps the accounts closed before the window out of the sweep.
            Log::warning('profile.account_deletion_effective_from_unparsable');

            return null;
        }
    }

    public static function keyVersion(): int
    {
        return max(1, (int) config('edugames.account_deletion.fingerprint_key_version', 1));
    }

    /**
     * One-way and keyed, so a stored fingerprint cannot be walked back to an address by anyone
     * who does not already hold both the secret and a candidate address. Null without a secret:
     * the caller refuses to erase rather than writing a value nothing can ever match.
     */
    public static function fingerprint(string $email): ?string
    {
        return self::hash($email, (string) config('edugames.account_deletion.fingerprint_secret', ''));
    }

    /**
     * The fingerprint under every key version a secret is held for, newest first. A rotation
     * that dropped the old version would un-match every address already erased, which is a
     * second one-time gift for each of them.
     *
     * @return array<int, string>
     */
    public static function fingerprints(string $email): array
    {
        $byVersion = [self::keyVersion() => (string) config('edugames.account_deletion.fingerprint_secret', '')];

        foreach (self::retiredSecrets() as $version => $secret) {
            $byVersion[$version] ??= $secret;
        }

        $fingerprints = [];

        foreach ($byVersion as $version => $secret) {
            $hash = self::hash($email, $secret);

            if ($hash !== null) {
                $fingerprints[$version] = $hash;
            }
        }

        return $fingerprints;
    }

    /**
     * `<version>:<secret>` pairs, comma separated.
     *
     * @return array<int, string>
     */
    private static function retiredSecrets(): array
    {
        $raw = trim((string) config('edugames.account_deletion.fingerprint_retired_secrets', ''));

        if ($raw === '') {
            return [];
        }

        $secrets = [];

        foreach (explode(',', $raw) as $pair) {
            [$version, $secret] = array_pad(explode(':', trim($pair), 2), 2, '');
            $version = (int) trim($version);
            $secret = trim($secret);

            if ($version > 0 && $secret !== '') {
                $secrets[$version] = $secret;

                continue;
            }

            // SEC-02: a pair that does not parse would silently stop matching every fingerprint
            // it wrote, so the rotation says so instead of failing quietly.
            Log::warning('profile.gift_fingerprint_retired_secret_unparsable', [
                'position' => count($secrets) + 1,
            ]);
        }

        krsort($secrets);

        return $secrets;
    }

    private static function hash(string $email, string $secret): ?string
    {
        $email = strtolower(trim($email));

        if ($secret === '' || $email === '') {
            return null;
        }

        return hash_hmac('sha256', $email, $secret);
    }
}
