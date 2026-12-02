<?php

use App\Models\User;
use App\Models\UserAuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/**
 * POST, not GET: routes/web.php ends in a legacy-redirect catch-all `GET /{path}`
 * that would answer these probes before the test route is reached.
 */
function denialRoutes(): void
{
    Route::post('/denial-probe', fn () => abort(403))->middleware('web');
    Route::post('/denial-throttle', fn () => response('ok'))->middleware(['web', 'throttle:1,1']);
}

it('audits an authorization denial with the status the caller received', function (): void {
    denialRoutes();

    $user = User::factory()->create();

    $this->actingAs($user)->post('/denial-probe')->assertForbidden();

    $log = UserAuditLog::query()
        ->where('user_id', $user->getKey())
        ->where('action', 'security.authorization.denied')
        ->firstOrFail();

    expect($log->status_code)->toBe(403)
        ->and($log->path)->toBe('denial-probe')
        ->and($log->metadata)->toMatchArray(['result' => 'denied']);
});

it('audits a rate limit rejection', function (): void {
    denialRoutes();

    $user = User::factory()->create();

    $this->actingAs($user)->post('/denial-throttle')->assertOk();
    $this->actingAs($user)->post('/denial-throttle')->assertStatus(429);

    $log = UserAuditLog::query()
        ->where('user_id', $user->getKey())
        ->where('action', 'security.rate_limit.exceeded')
        ->firstOrFail();

    expect($log->status_code)->toBe(429);
});

it('does not audit a denial for a guest', function (): void {
    denialRoutes();

    $this->post('/denial-probe')->assertForbidden();

    expect(UserAuditLog::query()->count())->toBe(0);
});

it('records a repeated denial on the same route once an hour', function (): void {
    denialRoutes();

    $user = User::factory()->create();

    foreach (range(1, 25) as $ignored) {
        $this->actingAs($user)->post('/denial-probe')->assertForbidden();
    }

    expect(UserAuditLog::query()->where('user_id', $user->getKey())->count())->toBe(1);
});

it('caps distinct denials so a route scan cannot flood the audit trail', function (): void {
    $user = User::factory()->create();

    foreach (range(1, 25) as $index) {
        Route::post("/denial-scan-{$index}", fn () => abort(403))->middleware('web');
        $this->actingAs($user)->post("/denial-scan-{$index}")->assertForbidden();
    }

    expect(UserAuditLog::query()->where('user_id', $user->getKey())->count())->toBe(20);
});

it('leaves a successful request unaudited', function (): void {
    denialRoutes();

    $user = User::factory()->create();

    $this->actingAs($user)->post('/denial-throttle')->assertOk();

    expect(UserAuditLog::query()->count())->toBe(0);
});
