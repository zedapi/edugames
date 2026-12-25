<?php

use App\Filament\Pages\Auth\AdminRequestPasswordReset;
use App\Models\User;
use App\Notifications\Auth\AdminPanelPasswordResetNotification;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Notifications\Notification as FilamentNotification;
use Filament\Notifications\NotificationMailbox;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function panelAdmin(): User
{
    $user = User::factory()->create();
    $user->forceFill([
        'email_verified_at' => now(),
        'is_verified' => true,
        'is_ban' => false,
    ])->save();
    $user->givePermissionTo(config('admin.permissions.admin_access'));

    return $user->fresh();
}

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
});

/**
 * Filament's own reset notification implements ShouldQueue. With no worker
 * running the panel reported success while the link was never delivered.
 */
it('sends the panel reset link after the response, not through the queue', function (): void {
    Notification::fake();
    $admin = panelAdmin();
    $sentBeforeResponse = null;
    Event::listen(RequestHandled::class, function () use ($admin, &$sentBeforeResponse): void {
        $sentBeforeResponse = Notification::sent($admin, AdminPanelPasswordResetNotification::class)->count();
    });

    Livewire::test(AdminRequestPasswordReset::class)
        ->fillForm(['email' => $admin->email])
        ->call('request')
        ->assertHasNoFormErrors();

    expect($sentBeforeResponse)->toBe(0);
    Notification::assertSentToTimes($admin, AdminPanelPasswordResetNotification::class, 1);

    expect(is_subclass_of(AdminPanelPasswordResetNotification::class, ShouldQueue::class))->toBeFalse();
});

it('sends no panel reset link to an account without panel access', function (): void {
    Notification::fake();
    $outsider = User::factory()->create();
    $outsider->forceFill(['email_verified_at' => now()])->save();

    Livewire::test(AdminRequestPasswordReset::class)
        ->fillForm(['email' => $outsider->email])
        ->call('request');

    Notification::assertNothingSentTo($outsider);
});

it('creates a reset token for a panel account only', function (): void {
    Notification::fake();
    $admin = panelAdmin();
    $outsider = User::factory()->create();

    foreach ([$outsider->email, $admin->email] as $email) {
        Livewire::test(AdminRequestPasswordReset::class)
            ->fillForm(['email' => $email])
            ->call('request');
    }

    expect(DB::table('password_reset_tokens')->pluck('email')->all())->toBe([$admin->email]);
});

it('touches no account while it answers', function (): void {
    Notification::fake();
    $admin = panelAdmin();
    $answered = false;
    $lookups = [];
    Event::listen(RequestHandled::class, function () use (&$answered): void {
        $answered = true;
    });

    $page = Livewire::test(AdminRequestPasswordReset::class)->fillForm(['email' => $admin->email]);
    $answered = false;
    DB::listen(function (QueryExecuted $query) use (&$answered, &$lookups): void {
        if (preg_match('/"(users|password_reset_tokens|model_has_permissions)"/', $query->sql) === 1) {
            $lookups[] = $answered;
        }
    });
    $page->call('request');

    expect($lookups)->not->toBeEmpty()
        ->and($lookups)->not->toContain(false);
});

it('reports a mail failure to the log and answers as usual', function (): void {
    Exceptions::fake();
    Log::spy();
    $admin = panelAdmin();
    Notification::shouldReceive('send')->andThrow(new RuntimeException('transport down'));

    Livewire::test(AdminRequestPasswordReset::class)
        ->fillForm(['email' => $admin->email])
        ->call('request');

    $mailbox = app(NotificationMailbox::class);
    $mailbox->flush();
    $last = collect($mailbox->tryPull() ?? [])->last();

    expect(FilamentNotification::fromArray($last)->getTitle())->toBe(__(Password::RESET_LINK_SENT));
    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'transport down');
    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => $message === 'admin.password_reset.send_failed'
            && $context === ['exception' => RuntimeException::class])
        ->once();
});

/**
 * Filament's reset writes only the hash and a new remember token. Without the
 * listener a panel reset left password_changed_at null — which the profile
 * reads as "this account never set a password" — and left every stolen session
 * alive.
 */
it('stamps password_changed_at and revokes sessions after a panel reset', function (): void {
    $admin = panelAdmin();
    $admin->forceFill(['password_changed_at' => null])->save();

    $device = $admin->devices()->create([
        'session_id' => 'sess-'.$admin->getKey(),
        'ip_hash' => hash('sha256', '127.0.0.1'),
        'user_agent_hash' => hash('sha256', 'phpunit'),
        'signed_in_at' => now(),
        'last_used_at' => now(),
    ]);

    $token = Password::broker(config('auth.defaults.passwords'))->createToken($admin);

    $status = Password::broker(config('auth.defaults.passwords'))->reset(
        ['email' => $admin->email, 'token' => $token, 'password' => 'NewPassw0rd!2026'],
        function (User $user) {
            $user->forceFill(['password' => Hash::make('NewPassw0rd!2026')])->save();
            event(new Illuminate\Auth\Events\PasswordReset($user));
        },
    );

    expect($status)->toBe(Password::PASSWORD_RESET)
        ->and($admin->fresh()->password_changed_at)->not->toBeNull()
        ->and($device->fresh()?->revoked_at)->not->toBeNull();
});

/**
 * The panel reset form is unauthenticated. Filament's INVALID_USER answer named
 * which addresses do and do not hold panel access.
 */
it('answers a panel admin and a non-admin address identically', function (): void {
    Notification::fake();
    $admin = panelAdmin();
    $outsider = User::factory()->create();

    // Two requests only: Filament rate-limits this page to two per minute, and
    // an admin against a non-admin is the pair that would leak panel access.
    $titles = collect([$admin->email, $outsider->email])
        ->map(function (string $email): string {
            Livewire::test(AdminRequestPasswordReset::class)
                ->fillForm(['email' => $email])
                ->call('request');

            // Read straight from the mailbox: since Filament v5.12 the notifications
            // component only pulls on a document GET that is not a Livewire request, so
            // mounting it here returns nothing. Each pull drains what this request queued,
            // so the answer to it is the last entry.
            $mailbox = app(NotificationMailbox::class);
            $mailbox->flush();
            $last = collect($mailbox->tryPull() ?? [])->last();

            return is_array($last) ? (string) FilamentNotification::fromArray($last)->getTitle() : '';
        });

    expect($titles->first())->toBe(__(Password::RESET_LINK_SENT))
        ->and($titles->unique())->toHaveCount(1);
});
