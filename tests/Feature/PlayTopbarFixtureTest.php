<?php

use Illuminate\Support\Facades\Blade;

function playTopbarSkeleton(string $html, array $replace): string
{
    $html = str_replace(rtrim(url('/'), '/').'/', '/', $html);

    foreach ($replace as $search => $placeholder) {
        $position = strpos($html, $search);
        expect($position)->not->toBeFalse();
        $html = substr_replace($html, $placeholder, $position, strlen($search));
    }

    return trim(preg_replace('/>\s+</', '><', preg_replace('/\s+/', ' ', $html)));
}

it('keeps the browser harness fixture equal to the rendered play top bar', function (): void {
    $icon = trim(Blade::render('<x-menu.icon name="check" aria-hidden="true" />'));

    $rendered = [
        'bar' => playTopbarSkeleton(
            Blade::render('<x-games.play-topbar id="__ID__" brand-href="__HREF__" heading="__HEADING__"><x-slot:start>__START__</x-slot:start><x-slot:end>__END__</x-slot:end></x-games.play-topbar>'),
            ['class="game-play-topbar" id="__ID__"' => 'class="__CLASS__"__ATTRS__'],
        ),
        'barWithoutLink' => playTopbarSkeleton(
            Blade::render('<x-games.play-topbar id="__ID__" heading="__HEADING__"><x-slot:start>__START__</x-slot:start><x-slot:end>__END__</x-slot:end></x-games.play-topbar>'),
            ['class="game-play-topbar" id="__ID__"' => 'class="__CLASS__"__ATTRS__'],
        ),
        'pill' => playTopbarSkeleton(
            Blade::render('<x-games.play-topbar-pill id="__ID__" icon="check" label="__LABEL__">__SLOT__</x-games.play-topbar-pill>'),
            ['class="game-play-topbar__pill" id="__ID__"' => 'class="__CLASS__"__ATTRS__', $icon => '__ICON__'],
        ),
    ];

    $path = base_path('tests/browser/support/play-topbar.fixture.json');

    if (getenv('PLAY_TOPBAR_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($rendered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n");
    }

    expect(json_decode((string) file_get_contents($path), true))->toBe($rendered);
});
