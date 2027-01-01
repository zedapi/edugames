<?php

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Carbon\CarbonImmutable;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Livewire\Livewire;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    Livewire::flushState();
});

function hubHeaderMarkingVite(): Vite
{
    return new class extends Vite
    {
        public function __invoke($entrypoints, $buildDirectory = null)
        {
            return new HtmlString('<!--vite:'.implode(',', (array) $entrypoints).'-->');
        }
    };
}

function hubHeaderFixture(string $html): array
{
    preg_match_all('/<!--vite:([^>]*)-->/', $html, $markers);
    $entries = array_merge(...array_map(static fn (string $list): array => explode(',', $list), $markers[1]));

    $html = str_replace(rtrim(url('/'), '/').'/', '/', $html);
    $html = preg_replace('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/', '00000000-0000-0000-0000-000000000000', $html);
    $html = preg_replace('/(<meta name="csrf-token" content=")[^"]*/', '$1harness-csrf-token', $html);
    $html = preg_replace('/(name="_token" value=")[^"]*/', '$1harness-csrf-token', $html);
    $html = preg_replace('/confirm-modal-[A-Za-z0-9]{10}/', 'confirm-modal-harness', $html);
    $html = preg_replace('/(drafts\?issued=)[0-9]+/', '${1}0', $html);
    $html = preg_replace('/nonce="[^"]*"/', 'nonce="harness-nonce"', $html);
    // The card prints the set's creation date, which is today's date on every
    // run, so the fixture is only stable once it is pinned.
    $html = preg_replace('/\b\d{2}\.\d{2}\.\d{4}\b/', '01.01.2026', $html);
    // The notification dropdown prints whether browser push is configured and its
    // VAPID public key: CI has both and a developer machine does not, so the
    // fixture is only stable once they are pinned.
    $html = preg_replace('/(\\\\u0022serverEnabled\\\\u0022:)(?:true|false)/', '${1}false', $html);
    $html = preg_replace('/(\\\\u0022publicKey\\\\u0022:)(?:null|\\\\u0022[A-Za-z0-9_\\-]*\\\\u0022)/', '${1}null', $html);

    return [
        'entries' => array_values(array_unique($entries)),
        'html' => $html,
    ];
}

it('keeps the game hub fixture equal to the rendered hub', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $owner = User::factory()->create(['name' => 'Harness Teacher', 'email' => 'harness.teacher@example.test']);

    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, [
        'title' => 'Birinchi to\'plam',
        'description' => 'Bu to\'plam o\'quvchilar bilan darsda ishlash uchun tayyorlangan savollardan tuzilgan.',
    ]);
    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'items_count' => 10,
    ])->saveQuietly();

    Cache::flush();

    $this->swap(Vite::class, hubHeaderMarkingVite());

    $rendered = hubHeaderFixture(
        $this->actingAs($owner)->get('/uz/games/tug-of-war')->assertOk()->getContent()
    );

    $path = base_path('tests/browser/support/game-hub-page.fixture.json');

    if (getenv('GAME_HUB_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($rendered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    expect(json_decode((string) file_get_contents($path), true))->toBe($rendered);
});

it('keeps the builder page fixture equal to the rendered builder', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $owner = User::factory()->create(['name' => 'Harness Teacher', 'email' => 'harness.teacher@example.test']);

    $this->swap(Vite::class, hubHeaderMarkingVite());

    $rendered = hubHeaderFixture(
        $this->actingAs($owner)->get('/uz/games/create?game=tug-of-war')->assertOk()->getContent()
    );

    $path = base_path(getenv('GAME_BUILDER_FIXTURE_PATH') ?: 'tests/browser/support/game-builder-page.fixture.json');

    if (getenv('GAME_HUB_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($rendered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    expect(json_decode((string) file_get_contents($path), true))->toBe($rendered);
});

it('keeps the set page fixture equal to the rendered set page', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $this->travelTo(CarbonImmutable::parse('2026-12-27 12:00:00'));

    $owner = User::factory()->create(['name' => 'Harness Teacher', 'email' => 'harness.teacher@example.test']);
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, ['title' => 'Birinchi to\'plam']);

    $this->swap(Vite::class, hubHeaderMarkingVite());

    $rendered = hubHeaderFixture(
        $this->actingAs($owner)->get('/uz/games/'.$set->uuid)->assertOk()->getContent()
    );

    $path = base_path('tests/browser/support/game-set-page.fixture.json');

    if (getenv('GAME_HUB_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($rendered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    expect(json_decode((string) file_get_contents($path), true))->toBe($rendered);
});

function hubFiltersHeader(string $html): string
{
    $start = (int) strpos($html, '<div class="dashboard-surface-header block">');
    $end = (int) strpos($html, '</script>', (int) strpos($html, "querySelector('[data-hub-filters-toggle]')", $start));

    return substr($html, $start, $end + 9 - $start);
}

it('keeps the filter fixture equal to the rendered head of the hub', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $owner = User::factory()->create(['name' => 'Harness Teacher', 'email' => 'harness.teacher@example.test']);
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->saveQuietly();
    Cache::flush();
    $this->swap(Vite::class, hubHeaderMarkingVite());

    $grade = (int) EducationGrade::query()->where('number', 10)->value('id');
    $subject = (int) EducationSubject::query()->where('slug', 'informatika')->value('id');
    $states = ['none' => '', 'one' => '?grade='.$grade, 'two' => '?grade='.$grade.'&language=uz', 'all' => '?grade='.$grade.'&subject='.$subject.'&language=uz'];
    $rendered = [];

    foreach (['uz', 'de'] as $locale) {
        foreach ($states as $state => $query) {
            $rendered[$locale][$state] = hubFiltersHeader(hubHeaderFixture(
                $this->actingAs($owner)->get('/'.$locale.'/games/tug-of-war'.$query)->assertOk()->getContent()
            )['html']);
        }
    }

    $path = base_path('tests/browser/support/hub-filters.fixture.json');

    if (getenv('GAME_HUB_FIXTURE_WRITE') === '1') {
        file_put_contents($path, json_encode($rendered, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)."\n");
    }

    expect(json_decode((string) file_get_contents($path), true))->toBe($rendered)
        ->and((string) file_get_contents(base_path('tests/browser/support/game-hub-page.fixture.json')))
        ->toContain(trim((string) json_encode($rendered['uz']['none'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), '"'));
});
