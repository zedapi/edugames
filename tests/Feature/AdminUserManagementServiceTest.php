<?php

use App\Mail\Auth\AdminAccountStateChangedMail;
use App\Mail\Auth\AdminPasswordChangedMail;
use App\Models\AdminAuditLog;
use App\Models\User;
use App\Models\UserDevice;
use App\Notifications\Auth\AdminPasswordResetLinkNotification;
use App\Services\Auth\AdminUserManagementService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Mailer\Exception\TransportException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    config()->set('session.driver', 'database');
    config()->set('session.table', 'sessions');
});

function seedUserSessions(User $user): void
{
    $sessionId = 'admin-user-security-session-'.$user->getKey();
    $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/135.0 Safari/537.36';

    DB::table('sessions')->insert([
        'id' => $sessionId,
        'user_id' => $user->getKey(),
        'ip_address' => '10.10.10.10',
        'user_agent' => $userAgent,
        'payload' => 'test-payload',
        'last_activity' => now()->subMinutes(5)->timestamp,
    ]);

    UserDevice::query()->create([
        'user_id' => $user->getKey(),
        'session_id' => $sessionId,
        'device_name' => 'Chrome 135.0 on Windows',
        'user_agent_hash' => hash('sha256', $userAgent),
        'ip_hash' => hash('sha256', '10.10.10.10'),
        'last_used_at' => now()->subMinutes(5),
    ]);
}

it('records an audit log when an admin changes a user password', function (): void {
    Mail::fake();

    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();

    app(AdminUserManagementService::class)->changePassword($admin, $target, 'NewPass123');

    expect(Hash::check('NewPass123', $target->fresh()->password))->toBeTrue()
        ->and(AdminAuditLog::query()->where('action', 'user.password_changed')->count())->toBe(1);
});

it('revokes all active sessions when an admin changes a user password', function (): void {
    Mail::fake();

    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();
    seedUserSessions($target);

    app(AdminUserManagementService::class)->changePassword($admin, $target, 'NewPass123');

    expect(DB::table('sessions')->where('user_id', $target->getKey())->count())->toBe(0)
        ->and(UserDevice::query()->where('user_id', $target->getKey())->whereNull('revoked_at')->count())->toBe(0);
});

it('emails the affected user when an admin changes the password', function (): void {
    Mail::fake();

    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();

    app(AdminUserManagementService::class)->changePassword($admin, $target, 'NewPass123');

    Mail::assertSent(AdminPasswordChangedMail::class, fn (AdminPasswordChangedMail $mail): bool => $mail->hasTo($target->email));
});

it('emails the affected user in their locale when an admin changes account state', function (): void {
    Mail::fake();

    $admin = User::factory()->create(['name' => 'Dilnoza Karimova']);
    $admin->assignRole(config('admin.roles.superadmin'));
    $target = User::factory()->create(['locale' => 'ru', 'is_verified' => false]);

    app(AdminUserManagementService::class)->setVerifyState($admin, $target, true);

    Mail::assertQueued(AdminAccountStateChangedMail::class, function (AdminAccountStateChangedMail $mail) use ($target): bool {
        return $mail->hasTo($target->email)
            && $mail->target->is($target)
            && $mail->messageKey === 'notifications.account.verified_message'
            && $mail->envelope()->subject === __('notifications.account.verified_title', [], 'ru');
    });
});

it('sends the admin reset link synchronously and records an audit log', function (): void {
    Notification::fake();

    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();

    $result = app(AdminUserManagementService::class)->requestPasswordReset($admin, $target);

    expect($result)->toBeTrue()
        ->and(new AdminPasswordResetLinkNotification('token'))->not->toBeInstanceOf(ShouldQueue::class)
        ->and(AdminAuditLog::query()->where('action', 'user.password_reset_requested')->count())->toBe(1);

    Notification::assertSentTo($target, AdminPasswordResetLinkNotification::class);
});

it('reports a mail failure instead of a false success when the reset link cannot be sent', function (): void {
    Mail::shouldReceive('mailer')->andThrow(new TransportException('connection refused'));

    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();

    try {
        app(AdminUserManagementService::class)->requestPasswordReset($admin, $target);
        $this->fail('Expected ValidationException was not thrown.');
    } catch (ValidationException $exception) {
        expect($exception->errors()['email'][0])->toBe(__('auth.messages.mail_send_failed'));
    }

    expect(AdminAuditLog::query()->where('action', 'user.password_reset_requested')->count())->toBe(0);
});

it('does not allow direct password or account-state editing through the reusable user form', function (): void {
    $formSource = file_get_contents(app_path('Filament/Resources/Users/Schemas/UserForm.php'));
    $editPageSource = file_get_contents(app_path('Filament/Resources/Users/Pages/EditUser.php'));

    expect($formSource)->toContain("TextInput::make('password')")
        ->toContain("->visible(fn (string \$operation): bool => \$operation === 'create')")
        ->not->toContain("Toggle::make('is_ban')")
        ->not->toContain("Toggle::make('is_verified')")
        ->not->toContain("DateTimePicker::make('email_verified_at')")
        ->and($editPageSource)->toContain("unset(\$data['password']);");
});

/**
 * The :actor placeholder must render the acting admin's name and nothing else.
 * An admin's email address has no value to the recipient, and notifications
 * persist their params indefinitely.
 */
it('names the acting admin in the notification and never leaks their email', function (): void {
    $actor = User::factory()->create(['name' => 'Dilnoza Karimova', 'email' => 'staff-secret@edugames.uz']);
    $actor->assignRole(config('admin.roles.superadmin'));

    $target = User::factory()->create();

    app(AdminUserManagementService::class)->changePassword($actor, $target, 'N3w-Passw0rd!');

    $notification = \App\Models\Notification::query()->latest('id')->firstOrFail();

    expect($notification->params['actor'])->toBe('Dilnoza Karimova')
        ->and($notification->message)->toContain('Dilnoza Karimova')
        ->and($notification->message)->not->toContain('staff-secret@edugames.uz')
        ->and(json_encode($notification->params))->not->toContain('staff-secret@edugames.uz');
});

/**
 * NotificationService re-renders from message_key + params on read, so params
 * outranks the stored message column. A placeholder left unresolved in params
 * renders as an empty string and produces a sentence with no subject.
 */
it('resolves :actor in params, not only in the stored message', function (): void {
    $actor = User::factory()->create(['name' => 'Dilnoza Karimova']);
    $actor->assignRole(config('admin.roles.superadmin'));

    $target = User::factory()->create();

    app(AdminUserManagementService::class)->changePassword($actor, $target, 'N3w-Passw0rd!');

    $notification = \App\Models\Notification::query()->latest('id')->firstOrFail();

    $rerendered = __($notification->message_key, $notification->params, $target->preferredLocale());

    expect($rerendered)->toContain('Dilnoza Karimova')
        ->and($rerendered)->not->toContain(':actor')
        ->and($rerendered)->toBe($notification->message);
});

it('names the admin in every locale rather than only in Uzbek', function (): void {
    foreach (['uz', 'en', 'ru', 'de', 'es'] as $locale) {
        $rendered = __('notifications.account.password_changed_message', ['actor' => 'Dilnoza Karimova'], $locale);

        expect($rendered)->toContain('Dilnoza Karimova')
            ->and($rendered)->not->toContain(':actor');
    }
});

/**
 * ARCH-15 (`reports/full-audit/2026-09-28-audit.md`, owner ruling 2026-09-28): the verified badge
 * is not the e-mail proof. Taking the badge away leaves `email_verified_at` alone, so the next
 * Google link does not treat an established account as an unproven pre-hijack row.
 */
it('keeps the e-mail verification when an admin takes the verified badge away', function (): void {
    Mail::fake();

    $admin = User::factory()->admin()->create();
    $verifiedAt = now()->subMonth()->startOfSecond();
    $target = User::factory()->create(['is_verified' => true, 'email_verified_at' => $verifiedAt]);

    app(AdminUserManagementService::class)->setVerifyState($admin, $target, false);

    $target->refresh();

    expect($target->is_verified)->toBeFalse()
        ->and($target->email_verified_at?->equalTo($verifiedAt))->toBeTrue();
});
