<?php

use App\Support\TrustedHosts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->app['env'] = 'staging';
    config()->set('app.trusted_hosts', 'edugames.uz,lara.edugames.uz,localhost,127.0.0.1');
});

afterEach(function (): void {
    Request::setTrustedHosts([]);
    $this->app['env'] = 'testing';
});

it('refuses a host that is not listed', function (): void {
    $this->get('http://unlisted.example/uz/login')->assertStatus(400);
});

it('serves every listed host and the configured origins', function (string $host): void {
    config()->set('app.url', 'https://origin.example');

    $this->get('http://'.$host.'/uz/login')->assertOk();
})->with([
    'edugames.uz',
    'lara.edugames.uz',
    'localhost',
    '127.0.0.1',
    'origin.example',
]);

it('matches a listed host exactly', function (): void {
    $this->get('http://edugames.uz.unlisted.example/uz/login')->assertStatus(400);
});

it('restricts nothing when the list is unset or empty', function (?string $value): void {
    config()->set('app.trusted_hosts', $value);

    expect(TrustedHosts::patterns())->toBe([]);
    $this->get('http://unlisted.example/uz/login')->assertOk();
})->with(['unset' => [null], 'empty' => ['']]);

it('leaves the restriction off unless the environment sets it', function (): void {
    expect((require config_path('app.php'))['trusted_hosts'])->toBeNull();
});
