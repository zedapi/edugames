<?php

use App\Models\EmailSuppression;
use App\Models\EmailVerificationReminder;
use App\Models\User;
use App\Models\UserAuditLog;
use App\Models\UserConsent;
use App\Services\Auth\VerificationReminderMailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;

uses(RefreshDatabase::class);

function unverifiedUser(array $attributes = [], bool $withConsent = true): User
{
    $user = User::factory()->create(array_merge([
        'email_verified_at' => null,
        'registered_via' => 'email',
        'is_ban' => false,
    ], $attributes));

    if ($withConsent) {
        UserConsent::create([
            'user_id' => $user->id,
            'document' => 'terms',
            'version' => '1',
            'content_hash' => str_repeat('a', 64),
            'accepted_at' => $user->created_at,
            'accepted_via' => 'registration',
            'locale' => 'uz',
        ]);
    }

    return $user;
}

function runReminders(array $options = []): string
{
    Artisan::call('auth:send-verification-reminders', $options);

    return Artisan::output();
}

it('sends the first reminder once the account is a day old', function () {
    $user = unverifiedUser(['created_at' => now()->subHours(25)]);

    runReminders();

    $row = EmailVerificationReminder::where('user_id', $user->id)->first();
    expect($row)->not->toBeNull()
        ->and($row->stage)->toBe(1)
        ->and($row->outcome)->toBe(EmailVerificationReminder::OUTCOME_SENT);
});

it('does not send the first reminder before a day has passed', function () {
    $user = unverifiedUser(['created_at' => now()->subHours(23)]);

    runReminders();

    expect(EmailVerificationReminder::where('user_id', $user->id)->count())->toBe(0);
});

it('never sends the same stage twice', function () {
    $user = unverifiedUser(['created_at' => now()->subHours(25)]);

    runReminders();
    runReminders();

    expect(EmailVerificationReminder::where('user_id', $user->id)->where('stage', 1)->count())->toBe(1);
});

it('sends the second reminder two days after the first, not in the same run', function () {
    $user = unverifiedUser(['created_at' => now()->subHours(73)]);

    runReminders();
    runReminders();

    expect(EmailVerificationReminder::where('user_id', $user->id)->pluck('stage')->all())->toBe([1]);
    expect(EmailVerificationReminder::where('user_id', $user->id)->value('outcome'))
        ->toBe(EmailVerificationReminder::OUTCOME_SENT);

    $this->travel(49)->hours();
    runReminders();

    expect(EmailVerificationReminder::where('user_id', $user->id)->orderBy('stage')->get(['stage', 'outcome'])->toArray())
        ->toBe([
            ['stage' => 1, 'outcome' => EmailVerificationReminder::OUTCOME_SENT],
            ['stage' => 2, 'outcome' => EmailVerificationReminder::OUTCOME_SENT],
        ]);
});

it('holds the second reminder until the third day', function () {
    $user = unverifiedUser(['created_at' => now()->subHours(49)]);

    runReminders();
    runReminders();

    expect(EmailVerificationReminder::where('user_id', $user->id)->pluck('stage')->all())->toBe([1]);
});

it('skips an account that has verified', function () {
    $user = unverifiedUser([
        'created_at' => now()->subHours(25),
        'email_verified_at' => now()->subHour(),
    ]);

    runReminders();

    expect(EmailVerificationReminder::where('user_id', $user->id)->count())->toBe(0);
});

it('skips an address the suppression list refuses', function () {
    $user = unverifiedUser(['created_at' => now()->subHours(25)]);

    EmailSuppression::create([
        'user_id' => $user->id,
        'email_hash' => EmailSuppression::hash((string) $user->email),
        'reason' => EmailSuppression::REASON_INVALID,
        'suppressed_at' => now()->subHours(20),
    ]);

    $output = runReminders();

    expect($output)->toContain('reason=suppressed')->toContain('sent=0');
    expect(EmailVerificationReminder::where('user_id', $user->id)->value('outcome'))
        ->toBe(EmailVerificationReminder::OUTCOME_REFUSED);
});

it('skips a banned account', function () {
    $user = unverifiedUser(['created_at' => now()->subHours(25), 'is_ban' => true]);

    runReminders();

    expect(EmailVerificationReminder::where('user_id', $user->id)->count())->toBe(0);
});

it('skips an account that asked to be erased', function () {
    $user = unverifiedUser(['created_at' => now()->subHours(25), 'self_erased_at' => now()->subHour()]);

    runReminders();

    expect(EmailVerificationReminder::where('user_id', $user->id)->count())->toBe(0);
});

it('leaves an account older than the window alone', function () {
    $user = unverifiedUser(['created_at' => now()->subDays(30)]);

    runReminders();

    expect(EmailVerificationReminder::where('user_id', $user->id)->count())->toBe(0);
});

it('sends no reminder to an account that did not register by e-mail', function () {
    $user = unverifiedUser(['created_at' => now()->subHours(25), 'registered_via' => 'google']);

    runReminders();

    expect(EmailVerificationReminder::where('user_id', $user->id)->count())->toBe(0);
});

it('never sends more than the per-run limit', function () {
    for ($i = 0; $i < 4; $i++) {
        unverifiedUser(['created_at' => now()->subHours(25 + $i)]);
    }

    $output = runReminders(['--limit' => 2]);

    expect($output)->toContain('sent=2');
    expect(EmailVerificationReminder::count())->toBe(2);
});

it('spends the per-run budget on sends only, never on refusals', function () {
    $blocked = unverifiedUser(['created_at' => now()->subHours(40)]);
    EmailSuppression::create([
        'user_id' => $blocked->id,
        'email_hash' => EmailSuppression::hash((string) $blocked->email),
        'reason' => EmailSuppression::REASON_INVALID,
        'suppressed_at' => now()->subHours(30),
    ]);
    unverifiedUser(['created_at' => now()->subHours(39)]);
    unverifiedUser(['created_at' => now()->subHours(38)]);

    $output = runReminders(['--limit' => 2]);

    expect($output)->toContain('sent=2')->toContain('refused=1');
});

it('refuses an address the registrant disowned', function () {
    $user = unverifiedUser(['created_at' => now()->subHours(25)]);

    UserAuditLog::create([
        'user_id' => $user->id,
        'actor_user_id' => $user->id,
        'action' => VerificationReminderMailService::DISOWNED_ADDRESS_ACTION,
    ]);

    $output = runReminders();

    expect($output)->toContain('reason=address_disowned')->toContain('sent=0');
});

it('refuses an account with no registration consent', function () {
    unverifiedUser(['created_at' => now()->subHours(25)], withConsent: false);

    $output = runReminders();

    expect($output)->toContain('reason=no_registration_consent')->toContain('sent=0');
});

it('refuses a verified account through the sender as well as the query', function () {
    $user = unverifiedUser(['created_at' => now()->subHours(25), 'email_verified_at' => now()]);

    expect(app(VerificationReminderMailService::class)->refusalReason($user))->toBe('already_verified');
});

it('writes nothing on a dry run', function () {
    unverifiedUser(['created_at' => now()->subHours(25)]);

    runReminders(['--dry-run' => true]);

    expect(EmailVerificationReminder::count())->toBe(0);
});

dataset('locales', ['uz', 'ru', 'en', 'de', 'es']);

it('renders the reminder in every locale', function (string $locale) {
    $payload = [
        'locale' => $locale,
        'appName' => 'EduGames.uz',
        'logoUrl' => 'https://edugames.uz/logo.png',
        'subject' => __('auth.mail.verify_reminder_subject', [], $locale),
        'preheader' => __('auth.mail.verify_reminder_preheader', [], $locale),
        'headerStyle' => 'purple',
        'headerCaption' => __('auth.learn_by_playing', [], $locale),
        'headline' => __('auth.mail.verify_reminder_headline', [], $locale),
        'greeting' => __('auth.mail.greeting', ['name' => 'Dilnoza'], $locale),
        'intro' => __('auth.mail.verify_reminder_intro', [], $locale),
        'stepsIntro' => __('auth.mail.verify_reminder_steps_intro', [], $locale),
        'steps' => __('auth.mail.verify_reminder_steps', [], $locale),
        'ctaText' => __('auth.mail.verify_reminder_cta', [], $locale),
        'ctaUrl' => 'https://edugames.uz/'.$locale.'/login',
        'addressNote' => __('auth.mail.verify_reminder_address_note', ['email' => 'a@example.com'], $locale),
        'supportLabel' => __('auth.support', [], $locale),
        'supportUrl' => 'https://edugames.uz/'.$locale.'/support',
        'ignoreText' => __('auth.mail.verify_reminder_ignore', [], $locale),
        'footerText' => __('auth.mail.footer', [], $locale),
    ];

    foreach (['subject_second', 'preheader_second', 'headline_second'] as $key) {
        expect(__('auth.mail.verify_reminder_'.$key, [], $locale))
            ->not->toContain('auth.mail.')
            ->not->toBe(__('auth.mail.verify_reminder_'.str_replace('_second', '', $key), [], $locale));
    }

    expect($payload['steps'])->toBeArray()->toHaveCount(3);
    expect($payload['headline'])->not->toContain('auth.mail.');
    expect($payload['addressNote'])->toContain('a@example.com');

    $html = view('emails.auth.verify-reminder', $payload)->render();
    $text = view('emails.auth.verify-reminder-text', $payload)->render();

    expect($html)->toContain($payload['ctaUrl'])
        ->toContain($payload['ctaText'])
        ->not->toContain('auth.mail.');
    expect($text)->toContain($payload['ctaUrl'])
        ->not->toContain('auth.mail.');
})->with('locales');

it('sends the first reminder before the last one even when both are due', function () {
    $user = unverifiedUser(['created_at' => now()->subHours(80)]);

    runReminders();

    expect(EmailVerificationReminder::where('user_id', $user->id)->pluck('stage')->all())->toBe([1]);
});

it('purges the reminder ledger when the account is deleted', function () {
    $user = unverifiedUser(['created_at' => now()->subHours(25)]);

    runReminders();

    expect(EmailVerificationReminder::where('user_id', $user->id)->count())->toBe(1);

    app(\App\Services\Profile\AccountDeletionService::class)->delete($user);

    expect(EmailVerificationReminder::where('user_id', $user->id)->count())->toBe(0);
});

it('clamps a manual --limit to the configured per-run cap', function () {
    for ($i = 0; $i < 3; $i++) {
        unverifiedUser(['created_at' => now()->subHours(25 + $i)]);
    }

    config(['edugames.auth.verification_reminder.per_run_limit' => 2]);

    $output = runReminders(['--limit' => 99]);

    expect($output)->toContain('sent=2');
    expect(EmailVerificationReminder::count())->toBe(2);
});

it('refuses an undeliverable placeholder address', function () {
    $user = unverifiedUser([
        'created_at' => now()->subHours(25),
        'email' => 'imported-user-9@users.edugames.invalid',
    ]);

    $output = runReminders();

    expect($output)->toContain('reason=undeliverable_address')->toContain('sent=0');
    expect(EmailVerificationReminder::where('user_id', $user->id)->count())->toBe(1);
});

it('claims a refused stage so the candidate stops eating the cap', function () {
    $blocked = unverifiedUser(['created_at' => now()->subHours(40)]);
    EmailSuppression::create([
        'user_id' => $blocked->id,
        'email_hash' => EmailSuppression::hash((string) $blocked->email),
        'reason' => EmailSuppression::REASON_INVALID,
        'suppressed_at' => now()->subHours(30),
    ]);

    runReminders();
    $output = runReminders();

    expect(EmailVerificationReminder::where('user_id', $blocked->id)->value('outcome'))
        ->toBe(EmailVerificationReminder::OUTCOME_REFUSED);
    expect($output)->not->toContain('reason=suppressed');
});

it('does not unlock a last reminder from a refused first claim', function () {
    $user = unverifiedUser(['created_at' => now()->subHours(25)]);
    EmailSuppression::create([
        'user_id' => $user->id,
        'email_hash' => EmailSuppression::hash((string) $user->email),
        'reason' => EmailSuppression::REASON_INVALID,
        'suppressed_at' => now()->subHours(20),
    ]);

    runReminders();

    expect(EmailVerificationReminder::where('user_id', $user->id)->first())
        ->stage->toBe(1)
        ->outcome->toBe(EmailVerificationReminder::OUTCOME_REFUSED);

    EmailSuppression::query()->where('user_id', $user->id)->delete();
    $this->travel(49)->hours();

    $output = runReminders();

    expect(EmailVerificationReminder::where('user_id', $user->id)->orderBy('stage')->get(['stage', 'outcome'])->toArray())
        ->toBe([
            ['stage' => 1, 'outcome' => EmailVerificationReminder::OUTCOME_REFUSED],
        ]);
    expect($output)->toContain('sent=0');
});
