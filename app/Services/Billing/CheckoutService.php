<?php

namespace App\Services\Billing;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\Billing\AccountClosedException;
use App\Exceptions\Billing\PromoLimitReachedException;
use App\Exceptions\Billing\UpgradeCreditChangedException;
use App\Exceptions\Organizations\SeatConflictException;
use App\Jobs\SendPaymentReceiptEmailJob;
use App\Models\FeatureUsage;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\OrganizationMember;
use App\Models\OrganizationLicenceEntry;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\PlanPriceCampaign;
use App\Models\PlanProviderPrice;
use App\Models\PremiumOffer;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Auth\IpLocationService;
use App\Services\Billing\Providers\ClickCardTokenGateway;
use App\Services\Billing\Providers\ClickPaymentProvider;
use App\Services\Billing\Providers\LemonSqueezyPaymentProvider;
use App\Services\Billing\Providers\LemonSqueezyStores;
use App\Services\Billing\Providers\PaymentProviderContract;
use App\Services\Billing\Providers\PaynetPaymentProvider;
use App\Services\Billing\Webhooks\WebhookSourceGate;
use App\Services\Organizations\LicenceOrder;
use App\Services\Organizations\OrganizationLicenceService;
use App\Support\AuditTrace;
use App\Support\LegalDocuments;
use App\Support\Localization;
use App\Support\Money;
use App\Support\PayloadEncoding;
use App\Support\RequestCountry;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

class CheckoutService
{
    public const DUPLICATE_PURCHASE = 'duplicate_provider_purchase';

    public const QUEUED_PURCHASE = 'queued_behind_provider';

    public const CLOSED_ACCOUNT_CHARGE = 'charged_after_account_closure';

    public const ACTIVATION_WITHHELD = 'activation_withheld';

    public const LICENCE_ACTION_PURCHASE = 'purchase';

    public const LICENCE_ACTION_ADD_SEATS = 'add_seats';

    /**
     * The closed set of personal checkout rails. It is also what the support refund
     * intake reads: a payment taken on one of these was captured through a gateway that
     * can return it, and any other provider code — an administrative grant, an
     * organization bank transfer, a legacy imported record — is outside it.
     */
    public const PROVIDERS = [
        'paynet' => 'Paynet',
        'click' => 'Click',
        'click_card' => 'Click Card',
        'lemon_squeezy' => 'Lemon Squeezy',
    ];

    /**
     * `click_card` is absent on purpose: its renewal is the buyer's own auto-renew choice
     * on this platform's rail, not a charge the provider repeats by itself.
     */
    private const RENEWING_PROVIDERS = ['lemon_squeezy'];

    /**
     * Click answers `Prepare` with the amount in whole soum and the binding check compares the
     * exact minor figure, so an intent carrying tiyin can never match its own callback: the
     * payment is refused with `-5` and the buyer's upgrade fails with no money moved. Every
     * money line of such a rail's quote is floored to a whole soum, so the total is whole by
     * construction and the figure the page shows is the figure the rail can carry.
     */
    private const WHOLE_UNIT_PROVIDERS = ['click', 'click_card'];

    private const PERSONAL_ONLY_PROVIDERS = ['paynet'];

    public const RESUMABLE_PROVIDERS = ['click', 'paynet'];

    private const SIBLING_BOOKABLE_PROVIDERS = ['click', 'click_card', 'paynet'];

    /**
     * The rails a card issued outside Uzbekistan can be charged on. They lead the order a
     * visitor resolved elsewhere is offered; membership of the list itself stays in
     * `payments.providers_order`, so a rail added there is demoted, never dropped.
     */
    private const INTERNATIONAL_PROVIDERS = [LemonSqueezyPaymentProvider::CODE];

    private const LOCAL_COUNTRY = 'UZ';

    private const CLICK_INSUFFICIENT_FUNDS = -5017;

    private const CARD_CHARGE_RECONCILE_AFTER_MINUTES = 2;

    private const CARD_CHARGE_NOT_FOUND_AFTER_MINUTES = PaymentIntent::UNSENT_RENEWAL_AFTER_MINUTES;

    private const UNSENT_RECONCILE_MAX_ATTEMPTS = 288;

    private const CARD_CHARGE_STALE_AFTER_HOURS = 48;

    private const CHARGE_IN_FLIGHT_HOURS = 24;

    /**
     * Longer than the provider call it spans (30s read plus 10s connect), so the lock cannot
     * expire while a token request is still in flight and let a second submission through.
     */
    private const CARD_REGISTER_LOCK_SECONDS = 60;

    private const CARD_REGISTER_LOCK_WAIT_SECONDS = 3;

    private const CARD_CHARGE_LOCK_SECONDS = 120;

    private const CARD_CHARGE_LOCK_WAIT_SECONDS = 3;

    private const CARD_REPEAT_PURCHASE_WINDOW_MINUTES = 10;

    /**
     * Per-request memo of each user's current access-granting subscription, so proration
     * lookups on the checkout page (once per plan) do not re-query for every plan card.
     *
     * @var array<int, \App\Models\Subscription|null>
     */
    private array $activeSubscriptionCache = [];

    /**
     * Per-request memo of the paid-period read behind the proration credit, keyed by
     * subscription, so the checkout page does not re-query the ledger for every plan card.
     *
     * @var array<int, array{payment_id:int|null, amount_minor:int}>
     */
    private array $paidPeriodAmountCache = [];

    /**
     * Per-request memo of the per-plan provider markup, so a checkout page that quotes
     * every plan for one rail does not re-query the delta row for each card.
     *
     * @var array<string, int>
     */
    private array $providerMarkupCache = [];

    /**
     * @var array<string, array{amount_minor:int, currency:string, store_key:string, absolute:bool}>
     */
    private array $resolvedPriceCache = [];

    /**
     * Per-request memo of the fail-closed availability read, so rendering the checkout
     * page does not re-query `payment_providers` once per rail per caller.
     *
     * @var array<string, bool>
     */
    private array $providerAvailabilityCache = [];

    /**
     * Per-instance memo of the purchase country this request resolves to, so the three
     * callers of the rail order do not repeat the lookup while rendering one page.
     */
    private ?string $requestCountryCache = null;

    /**
     * Per-request memo of the resolved provider row, so one webhook delivery that reads
     * the same rail three to five times issues one write-capable lookup, not five.
     *
     * @var array<string, PaymentProvider>
     */
    private array $providerRowCache = [];

    public function __construct(
        private readonly DailyAnalyticsService $analytics,
        private readonly IpLocationService $locations,
        private readonly \App\Services\Billing\Providers\ClickCardTokenGateway $cardTokenGateway,
        private readonly PaymentFailedMailService $failureMail,
        private readonly PaymentEventRecorder $events,
        private readonly PlanPriceCampaignService $campaigns,
        private readonly PaynetTariffService $paynetTariffs,
    ) {}

    public function campaigns(): PlanPriceCampaignService
    {
        return $this->campaigns;
    }

    public function paynetTariffs(): PaynetTariffService
    {
        return $this->paynetTariffs;
    }

    public function cardTokenGateway(): \App\Services\Billing\Providers\ClickCardTokenGateway
    {
        return $this->cardTokenGateway;
    }

    public function paidPlans(): Collection
    {
        return Cache::remember(Plan::PAID_PLANS_CACHE_KEY, 300, fn () => Plan::query()
            ->where('is_active', true)
            ->where('is_public', true)
            // Team plans are priced per seat through OrganizationQuoteService and are
            // never purchasable through the personal checkout.
            ->where('is_team', false)
            ->where('price_minor', '>', 0)
            ->with('features')
            ->orderBy('sort_order')
            ->orderBy('price_minor')
            ->get());
    }

    public function defaultPlan(?string $code = null): ?Plan
    {
        $plans = $this->paidPlans();
        $requested = strtolower(trim((string) $code));

        return $plans->firstWhere('code', $requested)
            ?: $plans->firstWhere('code', (string) config('edugames.payments.defaults.plan_code', 'vip'))
            ?: $plans->first(fn (Plan $plan): bool => (int) $plan->duration_months === 3)
            ?: $plans->first();
    }

    public function providerOptions(): array
    {
        return collect($this->orderedByCountry($this->availableProviderCodes()))
            ->mapWithKeys(fn (string $code): array => [
                $code => [
                    'code' => $code,
                    'name' => self::PROVIDERS[$code],
                    'title' => __('billing.providers.'.$code.'.title'),
                    'description' => __('billing.providers.'.$code.'.description'),
                    'hint' => __('billing.providers.'.$code.'.hint'),
                    'renews' => $this->providerRenewsAutomatically($code),
                    'logo' => match ($code) {
                        'paynet' => 'images/payments/paynet.svg',
                        'click' => 'images/payments/click.svg',
                        'click_card' => 'images/payments/uzcard-humo.webp',
                        'lemon_squeezy' => 'images/payments/lemon-squeezy.png',
                        default => null,
                    },
                ],
            ])
            ->all();
    }

    /**
     * The personal checkout panel's own wording. Every other surface reading a rail's name —
     * the receipt, the admin tables, the payment note, the team and seat purchases — stays on
     * `providers.*.title`, which this never touches.
     *
     * @return array<string, array<string, mixed>>
     */
    public function checkoutProviderOptions(): array
    {
        return collect($this->providerOptions())
            ->map(fn (array $provider, string $code): array => array_merge($provider, [
                'title' => $this->providerCopy($code, 'checkout_title', 'title'),
                'description' => $this->providerCopy($code, 'checkout_description', 'description'),
                'caption' => $this->providerCopy($code, 'checkout_caption'),
            ]))
            ->all();
    }

    private function providerCopy(string $code, string $key, ?string $fallbackKey = null): string
    {
        $translationKey = 'billing.providers.'.$code.'.'.$key;
        $value = __($translationKey);

        if (is_string($value) && $value !== $translationKey) {
            return $value;
        }

        if ($fallbackKey === null) {
            return '';
        }

        $fallback = __('billing.providers.'.$code.'.'.$fallbackKey);

        return is_string($fallback) && $fallback !== 'billing.providers.'.$code.'.'.$fallbackKey
            ? $fallback
            : '';
    }

    /**
     * The rails a purchase without a renewal acceptance may enter.
     *
     * @return array<string, array<string, mixed>>
     */
    public function oneTimeProviderOptions(): array
    {
        return array_filter(
            $this->providerOptions(),
            fn (array $option): bool => $option['renews'] !== true,
        );
    }

    /**
     * The rails a school may pay on, for a licence and for added seats alike. Paynet's
     * terminal knows only the personal tariffs, so it is not one of them; an order already
     * begun there is still settled.
     *
     * @return array<string, array<string, mixed>>
     */
    public function licenceProviderOptions(): array
    {
        return array_diff_key($this->oneTimeProviderOptions(), array_flip(self::PERSONAL_ONLY_PROVIDERS));
    }

    public function defaultLicenceProvider(): string
    {
        $codes = array_keys($this->licenceProviderOptions());
        $default = $this->defaultProvider();

        return in_array($default, $codes, true) ? $default : (string) ($codes[0] ?? '');
    }

    public function providerRenewsAutomatically(?string $providerCode): bool
    {
        return in_array(strtolower(trim((string) $providerCode)), self::RENEWING_PROVIDERS, true);
    }

    /**
     * The acceptance that let a self-renewing rail be entered, recorded on the purchase it
     * belongs to. The shared consent row holds only the first acceptance of a version, so
     * an account that already accepted the offer would otherwise leave this act no
     * evidence at all; here every purchase carries its own.
     */
    public function recordRenewalTermsAcceptance(PaymentIntent $intent, string $acceptedVia, string $locale): void
    {
        $intent->forceFill([
            'metadata' => array_merge($intent->metadata ?: [], [
                'renewal_terms_acceptance' => self::renewalTermsAcceptance($acceptedVia, $locale),
            ]),
        ])->save();
    }

    /**
     * One shape for that evidence, wherever it is stored: the hosted rail writes it onto the intent
     * after the redirect is prepared, the saved-card rail folds it into the intent it is about to
     * charge, and the auto-renew toggle carries it in its audit entry.
     *
     * @return array<string, mixed>
     */
    public static function renewalTermsAcceptance(string $acceptedVia, string $locale): array
    {
        return [
            'documents' => LegalDocuments::consentVersions(['offer']),
            'accepted_via' => $acceptedVia,
            'locale' => $locale,
            'accepted_at' => now()->toIso8601String(),
        ];
    }

    /**
     * The rail the personal checkout page arrives with, and the only default the country moves. A
     * named rail still wins — the submitted value, or the session's last choice — and only an
     * absent one follows the country: the head of the country-ordered list that the submit would
     * not refuse, so the page cannot arrive on the one rail this buyer is about to be denied
     * (`reports/checkout-rail-selection-20261112/2026-11-12-security.md` SEC-02). Every other
     * entry point keeps `defaultProvider()` and its configured order.
     *
     * `$country` is the pricing page's already-resolved visitor country when that page asks the
     * same question without a live request IP (facts builder / hash cases). Checkout leaves it
     * null and reads the request through `prefersInternationalRail()`.
     */
    public function checkoutDefaultProvider(?User $user = null, ?string $provider = null, ?string $country = null): string
    {
        $requested = $this->normalizeProvider((string) $provider);

        if ($requested !== '' || ! $this->prefersInternationalRail($country)) {
            return $this->defaultProvider($requested);
        }

        foreach ($this->orderedByCountry($this->availableProviderCodes(), $country) as $code) {
            if (! $this->renewingRailRefused($user, $code)) {
                return $code;
            }
        }

        return $this->defaultProvider();
    }

    public function defaultProvider(?string $provider = null): string
    {
        $available = $this->availableProviderCodes();
        $provider = $this->normalizeProvider($provider ?: (string) config('edugames.payments.defaults.provider', 'paynet'));

        if (in_array($provider, $available, true)) {
            return $provider;
        }

        return $available[0] ?? 'click';
    }

    /**
     * A named rail is never swapped for whichever one is available: only an absent code
     * resolves to the default rail, and an unknown or inactive one is refused.
     */
    private function resolveRequestedProvider(string $providerCode): string
    {
        $requested = $this->normalizeProvider($providerCode);
        $resolved = $this->defaultProvider($requested);

        if (($requested !== '' && $requested !== $resolved)
            || ! in_array($resolved, $this->availableProviderCodes(), true)) {
            throw ValidationException::withMessages([
                'payment_method' => __('billing.errors.provider_not_configured'),
            ]);
        }

        return $resolved;
    }

    /**
     * @param  Collection<int, Plan>  $plans
     * @param  array<int, string>  $providerCodes
     * @return array<string, array<string, int>>
     */
    public function providerMarkupsByPlan(Collection $plans, array $providerCodes): array
    {
        $providerCodes = collect($providerCodes)
            ->map(fn (string $code): string => $this->normalizeProvider($code))
            ->unique()
            ->values()
            ->all();
        $planIds = $plans
            ->map(fn (Plan $plan): int => (int) $plan->getKey())
            ->filter(fn (int $planId): bool => $planId > 0)
            ->values()
            ->all();

        $rows = $planIds === [] || $providerCodes === []
            ? collect()
            : PlanProviderPrice::query()
                ->whereIn('plan_id', $planIds)
                ->whereIn('provider_code', $providerCodes)
                ->get()
                ->keyBy(fn (PlanProviderPrice $price): string => ((int) $price->plan_id).':'.$price->provider_code);

        $map = [];

        foreach ($plans as $plan) {
            $planId = (int) $plan->getKey();

            foreach ($providerCodes as $providerCode) {
                $cacheKey = $planId.':'.$providerCode;
                $row = $rows->get($cacheKey);
                $markupMinor = $row === null ? 0 : max(0, (int) $row->markup_minor);
                $this->providerMarkupCache[$cacheKey] = $markupMinor;
                $map[(string) $plan->code][$providerCode] = $markupMinor;
            }
        }

        return $map;
    }

    /**
     * The resolved amount, currency and store of every rail for every plan on one page, for
     * a client that must render a per-rail total instead of assembling `price_minor` plus a
     * delta under one global currency label.
     *
     * @param  Collection<int, Plan>  $plans
     * @param  array<int, string>  $providerCodes
     * @return array<string, array<string, array{amount_minor:int, currency:string, store_key:string, absolute:bool}>>
     */
    public function resolvedRailPricesByPlan(Collection $plans, array $providerCodes): array
    {
        $providerCodes = collect($providerCodes)
            ->map(fn (string $code): string => $this->normalizeProvider($code))
            ->unique()
            ->values()
            ->all();
        $this->primeResolvedPrices($plans, $providerCodes);
        $map = [];

        foreach ($plans as $plan) {
            foreach ($providerCodes as $providerCode) {
                $map[(string) $plan->code][$providerCode] = $this->resolvedPrice($plan, $providerCode);
            }
        }

        return $map;
    }

    /**
     * One query for every plan and rail a page shows, so the resolver below answers from
     * memory instead of reading `plan_provider_prices` once per pair.
     *
     * @param  Collection<int, Plan>  $plans
     * @param  array<int, string>  $providerCodes
     */
    public function primeResolvedPrices(Collection $plans, array $providerCodes): void
    {
        $planIds = $plans
            ->map(fn (Plan $plan): int => (int) $plan->getKey())
            ->filter(fn (int $planId): bool => $planId > 0)
            ->values()
            ->all();

        if ($planIds === [] || $providerCodes === []) {
            return;
        }

        $rows = PlanProviderPrice::query()
            ->whereIn('plan_id', $planIds)
            ->whereIn('provider_code', $providerCodes)
            ->get()
            ->keyBy(fn (PlanProviderPrice $price): string => ((int) $price->plan_id).':'.$price->provider_code);

        foreach ($plans as $plan) {
            foreach ($providerCodes as $providerCode) {
                $key = ((int) $plan->getKey()).':'.$providerCode;
                $this->resolvedPriceCache[$key] = $this->resolveFromRow($plan, $providerCode, $rows->get($key));
            }
        }
    }

    /**
     * What one rail charges for one plan: the provider row's absolute price when it carries
     * both an amount and a currency, and `plans.price_minor` plus the row's delta otherwise.
     * A row carrying exactly one half of the pair is **not** an absolute price here — the
     * rail that owns it refuses its own checkout rather than quoting the domestic amount on
     * an international card, and this method stays total so the pricing page still renders.
     *
     * @return array{amount_minor:int, currency:string, store_key:string, absolute:bool}
     */
    public function resolvedPrice(Plan $plan, string $providerCode): array
    {
        $providerCode = $this->normalizeProvider($providerCode);
        $cacheKey = ((int) $plan->getKey()).':'.$providerCode;

        if (array_key_exists($cacheKey, $this->resolvedPriceCache)) {
            return $this->resolvedPriceCache[$cacheKey];
        }

        return $this->resolvedPriceCache[$cacheKey] = $this->resolveFromRow(
            $plan,
            $providerCode,
            PlanProviderPrice::forPlan((int) $plan->getKey(), $providerCode),
        );
    }

    /**
     * @return array{amount_minor:int, currency:string, store_key:string, absolute:bool}
     */
    private function resolveFromRow(Plan $plan, string $providerCode, ?PlanProviderPrice $row): array
    {
        $currency = strtoupper(trim((string) $row?->currency));
        // A raw insert reaches past the model's refusal, so the reader applies the same
        // rule: a non-soum price is honoured only on the rail whose adapter asserts the
        // store's currency, and anywhere else it reads as no absolute price at all.
        $foreignAllowed = in_array($providerCode, PlanProviderPrice::FOREIGN_CURRENCY_PROVIDERS, true);
        $absolute = $row?->price_minor !== null
            && (int) $row->price_minor > 0
            && in_array($currency, PlanProviderPrice::CURRENCIES, true)
            && ($currency === 'UZS' || $foreignAllowed);

        if ($absolute) {
            return [
                'amount_minor' => (int) $row->price_minor,
                'currency' => $currency,
                'store_key' => trim((string) $row->store_key) ?: PlanProviderPrice::DEFAULT_STORE_KEY,
                'absolute' => true,
            ];
        }

        // The row is already in hand, so the delta is read from it rather than through
        // `providerMarkupAmountMinor()`, which would query the same row again per rail.
        $markupMinor = $row === null ? 0 : max(0, (int) $row->markup_minor);
        $this->providerMarkupCache[((int) $plan->getKey()).':'.$providerCode] = $markupMinor;

        return [
            'amount_minor' => (int) $plan->price_minor + $markupMinor,
            'currency' => strtoupper(trim((string) ($plan->currency ?: 'UZS'))),
            'store_key' => trim((string) $row?->store_key) ?: PlanProviderPrice::DEFAULT_STORE_KEY,
            'absolute' => false,
        ];
    }

    /**
     * `$campaignApplies` is never inferred here. Only a buyer-facing checkout request passes
     * `true`: the webhook, scheduler, renewal and plan-change callers quote the list price, so
     * a frozen recurring amount can never depend on who happened to call (R-B.5).
     */
    /**
     * `$promoRecurs` marks a code whose reduction is meant to price every renewal, not only the
     * opening charge: the premium offer, and nothing else. A self-renewing rail charges the same
     * figure again on each cycle, so an ordinary one-time code is still dropped there.
     */
    public function quote(Plan $plan, User $user, ?string $promoCode, ?string $providerCode = null, bool $campaignApplies = false, bool $promoRecurs = false): array
    {
        $requestedProvider = $this->normalizeProvider((string) $providerCode);
        $providerCode = $requestedProvider !== '' ? $requestedProvider : $this->defaultProvider();
        $resolved = $this->resolvedPrice($plan, $providerCode);
        $unitMinor = $this->quoteUnitMinor($providerCode);
        $baseAmountMinor = $this->toQuoteUnit($resolved['absolute'] ? $resolved['amount_minor'] : (int) $plan->price_minor, $unitMinor);
        $providerMarkupMinor = $this->toQuoteUnit($resolved['absolute'] ? 0 : $this->providerMarkupAmountMinor($plan, $providerCode), $unitMinor);
        $amountBeforeMinor = $baseAmountMinor + $providerMarkupMinor;
        $discountAmountMinor = 0;
        $promo = null;
        $normalizedCode = PromoCode::normalizeCode((string) $promoCode);

        // A self-renewing rail charges custom_price on every renewal, so a one-time promo
        // discount or proration credit applied only to the first charge would silently
        // reduce every future renewal below the disclosed recurring price.
        $chargesFixedRecurringPrice = $this->providerRenewsAutomatically($providerCode) && ! $promoRecurs;

        if ($normalizedCode !== '' && ! $chargesFixedRecurringPrice) {
            $promo = $this->resolvePromo($normalizedCode, $plan, $user);
            $discountAmountMinor = $this->toQuoteUnit($this->discountAmountMinor($promo, $amountBeforeMinor), $unitMinor);
        }

        // Off the base price, before the rail's markup: that is what makes the international
        // rail show its own fee over the restored amount. An absolute provider price is left
        // alone — it is a figure in the store's own currency, and a soum reduction is not
        // comparable to it.
        $campaign = $campaignApplies && ! $resolved['absolute']
            ? $this->campaigns->chargeableCampaignFor($plan, $user, $providerCode)
            : null;
        $campaignDiscountMinor = $campaign === null ? 0 : $this->toQuoteUnit((int) $campaign->amount_minor, $unitMinor);

        // One of the two, never both, each measured against the un-reduced amount. A tie goes
        // to the campaign, which costs the buyer no code. The loser is dropped here, so
        // `intentMetadata()` carries no promo and no redemption row is ever reserved for it.
        $promoCandidate = $promo;
        $promoCandidateMinor = $discountAmountMinor;

        if ($campaignDiscountMinor > 0 && $campaignDiscountMinor >= $discountAmountMinor) {
            $promo = null;
            $discountAmountMinor = 0;
        } elseif ($campaignDiscountMinor > 0) {
            $campaign = null;
            $campaignDiscountMinor = 0;
        }

        $proration = $this->prorationCredit($user, $plan);
        // Clamped against the list amount the promo was taken off, never against the campaign
        // price: an upgrade made inside a hold must not forfeit credit it already paid for.
        $carriesNoCredit = $this->providerRenewsAutomatically($providerCode);
        $prorationCreditMinor = $carriesNoCredit
            ? 0
            : $this->toQuoteUnit(max(0, min($amountBeforeMinor - $discountAmountMinor, (int) $proration['credit_minor'])), $unitMinor);

        // A campaign may never bring a purchase to zero (§5): a zero total is confirmed paid with
        // a synthetic id and hands out a free subscription. The credit alone cannot reach zero —
        // it is bounded by the cheaper plan's price — and a full promo is the buyer's own grant,
        // so the campaign is the term that goes, and the code it beat comes back with it.
        if ($campaignDiscountMinor > 0
            && $amountBeforeMinor - $campaignDiscountMinor - $discountAmountMinor - $prorationCreditMinor <= 0) {
            Log::error('billing.campaign.would_zero_the_order', [
                'plan_id' => (int) $plan->getKey(),
                'campaign_id' => (int) $campaign->getKey(),
                'amount_before_minor' => $amountBeforeMinor,
                'campaign_discount_minor' => $campaignDiscountMinor,
                'proration_credit_minor' => $prorationCreditMinor,
            ]);

            $campaign = null;
            $campaignDiscountMinor = 0;
            $promo = $promoCandidate;
            $discountAmountMinor = $promoCandidateMinor;
            $prorationCreditMinor = $carriesNoCredit
                ? 0
                : $this->toQuoteUnit(max(0, min($amountBeforeMinor - $discountAmountMinor, (int) $proration['credit_minor'])), $unitMinor);
        }

        $amountAfterMinor = max(0, $amountBeforeMinor - $campaignDiscountMinor - $discountAmountMinor - $prorationCreditMinor);
        $campaignHold = $campaign === null ? null : $this->campaigns->liveHoldFor($user, $campaign);

        return [
            'amount_before_minor' => $amountBeforeMinor,
            'base_amount_minor' => $baseAmountMinor,
            'provider_markup_amount_minor' => $providerMarkupMinor,
            'campaign_discount_minor' => $campaignDiscountMinor,
            'discount_amount_minor' => $discountAmountMinor,
            'proration_credit_minor' => $prorationCreditMinor,
            'proration_basis_payment_id' => $prorationCreditMinor > 0 ? ($proration['basis_payment_id'] ?? null) : null,
            'amount_after_minor' => $amountAfterMinor,
            'amount_before' => $this->quoteAmount($amountBeforeMinor),
            'base_amount' => $this->quoteAmount($baseAmountMinor),
            'provider_markup_amount' => $this->quoteAmount($providerMarkupMinor),
            'campaign_discount' => $this->quoteAmount($campaignDiscountMinor),
            'discount_amount' => $this->quoteAmount($discountAmountMinor),
            'proration_credit' => $this->quoteAmount($prorationCreditMinor),
            'amount_after' => $this->quoteAmount($amountAfterMinor),
            'promo' => $promo,
            'promo_code' => $promo?->code,
            'campaign' => $campaign,
            'campaign_id' => $campaign?->getKey(),
            // Floored, so the pill can never claim a bigger reduction than the buyer gets.
            'campaign_percent' => $campaignDiscountMinor > 0 && $amountBeforeMinor > 0
                ? intdiv($campaignDiscountMinor * 100, $amountBeforeMinor)
                : 0,
            'campaign_price_minor' => $amountBeforeMinor - $campaignDiscountMinor,
            'campaign_hold_expires_at' => $campaignHold?->expires_at?->toIso8601String(),
            // Why there is no reduction, when there is none: a closed window, or a rail that
            // never takes one. Only the first is told to the buyer.
            'campaign_lapsed' => $campaignApplies
                && ! $resolved['absolute']
                && $campaignDiscountMinor === 0
                && $this->campaigns->holdLapsedFor($user, $plan, $providerCode),
            'provider_code' => $providerCode,
            'currency' => $resolved['currency'],
            'store_key' => $resolved['store_key'],
            'change_type' => (string) $proration['change_type'],
            'previous_plan_id' => $proration['previous_plan_id'],
        ];
    }

    /**
     * Classify the requested plan against the user's current active subscription and,
     * for upgrades, compute the unused (prorated) value of the current plan in minor units.
     *
     * @return array{credit_minor:int, change_type:string, previous_plan_id:int|null, basis_payment_id?:int|null}
     */
    public function prorationCredit(User $user, Plan $newPlan): array
    {
        // G5: a teacher the school already pays for must not be able to buy a second,
        // personal plan. The checkout UI hides the CTA; this blocks the request path.
        if ($this->holdsOrganizationSeat($user)) {
            return ['credit_minor' => 0, 'change_type' => 'blocked', 'previous_plan_id' => null];
        }

        $active = $this->currentActiveSubscription($user);

        if (! $active || ! $active->plan) {
            return ['credit_minor' => 0, 'change_type' => 'new', 'previous_plan_id' => null];
        }

        $previousPlanId = (int) $active->plan_id;

        if ($previousPlanId === (int) $newPlan->id) {
            return ['credit_minor' => 0, 'change_type' => 'renewal', 'previous_plan_id' => $previousPlanId];
        }

        $currentPriceMinor = (int) $active->plan->price_minor;

        // Only upgrades (strictly more expensive plans) earn a proration credit. A downgrade
        // pays no credit AND switches the plan immediately with the old remaining days stacked
        // onto the new end — the buyer trades the pricier tier's remainder for extra time on
        // the cheaper one. Whether the swap should instead defer to period end is the open
        // owner decision docs/ai/owner-decisions.md O-25; until it lands, this comment
        // describes what activateSubscription() actually does.
        if ((int) $newPlan->price_minor <= $currentPriceMinor) {
            return ['credit_minor' => 0, 'change_type' => 'downgrade', 'previous_plan_id' => $previousPlanId];
        }

        if ($currentPriceMinor <= 0 && $active->plan->code !== FreeSubscriptionService::PLAN_CODE) {
            return ['credit_minor' => 0, 'change_type' => 'upgrade_uncredited', 'previous_plan_id' => $previousPlanId];
        }

        $unusedValueMinor = $this->unusedPeriodValueMinor($active, $currentPriceMinor);

        // A period worth nothing (the free month, a period spent to its last second) has no
        // remainder to carry, so the purchase starts a fresh period exactly as a first one does.
        if ($unusedValueMinor <= 0) {
            return ['credit_minor' => 0, 'change_type' => 'new', 'previous_plan_id' => $previousPlanId];
        }

        // O-63: only money the buyer paid converts into a discount. The remainder of a granted,
        // gifted, imported or zero-priced period is not forfeited either — it stacks onto the new
        // plan the way a downgrade's remainder does, which is why this is not reported as an upgrade.
        // ARCH-08: a local purchase never closes a provider-managed row, so its charge stays
        // refundable in full at the provider; a credit on top would pay the same money back twice.
        $basis = $active->isProviderManaged() ? null : $this->paidPeriodBasis($active);
        $paidMinor = $basis['amount_minor'] ?? 0;

        if ($paidMinor <= 0) {
            return ['credit_minor' => 0, 'change_type' => 'upgrade_uncredited', 'previous_plan_id' => $previousPlanId];
        }

        // Two currencies exist on this platform and tiyin may never be subtracted from
        // cents: a credit is computed only between amounts of the same currency, and a
        // mismatch pays none rather than a figure in the wrong unit.
        if (! $this->sameCurrencyPeriod($active, $newPlan)) {
            return ['credit_minor' => 0, 'change_type' => 'upgrade_uncredited', 'previous_plan_id' => $previousPlanId];
        }

        // The credit is the unused share of what the buyer paid for the period, never of the list
        // price: a promo first charge or a price raised after purchase must not earn a credit above
        // the money that actually landed (O-139).
        return [
            'credit_minor' => $this->unusedPeriodValueMinor($active, min($currentPriceMinor, $paidMinor)),
            'change_type' => 'upgrade',
            'previous_plan_id' => $previousPlanId,
            'basis_payment_id' => $basis['payment_id'] ?? null,
        ];
    }

    /**
     * The currency the running period was paid in, against the currency the new plan's own
     * list price carries. `subscriptions.price_currency` is the authority; a row the
     * back-fill never reached reads as soum, which is what every pre-change row was.
     */
    private function sameCurrencyPeriod(Subscription $active, Plan $newPlan): bool
    {
        $paidCurrency = strtoupper(trim((string) $active->price_currency)) ?: 'UZS';
        $planCurrency = strtoupper(trim((string) ($newPlan->currency ?: 'UZS')));

        return $paidCurrency === $planCurrency;
    }

    /**
     * What the buyer paid for the current period, owned by the `payments` ledger rather than by
     * `subscriptions.source`, which no writer updates when a reused row is later paid for (O-63).
     * Renewals charge the same row, so it is the payment settled last — never the row's running
     * total — and a credited upgrade's net charge plus the credit it carried, since that credit was
     * money paid for the period too. A gift is synthetic, and a free, imported, unpaid or refunded
     * period carries no usable entry: each reads as zero (O-139).
     *
     * @return array{payment_id:int|null, amount_minor:int}
     */
    private function paidPeriodBasis(Subscription $subscription): array
    {
        return $this->paidPeriodAmountCache[(int) $subscription->getKey()] ??= (function () use ($subscription): array {
            $basis = $this->upgradeBasis($subscription);

            return $basis instanceof Payment
                ? [
                    'payment_id' => (int) $basis->getKey(),
                    'amount_minor' => max(0, $basis->retainedAmountMinor() + (int) data_get($basis->intent?->metadata, 'proration_credit_minor', 0)),
                ]
                : ['payment_id' => null, 'amount_minor' => 0];
        })();
    }

    private function upgradeBasis(Subscription $subscription, bool $lock = false): ?Payment
    {
        $query = Payment::query()
            ->with('intent:id,metadata')
            ->where('subscription_id', $subscription->getKey())
            ->whereNull('organization_subscription_id')
            ->whereIn('status', [PaymentStatus::Paid->value, PaymentStatus::Refunded->value])
            ->orderByDesc('paid_at')
            ->orderByDesc('id');

        if ($lock) {
            $query->getQuery()->lockForUpdate();
        }

        $latest = $query->first();

        if (! $latest instanceof Payment
            || $latest->is_synthetic
            || $latest->status !== PaymentStatus::Paid
            || RefundRules::hasOpenClaim((int) $latest->getKey(), $lock)) {
            return null;
        }

        return $latest;
    }

    private function upgradeCreditStands(PaymentIntent $intent, bool $lock = false): bool
    {
        if ((int) data_get($intent->metadata, 'proration_credit_minor', 0) <= 0) {
            return true;
        }

        $basisId = (int) data_get($intent->metadata, 'proration_basis_payment_id');

        if ($basisId <= 0) {
            return false;
        }

        $query = Subscription::query()
            ->where('user_id', $intent->user_id)
            ->whereNull('organization_subscription_id')
            ->whereNot(fn (Builder $providerManaged) => $providerManaged->providerManaged())
            ->grantingAt(now())
            ->outranksFreeAt(now())
            ->orderByDesc('ends_at')
            ->orderByDesc('id');

        if ($lock) {
            $query->getQuery()->lockForUpdate();
        }

        $row = $query->first();

        return $row instanceof Subscription && (int) $this->upgradeBasis($row, $lock)?->getKey() === $basisId;
    }

    public function refusesUpgradeCredit(PaymentIntent $intent): bool
    {
        return ! data_get($intent->metadata, 'charge_pending') && ! $this->upgradeCreditStands($intent);
    }

    private function upgradeCreditRefusal(PaymentIntent $intent): ValidationException
    {
        $this->activeSubscriptionCache = [];
        $this->paidPeriodAmountCache = [];
        $quote = $this->quote(Plan::query()->findOrFail((int) $intent->plan_id), $intent->user, null, (string) $intent->provider?->code);

        return ValidationException::withMessages([
            'amount' => __('billing.errors.amount_changed', [
                'amount' => Money::nonBreaking(Money::formatLocalized((int) $quote['amount_after_minor'], (string) $quote['currency'])),
            ]),
        ]);
    }

    /**
     * The amount the buyer was shown, against the amount the server has just quoted. An absent
     * expectation is not a match: a caller that names none is one this platform does not render
     * a price for, and those pass through unchecked by design (the admin grant, the scheduler).
     *
     * @param  array<string, mixed>  $quote
     */
    private function assertQuotedAmountMatches(array $quote, ?int $expectedAmountMinor): void
    {
        if ($expectedAmountMinor === null || $expectedAmountMinor === (int) $quote['amount_after_minor']) {
            return;
        }

        throw ValidationException::withMessages([
            'amount' => __('billing.errors.amount_changed', [
                'amount' => Money::nonBreaking(Money::formatLocalized((int) $quote['amount_after_minor'], (string) ($quote['currency'] ?? 'UZS'))),
            ]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $quote
     */
    private function assertPersonalPurchaseAllowed(array $quote): void
    {
        if (($quote['change_type'] ?? null) !== 'blocked') {
            return;
        }

        throw ValidationException::withMessages([
            'plan_code' => __('organization.errors.personal_purchase_blocked'),
        ]);
    }

    /**
     * ARCH-31: an upgrade on a provider-managed subscription is cancel-then-new-checkout.
     * Buying while the provider still holds a renewing subscription would charge the card
     * twice — once here, once on the provider's own cycle — and would race a renewal that
     * `prorationCredit()` has already credited as unused time.
     */
    private function assertNoProviderManagedSubscription(User $user): void
    {
        if (! $this->renewingProviderSubscription((int) $user->getKey()) instanceof Subscription) {
            return;
        }

        throw ValidationException::withMessages([
            'plan_code' => __('billing.errors.provider_subscription_active', ['link' => __('billing.history_title')]),
        ]);
    }

    private function renewingProviderSubscription(int $userId): ?Subscription
    {
        return Subscription::query()
            ->renewingWithProvider()
            ->where('user_id', $userId)
            ->whereIn('status', SubscriptionStatus::accessGrantingValues())
            ->latest('id')
            ->first();
    }

    public function refusesBesideProviderRenewal(PaymentIntent $intent): bool
    {
        return $intent->organization_subscription_id === null
            && ! data_get($intent->metadata, 'renewal_origin')
            && ! data_get($intent->metadata, 'charge_pending')
            && ! data_get($intent->metadata, 'charge_attempted_at')
            && $this->renewingProviderSubscription((int) $intent->user_id) instanceof Subscription;
    }

    public function refusesPaynetPayer(User $user): bool
    {
        return $this->renewingProviderSubscription((int) $user->getKey()) instanceof Subscription
            && ! PaymentIntent::query()
                ->where('user_id', $user->getKey())
                ->whereNotNull('organization_subscription_id')
                ->where('status', 'pending')
                ->whereHas('provider', fn (Builder $provider) => $provider->where('code', 'paynet'))
                ->exists();
    }

    /**
     * The renewing rail credits nothing and starts a provider-owned period, so a local
     * paid period with value left would be forfeited: it must run out first.
     */
    private function assertNoUnusedLocalPeriodOnRenewingRail(User $user, string $providerCode): void
    {
        if (! $this->renewingRailRefused($user, $providerCode)) {
            return;
        }

        throw ValidationException::withMessages([
            'payment_method' => __('billing.errors.local_period_unused'),
        ]);
    }

    /**
     * The condition behind that refusal, read by the refusal itself and by the rail the checkout
     * page pre-selects, so the page cannot offer a rail the submit then denies.
     */
    private function renewingRailRefused(?User $user, string $providerCode): bool
    {
        if ($user === null || ! $this->providerRenewsAutomatically($providerCode)) {
            return false;
        }

        $active = $this->currentActiveSubscription($user);

        if (! $active || ! $active->plan || $active->isProviderManaged()) {
            return false;
        }

        return $this->unusedPeriodValueMinor($active, (int) $active->plan->price_minor) > 0;
    }

    public function holdsOrganizationSeat(User $user): bool
    {
        return OrganizationMember::query()
            ->where('held_seat_user_id', $user->getKey())
            ->exists();
    }

    private function currentActiveSubscription(User $user): ?Subscription
    {
        $userId = (int) $user->getKey();

        if (array_key_exists($userId, $this->activeSubscriptionCache)) {
            return $this->activeSubscriptionCache[$userId];
        }

        return $this->activeSubscriptionCache[$userId] = Subscription::query()
            ->with('plan:id,code,price_minor,duration_months')
            ->where('user_id', $userId)
            // G2: the school's unused licence value must never be credited against a
            // teacher's personal upgrade.
            ->whereNull('organization_subscription_id')
            ->grantingAt(now())
            ->outranksFreeAt(now())
            ->orderByDesc('ends_at')
            ->orderByDesc('id')
            ->first();
    }

    private function unusedPeriodValueMinor(Subscription $subscription, int $priceMinor): int
    {
        $start = $subscription->current_period_starts_at ?: $subscription->starts_at;
        $end = $subscription->current_period_ends_at ?: $subscription->ends_at;

        if ($priceMinor <= 0 || ! $start || ! $end) {
            return 0;
        }

        // Pinned to the clock hour: a credit measured from the exact instant moves by a minor
        // unit every few seconds, so the amount rendered and the amount quoted at submit differ
        // and `assertQuotedAmountMatches()` refuses every upgrade.
        $totalSeconds = $end->getTimestamp() - $start->getTimestamp();
        $remainingSeconds = $end->getTimestamp() - now()->startOfHour()->getTimestamp();

        if ($totalSeconds <= 0 || $remainingSeconds <= 0) {
            return 0;
        }

        $ratio = min(1.0, $remainingSeconds / $totalSeconds);

        return max(0, min($priceMinor, (int) round($priceMinor * $ratio)));
    }

    public function createIntent(User $user, string $planCode, string $providerCode, ?string $promoCode, ?string $ipAddress = null, ?int $expectedAmountMinor = null, bool $promoRecurs = false): array
    {
        $plan = $this->paidPlans()->firstWhere('code', strtolower(trim($planCode)));
        if (! $plan) {
            throw ValidationException::withMessages([
                'plan_code' => __('billing.errors.plan_not_found'),
            ]);
        }

        $providerCode = $this->resolveRequestedProvider($providerCode);

        $quote = $this->quote($plan, $user, $promoCode, $providerCode, true, $promoRecurs);
        $this->assertPersonalPurchaseAllowed($quote);
        $this->assertQuotedAmountMatches($quote, $expectedAmountMinor);
        $this->assertNoProviderManagedSubscription($user);
        $this->assertNoUnusedLocalPeriodOnRenewingRail($user, $providerCode);
        $provider = $this->provider($providerCode);
        $intentPublicId = $this->uniquePublicId(PaymentIntent::class);
        $paymentPublicId = $this->uniquePublicId(Payment::class);
        $this->analytics->recordUserEvent(
            DailyAnalyticsService::EVENT_CHECKOUT_START,
            $user,
            $providerCode.':'.$plan->code,
        );

        $intent = DB::transaction(function () use ($user, $plan, $provider, $providerCode, $quote, $intentPublicId, $paymentPublicId, $ipAddress): PaymentIntent {
            $metadata = $this->intentMetadata($plan, $providerCode, $quote, $intentPublicId);
            $metadata['payment_public_id'] = $paymentPublicId;
            $geoContext = $this->paymentGeoContext($ipAddress);

            $intent = PaymentIntent::query()->create([
                'public_id' => $intentPublicId,
                'user_id' => $user->getKey(),
                'plan_id' => $plan->getKey(),
                'provider_id' => $provider->getKey(),
                'amount_minor' => (int) $quote['amount_after_minor'],
                'currency' => (string) $quote['currency'],
                'status' => 'pending',
                'metadata' => $metadata,
                'expires_at' => now()->addMinutes((int) config('edugames.payments.pending_ttl_minutes', 60)),
                'confirmed_at' => null,
                'client_ip' => $geoContext['client_ip'],
                'geoip_context' => $geoContext['geoip_context'],
                'country_code' => $geoContext['country_code'],
            ]);

            Payment::query()->create([
                'public_id' => $paymentPublicId,
                'user_id' => $user->getKey(),
                'plan_id' => $plan->getKey(),
                'payment_intent_id' => $intent->getKey(),
                'provider_id' => $provider->getKey(),
                'amount_minor' => (int) $quote['amount_after_minor'],
                'currency' => (string) $quote['currency'],
                'status' => 'pending',
                'note' => $this->paymentNote($providerCode, $quote),
                'client_ip' => $geoContext['client_ip'],
                'geoip_context' => $geoContext['geoip_context'],
                'country_code' => $geoContext['country_code'],
            ]);

            return $intent;
        });

        if ((int) ($quote['campaign_discount_minor'] ?? 0) > 0) {
            $this->expireOtherPendingCampaignIntents($user, $intent);
        }

        if ((int) $quote['amount_after_minor'] <= 0) {
            try {
                $this->confirmPaid($intent, 'promo-'.$intent->public_id, []);
            } catch (PromoLimitReachedException $exception) {
                // A parallel request already consumed the promo's remaining uses.
                // Void this zero-cost intent so no free subscription is granted.
                $intent->forceFill(['status' => 'failed'])->save();
                $intent->payment?->forceFill(['status' => 'failed'])->save();

                throw ValidationException::withMessages([
                    'promo_code' => __('billing.errors.'.($exception->reason === 'promo_user_limit' ? 'promo_user_limit' : 'promo_limit')),
                ]);
            } catch (UpgradeCreditChangedException) {
                $intent->forceFill(['status' => 'failed'])->save();
                $intent->payment?->forceFill(['status' => 'failed'])->save();

                throw $this->upgradeCreditRefusal($intent);
            }

            return [
                'intent' => $intent->fresh(['payment', 'plan', 'provider']),
                'checkout' => ['type' => 'complete'],
            ];
        }

        try {
            $checkout = $this->providerCheckout($intent->fresh(['plan', 'provider']), $providerCode);
        } catch (\Throwable $exception) {
            $intent->forceFill(['status' => 'failed'])->save();
            $this->markPaymentFailed($intent->payment, ['note' => __('billing.errors.provider_not_configured')]);
            $this->analytics->recordUserEvent(
                DailyAnalyticsService::EVENT_PAYMENT_FAILED,
                $user,
                $providerCode.':'.$plan->code,
            );

            throw ValidationException::withMessages([
                'payment_method' => $exception instanceof ValidationException
                    ? $exception->errors()['payment_method'][0] ?? __('billing.errors.provider_not_configured')
                    : __('billing.errors.provider_not_configured'),
            ]);
        }

        // Re-read before merging: providerCheckout() persists the provider
        // binding webhooks are matched against, and merging into this instance's
        // stale metadata would replay it away.
        $intent = $intent->fresh(['payment', 'plan', 'provider']) ?? $intent;

        $intent->forceFill([
            'metadata' => array_merge($intent->metadata ?: [], [
                'checkout' => [
                    'type' => $checkout['type'] ?? 'redirect',
                    'provider' => $providerCode,
                ],
            ]),
        ])->save();

        return [
            'intent' => $intent->fresh(['payment', 'plan', 'provider']),
            'checkout' => $checkout,
        ];
    }

    /**
     * Register a card with Click and obtain a token. Click sends the user an SMS code which must
     * be confirmed via verifyCard() before the token can be charged. The raw PAN is never stored.
     */
    public function registerCard(User $user, string $cardNumber, string $expireDate): PaymentMethod
    {
        if (! $this->cardTokenGateway->recurringEnabledFor($user)) {
            throw ValidationException::withMessages(['card_number' => __('billing.errors.recurring_unavailable')]);
        }

        $digits = (string) preg_replace('/\D/', '', $cardNumber);
        $expireDigits = (string) preg_replace('/\D/', '', $expireDate);
        $expiry = $this->cardExpiry($expireDigits);

        if (strlen($digits) !== 16) {
            throw ValidationException::withMessages(['card_number' => __('billing.card.invalid_number')]);
        }

        if (strlen($expireDigits) !== 4 || ! $expiry) {
            throw ValidationException::withMessages(['expire_date' => __('billing.card.invalid_expiry')]);
        }

        if ($expiry->lt(now())) {
            throw ValidationException::withMessages(['expire_date' => __('billing.card.expired')]);
        }

        // Click's card-token merchant account is an Uzcard/Humo one (owner, 2026-09-19), so any other
        // scheme is refused here rather than sent to the provider to come back as the generic
        // "card details were not accepted", which tells the buyer nothing they can act on. It also
        // keeps a PAN this rail can never charge from leaving the server at all.
        $scheme = $this->detectCardType($digits);

        if ($scheme !== 'uzcard' && $scheme !== 'humo') {
            throw ValidationException::withMessages(['card_number' => __('billing.errors.card_scheme_unsupported')]);
        }

        $masked = $this->maskCard($digits);

        // The ceiling is read from stored rows and the provider texts the code before any row is
        // written, so two parallel submissions both pass it and both text a stranger. The lock
        // spans the count, the provider call and the insert for one account.
        try {
            return Cache::lock('billing.card-register:'.$user->getKey(), self::CARD_REGISTER_LOCK_SECONDS)
                ->block(
                    self::CARD_REGISTER_LOCK_WAIT_SECONDS,
                    fn (): PaymentMethod => $this->registerCardWithinCeiling($user, $digits, $expireDigits, $expiry, $masked),
                );
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'card_number' => __('billing.errors.card_registration_in_progress'),
            ]);
        }
    }

    /**
     * Runs under the per-account registration lock: the distinct-card ceiling is counted, the
     * provider is asked for a token, and the row carrying the mask is written.
     */
    private function registerCardWithinCeiling(
        User $user,
        string $digits,
        string $expireDigits,
        \Illuminate\Support\Carbon $expiry,
        string $masked,
    ): PaymentMethod {
        // The provider texts the code to whoever holds the card, not to the account submitting it, so
        // an unbounded rail texts strangers. The count excludes this mask, so re-adding a known card
        // is never refused, and reads trashed rows, so removing a card does not clear the tally.
        $alreadySent = PaymentMethod::withTrashed()
            ->where('user_id', $user->getKey())
            ->where('provider', 'click_card')
            ->whereNotNull('card_number_masked')
            ->where('card_number_masked', '!=', $masked)
            ->distinct()
            ->count('card_number_masked');

        if ($alreadySent >= (int) config('edugames.payments.click.recurring_card_limit', 8)) {
            Log::warning('billing.card_token.distinct_card_limit', [
                'user_id' => (int) $user->getKey(),
                'distinct' => $alreadySent,
            ]);

            throw ValidationException::withMessages(['card_number' => __('billing.errors.card_limit_reached')]);
        }

        app(CardRequestCeiling::class)->claim($digits, (int) $user->getKey());

        $result = $this->cardTokenGateway->requestToken($digits, $expireDigits);

        if (! $result['ok'] || ! $result['card_token']) {
            Log::warning('billing.card_token.request_refused', [
                'user_id' => (int) $user->getKey(),
                'error_code' => (int) $result['error_code'],
            ]);

            throw ValidationException::withMessages(['card_number' => __('billing.errors.card_request_failed')]);
        }

        // The returned phone is the only evidence Click sent the SMS code, so an absent one is a
        // refusal: the verify step could never succeed and no pending card may be left behind.
        $phoneMasked = $this->maskPhone($result['phone_number']);

        if ($phoneMasked === null) {
            // `error_code` only: this is the one path that has just handled a raw PAN, and the
            // provider's free text is unbounded and may echo what it was sent.
            Log::warning('billing.card_token.sms_destination_missing', [
                'user_id' => (int) $user->getKey(),
                'error_code' => (int) $result['error_code'],
            ]);

            // Click has already issued the token this refusal discards, and no local row will
            // carry it, so nothing else could ever delete it.
            $this->discardCardToken((string) $result['card_token'], (int) $user->getKey());

            // A wrong-but-future expiry passes the local check above and is the cause the owner
            // reported, so the refusal names that field rather than the card number, which is
            // the one the buyer usually typed correctly.
            throw ValidationException::withMessages(['expire_date' => __('billing.errors.card_sms_unavailable')]);
        }

        return PaymentMethod::query()->create([
            'user_id' => $user->getKey(),
            'provider_id' => $this->resolveProviderRow('click_card')->getKey(),
            'provider' => 'click_card',
            'card_token' => $result['card_token'],
            'card_number_masked' => $masked,
            'card_type' => $this->detectCardType($digits),
            'phone_masked' => $phoneMasked,
            'status' => PaymentMethod::STATUS_PENDING,
            'expires_at' => $expiry,
        ]);
    }

    /**
     * Best-effort removal of a token at Click. Failure is logged and never raised: the caller is
     * either refusing a registration or sweeping an abandoned one, and neither may turn a provider
     * outage into an error the buyer sees.
     */
    private function discardCardToken(string $token, int $userId, ?int $paymentMethodId = null): void
    {
        if ($token === '') {
            return;
        }

        try {
            $deleted = $this->cardTokenGateway->deleteToken($token);
        } catch (\Throwable) {
            $deleted = false;
        }

        if (! $deleted) {
            Log::warning('billing.payment_method.provider_delete_failed', array_filter([
                'user_id' => $userId,
                'payment_method_id' => $paymentMethodId,
            ], fn ($value) => $value !== null));
        }
    }

    /**
     * Cards whose SMS step was abandoned. A `pending_verification` row appears on no page the owner
     * can reach — the history list shows active cards only — so without this sweep an encrypted
     * token nobody asked to keep would sit in the table and at Click for good.
     */
    public function sweepUnverifiedCards(int $olderThanMinutes): int
    {
        $cutoff = now()->subMinutes(max(1, $olderThanMinutes));
        $swept = 0;

        PaymentMethod::query()
            ->where('provider', 'click_card')
            ->where('status', PaymentMethod::STATUS_PENDING)
            ->where('created_at', '<=', $cutoff)
            ->orderBy('id')
            ->chunkById(200, function ($methods) use (&$swept): void {
                foreach ($methods as $method) {
                    $token = (string) $method->card_token;
                    $method->forceFill(['status' => PaymentMethod::STATUS_REMOVED])->save();
                    $method->delete();
                    $this->discardCardToken($token, (int) $method->user_id, (int) $method->getKey());
                    $swept++;
                }
            });

        return $swept;
    }

    public function verifyCard(PaymentMethod $method, string $smsCode): PaymentMethod
    {
        if ($method->status === PaymentMethod::STATUS_ACTIVE) {
            return $method;
        }

        $result = $this->cardTokenGateway->verifyToken($method->card_token, $smsCode);

        if (! $result['ok']) {
            throw ValidationException::withMessages(['sms_code' => __('billing.errors.card_verify_failed')]);
        }

        $attributes = [
            'status' => PaymentMethod::STATUS_ACTIVE,
            'verified_at' => now(),
        ];

        // The provider's own mask carries the BIN, so it outranks the locally typed digits.
        $verified = (string) preg_replace('/\D/', '', (string) ($result['card_number'] ?? ''));

        if (strlen($verified) >= 10) {
            $attributes['card_number_masked'] = $this->maskCard($verified);
            $attributes['card_type'] = $this->detectCardType($verified);
        }

        $method->forceFill($attributes)->save();
        $this->retireDuplicateCards($method);

        return $method;
    }

    private function retireDuplicateCards(PaymentMethod $method): void
    {
        PaymentMethod::query()
            ->where('user_id', $method->user_id)
            ->where('provider', 'click_card')
            ->where('status', PaymentMethod::STATUS_ACTIVE)
            ->where('card_number_masked', $method->card_number_masked)
            ->where(fn ($expiry) => $method->expires_at
                ? $expiry->whereDate('expires_at', $method->expires_at)
                : $expiry->whereNull('expires_at'))
            ->whereKeyNot($method->getKey())
            ->get()
            ->each(function (PaymentMethod $duplicate) use ($method): void {
                Subscription::query()
                    ->where('payment_method_id', $duplicate->getKey())
                    ->update(['payment_method_id' => $method->getKey()]);

                $token = (string) $duplicate->card_token;
                $duplicate->forceFill(['status' => PaymentMethod::STATUS_REMOVED])->save();
                $duplicate->delete();
                $this->discardCardToken($token, (int) $duplicate->user_id, (int) $duplicate->getKey());

                Log::info('billing.payment_method.duplicate_retired', [
                    'user_id' => (int) $duplicate->user_id,
                    'payment_method_id' => (int) $duplicate->getKey(),
                    'replaced_by' => (int) $method->getKey(),
                ]);
            });
    }

    /**
     * Charge a verified saved card for the selected plan and (optionally) enable auto-renew.
     *
     * @return array{intent: PaymentIntent, status: string, existing: bool}
     */
    public function chargeWithToken(User $user, string $planCode, PaymentMethod $method, ?string $promoCode, bool $autoRenew, ?string $ipAddress = null, ?string $renewalAcceptedVia = null, ?int $expectedAmountMinor = null): array
    {
        $plan = $this->paidPlans()->firstWhere('code', strtolower(trim($planCode)));
        if (! $plan) {
            throw ValidationException::withMessages(['plan_code' => __('billing.errors.plan_not_found')]);
        }

        if ((int) $method->user_id !== (int) $user->getKey() || ! $method->isChargeable()) {
            throw ValidationException::withMessages(['payment_method' => __('billing.errors.card_not_active')]);
        }

        // The pair is the guard, not the default: an absent `$renewalAcceptedVia` would otherwise
        // resolve to the branch that writes no evidence, and a caller enabling auto-renew without it
        // would charge a recurring card with no record of the act (retro-06).
        if ($autoRenew && ($renewalAcceptedVia === null || trim($renewalAcceptedVia) === '')) {
            throw new InvalidArgumentException(
                'A saved-card purchase that enables auto-renew must name the act that accepted it.'
            );
        }

        // Written into the intent the charge is about to be sent against, in the transaction that
        // creates it. The shared consent row is a no-op for an account that already holds the offer
        // version, so on this rail the intent is the only evidence of the act, and it has to exist
        // before the money moves.
        $acceptance = $autoRenew
            ? ['renewal_terms_acceptance' => self::renewalTermsAcceptance($renewalAcceptedVia, app()->getLocale())]
            : [];

        try {
            return Cache::lock('billing.card-charge:'.$user->getKey(), self::CARD_CHARGE_LOCK_SECONDS)
                ->block(
                    self::CARD_CHARGE_LOCK_WAIT_SECONDS,
                    fn (): array => $this->chargeWithTokenOnce($user, $plan, $method, $promoCode, $autoRenew, $ipAddress, $acceptance, $expectedAmountMinor),
                );
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'payment_method' => __('billing.errors.card_payment_in_progress'),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $acceptance
     * @return array{intent: PaymentIntent, status: string, existing: bool}
     */
    private function chargeWithTokenOnce(User $user, Plan $plan, PaymentMethod $method, ?string $promoCode, bool $autoRenew, ?string $ipAddress, array $acceptance, ?int $expectedAmountMinor): array
    {
        $existing = $this->unfinishedOrJustPaidCardOrder($user, $plan);

        if ($existing instanceof PaymentIntent) {
            return ['intent' => $existing, 'status' => $existing->status === 'paid' ? 'paid' : 'pending', 'existing' => true];
        }

        $quote = $this->quote($plan, $user, $promoCode, 'click_card', true);
        $this->assertPersonalPurchaseAllowed($quote);
        // This rail charges inside the same request, so the screen the buyer pressed pay on is
        // the only place the amount was ever shown. A hold that lapsed between render and click
        // must refuse the charge, not take the list price against a screen that said otherwise.
        $this->assertQuotedAmountMatches($quote, $expectedAmountMinor);
        $this->assertNoProviderManagedSubscription($user);
        try {
            $intent = $this->createTokenIntent($user, $plan, $quote, $method, $autoRenew, $ipAddress, $acceptance);
        } catch (PromoLimitReachedException $exception) {
            throw ValidationException::withMessages([
                'promo_code' => __('billing.errors.'.($exception->reason === 'promo_user_limit' ? 'promo_user_limit' : 'promo_limit')),
            ]);
        }
        if ((int) ($quote['campaign_discount_minor'] ?? 0) > 0) {
            $this->expireOtherPendingCampaignIntents($user, $intent);
        }

        $this->analytics->recordUserEvent(DailyAnalyticsService::EVENT_CHECKOUT_START, $user, 'click_card:'.$plan->code);

        // Fully discounted → no card charge needed.
        if ((int) $quote['amount_after_minor'] <= 0) {
            $this->confirmTokenIntent($intent, 'promo-'.$intent->public_id, [], false);
            $this->linkAutoRenew($intent, $method, $autoRenew);

            return $this->cardOrderResult($intent, 'paid');
        }

        if (! $this->upgradeCreditStands($intent)) {
            $this->failTokenCharge($intent);

            throw $this->upgradeCreditRefusal($intent);
        }

        $cardToken = $method->card_token;
        $intent->forceFill([
            'metadata' => array_merge((array) $intent->metadata, ['charge_attempted_at' => now()->toIso8601String()]),
            'expires_at' => now()->addHours(self::CARD_CHARGE_STALE_AFTER_HOURS + 24),
        ])->save();
        $charge = $this->cardTokenGateway->payByToken($cardToken, (int) $quote['amount_after_minor'], $intent->public_id);

        if ($charge['outcome'] === ClickCardTokenGateway::OUTCOME_FAILED) {
            $this->logRefusedCharge($intent, $charge);
            $this->failTokenCharge($intent);

            return $this->paidCardOrderOrRefuse($intent, $charge);
        }

        try {
            if ($charge['outcome'] === ClickCardTokenGateway::OUTCOME_PENDING) {
                return $this->holdPendingCharge($intent, $charge)
                    ? $this->cardOrderResult($intent, 'pending')
                    : $this->paidCardOrderOrRefuse($intent, $charge);
            }

            $this->settleTokenCharge($intent, (string) $charge['payment_id'], $this->safeCardChargePayload($charge));
        } catch (\Throwable $exception) {
            if (! PaymentIntent::query()->whereKey($intent->getKey())->chargeUnsettled()->exists()) {
                throw $exception;
            }

            report($exception);

            return $this->cardOrderResult($intent, 'pending');
        }

        return $this->cardOrderResult($intent, 'paid');
    }

    /**
     * @return array{intent: PaymentIntent, status: string, existing: bool}
     */
    private function cardOrderResult(PaymentIntent $intent, string $status): array
    {
        return ['intent' => $intent->fresh(['payment', 'plan', 'provider']) ?? $intent, 'status' => $status, 'existing' => false];
    }

    /**
     * @param  array<string, mixed>  $charge
     * @return array{intent: PaymentIntent, status: string, existing: bool}
     */
    private function paidCardOrderOrRefuse(PaymentIntent $intent, array $charge): array
    {
        $result = $this->cardOrderResult($intent, 'paid');

        if ($result['intent']->status !== 'paid') {
            throw ValidationException::withMessages(['payment_method' => __($this->cardChargeRefusalMessageKey($charge))]);
        }

        return $result;
    }

    private function unfinishedOrJustPaidCardOrder(User $user, Plan $plan): ?PaymentIntent
    {
        return PaymentIntent::query()
            ->with(['payment', 'plan', 'provider'])
            ->where('user_id', $user->getKey())
            ->where('plan_id', $plan->getKey())
            ->where('provider_id', $this->resolveProviderRow('click_card')->getKey())
            ->whereNull('metadata->renewal_origin')
            ->where(fn (Builder $known) => $known
                ->where(fn (Builder $unsettled) => $unsettled->chargeUnsettled())
                ->orWhere(fn (Builder $paid) => $paid->where('status', 'paid')
                    ->where('confirmed_at', '>=', now()->subMinutes(self::CARD_REPEAT_PURCHASE_WINDOW_MINUTES))
                    ->whereHas('payment', fn (Builder $payment) => $payment->where('status', PaymentStatus::Paid->value))))
            ->latest('id')
            ->first();
    }

    /**
     * Auto-charge a saved card for a subscription that is due to renew (called by the scheduler).
     */
    public function chargeRenewal(Subscription $subscription): bool
    {
        if (! $subscription->auto_renew || ! $subscription->payment_method_id || ! $subscription->plan_id) {
            return false;
        }

        // Take the (subscription, billing period) claim atomically BEFORE any external
        // charge: parallel workers and repeated command runs must serialize here so a
        // card can never be charged twice for the same period.
        $subscription = $this->claimRenewal($subscription);
        if (! $subscription instanceof Subscription) {
            return false;
        }

        $method = PaymentMethod::query()->find($subscription->payment_method_id);
        $plan = $subscription->plan ?: Plan::query()->find($subscription->plan_id);
        $user = $subscription->user ?: User::query()->find($subscription->user_id);

        if ($method && (int) $method->user_id !== (int) $subscription->user_id) {
            // Ownership invariant: never charge a card that does not belong to the
            // subscription owner, however the linkage became stale.
            Log::error('billing.renewal.payment_method_owner_mismatch', [
                'subscription_id' => $subscription->getKey(),
                'payment_method_id' => $method->getKey(),
            ]);
            $this->events->record(
                PaymentEvent::RENEWAL_PAYMENT_METHOD_OWNER_MISMATCH,
                PaymentEvent::SEVERITY_ERROR,
                subscription: $subscription,
                context: ['payment_method_id' => $method->getKey()],
            );
            $method = null;
        }

        if (! $method || ! $method->isChargeable() || ! $plan || ! $user) {
            $subscription->forceFill([
                'auto_renew' => false,
                'auto_renew_last_attempt_at' => now(),
                'renewal_claimed_period' => null,
                'renewal_claimed_at' => null,
            ])->save();

            return false;
        }

        // The only amount this rail may take is the one fixed when the subscription opened, or
        // re-fixed when its plan last changed. With none recorded there is nothing the buyer ever
        // agreed to, so the charge refuses rather than falling through to the current plan price —
        // the permissive sibling of an absent value (retro-06). Auto-renew is cleared with it so the
        // sweep does not retry the same unanswerable period every night.
        if ((int) $subscription->renewal_amount_minor <= 0) {
            Log::error('billing.renewal.frozen_amount_missing', [
                'subscription_id' => $subscription->getKey(),
                'plan_id' => $plan->getKey(),
            ]);
            $this->events->record(
                PaymentEvent::RENEWAL_FROZEN_AMOUNT_MISSING,
                PaymentEvent::SEVERITY_ERROR,
                subscription: $subscription,
                context: ['plan_id' => $plan->getKey()],
            );

            $subscription->forceFill([
                'auto_renew' => false,
                'auto_renew_last_attempt_at' => now(),
                'renewal_claimed_period' => null,
                'renewal_claimed_at' => null,
            ])->save();

            return false;
        }

        $renewalPeriod = (string) $subscription->renewal_claimed_period;
        $quote = $this->renewalQuote($subscription, $plan, $user);
        $intent = $this->createTokenIntent($user, $plan, $quote, $method, true, null, [
            'renewal_subscription_id' => $subscription->getKey(),
            'renewal_period' => $renewalPeriod,
            'renewal_origin' => true,
        ]);
        $charge = $this->cardTokenGateway->payByToken($method->card_token, (int) $quote['amount_after_minor'], $intent->public_id);

        if ($charge['outcome'] === ClickCardTokenGateway::OUTCOME_FAILED) {
            $this->logRefusedCharge($intent, $charge);
            $this->failTokenCharge($intent);

            return $intent->status === 'paid';
        }

        if ($charge['outcome'] === ClickCardTokenGateway::OUTCOME_PENDING) {
            if (! $this->holdPendingCharge($intent, $charge)) {
                return $intent->status === 'paid';
            }
            $subscription->forceFill(['auto_renew_last_attempt_at' => now()])->save();

            return false;
        }

        $this->settleTokenCharge($intent, (string) $charge['payment_id'], $this->safeCardChargePayload($charge));

        return true;
    }

    /**
     * Resolves card charges whose outcome was unknown when they were sent.
     *
     * @return array{paid:int, failed:int, pending:int}
     */
    public function reconcilePendingCardCharges(?\Carbon\CarbonInterface $now = null): array
    {
        $counts = ['paid' => 0, 'failed' => 0, 'pending' => 0];

        if (! $this->cardTokenGateway->isConfigured()) {
            return $counts;
        }

        $reference = $now ? \Carbon\CarbonImmutable::instance($now) : now()->toImmutable();

        $reconcile = function ($intents) use ($reference, &$counts): void {
            foreach ($intents as $intent) {
                match ($this->reconcileCardCharge($intent, $reference)) {
                    'paid' => $counts['paid']++,
                    'failed' => $counts['failed']++,
                    'pending' => $counts['pending']++,
                    default => null,
                };
            }
        };

        PaymentIntent::query()
            ->where('provider_id', $this->resolveProviderRow('click_card')->getKey())
            ->where('metadata->charge_pending', true)
            ->where('status', '!=', 'cancelled')
            ->chunkById(100, $reconcile);

        foreach ([$this->unsentRenewalIntents($reference), PaymentIntent::query()->unansweredCardPurchase()] as $unanswered) {
            $unanswered
                ->where(fn (Builder $asking) => $asking->whereNull('metadata->reconcile_attempts')
                    ->orWhere('metadata->reconcile_attempts', '<', self::UNSENT_RECONCILE_MAX_ATTEMPTS))
                ->chunkById(100, $reconcile);
        }

        return $counts;
    }

    public function heldCardOrder(Payment $payment): ?PaymentIntent
    {
        $intent = $payment->intent;

        return $intent instanceof PaymentIntent
            && $payment->status !== PaymentStatus::Paid
            && ($this->isHeldRenewal($intent) || $this->isHeldPurchase($intent))
                ? $intent
                : null;
    }

    private function isHeldPurchase(PaymentIntent $intent): bool
    {
        if (! in_array($intent->status, ['pending', 'expired'], true)
            || data_get($intent->metadata, 'renewal_origin')
            || ! data_get($intent->metadata, 'charge_attempted_at')) {
            return false;
        }

        return data_get($intent->metadata, 'charge_pending')
            ? $this->chargeIsStale($intent)
            : PaymentIntent::query()->overdueCardPurchase(now())->whereKey($intent->getKey())->exists();
    }

    public function isHeldRenewal(PaymentIntent $intent): bool
    {
        if (! in_array($intent->status, ['pending', 'expired'], true) || ! data_get($intent->metadata, 'renewal_origin')) {
            return false;
        }

        if ($this->unsentRenewalIntents(now())->whereKey($intent->getKey())->exists()) {
            return true;
        }

        return (bool) data_get($intent->metadata, 'charge_pending') && $this->chargeIsStale($intent);
    }

    public function storedClickPaymentId(Payment $payment): string
    {
        return trim((string) (data_get($payment->intent?->metadata, 'click_payment_id') ?: $payment->external_transaction_id));
    }

    /**
     * @param  list<string>|null  $unansweredDays
     */
    public function resolveHeldRenewal(User $actor, Payment $payment, string $outcome, string $reason, ?string $clickPaymentId = null, ?array &$unansweredDays = null): string
    {
        if (! $actor->hasAdminPermission((string) config('admin.permissions.payments_manage'))) {
            throw new \Illuminate\Auth\Access\AuthorizationException;
        }

        $intent = $this->heldCardOrder($payment);

        if (! $intent instanceof PaymentIntent || ! in_array($outcome, ['paid', 'failed'], true)) {
            throw ValidationException::withMessages(['outcome' => __('admin.payments.resolve_held_renewal_not_held')]);
        }

        $storedId = $this->storedClickPaymentId($payment);
        $lookupDays = [];
        $click = $this->lookUpCardCharge($intent, $storedId, $this->chargeAttemptedAt($intent), now()->toImmutable(), $lookupDays);
        $unansweredDays = [];

        if ($this->clickGaveNoAnswer($click)) {
            if (! $this->chargeIsStale($intent)) {
                throw ValidationException::withMessages(['outcome' => __('admin.payments.resolve_held_renewal_click_no_answer', [
                    'time' => $this->chargeAttemptedAt($intent)->addHours(self::CARD_CHARGE_STALE_AFTER_HOURS)->format('d.m.Y H:i'),
                ])]);
            }

            $unansweredDays = array_values(array_map(
                fn (array $day): string => $day['day'],
                array_filter($lookupDays, fn (array $day): bool => $this->clickGaveNoAnswer($day)),
            ));
            $named = collect($lookupDays)->first(fn (array $day): bool => $day['payment_id'] !== null);

            if ($named !== null) {
                $click = ['state' => $named['state'], 'payment_id' => $named['payment_id'], 'payment_status' => $named['payment_status'], 'error_code' => $named['error_code']];
            }
        }

        $unconfirmedId = $click['payment_id'] !== null
            && ! in_array($click['payment_id'], [$storedId, (string) data_get($intent->metadata, 'click_payment_id')], true);

        if ($unconfirmedId) {
            $click = $this->clickPaymentStatus((string) $click['payment_id']);
        }

        if ($this->clickReportsProcessing($click, $intent)) {
            throw ValidationException::withMessages(['outcome' => __($click['payment_status'] === null
                ? 'admin.payments.resolve_held_renewal_click_unanswered'
                : 'admin.payments.resolve_held_renewal_click_processing')]);
        }

        if ($click['state'] === ClickCardTokenGateway::OUTCOME_PAID && $outcome !== 'paid') {
            throw ValidationException::withMessages(['outcome' => __('admin.payments.resolve_held_renewal_click_paid')]);
        }

        if ($click['state'] === ClickCardTokenGateway::OUTCOME_FAILED && $outcome !== 'failed') {
            throw ValidationException::withMessages(['outcome' => __('admin.payments.resolve_held_renewal_click_failed')]);
        }

        if ($unconfirmedId && $outcome === 'paid' && $click['state'] !== ClickCardTokenGateway::OUTCOME_PAID) {
            throw ValidationException::withMessages(['outcome' => __('admin.payments.resolve_held_renewal_click_unconfirmed_paid')]);
        }

        $typedId = trim((string) $clickPaymentId);
        $clickPaymentId = trim((string) ($click['payment_id'] ?? '')) ?: $storedId;

        if ($outcome === 'paid' && $clickPaymentId === '' && $typedId !== '') {
            if (! $this->clickTiesTypedId($intent, $typedId)) {
                throw ValidationException::withMessages(['click_payment_id' => __('admin.payments.resolve_held_renewal_typed_id_unconfirmed')]);
            }

            $clickPaymentId = $typedId;
        }

        if ($outcome === 'paid' && $clickPaymentId === '') {
            throw ValidationException::withMessages(['click_payment_id' => __('admin.payments.resolve_held_renewal_missing_id')]);
        }

        if ($outcome === 'paid' && $this->clickIdBelongsElsewhere($clickPaymentId, $payment)) {
            throw ValidationException::withMessages(['click_payment_id' => __('admin.payments.resolve_held_renewal_duplicate_id')]);
        }

        $before = $intent->status;
        $audit = fn (string $recorded, string $after) => app(\App\Services\Admin\AdminAuditLogService::class)->record(
            $actor,
            $intent->user,
            data_get($intent->metadata, 'renewal_origin') ? 'payment.renewal_resolved' : 'payment.purchase_resolved',
            __('admin.audit.summaries.payment_renewal_resolved'),
            before: ['payment_intent_id' => $intent->getKey(), 'status' => $before],
            after: ['payment_intent_id' => $intent->getKey(), 'status' => $after],
            context: ['outcome' => $recorded, 'reason' => $reason, 'click_state' => $click['state'], 'click_payment_id' => $outcome === 'paid' ? $clickPaymentId : null, 'click_lookup_days' => $lookupDays],
        );

        try {
            if ($outcome === 'paid') {
                $settled = false;
                $this->settleTokenCharge($intent, $clickPaymentId, [
                    'provider' => 'click_card',
                    'payment_id' => $clickPaymentId,
                    'resolved_by_admin' => (int) $actor->getKey(),
                ], openOnly: true, settled: $settled);

                if (! $settled) {
                    throw ValidationException::withMessages(['outcome' => __('admin.payments.resolve_held_renewal_settled')]);
                }
            } elseif (! $this->failTokenCharge($intent)) {
                throw ValidationException::withMessages(['outcome' => __('admin.payments.resolve_held_renewal_settled')]);
            }
        } catch (\Throwable $exception) {
            $audit('error', (string) $intent->fresh()?->status);

            throw $exception;
        }

        $after = (string) $intent->fresh()?->status;
        $audit($outcome, $after);

        return $after;
    }

    private function clickIdBelongsElsewhere(string $clickPaymentId, Payment $payment): bool
    {
        $providerIds = PaymentProvider::query()->whereIn('code', ['click', 'click_card'])->pluck('id')->all();

        return Payment::query()->whereIn('provider_id', $providerIds)->whereKeyNot($payment->getKey())->where('external_transaction_id', $clickPaymentId)->exists()
            || PaymentTransaction::query()->whereIn('provider_id', $providerIds)->where('external_id', $clickPaymentId)->where('payment_id', '!=', $payment->getKey())->exists();
    }

    /**
     * @param  array{state:string, payment_id:?string, payment_status:?int, error_code:int}  $status
     */
    private function clickReportsProcessing(array $status, PaymentIntent $intent): bool
    {
        return $status['state'] === ClickCardTokenGateway::OUTCOME_PENDING
            && $status['payment_id'] !== null
            && (($status['error_code'] === 0 && $status['payment_status'] !== null) || ! $this->chargeIsStale($intent));
    }

    private function clickTiesTypedId(PaymentIntent $intent, string $typedId): bool
    {
        $days = collect($this->clickLookupDays($this->chargeAttemptedAt($intent), now()->toImmutable()));
        $tied = $days->contains(function (\Carbon\CarbonImmutable $day) use ($intent, $typedId): bool {
            $answer = $this->cardTokenGateway->paymentStatusByMerchantTransId($intent->public_id, $day);

            return $answer['error_code'] === 0 && $answer['payment_id'] === $typedId;
        });

        return $tied && $this->clickPaymentStatus($typedId)['state'] === ClickCardTokenGateway::OUTCOME_PAID;
    }

    /**
     * @param  array{state:string, payment_id:?string, payment_status:?int, error_code:int}  $status
     */
    private function clickGaveNoAnswer(array $status): bool
    {
        return $status['state'] === ClickCardTokenGateway::OUTCOME_PENDING
            && $status['payment_id'] === null
            && in_array($status['error_code'], [0, ClickCardTokenGateway::ERROR_UNREACHABLE], true);
    }

    /**
     * @return Builder<PaymentIntent>
     */
    public function unsentRenewalIntents(\Carbon\CarbonInterface $now): Builder
    {
        return PaymentIntent::query()->unsentCardRenewal($now);
    }

    private function chargeAttemptedAt(PaymentIntent $intent): \Carbon\CarbonImmutable
    {
        return \Carbon\CarbonImmutable::parse((string) (data_get($intent->metadata, 'charge_attempted_at') ?: $intent->created_at));
    }

    /**
     * @return non-empty-list<\Carbon\CarbonImmutable>
     */
    private function clickLookupDays(\Carbon\CarbonImmutable $attemptedAt, \Carbon\CarbonImmutable $now): array
    {
        $days = [];

        foreach ([$attemptedAt, $attemptedAt->addDay()] as $day) {
            if ($day->format('Y-m-d') < $now->format('Y-m-d')) {
                $days[] = $day;
            }
        }

        $days[] = $now;

        return $days;
    }

    private function chargeIsStale(PaymentIntent $intent): bool
    {
        return $this->chargeAttemptedAt($intent)->lessThan(now()->subHours(self::CARD_CHARGE_STALE_AFTER_HOURS));
    }

    /**
     * @return array{state:string, payment_id:?string, payment_status:?int, error_code:int}
     */
    private function clickPaymentStatus(string $paymentId): array
    {
        $status = $this->cardTokenGateway->paymentStatus($paymentId);

        if ($status['error_code'] === 0 && $status['payment_status'] !== null && $status['payment_id'] === $paymentId) {
            return $status;
        }

        return ['state' => ClickCardTokenGateway::OUTCOME_PENDING, 'payment_id' => $paymentId, 'payment_status' => null, 'error_code' => $status['error_code']];
    }

    /**
     * @param  list<array{day:string, state:string, payment_id:?string, payment_status:?int, error_code:int}>  $days
     * @return array{state:string, payment_id:?string, payment_status:?int, error_code:int}
     */
    private function lookUpCardCharge(PaymentIntent $intent, string $paymentId, \Carbon\CarbonImmutable $attemptedAt, \Carbon\CarbonImmutable $now, array &$days = []): array
    {
        if ($paymentId !== '') {
            return $this->clickPaymentStatus($paymentId);
        }

        $answers = [];

        foreach ($this->clickLookupDays($attemptedAt, $now) as $day) {
            $answer = $this->cardTokenGateway->paymentStatusByMerchantTransId($intent->public_id, $day);
            $days[] = ['day' => $day->format('Y-m-d')] + $answer;

            if ($answer['error_code'] === 0 && $answer['payment_id'] !== null) {
                $intent->forceFill(['metadata' => array_merge((array) $intent->fresh()?->metadata, ['click_payment_id' => $answer['payment_id']])])->save();

                return $this->clickPaymentStatus($answer['payment_id']);
            }

            if (! in_array($answer['state'], [ClickCardTokenGateway::OUTCOME_PENDING, ClickCardTokenGateway::STATE_NOT_FOUND], true)) {
                return $answer;
            }

            $answers[] = $answer;
        }

        $answers = collect($answers);

        return $answers->first(fn (array $answer): bool => $this->clickGaveNoAnswer($answer))
            ?? $answers->first(fn (array $answer): bool => $answer['payment_id'] !== null)
            ?? $answers->first(fn (array $answer): bool => $answer['state'] !== ClickCardTokenGateway::STATE_NOT_FOUND)
            ?? $answers->firstOrFail();
    }

    private function reconcileCardCharge(PaymentIntent $intent, \Carbon\CarbonImmutable $now): ?string
    {
        $attemptedAt = $this->chargeAttemptedAt($intent);
        if ($attemptedAt->greaterThan($now->subMinutes(self::CARD_CHARGE_RECONCILE_AFTER_MINUTES))) {
            return null;
        }

        $paymentId = trim((string) (data_get($intent->metadata, 'click_payment_id')
            ?: Payment::query()->where('payment_intent_id', $intent->getKey())->value('external_transaction_id')));
        $status = $this->lookUpCardCharge($intent, $paymentId, $attemptedAt, $now);

        if ($status['state'] === ClickCardTokenGateway::OUTCOME_PAID) {
            try {
                $this->settleTokenCharge($intent, (string) ($status['payment_id'] ?? $paymentId), [
                    'provider' => 'click_card',
                    'payment_id' => $status['payment_id'] ?? $paymentId,
                    'payment_status' => $status['payment_status'],
                    'reconciled' => true,
                ]);
            } catch (\Throwable $exception) {
                report($exception);

                return 'pending';
            }

            return 'paid';
        }

        $neverSeen = $paymentId === ''
            && $status['state'] === ClickCardTokenGateway::STATE_NOT_FOUND
            && $attemptedAt->lessThan($now->subMinutes(self::CARD_CHARGE_NOT_FOUND_AFTER_MINUTES));

        if ($status['state'] === ClickCardTokenGateway::OUTCOME_FAILED || $neverSeen) {
            $this->logRefusedCharge($intent, $status + ['reconciled' => true]);

            if (! $this->failTokenCharge($intent)) {
                return $intent->status === 'paid' ? 'paid' : null;
            }

            if ($neverSeen) {
                $this->events->record(
                    PaymentEvent::CARD_CHARGE_NOT_FOUND,
                    PaymentEvent::SEVERITY_WARNING,
                    providerCode: 'click_card',
                    intent: $intent,
                    amountMinor: (int) $intent->amount_minor,
                    context: ['error_code' => $status['error_code']],
                );
            }

            return 'failed';
        }

        $intent->refresh();
        if ($intent->status === 'paid') {
            $this->finishSavedCardCharge($intent);

            return 'paid';
        }

        if ($status['error_code'] !== 0 && ! data_get($intent->metadata, 'status_unknown_logged')) {
            Log::warning('billing.card_token.status_unknown', [
                'payment_intent_id' => $intent->getKey(),
                'error_code' => $status['error_code'],
            ]);
            $intent->forceFill(['metadata' => array_merge((array) $intent->metadata, ['status_unknown_logged' => true])])->save();
        }

        if ($attemptedAt->lessThan($now->subHours(self::CARD_CHARGE_STALE_AFTER_HOURS)) && ! data_get($intent->metadata, 'charge_alerted')) {
            Log::error('billing.card_token.charge_pending_stale', ['payment_intent_id' => $intent->getKey()]);
            $this->events->record(
                PaymentEvent::CARD_CHARGE_PENDING_STALE,
                PaymentEvent::SEVERITY_ERROR,
                providerCode: 'click_card',
                payment: $intent->payment,
                intent: $intent,
                amountMinor: (int) $intent->amount_minor,
                externalId: $paymentId !== '' ? $paymentId : null,
            );
            $intent->refresh();
            $intent->forceFill(['metadata' => array_merge((array) $intent->metadata, ['charge_alerted' => true])])->save();
        }

        if (! data_get($intent->metadata, 'charge_pending')) {
            $intent->forceFill(['metadata' => array_merge((array) $intent->metadata, [
                'reconcile_attempts' => (int) data_get($intent->metadata, 'reconcile_attempts', 0) + 1,
            ])])->save();
        }

        return 'pending';
    }

    /**
     * @param  array<string, mixed>  $charge
     */
    private function holdPendingCharge(PaymentIntent $intent, array $charge): bool
    {
        $held = DB::transaction(function () use ($intent, $charge): bool {
            $locked = $this->lockOpenCardOrder($intent);

            $locked?->forceFill([
                'metadata' => array_merge((array) $locked->metadata, [
                    'charge_pending' => true,
                    'charge_attempted_at' => now()->toIso8601String(),
                    'click_payment_id' => $charge['payment_id'] ?? null,
                ]),
                'expires_at' => now()->addHours(self::CARD_CHARGE_STALE_AFTER_HOURS + 24),
            ])->save();

            return $locked instanceof PaymentIntent;
        }, 3);
        $intent->refresh();

        if (! $held) {
            if ($intent->status === 'paid') {
                $this->finishSavedCardCharge($intent);
            }

            return false;
        }

        if (! empty($charge['payment_id'])) {
            $intent->payment?->forceFill(['external_transaction_id' => (string) $charge['payment_id']])->save();
        }

        Log::warning('billing.card_token.charge_pending', [
            'payment_intent_id' => $intent->getKey(),
            'payment_status' => $charge['payment_status'] ?? null,
            'error_code' => (int) ($charge['error_code'] ?? 0),
        ]);

        return true;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function settleTokenCharge(PaymentIntent $intent, string $paymentId, array $payload, bool $openOnly = false, ?bool &$settled = null): void
    {
        $this->confirmTokenIntent($intent, $paymentId, $payload, true, $openOnly, $settled);

        $this->finishSavedCardCharge($intent->fresh() ?? $intent);
    }

    /**
     * Links the saved card once a card_token charge is paid, whichever path confirmed it.
     */
    public function finishSavedCardCharge(PaymentIntent $intent): void
    {
        if ((int) data_get($intent->metadata, 'payment_method_id') <= 0 || $intent->status !== 'paid') {
            return;
        }

        $this->clearChargePending($intent);

        $method = $this->chargeableSavedCard((int) data_get($intent->metadata, 'payment_method_id'));
        $method?->forceFill(['last_used_at' => now()])->save();

        if (data_get($intent->metadata, 'renewal_origin')) {
            Subscription::query()->whereKey((int) data_get($intent->metadata, 'renewal_subscription_id'))->update([
                'auto_renew_failures' => 0,
                'auto_renew_last_attempt_at' => now(),
                'renewal_claimed_period' => null,
                'renewal_claimed_at' => null,
            ]);

            return;
        }

        if ($method instanceof PaymentMethod) {
            $this->linkAutoRenew($intent, $method, (bool) data_get($intent->metadata, 'auto_renew'));
        }
    }

    private function chargeableSavedCard(int $paymentMethodId): ?PaymentMethod
    {
        $method = PaymentMethod::withTrashed()->find($paymentMethodId);
        if (! $method instanceof PaymentMethod || ! $method->trashed()) {
            return $method;
        }

        return PaymentMethod::query()
            ->where('user_id', $method->user_id)
            ->where('provider', 'click_card')
            ->where('status', PaymentMethod::STATUS_ACTIVE)
            ->where('card_number_masked', $method->card_number_masked)
            ->latest('id')
            ->first();
    }

    private function failTokenCharge(PaymentIntent $intent): bool
    {
        if ($this->closeUnpaidCardOrder($intent, PaymentStatus::Failed)) {
            return true;
        }

        if ($intent->status === 'paid') {
            $this->finishSavedCardCharge($intent);
        }

        return false;
    }

    public function closeUnpaidCardOrder(PaymentIntent $intent, PaymentStatus $outcome): bool
    {
        $closed = DB::transaction(function () use ($intent, $outcome): bool {
            $locked = $this->lockOpenCardOrder($intent);

            if (! $locked instanceof PaymentIntent
                || PaymentIntent::query()
                    ->whereKey($locked->getKey())
                    ->whereIn('status', ['pending', 'expired'])
                    ->update(['status' => $outcome->value, 'updated_at' => now()]) !== 1) {
                return false;
            }

            $this->clearChargePending($locked);
            $payment = $locked->payment;
            $notify = $payment instanceof Payment && $payment->status->canTransitionTo($outcome);

            if ($payment instanceof Payment && $payment->status !== PaymentStatus::Paid) {
                $payment->forceFill(['status' => $outcome])->save();
            }

            $renewal = $this->recordRenewalFailure($locked);
            $this->releasePromoRedemption($locked);

            DB::afterCommit(function () use ($locked, $payment, $notify, $renewal): void {
                try {
                    if ($notify) {
                        $this->failureMail->queue($payment);
                        $this->notifyPaymentFailed($payment);
                    }

                    $this->analytics->recordUserEvent(
                        DailyAnalyticsService::EVENT_PAYMENT_FAILED,
                        $locked->user,
                        $renewal instanceof Subscription ? 'click_card:renewal' : 'click_card:'.data_get($locked->metadata, 'plan_code', ''),
                    );
                } catch (\Throwable $exception) {
                    report($exception);
                }
            });

            return true;
        }, 3);

        $intent->refresh();

        return $closed;
    }

    private function lockOpenCardOrder(PaymentIntent $intent): ?PaymentIntent
    {
        $payment = Payment::query()->where('payment_intent_id', $intent->getKey())->lockForUpdate()->first();
        $locked = PaymentIntent::query()
            ->whereKey($intent->getKey())
            ->whereIn('status', ['pending', 'expired'])
            ->lockForUpdate()
            ->first();

        return $locked?->setRelation('payment', $payment);
    }

    private function recordRenewalFailure(PaymentIntent $intent): ?Subscription
    {
        if (! data_get($intent->metadata, 'renewal_origin')) {
            return null;
        }

        $row = Subscription::query()
            ->whereKey((int) data_get($intent->metadata, 'renewal_subscription_id'))
            ->lockForUpdate()
            ->first();

        if ($row instanceof Subscription) {
            $failures = (int) $row->auto_renew_failures + 1;
            $maxFailures = max(1, (int) config('edugames.payments.click.recurring_max_failures', 4));
            $row->forceFill([
                'auto_renew_failures' => $failures,
                'auto_renew_last_attempt_at' => now(),
                'auto_renew' => $row->auto_renew && $failures < $maxFailures,
                'renewal_claimed_period' => null,
                'renewal_claimed_at' => null,
            ])->save();
        }

        return $row;
    }

    private function clearChargePending(PaymentIntent $intent): void
    {
        if (! data_get($intent->metadata, 'charge_pending')) {
            return;
        }

        $intent->forceFill(['metadata' => array_merge((array) $intent->metadata, ['charge_pending' => false])])->save();
    }

    /**
     * @param  array<string, mixed>  $charge
     */
    private function cardChargeRefusalMessageKey(array $charge): string
    {
        $codes = [(int) ($charge['error_code'] ?? 0), (int) ($charge['payment_status'] ?? 0)];

        return in_array(self::CLICK_INSUFFICIENT_FUNDS, $codes, true)
            ? 'billing.errors.card_insufficient_funds'
            : 'billing.errors.card_charge_failed';
    }

    /**
     * @param  array<string, mixed>  $charge
     */
    private function logRefusedCharge(PaymentIntent $intent, array $charge): void
    {
        Log::warning('billing.card_token.charge_refused', [
            'payment_intent_id' => $intent->getKey(),
            'payment_status' => $charge['payment_status'] ?? null,
            'error_code' => (int) ($charge['error_code'] ?? 0),
            'error_note' => Str::limit((string) ($charge['error_note'] ?? ''), 120),
            'reconciled' => (bool) ($charge['reconciled'] ?? false),
        ]);
    }

    /**
     * Atomically claim the current billing period of a due subscription under a row
     * lock. Returns the locked-and-claimed subscription, or null when the subscription
     * is no longer due, another worker holds an active claim, or a stale claim still
     * has an unresolved renewal intent (possible charge without local confirmation —
     * requires manual reconciliation, never an automatic re-charge).
     */
    private function claimRenewal(Subscription $subscription): ?Subscription
    {
        return DB::transaction(function () use ($subscription): ?Subscription {
            User::withTrashed()->whereKey($subscription->user_id)->lockForUpdate()->first();

            // `whereKey()->first()` rather than `find()`: the latter also accepts a key list, so
            // its return type is a subscription or a collection and every later read of `$locked`
            // is untyped.
            $locked = Subscription::query()->lockForUpdate()->whereKey($subscription->getKey())->first();

            if (! $locked
                || ! $locked->auto_renew
                || ! $locked->payment_method_id
                || ! $locked->plan_id
                || ! $locked->current_period_ends_at
                || ! in_array($locked->statusValue(), SubscriptionStatus::accessGrantingValues(), true)
                || User::withTrashed()->whereKey($locked->user_id)->where('is_ban', true)->exists()) {
                return null;
            }

            $window = now()->toImmutable()
                ->addDays(max(0, (int) config('edugames.payments.click.recurring_renew_before_days', 1)));
            $ownEnd = \Carbon\CarbonImmutable::instance($locked->effectivePeriodEndsAt() ?? $locked->current_period_ends_at);
            $coverageEnd = SubscriptionQueue::coverageEnd($locked) ?? $ownEnd;

            if ($coverageEnd->greaterThan($window)
                || ($coverageEnd->greaterThan($ownEnd) && $ownEnd->greaterThan(now()))) {
                return null;
            }

            $periodKey = $coverageEnd->format('Y-m-d H:i:s');

            if ($locked->renewal_claimed_at && $locked->renewal_claimed_at->greaterThan(now()->subHours(6))) {
                return null;
            }

            if ($locked->renewal_claimed_period === $periodKey) {
                if ($this->hasOpenRenewalIntent($locked, $periodKey)) {
                    Log::error('billing.renewal.stale_claim_with_open_intent', [
                        'subscription_id' => $locked->getKey(),
                        'renewal_period' => $periodKey,
                    ]);
                    $this->events->record(
                        PaymentEvent::RENEWAL_STALE_CLAIM_WITH_OPEN_INTENT,
                        PaymentEvent::SEVERITY_ERROR,
                        subscription: $locked,
                        context: ['renewal_period' => $periodKey],
                    );

                    return null;
                }
            }

            if ($this->hasOpenRenewalIntent($locked)) {
                Log::error('billing.renewal.stale_claim_with_open_intent', [
                    'subscription_id' => $locked->getKey(),
                    'renewal_period' => $periodKey,
                    'claimed_period' => $locked->renewal_claimed_period,
                ]);
                $this->events->record(
                    PaymentEvent::RENEWAL_STALE_CLAIM_WITH_OPEN_INTENT,
                    PaymentEvent::SEVERITY_ERROR,
                    subscription: $locked,
                    context: ['renewal_period' => $periodKey, 'claimed_period' => $locked->renewal_claimed_period],
                );

                return null;
            }

            if ($this->renewingProviderSubscription((int) $locked->user_id) instanceof Subscription) {
                Log::info('billing.renewal.skipped_beside_provider_renewal', ['subscription_id' => $locked->getKey()]);

                return null;
            }

            // Compare-and-set makes the claim atomic even on engines where
            // lockForUpdate() is unavailable or ignored (notably SQLite).
            $claim = Subscription::query()->whereKey($locked->getKey());
            $locked->renewal_claimed_period === null
                ? $claim->whereNull('renewal_claimed_period')
                : $claim->where('renewal_claimed_period', $locked->renewal_claimed_period);
            $locked->renewal_claimed_at === null
                ? $claim->whereNull('renewal_claimed_at')
                : $claim->where('renewal_claimed_at', $locked->renewal_claimed_at);

            $claimed = $claim->update([
                'renewal_claimed_period' => $periodKey,
                'renewal_claimed_at' => now(),
            ]);

            if ($claimed !== 1) {
                return null;
            }

            if ($coverageEnd->greaterThan($ownEnd)) {
                Subscription::query()->whereKey($locked->getKey())->update([
                    'current_period_starts_at' => $coverageEnd,
                    'current_period_ends_at' => $coverageEnd,
                    'ends_at' => $coverageEnd,
                ]);
                $this->events->record(
                    PaymentEvent::RENEWAL_PERIOD_REANCHORED,
                    PaymentEvent::SEVERITY_WARNING,
                    subscription: $locked,
                    context: [
                        'from_start' => $locked->current_period_starts_at?->toDateTimeString(),
                        'from_end' => $ownEnd->toDateTimeString(),
                        'to' => $coverageEnd->toDateTimeString(),
                    ],
                );
            }

            return $locked->fresh();
        });
    }

    private function hasOpenRenewalIntent(Subscription $subscription, ?string $periodKey = null): bool
    {
        return PaymentIntent::query()
            ->where('user_id', $subscription->user_id)
            ->whereIn('status', ['pending', 'expired'])
            ->where('metadata->renewal_subscription_id', $subscription->getKey())
            ->when($periodKey !== null, fn ($intents) => $intents->where('metadata->renewal_period', $periodKey))
            ->exists();
    }

    /**
     * Access-granting subscriptions with auto-renew enabled that are within the renewal window.
     *
     * @return Collection<int, Subscription>
     */
    public function subscriptionsDueForRenewal(?\Carbon\CarbonInterface $now = null): Collection
    {
        $reference = $now ? \Carbon\CarbonImmutable::instance($now) : now()->toImmutable();
        $window = $reference->addDays(max(0, (int) config('edugames.payments.click.recurring_renew_before_days', 1)));

        $due = Subscription::query()
            ->with(['plan', 'user'])
            ->where('auto_renew', true)
            // G3: a seat is paid for by its licence. Auto-renewing it would charge a
            // card that never bought the teacher's seat.
            ->whereNull('organization_subscription_id')
            // ARCH-27: the provider renews its own subscriptions. Claiming one here would
            // charge a saved card that never bought this plan, beside the provider's charge.
            ->whereNot(fn (Builder $providerManaged) => $providerManaged->providerManaged())
            ->whereNotIn('user_id', User::withTrashed()->where('is_ban', true)->select('id'))
            ->whereNotNull('payment_method_id')
            ->whereNotNull('current_period_ends_at')
            ->where('current_period_ends_at', '<=', $window)
            ->where(fn (Builder $live) => $live
                ->where('current_period_ends_at', '>=', $reference->subDays(max(0, (int) config('edugames.payments.click.recurring_max_failures', 4) - 1)))
                ->orWhereExists(fn ($queued) => $queued->selectRaw('1')
                    ->from('subscriptions as queued')
                    ->whereColumn('queued.user_id', 'subscriptions.user_id')
                    ->whereColumn('queued.id', '!=', 'subscriptions.id')
                    ->whereColumn('queued.current_period_starts_at', 'subscriptions.current_period_ends_at')
                    ->whereNull('queued.organization_subscription_id')
                    ->whereIn('queued.status', SubscriptionStatus::accessGrantingValues())))
            ->whereIn('status', SubscriptionStatus::accessGrantingValues())
            ->orderBy('current_period_ends_at')
            ->get();

        $coverageEnds = SubscriptionQueue::coverageEnds($due);

        return $due
            ->filter(fn (Subscription $subscription): bool => ! ($coverageEnds[(int) $subscription->getKey()]?->greaterThan($window) ?? false))
            ->values();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function confirmTokenIntent(PaymentIntent $intent, string $externalId, array $payload, bool $charged, bool $openOnly = false, ?bool &$settled = null): void
    {
        try {
            $this->confirmPaid($intent, $externalId, $payload, $openOnly, $settled, $charged);
        } catch (UpgradeCreditChangedException) {
            $intent->forceFill(['status' => 'failed'])->save();
            $intent->payment?->forceFill(['status' => 'failed'])->save();

            throw $this->upgradeCreditRefusal($intent);
        } catch (PromoLimitReachedException $exception) {
            if ($charged) {
                $this->recordUnconfirmedCharge($intent, $externalId, $exception->reason);
            }

            $intent->forceFill(['status' => 'failed'])->save();
            $intent->payment?->forceFill(['status' => 'failed'])->save();

            throw ValidationException::withMessages([
                'promo_code' => __('billing.errors.'.($exception->reason === 'promo_user_limit' ? 'promo_user_limit' : 'promo_limit')),
            ]);
        } catch (\Throwable $exception) {
            if ($charged) {
                if (! data_get($intent->fresh()?->metadata, 'charge_unconfirmed_logged')) {
                    $this->recordUnconfirmedCharge($intent, $externalId, class_basename($exception));
                }

                if (! $exception instanceof ValidationException) {
                    $this->keepForReconcile($intent);
                }
            }

            throw $exception;
        }
    }

    private function recordUnconfirmedCharge(PaymentIntent $intent, string $externalId, string $reason): void
    {
        $payment = Payment::query()->where('payment_intent_id', $intent->getKey())->first();

        try {
            $payment?->forceFill(['external_transaction_id' => $externalId])->save();
            $intent->forceFill(['metadata' => array_merge((array) $intent->fresh()?->metadata, ['click_payment_id' => $externalId])])->save();
        } catch (\Throwable $exception) {
            report($exception);
        }

        Log::error('billing.card_token.charge_unconfirmed', [
            'payment_intent_id' => $intent->getKey(),
            'payment_id' => $payment?->getKey(),
            'reason' => $reason,
        ]);
        $this->events->record(
            PaymentEvent::CARD_CHARGE_UNCONFIRMED,
            PaymentEvent::SEVERITY_ERROR,
            providerCode: 'click_card',
            payment: $payment,
            intent: $intent,
            amountMinor: (int) $intent->amount_minor,
            externalId: $externalId,
            context: ['reason' => $reason],
        );
    }

    private function keepForReconcile(PaymentIntent $intent): void
    {
        try {
            $fresh = PaymentIntent::query()->whereKey($intent->getKey())->whereIn('status', ['pending', 'expired'])->first();
            $fresh?->forceFill([
                'metadata' => array_merge((array) $fresh->metadata, [
                    'charge_pending' => true,
                    'charge_unconfirmed_logged' => true,
                    'charge_attempted_at' => data_get($fresh->metadata, 'charge_attempted_at') ?: now()->toIso8601String(),
                ]),
                'expires_at' => now()->addHours(self::CARD_CHARGE_STALE_AFTER_HOURS + 24),
            ])->save();
        } catch (\Throwable $exception) {
            report($exception);
        }
    }

    private function releasePromoRedemption(PaymentIntent $intent): void
    {
        $promoId = (int) data_get($intent->metadata, 'promo.id');
        if ($promoId <= 0) {
            return;
        }

        DB::transaction(function () use ($intent, $promoId): void {
            $promo = PromoCode::query()->whereKey($promoId)->lockForUpdate()->first();
            $released = PromoCodeRedemption::query()->where('payment_intent_id', $intent->getKey())->delete();

            if ($promo && $released > 0 && (int) $promo->uses_count > 0) {
                $promo->decrement('uses_count', min($released, (int) $promo->uses_count));
            }
        });
    }

    private function createTokenIntent(User $user, Plan $plan, array $quote, PaymentMethod $method, bool $autoRenew, ?string $ipAddress, array $extraMetadata = []): PaymentIntent
    {
        $provider = $this->resolveProviderRow('click_card');
        $intentPublicId = $this->uniquePublicId(PaymentIntent::class);
        $paymentPublicId = $this->uniquePublicId(Payment::class);

        return DB::transaction(function () use ($user, $plan, $provider, $quote, $method, $autoRenew, $ipAddress, $intentPublicId, $paymentPublicId, $extraMetadata): PaymentIntent {
            $metadata = array_merge($this->intentMetadata($plan, 'click_card', $quote, $intentPublicId), $extraMetadata);
            $metadata['payment_public_id'] = $paymentPublicId;
            $metadata['payment_method_id'] = $method->getKey();
            $metadata['auto_renew'] = $autoRenew;
            $geoContext = $this->paymentGeoContext($ipAddress);

            $intent = PaymentIntent::query()->create([
                'public_id' => $intentPublicId,
                'user_id' => $user->getKey(),
                'plan_id' => $plan->getKey(),
                'provider_id' => $provider->getKey(),
                'amount_minor' => (int) $quote['amount_after_minor'],
                'currency' => (string) $quote['currency'],
                'status' => 'pending',
                'metadata' => $metadata,
                'expires_at' => now()->addMinutes((int) config('edugames.payments.pending_ttl_minutes', 60)),
                'confirmed_at' => null,
                'client_ip' => $geoContext['client_ip'],
                'geoip_context' => $geoContext['geoip_context'],
                'country_code' => $geoContext['country_code'],
            ]);

            $payment = Payment::query()->create([
                'public_id' => $paymentPublicId,
                'user_id' => $user->getKey(),
                'plan_id' => $plan->getKey(),
                'payment_intent_id' => $intent->getKey(),
                'provider_id' => $provider->getKey(),
                'amount_minor' => (int) $quote['amount_after_minor'],
                'currency' => (string) $quote['currency'],
                'status' => 'pending',
                'note' => $this->paymentNote('click_card', $quote),
                'client_ip' => $geoContext['client_ip'],
                'geoip_context' => $geoContext['geoip_context'],
                'country_code' => $geoContext['country_code'],
            ]);

            $this->recordPromoRedemption($intent, $payment);

            return $intent;
        });
    }

    private function linkAutoRenew(PaymentIntent $intent, PaymentMethod $method, bool $autoRenew): void
    {
        $subscriptionId = $intent->fresh()?->subscription_id;
        if (! $subscriptionId) {
            return;
        }

        DB::transaction(function () use ($intent, $method, $autoRenew, $subscriptionId): void {
            $owner = User::withTrashed()->whereKey($intent->user_id)->lockForUpdate()->first();
            $enabled = $autoRenew && $owner instanceof User && ! $owner->trashed() && ! $owner->isBanned();

            Subscription::query()->whereKey($subscriptionId)->update([
                'auto_renew' => $enabled,
                'payment_method_id' => $enabled ? $method->getKey() : null,
                'renewal_amount_minor' => $enabled ? $this->openingRenewalAmountMinor($intent) : null,
                'auto_renew_failures' => 0,
                'auto_renew_last_attempt_at' => now(),
            ]);
        });
    }

    /**
     * The renewal quote, at the amount fixed when the subscription opened or when its plan last
     * changed. Every field is rewritten from that one figure, not only the total: the intent this
     * quote builds is the record of what was charged, and a total that disagreed with its own parts
     * would be the money seam retro-05 names. The caller has already refused an absent amount, so
     * this never falls back to a price the buyer did not agree to.
     *
     * @return array<string, mixed>
     */
    private function renewalQuote(Subscription $subscription, Plan $plan, User $user): array
    {
        $quote = $this->quote($plan, $user, null, 'click_card');
        // O-288 reaches the frozen figure too: this rail answers `Prepare` in whole soum, and an
        // unattended charge is the one path with no buyer present to report the refusal.
        $frozenMinor = $this->toQuoteUnit((int) $subscription->renewal_amount_minor, $this->quoteUnitMinor('click_card'));
        $markupMinor = min($frozenMinor, (int) $quote['provider_markup_amount_minor']);
        $baseMinor = $frozenMinor - $markupMinor;

        return array_merge($quote, [
            'amount_before_minor' => $frozenMinor,
            'base_amount_minor' => $baseMinor,
            'provider_markup_amount_minor' => $markupMinor,
            'discount_amount_minor' => 0,
            'proration_credit_minor' => 0,
            'amount_after_minor' => $frozenMinor,
            'amount_before' => $this->quoteAmount($frozenMinor),
            'base_amount' => $this->quoteAmount($baseMinor),
            'provider_markup_amount' => $this->quoteAmount($markupMinor),
            'discount_amount' => $this->quoteAmount(0),
            'proration_credit' => $this->quoteAmount(0),
            'amount_after' => $this->quoteAmount($frozenMinor),
        ]);
    }

    /**
     * The amount every later period is charged, fixed now. Quoted without the promo and without
     * the proration credit because neither repeats, so this is the plan's own price on this rail
     * at the moment the buyer agreed to it — a later price change may not reach them.
     */
    /**
     * The reduction a premium offer put on this intent, or zero. The buyer's offer is found by its
     * link to the intent or by its generated code, because a charge can settle before the link is
     * written; an ordinary typed code belongs to no offer and so can never reach a renewal.
     */
    private function premiumOfferDiscountMinor(PaymentIntent $intent): int
    {
        $promoId = (int) data_get($intent->metadata, 'promo.id');
        $soldOnOffer = PremiumOffer::query()
            ->where('user_id', $intent->user_id)
            ->where(fn (Builder $offer) => $offer
                ->where('payment_intent_id', $intent->getKey())
                ->when($promoId > 0, fn (Builder $offer) => $offer->orWhere('promo_code_id', $promoId)))
            ->exists();

        if (! $soldOnOffer) {
            return 0;
        }

        return max(0, (int) data_get($intent->metadata, 'discount_amount_minor', 0));
    }

    private function openingRenewalAmountMinor(PaymentIntent $intent): ?int
    {
        $intent->loadMissing(['plan', 'user']);
        $plan = $intent->plan;

        if (! $plan instanceof Plan) {
            return null;
        }

        return $this->frozenRenewalAmountMinor($intent, $plan, $intent->user);
    }

    /**
     * The campaign is read from the intent, never from hold state: the amount the buyer opened
     * at is a recorded fact of that purchase, and the offer publishes that the charge stays at
     * it. Quoting it live would make the frozen price depend on when the freeze happened to run.
     */
    private function frozenRenewalAmountMinor(PaymentIntent $intent, Plan $plan, ?User $user): int
    {
        // `amount_before_minor`, not `after`: passing a null promo removes the discount, but this
        // rail is absent from RENEWING_PROVIDERS, so the quote still subtracts the one-time
        // proration credit — freezing that would make a one-off credit the recurring price.
        $listMinor = (int) $this->quote($plan, $user ?: $intent->user, null, 'click_card')['amount_before_minor'];
        $campaignMinor = max(0, (int) data_get($intent->metadata, 'campaign_discount_minor', 0));
        // A premium offer's reduction is the price the buyer was sold, renewals included (owner,
        // 2026-12-05, and the public offer document says so). A typed code is not: it is absent
        // here because only an offer's intent carries that link.
        $offerMinor = $this->premiumOfferDiscountMinor($intent);

        return max(0, $listMinor - min($listMinor, $campaignMinor + $offerMinor));
    }

    /**
     * Reconciliation needs the row to hang a transaction on, so it may create one — but
     * never an active one: an audit or webhook write may not open a rail.
     */
    public function resolveProviderRow(string $providerCode): PaymentProvider
    {
        return $this->providerRowCache[$providerCode] ??= PaymentProvider::query()->firstOrCreate(
            ['code' => $providerCode],
            ['name' => self::PROVIDERS[$providerCode] ?? $providerCode, 'is_active' => false],
        );
    }

    public function findPendingIntentForUserAmountProvider(User $user, string|array $providerCode, int $amountMinor): ?PaymentIntent
    {
        $providerCodes = collect(is_array($providerCode) ? $providerCode : [$providerCode])
            ->map(fn (mixed $code): string => $this->normalizeProvider((string) $code))
            ->filter()
            ->unique()
            ->values()
            ->all();

        if ($providerCodes === []) {
            return null;
        }

        return PaymentIntent::query()
            ->with(['payment', 'provider', 'plan', 'user'])
            ->where('user_id', $user->getKey())
            ->where('amount_minor', $amountMinor)
            ->where('status', 'pending')
            ->where(function ($query): void {
                $query->whereNull('expires_at')
                    ->orWhere('expires_at', '>', now());
            })
            ->whereHas('provider', fn ($query) => $query->whereIn('code', $providerCodes))
            ->latest('id')
            ->first();
    }

    /**
     * A payment the provider already took, matched against what this platform publishes: the
     * list prices **and** the campaign amounts this payer held a window on, on a rail the
     * campaign runs on. Without the second set every 29 000 paid from the Click app after the
     * raise resolves to no plan at all — money taken, nothing granted; without the payer and
     * the rail it would be payable by anyone, on the terminal rail the campaign is kept off,
     * on any day. A caller that names neither gets the list prices alone. The single-match
     * rule stands for the union: an ambiguous amount refuses.
     */
    public function resolveActivePublicPlanByExactAmountMinor(int $amountMinor, ?User $payer = null, ?string $providerCode = null): ?Plan
    {
        $plans = Plan::query()
            ->where('is_active', true)
            ->where('is_public', true)
            // G4: the team plan's list price equals vip's. Without this filter the query
            // matches two rows the moment the team plan goes public, and every existing
            // vip legacy provider-origin payment stops resolving.
            ->where('is_team', false)
            ->where('price_minor', $amountMinor)
            // Both legacy rails settle in soum and this matches a soum figure against
            // `plans.price_minor`; a plan listed in another currency is not comparable.
            ->where(fn (Builder $soum) => $soum->whereNull('currency')->orWhere('currency', 'UZS'))
            ->limit(2)
            ->get()
            ->concat($payer instanceof User && $providerCode !== null
                ? $this->campaigns->publicPlansAtCampaignAmountMinor($amountMinor, $payer, $providerCode)
                : collect())
            // The terminal's own tariff buttons resolve for any buyer on that rail: nobody
            // can press anything else, and the button is the rail's price (O-287). A campaign
            // window is not required, so a buyer who never opened one can still pay.
            ->concat($this->paynetTariffPlansAtAmountMinor($amountMinor, $providerCode))
            ->unique(fn (Plan $plan): int => (int) $plan->getKey())
            ->values();

        return $plans->count() === 1 ? $plans->first() : null;
    }

    /**
     * @return Collection<int, Plan>
     */
    private function paynetTariffPlansAtAmountMinor(int $amountMinor, ?string $providerCode): Collection
    {
        $codes = $this->paynetTariffs->appliesToProvider($providerCode)
            ? $this->paynetTariffs->planCodesAtAmountMinor($amountMinor)
            : [];

        if ($codes === []) {
            return collect();
        }

        return Plan::query()
            ->whereIn('code', $codes)
            ->where('is_active', true)
            ->where('is_public', true)
            ->where('is_team', false)
            ->where(fn (Builder $soum) => $soum->whereNull('currency')->orWhere('currency', 'UZS'))
            ->get();
    }

    public function createProviderOriginIntent(
        User $user,
        Plan $plan,
        string $providerCode,
        int $amountMinor,
        array $providerBinding = [],
        ?string $merchantReference = null,
        ?string $ipAddress = null,
        bool $renewal = false,
        ?Subscription $renewedSubscription = null,
        string $currency = '',
    ): PaymentIntent {
        // The provider already took this money, so the row records the currency it was
        // taken in. The default is empty rather than the plan's currency: a caller that
        // does not name it would otherwise stamp soum onto a dollar charge.
        $currency = strtoupper(trim($currency));

        if (! in_array($currency, PlanProviderPrice::CURRENCIES, true)) {
            throw new InvalidArgumentException('A provider-origin intent names the currency the provider charged in.');
        }

        $provider = $this->resolveProviderRow($providerCode);
        $intentPublicId = $this->uniquePublicId(PaymentIntent::class);
        $paymentPublicId = $this->uniquePublicId(Payment::class);
        $quote = $this->quote($plan, $user, null, $providerCode);

        if (! $renewal && $quote['change_type'] === 'upgrade') {
            $quote['proration_credit_minor'] = 0;
            $quote['proration_basis_payment_id'] = null;
            $quote['change_type'] = 'upgrade_uncredited';
        }

        $geoContext = $this->paymentGeoContext($ipAddress);

        return DB::transaction(function () use (
            $user,
            $plan,
            $provider,
            $providerCode,
            $amountMinor,
            $providerBinding,
            $merchantReference,
            $intentPublicId,
            $paymentPublicId,
            $quote,
            $geoContext,
            $renewal,
            $renewedSubscription,
            $currency,
        ): PaymentIntent {
            $metadata = $this->intentMetadata($plan, $providerCode, $quote, $intentPublicId);
            $metadata['payment_public_id'] = $paymentPublicId;
            $metadata['provider_binding'] = array_merge(
                is_array($metadata['provider_binding'] ?? null) ? $metadata['provider_binding'] : [],
                $providerBinding,
            );

            if ($renewal) {
                $metadata['renewal_origin'] = true;
                $metadata['change_type'] = 'renewal';

                // The renewed row is named here rather than inferred at activation, and
                // the same pair the local card rail writes keeps this rail inside the
                // duplicate-period invariant.
                if ($renewedSubscription instanceof Subscription) {
                    $metadata['renewal_subscription_id'] = $renewedSubscription->getKey();
                    $metadata['renewal_period'] = $renewedSubscription->effectivePeriodEndsAt()?->format('Y-m-d H:i:s');
                }
            } else {
                $metadata['legacy_origin'] = true;
            }

            if (filled($merchantReference)) {
                $metadata['merchant_reference'] = trim((string) $merchantReference);
            }

            $intent = PaymentIntent::query()->create([
                'public_id' => $intentPublicId,
                'user_id' => $user->getKey(),
                'plan_id' => $plan->getKey(),
                'provider_id' => $provider->getKey(),
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'status' => 'pending',
                'metadata' => $metadata,
                // A provider-managed renewal is already charged when the event arrives, so
                // it must never be swept by billing:expire-pending.
                'expires_at' => $renewal
                    ? null
                    : now()->addMinutes((int) config('edugames.payments.pending_ttl_minutes', 60)),
                'confirmed_at' => null,
                'client_ip' => $geoContext['client_ip'],
                'geoip_context' => $geoContext['geoip_context'],
                'country_code' => $geoContext['country_code'],
            ]);

            Payment::query()->create([
                'public_id' => $paymentPublicId,
                'user_id' => $user->getKey(),
                'plan_id' => $plan->getKey(),
                'payment_intent_id' => $intent->getKey(),
                'provider_id' => $provider->getKey(),
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'status' => 'pending',
                'note' => $renewal
                    ? 'Automatic '.$providerCode.' renewal payment.'
                    : 'Legacy '.$providerCode.' webhook pending payment.',
                'client_ip' => $geoContext['client_ip'],
                'geoip_context' => $geoContext['geoip_context'],
                'country_code' => $geoContext['country_code'],
            ]);

            return $intent->fresh(['payment', 'provider', 'plan', 'user']);
        });
    }

    // PCI allows the leading six and trailing four; the rails mask the same way, and the
    // BIN is what lets a stored brand be audited later instead of being a guess forever.
    private function maskCard(string $digits): string
    {
        $digits = (string) preg_replace('/\D/', '', $digits);
        $last4 = substr($digits, -4);

        if ($last4 === '') {
            return '****';
        }

        return strlen($digits) >= 10
            ? substr($digits, 0, 6).'******'.$last4
            : '**** **** **** '.$last4;
    }

    // The column name promises a mask; the provider's response shape must not be what
    // decides whether one is applied. Keeping the leading 4 and trailing 2 digits is the
    // provider's own display convention, so re-masking an already-masked value is a no-op.
    private function maskPhone(?string $phone): ?string
    {
        $phone = trim((string) $phone);

        if ($phone === '') {
            return null;
        }

        $total = (int) preg_match_all('/\d/', $phone);
        $seen = 0;

        return preg_replace_callback(
            '/\d/',
            function (array $match) use (&$seen, $total): string {
                $seen++;

                return $seen <= 4 || $seen > $total - 2 ? $match[0] : '*';
            },
            $phone,
        );
    }

    // No Uzbek rail returns a brand and the domestic prefixes are outside ISO/IEC 7812, so
    // only the two every source agrees on are claimed; an unrecognised BIN stays null rather
    // than being guessed into a scheme that never owned it.
    private function detectCardType(string $digits): ?string
    {
        $digits = (string) preg_replace('/\D/', '', $digits);

        if (str_starts_with($digits, '8600')) {
            return 'uzcard';
        }

        if (str_starts_with($digits, '9860')) {
            return 'humo';
        }

        if (str_starts_with($digits, '561468')) {
            return 'uzcard';
        }

        if (str_starts_with($digits, '4')) {
            return 'visa';
        }

        if (strlen($digits) < 4) {
            return null;
        }

        $first2 = (int) substr($digits, 0, 2);
        $first4 = (int) substr($digits, 0, 4);

        return ($first2 >= 51 && $first2 <= 55) || ($first4 >= 2221 && $first4 <= 2720)
            ? 'mastercard'
            : null;
    }

    private function cardExpiry(string $expireDate): ?\Illuminate\Support\Carbon
    {
        $digits = preg_replace('/\D/', '', $expireDate);
        if (strlen($digits) < 4) {
            return null;
        }

        // Click uses MMYY.
        $month = (int) substr($digits, 0, 2);
        $year = (int) ('20'.substr($digits, 2, 2));
        if ($month < 1 || $month > 12) {
            return null;
        }

        return now()->setDate($year, $month, 1)->endOfMonth();
    }

    /**
     * Void a payment and notify the payer once. The notification is bound to the
     * pending -> failed transition so provider retries cannot re-send it.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function markPaymentFailed(?Payment $payment, array $attributes = []): void
    {
        if (! $payment instanceof Payment) {
            return;
        }

        $notify = $payment->status->canTransitionTo(PaymentStatus::Failed);
        $written = Payment::query()
            ->whereKey($payment->getKey())
            ->where('status', '!=', PaymentStatus::Paid->value)
            ->update(array_merge(['status' => PaymentStatus::Failed->value, 'updated_at' => now()], $attributes));
        $payment->refresh();

        if ($written === 0) {
            return;
        }

        if ($notify) {
            $this->failureMail->queue($payment);
            $this->notifyPaymentFailed($payment);
        }
    }

    private function notifyPaymentFailed(Payment $payment): void
    {
        $payment->loadMissing(['user', 'plan', 'provider']);
        $user = $payment->user;

        if (! $user instanceof User) {
            return;
        }

        $locale = $user->preferredLocale();
        $params = [
            'amount' => Money::fromMinor((int) $payment->amount_minor, (string) $payment->currency),
            'currency_code' => strtoupper(trim((string) $payment->currency)) ?: 'UZS',
            'currency' => Money::currencyLabel((string) $payment->currency, $locale),
            'plan' => $payment->plan?->name ?: __('billing.unknown_plan', [], $locale),
            'payment_id' => $payment->displayReference(),
            'provider' => $payment->provider?->displayName($locale) ?? __('billing.unknown_provider', [], $locale),
        ];
        $now = now();

        $notification = Notification::query()->create([
            'sender_type' => Notification::SENDER_TYPE_SYSTEM,
            'sender_id' => null,
            'type' => 'error',
            'title' => __('notifications.billing.payment_failed_title', [], $locale),
            'message' => __('notifications.billing.payment_failed_message', $params, $locale),
            'message_key' => 'notifications.billing.payment_failed_message',
            'params' => $params,
            'link' => Localization::appAbsoluteUrl(Localization::path('/pricing', $locale)),
            'created_at' => $now,
        ]);

        NotificationRecipient::query()->create([
            'notification_id' => $notification->getKey(),
            'user_id' => $user->getKey(),
            'created_at' => $now,
        ]);
    }

    /**
     * @param  array<string, mixed>  $charge
     * @return array<string, mixed>
     */
    private function safeCardChargePayload(array $charge): array
    {
        return [
            'provider' => 'click_card',
            'payment_id' => $charge['payment_id'] ?? null,
            'payment_status' => $charge['payment_status'] ?? null,
        ];
    }

    /**
     * @throws PromoLimitReachedException when the intent carries a promo whose limits
     *                                    are already exhausted — callers must void the
     *                                    intent and surface a provider-level failure.
     * @throws UpgradeCreditChangedException when an unpaid order's upgrade credit no longer
     *                                       stands.
     */
    public function confirmPaid(PaymentIntent $intent, string $externalId, array $providerPayload, bool $openOnly = false, ?bool &$settled = null, bool $charged = false): PaymentIntent
    {
        $settled = false;

        return DB::transaction(function () use ($intent, $externalId, $providerPayload, $openOnly, &$settled, $charged): PaymentIntent {
            $settled = false;
            $this->activeSubscriptionCache = [];
            $this->paidPeriodAmountCache = [];

            Payment::query()->where('payment_intent_id', $intent->getKey())->lockForUpdate()->first();

            $locked = PaymentIntent::query()
                ->with(['payment', 'plan', 'provider', 'user'])
                ->whereKey($intent->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            if ($locked->status === 'paid' || ($openOnly && ! in_array($locked->status, ['pending', 'expired'], true))) {
                return $locked;
            }

            $payment = $locked->payment
                ? Payment::query()
                    ->whereKey($locked->payment->getKey())
                    ->lockForUpdate()
                    ->firstOrFail()
                : Payment::query()->create([
                    'public_id' => (string) Str::ulid(),
                    'user_id' => $locked->user_id,
                    'plan_id' => $locked->plan_id,
                    'payment_intent_id' => $locked->getKey(),
                    'provider_id' => $locked->provider_id,
                    'amount_minor' => $locked->amount_minor,
                    'currency' => $locked->currency,
                    'status' => 'pending',
                    'client_ip' => $locked->client_ip,
                    'geoip_context' => $locked->geoip_context,
                ]);

            $taken = $charged
                || data_get($locked->metadata, 'charge_pending')
                || $locked->provider?->code === LemonSqueezyPaymentProvider::CODE;

            if ($taken
                && $locked->organization_subscription_id === null
                && ! User::query()->whereKey($locked->user_id)->lockForUpdate()->first() instanceof User) {
                $this->recordChargeForClosedAccount($locked, $payment, $externalId, $providerPayload);
                $settled = true;

                return $locked->fresh(['payment', 'plan', 'provider']);
            }

            $renewingBeside = $locked->organization_subscription_id === null
                && in_array((string) $locked->provider?->code, self::SIBLING_BOOKABLE_PROVIDERS, true)
                    ? $this->renewingProviderSubscription((int) $locked->user_id)
                    : null;

            // A team intent buys a licence, not a personal subscription: the seat rows
            // it creates are owned by OrganizationLicenceService.
            $subscription = null;

            $activation = null;
            $licenceDeferred = false;

            if ($locked->organization_subscription_id === null) {
                $subscription = $this->activateSubscription($locked, $activation, (bool) $taken);
            } else {
                $this->activateOrganizationLicence($locked, $payment);
                $activation = $this->licenceActivation($payment);
                $licenceDeferred = filled(data_get($locked->metadata, 'licence_activation_error'));
            }

            $locked->forceFill([
                'status' => 'paid',
                'subscription_id' => $subscription?->getKey(),
                'confirmed_at' => now(),
                'metadata' => array_merge($locked->metadata ?: [], [
                    'provider_payload' => $providerPayload,
                ]),
            ])->save();

            $paymentAttributes = [
                'status' => 'paid',
                'subscription_id' => $subscription?->getKey(),
                'organization_subscription_id' => $locked->organization_subscription_id,
                'seats' => $locked->seats,
                'external_transaction_id' => $externalId,
            ];

            if ($payment->settlement === null) {
                $paymentAttributes += app(PaymentSettlementCalculator::class)->settle(
                    (string) $locked->provider?->code,
                    (int) $payment->amount_minor,
                    $providerPayload,
                );
            }

            if ($payment->client_ip === null && $locked->client_ip !== null) {
                $paymentAttributes['client_ip'] = $locked->client_ip;
            }

            if ($payment->geoip_context === null && is_array($locked->geoip_context)) {
                $paymentAttributes['geoip_context'] = $locked->geoip_context;
            }

            if (isset($activation['period'])) {
                [$paymentAttributes['period_starts_at'], $paymentAttributes['period_ends_at']] = $activation['period'];
            }

            $payment->forceFill($paymentAttributes)->save();

            if ($renewingBeside instanceof Subscription) {
                Log::error('billing.checkout.charge_beside_provider_renewal', [
                    'payment_id' => $payment->getKey(),
                    'subscription_id' => $renewingBeside->getKey(),
                ]);
                $this->events->record(
                    PaymentEvent::CHARGE_BESIDE_PROVIDER_RENEWAL,
                    PaymentEvent::SEVERITY_ERROR,
                    payment: $payment,
                    intent: $locked,
                    subscription: $renewingBeside,
                    amountMinor: (int) $payment->amount_minor,
                    externalId: $externalId,
                );
            }

            $creditWithheld = ($activation['mode'] ?? null) === 'withheld';

            if ($creditWithheld) {
                $locked->forceFill([
                    'metadata' => array_merge($locked->metadata ?: [], [self::ACTIVATION_WITHHELD => true]),
                ])->save();
                Log::error('billing.checkout.upgrade_credit_withheld', [
                    'payment_intent_id' => $locked->getKey(),
                    'payment_id' => $payment->getKey(),
                ]);
                $this->events->record(
                    PaymentEvent::UPGRADE_CREDIT_WITHHELD,
                    PaymentEvent::SEVERITY_ERROR,
                    payment: $payment,
                    intent: $locked,
                    amountMinor: (int) $payment->amount_minor,
                    externalId: $externalId,
                );
            } else {
                try {
                    $this->recordPromoRedemption($locked, $payment);
                } catch (PromoLimitReachedException $exception) {
                    if ($locked->provider?->code !== LemonSqueezyPaymentProvider::CODE) {
                        throw $exception;
                    }
                }
            }

            // The staged offer, if this order carried one, is recorded as sold inside the same
            // confirmation: left open it would be quoted again on the next page render and the
            // per-user limit would throw out of that render.
            if (! $creditWithheld) {
                app(PremiumOfferService::class)->settleForIntent((int) $locked->getKey());
            }

            // A named renewal that settled unrenewable granted nothing: telling the
            // buyer "activated" or counting a renewal would publish a grant that never
            // happened. The payment, receipt and error log still record the money.
            $renewalRefused = $locked->organization_subscription_id === null
                && $subscription === null
                && (int) data_get($locked->metadata, 'renewal_subscription_id') > 0;

            if ($creditWithheld) {
                $this->notifyPaymentNotActivated($locked, 'notifications.billing.payment_withheld');
            } elseif ($licenceDeferred) {
                $this->notifyPaymentNotActivated($locked, 'notifications.billing.payment_licence_deferred');
            } elseif (! $renewalRefused) {
                $this->notifyPaymentSuccess($locked, $activation);
            }

            DB::afterCommit(function () use ($locked, $renewalRefused, $creditWithheld): void {
                $this->analytics->recordUserEvent(
                    DailyAnalyticsService::EVENT_PAYMENT_SUCCESS,
                    $locked->user,
                    (string) ($locked->provider?->code ?? ''),
                );

                $changeType = (string) data_get($locked->metadata, 'change_type', 'new');
                if (! $renewalRefused && ! $creditWithheld && in_array($changeType, ['renewal', 'upgrade', 'upgrade_uncredited', 'downgrade'], true)) {
                    $this->analytics->recordUserEvent(
                        DailyAnalyticsService::EVENT_SUBSCRIPTION_RENEWED,
                        $locked->user,
                        $changeType,
                    );
                }

                if (! $creditWithheld && (int) data_get($locked->metadata, 'promo.id') > 0) {
                    $this->analytics->recordUserEvent(
                        DailyAnalyticsService::EVENT_PROMO_APPLIED,
                        $locked->user,
                        (string) data_get($locked->metadata, 'promo.code', ''),
                    );
                }
            });

            if (! $creditWithheld && ! $licenceDeferred) {
                $paymentId = (int) $payment->getKey();
                DB::afterCommit(fn () => SendPaymentReceiptEmailJob::dispatch($paymentId));
            }

            $settled = true;

            return $locked->fresh(['payment', 'plan', 'provider']) ?? $locked;
        }, 3);
    }

    /**
     * @param  array<string, mixed>  $providerPayload
     */
    private function recordChargeForClosedAccount(PaymentIntent $intent, Payment $payment, string $externalId, array $providerPayload): void
    {
        $intent->forceFill([
            'status' => 'paid',
            'confirmed_at' => now(),
            'metadata' => array_merge(
                $intent->metadata ?: [],
                ['provider_payload' => $providerPayload, self::CLOSED_ACCOUNT_CHARGE => true],
                data_get($intent->metadata, 'charge_pending') ? ['charge_pending' => false] : [],
            ),
        ])->save();

        $attributes = ['status' => 'paid', 'external_transaction_id' => $externalId];

        if ($payment->settlement === null) {
            $attributes += app(PaymentSettlementCalculator::class)->settle(
                (string) $intent->provider?->code,
                (int) $payment->amount_minor,
                $providerPayload,
            );
        }

        $payment->forceFill($attributes)->save();

        Log::error('billing.checkout.charge_for_closed_account', [
            'payment_intent_id' => $intent->getKey(),
            'payment_id' => $payment->getKey(),
        ]);
        $this->events->record(
            PaymentEvent::CHARGE_FOR_CLOSED_ACCOUNT,
            PaymentEvent::SEVERITY_ERROR,
            payment: $payment,
            intent: $intent,
            amountMinor: (int) $payment->amount_minor,
            externalId: $externalId,
            context: ['action' => 'refund_by_operator'],
        );
    }

    public function expireOrdersFor(int $userId): void
    {
        PaymentIntent::query()
            ->where('user_id', $userId)
            ->where('status', 'pending')
            ->get()
            ->reject(fn (PaymentIntent $intent): bool => (bool) data_get($intent->metadata, 'charge_pending'))
            ->each(fn (PaymentIntent $intent): bool => $this->expireOpenOrder($intent));
    }

    private function expireOpenOrder(PaymentIntent $intent): bool
    {
        return DB::transaction(function () use ($intent): bool {
            $payment = Payment::query()->where('payment_intent_id', $intent->getKey())->lockForUpdate()->first();

            if (PaymentIntent::query()
                ->whereKey($intent->getKey())
                ->where('status', 'pending')
                ->update(['status' => 'expired']) === 0) {
                return false;
            }

            if ($payment instanceof Payment) {
                Payment::query()
                    ->whereKey($payment->getKey())
                    ->where('status', PaymentStatus::Pending->value)
                    ->update(['status' => PaymentStatus::Expired->value]);
            }

            return true;
        }, 3);
    }

    public function campaignServes(Plan $plan, ?string $providerCode): bool
    {
        $requested = $this->normalizeProvider((string) $providerCode);
        $code = $requested !== '' ? $requested : $this->defaultProvider();

        return $this->campaigns->appliesToProvider($code) && ! $this->resolvedPrice($plan, $code)['absolute'];
    }

    /**
     * One hold, one payable campaign-priced order. Two tabs each mint their own intent and
     * each link stays payable for the intent's own hour, so without this the ten-minute window
     * multiplies into as many campaign-priced charges as the buyer can open tabs.
     */
    private function expireOtherPendingCampaignIntents(User $user, PaymentIntent $keep): void
    {
        PaymentIntent::query()
            ->where('user_id', $user->getKey())
            ->whereKeyNot($keep->getKey())
            ->where('status', 'pending')
            ->whereNull('organization_subscription_id')
            ->where('metadata->campaign_discount_minor', '>', 0)
            ->get()
            ->reject(fn (PaymentIntent $intent): bool => (bool) data_get($intent->metadata, 'charge_pending'))
            ->each(function (PaymentIntent $intent): void {
                if (! $this->expireOpenOrder($intent)) {
                    return;
                }

                Log::info('billing.campaign.pending_intent_superseded', [
                    'user_id' => (int) $intent->user_id,
                    'payment_intent_id' => (int) $intent->getKey(),
                ]);
            });
    }

    public function expirePendingIntents(): int
    {
        $expired = 0;

        PaymentIntent::query()
            ->where('status', 'pending')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->chunkById(100, function (Collection $intents) use (&$expired): void {
                foreach ($intents as $intent) {
                    $expired += $this->expireOpenOrder($intent) ? 1 : 0;
                }
            });

        return $expired;
    }

    public function normalizeProvider(string $provider): string
    {
        return strtolower(trim($provider));
    }

    public function providerMerchantReference(PaymentIntent $intent): string
    {
        $reference = trim((string) data_get($intent->metadata, 'merchant_reference', $intent->public_id));

        return $reference !== '' ? $reference : trim((string) $intent->public_id);
    }

    public function resolveIntentByPublicId(string $publicId, array $providerCodes, array $statuses = ['pending', 'paid']): ?PaymentIntent
    {
        $reference = trim($publicId);

        if ($reference === '') {
            return null;
        }

        return PaymentIntent::query()
            ->with(['payment', 'provider', 'plan', 'user'])
            ->where('public_id', $reference)
            ->when($statuses !== [], fn ($query) => $query->whereIn('status', $statuses))
            ->whereHas('provider', fn ($query) => $query->whereIn('code', $providerCodes))
            ->first();
    }

    public function amountMatches(PaymentIntent $intent, int|float|string $providedAmount): bool
    {
        return Money::toMinor($providedAmount) === (int) $intent->amount_minor;
    }

    public function intentMatchesProviderBinding(
        PaymentIntent $intent,
        string $providerCode,
        array $observedBinding,
        int|float|string|null $providedAmount = null,
    ): bool {
        $intent->loadMissing('provider');

        if (! $intent->provider || $intent->provider->code !== $providerCode) {
            return false;
        }

        if ($providedAmount !== null && ! $this->amountMatches($intent, $providedAmount)) {
            return false;
        }

        $expectedBinding = data_get($intent->metadata, 'provider_binding');
        $expected = is_array($expectedBinding) ? $expectedBinding : [];
        $expectedReference = trim((string) data_get($intent->metadata, 'merchant_reference', $intent->public_id));
        $expectedPublicId = trim((string) $intent->public_id);

        $normalizedObserved = collect($observedBinding)
            ->mapWithKeys(function (mixed $value, mixed $key): array {
                return [strtolower(trim((string) $key)) => trim((string) $value)];
            })
            ->filter(fn (string $value): bool => $value !== '')
            ->all();

        return match ($providerCode) {
            'click', 'click_card' => $this->bindingValuesAllMatch(
                [
                    trim((string) ($expected['merchant_trans_id'] ?? '')),
                    trim((string) ($expected['transaction_param'] ?? '')),
                    trim((string) ($expected['order_id'] ?? '')),
                    $expectedReference,
                    $expectedPublicId,
                ],
                [
                    $normalizedObserved['merchant_trans_id'] ?? '',
                ],
            ),
            'paynet' => $this->bindingValuesAllMatch(
                [
                    trim((string) ($expected['account'] ?? '')),
                    trim((string) ($expected['order_id'] ?? '')),
                    $expectedReference,
                    $expectedPublicId,
                ],
                [
                    $normalizedObserved['account'] ?? '',
                    $normalizedObserved['order_id'] ?? '',
                    $normalizedObserved['payment_intent_id'] ?? '',
                    $normalizedObserved['payment_intent'] ?? '',
                    $normalizedObserved['intent'] ?? '',
                    $normalizedObserved['merchant_trans_id'] ?? '',
                ],
            ),
            'lemon_squeezy' => $this->lemonSqueezyBindingMatches(
                $intent,
                $expected,
                $expectedPublicId,
                $normalizedObserved,
            ),
            default => $this->bindingValuesAllMatch(
                [$expectedReference, $expectedPublicId],
                array_values($normalizedObserved),
            ),
        };
    }

    /**
     * The hosted checkout carries `{intent, user, plan}`; all three must match, and an
     * absent one refuses. The order id is never part of the binding because the provider
     * mints it after the buyer commits.
     *
     * @param  array<string, mixed>  $expected
     * @param  array<string, string>  $observed
     */
    private function lemonSqueezyBindingMatches(
        PaymentIntent $intent,
        array $expected,
        string $expectedPublicId,
        array $observed,
    ): bool {
        $expectedIntent = trim((string) ($expected['intent'] ?? '')) ?: $expectedPublicId;
        $observedIntent = $observed['intent'] ?? '';

        if ($expectedIntent === '' || $observedIntent === '' || ! hash_equals($expectedIntent, $observedIntent)) {
            return false;
        }

        $intent->loadMissing('plan');
        $expectedUser = trim((string) $intent->user_id);
        $expectedPlan = strtolower(trim((string) $intent->plan?->code));
        $observedUser = $observed['user'] ?? '';
        $observedPlan = strtolower($observed['plan'] ?? '');

        if ($expectedUser === '' || $expectedPlan === '' || $observedUser === '' || $observedPlan === '') {
            return false;
        }

        return hash_equals($expectedUser, $observedUser) && hash_equals($expectedPlan, $observedPlan);
    }

    public function rememberProviderBinding(PaymentIntent $intent, array $binding): PaymentIntent
    {
        $cleanBinding = collect($binding)
            ->mapWithKeys(function (mixed $value, mixed $key): array {
                return [trim((string) $key) => is_scalar($value) || $value === null ? trim((string) $value) : $value];
            })
            ->filter(function (mixed $value): bool {
                return is_array($value) || $value !== '';
            })
            ->all();

        if ($cleanBinding === []) {
            return $intent;
        }

        $metadata = $intent->metadata ?: [];
        $metadata['provider_binding'] = array_merge(
            is_array($metadata['provider_binding'] ?? null) ? $metadata['provider_binding'] : [],
            $cleanBinding,
        );

        $intent->forceFill([
            'metadata' => $metadata,
        ])->save();

        return $intent->fresh(['payment', 'provider', 'plan', 'user']);
    }

    public function syncProviderTransaction(PaymentIntent $intent, string $providerCode, string $externalId, string $status, array $payload = []): PaymentTransaction
    {
        $intent->loadMissing(['payment', 'provider']);

        $provider = $intent->provider;
        $reference = trim($externalId);

        if ($reference === '') {
            throw new \InvalidArgumentException('External transaction id is required.');
        }

        if (! $provider || $provider->code !== $providerCode) {
            throw new \InvalidArgumentException('Payment intent provider mismatch.');
        }

        return PaymentTransaction::query()->updateOrCreate(
            [
                'provider_id' => $provider->getKey(),
                'external_id' => $reference,
            ],
            [
                'payment_id' => $intent->payment?->getKey(),
                'type' => 'charge',
                'status' => $status,
                'amount_minor' => $intent->amount_minor,
                'payload' => $this->safeProviderPayload($payload),
            ],
        );
    }

    private function resolvePromo(string $code, Plan $plan, User $user): PromoCode
    {
        $promo = PromoCode::query()
            ->with('plans:id')
            ->where('code', $code)
            ->first();

        if (! $promo || ! $promo->is_active) {
            throw ValidationException::withMessages(['promo_code' => __('billing.errors.promo_invalid')]);
        }

        // A code minted for a staged offer belongs to the buyer it was granted to (owner,
        // 2026-12-04). Nothing shows that code to anyone, and no promo input is long enough to
        // carry it, but the binding is here rather than in those two facts: a fourth entry point
        // or a widened input would otherwise turn every outstanding code into a transferable one.
        $grantee = DB::table('premium_offers')
            ->where('promo_code_id', $promo->getKey())
            ->value('user_id');

        if ($grantee !== null && (int) $grantee !== (int) $user->getKey()) {
            throw ValidationException::withMessages(['promo_code' => __('billing.errors.promo_invalid')]);
        }

        if ($promo->starts_at && $promo->starts_at->isFuture()) {
            throw ValidationException::withMessages(['promo_code' => __('billing.errors.promo_inactive')]);
        }

        if ($promo->ends_at && $promo->ends_at->isPast()) {
            throw ValidationException::withMessages(['promo_code' => __('billing.errors.promo_expired')]);
        }

        if ($promo->max_uses !== null && (int) $promo->uses_count >= (int) $promo->max_uses) {
            throw ValidationException::withMessages(['promo_code' => __('billing.errors.promo_limit')]);
        }

        if ($promo->plans->isNotEmpty() && ! $promo->plans->contains('id', $plan->id)) {
            throw ValidationException::withMessages(['promo_code' => __('billing.errors.promo_plan')]);
        }

        $usedByUser = PromoCodeRedemption::query()
            ->where('promo_code_id', $promo->id)
            ->where('user_id', $user->id)
            ->count();

        if ($usedByUser >= max(1, (int) $promo->per_user_limit)) {
            throw ValidationException::withMessages(['promo_code' => __('billing.errors.promo_user_limit')]);
        }

        return $promo;
    }

    /**
     * The smallest amount {@see self::WHOLE_UNIT_PROVIDERS} can carry, in minor units: one
     * soum there, one tiyin everywhere else.
     */
    private function quoteUnitMinor(string $providerCode): int
    {
        return in_array(strtolower(trim($providerCode)), self::WHOLE_UNIT_PROVIDERS, true) ? 100 : 1;
    }

    /**
     * Floored, never rounded to nearest: an addition floored is the buyer's own gain, and a
     * deduction floored stays at or under the line the breakdown shows, so no term of the
     * quote can grow past the figure it was displayed as and the total can only move up.
     */
    private function toQuoteUnit(int $amountMinor, int $unitMinor): int
    {
        return $unitMinor <= 1 ? $amountMinor : intdiv(max(0, $amountMinor), $unitMinor) * $unitMinor;
    }

    private function discountAmountMinor(PromoCode $promo, int $amountMinor): int
    {
        if ($promo->type === 'fixed') {
            return min($amountMinor, max(0, (int) $promo->value_minor));
        }

        $basisPoints = max(0, min(10000, (int) $promo->value_minor));

        return intdiv(($amountMinor * $basisPoints) + 5000, 10000);
    }

    /**
     * The delta a rail adds to `plans.price_minor`. An absent row reads as no markup so
     * the pricing page still renders; the rail that owns the row refuses its own checkout
     * when the row is missing rather than charging the domestic price.
     */
    private function providerMarkupAmountMinor(Plan $plan, string $providerCode): int
    {
        $planId = (int) $plan->getKey();
        $cacheKey = $planId.':'.$providerCode;

        if (! array_key_exists($cacheKey, $this->providerMarkupCache)) {
            $price = PlanProviderPrice::forPlan($planId, $providerCode);
            $this->providerMarkupCache[$cacheKey] = $price === null ? 0 : max(0, (int) $price->markup_minor);
        }

        return $this->providerMarkupCache[$cacheKey];
    }

    private function provider(string $providerCode): PaymentProvider
    {
        if (! $this->isProviderAvailable($providerCode)) {
            throw ValidationException::withMessages(['payment_method' => __('billing.errors.provider_not_configured')]);
        }

        $provider = PaymentProvider::query()->firstOrCreate(
            ['code' => $providerCode],
            ['name' => self::PROVIDERS[$providerCode] ?? $providerCode, 'is_active' => false],
        );

        if (! $provider->is_active) {
            throw ValidationException::withMessages(['payment_method' => __('billing.errors.provider_not_configured')]);
        }

        return $provider;
    }

    /**
     * The rails a purchase may enter, in the configured order and in no other. Every caller that
     * resolves an amount or refuses a rail reads this one: `defaultProvider()`, whose fallback a
     * quote without a named rail lands on, and `resolveRequestedProvider()`. Only the two
     * presentation callers — `providerOptions()` and `checkoutDefaultProvider()` — put it through
     * `orderedByCountry()`, so a visitor's country can move what is shown and never what is charged
     * (`reports/checkout-rail-selection-20261112/2026-11-12-security.md` SEC-01).
     *
     * @return array<int, string>
     */
    private function availableProviderCodes(): array
    {
        return collect(config('edugames.payments.providers_order', array_keys(self::PROVIDERS)))
            ->map(fn (string $code): string => $this->normalizeProvider($code))
            ->filter(fn (string $code): bool => isset(self::PROVIDERS[$code]) && $this->isProviderAvailable($code))
            ->values()
            ->all();
    }

    /**
     * A local rail charges a local card: a visitor resolved outside Uzbekistan is offered the
     * international rail first and the local ones after it. Order only, so every rail stays
     * offered and selectable and nothing about the charge changes.
     *
     * @param  array<int, string>  $codes
     * @return array<int, string>
     */
    private function orderedByCountry(array $codes, ?string $country = null): array
    {
        if (! $this->prefersInternationalRail($country)) {
            return $codes;
        }

        $international = array_values(array_filter(
            $codes,
            static fn (string $code): bool => in_array($code, self::INTERNATIONAL_PROVIDERS, true),
        ));

        return array_merge($international, array_values(array_filter(
            $codes,
            static fn (string $code): bool => ! in_array($code, self::INTERNATIONAL_PROVIDERS, true),
        )));
    }

    /**
     * The country this request would be charged from, read through `purchaseCountry()` — the
     * one resolver the intent it may create is stamped with, never a second one. An
     * unresolved or absent answer is the local country, so a visitor this cannot place
     * keeps the shipped order.
     */
    private function requestCountry(): string
    {
        return $this->requestCountryCache ??= $this->purchaseCountry(request()->ip()) ?? self::LOCAL_COUNTRY;
    }

    /**
     * The one country decision behind both the rail order and the rail the checkout page
     * arrives with, so a single flag governs both and they can never disagree. An explicit
     * `$country` is what the pricing page already resolved for this visitor; otherwise the
     * request is read once through `requestCountry()`.
     */
    private function prefersInternationalRail(?string $country = null): bool
    {
        if (! (bool) config('edugames.payments.rail_order_by_country_enabled', true)) {
            return false;
        }

        if ($country !== null && trim($country) === '') {
            return false;
        }

        $resolved = $country === null ? $this->requestCountry() : strtoupper(trim($country));

        if ($resolved === RequestCountry::UNRESOLVED) {
            $resolved = self::LOCAL_COUNTRY;
        }

        return $resolved !== self::LOCAL_COUNTRY;
    }

    public function isProviderAvailable(string $providerCode): bool
    {
        if (array_key_exists($providerCode, $this->providerAvailabilityCache)) {
            return $this->providerAvailabilityCache[$providerCode];
        }

        if (! $this->hasProviderConfig($providerCode)) {
            return $this->providerAvailabilityCache[$providerCode] = false;
        }

        // An absent row is not an activation: only an operator's `is_active` flip may
        // open a rail, so a database missing the row sells nothing on it.
        $provider = PaymentProvider::query()->where('code', $providerCode)->first();

        return $this->providerAvailabilityCache[$providerCode] = $provider !== null && (bool) $provider->is_active;
    }

    /**
     * Whether a rail's credentials are complete, independent of its `is_active` row. This is the
     * question `billing:open-rail` has to answer *before* it writes that row, and
     * {@see isProviderAvailable()} cannot answer it: that one reads the row the command is about
     * to change, so it is false for every rail that is not open yet.
     */
    public function providerConfigIsComplete(string $providerCode): bool
    {
        return $this->hasProviderConfig($providerCode);
    }

    private function hasProviderConfig(string $providerCode): bool
    {
        // One provider code, several stores: the rail is purchasable only while every
        // store it holds is complete, because a half-written stanza would otherwise be
        // offered in the radio list and throw on the first checkout it is chosen for.
        if ($providerCode === 'lemon_squeezy') {
            return trim((string) config('edugames.payments.lemon_squeezy.api_url')) !== ''
                && LemonSqueezyStores::configured() !== []
                && LemonSqueezyStores::incomplete() === [];
        }

        // `secret_key` and `merchant_user_id` are capture credentials, not checkout ones: without
        // them the card still renders and the buyer still pays, and only the callback fails. They
        // belong in this set so a rail cannot report purchasable while its money path is dead.
        $required = match ($providerCode) {
            'click' => [
                'edugames.payments.click.service_id',
                'edugames.payments.click.merchant_id',
                'edugames.payments.click.checkout_url',
                'edugames.payments.click.secret_key',
            ],
            'click_card' => [
                'edugames.payments.click.service_id',
                'edugames.payments.click.merchant_id',
                'edugames.payments.click.card_widget_url',
                'edugames.payments.click.secret_key',
                'edugames.payments.click.merchant_user_id',
            ],
            'paynet' => [
                'edugames.payments.paynet.checkout_url',
                'edugames.payments.paynet.basic_auth_username',
                'edugames.payments.paynet.basic_auth_password',
                // Required on its own, not through the `merchant_code ?: service_id` pair the
                // checkout URL uses: `PaynetWebhookService::validateServiceId()` reads this key
                // alone and answers 305 to every callback while it is empty, so a deployment
                // carrying only a merchant code renders a card whose capture can never land.
                'edugames.payments.paynet.service_id',
            ],
            default => [],
        };

        return collect($required)->every(function (string $key): bool {
            return trim((string) config($key)) !== '';
        });
    }

    private function providerCheckout(PaymentIntent $intent, string $providerCode): array
    {
        $provider = match ($providerCode) {
            'paynet' => new PaynetPaymentProvider,
            'click' => new ClickPaymentProvider,
            'click_card' => new ClickPaymentProvider(true),
            'lemon_squeezy' => app(LemonSqueezyPaymentProvider::class),
            default => throw ValidationException::withMessages(['payment_method' => __('billing.errors.provider_not_configured')]),
        };

        return $this->checkoutViaProvider($provider, $intent);
    }

    private function checkoutViaProvider(PaymentProviderContract $provider, PaymentIntent $intent): array
    {
        return $provider->checkout($intent, $this);
    }

    public function paynetCheckout(PaymentIntent $intent): array
    {
        $intent->loadMissing('user');
        $subscriberId = $this->providerUsername($intent);
        $endpoint = $this->paynetEndpoint();

        $intent = $this->rememberProviderBinding($intent, [
            'account' => $subscriberId,
            'order_id' => $subscriberId,
            'username' => $subscriberId,
        ]);

        return $this->paynetCheckoutUrl($intent, $subscriberId, $endpoint);
    }

    /**
     * @return array{merchant_code:string, base_url:string}
     */
    private function paynetEndpoint(): array
    {
        $merchantCode = trim((string) (config('edugames.payments.paynet.merchant_code') ?: config('edugames.payments.paynet.service_id')));
        $baseUrl = trim((string) config('edugames.payments.paynet.checkout_url'));

        if ($merchantCode === '' || $baseUrl === '') {
            throw ValidationException::withMessages(['payment_method' => __('billing.errors.provider_not_configured')]);
        }

        return ['merchant_code' => $merchantCode, 'base_url' => $baseUrl];
    }

    /**
     * @param  array{merchant_code:string, base_url:string}  $endpoint
     * @return array<string, mixed>
     */
    private function paynetCheckoutUrl(PaymentIntent $intent, string $subscriberId, array $endpoint): array
    {
        return [
            'type' => 'redirect',
            'url' => $this->appendQuery($endpoint['base_url'], [
                'm' => $endpoint['merchant_code'],
                'amount' => $this->paynetProviderAmount($intent->amount_minor),
                'order_id' => $subscriberId,
                'account' => $subscriberId,
                'username' => $subscriberId,
            ]),
        ];
    }

    public function clickCheckout(PaymentIntent $intent, bool $cardWidget): array
    {
        $intent->loadMissing('user');
        $endpoint = $this->clickEndpoint($cardWidget);
        $subscriberId = $this->providerUsername($intent);

        $intent = $this->rememberProviderBinding($intent, [
            'merchant_trans_id' => $subscriberId,
            'transaction_param' => $subscriberId,
            'order_id' => $subscriberId,
            'account' => $subscriberId,
            'username' => $subscriberId,
        ]);

        return $this->clickCheckoutUrl($intent, $subscriberId, $cardWidget, $endpoint);
    }

    /**
     * @return array{service_id:string, merchant_id:string, base_url:string, merchant_user_id:string}
     */
    private function clickEndpoint(bool $cardWidget): array
    {
        $serviceId = trim((string) config('edugames.payments.click.service_id'));
        $merchantId = trim((string) config('edugames.payments.click.merchant_id'));
        $baseUrl = trim((string) config($cardWidget
            ? 'edugames.payments.click.card_widget_url'
            : 'edugames.payments.click.checkout_url'));

        if ($serviceId === '' || $merchantId === '' || $baseUrl === '') {
            throw ValidationException::withMessages(['payment_method' => __('billing.errors.provider_not_configured')]);
        }

        return [
            'service_id' => $serviceId,
            'merchant_id' => $merchantId,
            'base_url' => $baseUrl,
            'merchant_user_id' => trim((string) config('edugames.payments.click.merchant_user_id')),
        ];
    }

    /**
     * @param  array{service_id:string, merchant_id:string, base_url:string, merchant_user_id:string}  $endpoint
     * @return array<string, mixed>
     */
    private function clickCheckoutUrl(PaymentIntent $intent, string $subscriberId, bool $cardWidget, array $endpoint): array
    {
        $serviceId = $endpoint['service_id'];
        $merchantId = $endpoint['merchant_id'];
        $baseUrl = $endpoint['base_url'];
        $merchantUserId = $endpoint['merchant_user_id'];

        $query = [
            'service_id' => $serviceId,
            'merchant_id' => $merchantId,
            'amount' => $this->clickProviderAmount($intent->amount_minor),
            'transaction_param' => $subscriberId,
            'merchant_trans_id' => $subscriberId,
            'account' => $subscriberId,
            'username' => $subscriberId,
            'order_id' => $subscriberId,
            'return_url' => route('payments.return', [
                'locale' => app()->getLocale(),
                'provider' => $cardWidget ? 'click_card' : 'click',
                'intent' => $intent->public_id,
            ]),
        ];

        if ($merchantUserId !== '') {
            $query['merchant_user_id'] = $merchantUserId;
        }

        if ($cardWidget) {
            $query['payment_method'] = 'card';
        }

        $result = [
            'type' => $cardWidget ? 'widget' : 'redirect',
            'url' => $this->appendQuery($baseUrl, $query),
        ];

        if ($cardWidget) {
            $result['script_url'] = trim((string) config('edugames.payments.click.card_widget_script_url'));
            $result['payload'] = [
                'service_id' => $serviceId,
                'merchant_id' => $merchantId,
                'amount' => $this->clickProviderAmount($intent->amount_minor),
                'transaction_param' => $subscriberId,
                'merchant_trans_id' => $subscriberId,
                'merchant_user_id' => $merchantUserId,
                'account' => $subscriberId,
                'username' => $subscriberId,
                'order_id' => $subscriberId,
                'return_url' => $query['return_url'],
            ];
        }

        return $result;
    }

    /**
     * The newest unfinished payment this buyer may re-open. Only a rail whose checkout is a
     * link this platform can rebuild from the reference it already sent qualifies: a saved-card
     * intent is a charge in flight, and the international rail's link lives at the provider.
     */
    public function resumableIntentFor(User $user): ?PaymentIntent
    {
        $intent = PaymentIntent::query()
            ->with(['plan', 'provider', 'payment', 'user'])
            ->where('user_id', $user->getKey())
            ->where('status', 'pending')
            ->where('expires_at', '>', now())
            ->whereNull('organization_subscription_id')
            ->whereHas('provider', fn (Builder $query) => $query->whereIn('code', self::RESUMABLE_PROVIDERS))
            ->latest('id')
            ->first();

        return $intent instanceof PaymentIntent && $this->intentIsResumable($intent) ? $intent : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function resumeCheckout(PaymentIntent $intent): array
    {
        $intent->loadMissing(['plan', 'provider', 'payment', 'user']);

        if (! $this->intentIsResumable($intent)) {
            throw ValidationException::withMessages([
                'intent' => __(match (true) {
                    in_array((string) $intent->status, ['pending', 'expired', 'cancelled', 'failed'], true) && $this->chargeMayBeInFlight($intent) => 'billing.result.pending.message',
                    (string) $intent->status === 'pending' && $this->refusesBesideProviderRenewal($intent) => 'billing.errors.provider_subscription_active',
                    $this->purchaseSettledSince($intent) => 'billing.errors.order_overtaken',
                    default => 'billing.errors.payment_session_expired',
                }, ['link' => __('billing.history_title')]),
            ]);
        }

        $reference = (string) $this->resumeReference($intent);

        return (string) $intent->provider?->code === 'paynet'
            ? $this->paynetCheckoutUrl($intent, $reference, $this->paynetEndpoint())
            : $this->clickCheckoutUrl($intent, $reference, false, $this->clickEndpoint(false));
    }

    public function isResumable(PaymentIntent $intent): bool
    {
        $intent->loadMissing(['provider', 'payment']);

        return $this->intentIsResumable($intent);
    }

    private function intentIsResumable(PaymentIntent $intent): bool
    {
        $code = (string) $intent->provider?->code;

        if (! in_array($code, self::RESUMABLE_PROVIDERS, true)
            || (string) $intent->status !== 'pending'
            || $intent->organization_subscription_id !== null
            || $intent->expires_at === null
            || $intent->expires_at->isPast()
            || ! $this->isProviderAvailable($code)
            || $this->resumeReference($intent) === null
            || $this->purchaseSettledSince($intent)
            || $this->refusesUpgradeCredit($intent)
            || $this->promoSpent($intent)
            || $this->campaignIntentOutsideHold($intent)
            || $this->purchaseRefusedNow($intent)) {
            return false;
        }

        // A rail that has already opened a transaction against this reference holds the
        // payment: re-opening the link would start a second one for the same purchase.
        return ! $this->chargeMayBeInFlight($intent);
    }

    public function returnState(PaymentIntent $intent): string
    {
        $intent->loadMissing(['provider', 'payment']);
        $status = (string) $intent->status;

        $code = (string) $intent->provider?->code;

        if (! in_array($code, self::SIBLING_BOOKABLE_PROVIDERS, true)
            || $intent->organization_subscription_id !== null) {
            return $status;
        }

        $refused = $status === 'pending'
            && in_array($code, self::RESUMABLE_PROVIDERS, true)
            && ($this->refusesUpgradeCredit($intent) || $this->promoSpent($intent));

        if ($this->chargeMayBeInFlight($intent)) {
            return 'pending';
        }

        if ($status === 'pending' && $this->refusesBesideProviderRenewal($intent)) {
            return 'renewing';
        }

        if ($this->purchaseSettledSince($intent)) {
            return 'overtaken';
        }

        return $refused ? 'expired' : $status;
    }

    public function chargeMayBeInFlight(PaymentIntent $intent): bool
    {
        if ((string) $intent->status === 'pending' && $this->hasChargeTransaction($intent)) {
            return true;
        }

        if (PaymentIntent::query()
            ->where('user_id', $intent->user_id)
            ->whereNull('organization_subscription_id')
            ->chargeUnsettled()
            ->exists()) {
            return true;
        }

        return PaymentTransaction::query()
            ->where('type', 'charge')
            ->where('status', 'prepared')
            ->where('created_at', '>=', now()->subHours(self::CHARGE_IN_FLIGHT_HOURS))
            ->whereIn('payment_id', Payment::query()
                ->where('user_id', $intent->user_id)
                ->whereNull('organization_subscription_id')
                ->where('status', '!=', 'paid')
                ->select('id'))
            ->exists();
    }

    public function openChargeIntentFor(User $user): ?PaymentIntent
    {
        return PaymentIntent::query()
            ->with(['plan', 'provider'])
            ->where('user_id', $user->getKey())
            ->whereNull('organization_subscription_id')
            ->whereHas('provider', fn (Builder $query) => $query->whereIn('code', self::SIBLING_BOOKABLE_PROVIDERS))
            ->where(fn (Builder $open) => $open
                ->where(fn (Builder $unsettled) => $unsettled->chargeUnsettled())
                ->orWhereHas('payment', fn (Builder $payment) => $payment
                    ->whereNotIn('status', [PaymentStatus::Paid->value, PaymentStatus::Refunded->value])
                    ->whereHas('transactions', fn (Builder $transaction) => $transaction
                        ->where('type', 'charge')
                        ->where('status', 'prepared')
                        ->where('created_at', '>=', now()->subHours(self::CHARGE_IN_FLIGHT_HOURS)))))
            ->latest('id')
            ->first();
    }

    private function hasChargeTransaction(PaymentIntent $intent): bool
    {
        $paymentId = $intent->payment?->getKey();

        return $paymentId !== null && PaymentTransaction::query()
            ->where('payment_id', $paymentId)
            ->where('type', 'charge')
            ->exists();
    }

    private function promoSpent(PaymentIntent $intent): bool
    {
        $promoId = (int) data_get($intent->metadata, 'promo.id');
        $promo = $promoId > 0 ? PromoCode::query()->whereKey($promoId)->first() : null;

        if (! $promo || PromoCodeRedemption::query()->where('payment_intent_id', $intent->getKey())->exists()) {
            return false;
        }

        if ($promo->max_uses !== null && (int) $promo->uses_count >= (int) $promo->max_uses) {
            return true;
        }

        return PromoCodeRedemption::query()
            ->where('promo_code_id', $promo->id)
            ->where('user_id', $intent->user_id)
            ->count() >= max(1, (int) $promo->per_user_limit);
    }

    /**
     * A campaign-priced link outlives the hold that earned it by up to the intent's own hour,
     * so the resume card drops it the moment the window closes: the buyer pays the list price
     * for the rest of that local day, which is what O-7 promises.
     */
    private function campaignIntentOutsideHold(PaymentIntent $intent): bool
    {
        if ((int) data_get($intent->metadata, 'campaign_discount_minor', 0) <= 0) {
            return false;
        }

        $campaignId = (int) data_get($intent->metadata, 'campaign.id', 0);
        $campaign = $campaignId > 0 ? PlanPriceCampaign::query()->find($campaignId) : null;
        $user = User::query()->whereKey($intent->user_id)->first();

        if ($campaign === null || $user === null) {
            return true;
        }

        return $this->campaigns->liveHoldFor($user, $campaign) === null;
    }

    /**
     * Nothing voids a pending intent when its owner pays on another rail, so a link offered
     * after that purchase settled would be a second charge for the same plan.
     */
    private function purchaseSettledSince(PaymentIntent $intent): bool
    {
        $openedAt = $intent->created_at;

        if ($openedAt === null) {
            return false;
        }

        return Payment::query()
            ->where('user_id', $intent->user_id)
            ->whereNull('organization_subscription_id')
            ->where('status', 'paid')
            ->where(fn (Builder $query) => $query
                ->where('created_at', '>=', $openedAt)
                ->orWhere('paid_at', '>=', $openedAt))
            ->exists();
    }

    /**
     * The link may not outlive the refusals the submit path applies: a purchase this account
     * can no longer make must not stay payable through a window opened before it was refused.
     */
    private function purchaseRefusedNow(PaymentIntent $intent): bool
    {
        // Read through the query, not the loaded relation: `users` soft-deletes, and a buyer
        // whose account is gone must reach the refusal below rather than the guards.
        $user = User::query()->find($intent->user_id);
        $plan = $intent->plan;

        if (! $user instanceof User || ! $plan instanceof Plan) {
            return true;
        }

        try {
            $this->assertNoProviderManagedSubscription($user);
            $this->assertPersonalPurchaseAllowed(
                $this->quote($plan, $user, null, (string) $intent->provider?->code),
            );
        } catch (ValidationException) {
            return true;
        }

        return false;
    }

    private function resumeReference(PaymentIntent $intent): ?string
    {
        $binding = $intent->metadata['provider_binding'] ?? null;

        if (! is_array($binding)) {
            return null;
        }

        foreach (['merchant_trans_id', 'order_id', 'account', 'username'] as $key) {
            $value = trim((string) ($binding[$key] ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    /**
     * The rail a licence may be bought on. A caller that writes rows of its own calls this
     * before it opens its transaction: a rail deactivated between render and submit must
     * refuse before an organization and a pending licence are committed, not after.
     */
    public function resolveLicenceProvider(string $providerCode): string
    {
        $providerCode = $this->normalizeProvider($providerCode) === ''
            ? $this->defaultLicenceProvider()
            : $this->resolveRequestedProvider($providerCode);

        if (! array_key_exists($providerCode, $this->licenceProviderOptions())) {
            throw ValidationException::withMessages([
                'payment_method' => __('billing.errors.provider_not_configured'),
            ]);
        }

        return $providerCode;
    }

    /**
     * Create the licence intent and hand off to the provider exactly as a personal
     * checkout does. The gross total comes from OrganizationQuoteService and is the
     * only amount written here; a client-supplied amount is never read.
     *
     * @param  array<string, mixed>  $quote
     * @return array{intent: PaymentIntent, checkout: array<string, mixed>}
     */
    public function createOrganizationIntent(
        User $owner,
        OrganizationSubscription $licence,
        Plan $plan,
        array $quote,
        string $providerCode,
        ?string $ipAddress = null,
    ): array {
        $providerCode = $this->resolveLicenceProvider($providerCode);
        $provider = $this->provider($providerCode);
        $intentPublicId = $this->uniquePublicId(PaymentIntent::class);
        $paymentPublicId = $this->uniquePublicId(Payment::class);
        $amountMinor = (int) $quote['total_gross_minor'];

        $intent = DB::transaction(function () use (
            $owner,
            $licence,
            $plan,
            $provider,
            $providerCode,
            $quote,
            $amountMinor,
            $intentPublicId,
            $paymentPublicId,
            $ipAddress,
        ): PaymentIntent {
            $geoContext = $this->paymentGeoContext($ipAddress);
            $metadata = [
                'provider_code' => $providerCode,
                'merchant_reference' => $intentPublicId,
                'provider_binding' => $this->providerBindingMetadata($providerCode, $intentPublicId),
                'payment_public_id' => $paymentPublicId,
                'plan_code' => $plan->code,
                'plan_name' => $plan->name,
                'duration_months' => (int) $plan->duration_months,
                'change_type' => 'organization',
                'organization_id' => (int) $licence->organization_id,
                'seats' => (int) $quote['seats'],
                'unit_price_minor' => (int) $quote['unit_price_minor'],
                // A prorated top-up must not be confirmed as a full-period purchase,
                // and the intent is the only place that still knows which one was paid.
                'licence_action' => (int) ($quote['added_seats'] ?? 0) > 0
                    ? self::LICENCE_ACTION_ADD_SEATS
                    : self::LICENCE_ACTION_PURCHASE,
                'added_seats' => (int) ($quote['added_seats'] ?? 0),
                'seat_parts' => array_map(static fn (array $part): array => [
                    'seats' => $part['seats'],
                    'ends_at' => $part['ends_at']?->toIso8601String(),
                    'total_minor' => $part['total_minor'],
                ], $quote['seat_parts'] ?? []),
            ];

            $intent = PaymentIntent::query()->create([
                'public_id' => $intentPublicId,
                'user_id' => $owner->getKey(),
                'plan_id' => $plan->getKey(),
                'organization_subscription_id' => $licence->getKey(),
                'seats' => (int) $quote['seats'],
                'provider_id' => $provider->getKey(),
                'amount_minor' => $amountMinor,
                'currency' => (string) $quote['currency'],
                'status' => 'pending',
                'metadata' => $metadata,
                'expires_at' => now()->addMinutes((int) config('edugames.payments.pending_ttl_minutes', 60)),
                'confirmed_at' => null,
                'client_ip' => $geoContext['client_ip'],
                'geoip_context' => $geoContext['geoip_context'],
                'country_code' => $geoContext['country_code'],
            ]);

            Payment::query()->create([
                'public_id' => $paymentPublicId,
                'user_id' => $owner->getKey(),
                'plan_id' => $plan->getKey(),
                'organization_subscription_id' => $licence->getKey(),
                'seats' => (int) $quote['seats'],
                'payment_intent_id' => $intent->getKey(),
                'provider_id' => $provider->getKey(),
                'amount_minor' => $amountMinor,
                'currency' => (string) $quote['currency'],
                'status' => 'pending',
                'is_synthetic' => false,
                'client_ip' => $geoContext['client_ip'],
                'geoip_context' => $geoContext['geoip_context'],
                'country_code' => $geoContext['country_code'],
            ]);

            return $intent;
        });

        try {
            $checkout = $this->providerCheckout($intent->fresh(['plan', 'provider']), $providerCode);
        } catch (\Throwable $exception) {
            $intent->forceFill(['status' => 'failed'])->save();
            $this->markPaymentFailed($intent->payment, ['note' => __('billing.errors.provider_not_configured')]);

            throw ValidationException::withMessages([
                'payment_method' => $exception instanceof ValidationException
                    ? $exception->errors()['payment_method'][0] ?? __('billing.errors.provider_not_configured')
                    : __('billing.errors.provider_not_configured'),
            ]);
        }

        return [
            'intent' => $intent->fresh(['payment', 'plan', 'provider']),
            'checkout' => $checkout,
        ];
    }

    /**
     * True until our staff decide on the held row. A refusal whose row could not be written
     * is still held: nobody has decided it.
     */
    public function licenceActivationDeferred(PaymentIntent $intent): bool
    {
        if (blank(data_get($intent->metadata, 'licence_activation_error'))) {
            return false;
        }

        $statuses = OrganizationLicenceEntry::query()
            ->whereHas('payment', fn (Builder $payment) => $payment->where('payment_intent_id', $intent->getKey()))
            ->pluck('status');

        return $statuses->isEmpty() || $statuses->contains(OrganizationLicenceEntry::STATUS_DEFERRED);
    }

    /**
     * An order for a licence that could no longer be applied is refused before its money is
     * taken.
     */
    public function refusesLicenceOrder(PaymentIntent $intent): bool
    {
        return $intent->organization_subscription_id !== null
            && app(OrganizationLicenceService::class)->orderRefusal($intent) !== null;
    }

    /**
     * The provider has already captured the money, so a licence that cannot take it is held
     * for our staff instead of rolling the confirmation back, and counted by
     * BillingInvariantMonitor::organization_paid_without_active_licence.
     */
    private function activateOrganizationLicence(PaymentIntent $intent, Payment $payment): void
    {
        $licence = OrganizationSubscription::query()
            ->whereKey($intent->organization_subscription_id)
            ->first();

        $conflict = $licence instanceof OrganizationSubscription
            ? app(OrganizationLicenceService::class)->settle($licence, LicenceOrder::fromIntent($intent, $payment))
            : SeatConflictException::of(SeatConflictException::LICENCE_INACTIVE);

        if ($conflict === null) {
            return;
        }

        $intent->forceFill([
            'metadata' => array_merge($intent->metadata ?: [], [
                'licence_activation_error' => $conflict->reason,
            ]),
        ])->save();
    }

    /**
     * What a school's payment bought, read from the rows it wrote, as the receipt does.
     *
     * @return array{mode: string, starts_at: \Illuminate\Support\Carbon|null, ends_at: \Illuminate\Support\Carbon|null, previous_ends_at: null}
     */
    private function licenceActivation(Payment $payment): array
    {
        $given = $payment->licenceEntries()->whereNotNull('applied_at')->get();

        return [
            'mode' => 'started',
            'starts_at' => $given->min('starts_at'),
            'ends_at' => $given->max('ends_at'),
            'previous_ends_at' => null,
        ];
    }

    /**
     * $activation reports which branch ran, so the buyer is told the period was started
     * or extended rather than the two guesses at once.
     *
     * @param  array{mode:string, ends_at:?\Illuminate\Support\Carbon, previous_ends_at:?\Illuminate\Support\Carbon, starts_at?:?\Illuminate\Support\Carbon, period?:array{\Illuminate\Support\Carbon, \Illuminate\Support\Carbon}}|null  $activation
     */
    private function activateSubscription(PaymentIntent $intent, ?array &$activation = null, bool $charged = false): ?Subscription
    {
        $plan = $intent->plan;
        if (! $plan) {
            throw new \RuntimeException('A paid payment intent must reference a plan.');
        }

        $lockedUser = User::query()
            ->whereKey($intent->user_id)
            ->lockForUpdate()
            ->first();

        if (! $lockedUser instanceof User) {
            throw new AccountClosedException;
        }

        if (! $this->upgradeCreditStands($intent, lock: true)) {
            if (! $charged) {
                throw new UpgradeCreditChangedException;
            }

            $activation = ['mode' => 'withheld', 'ends_at' => null, 'previous_ends_at' => null];

            return null;
        }

        // O-77: electing the free row below re-plans it in place, moving the anchor its
        // lifetime allowance is keyed on and exposing its buckets to the sweep further
        // down; standing it down first is what leaves the remainder to return to.
        app(FreeSubscriptionService::class)->standDownGrant($lockedUser);

        $now = now();

        // A renewal names the row that was charged. Without it the latest-ending row
        // wins, so an admin grant outliving the renewed subscription would absorb the
        // period, the plan and the usage reset, and the payment would link to it.
        $renewalTarget = (int) data_get($intent->metadata, 'renewal_subscription_id');

        if ($renewalTarget <= 0
            && $intent->provider?->code === LemonSqueezyPaymentProvider::CODE
            && $this->promoUserLimitReached($intent)) {
            return $this->activateDuplicatePurchase($intent, $plan, $activation);
        }

        if ($renewalTarget <= 0 && $intent->provider?->code === LemonSqueezyPaymentProvider::CODE) {
            $renewing = $this->renewingProviderPurchase($intent, $plan);

            if ($renewing !== null && (int) $renewing->plan_id === (int) $plan->getKey()) {
                return $this->activateDuplicatePurchase($intent, $plan, $activation);
            }

            if ($renewing !== null) {
                $this->reportSecondRenewingPurchase($intent, $renewing);
            }
        }

        if ($renewalTarget > 0) {
            // The named row keeps the charge even when it settles after
            // current_period_ends_at (the provider's settlement window), so the
            // period filter below must not apply here — dropping the row is what
            // once opened a duplicate subscription. A missing or terminal target
            // fails closed: the payment stays recorded for reconciliation, but a
            // renewal charge never creates a new subscription.
            $target = Subscription::query()
                ->whereKey($renewalTarget)
                ->where('user_id', $intent->user_id)
                ->whereNull('organization_subscription_id')
                ->lockForUpdate()
                ->first();

            if (! $target instanceof Subscription
                || in_array($target->statusValue(), SubscriptionStatus::terminalValues(), true)) {
                Log::error('billing.renewal.target_unrenewable', [
                    'payment_intent_id' => (int) $intent->getKey(),
                    'renewal_subscription_id' => $renewalTarget,
                    'target_status' => $target?->statusValue(),
                ]);

                $intent->forceFill([
                    'metadata' => array_merge($intent->metadata ?: [], [
                        'renewal_activation_error' => $target instanceof Subscription
                            ? 'target_terminal'
                            : 'target_missing',
                    ]),
                ])->save();

                return null;
            }

            $active = $target;
        } else {
            $subscriptionQuery = Subscription::query();
            $subscriptionQuery->where('user_id', $intent->user_id);
            // G1: an organization seat row is owned by its licence. Reusing it here would
            // rewrite the seat's plan and period and silently convert it into a personal
            // subscription, corrupting licence accounting.
            $subscriptionQuery->whereNull('organization_subscription_id');
            // The provider's event handler is the single writer of a provider-managed
            // row; a local checkout or legacy payment must never absorb its plan or
            // period with month arithmetic the provider knows nothing about.
            $subscriptionQuery->whereNot(fn (Builder $providerManaged) => $providerManaged->providerManaged());
            $subscriptionQuery->grantingAt($now);
            $subscriptionQuery->orderByDesc('ends_at')->orderByDesc('id');
            $subscriptionQuery->getQuery()->lockForUpdate();
            $active = $subscriptionQuery->first();
        }

        $cover = null;

        if (! $active && $renewalTarget <= 0 && $intent->provider?->code !== LemonSqueezyPaymentProvider::CODE) {
            $cover = $this->cancelledProviderCover((int) $intent->user_id);

            if ($cover !== null && (int) $plan->price_minor <= (int) $cover->plan?->price_minor) {
                return $this->activateBehindCover($intent, $plan, $activation, $cover);
            }
        }

        if ($active) {
            if ($renewalTarget <= 0 && $intent->provider?->code === LemonSqueezyPaymentProvider::CODE) {
                $this->reportOverwrittenLocalTime($intent, $active);
            }

            $months = max(1, (int) $plan->duration_months);
            // A credited upgrade was paid out for its remainder at checkout, and a period with
            // no unused value has no remainder at all: both start a fresh period. Every other
            // change stacks the remainder onto the new end instead of forfeiting it.
            $startsFreshPeriod = in_array(
                (string) data_get($intent->metadata, 'change_type'),
                ['upgrade', 'new'],
                true,
            ) && (
                $this->unusedPeriodValueMinor($active, (int) $active->plan?->price_minor) <= 0
                || ((int) data_get($intent->metadata, 'previous_plan_id') === (int) $active->plan_id
                    && (int) data_get($intent->metadata, 'proration_credit_minor', 0) > 0)
            );
            $planChanged = (int) $active->plan_id !== (int) $plan->id;
            // The provider's event handler is the single writer of a provider-managed
            // row's period; extending it here would buy a second period for one charge.
            $keepProviderPeriod = $active->isProviderManaged();
            $previousEnd = $active->current_period_ends_at;
            $previousEffectiveEnd = $active->effectivePeriodEndsAt();

            if ($startsFreshPeriod) {
                $periodStart = $now;
                $periodEnd = (clone $now)->addMonths($months);
                $boughtFrom = $now;
            } else {
                $baseEnd = $active->current_period_ends_at && $active->current_period_ends_at->greaterThan($now)
                    ? $active->current_period_ends_at
                    : $now;
                // A plan change (e.g. free -> paid) starts a fresh period so the new plan's
                // per-period allowances begin at zero rather than inheriting the previous
                // plan's usage bucket; a same-plan renewal keeps the running period and
                // stacks the added months.
                $periodStart = $planChanged ? $now : ($active->current_period_starts_at ?: $now);

                if ($planChanged) {
                    $baseEnd = $this->withoutRefundedTime($active, $baseEnd, $now);
                }

                $periodEnd = (clone $baseEnd)->addMonths($months);
                $coveredUntil = $renewalTarget > 0 && $baseEnd->equalTo($now) ? $this->coverageOfOtherRows($active, $now) : null;

                if ($coveredUntil !== null) {
                    $periodStart = $coveredUntil;
                    $periodEnd = (clone $periodStart)->addMonths($months);
                }

                $boughtFrom = $coveredUntil ?? $baseEnd;
            }

            $attributes = [
                'plan_id' => $plan->id,
                'status' => SubscriptionStatus::Active->value,
                'starts_at' => $active->starts_at ?: $now,
                'cancellation_reason' => null,
                // The pre-quota grandfathering covers only the period the customer had
                // already bought; a new activation is priced against the published cap.
                'legacy_unlimited_game_sets' => false,
            ];

            // The frozen renewal amount belongs to the plan it was fixed for. `plan_id` is rewritten
            // here on every rail, so leaving the amount alone would charge a saved card the previous
            // plan's price for the plan it no longer holds. The offer freezes the amount against a
            // later *price* change, not against the buyer moving to another plan, so a plan change
            // re-fixes it whenever an amount is recorded — a paused auto-renew keeps its amount and
            // card and can be turned back on; a row with no saved card carries no amount to re-fix.
            if ($planChanged && $active->renewal_amount_minor !== null && $active->payment_method_id) {
                $attributes['renewal_amount_minor'] = $this->frozenRenewalAmountMinor($intent, $plan, $lockedUser);
            }

            if (! $keepProviderPeriod) {
                $attributes['cancelled_at'] = null;
                $attributes['cancel_at_period_end'] = false;
                $attributes['cancel_requested_at'] = null;
                $attributes['current_period_starts_at'] = $periodStart;
                $attributes['current_period_ends_at'] = $periodEnd;
                $attributes['ends_at'] = $periodEnd;
            }

            // The currency this row bills in. A provider-origin renewal records what the
            // provider charged, so letting it write here would overwrite the expectation
            // the renewal is compared against and silence every later mismatch; it fills
            // the column only while it is empty.
            $renewalOrigin = data_get($intent->metadata, 'renewal_origin') === true;
            $intentCurrency = strtoupper(trim((string) $intent->currency));

            if ($intentCurrency !== '' && (! $renewalOrigin || $active->price_currency === null)) {
                $attributes['price_currency'] = $intentCurrency;
            }

            $active->forceFill($attributes)->save();

            if (! $keepProviderPeriod) {
                SubscriptionQueue::reflow($active, $previousEffectiveEnd, $active->effectivePeriodEndsAt());
            }

            // Every branch above is a paid activation, so the allowance restarts. A same-plan
            // renewal keeps the period anchor and would otherwise carry a spent counter into
            // the whole extended period.
            FeatureUsage::query()->where('subscription_id', $active->getKey())->delete();

            $activation = [
                'mode' => $previousEnd && $previousEnd->greaterThan($now) && ! $startsFreshPeriod && ! $planChanged && ! $keepProviderPeriod
                    ? 'extended'
                    : 'started',
                'ends_at' => $active->current_period_ends_at,
                'previous_ends_at' => $previousEnd,
                'starts_at' => $active->current_period_starts_at,
            ];

            if (! $keepProviderPeriod) {
                if ($startsFreshPeriod) {
                    Payment::query()
                        ->where('subscription_id', $active->getKey())
                        ->where('period_ends_at', '>', $now)
                        ->update(['period_ends_at' => $now]);
                }

                $activation['period'] = [$boughtFrom, $periodEnd];
            }

            return $active->refresh();
        }

        $startsAt = $now;
        $endsAt = (clone $startsAt)->addMonths(max(1, (int) $plan->duration_months));
        $activation = ['mode' => 'started', 'ends_at' => $endsAt, 'previous_ends_at' => null, 'period' => [$startsAt, $endsAt]];

        $created = Subscription::query()->create([
            'user_id' => $intent->user_id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Active->value,
            'source' => 'payment',
            'price_currency' => strtoupper(trim((string) $intent->currency)) ?: null,
            'current_period_starts_at' => $startsAt,
            'current_period_ends_at' => $endsAt,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);

        $coverEndsAt = $cover?->effectivePeriodEndsAt();

        if ($cover !== null && $coverEndsAt !== null && $endsAt->greaterThan($coverEndsAt)) {
            SubscriptionQueue::reflow($cover, $coverEndsAt, $endsAt);
        }

        return $created;
    }

    private function withoutRefundedTime(Subscription $row, \Carbon\CarbonInterface $end, \Carbon\CarbonInterface $now): \Illuminate\Support\Carbon
    {
        $query = Payment::query()
            ->with('intent:id,metadata')
            ->where('subscription_id', $row->getKey())
            ->where('status', PaymentStatus::Refunded->value)
            ->where('period_ends_at', '>', $now);
        $query->getQuery()->lockForUpdate();
        $kept = $query->get()->filter(fn (Payment $payment): bool => RefundRules::isAutomaticRenewal($payment)
            && $payment->period_starts_at !== null);
        $seconds = (int) $kept->sum(fn (Payment $payment): int => max(0, (int) $payment->period_ends_at?->getTimestamp()
            - max((int) $payment->period_starts_at?->getTimestamp(), $now->getTimestamp())));

        if ($kept->isNotEmpty()) {
            Payment::query()->whereKey($kept->modelKeys())->update(['period_ends_at' => $now]);
        }

        $remaining = \Illuminate\Support\Carbon::instance($end)->subSeconds($seconds);

        return $remaining->greaterThan($now) ? $remaining : \Illuminate\Support\Carbon::instance($now);
    }

    private function renewingProviderPurchase(PaymentIntent $intent, Plan $plan): ?Subscription
    {
        $query = Subscription::query()
            ->where('user_id', $intent->user_id)
            ->whereNull('organization_subscription_id')
            ->whereIn('status', SubscriptionStatus::accessGrantingValues())
            ->whereHas('plan', fn (Builder $held) => $held->where('code', '!=', FreeSubscriptionService::PLAN_CODE))
            ->orderByDesc('id');
        $query->getQuery()->lockForUpdate();
        $renewing = $query->get()->filter(fn (Subscription $row): bool => $row->isProviderManaged()
            ? $row->renewsWithProvider()
            : $row->effectivePeriodEndsAt()?->greaterThan(now()) === true && $this->awaitsProviderLink($row, $intent));

        return $renewing->first(fn (Subscription $row): bool => (int) $row->plan_id === (int) $plan->getKey())
            ?? $renewing->first();
    }

    private function awaitsProviderLink(Subscription $row, PaymentIntent $intent): bool
    {
        $query = $this->providerPurchases($row, $intent);
        $query->getQuery()->lockForUpdate();

        return $query->exists();
    }

    /**
     * @return Builder<Payment>
     */
    private function providerPurchases(Subscription $row, PaymentIntent $intent): Builder
    {
        return Payment::query()
            ->where('subscription_id', $row->getKey())
            ->where('payment_intent_id', '!=', $intent->getKey())
            ->where('status', PaymentStatus::Paid->value)
            ->whereHas('provider', fn (Builder $provider) => $provider->where('code', LemonSqueezyPaymentProvider::CODE))
            ->whereHas('intent', fn (Builder $bought) => $bought->whereNull('metadata->renewal_origin'));
    }

    private function reportSecondRenewingPurchase(PaymentIntent $intent, Subscription $renewing): void
    {
        $other = $this->providerPurchases($renewing, $intent)->orderByDesc('id')->value('id');

        Log::error('billing.lemon_squeezy.second_renewing_subscription', [
            'payment_id' => $intent->payment?->getKey(),
            'other_payment_id' => $other,
        ]);
        $this->events->record(
            PaymentEvent::SECOND_RENEWING_SUBSCRIPTION,
            PaymentEvent::SEVERITY_ERROR,
            payment: $intent->payment,
            intent: $intent,
            amountMinor: (int) $intent->amount_minor,
            context: ['other_payment_id' => $other, 'other_subscription_id' => $renewing->getKey()],
        );
    }

    private function reportOverwrittenLocalTime(PaymentIntent $intent, Subscription $row): void
    {
        $end = $row->effectivePeriodEndsAt();
        $planCode = (string) $row->plan?->code;

        if ($end === null
            || ! $end->greaterThan(now())
            || $planCode === FreeSubscriptionService::PLAN_CODE
            || $this->awaitsProviderLink($row, $intent)) {
            return;
        }

        $context = [
            'subscription_id' => (int) $row->getKey(),
            'plan_code' => $planCode,
            'source' => (string) $row->source,
            'period_starts_at' => ($row->current_period_starts_at ?? $row->starts_at)?->toIso8601String(),
            'period_ends_at' => $end->toIso8601String(),
            'days_left' => intdiv($end->getTimestamp() - now()->getTimestamp(), 86400),
        ];

        Log::error(PaymentEvent::LOCAL_TIME_OVERWRITTEN, ['payment_id' => $intent->payment?->getKey(), ...$context]);
        $this->events->record(
            PaymentEvent::LOCAL_TIME_OVERWRITTEN,
            PaymentEvent::SEVERITY_ERROR,
            payment: $intent->payment,
            intent: $intent,
            subscription: $row,
            amountMinor: (int) $intent->amount_minor,
            context: $context,
        );
    }

    private function cancelledProviderCover(int $userId): ?Subscription
    {
        $query = Subscription::query()
            ->with('plan:id,code,price_minor')
            ->where('user_id', $userId)
            ->whereNull('organization_subscription_id')
            ->providerManaged()
            ->whereIn('status', SubscriptionStatus::accessGrantingValues())
            ->whereHas('plan', fn (Builder $held) => $held->where('code', '!=', FreeSubscriptionService::PLAN_CODE));
        $query->getQuery()->lockForUpdate();

        return $query->get()
            ->filter(fn (Subscription $row): bool => ! $row->renewsWithProvider()
                && $row->effectivePeriodEndsAt()?->greaterThan(now()) === true)
            ->sortByDesc(fn (Subscription $row) => $row->effectivePeriodEndsAt()?->getTimestamp())
            ->first();
    }

    /**
     * @param  array{mode:string, ends_at:?\Illuminate\Support\Carbon, previous_ends_at:?\Illuminate\Support\Carbon, starts_at?:?\Illuminate\Support\Carbon, period?:array{\Illuminate\Support\Carbon, \Illuminate\Support\Carbon}}|null  $activation
     *
     * @param-out array{mode:string, ends_at:\Illuminate\Support\Carbon, previous_ends_at:?\Illuminate\Support\Carbon, starts_at:?\Illuminate\Support\Carbon, period:array{\Illuminate\Support\Carbon, \Illuminate\Support\Carbon}}  $activation
     */
    private function activateBehindCover(PaymentIntent $intent, Plan $plan, ?array &$activation, Subscription $cover): Subscription
    {
        $this->markQueuedPurchase($intent);
        $rows = SubscriptionQueue::rowsForUser((int) $intent->user_id, lock: true);
        $last = SubscriptionQueue::queuedBehind($cover, rows: $rows)->last();
        $previousEnd = $last?->effectivePeriodEndsAt();

        if ($last instanceof Subscription && $previousEnd !== null && (int) $last->plan_id === (int) $plan->id
            && $last->current_period_starts_at?->greaterThan(now()) === true) {
            $endsAt = $previousEnd->copy()->addMonths(max(1, (int) $plan->duration_months));
            $last->forceFill(['current_period_ends_at' => $endsAt, 'ends_at' => $endsAt])->save();
            $activation = [
                'mode' => 'extended',
                'ends_at' => $endsAt,
                'previous_ends_at' => $previousEnd,
                'starts_at' => $last->current_period_starts_at,
                'period' => [$previousEnd, $endsAt],
            ];

            return $last->refresh();
        }

        return $this->createQueuedRow(
            $intent,
            $plan,
            $activation,
            \Illuminate\Support\Carbon::instance(SubscriptionQueue::coverageEnd($cover, $rows) ?? now()),
        );
    }

    private function markQueuedPurchase(PaymentIntent $intent, bool $duplicate = false): void
    {
        $intent->forceFill([
            'metadata' => array_merge(
                $intent->metadata ?: [],
                [self::QUEUED_PURCHASE => true],
                $duplicate ? [self::DUPLICATE_PURCHASE => true] : [],
            ),
        ])->save();
    }

    private function promoUserLimitReached(PaymentIntent $intent): bool
    {
        $promoId = (int) data_get($intent->metadata, 'promo.id');
        $promo = $promoId > 0 ? PromoCode::query()->whereKey($promoId)->lockForUpdate()->first() : null;

        if (! $promo || PromoCodeRedemption::query()->where('payment_intent_id', $intent->id)->exists()) {
            return false;
        }

        return $this->redemptions()
            ->where('promo_code_id', $promo->id)
            ->where('user_id', $intent->user_id)
            ->count() >= max(1, (int) $promo->per_user_limit);
    }

    /**
     * @return Builder<PromoCodeRedemption>
     */
    private function redemptions(): Builder
    {
        $query = PromoCodeRedemption::query();
        $query->getQuery()->lockForUpdate();

        return $query;
    }

    /**
     * @param  array{mode:string, ends_at:?\Illuminate\Support\Carbon, previous_ends_at:?\Illuminate\Support\Carbon, starts_at?:?\Illuminate\Support\Carbon, period?:array{\Illuminate\Support\Carbon, \Illuminate\Support\Carbon}}|null  $activation
     *
     * @param-out array{mode:string, ends_at:\Illuminate\Support\Carbon, previous_ends_at:?\Illuminate\Support\Carbon, starts_at:\Illuminate\Support\Carbon, period:array{\Illuminate\Support\Carbon, \Illuminate\Support\Carbon}}  $activation
     */
    private function activateDuplicatePurchase(PaymentIntent $intent, Plan $plan, ?array &$activation): Subscription
    {
        $now = now();
        $localRows = SubscriptionQueue::rowsForUser((int) $intent->user_id, lock: true);
        $heldQuery = Subscription::query()
            ->where('user_id', $intent->user_id)
            ->whereNull('organization_subscription_id')
            ->whereIn('status', SubscriptionStatus::accessGrantingValues())
            ->whereHas('plan', fn (Builder $held) => $held->where('code', '!=', FreeSubscriptionService::PLAN_CODE));
        $heldQuery->getQuery()->lockForUpdate();
        $coveredUntil = $heldQuery->get()
            ->map(fn (Subscription $row) => SubscriptionQueue::coverageEnd($row, $localRows))
            ->filter()
            ->max();

        $this->markQueuedPurchase($intent, duplicate: true);

        return $this->createQueuedRow(
            $intent,
            $plan,
            $activation,
            $coveredUntil !== null && $coveredUntil->greaterThan($now)
                ? \Illuminate\Support\Carbon::instance($coveredUntil)
                : $now,
        );
    }

    /**
     * @param  array{mode:string, ends_at:?\Illuminate\Support\Carbon, previous_ends_at:?\Illuminate\Support\Carbon, starts_at?:?\Illuminate\Support\Carbon, period?:array{\Illuminate\Support\Carbon, \Illuminate\Support\Carbon}}|null  $activation
     *
     * @param-out array{mode:string, ends_at:\Illuminate\Support\Carbon, previous_ends_at:?\Illuminate\Support\Carbon, starts_at:\Illuminate\Support\Carbon, period:array{\Illuminate\Support\Carbon, \Illuminate\Support\Carbon}}  $activation
     */
    private function createQueuedRow(PaymentIntent $intent, Plan $plan, ?array &$activation, \Illuminate\Support\Carbon $startsAt): Subscription
    {
        $endsAt = (clone $startsAt)->addMonths(max(1, (int) $plan->duration_months));
        $queued = $startsAt->greaterThan(now());
        $activation = [
            'mode' => $queued ? 'extended' : 'started',
            'ends_at' => $endsAt,
            'previous_ends_at' => $queued ? $startsAt : null,
            'starts_at' => $startsAt,
            'period' => [$startsAt, $endsAt],
        ];

        return Subscription::query()->create([
            'user_id' => $intent->user_id,
            'plan_id' => $plan->id,
            'status' => SubscriptionStatus::Active->value,
            'source' => 'payment',
            'price_currency' => strtoupper(trim((string) $intent->currency)) ?: null,
            'current_period_starts_at' => $startsAt,
            'current_period_ends_at' => $endsAt,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
        ]);
    }

    private function coverageOfOtherRows(Subscription $active, \Illuminate\Support\Carbon $now): ?\Illuminate\Support\Carbon
    {
        $rows = SubscriptionQueue::rowsForUser((int) $active->user_id, lock: true);
        $covering = $rows
            ->filter(fn (Subscription $row): bool => ($row->current_period_starts_at === null || $row->current_period_starts_at->lessThanOrEqualTo($now))
                && $row->effectivePeriodEndsAt()?->greaterThanOrEqualTo($now) === true)
            ->sortByDesc(fn (Subscription $row) => $row->effectivePeriodEndsAt()?->getTimestamp())
            ->first();

        if (! $covering instanceof Subscription) {
            return null;
        }

        return \Illuminate\Support\Carbon::instance(SubscriptionQueue::coverageEnd($covering, $rows) ?? $now);
    }

    private function recordPromoRedemption(PaymentIntent $intent, Payment $payment): void
    {
        $promoId = (int) data_get($intent->metadata, 'promo.id');
        if ($promoId <= 0) {
            return;
        }

        // Locking the promo row serializes every concurrent confirmation for the
        // same code, so the limit re-check below sees committed counters and
        // cannot be raced by parallel checkout requests.
        $promo = PromoCode::query()->whereKey($promoId)->lockForUpdate()->first();
        if (! $promo) {
            return;
        }

        // Idempotency: a redemption already recorded for this intent (e.g. webhook
        // replay) must not double-count or re-trigger a limit failure.
        $alreadyRedeemed = PromoCodeRedemption::query()
            ->where('payment_intent_id', $intent->id)
            ->exists();

        if ($alreadyRedeemed) {
            return;
        }

        // Re-validate limits atomically under the row lock. This is the authoritative
        // gate for EVERY paid confirmation (webhooks included); the check in
        // resolvePromo() only guards the UX at quote time and can be raced across
        // multiple pending intents created before the limit was exhausted.
        if ($promo->max_uses !== null && (int) $promo->uses_count >= (int) $promo->max_uses) {
            throw PromoLimitReachedException::global();
        }

        $usedByUser = $this->redemptions()
            ->where('promo_code_id', $promo->id)
            ->where('user_id', $intent->user_id)
            ->count();

        if ($usedByUser >= max(1, (int) $promo->per_user_limit)) {
            throw PromoLimitReachedException::perUser();
        }

        PromoCodeRedemption::query()->create([
            'payment_intent_id' => $intent->id,
            'promo_code_id' => $promo->id,
            'user_id' => $intent->user_id,
            'plan_id' => $intent->plan_id,
            'payment_id' => $payment->id,
            'code' => $promo->code,
            'amount_before_minor' => $this->metadataAmountMinor($intent, 'amount_before', (int) $intent->amount_minor),
            'discount_amount_minor' => $this->metadataAmountMinor($intent, 'discount_amount'),
            'amount_after_minor' => (int) $intent->amount_minor,
            'redeemed_at' => now(),
        ]);

        $promo->increment('uses_count');
    }

    private function intentMetadata(Plan $plan, string $providerCode, array $quote, string $intentPublicId): array
    {
        return [
            'plan_code' => $plan->code,
            'provider_code' => $providerCode,
            'merchant_reference' => $intentPublicId,
            'provider_binding' => $this->providerBindingMetadata($providerCode, $intentPublicId),
            'base_amount' => $quote['base_amount'],
            'amount_before' => $quote['amount_before'],
            'provider_markup_amount' => $quote['provider_markup_amount'],
            'discount_amount' => $quote['discount_amount'],
            'currency' => (string) ($quote['currency'] ?? 'UZS'),
            'base_amount_minor' => $quote['base_amount_minor'],
            'amount_before_minor' => $quote['amount_before_minor'],
            'provider_markup_amount_minor' => $quote['provider_markup_amount_minor'],
            'discount_amount_minor' => $quote['discount_amount_minor'],
            // Its own field, never folded into `discount_amount_minor`: a receipt, a refund
            // and the analytics all have to tell a campaign sale from a typed-code sale.
            'campaign_discount_minor' => $quote['campaign_discount_minor'] ?? 0,
            'proration_credit_minor' => $quote['proration_credit_minor'] ?? 0,
            'proration_basis_payment_id' => $quote['proration_basis_payment_id'] ?? null,
            'amount_after_minor' => $quote['amount_after_minor'],
            'change_type' => $quote['change_type'] ?? 'new',
            'previous_plan_id' => $quote['previous_plan_id'] ?? null,
            'promo' => $quote['promo'] ? [
                'id' => $quote['promo']->id,
                'code' => $quote['promo']->code,
            ] : null,
            'campaign' => ($quote['campaign'] ?? null) ? [
                'id' => $quote['campaign']->getKey(),
                'name' => (string) $quote['campaign']->name,
                'amount_minor' => (int) $quote['campaign']->amount_minor,
            ] : null,
        ];
    }

    /**
     * @return array{client_ip: string|null, geoip_context: array<string, mixed>|null, country_code: string|null}
     */
    private function paymentGeoContext(?string $ipAddress): array
    {
        $ipAddress = trim((string) $ipAddress);

        if ($ipAddress === '') {
            return [
                'client_ip' => null,
                'geoip_context' => null,
                'country_code' => null,
            ];
        }

        $geoipContext = $this->locations->details($ipAddress);
        $geoipContext['captured_at'] = now()->toIso8601String();
        $geoipContext['source'] = 'geoip_mmdb';

        // A callback address is the gateway's, so its country is withheld while the context is kept
        // (reports/geo-paid-teacher-tier-20261024/2026-10-25-code-review-02.md CR-01).
        $isGateway = app(WebhookSourceGate::class)->isProviderAddress($ipAddress);

        if ($isGateway) {
            $geoipContext['gateway_source'] = true;
        }

        return [
            'client_ip' => mb_substr($ipAddress, 0, 45),
            'geoip_context' => $geoipContext,
            'country_code' => $this->purchaseCountry($ipAddress),
        ];
    }

    /**
     * The one writer of a purchase country: an uppercase alpha-2, or `NULL` when the address is
     * absent, unresolved, or a provider's own callback network, whose country is the gateway's
     * and never the payer's.
     */
    private function purchaseCountry(?string $ipAddress): ?string
    {
        $ipAddress = trim((string) $ipAddress);

        if ($ipAddress === '' || app(WebhookSourceGate::class)->isProviderAddress($ipAddress)) {
            return null;
        }

        $country = app(RequestCountry::class)->forIp($ipAddress);

        return $country === RequestCountry::UNRESOLVED ? null : $country;
    }

    private function providerBindingMetadata(string $providerCode, string $intentPublicId): array
    {
        return match ($providerCode) {
            'paynet' => [
                'order_id' => $intentPublicId,
                'account' => $intentPublicId,
            ],
            'click', 'click_card' => [
                'merchant_trans_id' => $intentPublicId,
                'transaction_param' => $intentPublicId,
                'order_id' => $intentPublicId,
            ],
            'lemon_squeezy' => [
                'intent' => $intentPublicId,
            ],
            default => [
                'reference' => $intentPublicId,
            ],
        };
    }

    private function paymentNote(string $providerCode, array $quote): string
    {
        $note = __('billing.payment_created', ['provider' => __('billing.providers.'.$providerCode.'.title')]);

        if ($quote['promo_code']) {
            $note .= ' '.__('billing.promo_applied_note', [
                'code' => $quote['promo_code'],
                'amount' => Money::fromMinor((int) $quote['discount_amount_minor'], (string) ($quote['currency'] ?? 'UZS')),
            ]);
        }

        if ((int) ($quote['campaign_discount_minor'] ?? 0) > 0) {
            $note .= ' '.__('billing.campaign_applied_note', [
                'name' => (string) ($quote['campaign']->name ?? ''),
                'amount' => Money::fromMinor((int) $quote['campaign_discount_minor'], (string) ($quote['currency'] ?? 'UZS')),
            ]);
        }

        return $note;
    }

    private function quoteAmount(int $amountMinor): int|float
    {
        return Money::major($amountMinor);
    }

    private function clickProviderAmount(int $amountMinor): int|string
    {
        if ($amountMinor % Money::SCALE === 0) {
            return intdiv($amountMinor, Money::SCALE);
        }

        return number_format($amountMinor / Money::SCALE, 2, '.', '');
    }

    private function paynetProviderAmount(int $amountMinor): int
    {
        return $amountMinor;
    }

    private function percentageAmountMinor(int $amountMinor, int|float|string|null $percent): int
    {
        $basisPoints = max(0, min(10000, Money::toMinor($percent)));

        return intdiv(($amountMinor * $basisPoints) + 5000, 10000);
    }

    private function metadataAmountMinor(PaymentIntent $intent, string $key, int $defaultMinor = 0): int
    {
        $metadata = $intent->metadata ?: [];
        $minorKey = $key.'_minor';

        if (array_key_exists($minorKey, $metadata)) {
            return (int) $metadata[$minorKey];
        }

        return Money::toMinor(data_get($metadata, $key, Money::major($defaultMinor)));
    }

    private function appendQuery(string $url, array $query): string
    {
        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }

    private function bindingValuesAllMatch(array $expectedValues, array $providedValues, bool $allowMissingProvided = false): bool
    {
        $expected = collect($expectedValues)
            ->map(fn (mixed $value): string => trim((string) $value))
            ->filter()
            ->unique()
            ->values();

        $provided = collect($providedValues)
            ->map(fn (mixed $value): string => trim((string) $value))
            ->filter()
            ->unique()
            ->values();

        if ($provided->isEmpty()) {
            return $allowMissingProvided;
        }

        if ($expected->isEmpty()) {
            return false;
        }

        return $provided->every(fn (string $value): bool => $expected->contains($value));
    }

    public function safeProviderPayload(array $payload): array
    {
        // Bytes first, once for the whole tree: a body that is not valid UTF-8 cannot reach
        // a JSON column, and a throw here would take the provider callback down with it.
        return $this->redactProviderPayload(PayloadEncoding::sanitize($payload));
    }

    /**
     * @param  array<array-key, mixed>  $payload
     * @return array<array-key, mixed>
     */
    private function redactProviderPayload(array $payload): array
    {
        $blocked = ['sign_string', 'secret', 'token', 'password', 'card', 'pan', 'cvv', 'bearer', 'authorization', 'cookie'];
        // Personal identifiers are traced, not redacted: reconciliation needs to
        // line the fields of one callback up and tell two accounts apart, which a
        // shared '[redacted]' destroys. The trace is still one-way.
        //
        // `merchant_trans_id` and the other binding keys deliberately stay
        // verbatim: Click's prepare->complete handshake re-reads them from this
        // stored payload (ClickWebhookService::complete) and a trace would break
        // the match. The webhook_events audit trail traces them separately.
        $traced = ['email', 'phone', 'name', 'username'];
        // A substring match on `name` also catches the provider's structural fields, and
        // `event_name` is the one the webhook audit trail is read by: tracing it leaves a
        // row nobody can tell a pause from an expiry by. None of these names a person.
        $structural = ['event_name', 'product_name', 'variant_name', 'store_name'];

        foreach ($payload as $key => $value) {
            $lower = strtolower((string) $key);

            if (is_scalar($value) && in_array($lower, $structural, true)) {
                continue;
            }

            if (collect($blocked)->contains(fn (string $blockedKey): bool => str_contains($lower, $blockedKey))) {
                $payload[$key] = AuditTrace::REDACTED;

                continue;
            }

            if (is_scalar($value) && collect($traced)->contains(fn (string $tracedKey): bool => str_contains($lower, $tracedKey))) {
                $payload[$key] = AuditTrace::of((string) $value);

                continue;
            }

            if (is_array($value)) {
                $payload[$key] = $this->redactProviderPayload($value);
            }
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>|null  $activation
     */
    private function notifyPaymentSuccess(PaymentIntent $intent, ?array $activation = null): void
    {
        $intent->loadMissing(['plan', 'payment', 'provider']);
        $user = User::query()->find($intent->user_id);

        if (! $user instanceof User) {
            return;
        }

        $locale = $user->locale ?: app()->getLocale();
        $previousLocale = app()->getLocale();
        App::setLocale($locale);

        try {
            // A school's payment never bought the payer's own subscription, so it has no fallback.
            $subscription = $intent->organization_subscription_id !== null ? null : Subscription::query()
                ->where('user_id', $user->getKey())
                ->whereIn('status', SubscriptionStatus::accessGrantingValues())
                ->latest('current_period_ends_at')
                ->first();

            // The activation branch names the period this payment bought. The latest-ending
            // row is only the fallback for a confirmation that activated nothing itself, and a
            // period the payment cannot name falls back to the dateless wording.
            $endsAt = $activation['ends_at'] ?? $subscription?->current_period_ends_at;
            $previousEndsAt = $activation['previous_ends_at'] ?? null;
            $extended = ($activation['mode'] ?? '') === 'extended' && $previousEndsAt !== null;
            $startsAt = $activation['starts_at'] ?? null;
            $queued = $startsAt instanceof \Carbon\CarbonInterface && $startsAt->isFuture();

            $params = [
                'name' => $user->name ?: $user->username ?: $user->email,
                'tarifname' => $intent->plan?->name ?: __('billing.unknown_plan', [], $locale),
                'plan' => $intent->plan?->name ?: __('billing.unknown_plan', [], $locale),
                'amount' => Money::fromMinor((int) $intent->amount_minor, (string) $intent->currency),
                // The code, not the label: a row is re-rendered at the reader's own locale,
                // so a stored word would print soum's uz spelling inside a ru sentence.
                'currency_code' => strtoupper(trim((string) $intent->currency)) ?: 'UZS',
                'currency' => Money::currencyLabel((string) $intent->currency, $locale),
                'expire_date' => $endsAt?->format('d.m.Y') ?: '',
                'previous_expire_date' => $previousEndsAt?->format('d.m.Y') ?: '',
                'start_date' => $queued ? $startsAt->format('d.m.Y') : '',
                'payment_id' => $intent->payment?->displayReference()
                    ?: Payment::formatDisplayReference($intent->confirmed_at ?: $intent->created_at, $intent->public_id),
                'provider' => $intent->provider?->displayName($locale) ?? __('billing.unknown_provider', [], $locale),
                // The public host, not the request origin: a receipt read months later must
                // name the brand domain, never the 127.0.0.1 the worker happened to run on.
                'platform' => (string) (parse_url(Localization::configuredOrigin(), PHP_URL_HOST) ?: config('app.name')),
                'support_url' => Localization::appAbsoluteUrl(Localization::path('/support', $locale)),
            ];

            $messageKey = match (true) {
                $endsAt === null => 'notifications.billing.payment_success_message',
                $queued => 'notifications.billing.payment_success_queued_message',
                $extended => 'notifications.billing.payment_success_extended_message',
                default => 'notifications.billing.payment_success_started_message',
            };

            $params['thanks'] = __(
                $extended
                    ? 'notifications.common.thanks_support'
                    : 'notifications.common.thanks_choice',
                [],
                $locale,
            );

            // The stored copy is rendered with the unit's word, and `params` keeps the code:
            // the row is re-rendered at whatever locale later reads it, so a stored word
            // would freeze this locale's spelling into another reader's sentence.
            $notification = Notification::query()->create([
                'sender_type' => Notification::SENDER_TYPE_SYSTEM,
                'sender_id' => null,
                'type' => 'success',
                'title' => __((string) preg_replace('/_message$/', '_title', $messageKey), $params, $locale),
                'message' => __($messageKey, $params, $locale),
                'message_key' => $messageKey,
                'params' => $params,
                'link' => Localization::appAbsoluteUrl(Localization::path('/payments', $locale)),
                'created_at' => now(),
            ]);
        } finally {
            App::setLocale($previousLocale);
        }

        NotificationRecipient::query()->create([
            'notification_id' => $notification->getKey(),
            'user_id' => $user->getKey(),
            'created_at' => now(),
        ]);
    }

    private function notifyPaymentNotActivated(PaymentIntent $intent, string $keyPrefix): void
    {
        $intent->loadMissing(['payment']);
        $user = User::query()->find($intent->user_id);

        if (! $user instanceof User) {
            return;
        }

        $locale = $user->locale ?: app()->getLocale();
        $params = [
            'name' => $user->name ?: $user->username ?: $user->email,
            'amount' => Money::fromMinor((int) $intent->amount_minor, (string) $intent->currency),
            'currency_code' => strtoupper(trim((string) $intent->currency)) ?: 'UZS',
            'currency' => Money::currencyLabel((string) $intent->currency, $locale),
            'payment_id' => $intent->payment?->displayReference()
                ?: Payment::formatDisplayReference($intent->confirmed_at ?: $intent->created_at, $intent->public_id),
            'support_url' => Localization::appAbsoluteUrl(Localization::path('/support', $locale)),
        ];
        $now = now();

        $notification = Notification::query()->create([
            'sender_type' => Notification::SENDER_TYPE_SYSTEM,
            'sender_id' => null,
            'type' => 'warning',
            'title' => __($keyPrefix.'_title', $params, $locale),
            'message' => __($keyPrefix.'_message', $params, $locale),
            'message_key' => $keyPrefix.'_message',
            'params' => $params,
            'link' => Localization::appAbsoluteUrl(Localization::path('/payments', $locale)),
            'created_at' => $now,
        ]);

        NotificationRecipient::query()->create([
            'notification_id' => $notification->getKey(),
            'user_id' => $user->getKey(),
            'created_at' => $now,
        ]);
    }

    private function providerUsername(PaymentIntent $intent): string
    {
        $user = $intent->user;
        $username = trim((string) ($user->username ?: $user->name ?: $user->email));

        return $username !== '' ? $username : $intent->public_id;
    }

    private function uniquePublicId(string $modelClass): string
    {
        do {
            $id = (string) Str::ulid();
        } while ($modelClass::query()->where('public_id', $id)->exists());

        return $id;
    }
}
