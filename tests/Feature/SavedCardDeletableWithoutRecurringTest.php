<?php

use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(fn () => publishLegalArchive());

/**
 * A card saved while `CLICK_RECURRING_ENABLED` was on, plus the locally renewed subscription
 * it pays for. Both outlive the flag, which is the state these cases are about.
 */
function savedCardWithSubscription(User $user): array
{
    $card = PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'tok-live-1',
        'card_number_masked' => '8600 **** **** 1234',
        'card_type' => 'uzcard',
        'phone_masked' => '+998 ** *** 12 34',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);

    $now = Carbon::now();
    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->firstOrFail()->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonth(),
        'ends_at' => $now->copy()->addMonth(),
        'current_period_starts_at' => $now->copy()->subMonth(),
        'current_period_ends_at' => $now->copy()->addMonth(),
        'auto_renew' => true,
        'payment_method_id' => $card->getKey(),
    ]);

    return [$card, $subscription];
}

it('keeps a saved card deletable after recurring billing is turned off', function (): void {
    $this->seed(PlansSeeder::class);
    config(['edugames.payments.click.recurring_enabled' => false]);

    $user = User::factory()->create();
    [$card] = savedCardWithSubscription($user);

    $this->actingAs($user)
        ->get(route('payments.index', ['locale' => 'uz']))
        ->assertOk()
        ->assertSee(route('payments.cards.destroy', ['locale' => 'uz', 'card' => $card->getKey()]), false);
});

it('hides the auto-renew toggle while recurring billing is off', function (): void {
    $this->seed(PlansSeeder::class);
    config(['edugames.payments.click.recurring_enabled' => false]);

    $user = User::factory()->create();
    [, $subscription] = savedCardWithSubscription($user);

    $this->actingAs($user)
        ->get(route('payments.index', ['locale' => 'uz']))
        ->assertOk()
        ->assertDontSee(
            route('payments.auto_renew.toggle', ['locale' => 'uz', 'subscription' => $subscription->getKey()]),
            false
        );
});

it('shows both the delete surface and the auto-renew toggle while recurring billing is on', function (): void {
    $this->seed(PlansSeeder::class);
    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_user_id' => 'muid',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
    ]);

    $user = User::factory()->create();
    [$card, $subscription] = savedCardWithSubscription($user);

    $this->actingAs($user)
        ->get(route('payments.index', ['locale' => 'uz']))
        ->assertOk()
        ->assertSee(route('payments.cards.destroy', ['locale' => 'uz', 'card' => $card->getKey()]), false)
        ->assertSee(
            route('payments.auto_renew.toggle', ['locale' => 'uz', 'subscription' => $subscription->getKey()]),
            false
        );
});
