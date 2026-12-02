<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The per-recipient token carried by the envelope sender (VERP).
 *
 * A bounce mailbox accepts mail from anyone, so the address a delivery report
 * names is written by whoever sent the report. This token is minted onto the
 * Return-Path at send time and comes back inside the report, which makes it the
 * only part of a bounce that proves the platform mailed that recipient.
 */
class EmailBounceToken
{
    private const FINGERPRINT_LENGTH = 8;

    private const MAC_LENGTH = 16;

    /**
     * Carries a token the sender already holds, so a bulk run does not pay one `users`
     * lookup per message to re-derive what it just had in hand. Stripped from the message
     * before it leaves: it is an internal hand-off, not a header for the recipient.
     */
    public const CARRIER_HEADER = 'X-Edugames-Bounce-Token';

    /**
     * `bounce@domain` plus the recipient's token, as Postfix `recipient_delimiter`
     * expects it. Null whenever no token can be minted, so the caller keeps the
     * plain mailbox rather than sending an address nothing can verify.
     */
    public static function returnPath(string $mailbox, string $recipientAddress): ?string
    {
        return self::returnPathWithToken($mailbox, self::mintForAddress($recipientAddress));
    }

    public static function returnPathWithToken(string $mailbox, ?string $token): ?string
    {
        $at = strrpos($mailbox, '@');

        if ($at === false || $token === null || $token === '') {
            return null;
        }

        return substr($mailbox, 0, $at).'+'.$token.substr($mailbox, $at);
    }

    public static function mintForAddress(string $address): ?string
    {
        $address = mb_strtolower(trim($address));

        if ($address === '') {
            return null;
        }

        try {
            // Equality first so the unique index on `users.email` serves the lookup; the
            // MySQL collation is case-insensitive. The scan is the SQLite miss-fallback.
            $user = User::query()->where('email', $address)->first(['id', 'email'])
                ?? User::query()->whereRaw('LOWER(email) = ?', [$address])->first(['id', 'email']);
        } catch (Throwable $exception) {
            // Losing a token costs an unattributable bounce; letting this throw would
            // cost the password reset the same mailer carries.
            Log::warning('notifications.email.bounce_token_unavailable', [
                'exception' => $exception::class,
            ]);

            return null;
        }

        return $user instanceof User ? self::mint($user) : null;
    }

    public static function mint(User $user): ?string
    {
        $id = (int) $user->getKey();
        $email = mb_strtolower(trim((string) $user->email));

        if ($id <= 0 || $email === '') {
            return null;
        }

        $payload = $id.'.'.self::fingerprint($email);

        return $payload.'.'.self::mac($payload);
    }

    /**
     * The account a report is about, or null when the token is absent, forged, or
     * names an address the account no longer holds.
     */
    public static function resolve(string $token): ?User
    {
        $parts = explode('.', mb_strtolower(trim($token)));

        if (count($parts) !== 3) {
            return null;
        }

        [$id, $fingerprint, $mac] = $parts;

        if ($id === '' || ! ctype_digit($id)) {
            return null;
        }

        if (strlen($fingerprint) !== self::FINGERPRINT_LENGTH || ! ctype_xdigit($fingerprint)) {
            return null;
        }

        if (! hash_equals(self::mac($id.'.'.$fingerprint), $mac)) {
            return null;
        }

        $user = User::query()->find((int) $id);

        if (! $user instanceof User) {
            return null;
        }

        $email = mb_strtolower(trim((string) $user->email));

        // A token outlives the address it was minted for, so an account that has
        // since moved on is not suppressed for the mailbox it gave up.
        return $email !== '' && hash_equals(self::fingerprint($email), $fingerprint)
            ? $user
            : null;
    }

    private static function fingerprint(string $email): string
    {
        return substr(hash('sha256', $email), 0, self::FINGERPRINT_LENGTH);
    }

    private static function mac(string $payload): string
    {
        return substr(
            hash_hmac('sha256', 'email-bounce|'.$payload, (string) config('app.key')),
            0,
            self::MAC_LENGTH,
        );
    }
}
