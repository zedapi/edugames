<?php

namespace App\Services\Games;

use App\Http\Middleware\RecordVisitorAnalytics;
use App\Support\ApiResponse;
use App\Support\GuestBinding;
use App\Support\GuestNetworkExclusions;
use App\Support\Localization;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class GuestRoundQuota
{
    public const CODE = 'guest_round_quota';

    public const SHAPE_OK = 'ok';

    public const SHAPE_API = 'api';

    private const UNAVAILABLE_LOG_TTL_SECONDS = 3600;

    public function __construct(
        private readonly GuestPlayExperiment $experiment,
        private readonly GuestNetworkExclusions $exclusions,
    ) {}

    /**
     * Consumes one unit for a bucketed guest and answers the gate payload the response
     * carries, or null when nothing applies. A refusal aborts with the rail's own body.
     *
     * Call it only where the surface has already validated its play token, and after
     * every check that can still refuse the round: a forged token and a refused request
     * must never cost a visitor a round. Where a fallible step remains, pass
     * `spend: false` and call `spend()` once the round exists.
     *
     * @return array<string, mixed>|null
     */
    public function enforce(?Authenticatable $user, Request $request, string $shape = self::SHAPE_OK, bool $spend = true): ?array
    {
        if (! $this->applies($user, $request)) {
            // The bot and empty-agent exemption is the cheapest evasion there is, so it is
            // counted: the 48-hour stop gate reads it beside the unbound hole.
            if ($user === null) {
                $this->experiment->record(GuestPlayExperiment::CONTROL, GuestPlayExperiment::COUNTER_EXEMPT_STARTS);
            }

            return null;
        }

        $hash = GuestBinding::existingHash($request->hasSession() ? $request->session() : null);

        if ($hash === null) {
            $this->experiment->record(GuestPlayExperiment::CONTROL, GuestPlayExperiment::COUNTER_UNBOUND_STARTS);

            return $this->refusesUnbound()
                ? $this->refuse($request, $shape, GuestPlayExperiment::UNBOUND, $this->limit())
                : null;
        }

        $state = $this->state($hash, $request);

        if ($state === null || $state['excluded']) {
            return null;
        }

        $variant = (string) $state['variant'];
        $limit = (int) $state['limit'];
        $attempts = (int) $state['attempts'];
        $gated = (bool) $state['gated'];
        $atLimit = (bool) $state['at_limit'];

        if ($atLimit && $gated && $variant === GuestPlayExperiment::HARD) {
            $this->experiment->record($variant, GuestPlayExperiment::COUNTER_REFUSALS);
            $this->experiment->record($variant, GuestPlayExperiment::COUNTER_MODAL_DELIVERED);

            return $this->refuse($request, $shape, $variant, $limit);
        }

        $showModal = false;

        if ($atLimit && $gated) {
            $showModal = $this->markSoftShow($hash, $variant, $attempts);
        }

        if ($spend) {
            $this->count($hash, $variant, $attempts, $limit);
        }

        if (! $gated) {
            return null;
        }

        return $this->payload($request, $variant, $limit, $attempts + 1, $showModal, false);
    }

    /**
     * The unit a deferred `enforce()` left unspent, for a surface that can still fail
     * between the decision and the round: a round that never happened costs nothing.
     */
    public function spend(?Authenticatable $user, Request $request): void
    {
        if (! $this->applies($user, $request)) {
            return;
        }

        $hash = GuestBinding::existingHash($request->hasSession() ? $request->session() : null);

        if ($hash === null) {
            return;
        }

        $state = $this->state($hash, $request);

        if ($state === null || $state['excluded']) {
            return;
        }

        $this->count($hash, (string) $state['variant'], (int) $state['attempts'], (int) $state['limit']);
    }

    /**
     * The same state, for the page the guest is about to play on, so the refusal is on
     * screen before the first round is started. Never consumes a unit.
     *
     * @return array<string, mixed>|null
     */
    public function pageState(?Authenticatable $user, Request $request): ?array
    {
        if (! $this->applies($user, $request)) {
            return null;
        }

        $hash = GuestBinding::existingHash($request->hasSession() ? $request->session() : null);

        if ($hash === null) {
            return null;
        }

        $variant = $this->experiment->variantFor($hash);

        // Every bucketed guest's page opens are counted, control included: the ad surface
        // is the page, so a treatment-only counter would have nothing to be compared with.
        $this->experiment->record($variant, GuestPlayExperiment::COUNTER_PLAY_PAGE_VIEWS);

        if (! $this->experiment->isTreatment($variant) || ! $this->experiment->gateEnabled()) {
            return null;
        }

        $attempts = $this->attempts($hash);

        if ($attempts === null) {
            return null;
        }

        $limit = $this->limit();

        return $this->payload(
            $request,
            $variant,
            $limit,
            $attempts,
            false,
            $attempts >= $limit && $variant === GuestPlayExperiment::HARD,
        );
    }

    /**
     * Attributes a completed registration to the arm of a browser that started a counted
     * round today. The binding is read directly: by the time an auth writer calls this the
     * visitor is already signed in, so `applies()` and `quotaIdentity()` would classify the
     * request as a signed-in one and lose the attribution.
     */
    public function recordRegistration(Request $request): void
    {
        if (! $this->experiment->enabled()) {
            return;
        }

        $hash = GuestBinding::existingHash($request->hasSession() ? $request->session() : null);

        if ($hash === null) {
            return;
        }

        $attempts = $this->attempts($hash);

        if ($attempts === null || $attempts < 1) {
            return;
        }

        $variant = $this->experiment->variantFor($hash);

        $this->experiment->record($variant, GuestPlayExperiment::COUNTER_REGISTRATIONS);

        if ($attempts >= $this->limit()) {
            $this->experiment->record($variant, GuestPlayExperiment::COUNTER_REGISTRATIONS_EXPOSED);
        }
    }

    public function limit(): int
    {
        return max(1, (int) config('edugames.guest_round_quota.limit', 3));
    }

    /**
     * @return array<string, mixed>
     */
    public function refusalBody(Request $request, string $variant, int $limit): array
    {
        return [
            'ok' => false,
            'code' => self::CODE,
            'message' => __($this->messageKey($variant), ['limit' => $limit]),
            'guest_gate' => $this->payload($request, $variant, $limit, $limit, true, true),
        ];
    }

    private function refuse(Request $request, string $shape, string $variant, int $limit): never
    {
        $headers = ['Cache-Control' => 'private, no-store, max-age=0'];

        if ($shape === self::SHAPE_API) {
            abort(ApiResponse::error(
                self::CODE,
                $this->messageKey($variant),
                Response::HTTP_FORBIDDEN,
                data: ['guest_gate' => $this->payload($request, $variant, $limit, $limit, true, true)],
                headers: $headers,
                replace: ['limit' => $limit],
            ));
        }

        abort(response()->json($this->refusalBody($request, $variant, $limit), Response::HTTP_FORBIDDEN, $headers));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Request $request, string $variant, int $limit, int $used, bool $showModal, bool $blocked): array
    {
        $locale = Localization::detect($request);

        return [
            'variant' => $variant,
            'limit' => $limit,
            'used' => $used,
            'remaining' => max(0, $limit - $used),
            // `blocked` is the only field a client may branch the seal on: `show_modal` says
            // a soft modal is due, and the variant alone cannot say whether play may start.
            'blocked' => $blocked,
            'show_modal' => $showModal,
            'resets_at' => $this->resetsAt(),
            'google_url' => route('games.guest-gate.google', ['locale' => $locale]),
            'register_url' => route('games.guest-gate.register', ['locale' => $locale]),
            'login_url' => route('games.guest-gate.login', ['locale' => $locale]),
        ];
    }

    private function applies(?Authenticatable $user, Request $request): bool
    {
        return $this->experiment->enabled()
            && $user === null
            && ! RecordVisitorAnalytics::isBotAgent($request->userAgent());
    }

    /**
     * @return array<string, mixed>|null null when the quota store cannot answer
     */
    private function state(string $hash, Request $request): ?array
    {
        $attempts = $this->attempts($hash);

        if ($attempts === null) {
            return null;
        }

        $variant = $this->experiment->variantFor($hash);
        $limit = $this->limit();
        $atLimit = $attempts >= $limit;
        $gated = $this->experiment->isTreatment($variant) && $this->experiment->gateEnabled();

        return [
            'variant' => $variant,
            'limit' => $limit,
            'attempts' => $attempts,
            'at_limit' => $atLimit,
            'gated' => $gated,
            // Last, and only for a visitor the gate would actually reach: the lookup is a
            // MaxMind read on the surface that carries almost all of this platform's play.
            'excluded' => $atLimit && $gated && $this->exclusions->excludes($request),
        ];
    }

    private function messageKey(string $variant): string
    {
        return $variant === GuestPlayExperiment::UNBOUND
            ? 'games.errors.guest_round_quota_unbound'
            : 'games.errors.guest_round_quota';
    }

    private function resetsAt(): string
    {
        return now()->copy()->addDay()->startOfDay()->toIso8601String();
    }

    private function count(string $hash, string $variant, int $attempts, int $limit): void
    {
        if ($attempts === 0) {
            $this->experiment->addVisitor($variant, GuestPlayExperiment::SKETCH_BUCKETED, $hash);
        }

        $this->experiment->record($variant, GuestPlayExperiment::COUNTER_ROUND_STARTS);

        // The crossing is read from the counter the start itself moved, never from the
        // attempts this request read earlier: two concurrent starts both see the stale
        // value and neither would recognise the allowance being consumed.
        $consumed = $this->increment($hash) ?? $attempts + 1;

        if ($consumed === $limit) {
            $this->experiment->record($variant, GuestPlayExperiment::COUNTER_LIMIT_REACHED);
        }

        // Written where the allowance is consumed, not on the next attempt: a gated guest's
        // next click is cancelled in the browser, so a write on that request would exist for
        // the never-gated arms alone and the arms' denominators would not be comparable. The
        // sketch dedups, so a start past the allowance re-adds rather than double-counts.
        if ($consumed >= $limit) {
            $this->experiment->addVisitor($variant, GuestPlayExperiment::SKETCH_EXPOSED, $hash);
        }
    }

    private function markSoftShow(string $hash, string $variant, int $attempts): bool
    {
        $key = 'guest-gate-shows:'.$this->experiment->id().':'.$this->dateKey().':'.$hash;
        $maxShows = max(1, (int) config('edugames.guest_round_quota.soft_max_shows_per_day', 3));
        $every = max(1, (int) config('edugames.guest_round_quota.soft_reshow_every', 6));

        try {
            $state = Cache::store($this->store())->get($key);
            $shows = max(0, (int) ($state['shows'] ?? 0));
            $lastAt = max(0, (int) ($state['last_at'] ?? 0));

            if ($shows >= $maxShows) {
                return false;
            }

            if ($shows > 0 && ($attempts - $lastAt) < $every) {
                return false;
            }

            Cache::store($this->store())->put(
                $key,
                ['shows' => $shows + 1, 'last_at' => $attempts],
                $this->decaySeconds(),
            );
        } catch (Throwable $exception) {
            // No record of what this guest has already been shown means no new show: an
            // unreachable store must not turn into a modal on every round.
            $this->reportUnavailable($exception);

            return false;
        }

        $this->experiment->record($variant, GuestPlayExperiment::COUNTER_MODAL_MARKED);

        return true;
    }

    private function attempts(string $hash): ?int
    {
        try {
            return (int) RateLimiter::attempts($this->quotaKey($hash));
        } catch (Throwable $exception) {
            $this->reportUnavailable($exception);

            return null;
        }
    }

    private function increment(string $hash): ?int
    {
        try {
            return (int) RateLimiter::increment($this->quotaKey($hash), $this->decaySeconds());
        } catch (Throwable $exception) {
            $this->reportUnavailable($exception);

            return null;
        }
    }

    private function quotaKey(string $hash): string
    {
        return 'guest-round-quota:'.$this->experiment->id().':'.$this->dateKey().':'.$hash;
    }

    private function dateKey(): string
    {
        return now()->format('Ymd');
    }

    private function decaySeconds(): int
    {
        return max(60, (int) now()->diffInSeconds(now()->copy()->addDay()->startOfDay(), true) + 60);
    }

    private function store(): string
    {
        return (string) config('cache.limiter', config('cache.default', 'array'));
    }

    private function refusesUnbound(): bool
    {
        return $this->experiment->gateEnabled()
            && strtolower(trim((string) config('edugames.guest_round_quota.unbound_behaviour', 'allow'))) === 'refuse';
    }

    private function reportUnavailable(Throwable $exception): void
    {
        try {
            if (! Cache::add('guest-quota:store-unavailable', true, self::UNAVAILABLE_LOG_TTL_SECONDS)) {
                return;
            }
        } catch (Throwable) {
            return;
        }

        Log::warning('guest_quota.store_unavailable', ['exception' => $exception::class]);
    }
}
