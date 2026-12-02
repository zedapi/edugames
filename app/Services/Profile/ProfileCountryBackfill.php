<?php

namespace App\Services\Profile;

use App\Services\Auth\IpLocationService;
use App\Support\LegacySqlDumpReader;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * One-off fill of empty profiles.country_id from the newest geolocatable sign-in IP.
 * See tasks/profile-country-backfill/README.md.
 */
final class ProfileCountryBackfill
{
    public const SOURCE_SESSION = 'session';

    public const SOURCE_CONSENT = 'consent';

    public const SOURCE_LEGACY_LOGIN = 'legacy_login';

    public const SOURCE_LEGACY_LAST_LOGIN = 'legacy_last_login';

    public const OUTCOME_WOULD_FILL = 'would_fill';

    public const OUTCOME_FILLED = 'filled';

    public const OUTCOME_CHANGED = 'changed';

    public const OUTCOME_ACCOUNT_GONE = 'account_gone';

    public const OUTCOME_FAILED = 'failed';

    public const OUTCOME_NO_IP = 'no_ip';

    public const OUTCOME_UNRESOLVED = 'unresolved';

    public const OUTCOME_REVERTED = 'reverted';

    public const OUTCOME_WOULD_REVERT = 'would_revert';

    public const OUTCOME_KEPT = 'kept';

    public const LEDGER_HEADER = ['user_id', 'country_code', 'source', 'observed_at', 'outcome', 'profile_created', 'written_at'];

    private const TIER_LEGACY = 1;

    private const TIER_CURRENT = 2;

    private const LEGACY_USER_COLUMNS = [
        'id', 'name', 'username', 'email', 'email_verified_at', 'last_login_at', 'last_login_ip',
        'password_changed_at', 'password_hash', 'auth_provider', 'google_sub', 'role', 'plan_id',
        'subscription_start', 'subscription_end', 'created_at', 'updated_at',
    ];

    private const LEGACY_LOGIN_COLUMNS = [
        'id', 'user_id', 'username', 'ip_address', 'user_agent', 'device', 'status', 'created_at',
    ];

    /**
     * @var array<string, int>
     */
    private array $countryIds = [];

    /**
     * @var array<string, array{0: string, 1: string|null}>
     */
    private array $resolved = [];

    /**
     * @var array<string, int>
     */
    private array $ipStats = [];

    /**
     * @var array<string, int>
     */
    private array $unknownCodes = [];

    public function __construct(
        private readonly IpLocationService $locations,
    ) {}

    /**
     * @return array{
     *     eligible: array<int, array{has_profile: bool, observed: bool, best: array{tier: int, at: string, code: string, source: string}|null}>,
     *     legacy: array{rows: int, verified: int, identity_mismatch: int, logins: int},
     *     ip_stats: array<string, int>,
     *     unknown_codes: array<string, int>
     * }
     */
    public function plan(?LegacySqlDumpReader $legacy): array
    {
        $this->countryIds = DB::table('countries')->pluck('id', 'code')
            ->mapWithKeys(fn (mixed $id, mixed $code): array => [strtoupper((string) $code) => (int) $id])
            ->all();
        $this->resolved = [];
        $this->ipStats = [];
        $this->unknownCodes = [];

        $eligible = $this->eligibleUsers();
        $legacyStats = ['rows' => 0, 'verified' => 0, 'identity_mismatch' => 0, 'logins' => 0];

        if ($legacy !== null) {
            $legacy->assertReadable('Legacy SQL dump');
            $legacyStats = $this->observeLegacy($legacy, $eligible);
        }

        $this->observeCurrent($eligible);

        return [
            'eligible' => array_map(fn (array $user): array => [
                'has_profile' => $user['has_profile'],
                'observed' => $user['observed'],
                'best' => $user['best'],
            ], $eligible),
            'legacy' => $legacyStats,
            'ip_stats' => $this->ipStats,
            'unknown_codes' => $this->unknownCodes,
        ];
    }

    /**
     * @param  array{tier: int, at: string, code: string, source: string}  $best
     * @return array{outcome: string, profile_created: bool, written_at: string}
     */
    public function fill(int $userId, bool $hasProfile, array $best): array
    {
        $countryId = $this->countryIds[$best['code']] ?? null;

        if ($countryId === null) {
            return ['outcome' => self::OUTCOME_UNRESOLVED, 'profile_created' => false, 'written_at' => ''];
        }

        $user = DB::table('users')
            ->where('id', $userId)
            ->whereNull('deleted_at')
            ->whereNull('self_erased_at')
            ->lockForUpdate()
            ->first(['name']);

        if ($user === null) {
            return ['outcome' => self::OUTCOME_ACCOUNT_GONE, 'profile_created' => false, 'written_at' => ''];
        }

        $writtenAt = CarbonImmutable::now()->format('Y-m-d H:i:s');

        if (! $hasProfile) {
            try {
                DB::table('profiles')->insert([
                    'user_id' => $userId,
                    'display_name' => (string) $user->name,
                    'country_id' => $countryId,
                    'created_at' => $writtenAt,
                    'updated_at' => $writtenAt,
                ]);

                return ['outcome' => self::OUTCOME_FILLED, 'profile_created' => true, 'written_at' => $writtenAt];
            } catch (UniqueConstraintViolationException) {
            }
        }

        $updated = DB::table('profiles')
            ->where('user_id', $userId)
            ->whereNull('country_id')
            ->whereNull('deleted_at')
            ->update(['country_id' => $countryId, 'updated_at' => $writtenAt]);

        return $updated === 1
            ? ['outcome' => self::OUTCOME_FILLED, 'profile_created' => false, 'written_at' => $writtenAt]
            : ['outcome' => self::OUTCOME_CHANGED, 'profile_created' => false, 'written_at' => ''];
    }

    public function revert(int $userId, string $countryCode, string $writtenAt, bool $apply): string
    {
        $countryId = DB::table('countries')->where('code', strtoupper($countryCode))->value('id');

        if ($countryId === null || $writtenAt === '') {
            return self::OUTCOME_KEPT;
        }

        $query = DB::table('profiles')
            ->where('user_id', $userId)
            ->where('country_id', (int) $countryId)
            ->where('updated_at', $writtenAt)
            ->whereNull('deleted_at');

        if (! $apply) {
            return $query->exists() ? self::OUTCOME_WOULD_REVERT : self::OUTCOME_KEPT;
        }

        $updated = $query->update(['country_id' => null, 'updated_at' => CarbonImmutable::now()]);

        return $updated === 1 ? self::OUTCOME_REVERTED : self::OUTCOME_KEPT;
    }

    /**
     * @return array<int, array{created_at: string, has_profile: bool, observed: bool, best: array{tier: int, at: string, code: string, source: string}|null}>
     */
    private function eligibleUsers(): array
    {
        $eligible = [];

        DB::table('users')
            ->leftJoin('profiles', 'profiles.user_id', '=', 'users.id')
            ->whereNull('users.deleted_at')
            ->whereNull('users.self_erased_at')
            ->where(fn ($query) => $query
                ->whereNull('profiles.id')
                ->orWhere(fn ($profile) => $profile->whereNull('profiles.country_id')->whereNull('profiles.deleted_at')))
            ->orderBy('users.id')
            ->select(['users.id', 'users.created_at', 'profiles.id as profile_id'])
            ->chunk(1000, function ($rows) use (&$eligible): void {
                foreach ($rows as $row) {
                    $eligible[(int) $row->id] = [
                        'created_at' => $this->normaliseTimestamp($row->created_at),
                        'has_profile' => $row->profile_id !== null,
                        'observed' => false,
                        'best' => null,
                    ];
                }
            });

        return $eligible;
    }

    /**
     * @param  array<int, array{created_at: string, has_profile: bool, observed: bool, best: array{tier: int, at: string, code: string, source: string}|null}>  $eligible
     * @return array{rows: int, verified: int, identity_mismatch: int, logins: int}
     */
    private function observeLegacy(LegacySqlDumpReader $legacy, array &$eligible): array
    {
        $stats = ['rows' => 0, 'verified' => 0, 'identity_mismatch' => 0, 'logins' => 0];
        $verified = [];

        foreach ($legacy->rows('users', self::LEGACY_USER_COLUMNS) as $row) {
            $stats['rows']++;
            $userId = (int) $row['id'];

            if (! isset($eligible[$userId])) {
                continue;
            }

            if ($this->normaliseTimestamp($row['created_at']) !== $eligible[$userId]['created_at']) {
                $stats['identity_mismatch']++;

                continue;
            }

            $stats['verified']++;
            $verified[$userId] = true;

            $this->observe($eligible, $userId, (string) ($row['last_login_ip'] ?? ''), self::TIER_LEGACY, $this->normaliseTimestamp($row['last_login_at']), self::SOURCE_LEGACY_LAST_LOGIN);
        }

        foreach ($legacy->rows('login_logs', self::LEGACY_LOGIN_COLUMNS) as $row) {
            $userId = (int) ($row['user_id'] ?? 0);

            if (($row['status'] ?? null) !== 'success' || ! isset($verified[$userId])) {
                continue;
            }

            $stats['logins']++;
            $this->observe($eligible, $userId, (string) $row['ip_address'], self::TIER_LEGACY, $this->normaliseTimestamp($row['created_at']), self::SOURCE_LEGACY_LOGIN);
        }

        return $stats;
    }

    /**
     * @param  array<int, array{created_at: string, has_profile: bool, observed: bool, best: array{tier: int, at: string, code: string, source: string}|null}>  $eligible
     */
    private function observeCurrent(array &$eligible): void
    {
        DB::table('user_consents')
            ->whereNotNull('ip')
            ->where('ip', '!=', '')
            ->orderBy('id')
            ->select(['id', 'user_id', 'ip', 'accepted_at'])
            ->chunkById(1000, function ($rows) use (&$eligible): void {
                foreach ($rows as $row) {
                    $this->observe($eligible, (int) $row->user_id, (string) $row->ip, self::TIER_CURRENT, $this->normaliseTimestamp($row->accepted_at), self::SOURCE_CONSENT);
                }
            });

        foreach (DB::table('sessions')->whereNotNull('user_id')->whereNotNull('ip_address')->select(['user_id', 'ip_address', 'last_activity'])->cursor() as $row) {
            $at = CarbonImmutable::createFromTimestamp((int) $row->last_activity, (string) config('app.timezone'))->format('Y-m-d H:i:s');
            $this->observe($eligible, (int) $row->user_id, (string) $row->ip_address, self::TIER_CURRENT, $at, self::SOURCE_SESSION);
        }
    }

    /**
     * @param  array<int, array{created_at: string, has_profile: bool, observed: bool, best: array{tier: int, at: string, code: string, source: string}|null}>  $eligible
     */
    private function observe(array &$eligible, int $userId, string $ip, int $tier, string $at, string $source): void
    {
        $ip = trim($ip);

        if ($ip === '' || ! isset($eligible[$userId])) {
            return;
        }

        $eligible[$userId]['observed'] = true;
        $code = $this->countryCode($ip);

        if ($code === null) {
            return;
        }

        $best = $eligible[$userId]['best'];

        if ($best === null || $tier > $best['tier'] || ($tier === $best['tier'] && strcmp($at, $best['at']) > 0)) {
            $eligible[$userId]['best'] = ['tier' => $tier, 'at' => $at, 'code' => $code, 'source' => $source];
        }
    }

    private function countryCode(string $ip): ?string
    {
        [$class, $code] = $this->resolved[$ip] ??= $this->classify($ip);
        $this->count($class);

        if ($class === 'unknown_country') {
            $this->unknownCodes[(string) $code] = ($this->unknownCodes[(string) $code] ?? 0) + 1;

            return null;
        }

        return $code;
    }

    /**
     * @return array{0: string, 1: string|null}
     */
    private function classify(string $ip): array
    {
        $details = $this->locations->details($ip);
        $code = strtoupper(trim((string) ($details['country_code'] ?? '')));

        return match (true) {
            ($details['is_valid'] ?? false) !== true => ['invalid', null],
            ($details['is_public'] ?? false) !== true => ['non_public', null],
            preg_match('/^[A-Z]{2}$/', $code) !== 1 => ['unresolved', null],
            ! isset($this->countryIds[$code]) => ['unknown_country', $code],
            default => ['resolved', $code],
        };
    }

    private function count(string $key): void
    {
        $this->ipStats[$key] = ($this->ipStats[$key] ?? 0) + 1;
    }

    private function normaliseTimestamp(mixed $value): string
    {
        $value = trim((string) $value);

        if ($value === '' || str_starts_with($value, '0000-00-00')) {
            return '';
        }

        return substr(str_replace('T', ' ', $value), 0, 19);
    }
}
