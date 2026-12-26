<?php

namespace Tests\Support;

use App\Services\Home\HomeCardContext;
use App\Services\Home\HomeCardContexts;
use App\Services\Home\HomeCardFold;
use App\Support\GuestBinding;
use ArrayObject;
use Carbon\CarbonImmutable;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\NullHandler;
use RuntimeException;
use Tests\TestCase;

final class HomeCardRun
{
    public const URL = '/api/v1/home-cards/events';

    public const AGENT = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/140.0 Safari/537.36';

    public const SLOTS = [
        1 => 'tug_math',
        2 => 'true_false_math',
        3 => 'odd_one_out_math',
        4 => 'jeopardy_math',
        5 => 'baraban_math',
        6 => 'tug_of_war_math',
        7 => 'true_false_other',
        8 => 'odd_one_out_other',
        9 => 'jeopardy_other',
        10 => 'tug_of_war_other',
        11 => 'odd_one_out_math',
        12 => 'baraban_other',
    ];

    private const PREFIX = 'home-cards-test-';

    private function __construct(
        private readonly TestCase $test,
        public readonly string $id,
        public readonly string $prefix,
        private readonly mixed $port,
    ) {}

    public static function start(TestCase $test): self
    {
        $token = bin2hex(random_bytes(6));
        $run = new self($test, 'five-games-'.$token, self::PREFIX.$token.':', config('database.redis.default.port'));

        config()->set('database.redis.options.prefix', $run->prefix);
        self::reconnect();
        config()->set('home.cards.enabled', true);
        config()->set('home.cards.experiment.id', $run->id);
        config()->set('home.cards.experiment.salt', 'home-cards-test-salt');
        config()->set('edugames.analytics.visitor_cookie_enabled', true);
        config()->set('edugames.guest_round_quota.counting_enabled', true);
        config()->set('edugames.guest_round_quota.gate_enabled', true);
        config()->set('edugames.guest_round_quota.experiment.id', 'limit-'.$token);
        config()->set('edugames.guest_round_quota.experiment.salt', 'limit-test-salt');
        config()->set('edugames.guest_round_quota.experiment.shares', ['soft' => 10000, 'hard' => 0]);

        if ((int) config('database.redis.default.database') !== 13) {
            throw new RuntimeException('The home card tests write to Redis database 13 only.');
        }

        return $run;
    }

    public function stop(): void
    {
        $this->repairRedis();
        $keys = $this->rawKeys($this->prefix.'*');

        if ($keys !== []) {
            Redis::connection()->client()->rawCommand('DEL', ...$keys);
        }

        self::forgetConnection();
    }

    public function breakRedis(): void
    {
        config()->set('database.redis.default.port', 1);
        self::reconnect();
    }

    public function repairRedis(): void
    {
        config()->set('database.redis.default.port', $this->port);
        self::reconnect();
    }

    public function at(string $tashkent): self
    {
        $this->test->travelTo(CarbonImmutable::parse($tashkent, 'Asia/Tashkent')->utc());

        return $this;
    }

    public function binding(string|int $browser): string
    {
        return hash('sha256', $this->id.'|'.$browser);
    }

    public function hash(string|int $browser): string
    {
        return sha1($this->binding($browser));
    }

    /**
     * @param  array<int, string>  $slots
     * @param  list<string>  $pools
     */
    public function context(
        string|int $browser,
        string $day,
        string $group = 'five_games_daily',
        string $language = 'ru',
        string $render = '00000000000000aa',
        array $slots = self::SLOTS,
        array $pools = [],
    ): string {
        return app(HomeCardContexts::class)->issue(
            new HomeCardContext($group, $day, $language, $render, array_map(fn (string $key): array => [$key, 'target'], array_values($slots)), $pools),
            $this->hash($browser),
        );
    }

    public function browse(string|int $browser): TestCase
    {
        return $this->test
            ->withCredentials()
            ->withCookie(GuestBinding::COOKIE, $this->binding($browser))
            ->withHeaders(['User-Agent' => self::AGENT]);
    }

    /**
     * @param  list<mixed>  $events
     * @param  array<string, string>  $headers
     */
    public function send(string|int $browser, ?string $context, array $events, array $headers = []): TestResponse
    {
        return $this->browse($browser)->postJson(self::URL, ['context' => $context, 'events' => $events], [
            'Origin' => 'http://localhost',
            'X-Requested-With' => 'XMLHttpRequest',
            ...$headers,
        ]);
    }

    /**
     * @return array<string, array<string, int>>
     */
    public function counted(string $day, ?string $id = null): array
    {
        $fields = Redis::hGetAll('home-cards:'.($id ?? $this->id).':count:'.$day);
        $counted = [];

        foreach (array_diff_key($fields, ['__run' => true, '__limited' => true]) as $field => $value) {
            [$group, $label, $language, $counter] = explode('|', $field, 4);
            $counted[$group.'|'.$label.'|'.$language][$counter] = (int) $value;
        }

        return self::sorted($counted);
    }

    public function limited(string $day): bool
    {
        return (bool) Redis::hExists($this->key('count:'.$day), '__limited');
    }

    /**
     * @return ArrayObject<int, array{0: string, 1: string, 2: array<string, mixed>}>
     */
    public function warnings(): ArrayObject
    {
        $warnings = new ArrayObject;
        config()->set('logging.channels.home_cards_capture', ['driver' => 'monolog', 'handler' => NullHandler::class, 'level' => 'debug']);
        Log::setDefaultDriver('home_cards_capture');
        Event::listen(MessageLogged::class, function (MessageLogged $message) use ($warnings): void {
            if (str_starts_with($message->message, 'home_cards.')) {
                $warnings->append([$message->level, $message->message, $message->context]);
            }
        });

        return $warnings;
    }

    /**
     * @return array<string, array<string, int>>
     */
    public function stored(string $date, ?string $id = null): array
    {
        $stored = [];

        foreach (DB::table(HomeCardFold::TABLE)->where('stat_date', $date)->where('experiment', $id ?? $this->id)->get() as $row) {
            $stored[$row->variant.'|'.$row->gate_variant.'|'.$row->locale][$row->metric.'|'.$row->dimension] = (int) $row->value;
        }

        return self::sorted($stored);
    }

    /**
     * @param  array<string, array<string, int>>  $counters
     * @return array<string, array<string, int>>
     */
    public static function sorted(array $counters): array
    {
        ksort($counters);

        return array_map(function (array $group): array {
            ksort($group);

            return $group;
        }, $counters);
    }

    /**
     * @return list<string>
     */
    public function keys(string $pattern = '*'): array
    {
        $keys = array_map(fn (string $key): string => substr($key, strlen($this->prefix)), $this->rawKeys($this->prefix.$pattern));
        sort($keys);

        return $keys;
    }

    /**
     * @return list<string>
     */
    public function rawKeys(string $pattern): array
    {
        return Redis::connection()->client()->rawCommand('KEYS', $pattern);
    }

    public function key(string $name): string
    {
        return 'home-cards:'.$this->id.':'.$name;
    }

    public function fold(string $date = 'yesterday'): void
    {
        Artisan::call('analytics:flush-daily', ['--date' => $date]);
    }

    private static function reconnect(): void
    {
        self::forgetConnection();
        app()->forgetInstance('redis');
        app()->forgetInstance('redis.connection');
        Redis::clearResolvedInstance('redis');
    }

    private static function forgetConnection(): void
    {
        if (app()->resolved('redis')) {
            Redis::purge('default');
        }
    }
}
