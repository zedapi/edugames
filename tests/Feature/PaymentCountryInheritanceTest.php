<?php

use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\Plan;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(fn () => test()->seed(PlansSeeder::class));

function pciIntent(User $user, ?string $country, array $attributes = []): PaymentIntent
{
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    return PaymentIntent::query()->create(array_merge([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'amount_minor' => 2900000,
        'currency' => 'UZS',
        'status' => 'pending',
        'country_code' => $country,
    ], $attributes));
}

function pciPayment(User $user, ?PaymentIntent $intent, ?string $country = null, array $attributes = []): Payment
{
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    return Payment::query()->create(array_merge([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent?->getKey(),
        'amount_minor' => 2900000,
        'currency' => 'UZS',
        'status' => 'pending',
        'country_code' => $country,
    ], $attributes));
}

it('inherits the country from the intent a payment belongs to', function (): void {
    $user = User::factory()->create();
    $intent = pciIntent($user, 'HK');

    expect(pciPayment($user, $intent)->country_code)->toBe('HK');
});

it('takes the country from the geo context the row itself carries', function (): void {
    $user = User::factory()->create();

    expect(pciPayment($user, null, null, ['geoip_context' => ['country_code' => 'de']])->country_code)->toBe('DE');
});

it('never borrows a country from another purchase of the same user', function (): void {
    $user = User::factory()->create();
    pciIntent($user, 'US');

    expect(pciPayment($user, null)->country_code)->toBeNull();
});

it('leaves a renewal intent without a resolved country null rather than guessing', function (): void {
    $user = User::factory()->create();
    pciIntent($user, 'HK');

    expect(pciIntent($user, null)->country_code)->toBeNull();
});

it('leaves an admin grant and an imported row null, so coverage can see them', function (): void {
    $user = User::factory()->create();
    pciIntent($user, 'US');

    $grant = pciPayment($user, null, null, ['status' => 'paid', 'amount_minor' => 0, 'is_synthetic' => true]);

    expect($grant->country_code)->toBeNull();
});

it('never overwrites a country the caller already resolved', function (): void {
    $user = User::factory()->create();
    $intent = pciIntent($user, 'HK');

    expect(pciPayment($user, $intent, 'UZ')->country_code)->toBe('UZ');
});

it('leaves the country null when the intent has none', function (): void {
    $user = User::factory()->create();
    $intent = pciIntent($user, null);

    expect(pciPayment($user, $intent)->country_code)->toBeNull();
});

it('refuses an intent that belongs to another account even when the payment names it', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $intent = pciIntent($owner, 'US');

    expect(pciPayment($stranger, $intent)->country_code)->toBeNull()
        ->and(pciPayment($owner, $intent)->country_code)->toBe('US');
});

it('does not borrow a country from a different user', function (): void {
    $known = User::factory()->create();
    pciIntent($known, 'US');
    $stranger = User::factory()->create();

    expect(pciPayment($stranger, null)->country_code)->toBeNull()
        ->and(pciIntent($stranger, null)->country_code)->toBeNull();
});

it('normalises a country code a writer passes in any shape, on both rows', function (string $given, ?string $stored): void {
    $user = User::factory()->create();

    expect(pciIntent($user, $given)->country_code)->toBe($stored)
        ->and(pciPayment($user, null, $given)->country_code)->toBe($stored);
})->with([
    ['us', 'US'],
    [' de ', 'DE'],
    ['', null],
    ['USA', null],
    ['U1', null],
]);

it('withholds the country of a callback address whose context carries no gateway mark', function (): void {
    config(['edugames.payments.click.allowed_ips' => ['203.0.113.7']]);
    $user = User::factory()->create();

    $payment = pciPayment($user, null, null, [
        'client_ip' => '203.0.113.7',
        'geoip_context' => ['country_code' => 'UZ'],
    ]);

    expect($payment->country_code)->toBeNull();
});

it('keeps the country of a buyer address that is not a callback address', function (): void {
    config(['edugames.payments.click.allowed_ips' => ['203.0.113.7']]);
    $user = User::factory()->create();

    $payment = pciPayment($user, null, null, [
        'client_ip' => '198.51.100.4',
        'geoip_context' => ['country_code' => 'UZ'],
    ]);

    expect($payment->country_code)->toBe('UZ');
});

it('withholds the country of a context the capture path marked as the gateway own', function (): void {
    config(['edugames.payments.click.allowed_ips' => ['203.0.113.7']]);
    $user = User::factory()->create();

    $payment = pciPayment($user, null, null, [
        // The buyer's own address, with the mark the callback capture wrote: the mark decides.
        'client_ip' => '198.51.100.4',
        'geoip_context' => ['country_code' => 'UZ', 'gateway_source' => true],
    ]);

    expect($payment->country_code)->toBeNull();
});
