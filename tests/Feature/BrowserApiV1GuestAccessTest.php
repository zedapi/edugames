<?php

use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('rejects guests on protected browser API v1 endpoints with a 401 unauthenticated payload', function (string $method, string $uri): void {
    $response = $this->json($method, $uri);

    $response->assertStatus(401)
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'unauthenticated');
})->with([
    'search history index' => ['GET', '/api/v1/me/search-history?locale=uz'],
    'search history store' => ['POST', '/api/v1/me/search-history'],
    'locale update' => ['PATCH', '/api/v1/me/locale'],
    'devices index' => ['GET', '/api/v1/me/devices'],
    'account deletion' => ['DELETE', '/api/v1/me/account'],
    'profile update' => ['PATCH', '/api/v1/me/profile'],
]);
