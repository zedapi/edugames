<?php

use App\Filament\Resources\Notifications\NotificationResource;
use App\Filament\Resources\Notifications\Pages\EditNotification;
use App\Models\AdminAuditLog;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Policies\NotificationPolicy;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Queue::fake();

    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel('admin');

    $this->operator = User::factory()->create();
    $this->operator->assignRole(config('admin.roles.admin'));
    $this->superadmin = User::factory()->create();
    $this->superadmin->assignRole(config('admin.roles.superadmin'));
});

function sentNotification(?User $sender): Notification
{
    $notification = Notification::query()->create([
        'sender_type' => $sender instanceof User ? User::class : Notification::SENDER_TYPE_SYSTEM,
        'sender_id' => $sender?->getKey(),
        'type' => 'info',
        'title' => 'Original title',
        'message' => '<p>Original message</p>',
        'link' => '/dashboard',
        'is_broadcast' => true,
        'params' => ['template' => ['key' => 'general'], 'audience' => ['mode' => 'broadcast']],
        'created_at' => now(),
    ]);

    NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => User::factory()->create()->getKey(),
        'created_at' => now(),
    ]);

    return $notification;
}

it('refuses an operator the edit page of a notification someone else sent', function (Closure $sender): void {
    $notification = sentNotification($sender());

    $this->actingAs($this->operator, 'admin');

    $this->get(NotificationResource::getUrl('view', ['record' => $notification]))->assertOk();
    $this->get(NotificationResource::getUrl('edit', ['record' => $notification]))->assertForbidden();

    Livewire::test(EditNotification::class, ['record' => $notification->getKey()])->assertForbidden();

    expect($notification->fresh()->title)->toBe('Original title')
        ->and(AdminAuditLog::query()->where('action', 'notification.updated')->exists())->toBeFalse();
})->with([
    'a superadmin broadcast' => [fn () => test()->superadmin],
    'another operator' => [function () {
        $other = User::factory()->create();
        $other->assignRole(config('admin.roles.admin'));

        return $other;
    }],
    'a system notice' => [fn () => null],
]);

it('refuses a save from an open page after the editor stops being a superadmin', function (): void {
    $notification = sentNotification(null);

    $this->actingAs($this->superadmin, 'admin');

    $page = Livewire::test(EditNotification::class, ['record' => $notification->getKey()])
        ->fillForm(['title' => 'Changed title']);
    $this->superadmin->syncRoles([config('admin.roles.admin')]);

    $page->call('save')->assertForbidden();

    expect($notification->fresh()->title)->toBe('Original title');
});

it('lets the author edit their own notification and records what changed', function (): void {
    $notification = sentNotification($this->operator);

    $this->actingAs($this->operator, 'admin');

    Livewire::test(EditNotification::class, ['record' => $notification->getKey()])
        ->fillForm(['title' => 'Changed title', 'link' => '/profile'])
        ->call('save')
        ->assertHasNoFormErrors();

    $audit = AdminAuditLog::query()->where('action', 'notification.updated')->sole();

    expect($notification->fresh()->title)->toBe('Changed title')
        ->and($audit->actor_user_id)->toBe($this->operator->getKey())
        ->and($audit->target_user_id)->toBeNull()
        ->and($audit->before)->toBe(['title' => 'Original title', 'link' => '/dashboard'])
        ->and($audit->after)->toBe(['title' => 'Changed title', 'link' => '/profile'])
        ->and($audit->context)->toBe(['notification_id' => $notification->getKey(), 'sender_id' => $this->operator->getKey()]);
});

it('records the type, template and message when they change', function (): void {
    $notification = sentNotification($this->operator);

    $this->actingAs($this->operator, 'admin');

    Livewire::test(EditNotification::class, ['record' => $notification->getKey()])
        ->fillForm(['template_key' => 'billing', 'type' => 'success', 'message' => '<p>Changed message</p>'])
        ->call('save')
        ->assertHasNoFormErrors();

    $audit = AdminAuditLog::query()->where('action', 'notification.updated')->sole();

    expect($audit->before)->toBe(['template' => 'general', 'type' => 'info', 'message' => '<p>Original message</p>'])
        ->and($audit->after)->toBe(['template' => 'billing', 'type' => 'success', 'message' => '<p>Changed message</p>']);
});

it('lets a superadmin edit any notification', function (Closure $sender): void {
    $notification = sentNotification($sender());

    $this->actingAs($this->superadmin, 'admin');

    Livewire::test(EditNotification::class, ['record' => $notification->getKey()])
        ->fillForm(['link' => '/profile'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect((new NotificationPolicy)->update($this->superadmin, $notification))->toBeTrue()
        ->and($notification->fresh()->link)->toBe('/profile')
        ->and(AdminAuditLog::query()->where('action', 'notification.updated')->sole()->actor_user_id)
        ->toBe($this->superadmin->getKey());
})->with([
    'an operator notification' => [fn () => test()->operator],
    'a system notice' => [fn () => null],
]);

it('writes no audit row for a save that changes nothing', function (): void {
    $notification = sentNotification($this->operator);

    $this->actingAs($this->operator, 'admin');

    Livewire::test(EditNotification::class, ['record' => $notification->getKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(AdminAuditLog::query()->where('action', 'notification.updated')->exists())->toBeFalse();
});
