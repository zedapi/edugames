<?php

namespace App\Services\Organizations;

use App\Models\Organization;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\PaymentProvider;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * The one writer of money that reached us for a school past every online rail. The caller's
 * key makes one act write one payment.
 */
class LicencePaymentWriter
{
    public const PROVIDER_CODE = 'bank_transfer';

    public function write(
        OrganizationSubscription $licence,
        ?Organization $organization,
        string $key,
        string $transactionId,
        int $seats,
        int $amountMinor,
        string $currency,
        ?Carbon $receivedAt = null,
    ): ?Payment {
        $existing = Payment::query()
            ->where('organization_subscription_id', $licence->getKey())
            ->where('note', $key)
            ->first();

        if ($existing instanceof Payment || ! $organization instanceof Organization) {
            return $existing;
        }

        // `billing:open-rail` is the one writer that opens a rail; a lazily created row stays
        // closed like every other, since `is_active` alone renders a checkout card.
        $provider = PaymentProvider::query()->firstOrCreate(
            ['code' => self::PROVIDER_CODE],
            ['name' => 'Bank Transfer', 'is_active' => false],
        );

        $payment = (new Payment)->forceFill([
            'public_id' => (string) Str::ulid(),
            'user_id' => $organization->owner_user_id,
            'plan_id' => $licence->plan_id,
            'organization_subscription_id' => $licence->getKey(),
            'seats' => $seats,
            'provider_id' => $provider->getKey(),
            'amount_minor' => $amountMinor,
            'currency' => $currency,
            'status' => 'paid',
            // Money received past the rails is real revenue, unlike the zero-amount admin
            // grants is_synthetic was introduced for.
            'is_synthetic' => false,
            'external_transaction_id' => mb_substr($transactionId, 0, 255),
            'note' => $key,
            // Revenue, its timeline and the payments table all read `created_at`.
            ...($receivedAt === null ? [] : [
                'paid_at' => $receivedAt,
                'created_at' => $receivedAt,
                'updated_at' => $receivedAt,
            ]),
        ]);
        $payment->save();

        return $payment;
    }
}
