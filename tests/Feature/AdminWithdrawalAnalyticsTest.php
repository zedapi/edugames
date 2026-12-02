<?php

use App\Models\Payment;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Billing\AdminWithdrawalAnalyticsService;
use App\Support\Money;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.payments.settlement.no_fee_codes', ['', 'manual_test']);
});

it('calculates revenue and withdrawal totals from minor-unit values', function () {
    $user = User::factory()->create();

    Payment::query()->create([
        'public_id' => 'PAY-ANALYTICS-000000000001',
        'user_id' => $user->getKey(),
        'amount_minor' => 1_999_900,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);

    Payment::query()->create([
        'public_id' => 'PAY-ANALYTICS-000000000002',
        'user_id' => $user->getKey(),
        'amount_minor' => 500_000,
        'currency' => 'UZS',
        'status' => 'pending',
    ]);

    Withdrawal::query()->create([
        'public_id' => '01JWDRANALYTICSPAYD0000001',
        'requested_by_id' => $user->getKey(),
        'amount_minor' => 450_000,
        'currency' => 'UZS',
        'status' => Withdrawal::STATUS_PAID,
        'destination_type' => Withdrawal::DESTINATION_BANK_CARD,
        'destination_label' => 'Corporate card',
    ]);

    Withdrawal::query()->create([
        'public_id' => '01JWDRANALYTICSPEND0000002',
        'requested_by_id' => $user->getKey(),
        'amount_minor' => 125_000,
        'currency' => 'UZS',
        'status' => Withdrawal::STATUS_PROCESSING,
        'destination_type' => Withdrawal::DESTINATION_BANK_CARD,
        'destination_label' => 'Corporate card',
    ]);

    $overview = app(AdminWithdrawalAnalyticsService::class)->overview();

    expect($overview['revenue_count'])->toBe(1)
        ->and($overview['revenue_amount'])->toBe(Money::major(1_999_900))
        ->and($overview['withdrawn_count'])->toBe(1)
        ->and($overview['withdrawn_amount'])->toBe(Money::major(450_000))
        ->and($overview['reserved_count'])->toBe(1)
        ->and($overview['reserved_amount'])->toBe(Money::major(125_000))
        ->and($overview['current_amount'])->toBe(Money::major(1_549_900))
        ->and($overview['available_amount'])->toBe(Money::major(1_424_900));
});
