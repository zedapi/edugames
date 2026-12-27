<?php

namespace App\Services\Live;

use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;
use Throwable;

class LiveGameClient
{
    private const PATH = '/internal/live/v2';

    private const TIMEOUT_SECONDS = 1.5;

    private const SLOW_SECONDS = 0.5;

    private const REST_SECONDS = 10;

    private const REST_KEY = 'live:game:rest';

    /**
     * @param  list<string>  $marks
     * @return array{rooms: list<LiveMatch>|null, matches: array<string, LiveMatch|false|null>}|null
     */
    public function look(int $userId, #[SensitiveParameter] array $marks): ?array
    {
        if (Cache::has(self::REST_KEY)) {
            return null;
        }

        $calls = array_filter([
            'rooms' => $this->call('/rooms', ['user_id' => $userId]),
            ...array_map(fn (string $mark): ?LiveSignedCall => $this->call('/room', ['room' => $mark]), array_combine($marks, $marks)),
        ]);
        $replies = $this->timed(fn (): array => Http::pool(fn (Pool $pool): array => array_map(
            fn (LiveSignedCall $call, string $name): mixed => $call->send($pool->as($name), $this->base(), self::TIMEOUT_SECONDS),
            $calls,
            array_keys($calls),
        )));
        $accepted = array_map(fn (string $name): ?Response => $calls[$name]->accept($replies[$name] ?? null), array_combine(array_keys($calls), array_keys($calls)));
        $found = [
            'rooms' => $this->readRooms($accepted['rooms'] ?? null),
            'matches' => array_map(fn (string $mark): LiveMatch|false|null => $this->readRoom($accepted[$mark] ?? null), array_combine($marks, $marks)),
        ];

        if ($found['rooms'] === null || in_array(null, $found['matches'], true)) {
            $this->rest();
        }

        return $found;
    }

    public function findByCode(#[SensitiveParameter] string $code): LiveMatch|false|null
    {
        return $this->room(['code' => $code]);
    }

    public function findByMark(#[SensitiveParameter] string $room): LiveMatch|false|null
    {
        return $this->room(['room' => $room]);
    }

    /**
     * @param  array<string, string>  $by
     */
    private function room(#[SensitiveParameter] array $by): LiveMatch|false|null
    {
        $call = $this->call('/room', $by);

        if ($call === null) {
            return null;
        }

        $reply = $this->timed(fn (): mixed => $call->send(Http::createPendingRequest(), $this->base(), self::TIMEOUT_SECONDS));
        $match = $this->readRoom($call->accept($reply));

        if ($match === null) {
            $this->rest();
        }

        return $match;
    }

    private function timed(callable $send): mixed
    {
        $started = hrtime(true);

        try {
            return $send();
        } catch (Throwable) {
            return null;
        } finally {
            if (hrtime(true) - $started >= self::SLOW_SECONDS * 1e9) {
                $this->rest();
            }
        }
    }

    private function rest(): void
    {
        Cache::put(self::REST_KEY, true, self::REST_SECONDS);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function call(string $path, #[SensitiveParameter] array $payload): ?LiveSignedCall
    {
        return LiveSignedCall::make(LiveSignedCall::GAME_LABEL, 'POST', self::PATH.$path, $payload);
    }

    private function base(): string
    {
        return 'http://127.0.0.1:'.(int) config('edugames.game_online.port');
    }

    /**
     * @return list<LiveMatch>|null
     */
    private function readRooms(?Response $reply): ?array
    {
        $rooms = $reply?->ok() ? $reply->json('rooms') : null;

        return is_array($rooms) ? array_values(array_filter(array_map(LiveMatch::fromReply(...), $rooms))) : null;
    }

    private function readRoom(?Response $reply): LiveMatch|false|null
    {
        return match (true) {
            $reply?->status() === 404 => false,
            $reply?->ok() === true => LiveMatch::fromReply($reply->json('room')),
            default => null,
        };
    }
}
