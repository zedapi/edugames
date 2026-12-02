<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Session;

uses(RefreshDatabase::class);

it('hands back the token of the session the caller is on', function () {
    $this->actingAs(User::factory()->create());

    $response = $this->get('/session-token')->assertOk();

    expect($response->json('token'))->toBe(Session::token())
        ->and($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('refuses a caller with no session to authenticate', function () {
    // The only caller is an authenticated page, so a guest must never mint a token
    // here — that is what keeps the limiter bucket off a shared 'guest' discriminator.
    $this->get('/session-token', ['Accept' => 'application/json'])->assertUnauthorized();
});

it('follows the session it is given instead of the one the page was rendered with', function () {
    $user = User::factory()->create();

    $this->actingAs($user);

    $rendered = $this->get('/session-token')->assertOk()->json('token');

    Session::regenerateToken();

    $refreshed = $this->get('/session-token')->assertOk()->json('token');

    expect($refreshed)->toBe(Session::token())
        ->and($refreshed)->not->toBe($rendered);
});

it('is not readable by another origin', function () {
    $this->actingAs(User::factory()->create());

    // The route sits outside config/cors.php paths; adding it there is what makes this
    // header appear, so this case pins the exclusion rather than the origin allowlist.
    $this->get('/session-token', ['Origin' => 'https://evil.example'])
        ->assertOk()
        ->assertHeaderMissing('Access-Control-Allow-Origin');
});
