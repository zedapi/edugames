<?php

namespace App\Support;

use Carbon\CarbonImmutable;
use Generator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use SplFileObject;

final class LegacyUsersSqlImporter
{
    private const USER_COLUMNS = [
        'id',
        'name',
        'username',
        'email',
        'email_verified_at',
        'last_login_at',
        'last_login_ip',
        'password_changed_at',
        'password_hash',
        'auth_provider',
        'google_sub',
        'role',
        'plan_id',
        'subscription_start',
        'subscription_end',
        'created_at',
        'updated_at',
    ];

    private const COUNTRY_COLUMNS = [
        'user_id',
        'country_code',
        'created_at',
        'updated_at',
    ];

    private const PLAN_CODES = [
        2 => 'plus',
        3 => 'premium',
        4 => 'vip',
        5 => 'gift',
    ];

    private const RU_COUNTRIES = ['RU', 'KZ', 'KG', 'TJ', 'TM', 'BY', 'UA', 'MD'];

    private const DE_COUNTRIES = ['DE', 'AT', 'CH', 'LI'];

    private const ES_COUNTRIES = [
        'ES', 'AR', 'BO', 'CL', 'CO', 'CR', 'CU', 'DO', 'EC', 'SV',
        'GT', 'HN', 'MX', 'NI', 'PA', 'PY', 'PE', 'PR', 'UY', 'VE',
    ];

    private CarbonImmutable $capturedAt;

    public function __construct(
        private readonly string $sqlPath,
        ?CarbonImmutable $importedAt = null,
    ) {
        $this->capturedAt = $importedAt ?? CarbonImmutable::now((string) config('app.timezone'));
    }

    public static function make(?string $sqlPath = null): self
    {
        $path = $sqlPath ?? base_path('tmp/users_for_migrate/edugames.sql');

        if (! File::isFile($path) && ! self::isAbsolutePath($path)) {
            $path = base_path($path);
        }

        return new self($path);
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        $this->assertSchemaReady();

        return $this->analyse()['report'];
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(): array
    {
        $this->assertSchemaReady();
        $analysis = $this->analyse();

        return DB::transaction(function () use ($analysis): array {
            $this->assertTargetEmpty();
            $this->persistInBatches($analysis, 500);

            return $analysis['report'];
        }, 1);
    }

    /**
     * @return array<string, mixed>
     */
    public function applyMissing(): array
    {
        $this->assertSchemaReady();
        $analysis = $this->analyse();

        return DB::transaction(function () use ($analysis): array {
            $existingUserIds = DB::table('users')
                ->pluck('id')
                ->mapWithKeys(fn (mixed $id): array => [(int) $id => true])
                ->all();

            $report = $analysis['report'];
            $report['users']['existing'] = count($existingUserIds);
            $report['users']['inserted'] = $this->persistInBatches($analysis, 500, $existingUserIds);

            return $report;
        }, 1);
    }

    /**
     * @return array{
     *     report: array<string, mixed>,
     *     country_preferences: array<int, string>,
     *     email_owners: array<string, int>,
     *     effective_usernames: array<int, string>
     * }
     */
    private function analyse(): array
    {
        $this->assertReadableSource();

        $countryPreferences = [];
        foreach ($this->rows('user_country_preferences', self::COUNTRY_COLUMNS) as $row) {
            $userId = $this->positiveInt($row['user_id'] ?? null, 'country preference user ID');
            $countryCode = strtoupper(trim((string) ($row['country_code'] ?? '')));

            if (! preg_match('/^[A-Z]{2}$/', $countryCode)) {
                throw new RuntimeException('Legacy country preference contains an invalid country code.');
            }

            if (isset($countryPreferences[$userId]) && $countryPreferences[$userId] !== $countryCode) {
                throw new RuntimeException('Legacy country preferences contain conflicting rows.');
            }

            $countryPreferences[$userId] = $countryCode;
        }

        $emailOwners = [];
        $userIds = [];
        $usernameOwners = [];
        $googleSubjects = [];
        $userCount = 0;

        foreach ($this->rows('users', self::USER_COLUMNS) as $row) {
            $userCount++;
            $id = $this->positiveInt($row['id'] ?? null, 'user ID');
            if (isset($userIds[$id])) {
                throw new RuntimeException('Legacy users contain duplicate IDs.');
            }
            $userIds[$id] = true;

            $username = $this->normaliseUsername($row['username'] ?? null);
            if ($username !== null && (! isset($usernameOwners[$username]) || $id < $usernameOwners[$username])) {
                $usernameOwners[$username] = $id;
            }

            $email = $this->normaliseEmail($row['email'] ?? null);
            if ($email !== null && (! isset($emailOwners[$email]) || $id < $emailOwners[$email])) {
                $emailOwners[$email] = $id;
            }

            $provider = $this->effectiveProvider($row);
            $googleSubject = $this->nullableString($row['google_sub'] ?? null);
            if ($provider === 'google' && $googleSubject !== null) {
                if (isset($googleSubjects[$googleSubject])) {
                    throw new RuntimeException('Legacy users contain duplicate Google subject IDs.');
                }
                $googleSubjects[$googleSubject] = true;
            }
        }

        if ($userCount === 0) {
            throw new RuntimeException('Legacy SQL dump does not contain users data.');
        }

        $knownCountries = DB::table('countries')
            ->pluck('id', 'code')
            ->mapWithKeys(fn (mixed $id, mixed $code): array => [strtoupper((string) $code) => (int) $id])
            ->all();
        $planIds = DB::table('plans')
            ->whereIn('code', array_values(self::PLAN_CODES))
            ->pluck('id', 'code')
            ->all();

        foreach (array_unique(array_values($countryPreferences)) as $countryCode) {
            if (! isset($knownCountries[$countryCode])) {
                throw new RuntimeException('A selected legacy country is missing from the target catalog.');
            }
        }
        foreach (self::PLAN_CODES as $planCode) {
            if (! isset($planIds[$planCode])) {
                throw new RuntimeException('A required target plan is missing.');
            }
        }

        $report = [
            'users' => [
                'total' => 0,
                'synthetic_emails' => 0,
                'synthetic_usernames' => 0,
                'missing_emails' => 0,
                'missing_usernames' => 0,
                'invalid_emails' => 0,
                'duplicate_emails' => 0,
                'duplicate_usernames' => 0,
                'email_registered' => 0,
                'google_registered' => 0,
            ],
            'profiles' => [
                'total' => 0,
                'with_country' => 0,
                'without_country' => 0,
                'orphan_preferences' => count(array_diff_key($countryPreferences, $userIds)),
                'locales' => ['uz' => 0, 'ru' => 0, 'de' => 0, 'es' => 0, 'en' => 0],
            ],
            'social_accounts' => ['created' => 0, 'missing_google_sub' => 0],
            'subscriptions' => [
                'total' => 0,
                'skipped_free' => 0,
                'skipped_dateless_paid' => 0,
                'by_plan' => ['plus' => 0, 'premium' => 0, 'vip' => 0, 'gift' => 0],
                'by_status' => ['active' => 0, 'expired' => 0],
            ],
        ];

        $reservedUsernames = array_fill_keys(array_keys($usernameOwners), true);
        $effectiveUsernames = [];

        foreach ($this->rows('users', self::USER_COLUMNS) as $row) {
            $id = (int) $row['id'];
            $rawEmail = $this->nullableLowerString($row['email'] ?? null);
            $email = $this->normaliseEmail($row['email'] ?? null);
            $username = $this->normaliseUsername($row['username'] ?? null);
            $rawProvider = $this->registeredVia($row['auth_provider'] ?? null);
            $provider = $this->effectiveProvider($row);
            $countryCode = $countryPreferences[$id] ?? null;
            $locale = $this->localeForCountry($countryCode);

            $report['users']['total']++;
            $report['users'][$provider === 'google' ? 'google_registered' : 'email_registered']++;
            // A profile row is only written for users who selected a country.
            // Users without a country preference are skipped here and lazily
            // get a profile via profile()->firstOrCreate() on first profile use.
            if ($countryCode === null) {
                $report['profiles']['without_country']++;
            } else {
                $report['profiles']['total']++;
                $report['profiles']['with_country']++;
            }
            $report['profiles']['locales'][$locale]++;

            if ($email === null) {
                // A blank legacy email counts as missing; a present-but-malformed
                // one counts as invalid. Both fall back to a synthetic placeholder.
                $report['users'][$rawEmail === null ? 'missing_emails' : 'invalid_emails']++;
                $report['users']['synthetic_emails']++;
            } elseif (($emailOwners[$email] ?? null) !== $id) {
                $report['users']['duplicate_emails']++;
                $report['users']['synthetic_emails']++;
            }

            if ($username === null) {
                $report['users']['missing_usernames']++;
                $report['users']['synthetic_usernames']++;
                $effectiveUsernames[$id] = $this->reserveSyntheticUsername($id, $reservedUsernames);
            } elseif (($usernameOwners[$username] ?? null) !== $id) {
                $report['users']['duplicate_usernames']++;
                $report['users']['synthetic_usernames']++;
                $effectiveUsernames[$id] = $this->reserveSyntheticUsername($id, $reservedUsernames);
            } else {
                $effectiveUsernames[$id] = $username;
            }

            if ($rawProvider === 'google') {
                if ($provider === 'google') {
                    $report['social_accounts']['created']++;
                } else {
                    // A `google` row without a google_sub never completed the OAuth
                    // link, so it is imported as an ordinary register-form (email)
                    // account rather than a Google social account.
                    $report['social_accounts']['missing_google_sub']++;
                }
            }

            $planId = $this->nullableInt($row['plan_id'] ?? null);
            if ($planId === 6) {
                $report['subscriptions']['skipped_free']++;
            } elseif (isset(self::PLAN_CODES[$planId])) {
                if ($this->isDatelessPaidSubscription($row)) {
                    $report['subscriptions']['skipped_dateless_paid']++;

                    continue;
                }

                $status = $this->subscriptionStatus($row);
                $planCode = self::PLAN_CODES[$planId];
                $report['subscriptions']['total']++;
                $report['subscriptions']['by_plan'][$planCode]++;
                $report['subscriptions']['by_status'][$status]++;
            } elseif ($planId !== null) {
                throw new RuntimeException('Legacy users contain an unsupported plan ID.');
            }
        }

        return [
            'report' => $report,
            'country_preferences' => $countryPreferences,
            'email_owners' => $emailOwners,
            'effective_usernames' => $effectiveUsernames,
        ];
    }

    private function assertSchemaReady(): void
    {
        $contracts = [
            'users' => [
                'id', 'name', 'username', 'email', 'email_verified_at', 'registered_via', 'locale',
                'last_login_at', 'password_changed_at', 'is_ban', 'is_verified', 'password',
                'remember_token', 'created_at', 'updated_at', 'deleted_at',
            ],
            'profiles' => [
                'user_id', 'avatar_media_id', 'country_id', 'display_name', 'bio', 'avatar_crop',
                'created_at', 'updated_at', 'deleted_at',
            ],
            'countries' => ['id', 'code'],
            'plans' => ['id', 'code'],
            'subscriptions' => [
                'user_id', 'plan_id', 'status', 'source', 'current_period_starts_at',
                'current_period_ends_at', 'starts_at', 'ends_at', 'granted_by_admin_id',
                'cancelled_at', 'cancel_at_period_end', 'cancel_requested_at', 'cancellation_reason',
                'created_at', 'updated_at',
            ],
            'social_accounts' => [
                'user_id', 'provider', 'provider_id', 'email', 'profile', 'created_at', 'updated_at',
            ],
        ];

        foreach ($contracts as $table => $columns) {
            if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns)) {
                throw new RuntimeException("Target table {$table} is missing its required import contract.");
            }
        }
    }

    private function assertTargetEmpty(): void
    {
        foreach (['users', 'profiles', 'subscriptions', 'social_accounts', 'model_has_roles', 'model_has_permissions'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException("Target table {$table} must be empty before applying the legacy import.");
            }
        }
    }

    /**
     * @param  array{
     *     report: array<string, mixed>,
     *     country_preferences: array<int, string>,
     *     email_owners: array<string, int>,
     *     effective_usernames: array<int, string>
     * }  $analysis
     */
    private function persistInBatches(array $analysis, int $batchSize, array $skipUserIds = []): int
    {
        $countryIds = DB::table('countries')
            ->pluck('id', 'code')
            ->mapWithKeys(fn (mixed $id, mixed $code): array => [strtoupper((string) $code) => (int) $id])
            ->all();
        $planIds = DB::table('plans')
            ->whereIn('code', array_values(self::PLAN_CODES))
            ->pluck('id', 'code')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $users = [];
        $profiles = [];
        $socialAccounts = [];
        $subscriptions = [];
        $inserted = 0;

        foreach ($this->rows('users', self::USER_COLUMNS) as $row) {
            $id = (int) $row['id'];

            if (isset($skipUserIds[$id])) {
                continue;
            }

            $countryCode = $analysis['country_preferences'][$id] ?? null;
            $email = $this->effectiveEmail($row, $analysis['email_owners']);
            $provider = $this->effectiveProvider($row);
            $name = trim((string) ($row['name'] ?? ''));
            $username = $analysis['effective_usernames'][$id] ?? null;
            if ($name === '') {
                // Display name keeps the original casing; the login handle below
                // is lower-cased.
                $name = $username ?? 'Legacy User '.$id;
            }

            if (! is_string($username) || $username === '') {
                throw new RuntimeException('Legacy user username normalization failed.');
            }

            $createdAt = $this->dateTimeOrCaptured($row['created_at'] ?? null);
            $updatedAt = $this->dateTimeOrCaptured($row['updated_at'] ?? null);
            $emailVerifiedAt = $this->isSyntheticEmailFor($id, $email)
                ? null
                : $this->nullableDateTime($row['email_verified_at'] ?? null);

            $users[] = [
                'id' => $id,
                'name' => $name,
                'username' => $username,
                'email' => $email,
                'email_verified_at' => $emailVerifiedAt,
                'registered_via' => $provider,
                'locale' => $this->localeForCountry($countryCode),
                'last_login_at' => $this->nullableDateTime($row['last_login_at'] ?? null),
                'password_changed_at' => $this->nullableDateTime($row['password_changed_at'] ?? null),
                'is_ban' => false,
                // The verified badge is an admin-granted distinction, not a
                // by-product of e-mail verification, so imported users start
                // without it. Their verified e-mail is still preserved above.
                'is_verified' => false,
                'password' => (string) ($row['password_hash'] ?? ''),
                'remember_token' => null,
                'created_at' => $createdAt,
                'updated_at' => $updatedAt,
                'deleted_at' => null,
            ];

            // Only persist a profile when the legacy user picked a country.
            // Country-less users are intentionally left without a profile row;
            // the app creates one on demand (profile()->firstOrCreate()).
            if ($countryCode !== null) {
                $profiles[] = [
                    'user_id' => $id,
                    'avatar_media_id' => null,
                    'country_id' => $countryIds[$countryCode],
                    'display_name' => $name,
                    'bio' => null,
                    'avatar_crop' => null,
                    'created_at' => $createdAt,
                    'updated_at' => $updatedAt,
                    'deleted_at' => null,
                ];
            }

            $googleSubject = $this->nullableString($row['google_sub'] ?? null);
            if ($provider === 'google' && $googleSubject !== null) {
                $socialAccounts[] = [
                    'user_id' => $id,
                    'provider' => 'google',
                    'provider_id' => $googleSubject,
                    'email' => $email,
                    'profile' => null,
                    'created_at' => $createdAt,
                    'updated_at' => $updatedAt,
                ];
            }

            $planId = $this->nullableInt($row['plan_id'] ?? null);
            if (isset(self::PLAN_CODES[$planId]) && ! $this->isDatelessPaidSubscription($row)) {
                $subscriptions[] = $this->subscriptionPayload(
                    $row,
                    $id,
                    $planIds[self::PLAN_CODES[$planId]],
                    $createdAt,
                    $updatedAt,
                );
            }

            if (count($users) >= $batchSize) {
                $inserted += $this->insertBatch($users, $profiles, $socialAccounts, $subscriptions);
                $users = $profiles = $socialAccounts = $subscriptions = [];
            }
        }

        $inserted += $this->insertBatch($users, $profiles, $socialAccounts, $subscriptions);

        return $inserted;
    }

    /**
     * @param  list<array<string, mixed>>  $users
     * @param  list<array<string, mixed>>  $profiles
     * @param  list<array<string, mixed>>  $socialAccounts
     * @param  list<array<string, mixed>>  $subscriptions
     */
    private function insertBatch(array $users, array $profiles, array $socialAccounts, array $subscriptions): int
    {
        if ($users === []) {
            return 0;
        }

        DB::table('users')->insert($users);
        DB::table('profiles')->insert($profiles);
        if ($socialAccounts !== []) {
            DB::table('social_accounts')->insert($socialAccounts);
        }
        if ($subscriptions !== []) {
            DB::table('subscriptions')->insert($subscriptions);
        }

        return count($users);
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function subscriptionPayload(
        array $row,
        int $userId,
        int $planId,
        string $createdAt,
        string $updatedAt,
    ): array {
        $start = $this->nullableString($row['subscription_start'] ?? null);
        $end = $this->nullableString($row['subscription_end'] ?? null);

        if ($start === null && $end === null) {
            throw new RuntimeException('Legacy dateless paid subscription must be skipped before payload creation.');
        } elseif ($start !== null && $end !== null) {
            $startsAt = CarbonImmutable::parse($start, (string) config('app.timezone'))->startOfDay();
            $endsAt = CarbonImmutable::parse($end, (string) config('app.timezone'))->endOfDay();
        } else {
            throw new RuntimeException('Legacy subscription contains only one boundary date.');
        }

        return [
            'user_id' => $userId,
            'plan_id' => $planId,
            'status' => $endsAt->lessThan($this->capturedAt) ? 'expired' : 'active',
            'source' => 'import',
            'granted_by_admin_id' => null,
            'current_period_starts_at' => $startsAt->toDateTimeString(),
            'current_period_ends_at' => $endsAt->toDateTimeString(),
            'starts_at' => $startsAt->toDateTimeString(),
            'ends_at' => $endsAt->toDateTimeString(),
            'cancelled_at' => null,
            'cancel_at_period_end' => false,
            'cancel_requested_at' => null,
            'cancellation_reason' => null,
            'created_at' => $createdAt,
            'updated_at' => $updatedAt,
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, int>  $emailOwners
     */
    private function effectiveEmail(array $row, array $emailOwners): string
    {
        $id = (int) $row['id'];
        $email = $this->normaliseEmail($row['email'] ?? null);

        if ($email === null || ($emailOwners[$email] ?? null) !== $id) {
            // `.invalid` is the RFC 6761 reserved TLD that never resolves, so a
            // synthetic address can never be accidentally delivered to.
            return "imported-user-{$id}@users.edugames.invalid";
        }

        return $email;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function isDatelessPaidSubscription(array $row): bool
    {
        return $this->nullableString($row['subscription_start'] ?? null) === null
            && $this->nullableString($row['subscription_end'] ?? null) === null;
    }

    private function isSyntheticEmailFor(int $id, string $email): bool
    {
        return $email === "imported-user-{$id}@users.edugames.invalid";
    }

    private function nullableDateTime(mixed $value): ?string
    {
        $value = $this->nullableString($value);

        return $value === null
            ? null
            : CarbonImmutable::parse($value, (string) config('app.timezone'))->toDateTimeString();
    }

    private function dateTimeOrCaptured(mixed $value): string
    {
        return $this->nullableDateTime($value) ?? $this->capturedAt->toDateTimeString();
    }

    private function assertReadableSource(): void
    {
        if (! File::isFile($this->sqlPath) || ! File::isReadable($this->sqlPath)) {
            throw new RuntimeException('Legacy users SQL dump is not readable.');
        }
    }

    /**
     * @param  list<string>  $expectedColumns
     * @return Generator<int, array<string, mixed>>
     */
    private function rows(string $table, array $expectedColumns): Generator
    {
        $file = new SplFileObject($this->sqlPath, 'rb');
        $marker = 'INSERT INTO `'.$table.'`';
        $statement = null;

        foreach ($file as $line) {
            if ($statement === null) {
                if (! str_starts_with(ltrim($line), $marker)) {
                    continue;
                }
                $statement = $line;
            } else {
                $statement .= $line;
            }

            if (! str_ends_with(rtrim($line), ';')) {
                continue;
            }

            foreach ($this->parseInsertStatement($statement, $table, $expectedColumns) as $row) {
                yield $row;
            }
            $statement = null;
        }

        if ($statement !== null) {
            throw new RuntimeException("Legacy {$table} INSERT statement is incomplete.");
        }
    }

    /**
     * @param  list<string>  $expectedColumns
     * @return list<array<string, mixed>>
     */
    private function parseInsertStatement(string $statement, string $table, array $expectedColumns): array
    {
        $pattern = '/^\s*INSERT INTO `'.preg_quote($table, '/').'`\s*\((.*?)\)\s*VALUES\s*(.*);\s*$/s';
        if (! preg_match($pattern, $statement, $matches)) {
            throw new RuntimeException("Legacy {$table} INSERT statement is malformed.");
        }

        preg_match_all('/`([^`]+)`/', $matches[1], $columnMatches);
        $columns = $columnMatches[1];
        if ($columns !== $expectedColumns) {
            throw new RuntimeException("Legacy {$table} INSERT columns do not match the required contract.");
        }

        $rows = [];
        foreach ($this->parseValueRows($matches[2]) as $values) {
            if (count($values) !== count($columns)) {
                throw new RuntimeException("Legacy {$table} row does not match the required column count.");
            }
            $rows[] = array_combine($columns, $values);
        }

        return $rows;
    }

    /**
     * @return list<list<mixed>>
     */
    private function parseValueRows(string $valuesSql): array
    {
        $rows = [];
        $length = strlen($valuesSql);
        $index = 0;

        while ($index < $length) {
            while ($index < $length && $valuesSql[$index] !== '(') {
                $index++;
            }
            if ($index >= $length) {
                break;
            }

            $index++;
            $rows[] = $this->parseValueRow($valuesSql, $index);
        }

        return $rows;
    }

    /**
     * @return list<mixed>
     */
    private function parseValueRow(string $valuesSql, int &$index): array
    {
        $values = [];
        $token = '';
        $inString = false;
        $escaped = false;
        $length = strlen($valuesSql);

        for (; $index < $length; $index++) {
            $char = $valuesSql[$index];

            if ($inString) {
                $token .= $char;
                if ($escaped) {
                    $escaped = false;
                } elseif ($char === '\\') {
                    $escaped = true;
                } elseif ($char === "'") {
                    $inString = false;
                }

                continue;
            }

            if ($char === "'") {
                $inString = true;
                $token .= $char;
            } elseif ($char === ',') {
                $values[] = $this->parseValue($token);
                $token = '';
            } elseif ($char === ')') {
                $values[] = $this->parseValue($token);
                $index++;

                return $values;
            } else {
                $token .= $char;
            }
        }

        throw new RuntimeException('Legacy SQL contains an unterminated value row.');
    }

    private function parseValue(string $value): mixed
    {
        $value = trim($value);
        if (strcasecmp($value, 'NULL') === 0) {
            return null;
        }
        if (str_starts_with($value, "'") && str_ends_with($value, "'")) {
            return strtr(substr($value, 1, -1), [
                '\\0' => "\0",
                '\\n' => "\n",
                '\\r' => "\r",
                "\\'" => "'",
                '\\"' => '"',
                '\\\\' => '\\',
            ]);
        }
        if (is_numeric($value)) {
            return str_contains($value, '.') ? (float) $value : (int) $value;
        }

        throw new RuntimeException('Legacy SQL contains an unsupported value token.');
    }

    private function registeredVia(mixed $provider): string
    {
        return match (strtolower(trim((string) $provider))) {
            'password' => 'email',
            'google' => 'google',
            default => throw new RuntimeException('Legacy user contains an unsupported auth provider.'),
        };
    }

    /**
     * The effective registration channel for a legacy row. A `google` row that
     * never stored a `google_sub` never completed the OAuth link, so it is in
     * fact an ordinary register-form account and is imported as `email`.
     *
     * @param  array<string, mixed>  $row
     */
    private function effectiveProvider(array $row): string
    {
        $provider = $this->registeredVia($row['auth_provider'] ?? null);

        if ($provider === 'google' && $this->nullableString($row['google_sub'] ?? null) === null) {
            return 'email';
        }

        return $provider;
    }

    private function localeForCountry(?string $countryCode): string
    {
        if ($countryCode === 'UZ') {
            return 'uz';
        }
        if (in_array($countryCode, self::RU_COUNTRIES, true)) {
            return 'ru';
        }
        if (in_array($countryCode, self::DE_COUNTRIES, true)) {
            return 'de';
        }
        if (in_array($countryCode, self::ES_COUNTRIES, true)) {
            return 'es';
        }

        // Uzbek is the application's default locale (config/app.php), so users
        // without a country preference or with an unmapped country get 'uz'.
        return 'uz';
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private function subscriptionStatus(array $row): string
    {
        $start = $this->nullableString($row['subscription_start'] ?? null);
        $end = $this->nullableString($row['subscription_end'] ?? null);

        if ($start === null || $end === null) {
            throw new RuntimeException('Legacy subscription contains only one boundary date.');
        }

        $endsAt = CarbonImmutable::parse($end, (string) config('app.timezone'))->endOfDay();

        return $endsAt->lessThan($this->capturedAt) ? 'expired' : 'active';
    }

    private function positiveInt(mixed $value, string $label): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        if ($integer === false || $integer < 1) {
            throw new RuntimeException("Legacy {$label} is invalid.");
        }

        return $integer;
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        return $this->positiveInt($value, 'numeric value');
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }

    private function nullableLowerString(mixed $value): ?string
    {
        $value = $this->nullableString($value);

        return $value === null ? null : mb_strtolower($value);
    }

    private function normaliseUsername(mixed $value): ?string
    {
        return $this->nullableLowerString($value);
    }

    /**
     * Lower-case, trimmed email that is also a syntactically valid address.
     * Blank or malformed values return null so the caller can synthesize a
     * safe placeholder instead of importing an unusable address.
     */
    private function normaliseEmail(mixed $value): ?string
    {
        $value = $this->nullableLowerString($value);

        if ($value === null || filter_var($value, FILTER_VALIDATE_EMAIL) === false) {
            return null;
        }

        return $value;
    }

    /**
     * @param  array<string, true>  $reservedUsernames
     */
    private function reserveSyntheticUsername(int $id, array &$reservedUsernames): string
    {
        $base = "imported-user-{$id}";
        $candidate = $base;
        $suffix = 2;

        while (isset($reservedUsernames[$candidate])) {
            $candidate = $base.'-'.$suffix;
            $suffix++;
        }

        $reservedUsernames[$candidate] = true;

        return $candidate;
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
