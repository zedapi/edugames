<?php

namespace App\Services\Billing\Providers;

use App\Models\PaymentEvent;
use App\Services\Billing\PaymentEventRecorder;
use App\Support\SafeExternalFailure;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class LemonSqueezyClient
{
    public const PROVIDER_CODE = 'lemon_squeezy';

    private string $storeKey = '';

    public function __construct(private readonly PaymentEventRecorder $events) {}

    /**
     * One provider code serves several stores, each with its own credentials: a call made
     * for a subscription that was sold by another store must never reach this one's api key.
     */
    public function forStore(?string $key): self
    {
        $key = trim((string) $key);
        $client = clone $this;
        $client->storeKey = $key === '' ? LemonSqueezyStores::defaultKey() : $key;

        return $client;
    }

    public function storeKey(): string
    {
        return $this->storeKey === '' ? LemonSqueezyStores::defaultKey() : $this->storeKey;
    }

    public function storeCurrency(): string
    {
        return LemonSqueezyStores::currency($this->storeKey());
    }

    public function isConfigured(): bool
    {
        foreach (['api_key', 'signing_secret', 'store_id'] as $key) {
            if ($this->config($key) === '') {
                return false;
            }
        }

        return $this->baseUrl() !== '';
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{ok:bool, url:?string, checkout_id:?string, error:string}
     */
    public function createCheckout(array $attributes, string $variantId): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'url' => null, 'checkout_id' => null, 'error' => 'provider_config_missing'];
        }

        $body = [
            'data' => [
                'type' => 'checkouts',
                'attributes' => $attributes,
                'relationships' => [
                    'store' => [
                        'data' => ['type' => 'stores', 'id' => $this->config('store_id')],
                    ],
                    'variant' => [
                        'data' => ['type' => 'variants', 'id' => $variantId],
                    ],
                ],
            ],
        ];

        try {
            $response = Http::withHeaders([
                'Accept' => 'application/vnd.api+json',
                'Content-Type' => 'application/vnd.api+json',
                'Authorization' => 'Bearer '.$this->config('api_key'),
            ])
                ->timeout(30)
                ->connectTimeout(10)
                ->withBody(json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}', 'application/vnd.api+json')
                ->post($this->baseUrl().'checkouts');
        } catch (Throwable $exception) {
            $this->logUnreachable('checkouts', $exception);

            return ['ok' => false, 'url' => null, 'checkout_id' => null, 'error' => 'provider_unavailable'];
        }

        $data = (array) $response->json();
        $url = trim((string) data_get($data, 'data.attributes.url'));
        $checkoutId = trim((string) data_get($data, 'data.id'));

        if (! $response->successful() || $url === '') {
            Log::warning('lemon_squeezy.checkout_failed', [
                'http_status' => $response->status(),
                ...$this->providerErrorClassification($data),
            ]);

            return ['ok' => false, 'url' => null, 'checkout_id' => null, 'error' => 'provider_response_unusable'];
        }

        return [
            'ok' => true,
            'url' => $url,
            'checkout_id' => $checkoutId !== '' ? $checkoutId : null,
            'error' => '',
        ];
    }

    /**
     * The buyer's signed portal address. It is read per request and handed straight to a
     * redirect: it is never stored, never logged and never written to a webhook audit row.
     *
     * @return array{ok:bool, url:?string, error:string, status:int}
     */
    public function customerPortalUrl(string $subscriptionId): array
    {
        $response = $this->send('get', 'subscriptions/'.rawurlencode($subscriptionId));

        if (! $response['ok']) {
            return ['ok' => false, 'url' => null, 'error' => $response['error'], 'status' => $response['status']];
        }

        $url = trim((string) data_get($response['data'], 'data.attributes.urls.customer_portal'));

        return $url === ''
            ? ['ok' => false, 'url' => null, 'error' => 'provider_response_unusable', 'status' => $response['status']]
            : ['ok' => true, 'url' => $url, 'error' => '', 'status' => $response['status']];
    }

    /**
     * `$timeoutSeconds` exists for the webhook path: a delivery is answered inside the
     * provider's own timeout, so a slow reply there must fail fast and let the retry
     * carry the work rather than turn one renewal into a timed-out redelivery.
     *
     * @return array{ok:bool, renews_at:?string, error:string}
     */
    public function subscriptionRenewsAt(string $subscriptionId, ?int $timeoutSeconds = null): array
    {
        if (trim($subscriptionId) === '') {
            return ['ok' => false, 'renews_at' => null, 'error' => 'subscription_id_missing'];
        }

        $response = $this->send('get', 'subscriptions/'.rawurlencode($subscriptionId), [], $timeoutSeconds);

        if (! $response['ok']) {
            return ['ok' => false, 'renews_at' => null, 'error' => $response['error']];
        }

        $renewsAt = trim((string) data_get($response['data'], 'data.attributes.renews_at'));

        return $renewsAt === ''
            ? ['ok' => false, 'renews_at' => null, 'error' => 'provider_response_unusable']
            : ['ok' => true, 'renews_at' => $renewsAt, 'error' => ''];
    }

    /**
     * @return array{ok:bool, attributes:array<string, mixed>, error:string}
     */
    public function subscriptionState(string $subscriptionId, ?int $timeoutSeconds = null): array
    {
        if (trim($subscriptionId) === '') {
            return ['ok' => false, 'attributes' => [], 'error' => 'subscription_id_missing'];
        }

        $response = $this->send('get', 'subscriptions/'.rawurlencode($subscriptionId), [], $timeoutSeconds);

        if (! $response['ok']) {
            return ['ok' => false, 'attributes' => [], 'error' => $response['error']];
        }

        $attributes = data_get($response['data'], 'data.attributes');
        $attributes = is_array($attributes) ? $attributes : [];
        unset($attributes['urls']);

        return trim((string) ($attributes['status'] ?? '')) === ''
            ? ['ok' => false, 'attributes' => [], 'error' => 'provider_response_unusable']
            : ['ok' => true, 'attributes' => $attributes, 'error' => ''];
    }

    /**
     * The vendor's own application host, which serves invoices, `my-orders` receipts and
     * the customer portal for every store. It is reserved by the vendor and is not a
     * merchant store slug, so naming it here does not widen the set to other merchants.
     */
    private const VENDOR_APP_HOST = 'app.lemonsqueezy.com';

    /**
     * A provider-returned address is only followed when it belongs to a store this
     * platform has configured: an open redirect through this application's own domain is
     * what the check refuses, and a single-label match on the vendor domain would have
     * accepted another merchant's store just as readily. The accepted set is every
     * configured store's checkout and store host plus the vendor application host above —
     * nothing else, and an unconfigured domain contributes nothing rather than opening the
     * set.
     */
    public function isProviderLink(?string $url): bool
    {
        $parts = parse_url(trim((string) $url));

        if (! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        $allowed = array_filter([
            ...LemonSqueezyStores::domains(),
            self::VENDOR_APP_HOST,
        ]);

        return $host !== '' && in_array($host, $allowed, true);
    }

    /**
     * The provider keeps a cancelled subscription live until its paid period ends and
     * reports that back through `subscription_updated`, which stays the only writer of
     * local subscription state.
     *
     * @return array{ok:bool, status:string, error:string}
     */
    public function cancelSubscription(string $subscriptionId): array
    {
        $response = $this->send('delete', 'subscriptions/'.rawurlencode($subscriptionId));

        if (! $response['ok']) {
            return ['ok' => false, 'status' => '', 'error' => $response['error']];
        }

        return [
            'ok' => true,
            'status' => strtolower(trim((string) data_get($response['data'], 'data.attributes.status'))),
            'error' => '',
        ];
    }

    /**
     * @return array{ok:bool, status:int, data:array<string, mixed>, error:string}
     */
    public function refundOrder(string $orderId, int $amountMinor): array
    {
        if ($amountMinor <= 0) {
            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'refund_amount_invalid'];
        }

        return $this->send('post', 'orders/'.rawurlencode($orderId).'/refund', [
            'data' => [
                'type' => 'orders',
                'id' => $orderId,
                'attributes' => ['amount' => $amountMinor],
            ],
        ]);
    }

    /**
     * The buyer's own document page for one charge at the provider, read per click and
     * handed to a redirect exactly like the portal address: never stored, never logged.
     *
     * This is deliberately not `POST /generate-invoice`. That endpoint is the seller's:
     * it renders a PDF from `name`/`address`/`city`/`state`/`zip_code`/`country` query
     * parameters — the buyer's own requisites, which the provider is making required and
     * which this application never collects. Called without them the returned link
     * answers `302` to the provider's login instead of a document. The buyer-facing page
     * below is where the provider expects the buyer to enter those requisites and
     * generate the PDF themselves, and it opens on the signature alone.
     *
     * @return array{ok:bool, url:?string, error:string}
     */
    public function invoiceUrl(string $resource, string $resourceId): array
    {
        $urlKey = match ($resource) {
            'orders' => 'receipt',
            'subscription-invoices' => 'invoice_url',
            default => null,
        };

        if ($urlKey === null) {
            return ['ok' => false, 'url' => null, 'error' => 'invoice_resource_unsupported'];
        }

        $response = $this->send('get', $resource.'/'.rawurlencode($resourceId));

        if (! $response['ok']) {
            return ['ok' => false, 'url' => null, 'error' => $response['error']];
        }

        $url = trim((string) data_get($response['data'], 'data.attributes.urls.'.$urlKey));

        return $url === ''
            ? ['ok' => false, 'url' => null, 'error' => 'provider_response_unusable']
            : ['ok' => true, 'url' => $url, 'error' => ''];
    }

    /**
     * A subscription item names the price record it renews on, and that record — not the
     * `custom_price` the first charge was taken at — is what the provider bills next
     * period. Reading its amount is the only way this platform can see, from its own side,
     * whether the published "the same amount again" still holds.
     *
     * @return array{ok:bool, unit_price_minor:?int, error:string}
     */
    public function priceUnitAmountMinor(string $priceId, ?int $timeoutSeconds = null): array
    {
        if (trim($priceId) === '') {
            return ['ok' => false, 'unit_price_minor' => null, 'error' => 'price_id_missing'];
        }

        $response = $this->send('get', 'prices/'.rawurlencode($priceId), [], $timeoutSeconds);

        if (! $response['ok']) {
            return ['ok' => false, 'unit_price_minor' => null, 'error' => $response['error']];
        }

        $unitPrice = data_get($response['data'], 'data.attributes.unit_price');

        return is_numeric($unitPrice)
            ? ['ok' => true, 'unit_price_minor' => (int) $unitPrice, 'error' => '']
            : ['ok' => false, 'unit_price_minor' => null, 'error' => 'provider_response_unusable'];
    }

    /**
     * The first charge is an order and a renewal is a subscription invoice; each has its
     * own endpoint. A charge payload that names neither resolves to nothing, so the button
     * offering the document and the redirect serving it read one rule.
     *
     * @param  array<string, mixed>|null  $chargePayload
     * @return array{0: ?string, 1: ?string}
     */
    public static function invoiceTargetFromCharge(?array $chargePayload): array
    {
        $type = strtolower(trim((string) data_get($chargePayload, 'data.type')));
        $resourceId = trim((string) data_get($chargePayload, 'data.id'));

        if ($resourceId === '' || ! in_array($type, ['orders', 'subscription-invoices'], true)) {
            return [null, null];
        }

        return [$type, $resourceId];
    }

    /**
     * The store's own currency, as the provider states it. The adapter's local assertion is
     * the fail-closed control; this is how a configured currency is proved against the
     * account rather than merely declared.
     *
     * @return array{ok:bool, currency:?string, error:string}
     */
    public function providerStoreCurrency(?int $timeoutSeconds = null): array
    {
        $storeId = $this->config('store_id');

        if ($storeId === '') {
            return ['ok' => false, 'currency' => null, 'error' => 'store_id_missing'];
        }

        $response = $this->send('get', 'stores/'.rawurlencode($storeId), [], $timeoutSeconds);

        if (! $response['ok']) {
            return ['ok' => false, 'currency' => null, 'error' => $response['error']];
        }

        $currency = strtoupper(trim((string) data_get($response['data'], 'data.attributes.currency')));

        return $currency === ''
            ? ['ok' => false, 'currency' => null, 'error' => 'provider_response_unusable']
            : ['ok' => true, 'currency' => $currency, 'error' => ''];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array{ok:bool, status:int, data:array<string, mixed>, error:string}
     */
    private function send(string $method, string $path, array $body = [], ?int $timeoutSeconds = null): array
    {
        if (! $this->isConfigured()) {
            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'provider_config_missing'];
        }

        try {
            $request = Http::withHeaders([
                'Accept' => 'application/vnd.api+json',
                'Content-Type' => 'application/vnd.api+json',
                'Authorization' => 'Bearer '.$this->config('api_key'),
            ])
                ->timeout($timeoutSeconds !== null ? max(1, $timeoutSeconds) : 30)
                ->connectTimeout($timeoutSeconds !== null ? max(1, min(5, $timeoutSeconds)) : 10);

            if ($body !== []) {
                $request = $request->withBody(
                    json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}',
                    'application/vnd.api+json',
                );
            }

            $url = $this->baseUrl().$path;
            $response = match ($method) {
                'get' => $request->get($url),
                'post' => $request->post($url),
                'delete' => $request->delete($url),
                default => throw new InvalidArgumentException('Unsupported provider request method.'),
            };
        } catch (Throwable $exception) {
            $this->logUnreachable($path, $exception);

            return ['ok' => false, 'status' => 0, 'data' => [], 'error' => 'provider_unavailable'];
        }

        $data = (array) $response->json();

        if (! $response->successful()) {
            // The response body can carry the signed link this call exists to fetch, so
            // only the status code is ever logged.
            Log::warning('lemon_squeezy.api_call_failed', [
                'path' => $path,
                'http_status' => $response->status(),
            ]);
            $this->events->record(
                PaymentEvent::PROVIDER_CALL_FAILED,
                PaymentEvent::SEVERITY_WARNING,
                providerCode: self::PROVIDER_CODE,
                context: ['path' => $path, 'http_status' => $response->status()],
            );

            return ['ok' => false, 'status' => $response->status(), 'data' => [], 'error' => 'provider_response_unusable'];
        }

        return ['ok' => true, 'status' => $response->status(), 'data' => $data, 'error' => ''];
    }

    /**
     * A transport failure never reaches a response, so without this line the rail fails
     * silently: the buyer sees the generic unavailable message and the log holds nothing.
     * Only allowlisted transport metadata is recorded because exception text can quote a
     * signed URL, host header, or credential supplied by a misconfigured endpoint.
     */
    private function logUnreachable(string $path, Throwable $exception): void
    {
        Log::warning('lemon_squeezy.api_call_unreachable', [
            'path' => $path,
            ...SafeExternalFailure::context($exception),
        ]);
        // The transport reason is deliberately not stored: only the exception class is a
        // stable identifier, while the message can carry a signed URL or a host header.
        $this->events->record(
            PaymentEvent::PROVIDER_CALL_UNREACHABLE,
            PaymentEvent::SEVERITY_WARNING,
            providerCode: self::PROVIDER_CODE,
            context: ['path' => $path, 'exception' => $exception::class],
        );
    }

    /**
     * @param  array<mixed>  $data
     * @return array{error_status?: string, error_title?: string}
     */
    private function providerErrorClassification(array $data): array
    {
        $classification = [];
        $status = data_get($data, 'errors.0.status');
        $title = data_get($data, 'errors.0.title');

        if (is_string($status) && preg_match('/^[1-5][0-9]{2}$/', $status) === 1) {
            $classification['error_status'] = $status;
        }

        if (is_string($title) && preg_match('/^[A-Za-z][A-Za-z \'-]{0,63}$/', $title) === 1) {
            $classification['error_title'] = $title;
        }

        return $classification;
    }

    private function baseUrl(): string
    {
        $url = $this->config('api_url');

        return $url === '' ? '' : rtrim($url, '/').'/';
    }

    private function config(string $key): string
    {
        if ($key === 'api_url') {
            return trim((string) config('edugames.payments.lemon_squeezy.api_url'));
        }

        return LemonSqueezyStores::value($this->storeKey(), $key);
    }
}
