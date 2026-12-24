<?php

use App\Services\Games\GuestPlayExperiment;
use App\Services\Home\HomeCardExperiment;
use App\Support\HomeCards;
use Carbon\CarbonImmutable;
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
        'home.cards.enabled' => true,
        'home.cards.experiment.id' => 'home-cards-test',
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

it('gives every group 24 to 26 percent of 100,000 ids, overall and inside each guest-limit group', function (): void {
    config([
        'edugames.guest_round_quota.experiment.id' => 'guest-limit-test',
        'edugames.guest_round_quota.experiment.salt' => 'guest-limit-salt',
        'edugames.guest_round_quota.experiment.shares' => ['soft' => 2500, 'hard' => 2500],
    ]);

    $cards = app(HomeCardExperiment::class);
    $guests = app(GuestPlayExperiment::class);
    $counts = [];

    for ($i = 0; $i < 100_000; $i++) {
        $hash = sha1('visitor-'.$i);
        $card = $cards->variantFor($hash);
        $guest = $guests->variantFor($hash);

        $counts['all'][$card] = ($counts['all'][$card] ?? 0) + 1;
        $counts[$guest][$card] = ($counts[$guest][$card] ?? 0) + 1;
    }

    expect(array_keys($counts))->toEqualCanonicalizing(['all', 'control', 'soft', 'hard'])
        ->and(array_sum($counts['all']))->toBe(100_000);

    foreach ($counts as $population => $groups) {
        expect(array_keys($groups))->toEqualCanonicalizing(['subjects_fixed', 'subjects_random', 'games_fixed', 'games_random']);

        foreach ($groups as $group => $count) {
            expect($count / array_sum($groups))->toBeBetween(0.24, 0.26, $population.' / '.$group);
        }
    }
});

it('draws every order as a permutation in which each card is equally likely to come first', function (): void {
    $experiment = app(HomeCardExperiment::class);
    $day = CarbonImmutable::parse('2026-12-26', 'Asia/Tashkent');
    $first = array_fill(0, 12, 0);

    for ($i = 0; $i < 12_000; $i++) {
        $order = $experiment->orderFor(sha1('visitor-'.$i), $day, 12);
        $first[$order[0]]++;
        sort($order);

        if ($order !== [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11]) {
            $this->fail('visitor-'.$i.' has no permutation');
        }
    }

    expect(min($first))->toBeGreaterThan(850)
        ->and(max($first))->toBeLessThan(1150);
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
    'no salt' => ['home-cards-test', '', true, ['id_present' => true, 'id_valid' => true, 'salt_present' => false, 'visitor_cookie' => true]],
    'a blank salt' => ['home-cards-test', '  ', true, ['id_present' => true, 'id_valid' => true, 'salt_present' => false, 'visitor_cookie' => true]],
    'no id' => ['', 'test-salt', true, ['id_present' => false, 'id_valid' => false, 'salt_present' => true, 'visitor_cookie' => true]],
    'a blank id' => ['  ', 'test-salt', true, ['id_present' => false, 'id_valid' => false, 'salt_present' => true, 'visitor_cookie' => true]],
    'no visitor cookie' => ['home-cards-test', 'test-salt', false, ['id_present' => true, 'id_valid' => true, 'salt_present' => true, 'visitor_cookie' => false]],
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
    'absent' => [[], ['enabled' => false, 'id' => 'home-cards-2026-12', 'salt' => '']],
    'set' => [
        ['HOME_CARDS_EXPERIMENT_ENABLED' => 'true', 'HOME_CARDS_EXPERIMENT_ID' => 'home-cards-env', 'HOME_CARDS_EXPERIMENT_SALT' => 'env-salt'],
        ['enabled' => true, 'id' => 'home-cards-env', 'salt' => 'env-salt'],
    ],
    'one' => [['HOME_CARDS_EXPERIMENT_ENABLED' => '1'], ['enabled' => true, 'id' => 'home-cards-2026-12', 'salt' => '']],
    'on' => [['HOME_CARDS_EXPERIMENT_ENABLED' => 'on'], ['enabled' => true, 'id' => 'home-cards-2026-12', 'salt' => '']],
    'yes' => [['HOME_CARDS_EXPERIMENT_ENABLED' => 'yes'], ['enabled' => true, 'id' => 'home-cards-2026-12', 'salt' => '']],
    'false' => [['HOME_CARDS_EXPERIMENT_ENABLED' => 'false'], ['enabled' => false, 'id' => 'home-cards-2026-12', 'salt' => '']],
    'off' => [['HOME_CARDS_EXPERIMENT_ENABLED' => 'off'], ['enabled' => false, 'id' => 'home-cards-2026-12', 'salt' => '']],
    'no' => [['HOME_CARDS_EXPERIMENT_ENABLED' => 'no'], ['enabled' => false, 'id' => 'home-cards-2026-12', 'salt' => '']],
    'an empty value' => [['HOME_CARDS_EXPERIMENT_ENABLED' => ''], ['enabled' => false, 'id' => 'home-cards-2026-12', 'salt' => '']],
    'an unknown word' => [['HOME_CARDS_EXPERIMENT_ENABLED' => 'maybe'], ['enabled' => false, 'id' => 'home-cards-2026-12', 'salt' => '']],
]);

it('keeps the pools of the configuration equal to the manifest and to the files it names', function (): void {
    $manifest = json_decode((string) file_get_contents(base_path('database/official-sets/home-card-pools.json')), true, 32, JSON_THROW_ON_ERROR);
    $pools = (array) config('home.cards.pools');

    expect(array_map(fn (array $pool): array => $pool['sources'], $pools))->toBe($manifest['pools'])
        ->and(config('home.cards.pool_min_questions'))->toBe(20)
        ->and(config('home.cards.pool_ttl_seconds'))->toBe(600);

    foreach ($pools as $pool => $settings) {
        foreach ($settings['sources'] as $language => $sources) {
            foreach ($sources as $source) {
                $file = json_decode((string) file_get_contents(base_path("database/official-sets/{$language}/{$source}.json")), true, 32, JSON_THROW_ON_ERROR);

                expect([$file['game_key'], $file['language']])->toBe([$settings['game'], $language], $pool.' / '.$source);
            }
        }
    }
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
