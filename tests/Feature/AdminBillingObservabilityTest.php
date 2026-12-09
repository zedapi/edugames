<?php

use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\WebhookEvents\Pages\ListWebhookEvents;
use App\Filament\Resources\WebhookEvents\WebhookEventResource;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\WebhookEvent;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    $this->seed(PlansSeeder::class);
});

function observabilityAdmin(): User
{
    $admin = User::factory()->admin()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    return $admin;
}

function observabilityProvider(string $code = 'lemon_squeezy'): PaymentProvider
{
    return PaymentProvider::query()->firstOrCreate(
        ['code' => $code],
        ['name' => ucfirst(str_replace('_', ' ', $code)), 'is_active' => false],
    );
}

function organizationLicenceForSeat(): int
{
    $organization = OrganizationTestSupport::organization();

    return (int) OrganizationTestSupport::licence($organization)->getKey();
}

function observabilitySubscription(array $overrides = [], bool $providerManaged = false, ?string $key = null): Subscription
{
    $user = User::factory()->create(['email_verified_at' => now()]);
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

    return $providerManaged
        ? LemonSqueezyTestSupport::linkProviderSubscription($subscription, $key ?? 'sub-'.$subscription->getKey())
        : $subscription;
}

it('renders the webhook events list and the subscriptions list', function (): void {
    $admin = observabilityAdmin();
    $provider = observabilityProvider();

    WebhookEvent::query()->create([
        'provider_id' => $provider->getKey(),
        'external_event_id' => 'lemon_squeezy:subscription_payment_failed:9001',
        'status' => WebhookEvent::STATUS_RECEIVED,
        'payload' => ['meta' => ['event_name' => 'subscription_payment_failed']],
        'processed_at' => null,
    ]);

    observabilitySubscription(providerManaged: true);

    $this->actingAs($admin, 'admin')->get('/admin/webhook-events')->assertOk();
    $this->actingAs($admin, 'admin')->get('/admin/subscriptions')->assertOk();
});

it('shows an unfinished delivery and hides a completed one behind the default filter', function (): void {
    $admin = observabilityAdmin();
    $provider = observabilityProvider();

    $stuck = WebhookEvent::query()->create([
        'provider_id' => $provider->getKey(),
        'external_event_id' => 'lemon_squeezy:subscription_payment_failed:9001',
        'status' => WebhookEvent::STATUS_RECEIVED,
        'payload' => ['meta' => ['event_name' => 'subscription_payment_failed']],
        'processed_at' => null,
    ]);

    $done = WebhookEvent::query()->create([
        'provider_id' => $provider->getKey(),
        'external_event_id' => 'lemon_squeezy:subscription_created:9002',
        'status' => WebhookEvent::STATUS_PROCESSED,
        'payload' => ['meta' => ['event_name' => 'subscription_created']],
        'processed_at' => now(),
    ]);

    $this->actingAs($admin, 'admin');

    Livewire::test(ListWebhookEvents::class)
        ->assertCanSeeTableRecords([$stuck])
        ->assertCanNotSeeTableRecords([$done]);
});

it('counts only recent unfinished deliveries in the navigation badge', function (): void {
    $admin = observabilityAdmin();
    $provider = observabilityProvider();

    $rows = [
        ['status' => WebhookEvent::STATUS_RECEIVED, 'created_at' => now()->subDay()],
        ['status' => WebhookEvent::STATUS_RECEIVED, 'created_at' => now()->subDays(30)],
        ['status' => WebhookEvent::STATUS_PROCESSED, 'created_at' => now()->subDay()],
    ];

    foreach ($rows as $index => $row) {
        WebhookEvent::query()->create([
            'provider_id' => $provider->getKey(),
            'external_event_id' => 'lemon_squeezy:subscription_updated:'.$index,
            'status' => $row['status'],
            'payload' => [],
            'processed_at' => $row['status'] === WebhookEvent::STATUS_PROCESSED ? now() : null,
        ])->forceFill(['created_at' => $row['created_at']])->save();
    }

    $this->actingAs($admin, 'admin');

    expect(WebhookEventResource::getNavigationBadge())->toBe('1');
});

it('names the event from the delivery key for every rail', function (string $key, string $expected): void {
    $event = new WebhookEvent(['external_event_id' => $key]);

    expect($event->eventName())->toBe($expected);
})->with([
    ['lemon_squeezy:subscription_payment_failed:9001:abc', 'subscription_payment_failed'],
    ['paynet:performtransaction:551', 'performtransaction'],
    ['click:1:22:33', '1'],
]);

it('falls back to the payload event name when the delivery carried no key', function (): void {
    $event = new WebhookEvent([
        'external_event_id' => null,
        'payload' => ['meta' => ['event_name' => 'order_refunded']],
    ]);

    expect($event->eventName())->toBe('order_refunded');
});

it('separates every renewal authority and never calls a seat manual', function (): void {
    $renewing = observabilitySubscription(providerManaged: true, key: 'sub-renewing');
    $ending = observabilitySubscription(providerManaged: true, key: 'sub-ending');
    $ending->forceFill(['cancel_at_period_end' => true])->save();
    $manual = observabilitySubscription();
    $seat = observabilitySubscription(['organization_subscription_id' => organizationLicenceForSeat()]);

    expect($renewing->fresh()->renewalState())->toBe(Subscription::RENEWAL_PROVIDER_RENEWING)
        ->and($ending->fresh()->renewalState())->toBe(Subscription::RENEWAL_PROVIDER_ENDING)
        ->and($manual->fresh()->renewalState())->toBe(Subscription::RENEWAL_MANUAL)
        ->and($seat->fresh()->renewalState())->toBe(Subscription::RENEWAL_ORGANIZATION);

    // The four scopes must partition the table: a row counted twice would make the
    // filter lie about which authority renews it.
    expect(Subscription::query()->renewingWithProvider()->pluck('id')->all())->toBe([$renewing->getKey()])
        ->and(Subscription::query()->endingWithProvider()->pluck('id')->all())->toBe([$ending->getKey()])
        ->and(Subscription::query()->locallyRenewed()->pluck('id')->all())->toBe([$manual->getKey()])
        ->and(Subscription::query()->organizationSeat()->pluck('id')->all())->toBe([$seat->getKey()]);
});

it('answers which subscriptions renew in the next seven days on both rails', function (): void {
    $admin = observabilityAdmin();

    $providerSoon = observabilitySubscription(providerManaged: true, key: 'sub-soon');
    $providerSoon->forceFill(['renews_at' => now()->addDays(3)])->save();

    $providerLater = observabilitySubscription(providerManaged: true, key: 'sub-later');
    $providerLater->forceFill(['renews_at' => now()->addDays(20)])->save();

    // A locally renewed row carries the same fact in its period end, not in `renews_at`;
    // reading one column would answer for one rail only.
    $localSoon = observabilitySubscription(['current_period_ends_at' => now()->addDays(2)]);
    $localLater = observabilitySubscription(['current_period_ends_at' => now()->addDays(40)]);

    // The legacy shape keeps the period only in `ends_at`.
    $legacySoon = observabilitySubscription([
        'current_period_ends_at' => null,
        'ends_at' => now()->addDays(4),
    ]);

    // A seat is renewed by its licence, but it still ends inside the window and must not
    // be dropped from the answer just because it is not the row that pays.
    $seatSoon = observabilitySubscription([
        'organization_subscription_id' => organizationLicenceForSeat(),
        'current_period_ends_at' => now()->addDays(5),
    ]);

    $this->actingAs($admin, 'admin');

    Livewire::test(ListSubscriptions::class)
        ->filterTable('renewal_window', '7')
        ->assertCanSeeTableRecords([$providerSoon, $localSoon, $legacySoon, $seatSoon])
        ->assertCanNotSeeTableRecords([$providerLater, $localLater]);
});

it('settles an event the rail does not act on instead of alerting on it forever', function (): void {
    LemonSqueezyTestSupport::configure();

    // `customer_updated` is not in the handled set. Left at `received` it would sit in the
    // triage list and in the badge for the life of the row, and a store with that webhook
    // enabled would keep the alert permanently lit over a delivery nobody must act on.
    LemonSqueezyTestSupport::post($this, [
        'meta' => ['event_name' => 'customer_updated', 'test_mode' => true],
        'data' => ['id' => '77001', 'type' => 'customers', 'attributes' => []],
    ])->assertOk()->assertJsonPath('result', 'event_ignored');

    $event = WebhookEvent::query()->latest('id')->firstOrFail();

    expect($event->status)->toBe(WebhookEvent::STATUS_IGNORED)
        ->and($event->isUnprocessed())->toBeFalse()
        ->and(WebhookEvent::query()->unprocessed()->count())->toBe(0);

    $admin = observabilityAdmin();
    $this->actingAs($admin, 'admin');

    expect(WebhookEventResource::getNavigationBadge())->toBeNull();

    Livewire::test(ListWebhookEvents::class)->assertCanNotSeeTableRecords([$event]);
});

it('refuses every write on the webhook audit trail', function (): void {
    $admin = observabilityAdmin();
    $provider = observabilityProvider();

    $event = WebhookEvent::query()->create([
        'provider_id' => $provider->getKey(),
        'external_event_id' => 'lemon_squeezy:subscription_updated:9003',
        'status' => WebhookEvent::STATUS_RECEIVED,
        'payload' => [],
        'processed_at' => null,
    ]);

    // A superadmin passes `Gate::before`, so the refusal is asserted through the policy
    // itself: it is what the resource relies on to stay read-only for every other role.
    $policy = app(App\Policies\WebhookEventPolicy::class);

    expect($policy->create($admin))->toBeFalse()
        ->and($policy->update($admin, $event))->toBeFalse()
        ->and($policy->delete($admin, $event))->toBeFalse()
        ->and($policy->deleteAny($admin))->toBeFalse()
        ->and($policy->forceDelete($admin, $event))->toBeFalse()
        ->and($policy->forceDeleteAny($admin))->toBeFalse();

    expect(WebhookEventResource::getPages())->toHaveKeys(['index'])
        ->and(WebhookEventResource::getPages())->toHaveCount(1);
});

it('keeps the webhook audit trail away from staff without payment access', function (): void {
    $staff = User::factory()->admin()->create();
    $staff->syncRoles([]);
    $staff->syncPermissions([config('admin.permissions.admin_access')]);

    expect(Gate::forUser($staff->fresh())->allows('viewAny', WebhookEvent::class))->toBeFalse();

    $this->actingAs($staff->fresh(), 'admin')
        ->get('/admin/webhook-events')
        ->assertForbidden();
});

it('shows recorded payment events and filters them by event, provider and date', function (): void {
    $admin = observabilityAdmin();
    $lemon = observabilityProvider();
    $click = observabilityProvider('click');

    $clamp = App\Models\PaymentEvent::query()->create([
        'provider_id' => $lemon->getKey(),
        'event' => App\Models\PaymentEvent::REFUND_AMOUNT_CLAMPED,
        'severity' => App\Models\PaymentEvent::SEVERITY_ERROR,
        'amount_minor' => 9601322,
        'created_at' => now()->subHour(),
    ]);
    $refusal = App\Models\PaymentEvent::query()->create([
        'provider_id' => $click->getKey(),
        'event' => App\Models\PaymentEvent::WEBHOOK_REFUSED_CLICK,
        'severity' => App\Models\PaymentEvent::SEVERITY_ERROR,
        'context' => ['reason' => 'signature_invalid'],
        'created_at' => now()->subDays(10),
    ]);

    $this->actingAs($admin, 'admin');

    Livewire::test(App\Filament\Resources\PaymentEvents\Pages\ListPaymentEvents::class)
        ->assertCanSeeTableRecords([$clamp, $refusal])
        ->assertSee('9 601 322')
        ->assertSee(__('admin.payment_events.amount_minor'))
        ->filterTable('event', [App\Models\PaymentEvent::REFUND_AMOUNT_CLAMPED])
        ->assertCanSeeTableRecords([$clamp])
        ->assertCanNotSeeTableRecords([$refusal])
        ->filterTable('event', [])
        ->filterTable('provider_id', $click->getKey())
        ->assertCanSeeTableRecords([$refusal])
        ->assertCanNotSeeTableRecords([$clamp])
        ->filterTable('provider_id', null)
        ->filterTable('created_at', ['from' => now()->subDays(2)->toDateString()])
        ->assertCanSeeTableRecords([$clamp])
        ->assertCanNotSeeTableRecords([$refusal]);
});

it('refuses every write on the payment-event store', function (): void {
    $admin = observabilityAdmin();

    $event = App\Models\PaymentEvent::query()->create([
        'event' => App\Models\PaymentEvent::INVARIANT_VIOLATION,
        'severity' => App\Models\PaymentEvent::SEVERITY_ERROR,
        'created_at' => now(),
    ]);

    $policy = app(App\Policies\PaymentEventPolicy::class);

    expect($policy->create($admin))->toBeFalse()
        ->and($policy->update($admin, $event))->toBeFalse()
        ->and($policy->delete($admin, $event))->toBeFalse()
        ->and($policy->deleteAny($admin))->toBeFalse()
        ->and($policy->forceDelete($admin, $event))->toBeFalse()
        ->and($policy->forceDeleteAny($admin))->toBeFalse();

    expect(App\Filament\Resources\PaymentEvents\PaymentEventResource::getPages())->toHaveKeys(['index'])
        ->and(App\Filament\Resources\PaymentEvents\PaymentEventResource::getPages())->toHaveCount(1);
});

it('keeps the payment-event store away from staff without payment access', function (): void {
    $staff = User::factory()->admin()->create();
    $staff->syncRoles([]);
    $staff->syncPermissions([config('admin.permissions.admin_access')]);

    expect(Gate::forUser($staff->fresh())->allows('viewAny', App\Models\PaymentEvent::class))->toBeFalse();

    $this->actingAs($staff->fresh(), 'admin')
        ->get('/admin/payment-events')
        ->assertForbidden();
});
