<?php

use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(fn () => publishLegalArchive());

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Queue::fake();

    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_id' => 'm-1',
        'edugames.payments.click.merchant_user_id' => 'muid',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
    ]);
});

/**
 * O-137: offer §4 promises that a failed charge "is retried up to three times", so the
 * shipped ceiling is the first attempt plus three retries. The ceiling is read from the
 * shipped config, never pinned by the test, because the published sentence is what it
 * must match.
 */
it('keeps auto-renew through three retries after the first failed charge and stops on the fourth failure', function (): void {
    Http::fake([
        '*card_token/payment' => Http::response([
            'payment_id' => 987654,
            'payment_status' => 2,
            'error_code' => -5,
            'error_note' => 'Declined',
        ]),
        '*' => Http::response([], 200),
    ]);

    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $method = PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-SAVED',
        'card_number_masked' => '**** **** **** 1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonth(),
        'ends_at' => $now->copy()->addHours(12),
        'current_period_starts_at' => $now->copy()->subMonth(),
        'current_period_ends_at' => $now->copy()->addHours(12),
        'auto_renew' => true,
        'payment_method_id' => $method->getKey(),
        'renewal_amount_minor' => Plan::query()->where('code', 'plus')->value('price_minor'),
    ]);

    $states = [];

    foreach (range(1, 4) as $attempt) {
        app(CheckoutService::class)->chargeRenewal($subscription->refresh());
        $subscription->refresh();
        $states[$attempt] = [$subscription->auto_renew_failures, $subscription->auto_renew];
    }

    expect($states)->toBe([
        1 => [1, true],
        2 => [2, true],
        3 => [3, true],
        4 => [4, false],
    ]);
});
