<?php

use App\Services\Home\HomeCardExperiment;
use App\Support\GuestBinding;
use App\Support\HomeCards;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Http\Request;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Monolog\Handler\NullHandler;

beforeEach(function (): void {
    config([
        'edugames.analytics.visitor_cookie_enabled' => true,
        'home.cards.layout' => 'daily',
        'home.cards.enabled' => true,
        'home.cards.experiment.id' => 'five-games-test',
        'home.cards.experiment.salt' => 'test-salt',
    ]);
});

/**
 * @return ArrayObject<int, array<string, mixed>>
 */
function homeCardMisconfiguredWarnings(): ArrayObject
{
    config()->set('logging.channels.home_cards_capture', [
        'driver' => 'monolog',
        'handler' => NullHandler::class,
        'level' => 'debug',
    ]);
    Log::setDefaultDriver('home_cards_capture');

    $contexts = new ArrayObject;

    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($contexts): void {
        if ($event->level === 'warning' && $event->message === 'home_cards.misconfigured') {
            $contexts->append($event->context);
        }
    });

    return $contexts;
}

it('counts only under the daily layout and says nothing about another', function (mixed $layout, bool $daily): void {
    config(['home.cards.layout' => $layout]);
    $warnings = homeCardMisconfiguredWarnings();
    $experiment = app(HomeCardExperiment::class);

    expect($experiment->isDaily())->toBe($daily)
        ->and($experiment->enabled())->toBe($daily);

    config(['home.cards.experiment.salt' => '']);

    expect($experiment->enabled())->toBeFalse()
        ->and($warnings)->toHaveCount($daily ? 1 : 0);
})->with([
    'daily' => ['daily', true],
    'daily between spaces' => [' daily ', true],
    'subjects' => ['subjects', false],
    'capitals' => ['Daily', false],
    'another word' => ['games', false],
    'empty' => ['', false],
    'absent' => [null, false],
]);

it('knows the browser of a person also without counting, and never of a robot', function (): void {
    $request = function (string $agent): Request {
        $request = Request::create('/uz', 'GET', [], [], [], ['HTTP_USER_AGENT' => $agent]);
        $request->setLaravelSession(app('session.store'));
        $request->cookies->set(GuestBinding::COOKIE, str_repeat('a1', 24));
        app()->instance('request', $request);

        return $request;
    };
    $person = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/140.0';
    $robot = 'Mozilla/5.0 (compatible; Googlebot/2.1)';
    $experiment = app(HomeCardExperiment::class);
    $hash = sha1(str_repeat('a1', 24));

    expect($experiment->browserHashFor($request($person)))->toBe($hash)
        ->and($experiment->bindingHashFor($request($person)))->toBe($hash)
        ->and($experiment->browserHashFor($request($robot)))->toBeNull()
        ->and($experiment->bindingHashFor($request($robot)))->toBeNull();

    config(['home.cards.layout' => 'subjects']);

    expect($experiment->browserHashFor($request($person)))->toBe($hash)
        ->and($experiment->bindingHashFor($request($person)))->toBeNull();

    config(['home.cards.layout' => 'daily', 'home.cards.enabled' => false]);

    expect($experiment->browserHashFor($request($person)))->toBe($hash)
        ->and($experiment->bindingHashFor($request($person)))->toBeNull();
});

it('refuses a missing salt, id or visitor cookie and says so once an hour without the salt', function (string $id, string $salt, bool $visitorCookie, array $context): void {
    config([
        'home.cards.experiment.id' => $id,
        'home.cards.experiment.salt' => $salt,
        'edugames.analytics.visitor_cookie_enabled' => $visitorCookie,
    ]);

    $warnings = homeCardMisconfiguredWarnings();
    $enabledOnNextRequest = function (): bool {
        app()->instance('request', Request::create('/uz'));

        return app(HomeCardExperiment::class)->enabled();
    };

    $this->freezeTime();

    expect($enabledOnNextRequest())->toBeFalse()
        ->and($enabledOnNextRequest())->toBeFalse()
        ->and($warnings->getArrayCopy())->toBe([$context]);

    $this->travel(59)->minutes();
    $enabledOnNextRequest();
    expect($warnings)->toHaveCount(1);

    $this->travel(2)->minutes();
    $enabledOnNextRequest();
    expect($warnings)->toHaveCount(2);
})->with([
    'no salt' => ['five-games-test', '', true, ['id_present' => true, 'id_valid' => true, 'salt_present' => false, 'visitor_cookie' => true]],
    'a blank salt' => ['five-games-test', '  ', true, ['id_present' => true, 'id_valid' => true, 'salt_present' => false, 'visitor_cookie' => true]],
    'no id' => ['', 'test-salt', true, ['id_present' => false, 'id_valid' => false, 'salt_present' => true, 'visitor_cookie' => true]],
    'a blank id' => ['  ', 'test-salt', true, ['id_present' => false, 'id_valid' => false, 'salt_present' => true, 'visitor_cookie' => true]],
    'the id of the finished four-group run' => ['home-cards-production-20261224', 'test-salt', true, ['id_present' => true, 'id_valid' => false, 'salt_present' => true, 'visitor_cookie' => true]],
    'no visitor cookie' => ['five-games-test', 'test-salt', false, ['id_present' => true, 'id_valid' => true, 'salt_present' => true, 'visitor_cookie' => false]],
]);

it('warns about nothing while the switch is off', function (): void {
    config(['home.cards.enabled' => false, 'home.cards.experiment.salt' => '']);

    $warnings = homeCardMisconfiguredWarnings();

    expect(app(HomeCardExperiment::class)->enabled())->toBeFalse()
        ->and($warnings)->toHaveCount(0);
});

it('still answers when the warning about a missing salt cannot be throttled', function (): void {
    Cache::extend('home-cards-warning-fault', fn (): Repository => new Repository(new class extends ArrayStore
    {
        public function get($key)
        {
            throw new RuntimeException('cache unavailable');
        }
    }));
    config([
        'cache.stores.home-cards-warning-fault' => ['driver' => 'home-cards-warning-fault'],
        'cache.default' => 'home-cards-warning-fault',
        'home.cards.experiment.salt' => '',
    ]);

    expect(fn (): bool => app(HomeCardExperiment::class)->enabled())->not->toThrow(RuntimeException::class)
        ->and(app(HomeCardExperiment::class)->enabled())->toBeFalse();
});

it('reads the layout from the environment and keeps the subjects without it', function (?string $value, string $expected): void {
    $name = 'HOME_CARDS_LAYOUT';
    $previous = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
    putenv($value === null ? $name : $name.'='.$value);
    unset($_ENV[$name], $_SERVER[$name]);

    try {
        $layout = (require base_path('config/home.php'))['cards']['layout'];
    } finally {
        [$process, $env, $server] = $previous;
        putenv($process === false ? $name : $name.'='.$process);

        if ($env !== null) {
            $_ENV[$name] = $env;
        }

        if ($server !== null) {
            $_SERVER[$name] = $server;
        }
    }

    expect($layout)->toBe($expected);
})->with([
    'absent' => [null, 'subjects'],
    'daily' => ['daily', 'daily'],
]);

it('reads the last day of the hero count from the environment and takes the configured one without it', function (?string $value): void {
    $name = 'HOME_HERO_COUNT_UNTIL';
    $previous = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
    putenv($value === null ? $name : $name.'='.$value);
    unset($_ENV[$name], $_SERVER[$name]);

    try {
        $until = (require base_path('config/home.php'))['hero']['count_until'];
    } finally {
        [$process, $env, $server] = $previous;
        putenv($process === false ? $name : $name.'='.$process);

        if ($env !== null) {
            $_ENV[$name] = $env;
        }

        if ($server !== null) {
            $_SERVER[$name] = $server;
        }
    }

    expect($until)->toBe($value ?? '2027-01-10');
})->with(['absent' => [null], 'a date' => ['2027-02-16']]);

it('reads the switch, the id and the salt from the environment and is off with an empty salt without them', function (array $environment, array $expected): void {
    $names = ['HOME_CARDS_EXPERIMENT_ENABLED', 'HOME_CARDS_EXPERIMENT_ID', 'HOME_CARDS_EXPERIMENT_SALT'];
    $previous = [];

    foreach ($names as $name) {
        $previous[$name] = [getenv($name), $_ENV[$name] ?? null, $_SERVER[$name] ?? null];
        putenv(isset($environment[$name]) ? $name.'='.$environment[$name] : $name);
        unset($_ENV[$name], $_SERVER[$name]);
    }

    try {
        $cards = (require base_path('config/home.php'))['cards'];
    } finally {
        foreach ($previous as $name => [$process, $env, $server]) {
            putenv($process === false ? $name : $name.'='.$process);

            if ($env !== null) {
                $_ENV[$name] = $env;
            }

            if ($server !== null) {
                $_SERVER[$name] = $server;
            }
        }
    }

    expect(['enabled' => $cards['enabled'], ...$cards['experiment']])->toBe($expected);
})->with([
    'absent' => [[], ['enabled' => false, 'id' => 'five-games-2026-12', 'salt' => '']],
    'set' => [
        ['HOME_CARDS_EXPERIMENT_ENABLED' => 'true', 'HOME_CARDS_EXPERIMENT_ID' => 'home-cards-env', 'HOME_CARDS_EXPERIMENT_SALT' => 'env-salt'],
        ['enabled' => true, 'id' => 'home-cards-env', 'salt' => 'env-salt'],
    ],
    'one' => [['HOME_CARDS_EXPERIMENT_ENABLED' => '1'], ['enabled' => true, 'id' => 'five-games-2026-12', 'salt' => '']],
    'on' => [['HOME_CARDS_EXPERIMENT_ENABLED' => 'on'], ['enabled' => true, 'id' => 'five-games-2026-12', 'salt' => '']],
    'yes' => [['HOME_CARDS_EXPERIMENT_ENABLED' => 'yes'], ['enabled' => true, 'id' => 'five-games-2026-12', 'salt' => '']],
    'false' => [['HOME_CARDS_EXPERIMENT_ENABLED' => 'false'], ['enabled' => false, 'id' => 'five-games-2026-12', 'salt' => '']],
    'off' => [['HOME_CARDS_EXPERIMENT_ENABLED' => 'off'], ['enabled' => false, 'id' => 'five-games-2026-12', 'salt' => '']],
    'no' => [['HOME_CARDS_EXPERIMENT_ENABLED' => 'no'], ['enabled' => false, 'id' => 'five-games-2026-12', 'salt' => '']],
    'an empty value' => [['HOME_CARDS_EXPERIMENT_ENABLED' => ''], ['enabled' => false, 'id' => 'five-games-2026-12', 'salt' => '']],
    'an unknown word' => [['HOME_CARDS_EXPERIMENT_ENABLED' => 'maybe'], ['enabled' => false, 'id' => 'five-games-2026-12', 'salt' => '']],
]);

it('takes the pools of the configuration from the manifest', function (): void {
    $manifest = json_decode((string) file_get_contents(base_path('database/official-sets/home-card-pools.json')), true, 32, JSON_THROW_ON_ERROR);

    expect(config('home.cards.pools'))->toBe($manifest['pools'])
        ->and(config('home.cards.pool_min_questions'))->toBe(10)
        ->and(config('home.cards.pool_ttl_seconds'))->toBe(600);
});

it('keeps the slug and the image of the 12 demos equal to the demo catalogue', function (): void {
    $catalogue = json_decode((string) file_get_contents(resource_path('data/tug-of-war-demo/catalog.json')), true, 32, JSON_THROW_ON_ERROR);
    $images = array_column($catalogue, 'image', 'slug');
    $cards = array_column(HomeCards::DEMOS, 'image', 'slug');

    ksort($images);
    ksort($cards);

    expect($cards)->toHaveCount(12)
        ->and($cards)->toBe($images);
});
