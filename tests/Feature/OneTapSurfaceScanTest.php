<?php

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

it('offers the one tap prompt on the two pages that carry the legal notice and nowhere else', function (): void {
    $root = resource_path('views');
    $including = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (! $file->isFile() || ! str_ends_with($file->getFilename(), '.blade.php')) {
            continue;
        }

        if (str_contains((string) file_get_contents($file->getPathname()), 'partials.auth.google-one-tap')) {
            $including[] = str_replace($root.DIRECTORY_SEPARATOR, '', $file->getPathname());
        }
    }

    sort($including);

    expect($including)->toBe([
        'pages/auth/signin.blade.php',
        'pages/auth/signup.blade.php',
    ]);
});
