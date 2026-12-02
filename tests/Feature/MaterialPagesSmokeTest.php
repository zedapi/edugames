<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('renders material builder pages', function (string $path): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get($path)->assertOk();
})->with([
    '/uz/materials/crossword/create',
    '/uz/materials/worksheet/create',
    '/uz/materials/math-crossword/create',
    '/uz/materials/topic/create',
    '/uz/materials/saved',
]);

it('renders the public materials browse page for guests', function (): void {
    $this->get('/uz/materials/public')->assertOk();
});

it('renders localized material pages without mojibake characters', function (string $path): void {
    $user = User::factory()->create();

    $response = $this->actingAs($user)->get($path);

    $response->assertOk();

    expect($response->getContent())
        ->not->toContain('�')
        ->not->toContain('пїЅ')
        ->not->toContain('вЂ');
})->with([
    '/ru/materials/crossword/create',
    '/de/materials/worksheet/create',
    '/es/materials/math-crossword/create',
    '/uz/materials/topic/create',
]);
