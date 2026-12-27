<?php

use App\Support\MediaAsset;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('puts a silent sound button on the home page only, in every language', function (): void {
    $this->seed(PlansSeeder::class);
    $source = MediaAsset::url('home/home-theme.mp3');

    expect($source)->toMatch('#/assets/home/home-theme\.[0-9a-f]{8}\.mp3$#');

    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        $html = (string) $this->get('/'.$locale)->assertOk()->getContent();

        expect($html)->toContain('data-home-sound data-src="'.$source.'" hidden')
            ->toContain('aria-pressed="false" aria-label="'.e(trans('home.sound.label', [], $locale)).'"')
            ->toContain('data-title-stop="'.e(trans('home.sound.stop', [], $locale)).'"')
            ->toContain('data-failed="'.e(trans('home.sound.failed', [], $locale)).'"')
            ->not->toContain('home.sound.')
            ->not->toMatch('#<(audio|source|link)\b[^>]*home-theme#')
            ->not->toMatch('#\ssrc="[^"]*home-theme#')
            ->and(substr_count($html, 'home-theme.'))->toBe(1);
    }

    $this->get('/uz/games')->assertOk()->assertDontSee('data-home-sound', false)->assertDontSee('home-theme.', false);
});
