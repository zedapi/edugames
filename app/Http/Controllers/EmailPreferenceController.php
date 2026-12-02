<?php

namespace App\Http\Controllers;

use App\Enums\EmailNotificationCategory;
use App\Models\User;
use App\Models\UserEmailPreference;
use App\Services\Notifications\EmailAudienceResolver;
use App\Support\Localization;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The unsubscribe endpoint reached from a bulk e-mail.
 *
 * GET only shows the confirmation, because mailbox scanners and link previewers
 * follow every URL in a message and would otherwise unsubscribe people who
 * never clicked. POST is the RFC 8058 one-click target and does the write.
 */
class EmailPreferenceController extends Controller
{
    public function __construct(
        private readonly EmailAudienceResolver $audience,
    ) {}

    public function show(Request $request, int $user, string $category): View
    {
        [$account, $resolved] = $this->resolve($user, $category);

        return $this->page($request, $account, $resolved);
    }

    public function unsubscribe(Request $request, int $user, string $category): View
    {
        [$account, $resolved] = $this->resolve($user, $category);

        $this->audience->unsubscribe($account, $resolved, UserEmailPreference::SOURCE_UNSUBSCRIBE_LINK);

        Log::info('notifications.email.unsubscribed', [
            'user_id' => $account->getKey(),
            'category' => $resolved->value,
            'one_click' => $request->input('List-Unsubscribe') === 'One-Click',
        ]);

        return $this->page($request, $account->fresh() ?? $account, $resolved, justChanged: true);
    }

    /**
     * The account holder's own surface, reachable without a message in hand.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function categoriesFor(User $user): array
    {
        $states = app(EmailAudienceResolver::class)->states($user);
        // The page locale, not the account one: these labels render on the profile the
        // holder is looking at now. The stored locale stays the mail's, not the page's.
        $locale = Localization::normalize(app()->getLocale()) ?? Localization::defaultLocale();

        return array_map(fn (EmailNotificationCategory $category): array => [
            'value' => $category->value,
            'label' => $category->label($locale),
            'description' => $category->description($locale),
            // Every bulk category is opt-out, so an unrecorded one is subscribed — the
            // same reading `allows()` and the unsubscribe page take. A `false` here showed
            // the holder a refusal they never made while the mailer still counted them in.
            'subscribed' => $states[$category->value] ?? true,
        ], EmailNotificationCategory::broadcastable());
    }

    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();

        if (! $user instanceof User) {
            throw new NotFoundHttpException;
        }

        $wanted = collect($request->input('categories', []))
            ->filter(fn (mixed $value): bool => is_string($value) && EmailNotificationCategory::isBroadcastable($value))
            ->values()
            ->all();

        $before = $this->audience->states($user);

        // Only a changed category is written: `record()` overwrites `accepted_at` and the
        // provenance, and appends an event row, so rewriting an unchanged value would move
        // the date of a decision the holder made earlier and forge an extra event.
        foreach (EmailNotificationCategory::broadcastable() as $category) {
            $subscribed = in_array($category->value, $wanted, true);

            if ($subscribed === ($before[$category->value] ?? null)) {
                continue;
            }

            $subscribed
                ? $this->audience->subscribe($user, $category, UserEmailPreference::SOURCE_PROFILE)
                : $this->audience->unsubscribe($user, $category, UserEmailPreference::SOURCE_PROFILE);
        }

        $locale = $this->locale($user);

        return redirect()
            ->to(Localization::path('/profile', $locale).'#email-preferences')
            ->with('status', __('profile.email_preferences_saved', [], $locale));
    }

    public function resubscribe(Request $request, int $user, string $category): View
    {
        [$account, $resolved] = $this->resolve($user, $category);

        $this->audience->subscribe($account, $resolved, UserEmailPreference::SOURCE_UNSUBSCRIBE_LINK);

        // The recipient arrived from a mailbox and is almost never logged in, so a redirect
        // to any authenticated surface answers a confirmed action with a login form.
        return $this->page($request, $account->fresh() ?? $account, $resolved, justChanged: true);
    }

    /**
     * One builder for all three states, so the page cannot say one thing after a GET and
     * another after the write that follows it.
     *
     * `subscribed` is the account holder's own choice for this category and never
     * `allows()`: that also answers false for an unverified, banned, bounced or
     * consent-withdrawn address — a `withdrawn_at` row from before O-112, which nothing
     * writes any more and `allows()` still honours — which would show a subscribed reader
     * as unsubscribed and offer them a re-subscribe that changes nothing.
     */
    private function page(
        Request $request,
        User $account,
        EmailNotificationCategory $category,
        bool $justChanged = false,
    ): View {
        $locale = $this->locale($account);

        // The document language, the title and the consent banner all render at the
        // application locale; without this the body speaks the account's language and the
        // page around it speaks the request's.
        App::setLocale($locale);

        return view('pages.email.unsubscribe', [
            'user' => $account,
            'category' => $category,
            'locale' => $locale,
            'confirmUrl' => URL::signedRoute('email.unsubscribe.confirm', [
                'user' => $account->getKey(),
                'category' => $category->value,
            ]),
            'profileUrl' => Localization::path('/profile', $locale).'#email-preferences',
            'maskedEmail' => self::maskEmail((string) $account->email),
            'subscribed' => $this->audience->states($account)[$category->value] ?? true,
            'justChanged' => $justChanged,
        ]);
    }

    /**
     * The page is reachable by anyone holding the signed link, so it names the address it
     * is acting on only far enough to be recognisable by its owner.
     */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        if ($local === '' || $domain === '') {
            return '';
        }

        $visible = mb_substr($local, 0, 1);
        $masked = $visible.str_repeat('*', max(1, mb_strlen($local) - 1));

        return $masked.'@'.$domain;
    }

    /**
     * @return array{0: User, 1: EmailNotificationCategory}
     */
    private function resolve(int $user, string $category): array
    {
        if (! EmailNotificationCategory::isBroadcastable($category)) {
            throw new NotFoundHttpException;
        }

        $account = User::query()->find($user);

        if (! $account instanceof User) {
            throw new NotFoundHttpException;
        }

        return [$account, EmailNotificationCategory::normalize($category)];
    }

    private function locale(User $user): string
    {
        return Localization::normalize((string) $user->preferredLocale()) ?? Localization::defaultLocale();
    }
}
