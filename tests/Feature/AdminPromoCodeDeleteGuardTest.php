<?php

use App\Filament\Resources\PromoCodes\Pages\ListPromoCodes;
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

    $this->makePromoCode = fn (string $code): PromoCode => PromoCode::query()->create([
        'code' => $code,
        'type' => 'percent',
        'value_minor' => 1000,
        'currency' => 'UZS',
        'max_uses' => 100,
        'per_user_limit' => 1,
        'is_active' => true,
    ]);
});

it('refuses to delete a promo code that already has redemptions', function (): void {
    $promo = ($this->makePromoCode)('REDEEMED');

    PromoCodeRedemption::query()->create([
        'promo_code_id' => $promo->getKey(),
        'user_id' => User::factory()->create()->getKey(),
        'code' => $promo->code,
        'amount_before_minor' => 100000,
        'discount_amount_minor' => 10000,
        'amount_after_minor' => 90000,
        'redeemed_at' => now(),
    ]);

    $response = Gate::forUser($this->superadmin)->inspect('delete', $promo);

    expect($response->denied())->toBeTrue()
        ->and($response->message())->toBe(__('admin.promocodes.errors.delete_has_redemptions'));

    Livewire::test(ListPromoCodes::class)
        ->assertActionDisabled(TestAction::make('delete')->table($promo))
        ->callAction(TestAction::make('delete')->table($promo));

    expect(PromoCode::query()->whereKey($promo->getKey())->exists())->toBeTrue()
        ->and(PromoCodeRedemption::query()->where('promo_code_id', $promo->getKey())->count())->toBe(1);
});

it('still deletes a promo code that was never redeemed', function (): void {
    $promo = ($this->makePromoCode)('UNUSED');

    Livewire::test(ListPromoCodes::class)
        ->callAction(TestAction::make('delete')->table($promo));

    expect(PromoCode::query()->whereKey($promo->getKey())->exists())->toBeFalse();
});
