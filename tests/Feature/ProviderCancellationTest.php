<?php

use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Jobs\CancelProviderSubscription;
use App\Jobs\SendProviderCancellationAlertJob;
use App\Models\AdminAuditLog;
use App\Models\PaymentEvent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserAuditLog;
use App\Services\Auth\AdminUserManagementService;
use App\Services\Billing\ProviderCancellationService;
use App\Services\Billing\Providers\ClickCardTokenGateway;
use App\Services\Billing\RefundService;
use App\Services\Legal\ConsentService;
use App\Services\Profile\AccountDeletionService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    LemonSqueezyTestSupport::configure();
    config()->set('broadcasting.default', 'null');
});

function closureRow(array $overrides = [], ?User $user = null, string $key = 'sub-close-1'): Subscription
{
    $user ??= User::factory()->create(['email_verified_at' => now()]);

    $row = Subscription::query()->create(array_merge([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonth(),
    ], $overrides));

    return LemonSqueezyTestSupport::linkProviderSubscription($row, $key);
}

function closureProviderAnswers(int ...$statuses): void
{
    $sequence = Http::sequence();

    foreach ($statuses as $status) {
        $sequence->push(['data' => ['attributes' => ['status' => 'cancelled']]], $status);
    }

    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => fn (Request $request) => $request->method() === 'DELETE'
        ? $sequence($request)
        : Http::response(['data' => ['attributes' => ['status' => 'active']]])]);
}

function closureRefundedCharge(object $test, string $provider = 'lemon_squeezy'): array
{
    LemonSqueezyTestSupport::fakeCheckoutApi();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::orderCreated($intent, [], [], 'order-back'))->assertOk();
    LemonSqueezyTestSupport::post($test, LemonSqueezyTestSupport::subscriptionCreated($intent, 'sub-back'))->assertOk();
    $payment = $intent->fresh()->payment;

    if ($provider !== 'lemon_squeezy') {
        $local = PaymentProvider::query()->firstOrCreate(['code' => $provider], ['name' => $provider, 'is_active' => true]);
        $payment->forceFill(['provider_id' => $local->getKey()])->save();
    }

    app(RefundService::class)->recordProviderInitiatedRefund($payment->fresh(), (int) $payment->amount_minor, 'refund-back', 'Refunded.', 'key-back');

    return [$intent, Subscription::query()->where('provider_subscription_id', 'sub-back')->sole()];
}

function closureCancelCalls(): int
{
    return Http::recorded(fn (Request $request): bool => $request->method() === 'DELETE')->count();
}

function closureAdmin(string $role = 'superadmin'): User
{
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.'.$role));
    test()->actingAs($admin, 'admin');
    Filament::setCurrentPanel(config('admin.panel.id'));

    return $admin;
}

function closureWork(): void
{
    test()->artisan('queue:work', ['connection' => 'database', '--once' => true, '--sleep' => 0]);
}

function expectConfirmed(Subscription $row): void
{
    $fresh = $row->fresh();

    expect($fresh->provider_cancel_confirmed_at)->not->toBeNull()
        ->and($fresh->cancel_at_period_end)->toBeTrue()
        ->and($fresh->auto_renew)->toBeFalsy()
        ->and($fresh->cancel_requested_at)->not->toBeNull();
}

it('cancels at the provider when the holder closes the account', function (): void {
    closureProviderAnswers(200);
    $row = closureRow();

    app(AccountDeletionService::class)->delete($row->user);

    expect(closureCancelCalls())->toBe(1);
    expectConfirmed($row);
});

it('cancels at the provider when an administrator closes the account', function (): void {
    closureProviderAnswers(200);
    $admin = closureAdmin();
    $row = closureRow();

    expect(app(AdminUserManagementService::class)->softDeleteByAdmin($admin, $row->user))->toBeTrue()
        ->and(closureCancelCalls())->toBe(1);
    expectConfirmed($row);
});

it('cancels at the provider for every account closed by the bulk action', function (): void {
    closureProviderAnswers(200, 200);
    closureAdmin();
    $first = closureRow(key: 'sub-bulk-1');
    $second = closureRow(key: 'sub-bulk-2');

    Livewire::test(ListUsers::class)->callTableBulkAction('delete', [$first->user, $second->user]);

    expect(closureCancelCalls())->toBe(2);
    expectConfirmed($first);
    expectConfirmed($second);
});

it('selects suspended and past due rows and leaves finally ended ones', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $suspended = closureRow([
        'status' => SubscriptionStatus::Expired->value,
        'cancellation_reason' => Subscription::PROVIDER_SUSPENDED_REASON,
    ], $user, 'sub-suspended');
    $pastDue = closureRow(['status' => SubscriptionStatus::PastDue->value], $user, 'sub-past-due');
    closureRow(['status' => SubscriptionStatus::Expired->value], $user, 'sub-expired');
    closureRow(['status' => SubscriptionStatus::Refunded->value], $user, 'sub-refunded');

    $selected = DB::transaction(fn (): array => app(ProviderCancellationService::class)->request((int) $user->getKey()));

    expect($selected)->toEqualCanonicalizing([$suspended->getKey(), $pastDue->getKey()]);
    Queue::assertPushed(CancelProviderSubscription::class, 2);
});

it('closes the account when the provider refuses, and a later attempt confirms', function (): void {
    config()->set('queue.default', 'database');
    closureProviderAnswers(500, 200);
    $row = closureRow();
    $user = $row->user;

    app(AccountDeletionService::class)->delete($user);
    closureWork();

    $this->assertSoftDeleted('users', ['id' => $user->getKey()]);
    expect($row->fresh()->provider_cancel_requested_at)->not->toBeNull()
        ->and($row->fresh()->provider_cancel_confirmed_at)->toBeNull()
        ->and($row->fresh()->cancel_at_period_end)->toBeFalse();

    $this->travel(6)->minutes();
    closureWork();

    expect(closureCancelCalls())->toBe(2);
    expectConfirmed($row);
});

it('records one error event and queues one alert when the retries run out', function (): void {
    config()->set('queue.default', 'database');
    closureProviderAnswers(500, 500, 500, 500, 500);
    $row = closureRow();

    app(AccountDeletionService::class)->delete($row->user);

    foreach ([0, 301, 1801, 7201, 21601] as $seconds) {
        $this->travel($seconds)->seconds();
        closureWork();
    }

    expect(closureCancelCalls())->toBe(5)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::PROVIDER_CANCEL_FAILED)->count())->toBe(1)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::PROVIDER_CANCEL_FAILED)->sole())
        ->severity->toBe(PaymentEvent::SEVERITY_ERROR)
        ->subscription_id->toBe($row->getKey())
        ->and(DB::table('jobs')->where('payload', 'like', '%SendProviderCancellationAlertJob%')->count())->toBe(1);
});

it('waits a full day after the retries run out before the sweep queues the row again', function (): void {
    closureProviderAnswers(500);
    $row = closureRow();
    $row->forceFill(['provider_cancel_requested_at' => now()->subDays(2)])->save();

    (new CancelProviderSubscription((int) $row->getKey()))->failed(null);
    Queue::fake();

    $this->travel(23)->hours();
    $this->artisan('billing:retry-provider-cancellations')->assertExitCode(0);
    Queue::assertNotPushed(CancelProviderSubscription::class);

    $this->travel(1)->hours();
    $this->artisan('billing:retry-provider-cancellations')->assertExitCode(0);
    Queue::assertPushed(CancelProviderSubscription::class, 1);
});

it('closes the account and finishes the cleanup when the job cannot be dispatched', function (): void {
    Exceptions::fake();
    $row = closureRow();
    $user = $row->user;
    PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-QUEUE-DOWN',
        'card_number_masked' => '**** **** **** 1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);
    $this->mock(ClickCardTokenGateway::class)->shouldReceive('deleteToken')->once()->andReturnTrue();
    config()->set('queue.default', 'unavailable');

    app(AccountDeletionService::class)->delete($user);

    $this->assertSoftDeleted('users', ['id' => $user->getKey()]);
    expect($row->fresh()->provider_cancel_requested_at)->not->toBeNull()
        ->and($row->fresh()->provider_cancel_confirmed_at)->toBeNull();
    Exceptions::assertReported(InvalidArgumentException::class);
});

it('dispatches the job for a closure that succeeds after one that rolled back', function (): void {
    Queue::fake();
    $row = closureRow();
    $attempts = 0;
    $this->mock(ConsentService::class)->shouldReceive('scrubIdentifiers')->andReturnUsing(function () use (&$attempts): void {
        if (++$attempts === 1) {
            throw new RuntimeException('closure_failed');
        }
    });

    expect(fn () => app(AccountDeletionService::class)->delete($row->user))->toThrow(RuntimeException::class);
    Queue::assertNotPushed(CancelProviderSubscription::class);

    app(AccountDeletionService::class)->delete($row->user()->firstOrFail());

    Queue::assertPushed(CancelProviderSubscription::class, 1);
});

it('alerts the staff chat with the subscription id and the panel link only', function (): void {
    config()->set('edugames.contact.telegram_chat_id', '-100200300');
    config()->set('services.telegram.bot_token', 'test-token');
    $row = closureRow();
    $sent = [];
    $this->mock(App\Services\Notifications\TelegramBotApiClient::class, function ($mock) use (&$sent): void {
        $mock->shouldReceive('sendMessage')->once()->andReturnUsing(function (string $chat, string $text) use (&$sent): bool {
            $sent = [$chat, $text];

            return true;
        });
    });

    SendProviderCancellationAlertJob::dispatchSync((int) $row->getKey());

    expect($sent[0])->toBe('-100200300')
        ->and($sent[1])->toContain('#'.$row->getKey())
        ->and($sent[1])->toContain(App\Support\AdminSupport::panelUrl('subscriptions'))
        ->and($sent[1])->not->toContain($row->user->email)
        ->and($sent[1])->not->toContain($row->user->name);
});

it('sends no alert while the staff chat is not configured', function (): void {
    config()->set('edugames.contact.telegram_chat_id', '');
    $this->mock(App\Services\Notifications\TelegramBotApiClient::class)->shouldNotReceive('sendMessage');

    SendProviderCancellationAlertJob::dispatchSync(1);
});

it('sends nothing when the holder closure rolls back', function (): void {
    closureProviderAnswers(200);
    $row = closureRow();
    $this->mock(ConsentService::class)->shouldReceive('scrubIdentifiers')->andThrow(new RuntimeException('closure_failed'));

    expect(fn () => app(AccountDeletionService::class)->delete($row->user))->toThrow(RuntimeException::class);
    expect(closureCancelCalls())->toBe(0);
});

it('sends nothing when the administrator closure rolls back', function (): void {
    closureProviderAnswers(200);
    $admin = closureAdmin();
    $row = closureRow();
    AdminAuditLog::creating(fn () => throw new RuntimeException('closure_failed'));

    expect(fn () => app(AdminUserManagementService::class)->softDeleteByAdmin($admin, $row->user))
        ->toThrow(RuntimeException::class);

    expect(closureCancelCalls())->toBe(0)
        ->and($row->fresh()->provider_cancel_requested_at)->toBeNull();
});

it('makes no provider call for an account without a provider row and leaves a saved card row alone', function (): void {
    Queue::fake();
    $user = User::factory()->create();
    $card = PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => '',
        'card_number_masked' => '**** **** **** 1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);
    $local = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->value('id'),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'ends_at' => now()->addMonth(),
        'current_period_ends_at' => now()->addMonth(),
        'auto_renew' => true,
        'payment_method_id' => $card->getKey(),
    ]);

    app(AccountDeletionService::class)->delete($user);

    Queue::assertNotPushed(CancelProviderSubscription::class);
    expect($local->fresh()->provider_cancel_requested_at)->toBeNull()
        ->and($local->fresh()->cancel_requested_at)->toBeNull()
        ->and($local->fresh()->cancel_at_period_end)->toBeFalse();
});

it('leaves a confirmed row alone after the customer resumes it in the provider portal', function (): void {
    closureProviderAnswers(200, 200);
    $row = closureRow();
    DB::transaction(fn () => app(ProviderCancellationService::class)->request((int) $row->user_id));

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::subscriptionEvent(
        'subscription_resumed',
        (string) $row->provider_subscription_id,
        ['status' => 'active', 'renews_at' => now()->addMonth()->toIso8601ZuluString(), 'updated_at' => now()->addMinute()->toIso8601ZuluString()],
    ))->assertOk()->assertJsonPath('result', 'subscription_synced');

    expect($row->fresh()->cancel_at_period_end)->toBeFalse();

    $this->travel(25)->hours();
    Queue::fake();
    $this->artisan('billing:retry-provider-cancellations')->assertExitCode(0);
    Queue::assertNotPushed(CancelProviderSubscription::class);
    (new CancelProviderSubscription((int) $row->getKey()))->handle(app(ProviderCancellationService::class));

    expect(closureCancelCalls())->toBe(1);
});

it('keeps a pending row in the sweep after a renewal charge', function (): void {
    Queue::fake();
    LemonSqueezyTestSupport::fakeCheckoutApi();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();
    $row = LemonSqueezyTestSupport::linkProviderSubscription(
        Subscription::query()->where('user_id', $user->getKey())->firstOrFail(),
    );
    $row = LemonSqueezyTestSupport::advanceRenewalAtProvider($this, $row);
    DB::transaction(fn () => app(ProviderCancellationService::class)->request((int) $user->getKey()));
    $row->fresh()->forceFill(['cancel_requested_at' => now()])->save();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::invoiceEvent(
        'subscription_payment_success',
        (string) $row->provider_subscription_id,
        ['billing_reason' => 'renewal', 'total' => (int) $intent->amount_minor, 'identifier' => 'INV-pending'],
        'inv-pending-1',
    ))->assertOk()->assertJsonPath('result', 'renewal_recorded');

    expect($row->fresh()->cancel_requested_at)->not->toBeNull();

    $this->travel(25)->hours();
    Queue::fake();
    $this->artisan('billing:retry-provider-cancellations')->assertExitCode(0);

    Queue::assertPushed(CancelProviderSubscription::class, fn (CancelProviderSubscription $job): bool => $job->subscriptionId === (int) $row->getKey());
});

it('sweeps only pending rows that are a day old and not finally ended', function (): void {
    $service = app(ProviderCancellationService::class);
    $due = closureRow(key: 'sub-due');
    $recent = closureRow(key: 'sub-recent');
    $ended = closureRow(['status' => SubscriptionStatus::Cancelled->value], key: 'sub-ended');
    $due->forceFill(['provider_cancel_requested_at' => now()->subHours(25)])->save();
    $recent->forceFill(['provider_cancel_requested_at' => now()->subHours(23)])->save();
    $ended->forceFill(['provider_cancel_requested_at' => now()->subHours(25)])->save();
    Queue::fake();

    expect($service->retryOverdue())->toBe(1);
    Queue::assertPushed(CancelProviderSubscription::class, fn (CancelProviderSubscription $job): bool => $job->subscriptionId === (int) $due->getKey());
});

it('confirms a pending row the provider already reports as cancelled without a second call', function (): void {
    Http::fake();
    $row = closureRow();
    $row->forceFill(['provider_cancel_requested_at' => now(), 'cancel_at_period_end' => true])->save();

    CancelProviderSubscription::dispatchSync((int) $row->getKey());

    Http::assertNothingSent();
    expectConfirmed($row);
});

it('lets an administrator cancel at the provider for a closed account', function (): void {
    closureProviderAnswers(200);
    $admin = closureAdmin();
    $row = closureRow();
    $owner = $row->user;
    $owner->delete();

    Livewire::test(ListSubscriptions::class)
        ->assertTableActionVisible('cancel_at_provider', $row)
        ->callTableAction('cancel_at_provider', $row);

    expect(closureCancelCalls())->toBe(1);
    expectConfirmed($row);
    expect(AdminAuditLog::query()->where('action', 'subscription.provider_cancel_requested')->sole())
        ->actor_user_id->toBe($admin->getKey())
        ->target_user_id->toBe($owner->getKey());
});

it('keeps the row pending and says so when the provider refuses the administrator', function (): void {
    closureProviderAnswers(500);
    closureAdmin();
    $row = closureRow();

    Livewire::test(ListSubscriptions::class)
        ->callTableAction('cancel_at_provider', $row)
        ->assertNotified(__('admin.subscriptions.provider_cancel_failed'));

    expect($row->fresh()->provider_cancel_requested_at)->not->toBeNull()
        ->and($row->fresh()->provider_cancel_confirmed_at)->toBeNull();
});

it('refuses the action to an administrator without the cancel ability, also for a closed account', function (): void {
    Http::fake();
    closureAdmin('superadmin');
    $row = closureRow();
    $row->user->delete();
    $viewer = User::factory()->create();
    $viewer->givePermissionTo(config('admin.permissions.admin_access'), config('admin.permissions.payments_view'));
    $this->actingAs($viewer, 'admin');

    Livewire::test(ListSubscriptions::class)
        ->assertTableActionHidden('cancel_at_provider', $row);

    Http::assertNothingSent();
});

it('offers the action only while there is something to cancel', function (): void {
    closureAdmin();
    $confirmed = closureRow(key: 'sub-flagged');
    $confirmed->forceFill(['cancel_at_period_end' => true])->save();
    $refunded = closureRow(['status' => SubscriptionStatus::Refunded->value], key: 'sub-gone');

    Livewire::test(ListSubscriptions::class)
        ->assertTableActionHidden('cancel_at_provider', $confirmed)
        ->assertTableActionHidden('cancel_at_provider', $refunded);
});

it('retries the cancellation of a refunded subscription until the provider confirms it', function (string $provider): void {
    config()->set('queue.default', 'database');
    closureProviderAnswers(500, 200);
    [, $row] = closureRefundedCharge($this, $provider);

    expect($row->statusValue())->toBe('refunded')
        ->and($row->provider_cancel_requested_at)->not->toBeNull()
        ->and($row->provider_cancel_confirmed_at)->toBeNull();

    foreach ([0, 301] as $seconds) {
        $this->travel($seconds)->seconds();
        $this->artisan('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);
    }

    expect(closureCancelCalls())->toBe(2)
        ->and($row->fresh()->statusValue())->toBe('refunded')
        ->and($row->fresh()->grantsAccess())->toBeFalse();
    expectConfirmed($row);
})->with(['paid at the provider' => ['lemon_squeezy'], 'paid on a local rail' => ['paynet']]);

it('keeps a refunded row with an open cancellation in the sweep, the closure and the panel', function (): void {
    closureAdmin();
    $open = closureRow(['status' => SubscriptionStatus::Refunded->value], key: 'sub-open');
    $open->forceFill(['provider_cancel_requested_at' => now()->subHours(25)])->save();
    $settled = closureRow(['status' => SubscriptionStatus::Refunded->value], $open->user, 'sub-settled');
    $settled->forceFill(['provider_cancel_requested_at' => now()->subHours(25), 'provider_cancel_confirmed_at' => now()->subHours(24)])->save();
    $untouched = closureRow(['status' => SubscriptionStatus::Refunded->value], $open->user, 'sub-old');
    Queue::fake();

    expect(app(ProviderCancellationService::class)->retryOverdue())->toBe(1);
    Queue::assertPushed(CancelProviderSubscription::class, fn (CancelProviderSubscription $job): bool => $job->subscriptionId === (int) $open->getKey());

    Livewire::test(ListSubscriptions::class)
        ->assertTableActionVisible('cancel_at_provider', $open)
        ->assertTableActionHidden('cancel_at_provider', $settled)
        ->assertTableActionHidden('cancel_at_provider', $untouched);

    expect(DB::transaction(fn (): array => app(ProviderCancellationService::class)->request((int) $open->user_id)))->toBe([$open->getKey()]);
});

it('confirms a cancellation the provider refuses because the subscription has already ended there', function (string $state, bool $confirmed): void {
    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => fn (Request $request) => $request->method() === 'DELETE'
        ? Http::response([], 422)
        : Http::response(['data' => ['attributes' => ['status' => $state]]])]);
    $row = closureRow();

    expect(app(ProviderCancellationService::class)->cancelNow($row))->toBe($confirmed)
        ->and($row->fresh()->provider_cancel_confirmed_at !== null)->toBe($confirmed);
})->with([['cancelled', true], ['expired', true], ['active', false], ['past_due', false]]);

function closureReportsState(string $status, array $attributes = []): Illuminate\Testing\TestResponse
{
    return LemonSqueezyTestSupport::post(test(), LemonSqueezyTestSupport::subscriptionEvent('subscription_updated', 'sub-close-1', [
        'status' => $status,
        'renews_at' => now()->addMonth()->toIso8601ZuluString(),
        'updated_at' => now()->addMinute()->toIso8601ZuluString(),
        ...$attributes,
    ]));
}

it('asks for the cancellation again when a banned or closed owner\'s subscription renews again', function (string $owner, string $status, array $row, string $result): void {
    closureProviderAnswers(200, 200);
    $row = closureRow($row);
    app(ProviderCancellationService::class)->cancelNow($row);
    $owner === 'banned' ? $row->user->forceFill(['is_ban' => true])->save() : $row->user->delete();

    closureReportsState($status)->assertOk()->assertJsonPath('result', $result);

    expect(closureCancelCalls())->toBe(2);
    expectConfirmed($row);
})->with([
    'banned, active' => ['banned', 'active', [], 'subscription_synced'],
    'banned, payment retried' => ['banned', 'past_due', [], 'subscription_synced'],
    'closed, active' => ['closed', 'active', [], 'subscription_synced'],
    'closed, held row' => ['closed', 'active', ['status' => 'expired', 'cancellation_reason' => 'provider_closed_account'], 'held_subscription_synced'],
]);

it('asks for no further cancellation while the reported state does not renew or the owner may hold it', function (string $owner, string $status, array $attributes, string $result): void {
    closureProviderAnswers(200, 200);
    $row = closureRow();
    app(ProviderCancellationService::class)->cancelNow($row);
    $requested = $row->fresh()->provider_cancel_requested_at->toDateTimeString();
    $this->travel(5)->minutes();

    if ($owner === 'banned') {
        $row->user->forceFill(['is_ban' => true])->save();
    }

    closureReportsState($status, $attributes)->assertOk()->assertJsonPath('result', $result);

    expect(closureCancelCalls())->toBe(1)
        ->and($row->fresh()->provider_cancel_requested_at->toDateTimeString())->toBe($requested)
        ->and($row->fresh()->provider_cancel_confirmed_at)->not->toBeNull();
})->with([
    'banned, cancelled and still running' => fn (): array => ['banned', 'cancelled', ['ends_at' => now()->addMonth()->toIso8601ZuluString()], 'subscription_synced'],
    'banned, ended' => ['banned', 'expired', [], 'subscription_synced'],
    'banned, unknown state' => fn (): array => ['banned', 'mystery', [], 'status_unmapped'],
    'in good standing, resumed' => ['holder', 'active', [], 'subscription_synced'],
]);

function buyerStopsRenewal(Subscription $row, int $refusal, int $stateStatus, string $state = ''): Illuminate\Testing\TestResponse
{
    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => fn (Request $request) => $request->method() === 'DELETE'
        ? Http::response([], $refusal)
        : Http::response($state === '' ? [] : ['data' => ['attributes' => ['status' => $state]]], $stateStatus)]);

    return test()->actingAs($row->user)->post('/uz/payments/subscriptions/'.$row->getKey().'/cancel');
}

it('stops the renewal for the buyer when the subscription has already ended at the provider', function (string $state): void {
    $row = closureRow();

    buyerStopsRenewal($row, 422, 200, $state)
        ->assertSessionHas('success', "PREMIUM tarifining avtomatik uzaytirilishi to'xtatildi. Joriy tarif muddati o'zgarmaydi.")
        ->assertSessionMissing('error');

    $fresh = $row->fresh();
    expect($fresh->cancel_at_period_end)->toBeTrue()
        ->and($fresh->auto_renew)->toBeFalsy()
        ->and($fresh->cancel_requested_at)->not->toBeNull()
        ->and($fresh->provider_cancel_requested_at)->toBeNull()
        ->and($fresh->provider_cancel_confirmed_at)->toBeNull()
        ->and($fresh->statusValue())->toBe('active')
        ->and(UserAuditLog::query()->where('action', 'billing.subscription.cancel_requested')->count())->toBe(1);
})->with(['cancelled', 'expired']);

it('keeps the renewal on for the buyer when the provider does not report the subscription as ended', function (int $refusal, int $stateStatus, string $state): void {
    $row = closureRow();
    $requestedAt = now()->subHour()->startOfSecond();
    $row->forceFill(['provider_cancel_requested_at' => $requestedAt])->save();

    buyerStopsRenewal($row, $refusal, $stateStatus, $state)
        ->assertSessionHas('error', __('billing.errors.provider_unavailable', [], 'uz'))
        ->assertSessionMissing('success');

    $fresh = $row->fresh();
    expect($fresh->cancel_at_period_end)->toBeFalse()
        ->and($fresh->auto_renew)->toBeTrue()
        ->and($fresh->cancel_requested_at)->toBeNull()
        ->and($fresh->provider_cancel_requested_at->equalTo($requestedAt))->toBeTrue()
        ->and($fresh->provider_cancel_confirmed_at)->toBeNull()
        ->and(UserAuditLog::query()->where('action', 'billing.subscription.cancel_requested')->count())->toBe(0);
})->with([
    'unknown to the provider' => [404, 404, ''],
    'unknown, with a state in the answer' => [404, 404, 'cancelled'],
    'still active' => [422, 200, 'active'],
    'past due' => [422, 200, 'past_due'],
    'state unreadable' => [500, 500, ''],
]);

it('closes an earlier cancellation request when the buyer stops the renewal', function (int $answer): void {
    $row = closureRow();
    $row->forceFill(['provider_cancel_requested_at' => now()->subHours(25)])->save();

    buyerStopsRenewal($row, $answer, 200, 'cancelled')->assertSessionHas('success');

    expectConfirmed($row);
    Queue::fake();
    expect(app(ProviderCancellationService::class)->retryOverdue())->toBe(0);
    Queue::assertNothingPushed();
})->with(['accepted' => [200], 'already ended' => [422]]);

it('asks the provider again when the buyer stops a renewal that was resumed after a confirmed cancellation', function (): void {
    closureProviderAnswers(200);
    $row = closureRow();
    $confirmedAt = now()->subDay()->startOfSecond();
    $row->forceFill(['provider_cancel_requested_at' => $confirmedAt, 'provider_cancel_confirmed_at' => $confirmedAt])->save();

    $this->actingAs($row->user)->post('/uz/payments/subscriptions/'.$row->getKey().'/cancel')->assertSessionHas('success');

    expect(closureCancelCalls())->toBe(1)
        ->and($row->fresh()->cancel_at_period_end)->toBeTrue()
        ->and($row->fresh()->provider_cancel_confirmed_at->equalTo($confirmedAt))->toBeTrue();
});

it('closes a cancellation request recorded while the provider was answering the buyer', function (): void {
    $row = closureRow();
    Http::fake(['api.lemonsqueezy.com/v1/subscriptions/*' => function () use ($row) {
        Subscription::query()->whereKey($row->getKey())->update(['provider_cancel_requested_at' => now()]);

        return Http::response(['data' => ['attributes' => ['status' => 'cancelled']]]);
    }]);

    $this->actingAs($row->user)->post('/uz/payments/subscriptions/'.$row->getKey().'/cancel')->assertSessionHas('success');

    expectConfirmed($row);
});
