<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\Providers\LemonSqueezyClient;
use App\Services\Billing\Webhooks\LemonSqueezyWebhookService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The payment provider's own invoice, offered beside the platform's receipt, which stays
 * the primary document. The download link is generated per click and, like the customer
 * portal address, is never stored and never logged.
 */
class ProviderInvoiceController extends Controller
{
    public function __invoke(
        Request $request,
        string $locale,
        string $payment,
        CheckoutService $checkout,
        LemonSqueezyClient $client,
    ): RedirectResponse {
        $record = Payment::query()
            ->where('public_id', $payment)
            ->where('user_id', $request->user()->getKey())
            ->firstOrFail();

        abort_if($record->isEnteredByHand(), 404);

        $charge = PaymentTransaction::query()
            ->where('payment_id', $record->getKey())
            ->where('provider_id', $checkout->resolveProviderRow(LemonSqueezyWebhookService::PROVIDER_CODE)->getKey())
            ->where('type', 'charge')
            ->latest('id')
            ->first();

        [$resource, $resourceId] = LemonSqueezyClient::invoiceTargetFromCharge($charge?->payload);

        if ($resource === null || $resourceId === null) {
            abort(404);
        }

        // The document belongs to the store that took the charge.
        $client = $client->forStore($record->store_key);
        $invoice = $client->invoiceUrl($resource, $resourceId);

        if (! $invoice['ok'] || ! $client->isProviderLink($invoice['url'])) {
            return back()->with('error', __('billing.errors.provider_invoice_unavailable'));
        }

        return redirect()->away((string) $invoice['url']);
    }
}
