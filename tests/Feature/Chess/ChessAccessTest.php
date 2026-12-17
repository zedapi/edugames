<?php

require_once __DIR__.'/Support.php';

use App\Models\User;
use App\Providers\AppServiceProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function chessPagePaths(): array
{
    $uuid = '5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f';

    return [
        '/uz/games/chess',
        '/uz/games/chess/ratings',
        '/uz/games/chess/bot',
        '/uz/games/chess/play',
        '/uz/games/chess/game/'.$uuid,
        '/uz/games/chess/learn',
        '/uz/games/chess/learn/rook',
        '/uz/games/chess/arena',
        '/uz/games/chess/arena/'.$uuid,
        '/uz/games/chess/history',
    ];
}

function chessAuthPaths(): array
{
    return array_values(array_filter(chessPagePaths(), fn (string $path): bool => ! in_array($path, ['/uz/games/chess', '/uz/games/chess/ratings'], true)));
}

it('answers 404 on every chess page to a guest while the flag is off', function (string $path): void {
    $this->get($path)->assertNotFound();
})->with(fn () => chessPagePaths());

it('answers 404 on every chess page to a signed-in user while the flag is off', function (string $path): void {
    $this->actingAs(User::factory()->create())->get($path)->assertNotFound();
})->with(fn () => chessPagePaths());

it('answers 404 on every chess json route while the flag is off', function (): void {
    $user = User::factory()->create();
    $uuid = '5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f';

    foreach ([$user, null] as $viewer) {
        $client = $viewer ? $this->actingAs($viewer) : $this;
        $client->postJson('/api/chess/token')->assertNotFound();
        $client->postJson('/api/chess/bot-games', ['level' => 1, 'color' => 'white'])->assertNotFound();
        $client->postJson('/api/chess/lessons/rook')->assertNotFound();
        $client->postJson('/api/chess/games/'.$uuid.'/report', ['reason' => 'other'])->assertNotFound();
        $client->getJson('/api/chess/blocks')->assertNotFound();
        $client->postJson('/api/chess/blocks/100002')->assertNotFound();
        $client->deleteJson('/api/chess/blocks/100002')->assertNotFound();
    }

    $secret = ['X-Chess-Secret' => 'whatever'];
    $this->getJson('/api/chess/internal/arenas', $secret)->assertNotFound();
    $this->getJson('/api/chess/internal/arenas/'.$uuid.'/standings', $secret)->assertNotFound();
    $this->postJson('/api/chess/internal/results', [], $secret)->assertNotFound();
});

it('keeps chess out of the catalogue, the sitemap and the admin statistics while the flag is off', function (): void {
    expect(config('games.catalog'))->toHaveCount(15)
        ->and(array_key_exists('chess', config('games.catalog')))->toBeFalse();

    $sitemap = $this->get('/sitemap.xml')->assertOk()->getContent();
    expect($sitemap)->not->toContain('/games/chess');

    $service = app(App\Services\Admin\AdminDashboardAnalyticsService::class);
    expect($service->freeGameKeys())->not->toContain('chess');
});

it('lists chess in the sitemap and the admin statistics once the flag is on', function (): void {
    chessEnable();
    Illuminate\Support\Facades\Cache::forget('sitemap.xml');

    $sitemap = $this->get('/sitemap.xml')->assertOk()->getContent();
    expect($sitemap)->toContain('/uz/games/chess<')
        ->and($sitemap)->toContain('/uz/games/chess/ratings<');

    expect(app(App\Services\Admin\AdminDashboardAnalyticsService::class)->freeGameKeys())->toContain('chess');
});

it('serves the public hub and the ratings to a guest while the flag is on', function (): void {
    chessEnable();

    $this->get('/uz/games/chess')->assertOk();
    $this->get('/uz/games/chess/ratings')->assertOk();
});

it('sends a guest from every auth route to sign-in and remembers the address', function (string $path): void {
    chessEnable();

    $response = $this->get($path);

    $response->assertRedirect('/uz/login');
    expect(session('url.intended'))->toBe('http://localhost'.$path);
})->with(fn () => chessAuthPaths());

it('sends a guest from every auth json route to a 401', function (): void {
    chessEnable();

    $this->postJson('/api/chess/token')->assertUnauthorized();
    $this->postJson('/api/chess/bot-games', ['level' => 1, 'color' => 'white'])->assertUnauthorized();
    $this->postJson('/api/chess/lessons/rook')->assertUnauthorized();
    $this->postJson('/api/chess/games/5e8f6f0c-3b1a-4c1d-8a77-9a8b7c6d5e4f/report', ['reason' => 'other'])->assertUnauthorized();
    $this->getJson('/api/chess/blocks')->assertUnauthorized();
    $this->postJson('/api/chess/blocks/100002')->assertUnauthorized();
    $this->deleteJson('/api/chess/blocks/100002')->assertUnauthorized();
});

it('redirects play to the hub keeping code, control and challenge only', function (): void {
    chessEnable();

    $this->actingAs(User::factory()->create())
        ->get('/uz/games/chess/play?code=123456&control=5%2B3&challenge=100012&utm=x&q[]=1')
        ->assertRedirect('/uz/games/chess?code=123456&control=5%2B3&challenge=100012');
});

it('keeps the query of the play address through sign-in', function (): void {
    chessEnable();

    $this->get('/uz/games/chess/play?code=123456')->assertRedirect('/uz/login');

    expect(session('url.intended'))->toBe('http://localhost/uz/games/chess/play?code=123456');
});

it('refuses the internal routes without the secret, with a wrong secret and from a foreign address', function (): void {
    chessEnable();

    $this->getJson('/api/chess/internal/arenas')->assertForbidden();
    $this->getJson('/api/chess/internal/arenas', ['X-Chess-Secret' => 'wrong'])->assertForbidden();
    $this->postJson('/api/chess/internal/results', chessResultPayload())->assertForbidden();

    config()->set('chess.internal_allowlist', '10.9.9.9');
    $this->getJson('/api/chess/internal/arenas', chessInternalHeaders())->assertForbidden();

    config()->set('chess.internal_allowlist', '127.0.0.1');
    $this->getJson('/api/chess/internal/arenas', chessInternalHeaders())->assertOk();
});

it('refuses an empty configured secret instead of accepting an empty header', function (): void {
    chessEnable();
    config()->set('chess.internal_secret', '');

    $this->getJson('/api/chess/internal/arenas', ['X-Chess-Secret' => ''])->assertForbidden();
});

function chessProductionGuard(array $overrides = []): void
{
    app()->detectEnvironment(fn (): string => 'production');
    config()->set(array_merge([
        'app.debug' => false,
        'app.url' => 'https://edugames.example.test',
        'app.public_url' => null,
        'app.trusted_proxies' => '127.0.0.1',
        'edugames.payments.allow_fake_seeding' => false,
        'session.encrypt' => true,
        'session.secure' => true,
        'session.driver' => 'database',
        'session.connection' => null,
        'edugames.mail.http_verify' => true,
        'mail.default' => 'smtp',
        'edugames.openai.http_verify' => true,
        'edugames.media.cdn.enabled' => false,
        'reverb.apps.apps.0.allowed_origins' => ['https://edugames.example.test'],
        'edugames.game_online.token_secret' => str_repeat('a', 64),
        'edugames.game_online.internal_secret' => str_repeat('b', 64),
        'edugames.online_quiz.token_secret' => str_repeat('c', 64),
        'edugames.notifications.browser_push.enabled' => false,
        'edugames.notifications.telegram.enabled' => false,
        'logging.default' => 'stack',
        'logging.channels.stack.channels' => ['daily'],
        'logging.channels.daily.level' => 'warning',
        'chess.enabled' => false,
        'chess.token_secret' => null,
        'chess.internal_secret' => null,
    ], $overrides));

    (new ReflectionMethod(AppServiceProvider::class, 'enforceProductionSecurityConfig'))->invoke(new AppServiceProvider(app()));
}

afterEach(function (): void {
    app()->detectEnvironment(fn (): string => 'testing');
});

it('boots production with the chess secrets absent while the flag is off', function (): void {
    chessProductionGuard();

    expect(true)->toBeTrue();
});

it('refuses to boot production with the flag on and a chess secret absent', function (array $overrides): void {
    expect(fn () => chessProductionGuard(['chess.enabled' => true, ...$overrides]))->toThrow(RuntimeException::class);
})->with([
    'both absent' => [[]],
    'token absent' => [['chess.internal_secret' => str_repeat('e', 40)]],
    'internal absent' => [['chess.token_secret' => str_repeat('d', 40)]],
    'token too short' => [['chess.token_secret' => 'short', 'chess.internal_secret' => str_repeat('e', 40)]],
    'placeholder' => [['chess.token_secret' => 'change-me-'.str_repeat('d', 40), 'chess.internal_secret' => str_repeat('e', 40)]],
    'equal to each other' => [['chess.token_secret' => str_repeat('d', 40), 'chess.internal_secret' => str_repeat('d', 40)]],
    'equal to the game secret' => [['chess.token_secret' => str_repeat('a', 64), 'chess.internal_secret' => str_repeat('e', 40)]],
    'equal to the quiz secret' => [['chess.token_secret' => str_repeat('d', 40), 'chess.internal_secret' => str_repeat('c', 64)]],
]);

it('boots production with the flag on and two distinct strong secrets', function (): void {
    chessProductionGuard(['chess.enabled' => true, 'chess.token_secret' => str_repeat('d', 40), 'chess.internal_secret' => str_repeat('e', 40)]);

    expect(true)->toBeTrue();
});
