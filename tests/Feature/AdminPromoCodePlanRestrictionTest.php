<?php

use App\Filament\Resources\PromoCodes\Pages\EditPromoCode;
use App\Models\Plan;
use App\Models\PromoCode;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlansSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($superadmin, 'admin');
    Filament::setCurrentPanel('admin');
});

it('keeps the attached plans when an unrelated promo code field is edited', function (): void {
    $promo = PromoCode::query()->create([
        'code' => 'PLANLOCK',
        'type' => 'percent',
        'value_minor' => 1000,
        'currency' => 'UZS',
        'max_uses' => 100,
        'per_user_limit' => 1,
        'is_active' => true,
    ]);

    $planIds = Plan::query()->orderBy('id')->limit(2)->pluck('id')->all();
    $promo->plans()->sync($planIds);

    Livewire::test(EditPromoCode::class, ['record' => $promo->getKey()])
        ->fillForm(['per_user_limit' => 5])
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = $promo->fresh(['plans']);

    expect($fresh->per_user_limit)->toBe(5)
        ->and($fresh->plans->pluck('id')->sort()->values()->all())->toBe($planIds);
});
