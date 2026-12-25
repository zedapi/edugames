<?php

require_once __DIR__.'/Support.php';

use App\Services\Analytics\DailyAnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Vite;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    chessEnable();
    $analytics = Mockery::mock(DailyAnalyticsService::class);
    $analytics->shouldReceive('recordGamePlay')->byDefault();
    app()->instance(DailyAnalyticsService::class, $analytics);
    Vite::useHotFile(storage_path('framework/testing/no-vite-hot'));
});

it('puts one shared result window beside the sealed board of both chess games', function (): void {
    $malika = chessUser(11, 'malika.sh');
    chessUser(12, 'jasur_07');
    chessStore(chessContract()['result_request']);

    $directory = (string) getenv('GAME_PAGES_OUT');
    $locales = $directory === ''
        ? ['uz']
        : array_filter(array_map('trim', explode(',', (string) (getenv('GAME_PAGES_LOCALES') ?: 'uz,ru,de'))));

    $pages = [
        'chess-bot' => ['bot?level=1', ['data-chess-new', 'data-chess-review', 'data-chess-level', 'data-result-copy', 'data-result-close']],
        'chess-game' => ['game/11111111-2222-4333-8444-555555555555', ['data-chess-next', 'data-chess-rematch', 'data-chess-decline', 'data-chess-review', 'data-chess-report', 'data-chess-block', 'data-chess-send', 'data-chess-back', 'data-result-close']],
        'chess-stored' => ['game/'.chessContract()['result_request']['id'], ['data-chess-next']],
    ];

    foreach ($locales as $locale) {
        foreach ($pages as $name => [$path, $hooks]) {
            $html = (string) $this->actingAs($malika)->get('/'.$locale.'/games/chess/'.$path)->assertOk()->getContent();
            $document = new DOMDocument;
            libxml_use_internal_errors(true);
            $document->loadHTML($html);
            libxml_clear_errors();
            $xpath = new DOMXPath($document);

            expect($xpath->query('//*[@id="chessResult"][@role="dialog"][@hidden]')->length)->toBe(1, $name.' '.$locale)
                ->and($xpath->query('//*[@data-chess-page][@data-guest-gate-seal]')->length)->toBe(1, $name.' '.$locale)
                ->and($xpath->query('//*[@id="chessResult"]//*[@data-result-main]')->length)->toBe(1, $name.' '.$locale);

            foreach ($hooks as $hook) {
                expect($xpath->query('//*[@id="chessResult"]//*[@'.$hook.']')->length)->toBe(1, $hook.' '.$locale);
            }

            if ($name === 'chess-game') {
                $reasons = [];

                foreach ($xpath->query('//*[@id="chessResult"]//input[@name="chess-report"]/@value') as $value) {
                    $reasons[] = $value->nodeValue;
                }

                expect($reasons)->toBe(chessContract()['report_reasons']);
            }

            if ($directory !== '') {
                $origin = rtrim(url('/'), '/').'/';
                $page = str_replace([$origin, str_replace('/', '\/', $origin)], ['/', '\/'], $html);

                expect(file_put_contents($directory.'/'.$name.'.'.$locale.'.html', $page))->toBeGreaterThan(0);
            }
        }
    }
});
