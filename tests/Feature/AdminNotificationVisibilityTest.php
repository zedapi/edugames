<?php

use App\Filament\Resources\Notifications\NotificationResource;
use App\Filament\Resources\Notifications\Pages\ListNotifications;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function notificationForRecipient(User $recipient, string $title): Notification
{
    $notification = Notification::query()->create([
        'sender_type' => Notification::SENDER_TYPE_SYSTEM,
        'type' => 'warning',
        'title' => $title,
        'message' => $title,
        'message_key' => 'notifications.security.password_changed_message',
        'created_at' => now(),
    ]);

    NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $recipient->getKey(),
        'created_at' => now(),
    ]);

    return $notification;
}

beforeEach(function (): void {
    Queue::fake();

    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel('admin');

    $this->staffTarget = User::factory()->create();
    $this->staffTarget->assignRole(config('admin.roles.admin'));

    $this->customerTarget = User::factory()->create();

    $this->staffNotification = notificationForRecipient($this->staffTarget, 'Staff password changed');
    $this->customerNotification = notificationForRecipient($this->customerTarget, 'Customer password changed');
});

it('hides staff-targeted notifications from a non-superadmin with notifications.send', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole(config('admin.roles.admin'));

    $this->actingAs($actor, 'admin');

    expect($actor->isSuperAdmin())->toBeFalse()
        ->and($actor->hasAdminPermission(config('admin.permissions.notifications_send')))->toBeTrue()
        ->and(NotificationResource::getEloquentQuery()->pluck('id')->all())
        ->not->toContain($this->staffNotification->getKey());

    Livewire::test(ListNotifications::class)
        ->assertCanSeeTableRecords([$this->customerNotification])
        ->assertCanNotSeeTableRecords([$this->staffNotification]);

    $this->get(NotificationResource::getUrl('view', ['record' => $this->staffNotification]))
        ->assertNotFound();
});

it('keeps a notification without recipients editable by a non-superadmin author', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole(config('admin.roles.admin'));

    $this->actingAs($actor, 'admin');

    $orphan = Notification::query()->create([
        'sender_type' => User::class,
        'sender_id' => $actor->getKey(),
        'type' => 'info',
        'title' => 'Audience matched nobody',
        'message' => 'Audience matched nobody',
        'created_at' => now(),
    ]);

    Livewire::test(ListNotifications::class)
        ->assertCanSeeTableRecords([$orphan])
        ->assertCanNotSeeTableRecords([$this->staffNotification]);

    $this->get(NotificationResource::getUrl('edit', ['record' => $orphan]))->assertOk();
});

it('excludes staff recipients from the counts a non-superadmin sees', function (): void {
    $actor = User::factory()->create();
    $actor->assignRole(config('admin.roles.admin'));

    $this->actingAs($actor, 'admin');

    $mixed = notificationForRecipient($this->customerTarget, 'Mixed audience');
    NotificationRecipient::query()->create([
        'notification_id' => $mixed->getKey(),
        'user_id' => $this->staffTarget->getKey(),
        'created_at' => now(),
    ]);

    $visible = NotificationResource::getEloquentQuery()->whereKey($mixed->getKey())->firstOrFail();

    expect(NotificationResource::activeRecipientsCount($visible))->toBe(1);
});

it('keeps staff-targeted notifications visible to a superadmin', function (): void {
    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($superadmin, 'admin');

    Livewire::test(ListNotifications::class)
        ->assertCanSeeTableRecords([$this->customerNotification, $this->staffNotification]);
});
