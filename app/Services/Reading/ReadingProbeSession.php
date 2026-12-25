<?php

namespace App\Services\Reading;

use App\Models\ReadingPassage;
use App\Models\User;
use App\Services\Games\GameSessionState;
use Illuminate\Contracts\Session\Session;

/**
 * The probe's start is a server fact: the token and the accepted start time are written
 * together, read together, and spent once, so a submitted duration is never the client's.
 * A signed-in reader is keyed by account, because the session identifier is regenerated
 * while a reading is open.
 */
final class ReadingProbeSession
{
    public const MAX_ELAPSED_SECONDS = 3600;

    public const MODE_TAP = 'tap';

    public const MODE_READ_ALOUD = 'read_aloud';

    /**
     * The marking modes a start may declare. An unrecognised one is refused at the route;
     * an absent one resolves to the tap value, which claims no recognizer involvement.
     *
     * @var list<string>
     */
    public const MODES = [self::MODE_TAP, self::MODE_READ_ALOUD];

    public static function mode(?string $declared): string
    {
        return in_array($declared, self::MODES, true) ? (string) $declared : self::MODE_TAP;
    }

    /**
     * The reading length a start declared. The route refuses a length the dialog does not
     * offer, so only an absent one reaches this fallback — a cached older bundle, or a run
     * recorded before the field existed — and it resolves to the longest, because the mint
     * reserves this number against the day's budget and must over-reserve, never under.
     */
    public static function duration(mixed $declared): int
    {
        $seconds = is_numeric($declared) ? (int) $declared : 0;

        return in_array($seconds, self::durations(), true) ? $seconds : max(self::durations());
    }

    /**
     * The reading lengths the start dialog offers, in seconds, when the configuration
     * names none.
     *
     * @var list<int>
     */
    public const DURATION_CHOICES = [30, 60, 120, 180];

    /**
     * @return list<int>
     */
    public static function durations(): array
    {
        $configured = array_values(array_filter(
            array_map(static fn ($seconds): int => (int) $seconds, (array) config('games.speed_reading.durations', [])),
            static fn (int $seconds): bool => $seconds > 0,
        ));

        return $configured === [] ? self::DURATION_CHOICES : $configured;
    }

    public const CLOCK_BEGIN = 'begin';

    public const CLOCK_END = 'end';

    /**
     * @var list<string>
     */
    public const CLOCK_EVENTS = [self::CLOCK_BEGIN, self::CLOCK_END];

    public const CLOCK_SET = 'set';

    public const CLOCK_LATE = 'late';

    public const CLOCK_UNKNOWN = 'unknown';

    /**
     * How long after the start a reading may still move its own clock forward.
     */
    public const BEGIN_WINDOW_SECONDS = 30;

    private const OUTSTANDING_RUNS = 4;

    /**
     * A guest's run is keyed by its own token, not by the session: a guest's session
     * identifier can be replaced while the reading is open (a CSRF refresh is enough),
     * and a run nobody can find is a reading that scores nothing. The token is 20 random
     * bytes the server issued, it is spent once, and a guest reading is never stored, so
     * the token is the whole capability it guards. A guest's runs are not capped the way
     * an account's are: each start writes its own key, bounded by the route's rate limit
     * and by a TTL no longer than a run can live.
     */
    private const GUEST_SCOPE = 'reading:probe:guest';

    public function __construct(
        private readonly GameSessionState $state,
    ) {}

    /**
     * @return array{token: string, started_at: int, mode: string, duration: int}
     */
    public function start(ReadingPassage $passage, Session $session, ?User $user = null, ?string $mode = null, mixed $duration = null): array
    {
        // The mode and the chosen length join the token and the start time in the same
        // server-written record: the submit can no more restate how the reading was marked
        // than how long it ran, and the mint reserves the length this record carries.
        $run = [
            'token' => bin2hex(random_bytes(20)),
            'started_at' => now()->getTimestamp(),
            'mode' => self::mode($mode),
            'duration' => self::duration($duration),
        ];

        if (! $user instanceof User) {
            // A run older than the ceiling is refused anyway, so the key is kept for
            // exactly as long as it can still be spent.
            $this->state->putIn(
                self::GUEST_SCOPE,
                $this->guestKey($passage, $run['token']),
                $run,
                self::MAX_ELAPSED_SECONDS,
            );

            return $run;
        }

        $scope = $this->scope($session, $user);
        $key = $this->key($passage);

        $this->state->exclusivelyIn($scope, $key, function () use ($scope, $key, $run): void {
            // A second tab opens its own run; neither start takes the other's token away.
            $runs = array_slice([$run, ...$this->runs($scope, $key)], 0, self::OUTSTANDING_RUNS);

            $this->state->putIn($scope, $key, $runs, $this->state->sessionLifetimeSeconds());
        });

        return $run;
    }

    /**
     * The length an outstanding run declared, or `null` when no such run is open: the
     * read-aloud mint is asked for a credential while the run it belongs to is still open,
     * a reconnect asks again for the same run, and the mint reserves this length rather
     * than one the mint request could understate.
     */
    public function declaredDuration(ReadingPassage $passage, string $token, Session $session, User $user): ?int
    {
        if ($token === '') {
            return null;
        }

        foreach ($this->runs($this->scope($session, $user), $this->key($passage)) as $run) {
            if (hash_equals((string) ($run['token'] ?? ''), $token)) {
                return self::duration($run['duration'] ?? null);
            }
        }

        return null;
    }

    /**
     * Both ends of the reading are written by the server at the moment it is told, each
     * once: a repeated event is a request sent twice, never a second clock.
     */
    public function clock(ReadingPassage $passage, string $token, string $event, Session $session, ?User $user = null): string
    {
        if ($token === '') {
            return self::CLOCK_UNKNOWN;
        }

        if (! $user instanceof User) {
            $key = $this->guestKey($passage, $token);

            return $this->state->exclusivelyIn(self::GUEST_SCOPE, $key, function () use ($key, $token, $event): string {
                $run = $this->state->getIn(self::GUEST_SCOPE, $key);

                if (! is_array($run) || ! hash_equals((string) ($run['token'] ?? ''), $token)) {
                    return self::CLOCK_UNKNOWN;
                }

                [$answer, $run] = $this->clocked($run, $event);
                $age = now()->getTimestamp() - (int) ($run['started_at'] ?? 0);

                $this->state->putIn(self::GUEST_SCOPE, $key, $run, self::MAX_ELAPSED_SECONDS - $age);

                return $answer;
            });
        }

        $scope = $this->scope($session, $user);
        $key = $this->key($passage);

        return $this->state->exclusivelyIn($scope, $key, function () use ($scope, $key, $token, $event): string {
            $runs = $this->runs($scope, $key);

            foreach ($runs as $position => $run) {
                if (! hash_equals((string) ($run['token'] ?? ''), $token)) {
                    continue;
                }

                [$answer, $runs[$position]] = $this->clocked($run, $event);

                $this->state->putIn($scope, $key, $runs, $this->state->sessionLifetimeSeconds());

                return $answer;
            }

            return self::CLOCK_UNKNOWN;
        });
    }

    /**
     * @param  array<string, mixed>  $run
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function clocked(array $run, string $event): array
    {
        $now = now()->getTimestamp();

        if (isset($run['ended_at'])) {
            return [self::CLOCK_SET, $run];
        }

        if ($event === self::CLOCK_END) {
            return [self::CLOCK_SET, [...$run, 'ended_at' => $now]];
        }

        if (($run['begun'] ?? false) === true) {
            return [self::CLOCK_SET, $run];
        }

        if ($now - (int) ($run['started_at'] ?? 0) > self::BEGIN_WINDOW_SECONDS) {
            return [self::CLOCK_LATE, $run];
        }

        return [self::CLOCK_SET, [...$run, 'started_at' => $now, 'begun' => true]];
    }

    /**
     * The token is spent on the first read that matches it: a second submit of the same
     * run finds nothing and writes nothing.
     *
     * @return array{started_at: int, age: int, elapsed: int, time_is_limit: bool, mode: string}|null
     */
    public function spend(ReadingPassage $passage, string $token, Session $session, ?User $user = null, bool $clockLost = false): ?array
    {
        if ($token === '') {
            return null;
        }

        if (! $user instanceof User) {
            return $this->spendGuestRun($passage, $token, $clockLost);
        }

        $scope = $this->scope($session, $user);
        $key = $this->key($passage);

        return $this->state->exclusivelyIn($scope, $key, function () use ($scope, $key, $token, $clockLost): ?array {
            $spent = null;
            $remaining = [];

            foreach ($this->runs($scope, $key) as $run) {
                if ($spent === null && hash_equals((string) ($run['token'] ?? ''), $token)) {
                    $spent = $run;

                    continue;
                }

                $remaining[] = $run;
            }

            if ($spent === null) {
                return null;
            }

            $this->state->putIn($scope, $key, $remaining, $this->state->sessionLifetimeSeconds());

            return $this->measured($spent, $clockLost);
        });
    }

    /**
     * @return array{started_at: int, age: int, elapsed: int, time_is_limit: bool, mode: string}|null
     */
    private function spendGuestRun(ReadingPassage $passage, string $token, bool $clockLost): ?array
    {
        $key = $this->guestKey($passage, $token);

        return $this->state->exclusivelyIn(self::GUEST_SCOPE, $key, function () use ($key, $token, $clockLost): ?array {
            $run = $this->state->getIn(self::GUEST_SCOPE, $key);

            if (! is_array($run) || ! hash_equals((string) ($run['token'] ?? ''), $token)) {
                return null;
            }

            $this->state->forgetIn(self::GUEST_SCOPE, $key);

            return $this->measured($run, $clockLost);
        });
    }

    /**
     * The time a reading took never exceeds the length it chose. The age is taken before
     * that limit, because the refusal of a run handed in too late reads it. A run whose
     * end never arrived counts the whole length and says so: a guess is not a measurement.
     *
     * @param  array<string, mixed>  $run
     * @return array{started_at: int, age: int, elapsed: int, time_is_limit: bool, mode: string}
     */
    private function measured(array $run, bool $clockLost): array
    {
        $startedAt = (int) ($run['started_at'] ?? 0);
        $age = now()->getTimestamp() - $startedAt;
        $limit = self::duration($run['duration'] ?? null);
        $ended = isset($run['ended_at']);
        $taken = $ended ? (int) $run['ended_at'] - $startedAt : $age;
        $guessed = ! $ended && ($clockLost || $taken > $limit);

        return [
            'started_at' => $startedAt,
            'age' => $age,
            'elapsed' => $guessed ? $limit : min($limit, max(1, $taken)),
            'time_is_limit' => $guessed,
            'mode' => self::mode(isset($run['mode']) ? (string) $run['mode'] : null),
        ];
    }

    private function guestKey(ReadingPassage $passage, string $token): string
    {
        return $this->key($passage).':'.hash('sha256', $token);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function runs(string $scope, string $key): array
    {
        $runs = $this->state->getIn($scope, $key);

        if (! is_array($runs)) {
            return [];
        }

        return array_values(array_filter(
            $runs,
            static fn ($run): bool => is_array($run) && is_string($run['token'] ?? null),
        ));
    }

    private function scope(Session $session, ?User $user): string
    {
        return $user instanceof User
            ? $this->state->userScope((int) $user->getKey())
            : $this->state->scope($session);
    }

    private function key(ReadingPassage $passage): string
    {
        return 'reading:probe:'.$passage->public_id;
    }
}
