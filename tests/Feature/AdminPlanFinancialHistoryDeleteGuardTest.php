<?php

use App\Filament\Resources\Plans\Pages\ListPlans;
use App\Models\Payment;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlansSeeder::class);

    $this->superadmin = User::factory()->create();
    $this->superadmin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($this->superadmin, 'admin');
    Filament::setCurrentPanel('admin');
});

it('refuses to delete a plan whose only reference is a payment', function (): void {
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    Payment::query()->create([
        'public_id' => 'PAY-PLAN-HISTORY',
        'user_id' => User::factory()->create()->getKey(),
        'plan_id' => $plan->getKey(),
        'amount_minor' => 100_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);

    $response = Gate::forUser($this->superadmin)->inspect('delete', $plan);

    expect($response->denied())->toBeTrue()
        ->and($response->message())->toBe(__('admin.plans.errors.delete_has_financial_history'));

    Livewire::test(ListPlans::class)
        ->assertActionDisabled(TestAction::make('delete')->table($plan))
        ->callAction(TestAction::make('delete')->table($plan));

    expect(Plan::query()->whereKey($plan->getKey())->exists())->toBeTrue();
});

it('refuses to delete a plan whose only reference is a promo code redemption', function (): void {
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $promo = PromoCode::query()->create([
        'code' => 'PLANHIST',
        'type' => 'percent',
        'value_minor' => 1000,
        'currency' => 'UZS',
        'per_user_limit' => 1,
        'is_active' => true,
    ]);

    PromoCodeRedemption::query()->create([
        'promo_code_id' => $promo->getKey(),
        'user_id' => User::factory()->create()->getKey(),
        'plan_id' => $plan->getKey(),
        'code' => $promo->code,
        'amount_before_minor' => 100000,
        'discount_amount_minor' => 10000,
        'amount_after_minor' => 90000,
        'redeemed_at' => now(),
    ]);

    $response = Gate::forUser($this->superadmin)->inspect('delete', $plan);

    expect($response->denied())->toBeTrue()
        ->and($response->message())->toBe(__('admin.plans.errors.delete_has_financial_history'));

    Livewire::test(ListPlans::class)
        ->callAction(TestAction::make('delete')->table($plan));

    expect(Plan::query()->whereKey($plan->getKey())->exists())->toBeTrue();
});

it('still deletes a plan with no subscriptions and no financial history', function (): void {
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    Livewire::test(ListPlans::class)
        ->callAction(TestAction::make('delete')->table($plan));

    expect(Plan::query()->whereKey($plan->getKey())->exists())->toBeFalse();
});
