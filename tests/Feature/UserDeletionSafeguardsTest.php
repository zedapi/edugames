<?php

use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\PaymentReceipt;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

function createUserFinancialHistory(User $user): array
{
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => 'delete-guard-provider',
        'name' => 'Delete Guard Provider',
        'is_active' => true,
    ]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'metadata' => [],
        'expires_at' => now()->addHour(),
        'confirmed_at' => now(),
    ]);

    $payment = Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'external_transaction_id' => 'force-delete-guard',
    ]);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    $receipt = PaymentReceipt::query()->create([
        'uuid' => (string) Str::uuid(),
        'payment_id' => $payment->getKey(),
        'user_id' => $user->getKey(),
        'locale' => 'uz',
        'disk' => 'local',
        'path' => 'payment-receipts/test.pdf',
        'data' => ['payment_id' => $payment->displayReference()],
        'generated_at' => now(),
    ]);

    return [$plan, $provider, $intent, $payment, $subscription, $receipt];
}

it('keeps financial records when a user is soft deleted', function (): void {
    $user = User::factory()->create();
    [, , $intent, $payment, $subscription, $receipt] = createUserFinancialHistory($user);

    $user->delete();

    expect(User::query()->whereKey($user->getKey())->exists())->toBeFalse()
        ->and(User::withTrashed()->whereKey($user->getKey())->exists())->toBeTrue()
        ->and(User::withTrashed()->findOrFail($user->getKey())->deleted_at)->not->toBeNull()
        ->and(PaymentIntent::query()->whereKey($intent->getKey())->exists())->toBeTrue()
        ->and(Payment::query()->whereKey($payment->getKey())->exists())->toBeTrue()
        ->and(Subscription::query()->whereKey($subscription->getKey())->exists())->toBeTrue()
        ->and(PaymentReceipt::query()->whereKey($receipt->getKey())->exists())->toBeTrue();
});

it('blocks force deleting a user with financial records', function (): void {
    $user = User::factory()->create();
    [, , $intent, $payment, $subscription, $receipt] = createUserFinancialHistory($user);

    expect(fn () => $user->forceDelete())->toThrow(QueryException::class);

    expect(User::withTrashed()->whereKey($user->getKey())->exists())->toBeTrue()
        ->and(PaymentIntent::query()->whereKey($intent->getKey())->exists())->toBeTrue()
        ->and(Payment::query()->whereKey($payment->getKey())->exists())->toBeTrue()
        ->and(Subscription::query()->whereKey($subscription->getKey())->exists())->toBeTrue()
        ->and(PaymentReceipt::query()->whereKey($receipt->getKey())->exists())->toBeTrue();
});
