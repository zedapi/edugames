<?php

namespace App\Services\Billing\Refunds;

use App\Models\Payment;
use App\Models\PaymentTransaction;
use Illuminate\Support\Facades\Http;
use Throwable;

class PaynetRefundGateway implements RefundGatewayContract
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
        if (! (bool) config('edugames.payments.paynet.refund_contract_certified', false)) {
            return RefundGatewayResult::pending('provider_contract_uncertified', ['provider' => 'paynet']);
        }

        $url = trim((string) config('edugames.payments.paynet.refund_url'));
        $serviceId = trim((string) config('edugames.payments.paynet.service_id'));
        $secret = trim((string) config('edugames.payments.paynet.secret_key'));

        if ($url === '' || $serviceId === '' || $secret === '') {
            return RefundGatewayResult::pending('provider_config_missing', ['provider' => 'paynet']);
        }

        $providerTransactionId = (string) ($chargeTransaction?->external_id ?: $payment->external_transaction_id);
        $payload = [
            'service_id' => $serviceId,
            'transaction_id' => $providerTransactionId,
            'amount_minor' => $amountMinor,
            'currency' => $payment->currency ?: 'UZS',
            'reason' => $reason,
            'idempotency_key' => $idempotencyKey,
        ];
        $signature = hash_hmac('sha256', json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '', $secret);

        try {
            $request = Http::acceptJson()
                ->asJson()
                ->timeout(30)
                ->connectTimeout(10)
                ->withHeaders([
                    'Idempotency-Key' => $idempotencyKey,
                    'X-Signature' => $signature,
                ]);
            $username = trim((string) config('edugames.payments.paynet.basic_auth_username'));
            $password = trim((string) config('edugames.payments.paynet.basic_auth_password'));
            if ($username !== '' && $password !== '') {
                $request = $request->withBasicAuth($username, $password);
            }
            $response = $request->post($url, $payload);
        } catch (Throwable) {
            return RefundGatewayResult::pending('provider_unavailable', ['provider' => 'paynet']);
        }

        $data = (array) $response->json();
        $status = strtolower(trim((string) (data_get($data, 'status') ?: data_get($data, 'result.status'))));
        $externalId = trim((string) (data_get($data, 'refund_id') ?: data_get($data, 'result.transaction_id') ?: data_get($data, 'transaction_id')));
        $safe = ['provider' => 'paynet', 'http_status' => $response->status(), 'provider_status' => $status];

        if ($response->successful() && in_array($status, ['success', 'refunded', 'completed'], true) && $externalId !== '') {
            return RefundGatewayResult::refunded($externalId, $safe);
        }

        return RefundGatewayResult::pending('provider_response_unconfirmed', $safe);
    }
}
