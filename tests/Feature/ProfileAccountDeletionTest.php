<?php

use App\Models\DailyUserCountryStat;
use App\Models\FreeGameRanking;
use App\Models\User;
use App\Services\Games\FreeGameLeaderboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

function seedQuizSubjectTombstones(User ...$users): void
{
    foreach ($users as $user) {
        DB::table('online_quiz_subject_deletions')->insert([
            'user_id' => $user->getKey(),
            'subject_created_at' => now()->subDays(3),
            'created_at' => now()->subDay(),
        ]);
    }
}

function quizSubjectTombstoneCount(User $user): int
{
    return DB::table('online_quiz_subject_deletions')->where('user_id', $user->getKey())->count();
}

it('deletes an email registered account after current password confirmation', function () {
    $user = User::factory()->create([
        'email' => 'delete-me@example.com',
        'password' => Hash::make('oldpass123'),
        'password_changed_at' => now()->subDay(),
        'registered_via' => 'email',
    ]);

    $bystander = User::factory()->create();
    seedQuizSubjectTombstones($user, $bystander);

    foreach ([$user, $bystander] as $owner) {
        DailyUserCountryStat::query()->create([
            'stat_date' => now()->subDay()->startOfDay(),
            'user_id' => $owner->getKey(),
            'country_code' => 'UZ',
            'events_count' => 1,
        ]);
    }

    $this->actingAs($user)
        ->withHeaders(trustedBrowserApiHeaders(['X-Locale' => 'uz']))
        ->deleteJson('/api/v1/me/account', [
            'current_password' => 'oldpass123',
        ])
        ->assertOk()
        ->assertJsonPath('success', true)
        ->assertJsonPath('code', 'account_deleted')
        ->assertJsonPath('message_key', 'profile.account_deleted');

    $this->assertSoftDeleted('users', ['id' => $user->getKey()]);

    expect(quizSubjectTombstoneCount($user))->toBe(0)
        ->and(quizSubjectTombstoneCount($bystander))->toBe(1)
        ->and(DailyUserCountryStat::query()->where('user_id', $user->getKey())->count())->toBe(0)
        ->and(DailyUserCountryStat::query()->where('user_id', $bystander->getKey())->count())->toBe(1);
});

it('rejects account deletion when the current password is invalid', function () {
    $user = User::factory()->create([
        'email' => 'keep-me@example.com',
        'password' => Hash::make('oldpass123'),
        'password_changed_at' => now()->subDay(),
        'registered_via' => 'email',
    ]);

    $this->actingAs($user)
        ->withHeaders(trustedBrowserApiHeaders(['X-Locale' => 'uz']))
        ->deleteJson('/api/v1/me/account', [
            'current_password' => 'wrongpass123',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['current_password']);

    $this->assertDatabaseHas('users', ['id' => $user->getKey()]);
});

it('rejects direct deletion for a google registered account', function () {
    $user = User::factory()->create([
        'email' => 'google-delete@example.com',
        'registered_via' => 'google',
        'password_changed_at' => null,
    ]);

    $this->actingAs($user)
        ->withHeaders(trustedBrowserApiHeaders(['X-Locale' => 'uz']))
        ->deleteJson('/api/v1/me/account')
        ->assertStatus(409)
        ->assertJsonPath('code', 'google_confirmation_required');

    $this->assertDatabaseHas('users', ['id' => $user->getKey()]);
});

it('deletes a google registered account after matching google oauth confirmation', function () {
    $user = User::factory()->create([
        'email' => 'google-delete@example.com',
        'registered_via' => 'google',
        'password_changed_at' => null,
    ]);
    $user->socialAccounts()->create([
        'provider' => 'google',
        'provider_id' => 'google-delete-sub',
        'email' => 'google-delete@example.com',
        'profile' => [],
    ]);

    seedQuizSubjectTombstones($user);

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'google-delete-sub',
            'email' => 'google-delete@example.com',
            'email_verified' => true,
            'name' => 'Google Delete',
        ]),
    ]);

    $this->actingAs($user)
        ->withCookie('locale', 'uz')
        ->withSession([
            'auth.google_state' => 'google-state',
            'auth.google_action' => 'account_delete',
            'auth.google_delete_user_id' => $user->getKey(),
        ])
        ->get('/auth/google/callback?state=google-state&code=google-code')
        ->assertRedirect('/uz');

    $this->assertSoftDeleted('users', ['id' => $user->getKey()]);

    expect(quizSubjectTombstoneCount($user))->toBe(0);
});

it('refuses a google account deletion that names no expected user', function (array $expected) {
    $user = User::factory()->create([
        'email' => 'google-unnamed@example.com',
        'registered_via' => 'google',
    ]);
    $user->socialAccounts()->create([
        'provider' => 'google',
        'provider_id' => 'google-unnamed-sub',
        'email' => $user->email,
        'profile' => [],
    ]);

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response(['access_token' => 'google-access-token', 'expires_in' => 3600]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'google-unnamed-sub',
            'email' => 'google-unnamed@example.com',
            'email_verified' => true,
            'name' => 'Google Unnamed',
        ]),
    ]);

    $this->actingAs($user)
        ->withCookie('locale', 'uz')
        ->withSession(['auth.google_state' => 'google-state', 'auth.google_action' => 'account_delete'] + $expected)
        ->get('/auth/google/callback?state=google-state&code=google-code')
        ->assertRedirect('/uz/profile')
        ->assertSessionHasErrors(['account' => __('auth.messages.google_state_invalid')]);

    $this->assertNotSoftDeleted('users', ['id' => $user->getKey()]);
    $this->assertAuthenticatedAs($user);
})->with([
    'missing' => [[]],
    'zero' => [['auth.google_delete_user_id' => 0]],
    'negative' => [['auth.google_delete_user_id' => -1]],
]);

/**
 * `2026-09-25-security.md` SEC-02: a cross-site GET to the Google redirect must not arm the
 * deletion. Only the CSRF-checked POST from the profile page sets the one-time intent the
 * redirect consumes, so a link on a hostile page leaves no deletion state in the session.
 */
it('arms a google account deletion only from the csrf-checked post', function () {
    config([
        'edugames.google.client_id' => 'client-id',
        'edugames.google.redirect_uri' => 'https://example.test/auth/google/callback',
    ]);

    $user = User::factory()->create([
        'email' => 'google-armed@example.com',
        'registered_via' => 'google',
        'password_changed_at' => null,
    ]);

    $this->actingAs($user)
        ->get('/auth/google/redirect?action=account_delete')
        ->assertRedirect();

    expect(session('auth.google_delete_user_id'))->toBeNull()
        ->and(session('auth.google_action'))->toBeNull();

    $this->actingAs($user)
        ->post(route('auth.google.account-delete'))
        ->assertRedirect(route('auth.google.redirect', ['action' => 'account_delete']));

    $this->actingAs($user)
        ->get('/auth/google/redirect?action=account_delete')
        ->assertRedirectContains('accounts.google.com');

    expect(session('auth.google_delete_user_id'))->toBe($user->getKey());

    session()->forget(['auth.google_delete_user_id', 'auth.google_action']);

    $this->actingAs($user)
        ->get('/auth/google/redirect?action=account_delete');

    expect(session('auth.google_delete_user_id'))->toBeNull();
});

it('answers the profile page fetch with the redirect that consumes the intent', function () {
    $user = User::factory()->create(['registered_via' => 'google', 'password_changed_at' => null]);

    $this->actingAs($user)
        ->postJson(route('auth.google.account-delete'))
        ->assertOk()
        ->assertJsonPath('redirect', route('auth.google.redirect', ['action' => 'account_delete']));

    expect(session('auth.google_delete_intent'))->toBeTrue();
});

it('stops serving a deleted account on the free-game leaderboard', function () {
    if (! rescue(fn (): bool => (bool) Redis::ping(), false, false)) {
        $this->markTestSkipped('Redis is not reachable; the accelerator path cannot be exercised.');
    }

    rescue(fn () => Redis::del('free-games:colors:leaders'), null, false);

    $user = User::factory()->create([
        'email' => 'ranked-delete@example.com',
        'password' => Hash::make('oldpass123'),
        'password_changed_at' => now()->subDay(),
        'registered_via' => 'email',
    ]);

    foreach ([['u:'.$user->getKey(), $user->getKey(), 'LeavingPlayer', 900], ['g:staying', null, 'StayingPlayer', 100]] as [$identityKey, $userId, $username, $score]) {
        FreeGameRanking::query()->create([
            'game_slug' => 'colors',
            'user_id' => $userId,
            'identity_key' => $identityKey,
            'username' => $username,
            'level' => 5,
            'score' => $score,
            'duration_seconds' => 30,
        ]);
    }

    $leaderboards = app(FreeGameLeaderboardService::class);

    expect(collect($leaderboards->leaderboard('colors'))->pluck('username')->all())->toContain('LeavingPlayer');

    $this->actingAs($user)
        ->withHeaders(trustedBrowserApiHeaders(['X-Locale' => 'uz']))
        ->deleteJson('/api/v1/me/account', [
            'current_password' => 'oldpass123',
        ])
        ->assertOk();

    $served = collect($leaderboards->leaderboard('colors'))->pluck('username')->all();

    expect(FreeGameRanking::query()->where('user_id', $user->getKey())->exists())->toBeFalse()
        ->and($served)->not->toContain('LeavingPlayer')
        ->and($served)->toContain('StayingPlayer');
});
