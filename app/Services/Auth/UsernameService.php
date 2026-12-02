<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class UsernameService
{
    public const MIN_LENGTH = 3;

    public const MAX_LENGTH = 32;

    public const FALLBACK_PREFIX = 'ed';

    public const FALLBACK_DIGITS = 5;

    public const AVAILABILITY_SUGGESTION_LIMIT = 3;

    public const AVAILABILITY_CACHE_SECONDS = 60;

    public const REGEX = '/^(?![0-9])[A-Za-z0-9_]{3,32}$/';

    // Legacy Click references use the `u<id>` alias, so a username of that shape
    // makes a payment reference resolve to two different accounts.
    public const RESERVED_ALIAS_REGEX = '/^u[0-9]+$/i';

    private const RESERVED_USERNAMES = [
        'admin',
        'support',
        'edugames',
        'root',
        'api',
        'dashboard',
        'teacher',
        'student',
        'moderator',
        'official',
    ];

    private const APOSTROPHE_CHARS = ["'", '’', '‘', '`', 'ʻ', 'ʼ', 'ʹ'];

    private const SEMANTIC_SUFFIXES = ['edu', 'class', 'pro', 'school'];

    private const SUBJECT_SUFFIXES = ['math', 'tarix'];

    private const ROLE_SUFFIXES = ['teacher'];

    /**
     * The fixed block list, plus the names a legacy URL still resolves through.
     * Handing one of those to a new account would point every recovered
     * `/{name}/{slug}` redirect at whoever took the name.
     *
     * @return list<string>
     */
    public static function reservedUsernames(): array
    {
        return array_values(array_unique([
            ...self::RESERVED_USERNAMES,
            ...self::recoveredLegacyUsernames(),
        ]));
    }

    /**
     * Read from configuration rather than from `legacy_usernames`, so no request
     * path gains a query — and so the block survives a deploy that has not run
     * the recovery migrations yet.
     *
     * @return list<string>
     */
    public static function recoveredLegacyUsernames(): array
    {
        $names = config('legacy_usernames.reserved', []);

        return is_array($names) ? array_values(array_filter($names, 'is_string')) : [];
    }

    /**
     * @return list<string>
     */
    public static function reservedAliasRules(?string $currentUsername = null): array
    {
        if ($currentUsername !== null && preg_match(self::RESERVED_ALIAS_REGEX, trim($currentUsername)) === 1) {
            return [];
        }

        return ['not_regex:'.self::RESERVED_ALIAS_REGEX];
    }

    public function isValid(string $value): bool
    {
        return preg_match(self::REGEX, trim($value)) === 1;
    }

    public function normalize(string $value): string
    {
        $value = trim(Str::lower(Str::ascii($value)));
        $value = str_replace(self::APOSTROPHE_CHARS, '', $value);
        $value = preg_replace('/[^a-z0-9_]+/', '_', $value) ?? '';
        $value = preg_replace('/_+/', '_', $value) ?? '';

        return trim($value, '_');
    }

    public function isReserved(string $value): bool
    {
        $normalized = $this->normalize($value);

        return in_array($normalized, self::reservedUsernames(), true)
            || preg_match(self::RESERVED_ALIAS_REGEX, $normalized) === 1;
    }

    public function displayNameFromEmail(string $email, ?string $fallback = null): string
    {
        $localPart = Str::before(trim(Str::lower($email)), '@');
        $normalized = $this->normalize($localPart);

        if ($normalized !== '') {
            $headline = Str::of($normalized)
                ->replace('_', ' ')
                ->headline()
                ->trim()
                ->toString();

            if ($headline !== '') {
                return Str::limit($headline, 120, '');
            }
        }

        $fallback = trim((string) $fallback);

        if ($fallback !== '') {
            return Str::limit($fallback, 120, '');
        }

        return 'EduGames User';
    }

    public function suggest(?string $primarySource = null, ?string $fallbackSource = null, ?int $ignoreUserId = null): string
    {
        $base = $this->baseFromSources([$primarySource, $fallbackSource]);

        if ($base === '') {
            return $this->randomAvailable($ignoreUserId);
        }

        if ($this->available($base, $ignoreUserId)) {
            return $base;
        }

        for ($suffix = 2; $suffix <= 999; $suffix++) {
            $candidate = $this->candidateWithNumericSuffix($base, (string) $suffix);

            if ($this->available($candidate, $ignoreUserId)) {
                return $candidate;
            }
        }

        return $this->randomAvailable($ignoreUserId);
    }

    public function isAvailable(string $candidate, ?int $ignoreUserId = null): bool
    {
        $candidate = $this->normalize($candidate);

        if ($candidate === '' || ! $this->isValid($candidate) || $this->isReserved($candidate)) {
            return false;
        }

        return $this->available($candidate, $ignoreUserId);
    }

    public function availabilityData(string $candidate, ?int $ignoreUserId = null, int $limit = self::AVAILABILITY_SUGGESTION_LIMIT): array
    {
        $candidate = $this->normalize($candidate);

        if ($candidate === '' || ! $this->isValid($candidate)) {
            return [
                'username' => $candidate,
                'available' => false,
                'reason' => 'invalid',
                'suggestions' => [],
            ];
        }

        return $this->availabilityCacheStore()->remember(
            $this->availabilityCacheKey($candidate, $ignoreUserId, $limit),
            now()->addSeconds(self::AVAILABILITY_CACHE_SECONDS),
            fn (): array => $this->resolveAvailabilityData($candidate, $ignoreUserId, $limit),
        );
    }

    private function resolveAvailabilityData(string $candidate, ?int $ignoreUserId, int $limit): array
    {
        $base = $this->candidateBase($candidate);
        $pool = $base === '' ? [] : $this->suggestionPool($base);
        $lookup = $this->isReserved($candidate)
            ? $pool
            : array_values(array_unique(array_merge([$candidate], $pool)));
        $takenLookup = $this->takenLookup($lookup, $ignoreUserId);
        $suggestions = $this->availableSuggestionsFromPool($pool, $takenLookup, $limit);

        if ($this->isReserved($candidate)) {
            return [
                'username' => $candidate,
                'available' => false,
                'reason' => 'reserved',
                'suggestions' => $suggestions,
            ];
        }

        if (! isset($takenLookup[$candidate])) {
            return [
                'username' => $candidate,
                'available' => true,
                'reason' => null,
                'suggestions' => [],
            ];
        }

        return [
            'username' => $candidate,
            'available' => false,
            'reason' => 'taken',
            'suggestions' => $suggestions,
        ];
    }

    private function baseFromSources(array $sources): string
    {
        foreach ($sources as $source) {
            $candidate = $this->candidateBase((string) $source);

            if ($candidate !== '') {
                return $candidate;
            }
        }

        return '';
    }

    private function candidateBase(string $source): string
    {
        $source = trim($source);

        if ($source === '') {
            return '';
        }

        if (str_contains($source, '@')) {
            $source = Str::before(Str::lower($source), '@');
        }

        $normalized = $this->normalize($source);

        if ($normalized === '') {
            return '';
        }

        if (preg_match('/^[0-9]/', $normalized) === 1) {
            $normalized = self::FALLBACK_PREFIX.'_'.$normalized;
        }

        $normalized = Str::limit($normalized, self::MAX_LENGTH, '');

        if ($this->isValid($normalized)) {
            return $normalized;
        }

        if (strlen($normalized) < self::MIN_LENGTH) {
            return '';
        }

        return '';
    }

    private function candidateWithNumericSuffix(string $base, string $suffix): string
    {
        return $this->candidateWithSuffix($base, $suffix, '_');
    }

    private function candidateWithSuffix(string $base, string $suffix, string $separator = '_'): string
    {
        $availableBaseLength = self::MAX_LENGTH - strlen($separator) - strlen($suffix);
        $trimmedBase = Str::limit($base, max(self::MIN_LENGTH, $availableBaseLength), '');

        return $trimmedBase.$separator.$suffix;
    }

    private function suggestAlternatives(string $candidate, ?int $ignoreUserId = null, int $limit = self::AVAILABILITY_SUGGESTION_LIMIT): array
    {
        $base = $this->candidateBase($candidate);

        if ($base === '') {
            return [];
        }

        $pool = $this->suggestionPool($base);

        if ($pool === []) {
            return [];
        }

        $takenLookup = $this->takenLookup($pool, $ignoreUserId);

        return $this->availableSuggestionsFromPool($pool, $takenLookup, $limit);
    }

    private function availableSuggestionsFromPool(array $pool, array $takenLookup, int $limit): array
    {
        $suggestions = [];

        foreach ($pool as $option) {
            if (! isset($takenLookup[$option]) && ! $this->isReserved($option)) {
                $suggestions[] = $option;
            }

            if (count($suggestions) >= $limit) {
                break;
            }
        }

        return $suggestions;
    }

    private function suggestionPool(string $base): array
    {
        $candidates = [];

        foreach (self::SEMANTIC_SUFFIXES as $suffix) {
            $candidates[] = $this->candidateWithSuffix($base, $suffix);
        }

        foreach ($this->randomShortNumberSuffixes($base) as $suffix) {
            $candidates[] = $this->candidateWithSuffix($base, $suffix, '');
        }

        $year = (string) now()->year;
        $candidates[] = $this->candidateWithSuffix($base, $year, '');

        foreach (self::SUBJECT_SUFFIXES as $suffix) {
            $candidates[] = $this->candidateWithSuffix($base, $suffix);
        }

        foreach (self::ROLE_SUFFIXES as $suffix) {
            $candidates[] = $this->candidateWithSuffix($base, $suffix);
        }

        foreach (range(2, 24) as $suffix) {
            $candidates[] = $this->candidateWithNumericSuffix($base, (string) $suffix);
        }

        return array_values(array_unique(array_filter(
            $candidates,
            fn (string $option): bool => $option !== $base && $this->isValid($option),
        )));
    }

    private function randomShortNumberSuffixes(string $base): array
    {
        $seed = abs(crc32($base));

        return array_values(array_unique([
            (string) (10 + ($seed % 90)),
            (string) (100 + (int) floor(($seed / 97) % 900)),
            (string) (1000 + (int) floor(($seed / 997) % 9000)),
        ]));
    }

    private function randomAvailable(?int $ignoreUserId = null): string
    {
        do {
            $candidate = self::FALLBACK_PREFIX.$this->randomDigits();
        } while (! $this->available($candidate, $ignoreUserId));

        return $candidate;
    }

    private function randomDigits(): string
    {
        $min = 10 ** (self::FALLBACK_DIGITS - 1);
        $max = (10 ** self::FALLBACK_DIGITS) - 1;

        return (string) random_int($min, $max);
    }

    private function available(string $candidate, ?int $ignoreUserId = null): bool
    {
        if ($this->isReserved($candidate)) {
            return false;
        }

        // withTrashed: users_username_unique covers soft-deleted rows too, so treating a
        // trashed owner's name as free would fail the INSERT with a duplicate key.
        return ! User::withTrashed()
            ->when($ignoreUserId, fn ($query) => $query->whereKeyNot($ignoreUserId))
            ->where('username', $candidate)
            ->exists();
    }

    private function takenLookup(array $usernames, ?int $ignoreUserId = null): array
    {
        $usernames = array_values(array_unique(array_filter($usernames)));

        if ($usernames === []) {
            return [];
        }

        $taken = User::withTrashed()
            ->when($ignoreUserId, fn ($query) => $query->whereKeyNot($ignoreUserId))
            ->whereIn('username', $usernames)
            ->pluck('username')
            ->all();

        return array_fill_keys($taken, true);
    }

    private function availabilityCacheKey(string $candidate, ?int $ignoreUserId, int $limit): string
    {
        return implode(':', [
            'usernames',
            'availability',
            $candidate,
            (string) ($ignoreUserId ?? 0),
            (string) max(1, $limit),
        ]);
    }

    private function availabilityCacheStore()
    {
        $store = (string) config('cache.limiter', config('cache.default'));

        return Cache::store($store !== '' ? $store : config('cache.default'));
    }
}
