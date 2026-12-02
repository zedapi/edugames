<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Legal\ConsentService;
use App\Support\AdminSupport;
use App\Support\ApiResponse;
use App\Support\Localization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireCurrentLegalConsent
{
    /**
     * Reading what is being accepted, ending the session, deleting the account, switching
     * locale and refusing further e-mail must stay reachable from behind the gate; a consent screen that traps the subject
     * is not a consent screen.
     */
    private const EXEMPT_PREFIXES = ['legal.', 'auth.google.', 'filament.', 'livewire.', 'email.'];

    private const EXEMPT_ROUTES = [
        'logout',
        'profile',
        'profile.avatar.file',
        'impersonation.leave',
        'api.me.account.destroy',
        'api.locale.update',
        'api.me.locale.update',
    ];

    public function __construct(
        private readonly ConsentService $consents,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || $this->isExempt($request)) {
            return $next($request);
        }

        // The flag before the query (retro-07). There is no withdrawal to honour beside the
        // rollout dial any more (O-112), so nothing here needs the account's rows until the dial
        // says the gate can reach it. That ordering stopped being free the day a material version
        // bump left every account reading as missing the current document: the other way round
        // this is a cache read, and a database read on a miss, on every authenticated request for
        // every account, to arrive at a gate that is switched off.
        if (! $this->gateReaches($user)) {
            return $next($request);
        }

        $missing = $this->consents->cachedGateState($user);

        if ($missing === []) {
            return $next($request);
        }

        $target = Localization::path('/legal-consent', Localization::detect($request));

        if ($request->expectsJson()) {
            return ApiResponse::error(
                'legal_consent_required',
                'legal.consent.required',
                403,
                data: ['consent_url' => $target],
            );
        }

        // Only a GET is resumable; replaying a POST after the screen would submit it twice.
        if ($request->isMethod('GET')) {
            $request->session()->put('url.intended', $request->fullUrl());
        }

        return redirect()->to($target);
    }

    private function gateReaches(User $user): bool
    {
        // Frozen outranks the rollout dial: the population-wide gate cannot be reached by
        // flipping `enabled` alone.
        if (config('legal.reconsent.frozen', true)) {
            return false;
        }

        if (! config('legal.reconsent.enabled', false)) {
            return false;
        }

        $percentage = max(0, min(100, (int) config('legal.reconsent.percentage', 0)));

        if ($percentage <= 0) {
            return false;
        }

        if ($percentage >= 100) {
            return true;
        }

        return crc32('legal-reconsent:'.$user->getKey()) % 100 < $percentage;
    }

    private function isExempt(Request $request): bool
    {
        if (AdminSupport::isPanelRequest($request)) {
            return true;
        }

        $name = (string) $request->route()?->getName();

        if ($name === '') {
            return false;
        }

        if (\in_array($name, self::EXEMPT_ROUTES, true)) {
            return true;
        }

        foreach (self::EXEMPT_PREFIXES as $prefix) {
            if (str_starts_with($name, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
