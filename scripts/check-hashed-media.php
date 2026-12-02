<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$manifestPath = $root.'/public/assets/media-manifest.json';
$violations = [];

if (! is_file($manifestPath)) {
    fwrite(STDERR, "check-hashed-media: public/assets/media-manifest.json is missing\n");

    exit(1);
}

$manifest = json_decode((string) file_get_contents($manifestPath), true);

if (! is_array($manifest)) {
    fwrite(STDERR, "check-hashed-media: the manifest is not a JSON object\n");

    exit(1);
}

foreach ($manifest as $source => $hashed) {
    if (! is_string($source) || ! is_string($hashed)) {
        $violations[] = 'manifest entries must be strings';

        continue;
    }

    $sourcePath = $root.'/public/assets/'.$source;
    $hashedPath = $root.'/public/assets/'.$hashed;

    if (! is_file($sourcePath)) {
        $violations[] = "{$source}: the source file is missing";

        continue;
    }

    if (! is_file($hashedPath)) {
        $violations[] = "{$source}: {$hashed} is missing";

        continue;
    }

    $digest = substr(hash_file('sha256', $sourcePath), 0, 8);
    $expected = preg_replace('/(\.[^.]+)$/', ".{$digest}$1", $source);

    if ($hashed !== $expected) {
        $violations[] = "{$source}: the manifest points at {$hashed}, but its content hashes to {$expected}";

        continue;
    }

    if (hash_file('sha256', $sourcePath) !== hash_file('sha256', $hashedPath)) {
        $violations[] = "{$hashed}: the copy no longer matches {$source}";
    }
}

$onDisk = glob($root.'/public/assets/*/*.[0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f][0-9a-f].*') ?: [];

foreach ($onDisk as $path) {
    $relative = substr($path, strlen($root.'/public/assets/'));

    if (! in_array($relative, $manifest, true)) {
        $violations[] = "{$relative}: a hashed file no entry in the manifest claims";
    }
}

if ($violations !== []) {
    fwrite(STDERR, "check-hashed-media: an immutable URL would serve stale bytes\n");

    foreach ($violations as $violation) {
        fwrite(STDERR, "  - {$violation}\n");
    }

    exit(1);
}

echo 'OK: '.count($manifest)." hashed media file(s) match their source.\n";
