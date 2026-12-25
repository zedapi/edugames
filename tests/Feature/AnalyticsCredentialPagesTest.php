<?php

use App\Enums\EmailNotificationCategory;
use App\Models\User;
use App\Services\Profile\AccountDeletionService;
use App\Support\CredentialPages;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'edugames.analytics.enabled' => true,
        'edugames.analytics.google_measurement_id' => 'G-TESTID0001',
        'edugames.analytics.yandex_metrika_id' => '12345678',
    ]);
});

function bindCredentialPageRequest(string $uri, string $name, ?string $path = null): void
{
    $request = Request::create($path ?? $uri);
    $route = (new Route(['GET'], $uri, fn (): null => null))->name($name)->bind($request);

    $request->setRouteResolver(fn (): Route => $route);

    app()->instance('request', $request);
}

/**
 * The loader runs before the consent banner is read, Metrika is initialised with
 * `location.href` and gtag sends the same URL as `page_location`, so a URL that is itself
 * a credential would leave the site in two analytics payloads. `CredentialPages` is
 * the one place that names those pages.
 */
it('ships no analytics on a page whose url carries a credential', function (string $url): void {
    $this->get($url)
        ->assertOk()
        ->assertSee('enabled: false', false)
        ->assertDontSee('enabled: true', false);
})->with([
    'query signature' => '/uz/login?signature=3b9d4f1c8a2e5d7f',
    'query token' => '/uz/forgot-password/reset?token=3b9d4f1c8a2e5d7f&email=learner%40example.test',
    'query email' => '/uz/login?email=learner%40example.test',
    'credential route' => '/uz/forgot-password',
]);

/**
 * The code-based reset flow carries no parameter, so the route arm is what keeps analytics
 * off the screens where the code and the new password are typed.
 */
it('ships no analytics on any auth route that takes a credential from the visitor', function (string $name): void {
    bindCredentialPageRequest('/x', $name);

    expect(CredentialPages::requestCarriesCredential())->toBeTrue()
        ->and(view('partials.analytics-head', ['cspNonce' => 'test'])->render())
        ->toContain('enabled: false')
        ->not->toContain('enabled: true');
})->with([
    'account.restore',
    'forgot-password',
    'forgot-password.verify',
    'forgot-password.reset',
    'password.confirm',
    'register.verify',
]);

it('ships no third-party script on the screen that takes the account restore code', function (): void {
    config(['edugames.account_deletion.enabled' => true]);
    $user = User::factory()->create();
    app(AccountDeletionService::class)->delete($user);

    $html = $this->withSession(['auth.pending_restore_user_id' => $user->getKey()])
        ->get('/uz/account/restore')
        ->assertOk()
        ->assertSee('autocomplete="one-time-code"', false)
        ->assertSee('enabled: false', false)
        ->assertDontSee('enabled: true', false)
        ->getContent();

    preg_match_all('/<script[^>]*\bsrc="([^"]+)"/', $html, $sources);

    expect($sources[1])->not->toBeEmpty()->each->toStartWith(url('/').'/');
});

it('ships no analytics when the credential is a route parameter', function (): void {
    bindCredentialPageRequest('/uz/organizations/invite/{token}', 'organization.invites.accept', '/uz/organizations/invite/3b9d4f1c8a2e5d7f');

    expect(CredentialPages::requestCarriesCredential())->toBeTrue()
        ->and(view('partials.analytics-head', ['cspNonce' => 'test'])->render())
        ->toContain('enabled: false')
        ->not->toContain('enabled: true');
});

it('ships no analytics on the signed unsubscribe page', function (): void {
    $this->seed(PlansSeeder::class);

    $url = URL::signedRoute('email.unsubscribe', [
        'user' => User::factory()->create()->getKey(),
        'category' => EmailNotificationCategory::Promotions->value,
    ]);

    $this->get($url)
        ->assertOk()
        ->assertSee('enabled: false', false)
        ->assertDontSee('enabled: true', false);
});

it('ships analytics on a page that carries no credential', function (): void {
    $this->get('/uz/login')
        ->assertOk()
        ->assertSee('enabled: true', false)
        ->assertSee('G-TESTID0001', false);
});

/**
 * A queued goal must not be spent by a credential page it can never report from: the
 * payload carries none, and the session keeps what it had.
 */
it('reports no queued goal from a credential page', function (): void {
    $this->withSession(['analytics.goals' => ['register_complete']])
        ->get('/uz/login?signature=3b9d4f1c8a2e5d7f')
        ->assertOk()
        ->assertSee('goals: []', false);
});
