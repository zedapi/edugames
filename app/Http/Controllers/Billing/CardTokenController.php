<?php

namespace App\Http\Controllers\Billing;

use App\Exceptions\LegalArchiveUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\PaymentMethod;
use App\Models\Subscription;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Audit\UserAuditLogService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PremiumOfferCheckoutContext;
use App\Services\Billing\PremiumOfferService;
use App\Services\Legal\ConsentContext;
use App\Services\Legal\ConsentService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class CardTokenController extends Controller
{
    /**
     * The act that authorises a repeating charge on a saved card: pressing pay on a rail the
     * checkout has disclosed as self-renewing. Recorded per purchase, like the international
     * rail's tick, because the shared consent row holds only the first acceptance of a version.
     */
    private const CARD_RENEWAL_ACCEPTANCE_VIA = 'checkout_card_auto_renew';

    /**
     * Step 1 — send the card to Click and obtain a token. Click texts the user an SMS code.
     */
    public function request(Request $request, CheckoutService $checkout, DailyAnalyticsService $analytics): JsonResponse
    {
        abort_unless($checkout->cardTokenGateway()->recurringEnabledFor($request->user()), 404);

        try {
            return $this->requestToken($request, $checkout);
        } catch (ValidationException $exception) {
            $analytics->recordCheckoutRejection($request->user(), DailyAnalyticsService::CHECKOUT_STAGE_CARD_REQUEST, $exception);

            throw $exception;
        }
    }

    private function requestToken(Request $request, CheckoutService $checkout): JsonResponse
    {

        $validated = $request->validate([
            'card_number' => ['required', 'string', 'regex:/^[0-9 ]{16,23}$/'],
            'expire_date' => ['required', 'string', 'regex:/^[0-9\/]{4,5}$/'],
        ]);

        $method = $checkout->registerCard($request->user(), $validated['card_number'], $validated['expire_date']);

        // The provider texts the code to the number its issuer holds for the card, which any
        // signed-in account may submit; returning that number would answer "whose card is this?"
        // for a stranger's PAN. The client needs only that the code was sent.
        return response()->json([
            'method_id' => $method->getKey(),
            'card_masked' => $method->card_number_masked,
        ]);
    }

    /**
     * Step 2 — confirm the SMS code, charge the first period and enable auto-renew.
     */
    public function verify(
        Request $request,
        CheckoutService $checkout,
        UserAuditLogService $audit,
        ConsentService $consents,
        DailyAnalyticsService $analytics,
    ): JsonResponse {
        abort_unless($checkout->cardTokenGateway()->recurringEnabledFor($request->user()), 404);

        try {
            return $this->verifyAndCharge($request, $checkout, $audit, $consents);
        } catch (ValidationException $exception) {
            $analytics->recordCheckoutRejection($request->user(), DailyAnalyticsService::CHECKOUT_STAGE_CARD_VERIFY, $exception);

            throw $exception;
        }
    }

    private function verifyAndCharge(
        Request $request,
        CheckoutService $checkout,
        UserAuditLogService $audit,
        ConsentService $consents,
    ): JsonResponse {

        // An offer may be paid on this rail since 2026-12-05 (owner): it binds the card and
        // renews by itself, and the owner's decision is that the offer's price is what renews.
        // The plan and the code come from the offer, never from the body.
        $offerContext = app(PremiumOfferCheckoutContext::class);
        $offer = $offerContext->activeOffer($request->user(), $request->session());
        $offerCode = $offerContext->promoCodeFor($request->user(), $request->session());

        $validated = $request->validate([
            'method_id' => ['required', 'integer'],
            'sms_code' => ['required', 'string', 'regex:/^[0-9]{4,8}$/'],
            'plan_code' => ['required', 'string', 'max:32'],
            'promo_code' => ['nullable', 'string', 'min:5', 'max:15', 'regex:/^[A-Za-z0-9_-]+$/'],
            'expected_amount_minor' => ['nullable', 'integer', 'min:0'],
        ]);

        $method = PaymentMethod::query()
            ->where('id', $validated['method_id'])
            ->where('user_id', $request->user()->getKey())
            ->firstOrFail();

        $checkout->verifyCard($method, $validated['sms_code']);

        try {
            $consents->recordAcceptance(
                $request->user(),
                ConsentContext::fromRequest($request, self::CARD_RENEWAL_ACCEPTANCE_VIA, ['offer']),
            );
        } catch (LegalArchiveUnavailableException) {
            throw ValidationException::withMessages([
                'auto_renew' => __('billing.errors.recurring_temporarily_unavailable'),
            ]);
        }

        $result = $checkout->chargeWithToken(
            $request->user(),
            $offer !== null ? (string) $offer->plan->code : $validated['plan_code'],
            $method,
            $offerCode ?? ($validated['promo_code'] ?? null),
            true,
            $request->ip(),
            self::CARD_RENEWAL_ACCEPTANCE_VIA,
            // The amount on the screen the buyer pressed pay on. This rail charges inside the
            // request, so a hold that lapsed between render and click is refused here rather
            // than taken from the card at the list price.
            $request->filled('expected_amount_minor') ? (int) $request->integer('expected_amount_minor') : null,
        );

        $intent = $result['intent'];

        // The offer's own link: it is what settles the offer when the payment lands, and what
        // the frozen renewal amount reads to keep the offer's price on every later charge.
        if ($offer !== null && ! $result['existing']) {
            app(PremiumOfferService::class)->attachIntent($offer, (int) $intent->getKey());
        }

        $request->session()->put('billing.intent_public_id', $intent->public_id);

        if (! $result['existing']) {
            $audit->recordAction($request->user(), 'billing.card_payment.charged', $request, [
                'entity_type' => 'payment_intent',
                'entity_id' => $intent->getKey(),
                'payment_intent_id' => $intent->public_id,
                'plan_code' => $intent->plan?->code,
                'provider' => 'click_card',
                'status' => $result['status'],
                'auto_renew' => true,
            ]);
        }

        return response()->json([
            'status' => $result['status'],
            'redirect_url' => route('payments.return', [
                'locale' => app()->getLocale(),
                'provider' => 'click_card',
                'intent' => $intent->public_id,
            ]),
        ]);
    }

    /**
     * Remove a saved card: disable auto-renew on the locally renewed subscriptions it pays for,
     * soft-delete locally, then best-effort delete the token at Click.
     */
    public function destroy(Request $request, CheckoutService $checkout, UserAuditLogService $audit): RedirectResponse
    {
        // Read by name: the locale prefix shifts positional route-param injection. Scoped to the
        // owner in the query rather than checked after it, so another user's card id answers the
        // same 404 a missing one does and neither is an existence oracle over sequential ids.
        $method = PaymentMethod::query()
            ->where('user_id', $request->user()->getKey())
            ->findOrFail($request->route('card'));

        // A provider-managed row renews at the provider, so clearing its flags here would drop
        // it out of renewingWithProvider() and reopen the ARCH-31 double-purchase refusal.
        Subscription::query()
            ->where('payment_method_id', $method->getKey())
            ->whereNot(fn (Builder $providerManaged) => $providerManaged->providerManaged())
            ->update(['auto_renew' => false, 'payment_method_id' => null]);

        $token = $method->card_token;
        $method->forceFill(['status' => PaymentMethod::STATUS_REMOVED])->save();
        $method->delete();
        $audit->recordAction($request->user(), 'billing.payment_method.deleted', $request, [
            'entity_type' => 'payment_method',
            'entity_id' => $method->getKey(),
            'status' => PaymentMethod::STATUS_REMOVED,
        ]);

        try {
            $providerDeleted = $checkout->cardTokenGateway()->deleteToken($token);
        } catch (\Throwable) {
            $providerDeleted = false;
        }

        if (! $providerDeleted) {
            Log::warning('billing.payment_method.provider_delete_failed', [
                'user_id' => (int) $request->user()->getKey(),
                'payment_method_id' => (int) $method->getKey(),
            ]);
        }

        return back()->with('success', __('billing.cards.removed'));
    }

    /**
     * Turn automatic renewal on or off for one of the user's subscriptions.
     */
    public function toggleAutoRenew(
        Request $request,
        UserAuditLogService $audit,
        ConsentService $consents,
    ): RedirectResponse {
        // Owner-scoped in the query, for the reason `destroy()` gives.
        $subscription = Subscription::query()
            ->where('user_id', $request->user()->getKey())
            ->findOrFail($request->route('subscription'));

        // A provider-managed subscription renews at the provider, so clearing this flag
        // would report "auto-renew off" over a card the provider charges again anyway.
        // Stopping it is the cancel path.
        if ($subscription->isProviderManaged()) {
            return back()->with('error', __('billing.subscription.cancel_required'));
        }

        $enable = $request->boolean('auto_renew');

        if ($enable && ! $subscription->payment_method_id) {
            return back()->with('error', __('billing.cards.no_card'));
        }

        // The invariant the nightly charge depends on: auto-renew on means a card and an amount
        // the buyer agreed to. Without the amount `chargeRenewal()` refuses and clears the flag
        // again, so enabling here would only promise a renewal that cannot happen — and an admin
        // plan change is the path that leaves the card linked with the amount gone.
        if ($enable && (int) $subscription->renewal_amount_minor <= 0) {
            return back()->with('error', __('billing.cards.auto_renew_no_amount'));
        }

        // Resuming scheduled charges is its own authorisation, so it takes the same acceptance the
        // purchase took and refuses on the same missing archive. The shared row is written once per
        // version; the audit entry below is this act's own evidence.
        if ($enable) {
            try {
                $consents->recordAcceptance(
                    $request->user(),
                    ConsentContext::fromRequest($request, self::CARD_RENEWAL_ACCEPTANCE_VIA, ['offer']),
                );
            } catch (LegalArchiveUnavailableException) {
                return back()->with('error', __('billing.errors.recurring_temporarily_unavailable'));
            }
        }

        $subscription->forceFill([
            'auto_renew' => $enable,
            'auto_renew_failures' => 0,
        ])->save();
        $audit->recordAction($request->user(), 'billing.subscription.auto_renew_toggled', $request, [
            'entity_type' => 'subscription',
            'entity_id' => $subscription->getKey(),
            'auto_renew' => $enable,
            'renewal_amount_minor' => (int) $subscription->renewal_amount_minor,
            'renewal_terms_acceptance' => $enable
                ? CheckoutService::renewalTermsAcceptance(self::CARD_RENEWAL_ACCEPTANCE_VIA, app()->getLocale())
                : null,
        ]);

        return back()->with('success', $enable ? __('billing.cards.auto_renew_on') : __('billing.cards.auto_renew_off'));
    }
}
