<?php

use App\Models\MediaAsset;
use App\Models\SavedItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

if (! function_exists('avatarUploadPayload')) {
    function avatarUploadPayload(): array
    {
        return [
            'avatar' => new UploadedFile(
                base_path('tests/Fixtures/avatar-fixture.png'),
                'avatar-fixture.png',
                'image/png',
                null,
                true,
            ),
            'crop' => [
                'x' => 0,
                'y' => 0,
                'size' => 512,
                'zoom' => 1,
                'source_width' => 512,
                'source_height' => 512,
            ],
        ];
    }
}

it('rejects newly guarded browser API mutations that do not come from an XHR', function (string $method, string $uri, array $payload) {
    $user = User::factory()->create(['password' => Hash::make('oldpass123')]);

    actingAsRecently($this, $user)
        ->json($method, $uri, $payload)
        ->assertStatus(403)
        ->assertJsonPath('success', false)
        ->assertJsonPath('code', 'browser_context_required');
})->with([
    'profile update' => ['PATCH', '/api/v1/me/profile', ['name' => 'Boundary Tester']],
    'password update' => ['PUT', '/api/v1/me/profile/password', [
        'current_password' => 'oldpass123',
        'password' => 'newpass123',
        'password2' => 'newpass123',
    ]],
    'account delete' => ['DELETE', '/api/v1/me/account', ['current_password' => 'oldpass123']],
    'email change request' => ['POST', '/api/v1/me/profile/email-change', ['email' => 'next@example.com']],
    'email change verify' => ['POST', '/api/v1/me/profile/email-change/verify', ['code' => '123456']],
    'avatar delete' => ['DELETE', '/api/v1/me/avatar', []],
]);

it('rejects newly guarded browser API mutations sent from a foreign origin', function (string $method, string $uri) {
    $user = User::factory()->create(['password' => Hash::make('oldpass123')]);

    actingAsRecently($this, $user)
        ->withHeaders(trustedBrowserApiHeaders([
            'Origin' => 'https://evil.example',
            'Referer' => 'https://evil.example/attack',
        ]))
        ->json($method, $uri, ['name' => 'Boundary Tester'])
        ->assertStatus(403)
        ->assertJsonPath('code', 'invalid_origin');
})->with([
    'profile update' => ['PATCH', '/api/v1/me/profile'],
    'account delete' => ['DELETE', '/api/v1/me/account'],
    'avatar delete' => ['DELETE', '/api/v1/me/avatar'],
]);

it('rejects a newly guarded browser API mutation with cross-site fetch metadata', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withHeaders(trustedBrowserApiHeaders(['Sec-Fetch-Site' => 'cross-site']))
        ->patchJson('/api/v1/me/profile', ['name' => 'Boundary Tester'])
        ->assertStatus(403)
        ->assertJsonPath('code', 'invalid_fetch_metadata');
});

it('keeps the JSON body requirement on the newly guarded JSON mutations', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withHeaders(trustedBrowserUploadHeaders())
        ->patch('/api/v1/me/profile', ['name' => 'Boundary Tester'])
        ->assertStatus(415)
        ->assertJsonPath('code', 'json_body_required');
});

it('updates the profile and removes the avatar through a legitimate XHR', function () {
    Storage::fake('local');

    $user = User::factory()->create(['username' => 'boundary_user']);

    $this->actingAs($user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->patchJson('/api/v1/me/profile', [
            'name' => 'Boundary Tester',
            'username' => 'boundary_user',
            'country_id' => null,
        ])
        ->assertOk()
        ->assertJsonPath('success', true);

    expect($user->fresh()->name)->toBe('Boundary Tester');

    $response = $this->actingAs($user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->deleteJson('/api/v1/me/avatar')
        ->assertOk()
        ->assertJsonPath('code', 'avatar_removed')
        ->assertJsonPath('data.avatar.has_avatar', false);

    expect((string) $response->headers->get('Cache-Control'))
        ->toContain('private')
        ->toContain('no-store');
});

it('accepts the real multipart avatar upload from a legitimate XHR', function () {
    Storage::fake('local');

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withHeaders(trustedBrowserUploadHeaders())
        ->post('/api/v1/me/avatar', avatarUploadPayload())
        ->assertOk()
        ->assertJsonPath('data.avatar.has_avatar', true);

    expect(MediaAsset::query()->where('kind', 'avatar')->count())->toBe(1);
});

it('rejects the multipart avatar upload when it does not come from an XHR', function () {
    Storage::fake('local');

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withHeaders(trustedBrowserUploadHeaders(['X-Requested-With' => '']))
        ->post('/api/v1/me/avatar', avatarUploadPayload())
        ->assertStatus(403)
        ->assertJsonPath('code', 'browser_context_required');

    expect(MediaAsset::query()->count())->toBe(0);
});

it('rejects the multipart avatar upload from a foreign origin', function () {
    Storage::fake('local');

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withHeaders(trustedBrowserUploadHeaders([
            'Origin' => 'https://evil.example',
            'Referer' => 'https://evil.example/attack',
        ]))
        ->post('/api/v1/me/avatar', avatarUploadPayload())
        ->assertStatus(403)
        ->assertJsonPath('code', 'invalid_origin');

    expect(MediaAsset::query()->count())->toBe(0);
});

it('rejects the multipart avatar upload with cross-site fetch metadata', function () {
    Storage::fake('local');

    $user = User::factory()->create();

    $this->actingAs($user)
        ->withHeaders(trustedBrowserUploadHeaders(['Sec-Fetch-Site' => 'cross-site']))
        ->post('/api/v1/me/avatar', avatarUploadPayload())
        ->assertStatus(403)
        ->assertJsonPath('code', 'invalid_fetch_metadata');

    expect(MediaAsset::query()->count())->toBe(0);
});

it('rejects a non-multipart body on the avatar upload route', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/me/avatar', ['avatar' => 'not-a-file'])
        ->assertStatus(415)
        ->assertJsonPath('code', 'multipart_body_required');
});

it('guards the active session list with the trusted browser policy', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->getJson('/api/v1/me/devices')
        ->assertStatus(403)
        ->assertJsonPath('code', 'browser_context_required');

    $this->actingAs($user)
        ->withHeaders(trustedBrowserApiHeaders())
        ->getJson('/api/v1/me/devices')
        ->assertOk()
        ->assertJsonPath('success', true);
});

it('guards the material read routes with the trusted browser policy', function (): void {
    $user = User::factory()->create();
    $saved = SavedItem::query()->create([
        'user_id' => $user->getKey(),
        'item_type' => 'crossword',
        'title' => 'Guarded material',
        'payload' => ['version' => 1],
    ]);

    foreach ([
        '/api/v1/materials/saved-items',
        '/api/v1/materials/saved-items/'.$saved->uuid,
        '/api/v1/materials/education-catalog',
    ] as $uri) {
        $this->actingAs($user)
            ->getJson($uri)
            ->assertStatus(403)
            ->assertJsonPath('code', 'browser_context_required');
    }
});

it('guards every material mutation with the trusted browser policy', function (): void {
    $routeNames = [
        'api.materials.saved.store',
        'api.materials.saved.update',
        'api.materials.saved.bulk',
        'api.materials.saved.share',
        'api.materials.saved.export',
        'api.materials.saved.destroy',
        'api.materials.crossword.generate',
        'api.materials.worksheet.generate',
        'api.materials.math-crossword.generate',
        'api.materials.topic.generate',
        'api.materials.education-topic.store',
    ];

    foreach ($routeNames as $routeName) {
        expect(Route::getRoutes()->getByName($routeName)?->gatherMiddleware())
            ->toContain('browser.api');
    }
});

it('keeps every browser API mutation behind the trusted browser policy', function (): void {
    $mutatingRoutes = collect(Route::getRoutes())
        ->filter(fn ($route): bool => str_starts_with($route->uri(), 'api/v1/'))
        ->filter(fn ($route): bool => array_intersect($route->methods(), ['POST', 'PUT', 'PATCH', 'DELETE']) !== []);

    expect($mutatingRoutes)->not->toBeEmpty();

    $unguarded = $mutatingRoutes
        ->mapWithKeys(fn ($route): array => [$route->uri() => $route->gatherMiddleware()])
        ->reject(fn (array $middleware): bool => collect($middleware)
            ->contains(fn (mixed $entry): bool => str_starts_with((string) $entry, 'browser.api')));

    expect($unguarded->all())->toBe([]);
});

it('rejects a trusted-header request whose user agent is empty', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->withHeaders(array_merge(trustedBrowserApiHeaders(), ['User-Agent' => '']))
        ->getJson('/api/v1/materials/saved-items')
        ->assertStatus(403)
        ->assertJsonPath('code', 'browser_context_required');
});
