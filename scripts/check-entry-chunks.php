<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$manifestPath = $root.'/public/build/manifest.json';

if (! is_file($manifestPath)) {
    fwrite(STDERR, "check-entry-chunks: public/build/manifest.json is missing; run `npm run build` first\n");

    exit(1);
}

$manifest = json_decode((string) file_get_contents($manifestPath), true);

if (! is_array($manifest)) {
    fwrite(STDERR, "check-entry-chunks: the manifest is not a JSON object\n");

    exit(1);
}

$lazyOnly = ['vendor-pdf', 'vendor-canvas', 'vendor-export-runtime'];
$lazyPerEntry = [
    'resources/js/app.js' => ['vendor-realtime'],
];

$isChunk = static fn (string $file, string $name): bool => str_starts_with(basename($file), $name.'-');

$staticClosure = static function (string $key, array &$seen) use (&$staticClosure, $manifest): void {
    foreach ($manifest[$key]['imports'] ?? [] as $import) {
        if (isset($seen[$import]) || ! isset($manifest[$import])) {
            continue;
        }

        $seen[$import] = true;
        $staticClosure($import, $seen);
    }
};

$violations = [];
$entries = 0;

foreach ($manifest as $key => $entry) {
    if (($entry['isEntry'] ?? false) !== true) {
        continue;
    }

    $entries++;
    $forbidden = array_merge($lazyOnly, $lazyPerEntry[$key] ?? []);
    $seen = [];
    $staticClosure($key, $seen);

    foreach (array_keys($seen) as $import) {
        $file = (string) ($manifest[$import]['file'] ?? '');

        foreach ($forbidden as $name) {
            if ($isChunk($file, $name)) {
                $violations[] = "{$key}: statically imports {$name}, which must stay behind a dynamic import";
            }
        }
    }
}

// A green run must mean "the heavy chunks are reachable only dynamically", never
// "the names this gate watches no longer exist", so the watched set is proven present.
$guarded = array_unique(array_merge($lazyOnly, ...array_values($lazyPerEntry)));

foreach ($guarded as $name) {
    $present = false;

    foreach ($manifest as $chunk) {
        if ($isChunk((string) ($chunk['file'] ?? ''), $name)) {
            $present = true;

            break;
        }
    }

    if (! $present) {
        $violations[] = "{$name}: no chunk carries this name any more; update the list in ".basename(__FILE__);
    }
}

// The preload helper is what drags a lazy chunk into every entry when it is bundled
// into one, so its home chunk is pinned by name. The markers are read from the built
// chunk, not from Vite's source: the minifier picks the quoting.
$preloadMarkers = ['meta[property=csp-nonce]', 'supports(`modulepreload`)'];
$preloadHomes = [];

foreach ($manifest as $chunk) {
    $file = (string) ($chunk['file'] ?? '');

    if ($file === '' || ! str_ends_with($file, '.js') || isset($preloadHomes[$file])) {
        continue;
    }

    $path = $root.'/public/build/'.$file;

    if (! is_file($path)) {
        continue;
    }

    $contents = (string) file_get_contents($path);

    foreach ($preloadMarkers as $marker) {
        if (str_contains($contents, $marker)) {
            $preloadHomes[$file] = true;

            break;
        }
    }
}

if ($preloadHomes === []) {
    $violations[] = 'no built chunk carries the Vite preload helper; its markers changed, so update $preloadMarkers in '.basename(__FILE__);
}

foreach (array_keys($preloadHomes) as $file) {
    if (! $isChunk($file, 'vendor-runtime')) {
        $violations[] = "the Vite preload helper is emitted in {$file}, not in a vendor-runtime chunk; every entry with a dynamic import then loads that chunk statically";
    }
}

if ($entries === 0) {
    $violations[] = 'the manifest declares no entry, so nothing was checked';
}

if ($violations !== []) {
    fwrite(STDERR, "check-entry-chunks: an entry pulls a lazy-only chunk into its first load\n");

    foreach (array_unique($violations) as $violation) {
        fwrite(STDERR, "  - {$violation}\n");
    }

    exit(1);
}

echo "OK: {$entries} entries, none statically importing a lazy-only chunk; the preload helper is in vendor-runtime.\n";
