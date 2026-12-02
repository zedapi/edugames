#!/usr/bin/php -n
<?php

declare(strict_types=1);

const REDACTED_VALUE = '<redacted>';
const NORMAL_CARRY_BYTES = 256;
const DELIMITER_CARRY_BYTES = 5;
const SCHEME_CARRY_BYTES = 7;
const MAX_DEFER_BYTES = 1024;

$arguments = array_slice($argv, 1);
$checkOnly = false;

if ($arguments === ['--check']) {
    $checkOnly = true;
} elseif ($arguments !== []) {
    failRedactor('usage error');
}

$buffer = '';
$sensitive = false;
$redacting = null;

while (! feof(STDIN)) {
    $chunk = fread(STDIN, 8192);

    if ($chunk === false) {
        failRedactor('input read failed');
    }

    if ($chunk === '') {
        continue;
    }

    $buffer .= $chunk;
    processRedactorBuffer($buffer, false, $redacting, $sensitive, $checkOnly);
}

processRedactorBuffer($buffer, true, $redacting, $sensitive, $checkOnly);

if ($checkOnly && $sensitive) {
    fwrite(STDERR, "sensitive output detected\n");
    exit(1);
}

exit(0);

function processRedactorBuffer(
    string &$buffer,
    bool $final,
    ?string &$redacting,
    bool &$sensitive,
    bool $checkOnly,
): void {
    while ($buffer !== '') {
        if ($redacting !== null) {
            $delimiter = sensitiveValueDelimiter($buffer, $redacting);

            if ($delimiter !== null) {
                [$offset] = $delimiter;
                $buffer = substr($buffer, $offset);
                $redacting = null;

                continue;
            }

            if ($final) {
                $buffer = '';

                return;
            }

            $buffer = in_array($redacting, ['unquoted', 'line'], true)
                ? substr($buffer, -DELIMITER_CARRY_BYTES)
                : trailingBackslashes($buffer);

            return;
        }

        $assignment = firstAssignment($buffer);
        $telegram = firstTelegramToken($buffer);
        $event = earliestSensitiveEvent($assignment, $telegram);

        if ($event === null) {
            if ($final) {
                writeRedactor($buffer, $checkOnly);
                $buffer = '';

                return;
            }

            if (strlen($buffer) <= NORMAL_CARRY_BYTES) {
                return;
            }

            $emitLength = strlen($buffer) - NORMAL_CARRY_BYTES;
            writeRedactor(substr($buffer, 0, $emitLength), $checkOnly);
            $buffer = substr($buffer, $emitLength);

            return;
        }

        [$kind, $offset, $length, $quote] = $event;
        $deferrable = ! $final && strlen($buffer) - $offset <= MAX_DEFER_BYTES;

        if ($kind === 'telegram' && $deferrable && $offset + $length === strlen($buffer)) {
            writeRedactor(substr($buffer, 0, $offset), $checkOnly);
            $buffer = substr($buffer, $offset);

            return;
        }

        $mode = $quote !== '' ? $quote : 'unquoted';

        if ($kind === 'assignment' && $deferrable && strlen($buffer) - $offset - $length < SCHEME_CARRY_BYTES) {
            writeRedactor(substr($buffer, 0, $offset), $checkOnly);
            $buffer = substr($buffer, $offset);

            return;
        }

        if ($kind === 'assignment') {
            $redacted = alreadyRedacted(substr($buffer, $offset + $length), $mode, ! $deferrable);

            if ($redacted === null) {
                writeRedactor(substr($buffer, 0, $offset), $checkOnly);
                $buffer = substr($buffer, $offset);

                return;
            }

            if ($redacted) {
                $consumed = $offset + $length + strlen(REDACTED_VALUE);
                writeRedactor(substr($buffer, 0, $consumed), $checkOnly);
                $buffer = substr($buffer, $consumed);

                continue;
            }
        }

        writeRedactor(substr($buffer, 0, $offset), $checkOnly);
        $matched = substr($buffer, $offset, $length);
        $buffer = substr($buffer, $offset + $length);
        $sensitive = true;

        if ($kind === 'telegram') {
            writeRedactor(REDACTED_VALUE, $checkOnly);

            continue;
        }

        writeRedactor($matched.REDACTED_VALUE, $checkOnly);
        $redacting = $mode;
    }
}

function trailingBackslashes(string $buffer): string
{
    return substr($buffer, strlen(rtrim($buffer, '\\')));
}

function alreadyRedacted(string $rest, string $mode, bool $final): ?bool
{
    $marker = REDACTED_VALUE;

    if (strlen($rest) <= strlen($marker)) {
        if (! $final && str_starts_with($marker, $rest)) {
            return null;
        }

        return $rest === $marker && $final;
    }

    if (! str_starts_with($rest, $marker)) {
        return false;
    }

    $after = substr($rest, strlen($marker));

    if (! $final && strlen($after) < strlen('&amp;') && (str_starts_with('%26', $after) || str_starts_with('&amp;', $after) || str_starts_with($mode, $after))) {
        return null;
    }

    if ($mode === 'line') {
        return preg_match('/^(?:[\s&]|%26)/', $after) === 1;
    }

    if ($mode === 'array') {
        return preg_match('/^(?:[\"\']?\]|\n)/', $after) === 1;
    }

    if ($mode !== 'unquoted') {
        return str_starts_with($after, $mode) || $after[0] === "\n";
    }

    $delimiter = sensitiveValueDelimiter($after, 'unquoted');

    return $delimiter !== null && $delimiter[0] === 0;
}

/**
 * @return array{string, int, int, string}|null
 */
function firstAssignment(string $buffer): ?array
{
    $quote = '(?:&quot;|\\\\?[\"\'])';
    $separator = static fn (string $array): string => '[ \t]*\]?[ \t]*(?:=>|:|=|%3A|%3D)[ \t]*(?<'.$array.'>\[[ \t]*)?';
    $key = '(?:token|secret|passw(?:or)?d|[_-]pwd|api[_-]?key|private[_-]?key|signature|chat_?id|user_?id)';
    $scheme = '(?<scheme>bearer|basic|token|bot|negotiate|digest|dpop|googlelogin)(?:%20|[ \t])+';
    $pattern = '~(?i)(?:'
        .'(?<kv>)'.$quote.'?'.$key.$quote.'?'.$separator('kvarr').'(?:&quot;|(?<kvq>\\\\?[\"\']))?'
        .'|(?<auth>)(?<open>'.$quote.')?authorization(?<close>'.$quote.')?'.$separator('autharr').'(?:&quot;|(?<authq>\\\\?[\"\']))?(?:%20|[ \t])*(?:'.$scheme.')?'
        .'|(?<bare>)bearer[ \t]+(?=[^\s<])'
        .')~';

    $found = preg_match($pattern, $buffer, $match, PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL);

    if ($found === false) {
        failRedactor('pattern failed');
    }

    if ($found !== 1) {
        return null;
    }

    if ($match['kv'][0] !== null) {
        $mode = $match['kvarr'][0] !== null ? 'array' : ($match['kvq'][0] ?? 'unquoted');
    } elseif ($match['auth'][0] !== null) {
        $open = $match['open'][0];
        $scheme = strtolower((string) $match['scheme'][0]);
        $mode = match (true) {
            $match['autharr'][0] !== null => 'array',
            $match['authq'][0] !== null => $match['authq'][0],
            $open !== null && $match['close'][0] !== null => 'unquoted',
            $open !== null && $open !== '&quot;' => $open,
            $scheme !== '' && $scheme !== 'digest' => 'unquoted',
            default => 'line',
        };
    } else {
        $mode = 'unquoted';
    }

    return ['assignment', $match[0][1], strlen((string) $match[0][0]), $mode];
}

/**
 * @return array{string, int, int, string}|null
 */
function firstTelegramToken(string $buffer): ?array
{
    $found = preg_match('/(?<![0-9])\d{6,15}:[A-Za-z0-9_-]{20,}/', $buffer, $match, PREG_OFFSET_CAPTURE);

    if ($found === false) {
        failRedactor('pattern failed');
    }

    if ($found !== 1) {
        return null;
    }

    return ['telegram', $match[0][1], strlen($match[0][0]), ''];
}

/**
 * @param  array{string, int, int, string}|null  $assignment
 * @param  array{string, int, int, string}|null  $telegram
 * @return array{string, int, int, string}|null
 */
function earliestSensitiveEvent(?array $assignment, ?array $telegram): ?array
{
    if ($assignment === null) {
        return $telegram;
    }

    if ($telegram === null) {
        return $assignment;
    }

    return $assignment[1] <= $telegram[1] ? $assignment : $telegram;
}

/**
 * @return array{int, int}|null
 */
function sensitiveValueDelimiter(string $buffer, string $mode): ?array
{
    if ($mode === 'line' || $mode === 'array') {
        $pattern = $mode === 'line'
            ? '/(?:(?:%26|&amp;|&)(?=[A-Za-z0-9_.-]+(?:=|%3D))|\n)/i'
            : '/(?:[\"\']?\]|\n)/';

        return delimiterMatch($pattern, $buffer);
    }

    if ($mode !== 'unquoted') {
        $closing = substr($mode, -1);
        $escapedQuote = strlen($mode) === 2;
        $escaped = false;
        $length = strlen($buffer);

        for ($index = 0; $index < $length; $index++) {
            $character = $buffer[$index];

            if ($character === "\n") {
                return [$index, 1];
            }

            if ($escapedQuote && $character === '\\' && ($buffer[$index + 1] ?? '') === $closing) {
                return [$index, 2];
            }

            if (! $escapedQuote && $character === $closing && ! $escaped) {
                return [$index, 1];
            }

            $escaped = $character === '\\' && ! $escaped;
        }

        return null;
    }

    return delimiterMatch('/(?:%26|&amp;|[&\s,;}\])|]|[\"\'](?=[&\s,;}\])|]))/i', $buffer);
}

/**
 * @return array{int, int}|null
 */
function delimiterMatch(string $pattern, string $buffer): ?array
{
    $found = preg_match($pattern, $buffer, $match, PREG_OFFSET_CAPTURE);

    if ($found === false) {
        failRedactor('pattern failed');
    }

    return $found === 1 ? [$match[0][1], strlen($match[0][0])] : null;
}

function writeRedactor(string $bytes, bool $checkOnly): void
{
    if ($checkOnly || $bytes === '') {
        return;
    }

    $offset = 0;
    $length = strlen($bytes);

    while ($offset < $length) {
        $written = @fwrite(STDOUT, substr($bytes, $offset));

        if ($written === false || $written === 0) {
            failRedactor('output write failed');
        }

        $offset += $written;
    }
}

function failRedactor(string $message): never
{
    fwrite(STDERR, $message."\n");
    exit(2);
}
