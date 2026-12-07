<?php

use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Auth\IpLocationService;
use App\Services\Games\CreationGate;
use App\Support\GameCreationLog;
use App\Support\RequestCountry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\NullHandler;

uses(RefreshDatabase::class);

function gcceResolveCountryAs(?string $code): void
{
    app()->instance(IpLocationService::class, new class($code) extends IpLocationService
    {
        public function __construct(private readonly ?string $code) {}

        public function details(string $ipAddress): array
        {
            return ['country_code' => $this->code];
        }
    });

    app()->forgetInstance(RequestCountry::class);
    request()->server->set('REMOTE_ADDR', '203.0.113.7');
}

/** @return array<int, array<string, mixed>> */
function gcceCapture(Closure $callback): array
{
    config()->set('logging.channels.gcce_capture', [
        'driver' => 'monolog',
        'handler' => NullHandler::class,
        'level' => 'debug',
    ]);
    Log::setDefaultDriver('gcce_capture');

    $lines = [];
    Event::listen(MessageLogged::class, function (MessageLogged $event) use (&$lines): void {
        $lines[] = ['message' => $event->message, 'context' => $event->context];
    });

    $callback();

    return $lines;
}

function gcceEvents(): object
{
    $spy = new class
    {
        /** @var list<array{0: string, 1: int|null, 2: string|null}> */
        public array $recorded = [];
    };

    app()->instance(DailyAnalyticsService::class, new class($spy) extends DailyAnalyticsService
    {
        public function __construct(private readonly object $spy)
        {
            parent::__construct(app(RequestCountry::class), app(App\Support\GuestNetworkExclusions::class));
        }

        public function recordUserEvent(
            string $eventKey,
            ?Illuminate\Contracts\Auth\Authenticatable $user = null,
            ?string $contextKey = null,
            int $count = 1,
        ): void {
            $this->spy->recorded[] = [$eventKey, $user === null ? null : (int) $user->getAuthIdentifier(), $contextKey];
        }
    });

    return $spy;
}

it('logs the resolved country and hands the gate event to the analytics store', function (): void {
    gcceResolveCountryAs('us');
    $events = gcceEvents();
    $user = User::factory()->create();
    $gate = new CreationGate('tug_of_war', false, true, CreationGate::REASON_FREE_SCOPED_USED, 0, null, null, [], 'free');

    $lines = gcceCapture(fn () => GameCreationLog::gateShown($gate, $user));

    expect($lines)->toHaveCount(1)
        ->and($lines[0]['message'])->toBe('games.create_gate_shown')
        ->and($lines[0]['context']['country'])->toBe('US')
        ->and($lines[0]['context']['game_key'])->toBe('tug_of_war')
        ->and($lines[0]['context']['user_id'])->toBe((int) $user->getKey())
        ->and($events->recorded)->toBe([
            [DailyAnalyticsService::EVENT_CREATE_GATE_SHOWN, (int) $user->getKey(), 'free_scoped_used|tug_of_war'],
        ]);
});

it('logs the resolved country and the event for a refusal', function (): void {
    gcceResolveCountryAs('hk');
    $events = gcceEvents();
    $user = User::factory()->create();

    $lines = gcceCapture(fn () => GameCreationLog::refused(CreationGate::REASON_MONTHLY_EXHAUSTED, 'jeopardy', 'free', $user));

    expect($lines[0]['context']['country'])->toBe('HK')
        ->and($events->recorded)->toBe([
            [DailyAnalyticsService::EVENT_CREATE_REFUSED, (int) $user->getKey(), 'monthly_exhausted|jeopardy'],
        ]);
});

it('records an unresolved country as empty rather than guessing', function (): void {
    gcceResolveCountryAs(null);
    gcceEvents();
    $user = User::factory()->create();

    $lines = gcceCapture(fn () => GameCreationLog::refused(GameCreationLog::REASON_BUSY, 'jeopardy', 'free', $user));

    expect($lines[0]['context']['country'])->toBe('');
});

it('still logs the refusal when the analytics store throws', function (): void {
    gcceResolveCountryAs('uz');

    app()->instance(DailyAnalyticsService::class, new class extends DailyAnalyticsService
    {
        public function __construct()
        {
            parent::__construct(app(RequestCountry::class), app(App\Support\GuestNetworkExclusions::class));
        }

        public function recordUserEvent(
            string $eventKey,
            ?Illuminate\Contracts\Auth\Authenticatable $user = null,
            ?string $contextKey = null,
            int $count = 1,
        ): void {
            throw new RuntimeException('redis down');
        }
    });

    $user = User::factory()->create();

    $lines = gcceCapture(fn () => GameCreationLog::refused(CreationGate::REASON_FAIR_USE, 'jeopardy', 'free', $user));

    expect(collect($lines)->pluck('message')->all())->toBe(['games.create_refused', 'games.create_event_not_recorded'])
        ->and($lines[0]['context']['country'])->toBe('UZ')
        ->and($lines[1]['context']['reason'])->toBe(RuntimeException::class);
});

it('names the failure by class and never writes the driver message into the log', function (): void {
    gcceResolveCountryAs('uz');

    app()->instance(DailyAnalyticsService::class, new class extends DailyAnalyticsService
    {
        public function __construct()
        {
            parent::__construct(app(RequestCountry::class), app(App\Support\GuestNetworkExclusions::class));
        }

        public function recordUserEvent(
            string $eventKey,
            ?Illuminate\Contracts\Auth\Authenticatable $user = null,
            ?string $contextKey = null,
            int $count = 1,
        ): void {
            throw new RuntimeException('SQLSTATE[HY000]: user 145733 country UZ');
        }
    });

    $user = User::factory()->create();

    $lines = gcceCapture(fn () => GameCreationLog::refused(CreationGate::REASON_FAIR_USE, 'jeopardy', 'free', $user));

    expect($lines[1]['context']['reason'])->toBe(RuntimeException::class)
        ->and(json_encode($lines[1]['context']))->not->toContain('145733');
});

it('leaves the logged country unresolved while an admin impersonates the user', function (): void {
    gcceResolveCountryAs('uz');

    $user = User::factory()->create();
    $admin = User::factory()->create();

    $session = app('session')->driver();
    $session->start();
    $session->put(AdminImpersonationService::SESSION_IMPERSONATOR_ID, $admin->getKey());
    request()->setLaravelSession($session);

    $lines = gcceCapture(fn () => GameCreationLog::refused(CreationGate::REASON_FAIR_USE, 'jeopardy', 'free', $user));

    expect($lines[0]['context']['country'])->toBe(RequestCountry::UNRESOLVED);

    $session->forget(AdminImpersonationService::SESSION_IMPERSONATOR_ID);

    $after = gcceCapture(fn () => GameCreationLog::refused(CreationGate::REASON_FAIR_USE, 'jeopardy', 'free', $user));

    expect($after[0]['context']['country'])->toBe('UZ');
});

it('keeps a validation error and a concurrent save out of the monetisation funnel', function (): void {
    gcceResolveCountryAs('uz');
    $events = gcceEvents();
    $user = User::factory()->create();

    $lines = gcceCapture(function () use ($user): void {
        GameCreationLog::refused(GameCreationLog::REASON_VALIDATION, 'tug_of_war', 'free', $user, ['title']);
        GameCreationLog::refused(GameCreationLog::REASON_BUSY, 'tug_of_war', 'free', $user);
    });

    expect(collect($lines)->pluck('message')->all())->toBe(['games.create_refused', 'games.create_refused'])
        ->and($lines[0]['context']['fields'])->toBe(['title'])
        ->and($events->recorded)->toBe([]);
});

it('records every creation-gate reason as a refusal step', function (string $reason): void {
    gcceResolveCountryAs('uz');
    $events = gcceEvents();
    $user = User::factory()->create();

    gcceCapture(fn () => GameCreationLog::refused($reason, 'baraban', 'free', $user));

    expect($events->recorded)->toBe([
        [DailyAnalyticsService::EVENT_CREATE_REFUSED, (int) $user->getKey(), $reason.'|baraban'],
    ]);
})->with(CreationGate::REFUSAL_REASONS);
