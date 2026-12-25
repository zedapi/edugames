<?php

use App\Enums\EmailDomainStatus;
use App\Enums\EmailGuardVerdict;
use App\Enums\MailSendResult;
use App\Enums\OrganizationRole;
use App\Filament\Resources\Users\Schemas\UserInfolist;
use App\Listeners\SkipUndeliverableRecipients;
use App\Models\AuthVerificationCode;
use App\Models\EmailDomainVerdict;
use App\Models\User;
use App\Notifications\Auth\AdminPanelSignInCodeNotification;
use App\Services\Auth\AuthCodeService;
use App\Services\Mail\EmailDomainGuard;
use App\Services\Profile\ProfileSettingsService;
use App\Support\MailType;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    publishLegalArchive();
});

function markDomainDead(string $domain): EmailDomainVerdict
{
    config()->set('edugames.mail.domain_guard_enabled', true);

    return EmailDomainVerdict::query()->create([
        'domain' => $domain,
        'verdict' => EmailDomainStatus::Dead,
        'checked_at' => now(),
        'last_definite_at' => now(),
    ]);
}

function typoRegistrationPayload(array $overrides = []): array
{
    return array_merge([
        'name' => 'Typo Teacher',
        'username' => 'typo_teacher',
        'email' => 'teacher@gamil.com',
        'password' => 'secret123',
        'password2' => 'secret123',
        'legal_accept' => '1',
    ], $overrides);
}

it('refuses a typo domain at registration even when the browser already showed the suggestion', function (): void {
    $payload = typoRegistrationPayload(['email_suggestion_shown' => 'teacher@gamil.com']);

    $this->from('/uz/register')->post('/uz/register', $payload)
        ->assertRedirect('/uz/register')
        ->assertSessionHasErrors(['email' => __('auth.validation.email_typo_refused', ['suggestion' => 'teacher@gmail.com'])]);

    $this->from('/uz/register')->post('/uz/register', $payload)
        ->assertRedirect('/uz/register')
        ->assertSessionHasErrors('email');

    expect(User::query()->where('email', 'teacher@gamil.com')->exists())->toBeFalse();
});

it('refuses a typo domain on the pending-address change', function (): void {
    $this->post('/uz/register', typoRegistrationPayload(['email' => 'pending@example.com']))
        ->assertRedirect('/uz/register/verify');

    $this->from('/uz/register/verify')->post('/uz/register/verify/email', ['email' => 'pending@gamil.com'])
        ->assertSessionHasErrors('email');

    expect(session('auth.pending_email_candidate'))->toBeNull();
});

it('refuses a typo domain on the profile e-mail change API', function (): void {
    $user = User::factory()->create(['email' => 'owner@example.com', 'email_verified_at' => now()]);

    actingAsRecently($this, $user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/me/profile/email-change', ['email' => 'owner@icloud.uz'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonValidationErrors('email');
});

it('refuses a typo domain in an organisation invite batch and sends to none of the batch', function (): void {
    config()->set('organizations.enabled', true);
    activeLocalPaymentProviders(['paynet']);
    $organization = Tests\Feature\Organizations\OrganizationTestSupport::organization();
    Tests\Feature\Organizations\OrganizationTestSupport::licence($organization, 3);

    $this->actingAs($organization->owner)
        ->post('/uz/dashboard/organization/invites', ['emails' => ['good@example.test', 'bad@gamil.com']])
        ->assertRedirect()
        ->assertSessionHasErrors('emails.1');

    expect(App\Models\OrganizationInvite::query()->count())->toBe(0);
});

it('marks an invite as not delivered when the address cannot receive mail', function (): void {
    config()->set('organizations.enabled', true);
    activeLocalPaymentProviders(['paynet']);
    markDomainDead('dead-invite.example');
    $organization = Tests\Feature\Organizations\OrganizationTestSupport::organization();
    Tests\Feature\Organizations\OrganizationTestSupport::licence($organization, 3);

    app(App\Services\Organizations\InviteService::class)->issue(
        $organization,
        ['teacher@dead-invite.example'],
        OrganizationRole::Teacher,
        $organization->owner,
    );

    $invite = App\Models\OrganizationInvite::query()->sole();

    app(App\Jobs\SendOrganizationInviteEmailJob::class, [
        'inviteId' => (int) $invite->getKey(),
        'token' => 'token-value',
        'locale' => 'uz',
    ])->handle(app(EmailDomainGuard::class));

    expect($invite->fresh()->mail_blocked_at)->not->toBeNull();
});

it('still registers when the queue refuses the domain-check job', function (): void {
    Illuminate\Support\Facades\Queue::shouldReceive('connection')
        ->andThrow(new RuntimeException('queue is unreachable'));

    $this->post('/uz/register', typoRegistrationPayload([
        'email' => 'queueless@example.com',
        'username' => 'queueless_teacher',
    ]))->assertRedirect('/uz/register/verify');

    expect(User::query()->where('email', 'queueless@example.com')->exists())->toBeTrue();
});

it('keeps the code the user holds and records no cooldown when the address is blocked', function (): void {
    markDomainDead('dead-school.example');
    $user = User::factory()->create(['email' => 'teacher@dead-school.example', 'email_verified_at' => null]);

    AuthVerificationCode::query()->create([
        'user_id' => $user->id,
        'email' => $user->email,
        'purpose' => AuthCodeService::PURPOSE_EMAIL_VERIFICATION,
        'code_hash' => bcrypt('123456'),
        'expires_at' => now()->addMinutes(15),
    ]);

    $service = app(AuthCodeService::class);

    expect($service->issue($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION))->toBe(MailSendResult::Blocked)
        ->and($service->secondsUntilResend($user, AuthCodeService::PURPOSE_EMAIL_VERIFICATION))->toBe(0)
        ->and(AuthVerificationCode::query()
            ->where('user_id', $user->id)
            ->whereNull('consumed_at')
            ->whereRaw('expires_at is not null')
            ->count())->toBe(1);
});

it('calls a typo domain blocked at the guard itself', function (): void {
    $guard = app(EmailDomainGuard::class);

    expect($guard->verdictFor('teacher@gamil.com'))->toBe(EmailGuardVerdict::BlockedTypo)
        ->and($guard->verdictFor('teacher@example.com'))->toBe(EmailGuardVerdict::Allowed);
});

it('answers the profile e-mail change with a field error when the new address cannot receive mail', function (): void {
    markDomainDead('dead-change.example');
    $user = User::factory()->create([
        'email' => 'owner@example.com',
        'email_verified_at' => now()->subMonths(2),
        'created_at' => now()->subMonths(2),
    ]);

    actingAsRecently($this, $user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/me/profile/email-change', ['email' => 'owner@dead-change.example'])
        ->assertStatus(422)
        ->assertJsonPath('code', 'validation_failed')
        ->assertJsonPath('errors.email.0.message', __('auth.messages.email_cannot_receive_mail'));
});

it('sends the registration notice instead of a mail failure when the address cannot receive mail', function (): void {
    markDomainDead('dead-register.example');

    $this->from('/uz/register')->post('/uz/register', typoRegistrationPayload([
        'email' => 'teacher@dead-register.example',
        'username' => 'dead_domain_teacher',
    ]))
        ->assertRedirect('/uz/register/verify')
        ->assertSessionHasErrors(['email' => __('auth.messages.email_cannot_receive_mail')]);
});

it('records a blocked bulk recipient as suppressed rather than sent', function (): void {
    config()->set('edugames.notifications.email.broadcast_enabled', true);
    config()->set('edugames.notifications.email.broadcast_frozen', false);
    config()->set('mail.return_path.address', 'bounce@edugames.uz');
    config()->set('edugames.notifications.email.webhook_secret', 'feedback-secret');
    markDomainDead('dead-bulk.example');

    $user = User::factory()->create(['email' => 'reader@dead-bulk.example']);
    $user->forceFill(['email_verified_at' => now(), 'is_ban' => false])->save();

    $notification = App\Models\Notification::query()->create([
        'sender_type' => App\Models\Notification::SENDER_TYPE_SYSTEM,
        'type' => 'info',
        'title' => 'Plan update',
        'message' => 'Body',
        'params' => ['delivery' => ['email' => true, 'email_category' => App\Enums\EmailNotificationCategory::Updates->value]],
        'created_at' => now(),
    ]);

    App\Models\NotificationRecipient::query()->create([
        'notification_id' => $notification->getKey(),
        'user_id' => $user->getKey(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    Illuminate\Support\Facades\Mail::fake();

    app(App\Services\Notifications\EmailNotificationDeliveryService::class)->sendForRecipient(
        App\Models\NotificationRecipient::query()->where('notification_id', $notification->getKey())->firstOrFail()
    );

    Illuminate\Support\Facades\Mail::assertNothingSent();

    $attempt = App\Models\NotificationDeliveryAttempt::query()->latest('id')->first();

    expect($attempt)->not->toBeNull()
        ->and($attempt->state)->toBe(App\Models\NotificationDeliveryAttempt::STATE_SUPPRESSED)
        ->and($attempt->failure_code)->toBe('recipient_blocked');
});

it('answers a forgot-password request the same way whether the mail is sent or blocked', function (): void {
    $live = User::factory()->create(['email' => 'live@example.com', 'email_verified_at' => now()]);

    $sent = $this->from('/uz/forgot-password')->post('/uz/forgot-password', ['email' => $live->email]);

    markDomainDead('dead-reset.example');
    $blocked = User::factory()->create(['email' => 'blocked@dead-reset.example', 'email_verified_at' => now()]);

    $refused = $this->from('/uz/forgot-password')->post('/uz/forgot-password', ['email' => $blocked->email]);

    expect($refused->getStatusCode())->toBe($sent->getStatusCode())
        ->and($refused->headers->get('location'))->toBe($sent->headers->get('location'));

    $refused->assertSessionHasNoErrors();
});

it('resends a password-reset code with the same answer whether it is sent or blocked', function (): void {
    $live = User::factory()->create(['email' => 'resend-live@example.com', 'email_verified_at' => now()]);

    $sent = $this->from('/uz/forgot-password/verify')
        ->withSession(['auth.password_reset_user_id' => $live->id])
        ->post('/uz/forgot-password/resend');

    markDomainDead('dead-resend.example');
    $blocked = User::factory()->create(['email' => 'resend@dead-resend.example', 'email_verified_at' => now()]);

    $refused = $this->from('/uz/forgot-password/verify')
        ->withSession(['auth.password_reset_user_id' => $blocked->id])
        ->post('/uz/forgot-password/resend');

    expect($refused->getStatusCode())->toBe($sent->getStatusCode())
        ->and($refused->headers->get('location'))->toBe($sent->headers->get('location'));

    $refused->assertSessionHasNoErrors();
});

it('drops a message when any recipient is blocked and never drops the admin sign-in code', function (): void {
    markDomainDead('dead-listener.example');
    $listener = app(SkipUndeliverableRecipients::class);

    $message = (new Email)
        ->to(new Address('good@example.com'), new Address('bad@dead-listener.example'))
        ->subject('Mixed recipients')
        ->text('body');

    expect($listener->handle(new MessageSending($message)))->toBeFalse();

    $adminMessage = (new Email)
        ->to(new Address('admin@dead-listener.example'))
        ->subject('Admin code')
        ->text('body');

    expect($listener->handle(new MessageSending(
        $adminMessage,
        ['__laravel_notification' => AdminPanelSignInCodeNotification::class],
    )))->toBeNull();
});

it('sends when the guard itself fails', function (): void {
    $guard = new class extends EmailDomainGuard
    {
        protected function resolveVerdict(string $address): EmailGuardVerdict
        {
            throw new RuntimeException('verdict store is unreachable');
        }
    };

    expect($guard->verdictFor('teacher@gamil.com'))->toBe(EmailGuardVerdict::Allowed)
        ->and($guard->isBlocked('teacher@gamil.com'))->toBeFalse();
});

it('keeps the last definite verdict when a later lookup is unknown', function (): void {
    $record = EmailDomainVerdict::query()->create(['domain' => 'flaky.example']);

    $record->recordLookup(EmailDomainStatus::Dead);
    expect($record->fresh()->verdict)->toBe(EmailDomainStatus::Dead);

    $record->recordLookup(EmailDomainStatus::Unknown);
    expect($record->fresh()->verdict)->toBe(EmailDomainStatus::Dead);

    $record->recordLookup(EmailDomainStatus::Ok);
    expect($record->fresh()->verdict)->toBe(EmailDomainStatus::Ok);
});

it('lets an owner whose address cannot receive mail change it before the fourteen days are up', function (): void {
    markDomainDead('dead-wait.example');
    $user = User::factory()->create(['email' => 'owner@dead-wait.example', 'email_verified_at' => now()]);
    $user->profile()->create(['display_name' => 'Owner', 'email_changed_at' => now()->subDay()]);

    $settings = app(ProfileSettingsService::class);

    expect($settings->emailChangeRemainingDays($user->fresh()))->toBeGreaterThan(0);

    $settings->ensureEmailCanBeChanged($user->fresh(), 'owner@example.com');

    config()->set('edugames.mail.domain_guard_enabled', false);
    app()->forgetInstance(EmailDomainGuard::class);

    expect(fn () => app(ProfileSettingsService::class)->ensureEmailCanBeChanged($user->fresh(), 'owner@example.com'))
        ->toThrow(Illuminate\Validation\ValidationException::class);
});

it('shows the profile notice when the current address cannot receive mail', function (): void {
    markDomainDead('dead-profile.example');
    $user = User::factory()->create(['email' => 'owner@dead-profile.example', 'email_verified_at' => now()]);

    $this->actingAs($user)->get('/uz/profile')
        ->assertOk()
        ->assertSee(__('auth.messages.email_cannot_receive_mail'));
});

it('badges a typo domain and a dead domain in the admin user view', function (): void {
    $typo = User::factory()->create(['email' => 'teacher@gamil.com']);
    expect(UserInfolist::emailDomainStateLabel($typo))->toBe(__('admin.users.email_domain_typo'));

    markDomainDead('dead-admin.example');
    $dead = User::factory()->create(['email' => 'teacher@dead-admin.example']);
    expect(UserInfolist::emailDomainStateLabel($dead))->toBe(__('admin.users.email_domain_dead'));

    $fine = User::factory()->create(['email' => 'teacher@example.com']);
    expect(UserInfolist::emailDomainStateLabel($fine))->toBeNull();
});

it('stamps the mail type header and only gives auth-code mail an expiry', function (): void {
    $authCode = new Email;
    MailType::stamp($authCode, MailType::AUTH_CODE, 1800000000);

    expect($authCode->getHeaders()->get(MailType::HEADER)?->getBodyAsString())->toBe(MailType::AUTH_CODE)
        ->and($authCode->getHeaders()->get(MailType::EXPIRES_HEADER)?->getBodyAsString())->toBe('1800000000');

    $transactional = new Email;
    MailType::stamp($transactional, MailType::TRANSACTIONAL, 1800000000);

    expect($transactional->getHeaders()->get(MailType::HEADER)?->getBodyAsString())->toBe(MailType::TRANSACTIONAL)
        ->and($transactional->getHeaders()->has(MailType::EXPIRES_HEADER))->toBeFalse();
});

it('defaults an unstamped message to the transactional type', function (): void {
    $message = (new Email)->to(new Address('teacher@example.com'))->subject('No header')->text('body');

    app(App\Listeners\StampMailTypeHeader::class)->handle(new MessageSending($message));

    expect($message->getHeaders()->get(MailType::HEADER)?->getBodyAsString())->toBe(MailType::TRANSACTIONAL);

    $bulk = (new Email)->to(new Address('teacher@example.com'))->subject('Bulk')->text('body');

    app(App\Listeners\StampMailTypeHeader::class)->handle(new MessageSending(
        $bulk,
        ['__laravel_mailable' => App\Mail\Notifications\BroadcastNotificationMail::class],
    ));

    expect($bulk->getHeaders()->get(MailType::HEADER)?->getBodyAsString())->toBe(MailType::BULK);
});

it('carries the refusal and blocked copy in all five locales', function (string $locale): void {
    expect(__('auth.validation.email_typo_refused', ['suggestion' => 'a@gmail.com'], $locale))
        ->not->toBe('auth.validation.email_typo_refused')
        ->toContain('a@gmail.com')
        ->and(__('auth.messages.email_cannot_receive_mail', [], $locale))
        ->not->toBe('auth.messages.email_cannot_receive_mail')
        ->and(__('organization.console.members.invite_not_delivered', [], $locale))
        ->not->toBe('organization.console.members.invite_not_delivered');
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('writes a mail domain in its ASCII form', function (?string $domain, string $expected): void {
    expect(EmailDomainVerdict::normalizeDomain($domain))->toBe($expected);
})->with([
    'ascii' => [' Gmail.com. ', 'gmail.com'],
    'punycode' => ['xn--gmil-6na.com', 'xn--gmil-6na.com'],
    'ascii the converter refuses' => ['ab--cd.com', 'ab--cd.com'],
    'accent' => ['gmáil.com', 'xn--gmil-6na.com'],
    'sharp s' => ['straße.de', 'xn--strae-oqa.de'],
    'ideographic full stop' => ['gmáil.com。', 'xn--gmil-6na.com'],
    'space inside the name' => ['gmá il.com', ''],
    'invalid bytes' => ["gm\xffil.com", ''],
    'missing' => [null, ''],
]);

it('names the same domain the mailer delivers to', function (string $domain): void {
    $delivered = (new Symfony\Component\Mime\Encoder\IdnAddressEncoder)->encodeString('teacher@'.$domain);

    expect('teacher@'.EmailDomainVerdict::normalizeDomain($domain))->toBe($delivered);
})->with(['gmáil.com', 'straße.de', 'пример.рф']);

it('checks a non-ASCII domain under its own ASCII name', function (): void {
    $real = EmailDomainVerdict::query()->create(['domain' => 'gmail.com', 'verdict' => EmailDomainStatus::Ok]);
    $resolver = new class extends App\Services\Mail\EmailDomainResolver
    {
        /** @var list<string> */
        public array $names = [];

        public function lookup(string $domain): EmailDomainStatus
        {
            $this->names[] = $domain;

            return EmailDomainStatus::Dead;
        }
    };

    (new App\Jobs\CheckEmailDomainJob('gmáil.com'))->handle($resolver);
    (new App\Jobs\CheckEmailDomainJob("gm\xffil.com"))->handle($resolver);

    expect($resolver->names)->toBe(['xn--gmil-6na.com'])
        ->and($real->fresh()->verdict)->toBe(EmailDomainStatus::Ok)
        ->and(EmailDomainVerdict::query()->pluck('verdict', 'domain')->all())->toEqual([
            'gmail.com' => EmailDomainStatus::Ok,
            'xn--gmil-6na.com' => EmailDomainStatus::Dead,
        ]);
});

it('has no verdict for an address whose domain cannot be written in ASCII', function (): void {
    config()->set('edugames.mail.domain_guard_enabled', true);

    expect(App\Jobs\CheckEmailDomainJob::forAddress("teacher@gm\xffil.com"))->toBeNull()
        ->and(app(EmailDomainGuard::class)->verdictFor("teacher@gm\xffil.com"))->toBe(EmailGuardVerdict::Allowed)
        ->and(UserInfolist::emailDomainStateLabel(new User(['email' => "teacher@gm\xffil.com"])))->toBeNull();
});

it('uses a stored verdict only for the identical domain', function (): void {
    markDomainDead('stored.example');

    expect((new EmailDomainGuard)->verdictFor('teacher@stored.example'))->toBe(EmailGuardVerdict::BlockedDead);

    EmailDomainVerdict::retrieved(function (EmailDomainVerdict $found): void {
        $found->setRawAttributes(['domain' => 'stóred.example'] + $found->getAttributes(), true);
    });

    expect((new EmailDomainGuard)->verdictFor('teacher@stored.example'))->toBe(EmailGuardVerdict::Allowed);
});

it('keeps one waiting check per domain and frees it after five minutes', function (): void {
    Illuminate\Support\Facades\Queue::fake();

    App\Jobs\CheckEmailDomainJob::dispatchFor('one@example.com');
    App\Jobs\CheckEmailDomainJob::dispatchFor('two@Example.com');
    App\Jobs\CheckEmailDomainJob::dispatchFor('three@example.org');
    Illuminate\Support\Facades\Queue::assertPushed(App\Jobs\CheckEmailDomainJob::class, 2);

    $this->travel(301)->seconds();
    App\Jobs\CheckEmailDomainJob::dispatchFor('four@example.com');
    Illuminate\Support\Facades\Queue::assertPushed(App\Jobs\CheckEmailDomainJob::class, 3);
});
