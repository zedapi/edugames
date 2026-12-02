<?php

namespace App\Services\Support\Ai;

use Throwable;

class AiSupportRedactor
{
    public const REASON_SECRET = 'redaction_secret';

    public const REASON_ERROR = 'redaction_error';

    private const SECRET_PHRASES = [
        '/\b(cvv2?|cvc2?|cvn|pin[\s-]?(kod|code|код)?|пин[\s-]?код)\b/iu',
        '/\b(sms|смс)\b.{0,30}?(kod|код|code|código|codigo|pin)/iu',
        '/(kod|код|code|código|codigo)\w*.{0,20}?\b(sms|смс)\b/iu',
        '/\b(tasdiqlash|tekshirish|bir\s+martalik)\s+kod\w*/iu',
        '/(код\w*\s+подтвержд\w*|подтвержд\w*\s+код\w*|одноразов\w*\s+(код|пароль)\w*)/iu',
        '/\b(verification|confirmation|security|one[\s-]?time)\s+(code|password)\b/iu',
        '/\b(otp|2fa)\b/iu',
        '/\b(bestätigungscode|einmalcode|sicherheitscode)\b/iu',
        '/\bc[oó]digo\s+de\s+(verificaci[oó]n|confirmaci[oó]n|seguridad)\b/iu',
        '/\b(kod|код|code|código|codigo)\w*\W{0,3}\d{4,8}\b/iu',
    ];

    private const CREDENTIAL_WORD = '(parol\w*|password\w*|пароль\w*|passwort\w*|contraseña\w*|kennwort\w*)';

    /**
     * The credential word alone is not a secret - a user asking where to change it
     * says it too - so only a word that carries a value keeps the text away from
     * the provider: an assignment, a quoted string, a digit run or a mixed token.
     */
    private const CREDENTIAL_VALUE_PATTERNS = [
        '/\b'.self::CREDENTIAL_WORD.'\s*[:=]\s*\S+/iu',
        '/\b'.self::CREDENTIAL_WORD.'[^.?!]{0,40}?["\x27][^"\x27]{3,}["\x27]/iu',
        '/\b'.self::CREDENTIAL_WORD.'[^.?!]{0,40}?(?<!\d)\d{4,}(?!\d)/iu',
        '/\b'.self::CREDENTIAL_WORD.'[^.?!]{0,40}?(?<![^\s])(?=[^\s]*\d)(?=[^\s]*\p{L})[^\s]{6,}(?![^\s])/iu',
    ];

    private const TOKEN_PATTERNS = [
        '/\b(sk|pk|rk)[-_][A-Za-z0-9_-]{16,}\b/',
        '/\b\d{8,10}:[A-Za-z0-9_-]{30,}/',
        '/\b(ghp|gho|ghs|github_pat)_[A-Za-z0-9_]{20,}/',
        '/\bAIza[0-9A-Za-z_-]{30,}/',
        '/\bxox[abprs]-[A-Za-z0-9-]{10,}/',
        '/\beyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\b/',
        '/\b[a-f0-9]{32,}\b/i',
        '/\b[A-Za-z0-9+\/]{40,}={0,2}(?![A-Za-z0-9+\/])/',
        '/\b[A-Z]{2}\d{2}[A-Z0-9]{11,30}\b/',
        '/\b\d{20}\b/',
    ];

    /**
     * Fail-closed: a card number, a credential phrase, a token-shaped string or any
     * error while scanning keeps the text away from the provider entirely.
     */
    public function inspect(string $text): RedactionResult
    {
        try {
            return $this->scan($text);
        } catch (Throwable) {
            return new RedactionResult(true, self::REASON_ERROR, '');
        }
    }

    private function scan(string $text): RedactionResult
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            return new RedactionResult(true, self::REASON_ERROR, '');
        }

        if ($this->containsCardNumber($text)) {
            return new RedactionResult(true, self::REASON_SECRET, '');
        }

        foreach ([...self::SECRET_PHRASES, ...self::CREDENTIAL_VALUE_PATTERNS, ...self::TOKEN_PATTERNS] as $pattern) {
            $match = preg_match($pattern, $text);

            if ($match === false) {
                return new RedactionResult(true, self::REASON_ERROR, '');
            }

            if ($match === 1) {
                return new RedactionResult(true, self::REASON_SECRET, '');
            }
        }

        $masked = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/iu', '[email]', $text);
        $masked = $masked === null ? null : preg_replace('/(?<!\w)\+?\d[\d\s().-]{7,}\d(?!\w)/u', '[phone]', $masked);

        if ($masked === null) {
            return new RedactionResult(true, self::REASON_ERROR, '');
        }

        return new RedactionResult(false, null, $masked);
    }

    public function maskForLog(string $text): string
    {
        try {
            if (! mb_check_encoding($text, 'UTF-8')) {
                return '['.self::REASON_ERROR.']';
            }

            $masked = preg_replace_callback(
                '/(?<!\d)(?:\d[\s\-.\/_,\x{2013}\x{2014}]?){12,18}\d(?!\d)/u',
                fn (array $match): string => $this->passesLuhn(preg_replace('/\D/', '', $match[0]) ?? '') ? '[card]' : $match[0],
                $text,
            );

            foreach (self::TOKEN_PATTERNS as $pattern) {
                $masked = $masked === null ? null : preg_replace($pattern, '[token]', $masked);
            }

            $replacements = [
                '/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}.-]+\.\p{L}{2,}/u' => '[email]',
                '/(?<![\p{L}\d])(\+?\d{1,3}[\s().\-\x{2013}\x{2014}]{0,2})?\(?\d{2,3}\)?[\s.\-\x{2013}\x{2014}]?\d{3}[\s.\-\x{2013}\x{2014}]?\d{2}[\s.\-\x{2013}\x{2014}]?\d{2}(?![\p{L}\d])/u' => '[phone]',
                '/(?<![\p{L}\d])[A-Z]{2}\s?\d{7}(?![\p{L}\d])/u' => '[document]',
                '/(?<![\w@])@[A-Za-z][A-Za-z0-9_]{4,31}\b/' => '[handle]',
                '/\b(parol\w*|password\w*|пароль\w*|passwort\w*|contraseña\w*|kennwort\w*|pin|cvv2?|cvc2?|otp|kod\w*|код\w*|code|código)(\s*[:=\-]?\s*)(\S+(?:\s+\S+){0,3})/iu' => '$1$2[secret]',
            ];

            foreach ($replacements as $pattern => $replacement) {
                $masked = $masked === null ? null : preg_replace($pattern, $replacement, $masked);
            }

            return $masked ?? '['.self::REASON_ERROR.']';
        } catch (Throwable) {
            return '['.self::REASON_ERROR.']';
        }
    }

    private function containsCardNumber(string $text): bool
    {
        if (preg_match_all('/(?<!\d)(?:\d[\s\-.\/_,]?){12,18}\d(?!\d)/u', $text, $matches) === false) {
            throw new \RuntimeException('card scan failed');
        }

        foreach ($matches[0] as $candidate) {
            $digits = preg_replace('/\D/', '', $candidate) ?? '';

            if (strlen($digits) >= 13 && strlen($digits) <= 19 && $this->passesLuhn($digits)) {
                return true;
            }
        }

        return false;
    }

    private function passesLuhn(string $digits): bool
    {
        $sum = 0;
        $double = false;

        for ($i = strlen($digits) - 1; $i >= 0; $i--) {
            $digit = (int) $digits[$i];

            if ($double) {
                $digit *= 2;

                if ($digit > 9) {
                    $digit -= 9;
                }
            }

            $sum += $digit;
            $double = ! $double;
        }

        return $sum % 10 === 0;
    }
}
