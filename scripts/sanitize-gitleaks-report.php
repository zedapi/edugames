#!/usr/bin/env php
<?php

declare(strict_types=1);

if ($argc !== 4) {
    fwrite(STDERR, "invalid sanitizer arguments\n");
    exit(2);
}

[$program, $reportPath, $rootLabel, $rootPath] = $argv;
$canonicalRoot = realpath($rootPath);

if ($canonicalRoot === false || ! is_dir($canonicalRoot) || ! is_readable($reportPath)) {
    fwrite(STDERR, "invalid scanner report\n");
    exit(2);
}

try {
    $decoded = json_decode((string) file_get_contents($reportPath), true, 512, JSON_THROW_ON_ERROR);
} catch (Throwable) {
    fwrite(STDERR, "invalid scanner report\n");
    exit(2);
}

if (! is_array($decoded) || ! array_is_list($decoded)) {
    fwrite(STDERR, "invalid scanner report\n");
    exit(2);
}

$canonicalRoot = rtrim(str_replace('\\', '/', $canonicalRoot), '/');

foreach ($decoded as $finding) {
    if (! is_array($finding)) {
        invalidFinding();
    }

    $rule = $finding['RuleID'] ?? null;
    $line = $finding['StartLine'] ?? null;
    $file = $finding['File'] ?? null;

    if (! is_string($rule) || $rule === '' || ! is_int($line) || $line < 1 || ! is_string($file) || $file === '') {
        invalidFinding();
    }

    $normalizedFile = str_replace('\\', '/', $file);
    if (str_starts_with($normalizedFile, $canonicalRoot.'/')) {
        $relativePath = substr($normalizedFile, strlen($canonicalRoot) + 1);
    } elseif (! str_starts_with($normalizedFile, '/')) {
        $relativePath = ltrim($normalizedFile, './');
    } else {
        invalidFinding();
    }

    if ($relativePath === '' || str_contains("/{$relativePath}/", '/../') || str_contains($relativePath, "\0")) {
        invalidFinding();
    }

    $locationHash = hash('sha256', $rootLabel."\0".$relativePath."\0".$rule."\0".$line);
    $record = [
        'root' => $rootLabel,
        'path' => $relativePath,
        'rule' => $rule,
        'line' => $line,
        'location_hash' => $locationHash,
    ];
    $json = json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

    if (fwrite(STDOUT, $json."\n") === false) {
        fwrite(STDERR, "sanitized output failed\n");
        exit(2);
    }
}

function invalidFinding(): never
{
    fwrite(STDERR, "invalid scanner report\n");
    exit(2);
}
