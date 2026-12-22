<?php

use App\Enums\MailSendResult;
use App\Jobs\ImportGoogleProfileAvatar;
use App\Models\User;
use App\Services\Auth\GoogleProfileAvatarService;
use App\Services\Auth\WelcomeMailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

it('creates the google user from google profile data, stores the avatar locally, and sends the welcome mail once', function () {
    Storage::fake('local');

    $this->mock(WelcomeMailService::class, function ($mock) {
        $mock->shouldReceive('send')->once()->andReturn(MailSendResult::Sent);
    });

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'google-user-42',
            'email' => 'teacher.demo@example.com',
            'email_verified' => true,
            'given_name' => 'Comer',
            'family_name' => 'Teacher',
            'name' => 'Comer Teacher',
            'user_metadata' => [
                'avatar_url' => 'https://lh3.googleusercontent.com/a/avatar-test.jpg',
                'provider_id' => 'google-user-42',
            ],
        ]),
        'https://lh3.googleusercontent.com/*' => Http::response(
            file_get_contents(base_path('tests/Fixtures/avatar-fixture.jpg')),
            200,
            ['Content-Type' => 'image/jpeg'],
        ),
    ]);

    Queue::fake();

    $this->withSession(['auth.google_state' => 'google-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=google-state&code=google-code')
        ->assertRedirect('/uz/dashboard');

    Queue::assertPushed(ImportGoogleProfileAvatar::class, 1);
    Queue::pushed(ImportGoogleProfileAvatar::class)->first()->handle(app(GoogleProfileAvatarService::class));

    $user = User::query()
        ->with('profile.avatar')
        ->where('email', 'teacher.demo@example.com')
        ->firstOrFail();

    expect($user->registered_via)->toBe('google')
        ->and($user->name)->toBe('Comer Teacher')
        ->and($user->username)->toBe('comer_teacher')
        ->and($user->profile?->avatar)->not->toBeNull()
        ->and($user->profile?->avatar?->metadata['source'] ?? null)->toBe('google')
        ->and($user->profile?->avatar?->metadata['source_provider_id'] ?? null)->toBe('google-user-42');

    Storage::disk('local')->assertExists((string) $user->profile?->avatar?->path);
});

it('syncs a google metadata avatar for an existing email registered user', function () {
    Storage::fake('local');

    $user = User::factory()->create([
        'name' => 'Email Registered',
        'username' => 'email_registered',
        'email' => 'linked.teacher@example.com',
        'registered_via' => 'email',
        'email_verified_at' => now(),
    ]);

    $this->mock(WelcomeMailService::class, function ($mock) {
        $mock->shouldReceive('send')->never();
    });

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'google-linked-42',
            'email' => 'linked.teacher@example.com',
            'email_verified' => true,
            'name' => 'Linked Teacher',
            'user_metadata' => [
                'avatar_url' => 'https://lh3.googleusercontent.com/a/linked-avatar.jpg',
            ],
        ]),
        'https://lh3.googleusercontent.com/*' => Http::response(
            file_get_contents(base_path('tests/Fixtures/avatar-fixture.jpg')),
            200,
            ['Content-Type' => 'image/jpeg'],
        ),
    ]);

    $this->withSession(['auth.google_state' => 'google-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=google-state&code=google-code')
        ->assertRedirect('/uz/dashboard');

    $user->refresh()->load('profile.avatar', 'socialAccounts');

    expect($user->registered_via)->toBe('email')
        ->and($user->username)->toBe('email_registered')
        ->and($user->socialAccounts)->toHaveCount(1)
        ->and($user->profile?->avatar)->not->toBeNull()
        ->and($user->profile?->avatar?->metadata['source_picture'] ?? null)->toBe('https://lh3.googleusercontent.com/a/linked-avatar.jpg');

    Storage::disk('local')->assertExists((string) $user->profile?->avatar?->path);
});

it('skips avatar sync when google returns a non googleusercontent image host', function () {
    Storage::fake('local');
    Http::preventStrayRequests();

    $this->mock(WelcomeMailService::class, function ($mock) {
        $mock->shouldReceive('send')->once()->andReturn(MailSendResult::Sent);
    });

    Http::fake([
        'https://oauth2.googleapis.com/token' => Http::response([
            'access_token' => 'google-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://www.googleapis.com/oauth2/v3/userinfo' => Http::response([
            'sub' => 'google-user-77',
            'email' => 'teacher.hostcheck@example.com',
            'email_verified' => true,
            'name' => 'Host Check Teacher',
            'picture' => 'https://example.com/avatar.jpg',
        ]),
    ]);

    $this->withSession(['auth.google_state' => 'google-state'])
        ->withCookie('locale', 'uz')
        ->get('/auth/google/callback?state=google-state&code=google-code')
        ->assertRedirect('/uz/dashboard');

    $user = User::query()
        ->with('profile.avatar')
        ->where('email', 'teacher.hostcheck@example.com')
        ->firstOrFail();

    expect($user->profile?->avatar)->toBeNull();
});
