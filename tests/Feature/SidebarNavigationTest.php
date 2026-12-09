<?php

use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('shows guests only public discovery and direct authentication actions', function () {
    $response = $this->get('/uz')->assertOk();
    $html = $response->getContent();

    preg_match('/<aside id="sidebar".*?<\/aside>/s', $html, $matches);
    $sidebar = html_entity_decode($matches[0] ?? '', ENT_QUOTES | ENT_HTML5);

    expect($sidebar)
        ->not->toBeEmpty()
        ->toContain('Bosh sahifa')
        ->toContain("O'yinlar")
        ->toContain('Video darslar')
        ->toContain('Tariflar')
        // Public materials are browsable by everyone, so guests see the entry
        // pointing at the public browse (not the auth-only builder landing).
        ->toContain('Materiallar')
        ->toContain('href="/uz/materials/public"')
        ->toContain('href="/uz/login"')
        ->toContain('href="/uz/register"')
        ->toContain('Kirish')
        ->toContain("Ro'yxatdan o'tish")
        ->not->toContain('Autentifikatsiya')
        ->not->toContain('Dashboard')
        ->not->toContain('Bildirishnomalar')
        ->not->toContain("To'lovlar")
        ->not->toContain('Support')
        ->not->toContain('Profil')
        ->not->toContain('Admin panel')
        ->not->toContain('data-sidebar-subscription');
});

it('renders the sidebar groups in the requested order for authenticated admins', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->get('/uz')
        ->assertOk()
        ->assertSeeInOrder([
            'Asosiy',
            'Bosh sahifa',
            'Dashboard',
            'Video darslar',
            'Tariflar',
            'Kontent',
            'Blog',
            'Hisob',
            'Bildirishnomalar',
            'Profil',
            'Boshqaruv',
            'Admin panel',
        ]);
});

it('keeps mobile sidebar width separate from the desktop collapsed width', function () {
    $sidebar = file_get_contents(resource_path('views/layouts/sidebar.blade.php'));
    $backdrop = file_get_contents(resource_path('views/layouts/backdrop.blade.php'));

    expect($sidebar)
        ->toContain("'w-[min(var(--sidebar-width-expanded),calc(100vw-2rem))]': !\$store.sidebar.isDesktop")
        ->toContain("'w-[var(--sidebar-width-collapsed)]': \$store.sidebar.isDesktop")
        ->toContain('data-sidebar-subscription')
        ->toContain(':inert="!$store.sidebar.isDesktop && !$store.sidebar.isMobileOpen"');

    expect($backdrop)
        ->toContain('x-show="$store.sidebar.isMobileOpen"')
        ->toContain('@click="$store.sidebar.setMobileOpen(false)"');
});

it('persists the desktop sidebar collapsed state across page reloads', function () {
    $stores = file_get_contents(resource_path('js/layout/stores.js'));

    expect($stores)
        ->toContain("edugames:sidebar-expanded")
        ->toContain('window.localStorage?.getItem(SIDEBAR_EXPANDED_STORAGE_KEY)')
        ->toContain('window.localStorage?.setItem(SIDEBAR_EXPANDED_STORAGE_KEY')
        ->toContain('this.syncViewport();')
        ->not->toContain('this.syncViewport(true);');
});

it('renders terminal subscription enums in the sidebar without string cast errors', function () {
    $user = User::factory()->create();
    $plan = Plan::query()->create([
        'code' => 'sidebar-expired-plan',
        'name' => 'Expired plan',
        'description' => 'Sidebar regression fixture',
        'price_minor' => 0,
        'currency' => 'UZS',
        'billing_period' => 'monthly',
        'duration_months' => 1,
        'is_public' => true,
        'is_active' => true,
        'is_recommended' => false,
        'sort_order' => 1,
    ]);

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Expired->value,
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->subDay(),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->subDay(),
    ]);

    $this->actingAs($user)
        ->get('/uz')
        ->assertOk()
        ->assertSee('data-sidebar-subscription', false)
        ->assertSee(__('billing.statuses.expired'));
});
