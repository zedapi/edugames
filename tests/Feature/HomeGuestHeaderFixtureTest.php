<?php

use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\HtmlString;

/*
 * The guest header carries the sign-in label, which is the widest string in the row and the
 * one that squeezed the burger, mark and search icon at 360px in Spanish. The browser spec
 * measures that geometry, so this case keeps the markup it measures equal to the render.
 */
uses(RefreshDatabase::class);

function guestHeaderMarkingVite(): Vite
{
    return new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null)
        {
            return new HtmlString('<!--vite:'.implode(',', (array) $entrypoints).'-->');
        }
    };
}

it('keeps the guest header fixture equal to the rendered header', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $this->seed(PlansSeeder::class);
    $this->swap(Vite::class, guestHeaderMarkingVite());

    $entries = [];
    $headers = [];

    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        $html = $this->get('/'.$locale)->assertOk()->getContent();

        preg_match_all('/<!--vite:([^>]*)-->/', $html, $markers);
        foreach ($markers[1] as $list) {
            $entries = array_merge($entries, explode(',', $list));
        }

        expect(preg_match('#<header\b.*?</header>#s', $html, $header))->toBe(1);

        $markup = str_replace(rtrim(url('/'), '/').'/', '/', $header[0]);
        $markup = (string) preg_replace(
            '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/',
            '00000000-0000-0000-0000-000000000000',
            $markup
        );

        $headers[$locale] = $markup;
    }

    $rendered = ['entries' => array_values(array_unique($entries)), 'headers' => $headers];

    $path = base_path('tests/browser/support/home-guest-header.fixture.json');

    if (getenv('HOME_GUEST_HEADER_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($rendered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    expect(json_decode((string) file_get_contents($path), true))->toBe($rendered);
});
