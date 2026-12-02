<?php

use App\Enums\PaymentStatus;
use App\Jobs\SendPaymentReceiptEmailJob;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

it('filters out inactive or unconfigured payment providers from checkout options', function () {
    config([
        'edugames.payments.click.service_id' => 'click-service',
        'edugames.payments.click.merchant_id' => 'click-merchant',
        'edugames.payments.click.checkout_url' => 'https://click.example/pay',
        'edugames.payments.click.card_widget_url' => 'https://click.example/card',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.paynet.checkout_url' => '',
        'edugames.payments.paynet.basic_auth_username' => '',
        'edugames.payments.paynet.basic_auth_password' => '',
    ]);

    PaymentProvider::query()->create([
        'code' => 'click',
        'name' => 'Click',
        'is_active' => true,
    ]);

    PaymentProvider::query()->create([
        'code' => 'click_card',
        'name' => 'Click Card',
        'is_active' => false,
    ]);

    $service = app(CheckoutService::class);
    $options = $service->providerOptions();

    expect(array_keys($options))->toBe(['click'])
        ->and($service->defaultProvider('click_card'))->toBe('click')
        ->and($options)->not->toHaveKey('global_pay');
});

it('queues receipt delivery after a payment is confirmed', function () {
    Queue::fake();

    $user = User::factory()->create([
        'email_verified_at' => now(),
    ]);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => 'click',
        'name' => 'Click',
        'is_active' => true,
    ]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => [],
        'expires_at' => now()->addHour(),
    ]);

    $payment = Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
    ]);

    app(CheckoutService::class)->confirmPaid($intent, 'external-123', ['status' => 'paid']);

    Queue::assertPushed(SendPaymentReceiptEmailJob::class, function (SendPaymentReceiptEmailJob $job) use ($payment): bool {
        return $job->paymentId === $payment->getKey();
    });

    expect($intent->fresh()->status)->toBe('paid')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);
});
