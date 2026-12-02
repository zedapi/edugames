<?php

/**
 * A UTF-8 BOM before `<?php` is echoed the moment the file is required, which
 * sends 3 bytes ahead of any header and corrupts redirects, cookies and JSON.
 * Lang files are the usual carrier because editors save them from Windows.
 */
function sourceFilesWithByteOrderMark(string $relativeRoot, string $extension): array
{
    $root = dirname(__DIR__, 2).'/'.$relativeRoot;

    if (! is_dir($root)) {
        return [];
    }

    $offenders = [];
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== $extension) {
            continue;
        }

        $handle = fopen($file->getPathname(), 'rb');
        $head = fread($handle, 3);
        fclose($handle);

        if ($head === "\xEF\xBB\xBF") {
            $offenders[] = str_replace(dirname(__DIR__, 2).DIRECTORY_SEPARATOR, '', $file->getPathname());
        }
    }

    sort($offenders);

    return $offenders;
}

it('ships no PHP source file with a UTF-8 BOM', function (string $root): void {
    expect(sourceFilesWithByteOrderMark($root, 'php'))->toBe([]);
})->with(['app', 'config', 'database', 'lang', 'routes', 'tests']);

it('ships no front-end source file with a UTF-8 BOM', function (): void {
    expect(sourceFilesWithByteOrderMark('resources', 'js'))->toBe([]);
});
