<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

function googleCallbackFor(string $email): void
{
    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'google-victim-1',
            'email' => $email,
            'email_verified' => true,
            'name' => 'Victim Teacher',
        ]),
    ]);

    test()->withSession(['auth.google_state' => 'google-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=google-state&code=google-code');
}

/**
 * The pre-hijack: a stranger registers the victim's address with their own password and never
 * verifies it; the victim's first Google sign-in must not promote that row to verified while the
 * stranger's password still opens it.
 */
it('neutralises the registered password when google links an unverified e-mail row', function (): void {
    Storage::fake('local');

    $row = User::factory()->create([
        'email' => 'victim@example.com',
        'registered_via' => 'email',
        'email_verified_at' => null,
        'password' => Hash::make('attacker-password'),
        'password_changed_at' => now()->subDay(),
        'remember_token' => 'attacker-remember-token',
    ]);

    googleCallbackFor('victim@example.com');

    $this->assertAuthenticatedAs($row->fresh());

    $row->refresh();

    expect($row->email_verified_at)->not->toBeNull()
        ->and($row->registered_via)->toBe('google')
        ->and($row->password_changed_at)->toBeNull()
        ->and($row->remember_token)->not->toBe('attacker-remember-token')
        ->and(Hash::check('attacker-password', $row->password))->toBeFalse();

    auth()->logout();

    $this->withCookie('locale', 'uz')
        ->post('/uz/login', [
            'username' => 'victim@example.com',
            'password' => 'attacker-password',
        ])
        ->assertSessionHasErrors('username');

    $this->assertGuest();
});

it('keeps the password of a verified e-mail row that links google', function (): void {
    Storage::fake('local');

    $row = User::factory()->create([
        'email' => 'owner@example.com',
        'registered_via' => 'email',
        'email_verified_at' => now()->subDay(),
        'password' => Hash::make('owner-password'),
        'password_changed_at' => now()->subDay(),
    ]);

    googleCallbackFor('owner@example.com');

    $this->assertAuthenticatedAs($row->fresh());

    expect(Hash::check('owner-password', $row->fresh()->password))->toBeTrue()
        ->and($row->fresh()->registered_via)->toBe('email');
});

/**
 * ARCH-16 (`reports/full-audit/2026-09-28-audit.md`): an imported account can hold a username
 * the current rules refuse, and the admin editor deliberately preserves it — it is the name the
 * account signs in with and the one its public URLs carry. A Google sign-in may fill an empty
 * username, never rename one that exists.
 */
it('keeps a legacy username the current rules refuse when google signs the account in', function (): void {
    Storage::fake('local');

    $row = User::factory()->create([
        'email' => 'legacy@example.com',
        'registered_via' => 'email',
        'email_verified_at' => now()->subYear(),
    ]);
    $row->forceFill(['username' => 'Legacy.User-01'])->save();

    expect(app(\App\Services\Auth\UsernameService::class)->isValid('legacy.user-01'))->toBeFalse();

    googleCallbackFor('legacy@example.com');

    $this->assertAuthenticatedAs($row->fresh());

    expect($row->fresh()->username)->toBe('Legacy.User-01');
});
