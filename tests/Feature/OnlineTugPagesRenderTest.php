<?php

use App\Models\User;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    Vite::useHotFile(storage_path('framework/testing/no-vite-hot'));
});

function onlineStandDocument(string $html): string
{
    $origin = rtrim(url('/'), '/');
    $socket = (string) config('edugames.game_online.socket_url');
    $replacements = [
        $origin => '__STAND_ORIGIN__',
        str_replace('/', '\/', $origin) => '__STAND_ORIGIN__',
    ];

    if ($socket !== '') {
        $replacements[$socket] = '__STAND_SOCKET__';
        $replacements[str_replace('/', '\/', $socket)] = '__STAND_SOCKET__';
    }

    $html = strtr($html, $replacements + ['Standpersonname' => '__STAND_NAME__']);

    return preg_replace_callback('/[A-Za-z0-9_-]{40,}\.[0-9a-f]{64}/', static function (array $match): string {
        $payload = json_decode((string) base64_decode(strtr(explode('.', $match[0])[0], '-_', '+/')), true);

        return ($payload['aud'] ?? '') === 'online-game' ? '__STAND_TOKEN__' : $match[0];
    }, $html);
}

it('renders the online tug pages for the browser stand', function (): void {
    $user = User::factory()->create(['name' => 'Standpersonname', 'username' => 'Standpersonname']);
    $directory = (string) getenv('ONLINE_STAND_OUT');
    $locales = $directory === ''
        ? ['uz']
        : array_filter(array_map('trim', explode(',', (string) (getenv('ONLINE_STAND_LOCALES') ?: 'uz,ru,en,de,es'))));
    $samples = ['code' => '918273', 'token' => 'standinvitetoken0000'];
    $queries = [
        'games.online' => ['invite' => 'standinvitetoken0000'],
        'games.online.watch' => ['token' => 'standwatchtoken0000'],
    ];
    $names = ['games.online', 'games.online.create', 'games.online.room', 'games.online.invite', 'games.online.watch'];
    $manifest = ['routes' => [], 'pages' => [], 'files' => [], 'tokenPaths' => [], 'refusals' => []];

    foreach (array_filter($names, Route::has(...)) as $name) {
        $route = Route::getRoutes()->getByName($name);
        $manifest['routes'][] = ['name' => $name, 'uri' => $route->uri(), 'wheres' => (object) $route->wheres];
    }

    foreach (['user_not_found', 'set_not_found', 'set_not_public', 'too_few_questions'] as $key) {
        $manifest['refusals'][$key] = (string) trans('online-game.errors.'.$key, [], 'uz');
    }

    $write = static function (string $file, string $content) use ($directory): void {
        if ($directory !== '') {
            expect(file_put_contents($directory.'/'.$file, $content))->toBeGreaterThan(0);
        }
    };

    foreach ($locales as $locale) {
        Cache::store((string) config('cache.limiter'))->flush();

        foreach ([
            'translations.'.$locale.'.json' => route('games.online.translations', ['locale' => $locale], false),
            'bad-words.'.$locale.'.json' => route('games.free.bad-words', ['locale' => $locale], false),
        ] as $file => $path) {
            $response = $this->get($path);

            expect($response->status())->toBe(200, $path);

            $write($file, (string) $response->getContent());
            $manifest['files'][$path] = $file;
        }

        $manifest['tokenPaths'][] = route('games.online.token', ['locale' => $locale], false);

        foreach (['guest', 'user'] as $persona) {
            foreach ($manifest['routes'] as $route) {
                $name = $route['name'];
                $parameters = array_intersect_key($samples, array_flip(Route::getRoutes()->getByName($name)->parameterNames()));
                $path = route($name, ['locale' => $locale] + $parameters + ($queries[$name] ?? []), false);

                $this->app['auth']->forgetGuards();
                $this->flushSession();

                if ($persona === 'user') {
                    $this->actingAs($user);
                }

                $response = $this->get($path);
                $key = $persona.'.'.$locale.'.'.$name;

                if ($response->isRedirection()) {
                    $manifest['pages'][$key] = [
                        'status' => $response->status(),
                        'location' => onlineStandDocument((string) $response->headers->get('Location')),
                    ];

                    continue;
                }

                expect($response->status())->toBe(200, $key.' '.$path);

                $write($key.'.html', onlineStandDocument((string) $response->getContent()));
                $manifest['pages'][$key] = ['status' => 200, 'file' => $key.'.html'];
            }
        }
    }

    $this->app['auth']->forgetGuards();
    $this->flushSession();
    $history = route('api.me.search-history.index', [], false);
    $response = $this->actingAs($user)->getJson($history, [
        'X-Requested-With' => 'XMLHttpRequest',
        'Sec-Fetch-Site' => 'same-origin',
        'Referer' => url('/'),
    ]);

    expect($response->status())->toBe(200, $history);

    $write('search-history.json', (string) $response->getContent());
    $manifest['files'][$history] = 'search-history.json';

    expect($manifest['pages'])->toHaveKey('guest.uz.games.online')
        ->and($manifest['pages']['user.uz.games.online']['status'])->toBe(200);

    $write('manifest.json', (string) json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
});
