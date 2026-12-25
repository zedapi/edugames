<?php

namespace App\Http\Controllers\Billing;

use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Services\Audit\UserAuditLogService;
use App\Services\Billing\ProviderCancellationService;
use App\Services\Billing\Providers\LemonSqueezyClient;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class LemonSqueezySubscriptionController extends Controller
{
    /**
     * The portal address is a signed URL: fetched per request, handed to the redirect and
     * kept nowhere — not in a column, not in a log line, not in a webhook audit payload.
     */
    public function portal(Request $request, string $locale, LemonSqueezyClient $client): RedirectResponse
    {
        $subscription = $this->ownedProviderSubscription($request);
        // The subscription lives at the store that sold it, so the portal link is asked of
        // that store's credentials rather than whichever store is configured as default.
        $client = $client->forStore($subscription->store_key);
        $portal = $client->customerPortalUrl((string) $subscription->provider_subscription_id);

        if (! $portal['ok'] || ! $client->isProviderLink($portal['url'])) {
            // `error` reads the same for a 404, a 5xx and a link refused here; only the
            // status tells the buyer retrying is futile.
            $subscriptionIsUnknown = ! $portal['ok'] && $portal['status'] === 404;

            return back()->with('error', __($subscriptionIsUnknown
                ? 'billing.errors.provider_subscription_unknown'
                : 'billing.errors.provider_unavailable'));
        }

        return redirect()->away((string) $portal['url']);
    }

    /**
     * Cancellation is grace, not termination: the plan keeps working until the period
     * already paid for ends. The provider's own events stay the authority for status and
     * dates; only the flag that says "this will not renew" is written here.
     */
    public function cancel(Request $request, string $locale, ProviderCancellationService $cancellations, UserAuditLogService $audit): RedirectResponse
    {
        $subscription = $this->ownedProviderSubscription($request);

        if ((bool) $subscription->cancel_at_period_end) {
            return back()->with('success', $this->renewalStoppedMessage($subscription));
        }

        if (! $cancellations->stopAtProvider($subscription)) {
            return back()->with('error', __('billing.errors.provider_unavailable'));
        }

        $subscription->refresh();
        $subscription->forceFill([
            'cancel_at_period_end' => true,
            'auto_renew' => false,
            'cancel_requested_at' => now(),
            ...($cancellations->isRequestOpen($subscription) ? ['provider_cancel_confirmed_at' => now()] : []),
        ])->save();

        $audit->recordAction($request->user(), 'billing.subscription.cancel_requested', $request, [
            'entity_type' => 'subscription',
            'entity_id' => $subscription->getKey(),
            'provider' => 'lemon_squeezy',
        ]);

        return back()->with('success', $this->renewalStoppedMessage($subscription));
    }

    private function renewalStoppedMessage(Subscription $subscription): string
    {
        return __('billing.subscription.cancel_done', [
            'plan' => $subscription->plan?->name ?: __('billing.unknown_plan'),
        ]);
    }

    private function ownedProviderSubscription(Request $request): Subscription
    {
        // Read by name: the locale prefix shifts positional route-param injection.
        $subscription = Subscription::query()
            ->whereKey($request->route('subscription'))
            ->where('user_id', $request->user()->getKey())
            ->first();

        abort_if($subscription === null, 404);
        abort_unless($subscription->isProviderManaged(), 404);
        abort_if($subscription->hasStatus(SubscriptionStatus::Refunded), 404);

        return $subscription;
    }
}
