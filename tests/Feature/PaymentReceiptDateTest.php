<?php

use App\Services\Billing\PaymentReceiptService;
use Carbon\CarbonImmutable;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Billing\RefundRequestTestSupport;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

it('dates the receipt by the confirmed payment date and not by a later save', function (): void {
    $paidAt = CarbonImmutable::parse('2026-03-01 09:00:00');
    $lateSaveAt = CarbonImmutable::parse('2026-03-20 18:30:00');
    $timezone = (string) config('app.timezone');

    ['payment' => $payment] = RefundRequestTestSupport::scenario(paidAt: $paidAt);

    DB::table('payments')->where('id', $payment->getKey())->update(['updated_at' => $lateSaveAt]);

    $data = app(PaymentReceiptService::class)->data($payment->fresh(), 'uz');

    expect($data['receipt']['paid_at'])->toBe($paidAt->timezone($timezone)->format('d.m.Y H:i'))
        ->and($data['receipt']['paid_at'])->not->toBe($lateSaveAt->timezone($timezone)->format('d.m.Y H:i'));
});

it('falls back to the created date when the payment carries no confirmed date', function (): void {
    $createdAt = CarbonImmutable::parse('2026-02-02 07:45:00');
    $lateSaveAt = CarbonImmutable::parse('2026-02-25 19:10:00');
    $timezone = (string) config('app.timezone');

    ['payment' => $payment] = RefundRequestTestSupport::scenario();

    // The legacy row shape the backfill exists for, written past the model so the
    // saving hook cannot stamp paid_at.
    DB::table('payments')->where('id', $payment->getKey())->update([
        'paid_at' => null,
        'created_at' => $createdAt,
        'updated_at' => $lateSaveAt,
    ]);

    $data = app(PaymentReceiptService::class)->data($payment->fresh(), 'uz');

    expect($data['receipt']['paid_at'])->toBe($createdAt->timezone($timezone)->format('d.m.Y H:i'));
});

/**
 * CR-01: a licence payment carries no personal subscription, so the receipt is dated by the
 * licence period and never falls back to the owner's own plan.
 */
it('dates a licence receipt by the organization licence period and not by the owner personal plan', function (): void {
    // Both periods are stated relative to the run: the personal one has to stay granting for
    // `activeSubscription` to resolve at all, and a literal stops granting on its own date.
    $personalEnds = CarbonImmutable::now()->addMonth()->startOfDay();
    $licenceEnds = $personalEnds->addYear();

    ['payment' => $payment, 'user' => $user, 'subscription' => $subscription] = RefundRequestTestSupport::scenario();
    $subscription->forceFill([
        'current_period_ends_at' => $personalEnds,
        'ends_at' => $personalEnds,
    ])->save();

    $licence = OrganizationTestSupport::licence(OrganizationTestSupport::organization($user), attributes: [
        'current_period_ends_at' => $licenceEnds,
        'ends_at' => $licenceEnds,
    ]);
    $payment->forceFill([
        'subscription_id' => null,
        'plan_id' => $licence->plan_id,
        'organization_subscription_id' => $licence->getKey(),
    ])->save();

    $data = app(PaymentReceiptService::class)->data($payment->fresh(), 'uz');

    // The fixture keeps a distinct personal date so the fallback, if taken, is visible.
    expect($user->fresh()->activeSubscription?->current_period_ends_at?->format('d.m.Y'))->toBe($personalEnds->format('d.m.Y'))
        ->and($data['receipt']['end_date'])->toBe($licenceEnds->format('d.m.Y'));
});
