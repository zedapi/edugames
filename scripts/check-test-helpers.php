<?php

declare(strict_types=1);

/**
 * Refuses a global function declared by two test files. Pest loads every test file into one
 * process, so such a helper is repository-scoped and the second declaration is a fatal error that
 * takes down the whole suite — invisible to any scoped run of either file.
 */
$root = dirname(__DIR__);
$testDir = $root.'/tests';

if (! is_dir($testDir)) {
    fwrite(STDERR, "check-test-helpers: tests/ not found\n");
    exit(1);
}

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($testDir, FilesystemIterator::SKIP_DOTS));
$declarations = [];
$scanned = 0;

foreach ($files as $file) {
    if (! $file->isFile() || $file->getExtension() !== 'php') {
        continue;
    }

    $scanned++;
    $relative = substr($file->getPathname(), strlen($root) + 1);
    $tokens = token_get_all((string) file_get_contents($file->getPathname()), TOKEN_PARSE);
    $depth = 0;
    $lastSignificant = null;

    foreach ($tokens as $token) {
        if ($token === '{') {
            $depth++;

            continue;
        }

        if ($token === '}') {
            $depth--;

            continue;
        }

        if (! is_array($token)) {
            $lastSignificant = $token;

            continue;
        }

        if (in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
            continue;
        }

        // A method body sits at depth > 0, and `function (` or `fn (` is a closure, never a
        // declaration this guard cares about.
        if ($token[0] === T_STRING && is_array($lastSignificant) && $lastSignificant[0] === T_FUNCTION && $depth === 0) {
            $declarations[$token[1]][] = $relative.':'.$token[2];
        }

        $lastSignificant = $token;
    }
}

$duplicates = array_filter($declarations, static fn (array $sites): bool => count($sites) > 1);

if ($duplicates !== []) {
    fwrite(STDERR, sprintf("FAIL: %d global test helper(s) declared more than once:\n", count($duplicates)));

    foreach ($duplicates as $name => $sites) {
        fwrite(STDERR, '  - '.$name.'() — '.implode(', ', $sites)."\n");
    }

    fwrite(STDERR, "A global function in a Pest file belongs to the whole suite; rename one, or move it to tests/Pest.php.\n");
    exit(1);
}

printf("OK: %d global test helper(s) across %d file(s), no duplicate.\n", count($declarations), $scanned);
