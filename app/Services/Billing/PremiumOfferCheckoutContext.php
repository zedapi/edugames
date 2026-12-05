<?php

namespace App\Services\Billing;

use App\Models\PremiumOffer;
use App\Models\User;
use Illuminate\Contracts\Session\Session;

/**
 * Whether the buyer in front of us is checking out on a granted offer, and if so which one.
 *
 * The session carries the offer's id and never its code. The code is read from the row at the
 * moment a quote needs it, so it never sits in session data a debug dump or a log could print,
 * and the offer is always re-resolved against the signed-in user: a posted identifier selects
 * which of that buyer's offers is meant and can never reach anybody else's.
 */
class PremiumOfferCheckoutContext
{
    public const SESSION_KEY = 'billing.premium_offer_id';

    /**
     * The rail an offer opens on when the buyer has expressed no preference.
     */
    public const RAIL = PremiumOfferService::RAIL;

    /**
     * Every rail an offer may be paid on (owner, 2026-12-05: buying must have no restrictions).
     * The saved-card rail renews by itself and the international rail charges its own
     * `custom_price` on every renewal — on both, the offer's price is what renews, which is the
     * owner's decision and what the public offer document now states. Paynet is absent because
     * its terminal collects a configured tariff button rather than a quoted amount, so a
     * discounted figure cannot reach it at all.
     */
    public const RAILS = [PremiumOfferService::RAIL, 'click_card', 'lemon_squeezy'];

    private ?PremiumOffer $resolved = null;

    private bool $hasResolved = false;

    public function __construct(private readonly PremiumOfferService $offers) {}

    public function bind(Session $session, PremiumOffer $offer): void
    {
        $session->put(self::SESSION_KEY, (int) $offer->getKey());
        $this->resolved = $offer;
        $this->hasResolved = true;
    }

    public function clear(Session $session): void
    {
        $session->forget(self::SESSION_KEY);
        $this->resolved = null;
        $this->hasResolved = true;
    }

    /**
     * The live offer this checkout is running on, or null. A session pointing at an offer that
     * has lapsed, been revoked or lost its invariants is cleared rather than carried, so the
     * buyer falls back to the list price instead of being refused at submit.
     */
    public function activeOffer(?User $user, ?Session $session): ?PremiumOffer
    {
        if ($this->hasResolved) {
            return $this->resolved;
        }

        $this->hasResolved = true;

        if (! $user instanceof User || $session === null) {
            return $this->resolved = null;
        }

        $offerId = (int) $session->get(self::SESSION_KEY, 0);

        if ($offerId <= 0) {
            return $this->resolved = null;
        }

        $offer = PremiumOffer::query()
            ->with('plan')
            ->whereKey($offerId)
            ->where('user_id', $user->getKey())
            ->first();

        if (! $offer instanceof PremiumOffer || ! $offer->isOpenAt(now()) || ! $this->offers->conflictFree($offer)) {
            $session->forget(self::SESSION_KEY);

            return $this->resolved = null;
        }

        return $this->resolved = $offer;
    }

    public function isActive(?User $user, ?Session $session): bool
    {
        return $this->activeOffer($user, $session) instanceof PremiumOffer;
    }

    /**
     * The code the quote is taken with. Read here and nowhere else, and never returned to a
     * response: {@see \App\Support\Billing\CheckoutQuotePayload::fromQuote()} redacts it.
     */
    public function promoCodeFor(?User $user, ?Session $session): ?string
    {
        $offer = $this->activeOffer($user, $session);

        if (! $offer instanceof PremiumOffer) {
            return null;
        }

        $code = (string) $offer->promoCode?->code;

        return $code === '' ? null : $code;
    }

    public function planCodeFor(?User $user, ?Session $session): ?string
    {
        $code = (string) $this->activeOffer($user, $session)?->plan->code;

        return $code === '' ? null : $code;
    }
}
