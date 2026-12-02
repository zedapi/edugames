<?php

namespace App\Services\Billing\Webhooks;

use App\Models\PaymentIntent;
use App\Models\User;
use App\Services\Billing\CheckoutService;

class LegacyReferenceResolver
{
    public function __construct(
        private readonly CheckoutService $checkout,
    ) {}

    public function normalizePaynetFields(array $fields): array
    {
        $normalized = [];

        foreach ($fields as $key => $value) {
            if (is_array($value)) {
                $fieldKey = strtolower(trim((string) ($value['key'] ?? $value['name'] ?? $value['field'] ?? '')));
                $fieldValue = $value['value'] ?? $value['text'] ?? $value['content'] ?? null;
            } else {
                $fieldKey = strtolower(trim((string) $key));
                $fieldValue = $value;
            }

            if ($fieldKey === '') {
                continue;
            }

            $normalized[$fieldKey] = trim((string) $fieldValue);
        }

        return $normalized;
    }

    public function extractPaynetUsername(array $fields): ?string
    {
        if (isset($fields['username']) && trim((string) $fields['username']) !== '') {
            return trim((string) $fields['username']);
        }

        $keys = array_keys($fields);
        if (count($keys) === 1 && strtolower(trim((string) $keys[0])) !== 'tariff') {
            $candidate = trim((string) $keys[0]);

            return $candidate !== '' ? $candidate : null;
        }

        $nonTariffKeys = collect($keys)
            ->map(fn (mixed $key): string => trim((string) $key))
            ->filter(fn (string $key): bool => strtolower($key) !== 'tariff')
            ->values();

        if ($nonTariffKeys->count() === 1) {
            $candidate = $nonTariffKeys->first();
            $value = trim((string) ($fields[$candidate] ?? $fields[strtolower($candidate)] ?? ''));

            if ($candidate !== '' && $value === '') {
                return $candidate;
            }
        }

        foreach ($fields as $key => $value) {
            if (strtolower(trim((string) $key)) === 'tariff') {
                continue;
            }

            $candidate = trim((string) $value);
            if ($candidate !== '') {
                return $candidate;
            }
        }

        return null;
    }

    public function paynetBinding(array $fields): array
    {
        return [
            'account' => trim((string) (($fields['account'] ?? '') !== '' ? $fields['account'] : ($fields['username'] ?? ''))),
            'order_id' => trim((string) (($fields['order_id'] ?? '') !== '' ? $fields['order_id'] : ($fields['username'] ?? ''))),
            'payment_intent_id' => trim((string) ($fields['payment_intent_id'] ?? '')),
            'payment_intent' => trim((string) ($fields['payment_intent'] ?? '')),
            'intent' => trim((string) ($fields['intent'] ?? '')),
            'merchant_trans_id' => trim((string) ($fields['merchant_trans_id'] ?? '')),
        ];
    }

    public function resolvePaynetInformation(array $rawFields): array
    {
        $fields = $this->normalizePaynetFields($rawFields);
        $intent = $this->resolvePaynetPublicIntent($fields);

        if ($intent instanceof PaymentIntent) {
            return [
                'fields' => $fields,
                'intent' => $intent,
                'user' => $intent->user,
                'username' => $this->extractPaynetUsername($fields),
            ];
        }

        $username = $this->extractPaynetUsername($rawFields) ?? $this->extractPaynetUsername($fields);
        $user = $username !== null ? User::query()->where('username', $username)->first() : null;

        return [
            'fields' => $fields,
            'intent' => null,
            'user' => $user,
            'username' => $username,
        ];
    }

    public function resolvePaynetTransactionIntent(array $rawFields, int $amountMinor, ?string $ipAddress = null): ?PaymentIntent
    {
        $fields = $this->normalizePaynetFields($rawFields);
        $intent = $this->resolvePaynetPublicIntent($fields);

        if ($intent instanceof PaymentIntent) {
            return $intent;
        }

        $username = $this->extractPaynetUsername($rawFields) ?? $this->extractPaynetUsername($fields);
        if ($username === null) {
            return null;
        }

        $user = User::query()->where('username', $username)->first();
        if (! $user instanceof User) {
            return null;
        }

        $pending = $this->checkout->findPendingIntentForUserAmountProvider($user, 'paynet', $amountMinor);
        if ($pending instanceof PaymentIntent) {
            return $pending;
        }

        $plan = $this->checkout->resolveActivePublicPlanByExactAmountMinor($amountMinor, $user, 'paynet');
        if ($plan === null) {
            return null;
        }

        return $this->checkout->createProviderOriginIntent(
            $user,
            $plan,
            'paynet',
            $amountMinor,
            [
                'account' => $username,
                'order_id' => $username,
            ],
            $username,
            $ipAddress,
            false,
            null,
            // Both local rails settle in soum, and the amount resolver reads
            // `plans.price_minor` alone, so the figure it matched is a soum figure.
            'UZS',
        );
    }

    public function resolveClickIntent(string $merchantTransId, int $amountMinor, ?string $ipAddress = null): ?PaymentIntent
    {
        $reference = trim($merchantTransId);
        if ($reference === '') {
            return null;
        }

        $intent = $this->checkout->resolveIntentByPublicId($reference, ['click', 'click_card'], ['pending', 'paid']);
        if ($intent instanceof PaymentIntent) {
            return $intent;
        }

        $user = $this->resolveClickUser($reference);
        if (! $user instanceof User) {
            return null;
        }

        $pending = $this->checkout->findPendingIntentForUserAmountProvider($user, ['click_card', 'click'], $amountMinor);
        if ($pending instanceof PaymentIntent) {
            return $pending;
        }

        $plan = $this->checkout->resolveActivePublicPlanByExactAmountMinor($amountMinor, $user, 'click');
        if ($plan === null) {
            return null;
        }

        return $this->checkout->createProviderOriginIntent(
            $user,
            $plan,
            'click',
            $amountMinor,
            [
                'merchant_trans_id' => $reference,
                'transaction_param' => $reference,
                'order_id' => $reference,
            ],
            $reference,
            $ipAddress,
            false,
            null,
            'UZS',
        );
    }

    private function resolvePaynetPublicIntent(array $fields): ?PaymentIntent
    {
        $references = collect(array_values($this->paynetBinding($fields)))
            ->map(fn (mixed $value): string => trim((string) $value))
            ->filter()
            ->unique()
            ->values();

        if ($references->isEmpty()) {
            return null;
        }

        $resolved = $references
            ->map(fn (string $reference): ?PaymentIntent => $this->checkout->resolveIntentByPublicId($reference, ['paynet'], ['pending', 'paid']))
            ->filter()
            ->unique('id')
            ->values();

        return $resolved->count() === 1 ? $resolved->first() : null;
    }

    /**
     * Whether a Click reference names an account this platform holds. The refusal
     * classification needs the distinction resolveClickIntent() collapses into one null:
     * a reference naming nobody is the payer typing the wrong account into Click's own
     * app, while one naming a real account is a disagreement an operator has to see.
     */
    public function namesClickAccount(string $merchantTransId): bool
    {
        $reference = trim($merchantTransId);

        if ($reference === '') {
            return false;
        }

        // A reference naming an intent this platform already cancelled, failed or expired
        // is a payer paying for an entitlement that will never be granted, so it belongs
        // with the disagreements however the status filter reads it.
        return $this->checkout->resolveIntentByPublicId($reference, ['click', 'click_card'], []) instanceof PaymentIntent
            || $this->resolveClickUser($reference) instanceof User;
    }

    private function resolveClickUser(string $reference): ?User
    {
        $user = User::query()->where('username', $reference)->first();
        if ($user) {
            return $user;
        }

        if (preg_match('/^u([1-9][0-9]{0,10})$/', $reference, $matches) === 1) {
            return User::query()->find((int) $matches[1]);
        }

        return null;
    }
}
