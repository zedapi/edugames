<?php

namespace App\Services\Billing\Providers;

use App\Support\Money;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Server-to-server client for Click's card_token (recurring) API.
 *
 * Flow: request a token from card details → verify it with the SMS code Click sends →
 * charge the (now permanent) token for each subscription period. The raw PAN is only ever
 * forwarded to Click over TLS; it is never stored or logged. Only the returned token
 * (encrypted) plus a masked display number are persisted.
 *
 * Base: https://api.click.uz/v2/merchant/
 * Auth header: "Auth: {merchant_user_id}:{sha1(timestamp + secret_key)}:{timestamp}"
 */
class ClickCardTokenGateway
{
    public const OUTCOME_PAID = 'paid';

    public const OUTCOME_PENDING = 'pending';

    public const OUTCOME_FAILED = 'failed';

    public const STATE_NOT_FOUND = 'not_found';

    public const ERROR_UNREACHABLE = -1000;

    private const PAYMENT_STATUS_SUCCESS = 2;

    private const TRANSPORT_ANSWERED = 'answered';

    private const TRANSPORT_REJECTED = 'rejected';

    private const TRANSPORT_UNREACHABLE = 'unreachable';

    public function recurringEnabled(): bool
    {
        return (bool) config('edugames.payments.click.recurring_enabled', false) && $this->isConfigured();
    }

    public function recurringEnabledFor(?Authenticatable $user): bool
    {
        if (! $this->recurringEnabled()) {
            return false;
        }

        $listed = trim((string) config('edugames.payments.click.recurring_user_ids', ''));
        if ($listed === '') {
            return true;
        }

        $allowed = array_filter(array_map('intval', explode(',', $listed)), fn (int $id): bool => $id > 0);

        return $user !== null && in_array((int) $user->getAuthIdentifier(), $allowed, true);
    }

    public function isConfigured(): bool
    {
        foreach (['service_id', 'merchant_user_id', 'secret_key', 'card_api_url'] as $key) {
            if ($this->config($key) === '') {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array{ok:bool, card_token:?string, phone_number:?string, error_code:int, error_note:string}
     */
    public function requestToken(string $cardNumber, string $expireDate, bool $temporary = false): array
    {
        $response = $this->post('card_token/request', [
            'service_id' => (int) $this->config('service_id'),
            'card_number' => preg_replace('/\D/', '', $cardNumber),
            'expire_date' => preg_replace('/\D/', '', $expireDate),
            'temporary' => $temporary ? 1 : 0,
        ]);

        return [
            'ok' => $response['ok'] && ! empty($response['data']['card_token']),
            'card_token' => $response['data']['card_token'] ?? null,
            'phone_number' => $response['data']['phone_number'] ?? null,
            'error_code' => (int) ($response['data']['error_code'] ?? $response['error_code']),
            'error_note' => (string) ($response['data']['error_note'] ?? $response['error_note']),
        ];
    }

    /**
     * @return array{ok:bool, card_number:?string, error_code:int, error_note:string}
     */
    public function verifyToken(string $cardToken, string $smsCode): array
    {
        $response = $this->post('card_token/verify', [
            'service_id' => (int) $this->config('service_id'),
            'card_token' => $cardToken,
            'sms_code' => preg_replace('/\D/', '', $smsCode),
        ]);

        return [
            'ok' => $response['ok'],
            'card_number' => $response['data']['card_number'] ?? null,
            'error_code' => (int) ($response['data']['error_code'] ?? $response['error_code']),
            'error_note' => (string) ($response['data']['error_note'] ?? $response['error_note']),
        ];
    }

    /**
     * @return array{outcome:string, payment_id:?string, payment_status:?int, error_code:int, error_note:string}
     */
    public function payByToken(string $cardToken, int $amountMinor, string $merchantTransId): array
    {
        $response = $this->post('card_token/payment', [
            'service_id' => (int) $this->config('service_id'),
            'card_token' => $cardToken,
            'amount' => Money::major($amountMinor),
            'transaction_parameter' => $merchantTransId,
        ]);

        $paymentId = $response['data']['payment_id'] ?? null;
        $paymentStatus = isset($response['data']['payment_status']) ? (int) $response['data']['payment_status'] : null;

        return [
            'outcome' => $this->chargeOutcome($response, $paymentStatus),
            'payment_id' => $paymentId !== null && $paymentId !== '' ? (string) $paymentId : null,
            'payment_status' => $paymentStatus,
            'error_code' => (int) ($response['data']['error_code'] ?? $response['error_code']),
            'error_note' => (string) ($response['data']['error_note'] ?? $response['error_note']),
        ];
    }

    /**
     * @return array{state:string, payment_id:?string, payment_status:?int, error_code:int}
     */
    public function paymentStatus(string $paymentId): array
    {
        return $this->statusLookup('payment/status/'.(int) $this->config('service_id').'/'.rawurlencode($paymentId), false);
    }

    /**
     * @return array{state:string, payment_id:?string, payment_status:?int, error_code:int}
     */
    public function paymentStatusByMerchantTransId(string $merchantTransId, CarbonInterface $date): array
    {
        return $this->statusLookup(sprintf(
            'payment/status_by_mti/%d/%s/%s',
            (int) $this->config('service_id'),
            rawurlencode($merchantTransId),
            $date->format('Y-m-d'),
        ), true);
    }

    public function deleteToken(string $cardToken): bool
    {
        try {
            $serviceId = (int) $this->config('service_id');
            $response = Http::withHeaders($this->authHeaders())
                ->acceptJson()
                ->timeout(30)
                ->connectTimeout(10)
                ->delete($this->baseUrl().'card_token/'.$serviceId.'/'.$cardToken);

            $errorCode = $this->answerCode($response, (array) $response->json());
            $deleted = $response->successful() && $errorCode === 0;

            if (! $deleted) {
                Log::warning('billing.card_token.delete_refused', ['error_code' => $errorCode, 'http_status' => $response->status()]);
            }

            return $deleted;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $json
     * @return array{ok:bool, data:array<string, mixed>, error_code:int, error_note:string, transport:string}
     */
    private function post(string $path, array $json): array
    {
        try {
            $response = Http::withHeaders($this->authHeaders())
                ->acceptJson()
                ->asJson()
                ->timeout(30)
                ->connectTimeout(10)
                ->post($this->baseUrl().$path, $json);
        } catch (Throwable $exception) {
            return ['ok' => false, 'data' => [], 'error_code' => self::ERROR_UNREACHABLE, 'error_note' => 'network_error', 'transport' => self::TRANSPORT_UNREACHABLE];
        }

        $data = (array) $response->json();
        // Click signals success with error_code === 0.
        $errorCode = $this->answerCode($response, $data);
        $ok = $response->successful() && $errorCode === 0;

        return [
            'ok' => $ok,
            'data' => $data,
            'error_code' => $errorCode,
            'error_note' => (string) ($data['error_note'] ?? ''),
            'transport' => $this->transportState($response),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function answerCode(Response $response, array $data): int
    {
        return (int) ($data['error_code'] ?? ($response->successful() ? 0 : -1));
    }

    /**
     * @param  array{ok:bool, data:array<string, mixed>, error_code:int, error_note:string, transport:string}  $response
     */
    private function chargeOutcome(array $response, ?int $paymentStatus): string
    {
        if ($response['transport'] !== self::TRANSPORT_ANSWERED) {
            return $response['transport'] === self::TRANSPORT_REJECTED ? self::OUTCOME_FAILED : self::OUTCOME_PENDING;
        }

        if ($response['error_code'] !== 0) {
            return self::OUTCOME_FAILED;
        }

        return match (true) {
            $paymentStatus === self::PAYMENT_STATUS_SUCCESS => self::OUTCOME_PAID,
            $paymentStatus !== null && $paymentStatus < 0 => self::OUTCOME_FAILED,
            default => self::OUTCOME_PENDING,
        };
    }

    /**
     * @return array{state:string, payment_id:?string, payment_status:?int, error_code:int}
     */
    private function statusLookup(string $path, bool $mayReportAbsence): array
    {
        try {
            $response = Http::withHeaders($this->authHeaders())
                ->acceptJson()
                ->timeout(30)
                ->connectTimeout(10)
                ->get($this->baseUrl().$path);
        } catch (Throwable) {
            return ['state' => self::OUTCOME_PENDING, 'payment_id' => null, 'payment_status' => null, 'error_code' => self::ERROR_UNREACHABLE];
        }

        $data = (array) $response->json();
        $errorCode = array_key_exists('error_code', $data) ? (int) $data['error_code'] : null;
        $paymentId = isset($data['payment_id']) && $data['payment_id'] !== '' ? (string) $data['payment_id'] : null;
        $paymentStatus = isset($data['payment_status']) ? (int) $data['payment_status'] : null;

        $state = match (true) {
            ! $response->successful(), $errorCode === null => self::OUTCOME_PENDING,
            $errorCode !== 0 => $mayReportAbsence && $paymentId === null && $this->confirmsAbsence($errorCode)
                ? self::STATE_NOT_FOUND
                : self::OUTCOME_PENDING,
            $paymentStatus === self::PAYMENT_STATUS_SUCCESS => self::OUTCOME_PAID,
            $paymentStatus !== null && $paymentStatus < 0 => self::OUTCOME_FAILED,
            default => self::OUTCOME_PENDING,
        };

        return ['state' => $state, 'payment_id' => $paymentId, 'payment_status' => $paymentStatus, 'error_code' => (int) $errorCode];
    }

    private function confirmsAbsence(int $errorCode): bool
    {
        $codes = config('edugames.payments.click.not_found_error_codes', []);

        return is_array($codes) && in_array($errorCode, array_map('intval', $codes), true);
    }

    private function transportState(Response $response): string
    {
        if ($response->serverError()) {
            return self::TRANSPORT_UNREACHABLE;
        }

        return $response->clientError() ? self::TRANSPORT_REJECTED : self::TRANSPORT_ANSWERED;
    }

    /**
     * @return array<string, string>
     */
    private function authHeaders(): array
    {
        $timestamp = (string) now()->getTimestamp();
        $digest = sha1($timestamp.$this->config('secret_key'));

        return [
            'Auth' => $this->config('merchant_user_id').':'.$digest.':'.$timestamp,
        ];
    }

    private function baseUrl(): string
    {
        return rtrim($this->config('card_api_url'), '/').'/';
    }

    private function config(string $key): string
    {
        return trim((string) config('edugames.payments.click.'.$key));
    }
}
