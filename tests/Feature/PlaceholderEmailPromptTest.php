<?php

use App\Models\NotificationRecipient;
use App\Models\User;
use App\Services\Auth\AuthCodeService;
use App\Services\Auth\PlaceholderEmailReminderService;
use App\Services\Profile\ProfileSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;

uses(RefreshDatabase::class);

beforeEach(fn () => publishLegalArchive());

function placeholderEmailUser(array $attributes = []): User
{
    $user = User::factory()->create($attributes + [
        'username' => 'legacyteacher',
        'password' => Hash::make('legacy-password'),
        'email_verified_at' => now()->subMonths(10),
    ]);

    $user->forceFill(['email' => 'imported-user-'.$user->getKey().'@users.edugames.invalid'])->save();

    return $user->fresh();
}

function placeholderReminderCount(User $user): int
{
    return NotificationRecipient::query()
        ->where('user_id', $user->getKey())
        ->whereHas('notification', fn ($query) => $query->where('message_key', PlaceholderEmailReminderService::MESSAGE_KEY))
        ->count();
}

it('reminds an imported account without an email exactly once across logins', function (): void {
    $user = placeholderEmailUser();

    foreach ([1, 2] as $attempt) {
        $this->post('/uz/login', ['username' => 'legacyteacher', 'password' => 'legacy-password'])
            ->assertRedirect();
        $this->assertAuthenticatedAs($user);
        $this->post('/uz/logout');
    }

    expect(placeholderReminderCount($user))->toBe(1);

    $recipient = NotificationRecipient::query()->with('notification')->where('user_id', $user->getKey())
        ->whereHas('notification', fn ($query) => $query->where('message_key', PlaceholderEmailReminderService::MESSAGE_KEY))
        ->firstOrFail();

    expect($recipient->notification->type)->toBe('warning')
        ->and($recipient->notification->link)->toEndWith('/profile#email-change');
});

it('does not remind an account with a real email', function (): void {
    $user = User::factory()->create([
        'email' => 'teacher@example.com',
        'username' => 'realteacher',
        'password' => Hash::make('real-password'),
    ]);

    $this->post('/uz/login', ['username' => 'realteacher', 'password' => 'real-password'])->assertRedirect();

    $this->assertAuthenticatedAs($user);
    expect(placeholderReminderCount($user))->toBe(0);
});

it('shows the add-email banner to an imported account outside the profile page', function (): void {
    $user = placeholderEmailUser();

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertSee(__('common.placeholder_email.title', [], 'uz'))
        ->assertSee('/uz/profile#email-change', false);
});

it('keeps the add-email banner away from accounts with a real email', function (): void {
    $user = User::factory()->create(['email' => 'teacher@example.com']);

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertDontSee(__('common.placeholder_email.title', [], 'uz'));
});

it('lets an imported account replace its placeholder email without the change cooldown', function (): void {
    $settings = app(ProfileSettingsService::class);

    $imported = placeholderEmailUser(['email_verified_at' => now()]);
    $regular = User::factory()->create(['email' => 'teacher@example.com', 'email_verified_at' => now()]);

    $otherInvalid = User::factory()->create(['email' => 'someone@other.invalid', 'email_verified_at' => now()]);

    expect($settings->emailChangeRemainingDays($imported))->toBe(0)
        ->and($settings->emailChangeRemainingDays($regular))->toBe(ProfileSettingsService::EMAIL_CHANGE_INTERVAL_DAYS)
        ->and($settings->emailChangeRemainingDays($otherInvalid))->toBe(ProfileSettingsService::EMAIL_CHANGE_INTERVAL_DAYS);
});

it('never hands mail for a reserved .invalid address to the transport', function (): void {
    config()->set('mail.default', 'array');

    Mail::raw('body', fn ($message) => $message->to('imported-user-7@users.edugames.invalid')->subject('Sign-in'));
    Mail::raw('body', fn ($message) => $message->to('teacher@example.com')->subject('Sign-in'));

    $sent = Mail::mailer('array')->getSymfonyTransport()->messages();

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getOriginalMessage()->getTo()[0]->getAddress())->toBe('teacher@example.com');
});

it('still delivers a message when only some recipients are reserved .invalid addresses', function (): void {
    config()->set('mail.default', 'array');

    Mail::raw('body', fn ($message) => $message->to('imported-user-7@users.edugames.invalid')->bcc('teacher@example.com')->subject('Mixed'));

    expect(Mail::mailer('array')->getSymfonyTransport()->messages())->toHaveCount(1);
});

it('hides the placeholder address and the banner on the profile page', function (): void {
    $user = placeholderEmailUser();

    $this->actingAs($user)
        ->get('/uz/profile')
        ->assertOk()
        ->assertDontSee('users.edugames.invalid')
        ->assertDontSee(__('common.placeholder_email.title', [], 'uz'))
        ->assertSee('id="email-change"', false);
});

it('dismisses the reminder once a real email replaces the placeholder', function (): void {
    $user = placeholderEmailUser();
    app(PlaceholderEmailReminderService::class)->remindOnce($user);

    $this->mock(AuthCodeService::class, function ($mock) {
        $mock->shouldReceive('consume')->once()->andReturnTrue();
        $mock->shouldReceive('voidRecovery');
    });

    actingAsRecently($this, $user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->withSession([
            'profile.email_change' => [
                'email' => 'teacher@example.com',
                'expires_at' => now()->addMinutes(15)->timestamp,
            ],
        ])
        ->postJson('/api/v1/me/profile/email-change/verify', ['code' => '123456'])
        ->assertOk();

    expect($user->fresh()->email)->toBe('teacher@example.com')
        ->and(NotificationRecipient::query()->where('user_id', $user->getKey())->where('is_delete', false)
            ->whereHas('notification', fn ($query) => $query->where('message_key', PlaceholderEmailReminderService::MESSAGE_KEY))
            ->exists())->toBeFalse();
});
