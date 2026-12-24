<?php

namespace App\Services\Billing;

use App\Models\PaymentProvider;
use App\Models\WebhookEvent;
use App\Support\AuditTrace;
use App\Support\PayloadEncoding;
use Illuminate\Database\DetectsConcurrencyErrors;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Throwable;

class WebhookAuditService
{
    use DetectsConcurrencyErrors;

    /** @var array<string, int> The key segment carrying a payer-typed account reference. */
    private const TRACED_KEY_SEGMENT = ['click' => 3, 'click_card' => 3];

    /**
     * The audit trail may never be the reason a payment callback fails. A delivery whose
     * row cannot be written is reported and answered from the state the rail could prove
     * — Click's Prepare reads its own claim back, so a lost row refuses rather than
     * leaving an unclaimed intent — never by letting the write throw into the callback.
     */
    public function record(string $providerCode, ?string $externalEventId, array $payload, string $status = 'received'): ?WebhookEvent
    {
        try {
            return $this->write($providerCode, $externalEventId, $payload, $status);
        } catch (Throwable $exception) {
            if (DB::transactionLevel() > 0 && $this->causedByConcurrencyError($exception)) {
                throw $exception;
            }

            report($exception);

            return null;
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function write(string $providerCode, ?string $externalEventId, array $payload, string $status): WebhookEvent
    {
        $provider = $this->provider($providerCode);
        $normalizedEventId = $this->eventKey($providerCode, $externalEventId);
        $data = $this->recordData($status, $payload);

        if ($normalizedEventId !== null) {
            $key = ['provider_id' => $provider->id, 'external_event_id' => $normalizedEventId];

            try {
                return $this->answer(WebhookEvent::query()->firstOrNew($key), $status, $data);
            } catch (UniqueConstraintViolationException $exception) {
                // A concurrent delivery of the same key won the insert; this one answers
                // from that row instead of failing before its handler runs.
                $event = WebhookEvent::query()->where($key)->first();

                if (! $event instanceof WebhookEvent) {
                    throw $exception;
                }

                return $this->answer($event, $status, $data);
            }
        }

        return WebhookEvent::query()->create([
            'provider_id' => $provider->id,
            'external_event_id' => null,
            ...$data,
        ]);
    }

    /**
     * An answered delivery is re-opened only by an upgrade to `processed`, so a
     * redelivery's `received` write cannot re-pin the triage badge on a row the
     * platform already settled or refused.
     *
     * @param  array<string, mixed>  $data
     */
    private function answer(WebhookEvent $event, string $status, array $data): WebhookEvent
    {
        if ($event->exists
            && in_array($event->status, WebhookEvent::ANSWERED_STATUSES, true)
            && $status !== WebhookEvent::STATUS_PROCESSED) {
            return $event;
        }

        $event->forceFill($data)->save();

        return $event;
    }

    /** @phpstan-impure */
    public function wasProcessed(string $providerCode, ?string $externalEventId): bool
    {
        $normalizedEventId = $this->eventKey($providerCode, $externalEventId);

        if ($normalizedEventId === null) {
            return false;
        }

        $provider = PaymentProvider::query()
            ->where('code', $providerCode)
            ->first();

        if (! $provider) {
            return false;
        }

        return WebhookEvent::query()
            ->where('provider_id', $provider->getKey())
            ->where('external_event_id', $normalizedEventId)
            ->where('status', 'processed')
            ->exists();
    }

    private function provider(string $providerCode): PaymentProvider
    {
        // An audit write may never activate a rail: the row it creates for an unseeded
        // provider exists to hold the evidence, not to make the rail purchasable.
        return PaymentProvider::query()->firstOrCreate(
            ['code' => $providerCode],
            ['name' => ucfirst(str_replace('_', ' ', $providerCode)), 'is_active' => false],
        );
    }

    // One key per delivery: the audit row, the replay read and the payment event must never
    // hold different strings, and the payer-typed segment is traced before it is stored.
    public function eventKey(string $providerCode, ?string $externalEventId): ?string
    {
        $normalized = trim((string) $externalEventId);

        if ($normalized === '') {
            return null;
        }

        $index = self::TRACED_KEY_SEGMENT[$providerCode] ?? null;

        if ($index === null) {
            return $normalized;
        }

        $segments = explode(':', $normalized, $index + 1);

        if (! array_key_exists($index, $segments)) {
            return $normalized;
        }

        $segments[$index] = AuditTrace::of($segments[$index]);

        return implode(':', $segments);
    }

    private function recordData(string $status, array $payload): array
    {
        return [
            'status' => $status,
            'payload' => $this->safeAuditPayload($payload),
            'processed_at' => $status === 'processed' ? now() : null,
        ];
    }

    /**
     * A payload the byte scrub rewrote is flagged on the row itself: an operator reading
     * substituted characters must be able to tell them from what the provider sent. The
     * flag is a statement about the row, so the key is reserved before it is written: a
     * delivery may neither send it nor lose its own value for it.
     */
    public function safeAuditPayload(array $payload): array
    {
        $sanitized = app(CheckoutService::class)->safeProviderPayload($payload);
        $sanitized = $this->maskAuditIdentifiers($sanitized);
        $sanitized = PayloadEncoding::reserve($sanitized, PayloadEncoding::NOTICE_KEY);

        if (PayloadEncoding::isMalformed($payload)) {
            $sanitized[PayloadEncoding::NOTICE_KEY] = PayloadEncoding::NOTICE;
        }

        return $sanitized;
    }

    private function maskAuditIdentifiers(array $payload): array
    {
        $traceableKeys = [
            'merchant_trans_id',
            'transaction_param',
            'order_id',
            'account',
            'username',
            'name',
            'email',
            'phone',
        ];

        foreach ($payload as $key => $value) {
            if (is_array($value)) {
                $payload[$key] = $this->maskAuditIdentifiers($value);

                continue;
            }

            if (! is_scalar($value) && $value !== null) {
                continue;
            }

            $normalizedKey = strtolower(trim((string) $key));

            if (! in_array($normalizedKey, $traceableKeys, true)) {
                continue;
            }

            $payload[$key] = AuditTrace::of((string) $value);
        }

        return $payload;
    }
}
