<?php

use App\Models\User;
use App\Services\Auth\AuthRateLimiterService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;

uses(RefreshDatabase::class);

beforeEach(fn () => publishLegalArchive());

function identifierUser(): User
{
    return User::factory()->create([
        'username' => 'us_er',
        'email' => 'us_er@example.com',
        'email_verified_at' => now(),
        'password' => Hash::make('correct-password'),
    ]);
}

it('signs in with the spellings people type for a username', function (string $typed): void {
    $user = identifierUser();

    $this->post('/uz/login', ['username' => $typed, 'password' => 'correct-password'])
        ->assertSessionHasNoErrors();

    $this->assertAuthenticatedAs($user);
})->with([
    'exact' => 'us_er',
    'leading at sign' => '@us_er',
    'hyphen' => 'us-er',
    'dot' => 'us.er',
    'space' => 'us er',
    'upper case' => 'US_ER',
    'email' => 'us_er@example.com',
]);

it('does not strip an at sign that belongs to an e-mail address', function (): void {
    identifierUser();

    $this->post('/uz/login', ['username' => '@us_er@example.com', 'password' => 'correct-password'])
        ->assertSessionHasErrors(['username']);

    $this->assertGuest();
});

it('charges every spelling of one username to the same account lockout', function (): void {
    $user = identifierUser();
    $limiter = app(AuthRateLimiterService::class);
    $variants = ['us_er', '@us_er', 'us-er', 'us.er', 'us er'];

    foreach ($variants as $variant) {
        expect($limiter->accountFailureKey($variant))->toBe('login.account|user:'.$user->getKey());
    }

    for ($i = 0; $i < 20; $i++) {
        $limiter->recordFailedLogin($variants[$i % count($variants)]);
    }

    expect(RateLimiter::attempts('login.account|user:'.$user->getKey()))->toBe(20)
        ->and($limiter->accountIsLockedOut('us_er'))->toBeTrue()
        ->and($limiter->accountIsLockedOut('us_er@example.com'))->toBeTrue();
});

it('throttles spellings of one username from one address as one sign-in bucket', function (): void {
    identifierUser();

    foreach (['us-er', 'us.er', 'us er'] as $variant) {
        $this->post('/uz/login', ['username' => $variant, 'password' => 'wrong-password'])
            ->assertSessionHasErrors(['username' => __('auth.messages.invalid_credentials')]);
    }

    $this->post('/uz/login', ['username' => '@us_er', 'password' => 'correct-password'])
        ->assertSessionHasErrors(['username' => __('auth.messages.too_many_attempts', ['minutes' => 5])]);

    $this->assertGuest();
});

it('shows the same sign-in hint for an unknown identifier and for a wrong password', function (): void {
    identifierUser();
    $hint = e(__('auth.messages.invalid_credentials_hint', ['google' => __('auth.sign_in_with_google')]));

    $unknown = $this->followingRedirects()->from('/uz/login')
        ->post('/uz/login', ['username' => 'nobody_here', 'password' => 'whatever-password'])
        ->getContent();
    $wrong = $this->followingRedirects()->from('/uz/login')
        ->post('/uz/login', ['username' => 'us_er', 'password' => 'wrong-password'])
        ->getContent();

    expect($unknown)->toContain($hint)
        ->and($wrong)->toContain($hint)
        ->and(substr_count($unknown, $hint))->toBe(substr_count($wrong, $hint));
});

it('labels the sign-in field as username or e-mail in every locale', function (string $locale): void {
    $html = $this->get('/'.$locale.'/login')->assertOk()->getContent();

    expect($html)->toContain(e(__('auth.login_identifier', [], $locale)))
        ->and($html)->toContain(e(__('auth.enter_login_identifier', [], $locale)));
})->with(['uz', 'ru', 'en', 'de', 'es']);
