<?php

use App\Models\User;
use Carbon\CarbonImmutable;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function heroFixtureMarkup(string $markup): string
{
    return (string) preg_replace(
        [
            '#http:(\\\\?/\\\\?/)'.preg_quote((string) parse_url(url('/'), PHP_URL_HOST), '#').'(:\d+)?#',
            '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}(?!(-\d+)?\.webp)/',
            '/(name="_token" value=")[^"]*(")/',
            '/\snonce="[^"]*"/',
            '/confirm-modal-[A-Za-z0-9]{6,}/',
            '#<script>\s*if \(\'serviceWorker\'.*?</script>#s',
            '/[ \t]+$/m',
            '/\n{2,}/',
        ],
        ['', '00000000-0000-0000-0000-000000000000', '${1}0${2}', '', 'confirm-modal-0000000000', '', '', "\n"],
        $markup
    );
}

it('keeps the hero fixture of the browser spec equal to the rendered page', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $this->seed(PlansSeeder::class);
    $this->swap(Vite::class, new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null)
        {
            return new HtmlString('<!--vite:'.implode(',', (array) $entrypoints).'-->');
        }
    });

    $page = fn (string $locale): string => (string) $this->get('/'.$locale)->assertOk()->getContent();
    $hero = fn (string $html): string => heroFixtureMarkup((string) Str::match('#<section\s[^>]*\sdata-home-hero.*?</section>#s', $html));

    $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00', 'Asia/Tashkent'));
    $heroes = ['de-season' => $hero($page('de')), 'uz-season' => $hero($page('uz'))];

    $this->travelTo(CarbonImmutable::parse('2027-01-20 12:00', 'Asia/Tashkent'));
    $german = $page('de');
    $heroes += ['de' => $hero($german), 'uz' => $hero($page('uz')), 'ru' => $hero($page('ru'))];
    $heroes['de-teacher'] = $hero((string) $this->actingAs(User::factory()->create())->get('/de')->assertOk()->getContent());

    preg_match_all('/<!--vite:([^>]*)-->/', $german, $markers);
    $body = '<body'.Str::after($german, '<body');
    $rendered = [
        'entries' => array_values(array_unique(explode(',', implode(',', $markers[1])))),
        'shell' => heroFixtureMarkup((string) preg_replace('#(<main id="main"[^>]*>).*(</main>)#s', '$1{{hero}}$2', $body)),
        'heroes' => $heroes,
    ];

    $path = base_path('tests/browser/support/home-hero.fixture.json');

    if (getenv('HOME_HERO_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($rendered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    expect(json_decode((string) file_get_contents($path), true))->toBe($rendered);
});
