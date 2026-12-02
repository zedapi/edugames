<?php

namespace App\Support;

use App\Models\PaymentIntent;
use App\Services\Billing\Webhooks\WebhookSourceGate;

final class PaymentCountryInheritance
{
    /**
     * The normaliser every runtime writer of a stored purchase country goes through: `NULL` or an
     * uppercase alpha-2. Both models route their attribute through it, so a writer passing `''` or
     * `'us'` cannot make a row the coverage share counts as captured while the funnel groups it
     * apart (`reports/geo-paid-teacher-tier-20261024/2026-10-25-code-review-02.md` CR-03). The
     * 2026-10-24 backfill migration keeps its own copy, because a migration must not depend on
     * today's application code.
     */
    public static function code(mixed $code): ?string
    {
        $value = strtoupper(trim((string) $code));

        return preg_match('/^[A-Z]{2}$/', $value) === 1 ? $value : null;
    }

    /**
     * The purchase-time country of a row created without a request of its own: its own
     * captured context first, then the intent it belongs to. Never another purchase's,
     * because a code copied from an unrelated transaction is not a purchase-time country
     * and cannot be told apart from a measured one afterwards. The intent is read within
     * the paying account, so a `payment_intent_id` that ever came from request input
     * cannot carry another account's country onto an accounting row.
     *
     * A context marked `gateway_source` is the provider callback's own, so its country is withheld
     * here as it is on the intent. The address is re-checked rather than trusted to carry that mark:
     * defence in depth for a context assembled without it, since only the capture path and the
     * 2026-10-25 clear write the mark
     * (`reports/geo-paid-teacher-tier-20261024/2026-11-01-code-review.md` CR-06).
     *
     * @param  array<string, mixed>|null  $geoipContext
     */
    public function inherit(?int $intentId, ?int $userId, ?array $geoipContext = null, ?string $clientIp = null): ?string
    {
        $own = $this->fromGateway($geoipContext, $clientIp)
            ? null
            : self::code($geoipContext['country_code'] ?? null);

        if ($own !== null) {
            return $own;
        }

        if ($intentId === null || $intentId < 1 || $userId === null || $userId < 1) {
            return null;
        }

        return self::code(
            PaymentIntent::query()
                ->whereKey($intentId)
                ->where('user_id', $userId)
                ->value('country_code')
        );
    }

    /**
     * @param  array<string, mixed>|null  $geoipContext
     */
    private function fromGateway(?array $geoipContext, ?string $clientIp): bool
    {
        if (($geoipContext['gateway_source'] ?? false) === true) {
            return true;
        }

        return app(WebhookSourceGate::class)->isProviderAddress($clientIp);
    }
}
