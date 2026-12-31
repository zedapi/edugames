<?php

use App\Models\MediaAsset;
use App\Models\ReadingPassage;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Reading\ReadingPassageText;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    Vite::useHotFile(storage_path('framework/testing/no-vite-hot'));
});

function gamePlayPagePassage(User $owner): ReadingPassage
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

function gamePlayPagePicture(string $name): MediaAsset
{
    return MediaAsset::query()->create([
        'uuid' => (string) Str::uuid(),
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
        'disk' => 'local',
        'path' => 'games/'.$name.'.png',
        'mime_type' => 'image/png',
        'size' => 1024,
        'width' => 64,
        'height' => 64,
    ]);
}

function gamePlayPageDocument(string $html): string
{
    $origin = rtrim(url('/'), '/').'/';

    return str_replace([$origin, str_replace('/', '\/', $origin)], ['/', '\/'], $html);
}

function gamePlayPageClusters(DOMDocument $document): int
{
    $cluster = 'contains(concat(" ", normalize-space(@class), " "), " view-controls ")';

    return (new DOMXPath($document))->query('//*[@data-part="bar"] | //*['.$cluster.'][not(ancestor-or-self::*[@data-part="bar"])]')->length;
}

it('renders the online tug pages without a second set of view controls', function (): void {
    $owner = User::factory()->create(['name' => 'Harness Teacher']);
    $paths = [
        'games/online' => [null, 0],
        'games/online/new' => [$owner, 0],
        'games/online/123456' => [null, 1],
        'games/online/invite/harnessinvite' => [null, 1],
    ];

    foreach ($paths as $path => [$user, $clusters]) {
        $this->app['auth']->forgetGuards();
        $this->flushSession();

        if ($user !== null) {
            $this->actingAs($user);
        }

        $response = $this->get('/uz/'.$path);

        expect($response->status())->toBe(200, $path);

        $document = new DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML((string) $response->getContent());
        libxml_clear_errors();

        expect(gamePlayPageClusters($document))->toBe($clusters, $path);
    }
});

it('renders a grouping set page with picture cards', function (): void {
    $owner = User::factory()->create(['name' => 'Harness Teacher']);
    $directory = (string) getenv('GAME_PAGES_OUT');
    $locales = $directory === ''
        ? ['uz']
        : array_filter(array_map('trim', explode(',', (string) (getenv('GAME_PAGES_LOCALES') ?: 'uz,ru,de'))));

    foreach ($locales as $locale) {
        Cache::store((string) config('cache.limiter'))->flush();

        $set = GameSetFactory::create($owner, GameContentService::GAME_GROUPING, [
            'language' => $locale,
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
        ]);
        $cards = $set->items->where('type', GameContentService::ITEM_GROUPING_ELEMENT)->sortBy('sort_order')->values();

        foreach (['mushuk', ''] as $index => $alt) {
            $cards[$index]->forceFill([
                'media_id' => gamePlayPagePicture('card-'.$locale.'-'.$index)->getKey(),
                'prompt' => '',
                'answer_payload' => [...$cards[$index]->answer_payload, 'content_type' => 'image', 'caption' => '', 'alt' => $alt],
            ])->save();
        }

        $html = (string) $this->actingAs($owner)->get('/'.$locale.'/games/'.$set->uuid)->assertOk()->getContent();

        expect($html)->toContain('alt="mushuk"');

        if ($directory !== '') {
            expect(file_put_contents($directory.'/set-grouping.'.$locale.'.html', gamePlayPageDocument($html)))->toBeGreaterThan(0);
        }
    }
});

it('renders the question set pages with their answer options', function (): void {
    $owner = User::factory()->create(['name' => 'Harness Teacher']);
    $directory = (string) getenv('GAME_PAGES_OUT');
    $locales = $directory === ''
        ? ['uz']
        : array_filter(array_map('trim', explode(',', (string) (getenv('GAME_PAGES_LOCALES') ?: 'uz,ru,de'))));
    $long = 'Donaudampfschifffahrtsgesellschaftskapitänsmütze va juda uzun javob varianti, yana bir nechta so\'z bilan';

    foreach ($locales as $locale) {
        Cache::store((string) config('cache.limiter'))->flush();

        foreach (['set-tug' => GameContentService::GAME_TUG_OF_WAR, 'set-true-false' => GameContentService::GAME_TRUE_FALSE] as $page => $game) {
            $set = GameSetFactory::create($owner, $game, [
                'language' => $locale,
                'visibility' => GameContentService::VISIBILITY_PUBLIC,
            ]);

            if ($page === 'set-tug') {
                $option = $set->items->sortBy('sort_order')->first()->options->sortBy('sort_order')->first();
                $option->forceFill(['text' => $long, 'media_id' => gamePlayPagePicture('option-'.$locale)->getKey()])->save();
            } else {
                $set->items->sortBy('sort_order')->last()->options()->delete();
            }

            $html = (string) $this->actingAs($owner)->get('/'.$locale.'/games/'.$set->uuid)->assertOk()->getContent();

            expect($html)->toContain('role="list"');

            if ($directory !== '') {
                expect(file_put_contents($directory.'/'.$page.'.'.$locale.'.html', gamePlayPageDocument($html)))->toBeGreaterThan(0);
            }
        }
    }
});

it('renders every game play page', function (): void {
    $owner = User::factory()->create(['name' => 'Harness Teacher']);
    $directory = (string) getenv('GAME_PAGES_OUT');
    $locales = $directory === ''
        ? ['uz']
        : array_filter(array_map('trim', explode(',', (string) (getenv('GAME_PAGES_LOCALES') ?: 'uz,ru,de'))));

    $passage = gamePlayPagePassage($owner)->public_id;

    foreach ($locales as $locale) {
        Cache::store((string) config('cache.limiter'))->flush();

        $set = static fn (string $game): string => GameSetFactory::create($owner, $game, [
            'language' => $locale,
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
        ])->uuid;

        $pages = [
            'true-false' => ['games/true-false/'.$set(GameContentService::GAME_TRUE_FALSE), 1],
            'jeopardy' => ['games/jeopardy/'.$set(GameContentService::GAME_JEOPARDY), 1],
            'match-pairs' => ['games/match-pairs/'.$set(GameContentService::GAME_MATCH_PAIRS), 1],
            'grouping' => ['games/grouping/'.$set(GameContentService::GAME_GROUPING), 1],
            'odd-one-out' => ['games/odd-one-out/'.$set(GameContentService::GAME_ODD_ONE_OUT), 1],
            'tickets' => ['games/tickets/'.$set(GameContentService::GAME_TICKETS), 1],
            'tug-of-war' => ['games/tug-of-war/'.$set(GameContentService::GAME_TUG_OF_WAR), 1],
            'baraban' => ['games/baraban/'.$set(GameContentService::GAME_BARABAN), 1],
            'colors' => ['games/colors', 1],
            'memory' => ['games/memory', 1],
            'flags' => ['games/flags', 1],
            'mental-arithmetic' => ['games/mental-arithmetic', 1],
            'speed-reading' => ['games/speed-reading/'.$passage, 0],
            'online' => ['games/online/watch', 1],
            'online-quiz' => ['games/online-quiz/live?room=123456', 1],
        ];

        foreach ($pages as $game => [$path, $clusters]) {
            $this->app['auth']->forgetGuards();
            $this->flushSession();

            $response = $this->get('/'.$locale.'/'.$path);

            expect($response->status())->toBe(200, $game.' '.$locale);

            $html = (string) $response->getContent();
            $document = new DOMDocument;
            libxml_use_internal_errors(true);
            $document->loadHTML($html);
            libxml_clear_errors();

            expect(gamePlayPageClusters($document))->toBe($clusters, $game.' '.$locale);

            if ($directory !== '') {
                expect(file_put_contents($directory.'/'.$game.'.'.$locale.'.html', gamePlayPageDocument($html)))->toBeGreaterThan(0);
            }
        }
    }
});
