<?php

use App\Enums\EmailNotificationCategory;
use App\Events\UserNotificationsUpdated;
use App\Jobs\FanOutNotificationRecipientsJob;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Services\Notifications\BrowserPushDeliveryService;
use App\Services\Notifications\EmailNotificationDeliveryService;
use App\Services\Notifications\TelegramNotificationDeliveryService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Event::fake([UserNotificationsUpdated::class]);

    config()->set('queue.default', 'sync');
    config()->set('edugames.notifications.email.broadcast_enabled', true);
    config()->set('edugames.notifications.email.broadcast_frozen', false);
    config()->set('mail.return_path.address', 'bounce@edugames.test');
    config()->set('edugames.notifications.email.webhook_secret', 'fanout-retry-secret');

    $this->seed(RolesAndPermissionsSeeder::class);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(config('admin.roles.superadmin'));

    User::factory()->count(3)->create();
    User::query()->update(['email_verified_at' => now(), 'is_ban' => false]);

    $this->notification = Notification::query()->create([
        'sender_type' => Notification::SENDER_TYPE_SYSTEM,
        'type' => 'info',
        'title' => 'Fan-out retry',
        'message' => 'Fan-out retry body',
        'params' => ['delivery' => ['email' => true, 'email_category' => EmailNotificationCategory::Updates->value]],
        'created_at' => now(),
    ]);

    $this->delivered = ['push' => [], 'telegram' => [], 'email' => []];

    foreach ([
        'push' => BrowserPushDeliveryService::class,
        'telegram' => TelegramNotificationDeliveryService::class,
        'email' => EmailNotificationDeliveryService::class,
    ] as $channel => $service) {
        $this->mock($service, function ($mock) use ($channel): void {
            $mock->shouldReceive('sendForRecipientId')->andReturnUsing(function (int $recipientId) use ($channel): void {
                $this->delivered[$channel][] = $recipientId;
            });
        });
    }
});

function runRetryFanout(Notification $notification, User $actor): void
{
    (new FanOutNotificationRecipientsJob((int) $notification->getKey(), 'broadcast', null, (int) $actor->getKey()))->handle();
}

function fanoutRecipientIds(Notification $notification): array
{
    return NotificationRecipient::query()
        ->where('notification_id', $notification->getKey())
        ->orderBy('id')
        ->pluck('id')
        ->map(fn (mixed $id): int => (int) $id)
        ->all();
}

it('delivers every channel to a chunk whose first run died after the recipient insert', function (): void {
    $killed = false;

    DB::listen(function (QueryExecuted $query) use (&$killed): void {
        if (! $killed && str_starts_with(strtolower($query->sql), 'insert into "notification_recipients"')) {
            $killed = true;

            throw new RuntimeException('worker killed after the recipient insert');
        }
    });

    expect(fn () => runRetryFanout($this->notification, $this->admin))
        ->toThrow(RuntimeException::class, 'worker killed after the recipient insert');

    runRetryFanout($this->notification, $this->admin);

    $recipientIds = fanoutRecipientIds($this->notification);

    expect($recipientIds)->toHaveCount(User::query()->count())
        ->and($this->delivered['push'])->toEqualCanonicalizing($recipientIds)
        ->and($this->delivered['telegram'])->toEqualCanonicalizing($recipientIds)
        ->and($this->delivered['email'])->toEqualCanonicalizing($recipientIds);
});

it('does not dispatch a completed chunk a second time when the fan-out job is retried', function (): void {
    runRetryFanout($this->notification, $this->admin);
    runRetryFanout($this->notification, $this->admin);

    $recipientIds = fanoutRecipientIds($this->notification);

    expect($recipientIds)->toHaveCount(User::query()->count())
        ->and($this->delivered['push'])->toEqualCanonicalizing($recipientIds)
        ->and($this->delivered['telegram'])->toEqualCanonicalizing($recipientIds)
        ->and($this->delivered['email'])->toEqualCanonicalizing($recipientIds);
});
