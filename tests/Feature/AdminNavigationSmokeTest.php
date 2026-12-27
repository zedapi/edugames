<?php

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('opens each visible superadmin navigation page', function (): void {
    config()->set('live.enabled', true);
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus();

    $urls = collect(Filament::getNavigation())
        ->flatMap(fn (NavigationGroup $group) => $group->getItems())
        ->map(fn ($item) => $item->getUrl())
        ->filter(fn ($url) => is_string($url) && str_contains((string) parse_url($url, PHP_URL_PATH), '/admin'))
        ->unique()
        ->values();

    expect($urls->count())->toBeGreaterThan(15)
        ->and($urls->contains(fn (string $url): bool => str_ends_with($url, '/live-broadcast')))->toBeTrue();

    foreach ($urls as $url) {
        $this->get($url)->assertOk();
    }
});
