<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\RelationManagers\SubscriptionsRelationManager;
use App\Models\Payment;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlansSeeder::class);
    Filament::setCurrentPanel('admin');
});

function subscriptionsListSuperadmin(): User
{
    $admin = User::factory()->admin()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    return $admin;
}

function subscriptionsListRow(string $planCode, string $source, Carbon $createdAt, Carbon $endsAt, ?User $owner = null): Subscription
{
    $subscription = Subscription::query()->create([
        'user_id' => ($owner ?? User::factory()->create(['email_verified_at' => now()]))->getKey(),
        'plan_id' => Plan::query()->where('code', $planCode)->firstOrFail()->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => $source,
        'starts_at' => $createdAt,
        'ends_at' => $endsAt,
        'current_period_starts_at' => $createdAt,
        'current_period_ends_at' => $endsAt,
    ]);

    $subscription->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->saveQuietly();

    return $subscription;
}

function subscriptionsListPayment(Subscription $subscription, Carbon $paidAt, bool $synthetic = false, string $status = 'paid'): Payment
{
    return Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $subscription->user_id,
        'plan_id' => $subscription->plan_id,
        'subscription_id' => $subscription->getKey(),
        'provider_id' => PaymentProvider::query()->firstOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => false])->getKey(),
        'amount_minor' => 2_900_000,
        'currency' => 'UZS',
        'status' => $status,
        'is_synthetic' => $synthetic,
        'paid_at' => $paidAt,
    ]);
}

it('opens on the subscriptions tab with the newest purchase first and no free grants', function (): void {
    $import = subscriptionsListRow('vip', 'import', now()->subMonths(6), now()->addMonths(6));
    $bought = subscriptionsListRow('plus', 'payment', now()->subDay(), now()->addMonth()->subDay());
    subscriptionsListPayment($bought, now()->subDay());
    $free = collect(range(1, 12))->map(fn (int $minute): Subscription => subscriptionsListRow(
        'free',
        'free',
        now()->subMinutes($minute),
        now()->addMonth()->addDay(),
    ));

    $this->actingAs(subscriptionsListSuperadmin(), 'admin');

    Livewire::test(ListSubscriptions::class)
        ->assertSet('activeTab', ListSubscriptions::TAB_SUBSCRIPTIONS)
        ->assertCanSeeTableRecords([$bought, $import], inOrder: true)
        ->assertCanNotSeeTableRecords($free);
});

it('separates bought, free and all subscriptions into their own tabs', function (): void {
    $import = subscriptionsListRow('premium', 'import', now()->subMonths(2), now()->addMonth());
    $granted = subscriptionsListRow('plus', 'admin', now()->subWeek(), now()->addWeeks(3));
    subscriptionsListPayment($granted, now()->subWeek(), synthetic: true);
    $bought = subscriptionsListRow('plus', 'payment', now()->subDay(), now()->addMonth());
    subscriptionsListPayment($bought, now()->subDay());
    $free = subscriptionsListRow('free', 'free', now()->subHour(), now()->addMonth());

    $this->actingAs(subscriptionsListSuperadmin(), 'admin');

    Livewire::test(ListSubscriptions::class)
        ->set('activeTab', ListSubscriptions::TAB_PAYMENTS)
        ->assertCanSeeTableRecords([$bought])
        ->assertCanNotSeeTableRecords([$import, $granted, $free])
        ->set('activeTab', ListSubscriptions::TAB_FREE)
        ->assertCanSeeTableRecords([$free])
        ->assertCanNotSeeTableRecords([$import, $granted, $bought])
        ->set('activeTab', ListSubscriptions::TAB_ALL)
        ->assertCanSeeTableRecords([$free, $bought, $granted, $import], inOrder: true)
        ->filterTable('source', ['import', 'admin'])
        ->assertCanSeeTableRecords([$granted, $import])
        ->assertCanNotSeeTableRecords([$free, $bought]);
});

it('counts the tab badges inside the administrator visibility scope', function (): void {
    $staff = User::factory()->admin()->create();
    $staff->syncRoles([]);
    $staff->syncPermissions([
        config('admin.permissions.admin_access'),
        config('admin.permissions.payments_view'),
    ]);

    $customer = subscriptionsListRow('plus', 'payment', now()->subDays(2), now()->addMonth());
    subscriptionsListPayment($customer, now()->subDays(2));
    $customerImport = subscriptionsListRow('premium', 'import', now()->subMonths(3), now()->addMonth(), $customer->user);
    $customerFree = subscriptionsListRow('free', 'free', now()->subDays(3), now()->addMonth(), $customer->user);
    $adminOwned = subscriptionsListRow('plus', 'payment', now()->subDay(), now()->addMonth(), $staff);
    subscriptionsListPayment($adminOwned, now()->subDay());

    $this->actingAs($staff->fresh(), 'admin');

    $page = Livewire::test(ListSubscriptions::class)
        ->assertCanSeeTableRecords([$customer, $customerImport])
        ->assertCanNotSeeTableRecords([$adminOwned, $customerFree]);

    $tabs = $page->instance()->getTabs();

    expect($tabs[ListSubscriptions::TAB_SUBSCRIPTIONS]->getBadge())->toBe('2')
        ->and($tabs[ListSubscriptions::TAB_PAYMENTS]->getBadge())->toBe('1');
});

it('surfaces a purchase that extended an imported subscription in place', function (): void {
    $renewedImport = subscriptionsListRow('vip', 'import', now()->subMonths(8), now()->addMonths(10));
    subscriptionsListPayment($renewedImport, now()->subHour());
    $newPurchase = subscriptionsListRow('plus', 'payment', now()->subDays(2), now()->addMonth());
    subscriptionsListPayment($newPurchase, now()->subDays(2));
    $untouchedImport = subscriptionsListRow('premium', 'import', now()->subMonths(4), now()->addYear());

    $this->actingAs(subscriptionsListSuperadmin(), 'admin');

    Livewire::test(ListSubscriptions::class)
        ->assertCanSeeTableRecords([$renewedImport, $newPurchase, $untouchedImport], inOrder: true)
        ->set('activeTab', ListSubscriptions::TAB_PAYMENTS)
        ->assertCanSeeTableRecords([$renewedImport, $newPurchase], inOrder: true)
        ->assertCanNotSeeTableRecords([$untouchedImport]);
});

it('lists a user subscriptions newest first on the user page', function (): void {
    $owner = User::factory()->create();
    $older = subscriptionsListRow('vip', 'import', now()->subYear(), now()->addMonths(6), $owner);
    $newer = subscriptionsListRow('plus', 'payment', now()->subWeek(), now()->addMonth(), $owner);
    $renewed = subscriptionsListRow('premium', 'import', now()->subYears(2), now()->addMonths(2), $owner);
    subscriptionsListPayment($renewed, now()->subDay()->startOfMinute());

    $this->actingAs(subscriptionsListSuperadmin(), 'admin');

    Livewire::test(SubscriptionsRelationManager::class, [
        'ownerRecord' => $owner,
        'pageClass' => EditUser::class,
    ])
        ->assertCanSeeTableRecords([$renewed, $newer, $older], inOrder: true)
        ->assertTableColumnStateSet('last_purchase_at', now()->subDay()->startOfMinute(), $renewed);
});

it('keeps a refunded purchase on the purchased tab and shows when it was bought', function (): void {
    $refunded = subscriptionsListRow('free', 'payment', now()->subDays(3), now()->addMonth());
    subscriptionsListPayment($refunded, now()->subDays(3)->startOfMinute(), status: PaymentStatus::Refunded->value);
    $pending = subscriptionsListRow('plus', 'payment', now()->subDays(2), now()->addMonth());
    subscriptionsListPayment($pending, now()->subDays(2), status: PaymentStatus::Pending->value);

    $this->actingAs(subscriptionsListSuperadmin(), 'admin');

    Livewire::test(ListSubscriptions::class)
        ->set('activeTab', ListSubscriptions::TAB_PAYMENTS)
        ->assertCanSeeTableRecords([$refunded])
        ->assertCanNotSeeTableRecords([$pending])
        ->assertTableColumnStateSet('last_purchase_at', now()->subDays(3)->startOfMinute(), $refunded);
});

it('breaks ties newest first', function (): void {
    $stamp = now()->subDay()->startOfSecond();
    $first = subscriptionsListRow('plus', 'import', $stamp, now()->addMonth());
    $second = subscriptionsListRow('plus', 'import', $stamp, now()->addMonth());

    $this->actingAs(subscriptionsListSuperadmin(), 'admin');

    Livewire::test(ListSubscriptions::class)->assertCanSeeTableRecords([$second, $first], inOrder: true);
});

it('finds a subscription by its exact number', function (): void {
    $owner = fn (string $name): User => User::factory()->create(['name' => $name, 'email' => Str::slug($name).'@example.test', 'email_verified_at' => now()]);
    $wanted = subscriptionsListRow('plus', 'payment', now()->subDay(), now()->addMonth(), $owner('Wanted Teacher'));
    $other = subscriptionsListRow('premium', 'import', now()->subDays(2), now()->addMonth(), $owner('Other Teacher'));
    $wanted->forceFill(['id' => 5])->saveQuietly();
    $other->forceFill(['id' => 15])->saveQuietly();

    $this->actingAs(subscriptionsListSuperadmin(), 'admin');

    Livewire::test(ListSubscriptions::class)
        ->assertTableColumnExists('id')
        ->searchTable((string) $wanted->getKey())
        ->assertCanSeeTableRecords([$wanted])
        ->assertCanNotSeeTableRecords([$other])
        ->searchTable('#'.$wanted->getKey())
        ->assertCanSeeTableRecords([$wanted])
        ->searchTable('no-such-row')
        ->assertCanNotSeeTableRecords([$wanted, $other]);
});

it('names the owner of a closed account without opening it', function (): void {
    $owner = User::factory()->create(['name' => 'Closed Teacher', 'username' => 'closed_teacher']);
    $open = subscriptionsListRow('plus', 'payment', now()->subDays(2), now()->addMonth());
    $row = subscriptionsListRow('plus', 'payment', now()->subDay(), now()->addMonth(), $owner);
    $owner->delete();

    $this->actingAs(subscriptionsListSuperadmin(), 'admin');

    Livewire::test(ListSubscriptions::class)
        ->assertTableColumnStateSet('user.name', 'Closed Teacher', $row)
        ->assertTableColumnHasDescription('user.name', '@closed_teacher · '.__('admin.subscriptions.owner_closed'), $row)
        ->assertTableActionHidden('open_user', $row)
        ->assertTableActionVisible('open_user', $open);
});

it('names the person and plan and states the access truthfully before cancelling', function (): void {
    $owner = User::factory()->create(['name' => 'Dialog Teacher', 'username' => 'dialog_teacher']);
    $active = subscriptionsListRow('premium', 'payment', now()->subDay(), now()->addMonth(), $owner);
    LemonSqueezyTestSupport::linkProviderSubscription($active, 'sub-dialog-active');
    $suspended = subscriptionsListRow('premium', 'payment', now()->subDays(2), now()->addMonth());
    LemonSqueezyTestSupport::linkProviderSubscription($suspended, 'sub-dialog-suspended');
    $suspended->forceFill([
        'status' => SubscriptionStatus::Expired->value,
        'cancellation_reason' => Subscription::PROVIDER_SUSPENDED_REASON,
    ])->save();

    $this->actingAs(subscriptionsListSuperadmin(), 'admin');

    $dialog = fn (Subscription $row): string => (string) Livewire::test(ListSubscriptions::class)
        ->set('activeTab', ListSubscriptions::TAB_ALL)
        ->mountTableAction('cancel_at_provider', $row)
        ->instance()
        ->getMountedAction()
        ->getModalDescription();

    expect($dialog($active))
        ->toContain('Dialog Teacher (@dialog_teacher)')
        ->toContain($active->plan->name)
        ->toContain('#'.$active->getKey())
        ->toContain(__('admin.subscriptions.provider_cancel_access_kept'))
        ->not->toContain(__('admin.subscriptions.provider_cancel_access_none'))
        ->and($dialog($suspended))
        ->toContain(__('admin.subscriptions.provider_cancel_access_none'))
        ->not->toContain(__('admin.subscriptions.provider_cancel_access_kept'));
});

it('loads the owners once however many rows are listed', function (): void {
    $this->actingAs(subscriptionsListSuperadmin(), 'admin');

    $ownerQueries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        Livewire::test(ListSubscriptions::class);
        DB::disableQueryLog();

        return collect(DB::getQueryLog())
            ->filter(fn (array $query): bool => str_contains($query['query'], 'from "users"'))
            ->count();
    };

    subscriptionsListRow('plus', 'payment', now()->subDay(), now()->addMonth())->user->delete();
    $single = $ownerQueries();

    foreach (range(2, 5) as $day) {
        subscriptionsListRow('plus', 'payment', now()->subDays($day), now()->addMonth())->user->delete();
    }

    expect($ownerQueries())->toBe($single);
});
