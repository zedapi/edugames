<?php

use App\Models\ReadingPassage;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Reading\ReadingPassageText;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

function playTopbarMarkingVite(): Vite
{
    return new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null)
        {
            return new HtmlString('<!--vite:'.implode(',', (array) $entrypoints).'-->');
        }
    };
}

function playTopbarPageFixture(string $html): array
{
    preg_match_all('/<!--vite:([^>]*)-->/', $html, $markers);
    $entries = array_merge(...array_map(static fn (string $list): array => explode(',', $list), $markers[1]));
    $html = str_replace(rtrim(url('/'), '/').'/', '/', $html);
    $html = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', '00000000-0000-0000-0000-000000000000', $html);

    $start = strpos($html, '<header class="game-play-topbar');
    expect($start)->not->toBeFalse();
    $header = substr($html, $start, strpos($html, '</header>', $start) + strlen('</header>') - $start);

    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML($html);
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

    $node = (new DOMXPath($document))->query('//header[contains(concat(" ", @class, " "), " game-play-topbar ")]')->item(0);
    $ancestors = [];

    for ($parent = $node->parentNode; $parent instanceof DOMElement && ! in_array($parent->nodeName, ['body', 'html'], true); $parent = $parent->parentNode) {
        array_unshift($ancestors, ['tag' => $parent->nodeName, 'attributes' => $kept($parent)]);
    }

    $headings = [];

    foreach ($document->getElementsByTagName('h1') as $heading) {
        if (! $node->contains($heading)) {
            $headings[] = trim(preg_replace('/\s+/', ' ', $document->saveHTML($heading)));
        }
    }

    preg_match('/<meta name="viewport" content="([^"]*)"/', $html, $viewport);

    return [
        'viewport' => $viewport[1],
        'entries' => array_values(array_unique($entries)),
        'html' => $kept($document->documentElement),
        'body' => $kept($document->getElementsByTagName('body')->item(0)),
        'ancestors' => $ancestors,
        'headings' => $headings,
        'header' => trim(preg_replace('/\s+/', ' ', $header)),
    ];
}

function playTopbarReadingPassage(User $owner): ReadingPassage
{
    $body = "Bir kuni kichkina quyon ormonga chiqdi va do'stlarini qidirdi.";

    return ReadingPassage::query()->create([
        'public_id' => (string) Str::uuid(),
        'user_id' => $owner->getKey(),
        'title' => 'Harness passage',
        'language' => 'uz',
        'body' => $body,
        'word_count' => ReadingPassageText::wordCount($body),
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ]);
}

it('keeps the fullscreen play page fixtures equal to the rendered pages', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $owner = User::factory()->create(['name' => 'Harness Teacher']);
    $pages = [
        'grouping' => ['/uz/games/grouping/%s', GameContentService::GAME_GROUPING],
        'tickets' => ['/uz/games/tickets/%s', GameContentService::GAME_TICKETS],
        'odd-one-out' => ['/uz/games/odd-one-out/%s', GameContentService::GAME_ODD_ONE_OUT],
        'mental-arithmetic' => ['/uz/games/mental-arithmetic', null],
        'colors' => ['/uz/games/colors', null],
        'memory' => ['/uz/games/memory', null],
        'flags' => ['/uz/games/flags', null],
        // O-397: the bare host page returns a signed-in host to the question sets,
        // so the fixture renders the page a host in a room actually sees.
        'online-quiz' => ['/uz/games/online-quiz/live?room=123456', null],
        'speed-reading' => ['/uz/games/speed-reading/%s', 'speed-reading'],
    ];
    $rendered = [];

    foreach ($pages as $name => [$path, $game]) {
        $this->swap(Vite::class, playTopbarMarkingVite());
        $url = match (true) {
            $game === null => $path,
            $game === 'speed-reading' => sprintf($path, playTopbarReadingPassage($owner)->public_id),
            default => sprintf($path, GameSetFactory::create($owner, $game)->uuid),
        };
        $request = in_array($name, ['mental-arithmetic', 'colors', 'memory', 'flags'], true) ? $this : $this->actingAs($owner);
        $rendered[$name] = playTopbarPageFixture($request->get($url)->assertOk()->getContent());
    }

    $path = base_path('tests/browser/support/play-topbar-pages.fixture.json');

    if (getenv('PLAY_TOPBAR_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($rendered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    expect(json_decode((string) file_get_contents($path), true))->toBe($rendered);
});
