<?php

use App\Models\User;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

function generatorPageMarkingVite(): Vite
{
    return new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null)
        {
            return new HtmlString('<!--vite:'.implode(',', (array) $entrypoints).'-->');
        }
    };
}

/**
 * The generator component's own `<section>`, taken as raw markup: Alpine's `@click`, `:class`
 * and `x-text` attributes do not survive a DOM round trip, and they are what the spec drives.
 */
function generatorPageSection(string $html, string $component): string
{
    $anchor = strpos($html, 'x-data="'.$component.'(');
    expect($anchor)->not->toBeFalse();

    $start = strrpos(substr($html, 0, $anchor), '<section');
    $depth = 0;
    $offset = $start;

    preg_match_all('/<\/?section\b/', $html, $tags, PREG_OFFSET_CAPTURE, $start);

    foreach ($tags[0] as [$tag, $position]) {
        $depth += $tag === '<section' ? 1 : -1;
        $offset = $position;

        if ($depth === 0) {
            break;
        }
    }

    expect($depth)->toBe(0);

    return substr($html, $start, strpos($html, '>', $offset) + 1 - $start);
}

/**
 * The layout's toast container, taken the same way: the outcome toast carries a link and a
 * `duration` only this renderer reads, so the spec must drive the shipped markup, not a stub.
 */
function generatorPageToastContainer(string $html): string
{
    $anchor = strpos($html, 'x-show="$store.toasts && $store.toasts.items.length > 0"');
    expect($anchor)->not->toBeFalse();

    $start = strrpos(substr($html, 0, $anchor), '<div');
    $depth = 0;
    $offset = $start;

    preg_match_all('/<\/?div\b/', $html, $tags, PREG_OFFSET_CAPTURE, $start);

    foreach ($tags[0] as [$tag, $position]) {
        $depth += $tag === '<div' ? 1 : -1;
        $offset = $position;

        if ($depth === 0) {
            break;
        }
    }

    expect($depth)->toBe(0);

    return substr($html, $start, strpos($html, '>', $offset) + 1 - $start);
}

function generatorPageFixture(string $html, string $component): array
{
    preg_match_all('/<!--vite:([^>]*)-->/', $html, $markers);
    $entries = array_merge(...array_map(static fn (string $list): array => explode(',', $list), $markers[1]));

    // Both the plain and the JSON-escaped form: the component's route table is rendered
    // through `@js()`, and an absolute origin there would make the harness post cross-site.
    $origin = rtrim(url('/'), '/').'/';
    $html = str_replace([$origin, str_replace('/', '\\/', $origin)], ['/', '\\/'], $html);
    $html = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', '00000000-0000-0000-0000-000000000000', $html);

    // The CSRF token and the Reverb credentials are per-request values the harness supplies
    // itself, so the fixture must not carry them.
    $html = preg_replace('/(<meta name="csrf-token" content=")[^"]*(")/', '${1}harness-token${2}', $html);
    $html = preg_replace('/(<meta name="reverb-(?:key|host|port|scheme|path)" content=")[^"]*(")/', '${1}${2}', $html);

    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();

    $kept = static function (DOMElement $node): array {
        $attributes = [];

        foreach ($node->attributes as $attribute) {
            if (in_array($attribute->name, ['class', 'id', 'lang', 'dir'], true) || str_starts_with($attribute->name, 'data-')) {
                $attributes[$attribute->name] = $attribute->value;
            }
        }

        return $attributes;
    };

    $node = (new DOMXPath($document))->query('//section[starts-with(@x-data, "'.$component.'(")]')->item(0);
    $ancestors = [];

    for ($parent = $node->parentNode; $parent instanceof DOMElement && ! in_array($parent->nodeName, ['body', 'html'], true); $parent = $parent->parentNode) {
        array_unshift($ancestors, ['tag' => $parent->nodeName, 'attributes' => $kept($parent)]);
    }

    preg_match('/<meta name="viewport" content="([^"]*)"/', $html, $viewport);

    return [
        'viewport' => $viewport[1],
        'entries' => array_values(array_unique($entries)),
        'html' => $kept($document->documentElement),
        'body' => $kept($document->getElementsByTagName('body')->item(0)),
        'ancestors' => $ancestors,
        'section' => generatorPageSection($html, $component),
        'toasts' => generatorPageToastContainer($html),
    ];
}

it('keeps the AI generator page fixtures equal to the rendered pages', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $teacher = User::factory()->create(['name' => 'Harness Teacher']);
    $pages = [
        'crossword' => ['/uz/materials/crossword/create', 'crosswordMaterial'],
        'topic' => ['/uz/materials/topic/create', 'topicMaterial'],
    ];
    $rendered = [];

    foreach ($pages as $name => [$path, $component]) {
        $this->swap(Vite::class, generatorPageMarkingVite());
        $rendered[$name] = generatorPageFixture(
            $this->actingAs($teacher)->get($path)->assertOk()->getContent(),
            $component,
        );
    }

    $path = base_path('tests/browser/support/ai-material-generator-pages.fixture.json');

    if (getenv('AI_MATERIAL_PAGES_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($rendered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    expect(json_decode((string) file_get_contents($path), true))->toBe($rendered);
});
