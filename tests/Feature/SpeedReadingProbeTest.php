<?php

use App\Models\Plan;
use App\Models\ReadingPassage;
use App\Models\ReadingProbe;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
    $this->seed(PlansSeeder::class);
});

function readingUser(): User
{
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $now = now();

    Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonths((int) $plan->duration_months)->endOfDay(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth()->endOfDay(),
    ]);

    return $user;
}

function readingPassage(array $overrides = []): ReadingPassage
{
    $body = $overrides['body'] ?? 'Bir kuni kichkina quyon ormonga chiqdi';

    return ReadingPassage::query()->create(array_merge([
        'public_id' => (string) Str::uuid(),
        'user_id' => null,
        'title' => 'Quyon',
        'language' => 'uz',
        'body' => $body,
        'word_count' => \App\Services\Reading\ReadingPassageText::wordCount($body),
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ], $overrides, ['body' => $body]));
}

function startProbe(ReadingPassage $passage): string
{
    $response = test()->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start');
    $response->assertOk();

    return (string) $response->json('data.play_token');
}

it('stores seven words per minute and eighty three per cent for five correct words in forty one seconds', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00'));

    $this->actingAs($user);
    $token = startProbe($passage);

    Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:41'));

    $response = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $token,
        'marks' => [
            ['index' => 0, 'state' => 'correct'],
            ['index' => 1, 'state' => 'correct'],
            ['index' => 2, 'state' => 'error'],
            ['index' => 3, 'state' => 'correct'],
            ['index' => 4, 'state' => 'correct'],
            ['index' => 5, 'state' => 'correct'],
        ],
    ]);

    $response->assertOk();
    expect($response->json('data.wcpm'))->toBe(7);
    expect($response->json('data.accuracy'))->toBe(83);
    expect($response->json('data.words_read'))->toBe(6);
    expect($response->json('data.correct_count'))->toBe(5);

    $probe = ReadingProbe::query()->firstOrFail();
    expect($probe->wcpm)->toBe(7);
    expect($probe->accuracy)->toBe(83);
    expect($probe->elapsed_seconds)->toBe(41);

    Carbon::setTestNow();
});

it('lets a later mark on the same word replace the earlier one', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    $this->actingAs($user);
    $token = startProbe($passage);

    $response = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $token,
        'marks' => [
            ['index' => 0, 'state' => 'error'],
            ['index' => 1, 'state' => 'correct'],
            ['index' => 0, 'state' => 'correct'],
        ],
    ]);

    $response->assertOk();
    expect($response->json('data.errors_count'))->toBe(0);
    expect($response->json('data.words_read'))->toBe(2);
    expect(ReadingProbe::query()->firstOrFail()->marks)->toHaveCount(2);
});

it('writes nothing when the submit carries no valid play token', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    $response = $this->actingAs($user)->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => str_repeat('b', 40),
        'marks' => [['index' => 0, 'state' => 'correct']],
    ]);

    $response->assertForbidden();
    expect(ReadingProbe::query()->count())->toBe(0);
});

it('spends a play token once', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    $this->actingAs($user);
    $token = startProbe($passage);
    $marks = ['play_token' => $token, 'marks' => [['index' => 0, 'state' => 'correct']]];

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', $marks)->assertOk();
    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', $marks)->assertForbidden();

    expect(ReadingProbe::query()->count())->toBe(1);
});

it('scores a guest reading and still writes nothing', function (): void {
    $passage = readingPassage();
    $token = startProbe($passage);

    $response = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $token,
        'marks' => [['index' => 0, 'state' => 'correct']],
        'reader_name' => 'Anvar',
    ]);

    // A guest reads like anyone else, so the numbers come back; only the row is not written.
    $response->assertOk();
    expect($response->json('data.saved'))->toBeFalse()
        ->and($response->json('data.wcpm'))->toBeInt()
        ->and($response->json('data.words_read'))->toBe(1)
        ->and($response->json('data.reader_name'))->toBeNull()
        ->and(ReadingProbe::query()->count())->toBe(0);
});

it('keeps a guest run and an account run in separate scopes', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    // a token issued to a guest is not spendable by an account
    $guestToken = startProbe($passage);

    $this->actingAs($user);

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $guestToken,
        'marks' => [['index' => 0, 'state' => 'correct']],
    ])->assertStatus(403);

    expect(ReadingProbe::query()->count())->toBe(0);

    // and the reverse: an account's token is not spendable by a guest
    $accountToken = startProbe($passage);

    app('auth')->guard()->logout();

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $accountToken,
        'marks' => [['index' => 0, 'state' => 'correct']],
    ])->assertStatus(403);

    expect(ReadingProbe::query()->count())->toBe(0);
});

it('refuses a submit that marked no word of the passage', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    $this->actingAs($user);
    $token = startProbe($passage);

    $response = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $token,
        'marks' => [['index' => 999, 'state' => 'correct']],
    ]);

    $response->assertStatus(422);
    expect(ReadingProbe::query()->count())->toBe(0);
});

it('opens a public passage for a guest and hides a private one from another account', function (): void {
    $owner = readingUser();
    $other = readingUser();
    $private = readingPassage(['user_id' => $owner->getKey(), 'visibility' => ReadingPassage::VISIBILITY_PRIVATE]);
    $public = readingPassage();

    $this->get('/uz/games/speed-reading/'.$public->public_id)->assertOk();
    $this->get('/uz/games/speed-reading/'.$private->public_id)->assertNotFound();
    $this->actingAs($other)->get('/uz/games/speed-reading/'.$private->public_id)->assertNotFound();
    $this->actingAs($owner)->get('/uz/games/speed-reading/'.$private->public_id)->assertOk();
});

it('keeps every reading route on the session stack', function (): void {
    expect(str_contains(file_get_contents(base_path('routes/api.php')), 'reading'))->toBeFalse();

    $readingRoutes = collect(app('router')->getRoutes())
        ->filter(fn ($route): bool => str_contains((string) $route->getName(), 'speed-reading')
            || str_contains((string) $route->getName(), 'api.reading.'));

    expect($readingRoutes)->not->toBeEmpty();

    $readingRoutes->each(function ($route): void {
        expect($route->gatherMiddleware())->toContain('web');
    });
});

it('keeps a second tab its own run instead of taking the first one away', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    $this->actingAs($user);
    $first = startProbe($passage);
    $second = startProbe($passage);

    expect($first)->not->toBe($second);

    $marks = [['index' => 0, 'state' => 'correct']];
    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $first,
        'marks' => $marks,
    ])->assertOk();

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $second,
        'marks' => $marks,
    ])->assertOk();

    expect(ReadingProbe::query()->count())->toBe(2);
});

it('stores the server start time and refuses a run that ran past the ceiling', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:00'));
    $this->actingAs($user);
    $token = startProbe($passage);

    Carbon::setTestNow(Carbon::parse('2026-12-10 09:00:20'));
    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $token,
        'marks' => [['index' => 0, 'state' => 'correct'], ['index' => 1, 'state' => 'correct']],
    ])->assertOk();

    $probe = ReadingProbe::query()->firstOrFail();
    expect($probe->started_at->toDateTimeString())->toBe('2026-12-10 09:00:00');
    expect($probe->elapsed_seconds)->toBe(20);

    $longToken = startProbe($passage);
    Carbon::setTestNow(Carbon::parse('2026-12-10 10:15:00'));

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $longToken,
        'marks' => [['index' => 0, 'state' => 'correct']],
    ])->assertStatus(422);

    expect(ReadingProbe::query()->count())->toBe(1);

    Carbon::setTestNow();
});
