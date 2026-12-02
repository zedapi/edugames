<?php

use App\Models\User;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;

uses(RefreshDatabase::class);

function expiredCsrfResponse(string $uri, ?User $user = null, array $server = [])
{
    $request = Request::create($uri, 'POST', [], [], [], $server);
    $session = app('session.store');
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn () => $user);

    $route = app('router')->getRoutes()->match($request);
    $request->setRouteResolver(static fn () => $route);

    return [app(ExceptionHandler::class)->render($request, new TokenMismatchException), $session];
}

it('returns a signed-in user to the page they acted from instead of the 419 dead end', function () {
    $user = User::factory()->create();

    [$response, $session] = expiredCsrfResponse('/uz/notifications/mark-all-read', $user, [
        'HTTP_REFERER' => 'http://localhost/uz/notifications',
    ]);

    // Rendering 419 for a POST endpoint strands the browser: reloading re-posts the dead token.
    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toBe('http://localhost/uz/notifications')
        ->and($session->get('warning'))->toBe(__('auth.messages.session_expired'));
});

it('sends an expired guest post to the localized login page', function () {
    [$response, $session] = expiredCsrfResponse('/uz/notifications/mark-all-read');

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toContain('/uz/login')
        ->and($session->get('warning'))->toBe(__('auth.messages.session_expired'));
});

it('ignores an off-site referer when recovering an expired post', function () {
    $user = User::factory()->create();

    [$response] = expiredCsrfResponse('/uz/notifications/mark-all-read', $user, [
        'HTTP_REFERER' => 'https://attacker.example/uz/notifications',
    ]);

    expect($response->headers->get('Location'))->not->toContain('attacker.example')
        ->and($response->headers->get('Location'))->toContain('/uz');
});

it('signs the caller out before reporting a sign-out from a dead session', function () {
    $user = User::factory()->create(['remember_token' => 'live-recaller-token']);

    $this->actingAs($user);

    $request = Request::create('/uz/logout', 'POST');
    $session = app('session.store');
    $session->start();
    $request->setLaravelSession($session);
    $request->setUserResolver(static fn () => auth()->user());

    $route = app('router')->getRoutes()->match($request);
    $request->setRouteResolver(static fn () => $route);

    $response = app(ExceptionHandler::class)->render($request, new TokenMismatchException);

    expect($response->getStatusCode())->toBe(302)
        ->and($response->headers->get('Location'))->toContain('/uz/login')
        ->and($session->get('status'))->toBe(__('auth.messages.logged_out'))
        // The recaller is what re-authenticates the next request, so a reported
        // sign-out that leaves it valid has not signed anybody out.
        ->and($user->fresh()->remember_token)->not->toBe('live-recaller-token')
        ->and(auth()->check())->toBeFalse();
});

it('keeps the 419 status for json callers so the client can refresh its token', function () {
    $user = User::factory()->create();

    [$response] = expiredCsrfResponse('/uz/notifications/mark-all-read', $user, [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_REQUESTED_WITH' => 'XMLHttpRequest',
    ]);

    expect($response->getStatusCode())->toBe(419);
});
