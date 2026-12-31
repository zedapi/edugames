<?php

use App\Http\Controllers\GamePlayController;

/**
 * Listing, direct play and payload generation answer to one rule. A new play action that forgets
 * the gate is offered nowhere yet answers on its own address, which is how a set reached a game it
 * cannot be played as.
 */
$source = fn (): string => file_get_contents((new ReflectionClass(GamePlayController::class))->getFileName());

$actions = function (string $source): array {
    $found = [];

    foreach (preg_split('/\n    public function /', $source) as $index => $part) {
        if ($index === 0) {
            continue;
        }

        $name = strstr($part, '(', true);
        $signature = strstr($part, '{', true);
        $body = strstr($part, "\n    }", true) ?: $part;

        if (! str_contains((string) $signature, 'ContentSet $contentSet')) {
            continue;
        }

        $found[(string) $name] = str_contains($body, 'authorizePlay(');
    }

    return $found;
};

it('sends every play action through the projection gate', function () use ($source, $actions): void {
    $gated = $actions($source());

    expect($gated)->not->toBeEmpty();

    $ungated = array_keys(array_filter($gated, fn (bool $has): bool => ! $has));

    // `show` is the set page, which lists what the set may be played as; the other two write the
    // set and carry the authoring check instead.
    expect($ungated)->toEqualCanonicalizing(['show', 'updateVisibility', 'updateJeopardyCategory']);
});

it('builds a projected payload only behind that gate', function (): void {
    $callers = [];

    foreach (['app', 'resources/views'] as $tree) {
        $directory = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($tree)));

        foreach ($directory as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            if (str_contains((string) file_get_contents($file->getPathname()), 'payloadFor(')) {
                $callers[] = str_replace(base_path().'/', '', $file->getPathname());
            }
        }
    }

    expect($callers)->toEqualCanonicalizing([
        'app/Services/Games/GameProjectionService.php',
        'app/Http/Controllers/GamePlayController.php',
    ]);
});
