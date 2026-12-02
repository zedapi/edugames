<?php

use App\Enums\EmailNotificationCategory;
use App\Jobs\FanOutNotificationRecipientsJob;
use App\Jobs\SendEmailForRecipientJob;
use App\Models\EmailSuppression;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Models\UserEmailPreference;
use App\Services\Notifications\EmailAudienceResolver;
use App\Support\EmailBounceToken;
use App\Support\EmailUnsubscribeLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mime\Email;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

function emailAudience(): EmailAudienceResolver
{
    return app(EmailAudienceResolver::class);
}

function mailableUser(array $attributes = []): User
{
    $user = User::factory()->create($attributes);

    // `??` reads a supplied null as "not supplied", so asking for an unverified account
    // handed back a verified one — a fixture that writes what production would not.
    $user->forceFill([
        'email_verified_at' => array_key_exists('email_verified_at', $attributes)
            ? $attributes['email_verified_at']
            : now(),
        'is_ban' => array_key_exists('is_ban', $attributes) ? $attributes['is_ban'] : false,
    ])->save();

    return $user->fresh();
}

function eligibleIds(EmailNotificationCategory $category): array
{
    return emailAudience()
        ->eligible(User::query(), $category)
        ->pluck('users.id')
        ->map(fn ($id): int => (int) $id)
        ->all();
}

it('includes an account with no preference row in an opt-out category', function (): void {
    $user = mailableUser();

    expect(eligibleIds(EmailNotificationCategory::Updates))->toContain($user->getKey())
        ->and(emailAudience()->allows($user, EmailNotificationCategory::Updates))->toBeTrue();
});

it('includes an account with no preference row in every broadcastable category', function (): void {
    $user = mailableUser();

    foreach (EmailNotificationCategory::broadcastable() as $category) {
        expect(eligibleIds($category))->toContain($user->getKey())
            ->and(emailAudience()->allows($user, $category))->toBeTrue();
    }
});

/**
 * The categories are what makes an unsubscribe honest: a refusal of one must
 * neither take the other two with it nor leave the refused one running.
 */
it('keeps an unsubscribe inside the one category it was made for', function (): void {
    $user = mailableUser();
    emailAudience()->unsubscribe($user, EmailNotificationCategory::Promotions, UserEmailPreference::SOURCE_UNSUBSCRIBE_LINK);
    $user = $user->fresh();

    expect(eligibleIds(EmailNotificationCategory::Promotions))->not->toContain($user->getKey())
        ->and(emailAudience()->allows($user, EmailNotificationCategory::Promotions))->toBeFalse()
        ->and(eligibleIds(EmailNotificationCategory::Updates))->toContain($user->getKey())
        ->and(emailAudience()->allows($user, EmailNotificationCategory::Updates))->toBeTrue()
        ->and(eligibleIds(EmailNotificationCategory::Social))->toContain($user->getKey())
        ->and(emailAudience()->allows($user, EmailNotificationCategory::Social))->toBeTrue();
});

it('keeps an account that recorded an explicit subscription in the audience', function (): void {
    $user = mailableUser();
    emailAudience()->subscribe($user, EmailNotificationCategory::Promotions, UserEmailPreference::SOURCE_PROFILE);

    expect(eligibleIds(EmailNotificationCategory::Promotions))->toContain($user->getKey())
        ->and(emailAudience()->allows($user->fresh(), EmailNotificationCategory::Promotions))->toBeTrue();
});

/**
 * An unreadable category resolving to Transactional would send bulk mail with
 * no unsubscribe link and no bulk headers.
 */
it('never resolves an unreadable category to transactional', function (): void {
    expect(EmailNotificationCategory::normalize('nonsense'))->toBe(EmailNotificationCategory::Promotions)
        ->and(EmailNotificationCategory::normalize(null))->toBe(EmailNotificationCategory::Promotions)
        ->and(EmailNotificationCategory::normalize('')->isBulk())->toBeTrue();
});

it('drops an unsubscribed account from the opt-out audience', function (): void {
    $user = mailableUser();
    emailAudience()->unsubscribe($user, EmailNotificationCategory::Updates, UserEmailPreference::SOURCE_PROFILE);

    expect(eligibleIds(EmailNotificationCategory::Updates))->not->toContain($user->getKey())
        ->and(emailAudience()->allows($user->fresh(), EmailNotificationCategory::Updates))->toBeFalse();
});

it('never bulk-mails an unverified, banned or suppressed address', function (): void {
    $unverified = User::factory()->create();
    $unverified->forceFill(['email_verified_at' => null])->save();

    $banned = mailableUser();
    $banned->forceFill(['is_ban' => true])->save();

    $suppressed = mailableUser();
    emailAudience()->suppress($suppressed->email, EmailSuppression::REASON_BOUNCE);

    $eligible = eligibleIds(EmailNotificationCategory::Updates);

    expect($eligible)->not->toContain($unverified->getKey())
        ->and($eligible)->not->toContain($banned->getKey())
        ->and($eligible)->not->toContain($suppressed->getKey())
        ->and(emailAudience()->allows($suppressed->fresh(), EmailNotificationCategory::Updates))->toBeFalse();
});

/**
 * Mailbox scanners follow every link in a message. A GET that unsubscribed
 * would silently drop people who never clicked.
 */
it('does not unsubscribe on a GET of the unsubscribe link', function (): void {
    $user = mailableUser();
    $url = EmailUnsubscribeLink::url($user, EmailNotificationCategory::Updates);

    $this->get($url)->assertOk();

    expect(emailAudience()->allows($user->fresh(), EmailNotificationCategory::Updates))->toBeTrue();
});

it('unsubscribes on a one-click POST with no session or CSRF token', function (): void {
    $user = mailableUser();
    $url = EmailUnsubscribeLink::url($user, EmailNotificationCategory::Updates);

    $this->post($url, ['List-Unsubscribe' => 'One-Click'])->assertOk();

    expect(emailAudience()->allows($user->fresh(), EmailNotificationCategory::Updates))->toBeFalse()
        ->and(UserEmailPreference::query()
            ->where('user_id', $user->getKey())
            ->where('category', EmailNotificationCategory::Updates->value)
            ->value('state'))->toBe(UserEmailPreference::STATE_UNSUBSCRIBED);
});

it('refuses an unsigned or tampered unsubscribe request', function (): void {
    $user = mailableUser();

    $this->post('/email/unsubscribe/'.$user->getKey().'/updates')->assertForbidden();

    $other = mailableUser();
    $url = EmailUnsubscribeLink::url($user, EmailNotificationCategory::Updates);
    $tampered = str_replace('/'.$user->getKey().'/', '/'.$other->getKey().'/', $url);

    $this->post($tampered)->assertForbidden();

    expect(emailAudience()->allows($other->fresh(), EmailNotificationCategory::Updates))->toBeTrue();
});

it('refuses an unsubscribe link for a category that is never broadcast', function (): void {
    $user = mailableUser();
    $url = \Illuminate\Support\Facades\URL::signedRoute('email.unsubscribe', [
        'user' => $user->getKey(),
        'category' => EmailNotificationCategory::Transactional->value,
    ]);

    $this->get($url)->assertNotFound();
});

it('carries one-click unsubscribe headers on bulk mail only', function (): void {
    $user = mailableUser();

    $bulk = EmailUnsubscribeLink::headers($user, EmailNotificationCategory::Promotions);
    $transactional = EmailUnsubscribeLink::headers($user, EmailNotificationCategory::Transactional);

    expect($bulk)->toHaveKey('List-Unsubscribe')
        ->and($bulk['List-Unsubscribe-Post'])->toBe('List-Unsubscribe=One-Click')
        ->and($bulk['Precedence'])->toBe('bulk')
        ->and($transactional)->toBe([]);
});

it('keeps an immutable event beside every preference write', function (): void {
    $user = mailableUser();

    emailAudience()->subscribe($user, EmailNotificationCategory::Promotions, UserEmailPreference::SOURCE_PROFILE);
    emailAudience()->unsubscribe($user, EmailNotificationCategory::Promotions, UserEmailPreference::SOURCE_UNSUBSCRIBE_LINK);

    $events = emailAudience()->history($user);

    expect(UserEmailPreference::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and($events)->toHaveCount(2)
        ->and($events->first()->state)->toBe(UserEmailPreference::STATE_UNSUBSCRIBED)
        ->and($events->last()->state)->toBe(UserEmailPreference::STATE_SUBSCRIBED)
        ->and($events->first()->accepted_at)->not->toBeNull();
});

it('recognises a refusal the account holder made themselves', function (): void {
    $user = mailableUser();

    expect(emailAudience()->isSelfUnsubscribed($user, EmailNotificationCategory::Updates))->toBeFalse();

    emailAudience()->unsubscribe($user, EmailNotificationCategory::Updates, UserEmailPreference::SOURCE_ADMIN);
    expect(emailAudience()->isSelfUnsubscribed($user, EmailNotificationCategory::Updates))->toBeFalse();

    emailAudience()->unsubscribe($user, EmailNotificationCategory::Updates, UserEmailPreference::SOURCE_UNSUBSCRIBE_LINK);
    expect(emailAudience()->isSelfUnsubscribed($user, EmailNotificationCategory::Updates))->toBeTrue();
});

/**
 * The footer used to tell every recipient they had subscribed. Nobody subscribes
 * to an opt-out category — eligibility there is the absence of a refusal — so no
 * broadcastable category may claim one, and each carries its own way out.
 */
it('states the real basis in the footer of every broadcastable category', function (): void {
    $user = mailableUser();

    $render = function (EmailNotificationCategory $category) use ($user): string {
        return (new App\Mail\Notifications\BroadcastNotificationMail(
            'Subject', 'Preheader', 'Hello', '<p>Body</p>', 'Body', null, null,
            App\Support\EmailUnsubscribeLink::url($user, $category),
            'en', $category, 'ref.1', [],
        ))->render();
    };

    foreach (EmailNotificationCategory::broadcastable() as $category) {
        expect($render($category))
            ->toContain(__('notifications.email.category_note_opt_out', ['category' => $category->label('en')], 'en'))
            ->toContain(__('notifications.email.unsubscribe', [], 'en'));
    }
});

it('names the category in the recipient language, not the sender one', function (): void {
    app()->setLocale('uz');

    expect(EmailNotificationCategory::Promotions->label('en'))
        ->toBe(__('notifications.email_categories.promotions', [], 'en'))
        ->and(EmailNotificationCategory::Promotions->label('en'))
        ->not->toBe(EmailNotificationCategory::Promotions->label('uz'));
});

it('suppresses the account a hard bounce or complaint webhook reports', function (): void {
    config()->set('edugames.notifications.email.webhook_secret', 'test-secret');
    $bounced = mailableUser();
    $complained = mailableUser();
    $delivered = mailableUser();

    $this->postJson('/webhooks/email-events', [
        ['event' => 'hard_bounce', 'token' => EmailBounceToken::mint($bounced)],
        ['event' => 'spam', 'token' => EmailBounceToken::mint($complained)],
        ['event' => 'delivered', 'token' => EmailBounceToken::mint($delivered)],
    ], ['X-Webhook-Secret' => 'test-secret'])->assertOk()->assertJson(['suppressed' => 2]);

    $eligible = eligibleIds(EmailNotificationCategory::Updates);

    expect($eligible)->not->toContain($bounced->getKey())
        ->and($eligible)->not->toContain($complained->getKey())
        ->and($eligible)->toContain($delivered->getKey())
        ->and(EmailSuppression::query()->count())->toBe(2);
});

/**
 * A bounce mailbox accepts mail from anyone, so the address a delivery report
 * names is written by whoever sent the report. The envelope token minted at
 * send time is the only part of a report that identifies a recipient this
 * platform actually mailed, and a report carrying none suppresses nobody.
 */
it('suppresses nobody for a feedback event with no valid envelope token', function (): void {
    config()->set('edugames.notifications.email.webhook_secret', 'test-secret');
    $victim = mailableUser();
    $token = (string) EmailBounceToken::mint($victim);
    $mac = substr($token, -16);
    $tampered = substr($token, 0, -16).($mac[0] === '0' ? '1' : '0').substr($mac, 1);

    $this->postJson('/webhooks/email-events', [
        ['event' => 'hard_bounce', 'email' => $victim->email],
        ['event' => 'hard_bounce'],
        ['event' => 'hard_bounce', 'token' => ''],
        ['event' => 'hard_bounce', 'token' => $victim->getKey()],
        ['event' => 'hard_bounce', 'token' => $tampered],
    ], ['X-Webhook-Secret' => 'test-secret'])
        ->assertOk()
        ->assertJson(['suppressed' => 0, 'unattributed' => 5]);

    expect(EmailSuppression::query()->count())->toBe(0)
        ->and(eligibleIds(EmailNotificationCategory::Updates))->toContain($victim->getKey());
});

/**
 * A token outlives the address it was minted for. A report that arrives after
 * the account moved describes a mailbox it no longer holds, so acting on it
 * would suppress the new address on the strength of the old one's bounce.
 */
it('suppresses nobody for a token minted before the account changed address', function (): void {
    config()->set('edugames.notifications.email.webhook_secret', 'test-secret');
    $user = mailableUser(['email' => 'old@example.test']);
    $token = EmailBounceToken::mint($user);

    $user->forceFill(['email' => 'new@example.test'])->save();

    $this->postJson('/webhooks/email-events', [['event' => 'hard_bounce', 'token' => $token]], [
        'X-Webhook-Secret' => 'test-secret',
    ])->assertOk()->assertJson(['suppressed' => 0, 'unattributed' => 1]);

    expect(EmailSuppression::query()->count())->toBe(0)
        ->and(eligibleIds(EmailNotificationCategory::Updates))->toContain($user->getKey());
});

/**
 * The other half of the same trace: without the token on the way out, every
 * report on the way back is unattributable and the suppression list stays empty.
 */
it('carries the recipient token on the envelope sender of an outgoing message', function (): void {
    config()->set('mail.return_path.address', 'bounce@edugames.test');
    $user = mailableUser(['email' => 'reader@example.test']);

    $message = (new Email)
        ->from('admin@edugames.test')
        ->to($user->email)
        ->subject('Yangiliklar')
        ->text('body');

    (new App\Listeners\ApplyMailReturnPath)->handle(new MessageSending($message));

    $returnPath = (string) $message->getReturnPath()?->getAddress();
    $token = substr($returnPath, strlen('bounce+'), -strlen('@edugames.test'));

    expect($returnPath)->toBe('bounce+'.EmailBounceToken::mint($user).'@edugames.test')
        ->and(EmailBounceToken::resolve($token)?->getKey())->toBe($user->getKey());
});

it('refuses an email feedback webhook without the shared secret', function (): void {
    config()->set('edugames.notifications.email.webhook_secret', 'test-secret');

    $this->postJson('/webhooks/email-events', [['event' => 'hard_bounce', 'token' => 'a.b.c']])
        ->assertForbidden();

    $this->postJson('/webhooks/email-events', [['event' => 'hard_bounce', 'token' => 'a.b.c']], [
        'X-Webhook-Secret' => 'wrong',
    ])->assertForbidden();

    expect(EmailSuppression::query()->count())->toBe(0);
});

it('closes the feedback webhook entirely when no secret is configured', function (): void {
    config()->set('edugames.notifications.email.webhook_secret', null);

    $this->postJson('/webhooks/email-events', [['event' => 'hard_bounce', 'token' => 'a.b.c']])
        ->assertNotFound();
});

it('releases a send back to the queue once the per-minute ceiling is spent', function (): void {
    config()->set('edugames.notifications.email.per_minute', 2);
    config()->set('edugames.notifications.email.daily_limit', 100);

    $budget = app(App\Services\Notifications\BroadcastSendBudget::class);

    expect($budget->claim())->toBeNull()
        ->and($budget->claim())->toBeNull()
        // Third in the same minute is refused, and the wait never exceeds the minute.
        ->and($budget->claim())->toBeGreaterThan(0)
        ->and($budget->claim())->toBeLessThanOrEqual(60);
});

/**
 * The warm-up dial. One IP that has only sent transactional volume cannot send
 * the whole list on day one without earning a rate deferral.
 */
it('stops the run at the daily ceiling and waits for the next day', function (): void {
    config()->set('edugames.notifications.email.per_minute', 1000);
    config()->set('edugames.notifications.email.daily_limit', 3);

    $budget = app(App\Services\Notifications\BroadcastSendBudget::class);

    foreach (range(1, 3) as $ignored) {
        expect($budget->claim())->toBeNull();
    }

    expect($budget->claim())->toBeGreaterThanOrEqual(60)
        ->and($budget->sentToday())->toBe(3)
        ->and($budget->remainingToday())->toBe(0);
});

it('spends no budget on a refused claim', function (): void {
    config()->set('edugames.notifications.email.per_minute', 1);
    config()->set('edugames.notifications.email.daily_limit', 10);

    $budget = app(App\Services\Notifications\BroadcastSendBudget::class);
    $budget->claim();
    $budget->claim();
    $budget->claim();

    expect($budget->sentToday())->toBe(1);
});

/**
 * Withdrawing the privacy consent freezes the account. Marketing that keeps arriving at
 * an account the subject has stopped is the case this closes.
 */
it('releases an account from a suppression once it moves to a clean address', function (): void {
    $user = mailableUser(['email' => 'bounced@example.test']);

    emailAudience()->suppress('bounced@example.test', EmailSuppression::REASON_BOUNCE);

    expect(eligibleIds(EmailNotificationCategory::Updates))->not->toContain($user->getKey());

    $user->forceFill(['email' => 'clean@example.test'])->save();

    expect(eligibleIds(EmailNotificationCategory::Updates))->toContain($user->fresh()->getKey())
        ->and(emailAudience()->allows($user->fresh(), EmailNotificationCategory::Updates))->toBeTrue()
        ->and(EmailSuppression::suppresses('bounced@example.test'))->toBeTrue();
});

it('excludes an account that registers on an already suppressed address', function (): void {
    emailAudience()->suppress('known-bad@example.test', EmailSuppression::REASON_COMPLAINT);

    $user = mailableUser(['email' => 'known-bad@example.test']);

    expect(eligibleIds(EmailNotificationCategory::Updates))->not->toContain($user->getKey())
        ->and(emailAudience()->allows($user, EmailNotificationCategory::Updates))->toBeFalse();
});

it('excludes an account that moves onto an already suppressed address', function (): void {
    emailAudience()->suppress('taken-bad@example.test', EmailSuppression::REASON_BOUNCE);

    $user = mailableUser(['email' => 'fine@example.test']);

    expect(eligibleIds(EmailNotificationCategory::Updates))->toContain($user->getKey());

    $user->forceFill(['email' => 'taken-bad@example.test'])->save();

    expect(eligibleIds(EmailNotificationCategory::Updates))->not->toContain($user->fresh()->getKey());
});

/**
 * The in-app audience is the wider set. Without the same eligibility rule at fan-out, the
 * queue carries one job per account that exists only to write a suppressed attempt row,
 * and the number the admin approved is produced by a different rule from the number that
 * leaves. The send-time `allows()` check stays: it is the freshness re-check, not this.
 */
it('queues an email job only for the accounts the admin preview counted', function (): void {
    config()->set('edugames.notifications.email.broadcast_enabled', true);
    config()->set('edugames.notifications.email.broadcast_frozen', false);
    config()->set('mail.return_path.address', 'bounce@edugames.uz');
    config()->set('edugames.notifications.email.webhook_secret', 'feedback-secret');

    $mailable = mailableUser();
    $unverified = mailableUser(['email_verified_at' => null]);
    $unsubscribed = mailableUser();

    emailAudience()->unsubscribe($unsubscribed, EmailNotificationCategory::Updates, UserEmailPreference::SOURCE_PROFILE);

    $notification = Notification::query()->create([
        'sender_type' => Notification::SENDER_TYPE_SYSTEM,
        'type' => 'info',
        'title' => 'Fan-out audience',
        'message' => 'Fan-out audience body',
        'params' => ['delivery' => ['email' => true, 'email_category' => EmailNotificationCategory::Updates->value]],
        'created_at' => now(),
    ]);

    Queue::fake();

    $actor = mailableUser();

    (new FanOutNotificationRecipientsJob($notification->getKey(), 'broadcast', null, (int) $actor->getKey()))->handle();

    // Everyone gets the bell.
    expect(NotificationRecipient::query()->where('notification_id', $notification->getKey())->count())
        ->toBeGreaterThanOrEqual(3);

    $mailed = [];
    Queue::assertPushed(SendEmailForRecipientJob::class, function (SendEmailForRecipientJob $job) use (&$mailed): bool {
        $id = (new ReflectionProperty($job, 'recipientId'))->getValue($job);
        $mailed[] = (int) (NotificationRecipient::query()->find($id)?->user_id ?? 0);

        return true;
    });

    expect($mailed)->toContain($mailable->getKey())
        ->and($mailed)->not->toContain($unverified->getKey())
        ->and($mailed)->not->toContain($unsubscribed->getKey());
});
