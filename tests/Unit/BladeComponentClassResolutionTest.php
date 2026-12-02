<?php

use Illuminate\Support\Str;
use Illuminate\View\Compilers\ComponentTagCompiler;

/**
 * Blade turns `<x-header.notification-dropdown />` into a StudlyCase class name and Composer
 * turns that name into a path, so a directory or namespace segment saved in lower case is
 * found on Windows and missed on Linux. Blade then renders the anonymous view instead and
 * every variable the class passed to it is undefined.
 */
function bladeComponentResolutionOffenders(): array
{
    $root = dirname(__DIR__, 2).'/app/View/Components';

    if (! is_dir($root)) {
        return [];
    }

    $compiler = new ComponentTagCompiler;
    $offenders = [];
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)
    );

    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        $segments = explode('/', substr($relative, 0, -strlen('.php')));
        $tag = implode('.', array_map(fn (string $segment): string => Str::kebab($segment), $segments));
        $resolved = 'App\\View\\Components\\'.$compiler->formatClassName($tag);

        $source = (string) file_get_contents($file->getPathname());
        preg_match('/^namespace\s+([^;]+);/m', $source, $namespace);
        preg_match('/^(?:final\s+|abstract\s+)?class\s+(\w+)/m', $source, $class);

        if ($namespace === [] || $class === []) {
            continue;
        }

        $declared = trim($namespace[1]).'\\'.$class[1];

        if ($declared !== $resolved) {
            $offenders[] = sprintf('%s declares %s, but <x-%s /> resolves to %s', $relative, $declared, $tag, $resolved);

            continue;
        }

        $psr4 = str_replace('\\', '/', substr($declared, strlen('App\\View\\Components\\'))).'.php';

        if ($psr4 !== $relative) {
            $offenders[] = sprintf('%s declares %s, which Composer loads from %s', $relative, $declared, $psr4);
        }
    }

    sort($offenders);

    return $offenders;
}

it('names every view component exactly as Blade and Composer resolve it', function (): void {
    expect(bladeComponentResolutionOffenders())->toBe([]);
});
