<?php

namespace App\Http\Controllers\Billing;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentTransaction;
use App\Models\Subscription;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentReceiptService;
use App\Services\Billing\Providers\ClickCardTokenGateway;
use App\Services\Billing\Providers\LemonSqueezyClient;
use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Services\Billing\SupportRefundRequestService;
use App\Services\Billing\Webhooks\LemonSqueezyWebhookService;
use App\Support\AnalyticsGoals;
use App\Support\Billing\SchoolPurchase;
use App\Support\Localization;
use App\Support\OrganizationSupport;
use App\Support\QueryParam;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class PaymentHistoryController extends Controller
{
    public function index(
        Request $request,
        PaymentReceiptService $receipts,
        ClickCardTokenGateway $cardGateway,
        SupportRefundRequestService $refundRequests,
        AdminImpersonationService $impersonation,
    ): View {
        $payments = Payment::query()
            ->with(['plan', 'provider', 'intent', 'receipt', 'refundRequest.supportTicket'])
            ->withSum(['transactions as settled_refund_minor' => fn ($query) => $query
                ->where('type', 'refund')
                ->where('status', RefundGatewayResult::REFUNDED)], 'amount_minor')
            ->where('user_id', $request->user()->getKey())
            ->visibleToOwner()
            ->latest()
            ->paginate(12)
            ->withQueryString();

        $payments->getCollection()
            ->filter(fn (Payment $payment): bool => $payment->status === PaymentStatus::Paid && ! $payment->receipt)
            ->each(function (Payment $payment) use ($receipts): void {
                $paymentId = (int) $payment->getKey();

                dispatch(fn () => $receipts->generate(Payment::query()->findOrFail($paymentId)))->afterResponse();
            });

        $recurringEnabled = $cardGateway->recurringEnabled();

        // Not gated on the flag: turning it off must not strand a card token its owner can
        // no longer reach, and this list carries the only delete surface there is.
        $savedCards = PaymentMethod::query()
            ->where('user_id', $request->user()->getKey())
            ->where('status', PaymentMethod::STATUS_ACTIVE)
            ->latest()
            ->get();

        $autoRenewByCard = [];

        if ($recurringEnabled && $savedCards->isNotEmpty()) {
            $autoRenewByCard = Subscription::query()
                ->where('user_id', $request->user()->getKey())
                ->whereNotNull('payment_method_id')
                ->get()
                ->keyBy('payment_method_id')
                ->all();
        }

        $providerSubscriptions = Subscription::query()
            ->with('plan:id,name')
            ->where('user_id', $request->user()->getKey())
            ->providerManaged()
            ->whereIn('status', SubscriptionStatus::accessGrantingValues())
            ->latest('id')
            ->get();
        $providerSubscriptions = $providerSubscriptions
            ->filter(fn (Subscription $subscription, int $position): bool => $position === 0 || $subscription->renewsWithProvider())
            ->values();

        $refundEligibility = $payments->getCollection()
            ->mapWithKeys(fn (Payment $payment): array => [
                (int) $payment->getKey() => $refundRequests->eligibility($request->user(), $payment),
            ])
            ->all();

        $this->queueSettledCheckoutGoal($request, $impersonation);

        return view('pages.billing.history', [
            'title' => __('billing.history_title'),
            'payments' => $payments,
            'hasProviderInvoice' => $this->providerInvoiceAvailability($payments->getCollection()),
            'refundEligibility' => $refundEligibility,
            'recurringEnabled' => $recurringEnabled,
            'savedCards' => $savedCards,
            'autoRenewByCard' => $autoRenewByCard,
            'providerSubscriptions' => $providerSubscriptions,
            'providerSubscriptionRenewing' => $providerSubscriptions->contains(fn (Subscription $subscription): bool => $subscription->renewsWithProvider()),
        ]);
    }

    /**
     * The provider's own invoice is offered only where the stored charge names a resource
     * the provider can render one for; otherwise the button would dead-end on a 404.
     *
     * @param  Collection<int, Payment>  $payments
     * @return array<int, bool>
     */
    private function providerInvoiceAvailability(Collection $payments): array
    {
        $railPaymentIds = $payments
            ->filter(fn (Payment $payment): bool => $payment->status === PaymentStatus::Paid
                && $payment->provider?->code === LemonSqueezyWebhookService::PROVIDER_CODE)
            ->map(fn (Payment $payment): int => (int) $payment->getKey())
            ->all();

        if ($railPaymentIds === []) {
            return [];
        }

        return PaymentTransaction::query()
            ->whereIn('payment_id', $railPaymentIds)
            ->where('type', 'charge')
            ->orderBy('id')
            ->get(['id', 'payment_id', 'payload'])
            ->keyBy('payment_id')
            ->map(fn (PaymentTransaction $charge): bool => LemonSqueezyClient::invoiceTargetFromCharge($charge->payload)[0] !== null)
            ->filter()
            ->all();
    }

    public function providerReturn(Request $request, string $locale, string $provider, CheckoutService $checkout, AdminImpersonationService $impersonation): View
    {
        $intent = PaymentIntent::query()
            ->with(['plan.features', 'provider', 'payment', 'subscription'])
            ->where('public_id', QueryParam::string($request, 'intent'))
            ->where('user_id', $request->user()?->getKey())
            ->first();

        $state = $this->resolveResultState($intent);
        $reconsidered = ['pending', 'expired', 'cancelled', 'failed'];

        if ($intent !== null && in_array($state, $reconsidered, true)) {
            $verdict = $checkout->returnState($intent);

            if ($verdict !== $state) {
                $intent = $intent->fresh(['plan.features', 'provider', 'payment', 'subscription']);
                $current = $this->resolveResultState($intent);
                $state = in_array($current, $reconsidered, true) ? $verdict : $current;
            }
        }

        $payment = $intent?->payment;

        if (in_array($state, ['paid', 'withheld', 'licence_deferred'], true) && $intent instanceof PaymentIntent && ! $impersonation->isActive($request)) {
            AnalyticsGoals::queueCheckoutPaid((string) $intent->public_id);
        }

        return view('pages.billing.result', [
            'title' => __('billing.result.heading'),
            'state' => $state,
            'intent' => $intent,
            'provider' => $provider,
            'subscription' => $intent?->subscription,
            'payment' => $payment,
            'school' => $intent?->organization_subscription_id === null ? null : $this->schoolOrder($request, $intent, $state),
            'resumable' => $state === 'pending' && $intent !== null && $checkout->isResumable($intent),
            'restartable' => $state === 'pending' && $intent !== null && ! $checkout->chargeMayBeInFlight($intent),
        ]);
    }

    /**
     * @return array{purchase: SchoolPurchase, retryHref: string|null, billingHref: string|null, membersHref: string|null}
     */
    private function schoolOrder(Request $request, PaymentIntent $intent, string $state): array
    {
        $licence = $intent->organizationSubscription;
        $organization = $licence instanceof OrganizationSubscription ? $licence->organization : null;
        $memberships = OrganizationMember::query()->forConsole($request->user()?->getKey())->pluck('organization_id');
        $manages = $organization !== null
            && OrganizationSupport::isEnabled()
            && $memberships->contains($organization->getKey())
            && Gate::allows('manageBilling', $organization);

        if (! $manages) {
            return ['purchase' => SchoolPurchase::received(), 'retryHref' => null, 'billingHref' => null, 'membersHref' => null];
        }

        $named = '?organization='.$organization->uuid;
        $billing = Localization::path('/dashboard/organization/billing').$named;
        $addsSeats = data_get($intent->metadata, 'licence_action') === CheckoutService::LICENCE_ACTION_ADD_SEATS;

        return [
            'purchase' => $state === 'paid' ? SchoolPurchase::fromPayment($intent->payment) : SchoolPurchase::received(),
            'retryHref' => $addsSeats ? $billing : Localization::path('/checkout/team').$named,
            'billingHref' => $billing,
            'membersHref' => $memberships->first() === $organization->getKey() ? Localization::path('/dashboard/organization/members') : null,
        ];
    }

    private function queueSettledCheckoutGoal(Request $request, AdminImpersonationService $impersonation): void
    {
        if ($impersonation->isActive($request)) {
            return;
        }

        $publicId = $request->session()->get('billing.intent_public_id');

        if (! is_string($publicId) || $publicId === '') {
            return;
        }

        $paid = PaymentIntent::query()
            ->where('public_id', $publicId)
            ->where('user_id', $request->user()->getKey())
            ->where('status', 'paid')
            ->exists();

        if ($paid) {
            AnalyticsGoals::queueCheckoutPaid($publicId);
        }
    }

    private function resolveResultState(?PaymentIntent $intent): string
    {
        if (! $intent) {
            return 'not_found';
        }

        return match ((string) $intent->status) {
            'paid' => match (true) {
                data_get($intent->metadata, CheckoutService::ACTIVATION_WITHHELD) === true => 'withheld',
                app(CheckoutService::class)->licenceActivationDeferred($intent) => 'licence_deferred',
                default => 'paid',
            },
            'failed' => 'failed',
            'cancelled' => 'cancelled',
            'expired' => 'expired',
            default => 'pending',
        };
    }
}
