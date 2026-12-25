<?php

use App\Models\User;
use App\Services\Profile\AccountDeletionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;

uses(RefreshDatabase::class);

const RECAPTCHA_SCRIPT = 'https://www.google.com/recaptcha/api.js?render=test-site-key';

beforeEach(function (): void {
    config([
        'edugames.recaptcha.enabled' => true,
        'edugames.recaptcha.site_key' => 'test-site-key',
        'edugames.account_deletion.enabled' => true,
        'edugames.account_deletion.window_days' => 30,
        'edugames.account_deletion.effective_from' => null,
        'edugames.account_deletion.fingerprint_secret' => 'account-fingerprint-test-secret',
        'edugames.account_deletion.fingerprint_key_version' => 1,
    ]);
});

it('loads the check on every page whose form is verified with it', function (string $url, string $action, ?Closure $session = null): void {
    $html = $this->withSession($session ? $session() : [])
        ->get($url)
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-recaptcha-action="'.$action.'"')
        ->and($html)->toContain('name="g-recaptcha-response"')
        ->and($html)->toContain('siteKey: "test-site-key"')
        ->and(substr_count($html, RECAPTCHA_SCRIPT))->toBe(1);
})->with([
    'sign in' => ['/uz/login', 'auth_login'],
    'sign up' => ['/uz/register', 'auth_register'],
    'forgotten password' => ['/uz/forgot-password', 'auth_password_request'],
    'password code' => ['/uz/forgot-password/verify', 'auth_password_verify', fn (): array => [
        'auth.password_reset_user_id' => User::factory()->create()->getKey(),
    ]],
    'new password' => ['/uz/forgot-password/reset?email=someone@example.test&token=abc', 'auth_password_reset'],
    'email code' => ['/uz/register/verify', 'auth_register_verify', fn (): array => [
        'auth.pending_verification_user_id' => User::factory()->unverified()->create()->getKey(),
    ]],
    'account restore' => ['/uz/account/restore', 'auth_password_verify', function (): array {
        $user = User::factory()->create();
        app(AccountDeletionService::class)->delete($user);

        return ['auth.pending_restore_user_id' => $user->getKey()];
    }],
]);

function expectNoRecaptchaScript(string $html): void
{
    expect($html)->toContain('window.__EDUGAMES_SECURITY__')
        ->and($html)->not->toContain('recaptcha/api.js')
        ->and($html)->not->toContain('window.__EDUGAMES_RECAPTCHA__');
}

it('leaves the check off a game page', function (): void {
    config(['chess.enabled' => true]);

    expectNoRecaptchaScript($this->actingAs(User::factory()->create())->get('/uz/games/chess/bot?level=1')->assertOk()->getContent());
});

it('leaves the check off an error page', function (): void {
    expectNoRecaptchaScript($this->get('/uz/no-such-page')->assertNotFound()->getContent());
});

it('stays off the sign-in page while the check is disabled', function (): void {
    config(['edugames.recaptcha.enabled' => false]);

    expectNoRecaptchaScript($this->get('/uz/login')->assertOk()->getContent());
});

it('switches the script on in exactly the views that carry a verified form', function (): void {
    $carries = [];
    $loads = [];

    foreach (Finder::create()->files()->in(resource_path('views'))->name('*.blade.php') as $file) {
        $source = $file->getContents();
        $name = $file->getRelativePathname();

        if (! str_starts_with($name, 'partials/auth/') && preg_match('/data-recaptcha-action|partials\.auth\.(recaptcha-field|resend-button)/', $source) === 1) {
            $carries[] = $name;
        }

        if (str_contains($source, "['loadRecaptcha' => true]")) {
            $loads[] = $name;
        }
    }

    sort($carries);
    sort($loads);

    expect($loads)->toBe($carries)->and($loads)->toBe([
        'pages/auth/forgot-password.blade.php',
        'pages/auth/register-verify.blade.php',
        'pages/auth/reset-password.blade.php',
        'pages/auth/restore-account.blade.php',
        'pages/auth/signin.blade.php',
        'pages/auth/signup.blade.php',
        'pages/auth/verify-code.blade.php',
    ]);
});
