<?php

namespace Tests\Support;

/**
 * Extracts the refusal sentences the online-game realtime server acks with.
 *
 * Every refusal is a hardcoded Uzbek sentence and the client's translateText()
 * looks the translation up by that exact sentence, so the sentence itself is
 * the translation key. Nothing else pins the two files together.
 *
 * The extractor is deliberate about its blind spots: a template literal, a
 * `+` concatenation or an identifier it cannot resolve is returned in `skipped`
 * whole, never dropped and never split into fragment keys, so a caller can
 * assert on what it could not read.
 */
final class OnlineGameAckLiterals
{
    /**
     * @return array{sites: int, acks: array<string, list<int>>, skipped: list<string>, comparisons: list<string>}
     */
    public static function extract(string $source): array
    {
        [$masked, $literals] = self::tokenise($source);

        $acks = [];
        $skipped = [];
        $comparisons = [];
        $sites = 0;

        // An ack site: the `error` key of a reply object, the `message` key an
        // event payload carries to showAlert(), or an assignment to the
        // visibilityNotice the room:create ack carries. `payload.error`,
        // `err.message === "string"` and `reply_message` are reads, not sites,
        // hence the lookbehind; `message` counts only as an object key, because
        // the bare variable of logServerError() is a stderr line, not an ack.
        preg_match_all(
            '/(?<![\w$.])(?:(?:error|visibilityNotice)\s*(?::(?!:)|=(?!=))|message\s*:(?!:))\s*/',
            $masked,
            $matches,
            PREG_OFFSET_CAPTURE,
        );

        foreach ($matches[0] as $index => $match) {
            $sites++;
            $name = (string) preg_replace('/\W.*$/s', '', $match[0]);
            $start = $match[1] + strlen($match[0]);
            $end = self::expressionEnd($masked, $start);
            $line = self::lineAt($source, $match[1]);
            $expression = self::normalise(substr($source, $start, $end - $start));

            $found = false;
            $noted = false;

            foreach ($literals as $offset => $literal) {
                if ($offset < $start || $offset >= $end) {
                    continue;
                }

                if ($literal['value'] === null) {
                    $skipped[] = 'template literal: '.$expression;
                    $noted = true;

                    continue;
                }

                if (self::isComparisonOperand($masked, $offset, $literal['end'])) {
                    $comparisons[] = $literal['value'];

                    continue;
                }

                if (self::isConcatenationOperand($masked, $offset, $literal['end'])) {
                    $skipped[] = 'concatenation: '.$expression;
                    $noted = true;

                    continue;
                }

                if (trim($literal['value']) === '') {
                    // `var visibilityNotice = ""` is the deliberate "no notice" state.
                    $skipped[] = 'empty literal: '.$name;
                    $noted = true;

                    continue;
                }

                $acks[$literal['value']][] = $line;
                $found = true;
            }

            if ($found || $noted || $expression === '') {
                continue;
            }

            if (! preg_match('/^[A-Za-z_$][A-Za-z0-9_$]*$/', $expression)) {
                $skipped[] = 'dynamic expression: '.$expression;

                continue;
            }

            if ($expression === $name) {
                // `visibilityNotice: visibilityNotice` forwards a variable whose
                // own assignments are sites of this same scan.
                $skipped[] = 'pass-through: '.$expression;

                continue;
            }

            $resolved = self::resolveIdentifier($expression, $masked, $literals);

            if ($resolved === []) {
                $skipped[] = 'unresolved identifier: '.$expression;

                continue;
            }

            foreach ($resolved as $value) {
                $acks[$value][] = $line;
            }
        }

        ksort($acks);
        $acks = array_map(static function (array $lines): array {
            $lines = array_values(array_unique($lines));
            sort($lines);

            return $lines;
        }, $acks);

        $skipped = array_values(array_unique($skipped));
        sort($skipped);
        $comparisons = array_values(array_unique($comparisons));
        sort($comparisons);

        return ['sites' => $sites, 'acks' => $acks, 'skipped' => $skipped, 'comparisons' => $comparisons];
    }

    /**
     * Returns the source with comments and string bodies blanked out (offsets
     * preserved) plus every string literal it read, keyed by its offset. A
     * template literal is recorded with a null value: it is not a static key.
     *
     * @return array{0: string, 1: array<int, array{value: ?string, end: int}>}
     */
    private static function tokenise(string $source): array
    {
        $length = strlen($source);
        $masked = $source;
        $literals = [];
        $index = 0;

        while ($index < $length) {
            $char = $source[$index];
            $next = $source[$index + 1] ?? '';

            if ($char === '/' && $next === '/') {
                while ($index < $length && $source[$index] !== "\n") {
                    $masked[$index] = ' ';
                    $index++;
                }

                continue;
            }

            if ($char === '/' && $next === '*') {
                while ($index < $length && ! ($source[$index] === '*' && ($source[$index + 1] ?? '') === '/')) {
                    if ($source[$index] !== "\n") {
                        $masked[$index] = ' ';
                    }
                    $index++;
                }
                $masked[$index] = ' ';
                $masked[$index + 1] = ' ';
                $index += 2;

                continue;
            }

            if ($char === '"' || $char === "'" || $char === '`') {
                $start = $index;
                $value = '';
                $index++;

                while ($index < $length) {
                    $current = $source[$index];

                    if ($current === '\\') {
                        // The file mixes quoting styles, so the raw capture is
                        // unescaped before it is compared with the PHP key.
                        $value .= stripcslashes('\\'.($source[$index + 1] ?? ''));
                        $masked[$index] = ' ';
                        $masked[$index + 1] = ' ';
                        $index += 2;

                        continue;
                    }

                    if ($current === $char) {
                        $index++;

                        break;
                    }

                    if ($current !== "\n") {
                        $masked[$index] = ' ';
                    }
                    $value .= $current;
                    $index++;
                }

                $literals[$start] = ['value' => $char === '`' ? null : $value, 'end' => $index];

                continue;
            }

            $index++;
        }

        return [$masked, $literals];
    }

    /** The first `,` `;` or unbalanced closing bracket after the value starts. */
    private static function expressionEnd(string $masked, int $start): int
    {
        $depth = 0;
        $length = strlen($masked);

        for ($index = $start; $index < $length; $index++) {
            $char = $masked[$index];

            if ($char === '(' || $char === '[' || $char === '{') {
                $depth++;
            } elseif ($char === ')' || $char === ']' || $char === '}') {
                if ($depth === 0) {
                    return $index;
                }
                $depth--;
            } elseif (($char === ',' || $char === ';') && $depth === 0) {
                return $index;
            }
        }

        return $length;
    }

    /** `published.reason === "full"` tests a value; it never reaches a user. */
    private static function isComparisonOperand(string $masked, int $start, int $end): bool
    {
        $before = rtrim(substr($masked, max(0, $start - 8), min(8, $start)));
        $after = ltrim(substr($masked, $end, 8));

        return (bool) preg_match('/[=!]==?$/', $before)
            || (bool) preg_match('/^[=!]==?/', $after);
    }

    /** `"Room " + code` is one fragment of a built sentence, never a key. */
    private static function isConcatenationOperand(string $masked, int $start, int $end): bool
    {
        $before = substr($masked, max(0, $start - 32), min(32, $start));
        $after = substr($masked, $end, 32);

        return (bool) preg_match('/\+\s*$/', $before)
            || (bool) preg_match('/^\s*\+[^+=]/', $after);
    }

    /**
     * A bare identifier is resolved to its declaration: a string const, or a
     * function whose returns are literals when the declaration calls one.
     *
     * @param  array<int, array{value: ?string, end: int}>  $literals
     * @return list<string>
     */
    private static function resolveIdentifier(string $identifier, string $masked, array $literals): array
    {
        $quoted = preg_quote($identifier, '/');

        if (preg_match('/\b(?:const|let|var)\s+'.$quoted.'\s*=\s*/', $masked, $declaration, PREG_OFFSET_CAPTURE)) {
            $start = $declaration[0][1] + strlen($declaration[0][0]);
            $end = self::expressionEnd($masked, $start);
            $values = self::literalsIn($literals, $start, $end);

            if ($values !== []) {
                return $values;
            }

            if (preg_match('/^\s*([A-Za-z_$][A-Za-z0-9_$]*)\s*\(/', substr($masked, $start, $end - $start), $call)) {
                return self::functionReturnLiterals($call[1], $masked, $literals);
            }
        }

        return self::functionReturnLiterals($identifier, $masked, $literals);
    }

    /**
     * @param  array<int, array{value: ?string, end: int}>  $literals
     * @return list<string>
     */
    private static function functionReturnLiterals(string $name, string $masked, array $literals): array
    {
        $quoted = preg_quote($name, '/');

        if (! preg_match('/\bfunction\s+'.$quoted.'\s*\(/', $masked, $match, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $bodyStart = strpos($masked, '{', $match[0][1] + strlen($match[0][0]));

        if ($bodyStart === false) {
            return [];
        }

        $depth = 0;
        $length = strlen($masked);
        $bodyEnd = $length;

        for ($index = $bodyStart; $index < $length; $index++) {
            if ($masked[$index] === '{') {
                $depth++;
            } elseif ($masked[$index] === '}') {
                $depth--;

                if ($depth === 0) {
                    $bodyEnd = $index;

                    break;
                }
            }
        }

        $values = [];
        preg_match_all('/\breturn\s+/', substr($masked, $bodyStart, $bodyEnd - $bodyStart), $returns, PREG_OFFSET_CAPTURE);

        foreach ($returns[0] as $return) {
            $start = $bodyStart + $return[1] + strlen($return[0]);
            $values = [...$values, ...self::literalsIn($literals, $start, self::expressionEnd($masked, $start))];
        }

        return $values;
    }

    /**
     * @param  array<int, array{value: ?string, end: int}>  $literals
     * @return list<string>
     */
    private static function literalsIn(array $literals, int $start, int $end): array
    {
        $values = [];

        foreach ($literals as $offset => $literal) {
            if ($offset >= $start && $offset < $end && $literal['value'] !== null && trim($literal['value']) !== '') {
                $values[] = $literal['value'];
            }
        }

        return $values;
    }

    private static function lineAt(string $source, int $offset): int
    {
        return substr_count(substr($source, 0, $offset), "\n") + 1;
    }

    private static function normalise(string $expression): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $expression));
    }
}
