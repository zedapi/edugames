<?php

namespace App\Support;

use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Games\CreationGate;
use Illuminate\Support\Facades\Log;

final class GameCreationLog
{
    public const REASON_BUSY = 'busy';

    public const REASON_VALIDATION = 'validation';

    /**
     * Only a creation-gate refusal is a monetisation signal; a validation error or a concurrent
     * save is not, and the aggregate cannot be split by reason afterwards.
     *
     * @param  list<string>  $fields
     */
    public static function refused(string $reason, ?string $gameKey, ?string $planCode, ?User $user, array $fields = []): void
    {
        $context = self::context($reason, $gameKey, $planCode, $user);

        if ($reason === self::REASON_VALIDATION) {
            $context['fields'] = $fields;
        }

        Log::info('games.create_refused', $context);

        if (in_array($reason, CreationGate::REFUSAL_REASONS, true)) {
            self::record(DailyAnalyticsService::EVENT_CREATE_REFUSED, $reason, $gameKey, $user);
        }
    }

    public static function gateShown(CreationGate $gate, User $user): void
    {
        Log::info('games.create_gate_shown', self::context((string) $gate->reason, $gate->surface, $gate->planCode, $user));
        self::record(DailyAnalyticsService::EVENT_CREATE_GATE_SHOWN, (string) $gate->reason, $gate->surface, $user);
    }

    private static function record(string $event, string $reason, ?string $gameKey, ?User $user): void
    {
        try {
            app(DailyAnalyticsService::class)->recordUserEvent($event, $user, trim($reason.'|'.(string) $gameKey, '|'));
        } catch (\Throwable $exception) {
            Log::warning('games.create_event_not_recorded', [
                'event' => $event,
                'reason' => $exception::class,
            ]);
        }
    }

    /**
     * @param  iterable<string>  $keys
     * @return list<string>
     */
    public static function fieldNames(iterable $keys): array
    {
        $names = [];

        foreach ($keys as $key) {
            $names[] = (string) preg_replace('/\.\d+(?=\.|$)/', '.*', (string) $key);
        }

        return array_values(array_unique($names));
    }

    /**
     * @return array{reason: string, game_key: string|null, plan_code: string|null, user_id: int|null, country: string}
     */
    private static function context(string $reason, ?string $gameKey, ?string $planCode, ?User $user): array
    {
        return [
            'reason' => $reason,
            'game_key' => $gameKey,
            'plan_code' => $planCode,
            'user_id' => $user === null ? null : (int) $user->getKey(),
            'country' => app(DailyAnalyticsService::class)->isImpersonating()
                ? RequestCountry::UNRESOLVED
                : app(RequestCountry::class)->forRequest(request()),
        ];
    }
}
