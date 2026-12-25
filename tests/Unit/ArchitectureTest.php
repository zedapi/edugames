<?php

use App\Mail\Billing\PaymentFailedMail;
use App\Mail\Concerns\RetriesThroughMailOutage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;

// Token scan, not Pest arch(): arch() held ~800 MB here and broke the 1G single-process suite.

function architectureRoot(): string
{
    return dirname(__DIR__, 2);
}

/**
 * @return list<string>
 */
function architectureFiles(string $directory): array
{
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(architectureRoot().'/'.$directory, FilesystemIterator::SKIP_DOTS));

    foreach ($iterator as $file) {
        if ($file->isFile() && $file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }

    sort($files);

    return $files;
}

/**
 * @return array{references: list<string>, calls: list<string>}
 */
function architectureScan(string $path): array
{
    $tokens = token_get_all((string) file_get_contents($path));
    $references = [];
    $calls = [];
    $count = count($tokens);

    for ($i = 0; $i < $count; $i++) {
        $token = $tokens[$i];

        if (! is_array($token)) {
            continue;
        }

        if ($token[0] === T_EXIT) {
            $calls[] = strtolower($token[1]);

            continue;
        }

        if (in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
            $references[] = ltrim($token[1], '\\');
        }

        if (! in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
            continue;
        }

        $next = $i + 1;
        while ($next < $count && is_array($tokens[$next]) && $tokens[$next][0] === T_WHITESPACE) {
            $next++;
        }

        $previous = $i - 1;
        while ($previous >= 0 && is_array($tokens[$previous]) && $tokens[$previous][0] === T_WHITESPACE) {
            $previous--;
        }

        $method = $previous >= 0 && (
            (is_array($tokens[$previous]) && in_array($tokens[$previous][0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true))
        );

        if (($tokens[$next] ?? null) === '(' && ! $method) {
            $calls[] = strtolower(ltrim($token[1], '\\'));
        }
    }

    return ['references' => $references, 'calls' => $calls];
}

/**
 * @param  list<string>  $forbidden
 * @return list<string>
 */
function architectureViolations(string $directory, array $forbidden): array
{
    $violations = [];

    foreach (architectureFiles($directory) as $path) {
        foreach (architectureScan($path)['references'] as $reference) {
            foreach ($forbidden as $prefix) {
                if ($reference === $prefix || str_starts_with($reference, $prefix.'\\')) {
                    $violations[] = substr($path, strlen(architectureRoot()) + 1).' uses '.$reference;
                }
            }
        }
    }

    return array_values(array_unique($violations));
}

/**
 * @return list<class-string>
 */
function architectureClasses(string $directory, string $namespace, array $ignoring = []): array
{
    $classes = [];

    foreach (architectureFiles($directory) as $path) {
        $relative = substr($path, strlen(architectureRoot().'/'.$directory) + 1, -4);
        $class = $namespace.'\\'.str_replace('/', '\\', $relative);

        foreach ($ignoring as $prefix) {
            if (str_starts_with($class, $prefix.'\\')) {
                continue 2;
            }
        }

        $classes[] = $class;
    }

    return $classes;
}

it('ships no debug output in application code', function (): void {
    $debug = ['dd', 'dump', 'ddd', 'ray', 'var_dump', 'print_r', 'die', 'exit'];
    $found = [];

    foreach (architectureFiles('app') as $path) {
        foreach (array_intersect(architectureScan($path)['calls'], $debug) as $call) {
            $found[] = substr($path, strlen(architectureRoot()) + 1).' calls '.$call;
        }
    }

    expect($found)->toBe([]);
});

it('reads env() only from config files, so a cached config cannot be bypassed', function (): void {
    $found = [];

    foreach (architectureFiles('app') as $path) {
        if (in_array('env', architectureScan($path)['calls'], true)) {
            $found[] = substr($path, strlen(architectureRoot()) + 1);
        }
    }

    expect($found)->toBe([]);
});

it('keeps billing services off the HTTP and admin-panel layers', function (): void {
    expect(architectureViolations('app/Services/Billing', ['App\Http', 'App\Filament']))->toBe([]);
});

it('keeps services off controllers and the admin panel', function (): void {
    expect(architectureViolations('app/Services', ['App\Http\Controllers', 'App\Filament']))->toBe([]);
});

it('keeps the HTTP layer off the admin panel', function (): void {
    expect(architectureViolations('app/Http', ['App\Filament']))->toBe([]);
});

it('keeps support helpers off controllers and the admin panel', function (): void {
    expect(architectureViolations('app/Support', ['App\Http\Controllers', 'App\Filament']))->toBe([]);
});

it('queues every job, so none runs inline by accident', function (): void {
    $inline = array_filter(architectureClasses('app/Jobs', 'App\Jobs'), fn (string $class): bool => ! is_subclass_of($class, ShouldQueue::class));

    expect(array_values($inline))->toBe([]);
});

it('gives every queued mailable the retry schedule that outlasts a mail outage', function (): void {
    $queued = array_values(array_filter(
        architectureClasses('app/Mail', 'App\Mail', ['App\Mail\Concerns']),
        fn (string $class): bool => is_subclass_of($class, ShouldQueue::class),
    ));
    $without = array_filter($queued, fn (string $class): bool => ! in_array(RetriesThroughMailOutage::class, class_uses_recursive($class), true));

    expect($queued)->toContain(PaymentFailedMail::class)
        ->and(array_values($without))->toBe([]);
});

it('keeps models Eloquent models', function (): void {
    $other = array_filter(architectureClasses('app/Models', 'App\Models', ['App\Models\Concerns']), fn (string $class): bool => ! is_subclass_of($class, Model::class));

    expect(array_values($other))->toBe([]);
});

it('names every policy with the Policy suffix', function (): void {
    $unnamed = array_filter(architectureClasses('app/Policies', 'App\Policies', ['App\Policies\Concerns']), fn (string $class): bool => ! str_ends_with($class, 'Policy'));

    expect(array_values($unnamed))->toBe([]);
});

it('extends FormRequest from every form request', function (): void {
    $classes = architectureClasses('app/Http/Requests', 'App\Http\Requests', [
        'App\Http\Requests\Auth\Concerns',
        'App\Http\Requests\Games\Concerns',
        'App\Http\Requests\Organizations\Concerns',
    ]);
    $other = array_filter($classes, fn (string $class): bool => ! is_subclass_of($class, FormRequest::class));

    expect(array_values($other))->toBe([]);
});

it('keeps app/Enums to enums', function (): void {
    $other = array_filter(architectureClasses('app/Enums', 'App\Enums'), fn (string $class): bool => ! enum_exists($class));

    expect(array_values($other))->toBe([]);
});

it('registers no Filament export or import while the spreadsheet package is not installed', function (): void {
    $composer = json_decode((string) file_get_contents(architectureRoot().'/composer.json'), true, 512, JSON_THROW_ON_ERROR);
    $replaced = isset($composer['replace']['openspout/openspout']);
    $forbidden = [];

    foreach (['ExportAction', 'ExportBulkAction', 'Exports', 'ImportAction', 'Imports'] as $name) {
        $forbidden[] = 'Filament\Actions\\'.$name;
        $forbidden[] = 'Actions\\'.$name;
    }

    expect($replaced ? architectureViolations('app', $forbidden) : [])->toBe([]);
});
