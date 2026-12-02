<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentProvider;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function paidAtBackfillMigration(): object
{
    return require database_path('migrations/2026_08_31_100000_backfill_payments_paid_at.php');
}

/**
 * Written straight to the table so the model hook cannot stamp paid_at: this is the
 * legacy row shape the backfill exists for.
 */
function legacyPaidPayment(User $user, PaymentProvider $provider, array $overrides = []): int
{
    return (int) DB::table('payments')->insertGetId(array_merge([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 100000,
        'currency' => 'UZS',
        'status' => 'paid',
        'paid_at' => null,
        'is_synthetic' => 0,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ], $overrides));
}

it('stamps paid_at when a payment first becomes paid and never moves it on a later save', function (): void {
    $user = User::factory()->create();
    $provider = PaymentProvider::query()->create(['code' => 'paynet', 'name' => 'PAYNET', 'is_active' => true]);
    $confirmedAt = CarbonImmutable::parse('2026-03-01 09:00:00');

    $payment = Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 100000,
        'currency' => 'UZS',
        'status' => PaymentStatus::Pending->value,
    ]);

    expect($payment->paid_at)->toBeNull();

    $this->travelTo($confirmedAt);
    $payment->forceFill(['status' => PaymentStatus::Paid->value])->save();

    expect($payment->fresh()->paid_at->equalTo($confirmedAt))->toBeTrue();

    $this->travelTo($confirmedAt->addDays(5));
    $payment->fresh()->forceFill([
        'status' => PaymentStatus::Paid->value,
        'external_transaction_id' => 're-confirmed-990001',
    ])->save();

    expect($payment->fresh()->paid_at->equalTo($confirmedAt))->toBeTrue();
});

it('keeps a backdated paid insert on its own created_at instead of the import instant', function (): void {
    $user = User::factory()->create();
    $provider = PaymentProvider::query()->create(['code' => 'admin_grant', 'name' => 'Grant', 'is_active' => true]);
    $backdatedAt = CarbonImmutable::parse('2025-11-20 12:00:00');

    $this->travelTo(CarbonImmutable::parse('2026-03-01 09:00:00'));

    $payment = new Payment([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 100000,
        'currency' => 'UZS',
        'status' => PaymentStatus::Paid->value,
    ]);
    $payment->created_at = $backdatedAt;
    $payment->save();

    expect($payment->fresh()->paid_at->equalTo($backdatedAt))->toBeTrue();
});

it('backfills paid_at from the paid charge, then the intent confirmation, then created_at, and changes nothing on a second run', function (): void {
    $user = User::factory()->create();
    $provider = PaymentProvider::query()->create(['code' => 'paynet', 'name' => 'PAYNET', 'is_active' => true]);

    $chargedAt = '2026-02-10 08:15:00';
    $confirmedAt = '2026-02-11 09:20:00';
    $updatedAt = '2026-02-12 10:25:00';
    $createdAt = '2026-01-01 00:00:00';
    $alreadyStampedAt = '2026-02-13 11:30:00';

    $intentId = (int) DB::table('payment_intents')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 100000,
        'currency' => 'UZS',
        'status' => 'paid',
        'confirmed_at' => $confirmedAt,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ]);

    $unconfirmedIntentId = (int) DB::table('payment_intents')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 100000,
        'currency' => 'UZS',
        'status' => 'pending',
        'confirmed_at' => null,
        'created_at' => '2026-01-01 00:00:00',
        'updated_at' => '2026-01-01 00:00:00',
    ]);

    // The charge wins even though this payment also carries a confirmed intent.
    $fromCharge = legacyPaidPayment($user, $provider, ['payment_intent_id' => $intentId]);
    $fromIntent = legacyPaidPayment($user, $provider, ['payment_intent_id' => $intentId]);
    $fromCreatedAt = legacyPaidPayment($user, $provider, ['updated_at' => $updatedAt]);
    // No charge row and an intent that was never confirmed: the last rung is created_at,
    // and dating this row by updated_at would reopen a refund window that closed long ago.
    $fromCreatedAtWithUnconfirmedIntent = legacyPaidPayment($user, $provider, [
        'payment_intent_id' => $unconfirmedIntentId,
        'updated_at' => $updatedAt,
    ]);
    $notPaid = legacyPaidPayment($user, $provider, ['status' => 'pending']);
    $alreadyStamped = legacyPaidPayment($user, $provider, ['paid_at' => $alreadyStampedAt]);

    DB::table('payment_transactions')->insert([
        [
            'payment_id' => $fromCharge,
            'provider_id' => $provider->getKey(),
            'external_id' => '990101',
            'type' => 'charge',
            'status' => 'paid',
            'amount_minor' => 100000,
            'created_at' => $chargedAt,
            'updated_at' => $chargedAt,
        ],
        // An unsettled charge must not date the payment; this row falls through to the intent.
        [
            'payment_id' => $fromIntent,
            'provider_id' => $provider->getKey(),
            'external_id' => '990102',
            'type' => 'charge',
            'status' => 'prepared',
            'amount_minor' => 100000,
            'created_at' => $chargedAt,
            'updated_at' => $chargedAt,
        ],
    ]);

    paidAtBackfillMigration()->up();

    $paidAt = fn (int $id): ?string => DB::table('payments')->where('id', $id)->value('paid_at');

    expect($paidAt($fromCharge))->toBe($chargedAt)
        ->and($paidAt($fromIntent))->toBe($confirmedAt)
        ->and($paidAt($fromCreatedAt))->toBe($createdAt)
        ->and($paidAt($fromCreatedAt))->not->toBe($updatedAt)
        ->and($paidAt($fromCreatedAtWithUnconfirmedIntent))->toBe($createdAt)
        ->and($paidAt($fromCreatedAtWithUnconfirmedIntent))->not->toBe($updatedAt)
        ->and($paidAt($alreadyStamped))->toBe($alreadyStampedAt)
        ->and($paidAt($notPaid))->toBeNull();

    $before = DB::table('payments')->orderBy('id')->pluck('paid_at', 'id')->all();

    paidAtBackfillMigration()->up();

    expect(DB::table('payments')->orderBy('id')->pluck('paid_at', 'id')->all())->toBe($before);
});

it('dates a backfilled payment by the earliest paid charge and covers a refunded row', function (): void {
    $user = User::factory()->create();
    $provider = PaymentProvider::query()->create(['code' => 'paynet', 'name' => 'PAYNET', 'is_active' => true]);

    $chargedAt = '2026-02-10 08:15:00';
    $laterChargedAt = '2026-02-14 08:15:00';
    $chargeUpdatedAt = '2026-02-20 19:45:00';
    $refundedCreatedAt = '2026-01-05 07:00:00';
    $paymentCreatedAt = '2026-01-01 00:00:00';

    $fromEarliestCharge = legacyPaidPayment($user, $provider);
    $withUndatedCharge = legacyPaidPayment($user, $provider);
    // A refunded legacy payment still needs its confirmed date; the receipt reads it.
    $refunded = legacyPaidPayment($user, $provider, [
        'status' => 'refunded',
        'created_at' => $refundedCreatedAt,
        'updated_at' => '2026-02-28 07:00:00',
    ]);

    DB::table('payment_transactions')->insert([
        // A later write to the charge must not move the capture date forward: dating the
        // payment by updated_at would widen the published seven-day window.
        [
            'payment_id' => $fromEarliestCharge,
            'provider_id' => $provider->getKey(),
            'external_id' => '990301',
            'type' => 'charge',
            'status' => 'paid',
            'amount_minor' => 100000,
            'created_at' => $chargedAt,
            'updated_at' => $chargeUpdatedAt,
        ],
        [
            'payment_id' => $fromEarliestCharge,
            'provider_id' => $provider->getKey(),
            'external_id' => '990302',
            'type' => 'charge',
            'status' => 'paid',
            'amount_minor' => 100000,
            'created_at' => $laterChargedAt,
            'updated_at' => $laterChargedAt,
        ],
        // An undated charge resolves nothing: reading its updated_at instead would date
        // the payment later than the created_at rung it must fall through to.
        [
            'payment_id' => $withUndatedCharge,
            'provider_id' => $provider->getKey(),
            'external_id' => '990303',
            'type' => 'charge',
            'status' => 'paid',
            'amount_minor' => 100000,
            'created_at' => null,
            'updated_at' => $chargeUpdatedAt,
        ],
    ]);

    paidAtBackfillMigration()->up();

    $paidAt = fn (int $id): ?string => DB::table('payments')->where('id', $id)->value('paid_at');

    expect($paidAt($fromEarliestCharge))->toBe($chargedAt)
        ->and($paidAt($fromEarliestCharge))->not->toBe($chargeUpdatedAt)
        ->and($paidAt($fromEarliestCharge))->not->toBe($laterChargedAt)
        ->and($paidAt($withUndatedCharge))->toBe($paymentCreatedAt)
        ->and($paidAt($withUndatedCharge))->not->toBe($chargeUpdatedAt)
        ->and($paidAt($refunded))->toBe($refundedCreatedAt);
});
