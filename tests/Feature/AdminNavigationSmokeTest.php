<?php

use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Vite;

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

    $script = Vite::asset('resources/js/pages/live-broadcast.js');

    foreach ($urls as $url) {
        $page = (string) $this->get($url)->assertOk()->getContent();

        expect(preg_match_all('#<script[^>]*\ssrc="'.preg_quote($script, '#').'"#', $page))
            ->toBe(str_ends_with($url, '/live-broadcast') ? 1 : 0, $url);
    }
});
