<?php

use App\Http\Controllers\SupportController;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Support\QueryParam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    Redis::shouldReceive('hMget')->andThrow(new RuntimeException('pending counters unavailable'))->byDefault();
    config()->set('edugames.library.enabled', true);
    app('router')->getRoutes()->refreshNameLookups();
});

function arrayQueryStatus(Illuminate\Foundation\Testing\TestCase $test, ?User $user, string $path, string $query): array
{
    $client = $user instanceof User ? $test->actingAs($user) : $test;
    $plain = $client->get($path)->getStatusCode();
    $broken = $client->get($path.(str_contains($path, '?') ? '&' : '?').$query)->getStatusCode();

    return [$plain, $broken];
}

it('reads only string query values and digit-only integers', function (): void {
    $request = Request::create('/x', 'GET', ['s' => 'ok', 'a' => ['x'], 'n' => '42', 'bad' => '4abc', 'neg' => '-3', 'arr' => ['5'], 'big' => str_repeat('9', 30)]);

    expect(QueryParam::string($request, 's'))->toBe('ok')
        ->and(QueryParam::string($request, 'a', 'fallback'))->toBe('fallback')
        ->and(QueryParam::string($request, 'missing', 'fallback'))->toBe('fallback')
        ->and(QueryParam::nullable($request, 'a'))->toBeNull()
        ->and(QueryParam::int($request, 'n'))->toBe(42)
        ->and(QueryParam::int($request, 'bad', 7))->toBe(7)
        ->and(QueryParam::int($request, 'neg'))->toBe(0)
        ->and(QueryParam::int($request, 'arr'))->toBe(0)
        ->and(QueryParam::int($request, 'big'))->toBe(0);
});

it('answers an array-shaped public query parameter exactly as if it were absent', function (string $path, string $query): void {
    [$plain, $broken] = arrayQueryStatus($this, null, $path, $query);

    expect($broken)->not->toBe(500)->toBe($plain);
})->with([
    'hub language' => ['/uz/games/tug-of-war', 'language[]=uz'],
    'hub grade and subject' => ['/uz/games/baraban', 'grade[]=1&subject[]=1'],
    'hub tab' => ['/uz/games/jeopardy', 'tab[]=me'],
    'blog sort' => ['/uz/blog', 'sort[]=x'],
    'blog category sort' => ['/uz/blog/category/missing', 'sort[]=x'],
    'home audience' => ['/uz', 'for[]=team'],
    'pricing audience' => ['/uz/pricing', 'for[]=team'],
    'online quiz filters' => ['/uz/games/online-quiz', 'q[]=x&grade[]=1&subject[]=x&language[]=x&visibility[]=x&status[]=x'],
    'online quiz join pin' => ['/uz/games/online-quiz/room', 'pin[]=1&room[]=1&subject[]=1'],
    'online quiz live' => ['/uz/games/online-quiz/live', 'pin[]=1&subject[]=1'],
    'question image token' => ['/uz/games/questions/image', 'token[]=x'],
    'free game ranking' => ['/uz/api/free-games/tug-of-war/rankings', 'username[]=x'],
    'password reset link' => ['/uz/forgot-password/reset', 'email[]=x&token[]=x'],
    'google redirect' => ['/auth/google/redirect', 'action[]=x&return[]=x'],
    'google callback' => ['/auth/google/callback', 'state[]=x&error[]=x&code[]=x'],
    'geo country' => ['/api/v1/geo/regions', 'country[]=UZ'],
    'locale without a route locale' => ['/api/v1/geo/regions', 'locale[]=ru'],
    'library filters' => ['/uz/library', 'q[]=x&lang[]=x&grade[]=1&subject[]=x&type[]=x&sort[]=x'],
]);

it('answers an array-shaped signed-in query parameter exactly as if it were absent', function (string $path, string $query): void {
    [$plain, $broken] = arrayQueryStatus($this, User::factory()->create(), $path, $query);

    expect($broken)->not->toBe(500)->toBe($plain);
})->with([
    'my games' => ['/uz/my-games', 'q[]=x&game[]=x&visibility[]=x&tab[]=x&sort[]=x&quiz_sort[]=x'],
    'login history status' => ['/api/v1/me/login-history', 'status[]=x'],
    'checkout plan' => ['/uz/checkout', 'plan[]=x'],
    'payment return intent' => ['/uz/payments/return/click', 'intent[]=x'],
    'create game' => ['/uz/games/create', 'game[]=x'],
    'quiz subject search' => ['/api/online-quiz/subjects', 'q[]=x'],
    'quiz subject list' => ['/uz/games/online-quiz/subjects', 'q[]=x&grade[]=1&status[]=x'],
    'support list' => ['/uz/support', 'scope[]=x&status[]=x'],
]);

it('answers array-shaped management filters exactly as if they were absent', function (string $path, string $query): void {
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    [$plain, $broken] = arrayQueryStatus($this, $admin, $path, $query);

    expect($broken)->not->toBe(500)->toBe($plain);
})->with([
    'blog posts' => ['/uz/dashboard/blog', 'locale[]=x&category[]=1&status[]=x'],
    'blog categories' => ['/uz/dashboard/blog/categories', 'locale[]=x'],
    'video lessons' => ['/uz/dashboard/videos', 'locale[]=x&status[]=x'],
]);

it('treats an array-shaped message cursor as no cursor, not as message id 1', function (): void {
    $owner = User::factory()->create();
    $ticket = SupportTicket::query()->create([
        'public_id' => 'sup-array-cursor-001',
        'user_id' => $owner->getKey(),
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Cursor',
        'status' => SupportTicket::STATUS_NEW,
        'locale' => 'uz',
        'last_message_at' => now(),
    ]);
    $ticket->messages()->create(['sender_id' => $owner->getKey(), 'sender_role' => SupportMessage::ROLE_USER, 'type' => SupportMessage::TYPE_MESSAGE, 'message' => 'First message']);
    $url = action([SupportController::class, 'messages'], ['locale' => 'uz', 'ticket' => $ticket]);

    $plain = $this->actingAs($owner)->getJson($url)->assertOk()->json();

    expect($this->actingAs($owner)->getJson($url.'?before[]=5')->assertOk()->json())->toBe($plain)
        ->and($plain['data']['messages'])->not->toBeEmpty();
});

it('keeps every keyed query read under app/ behind QueryParam', function (): void {
    $offenders = [];

    foreach (Illuminate\Support\Facades\File::allFiles(app_path()) as $file) {
        if ($file->getRealPath() === app_path('Support/QueryParam.php')) {
            continue;
        }

        foreach (file($file->getRealPath()) as $index => $line) {
            if (preg_match('/->query\(\s*[\'"$]/', $line) === 1 && preg_match('/\$(request|this->request)\b|request\(\)/', $line) === 1) {
                $offenders[] = str_replace(base_path().'/', '', $file->getRealPath()).':'.($index + 1);
            }
        }
    }

    expect($offenders)->toBe([]);
});
