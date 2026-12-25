<?php

use App\Events\UserNotificationsUpdated;
use App\Filament\Resources\Notifications\Pages\CreateNotification;
use App\Jobs\FanOutNotificationRecipientsJob;
use App\Jobs\SendBrowserPushForRecipientJob;
use App\Jobs\SendTelegramForRecipientJob;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function broadcastFormData(): array
{
    return [
        'recipient_mode' => 'broadcast',
        'template_key' => 'general',
        'type' => 'info',
        'title' => 'Xizmat yangilanishi',
        'message' => '<p>Yangilanish haqida xabar</p>',
    ];
}

function fanoutRecipientCount(Notification $notification, ?User $user = null): int
{
    return NotificationRecipient::query()
        ->where('notification_id', $notification->getKey())
        ->when($user, fn ($query) => $query->where('user_id', $user->getKey()))
        ->count();
}

function runFanout(Notification $notification, User $actor, string $mode = 'broadcast', ?int $userId = null): void
{
    (new FanOutNotificationRecipientsJob(
        (int) $notification->getKey(),
        $mode,
        $userId,
        (int) $actor->getKey(),
    ))->handle();
}

beforeEach(function (): void {
    Queue::fake();

    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel('admin');

    $this->admin = User::factory()->create();
    $this->admin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($this->admin, 'admin');
});

it('queues the broadcast fan-out instead of running it inside the create request', function (): void {
    User::factory()->count(2)->create();

    Livewire::test(CreateNotification::class)
        ->fillForm(broadcastFormData())
        ->call('create')
        ->assertHasNoFormErrors();

    $notification = Notification::query()->latest('id')->firstOrFail();

    expect(fanoutRecipientCount($notification))->toBe(0);

    Queue::assertPushed(
        FanOutNotificationRecipientsJob::class,
        fn (FanOutNotificationRecipientsJob $job): bool => (new ReflectionProperty($job, 'notificationId'))
            ->getValue($job) === (int) $notification->getKey(),
    );
});

it('delivers the whole audience and stays idempotent when the fan-out job is retried', function (): void {
    Event::fake([UserNotificationsUpdated::class]);
    User::factory()->count(3)->create();

    Livewire::test(CreateNotification::class)
        ->fillForm(broadcastFormData())
        ->call('create')
        ->assertHasNoFormErrors();

    $notification = Notification::query()->latest('id')->firstOrFail();
    $audienceSize = User::query()->count();

    runFanout($notification, $this->admin);

    expect(fanoutRecipientCount($notification))->toBe($audienceSize);

    Event::assertDispatchedTimes(UserNotificationsUpdated::class, $audienceSize);
    Queue::assertPushed(SendBrowserPushForRecipientJob::class, $audienceSize);
    Queue::assertPushed(SendTelegramForRecipientJob::class, $audienceSize);

    $lastUserId = (int) User::query()->max('id');

    Queue::assertPushed(
        FanOutNotificationRecipientsJob::class,
        fn (FanOutNotificationRecipientsJob $job): bool => (new ReflectionProperty($job, 'afterUserId'))
            ->getValue($job) === $lastUserId,
    );

    runFanout($notification, $this->admin);

    expect(fanoutRecipientCount($notification))->toBe($audienceSize);

    Event::assertDispatchedTimes(UserNotificationsUpdated::class, $audienceSize);
    Queue::assertPushed(SendBrowserPushForRecipientJob::class, $audienceSize);
});

it('completes a partially created broadcast fan-out without duplicating recipients', function (): void {
    $missedTarget = User::factory()->create();
    User::factory()->count(2)->create();

    Livewire::test(CreateNotification::class)
        ->fillForm(broadcastFormData())
        ->call('create')
        ->assertHasNoFormErrors();

    $notification = Notification::query()->latest('id')->firstOrFail();
    $audienceSize = User::query()->count();

    runFanout($notification, $this->admin);

    NotificationRecipient::query()
        ->where('notification_id', $notification->getKey())
        ->where('user_id', $missedTarget->getKey())
        ->delete();

    runFanout($notification, $this->admin);

    expect(fanoutRecipientCount($notification))->toBe($audienceSize)
        ->and(fanoutRecipientCount($notification, $missedTarget))->toBe(1);
});

function fanoutPageNotification(): Notification
{
    return Notification::query()->create([
        'sender_type' => Notification::SENDER_TYPE_SYSTEM,
        'type' => 'info',
        'title' => 'Fan-out page',
        'message' => 'Fan-out page body',
        'created_at' => now(),
    ]);
}

function fanoutPage(Notification $notification, User $actor, int $afterUserId = 0): FanOutNotificationRecipientsJob
{
    return new FanOutNotificationRecipientsJob((int) $notification->getKey(), 'broadcast', null, (int) $actor->getKey(), $afterUserId);
}

it('reaches the recipients after a page that failed for good, each of them once', function (): void {
    Log::spy();
    User::factory()->count(120)->create();
    $notification = fanoutPageNotification();
    $userIds = User::query()->orderBy('id')->pluck('id')->map(intval(...))->all();

    $page = fanoutPage($notification, $this->admin);
    $page->failed(new RuntimeException('page failed'));
    $page->failed(new RuntimeException('page failed'));

    $resumed = Queue::pushed(FanOutNotificationRecipientsJob::class);
    expect($resumed)->toHaveCount(2);
    $resumed->each(fn (FanOutNotificationRecipientsJob $next) => $next->handle());

    expect(NotificationRecipient::query()->where('notification_id', $notification->getKey())->orderBy('user_id')->pluck('user_id')->map(intval(...))->all())
        ->toBe(array_slice($userIds, 100));
    Queue::assertPushed(SendTelegramForRecipientJob::class, count($userIds) - 100);

    Log::shouldHaveReceived('error')->with('notifications.fanout.page_failed', [
        'notification_id' => (int) $notification->getKey(),
        'after_user_id' => 0,
        'resumed_after_user_id' => $userIds[99],
        'exception' => 'RuntimeException',
    ])->twice();
});

it('ends the fan-out with a log line when the failed page has nobody after it to read', function (Closure $prepare): void {
    Log::spy();
    $notification = fanoutPageNotification();
    $afterUserId = $prepare($notification, $this->admin);

    fanoutPage($notification, $this->admin, $afterUserId)->failed(null);

    Queue::assertNotPushed(FanOutNotificationRecipientsJob::class);
    Log::shouldHaveReceived('error')->with('notifications.fanout.page_failed', [
        'notification_id' => (int) $notification->getKey(),
        'after_user_id' => $afterUserId,
        'resumed_after_user_id' => null,
        'exception' => null,
    ])->once();
})->with([
    'end of the audience' => [fn (Notification $notification, User $actor): int => (int) User::query()->max('id')],
    'notification deleted' => [function (Notification $notification, User $actor): int {
        $notification->delete();

        return 0;
    }],
    'sender deleted' => [function (Notification $notification, User $actor): int {
        $actor->delete();

        return 0;
    }],
]);

it('still logs the failed page when the next one cannot be queued', function (): void {
    Log::spy();
    Exceptions::fake();
    $notification = fanoutPageNotification();
    DB::listen(function (QueryExecuted $query): void {
        if (str_contains($query->sql, 'limit 100')) {
            throw new RuntimeException('audience could not be read');
        }
    });

    fanoutPage($notification, $this->admin, 5)->failed(new RuntimeException('page failed'));

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'audience could not be read');
    Log::shouldHaveReceived('error')->withArgs(fn (string $message, array $context = []): bool => $message === 'notifications.fanout.page_failed'
        && $context['notification_id'] === (int) $notification->getKey()
        && $context['after_user_id'] === 5
        && $context['resumed_after_user_id'] === null)->once();
});

it('keeps staff accounts out of a non-superadmin fan-out audience', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(config('admin.roles.operator'));
    $operator->givePermissionTo(config('admin.permissions.notifications_send'));

    $staff = User::factory()->create();
    $staff->givePermissionTo(config('admin.permissions.admin_access'));
    $regular = User::factory()->create();

    $this->actingAs($operator, 'admin');

    Livewire::test(CreateNotification::class)
        ->fillForm(broadcastFormData())
        ->call('create')
        ->assertHasNoFormErrors();

    $notification = Notification::query()->latest('id')->firstOrFail();

    runFanout($notification, $operator);

    expect(fanoutRecipientCount($notification, $regular))->toBe(1)
        ->and(fanoutRecipientCount($notification, $staff))->toBe(0)
        ->and(fanoutRecipientCount($notification, $this->admin))->toBe(0);
});

it('rejects an unavailable recipient mode instead of widening it to broadcast', function (): void {
    $operator = User::factory()->create();
    $operator->assignRole(config('admin.roles.operator'));
    $operator->givePermissionTo(config('admin.permissions.notifications_send'));

    $regular = User::factory()->create();
    $staff = User::factory()->create();
    $staff->givePermissionTo(config('admin.permissions.admin_access'));

    $this->actingAs($operator, 'admin');

    Livewire::test(CreateNotification::class)
        ->fillForm([
            ...broadcastFormData(),
            'recipient_mode' => 'staff',
        ])
        ->call('create')
        ->assertHasFormErrors(['recipient_mode']);

    expect(Notification::query()->count())->toBe(0)
        ->and(NotificationRecipient::query()->count())->toBe(0)
        ->and($regular->fresh())->not->toBeNull()
        ->and($staff->fresh())->not->toBeNull();
});
