<?php

use App\Models\AdminAuditLog;
use App\Models\User;
use App\Services\Auth\AdminImpersonationService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Cache\CacheManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('admin.impersonation.administrator_actor_id', 9_999_999);
});

const HANDOFF_PANEL_HOST = 'admin.edugames.test';

function splitHostLayout(): void
{
    config([
        'admin.panel.domain' => HANDOFF_PANEL_HOST,
        'app.url' => 'http://localhost',
        'app.public_url' => 'http://localhost',
    ]);
}

/**
 * @return array{0: User, 1: User}
 */
function handoffActors(): array
{
    test()->seed(RolesAndPermissionsSeeder::class);

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));

    return [$superadmin, User::factory()->create(['email_verified_at' => now()])];
}

function issuedHandoffToken(User $superadmin, User $target, ?string $returnUrl = null): string
{
    $url = app(AdminImpersonationService::class)->start(
        Request::create('http://'.HANDOFF_PANEL_HOST.'/admin/users/'.$target->getKey()),
        $superadmin,
        $target,
        $returnUrl,
    );

    expect($url)->toStartWith('http://localhost/impersonation/enter/');

    return basename(parse_url($url, PHP_URL_PATH));
}

/**
 * The panel session belongs to the panel hostname, so logging the target in there would
 * never reach the public site. Nothing may be granted at issue time.
 */
it('issues a handoff url and grants nothing on the panel hostname', function (): void {
    splitHostLayout();
    [$superadmin, $target] = handoffActors();

    issuedHandoffToken($superadmin, $target);

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(AdminAuditLog::query()->where('action', 'user.impersonation_started')->exists())->toBeFalse();
});

it('grants the impersonation once the token is redeemed on the app host', function (): void {
    splitHostLayout();
    [$superadmin, $target] = handoffActors();

    $token = issuedHandoffToken($superadmin, $target);

    $this->get('/impersonation/enter/'.$token)->assertRedirectContains('/dashboard');

    expect(Auth::guard('web')->id())->toBe($target->getKey())
        ->and(session(AdminImpersonationService::SESSION_IMPERSONATOR_ID))->toBe($superadmin->getKey())
        ->and(AdminAuditLog::query()
            ->where('action', 'user.impersonation_started')
            ->where('actor_user_id', $superadmin->getKey())
            ->where('target_user_id', $target->getKey())
            ->exists())->toBeTrue();
});

it('refuses a token that has already been redeemed', function (): void {
    splitHostLayout();
    [$superadmin, $target] = handoffActors();

    $token = issuedHandoffToken($superadmin, $target);

    $this->get('/impersonation/enter/'.$token)->assertRedirect();

    $this->flushSession();
    Auth::guard('web')->logout();

    $this->get('/impersonation/enter/'.$token)->assertNotFound();

    expect(Auth::guard('web')->check())->toBeFalse();
});

it('refuses a token the cache no longer holds', function (): void {
    splitHostLayout();
    [$superadmin, $target] = handoffActors();

    $token = issuedHandoffToken($superadmin, $target);
    Cache::flush();

    $this->get('/impersonation/enter/'.$token)->assertNotFound();

    expect(Auth::guard('web')->check())->toBeFalse();
});

it('refuses a token nobody issued', function (): void {
    splitHostLayout();
    handoffActors();

    $this->get('/impersonation/enter/'.str_repeat('a', 64))->assertNotFound();

    expect(Auth::guard('web')->check())->toBeFalse();
});

/**
 * The redeeming request carries no panel session, so the role it was issued under is not
 * evidence of the role held now. A revoked superadmin may not still cash the token in.
 */
it('re-checks the role at redemption rather than trusting the issued token', function (): void {
    splitHostLayout();
    [$superadmin, $target] = handoffActors();

    $token = issuedHandoffToken($superadmin, $target);
    $superadmin->syncRoles([]);

    Log::spy();

    $this->get('/impersonation/enter/'.$token)->assertForbidden();

    Log::shouldHaveReceived('error')
        ->withArgs(function (string $message, array $context) use ($token): bool {
            $encoded = (string) json_encode($context);

            return $message === 'admin.impersonation.handoff_refused'
                && ($context['reason'] ?? null) === 'authorization'
                && ! str_contains($encoded, $token)
                && ! str_contains($encoded, hash('sha256', $token));
        })
        ->once();

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(AdminAuditLog::query()->where('action', 'user.impersonation_started')->exists())->toBeFalse();
});

/**
 * `normalizeReturnUrl()` neutralised an off-panel return url by its path alone. Once the
 * panel has a hostname, any host can carry an `/admin` path, so the host decides too.
 */
it('neutralises a return url carrying the panel path on a foreign host', function (): void {
    splitHostLayout();
    [$superadmin, $target] = handoffActors();

    $request = Request::create('/uz/impersonation/leave', 'POST');
    $request->setLaravelSession(app('session.store'));
    app('session.store')->start();

    Auth::guard('web')->login($target);
    $request->setUserResolver(fn () => Auth::guard('web')->user());
    $request->session()->put(impersonationSession($superadmin, $target, [
        'admin.impersonation_return_url' => 'https://evil.example.com/admin/users/1',
    ]));

    $redirect = app(AdminImpersonationService::class)->stop($request);

    expect($redirect)->toBe('http://'.HANDOFF_PANEL_HOST.'/'.trim((string) config('admin.panel.path'), '/'));
});

it('keeps a return url on the root-path panel hostname and drops one on a foreign host', function (): void {
    splitHostLayout();
    config(['admin.panel.path' => '']);
    [$superadmin, $target] = handoffActors();

    $leave = function (string $returnUrl) use ($superadmin, $target): string {
        $request = Request::create('/uz/impersonation/leave', 'POST');
        $request->setLaravelSession(app('session.store'));
        app('session.store')->start();

        Auth::guard('web')->login($target);
        $request->setUserResolver(fn () => Auth::guard('web')->user());
        $request->session()->put(impersonationSession($superadmin, $target, [
            'admin.impersonation_return_url' => $returnUrl,
        ]));

        return app(AdminImpersonationService::class)->stop($request);
    };

    expect($leave('http://'.HANDOFF_PANEL_HOST.'/users/'.$target->getKey()))->toBe('http://'.HANDOFF_PANEL_HOST.'/users/'.$target->getKey())
        ->and($leave('https://evil.example.com/users/1'))->not->toContain('evil.example.com');
});

/**
 * Every existing deployment runs one hostname, where the panel session is the public
 * session and the grant needs no handoff at all.
 */
it('grants directly and issues no token on a single-host layout', function (): void {
    config(['admin.panel.domain' => null]);

    expect(AdminImpersonationService::needsCrossHostHandoff())->toBeFalse();

    [$superadmin, $target] = handoffActors();

    $request = Request::create('/admin/users/'.$target->getKey());
    $request->setLaravelSession(app('session.store'));
    app('session.store')->start();

    $redirect = app(AdminImpersonationService::class)->start($request, $superadmin, $target);

    expect($redirect)->toContain('/dashboard')
        ->and(Auth::guard('web')->id())->toBe($target->getKey());
});

/**
 * A refused redemption is the probe signal: a production `LOG_LEVEL` above warning drops
 * warnings, so the refusal is recorded at error level, and never with token material.
 */
it('records a refused handoff redemption at error level without token material', function (): void {
    splitHostLayout();
    handoffActors();

    Log::spy();

    $token = str_repeat('b', 64);

    $this->get('/impersonation/enter/'.$token)->assertNotFound();

    Log::shouldHaveReceived('error')
        ->withArgs(function (string $message, array $context) use ($token): bool {
            $encoded = (string) json_encode($context);

            return $message === 'admin.impersonation.handoff_refused'
                && ! str_contains($encoded, $token)
                && ! str_contains($encoded, hash('sha256', $token));
        })
        ->once();
});

it('refuses a redemption while another request holds the consume lock', function (): void {
    splitHostLayout();
    [$superadmin, $target] = handoffActors();

    $token = issuedHandoffToken($superadmin, $target);
    $key = 'admin.impersonation.handoff:'.hash('sha256', $token);
    $lock = Cache::lock($key.':lock', 60);

    expect($lock->get())->toBeTrue();

    Log::spy();

    $this->get('/impersonation/enter/'.$token)->assertNotFound();

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context): bool => $message === 'admin.impersonation.handoff_refused'
            && ($context['reason'] ?? null) === 'concurrent_redemption')
        ->once();

    expect(Auth::guard('web')->check())->toBeFalse()
        ->and(Cache::get($key))->toBeArray()
        ->and(AdminAuditLog::query()->where('action', 'user.impersonation_started')->exists())->toBeFalse();

    $lock->release();
});

/**
 * The lock exists to make the redemption single-use, and only the get+pull bracket does
 * that: releasing before the payload is pulled leaves a window in which a second request
 * pulls the same token. The order is observed by competing for the lock from inside the
 * pull itself.
 */
it('still holds the consume lock at the moment the handoff payload is pulled', function (): void {
    splitHostLayout();
    [$superadmin, $target] = handoffActors();

    $token = issuedHandoffToken($superadmin, $target);
    $key = 'admin.impersonation.handoff:'.hash('sha256', $token);
    $cache = app('cache');

    $observer = new class(app(), $cache, $key) extends CacheManager
    {
        public bool $pulled = false;

        public ?bool $lockFreeDuringPull = null;

        public function __construct($app, private readonly CacheManager $inner, private readonly string $watched)
        {
            parent::__construct($app);
        }

        public function store($name = null)
        {
            return $this->inner->store($name);
        }

        public function pull($key, $default = null)
        {
            if ($key === $this->watched) {
                $this->pulled = true;
                $competitor = $this->inner->lock($this->watched.':lock', 60);
                $this->lockFreeDuringPull = $competitor->get();

                if ($this->lockFreeDuringPull) {
                    $competitor->release();
                }
            }

            return $this->inner->store()->pull($key, $default);
        }
    };

    Cache::swap($observer);

    try {
        $this->get('/impersonation/enter/'.$token)->assertRedirectContains('/dashboard');
    } finally {
        Cache::swap($cache);
    }

    expect($observer->pulled)->toBeTrue()
        ->and($observer->lockFreeDuringPull)->toBeFalse()
        ->and(Auth::guard('web')->id())->toBe($target->getKey());
});

it('admits a new handoff into a browser whose previous impersonation ran out', function (): void {
    splitHostLayout();
    [$superadmin, $target] = handoffActors();

    $this->get('/impersonation/enter/'.issuedHandoffToken($superadmin, $target))->assertRedirectContains('/dashboard');
    $this->travel(61)->minutes();

    $next = User::factory()->create(['email_verified_at' => now()]);

    $this->get('/impersonation/enter/'.issuedHandoffToken($superadmin, $next))->assertRedirectContains('/dashboard');
    $this->get('/uz/dashboard')->assertOk();

    expect(Auth::guard('web')->id())->toBe($next->getKey());
});
