<?php

use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\RelationManagers\SubscriptionsRelationManager;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Filament\Notifications\Livewire\Notifications;
use Filament\Notifications\Notification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

function adminGuardProviderSubscription(User $user, array $overrides = []): Subscription
{
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $subscription = Subscription::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonth(),
        'auto_renew' => true,
    ], $overrides));

    return LemonSqueezyTestSupport::linkProviderSubscription($subscription);
}

it('refuses to edit a provider-managed subscription from the admin form', function (): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $subscription = adminGuardProviderSubscription($user);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $this->actingAs($admin);

    expect(fn (): Subscription => app(AdminSubscriptionManagementService::class)->update($subscription, [
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Expired->value,
        'starts_at' => now()->subMonth()->format('Y-m-d H:i:s'),
        'ends_at' => now()->addMonth()->format('Y-m-d H:i:s'),
        'payment_amount' => Money::major((int) $plan->price_minor),
    ]))->toThrow(ValidationException::class);

    $fresh = $subscription->fresh();

    expect($fresh->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($fresh->renewsWithProvider())->toBeTrue();
});

it('keeps the double-charge guard closed after an admin edit attempt', function (): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $subscription = adminGuardProviderSubscription($user);
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();

    $this->actingAs($admin);

    try {
        app(AdminSubscriptionManagementService::class)->update($subscription, [
            'plan_id' => $plan->getKey(),
            'status' => SubscriptionStatus::Expired->value,
            'starts_at' => now()->subMonth()->format('Y-m-d H:i:s'),
            'ends_at' => now()->addMonth()->format('Y-m-d H:i:s'),
            'payment_amount' => Money::major((int) $plan->price_minor),
        ]);
    } catch (ValidationException) {
        // The refusal is the subject of the sibling case; this one asserts the consequence.
    }

    $stillGuarded = Subscription::query()
        ->renewingWithProvider()
        ->where('user_id', $user->getKey())
        ->whereIn('status', SubscriptionStatus::accessGrantingValues())
        ->exists();

    expect($stillGuarded)->toBeTrue();
});

it('refuses to cancel a provider-managed subscription from the admin panel', function (): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $subscription = adminGuardProviderSubscription($user);
    $service = app(AdminSubscriptionManagementService::class);

    $this->actingAs($admin);

    expect(fn (): Subscription => $service->cancelImmediately($subscription, 'Support asked for it.'))
        ->toThrow(ValidationException::class);

    expect(fn (): Subscription => $service->cancelAtPeriodEnd($subscription->fresh(), 'Support asked for it.'))
        ->toThrow(ValidationException::class);

    expect($subscription->fresh()->renewsWithProvider())->toBeTrue();
});

it('refuses every access-revoking status through the admin edit form', function (string $status): void {
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $service = app(AdminSubscriptionManagementService::class);

    $this->actingAs($admin);

    $subscription = $service->createForUser($user, [
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'admin',
        'payment_amount' => Money::major((int) $plan->price_minor),
    ]);

    expect(fn (): Subscription => $service->update($subscription, [
        'plan_id' => $plan->getKey(),
        'status' => $status,
        'starts_at' => now()->format('Y-m-d H:i:s'),
        'ends_at' => now()->addMonth()->format('Y-m-d H:i:s'),
        'payment_amount' => Money::major((int) $plan->price_minor),
    ]))->toThrow(ValidationException::class);

    expect($subscription->fresh()->grantsAccess())->toBeTrue();
})->with([
    SubscriptionStatus::Cancelled->value,
    SubscriptionStatus::Expired->value,
    SubscriptionStatus::Refunded->value,
]);

it('refuses a grant only while the provider still renews a subscription of that person', function (array $row, bool $refused): void {
    app()->setLocale('en');
    $this->actingAs(User::factory()->admin()->create());
    $user = User::factory()->create(['email_verified_at' => now()]);
    adminGuardProviderSubscription($user)->forceFill($row)->save();
    $grant = fn (): Subscription => app(AdminSubscriptionManagementService::class)->createForUser($user, [
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'active',
    ]);

    $refused
        ? expect($grant)->toThrow(ValidationException::class, 'This person has a subscription that the payment provider renews automatically. Cancel it at the provider first, then grant a plan.')
        : $grant();

    expect(Subscription::query()->where('user_id', $user->getKey())->where('source', 'admin')->count())->toBe($refused ? 0 : 1);
})->with([
    'renewing' => [[], true],
    'in its payment retry window' => [['status' => 'past_due'], true],
    'cancelled and still running' => [['cancel_at_period_end' => true], false],
    'ended with its renewal flag left on' => [['status' => 'cancelled'], false],
    'suspended' => [['status' => 'expired', 'auto_renew' => false, 'cancellation_reason' => 'provider_suspended'], false],
]);

it('tells the administrator why a grant was refused on every panel surface', function (string $surface): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->create(['locale' => 'uz']);
    $admin->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel(config('admin.panel.id'));
    app()->setLocale('uz');
    $user = User::factory()->create(['email_verified_at' => now()]);
    adminGuardProviderSubscription($user);
    $data = [
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'active',
        'payment_amount' => 1000,
        'starts_at' => now()->addDays(2)->format('Y-m-d H:i'),
        'ends_at' => now()->addDays(40)->format('Y-m-d H:i'),
    ];

    $component = match ($surface) {
        'list' => Livewire::test(ListUsers::class)->callTableAction('grant_subscription', $user, $data),
        'view' => Livewire::test(ViewUser::class, ['record' => $user->getKey()])->callAction('grant_subscription', $data),
        default => Livewire::test(SubscriptionsRelationManager::class, ['ownerRecord' => $user, 'pageClass' => EditUser::class])->callTableAction('create', data: $data),
    };

    app(NotificationMailbox::class)->flush();
    $shown = new Notifications;
    $shown->mount();
    $shown->pullNotifications();

    expect($shown->notifications->map(fn (Notification $notification): array => [$notification->getStatus(), $notification->getTitle()])->values()->all())
        ->toBe([['danger', 'Bu foydalanuvchining obunasini to\'lov provayderi avtomatik uzaytiradi. Avval uni provayderda bekor qiling, keyin tarif bering.']])
        ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1);

    $component->assertActionMounted()
        ->assertSchemaStateSet($data);
})->with(['list', 'view', 'relation']);
