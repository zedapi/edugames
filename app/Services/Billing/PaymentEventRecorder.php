<?php

namespace App\Services\Billing;

use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Subscription;
use App\Models\User;
use App\Support\RequestId;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * The single writer of `payment_events` (owner row O-59 step B). It records only the
 * decisions that mean money cannot be accounted for; a delivery, a money movement and an
 * admin action already have their own tables and are not duplicated here.
 *
 * Two invariants bind every path through this class:
 *
 * 1. It never throws into a payment path. A failed audit write must not fail a webhook,
 *    a refund or a checkout, so both the registration and the insert are contained. The
 *    insert needs its own guard because an `afterCommit` callback runs after the PDO
 *    commit and an exception from it propagates out of `DB::transaction()` to the caller.
 * 2. A row lands only if the state it describes did. Inside a transaction the write is
 *    deferred past commit, so a rolled-back ledger write leaves no row claiming it
 *    happened; outside one it is written immediately, so an observation made before any
 *    transaction opens — a clamp, a refusal, an unreachable provider — survives whatever
 *    the ledger does next. `created_at` is stamped when the decision was made, not when
 *    the transaction committed.
 */
class PaymentEventRecorder
{
    private const CONTEXT_VALUE_LIMIT = 200;

    /** @var array<string, int|null> */
    private array $providerIds = [];

    public function __construct(private readonly WebhookAuditService $audit) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public function record(
        string $event,
        string $severity,
        ?string $providerCode = null,
        ?Payment $payment = null,
        ?PaymentIntent $intent = null,
        ?Subscription $subscription = null,
        ?User $user = null,
        ?int $amountMinor = null,
        ?string $externalId = null,
        array $context = [],
    ): void {
        try {
            $code = trim((string) $providerCode);
            $providerId = $this->providerId($code)
                ?? $this->intId($payment?->provider_id)
                ?? $this->intId($intent?->provider_id);

            if ($code !== '' && $providerId === null) {
                $context = ['provider' => $code, ...$context];
            }

            $row = [
                'provider_id' => $providerId,
                'payment_id' => $this->intId($payment?->getKey()),
                'payment_intent_id' => $this->intId($intent?->getKey())
                    ?? $this->intId($payment?->payment_intent_id),
                'subscription_id' => $this->intId($subscription?->getKey())
                    ?? $this->intId($payment?->subscription_id),
                'user_id' => $this->intId($user?->getKey())
                    ?? $this->intId($payment?->user_id)
                    ?? $this->intId($intent?->user_id)
                    ?? $this->intId($subscription?->user_id),
                'event' => mb_substr($event, 0, 120),
                'severity' => in_array($severity, PaymentEvent::SEVERITIES, true)
                    ? $severity
                    : PaymentEvent::SEVERITY_ERROR,
                'amount_minor' => $amountMinor,
                'external_id' => $this->limit($externalId, 191),
                'request_id' => RequestId::current(),
                'context' => $this->safeContext($context),
                'created_at' => now(),
            ];

            DB::afterCommit(function () use ($row): void {
                try {
                    PaymentEvent::query()->create($row);
                } catch (Throwable $exception) {
                    report($exception);
                }
            });
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    /**
     * The same redaction the delivery audit trail applies, called rather than mirrored:
     * secrets replaced, personal identifiers reduced to a one-way trace. A context map is
     * scalars an operator reads, never a provider payload — `webhook_events` holds those.
     *
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function safeContext(array $context): array
    {
        return $this->truncateValues($this->audit->safeAuditPayload($context));
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    private function truncateValues(array $context): array
    {
        foreach ($context as $key => $value) {
            if (is_array($value)) {
                $context[$key] = $this->truncateValues($value);

                continue;
            }

            if (is_string($value)) {
                $context[$key] = mb_substr($value, 0, self::CONTEXT_VALUE_LIMIT);
            }
        }

        return $context;
    }

    /**
     * Resolved, never created: this recorder may not bring a rail into existence. A code
     * it cannot resolve keeps the row rather than losing it, and the caller's code is
     * carried into `context` so the rail is still named.
     */
    private function providerId(string $code): ?int
    {
        if ($code === '') {
            return null;
        }

        if (! array_key_exists($code, $this->providerIds)) {
            $this->providerIds[$code] = $this->intId(
                PaymentProvider::query()->where('code', $code)->value('id'),
            );
        }

        return $this->providerIds[$code];
    }

    private function intId(mixed $value): ?int
    {
        $id = (int) $value;

        return $id > 0 ? $id : null;
    }

    private function limit(?string $value, int $limit): ?string
    {
        $normalized = trim((string) $value);

        return $normalized !== '' ? mb_substr($normalized, 0, $limit) : null;
    }
}
