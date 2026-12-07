<?php

namespace App\Services\Games;

use App\Support\GuestBinding;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

class GuestPlayExperiment
{
    public const CONTROL = 'control';

    /**
     * A payload label, never an arm: a visitor with no durable binding is bucketed into
     * nothing, and `control` would tell a client it is in the never-gated population.
     */
    public const UNBOUND = 'unbound';

    public const SKETCH_BUCKETED = 'bucketed';

    public const SKETCH_EXPOSED = 'exposed';

    public const COUNTER_PLAY_PAGE_VIEWS = 'play_page_views';

    public const COUNTER_ROUND_STARTS = 'round_starts';

    public const COUNTER_LIMIT_REACHED = 'limit_reached';

    public const COUNTER_REFUSALS = 'refusals';

    public const COUNTER_MODAL_MARKED = 'modal_marked';

    public const COUNTER_MODAL_DELIVERED = 'modal_delivered';

    public const COUNTER_REGISTRATIONS = 'registrations';

    public const COUNTER_UNBOUND_STARTS = 'unbound_starts';

    public const COUNTER_EXEMPT_STARTS = 'exempt_starts';

    public const COUNTER_GATE_CLICK_PREFIX = 'gate_clicks_';

    public const SOFT = 'soft';

    public const HARD = 'hard';

    private const TREATMENTS = [self::SOFT, self::HARD];

    private const SHARE_SCALE = 10000;

    private const TTL_SECONDS = 60 * 60 * 24 * 8;

    private const MISCONFIGURED_LOG_TTL_SECONDS = 3600;

    public function id(): string
    {
        return trim((string) config('edugames.guest_round_quota.experiment.id', ''));
    }

    /**
     * Counting and bucketing share one precondition: without a usable salt and a legal
     * share set there is no stable arm, so neither the baseline nor the gate may run.
     */
    public function enabled(): bool
    {
        if (! (bool) config('edugames.guest_round_quota.counting_enabled', false)) {
            // A gate switched on over counting switched off refuses nobody — this method
            // returns false and `gateEnabled()` follows it — but it is the one combination
            // that means the operator believes a gate is running, so it is logged.
            if ((bool) config('edugames.guest_round_quota.gate_enabled', false)) {
                $this->reportMisconfigured();
            }

            return false;
        }

        if ($this->id() === '' || $this->salt() === '' || $this->shares() === null) {
            $this->reportMisconfigured();

            return false;
        }

        return true;
    }

    public function gateEnabled(): bool
    {
        if (! (bool) config('edugames.guest_round_quota.gate_enabled', false)) {
            return false;
        }

        if (! $this->enabled()) {
            $this->reportMisconfigured();

            return false;
        }

        return true;
    }

    public function variantFor(string $bindingHash): string
    {
        $shares = $this->shares();

        if ($shares === null || $bindingHash === '') {
            return self::CONTROL;
        }

        $digest = hash_hmac('sha256', $this->id().'|'.$bindingHash, $this->salt());
        $bucket = (int) (hexdec(substr($digest, 0, 8)) % self::SHARE_SCALE);
        $cumulative = 0;

        foreach ($shares as $variant => $share) {
            $cumulative += $share;

            if ($bucket < $cumulative) {
                return $variant;
            }
        }

        return self::CONTROL;
    }

    public function isTreatment(string $variant): bool
    {
        return $variant !== self::CONTROL && array_key_exists($variant, (array) $this->shares());
    }

    public function record(string $variant, string $counter, int $count = 1): void
    {
        if ($count < 1 || $variant === '' || $counter === '' || ! $this->enabled()) {
            return;
        }

        $date = $this->today();

        $this->safely(function () use ($date, $variant, $counter, $count): void {
            Redis::hIncrBy($this->counterKey($date), $this->id().'|'.$variant.'|'.$counter, $count);
            Redis::expire($this->counterKey($date), self::TTL_SECONDS);
        });
    }

    public function addVisitor(string $variant, string $sketch, string $bindingHash): void
    {
        if ($variant === '' || $bindingHash === '' || ! $this->enabled()) {
            return;
        }

        $date = $this->today();
        $key = $this->sketchKey($date, $variant, $sketch);

        $this->safely(function () use ($key, $bindingHash): void {
            Redis::pfAdd($key, ['g:'.$bindingHash]);
            Redis::expire($key, self::TTL_SECONDS);
        });
    }

    /**
     * Attribute a completed registration to the guest arm that existed before
     * authentication. This intentionally reads the binding directly: after the
     * auth writer logs the user in, quotaIdentity() would classify the request
     * as signed in and lose the experiment attribution.
     */
    public function recordRegistration(Request $request): void
    {
        if (! $this->enabled()) {
            return;
        }

        $hash = GuestBinding::existingHash($request->hasSession() ? $request->session() : null);

        if ($hash === null) {
            return;
        }

        $this->record($this->variantFor($hash), self::COUNTER_REGISTRATIONS);
    }

    public function counterKey(CarbonImmutable $date): string
    {
        return 'guest-exp:'.$date->format('Ymd');
    }

    public function sketchKey(CarbonImmutable $date, string $variant, string $sketch): string
    {
        return sprintf('guest-exp-hll:%s:%s:%s:%s', $date->format('Ymd'), $this->id(), $variant, $sketch);
    }

    /**
     * @return array<string, int>|null null when the configured shares are unusable
     */
    public function shares(): ?array
    {
        $configured = (array) config('edugames.guest_round_quota.experiment.shares', []);
        $shares = [];
        $total = 0;

        foreach ($configured as $variant => $share) {
            $name = is_string($variant) ? trim($variant) : '';
            $value = (int) $share;

            // Only the two arms whose behaviour this code implements are legal names: an
            // unknown arm would be bucketed into with no behaviour attached to it.
            if (! in_array($name, self::TREATMENTS, true)) {
                return null;
            }

            if ($value < 0 || $value > self::SHARE_SCALE) {
                return null;
            }

            $total += $value;

            if ($value > 0) {
                $shares[$name] = $value;
            }
        }

        return $total > self::SHARE_SCALE ? null : $shares;
    }

    private function salt(): string
    {
        return trim((string) config('edugames.guest_round_quota.experiment.salt', ''));
    }

    private function today(): CarbonImmutable
    {
        return now()->toImmutable()->startOfDay();
    }

    private function reportMisconfigured(): void
    {
        $this->safely(function (): void {
            if (! Cache::add('guest-quota:misconfigured', true, self::MISCONFIGURED_LOG_TTL_SECONDS)) {
                return;
            }

            Log::warning('guest_quota.misconfigured', [
                'experiment' => $this->id(),
                'salt_present' => $this->salt() !== '',
                'shares_usable' => $this->shares() !== null,
                'gate_enabled' => (bool) config('edugames.guest_round_quota.gate_enabled', false),
                'counting_enabled' => (bool) config('edugames.guest_round_quota.counting_enabled', false),
            ]);
        });
    }

    private function safely(callable $callback): void
    {
        try {
            $callback();
        } catch (Throwable) {
            // Measurement never costs a round: an unreachable store is missing data, not a refusal.
        }
    }
}
