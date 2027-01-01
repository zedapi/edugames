<?php

namespace App\Providers;

use App\Enums\OrganizationRole;
use App\Http\Middleware\EnsureTrustedBrowserApiRequest;
use App\Http\Requests\Organizations\JoinOrganizationRequest;
use App\Jobs\RefreshSearchDocumentJob;
use App\Listeners\ApplyMailReturnPath;
use App\Listeners\EnsureFreeSubscription;
use App\Listeners\FinalizePasswordReset;
use App\Listeners\NotifyNewDeviceSignIn;
use App\Models\Announcement;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\ContentSet;
use App\Models\EducationSubject;
use App\Models\Lesson;
use App\Models\LibraryBook;
use App\Models\Notification;
use App\Models\OnlineQuizSubject;
use App\Models\Organization;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationLead;
use App\Models\OrganizationMember;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Plan;
use App\Models\PlanPriceCampaign;
use App\Models\PremiumOfferCampaign;
use App\Models\PromoCode;
use App\Models\ReadingPassage;
use App\Models\SavedItem;
use App\Models\Subscription;
use App\Models\SupportCannedReply;
use App\Models\SupportTicket;
use App\Models\User;
use App\Models\VideoLesson;
use App\Models\WebhookEvent;
use App\Models\Withdrawal;
use App\Observers\BannedAccountObserver;
use App\Observers\ReferralQualificationObserver;
use App\Observers\SuppressionLinkObserver;
use App\Policies\AnnouncementPolicy;
use App\Policies\BlogCategoryPolicy;
use App\Policies\BlogPostPolicy;
use App\Policies\LibraryBookPolicy;
use App\Policies\NotificationPolicy;
use App\Policies\OrganizationInvoicePolicy;
use App\Policies\OrganizationLeadPolicy;
use App\Policies\OrganizationMemberPolicy;
use App\Policies\OrganizationPolicy;
use App\Policies\PaymentEventPolicy;
use App\Policies\PaymentPolicy;
use App\Policies\PermissionPolicy;
use App\Policies\PlanPolicy;
use App\Policies\PlanPriceCampaignPolicy;
use App\Policies\PremiumOfferCampaignPolicy;
use App\Policies\PromoCodePolicy;
use App\Policies\ReadingPassagePolicy;
use App\Policies\RolePolicy;
use App\Policies\SubscriptionPolicy;
use App\Policies\SupportCannedReplyPolicy;
use App\Policies\SupportTicketPolicy;
use App\Policies\UserPolicy;
use App\Policies\VideoLessonPolicy;
use App\Policies\WebhookEventPolicy;
use App\Policies\WithdrawalPolicy;
use App\Services\Admin\AdminSettingsService;
use App\Services\Auth\DeviceSessionService;
use App\Services\Auth\IpLocationService;
use App\Services\Auth\LoginUserResolver;
use App\Services\Games\ContentFreeze;
use App\Services\Library\LibraryCdnReadMemo;
use App\Services\Live\LiveSupervisorClient;
use App\Services\Materials\AiGenerationConfig;
use App\Services\Materials\AiGenerationMeter;
use App\Services\Materials\AiMaterialAttemptState;
use App\Services\Media\CdnTimeBudget;
use App\Support\ApiResponse;
use App\Support\BannedAccounts;
use App\Support\GuestBinding;
use App\Support\Localization;
use App\Support\RequestCountry;
use App\Support\SchedulerHeartbeat;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Vite as ViteManager;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Livewire\Mechanisms\HandleRequests\HandleRequests;
use Livewire\Mechanisms\PersistentMiddleware\PersistentMiddleware;
use ReflectionMethod;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AppServiceProvider extends ServiceProvider
{
    private const AI_DISPATCHING_ROUTES = [
        'api.materials.crossword.generate',
        'api.materials.topic.generate',
        'api.presentation.deck.generate',
    ];

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Scoped, not singleton: the service memoizes the current device per request, and
        // the container flushes scoped instances between requests and between queued jobs.
        $this->app->scoped(DeviceSessionService::class);

        // Same reason: the freeze memoizes the allowance and the editable id list per
        // owner, and a hub renders the same owner once per card.
        $this->app->scoped(ContentFreeze::class);
        $this->app->scoped(BannedAccounts::class);

        $this->app->scoped(RequestCountry::class);
        $this->app->scoped(AiMaterialAttemptState::class);

        // One mmdb reader per request or job: the resolver opens it lazily and memoizes
        // per address, and the country resolver reads this binding on every lookup.
        $this->app->scoped(IpLocationService::class);

        // One CDN read per asset per request. The management service is resolved fresh per
        // admin-table row, so an instance memo would not bound the call.
        $this->app->scoped(LibraryCdnReadMemo::class);

        $this->app->scoped(CdnTimeBudget::class, fn (): CdnTimeBudget => new CdnTimeBudget(
            $this->app->runningInConsole() ? null : CdnTimeBudget::webSeconds(),
        ));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        DB::prohibitDestructiveCommands(app()->isProduction());
        $this->guardFilamentOriginalRequest();
        $this->configureViteHotFile(app(ViteManager::class));
        $this->configureTrustedProxies();
        // Admin-managed values (incl. the Telegram credentials) must be layered on
        // top of config before the production assertions read them, otherwise a
        // setting configured from the panel looks unset and hard-fails boot.
        app(AdminSettingsService::class)->applyRuntimeOverrides();
        $this->enforceProductionSecurityConfig();
        View::share('cspNonce', '');
        Paginator::defaultView('vendor.pagination.edugames');

        Model::preventLazyLoading(! app()->isProduction());

        Gate::policy(User::class, UserPolicy::class);
        Gate::policy(Announcement::class, AnnouncementPolicy::class);
        Gate::policy(BlogPost::class, BlogPostPolicy::class);
        Gate::policy(LibraryBook::class, LibraryBookPolicy::class);
        Gate::policy(ReadingPassage::class, ReadingPassagePolicy::class);
        Gate::policy(BlogCategory::class, BlogCategoryPolicy::class);
        Gate::policy(Notification::class, NotificationPolicy::class);
        Gate::policy(Organization::class, OrganizationPolicy::class);
        Gate::policy(OrganizationMember::class, OrganizationMemberPolicy::class);
        Gate::policy(OrganizationInvoice::class, OrganizationInvoicePolicy::class);
        Gate::policy(OrganizationLead::class, OrganizationLeadPolicy::class);
        Gate::policy(Payment::class, PaymentPolicy::class);
        Gate::policy(PaymentEvent::class, PaymentEventPolicy::class);
        Gate::policy(Plan::class, PlanPolicy::class);
        Gate::policy(PlanPriceCampaign::class, PlanPriceCampaignPolicy::class);
        Gate::policy(PremiumOfferCampaign::class, PremiumOfferCampaignPolicy::class);
        Gate::policy(PromoCode::class, PromoCodePolicy::class);
        Gate::policy(Subscription::class, SubscriptionPolicy::class);
        Gate::policy(SupportTicket::class, SupportTicketPolicy::class);
        Gate::policy(SupportCannedReply::class, SupportCannedReplyPolicy::class);
        Gate::policy(Role::class, RolePolicy::class);
        Gate::policy(Permission::class, PermissionPolicy::class);
        Gate::policy(VideoLesson::class, VideoLessonPolicy::class);
        Gate::policy(Withdrawal::class, WithdrawalPolicy::class);
        Gate::policy(WebhookEvent::class, WebhookEventPolicy::class);

        Gate::before(function (User $user, string $ability, array $arguments = []) {
            if (! $user->isSuperAdmin()) {
                return null;
            }

            if ($this->superadminShouldDeferToPolicy($ability, $arguments)) {
                return null;
            }

            return true;
        });

        Gate::define('manage-blog', static fn (User $user): bool => $user->hasAdminPermission(config('admin.permissions.content_manage')));
        Gate::define('manage-lessons', static fn (User $user): bool => $user->hasAdminPermission(config('admin.permissions.content_manage')));
        Gate::define('manage-videos', static fn (User $user): bool => $user->hasAdminPermission(config('admin.permissions.content_manage')));
        Gate::define('manage-games', static fn (User $user): bool => $user->hasAdminPermission(config('admin.permissions.games_manage'))
            || $user->hasAdminPermission(config('admin.permissions.content_manage')));
        Gate::define('manage-support', static fn (User $user): bool => $user->hasAdminPermission(config('admin.permissions.support_view'))
            || $user->hasAdminPermission(config('admin.permissions.support_reply'))
            || $user->hasAdminPermission(config('admin.permissions.support_assign')));
        $this->registerSearchIndexObservers();
        User::observe(SuppressionLinkObserver::class);
        User::observe(ReferralQualificationObserver::class);
        User::observe(BannedAccountObserver::class);
        $this->registerMediaHygieneSchedule();

        // Every web login guarantees the user is on at least the free plan, so
        // new sign-ups and returning users without an active subscription can
        // use the free-tier features without any manual provisioning.
        Event::listen(Login::class, EnsureFreeSubscription::class);

        Event::listen(Login::class, NotifyNewDeviceSignIn::class);

        // Only the Filament panel reset fires this event; the public flow does
        // the same work inside its own broker closure.
        Event::listen(PasswordReset::class, FinalizePasswordReset::class);

        Event::listen(MessageSending::class, ApplyMailReturnPath::class);

        Event::listen(CommandFinished::class, SchedulerHeartbeat::class);

        RateLimiter::for('auth.login', function (Request $request) {
            $login = app(LoginUserResolver::class)->bucketKey((string) $request->input('username', 'guest')) ?: 'guest';
            $ip = $request->ip() ?: 'unknown';

            return [
                $this->authLimit('login.user|'.$ip.'|'.$login, 5, 3, 'username'),
                $this->authLimit('login.ip|'.$ip, 5, 10, 'username'),
            ];
        });

        RateLimiter::for('auth.register', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $email = strtolower(trim((string) $request->input('email', 'guest')));

            return [
                $this->authLimit('register.email|'.$email, 60, 3, 'email'),
                $this->authLimit('register.ip|'.$ip, 60, 3, 'email'),
            ];
        });

        RateLimiter::for('auth.google.one-tap', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';

            return [
                $this->authLimit('google-one-tap.ip.minute|'.$ip, 1, 20, 'google'),
            ];
        });

        // The endpoint answers which logins are free, which is also an account-existence
        // oracle no version of the feature can hide (owner decision O-69). A registering
        // visitor types their name once, so ten a minute is generous and a harvester's
        // budget drops to a third.
        // An invite link is followed by hand, so 30 a minute is generous. A bare `throttle:30,1`
        // would share one bucket with every other bare limiter.
        RateLimiter::for('referral.link', fn (Request $request) => Limit::perMinute(30)
            ->by('referral.link|'.($request->ip() ?: 'unknown')));

        RateLimiter::for('auth.username-suggest', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';

            return $this->apiLimit('auth.username-suggest|'.$ip, 1, 10);
        });

        RateLimiter::for('auth.password-reset.request', function (Request $request) {
            $email = strtolower(trim((string) $request->input('email', 'guest')));
            $ip = $request->ip() ?: 'unknown';

            return [
                $this->authLimit('password-reset.user|'.$ip.'|'.$email, 60, 3, 'email'),
                $this->authLimit('password-reset.ip|'.$ip, 60, 3, 'email'),
            ];
        });

        RateLimiter::for('auth.password-reset.verify', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $sessionKey = (string) ($request->session()->get('auth.password_reset_address')
                ?? $request->session()->get('auth.password_reset_user_id', 'guest'));

            return [
                $this->authLimit('password-reset.verify|'.$ip.'|'.$sessionKey, 15, 3, 'code'),
            ];
        });

        RateLimiter::for('auth.password-reset.resend', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $sessionKey = (string) ($request->session()->get('auth.password_reset_address')
                ?? $request->session()->get('auth.password_reset_user_id', 'guest'));

            return [
                $this->authLimit('password-reset.resend|'.$ip.'|'.$sessionKey, 60, 3, 'code'),
            ];
        });

        RateLimiter::for('auth.account-restore.verify', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $sessionKey = (string) $request->session()->get('auth.pending_restore_user_id', 'guest');

            return [
                $this->authLimit('account-restore.verify|'.$ip.'|'.$sessionKey, 15, 3, 'code'),
            ];
        });

        RateLimiter::for('auth.account-restore.resend', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $sessionKey = (string) $request->session()->get('auth.pending_restore_user_id', 'guest');

            return [
                $this->authLimit('account-restore.resend|'.$ip.'|'.$sessionKey, 60, 3, 'code'),
            ];
        });

        RateLimiter::for('auth.password-reset.update', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            // The reset-link flow carries no session key, so the address it names separates the
            // callers instead of a literal that would merge a whole NAT into one bucket (retro-12).
            $sessionKey = (string) $request->session()->get('auth.password_reset_verified_user_id', '');

            if ($sessionKey === '') {
                $sessionKey = 'email:'.sha1(strtolower(trim((string) $request->input('email'))));
            }

            return [
                $this->authLimit('password-reset.update|'.$ip.'|'.$sessionKey, 10, 5, 'password'),
            ];
        });

        RateLimiter::for('auth.register.verify', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $sessionKey = (string) $request->session()->get('auth.pending_verification_user_id', 'guest');

            return [
                $this->authLimit('register.verify|'.$ip.'|'.$sessionKey, 15, 3, 'code'),
            ];
        });

        RateLimiter::for('auth.register.resend', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $sessionKey = (string) $request->session()->get('auth.pending_verification_user_id', 'guest');

            return [
                $this->authLimit('register.resend|'.$ip.'|'.$sessionKey, 60, 3, 'code'),
            ];
        });

        // One authorization per private channel a page subscribes to, so a session
        // needs a handful a minute. The session driver is the database, so even a
        // refused request costs a session read, which is what the guest bucket
        // bounds. Two limits, because a single per-user bucket let one channel whose
        // authorization keeps failing exhaust the allowance for the others: the
        // per-channel limit absorbs that, and the per-user one is still the ceiling.
        RateLimiter::for('broadcasting', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';
            $channel = sha1((string) $request->input('channel_name', ''));

            return [
                $this->apiLimit('broadcasting.auth|'.$ip.'|'.$userKey, 1, 120),
                $this->apiLimit('broadcasting.auth.channel|'.$ip.'|'.$userKey.'|'.$channel, 1, 60),
            ];
        });

        RateLimiter::for('profile.avatar.update', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('profile.avatar.update|'.$ip.'|'.$userKey, 10, 6);
        });

        RateLimiter::for('profile.avatar.delete', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('profile.avatar.delete|'.$ip.'|'.$userKey, 10, 10);
        });

        RateLimiter::for('profile.avatar.resolve', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('profile.avatar.resolve|'.$ip.'|'.$userKey, 10, 60);
        });

        RateLimiter::for('locale.update', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('locale.update|'.$ip.'|'.$userKey, 1, 20);
        });

        RateLimiter::for('profile.update', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('profile.update|'.$ip.'|'.$userKey, 10, 20);
        });

        RateLimiter::for('profile.username-availability', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';
            $username = strtolower(trim((string) $request->input('username', '')));

            return [
                $this->apiLimit('profile.username-availability.burst|'.$ip.'|'.$userKey, 1, 8),
                $this->apiLimit('profile.username-availability.sustained|'.$ip.'|'.$userKey, 10, 30),
                $this->apiLimit('profile.username-availability.ip|'.$ip, 1, 20),
                $this->apiLimit('profile.username-availability.username|'.$ip.'|'.$username, 1, 6),
            ];
        });

        RateLimiter::for('profile.email-change.request', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('profile.email-change.request|'.$ip.'|'.$userKey, 10, 3);
        });

        RateLimiter::for('profile.email-change.verify', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('profile.email-change.verify|'.$ip.'|'.$userKey, 10, 8);
        });

        RateLimiter::for('profile.password.update', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('profile.password.update|'.$ip.'|'.$userKey, 10, 5);
        });

        RateLimiter::for('auth.confirm-password', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('auth.confirm-password|'.$ip.'|'.$userKey, 10, 5);
        });

        RateLimiter::for('profile.account-delete.confirm', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('profile.account-delete.confirm|'.$ip.'|'.$userKey, 10, 5);
        });

        RateLimiter::for('notifications.browser-push', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return [
                $this->apiLimit('notifications.browser-push.burst|'.$ip.'|'.$userKey, 1, 12),
                $this->apiLimit('notifications.browser-push.sustained|'.$ip.'|'.$userKey, 10, 40),
            ];
        });

        RateLimiter::for('notifications.telegram', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return [
                $this->apiLimit('notifications.telegram.burst|'.$ip.'|'.$userKey, 1, 8),
                $this->apiLimit('notifications.telegram.sustained|'.$ip.'|'.$userKey, 10, 20),
            ];
        });

        RateLimiter::for('telegram.webhook', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';

            return $this->apiLimit('telegram.webhook|'.$ip, 1, 120);
        });

        RateLimiter::for('session-token', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('session-token|'.$ip.'|'.$userKey, 1, 30);
        });

        RateLimiter::for('speech.token', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('speech.token|'.$ip.'|'.$userKey, 1, 20);
        });

        RateLimiter::for('support.create', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->authLimit('support.create|'.$ip.'|'.$userKey, 10, 5, 'subject');
        });

        RateLimiter::for('support.reply', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';
            $ticketKey = $this->routeParameterKey($request, 'ticket', 'ticket');

            return $this->authLimit('support.reply|'.$ip.'|'.$userKey.'|'.$ticketKey, 1, 500, 'message');
        });

        RateLimiter::for('support.close', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->authLimit('support.close|'.$ip.'|'.$userKey, 5, 10, 'ticket');
        });

        RateLimiter::for('support.presence', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';
            $ticketKey = $this->routeParameterKey($request, 'ticket', 'ticket');

            return $this->apiLimit('support.presence|'.$ip.'|'.$userKey.'|'.$ticketKey, 5, 180);
        });

        RateLimiter::for('games.create', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->authLimit('games.create|'.$ip.'|'.$userKey, 10, 8, 'title');
        });

        // The refusal screen this answers carries writes of its own: an offer sweep, a refused
        // event row, a promo quote and two counters. Its ceiling must answer a plain 429 and never
        // `games.create`, whose refusal flashes old input that hides the limit screen itself.
        RateLimiter::for('games.create_view', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return Limit::perMinute(30)->by('games.create_view|'.$ip.'|'.$userKey);
        });

        RateLimiter::for('games.drafts', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return [
                $this->apiLimit('games.drafts.burst|'.$ip.'|'.$userKey, 1, 30),
                $this->apiLimit('games.drafts.sustained|'.$ip.'|'.$userKey, 10, 180),
            ];
        });

        RateLimiter::for('games.uploads', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return [
                $this->apiLimit('games.uploads.burst|'.$ip.'|'.$userKey, 1, 20),
                $this->apiLimit('games.uploads.sustained|'.$ip.'|'.$userKey, 10, 120),
            ];
        });

        // Its own limiter: polling an upload's state must not spend the upload budget
        // (`reports/media-blocked-feedback-20261020/`).
        RateLimiter::for('games.media-state', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return [
                // One followed upload spends up to ten polls, and a set is built with several
                // pictures at once, so the window holds a whole form rather than one slot
                $this->apiLimit('games.media-state.burst|'.$ip.'|'.$userKey, 1, 60),
                $this->apiLimit('games.media-state.sustained|'.$ip.'|'.$userKey, 10, 300),
            ];
        });

        RateLimiter::for('games.play', function (Request $request) {
            $limits = $this->playSurfaceLimits($request, 'games.play|'.$this->playRouteKey($request));
            $signInPage = match ($request->route()?->getName()) {
                'games.guest-gate.register' => '/register',
                'games.guest-gate.login' => '/login',
                default => null,
            };

            return $signInPage === null ? $limits : array_map(
                fn (Limit $limit): Limit => $limit->response(
                    fn (Request $request) => redirect()->to(Localization::path($signInPage, (string) $request->route('locale'))),
                ),
                $limits,
            );
        });

        RateLimiter::for('games.grouping.check', function (Request $request) {
            return array_map(function (Limit $limit): Limit {
                $refuse = $limit->responseCallback;

                return $limit->response(fn (Request $request, array $headers) => $refuse(
                    $request,
                    $headers + ['Cache-Control' => 'private, no-store, max-age=0'],
                ));
            }, $this->playSurfaceLimits($request, $this->playRouteKey($request), 240, 1200));
        });

        RateLimiter::for('games.online.token', function (Request $request) {
            return $this->playSurfaceLimits($request, 'games.online.token');
        });

        // Server-to-server only: the Node game server is one address behind the shared
        // internal secret, so the ceiling is per route rather than per player.
        RateLimiter::for('games.online.internal', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $route = (string) ($request->route()?->getName() ?: 'internal');

            return $this->apiLimit('games.online.internal|'.$route.'|'.$ip, 1, 600);
        });

        RateLimiter::for('live.internal', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $route = (string) ($request->route()?->getName() ?: 'internal');
            $caller = app(LiveSupervisorClient::class)->hasValidSecret($request) ? 'supervisor' : 'unknown';

            return $this->apiLimit('live.internal|'.$route.'|'.$caller.'|'.$ip, 1, 300);
        });

        foreach (['token', 'bot-games', 'lessons', 'report', 'blocks'] as $chessBucket) {
            RateLimiter::for('chess.'.$chessBucket, function (Request $request) use ($chessBucket) {
                $userId = (string) ($request->user()?->getAuthIdentifier() ?? '');

                return $this->apiLimit(
                    'chess.'.$chessBucket.'|'.($userId !== '' ? 'u'.$userId : 'ip'.($request->ip() ?: 'unknown')),
                    1,
                    30,
                );
            });
        }

        RateLimiter::for('billing.checkout', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->authLimit('billing.checkout|'.$ip.'|'.$userKey, 10, 10, 'payment_method');
        });

        // Dismissals come from a dialog the buyer may open on five routes, so they get their
        // own bucket rather than the one the payment submit draws on.
        RateLimiter::for('billing.premium_offer', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('billing.premium_offer|'.$ip.'|'.$userKey, 20, 60);
        });

        // The checkout view beacon fires on an opened modal, so it may never spend the
        // bucket the payment submit itself draws on.
        RateLimiter::for('billing.checkout_view', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('billing.checkout_view|'.$ip.'|'.$userKey, 10, 30);
        });

        // The dialog fetches its panel on the first open, on every surface that carries a pay
        // action, so it gets its own bucket rather than the view beacon's: one open spends one
        // of each otherwise.
        RateLimiter::for('billing.checkout_panel', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('billing.checkout_panel|'.$ip.'|'.$userKey, 20, 60);
        });

        // Re-opening an unfinished payment link may not spend the bucket the payment
        // submit itself draws on.
        RateLimiter::for('billing.checkout_resume', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('billing.checkout_resume|'.$ip.'|'.$userKey, 10, 15);
        });

        // Opening the campaign window writes at most one row per buyer per campaign per local
        // day, and it fires on an opened modal and on every plan or rail the buyer switches to,
        // so it may never spend the bucket the payment submit itself draws on.
        RateLimiter::for('billing.checkout_hold', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('billing.checkout_hold|'.$ip.'|'.$userKey, 10, 60);
        });

        // Re-opening a closed window is a press the buyer makes, so it gets its own bucket
        // rather than competing with the refreshes the page spends the one above on.
        RateLimiter::for('billing.checkout_hold_restart', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('billing.checkout_hold_restart|'.$ip.'|'.$userKey, 10, 60);
        });

        // Portal, cancel and provider-invoice links each cost one call to the payment
        // provider, so they get their own bucket instead of spending the checkout's.
        RateLimiter::for('billing.provider_link', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->authLimit('billing.provider_link|'.$ip.'|'.$userKey, 10, 10, 'payment_method');
        });

        RateLimiter::for('billing.promo', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('billing.promo|'.$ip.'|'.$userKey, 5, 20);
        });

        RateLimiter::for('org.quote', function (Request $request) {
            return $this->apiLimit('org.quote|'.($request->ip() ?: 'unknown'), 1, 60);
        });

        RateLimiter::for('org.invites', function (Request $request) {
            // Keyed on the organization, not the acting admin: two admins must not
            // double the school's hourly invite budget. A caller who may not invite falls
            // back to its own identity: its refused posts must not spend the school's.
            $user = $request->user();

            if ($user === null) {
                return $this->apiLimit('org.invites|ip|'.($request->ip() ?: 'unknown'), 60, 30);
            }

            // Resolved once per request: a limiter closure runs before the controller
            // and must not add a query of its own to every invite POST.
            $attribute = 'org.invites.scope';
            $scope = (string) $request->attributes->get($attribute, '');

            if ($scope === '') {
                $named = $request->route('organization') ?? $request->input('organization');
                $uuid = $named instanceof Organization ? $named->uuid : (is_string($named) ? $named : '');
                $organizationId = (string) (OrganizationMember::query()
                    ->when($uuid !== '', fn ($memberships) => $memberships
                        ->whereHas('organization', fn ($school) => $school->where('uuid', $uuid)))
                    ->forConsole($user->getAuthIdentifier())
                    ->whereIn('role', OrganizationRole::managerValues())
                    ->value('organization_id') ?: '');

                $scope = $organizationId !== ''
                    ? 'o'.$organizationId
                    : 'u'.$user->getAuthIdentifier();

                $request->attributes->set($attribute, $scope);
            }

            return $this->apiLimit('org.invites|'.$scope, 60, 30);
        });

        RateLimiter::for('org.manage', function (Request $request) {
            $userKey = (string) (optional($request->user())->getAuthIdentifier() ?: 'guest');

            return $this->apiLimit('org.manage|'.$userKey, 1, 30);
        });

        RateLimiter::for('org.join', function (Request $request) {
            $userKey = (string) (optional($request->user())->getAuthIdentifier() ?: 'guest');

            return Limit::perMinutes(60, 20)
                ->by('org.join.user|'.$userKey)
                ->response(function (Request $request, array $headers) {
                    $retryAfter = max(60, (int) ($headers['Retry-After'] ?? 60));
                    $code = $request->input('join_code');

                    return $request->expectsJson()
                        ? ApiResponse::rateLimit($retryAfter, $headers)
                        : back()
                            ->withInput(is_string($code) && mb_strlen($code) <= JoinOrganizationRequest::MAX_LENGTH ? ['join_code' => $code] : [])
                            ->with('join_code_wait', true)
                            ->withErrors(['join_code' => trans_choice('organization.errors.join_too_many_attempts', (int) ceil($retryAfter / 60))]);
                });
        });

        RateLimiter::for('org.lead', function (Request $request) {
            return $this->apiLimit('org.lead|'.($request->ip() ?: 'unknown'), 60, 5);
        });

        RateLimiter::for('billing.webhook', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            // The webhook routes carry no {provider} parameter, so derive a
            // per-endpoint discriminator from the route name (or path) to keep
            // providers isolated instead of sharing one bucket.
            $provider = $request->route()?->getName() ?: $request->path();

            return $this->apiLimit('billing.webhook|'.$provider.'|'.$ip, 1, 120);
        });

        RateLimiter::for('free-games.rankings', function (Request $request) {
            return $this->freeGameLimits($request, 'rankings', 5, 30, 5, 200);
        });

        RateLimiter::for('free-games.rounds', function (Request $request) {
            return $this->freeGameLimits($request, 'rounds', 1, 30, 1, 300);
        });

        RateLimiter::for('free-games.progress', function (Request $request) {
            return $this->freeGameLimits($request, 'progress', 1, 240, 1, 2000);
        });

        RateLimiter::for('free-games.analytics', function (Request $request) {
            return $this->freeGameLimits($request, 'analytics', 1, 30, 1, 300);
        });

        RateLimiter::for('free-games.play-token', function (Request $request) {
            return $this->freeGameLimits($request, 'play-token', 1, 10, 1, 60);
        });

        RateLimiter::for('materials.crossword.generate', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';
            // The daily bound is what the account may cost us, and this route group is
            // behind `auth`, so the address only hands the same teacher a second allowance.
            $accountKey = $userKey !== 'guest' ? $userKey : 'ip:'.$ip;

            $limits = [
                $this->materialsBurstLimit('materials.crossword.generate|'.$ip.'|'.$userKey, 10, 6),
            ];

            // Only two of the four routes reach the provider, and neither a spent platform
            // day nor a spent account day may take the two that cost nothing offline with
            // them. Owner decision 2026-11-17 (SEC-18).
            if (in_array($request->route()?->getName(), self::AI_DISPATCHING_ROUTES, true)) {
                array_unshift(
                    $limits,
                    $this->dailyAiPlatformLimit(),
                    $this->dailyAiGenerationLimit($accountKey),
                );
            }

            return $limits;
        });

        // The deck is the most expensive generation in the application, so it carries its
        // own bucket — a burst here never spends the crossword route's, nor the reverse.
        // The two daily ceilings are read here rather than returned as Limit objects:
        // ThrottleRequests hashes a named limiter's key with the limiter's own name, so a
        // Limit under a second name would open a second daily bucket and silently lift
        // both ceilings off the most expensive generation in the application.
        RateLimiter::for('materials.presentation.generate', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';
            $accountKey = $userKey !== 'guest' ? $userKey : 'ip:'.$ip;

            return $this->dailyAiCeilingRefusal($accountKey)
                ?? [$this->materialsBurstLimit('materials.presentation.generate|'.$ip.'|'.$userKey, 10, 4)];
        });

        // The passage writer reaches the provider on every call, so it carries the daily
        // ceilings and a bucket of its own: a burst here never spends the crossword
        // route's, nor the reverse, although both consume the same monthly allowance.
        RateLimiter::for('materials.reading.generate', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';
            $accountKey = $userKey !== 'guest' ? $userKey : 'ip:'.$ip;

            return $this->dailyAiCeilingRefusal($accountKey)
                ?? [$this->materialsBurstLimit('materials.reading.generate|'.$ip.'|'.$userKey, 10, 6)];
        });

        // Polling only: it never spends an AI allowance. Sized from the poll interval and
        // max_wait, so one attempt's whole lifetime plus a reload stays well inside it.
        RateLimiter::for('materials.attempt.status', function (Request $request) {
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('materials.attempt.status|'.$userKey, 1, AiGenerationConfig::statusLimitPerMinute());
        });

        RateLimiter::for('materials.saved', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $userKey = (string) optional($request->user())->getAuthIdentifier() ?: 'guest';

            return $this->apiLimit('materials.saved|'.$ip.'|'.$userKey, 1, 30);
        });

        RateLimiter::for('search', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $user = $request->user();
            $userKey = $user ? (string) $user->getAuthIdentifier() : 'guest';

            return [
                $this->apiLimit('search.burst|'.$ip.'|'.$userKey, 1, $request->user() ? 45 : 20),
                $this->apiLimit('search.sustained|'.$ip.'|'.$userKey, 10, $request->user() ? 240 : 90),
            ];
        });

        // The catalogue is a public, unauthenticated GET over an indexed table; the
        // ceiling is what keeps a scripted sweep of the whole catalogue visible rather
        // than free. Keyed on IP and identity together, because either alone is a bucket
        // a client can mint on demand.
        RateLimiter::for('library.index', function (Request $request) {
            $ip = $request->ip() ?: 'unknown';
            $user = $request->user();
            $userKey = $user ? (string) $user->getAuthIdentifier() : 'guest';

            return [
                $this->apiLimit('library.index.burst|'.$ip.'|'.$userKey, 1, $user ? 45 : 20),
                $this->apiLimit('library.index.sustained|'.$ip.'|'.$userKey, 10, $user ? 240 : 90),
            ];
        });

        // The reader HTML route and the mint endpoint are separate buckets on purpose: one
        // reader open is a page load *and* a POST, and a shared bucket would charge it
        // twice, halving the real ceiling.
        RateLimiter::for('library.read', fn (Request $request) => $this->libraryReaderLimits($request, 'read', 20, 60));

        RateLimiter::for('library.open', fn (Request $request) => $this->libraryReaderLimits($request, 'open', 20, 60));

        // The debounce rate, not the ping rate: 240 a minute is a client ignoring the
        // 600 ms debounce, so it is a ceiling for a bug rather than for a reader.
        RateLimiter::for('library.progress', fn (Request $request) => $this->libraryReaderLimits($request, 'progress', 240, 2000));

        RateLimiter::for('library.save', fn (Request $request) => $this->libraryReaderLimits($request, 'save', 30, 120));

        // One account can only hold one reaction per post, so this bucket is an
        // anti-hammering ceiling, not a product limit. Keyed on identity and
        // address together: either alone is a bucket a client can mint.
        RateLimiter::for('blog.react', fn (Request $request) => $this->identityAndIpLimits($request, 'blog.react', 60, 600));

        RateLimiter::for('home-cards.events', fn (Request $request) => $this->identityAndIpLimits($request, 'home-cards.events', 60, 3000, GuestBinding::existingHash($request->hasSession() ? $request->session() : null)));

        RateLimiter::for('lessons.rate', fn (Request $request) => $this->apiLimit('lessons.rate|'.$this->accountOrAddressKey($request), 1, 10));

        RateLimiter::for('lessons.event', fn (Request $request) => $this->apiLimit('lessons.event|'.$this->accountOrAddressKey($request), 1, 60));

        // Generous ceilings: pages legitimately load many images, and one shared address
        // is a whole classroom, but a public GET must not become an unbounded
        // CDN-fetch / DB-write amplifier.
        RateLimiter::for('media.images', function (Request $request) {
            return $this->identityAndIpLimits($request, 'media.images', 300, 600);
        });

        // Its own bucket rather than `media.images`. Cover URLs are public and one per
        // book, so a sweep of the catalogue is the shape that fills a bucket, and each
        // miss costs a decode and a resize. Sharing the bucket would let that sweep
        // refuse every other image on the page from the same address. The ceilings match
        // media.images until staging prices the real cold-miss rate.
        RateLimiter::for('library.covers', function (Request $request) {
            return $this->identityAndIpLimits($request, 'library.covers', 300, 600);
        });
    }

    private function authLimit(string $key, int $decayMinutes, int $maxAttempts, string $errorField): Limit
    {
        return Limit::perMinutes($decayMinutes, $maxAttempts)
            ->by($key)
            ->response(function (Request $request, array $headers) use ($errorField) {
                $retryAfter = max(60, (int) ($headers['Retry-After'] ?? 60));
                $minutes = max(1, (int) ceil($retryAfter / 60));
                $message = (string) __('auth.messages.too_many_attempts', ['minutes' => $minutes]);

                // `fetch` follows a redirect and reads the 200 it lands on as success, so a
                // throttled JSON submission has to refuse with its own status.
                if ($request->expectsJson()) {
                    return response()->json([
                        'message' => $message,
                        'errors' => [$errorField => [$message]],
                    ], 429, $headers);
                }

                return back()
                    ->withInput($request->except(['password', 'password2']))
                    ->with('auth_throttle_until', now()->addSeconds($retryAfter)->timestamp)
                    ->withErrors([$errorField => $message]);
            });
    }

    /**
     * Two buckets, not one. The per-browser bucket is what a classroom needs: on
     * the shared literal `guest` a whole NAT shared one allowance and a single
     * student's play threw away everyone else's honest submissions. The per-IP
     * bucket is what the platform needs: a session key alone is renewable by
     * dropping a cookie, which would leave no ceiling on new guest rows at all.
     *
     * @return list<Limit>
     */
    private function freeGameLimits(
        Request $request,
        string $endpoint,
        int $playerDecayMinutes,
        int $playerAttempts,
        int $ipDecayMinutes,
        int $ipAttempts,
    ): array {
        $ip = $request->ip() ?: 'unknown';
        $game = (string) $request->route('game', 'game');
        $prefix = 'free-games.'.$endpoint.'|'.$game.'|'.$ip;
        $limits = [$this->apiLimit($prefix.'|any', $ipDecayMinutes, $ipAttempts)];
        $identity = $this->requestIdentityKey($request);

        if ($identity !== null) {
            $limits[] = $this->apiLimit($prefix.'|'.$identity, $playerDecayMinutes, $playerAttempts);
        }

        return $limits;
    }

    /**
     * @return array<int, Limit>
     */
    private function libraryReaderLimits(Request $request, string $endpoint, int $identityAttempts, int $ipAttempts): array
    {
        return $this->identityAndIpLimits($request, 'library.'.$endpoint, $identityAttempts, $ipAttempts);
    }

    /**
     * A soft anti-bot split for the play surface, never a refusal. A call that carries a
     * browser context gets the classroom-sized pair; one that does not keeps the old
     * strict per-address ceiling, so a whole NAT is never blocked by one player and a
     * headless client is never handed the wide bucket.
     *
     * @return array<int, Limit>
     */
    private function playSurfaceLimits(Request $request, string $prefix, int $identityAttempts = 120, int $ipAttempts = 600): array
    {
        if (! EnsureTrustedBrowserApiRequest::hasTrustedBrowserContext($request)) {
            return [$this->apiLimit($prefix.'|strict|'.($request->ip() ?: 'unknown'), 1, 60)];
        }

        return $this->identityAndIpLimits($request, $prefix, $identityAttempts, $ipAttempts);
    }

    /**
     * A guest identity that changes per request is not a limiter. The guest key is the
     * durable binding, read and never minted here; when it is absent — a first visit, a
     * cleared browser, a scripted client that stores nothing — there is no binding to key
     * on and the bucket collapses to the IP one alone.
     *
     * @return array<int, Limit>
     */
    private function identityAndIpLimits(Request $request, string $prefix, int $identityAttempts, int $ipAttempts, ?string $browser = null): array
    {
        $ip = $request->ip() ?: 'unknown';
        $limits = [$this->apiLimit($prefix.'|ip|'.$ip, 1, $ipAttempts)];
        $identity = $browser ?? $this->requestIdentityKey($request);

        if ($identity !== null) {
            $limits[] = $this->apiLimit($prefix.'|id|'.$identity, 1, $identityAttempts);
        }

        return $limits;
    }

    private function accountOrAddressKey(Request $request): string
    {
        $userId = $request->user()?->getAuthIdentifier();

        return $userId !== null ? 'u'.$userId : 'ip'.($request->ip() ?: 'unknown');
    }

    private function requestIdentityKey(Request $request): ?string
    {
        $userId = $request->user()?->getAuthIdentifier();

        return $userId !== null
            ? 'u'.$userId
            : GuestBinding::existingHash($request->hasSession() ? $request->session() : null);
    }

    private function dailyAiGenerationLimit(string $accountKey): Limit
    {
        $maxAttempts = AiGenerationMeter::accountLimit();
        // The window's decay is fixed when the day's first request creates it, so midnight is
        // the moment the refusal names.
        $minutesLeftToday = max(1, (int) ceil(now()->diffInSeconds(now()->endOfDay()) / 60));

        return Limit::perMinutes($minutesLeftToday, $maxAttempts)
            ->by(AiGenerationMeter::accountLimitKey($accountKey))
            // The request never spends this bound: the job that pays the provider does, in the
            // same process as the charge. The callback must exist and return false, because a
            // limit without one is hit by ThrottleRequests on its pre-pass instead.
            ->after(fn (): bool => false)
            ->response(function (Request $request, array $headers) {
                return response()->json([
                    'success' => false,
                    'message' => (string) __('materials.errors.daily_ai_limit_reached'),
                ], 429, $headers);
            });
    }

    private function dailyAiPlatformLimit(): Limit
    {
        $maxAttempts = AiGenerationMeter::platformLimit();
        $minutesLeftToday = max(1, (int) ceil(now()->diffInSeconds(now()->endOfDay()) / 60));

        return Limit::perMinutes($minutesLeftToday, $maxAttempts)
            ->by(AiGenerationMeter::platformLimitKey())
            ->after(fn (): bool => false)
            ->response(function (Request $request, array $headers) use ($maxAttempts, $minutesLeftToday) {
                if (Cache::add('materials.ai.platform_limit_logged', true, $minutesLeftToday * 60)) {
                    Log::warning('materials.ai.platform_limit_reached', ['limit' => $maxAttempts]);
                }

                return response()->json([
                    'success' => false,
                    'message' => (string) __('materials.errors.ai_not_configured'),
                ], 429, $headers);
            });
    }

    /**
     * The shared daily ceilings, read straight from the meter's own counters so every
     * dispatching route answers to one platform-wide bound and one per-account bound.
     */
    private function dailyAiCeilingRefusal(string $accountKey): ?\Illuminate\Http\JsonResponse
    {
        $meter = app(AiGenerationMeter::class);
        $retryAfter = AiGenerationMeter::decaySeconds();

        $refusal = function (string $message, int $limit) use ($retryAfter): \Illuminate\Http\JsonResponse {
            return response()->json(['success' => false, 'message' => $message], 429, [
                'Retry-After' => $retryAfter,
                'X-RateLimit-Limit' => $limit,
                'X-RateLimit-Remaining' => 0,
            ]);
        };

        $platformLimit = AiGenerationMeter::platformLimit();

        if ($meter->platformSpent() >= $platformLimit) {
            if (Cache::add('materials.ai.platform_limit_logged', true, $retryAfter)) {
                Log::warning('materials.ai.platform_limit_reached', ['limit' => $platformLimit]);
            }

            return $refusal((string) __('materials.errors.ai_not_configured'), $platformLimit);
        }

        $accountLimit = AiGenerationMeter::accountLimit();

        if ($meter->accountSpent($accountKey) >= $accountLimit) {
            return $refusal((string) __('materials.errors.daily_ai_limit_reached'), $accountLimit);
        }

        return null;
    }

    private function materialsBurstLimit(string $key, int $decayMinutes, int $maxAttempts): Limit
    {
        return Limit::perMinutes($decayMinutes, $maxAttempts)
            ->by($key)
            ->response(function (Request $request, array $headers) {
                $retryAfter = max(60, (int) ($headers['Retry-After'] ?? 60));
                $minutes = max(1, (int) ceil($retryAfter / 60));

                return response()->json([
                    'success' => false,
                    'message' => (string) __('auth.messages.too_many_attempts', ['minutes' => $minutes]),
                ], 429, $headers);
            });
    }

    private function apiLimit(string $key, int $decayMinutes, int $maxAttempts): Limit
    {
        return Limit::perMinutes($decayMinutes, $maxAttempts)
            ->by($key)
            ->response(function (Request $request, array $headers) {
                $retryAfter = max(60, (int) ($headers['Retry-After'] ?? 60));

                return ApiResponse::rateLimit($retryAfter, $headers);
            });
    }

    /**
     * The play bucket discriminator. A shared literal fallback merged every route without
     * a `contentSet` — each demo slug, the baraban answer, the roster divide — into one
     * bucket, so an absent parameter falls back to the route name instead.
     */
    private function playRouteKey(Request $request): string
    {
        $name = (string) ($request->route()?->getName() ?: 'games.play');

        foreach (['contentSet', 'slug', 'roster'] as $parameter) {
            $value = $this->routeParameterKey($request, $parameter, '');

            if ($value !== '') {
                return $name.'|'.(mb_check_encoding($value, 'ASCII') ? strtolower($value) : 'other');
            }
        }

        return $name;
    }

    private function routeParameterKey(Request $request, string $parameter, string $fallback): string
    {
        $value = $request->route($parameter);

        if (is_object($value) && method_exists($value, 'getRouteKey')) {
            return (string) $value->getRouteKey();
        }

        if (is_scalar($value)) {
            $normalized = trim((string) $value);

            if ($normalized !== '') {
                return $normalized;
            }
        }

        return $fallback;
    }

    /**
     * Monthly storage-hygiene sweep for media nothing references any more.
     *
     * Report-only on purpose: without --apply the command just logs what it
     * would remove, so a bad match can never silently destroy user media. An
     * operator reviews the log and reruns it with --apply.
     *
     * The other schedules live in bootstrap/app.php.
     */
    private function registerMediaHygieneSchedule(): void
    {
        Schedule::command('media:prune-orphans')
            ->monthlyOn(1, '04:30')
            ->withoutOverlapping(120);

        Schedule::command('media:prune-orphans --disk=cdn')
            ->monthlyOn(1, '04:40')
            ->withoutOverlapping(120);
    }

    private function registerSearchIndexObservers(): void
    {
        foreach ([
            ContentSet::class,
            SavedItem::class,
            BlogPost::class,
            VideoLesson::class,
            Lesson::class,
            EducationSubject::class,
            OnlineQuizSubject::class,
            Plan::class,
            LibraryBook::class,
        ] as $modelClass) {
            $modelClass::saved(fn (Model $model) => $this->queueSearchDocumentRefresh($model));
            $modelClass::deleted(fn (Model $model) => $this->queueSearchDocumentRefresh($model, true));

            if (in_array(SoftDeletes::class, class_uses_recursive($modelClass), true)) {
                $modelClass::restored(fn (Model $model) => $this->queueSearchDocumentRefresh($model));
            }
        }
    }

    private function queueSearchDocumentRefresh(Model $model, bool $delete = false): void
    {
        $modelId = (int) $model->getKey();
        if ($modelId <= 0) {
            return;
        }

        RefreshSearchDocumentJob::dispatch($model::class, $modelId, $delete)->afterCommit();
    }

    /**
     * Filament resolves `originalRequest` for every sidebar entry, but it gates the
     * rebuild on the `X-Livewire` header while Livewire only fills the path and method
     * that rebuild needs on the `livewire/update` route. Anything else rebuilds a
     * request with an empty method, and `RouteCollection::match()` answers 405 from
     * inside the sidebar. Gate on the route instead, and fall back to the live request
     * when the rebuild is refused anyway: a nav entry that misses its active state is
     * a cosmetic loss, a 405 on every admin page is not.
     */
    private function guardFilamentOriginalRequest(): void
    {
        $this->app->scoped('originalRequest', function (): Request {
            if (! app(HandleRequests::class)->isLivewireRoute()) {
                return request();
            }

            try {
                $persistentMiddleware = app(PersistentMiddleware::class);
                $request = (new ReflectionMethod($persistentMiddleware, 'makeFakeRequest'))
                    ->invoke($persistentMiddleware);

                if (! $request instanceof Request) {
                    return request();
                }

                (new ReflectionMethod($persistentMiddleware, 'getRouteFromRequest'))
                    ->invoke($persistentMiddleware, $request);

                return $request;
            } catch (HttpException) {
                return request();
            }
        });
    }

    private function configureViteHotFile(ViteManager $vite): void
    {
        $hotFile = $vite->hotFile();

        if (! is_file($hotFile)) {
            return;
        }

        $hotUrl = trim((string) @file_get_contents($hotFile));

        if ($hotUrl === '' || ! $this->viteDevServerIsReachable($hotUrl)) {
            $vite->useHotFile(storage_path('framework/vite.hot.disabled'));
        }
    }

    private function viteDevServerIsReachable(string $hotUrl): bool
    {
        $parts = parse_url($hotUrl);

        if ($parts === false || ! isset($parts['host'])) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? 'http'));
        $host = (string) $parts['host'];
        $port = isset($parts['port'])
            ? (int) $parts['port']
            : (in_array($scheme, ['https', 'wss'], true) ? 443 : 80);
        $transport = in_array($scheme, ['https', 'wss'], true) ? 'tls://' : '';

        $connection = @fsockopen($transport.$host, $port, $errorNumber, $errorMessage, 0.2);

        if (! is_resource($connection)) {
            return false;
        }

        fclose($connection);

        return true;
    }

    /**
     * bootstrap/app.php runs before the environment file is loaded, so the proxy list
     * is resolved here where config() is available. TrustProxies reads the static at
     * request time, which is after every provider has booted.
     */
    public function configureTrustedProxies(): void
    {
        $configured = trim((string) config('app.trusted_proxies', ''));

        if ($configured === '') {
            return;
        }

        TrustProxies::at($configured === '*'
            ? '*'
            : array_values(array_filter(array_map('trim', explode(',', $configured)))));
    }

    /**
     * The money paths record partial refunds, unordered provider states and rejected webhooks at
     * `warning`; when no channel the default logger writes to keeps that level they vanish silently.
     */
    private function enforceWarningLogFloor(): void
    {
        $default = (string) config('logging.default', 'stack');
        $channels = (string) config("logging.channels.{$default}.driver") === 'stack'
            ? (array) config("logging.channels.{$default}.channels", [])
            : [$default];
        $severity = array_flip(['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency']);

        foreach ($channels as $channel) {
            $level = strtolower(trim((string) config('logging.channels.'.trim((string) $channel).'.level', 'debug')));

            if (($severity[$level] ?? PHP_INT_MAX) <= $severity['warning']) {
                return;
            }
        }

        throw new \RuntimeException('LOG_LEVEL must not be stricter than warning in production.');
    }

    private function firstTelegramConfigWarningThisHour(): bool
    {
        try {
            return Cache::add('telegram.disabled_incomplete_configuration.warned', true, now()->addHour());
        } catch (\Throwable) {
            return true;
        }
    }

    private function enforceProductionSecurityConfig(): void
    {
        if (app()->environment(['local', 'testing'])) {
            return;
        }

        if ((bool) config('app.debug', false)) {
            throw new \RuntimeException('APP_DEBUG must be disabled in production.');
        }

        if (! (bool) config('session.encrypt', false)) {
            throw new \RuntimeException('SESSION_ENCRYPT must be enabled in production.');
        }

        if (! (bool) config('session.secure', false)) {
            throw new \RuntimeException('SESSION_SECURE_COOKIE must be enabled in production.');
        }

        if (config('session.driver') !== 'database') {
            throw new \RuntimeException('SESSION_DRIVER must be database in production so realtime revocation is enforceable.');
        }

        $sessionConnection = trim((string) config('session.connection', ''));
        if ($sessionConnection !== '' && $sessionConnection !== config('database.default')) {
            throw new \RuntimeException('SESSION_CONNECTION must use the default realtime MySQL database in production.');
        }

        if (! app()->isProduction()) {
            return;
        }

        foreach (['APP_URL' => config('app.url'), 'PUBLIC_APP_URL' => config('app.public_url')] as $key => $url) {
            $url = trim((string) $url);

            if ($key === 'PUBLIC_APP_URL' && $url === '') {
                continue;
            }

            if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https'
                || trim((string) parse_url($url, PHP_URL_HOST)) === '') {
                throw new \RuntimeException($key.' must be an absolute HTTPS URL in production.');
            }
        }

        if (trim((string) config('app.trusted_proxies', '')) === '*') {
            throw new \RuntimeException('TRUSTED_PROXIES wildcard is not allowed in production.');
        }

        $this->enforceWarningLogFloor();

        if ((bool) config('edugames.payments.allow_fake_seeding', false)) {
            throw new \RuntimeException('BILLING_ALLOW_FAKE_SEEDING must be disabled in production.');
        }

        if ((bool) config('edugames.notifications.browser_push.enabled', false)) {
            foreach ([
                'BROWSER_PUSH_VAPID_SUBJECT' => trim((string) config('edugames.notifications.browser_push.vapid.subject')),
                'BROWSER_PUSH_VAPID_PUBLIC_KEY' => trim((string) config('edugames.notifications.browser_push.vapid.public_key')),
                'BROWSER_PUSH_VAPID_PRIVATE_KEY' => trim((string) config('edugames.notifications.browser_push.vapid.private_key')),
            ] as $key => $value) {
                if ($value === '') {
                    throw new \RuntimeException($key.' must be configured when browser push is enabled.');
                }
            }

            if (! (bool) config('edugames.notifications.browser_push.http_verify', true)) {
                throw new \RuntimeException('BROWSER_PUSH_HTTP_VERIFY must be enabled in production.');
            }
        }

        // Telegram is toggled from Admin -> Settings, so an incomplete configuration
        // must never abort boot: throwing here would take down every request and
        // every artisan command, including the panel needed to undo it. Fail safe
        // by disabling the channel and leaving a trace instead.
        if ((bool) config('edugames.notifications.telegram.enabled', false)) {
            $secret = trim((string) config('edugames.notifications.telegram.webhook_secret'));

            $missing = collect([
                'bot_token' => trim((string) config('edugames.notifications.telegram.bot_token')),
                'bot_username' => trim((string) config('edugames.notifications.telegram.bot_username')),
                'webhook_secret' => $secret,
            ])->filter(fn (string $value): bool => $value === '')->keys()->all();

            if ($missing !== [] || strlen($secret) < 32) {
                config(['edugames.notifications.telegram.enabled' => false]);

                if ($this->firstTelegramConfigWarningThisHour()) {
                    Log::warning('telegram.disabled_incomplete_configuration', [
                        'missing' => $missing,
                        'webhook_secret_too_short' => $missing === [] && strlen($secret) < 32,
                    ]);
                }
            }
        }

        if (! (bool) config('edugames.mail.http_verify', true)) {
            throw new \RuntimeException('MAIL_ALLOW_INSECURE_TLS must be disabled in production.');
        }

        if (config('mail.default') === 'log') {
            throw new \RuntimeException('MAIL_MAILER must not be "log" in production.');
        }

        if (! (bool) config('edugames.openai.http_verify', true)) {
            throw new \RuntimeException('OPENAI_HTTP_VERIFY must be enabled in production.');
        }

        $this->assertProductionCdnHost((string) config('edugames.media.cdn.base_url'));
        $this->assertProductionCdnHost((string) config('edugames.media.cdn.internal_url'));

        if (in_array('*', (array) config('reverb.apps.apps.0.allowed_origins', []), true)) {
            throw new \RuntimeException('REVERB_ALLOWED_ORIGINS cannot contain * in production.');
        }

        $gameTokenSecret = trim((string) config('edugames.game_online.token_secret'));
        $gameInternalSecret = trim((string) config('edugames.game_online.internal_secret'));
        $quizTokenSecret = trim((string) config('edugames.online_quiz.token_secret'));

        foreach ([
            'GAME_ONLINE_TOKEN_SECRET' => $gameTokenSecret,
            'GAME_ONLINE_INTERNAL_SECRET' => $gameInternalSecret,
            'ONLINE_QUIZ_TOKEN_SECRET' => $quizTokenSecret,
        ] as $key => $secret) {
            $normalizedSecret = strtolower($secret);
            $isPlaceholder = str_contains($secret, '<');

            foreach (['change-me', 'change-this', 'generate-', 'placeholder', 'example-secret', 'replace-with'] as $marker) {
                $isPlaceholder = $isPlaceholder || str_contains($normalizedSecret, $marker);
            }

            if (strlen($secret) < 32 || $isPlaceholder || $secret === 'edugames-online-default-secret') {
                throw new \RuntimeException($key.' must be configured with at least 32 characters in production.');
            }
        }

        if ($gameTokenSecret === $gameInternalSecret || $gameTokenSecret === $quizTokenSecret || $gameInternalSecret === $quizTokenSecret) {
            throw new \RuntimeException('Realtime secrets must be unique in production.');
        }

        if ((bool) config('chess.enabled', false)) {
            $chessTokenSecret = trim((string) config('chess.token_secret'));
            $chessInternalSecret = trim((string) config('chess.internal_secret'));

            foreach ([
                'CHESS_TOKEN_SECRET' => $chessTokenSecret,
                'CHESS_INTERNAL_SECRET' => $chessInternalSecret,
            ] as $key => $secret) {
                $normalizedSecret = strtolower($secret);
                $isPlaceholder = str_contains($secret, '<');

                foreach (['change-me', 'change-this', 'generate-', 'placeholder', 'example-secret', 'replace-with'] as $marker) {
                    $isPlaceholder = $isPlaceholder || str_contains($normalizedSecret, $marker);
                }

                if (strlen($secret) < 32 || $isPlaceholder) {
                    throw new \RuntimeException($key.' must be configured with at least 32 characters in production.');
                }
            }

            $realtimeSecrets = [$gameTokenSecret, $gameInternalSecret, $quizTokenSecret, $chessTokenSecret, $chessInternalSecret];

            if (count(array_unique($realtimeSecrets)) !== count($realtimeSecrets)) {
                throw new \RuntimeException('Realtime secrets must be unique in production.');
            }
        }

        $internalHealthToken = trim((string) config('edugames.internal_health.token'));

        if ($internalHealthToken !== '' && strlen($internalHealthToken) < 32) {
            throw new \RuntimeException('INTERNAL_HEALTH_TOKEN must be at least 32 characters in production when set.');
        }
    }

    private function assertProductionCdnHost(string $url): void
    {
        if ((bool) config('edugames.media.cdn.enabled', false) === false) {
            return;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host !== 'cdn.edugames.uz') {
            throw new \RuntimeException('CDN media host must be cdn.edugames.uz in production.');
        }
    }

    private function superadminShouldDeferToPolicy(string $ability, array $arguments = []): bool
    {
        if (in_array($ability, ['delete', 'deleteAny', 'forceDelete', 'forceDeleteAny', 'restore', 'restoreAny'], true)) {
            return true;
        }

        if (in_array($ability, ['refund', 'cancel', 'createForUser'], true)) {
            return true;
        }

        $record = $arguments[0] ?? null;

        if (in_array($ability, ['create', 'update'], true) && $this->isBillingSubject($record)) {
            return true;
        }

        if ($ability !== 'update') {
            return false;
        }

        return ($record instanceof Role && in_array($record->name, config('admin.protected_roles', []), true))
            || ($record instanceof Permission && in_array($record->name, config('admin.protected_permissions', []), true));
    }

    private function isBillingSubject(mixed $record): bool
    {
        $subject = is_object($record) ? $record::class : $record;

        return in_array($subject, [Payment::class, Subscription::class], true);
    }
}
