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
     * The token is spent on the first read that matches it: a second submit of the same
     * run finds nothing and writes nothing.
     *
     * @return array{started_at: int, elapsed: int, mode: string}|null
     */
    public function spend(ReadingPassage $passage, string $token, Session $session, ?User $user = null): ?array
    {
        if ($token === '') {
            return null;
        }

        if (! $user instanceof User) {
            return $this->spendGuestRun($passage, $token);
        }

        $scope = $this->scope($session, $user);
        $key = $this->key($passage);

        return $this->state->exclusivelyIn($scope, $key, function () use ($scope, $key, $token): ?array {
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

            $startedAt = (int) ($spent['started_at'] ?? 0);

            return [
                'started_at' => $startedAt,
                'elapsed' => max(1, now()->getTimestamp() - $startedAt),
                'mode' => self::mode(isset($spent['mode']) ? (string) $spent['mode'] : null),
            ];
        });
    }

    /**
     * @return array{started_at: int, elapsed: int, mode: string}|null
     */
    private function spendGuestRun(ReadingPassage $passage, string $token): ?array
    {
        $key = $this->guestKey($passage, $token);

        return $this->state->exclusivelyIn(self::GUEST_SCOPE, $key, function () use ($key, $token): ?array {
            $run = $this->state->getIn(self::GUEST_SCOPE, $key);

            if (! is_array($run) || ! hash_equals((string) ($run['token'] ?? ''), $token)) {
                return null;
            }

            $this->state->forgetIn(self::GUEST_SCOPE, $key);

            $startedAt = (int) ($run['started_at'] ?? 0);

            return [
                'started_at' => $startedAt,
                'elapsed' => max(1, now()->getTimestamp() - $startedAt),
                'mode' => self::mode(isset($run['mode']) ? (string) $run['mode'] : null),
            ];
        });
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
