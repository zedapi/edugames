<?php

use App\Enums\EmailNotificationCategory;
use App\Models\EmailSuppression;
use App\Models\User;
use App\Services\Notifications\EmailAudienceResolver;
use App\Support\EmailBounceToken;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    publishLegalArchive();
    config()->set('edugames.notifications.email.webhook_secret', 'test-secret');
    config()->set('edugames.mail.sending_ips', ['144.76.201.78']);
});

const OUTLOOK_IP_REFUSAL = 'smtp; 550 5.7.1 Unfortunately, messages from [144.76.201.78] weren\'t sent. Please contact your Internet service provider since part of their network is on our block list (S3150)';

const MAILCOM_IP_REFUSAL = 'smtp; 550-Requested action not taken: mailbox unavailable 550 For explanation visit https://postmaster.mail.com/en/case?c=r1601&i=ip&v=144.76.201.78&r=mta';

const USER_UNKNOWN_REFUSAL = 'smtp; 550 5.1.1 <reader@example.test>: Recipient address rejected: user unknown in virtual mailbox table; client=144.76.201.78';

const ORG_POLICY_REFUSALS = [
    'smtp; 550 5.7.1 TRANSPORT.RULES.RejectMessage; the message was rejected by organization policy',
    'smtp; 550-5.7.1 The user or domain that you are sending to (or from) has a policy that prohibited the mail',
    'smtp; 550-5.7.1 Your email has been rejected because it violates Bangor Public Schools organizational policy',
];

function reputationRecipient(string $email): User
{
    $user = User::factory()->create(['email' => $email]);

    $user->forceFill(['email_verified_at' => now(), 'is_ban' => false])->save();

    return $user->fresh();
}

function reputationEligible(User $user): bool
{
    $resolver = app(EmailAudienceResolver::class);

    return $resolver->allows($user, EmailNotificationCategory::Updates)
        && $resolver
            ->eligible(User::query()->whereKey($user->getKey()), EmailNotificationCategory::Updates)
            ->exists();
}

function postFeedback(array $events): Illuminate\Testing\TestResponse
{
    return test()->postJson('/webhooks/email-events', $events, ['X-Webhook-Secret' => 'test-secret']);
}

it('records a refusal naming our own sending IP without suppressing the recipient', function (): void {
    $user = reputationRecipient('blocked-by-ip@example.test');

    postFeedback([[
        'event' => 'blocked',
        'token' => EmailBounceToken::mint($user),
        'reason' => OUTLOOK_IP_REFUSAL,
    ]])->assertOk();

    $row = EmailSuppression::query()->firstOrFail();

    expect($row->reason)->toBe(EmailSuppression::REASON_SENDER_BLOCKED)
        ->and($row->note)->toContain('144.76.201.78')
        ->and(EmailSuppression::suppresses($user->email))->toBeFalse()
        ->and(reputationEligible($user))->toBeTrue();
});

it('classifies an our-IP refusal that arrives under a bounce event name', function (): void {
    $user = reputationRecipient('mailcom-ip@example.test');

    postFeedback([[
        'event' => 'hard_bounce',
        'token' => EmailBounceToken::mint($user),
        'reason' => MAILCOM_IP_REFUSAL,
    ]])->assertOk();

    expect(EmailSuppression::query()->value('reason'))->toBe(EmailSuppression::REASON_SENDER_BLOCKED)
        ->and(reputationEligible($user))->toBeTrue();
});

it('keeps suppressing a refusal that names the recipient organisation and not our sender', function (string $note): void {
    $user = reputationRecipient('org-policy@example.test');

    postFeedback([[
        'event' => 'blocked',
        'token' => EmailBounceToken::mint($user),
        'reason' => $note,
    ]])->assertOk();

    expect(EmailSuppression::query()->value('reason'))->toBe(EmailSuppression::REASON_BOUNCE)
        ->and(EmailSuppression::suppresses($user->email))->toBeTrue()
        ->and(reputationEligible($user))->toBeFalse();
})->with(ORG_POLICY_REFUSALS);

/**
 * The ingress maps 5.1.1/5.1.2/5.1.10 to `invalid` and forwards the provider's
 * Diagnostic-Code verbatim (scripts/mail-feedback-to-webhook.py), and a receiving
 * MTA routinely quotes the connecting address in that text. The mailbox verdict is
 * the receiving side's, not ours, so no diagnostic text may re-read it as our
 * reputation: that would fail open on the boundary this list exists to protect.
 */
it('keeps a verdict on the mailbox itself suppressing even when the text quotes our sending address', function (string $event, string $reason): void {
    $user = reputationRecipient('user-unknown@example.test');

    postFeedback([[
        'event' => $event,
        'token' => EmailBounceToken::mint($user),
        'reason' => USER_UNKNOWN_REFUSAL,
    ]])->assertOk();

    expect(EmailSuppression::query()->value('reason'))->toBe($reason)
        ->and(EmailSuppression::suppresses($user->email))->toBeTrue()
        ->and(reputationEligible($user))->toBeFalse();
})->with([
    ['invalid', EmailSuppression::REASON_INVALID],
    ['invalid_email', EmailSuppression::REASON_INVALID],
    ['spam', EmailSuppression::REASON_COMPLAINT],
    ['complaint', EmailSuppression::REASON_COMPLAINT],
]);

it('does not treat an address our own merely prefixes as ours', function (): void {
    $user = reputationRecipient('near-miss@example.test');

    postFeedback([[
        'event' => 'blocked',
        'token' => EmailBounceToken::mint($user),
        'reason' => 'smtp; 550 5.7.1 Service unavailable; client=144.76.201.780 blocked by policy',
    ]])->assertOk();

    expect(EmailSuppression::query()->value('reason'))->toBe(EmailSuppression::REASON_BOUNCE)
        ->and(reputationEligible($user))->toBeFalse();
});

it('ignores a configured value that is not a full address', function (): void {
    config()->set('edugames.mail.sending_ips', ['144.76.201.', 'not-an-ip']);

    $user = reputationRecipient('prefix-config@example.test');

    postFeedback([[
        'event' => 'blocked',
        'token' => EmailBounceToken::mint($user),
        'reason' => OUTLOOK_IP_REFUSAL,
    ]])->assertOk();

    expect(App\Support\SenderReputationRefusal::sendingIps())->toBe([])
        ->and(EmailSuppression::query()->value('reason'))->toBe(EmailSuppression::REASON_BOUNCE)
        ->and(reputationEligible($user))->toBeFalse();
});

it('keeps an unrecognised reason value suppressing', function (): void {
    $user = reputationRecipient('unknown-reason@example.test');

    EmailSuppression::query()->create([
        'email_hash' => EmailSuppression::hash($user->email),
        'user_id' => $user->getKey(),
        'reason' => 'something_new',
        'suppressed_at' => now(),
    ]);

    expect(EmailSuppression::suppresses($user->email))->toBeTrue()
        ->and(reputationEligible($user))->toBeFalse();
});

it('lists the rows naming our sending IP and changes nothing without --apply', function (): void {
    $ipBlocked = reputationRecipient('ip-release@example.test');
    $orgBlocked = reputationRecipient('org-keep@example.test');

    app(EmailAudienceResolver::class)->suppress($ipBlocked->email, EmailSuppression::REASON_BOUNCE, OUTLOOK_IP_REFUSAL);
    app(EmailAudienceResolver::class)->suppress($orgBlocked->email, EmailSuppression::REASON_BOUNCE, ORG_POLICY_REFUSALS[0]);

    $releasable = EmailSuppression::query()
        ->where('email_hash', EmailSuppression::hash($ipBlocked->email))
        ->firstOrFail();

    $this->artisan('notifications:release-sender-blocked-suppressions')
        ->expectsOutputToContain('id='.$releasable->getKey().' user_id='.$ipBlocked->getKey())
        ->expectsOutputToContain('candidates=1 of 2 bounce rows')
        ->expectsOutputToContain('Nothing was changed')
        ->assertExitCode(0);

    expect(EmailSuppression::query()->where('reason', EmailSuppression::REASON_BOUNCE)->count())->toBe(2)
        ->and(reputationEligible($ipBlocked))->toBeFalse();
});

it('releases only the rows naming our sending IP under --apply', function (): void {
    $ipBlocked = reputationRecipient('ip-apply@example.test');
    $mailcomBlocked = reputationRecipient('mailcom-apply@example.test');
    $orgBlocked = reputationRecipient('org-apply@example.test');
    $manual = reputationRecipient('manual-apply@example.test');
    $userUnknown = reputationRecipient('invalid-apply@example.test');
    $complained = reputationRecipient('complaint-apply@example.test');

    $resolver = app(EmailAudienceResolver::class);
    $resolver->suppress($ipBlocked->email, EmailSuppression::REASON_BOUNCE, OUTLOOK_IP_REFUSAL);
    $resolver->suppress($mailcomBlocked->email, EmailSuppression::REASON_BOUNCE, MAILCOM_IP_REFUSAL);
    $resolver->suppress($orgBlocked->email, EmailSuppression::REASON_BOUNCE, ORG_POLICY_REFUSALS[2]);
    $resolver->suppress($manual->email, EmailSuppression::REASON_MANUAL, OUTLOOK_IP_REFUSAL);
    $resolver->suppress($userUnknown->email, EmailSuppression::REASON_INVALID, USER_UNKNOWN_REFUSAL);
    $resolver->suppress($complained->email, EmailSuppression::REASON_COMPLAINT, OUTLOOK_IP_REFUSAL);

    $this->artisan('notifications:release-sender-blocked-suppressions --apply')->assertExitCode(0);

    $reasonFor = fn (User $user): ?string => EmailSuppression::query()
        ->where('email_hash', EmailSuppression::hash($user->email))
        ->value('reason');

    expect($reasonFor($ipBlocked))->toBe(EmailSuppression::REASON_SENDER_BLOCKED)
        ->and($reasonFor($mailcomBlocked))->toBe(EmailSuppression::REASON_SENDER_BLOCKED)
        ->and($reasonFor($orgBlocked))->toBe(EmailSuppression::REASON_BOUNCE)
        ->and($reasonFor($manual))->toBe(EmailSuppression::REASON_MANUAL)
        ->and($reasonFor($userUnknown))->toBe(EmailSuppression::REASON_INVALID)
        ->and($reasonFor($complained))->toBe(EmailSuppression::REASON_COMPLAINT)
        ->and(reputationEligible($ipBlocked))->toBeTrue()
        ->and(reputationEligible($mailcomBlocked))->toBeTrue()
        ->and(reputationEligible($orgBlocked))->toBeFalse()
        ->and(reputationEligible($manual))->toBeFalse()
        ->and(reputationEligible($userUnknown))->toBeFalse()
        ->and(reputationEligible($complained))->toBeFalse()
        ->and(EmailSuppression::query()->count())->toBe(6);
});

it('refuses to run when no sending IP is configured', function (): void {
    config()->set('edugames.mail.sending_ips', []);

    $user = reputationRecipient('no-config@example.test');
    app(EmailAudienceResolver::class)->suppress($user->email, EmailSuppression::REASON_BOUNCE, OUTLOOK_IP_REFUSAL);

    $this->artisan('notifications:release-sender-blocked-suppressions --apply')->assertExitCode(1);

    expect(EmailSuppression::query()->value('reason'))->toBe(EmailSuppression::REASON_BOUNCE);
});
