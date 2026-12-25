<?php

namespace App\Services\Auth;

use App\Listeners\NotifyNewDeviceSignIn;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use App\Support\AdminSupport;
use App\Support\Localization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AdminImpersonationService
{
    private const IMPERSONATION_GUARD = 'web';

    public const SESSION_IMPERSONATOR_ID = 'admin.impersonator_id';

    private const SESSION_IMPERSONATOR_NAME = 'admin.impersonator_name';

    private const SESSION_TARGET_ID = 'admin.impersonation_target_id';

    private const SESSION_RETURN_URL = 'admin.impersonation_return_url';

    private const SESSION_STARTED_AT = 'admin.impersonation_started_at';

    private const SESSION_AUTHORITY_EPOCH = 'admin.impersonation_epoch';

    private const HANDOFF_TTL_SECONDS = 60;

    public function __construct(
        private readonly DeviceSessionService $devices,
        private readonly AdminAuditLogService $audit,
    ) {}

    public function start(Request $request, User $actor, User $target, ?string $returnUrl = null): string
    {
        $this->assertMayImpersonate($actor, $target);

        // The panel answers on its own hostname, so a session started here would belong to
        // that host and never reach the public site. The grant crosses as a single-use
        // token redeemed on the application host instead.
        if (self::needsCrossHostHandoff()) {
            return $this->issueHandoff($actor, $target, $returnUrl);
        }

        return $this->begin($request, $actor, $target, $returnUrl);
    }

    /**
     * The token is the only credential the redeeming request carries — it arrives on a
     * different hostname with no panel session behind it — so it is single-use, short
     * lived, and the authorization is re-run here rather than inherited from issue time.
     */
    public function redeem(Request $request, string $token): string
    {
        $key = self::handoffKey($token);
        $lock = Cache::lock($key.':lock', self::HANDOFF_TTL_SECONDS);

        if (! $lock->get()) {
            $this->refuseHandoff('concurrent_redemption');
        }

        try {
            $payload = Cache::pull($key);
        } finally {
            $lock->release();
        }

        if (! is_array($payload)) {
            $this->refuseHandoff('unknown_or_expired');
        }

        $actor = User::query()->find($payload['actor_id'] ?? 0);
        $target = User::query()->find($payload['target_id'] ?? 0);

        if (! $actor instanceof User || ! $target instanceof User) {
            $this->refuseHandoff('account_missing');
        }

        try {
            $this->assertMayImpersonate($actor, $target);
        } catch (AuthorizationException $exception) {
            Log::error('admin.impersonation.handoff_refused', ['reason' => 'authorization']);

            throw $exception;
        }

        return $this->begin($request, $actor, $target, $payload['return_url'] ?? null);
    }

    private function refuseHandoff(string $reason): never
    {
        Log::error('admin.impersonation.handoff_refused', ['reason' => $reason]);

        throw new NotFoundHttpException;
    }

    /**
     * Impersonation ("login as user") is a superadmin-only capability. Other admin roles
     * hold users.update but must not be able to assume another user's session.
     */
    private function assertMayImpersonate(User $actor, User $target): void
    {
        if ($actor->is($target) || ! $actor->isSuperAdmin() || ! $actor->can('update', $target)) {
            throw new AuthorizationException;
        }

        if ($actor->isBanned() || $target->trashed()) {
            throw new AuthorizationException;
        }

        // Entering the site as another administrator belongs to one account, and that
        // account is entered by nobody. Without a configured id nobody is entered at all.
        $ownerId = (int) config('admin.impersonation.administrator_actor_id');

        if ($ownerId <= 0) {
            throw new AuthorizationException;
        }

        if ((int) $target->getKey() === $ownerId
            || ($target->hasAdminAccess() && (int) $actor->getKey() !== $ownerId)) {
            throw new AuthorizationException;
        }
    }

    public function mayImpersonate(?User $actor, User $target): bool
    {
        if (! $actor instanceof User) {
            return false;
        }

        try {
            $this->assertMayImpersonate($actor, $target);
        } catch (AuthorizationException) {
            return false;
        }

        return true;
    }

    private function issueHandoff(User $actor, User $target, ?string $returnUrl): string
    {
        $token = Str::random(64);

        Cache::put(self::handoffKey($token), [
            'actor_id' => $actor->getKey(),
            'target_id' => $target->getKey(),
            'return_url' => $returnUrl,
        ], now()->addSeconds(self::HANDOFF_TTL_SECONDS));

        return rtrim(self::appUrl(), '/').'/impersonation/enter/'.$token;
    }

    /**
     * The cache holds the digest, so a dump of it yields nothing redeemable.
     */
    private static function handoffKey(string $token): string
    {
        return 'admin.impersonation.handoff:'.hash('sha256', $token);
    }

    public static function needsCrossHostHandoff(): bool
    {
        $configured = trim((string) config('admin.panel.domain'));
        $panelHost = strtolower((string) (parse_url($configured, PHP_URL_HOST) ?: $configured));
        $appHost = strtolower((string) (parse_url(self::appUrl(), PHP_URL_HOST) ?: ''));

        return $panelHost !== '' && $appHost !== '' && $panelHost !== $appHost;
    }

    private static function appUrl(): string
    {
        return trim((string) (config('app.public_url') ?: config('app.url')));
    }

    private function begin(Request $request, User $actor, User $target, ?string $returnUrl): string
    {
        // The first remembered sign-in fills an empty token, which would read as a revocation.
        if (blank($actor->getRememberToken())) {
            $actor->forceFill(['remember_token' => Str::random(60)])->save();
        }

        $request->attributes->set(NotifyNewDeviceSignIn::IMPERSONATION_ATTRIBUTE, true);
        $this->webGuard()->login($target);
        $request->session()->regenerate();
        $request->session()->put([
            self::SESSION_IMPERSONATOR_ID => $actor->getKey(),
            self::SESSION_IMPERSONATOR_NAME => $actor->name,
            self::SESSION_TARGET_ID => $target->getKey(),
            self::SESSION_RETURN_URL => $returnUrl,
            self::SESSION_STARTED_AT => now()->timestamp,
            self::SESSION_AUTHORITY_EPOCH => self::authorityEpoch($actor),
        ]);

        $target->forceFill(['last_login_at' => now()])->save();
        $this->devices->clearRevokedFingerprintForCurrentRequest($request, $target);
        $this->devices->syncCurrentSession($request, $target, true);

        $this->audit->record(
            $actor,
            $target,
            'user.impersonation_started',
            __('admin.audit.summaries.impersonation_started'),
            context: ['return_url' => $returnUrl],
        );

        return url(Localization::path('/dashboard', $target->locale ?: Localization::defaultLocale()));
    }

    public function stop(Request $request): string
    {
        $refusal = $this->authorityRefusal($request);

        if ($refusal !== null) {
            return $this->abandon($request, $refusal);
        }

        $impersonated = $request->user();
        $impersonatorId = (int) $request->session()->pull(self::SESSION_IMPERSONATOR_ID, 0);
        $impersonatorName = (string) $request->session()->pull(self::SESSION_IMPERSONATOR_NAME, '');
        $targetId = (int) $request->session()->pull(self::SESSION_TARGET_ID, 0);
        $returnUrl = $this->normalizeReturnUrl((string) $request->session()->pull(self::SESSION_RETURN_URL, ''));
        $impersonator = $impersonatorId > 0 ? User::query()->find($impersonatorId) : null;

        if (! $impersonator instanceof User || ! $impersonator->hasAdminAccess()) {
            return $this->abandon($request, 'impersonator_not_admin', $impersonatorId);
        }

        if ($targetId <= 0) {
            return $this->abandon($request, 'target_missing', $impersonatorId);
        }

        if (! $impersonated instanceof User || (int) $impersonated->getKey() !== $targetId) {
            return $this->abandon($request, 'target_mismatch', $impersonatorId);
        }

        $request->attributes->set(NotifyNewDeviceSignIn::IMPERSONATION_ATTRIBUTE, true);
        $this->webGuard()->login($impersonator);
        $request->session()->regenerate();
        $impersonator->forceFill(['last_login_at' => now()])->save();
        $this->devices->clearRevokedFingerprintForCurrentRequest($request, $impersonator);
        $this->devices->syncCurrentSession($request, $impersonator, true, signedInAt: now());

        $this->audit->record(
            $impersonator,
            $impersonated,
            'user.impersonation_stopped',
            __('admin.audit.summaries.impersonation_stopped'),
            context: ['impersonator_name' => $impersonatorName],
        );

        return $returnUrl !== '' ? $returnUrl : AdminSupport::panelUrl();
    }

    public function endWithoutAuthority(Request $request): ?string
    {
        if (! $request->hasSession() || ! $this->isActive($request)) {
            return null;
        }

        $refusal = $this->authorityRefusal($request);

        return $refusal === null
            ? null
            : $this->abandon($request, $refusal, event: 'admin.impersonation.ended');
    }

    private function authorityRefusal(Request $request): ?string
    {
        $impersonator = $this->impersonator($request);
        $target = $this->webGuard()->user();
        $startedAt = (int) $request->session()->get(self::SESSION_STARTED_AT, 0);
        $epoch = (string) $request->session()->get(self::SESSION_AUTHORITY_EPOCH, '');

        return match (true) {
            ! $impersonator instanceof User => 'impersonator_missing',
            ! $target instanceof User || ! $this->mayImpersonate($impersonator, $target) => 'impersonation_not_allowed',
            ! hash_equals(self::authorityEpoch($impersonator), $epoch) => 'authority_changed',
            now()->timestamp - $startedAt > (int) config('admin.impersonation.max_minutes', 60) * 60 => 'expired',
            default => null,
        };
    }

    private static function authorityEpoch(User $administrator): string
    {
        return hash_hmac(
            'sha256',
            $administrator->getAuthPassword().'|'.$administrator->getRememberToken(),
            (string) config('app.key'),
        );
    }

    private function abandon(
        Request $request,
        string $reason,
        ?int $impersonatorId = null,
        string $event = 'admin.impersonation.stop_refused',
    ): string {
        Log::warning($event, [
            'reason' => $reason,
            'impersonator_id' => $impersonatorId ?? (int) $request->session()->get(self::SESSION_IMPERSONATOR_ID, 0),
        ]);

        // logout() would also rotate the entered account's remember token on its own devices.
        $guard = $this->webGuard();
        $guard instanceof SessionGuard ? $guard->logoutCurrentDevice() : $guard->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return url(Localization::path('/login'));
    }

    public function isActive(Request $request): bool
    {
        return (int) $request->session()->get(self::SESSION_IMPERSONATOR_ID, 0) > 0;
    }

    public static function forgetSessionState(Request $request): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $request->session()->forget([
            self::SESSION_IMPERSONATOR_ID,
            self::SESSION_IMPERSONATOR_NAME,
            self::SESSION_TARGET_ID,
            self::SESSION_RETURN_URL,
            self::SESSION_STARTED_AT,
            self::SESSION_AUTHORITY_EPOCH,
        ]);
    }

    public function impersonatorName(Request $request): ?string
    {
        $name = trim((string) $request->session()->get(self::SESSION_IMPERSONATOR_NAME, ''));

        return $name !== '' ? $name : null;
    }

    public function impersonator(Request $request): ?User
    {
        $id = (int) $request->session()->get(self::SESSION_IMPERSONATOR_ID, 0);

        return $id > 0 ? User::query()->find($id) : null;
    }

    private function webGuard(): StatefulGuard
    {
        $guard = Auth::guard(self::IMPERSONATION_GUARD);

        if (! $guard instanceof StatefulGuard) {
            throw new RuntimeException('The "'.self::IMPERSONATION_GUARD.'" auth guard must be a stateful (session) guard.');
        }

        return $guard;
    }

    private function normalizeReturnUrl(string $url): string
    {
        $url = trim($url);
        $adminPath = trim((string) config('admin.panel.path', 'admin'), '/');
        $configured = trim((string) config('admin.panel.domain'));

        if ($url === '' || ($adminPath === '' && $configured === '')) {
            return '';
        }

        $parsedPath = trim((string) parse_url($url, PHP_URL_PATH), '/');

        // The comparison is on whole segments: a bare prefix test also accepts
        // `administrators/...`, which is a different route tree.
        if ($adminPath !== '' && $parsedPath !== $adminPath && ! str_starts_with($parsedPath, $adminPath.'/')) {
            return '';
        }

        // Once the panel has a hostname of its own the path stops identifying it: any host
        // can carry an `/admin` path, so the host is checked too.

        if ($configured === '') {
            // With no panel host configured the path is all this can vouch for, so a URL
            // carrying a foreign host is dropped rather than redirected to.
            $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?: ''));

            return $host === '' || $host === strtolower((string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: ''))
                ? $url
                : '';
        }

        $panelHost = strtolower((string) (parse_url($configured, PHP_URL_HOST) ?: $configured));

        return strtolower((string) (parse_url($url, PHP_URL_HOST) ?: '')) === $panelHost ? $url : '';
    }
}
