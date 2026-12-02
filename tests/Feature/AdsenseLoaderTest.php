<?php

use App\Enums\EmailNotificationCategory;
use App\Enums\SubscriptionStatus;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Support\AdsVisibility;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\URL;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config([
        'edugames.ads.adsense.enabled' => true,
        'edugames.ads.adsense.client_id' => 'ca-pub-8304047016133499',
    ]);
});

function adsenseLoaderSrc(string $clientId = 'ca-pub-8304047016133499'): string
{
    return 'https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client='.$clientId;
}

function adsRequestOnRoute(string $uri, string $name, ?string $path = null): Request
{
    $request = Request::create($path ?? $uri);
    $route = (new Route(['GET'], $uri, fn (): null => null))->name($name)->bind($request);

    $request->setRouteResolver(fn (): Route => $route);

    return $request;
}

function grantingSubscriptionFor(User $user, string $planCode): Subscription
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();

    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => $planCode === 'free' ? 'free' : 'payment',
        'starts_at' => now()->copy()->subDay(),
        'ends_at' => now()->copy()->addMonth(),
        'current_period_starts_at' => now()->copy()->subDay(),
        'current_period_ends_at' => now()->copy()->addMonth(),
    ]);
}

it('serves the adsense loader to a visitor on a public page', function (): void {
    $this->get('/uz/login')
        ->assertOk()
        ->assertSee(adsenseLoaderSrc(), false)
        ->assertSee('crossorigin="anonymous"', false);
});

/**
 * Each play screen is its own HTML document with its own head, so the loader has to be
 * carried into every one of them; the shared layout covers none of them.
 */
it('serves the adsense loader on every game play screen', function (string $gameKey, string $slug): void {
    $this->seed(EducationSeeder::class);

    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, $gameKey);

    $this->get('/uz/games/'.$slug.'/'.$set->uuid)
        ->assertOk()
        ->assertSee(adsenseLoaderSrc(), false);
})->with([
    [GameContentService::GAME_TRUE_FALSE, 'true-false'],
    [GameContentService::GAME_BARABAN, 'baraban'],
    [GameContentService::GAME_TUG_OF_WAR, 'tug-of-war'],
    [GameContentService::GAME_MATCH_PAIRS, 'match-pairs'],
    [GameContentService::GAME_JEOPARDY, 'jeopardy'],
]);

it('serves the adsense loader on a fullscreen page', function (): void {
    $this->get('/uz/games/mental-arithmetic')
        ->assertOk()
        ->assertSee(adsenseLoaderSrc(), false);
});

it('drops the loader when the owner turns adsense off', function (): void {
    config(['edugames.ads.adsense.enabled' => false]);

    $this->get('/uz/login')
        ->assertOk()
        ->assertDontSee('adsbygoogle.js', false);
});

it('ships no loader for a publisher id that is not an adsense client', function (?string $clientId): void {
    config(['edugames.ads.adsense.client_id' => $clientId]);

    $this->get('/uz/login')
        ->assertOk()
        ->assertDontSee('adsbygoogle.js', false);
})->with([null, '', '   ', 'pub-8304047016133499', 'ca-pub-', 'ca-pub-abcdefghij', 'ca-pub-8304047016133499 evil.test']);

/**
 * The subscription a paying account holds outranks its free row, so the free grant every
 * account keeps must not read as paid access and strip the loader from the whole site.
 */
it('keeps a paying subscriber ad-free and still serves a free-plan subscriber', function (string $planCode, bool $expectLoader): void {
    $this->seed(PlansSeeder::class);

    $user = User::factory()->create();
    grantingSubscriptionFor($user, $planCode);

    $response = $this->actingAs($user)->get('/uz/pricing')->assertOk();

    $expectLoader
        ? $response->assertSee(adsenseLoaderSrc(), false)
        : $response->assertDontSee('adsbygoogle.js', false);
})->with([
    ['free', true],
    ['plus', false],
    ['premium', false],
    ['vip', false],
]);

it('serves the loader to an account that holds no subscription at all', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/uz/login')->assertRedirect();

    $this->actingAs($user)->get('/uz/profile')
        ->assertOk()
        ->assertSee(adsenseLoaderSrc(), false);
});

/**
 * An absent value fails to the least-privileged sibling: a granting row whose plan code does not
 * resolve is not paid access, so it must not buy an ad-free site for an account that pays nothing.
 */
it('treats a granting subscription with an unresolvable plan code as unpaid', function (): void {
    $this->seed(PlansSeeder::class);

    $user = User::factory()->create();
    $subscription = grantingSubscriptionFor($user, 'premium');

    Plan::query()->whereKey($subscription->plan_id)->update(['code' => '']);

    $this->actingAs($user)->get('/uz/profile')
        ->assertOk()
        ->assertSee(adsenseLoaderSrc(), false);
});

/**
 * The shipped publisher id is read back out of the config file rather than the runtime value this
 * file overrides, so changing one of the two places the publisher is written reddens this case.
 */
it('publishes an ads.txt that names the publisher the config ships', function (): void {
    $shipped = (string) data_get(require base_path('config/edugames.php'), 'ads.adsense.client_id');

    expect($shipped)->toMatch('/^ca-pub-[0-9]{10,20}$/');

    expect(file_exists(public_path('ads.txt')))->toBeTrue();

    expect(trim((string) file_get_contents(public_path('ads.txt'))))
        ->toBe('google.com, '.str_replace('ca-pub-', 'pub-', $shipped).', DIRECT, f08c47fec0942fa0');
});

/**
 * Regression: a single-use credential in the URL is also in the DOM of the page it opens. The
 * reset screen reads the token and the address straight off the query string into hidden inputs,
 * and the unsubscribe page is authorised by its own signature, so no third-party script runs there.
 */
it('ships no loader on a page whose url carries a credential', function (string $url): void {
    $this->get($url)->assertOk()->assertDontSee('adsbygoogle.js', false);
})->with([
    '/uz/forgot-password/reset?token=3b9d4f1c8a2e5d7f&email=learner%40example.test',
    '/uz/login?email=learner%40example.test',
]);

/**
 * The primary reset flow is code-based and carries no parameter, so the route arm is what keeps the
 * loader off the screen where the new password is typed and off the code screen before it.
 */
it('ships no loader on the first auth screen that takes a credential from the visitor', function (): void {
    $this->get('/uz/forgot-password')->assertOk()->assertDontSee('adsbygoogle.js', false);
});

it('ships no loader on any auth route that takes a credential from the visitor', function (string $name): void {
    app()->instance('request', adsRequestOnRoute('/x', $name));

    expect(AdsVisibility::adsenseClientId())->toBe('');
})->with([
    'forgot-password',
    'forgot-password.verify',
    'forgot-password.reset',
    'password.confirm',
    'register.verify',
]);

/**
 * A credential that is a route segment rather than a query value rides the other arm of the guard;
 * the invite and impersonation links are the live routes shaped that way.
 */
it('ships no loader when the credential is a route parameter', function (): void {
    app()->instance('request', adsRequestOnRoute('/uz/organizations/invite/{token}', 'organization.invites.accept', '/uz/organizations/invite/3b9d4f1c8a2e5d7f'));

    expect(AdsVisibility::adsenseClientId())->toBe('');
});

it('ships no loader on the signed unsubscribe page', function (): void {
    $this->seed(PlansSeeder::class);

    $user = User::factory()->create();

    $url = URL::signedRoute('email.unsubscribe', [
        'user' => $user->getKey(),
        'category' => EmailNotificationCategory::Promotions->value,
    ]);

    $this->get($url)->assertOk()->assertDontSee('adsbygoogle.js', false);
});
