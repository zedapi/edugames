<?php

use App\Support\Localization;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('ships every enabled locale dictionary to the tug of war play page', function (): void {
    $html = $this->get('/uz/games/tug-of-war/biology')
        ->assertOk()
        ->getContent();

    expect($html)->toContain('window.__TUG_I18N__');

    preg_match('/window\.__TUG_I18N__ = (\{.*?\});/s', $html, $matches);

    expect($matches)->toHaveKey(1);

    $shipped = json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);

    expect(array_keys($shipped))
        ->toEqualCanonicalizing(Localization::enabledLocales());

    $reference = array_keys(trans('tug_of_war', [], 'en'));

    foreach ($shipped as $locale => $dictionary) {
        expect(array_keys($dictionary))
            ->toEqualCanonicalizing($reference, "locale [{$locale}] dictionary drifted");
    }
});

it('keeps the countdown dictionary keyed so the browser reads it as an object', function (): void {
    $countdown = trans('tug_of_war', [], 'uz')['countdown'];

    expect(json_decode(json_encode($countdown, JSON_THROW_ON_ERROR), true))
        ->toHaveKeys(['1', '2', '3', 'go']);
});
