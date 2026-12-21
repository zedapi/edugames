<?php

namespace App\Services\Analytics;

use App\Models\User;
use App\Models\UserAttribution;
use App\Support\CampaignTouch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Log;

class CampaignAttributionService
{
    private const SESSION_KEY = 'attribution.touches';

    public function enabled(): bool
    {
        return (bool) config('edugames.attribution.enabled', false);
    }

    /**
     * Record an arrival. A request that carries no campaign, no click identifier and no
     * external referrer is not an arrival: it writes nothing and sets no cookie, so a
     * direct visit after a campaign visit never overwrites the campaign — the rule Google
     * states as "A direct-traffic visit that follows a referred visit will never override an
     * existing referrer" (support.google.com/analytics/answer/11242841).
     */
    public function capture(Request $request): void
    {
        $touch = CampaignTouch::fromRequest($request);

        if ($touch === null) {
            return;
        }

        $stored = $this->stored($request);
        $first = $stored['first'] ?? $touch;
        $count = $stored['count'] + 1;

        $this->remember($request, $first, $touch, $count);
    }

    /**
     * Attach what this browser carries to the account it just created. Written once: a
     * registration is attributed once and never re-attributed, so a second call over the same
     * account is a no-op rather than a correction.
     */
    public function attachToUser(Request $request, User $user): void
    {
        if (! $this->enabled()) {
            return;
        }

        try {
            if (UserAttribution::query()->where('user_id', $user->getKey())->exists()) {
                return;
            }

            $stored = $this->stored($request);
            $first = $stored['first'];
            $last = $stored['last'] ?? $first;

            $columns = $first instanceof CampaignTouch
                ? $first->columns('first') + ($last instanceof CampaignTouch ? $last->columns('last') : [])
                : $this->directColumns();

            UserAttribution::query()->create($columns + [
                'user_id' => $user->getKey(),
                'touch_count' => max($stored['count'], $first instanceof CampaignTouch ? 1 : 0),
                'first_touch_at' => $first?->value('touch_at') ?? now(),
                'last_touch_at' => $last?->value('touch_at') ?? now(),
            ]);
        } catch (\Throwable $exception) {
            // An account must exist even when its attribution cannot be written: this runs on
            // the request that completes somebody's registration.
            Log::warning('attribution.attach_failed', [
                'user_id' => $user->getKey(),
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @return array{first: CampaignTouch|null, last: CampaignTouch|null, count: int}
     */
    public function stored(Request $request): array
    {
        $payload = $this->sessionPayload($request) ?? $this->cookiePayload();

        if ($payload === null) {
            return ['first' => null, 'last' => null, 'count' => 0];
        }

        $first = is_array($payload['f'] ?? null) ? CampaignTouch::fromShortArray($payload['f']) : null;
        $last = is_array($payload['l'] ?? null) ? CampaignTouch::fromShortArray($payload['l']) : null;

        return [
            'first' => $first,
            'last' => $last ?? $first,
            'count' => max(0, (int) ($payload['n'] ?? 0)),
        ];
    }

    private function remember(Request $request, CampaignTouch $first, CampaignTouch $last, int $count): void
    {
        $budget = max(64, (int) config('edugames.attribution.payload_max_bytes', 512));
        $repeat = $first->toShortArray() === $last->toShortArray();

        // One arrival is stored once, not as two copies of itself: `stored()` reads an absent
        // `l` as `f`, so a first campaign visit gets the whole budget instead of half of it.
        // A tagged Google Ads landing URL fills half a 512-byte budget on its own.
        [$firstFitted, $dropped] = $first->reducedTo($repeat ? $budget - 24 : intdiv($budget - 24, 2));

        if ($firstFitted === null) {
            Log::warning('attribution.payload_rejected', ['dropped' => $dropped]);

            return;
        }

        $payload = ['f' => $firstFitted->toShortArray(), 'n' => $count];

        if (! $repeat) {
            [$lastFitted, $lastDropped] = $last->reducedTo(intdiv($budget - 24, 2));
            $dropped = [...$dropped, ...$lastDropped];

            if ($lastFitted === null) {
                Log::warning('attribution.payload_rejected', ['dropped' => $lastDropped]);
            } else {
                $payload['l'] = $lastFitted->toShortArray();
            }
        }

        if ($dropped !== []) {
            Log::warning('attribution.payload_truncated', ['dropped' => array_values(array_unique($dropped))]);
        }

        if ($request->hasSession()) {
            $request->session()->put(self::SESSION_KEY, $payload);
        }

        Cookie::queue(
            (string) config('edugames.attribution.cookie', 'edugames_attr'),
            (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            max(1, (int) config('edugames.attribution.cookie_days', 90)) * 24 * 60,
            '/',
            null,
            null,
            true,
            false,
            'Lax',
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function sessionPayload(Request $request): ?array
    {
        if (! $request->hasSession()) {
            return null;
        }

        $payload = $request->session()->get(self::SESSION_KEY);

        return is_array($payload) ? $payload : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function cookiePayload(): ?array
    {
        $raw = Cookie::get((string) config('edugames.attribution.cookie', 'edugames_attr'));

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $payload = json_decode($raw, true);

        return is_array($payload) ? $payload : null;
    }

    /**
     * @return array<string, string>
     */
    private function directColumns(): array
    {
        return [
            'first_source' => UserAttribution::SOURCE_DIRECT,
            'first_medium' => UserAttribution::MEDIUM_NONE,
            'last_source' => UserAttribution::SOURCE_DIRECT,
            'last_medium' => UserAttribution::MEDIUM_NONE,
        ];
    }
}
