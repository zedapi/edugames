<?php

/**
 * Regenerate with TUG_OF_WAR_PICKER_FIXTURE_WRITE=1.
 */
it('keeps the tug of war picker fixture equal to the rendered partials', function (): void {
    app()->setLocale('uz');

    $render = static fn (string $view, array $data = []): string => str_replace(
        [rtrim(url('/'), '/').'/', str_replace('/', '\\/', rtrim(url('/'), '/')).'\\/'],
        ['/', '\\/'],
        view($view, $data + ['cspNonce' => 'harness'])->render(),
    );

    $fixture = [
        'head' => $render('partials.game-background'),
        'picker' => $render('partials.game-background-picker', ['direction' => 'up', 'inline' => true]),
    ];

    $path = base_path('tests/browser/support/tug-background-picker.fixture.json');

    if (getenv('TUG_OF_WAR_PICKER_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    $stored = json_decode((string) file_get_contents($path), true);

    expect((string) ($stored['head'] ?? ''))->toBe($fixture['head'])
        ->and((string) ($stored['picker'] ?? ''))->toBe($fixture['picker'])
        ->and($fixture['picker'])->toContain('game-bg-picker--inline')
        ->toContain('data-game-bg-value="meadow"')
        ->toContain('data-game-bg-value="mix"', 'role="tablist"', 'data-settings-back', 'data-game-bg-motion-switch')
        ->not->toContain('data-game-bg-value="sky"')
        ->not->toMatch('/-(wide|tall)\./');
});
