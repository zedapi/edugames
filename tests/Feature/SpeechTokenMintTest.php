<?php

use App\Models\Plan;
use App\Models\ReadingPassage;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Reading\ReadingPassageText;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(now()->setTime(12, 0));
    $this->withHeaders(trustedBrowserContextHeaders());
    $this->seed(PlansSeeder::class);
    config()->set('speech.enabled', true);
    config()->set('speech.key', 'sk_speech_00000001_'.str_repeat('a', 43));
    config()->set('speech.languages', ['uz']);
    config()->set('speech.daily_seconds_per_reader', 1800);

    Http::preventStrayRequests();
});

function fakeMintOk(): void
{
    Http::fake([
        '*/v1/tokens' => Http::response([
            'token' => 'st_speech_'.str_repeat('p', 40).'.'.str_repeat('s', 43),
            'expires_at' => now()->addMinutes(5)->getTimestamp(),
        ]),
    ]);
}

function speechReader(string $planCode = 'premium'): User
{
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();
    $now = now();

    Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonth()->endOfDay(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth()->endOfDay(),
    ]);

    $user->unsetRelation('activeSubscription');

    return $user;
}

function speechPassage(array $overrides = []): ReadingPassage
{
    $body = 'Bir kuni kichkina quyon ormonga chiqdi va katta daraxtni kordi';

    return ReadingPassage::query()->create(array_merge([
        'public_id' => (string) Str::uuid(),
        'user_id' => null,
        'title' => 'Quyon',
        'language' => 'uz',
        'body' => $body,
        'word_count' => ReadingPassageText::wordCount($body),
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ], $overrides));
}

function speechRun(ReadingPassage $passage, ?int $duration = null): string
{
    $response = test()->postJson(
        '/uz/games/speed-reading/'.$passage->public_id.'/start',
        $duration === null ? [] : ['duration' => $duration],
    );
    $response->assertOk();

    return (string) $response->json('data.play_token');
}

function mintSpeechToken(ReadingPassage $passage, string $playToken, array $overrides = [])
{
    return test()->postJson('/uz/games/speech/token', array_merge([
        'passage' => $passage->public_id,
        'play_token' => $playToken,
        'language' => 'uz',
    ], $overrides));
}

it('mints a short-lived token for a paying reader and never returns the key', function (): void {
    fakeMintOk();
    $passage = speechPassage();
    $this->actingAs(speechReader());

    $response = mintSpeechToken($passage, speechRun($passage));

    $response->assertOk();
    expect((string) $response->json('data.token'))->toStartWith('st_speech_');
    expect((int) $response->json('data.expires_at'))->toBeGreaterThan(now()->getTimestamp());
    expect($response->getContent())->not->toContain('sk_speech_');
    expect($response->headers->get('Cache-Control'))->toContain('no-store');
});

it('refuses a free account at the mint, not only in the markup', function (): void {
    $passage = speechPassage();
    $this->actingAs(speechReader('free'));

    mintSpeechToken($passage, speechRun($passage))
        ->assertStatus(402)
        ->assertJsonPath('code', 'subscription_required');

    Http::assertNothingSent();
});

it('mints for a reader who had the passage open before its author was banned', function (): void {
    fakeMintOk();
    $author = User::factory()->create();
    $passage = speechPassage(['user_id' => $author->getKey()]);
    $this->actingAs(speechReader());
    $this->get('/uz/games/speed-reading/'.$passage->public_id)->assertOk();
    $run = speechRun($passage);
    $author->forceFill(['is_ban' => true])->save();

    mintSpeechToken($passage, $run)->assertOk();

    $this->flushSession();
    mintSpeechToken($passage, $run)->assertNotFound();
});

it('refuses a guest before any run exists', function (): void {
    $passage = speechPassage();

    mintSpeechToken($passage, str_repeat('a', 40))->assertStatus(401);

    Http::assertNothingSent();
});

it('is absent while the flag is off', function (): void {
    config()->set('speech.enabled', false);
    $passage = speechPassage();
    $this->actingAs(speechReader());

    mintSpeechToken($passage, speechRun($passage))->assertStatus(404);

    Http::assertNothingSent();
});

it('refuses a passage in a language that was never measured', function (): void {
    $passage = speechPassage(['language' => 'de']);
    $this->actingAs(speechReader());

    mintSpeechToken($passage, speechRun($passage), ['language' => 'de'])->assertStatus(422);

    Http::assertNothingSent();
});

it('refuses a play token the reader never started', function (): void {
    $passage = speechPassage();
    $this->actingAs(speechReader());

    mintSpeechToken($passage, str_repeat('b', 40))
        ->assertStatus(403)
        ->assertJsonPath('code', 'invalid_play_token');

    Http::assertNothingSent();
});

it('lets the same run mint again after a dropped socket, and charges the second credential', function (): void {
    fakeMintOk();
    $passage = speechPassage();
    $this->actingAs($reader = speechReader());
    $tokens = app(App\Services\Speech\SpeechTokenService::class);
    $run = speechRun($passage);

    mintSpeechToken($passage, $run)->assertOk();
    expect($tokens->dailySecondsLeft($reader))->toBe(1620);

    // The second credential opens a live session of its own, which no revoke reaches,
    // so a run that re-mints without end cannot do it for free.
    mintSpeechToken($passage, $run)->assertOk();
    expect($tokens->dailySecondsLeft($reader))->toBe(1440);
});

it('refuses a second reading while one is still open', function (): void {
    fakeMintOk();
    $passage = speechPassage();
    $this->actingAs(speechReader());
    $first = speechRun($passage);
    $second = speechRun($passage);

    mintSpeechToken($passage, $first)->assertOk();
    mintSpeechToken($passage, $second)
        ->assertStatus(429)
        ->assertJsonPath('code', 'speech_session_in_use');
});

it('refuses once the day is spent, re-mints of one run included', function (): void {
    fakeMintOk();
    config()->set('speech.daily_seconds_per_reader', 360);
    $passage = speechPassage();
    $this->actingAs($reader = speechReader());
    $tokens = app(App\Services\Speech\SpeechTokenService::class);

    $first = speechRun($passage);
    mintSpeechToken($passage, $first)->assertOk();
    expect($tokens->dailySecondsLeft($reader))->toBe(180);

    mintSpeechToken($passage, $first)->assertOk();
    expect($tokens->dailySecondsLeft($reader))->toBe(0);

    mintSpeechToken($passage, $first)
        ->assertStatus(429)
        ->assertJsonPath('code', 'speech_daily_limit');

    $tokens->release($reader, $first);
    mintSpeechToken($passage, speechRun($passage))
        ->assertStatus(429)
        ->assertJsonPath('code', 'speech_daily_limit');
});

it('falls back to Tap when the service does not answer', function (): void {
    Http::fake(['*/v1/tokens' => Http::response(['code' => 'NOT_READY'], 503)]);
    $passage = speechPassage();
    $this->actingAs($reader = speechReader());
    $tokens = app(App\Services\Speech\SpeechTokenService::class);

    mintSpeechToken($passage, speechRun($passage))
        ->assertStatus(503)
        ->assertJsonPath('code', 'speech_unavailable');

    // The service answers `NOT_READY` on every restart, and no credential reached the
    // reader, so the day it reserved is not spent.
    expect($tokens->dailySecondsLeft($reader))->toBe(1800);
});

it('returns only what the refused mint reserved, not the reader\'s whole day', function (): void {
    Http::fakeSequence('*/v1/tokens')
        ->push([
            'token' => 'st_speech_'.str_repeat('p', 40).'.'.str_repeat('s', 43),
            'expires_at' => now()->addMinutes(5)->getTimestamp(),
        ])
        ->pushStatus(503);
    $passage = speechPassage();
    $this->actingAs($reader = speechReader());
    $tokens = app(App\Services\Speech\SpeechTokenService::class);

    $read = speechRun($passage, 60);
    mintSpeechToken($passage, $read)->assertOk();
    $tokens->release($reader, $read);
    expect($tokens->dailySecondsLeft($reader))->toBe(1740);

    mintSpeechToken($passage, speechRun($passage, 180))->assertStatus(503);

    expect($tokens->dailySecondsLeft($reader))->toBe(1740);
});

it('keeps what a reading reserved when the run is freed', function (): void {
    fakeMintOk();
    $passage = speechPassage();
    $this->actingAs($reader = speechReader());
    $tokens = app(App\Services\Speech\SpeechTokenService::class);
    $run = speechRun($passage);

    mintSpeechToken($passage, $run)->assertOk();
    expect($tokens->dailySecondsLeft($reader))->toBe(1620);

    // The credential the mint issued is still good for its one live session whatever the
    // board does next, so freeing the run returns the claim and never the day.
    $tokens->release($reader, $run);
    expect($tokens->dailySecondsLeft($reader))->toBe(1620);
});

it('opens the microphone on the reading board only while the feature is on', function (): void {
    $passage = speechPassage();

    config()->set('speech.enabled', false);
    expect((string) $this->get('/uz/games/speed-reading/'.$passage->public_id)->assertOk()->headers->get('Permissions-Policy'))
        ->toContain('microphone=()');

    config()->set('speech.enabled', true);
    expect((string) $this->get('/uz/games/speed-reading/'.$passage->public_id)->assertOk()->headers->get('Permissions-Policy'))
        ->toContain('microphone=(self)');
});

function submitProbe(ReadingPassage $passage, string $playToken)
{
    return test()->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $playToken,
        'marks' => [['index' => 0, 'state' => 'correct']],
    ]);
}

it('charges the reading it reserved, however early it is handed in', function (): void {
    fakeMintOk();
    $passage = speechPassage();
    $this->actingAs($reader = speechReader());
    $tokens = app(App\Services\Speech\SpeechTokenService::class);
    $run = speechRun($passage);

    mintSpeechToken($passage, $run)->assertOk();
    expect($tokens->dailySecondsLeft($reader))->toBe(1620);

    // A submit one second into a reading would otherwise buy a usable credential for a
    // second of the day: the reservation stands and only the claim is freed.
    submitProbe($passage, $run)->assertOk();

    expect($tokens->dailySecondsLeft($reader))->toBe(1620);
});

it('returns no read-aloud time for a reading that never asked for the microphone', function (): void {
    fakeMintOk();
    $passage = speechPassage();
    $this->actingAs($reader = speechReader());
    $tokens = app(App\Services\Speech\SpeechTokenService::class);

    $spoken = speechRun($passage);
    mintSpeechToken($passage, $spoken)->assertOk();
    $tokens->release($reader, $spoken);
    expect($tokens->dailySecondsLeft($reader))->toBe(1620);

    $tapped = speechRun($passage);
    submitProbe($passage, $tapped)->assertOk();

    expect($tokens->dailySecondsLeft($reader))->toBe(1620);
});

it('frees the reading it holds so the next one can mint', function (): void {
    fakeMintOk();
    $passage = speechPassage();
    $this->actingAs(speechReader());
    $first = speechRun($passage);

    mintSpeechToken($passage, $first)->assertOk();

    $second = speechRun($passage);
    mintSpeechToken($passage, $second)->assertStatus(429);

    $this->postJson('/uz/games/speech/release', ['play_token' => $first])
        ->assertOk()
        ->assertJsonPath('code', 'speech_run_released');

    mintSpeechToken($passage, $second)->assertOk();
});

it('lets nobody but the signed-in reader free a reading', function (): void {
    $this->postJson('/uz/games/speech/release', ['play_token' => str_repeat('a', 40)])->assertStatus(401);
});

it('charges a reading once when its claim was freed before it was handed in', function (): void {
    fakeMintOk();
    $passage = speechPassage();
    $this->actingAs($reader = speechReader());
    $tokens = app(App\Services\Speech\SpeechTokenService::class);
    $run = speechRun($passage);

    mintSpeechToken($passage, $run)->assertOk();
    expect($tokens->dailySecondsLeft($reader))->toBe(1620);

    // The board's own order: Stop reading frees the claim, and the adult's review comes
    // between that and the submit. Neither step touches the day a second time.
    $this->postJson('/uz/games/speech/release', ['play_token' => $run])->assertOk();
    expect($tokens->dailySecondsLeft($reader))->toBe(1620);

    $this->travel(60)->seconds();
    submitProbe($passage, $run)->assertOk();

    expect($tokens->dailySecondsLeft($reader))->toBe(1620);
});

it('reserves the length the run declared, not the longest the board offers', function (): void {
    fakeMintOk();
    $passage = speechPassage();
    $this->actingAs($reader = speechReader());
    $tokens = app(App\Services\Speech\SpeechTokenService::class);

    mintSpeechToken($passage, speechRun($passage, 30))->assertOk();

    expect($tokens->dailySecondsLeft($reader))->toBe(1770);
});

it('issues a credential no longer than the run it was minted for', function (): void {
    fakeMintOk();
    $passage = speechPassage();
    $this->actingAs(speechReader());

    mintSpeechToken($passage, speechRun($passage, 30))->assertOk();

    Http::assertSent(fn ($request): bool => $request->url() === 'http://127.0.0.1:8770/v1/tokens'
        && (int) $request->data()['ttl'] === 90);
});

it('leaves an abandoned short reading the rest of its day', function (): void {
    fakeMintOk();
    $passage = speechPassage();
    $this->actingAs($reader = speechReader());
    $tokens = app(App\Services\Speech\SpeechTokenService::class);

    // Six readings started and walked away from: the reservation each one keeps is its own
    // length, so the day a reader never spent is still theirs.
    foreach (range(1, 6) as $ignored) {
        $run = speechRun($passage, 30);
        mintSpeechToken($passage, $run)->assertOk();
        $this->postJson('/uz/games/speech/release', ['play_token' => $run])->assertOk();
    }

    expect($tokens->dailySecondsLeft($reader))->toBe(1620);
    expect(App\Services\Speech\ReadAloudAvailability::for($passage, $reader))
        ->toBe(App\Services\Speech\ReadAloudAvailability::OPEN);
});

it('charges a declared reading the length it declared', function (): void {
    fakeMintOk();
    $passage = speechPassage();
    $this->actingAs($reader = speechReader());
    $tokens = app(App\Services\Speech\SpeechTokenService::class);
    $run = speechRun($passage, 60);

    mintSpeechToken($passage, $run)->assertOk();
    expect($tokens->dailySecondsLeft($reader))->toBe(1740);

    $this->travel(20)->seconds();
    submitProbe($passage, $run)->assertOk();

    expect($tokens->dailySecondsLeft($reader))->toBe(1740);
});

it('refuses a start whose length the dialog never offered', function (): void {
    $passage = speechPassage();
    $this->actingAs(speechReader());

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start', ['duration' => 5])
        ->assertStatus(422);
});
