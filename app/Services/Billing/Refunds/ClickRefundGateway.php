<?php

namespace App\Services\Billing\Refunds;

use App\Models\Payment;
use App\Models\PaymentTransaction;
use Illuminate\Support\Facades\Http;
use Throwable;

class ClickRefundGateway implements RefundGatewayContract
{
    public function refund(
        Payment $payment,
        int $amountMinor,
        string $reason,
        string $idempotencyKey,
        ?PaymentTransaction $chargeTransaction = null,
    ): RefundGatewayResult {
        // Fail closed: the signature formula and response contract below are not
        // verified against official provider fixtures, so no money-moving request
        // leaves the process until an operator certifies them explicitly.
        if (! (bool) config('edugames.payments.click.refund_contract_certified', false)) {
            return RefundGatewayResult::pending('provider_contract_uncertified', ['provider' => 'click']);
        }

        $url = trim((string) config('edugames.payments.click.refund_url'));
        $serviceId = trim((string) config('edugames.payments.click.service_id'));
        $merchantId = trim((string) config('edugames.payments.click.merchant_id'));
        $secret = trim((string) config('edugames.payments.click.secret_key'));

        if ($url === '' || $serviceId === '' || $merchantId === '' || $secret === '') {
            return RefundGatewayResult::pending('provider_config_missing', ['provider' => 'click']);
        }

        $providerTransactionId = (string) ($chargeTransaction?->external_id ?: $payment->external_transaction_id);
        $signatureInput = implode(':', [$serviceId, $merchantId, $providerTransactionId, $amountMinor, $idempotencyKey]);
        $signature = hash_hmac('sha256', $signatureInput, $secret);

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout(30)
                ->connectTimeout(10)
                ->withHeaders(['Idempotency-Key' => $idempotencyKey])
                ->post($url, [
                    'service_id' => $serviceId,
                    'merchant_id' => $merchantId,
                    'transaction_id' => $providerTransactionId,
                    'amount_minor' => $amountMinor,
                    'currency' => $payment->currency ?: 'UZS',
                    'reason' => $reason,
                    'signature' => $signature,
                ]);
        } catch (Throwable) {
            return RefundGatewayResult::pending('provider_unavailable', ['provider' => 'click']);
        }

        return $this->parse($response->status(), (array) $response->json());
    }

    private function parse(int $httpStatus, array $data): RefundGatewayResult
    {
        $status = strtolower(trim((string) (data_get($data, 'status') ?: data_get($data, 'result.status'))));
        $externalId = trim((string) (data_get($data, 'refund_id') ?: data_get($data, 'transaction_id') ?: data_get($data, 'id')));
        $safe = ['provider' => 'click', 'http_status' => $httpStatus, 'provider_status' => $status];

        if ($httpStatus >= 200 && $httpStatus < 300
            && in_array($status, ['success', 'refunded', 'completed'], true)
            && $externalId !== '') {
            return RefundGatewayResult::refunded($externalId, $safe);
        }

        return RefundGatewayResult::pending('provider_response_unconfirmed', $safe);
    }
}
