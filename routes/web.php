<?php

use App\Http\Controllers\AdminImpersonationController;
use App\Http\Controllers\Api\BarabanRosterController;
use App\Http\Controllers\Api\V1\HomeCardEventController;
use App\Http\Controllers\Api\V1\LibraryReaderController;
use App\Http\Controllers\Api\V1\LocalePreferenceController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\ConfirmPasswordController;
use App\Http\Controllers\Auth\GoogleAuthController;
use App\Http\Controllers\Billing\CardTokenController;
use App\Http\Controllers\Billing\CheckoutController;
use App\Http\Controllers\Billing\LemonSqueezySubscriptionController;
use App\Http\Controllers\Billing\PaymentHistoryController;
use App\Http\Controllers\Billing\PaymentReceiptController;
use App\Http\Controllers\Billing\PremiumOfferController;
use App\Http\Controllers\Billing\ProviderInvoiceController;
use App\Http\Controllers\Billing\TeamCheckoutController;
use App\Http\Controllers\BlogController;
use App\Http\Controllers\CdnMediaWebhookController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Referrals\ReferralDashboardController;
use App\Http\Controllers\Referrals\ReferralLinkController;
use App\Http\Controllers\EmailEventWebhookController;
use App\Http\Controllers\EmailPreferenceController;
use App\Http\Controllers\FreeGameController;
use App\Http\Controllers\FreeGameRankingController;
use App\Http\Controllers\GameContentController;
use App\Http\Controllers\GameHubController;
use App\Http\Controllers\GameMediaController;
use App\Http\Controllers\GamePlayController;
use App\Http\Controllers\GuestGateController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\Legal\ConsentController;
use App\Http\Controllers\Legal\LegalArchiveController;
use App\Http\Controllers\LibraryController;
use App\Http\Controllers\LibraryCoverThumbnailController;
use App\Http\Controllers\LessonController;
use App\Http\Controllers\LessonEventController;
use App\Http\Controllers\LessonPresentController;
use App\Http\Controllers\LessonRatingController;
use App\Http\Controllers\MathsController;
use App\Http\Controllers\Manage\BlogCategoryManagementController;
use App\Http\Controllers\Manage\BlogManagementController;
use App\Http\Controllers\Manage\VideoLessonManagementController;
use App\Http\Controllers\MaterialController;
use App\Http\Controllers\MediaImageController;
use App\Http\Controllers\MyGamesController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OnlineGameController;
use App\Http\Controllers\OnlineQuizController;
use App\Http\Controllers\Organizations\OrganizationDashboardController;
use App\Http\Controllers\Organizations\OrganizationInvoiceController;
use App\Http\Controllers\Organizations\OrganizationJoinController;
use App\Http\Controllers\Organizations\OrganizationLeadController;
use App\Http\Controllers\Organizations\OrganizationMemberController;
use App\Http\Controllers\PricingController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\Chess\ChessPageController;
use App\Http\Controllers\SpeechTokenController;
use App\Http\Controllers\SpeedReadingController;
use App\Http\Controllers\SupportController;
use App\Http\Controllers\SupportRefundRequestController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\VideoLessonController;
use App\Services\Lessons\LessonCatalog;
use App\Services\Lessons\LessonNotation;
use App\Services\Maths\MathsContent;
use App\Support\LibrarySupport;
use App\Support\Localization;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');

// Outside the {locale} group on purpose: the code is what a teacher types or pastes, and a
// locale segment in front of it is one more thing to get wrong. The controller redirects to
// the visitor's own locale.
Route::get('/r/{code}', ReferralLinkController::class)
    ->where('code', '[A-Za-z0-9]{1,16}')
    ->middleware('throttle:referral.link')
    ->name('referrals.link');

Route::get('/library/covers/{mediaAsset:uuid}/{width}.webp', LibraryCoverThumbnailController::class)
    ->where('width', '192')
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
        \App\Http\Middleware\RecordVisitorAnalytics::class,
        \App\Http\Middleware\CaptureCampaignAttribution::class,
        \App\Http\Middleware\SyncAuthenticatedDevice::class,
        \App\Http\Middleware\SetLocale::class,
        \App\Http\Middleware\SetRobotsHeader::class,
    ])
    ->middleware([\App\Http\Middleware\ReadOnlyImageSession::class, 'throttle:library.covers'])
    ->name('library.covers.thumb');

// A locale-less inbound link carries its campaign or its intent in the query string, so
// every hop to the localized path keeps it.
$localeRedirect = function (string $path): \Illuminate\Http\RedirectResponse {
    $target = Localization::path($path);
    $query = (string) request()->getQueryString();
    $separator = str_contains($target, '?') ? '&' : '?';

    return redirect()->to($target.($query !== '' ? $separator.$query : ''));
};

Route::get('/', function () use ($localeRedirect) {
    return $localeRedirect('/');
});

Route::get('/auth/google/redirect', [GoogleAuthController::class, 'redirect'])
    ->middleware('throttle:10,1')
    ->name('auth.google.redirect');

Route::post('/auth/google/account-delete', [GoogleAuthController::class, 'startAccountDeletion'])
    ->middleware(['auth', 'throttle:10,1'])
    ->name('auth.google.account-delete');

Route::get('/auth/google/callback', [GoogleAuthController::class, 'callback'])
    ->middleware('throttle:20,1')
    ->name('auth.google.callback');

Route::post('/auth/google/one-tap', [GoogleAuthController::class, 'oneTap'])
    ->middleware(['guest', 'throttle:auth.google.one-tap'])
    ->name('auth.google.one-tap');

require base_path('routes/payment_webhooks.php');

Route::post('/webhooks/telegram', TelegramWebhookController::class)
    ->middleware('throttle:telegram.webhook')
    ->name('telegram.webhook');

Route::post('/webhooks/email-events', EmailEventWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('email.events.webhook');

// Terminal media state from the CDN. The path is signed as-is, and the sender does
// not follow redirects, so it must answer here rather than one hop away.
Route::post('/webhooks/cdn-media', CdnMediaWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('cdn.media.webhook');

// Outside the {locale} prefix: the address lives in an inbox for as long as the
// message does and must keep resolving after any routing or locale change.
Route::get('/email/unsubscribe/{user}/{category}', [EmailPreferenceController::class, 'show'])
    ->middleware(['signed', 'throttle:30,1'])
    ->whereNumber('user')
    ->name('email.unsubscribe');

// RFC 8058 one-click: the mailbox provider posts here with no session and no
// CSRF token, so this exact path is exempt in bootstrap/app.php. The signature
// is what authorises the write.
Route::post('/email/unsubscribe/{user}/{category}', [EmailPreferenceController::class, 'unsubscribe'])
    ->middleware(['signed', 'throttle:30,1'])
    ->whereNumber('user')
    ->name('email.unsubscribe.confirm');

Route::post('/email/resubscribe/{user}/{category}', [EmailPreferenceController::class, 'resubscribe'])
    ->middleware(['signed', 'throttle:30,1'])
    ->whereNumber('user')
    ->name('email.resubscribe');

Route::get('/avatar/{path}', [ProfileController::class, 'avatarFile'])
    ->middleware('signed:relative')
    ->where('path', '.*')
    ->name('avatar.file');

Route::get('/admin-media/users/{user}/avatar/{mediaAsset}', [ProfileController::class, 'adminAvatar'])
    ->middleware('auth:web,admin')
    ->whereNumber(['user', 'mediaAsset'])
    ->name('admin.users.avatar');

// A page left open past the session lifetime posts a token the new session cannot
// match, so the action is dropped. This hands the caller the current session's token
// — the same value Laravel already publishes in the XSRF-TOKEN cookie — so a click
// that arrives after the session was recycled still carries a live token.
Route::get('/session-token', function () {
    return response()
        ->json(['token' => csrf_token()])
        ->header('Cache-Control', 'no-store, private, max-age=0');
})->middleware(['auth', 'throttle:session-token'])->name('session.token');

// Session-backed on purpose: the search service widens the result set with the caller's
// own owner-visible documents, and the throttle budget is keyed on the authenticated id.
Route::get('/api/search', [SearchController::class, 'api'])
    ->middleware('throttle:search')
    ->name('api.search');

Route::prefix('/api/v1')
    ->middleware('auth')
    ->group(base_path('routes/browser_api_v1.php'));

// A set page offers the interface language without moving the reader off the set's one
// address, so a guest's choice has to be written somewhere the next request reads (O-310).
Route::patch('/api/v1/locale', [LocalePreferenceController::class, 'update'])
    ->middleware(['browser.api', 'throttle:locale.update'])
    ->name('api.locale.update');

Route::post('/api/v1/games/{contentSet}/plays', [GamePlayController::class, 'storePlay'])
    ->middleware(['games.refusals:play-count,play', 'browser.api', 'throttle:games.play'])
    ->whereUuid('contentSet')
    ->name('api.games.plays.store');

Route::post('/api/v1/home-cards/events', [HomeCardEventController::class, 'store'])
    ->withoutMiddleware([
        \Illuminate\Session\Middleware\StartSession::class,
        \Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse::class,
        \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
        \App\Http\Middleware\EnsureUserIsNotBanned::class,
        \App\Http\Middleware\RecordVisitorAnalytics::class,
        \App\Http\Middleware\CaptureCampaignAttribution::class,
        \App\Http\Middleware\CaptureReferralTouch::class,
        \App\Http\Middleware\SyncAuthenticatedDevice::class,
        \App\Http\Middleware\SetLocale::class,
        \App\Http\Middleware\SetRobotsHeader::class,
    ])
    ->middleware([
        \App\Http\Middleware\ReadOnlyImageSession::class,
        \App\Http\Middleware\RecallUserReadOnly::class,
        'browser.api',
        'throttle:home-cards.events',
    ])
    ->name('api.home-cards.events.store');

Route::post('/api/v1/blog/{post}/reaction', [\App\Http\Controllers\Api\V1\BlogReactionController::class, 'store'])
    ->middleware(['auth', 'blog.ready', 'browser.api', 'throttle:blog.react'])
    ->whereNumber('post')
    ->name('api.blog.reaction');

Route::get('/api/v1/games/{contentSet}/play-token', [GamePlayController::class, 'playCountToken'])
    ->middleware(['games.refusals:play-count,play_token', 'browser.api', 'throttle:games.play'])
    ->whereUuid('contentSet')
    ->name('api.games.plays.token');

// A guest may read a bounded preview of a published free book (O-358); the full read
// still requires an account, and `LibraryAccessService` decides both. `auth` is replaced
// by `library.preview`, which answers exactly what `auth` did while the preview flag is
// off and has to sit in the same place in the middleware priority list to do it.
// `library.read` and `library.open` are separate buckets on purpose — one reader open is
// a page load *and* a POST, and a shared bucket would charge it twice.
if (! LibrarySupport::isFrozen()) {
    Route::prefix('/api/v1')->group(function (): void {
        Route::post('/library/{book}/open', [LibraryReaderController::class, 'open'])
            ->middleware(['library.enabled', 'library.preview', 'browser.api', 'throttle:library.open'])
            ->name('api.library.open');

        Route::post('/library/{book}/progress', [LibraryReaderController::class, 'progress'])
            ->middleware(['auth', 'browser.api', 'throttle:library.progress'])
            ->name('api.library.progress');

        Route::post('/library/{book}/save', [LibraryReaderController::class, 'save'])
            ->middleware(['auth', 'browser.api', 'throttle:library.save'])
            ->name('api.library.save');
    });
} else {
    Route::any('/api/v1/library/{path?}', static function (): never {
        abort(404);
    })->where('path', '.*');
}

require base_path('routes/realtime_api.php');

$legalRoutes = [
    'offer' => 'public-offer',
    'refund' => 'refund',
    'privacy' => 'privacy',
    'terms' => 'terms',
    'cookies' => 'cookies',
];

$localizedRoutes = function () use ($legalRoutes, $localeRedirect) {
    Route::get('/', HomeController::class)->name('home');

    Route::get('/search', [SearchController::class, 'index'])
        ->middleware('throttle:search')
        ->name('search.index');

    Route::get('/images/{mediaAsset:uuid}', [MediaImageController::class, 'show'])
        ->whereUuid('mediaAsset')
        ->middleware('throttle:media.images')
        ->name('media.images.show');

    foreach ($legalRoutes as $page => $path) {
        Route::get('/'.$path, function () use ($page) {
            return view('pages.legal.show', [
                'page' => $page,
                'title' => __('legal.pages.'.$page.'.title'),
            ]);
        })->name('legal.'.$page);
    }

    // The published archive O-109 asks for: the current text lives at the paths above and is
    // overwritten in place, so these are the only URLs that answer what a document said on the
    // day it was accepted. `{document}` is the key of a document that has a published page,
    // because every archive view links back to the current text of the same document.
    Route::get('/legal/changes', [LegalArchiveController::class, 'changes'])
        ->name('legal.archive.changes');

    Route::get('/legal/{document}/archive', [LegalArchiveController::class, 'index'])
        ->whereIn('document', array_keys($legalRoutes))
        ->name('legal.archive.index');

    Route::get('/legal/{document}/archive/{version}', [LegalArchiveController::class, 'show'])
        ->whereIn('document', array_keys($legalRoutes))
        ->where('version', '[A-Za-z0-9._-]{1,32}')
        ->name('legal.archive.show');

    Route::middleware('auth')->group(function () {
        Route::get('/legal-consent', [ConsentController::class, 'show'])
            ->name('legal.consent.show');

        Route::post('/legal-consent', [ConsentController::class, 'store'])
            ->middleware(['throttle:10,1', 'impersonation.critical'])
            ->name('legal.consent.store');
    });

    Route::get('/about', function () {
        return view('pages.about.show', ['title' => __('about.title')]);
    })->name('about.show');

    Route::get('/faq', function () {
        return view('pages.faq', ['title' => __('faq.title')]);
    })->name('faq.show');

    Route::get('/contact', [ContactController::class, 'show'])
        ->name('contact.show');

    Route::post('/contact', [ContactController::class, 'submit'])
        ->middleware('throttle:6,1,contact')
        ->name('contact.submit');

    Route::get('/dashboard', [DashboardController::class, 'show'])
        ->middleware('auth')
        ->name('dashboard');

    Route::get('/dashboard/invite', ReferralDashboardController::class)
        ->middleware('auth')
        ->name('referrals.invite');

    Route::post('/premium-offer/dismiss', [PremiumOfferController::class, 'dismiss'])
        ->middleware(['auth', 'throttle:billing.premium_offer', 'impersonation.critical'])
        ->name('premium-offer.dismiss');

    Route::get('/my-games', [MyGamesController::class, 'index'])
        ->middleware('auth')
        ->name('games.mine');

    Route::get('/profile', [ProfileController::class, 'show'])
        ->middleware('auth')
        ->name('profile');

    // The withdrawal route that does not require holding a message: the signed
    // links in a broadcast cover one category, this covers all of them.
    Route::post('/email-preferences', [EmailPreferenceController::class, 'update'])
        ->middleware(['auth', 'throttle:20,1', 'impersonation.critical'])
        ->name('email.preferences.update');

    Route::post('/impersonation/leave', [AdminImpersonationController::class, 'leave'])
        ->middleware('auth')
        ->name('impersonation.leave');

    Route::get('/profile/avatar/{mediaAsset}', [ProfileController::class, 'avatar'])
        ->middleware('auth')
        ->whereNumber('mediaAsset')
        ->name('profile.avatar.file');

    Route::get('/blog', [BlogController::class, 'index'])
        ->middleware('blog.ready')
        ->name('blog.index');

    Route::get('/blog/category/{slug}', [BlogController::class, 'category'])
        ->middleware('blog.ready')
        ->name('blog.category');

    Route::get('/blog/{slug}', [BlogController::class, 'show'])
        ->middleware('blog.ready')
        ->name('blog.show');

    Route::get('/lessons', [LessonController::class, 'index'])->name('lessons.index');

    Route::get('/lessons/{slug}', [LessonController::class, 'show'])
        ->where('slug', '[a-z0-9-]+')
        ->name('lessons.show');

    Route::get('/lessons/{slug}/present', LessonPresentController::class)
        ->where('slug', '[a-z0-9-]+')
        ->name('lessons.present');

    Route::post('/lessons/{slug}/rating', LessonRatingController::class)
        ->middleware([\App\Http\Middleware\EnsureLessonRatingEnabled::class, 'auth', 'throttle:lessons.rate', 'impersonation.critical'])
        ->where('slug', '[a-z0-9-]+')
        ->name('lessons.rate');

    Route::post('/lessons/{slug}/event', LessonEventController::class)
        ->middleware('throttle:lessons.event')
        ->where('slug', '[a-z0-9-]+')
        ->name('lessons.event');

    Route::get('/matematika', [MathsController::class, 'index'])->name('maths.index');

    Route::get('/matematika/{slug}', [MathsController::class, 'topic'])
        ->where('slug', '[a-z0-9-]+')
        ->name('maths.topic');

    if (! LibrarySupport::isFrozen()) {
        Route::get('/library', [LibraryController::class, 'index'])
            ->middleware('throttle:library.index')
            ->name('library.index');

        Route::get('/library/{slug}', [LibraryController::class, 'show'])
            ->middleware('throttle:library.index')
            ->name('library.show');

        Route::get('/library/{slug}/read', [LibraryController::class, 'read'])
            ->middleware(['library.enabled', 'library.preview', 'throttle:library.read'])
            ->name('library.read');
    }

    Route::get('/pricing', [PricingController::class, 'index'])
        ->name('pricing.index');

    Route::middleware('auth')->group(function () {
        // The checkout page is retired: every pay action opens the panel in a dialog, and this
        // path survives only to carry old links, the sign-in intent and the provider redirects
        // to the surface that holds the dialog (owner asks 2026-12-04, O-334, O-335).
        Route::get('/checkout', [CheckoutController::class, 'index'])
            ->name('checkout.index');
        Route::get('/checkout/panel', [CheckoutController::class, 'panel'])
            ->middleware(['throttle:billing.checkout_panel', 'checkout.account'])
            ->name('checkout.panel');
        Route::post('/checkout/select', [CheckoutController::class, 'selectPlan'])
            ->middleware(['throttle:billing.checkout', 'impersonation.critical'])
            ->name('checkout.select');
        Route::post('/checkout', [CheckoutController::class, 'store'])
            ->middleware(['throttle:billing.checkout', 'impersonation.critical', 'checkout.account'])
            ->name('checkout.store');
        Route::post('/checkout/resume', [CheckoutController::class, 'resume'])
            ->middleware(['throttle:billing.checkout_resume', 'impersonation.critical', 'checkout.account'])
            ->name('checkout.resume');
        Route::post('/checkout/viewed', [CheckoutController::class, 'viewed'])
            ->middleware(['throttle:billing.checkout_view', 'impersonation.critical'])
            ->name('checkout.viewed');
        Route::post('/checkout/promo', [CheckoutController::class, 'promo'])
            ->middleware(['throttle:billing.promo', 'impersonation.critical', 'checkout.account'])
            ->name('checkout.promo');
        Route::post('/checkout/hold', [CheckoutController::class, 'hold'])
            ->middleware(['throttle:billing.checkout_hold', 'impersonation.critical', 'checkout.account'])
            ->name('checkout.hold');
        Route::post('/checkout/hold/restart', [CheckoutController::class, 'restartHold'])
            ->middleware(['throttle:billing.checkout_hold_restart', 'impersonation.critical', 'checkout.account'])
            ->name('checkout.hold.restart');
        Route::post('/checkout/card/request', [CardTokenController::class, 'request'])
            ->middleware(['throttle:billing.checkout', 'impersonation.critical', 'checkout.account'])
            ->name('checkout.card.request');
        Route::post('/checkout/card/verify', [CardTokenController::class, 'verify'])
            ->middleware(['throttle:billing.checkout', 'impersonation.critical', 'checkout.account'])
            ->name('checkout.card.verify');
        Route::get('/payments', [PaymentHistoryController::class, 'index'])
            ->name('payments.index');
        Route::delete('/payments/cards/{card}', [CardTokenController::class, 'destroy'])
            ->middleware('impersonation.critical')
            ->name('payments.cards.destroy');
        Route::patch('/payments/subscriptions/{subscription}/auto-renew', [CardTokenController::class, 'toggleAutoRenew'])
            ->middleware('impersonation.critical')
            ->name('payments.auto_renew.toggle');
        Route::get('/payments/{payment}/receipt', PaymentReceiptController::class)
            ->whereAlphaNumeric('payment')
            ->name('payments.receipts.download');
        Route::get('/payments/{payment}/provider-invoice', ProviderInvoiceController::class)
            ->whereAlphaNumeric('payment')
            ->middleware(['throttle:billing.provider_link', 'impersonation.critical'])
            ->name('payments.provider_invoice');
        Route::get('/payments/subscriptions/{subscription}/portal', [LemonSqueezySubscriptionController::class, 'portal'])
            ->middleware(['throttle:billing.provider_link', 'impersonation.critical'])
            ->name('payments.subscription.portal');
        Route::post('/payments/subscriptions/{subscription}/cancel', [LemonSqueezySubscriptionController::class, 'cancel'])
            ->middleware(['throttle:billing.provider_link', 'impersonation.critical'])
            ->name('payments.subscription.cancel');
        Route::get('/payments/return/{provider}', [PaymentHistoryController::class, 'providerReturn'])
            ->whereIn('provider', ['paynet', 'click', 'click_card', 'lemon_squeezy'])
            ->name('payments.return');
    });

    // Every organization entry point sits behind the feature flag, so rollback is a
    // flag flip rather than a deploy.
    Route::middleware('organizations.enabled')->group(function () {
        Route::get('/organizations/enquiry', [OrganizationLeadController::class, 'create'])
            ->name('organizations.enquiry.create');
        Route::post('/organizations/enquiry', [OrganizationLeadController::class, 'store'])
            ->middleware('throttle:org.lead')
            ->name('organizations.enquiry.store');

        Route::middleware('auth')->group(function () {
            Route::post('/checkout/team/select', [TeamCheckoutController::class, 'select'])
                ->middleware(['throttle:billing.checkout', 'impersonation.critical'])
                ->name('checkout.team.select');
            Route::get('/checkout/team', [TeamCheckoutController::class, 'index'])
                ->name('checkout.team.index');
            Route::post('/checkout/team', [TeamCheckoutController::class, 'store'])
                ->middleware(['throttle:billing.checkout', 'impersonation.critical'])
                ->name('checkout.team.store');
            Route::post('/checkout/team/invoice', [TeamCheckoutController::class, 'storeInvoice'])
                ->middleware(['throttle:billing.checkout', 'impersonation.critical'])
                ->name('checkout.team.invoice');

            Route::get('/dashboard/organization', [OrganizationDashboardController::class, 'overview'])
                ->name('organization.overview');
            Route::get('/dashboard/organization/members', [OrganizationDashboardController::class, 'members'])
                ->name('organization.members');
            Route::get('/dashboard/organization/usage', [OrganizationDashboardController::class, 'usage'])
                ->name('organization.usage');
            Route::get('/dashboard/organization/usage/export', [OrganizationDashboardController::class, 'exportUsage'])
                ->middleware('throttle:30,1')
                ->name('organization.usage.export');
            Route::get('/dashboard/organization/billing', [OrganizationDashboardController::class, 'billing'])
                ->name('organization.billing');
            Route::get('/dashboard/organization/invoices/{uuid}', OrganizationInvoiceController::class)
                ->whereUuid('uuid')
                ->name('organization.invoices.download');

            Route::post('/dashboard/organization/seats', [OrganizationMemberController::class, 'storeSeats'])
                ->middleware(['throttle:billing.checkout', 'impersonation.critical'])
                ->name('organization.seats.store');
            Route::post('/dashboard/organization/invites', [OrganizationMemberController::class, 'invite'])
                ->middleware(['throttle:org.invites', 'impersonation.critical'])
                ->name('organization.invites.store');
            Route::delete('/dashboard/organization/invites/{invite}', [OrganizationMemberController::class, 'revokeInvite'])
                ->whereNumber('invite')
                ->middleware(['throttle:org.manage', 'impersonation.critical'])
                ->name('organization.invites.destroy');
            Route::post('/dashboard/organization/join-code/rotate', [OrganizationMemberController::class, 'rotateJoinCode'])
                ->middleware(['throttle:org.manage', 'auth.recent', 'impersonation.critical'])
                ->name('organization.join-code.rotate');
            Route::patch('/dashboard/organization/members/{member}', [OrganizationMemberController::class, 'update'])
                ->whereNumber('member')
                ->middleware(['throttle:org.manage', 'auth.recent', 'impersonation.critical'])
                ->name('organization.members.update');
            Route::delete('/dashboard/organization/members/{member}', [OrganizationMemberController::class, 'destroy'])
                ->whereNumber('member')
                ->middleware(['throttle:org.manage', 'auth.recent', 'impersonation.critical'])
                ->name('organization.members.destroy');
            Route::post('/dashboard/organization/join-requests/{joinRequest}/decide', [OrganizationMemberController::class, 'decideJoinRequest'])
                ->whereNumber('joinRequest')
                ->middleware(['throttle:org.manage', 'impersonation.critical'])
                ->name('organization.join-requests.decide');

            // Reading the invitation is not redeeming it, so it carries its own budget:
            // sharing the strict join-code limit would let one teacher opening the page
            // twice lock the rest of a school behind the same NAT out of the flow.
            Route::get('/organizations/join/{token}', [OrganizationJoinController::class, 'show'])
                ->where('token', '[A-Za-z0-9]{20,80}')
                ->middleware('throttle:30,1')
                ->name('organizations.join.show');
            Route::post('/organizations/join/{token}', [OrganizationJoinController::class, 'accept'])
                ->where('token', '[A-Za-z0-9]{20,80}')
                ->middleware(['throttle:org.join', 'impersonation.critical'])
                ->name('organizations.join.accept');
            Route::post('/organizations/join', [OrganizationJoinController::class, 'join'])
                ->middleware(['throttle:org.join', 'impersonation.critical'])
                ->name('organizations.join.store');
            Route::post('/organizations/seat/activate', [OrganizationJoinController::class, 'forfeitPersonal'])
                ->middleware(['throttle:org.manage', 'impersonation.critical'])
                ->name('organizations.seat.activate');
            Route::post('/organizations/leave', [OrganizationMemberController::class, 'leave'])
                ->middleware(['throttle:org.manage', 'auth.recent', 'impersonation.critical'])
                ->name('organizations.leave');
        });
    });

    Route::get('/videos', [VideoLessonController::class, 'index'])
        ->name('videos.index');

    Route::get('/videos/{slug}', [VideoLessonController::class, 'show'])
        ->name('videos.show');

    Route::get('/games', [GameContentController::class, 'index'])
        ->name('games.index');

    Route::get('/materials/shared/{savedItem}', [MaterialController::class, 'shared'])
        ->middleware([\App\Http\Middleware\ValidateSharedMaterialSignature::class, 'throttle:materials.saved'])
        ->whereUuid('savedItem')
        ->name('materials.shared');

    Route::get('/materials/s/{shareToken}', [MaterialController::class, 'sharedByToken'])
        ->middleware('throttle:materials.saved')
        ->where('shareToken', '[A-Za-z0-9\-_]{20,120}')
        ->name('materials.shared.token');

    Route::get('/materials/public', [MaterialController::class, 'publicIndex'])
        ->name('materials.public');

    Route::get('/materials/public/{savedItem}', [MaterialController::class, 'publicShow'])
        ->middleware('throttle:materials.saved')
        ->whereUuid('savedItem')
        ->name('materials.public.show');

    Route::middleware('auth')->group(function () {
        Route::get('/materials', [MaterialController::class, 'index'])
            ->name('materials.index');

        Route::get('/materials/crossword', [MaterialController::class, 'crossword'])
            ->name('materials.crossword');

        Route::get('/materials/crossword/create', [MaterialController::class, 'crosswordCreate'])
            ->name('materials.crossword.create');

        Route::get('/materials/crossword/{savedItem}', [MaterialController::class, 'crosswordShow'])
            ->whereUuid('savedItem')
            ->name('materials.crossword.show');

        Route::get('/materials/worksheet/create', [MaterialController::class, 'worksheetCreate'])
            ->name('materials.worksheet.create');

        Route::get('/materials/worksheet/{savedItem}', [MaterialController::class, 'worksheetShow'])
            ->whereUuid('savedItem')
            ->name('materials.worksheet.show');

        Route::get('/materials/math-crossword/create', [MaterialController::class, 'mathCrosswordCreate'])
            ->name('materials.math-crossword.create');

        Route::get('/materials/math-crossword/{savedItem}', [MaterialController::class, 'mathCrosswordShow'])
            ->whereUuid('savedItem')
            ->name('materials.math-crossword.show');

        Route::get('/materials/topic/create', [MaterialController::class, 'topicCreate'])
            ->name('materials.topic.create');

        Route::get('/materials/topic/{savedItem}', [MaterialController::class, 'topicShow'])
            ->whereUuid('savedItem')
            ->name('materials.topic.show');

        Route::get('/materials/presentation/create', [MaterialController::class, 'presentationCreate'])
            ->name('materials.presentation.create');

        Route::get('/materials/presentation/{savedItem}', [MaterialController::class, 'presentationShow'])
            ->whereUuid('savedItem')
            ->name('materials.presentation.show');

        Route::get('/materials/saved', [MaterialController::class, 'saved'])
            ->name('materials.saved');

        Route::get('/api/baraban/rosters', [BarabanRosterController::class, 'index'])
            ->name('games.baraban.rosters.index');

        Route::post('/api/baraban/rosters', [BarabanRosterController::class, 'store'])
            ->middleware('throttle:games.create')
            ->name('games.baraban.rosters.store');

        Route::put('/api/baraban/rosters/{roster}', [BarabanRosterController::class, 'update'])
            ->middleware('throttle:games.create')
            ->whereUuid('roster')
            ->name('games.baraban.rosters.update');

        Route::delete('/api/baraban/rosters/{roster}', [BarabanRosterController::class, 'destroy'])
            ->whereUuid('roster')
            ->name('games.baraban.rosters.destroy');

        Route::post('/api/baraban/rosters/{roster}/divide', [BarabanRosterController::class, 'divide'])
            ->middleware('throttle:games.play')
            ->whereUuid('roster')
            ->name('games.baraban.rosters.divide');
    });

    Route::get('/games/continue/google', [GuestGateController::class, 'google'])
        ->middleware('throttle:games.play')
        ->name('games.guest-gate.google');

    Route::get('/games/continue/register', [GuestGateController::class, 'register'])
        ->middleware('throttle:games.play')
        ->name('games.guest-gate.register');

    Route::get('/games/continue/login', [GuestGateController::class, 'login'])
        ->middleware('throttle:games.play')
        ->name('games.guest-gate.login');

    Route::get('/games/tug-of-war', [GameHubController::class, 'tugOfWarHub'])
        ->name('games.tug-of-war.hub');

    Route::get('/games/baraban', [GameHubController::class, 'barabanHub'])
        ->name('games.baraban.hub');

    Route::get('/games/match-pairs', [GameHubController::class, 'matchPairsHub'])
        ->name('games.match-pairs.hub');

    Route::get('/games/grouping', [GameHubController::class, 'groupingHub'])
        ->name('games.grouping.hub');

    Route::get('/games/jeopardy', [GameHubController::class, 'jeopardyHub'])
        ->name('games.jeopardy.hub');

    Route::get('/games/tickets', [GameHubController::class, 'ticketsHub'])
        ->name('games.tickets.hub');

    Route::get('/games/true-false', [GameHubController::class, 'trueFalseHub'])
        ->name('games.true-false.hub');

    Route::get('/games/odd-one-out', [GameHubController::class, 'oddOneOutHub'])
        ->name('games.odd-one-out.hub');

    Route::get('/games/online', [OnlineGameController::class, 'show'])
        ->name('games.online');

    Route::get('/games/online/new', [OnlineGameController::class, 'create'])
        ->name('games.online.create');

    Route::get('/games/online/watch', [OnlineGameController::class, 'watch'])
        ->name('games.online.watch');

    Route::get('/games/online/invite/{token}', [OnlineGameController::class, 'invite'])
        ->where('token', '[A-Za-z0-9_-]{8,80}')
        ->name('games.online.invite');

    Route::get('/games/online/{code}', [OnlineGameController::class, 'room'])
        ->where('code', '[0-9]{6}')
        ->name('games.online.room');

    Route::get('/game/online', function (string $locale) {
        $query = (string) request()->getQueryString();

        return redirect()->to(route('games.online', ['locale' => $locale], false).($query !== '' ? '?'.$query : ''), 301);
    });

    Route::get('/games/online-quiz', [OnlineQuizController::class, 'index'])
        ->name('games.online-quiz.hub');

    Route::get('/games/online-quiz/live', [OnlineQuizController::class, 'live'])
        ->name('games.online-quiz.live');

    Route::get('/games/online-quiz/room', [OnlineQuizController::class, 'room'])
        ->name('games.online-quiz.room');

    Route::middleware('auth')->group(function () {
        Route::get('/games/online-quiz/create', [OnlineQuizController::class, 'createSubject'])
            ->middleware('subscription.active', 'throttle:games.create_view')
            ->name('games.online-quiz.subjects.create');

        Route::get('/games/online-quiz/subjects', [OnlineQuizController::class, 'index'])
            ->name('games.online-quiz.subjects.index');

        Route::post('/games/online-quiz/subjects', [OnlineQuizController::class, 'storeSubject'])
            ->middleware('subscription.active', 'throttle:games.create')
            ->name('games.online-quiz.subjects.store');

        Route::get('/games/online-quiz/subjects/{subject}', [OnlineQuizController::class, 'showSubject'])
            ->whereNumber('subject')
            ->name('games.online-quiz.subjects.show');

        Route::get('/games/online-quiz/subjects/{subject}/reports', [OnlineQuizController::class, 'reports'])
            ->whereNumber('subject')
            ->name('games.online-quiz.subjects.reports');

        Route::get('/games/online-quiz/reports', [OnlineQuizController::class, 'hostedReports'])
            ->name('games.online-quiz.reports.index');

        Route::get('/games/online-quiz/reports/{room}', [OnlineQuizController::class, 'hostedReport'])
            ->where('room', '[0-9]{1,18}')
            ->name('games.online-quiz.reports.show');

        Route::delete('/games/online-quiz/reports/{room}', [OnlineQuizController::class, 'destroyHostedReport'])
            ->middleware(['impersonation.critical', 'throttle:games.play'])
            ->where('room', '[0-9]{1,18}')
            ->name('games.online-quiz.reports.destroy');

        Route::post('/games/online-quiz/subjects/{subject}/questions', [OnlineQuizController::class, 'saveQuestion'])
            ->middleware('subscription.active', 'throttle:games.create')
            ->whereNumber('subject')
            ->name('games.online-quiz.questions.store');

        Route::delete('/games/online-quiz/subjects/{subject}/questions/{question}', [OnlineQuizController::class, 'destroyQuestion'])
            ->middleware('subscription.active', 'throttle:games.create')
            ->whereNumber('subject')
            ->whereNumber('question')
            ->name('games.online-quiz.questions.destroy');

        Route::get('/games/online-quiz/subjects/{subject}/edit', [OnlineQuizController::class, 'editSubject'])
            ->middleware('subscription.active')
            ->whereNumber('subject')
            ->name('games.online-quiz.subjects.edit');

        Route::put('/games/online-quiz/subjects/{subject}', [OnlineQuizController::class, 'updateSubject'])
            ->middleware('subscription.active', 'throttle:games.create')
            ->whereNumber('subject')
            ->name('games.online-quiz.subjects.update');

        Route::patch('/games/online-quiz/subjects/{subject}/visibility', [OnlineQuizController::class, 'updateSubjectVisibility'])
            ->middleware('throttle:games.create')
            ->whereNumber('subject')
            ->name('games.online-quiz.subjects.visibility.update');

        Route::patch('/games/online-quiz/subjects/{subject}/meta', [OnlineQuizController::class, 'updateSubjectMeta'])
            ->middleware('subscription.active', 'throttle:games.create')
            ->whereNumber('subject')
            ->name('games.online-quiz.subjects.meta.update');

        Route::delete('/games/online-quiz/subjects/{subject}', [OnlineQuizController::class, 'destroySubject'])
            ->middleware('throttle:games.create')
            ->whereNumber('subject')
            ->name('games.online-quiz.subjects.destroy');
    });

    Route::get('/games/ratings', [FreeGameController::class, 'rankings'])
        ->middleware('throttle:free-games.rankings')
        ->name('games.free.rankings.page');

    Route::get('/games/{game}', [FreeGameController::class, 'show'])
        ->whereIn('game', ['colors', 'flags', 'memory', 'mental-arithmetic'])
        ->name('games.free.show');

    Route::get('/games/create', [GameContentController::class, 'create'])
        ->middleware('auth', 'subscription.active', 'throttle:games.create_view')
        ->name('games.create');

    Route::post('/games', [GameContentController::class, 'store'])
        ->middleware(['auth', 'subscription.active', 'throttle:games.create'])
        ->name('games.store');

    Route::post('/games/questions/image/upload', [GameMediaController::class, 'uploadQuestionImage'])
        ->middleware(['auth', 'throttle:games.uploads'])
        ->name('games.question-image.upload');

    Route::post('/games/cover-image/upload', [GameMediaController::class, 'uploadCoverImage'])
        ->middleware(['auth', 'throttle:games.uploads'])
        ->name('games.cover-image.upload');

    Route::get('/games/temp-media/{mediaAsset}/state', [GameMediaController::class, 'temporaryImageState'])
        ->middleware(['auth', 'throttle:games.media-state'])
        ->whereUuid('mediaAsset')
        ->name('games.temp-media.state');

    Route::delete('/games/temp-media/{mediaAsset}', [GameMediaController::class, 'destroyTemporaryMedia'])
        ->middleware(['auth', 'throttle:games.uploads'])
        ->where('mediaAsset', '[0-9]+|[0-9a-fA-F-]{36}')
        ->name('games.temp-media.destroy');

    Route::get('/games/drafts', [GameContentController::class, 'showDraft'])
        ->middleware(['auth', 'throttle:games.drafts'])
        ->name('games.drafts.show');

    Route::put('/games/drafts', [GameContentController::class, 'saveDraft'])
        ->middleware(['auth', 'throttle:games.drafts'])
        ->name('games.drafts.save');

    Route::delete('/games/drafts', [GameContentController::class, 'destroyDraft'])
        ->middleware(['auth', 'throttle:games.drafts'])
        ->name('games.drafts.destroy');

    Route::get('/games/cover-image/{mediaAsset}/temp', [GameMediaController::class, 'temporaryCoverImage'])
        ->middleware('auth')
        ->where('mediaAsset', '[0-9]+|[0-9a-fA-F-]{36}')
        ->name('games.cover-temp-image');

    Route::get('/api/free-games/bad-words', [FreeGameController::class, 'badWords'])
        ->name('games.free.bad-words');

    Route::get('/api/free-games/{game}/rankings', [FreeGameRankingController::class, 'index'])
        ->middleware('throttle:free-games.rankings')
        ->whereIn('game', ['colors', 'flags', 'memory', 'mental-arithmetic'])
        ->name('games.free.rankings');

    Route::post('/api/free-games/{game}/rounds', [FreeGameController::class, 'startRound'])
        ->middleware(['games.refusals:*,round_start', 'throttle:free-games.rounds'])
        ->whereIn('game', ['colors', 'flags', 'memory', 'mental-arithmetic'])
        ->name('games.free.rounds');

    Route::post('/api/free-games/{game}/progress', [FreeGameRankingController::class, 'progress'])
        ->middleware(['games.refusals:*,progress', 'throttle:free-games.progress'])
        ->whereIn('game', ['colors', 'flags', 'memory', 'mental-arithmetic'])
        ->name('games.free.progress');

    Route::post('/api/free-games/{game}/rankings', [FreeGameRankingController::class, 'store'])
        ->middleware(['games.refusals:*,result', 'throttle:free-games.rankings'])
        ->whereIn('game', ['colors', 'flags', 'memory', 'mental-arithmetic'])
        ->name('games.free.rankings.store');

    Route::post('/api/free-games/{game}/analytics', [FreeGameController::class, 'analytics'])
        ->middleware(['games.refusals:*,analytics', 'throttle:free-games.analytics'])
        ->whereIn('game', ['colors', 'flags', 'memory', 'mental-arithmetic'])
        ->name('games.free.analytics');

    Route::match(['get', 'post'], '/api/free-games/{game}/play-token', [FreeGameController::class, 'playToken'])
        ->middleware(['games.refusals:*,play_token', 'throttle:free-games.play-token'])
        ->whereIn('game', ['colors', 'flags', 'memory', 'mental-arithmetic'])
        ->name('games.free.play-token');

    Route::get('/games/{contentSet}/cover-image', [GameMediaController::class, 'coverImage'])
        ->whereUuid('contentSet')
        ->name('games.cover-image');

    Route::get('/games/{contentSet}', [GamePlayController::class, 'show'])
        ->whereUuid('contentSet')
        ->name('games.show');

    Route::get('/games/{contentSet}/edit', [GameContentController::class, 'edit'])
        ->middleware('auth', 'subscription.active')
        ->whereUuid('contentSet')
        ->name('games.edit');

    Route::put('/games/{contentSet}', [GameContentController::class, 'update'])
        ->middleware(['auth', 'subscription.active', 'throttle:games.create'])
        ->whereUuid('contentSet')
        ->name('games.update');

    Route::delete('/games/{contentSet}', [GameContentController::class, 'destroy'])
        ->middleware('auth')
        ->whereUuid('contentSet')
        ->name('games.destroy');

    Route::patch('/games/{contentSet}/visibility', [GamePlayController::class, 'updateVisibility'])
        ->middleware(['auth', 'throttle:games.create'])
        ->whereUuid('contentSet')
        ->name('games.visibility.update');

    Route::patch('/games/{contentSet}/meta', [GameContentController::class, 'updateMeta'])
        ->middleware(['auth', 'subscription.active', 'throttle:games.create'])
        ->whereUuid('contentSet')
        ->name('games.meta.update');

    Route::patch('/games/jeopardy/{contentSet}/category', [GamePlayController::class, 'updateJeopardyCategory'])
        ->middleware(['auth', 'subscription.active', 'throttle:games.create'])
        ->whereUuid('contentSet')
        ->name('games.jeopardy.category.update');

    Route::get('/games/tug-of-war/{contentSet}', [GamePlayController::class, 'playTugOfWar'])
        ->whereUuid('contentSet')
        ->name('games.tug-of-war.play');

    Route::get('/games/tug-of-war/{contentSet}/questions', [GamePlayController::class, 'tugOfWarQuestions'])
        ->middleware('throttle:games.play')
        ->whereUuid('contentSet')
        ->name('games.tug-of-war.questions');

    Route::match(['get', 'post'], '/games/tug-of-war/{contentSet}/play-token', [GamePlayController::class, 'tugOfWarPlayToken'])
        ->middleware(['games.refusals:tug-of-war,play_token', 'throttle:games.play'])
        ->whereUuid('contentSet')
        ->name('games.tug-of-war.play-token');

    Route::post('/games/tug-of-war/{contentSet}/rounds', [GamePlayController::class, 'startTugOfWarRound'])
        ->middleware(['games.refusals:tug-of-war,round_start', 'throttle:games.play'])
        ->whereUuid('contentSet')
        ->name('games.tug-of-war.rounds.start');

    Route::post('/games/tug-of-war/{contentSet}/results', [GamePlayController::class, 'completeTugOfWarRound'])
        ->middleware(['games.refusals:tug-of-war,result', 'throttle:games.play'])
        ->whereUuid('contentSet')
        ->name('games.tug-of-war.rounds.complete');

    Route::get('/games/baraban/{contentSet}', [GamePlayController::class, 'playBaraban'])
        ->whereUuid('contentSet')
        ->name('games.baraban.play');

    Route::get('/games/match-pairs/{contentSet}', [GamePlayController::class, 'playMatchPairs'])
        ->whereUuid('contentSet')
        ->name('games.match-pairs.play');

    Route::get('/games/grouping/{contentSet}', [GamePlayController::class, 'playGrouping'])
        ->whereUuid('contentSet')
        ->name('games.grouping.play');

    Route::post('/games/grouping/{contentSet}/check', [GamePlayController::class, 'checkGroupingPlacement'])
        ->middleware('throttle:games.grouping.check')
        ->whereUuid('contentSet')
        ->name('games.grouping.check');

    Route::get('/games/baraban/{contentSet}/questions', [GamePlayController::class, 'barabanQuestions'])
        ->middleware('throttle:games.play')
        ->whereUuid('contentSet')
        ->name('games.baraban.questions');

    Route::post('/games/baraban/answer', [GamePlayController::class, 'barabanAnswer'])
        ->middleware('throttle:games.play')
        ->name('games.baraban.answer');

    Route::get('/games/tug-of-war/{slug}/questions', [GamePlayController::class, 'tugOfWarDemoQuestions'])
        ->middleware('throttle:games.play')
        ->where('slug', '[a-z0-9-]+')
        ->name('games.tug-of-war.demo.questions');

    Route::match(['get', 'post'], '/games/tug-of-war/{slug}/play-token', [GamePlayController::class, 'tugOfWarDemoPlayToken'])
        ->middleware(['games.refusals:tug-of-war,demo_play_token', 'throttle:games.play'])
        ->where('slug', '[a-z0-9-]+')
        ->name('games.tug-of-war.demo.play-token');

    Route::post('/games/tug-of-war/{slug}/rounds', [GamePlayController::class, 'startTugOfWarDemoRound'])
        ->middleware(['games.refusals:tug-of-war,demo_round_start', 'throttle:games.play'])
        ->where('slug', '[a-z0-9-]+')
        ->name('games.tug-of-war.demo.rounds.start');

    Route::post('/games/tug-of-war/{slug}/results', [GamePlayController::class, 'completeTugOfWarDemoRound'])
        ->middleware(['games.refusals:tug-of-war,demo_result', 'throttle:games.play'])
        ->where('slug', '[a-z0-9-]+')
        ->name('games.tug-of-war.demo.rounds.complete');

    Route::get('/games/speed-reading', [SpeedReadingController::class, 'hub'])
        ->name('games.speed-reading.hub');

    Route::get('/games/speed-reading/history', [SpeedReadingController::class, 'history'])
        ->middleware('auth')
        ->name('games.speed-reading.history');

    Route::delete('/games/speed-reading/history/{probe}', [SpeedReadingController::class, 'destroyProbe'])
        ->middleware(['auth', 'impersonation.critical', 'throttle:games.play'])
        ->whereUuid('probe')
        ->name('games.speed-reading.history.destroy');

    Route::get('/games/speed-reading/create', [SpeedReadingController::class, 'create'])
        ->middleware('auth', 'subscription.active')
        ->name('games.speed-reading.create');

    Route::post('/games/speed-reading', [SpeedReadingController::class, 'store'])
        ->middleware(['auth', 'subscription.active', 'throttle:games.create'])
        ->name('games.speed-reading.store');

    Route::get('/games/speed-reading/{passage}/edit', [SpeedReadingController::class, 'edit'])
        ->middleware('auth', 'subscription.active')
        ->whereUuid('passage')
        ->name('games.speed-reading.edit');

    Route::put('/games/speed-reading/{passage}', [SpeedReadingController::class, 'update'])
        ->middleware(['auth', 'subscription.active', 'throttle:games.create'])
        ->whereUuid('passage')
        ->name('games.speed-reading.update');

    Route::delete('/games/speed-reading/{passage}', [SpeedReadingController::class, 'destroy'])
        ->middleware(['auth', 'throttle:games.create'])
        ->whereUuid('passage')
        ->name('games.speed-reading.destroy');

    Route::get('/games/speed-reading/{passage}', [SpeedReadingController::class, 'board'])
        ->whereUuid('passage')
        ->name('games.speed-reading.play');

    Route::get('/games/speed-reading/{passage}/cover-image', [SpeedReadingController::class, 'coverImage'])
        ->whereUuid('passage')
        ->name('games.speed-reading.cover-image');

    Route::post('/games/speed-reading/{passage}/start', [SpeedReadingController::class, 'start'])
        ->middleware(['games.refusals:speed-reading,start', 'throttle:games.play'])
        ->whereUuid('passage')
        ->name('games.speed-reading.start');

    Route::post('/games/speech/token', [SpeechTokenController::class, 'store'])
        ->middleware(['auth', 'browser.api', 'speech.enabled', 'throttle:speech.token'])
        ->name('games.speech.token');

    Route::post('/games/speech/release', [SpeechTokenController::class, 'destroy'])
        ->middleware(['auth', 'browser.api', 'speech.enabled', 'throttle:speech.token'])
        ->name('games.speech.release');

    Route::post('/games/speed-reading/{passage}/clock', [SpeedReadingController::class, 'clock'])
        ->middleware(['games.refusals:speed-reading,clock', 'throttle:games.play'])
        ->whereUuid('passage')
        ->name('games.speed-reading.clock');

    Route::post('/games/speed-reading/{passage}/probes', [SpeedReadingController::class, 'storeProbe'])
        ->middleware(['games.refusals:speed-reading,result', 'throttle:games.play'])
        ->whereUuid('passage')
        ->name('games.speed-reading.probes.store');

    Route::patch('/games/speed-reading/{passage}/probes/{probe:public_id}', [SpeedReadingController::class, 'correctProbe'])
        ->middleware(['auth', 'impersonation.critical', 'games.refusals:speed-reading,correction', 'throttle:games.play'])
        ->whereUuid(['passage', 'probe'])
        ->name('games.speed-reading.probes.correct');

    Route::middleware('chess.enabled')->prefix('/games/chess')->group(function (): void {
        Route::get('/', [ChessPageController::class, 'hub'])->name('games.chess.hub');
        Route::get('/ratings', [ChessPageController::class, 'ratings'])->name('games.chess.ratings');

        Route::middleware('auth')->group(function (): void {
            Route::get('/bot', [ChessPageController::class, 'bot'])->name('games.chess.bot');
            Route::get('/play', [ChessPageController::class, 'play'])->name('games.chess.play');
            Route::get('/game/{game}', [ChessPageController::class, 'game'])
                ->whereUuid('game')
                ->name('games.chess.game');
            Route::get('/learn', [ChessPageController::class, 'learn'])->name('games.chess.learn');
            Route::get('/learn/{lesson}', [ChessPageController::class, 'lesson'])
                ->where('lesson', '[a-z0-9-]+')
                ->name('games.chess.lesson');
            Route::get('/arena', [ChessPageController::class, 'arenas'])->name('games.chess.arenas');
            Route::get('/arena/{arena}', [ChessPageController::class, 'arena'])
                ->whereUuid('arena')
                ->name('games.chess.arena');
            Route::get('/history', [ChessPageController::class, 'history'])->name('games.chess.history');
        });
    });

    Route::get('/games/jeopardy/{contentSet}', [GamePlayController::class, 'playJeopardy'])
        ->whereUuid('contentSet')
        ->name('games.jeopardy.play');

    Route::get('/games/jeopardy/{contentSet}/board', [GamePlayController::class, 'jeopardyBoard'])
        ->middleware('throttle:games.play')
        ->whereUuid('contentSet')
        ->name('games.jeopardy.board');

    Route::get('/games/tickets/{contentSet}', [GamePlayController::class, 'playTickets'])
        ->whereUuid('contentSet')
        ->name('games.tickets.play');

    Route::get('/games/true-false/{contentSet}', [GamePlayController::class, 'playTrueFalse'])
        ->whereUuid('contentSet')
        ->name('games.true-false.play');

    Route::post('/games/true-false/{contentSet}/check', [GamePlayController::class, 'checkTrueFalseAnswer'])
        ->middleware(['games.refusals:true-false,check', 'throttle:games.play'])
        ->whereUuid('contentSet')
        ->name('games.true-false.check');

    Route::post('/games/true-false/{contentSet}/restart', [GamePlayController::class, 'restartTrueFalsePass'])
        ->middleware('throttle:games.play')
        ->whereUuid('contentSet')
        ->name('games.true-false.restart');

    Route::get('/games/odd-one-out/{contentSet}', [GamePlayController::class, 'playOddOneOut'])
        ->whereUuid('contentSet')
        ->name('games.odd-one-out.play');

    Route::post('/games/odd-one-out/{contentSet}/check', [GamePlayController::class, 'checkOddOneOutAnswer'])
        ->middleware(['games.refusals:odd-one-out,check', 'browser.api', 'throttle:games.play'])
        ->whereUuid('contentSet')
        ->name('games.odd-one-out.check');

    Route::post('/games/odd-one-out/{contentSet}/result', [GamePlayController::class, 'submitOddOneOutResult'])
        ->middleware(['games.refusals:odd-one-out,result', 'browser.api', 'throttle:games.play'])
        ->whereUuid('contentSet')
        ->name('games.odd-one-out.result');

    foreach ([
        'tug-of-war' => 'games.tug-of-war.play',
        'baraban' => 'games.baraban.play',
        'match-pairs' => 'games.match-pairs.play',
        'grouping' => 'games.grouping.play',
        'jeopardy' => 'games.jeopardy.play',
        'tickets' => 'games.tickets.play',
        'true-false' => 'games.true-false.play',
    ] as $legacyGamePath => $canonicalRouteName) {
        Route::get('/games/{contentSet}/'.$legacyGamePath, function (string $locale, string $contentSet) use ($canonicalRouteName) {
            return redirect()->route($canonicalRouteName, [
                'locale' => $locale,
                'contentSet' => $contentSet,
            ], 301);
        })->whereUuid('contentSet');
    }

    // A play page opened before the rename keeps calling the old sub-endpoints, so
    // grading and question requests would 404 mid-lesson. 308 keeps the method and
    // body a 301 would drop.
    foreach ([
        'tug-of-war/questions' => 'games.tug-of-war.questions',
        'tug-of-war/rounds' => 'games.tug-of-war.rounds.start',
        'tug-of-war/results' => 'games.tug-of-war.rounds.complete',
        'baraban/questions' => 'games.baraban.questions',
        'grouping/check' => 'games.grouping.check',
        'jeopardy/board' => 'games.jeopardy.board',
        'jeopardy/category' => 'games.jeopardy.category.update',
        'true-false/check' => 'games.true-false.check',
        'true-false/restart' => 'games.true-false.restart',
    ] as $legacyGamePath => $canonicalRouteName) {
        Route::match(['get', 'post', 'patch'], '/games/{contentSet}/'.$legacyGamePath, function (string $locale, string $contentSet) use ($canonicalRouteName) {
            return redirect()->route($canonicalRouteName, [
                'locale' => $locale,
                'contentSet' => $contentSet,
            ], 308);
        })->whereUuid('contentSet');
    }

    Route::get('/games/tug-of-war/{slug}', [GamePlayController::class, 'playTugOfWarDemo'])
        ->where('slug', '[a-z0-9-]+')
        ->name('games.tug-of-war.demo.play');

    Route::get('/games/questions/image', [GameMediaController::class, 'questionImage'])
        ->middleware('signed:relative')
        ->name('games.question-image');

    Route::prefix('/dashboard/videos')
        ->middleware(['auth', 'can:manage-videos'])
        ->group(function () {
            Route::get('/', [VideoLessonManagementController::class, 'index'])
                ->name('videos.manage.index');

            Route::get('/create', [VideoLessonManagementController::class, 'create'])
                ->name('videos.manage.create');

            Route::post('/', [VideoLessonManagementController::class, 'store'])
                ->name('videos.manage.store');

            Route::get('/{lesson}/edit', [VideoLessonManagementController::class, 'edit'])
                ->name('videos.manage.edit');

            Route::put('/{lesson}', [VideoLessonManagementController::class, 'update'])
                ->name('videos.manage.update');

            Route::delete('/{lesson}', [VideoLessonManagementController::class, 'destroy'])
                ->name('videos.manage.destroy');
        });

    Route::get('/notifications', [NotificationController::class, 'index'])
        ->middleware('auth')
        ->name('notifications.index');

    Route::post('/notifications/mark-all-read', [NotificationController::class, 'markAllRead'])
        ->middleware('auth')
        ->name('notifications.mark-all-read');

    Route::delete('/notifications/{uuid}', [NotificationController::class, 'destroy'])
        ->middleware('auth')
        ->whereUuid('uuid')
        ->name('notifications.destroy');

    Route::get('/notifications/{uuid}', [NotificationController::class, 'show'])
        ->middleware('auth')
        ->whereUuid('uuid')
        ->name('notifications.show');

    Route::prefix('/support')
        ->middleware(['auth', 'support.headers'])
        ->group(function () {
            Route::get('/', [SupportController::class, 'index'])
                ->name('support.index');

            Route::get('/new', [SupportController::class, 'create'])
                ->name('support.create');

            Route::post('/new', [SupportController::class, 'store'])
                ->middleware('throttle:support.create')
                ->name('support.store');

            Route::post('/refunds', [SupportRefundRequestController::class, 'store'])
                ->middleware(['throttle:support.create', 'impersonation.critical'])
                ->name('support.refunds.store');

            Route::get('/{ticket}', [SupportController::class, 'show'])
                ->name('support.show');

            Route::get('/{ticket}/messages', [SupportController::class, 'messages'])
                ->middleware('throttle:support.presence')
                ->name('support.messages.index');

            Route::post('/{ticket}/presence', [SupportController::class, 'presence'])
                ->middleware('throttle:support.presence')
                ->name('support.presence');

            Route::post('/{ticket}/reply', [SupportController::class, 'reply'])
                ->middleware('throttle:support.reply')
                ->name('support.reply');

            Route::post('/{ticket}/ai-feedback', [SupportController::class, 'aiFeedback'])
                ->middleware(['throttle:support.reply', 'impersonation.critical'])
                ->name('support.ai-feedback');

            Route::post('/{ticket}/close', [SupportController::class, 'close'])
                ->middleware('throttle:support.close')
                ->name('support.close');

            Route::post('/{ticket}/reopen', [SupportController::class, 'reopen'])
                ->middleware('throttle:support.close')
                ->name('support.reopen');

            Route::delete('/{ticket}', [SupportController::class, 'destroy'])
                ->middleware('throttle:support.close')
                ->name('support.destroy');

            Route::patch('/{ticket}/messages/{message}', [SupportController::class, 'updateMessage'])
                ->whereNumber('message')
                ->middleware('throttle:support.reply')
                ->name('support.messages.update');

            Route::delete('/{ticket}/messages/{message}', [SupportController::class, 'deleteMessage'])
                ->whereNumber('message')
                ->middleware('throttle:support.reply')
                ->name('support.messages.delete');
        });

    Route::get('/support/{ticket}/attachments/{attachment:uuid}', [SupportController::class, 'attachment'])
        ->middleware(['auth:web,admin', 'support.headers', 'signed:relative'])
        ->whereUuid('attachment')
        ->name('support.attachments.show');

    Route::get('/error-403', function () {
        return view('pages.errors.error-403', ['title' => __('errors.error_403')]);
    })->name('error-403');

    Route::get('/error-404', function () {
        return view('pages.errors.error-404', ['title' => __('errors.error_404')]);
    })->name('error-404');

    Route::get('/error-429', function () {
        return view('pages.errors.error-429', ['title' => __('errors.error_429')]);
    })->name('error-429');

    Route::get('/error-500', function () {
        return view('pages.errors.error-500', ['title' => __('errors.error_500')]);
    })->name('error-500');

    Route::get('/error-503', function () {
        return view('pages.errors.error-503', ['title' => __('errors.error_503')]);
    })->name('error-503');

    Route::middleware('guest')->group(function () {
        Route::get('/login', [AuthController::class, 'showSignIn'])->name('login');
        Route::get('/register', [AuthController::class, 'showSignUp'])->name('register');
        Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:auth.login');
        Route::post('/register', [AuthController::class, 'register'])->middleware(['registration.open', 'throttle:auth.register']);
        Route::get('/forgot-password', [AuthController::class, 'showForgotPassword'])->name('forgot-password');
        Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth.password-reset.request');
        Route::get('/forgot-password/verify', [AuthController::class, 'showForgotPasswordVerify'])->name('forgot-password.verify');
        Route::post('/forgot-password/verify', [AuthController::class, 'verifyForgotPassword'])->middleware('throttle:auth.password-reset.verify');
        Route::get('/forgot-password/reset', [AuthController::class, 'showForgotPasswordReset'])->name('forgot-password.reset');
        Route::post('/forgot-password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:auth.password-reset.update');
        Route::post('/forgot-password/resend', [AuthController::class, 'resendForgotPasswordCode'])->middleware('throttle:auth.password-reset.resend');
        Route::get('/account/restore', [AuthController::class, 'showAccountRestore'])->name('account.restore');
        Route::post('/account/restore', [AuthController::class, 'verifyAccountRestore'])->middleware('throttle:auth.account-restore.verify');
        Route::post('/account/restore/resend', [AuthController::class, 'resendAccountRestoreCode'])->middleware('throttle:auth.account-restore.resend');
        Route::post('/account/restore/google', [AuthController::class, 'confirmGoogleRestore'])->middleware('throttle:auth.account-restore.verify');
        Route::get('/register/verify', [AuthController::class, 'showRegisterVerify'])->name('register.verify');
        Route::post('/register/verify', [AuthController::class, 'verifyRegister'])->middleware('throttle:auth.register.verify');
        Route::post('/register/verify/resend', [AuthController::class, 'resendRegisterCode'])->middleware('throttle:auth.register.resend');
        Route::post('/register/verify/email', [AuthController::class, 'changeRegisterEmail'])->middleware('throttle:auth.register.resend');
    });

    Route::post('/logout', [AuthController::class, 'logout'])
        ->middleware('auth')
        ->name('logout');

    Route::get('/confirm-password', [ConfirmPasswordController::class, 'show'])
        ->middleware('auth')
        ->name('password.confirm');

    Route::post('/confirm-password', [ConfirmPasswordController::class, 'store'])
        ->middleware(['auth', 'throttle:auth.confirm-password', 'impersonation.critical'])
        ->name('password.confirm.store');

    Route::prefix('/dashboard/blog')
        ->middleware(['auth', 'blog.ready', 'can:manage-blog'])
        ->group(function () {
            Route::get('/', [BlogManagementController::class, 'index'])
                ->name('blog.manage.index');

            Route::get('/create', [BlogManagementController::class, 'create'])
                ->name('blog.manage.create');

            Route::post('/', [BlogManagementController::class, 'store'])
                ->name('blog.manage.store');

            Route::get('/{post}/edit', [BlogManagementController::class, 'edit'])
                ->name('blog.manage.edit');

            Route::put('/{post}', [BlogManagementController::class, 'update'])
                ->name('blog.manage.update');

            Route::delete('/{post}', [BlogManagementController::class, 'destroy'])
                ->name('blog.manage.destroy');

            Route::get('/categories', [BlogCategoryManagementController::class, 'index'])
                ->name('blog.manage.categories.index');

            Route::get('/categories/create', [BlogCategoryManagementController::class, 'create'])
                ->name('blog.manage.categories.create');

            Route::post('/categories', [BlogCategoryManagementController::class, 'store'])
                ->name('blog.manage.categories.store');

            Route::get('/categories/{category}/edit', [BlogCategoryManagementController::class, 'edit'])
                ->name('blog.manage.categories.edit');

            Route::put('/categories/{category}', [BlogCategoryManagementController::class, 'update'])
                ->name('blog.manage.categories.update');

            Route::delete('/categories/{category}', [BlogCategoryManagementController::class, 'destroy'])
                ->name('blog.manage.categories.destroy');
        });

    Route::get('/signin', fn () => $localeRedirect('/login'));
    Route::get('/signup', fn () => $localeRedirect('/register'));

    Route::get('/reset-password', function () use ($localeRedirect) {
        return $localeRedirect('/forgot-password');
    });
};

Route::prefix('{locale}')
    ->whereIn('locale', Localization::enabledLocales())
    ->group($localizedRoutes);

Route::get('/login', function () use ($localeRedirect) {
    return $localeRedirect('/login');
})->name('login.redirect');

Route::get('/register', function () use ($localeRedirect) {
    return $localeRedirect('/register');
});

Route::get('/reset-password', function () use ($localeRedirect) {
    return $localeRedirect('/forgot-password');
});

Route::get('/notifications', function () use ($localeRedirect) {
    return $localeRedirect('/notifications');
});

Route::get('/blog', function () use ($localeRedirect) {
    return $localeRedirect('/blog');
});

if (! LibrarySupport::isFrozen()) {
    Route::get('/library', function () use ($localeRedirect) {
        return $localeRedirect('/library');
    });
}

Route::get('/videos', function () use ($localeRedirect) {
    return $localeRedirect('/videos');
});

Route::get('/games/{path?}', function (?string $path = null) use ($localeRedirect) {
    $tail = trim((string) $path, '/');

    return $localeRedirect('/games'.($tail !== '' ? '/'.$tail : ''));
})->where('path', '.*');

Route::get('/room', function () use ($localeRedirect) {
    return $localeRedirect('/games/online-quiz/room');
});

Route::get('/pricing', function () use ($localeRedirect) {
    return $localeRedirect('/pricing');
});

Route::get('/search', function () use ($localeRedirect) {
    return $localeRedirect('/search');
});

Route::get('/checkout', function () use ($localeRedirect) {
    return $localeRedirect('/checkout');
});

Route::get('/payments', function () use ($localeRedirect) {
    return $localeRedirect('/payments');
});

foreach ($legalRoutes as $path) {
    Route::get('/'.$path, function () use ($path, $localeRedirect) {
        return $localeRedirect('/'.$path);
    });
}

Route::get('/notifications/{uuid}', function (string $uuid) use ($localeRedirect) {
    return $localeRedirect('/notifications/'.$uuid);
})->whereUuid('uuid');

Route::get('/support/{path?}', function (?string $path = null) use ($localeRedirect) {
    $tail = trim((string) $path, '/');

    return $localeRedirect('/support'.($tail !== '' ? '/'.$tail : ''));
})->middleware('support.headers')->where('path', '.*');

// Deliberately outside the locale prefix and unauthenticated: the panel issues this on its
// own hostname and the browser arrives here with no session. The single-use token is the
// credential, and the service re-checks the role and the policy before it grants anything.
Route::get('/impersonation/enter/{token}', [AdminImpersonationController::class, 'enter'])
    ->middleware('throttle:10,1')
    ->where('token', '[A-Za-z0-9]{64}')
    ->name('impersonation.enter');

$adminPath = trim((string) config('admin.panel.path', 'admin'), '/');
// Every path this pattern claims runs the web group, so a static file that nginx did
// not answer would come back with Set-Cookie and an anonymous sessions row — and
// Cloudflare never caches a response carrying Set-Cookie. Keep this list in step with
// deploy/nginx/cache.conf.
$excludedPaths = array_filter([
    'storage',
    'build',
    'assets',
    'images',
    'css',
    'js',
    'fonts',
    'bimi',
    'internal',
    '\.well-known',
    'sw\.js',
    'service-worker\.js',
    'favicon\.ico',
    'robots\.txt',
    'ads\.txt',
    'manifest\.webmanifest',
    $adminPath !== '' ? preg_quote($adminPath, '/') : null,
]);
$fallbackPathPattern = '^(?!(?:'.implode('|', $excludedPaths).')(?:/|$)).*';

$uzbekRedirect = function (Request $request, string $path) {
    $query = (string) $request->getQueryString();

    return redirect()->to('/'.LessonNotation::BASE.$path.($query !== '' ? '?'.$query : ''), 301);
};

Route::get('/matematika', function (Request $request, MathsContent $maths) use ($uzbekRedirect) {
    abort_if($maths->published() === [], 404);

    return $uzbekRedirect($request, '/matematika');
});

Route::get('/matematika/{slug}', function (Request $request, MathsContent $maths, string $slug) use ($uzbekRedirect) {
    abort_unless($maths->isPublic($maths->topic($slug)), 404);

    return $uzbekRedirect($request, '/matematika/'.$slug);
})->where('slug', '[a-z0-9-]+');

Route::get('/lessons', function (Request $request, LessonCatalog $catalog) use ($uzbekRedirect) {
    abort_unless($catalog->enabled() && $catalog->publishedCount(LessonNotation::BASE) > 0, 404);

    return $uzbekRedirect($request, '/lessons');
});

Route::get('/lessons/{slug}', function (Request $request, LessonCatalog $catalog, string $slug) use ($uzbekRedirect) {
    abort_if($catalog->published(LessonNotation::BASE, $slug) === null, 404);

    return $uzbekRedirect($request, '/lessons/'.$slug);
})->where('slug', '[a-z0-9-]+');

Route::get('/lessons/{slug}/present', function (Request $request, LessonCatalog $catalog, string $slug) use ($uzbekRedirect) {
    abort_if($catalog->published(LessonNotation::BASE, $slug) === null, 404);

    return $uzbekRedirect($request, '/lessons/'.$slug.'/present');
})->where('slug', '[a-z0-9-]+');

Route::get('/{path}', function (Request $request, string $path) use ($localeRedirect) {
    $allowed = [
        'dashboard',
        'notifications',
        'support',
        'games',
        'profile',
        'pricing',
        'checkout',
        'payments',
        'error-403',
        'error-404',
        'error-429',
        'error-500',
        'error-503',
        'login',
        'register',
        'signin',
        'signup',
        'forgot-password',
        'forgot-password/verify',
        'forgot-password/reset',
        'register/verify',
        'account/restore',
    ];

    if (! LibrarySupport::isFrozen()) {
        $allowed[] = 'library';
    }

    abort_unless(in_array($path, $allowed, true), 404);

    return $localeRedirect($path);
})->where('path', $fallbackPathPattern);
