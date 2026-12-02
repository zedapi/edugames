<?php

namespace App\Services\Billing\Refunds;

use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Services\Billing\Providers\LemonSqueezyClient;

class LemonSqueezyRefundGateway implements RefundGatewayContract
{
    public function __construct(private readonly LemonSqueezyClient $client) {}

    public function refund(
        Payment $payment,
        int $amountMinor,
        string $reason,
        string $idempotencyKey,
        ?PaymentTransaction $chargeTransaction = null,
    ): RefundGatewayResult {
        // The request contract is not certified against provider fixtures and the
        // published refund clause for this rail is still counsel-gated, so no
        // money-moving call leaves the process; an approved refund stays manual.
        if (! (bool) config('edugames.payments.lemon_squeezy.refund_contract_certified', false)) {
            return RefundGatewayResult::pending('provider_contract_uncertified', ['provider' => 'lemon_squeezy']);
        }

        if ($amountMinor <= 0) {
            return RefundGatewayResult::pending('refund_amount_invalid', ['provider' => 'lemon_squeezy']);
        }

        $orderId = $this->resolveOrderId($chargeTransaction);

        // Only an order can be refunded through this endpoint. A renewal charge is a
        // subscription invoice, and guessing an order id for it would either refund the
        // wrong charge or refund nothing while reporting success.
        if ($orderId === null) {
            return RefundGatewayResult::pending('provider_order_id_unresolved', ['provider' => 'lemon_squeezy']);
        }

        // The order belongs to the store that sold it, and its amount is in that store's
        // own minor units: refunding through the other store's credentials would answer
        // for a charge this payment never made.
        $response = $this->client->forStore($payment->store_key)->refundOrder($orderId, $amountMinor);
        $safe = ['provider' => 'lemon_squeezy', 'http_status' => $response['status']];

        if (! $response['ok']) {
            return RefundGatewayResult::pending($response['error'] ?: 'provider_response_unconfirmed', $safe);
        }

        $refunded = data_get($response['data'], 'data.attributes.refunded');
        $externalId = trim((string) data_get($response['data'], 'data.id'));

        if ($refunded !== true || $externalId === '') {
            return RefundGatewayResult::pending('provider_response_unconfirmed', $safe);
        }

        return RefundGatewayResult::refunded('order-'.$externalId, $safe);
    }

    private function resolveOrderId(?PaymentTransaction $chargeTransaction): ?string
    {
        if (! $chargeTransaction instanceof PaymentTransaction) {
            return null;
        }

        $type = strtolower(trim((string) data_get($chargeTransaction->payload, 'data.type')));

        if ($type !== '' && $type !== 'orders') {
            return null;
        }

        $orderId = trim((string) data_get($chargeTransaction->payload, 'data.id'));

        if ($orderId === '' && ctype_digit(trim((string) $chargeTransaction->external_id))) {
            $orderId = trim((string) $chargeTransaction->external_id);
        }

        return ctype_digit($orderId) ? $orderId : null;
    }
}
