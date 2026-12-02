<?php

use App\Http\Middleware\RequireCurrentLegalConsent;
use App\Http\Middleware\RestrictAdminDomain;
use App\Http\Middleware\SetSecurityHeaders;
use App\Models\User;
use App\Providers\Filament\AdminPanelProvider;
use App\Support\AdminSupport;
use Filament\Panel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Route as RoutingRoute;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

uses(RefreshDatabase::class);

const ADMIN_HOST = 'admin.edugames.test';

function onPanelHost(string $path): string
{
    return 'http://'.ADMIN_HOST.$path;
}

function panelHostVerdict(string $routeName): string
{
    $request = Request::create(onPanelHost('/anything'));
    $request->setRouteResolver(fn (): RoutingRoute => (new RoutingRoute('GET', '/anything', []))->name($routeName));

    return (new RestrictAdminDomain)
        ->handle($request, fn (): Response => new Response('reached'))
        ->getContent();
}

/**
 * The panel is registered with `->domain()`, but no route in `routes/web.php` carries a
 * domain constraint, so every public page — checkout included — answered on the panel
 * hostname too. That is a second origin for the same content, outside the pricing and
 * realtime origins the app is configured for.
 */
it('refuses public routes on the panel hostname while serving them on the app hostname', function (): void {
    config(['admin.panel.domain' => ADMIN_HOST]);

    $this->get(onPanelHost('/uz/login'))->assertNotFound();
    $this->get('http://localhost/uz/login')->assertOk();
});

/**
 * The panel is Livewire-driven and Livewire's endpoints are registered in the `web` group,
 * so a blanket refusal on the panel hostname takes the panel down with the public site.
 */
it('exempts livewire route names from the panel-host refusal', function (): void {
    config(['admin.panel.domain' => ADMIN_HOST]);

    expect(panelHostVerdict('default-livewire.update'))->toBe('reached')
        ->and(panelHostVerdict('livewire.upload-file'))->toBe('reached')
        ->and(panelHostVerdict('livewire.preview-file'))->toBe('reached');

    expect(fn (): string => panelHostVerdict('dashboard'))->toThrow(NotFoundHttpException::class);
    expect(fn (): string => panelHostVerdict(''))->toThrow(NotFoundHttpException::class);
});

/**
 * The exemption is keyed on Livewire's own route name, so a rename upstream would take the
 * panel down silently. This is the case that catches it.
 */
it('matches the name livewire actually registers its update endpoint under', function (): void {
    $route = Route::getRoutes()->getByName('default-livewire.update');

    expect($route)->not->toBeNull()
        ->and(preg_match('/(?:^|-)livewire\./', (string) $route->getName()))->toBe(1);
});

/**
 * An absent `ADMIN_DOMAIN` is the single-host layout every existing deployment runs, and
 * it must keep answering everywhere.
 */
it('refuses nothing when no panel domain is configured', function (): void {
    config(['admin.panel.domain' => null]);

    $this->get(onPanelHost('/uz/login'))->assertOk();
    expect(panelHostVerdict('dashboard'))->toBe('reached');
});

it('builds admin links on the panel hostname rather than the current request host', function (): void {
    config([
        'admin.panel.domain' => ADMIN_HOST,
        'admin.panel.path' => 'admin',
        // Forces the Filament lookup to miss, which is the branch a queued job takes when
        // the link is built with no panel route context.
        'admin.panel.id' => 'not-a-registered-panel',
        'app.url' => 'https://edugames.test',
        'app.public_url' => 'https://edugames.test',
    ]);

    expect(AdminSupport::panelUrl())->toBe('https://'.ADMIN_HOST.'/admin')
        ->and(AdminSupport::panelUrl('payments'))->toBe('https://'.ADMIN_HOST.'/admin/payments');
});

it('builds admin links on the panel hostname even though the registered panel has no home route', function (string $panelPath, string $expected): void {
    config([
        'admin.panel.domain' => ADMIN_HOST,
        'admin.panel.path' => $panelPath,
        'app.url' => 'https://edugames.test',
        'app.public_url' => 'https://edugames.test',
    ]);

    expect(AdminSupport::panelUrl())->toBe($expected)
        ->and(AdminSupport::panelUrl('contact-messages/5'))->toBe($expected.'/contact-messages/5');
})->with([
    'root path' => ['', 'https://'.ADMIN_HOST],
    'admin path' => ['admin', 'https://'.ADMIN_HOST.'/admin'],
]);

it('reports a separate panel origin only when the panel host differs from the app host', function (?string $domain, ?string $expected): void {
    config([
        'admin.panel.domain' => $domain,
        'app.url' => 'https://edugames.test',
        'app.public_url' => 'https://edugames.test',
    ]);

    expect(AdminSupport::separatePanelOrigin())->toBe($expected);
})->with([
    'own host' => [ADMIN_HOST, 'https://'.ADMIN_HOST],
    'same host as the app' => ['edugames.test', null],
    'no panel domain' => [null, null],
]);

it('falls back to the app host for admin links when no panel domain is set', function (): void {
    config([
        'admin.panel.domain' => null,
        'admin.panel.path' => 'admin',
        'admin.panel.id' => 'not-a-registered-panel',
        'app.url' => 'https://edugames.test',
        'app.public_url' => null,
    ]);

    expect(AdminSupport::panelUrl('payments'))->toBe('https://edugames.test/admin/payments');
});

it('lets the panel load its own media routes on the panel hostname', function (): void {
    config(['admin.panel.domain' => ADMIN_HOST]);

    expect(panelHostVerdict('media.images.show'))->toBe('reached')
        ->and(panelHostVerdict('admin.users.avatar'))->toBe('reached')
        ->and(panelHostVerdict('support.attachments.show'))->toBe('reached');

    expect(fn (): string => panelHostVerdict('support.show'))->toThrow(NotFoundHttpException::class);
});

it('identifies a panel request by its host once the panel has a hostname of its own', function (): void {
    config(['admin.panel.domain' => ADMIN_HOST, 'admin.panel.path' => '']);

    expect(AdminSupport::isPanelRequest(Request::create(onPanelHost('/users'))))->toBeTrue()
        ->and(AdminSupport::isPanelRequest(Request::create(onPanelHost('/'))))->toBeTrue()
        ->and(AdminSupport::isPanelRequest(Request::create('http://localhost/users')))->toBeFalse()
        ->and(AdminSupport::isPanelRequest(Request::create('http://localhost/admin')))->toBeFalse();
});

it('identifies a panel request by its path on a single-host layout', function (): void {
    config(['admin.panel.domain' => null, 'admin.panel.path' => 'admin']);

    expect(AdminSupport::isPanelRequest(Request::create('http://localhost/admin')))->toBeTrue()
        ->and(AdminSupport::isPanelRequest(Request::create('http://localhost/admin/users')))->toBeTrue()
        ->and(AdminSupport::isPanelRequest(Request::create('http://localhost/administrators')))->toBeFalse()
        ->and(AdminSupport::isPanelRequest(Request::create('http://localhost/uz')))->toBeFalse();
});

it('serves the panel policy at the root of the panel hostname', function (): void {
    $policy = fn (string $url): string => (string) preg_replace("/'nonce-[^']+'/", "'nonce'", (string) app(SetSecurityHeaders::class)
        ->handle(Request::create($url), fn (): Response => new Response)
        ->headers->get('Content-Security-Policy'));

    config(['admin.panel.domain' => null, 'admin.panel.path' => 'admin']);
    $panelPolicy = $policy('http://localhost/admin/users');
    $publicPolicy = $policy('http://localhost/uz');

    config(['admin.panel.domain' => ADMIN_HOST, 'admin.panel.path' => '']);

    expect($policy(onPanelHost('/users')))->toBe($panelPolicy)
        ->and($policy('http://localhost/uz'))->toBe($publicPolicy.' http://'.ADMIN_HOST)
        ->and($panelPolicy)->not->toBe($publicPolicy);
});

it('never sends a root-path panel request to the consent screen', function (): void {
    config([
        'admin.panel.domain' => ADMIN_HOST,
        'admin.panel.path' => '',
        'legal.reconsent.frozen' => false,
        'legal.reconsent.enabled' => true,
        'legal.reconsent.percentage' => 100,
    ]);

    $request = Request::create(onPanelHost('/settings'));
    $user = User::factory()->create();
    $request->setUserResolver(fn (): User => $user);

    $response = app(RequireCurrentLegalConsent::class)->handle($request, fn (): Response => new Response('reached'));

    expect($response->getContent())->toBe('reached');
});

it('refuses an empty panel path without a panel hostname', function (): void {
    config(['admin.panel.domain' => null, 'admin.panel.path' => '']);

    expect(fn () => (new AdminPanelProvider(app()))->panel(Panel::make()))
        ->toThrow(RuntimeException::class, 'ADMIN_PATH may be empty only when ADMIN_DOMAIN is set.');
});
