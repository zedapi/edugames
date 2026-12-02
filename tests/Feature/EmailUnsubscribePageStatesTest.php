<?php

use App\Enums\EmailNotificationCategory;
use App\Http\Controllers\EmailPreferenceController;
use App\Models\EmailSuppression;
use App\Models\User;
use App\Models\UserEmailPreference;
use App\Services\Notifications\EmailAudienceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

function unsubscribeUser(array $attributes = []): User
{
    $user = User::factory()->create($attributes);
    $user->forceFill(['email_verified_at' => now(), 'is_ban' => false])->save();

    return $user->fresh();
}

function unsubscribeUrl(User $user, string $route = 'email.unsubscribe'): string
{
    return URL::signedRoute($route, [
        'user' => $user->getKey(),
        'category' => EmailNotificationCategory::Updates->value,
    ]);
}

it('confirms the write instead of leaving the page unchanged', function (): void {
    $user = unsubscribeUser();

    $this->get(unsubscribeUrl($user))
        ->assertOk()
        ->assertDontSee(__('notifications.email.unsubscribed_status'));

    $this->post(unsubscribeUrl($user, 'email.unsubscribe.confirm'))
        ->assertOk()
        ->assertSee(__('notifications.email.unsubscribed_status'))
        ->assertSee(__('notifications.email.unsubscribed_title'));
});

/**
 * The recipient arrived from a mailbox and is almost never logged in; a redirect to any
 * authenticated surface answered a confirmed action with a login form.
 */
it('keeps a logged-out reader on the page after subscribing again', function (): void {
    $user = unsubscribeUser();
    app(EmailAudienceResolver::class)
        ->unsubscribe($user, EmailNotificationCategory::Updates, UserEmailPreference::SOURCE_UNSUBSCRIBE_LINK);

    $this->post(unsubscribeUrl($user, 'email.resubscribe'))
        ->assertOk()
        ->assertSee(__('notifications.email.resubscribed_status'));

    expect(app(EmailAudienceResolver::class)->states($user->fresh())[EmailNotificationCategory::Updates->value])
        ->toBeTrue();
});

/**
 * `allows()` also answers false for a bounced, banned or consent-withdrawn address — a
 * `withdrawn_at` row from before O-112, which nothing writes any more and `allows()` still
 * honours — which showed a subscribed reader as unsubscribed and offered a re-subscribe that
 * changed nothing.
 */
it('reports the reader own choice, not whether the address is deliverable', function (): void {
    $user = unsubscribeUser(['email' => 'bounced-page@example.test']);
    app(EmailAudienceResolver::class)->suppress('bounced-page@example.test', EmailSuppression::REASON_BOUNCE);

    $this->get(unsubscribeUrl($user))
        ->assertOk()
        ->assertSee(__('notifications.email.unsubscribe_action'))
        ->assertDontSee(__('notifications.email.resubscribe_action'));
});

it('answers a tampered signature with the translated page, not the framework refusal', function (): void {
    $user = unsubscribeUser();

    $this->get(unsubscribeUrl($user).'x')
        ->assertForbidden()
        ->assertSee(__('notifications.email.link_expired_title'));
});

it('names the address it is acting on without printing it in full', function (): void {
    $user = unsubscribeUser(['email' => 'recipient@example.test']);

    $this->get(unsubscribeUrl($user))
        ->assertOk()
        ->assertSee('r********@example.test')
        ->assertDontSee('recipient@example.test');
});

it('masks a single-character local part', function (): void {
    expect(EmailPreferenceController::maskEmail('a@example.test'))->toBe('a*@example.test')
        ->and(EmailPreferenceController::maskEmail('not-an-address'))->toBe('');
});
