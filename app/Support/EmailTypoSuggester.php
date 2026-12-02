<?php

namespace App\Support;

final class EmailTypoSuggester
{
    public const DOMAINS = [
        'gmail.com',
        'mail.ru',
        'icloud.com',
        'yandex.ru',
        'outlook.com',
        'hotmail.com',
        'inbox.ru',
        'yahoo.com',
    ];

    public const SINGLE_TLD_LABELS = ['gmail' => 'gmail.com', 'icloud' => 'icloud.com'];

    public const REAL_LABELS = [
        'mail', 'email', 'ymail', 'yandex', 'ya', 'inbox', 'yahoo', 'outlook', 'hotmail', 'live',
        'msn', 'rambler', 'bk', 'list', 'aol', 'gmx', 'zoho', 'proton', 'protonmail', 'googlemail', 'me', 'mac',
    ];

    public const LOOKALIKE_ALLOW = [
        'gmail.hu', 'mai.ru', 'mil.ru', 'qmail.com', 'cloud.com', 'wahoo.com', 'ymail.com',
    ];

    public const LOOKALIKE_ALLOW_LABELS = ['umail'];

    private const MAX_DISTANCE = 2;

    private const MIN_TYPO_LABEL_LENGTH = 5;

    public static function suggest(string $email): ?string
    {
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');

        if ($at === false || $at === 0) {
            return null;
        }

        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);
        $dot = strpos($domain, '.');
        $label = $dot === false ? $domain : substr($domain, 0, $dot);
        $tld = $dot === false ? '' : substr($domain, $dot + 1);

        if ($label === '' || in_array($domain, self::DOMAINS, true)) {
            return null;
        }

        if (isset(self::SINGLE_TLD_LABELS[$label])) {
            return $local.'@'.self::SINGLE_TLD_LABELS[$label];
        }

        if (in_array($label, self::REAL_LABELS, true)) {
            return null;
        }

        foreach (self::DOMAINS as $candidate) {
            [$candidateLabel, $candidateTld] = explode('.', $candidate, 2);
            $distance = levenshtein($label, $candidateLabel);

            if ($distance === 0 || $distance > self::MAX_DISTANCE) {
                continue;
            }

            if ($tld === $candidateTld || isset(self::SINGLE_TLD_LABELS[$candidateLabel])) {
                return $local.'@'.$candidate;
            }
        }

        return null;
    }

    public static function correction(string $email): ?string
    {
        $email = strtolower(trim($email));
        $at = strrpos($email, '@');

        if ($at === false || $at === 0) {
            return null;
        }

        $local = substr($email, 0, $at);
        $domain = substr($email, $at + 1);

        if (! self::isKnownTypo($domain)) {
            return self::suggest($email);
        }

        [$label, $tld] = array_pad(explode('.', $domain), 2, '');

        if (isset(self::SINGLE_TLD_LABELS[$label])) {
            return $local.'@'.self::SINGLE_TLD_LABELS[$label];
        }

        if (preg_match('/^\\d+(gmail)$/', $label, $matches) === 1) {
            return $local.'@'.self::SINGLE_TLD_LABELS[$matches[1]];
        }

        foreach (self::DOMAINS as $candidate) {
            [$candidateLabel, $candidateTld] = explode('.', $candidate, 2);

            if ($candidateTld === $tld
                && strlen($candidateLabel) >= self::MIN_TYPO_LABEL_LENGTH
                && self::optimalStringAlignment($label, $candidateLabel) === 1
            ) {
                return $local.'@'.$candidate;
            }
        }

        return null;
    }

    public static function isKnownTypo(string $domain): bool
    {
        $domain = strtolower(trim($domain));

        if ($domain === '' || in_array($domain, self::DOMAINS, true) || in_array($domain, self::LOOKALIKE_ALLOW, true)) {
            return false;
        }

        $labels = explode('.', $domain);

        if (count($labels) !== 2) {
            return false;
        }

        [$label, $tld] = $labels;

        if ($label === '' || $tld === '' || in_array($label, self::LOOKALIKE_ALLOW_LABELS, true)) {
            return false;
        }

        if (preg_match('/^\\d+gmail$/', $label) === 1 && $tld === 'com') {
            return true;
        }

        if (in_array($label, self::REAL_LABELS, true)) {
            return false;
        }

        if (isset(self::SINGLE_TLD_LABELS[$label])) {
            return self::SINGLE_TLD_LABELS[$label] !== $domain;
        }

        foreach (self::DOMAINS as $candidate) {
            [$candidateLabel, $candidateTld] = explode('.', $candidate, 2);

            if ($candidateTld !== $tld || strlen($candidateLabel) < self::MIN_TYPO_LABEL_LENGTH) {
                continue;
            }

            if (self::optimalStringAlignment($label, $candidateLabel) === 1) {
                return true;
            }
        }

        return false;
    }

    private static function optimalStringAlignment(string $a, string $b): int
    {
        $lengthA = strlen($a);
        $lengthB = strlen($b);

        if (abs($lengthA - $lengthB) > 1) {
            return 2;
        }

        $distance = [];

        for ($i = 0; $i <= $lengthA; $i++) {
            $distance[$i] = [$i];
        }

        for ($j = 0; $j <= $lengthB; $j++) {
            $distance[0][$j] = $j;
        }

        for ($i = 1; $i <= $lengthA; $i++) {
            for ($j = 1; $j <= $lengthB; $j++) {
                $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
                $distance[$i][$j] = min(
                    $distance[$i - 1][$j] + 1,
                    $distance[$i][$j - 1] + 1,
                    $distance[$i - 1][$j - 1] + $cost,
                );

                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $distance[$i][$j] = min($distance[$i][$j], $distance[$i - 2][$j - 2] + 1);
                }
            }
        }

        return $distance[$lengthA][$lengthB];
    }
}
