<?php

namespace App\Support;

use Generator;
use Illuminate\Support\Facades\File;
use RuntimeException;
use SplFileObject;

final class LegacySqlDumpReader
{
    public function __construct(
        private readonly string $sqlPath,
    ) {}

    public static function resolvePath(?string $path = null, string $defaultRelativePath = 'tmp/users_for_migrate/edugames.sql'): string
    {
        $resolved = $path ?? base_path($defaultRelativePath);

        if (! File::isFile($resolved) && ! self::isAbsolutePath($resolved)) {
            $resolved = base_path($resolved);
        }

        return $resolved;
    }

    public function path(): string
    {
        return $this->sqlPath;
    }

    public function assertReadable(string $label = 'Legacy SQL dump'): void
    {
        if (! File::isFile($this->sqlPath) || ! File::isReadable($this->sqlPath)) {
            throw new RuntimeException("{$label} is not readable.");
        }
    }

    /**
     * @param  list<string>  $expectedColumns
     * @return Generator<int, array<string, mixed>>
     */
    public function rows(string $table, array $expectedColumns): Generator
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

            yield from $this->parseInsertStatement($statement, $table, $expectedColumns);

            $statement = null;
        }

        if ($statement !== null) {
            throw new RuntimeException("Legacy {$table} INSERT statement is incomplete.");
        }
    }

    /**
     * @param  list<string>  $expectedColumns
     * @return Generator<int, array<string, mixed>>
     */
    private function parseInsertStatement(string $statement, string $table, array $expectedColumns): Generator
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

        foreach ($this->parseValueRows($matches[2]) as $values) {
            if (count($values) !== count($columns)) {
                throw new RuntimeException("Legacy {$table} row does not match the required column count.");
            }

            yield array_combine($columns, $values);
        }
    }

    /**
     * @return Generator<int, list<mixed>>
     */
    private function parseValueRows(string $valuesSql): Generator
    {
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
            yield $this->parseValueRow($valuesSql, $index);
        }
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

                continue;
            }

            if ($char === ',') {
                $values[] = $this->parseValue($token);
                $token = '';

                continue;
            }

            if ($char === ')') {
                $values[] = $this->parseValue($token);
                $index++;

                return $values;
            }

            $token .= $char;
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
                '\\Z' => "\x1A",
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

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, DIRECTORY_SEPARATOR)
            || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1;
    }
}
