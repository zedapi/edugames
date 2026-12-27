<?php

use Symfony\Component\Finder\Finder;

it('holds no lesson file, because this repository is public', function (): void {
    $folders = array_map(fn (string $folder): string => dirname(__DIR__, 2).'/'.$folder, ['database', 'docs', 'public', 'resources', 'scripts', 'tests']);
    $read = 0;
    $lessons = [];

    foreach (Finder::create()->files()->in($folders)->exclude('build')->name('*.json') as $file) {
        $document = json_decode($file->getContents(), true);
        $read++;

        if (is_array($document) && isset($document['slides'], $document['sections'])) {
            $lessons[] = $file->getRelativePathname();
        }
    }

    expect($read)->toBeGreaterThan(50)->and($lessons)->toBe([]);
});
