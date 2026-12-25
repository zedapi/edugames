<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;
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

it('puts the answers and the name form of a ranked set inside the scrolling part of the result window', function (): void {
    $owner = User::factory()->create();
    $directory = (string) getenv('GAME_PAGES_OUT');
    $locales = $directory === ''
        ? ['uz']
        : array_filter(array_map('trim', explode(',', (string) (getenv('GAME_PAGES_LOCALES') ?: 'uz,ru,de'))));

    foreach ($locales as $locale) {
        Cache::store((string) config('cache.limiter'))->flush();

        $set = GameSetFactory::create($owner, GameContentService::GAME_ODD_ONE_OUT, [
            'language' => $locale,
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
        ]);
        $set->forceFill(['config' => [...(array) $set->config, 'official_source' => 'harness', 'official_level' => 'easy']])->save();

        $this->app['auth']->forgetGuards();
        $this->flushSession();

        $html = (string) $this->get('/'.$locale.'/games/odd-one-out/'.$set->uuid)->assertOk()->getContent();
        $document = new DOMDocument;
        libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        $xpath = new DOMXPath($document);

        foreach (['data-review-list', 'data-review-empty', 'data-rank-form', 'data-rank-status', 'data-rank-board', 'data-rank-best'] as $hook) {
            expect($xpath->query('//*[@id="resultLayer"]//*[@data-result-detail]//*[@'.$hook.']')->length)->toBe(1, $hook.' '.$locale);
        }

        if ($directory !== '') {
            $origin = rtrim(url('/'), '/').'/';
            $page = str_replace([$origin, str_replace('/', '\/', $origin)], ['/', '\/'], $html);

            expect(file_put_contents($directory.'/odd-one-out-ranked.'.$locale.'.html', $page))->toBeGreaterThan(0);
        }
    }
});
