<?php

use App\Enums\MailSendResult;
use App\Models\AuthVerificationCode;
use App\Models\User;
use App\Services\Auth\AuthCodeMailService;
use App\Services\Auth\AuthCodeService;
use App\Support\EmailTypoSuggester;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    publishLegalArchive();
    $this->sentCodes = [];
    $this->mailWorks = true;

    $this->mock(AuthCodeMailService::class)
        ->shouldReceive('sendTo')
        ->andReturnUsing(function (string $email, string $name, string $purpose, string $code): MailSendResult {
            if (! $this->mailWorks) {
                return MailSendResult::Failed;
            }

            $this->sentCodes[$email] = $code;

            return MailSendResult::Sent;
        });
});

function recoveryRegistrationPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Recovery Teacher',
        'username' => 'recovery_teacher',
        'email' => 'recovery@example.com',
        'password' => 'secret123',
        'password2' => 'secret123',
    ], $overrides);
}

it('suggests the common provider a typed domain is one or two edits away from', function (string $email, ?string $expected): void {
    expect(EmailTypoSuggester::suggest($email))->toBe($expected);
})->with([
    ['ali@gamil.com', 'ali@gmail.com'],
    ['ali@gmail.gom', 'ali@gmail.com'],
    ['ali@icloud.uz', 'ali@icloud.com'],
    ['ali@hotmial.com', 'ali@hotmail.com'],
    ['ali@edugames.uz', null],
    ['ali@gmail.com', null],
    ['ali@outlook.de', null],
    ['ali@mail.com', null],
    ['ali@email.com', null],
    ['ali@ymail.com', null],
    ['ali@mail.de', null],
    ['ali@yandex.uz', null],
    ['ali@inbox.lv', null],
    ['ali@outlok.com', 'ali@outlook.com'],
]);

it('warns once about a likely typo and accepts the same address on the second submit', function (): void {
    $payload = recoveryRegistrationPayload(['email' => 'recovery@mial.ru']);

    $this->from('/uz/register')->post('/uz/register', $payload)
        ->assertRedirect('/uz/register')
        ->assertSessionHasErrors(['email' => __('auth.validation.email_typo', ['suggestion' => 'recovery@mail.ru'])]);

    expect(User::query()->where('email', 'recovery@mial.ru')->exists())->toBeFalse();

    $this->from('/uz/register')->post('/uz/register', $payload)
        ->assertRedirect('/uz/register/verify');

    expect(User::query()->where('email', 'recovery@mial.ru')->exists())->toBeTrue();
});

it('keeps the account when the first code cannot be sent and lands on the verify page', function (): void {
    $this->mailWorks = false;

    $this->from('/uz/register')->post('/uz/register', recoveryRegistrationPayload())
        ->assertRedirect('/uz/register/verify')
        ->assertSessionHasErrors(['code' => __('auth.messages.verification_send_failed')]);

    $user = User::query()->where('email', 'recovery@example.com')->sole();

    expect($user->email_verified_at)->toBeNull()
        ->and($user->consents()->count())->toBeGreaterThan(0)
        ->and($user->subscriptions()->count())->toBeGreaterThan(0)
        ->and(session('auth.pending_verification_user_id'))->toBe($user->getKey());
});

it('moves the code to a corrected address without touching the account until it is proven', function (): void {
    $this->post('/uz/register', recoveryRegistrationPayload(['email' => 'recovery@example.org']))->assertRedirect('/uz/register/verify');
    $user = User::query()->where('email', 'recovery@example.org')->sole();
    $oldCode = $this->sentCodes['recovery@example.org'];

    $this->travel(2)->minutes();
    $this->mailWorks = false;
    $this->from('/uz/register/verify')->post('/uz/register/verify/email', ['email' => 'fixed@example.com'])
        ->assertSessionHasErrors(['email' => __('auth.messages.mail_send_failed')]);

    expect($user->fresh()->email)->toBe('recovery@example.org')
        ->and(session('auth.pending_email_candidate'))->toBeNull();

    $this->mailWorks = true;
    $this->from('/uz/register/verify')->post('/uz/register/verify/email', ['email' => 'fixed@example.com'])
        ->assertSessionHasNoErrors();

    expect($user->fresh()->email)->toBe('recovery@example.org');

    $this->from('/uz/register/verify')->post('/uz/register/verify', ['code' => $oldCode])
        ->assertSessionHasErrors(['code']);

    $this->post('/uz/register/verify', ['code' => $this->sentCodes['fixed@example.com']])
        ->assertRedirect();

    $fresh = $user->fresh();

    expect($fresh->email)->toBe('fixed@example.com')
        ->and($fresh->email_verified_at)->not->toBeNull();
    $this->assertAuthenticatedAs($fresh);
});

it('still verifies the original address while no corrected one was delivered', function (): void {
    $this->post('/uz/register', recoveryRegistrationPayload())->assertRedirect('/uz/register/verify');
    $user = User::query()->where('email', 'recovery@example.com')->sole();

    $this->travel(2)->minutes();
    $this->mailWorks = false;
    $this->post('/uz/register/verify/email', ['email' => 'other@example.com'])
        ->assertSessionHasErrors(['email' => __('auth.messages.mail_send_failed')]);

    $this->post('/uz/register/verify', ['code' => $this->sentCodes['recovery@example.com']])->assertRedirect();

    expect($user->fresh()->email)->toBe('recovery@example.com')
        ->and($user->fresh()->email_verified_at)->not->toBeNull();
});

it('resends to the corrected address once one is pending', function (): void {
    $this->post('/uz/register', recoveryRegistrationPayload())->assertRedirect('/uz/register/verify');
    $this->travel(2)->minutes();
    $this->post('/uz/register/verify/email', ['email' => 'fixed@example.com'])->assertSessionHasNoErrors();
    unset($this->sentCodes['fixed@example.com']);

    $this->travel(5)->minutes();
    $this->post('/uz/register/verify/resend')->assertSessionHasNoErrors();

    expect($this->sentCodes)->toHaveKey('fixed@example.com');
});

it('refuses a corrected address another account took before the code was entered', function (): void {
    $this->post('/uz/register', recoveryRegistrationPayload())->assertRedirect('/uz/register/verify');
    $user = User::query()->where('email', 'recovery@example.com')->sole();
    $this->travel(2)->minutes();
    $this->post('/uz/register/verify/email', ['email' => 'taken@example.com'])->assertSessionHasNoErrors();

    User::factory()->create(['email' => 'taken@example.com', 'username' => 'someone_else']);

    $this->from('/uz/register/verify')->post('/uz/register/verify', ['code' => $this->sentCodes['taken@example.com']])
        ->assertSessionHasErrors(['email' => __('auth.validation.email_taken_at_verify')]);

    expect($user->fresh()->email)->toBe('recovery@example.com')
        ->and($user->fresh()->email_verified_at)->toBeNull();
    $this->assertGuest();
});

it('answers a duplicate sign-up e-mail with the same sign-in prompt for verified and unverified rows', function (bool $verified): void {
    User::factory()->create([
        'email' => 'exists@example.com',
        'username' => 'exists_user',
        'email_verified_at' => $verified ? now() : null,
    ]);

    $this->from('/uz/register')->post('/uz/register', recoveryRegistrationPayload(['email' => 'exists@example.com']))
        ->assertSessionHasErrors(['email' => __('auth.validation.email_registered')]);
})->with(['verified' => true, 'unverified' => false]);

it('resumes an unverified account on sign-in with the right password', function (): void {
    User::factory()->unverified()->create([
        'email' => 'resume@example.com',
        'username' => 'resume_user',
        'password' => Hash::make('secret123'),
    ]);

    $this->post('/uz/login', ['username' => 'resume_user', 'password' => 'secret123'])
        ->assertRedirect('/uz/register/verify');

    expect(AuthVerificationCode::query()->where('email', 'resume@example.com')
        ->where('purpose', AuthCodeService::PURPOSE_EMAIL_VERIFICATION)->exists())->toBeTrue();
});

it('skips the server typo warning when the browser already offered the same suggestion', function (): void {
    $payload = recoveryRegistrationPayload(['email' => 'recovery@mial.ru', 'email_suggestion_shown' => 'recovery@mial.ru']);

    $this->from('/uz/register')->post('/uz/register', $payload)->assertRedirect('/uz/register/verify');

    expect(User::query()->where('email', 'recovery@mial.ru')->exists())->toBeTrue();
});

it('sends the resume code to the stored address and clears a stale corrected one on sign-in', function (): void {
    $this->post('/uz/register', recoveryRegistrationPayload())->assertRedirect('/uz/register/verify');
    $this->travel(2)->minutes();
    $this->post('/uz/register/verify/email', ['email' => 'fixed@example.com'])->assertSessionHasNoErrors();

    $this->travel(5)->minutes();
    unset($this->sentCodes['recovery@example.com']);
    $this->post('/uz/login', ['username' => 'recovery_teacher', 'password' => 'secret123'])
        ->assertRedirect('/uz/register/verify');

    expect(session('auth.pending_email_candidate'))->toBeNull()
        ->and($this->sentCodes)->toHaveKey('recovery@example.com');

    $this->post('/uz/register/verify', ['code' => $this->sentCodes['recovery@example.com']])->assertRedirect();

    expect(User::query()->where('email', 'recovery@example.com')->whereNotNull('email_verified_at')->exists())->toBeTrue();
});

it('holds a corrected-address request to the resend cooldown', function (): void {
    $this->post('/uz/register', recoveryRegistrationPayload())->assertRedirect('/uz/register/verify');

    $this->from('/uz/register/verify')->post('/uz/register/verify/email', ['email' => 'fixed@example.com'])
        ->assertSessionHasErrors(['email' => __('auth.messages.resend_cooldown')]);

    expect($this->sentCodes)->not->toHaveKey('fixed@example.com')
        ->and(session('auth.pending_email_candidate'))->toBeNull();
});

it('refuses a corrected address another account already holds before any code is sent', function (): void {
    User::factory()->create(['email' => 'held@example.com', 'username' => 'holder_user']);
    $this->post('/uz/register', recoveryRegistrationPayload())->assertRedirect('/uz/register/verify');
    $this->travel(2)->minutes();

    $this->from('/uz/register/verify')->post('/uz/register/verify/email', ['email' => 'held@example.com'])
        ->assertSessionHasErrors(['email' => __('auth.validation.email_registered')]);

    expect($this->sentCodes)->not->toHaveKey('held@example.com');
});

it('ignores a corrected address stored for a different pending account', function (): void {
    $this->post('/uz/register', recoveryRegistrationPayload())->assertRedirect('/uz/register/verify');
    $user = User::query()->where('email', 'recovery@example.com')->sole();

    session()->put('auth.pending_email_candidate', ['user_id' => $user->getKey() + 1000, 'email' => 'stranger@example.com']);

    $this->post('/uz/register/verify', ['code' => $this->sentCodes['recovery@example.com']])->assertRedirect();

    expect($user->fresh()->email)->toBe('recovery@example.com')
        ->and($user->fresh()->email_verified_at)->not->toBeNull();
});

it('refuses the corrected-address endpoint to a visitor with no pending registration', function (): void {
    User::factory()->create(['email' => 'probe@example.com', 'username' => 'probe_user']);

    $this->post('/uz/register/verify/email', ['email' => 'probe@example.com'])->assertForbidden();
    $this->post('/uz/register/verify/email', ['email' => 'nobody@example.com'])->assertForbidden();
});

it('audits a corrected address when it is requested and when it is verified', function (): void {
    $this->post('/uz/register', recoveryRegistrationPayload())->assertRedirect('/uz/register/verify');
    $this->travel(2)->minutes();
    $this->post('/uz/register/verify/email', ['email' => 'fixed@example.com'])->assertSessionHasNoErrors();
    $this->post('/uz/register/verify', ['code' => $this->sentCodes['fixed@example.com']])->assertRedirect();

    $actions = DB::table('user_audit_logs')->pluck('action')->all();

    expect($actions)->toContain('register.email_change.requested')
        ->and($actions)->toContain('register.email_change.verified')
        ->and(json_encode(DB::table('user_audit_logs')->get()))->not->toContain('fixed@example.com');
});
