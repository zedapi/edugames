<?php

use App\Filament\Resources\Plans\Pages\EditPlan;
use App\Models\Plan;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function editPlusPlan(): Testable
{
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    return Livewire::test(EditPlan::class, ['record' => $plan->getRouteKey()]);
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();

    $this->actingAs(User::factory()->admin()->create(), 'admin');
});

it('refuses a plan feature row that is not unlimited and carries no limit', function () {
    $page = editPlusPlan();

    $features = $page->get('data')['features'];
    $key = array_key_first($features);
    $features[$key]['unlimited'] = false;
    $features[$key]['limit_value'] = null;

    $page->set('data.features', $features)
        ->call('save')
        ->assertHasFormErrors(['features.'.$key.'.limit_value' => 'required']);

    expect(Plan::query()->where('code', 'plus')->first()->features()->where('feature_key', 'game_set')->value('limit_value'))
        ->toBe(25);
});

it('accepts a plan feature row that carries a limit', function () {
    $page = editPlusPlan();

    $features = $page->get('data')['features'];
    $key = array_key_first($features);
    $features[$key]['unlimited'] = false;
    $features[$key]['limit_value'] = 30;

    $page->set('data.features', $features)
        ->call('save')
        ->assertHasNoFormErrors();
});

it('accepts an unlimited row with no limit', function () {
    $page = editPlusPlan();

    $features = $page->get('data')['features'];
    $key = array_key_first($features);
    $features[$key]['unlimited'] = true;
    $features[$key]['limit_value'] = null;

    $page->set('data.features', $features)
        ->call('save')
        ->assertHasNoFormErrors();
});
