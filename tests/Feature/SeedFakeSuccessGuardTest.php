<?php

use App\Models\Payment;
use App\Models\PaymentProvider;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

/**
 * SEC-04: the seeding command wrote an active provider row for any code it was given,
 * which is an operator activation of a live rail through a developer convenience.
 */
it('refuses to seed a fake success on a live checkout rail', function (string $providerCode): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $activeBefore = PaymentProvider::query()->where('code', $providerCode)->where('is_active', true)->exists();

    $this->artisan('billing:seed-fake-success', ['email' => $user->email, '--provider' => $providerCode])
        ->assertExitCode(1);

    expect(Payment::query()->count())->toBe(0)
        ->and(PaymentProvider::query()->where('code', $providerCode)->where('is_active', true)->exists())->toBe($activeBefore);
})->with(array_keys(CheckoutService::PROVIDERS));

it('creates a test provider row inactive when seeding a fake success', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);

    $this->artisan('billing:seed-fake-success', ['email' => $user->email, '--provider' => 'paynet_test'])
        ->assertExitCode(0);

    expect(PaymentProvider::query()->where('code', 'paynet_test')->firstOrFail()->is_active)->toBeFalse()
        ->and(Payment::query()->where('status', 'paid')->count())->toBe(1);
});
