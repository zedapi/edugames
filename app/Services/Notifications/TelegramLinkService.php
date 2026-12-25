<?php

namespace App\Services\Notifications;

use App\Models\TelegramConnection;
use App\Models\TelegramLinkChallenge;
use App\Models\User;
use App\Services\Audit\UserAuditLogService;
use App\Support\Localization;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;

class TelegramLinkService
{
    private const CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public const RESULT_LINKED = 'linked';

    public const RESULT_INVALID = 'invalid_or_expired';

    public const RESULT_PRIVATE_CHAT_REQUIRED = 'private_chat_required';

    public const RESULT_TAKEOVER_REFUSED = 'takeover_refused';

    public const RESULT_ALREADY_LINKED = 'already_linked';

    public const RESULT_TOO_MANY_ATTEMPTS = 'too_many_attempts';

    public const RESULT_NOT_A_CODE = 'not_a_code';

    public function __construct(
        private readonly UserAuditLogService $audit,
    ) {}

    public function isConfigured(): bool
    {
        if (! (bool) config('edugames.notifications.telegram.enabled', false)) {
            return false;
        }

        return trim((string) config('edugames.notifications.telegram.bot_token')) !== ''
            && trim((string) config('edugames.notifications.telegram.bot_username')) !== ''
            && trim((string) config('edugames.notifications.telegram.webhook_secret')) !== '';
    }

    /**
     * @return array{deep_link: string|null, manual_code: string, expires_at: string}
     */
    public function issue(User $user): array
    {
        $token = $this->randomBase64Url(32);
        $manualCode = $this->manualCode();
        $expiresAt = now()->addMinutes((int) config('edugames.notifications.telegram.link_ttl_minutes', 10));

        DB::transaction(function () use ($user, $token, $manualCode, $expiresAt): void {
            TelegramLinkChallenge::query()
                ->where('user_id', $user->getKey())
                ->where('purpose', TelegramLinkChallenge::PURPOSE_PROFILE_LINK)
                ->whereNull('consumed_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now(), 'updated_at' => now()]);

            TelegramLinkChallenge::query()->create([
                'user_id' => $user->getKey(),
                'purpose' => TelegramLinkChallenge::PURPOSE_PROFILE_LINK,
                'token_hash' => $this->hashSecret($token),
                'code_hash' => $this->hashSecret($this->normalizeManualCode($manualCode)),
                'expires_at' => $expiresAt,
                'audit_correlation_id' => (string) Str::uuid(),
            ]);
        });

        return [
            'deep_link' => $this->deepLink($token),
            'manual_code' => $manualCode,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }

    public function consumeStartPayload(string $payload, string $telegramUserId, string $telegramChatId, string $chatType): string
    {
        return $this->consumeHash($this->hashSecret(trim($payload)), $telegramUserId, $telegramChatId, $chatType, false);
    }

    public function consumeManualCode(string $code, string $telegramUserId, string $telegramChatId, string $chatType): string
    {
        // A message that cannot be a code identifies no challenge, so counting it
        // would let a new user spend the whole guessing budget on chat text and
        // lock themselves out of the code they are about to paste.
        if (! $this->isPlausibleManualCode($code)) {
            return self::RESULT_NOT_A_CODE;
        }

        return $this->consumeHash($this->hashSecret($this->normalizeManualCode($code)), $telegramUserId, $telegramChatId, $chatType, true);
    }

    public function isPlausibleManualCode(string $code): bool
    {
        $normalized = $this->normalizeManualCode($code);
        $length = max(1, (int) config('edugames.notifications.telegram.manual_code_length', 8));

        return mb_strlen($normalized) === $length
            && preg_match('/^['.self::CODE_ALPHABET.']+$/', $normalized) === 1;
    }

    /**
     * Arms the pending `/stop` question only while the binding is still the one
     * the question was asked about: the reply to the user is a network round
     * trip, and a link or revoke can land inside it.
     */
    public function armStopConfirmation(TelegramConnection $connection, string $updateId, int $seconds): bool
    {
        return TelegramConnection::query()
            ->whereKey($connection->getKey())
            ->where('linked_at', $connection->linked_at)
            ->whereNull('revoked_at')
            ->update([
                'stop_confirm_update_id' => mb_substr($updateId, 0, 32),
                'stop_confirm_expires_at' => now()->addSeconds($seconds),
                'updated_at' => now(),
            ]) === 1;
    }

    /**
     * Revokes only if the armed question is still the one being answered, in one
     * statement: two `/stop` messages racing cannot both revoke, and a re-link
     * between the read and the write cannot be revoked by the older question.
     */
    public function revokeConfirmedStop(TelegramConnection $connection, string $armedBy): bool
    {
        return TelegramConnection::query()
            ->whereKey($connection->getKey())
            ->where('stop_confirm_update_id', $armedBy)
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => now(),
                'disabled_at' => null,
                'active_identity' => null,
                'stop_confirm_update_id' => null,
                'stop_confirm_expires_at' => null,
                'updated_at' => now(),
            ]) === 1;
    }

    public function activeConnectionForIdentity(string $telegramUserId, string $telegramChatId): ?TelegramConnection
    {
        if ($telegramUserId === '' || $telegramChatId === '') {
            return null;
        }

        return TelegramConnection::query()
            ->where('active_identity', TelegramConnection::identityKey($telegramUserId, $telegramChatId))
            ->whereNull('revoked_at')
            ->first();
    }

    public function revokeByUser(User $user): void
    {
        TelegramConnection::query()
            ->where('user_id', $user->getKey())
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => now(),
                'disabled_at' => null,
                'active_identity' => null,
                'stop_confirm_update_id' => null,
                'stop_confirm_expires_at' => null,
                'updated_at' => now(),
            ]);

        TelegramLinkChallenge::query()
            ->where('user_id', $user->getKey())
            ->whereNull('consumed_at')
            ->whereNull('revoked_at')
            ->update(['revoked_at' => now(), 'updated_at' => now()]);
    }

    public function revokeByTelegramIdentity(string $telegramUserId, string $telegramChatId): void
    {
        TelegramConnection::query()
            ->where('telegram_user_id', $telegramUserId)
            ->where('telegram_chat_id', $telegramChatId)
            ->whereNull('revoked_at')
            ->update([
                'revoked_at' => now(),
                'disabled_at' => null,
                'active_identity' => null,
                'stop_confirm_update_id' => null,
                'stop_confirm_expires_at' => null,
                'updated_at' => now(),
            ]);
    }

    public function statusForUser(User $user): array
    {
        return $this->statusForConnection(
            TelegramConnection::query()
                ->where('user_id', $user->getKey())
                ->latest('id')
                ->first()
        );
    }

    /**
     * Canonical Telegram status shape. Callers with an eager-loaded connection
     * pass it in so the profile payload and the API never diverge.
     */
    public function statusForConnection(?TelegramConnection $connection): array
    {
        return [
            'configured' => $this->isConfigured(),
            'connected' => $connection instanceof TelegramConnection && $connection->revoked_at === null && $connection->disabled_at === null,
            'disabled' => $connection instanceof TelegramConnection && $connection->disabled_at !== null && $connection->revoked_at === null,
            'linkedAt' => $connection?->linked_at?->toIso8601String(),
            'botUsername' => trim((string) config('edugames.notifications.telegram.bot_username')),
        ];
    }

    public function resultMessageKey(string $result): string
    {
        return match ($result) {
            self::RESULT_LINKED => 'telegram.bot.linked',
            self::RESULT_ALREADY_LINKED => 'telegram.bot.already_linked',
            self::RESULT_PRIVATE_CHAT_REQUIRED => 'telegram.bot.private_chat_required',
            self::RESULT_TAKEOVER_REFUSED => 'telegram.bot.takeover_refused',
            self::RESULT_TOO_MANY_ATTEMPTS => 'telegram.bot.too_many_attempts',
            self::RESULT_NOT_A_CODE => 'telegram.bot.not_a_code',
            default => 'telegram.bot.invalid_or_expired',
        };
    }

    private function consumeHash(string $hash, string $telegramUserId, string $telegramChatId, string $chatType, bool $manual): string
    {
        if ($chatType !== 'private' || $telegramUserId === '' || $telegramChatId === '' || $telegramUserId !== $telegramChatId) {
            return self::RESULT_PRIVATE_CHAT_REQUIRED;
        }

        // Guessing is bounded per Telegram identity, not per challenge: a wrong
        // code hashes to nothing and identifies no challenge to count against.
        // The route's IP limiter cannot help either -- every webhook arrives from
        // Telegram's own servers, so all guesses share one IP.
        $limiterKey = $this->manualCodeLimiterKey($telegramUserId);
        $maxAttempts = max(1, (int) config('edugames.notifications.telegram.manual_code_max_attempts', 5));

        if ($manual && RateLimiter::tooManyAttempts($limiterKey, $maxAttempts)) {
            return self::RESULT_TOO_MANY_ATTEMPTS;
        }

        $repeated = false;

        $result = DB::transaction(function () use ($hash, $telegramUserId, $telegramChatId, $manual, &$repeated): string {
            $query = TelegramLinkChallenge::query()
                ->where($manual ? 'code_hash' : 'token_hash', $hash)
                ->lockForUpdate();

            $challenge = $query->first();

            if (! $challenge instanceof TelegramLinkChallenge) {
                return self::RESULT_INVALID;
            }

            $identity = TelegramConnection::identityKey($telegramUserId, $telegramChatId);

            if ($challenge->consumed_at && TelegramConnection::query()
                ->active()
                ->where('user_id', $challenge->user_id)
                ->where('active_identity', $identity)
                ->exists()) {
                $repeated = true;

                return self::RESULT_LINKED;
            }

            if ($challenge->consumed_at || $challenge->revoked_at || $challenge->expires_at?->isPast()) {
                return self::RESULT_INVALID;
            }

            // Must mirror `telegram_connections_active_identity_unique` exactly,
            // otherwise a refused takeover surfaces as a database error.
            $existingOwner = TelegramConnection::query()
                ->where('active_identity', $identity)
                ->first();

            if ($existingOwner instanceof TelegramConnection && (int) $existingOwner->user_id !== (int) $challenge->user_id) {
                return self::RESULT_TAKEOVER_REFUSED;
            }

            $existingUserConnection = TelegramConnection::query()
                ->active()
                ->where('user_id', $challenge->user_id)
                ->first();

            if ($existingUserConnection instanceof TelegramConnection
                && ($existingUserConnection->telegram_user_id !== $telegramUserId || $existingUserConnection->telegram_chat_id !== $telegramChatId)) {
                return self::RESULT_ALREADY_LINKED;
            }

            $user = User::query()->find((int) $challenge->user_id);

            try {
                TelegramConnection::query()->updateOrCreate(
                    ['user_id' => $challenge->user_id],
                    [
                        'telegram_user_id' => $telegramUserId,
                        'telegram_chat_id' => $telegramChatId,
                        'active_identity' => $identity,
                        'locale' => $user?->preferredLocale() ?? Localization::defaultLocale(),
                        'categories' => config('edugames.notifications.telegram.allowed_categories', ['billing', 'system']),
                        'linked_at' => now(),
                        'disabled_at' => null,
                        'revoked_at' => null,
                        'failure_code' => null,
                        'stop_confirm_update_id' => null,
                        'stop_confirm_expires_at' => null,
                    ],
                );
            } catch (UniqueConstraintViolationException) {
                return self::RESULT_TAKEOVER_REFUSED;
            }

            // Audit only: records that this challenge was redeemed by typing the
            // code rather than following the deep link. Brute-force limiting lives
            // in the per-identity rate limiter above, not in this column.
            $challenge->forceFill([
                'attempts' => $manual ? (int) $challenge->attempts + 1 : $challenge->attempts,
                'consumed_at' => now(),
                'updated_at' => now(),
            ])->save();

            // The link completes on a bot callback, so there is no request of the
            // account holder's to describe: only the account, the action and the flow.
            $this->audit->record($user, 'notification.telegram.linked', [
                'metadata' => ['flow' => $manual ? 'telegram_manual_code' : 'telegram_deep_link'],
            ]);

            return self::RESULT_LINKED;
        });

        if ($manual && ! $repeated) {
            if ($result === self::RESULT_LINKED) {
                RateLimiter::clear($limiterKey);
            } elseif ($result === self::RESULT_INVALID) {
                // Only a genuinely wrong or dead code counts. Takeover-refused and
                // already-linked mean the code was correct.
                RateLimiter::hit(
                    $limiterKey,
                    max(60, (int) config('edugames.notifications.telegram.manual_code_decay_minutes', 15) * 60),
                );
            }
        }

        return $result;
    }

    private function manualCodeLimiterKey(string $telegramUserId): string
    {
        return 'telegram:manual-code:'.sha1($telegramUserId);
    }

    private function deepLink(string $token): ?string
    {
        $username = trim((string) config('edugames.notifications.telegram.bot_username'));

        if ($username === '') {
            return null;
        }

        return 'https://t.me/'.ltrim($username, '@').'?start='.$token;
    }

    private function manualCode(): string
    {
        $length = (int) config('edugames.notifications.telegram.manual_code_length', 8);
        $alphabet = self::CODE_ALPHABET;
        $code = '';

        for ($i = 0; $i < $length; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $code;
    }

    private function randomBase64Url(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    private function normalizeManualCode(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }

    private function hashSecret(string $value): string
    {
        return hash('sha256', $value);
    }
}
