<?php

use App\Models\PaymentProvider;
use App\Models\User;
use App\Models\WebhookEvent;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    app()->setLocale('uz');
});

function adminNavigationFor(User $user): array
{
    test()->actingAs($user, 'admin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus();

    return collect(Filament::getNavigation())
        ->map(fn (NavigationGroup $group): array => [
            'group' => $group->getLabel(),
            'items' => collect($group->getItems())->map->getLabel()->values()->all(),
        ])
        ->values()
        ->all();
}

function adminNavigationUser(string $role): User
{
    $user = User::factory()->create();
    $user->assignRole(config("admin.roles.{$role}"));

    return $user;
}

it('orders the admin groups with the system group last', function (): void {
    $navigation = adminNavigationFor(adminNavigationUser('superadmin'));

    expect(array_column($navigation, 'group'))->toBe([
        null,
        __('admin.groups.access'),
        __('admin.groups.billing'),
        __('admin.groups.operations'),
        __('admin.groups.content'),
        __('admin.groups.system'),
    ]);

    $groups = collect($navigation)->keyBy('group');

    expect($groups[__('admin.groups.billing')]['items'])->toBe([
        __('admin.navigation.payments'),
        __('admin.navigation.subscriptions'),
        __('admin.navigation.refund_requests'),
        __('admin.navigation.withdrawals'),
        __('admin.navigation.promocodes'),
        __('admin.navigation.plan_price_campaigns'),
        __('admin.navigation.premium_offer_campaigns'),
        __('admin.navigation.referrals'),
    ])->and($groups[__('admin.groups.operations')]['items'])->toBe([
        __('support.page_title'),
        __('admin.navigation.contact_messages'),
        __('admin.navigation.online_game_room_reports'),
        __('support.canned_replies.title'),
        __('admin.navigation.notifications'),
        __('admin.navigation.announcements'),
    ])->and($groups[__('admin.groups.system')]['items'])->toBe([
        __('admin.navigation.plans'),
        __('admin.navigation.roles'),
        __('admin.navigation.permissions'),
        __('admin.navigation.webhook_events'),
        __('admin.navigation.payment_events'),
        __('admin.navigation.settings'),
    ]);
});

it('shows a payments viewer only the system items they may open', function (): void {
    $navigation = collect(adminNavigationFor(adminNavigationUser('operator')))->keyBy('group');

    expect($navigation[__('admin.groups.system')]['items'])->toBe([
        __('admin.navigation.webhook_events'),
        __('admin.navigation.payment_events'),
    ]);
});

it('omits the system group for staff without any system permission', function (): void {
    $role = Role::query()->create(['name' => 'support-only', 'guard_name' => 'web']);
    $role->syncPermissions(Permission::query()->whereIn('name', [
        config('admin.permissions.admin_access'),
        config('admin.permissions.support_view'),
    ])->get());
    $user = User::factory()->create();
    $user->assignRole($role);

    expect(array_column(adminNavigationFor($user), 'group'))
        ->not->toContain(__('admin.groups.system'));
});

it('keeps the system group expanded', function (): void {
    $system = collect(Filament::getPanel('admin')->getNavigationGroups())
        ->first(fn (NavigationGroup $group): bool => $group->getLabel() === __('admin.groups.system'));

    expect($system)->not->toBeNull()
        ->and($system->isCollapsible())->toBeFalse();
});

it('gives every item in a group its own sort position', function (): void {
    test()->actingAs(adminNavigationUser('superadmin'), 'admin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus();

    foreach (Filament::getNavigation() as $group) {
        $sorts = collect($group->getItems())->map->getSort()->all();

        expect($sorts)->toBe(array_values(array_unique($sorts)));
    }
});

function webhookBadgeFor(User $user): ?string
{
    $provider = PaymentProvider::query()->firstOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => false]);
    WebhookEvent::query()->create([
        'provider_id' => $provider->getKey(),
        'external_event_id' => 'click:nav-badge:1',
        'status' => WebhookEvent::STATUS_RECEIVED,
        'payload' => [],
    ]);

    test()->actingAs($user, 'admin');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Filament::setServingStatus();

    $item = collect(Filament::getNavigation())
        ->flatMap(fn (NavigationGroup $group): array => collect($group->getItems())->all())
        ->first(fn ($item): bool => $item->getLabel() === __('admin.navigation.webhook_events'));

    return $item?->getBadge();
}

it('shows the webhook badge to staff who may open webhook events', function (): void {
    expect(webhookBadgeFor(adminNavigationUser('operator')))->toBe('1');
});

it('keeps the webhook badge out of the navigation of staff who may not open it', function (): void {
    $role = Role::query()->create(['name' => 'support-only', 'guard_name' => 'web']);
    $role->syncPermissions(Permission::query()->whereIn('name', [
        config('admin.permissions.admin_access'),
        config('admin.permissions.support_view'),
    ])->get());
    $support = User::factory()->create();
    $support->assignRole($role);

    expect(webhookBadgeFor($support))->toBeNull();
});
