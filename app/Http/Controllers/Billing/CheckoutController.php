<?php

namespace App\Http\Controllers\Billing;

use App\Exceptions\LegalArchiveUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\PaymentIntent;
use App\Models\PremiumOffer;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Audit\UserAuditLogService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PremiumOfferCheckoutContext;
use App\Services\Billing\PremiumOfferService;
use App\Services\Legal\ConsentContext;
use App\Services\Legal\ConsentService;
use App\Support\AnalyticsGoals;
use App\Support\Billing\CheckoutPanelData;
use App\Support\Billing\CheckoutQuotePayload;
use App\Support\QueryParam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CheckoutController extends Controller
{
    private const RENEWAL_ACCEPTANCE_VIA = 'checkout_renewal';

    /**
     * The page is retired. This path stays because the sign-in intent, the provider return and
     * every old link point at it, and it hands the buyer to the surface whose dialog holds the
     * panel with the plan already chosen.
     */
    public function index(Request $request, CheckoutService $checkout): RedirectResponse
    {
        $requestedCode = QueryParam::nullable($request, 'plan');
        $requestedPlan = $requestedCode !== null
            ? $checkout->paidPlans()->firstWhere('code', strtolower(trim($requestedCode)))
            : null;
        if ($requestedPlan) {
            $request->session()->put('billing.selected_plan_code', $requestedPlan->code);
        }

        return $this->dialogRedirect($requestedPlan?->code);
    }

    /**
     * The dialog's body, fetched on its first open rather than inlined into every page that
     * carries a pay action: one buyer's quote, proration and CSRF token are computed when the
     * dialog is opened and never baked into a page that may sit open past the session.
     */
    public function panel(
        Request $request,
        CheckoutService $checkout,
        DailyAnalyticsService $analytics,
        CheckoutPanelData $panel,
        PremiumOfferCheckoutContext $offerContext,
    ): Response {
        $analytics->recordUserEvent(DailyAnalyticsService::EVENT_CHECKOUT_VIEWED, $request->user());

        $requestedCode = QueryParam::nullable($request, 'plan');
        $requestedPlan = $requestedCode !== null
            ? $checkout->paidPlans()->firstWhere('code', strtolower(trim($requestedCode)))
            : null;
        if ($requestedPlan) {
            $request->session()->put('billing.selected_plan_code', $requestedPlan->code);
        }

        $planCode = $requestedPlan !== null
            ? (string) $requestedPlan->code
            : (string) $request->session()->get('billing.selected_plan_code');

        if ($requestedPlan !== null) {
            $this->followPlanChoice($request, $offerContext, (string) $requestedPlan->code);
        }

        $view = view('pages.billing.partials.checkout-modal-body', $panel->forUser(
            $request->user(),
            $planCode,
            // The page always passed the remembered rail and the pricing page never did; the
            // dialog is now the only surface, so it carries it.
            (string) $request->session()->get('billing.selected_provider_code'),
        ));

        return response($view)->header('Cache-Control', 'private, no-store, max-age=0');
    }

    /**
     * A buyer who holds an offer may still buy anything else, and naming another plan stands the
     * offer down for good in this session: the discount is what the dialog's own call to action
     * carries, so a buyer who dismissed it or walked away from it pays the list price until the
     * next offer is shown (owner, 2026-12-05). The offer row is untouched — only the binding is.
     */
    private function followPlanChoice(
        Request $request,
        PremiumOfferCheckoutContext $offerContext,
        string $planCode,
    ): void {
        $session = $request->session();
        $bound = $offerContext->activeOffer($request->user(), $session);

        if ($bound instanceof PremiumOffer && (string) $bound->plan->code !== $planCode) {
            $offerContext->clear($session);
        }
    }

    /**
     * The surface that carries the dialog, with it asked to open: the one place every redirect
     * that used to land on the checkout page now points.
     */
    private function dialogRedirect(?string $planCode = null): RedirectResponse
    {
        return redirect()->route('pricing.index', array_filter([
            'locale' => app()->getLocale(),
            'plan' => $planCode,
            'checkout' => 'open',
        ]));
    }

    public function viewed(Request $request, DailyAnalyticsService $analytics): Response
    {
        $analytics->recordUserEvent(DailyAnalyticsService::EVENT_CHECKOUT_VIEWED, $request->user());

        return response()->noContent();
    }

    public function selectPlan(
        Request $request,
        CheckoutService $checkout,
        PremiumOfferCheckoutContext $offerContext,
        PremiumOfferService $offers,
    ): JsonResponse|RedirectResponse {
        $validated = $request->validate([
            'plan_code' => ['required', 'string', 'max:32'],
            'offer' => ['nullable', 'string', 'size:24', 'regex:/^[a-f0-9]+$/'],
        ]);

        $plan = $checkout->paidPlans()->firstWhere('code', strtolower((string) $validated['plan_code']));
        abort_unless($plan, 404);

        // Resolved against the signed-in buyer, never trusted from the body: the identifier
        // only selects which of their own offers is meant, so another buyer's is a 404.
        $offer = isset($validated['offer'])
            ? PremiumOffer::query()
                ->with('plan')
                ->where('public_id', $validated['offer'])
                ->where('user_id', $request->user()->getKey())
                ->first()
            : null;

        if ($offer instanceof PremiumOffer) {
            abort_unless($offers->click($offer), 404);
            abort_unless((string) $offer->plan->code === (string) $plan->code, 404);
            $offerContext->bind($request->session(), $offer);
        } else {
            $offerContext->clear($request->session());
        }

        $request->session()->put('billing.selected_plan_code', $plan->code);

        // The offer's dialog asks for the answer instead of the page: the binding above is the
        // whole point of the round trip, so it runs either way and only the answer differs.
        if ($request->expectsJson()) {
            return response()->json(['plan' => $plan->code]);
        }

        return $this->dialogRedirect($plan->code);
    }

    public function store(
        Request $request,
        CheckoutService $checkout,
        UserAuditLogService $audit,
        ConsentService $consents,
        DailyAnalyticsService $analytics,
    ): JsonResponse|RedirectResponse {
        try {
            return $this->initiate($request, $checkout, $audit, $consents);
        } catch (ValidationException $exception) {
            $analytics->recordCheckoutRejection($request->user(), DailyAnalyticsService::CHECKOUT_STAGE_SUBMIT, $exception);

            throw $exception;
        }
    }

    private function initiate(
        Request $request,
        CheckoutService $checkout,
        UserAuditLogService $audit,
        ConsentService $consents,
    ): JsonResponse|RedirectResponse {
        $providers = array_keys($checkout->providerOptions());
        $validated = $request->validate([
            'plan_code' => ['required', 'string', 'max:32'],
            'payment_method' => ['required', 'string', Rule::in($providers)],
            'promo_code' => ['nullable', 'string', 'min:5', 'max:15', 'regex:/^[A-Za-z0-9_-]+$/'],
            'expected_amount_minor' => ['nullable', 'integer', 'min:0'],
        ]);

        // A rail the provider charges again by itself may not be entered without an
        // explicit acceptance, and an absent field is never one. The local rails are not
        // asked for it, so the input stays optional for them.
        $renewingRail = $checkout->providerRenewsAutomatically((string) $validated['payment_method']);

        if ($renewingRail) {
            $request->validate(
                ['accept_renewal_terms' => ['accepted']],
                ['accept_renewal_terms.accepted' => __('billing.errors.renewal_terms_required')],
            );
        }

        // An offer fixes the plan, the rail and the code. The body's own promo code is
        // dropped rather than refused: the two can never be quoted together, because the
        // quote keeps whichever reduction is larger and drops the other without a word.
        $offerContext = app(PremiumOfferCheckoutContext::class);
        $offerCode = $offerContext->promoCodeFor($request->user(), $request->session());

        if ($offerCode !== null) {
            if (! in_array((string) $validated['payment_method'], PremiumOfferCheckoutContext::RAILS, true)) {
                throw ValidationException::withMessages([
                    'payment_method' => __('premium_offer.checkout_locked'),
                ]);
            }

            $validated['plan_code'] = (string) $offerContext->planCodeFor($request->user(), $request->session());
        }

        $result = $checkout->createIntent(
            $request->user(),
            (string) $validated['plan_code'],
            (string) $validated['payment_method'],
            $offerCode ?? ($validated['promo_code'] ?? null),
            $request->ip(),
            // The amount the order lines showed when pay was pressed. A hold that lapsed in
            // between is refused with a re-quote instead of sending the buyer to a rail that
            // would take the list price against a screen that said otherwise.
            $request->filled('expected_amount_minor') ? (int) $request->integer('expected_amount_minor') : null,
            // The offer's reduction prices the renewals too, so it survives on a rail that
            // charges the same figure again (owner, 2026-12-05).
            $offerCode !== null,
        );

        $intent = $result['intent'];
        $checkoutResult = $result['checkout'] ?? ['type' => 'redirect'];

        if ($offerCode !== null) {
            $offer = $offerContext->activeOffer($request->user(), $request->session());

            if ($offer !== null) {
                app(PremiumOfferService::class)->attachIntent($offer, (int) $intent->getKey());
            }
        }

        // Recorded once the purchase exists, so a refused checkout leaves no acceptance
        // behind: the intent carries the evidence unconditionally, and the shared consent
        // row is still written for an account that holds none.
        if ($renewingRail) {
            $checkout->recordRenewalTermsAcceptance($intent, self::RENEWAL_ACCEPTANCE_VIA, app()->getLocale());

            try {
                $consents->recordAcceptance(
                    $request->user(),
                    ConsentContext::fromRequest($request, self::RENEWAL_ACCEPTANCE_VIA, ['offer']),
                );
            } catch (LegalArchiveUnavailableException) {
                // The refused intent is the state an abandoned redirect already leaves, so the
                // ordering above stands; what may not stand is a 500 on the buyer. The field is
                // already validated above, so the page renders this where it renders that.
                throw ValidationException::withMessages([
                    'accept_renewal_terms' => __('billing.errors.recurring_temporarily_unavailable'),
                ]);
            }
        }

        $request->session()->put('billing.selected_plan_code', $intent->plan?->code);
        $request->session()->put('billing.selected_provider_code', (string) $validated['payment_method']);
        $request->session()->put('billing.intent_public_id', $intent->public_id);
        $audit->recordAction($request->user(), 'billing.checkout.initiated', $request, [
            'entity_type' => 'payment_intent',
            'entity_id' => $intent->getKey(),
            'payment_intent_id' => $intent->public_id,
            'plan_code' => $intent->plan?->code,
            'provider' => (string) $validated['payment_method'],
            'status' => $intent->status,
        ]);

        // Queued above the JSON branch: the dialog is the only pay surface and always posts
        // as JSON, so a goal placed after that branch never runs.
        $completed = ($checkoutResult['type'] ?? null) === 'complete';

        if ($completed) {
            AnalyticsGoals::queueCheckoutPaid((string) $intent->public_id);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'intent' => [
                    'id' => $intent->public_id,
                    'status' => $intent->status,
                ],
                'checkout' => $checkoutResult,
                'redirect_url' => $completed
                    ? route('payments.index', ['locale' => app()->getLocale()])
                    : null,
            ]);
        }

        if ($completed) {
            return redirect()
                ->route('payments.index', ['locale' => app()->getLocale()])
                ->with('success', __('billing.messages.payment_completed'));
        }

        if (($checkoutResult['type'] ?? null) === 'widget') {
            $widgetUrl = $checkoutResult['url'] ?? null;

            return is_string($widgetUrl) && $widgetUrl !== ''
                ? redirect()->away($widgetUrl)
                : $this->dialogRedirect($intent->plan?->code);
        }

        if (is_string($checkoutResult['url'] ?? null) && str_starts_with($checkoutResult['url'], 'http')) {
            return redirect()->away($checkoutResult['url']);
        }

        return $this->dialogRedirect($intent->plan?->code)
            ->with('info', __('billing.messages.payment_created'));
    }

    public function resume(Request $request, CheckoutService $checkout, UserAuditLogService $audit): JsonResponse|RedirectResponse
    {
        $validated = $request->validate([
            'intent' => ['required', 'string', 'max:64'],
        ]);

        $intent = PaymentIntent::query()
            ->with(['plan', 'provider', 'payment'])
            ->where('public_id', $validated['intent'])
            ->where('user_id', $request->user()->getKey())
            ->first();

        if (! $intent instanceof PaymentIntent) {
            throw ValidationException::withMessages([
                'intent' => __('billing.errors.payment_session_expired'),
            ]);
        }

        $checkoutResult = $checkout->resumeCheckout($intent);

        $audit->recordAction($request->user(), 'billing.checkout.resumed', $request, [
            'entity_type' => 'payment_intent',
            'entity_id' => $intent->getKey(),
            'payment_intent_id' => $intent->public_id,
            'plan_code' => $intent->plan?->code,
            'provider' => (string) $intent->provider?->code,
            'status' => $intent->status,
        ]);

        if ($request->expectsJson()) {
            return response()->json(['checkout' => $checkoutResult]);
        }

        return redirect()->away((string) $checkoutResult['url']);
    }

    public function promo(Request $request, CheckoutService $checkout, PremiumOfferCheckoutContext $offerContext): JsonResponse
    {
        if (($offerQuote = $this->offerQuote($request, $checkout, $offerContext)) !== null) {
            return $offerQuote;
        }

        $this->refuseWhileOfferActive($request, $offerContext);

        $validated = $request->validate([
            'plan_code' => ['required', 'string', 'max:32'],
            'payment_method' => ['nullable', 'string', Rule::in(array_keys($checkout->providerOptions()))],
            'promo_code' => ['nullable', 'string', 'min:5', 'max:15', 'regex:/^[A-Za-z0-9_-]+$/'],
        ]);

        $plan = $checkout->paidPlans()->firstWhere('code', strtolower((string) $validated['plan_code']));
        abort_unless($plan, 404);

        // A buyer-facing checkout request, so the campaign applies: this endpoint is what
        // re-prices the order when the selection changes and when a countdown reaches zero,
        // and the amount it answers is the amount the submit is checked against.
        $quote = $checkout->quote($plan, $request->user(), $validated['promo_code'] ?? null, $validated['payment_method'] ?? null, true);

        return response()->json(CheckoutQuotePayload::fromQuote($quote, (string) $plan->code));
    }

    /**
     * Opens this buyer's campaign window and answers with the quote it earns. The window is a
     * durable row, so a second call inside the same local day returns the one they already
     * have rather than extending it; rendering a page never reaches here.
     */
    public function hold(Request $request, CheckoutService $checkout, PremiumOfferCheckoutContext $offerContext): JsonResponse
    {
        if (($offerQuote = $this->offerQuote($request, $checkout, $offerContext)) !== null) {
            return $offerQuote;
        }

        $this->refuseWhileOfferActive($request, $offerContext);

        return $this->quoteAfterWindowWrite($request, $checkout, false);
    }

    /**
     * Re-opens a window that closed, on the buyer pressing the button the lapsed block offers
     * (O-14). A window still running is left alone, so the countdown the buyer watches is the
     * one the server holds.
     */
    public function restartHold(Request $request, CheckoutService $checkout, PremiumOfferCheckoutContext $offerContext): JsonResponse
    {
        if (($offerQuote = $this->offerQuote($request, $checkout, $offerContext)) !== null) {
            return $offerQuote;
        }

        $this->refuseWhileOfferActive($request, $offerContext);

        return $this->quoteAfterWindowWrite($request, $checkout, true);
    }

    /**
     * The re-quote a bound offer answers with. The panel asks this endpoint whenever the buyer
     * changes something, and since 2026-12-05 the rail is one of the things they may change: a
     * refusal here leaves the order with no total and the pay button dead. No campaign window is
     * opened — a campaign and an offer never price one order — and the plan and the code come
     * from the offer, never from the body. Null means no offer is bound and the ordinary path
     * takes over.
     */
    private function offerQuote(
        Request $request,
        CheckoutService $checkout,
        PremiumOfferCheckoutContext $offerContext,
    ): ?JsonResponse {
        $offer = $offerContext->activeOffer($request->user(), $request->session());

        if (! $offer instanceof PremiumOffer) {
            return null;
        }

        $validated = $request->validate([
            'plan_code' => ['required', 'string', 'max:32'],
            'payment_method' => ['nullable', 'string', Rule::in(array_keys($checkout->providerOptions()))],
        ]);

        $rail = (string) ($validated['payment_method'] ?? '');

        // A rail the offer cannot be paid on is refused where it has always been refused, so the
        // buyer reads one message rather than quoting a price the submit would not take.
        if ($rail !== '' && ! in_array($rail, PremiumOfferCheckoutContext::RAILS, true)) {
            return null;
        }

        $plan = $offer->plan;
        $code = $offerContext->promoCodeFor($request->user(), $request->session());
        $quote = $checkout->quote(
            $plan,
            $request->user(),
            $code,
            $rail === '' ? PremiumOfferCheckoutContext::RAIL : $rail,
            false,
            true,
        );

        return response()->json(CheckoutQuotePayload::fromQuote($quote, (string) $plan->code, $code !== null));
    }

    /**
     * A campaign window and an offer cannot both price one order, and a second promo code
     * cannot be stacked on one. Hiding the controls is presentation; this is the refusal.
     */
    private function refuseWhileOfferActive(Request $request, PremiumOfferCheckoutContext $offerContext): void
    {
        if ($offerContext->isActive($request->user(), $request->session())) {
            throw ValidationException::withMessages(['plan_code' => __('premium_offer.checkout_locked')]);
        }
    }

    private function quoteAfterWindowWrite(Request $request, CheckoutService $checkout, bool $restart): JsonResponse
    {
        $validated = $request->validate([
            'plan_code' => ['required', 'string', 'max:32'],
            'payment_method' => ['nullable', 'string', Rule::in(array_keys($checkout->providerOptions()))],
        ]);

        $plan = $checkout->paidPlans()->firstWhere('code', strtolower((string) $validated['plan_code']));
        abort_unless($plan, 404);

        if ($checkout->campaignServes($plan, $validated['payment_method'] ?? null)) {
            $restart
                ? $checkout->campaigns()->restartHold($request->user(), $plan)
                : $checkout->campaigns()->startHold($request->user(), $plan);
        }

        $quote = $checkout->quote($plan, $request->user(), null, $validated['payment_method'] ?? null, true);

        return response()->json(CheckoutQuotePayload::fromQuote($quote, (string) $plan->code));
    }
}
