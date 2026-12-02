<?php

use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('uses only uz and en for the admin panel and falls unsupported locales back to en', function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();

    $admin = User::factory()->admin()->create([
        'locale' => 'ru',
    ]);

    $this->actingAs($admin, 'admin')
        ->get('/admin/plans')
        ->assertOk()
        ->assertHeader('Content-Language', 'en')
        ->assertSee('Pricing plans')
        ->assertDontSee('Тарифы');
});
