<?php

use App\Models\Plan;
use App\Models\ReadingPassage;
use App\Models\ReadingProbe;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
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

it('carries the read-aloud mode from the start, never from what the submit claims', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    $this->actingAs($user);

    $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start', [
        'marking_mode' => 'read_aloud',
    ]);
    $start->assertOk();

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => (string) $start->json('data.play_token'),
        'marks' => [['index' => 0, 'state' => 'correct']],
        'speech_request_id' => str_repeat('e5f6', 8),
        // A submit cannot name its own mode: the field does not exist, and a start that
        // declared tap stays tap however the client behaves afterwards.
        'marking_mode' => 'tap',
    ])->assertOk();

    expect(ReadingProbe::query()->firstOrFail()->marking_mode)
        ->toBe(\App\Services\Reading\ReadingProbeSession::MODE_READ_ALOUD);
});

it('stores a start that declared nothing as tap, and refuses one that declared a third mode', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    $this->actingAs($user);

    // A cached older bundle posts no mode at all: it reads as tap rather than 422.
    $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start');
    $start->assertOk();

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => (string) $start->json('data.play_token'),
        'marks' => [['index' => 0, 'state' => 'correct']],
    ])->assertOk();

    expect(ReadingProbe::query()->firstOrFail()->marking_mode)
        ->toBe(\App\Services\Reading\ReadingProbeSession::MODE_TAP);

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start', [
        'marking_mode' => 'recognizer',
    ])->assertStatus(422);
});

it('returns the mode to a guest reading without writing a row for it', function (): void {
    $passage = readingPassage();

    $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start', [
        'marking_mode' => 'tap',
    ]);
    $start->assertOk();

    $spent = app(\App\Services\Reading\ReadingProbeSession::class)->spend(
        $passage,
        (string) $start->json('data.play_token'),
        session()->driver(),
        null,
    );

    // Both branches of one seam: the guest branch carries the mode and stores nothing.
    expect($spent)->toBeArray()
        ->and($spent['mode'])->toBe(\App\Services\Reading\ReadingProbeSession::MODE_TAP)
        ->and(ReadingProbe::query()->count())->toBe(0);
});

it('keeps the marking mode column on the probes table, defaulting a row written without it to tap', function (): void {
    expect(\Illuminate\Support\Facades\Schema::hasColumn('reading_probes', 'marking_mode'))->toBeTrue();

    $user = readingUser();
    $passage = readingPassage();

    // The executed default is what backfills every row written before the column existed.
    $id = \Illuminate\Support\Facades\DB::table('reading_probes')->insertGetId([
        'public_id' => (string) Str::uuid(),
        'reading_passage_id' => $passage->getKey(),
        'user_id' => $user->getKey(),
        'words_read' => 1,
        'errors_count' => 0,
        'correct_count' => 1,
        'elapsed_seconds' => 10,
        'wcpm' => 6,
        'accuracy' => 100,
        'marks' => json_encode([]),
        'started_at' => now(),
        'submitted_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    expect(ReadingProbe::query()->findOrFail($id)->marking_mode)
        ->toBe(\App\Services\Reading\ReadingProbeSession::MODE_TAP);
});

it('shows the read-aloud marker in both history layouts only while the flag is on', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    foreach ([\App\Services\Reading\ReadingProbeSession::MODE_READ_ALOUD, \App\Services\Reading\ReadingProbeSession::MODE_TAP] as $mode) {
        app(\App\Services\Reading\ReadingPassageService::class)->storeProbe(
            $passage,
            $user,
            [
                'marks' => [], 'words_read' => 1, 'errors_count' => 0, 'correct_count' => 1,
                'elapsed_seconds' => 10, 'wcpm' => 6, 'accuracy' => 100,
            ],
            now()->getTimestamp(),
            null,
            $mode,
        );
    }

    $this->actingAs($user);

    // The page serves rows that pre-date the feature, so the flag gates the marker and
    // never the history itself.
    config(['speech.enabled' => false]);
    $dark = $this->get('/uz/games/speed-reading/history');
    $dark->assertOk();
    $dark->assertDontSee(__('speed_reading.history.read_aloud'), false);

    config(['speech.enabled' => true]);
    $lit = $this->get('/uz/games/speed-reading/history');
    $lit->assertOk();

    // Three renderings of the same pair: the card layout and the table's head and body.
    expect(substr_count($lit->getContent(), __('speed_reading.history.read_aloud')))->toBeGreaterThanOrEqual(3);
    expect(substr_count($lit->getContent(), e(__('speed_reading.history.read_aloud_hint'))))->toBeGreaterThanOrEqual(2);
});

it('stores the transcript and the recording id beside a read-aloud reading', function (): void {
    $user = readingUser();
    $passage = readingPassage();
    $requestId = str_repeat('a1b2', 8);

    $this->actingAs($user);

    $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start', [
        'marking_mode' => 'read_aloud',
    ]);
    $start->assertOk();

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => (string) $start->json('data.play_token'),
        'marks' => [['index' => 0, 'state' => 'correct']],
        'transcript' => 'bir kuni kichkina quyon',
        'speech_request_id' => $requestId,
    ])->assertOk();

    $probe = ReadingProbe::query()->firstOrFail();

    expect($probe->speech_request_id)->toBe($requestId)
        ->and($probe->transcript)->not->toBeNull()
        ->and($probe->transcript->text)->toBe('bir kuni kichkina quyon');
});

it('refuses a transcript or a recording id on a tap reading instead of dropping it', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    $this->actingAs($user);

    foreach ([['transcript' => 'bir kuni'], ['speech_request_id' => str_repeat('f', 32)]] as $extra) {
        $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start');
        $start->assertOk();

        $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', array_merge([
            'play_token' => (string) $start->json('data.play_token'),
            'marks' => [['index' => 0, 'state' => 'correct']],
        ], $extra))
            ->assertStatus(422)
            ->assertJsonPath('code', 'transcript_not_expected');
    }

    expect(ReadingProbe::query()->count())->toBe(0)
        ->and(\App\Models\ReadingProbeTranscript::query()->count())->toBe(0);
});

it('refuses a recording id that is not the service\'s own shape', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    $this->actingAs($user);

    $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start', [
        'marking_mode' => 'read_aloud',
    ]);
    $start->assertOk();

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => (string) $start->json('data.play_token'),
        'marks' => [['index' => 0, 'state' => 'correct']],
        'speech_request_id' => 'not-a-uuid4-hex',
    ])->assertStatus(422);
});

it('keeps the reading when the transcript cannot be written', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    // The score commits first and the transcript is best-effort beside it, so a child
    // table that cannot take the row costs the child nothing.
    \Illuminate\Support\Facades\Schema::drop('reading_probe_transcripts');

    $probe = app(\App\Services\Reading\ReadingPassageService::class)->storeProbe(
        $passage,
        $user,
        [
            'marks' => [], 'words_read' => 1, 'errors_count' => 0, 'correct_count' => 1,
            'elapsed_seconds' => 10, 'wcpm' => 6, 'accuracy' => 100,
        ],
        now()->getTimestamp(),
        null,
        \App\Services\Reading\ReadingProbeSession::MODE_READ_ALOUD,
        'bir kuni kichkina quyon',
        str_repeat('b', 32),
    );

    expect($probe->exists)->toBeTrue()
        ->and(ReadingProbe::query()->count())->toBe(1)
        ->and($probe->wcpm)->toBe(6);
});

it('cascades the transcript when the reading is deleted, and keeps the probe table addressable', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    expect(\Illuminate\Support\Facades\Schema::hasTable('reading_probe_transcripts'))->toBeTrue()
        ->and(\Illuminate\Support\Facades\Schema::hasColumn('reading_probes', 'speech_request_id'))->toBeTrue();

    $probe = app(\App\Services\Reading\ReadingPassageService::class)->storeProbe(
        $passage,
        $user,
        [
            'marks' => [], 'words_read' => 1, 'errors_count' => 0, 'correct_count' => 1,
            'elapsed_seconds' => 10, 'wcpm' => 6, 'accuracy' => 100,
        ],
        now()->getTimestamp(),
        null,
        \App\Services\Reading\ReadingProbeSession::MODE_READ_ALOUD,
        'bir kuni kichkina quyon',
    );

    expect(\App\Models\ReadingProbeTranscript::query()->count())->toBe(1);

    // The executed cascade, not the declaration, at both levels a deletion travels:
    // deleting the probe takes the transcript, and deleting the passage takes both.
    // The users row itself is held by other tables under RESTRICT, so the account path
    // is covered by the deletion window's own suite, not here.
    $probe->delete();
    expect(\App\Models\ReadingProbeTranscript::query()->count())->toBe(0);

    $second = app(\App\Services\Reading\ReadingPassageService::class)->storeProbe(
        $passage,
        $user,
        [
            'marks' => [], 'words_read' => 1, 'errors_count' => 0, 'correct_count' => 1,
            'elapsed_seconds' => 10, 'wcpm' => 6, 'accuracy' => 100,
        ],
        now()->getTimestamp(),
        null,
        \App\Services\Reading\ReadingProbeSession::MODE_READ_ALOUD,
        'ikkinchi o\'qish',
    );

    expect($second->transcript()->exists())->toBeTrue();

    $passage->forceDelete();

    expect(ReadingProbe::query()->count())->toBe(0)
        ->and(\App\Models\ReadingProbeTranscript::query()->count())->toBe(0);
});

it('prunes a transcript past the retention and keeps one inside it', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    $store = function (int $daysAgo) use ($passage, $user): \App\Models\ReadingProbeTranscript {
        Carbon::setTestNow(now()->subDays($daysAgo));

        $probe = app(\App\Services\Reading\ReadingPassageService::class)->storeProbe(
            $passage,
            $user,
            [
                'marks' => [], 'words_read' => 1, 'errors_count' => 0, 'correct_count' => 1,
                'elapsed_seconds' => 10, 'wcpm' => 6, 'accuracy' => 100,
            ],
            now()->getTimestamp(),
            null,
            \App\Services\Reading\ReadingProbeSession::MODE_READ_ALOUD,
            'bir kuni kichkina quyon',
        );

        Carbon::setTestNow();

        return $probe->transcript()->firstOrFail();
    };

    $old = $store(31);
    $fresh = $store(29);

    // Counting first, because the command's own preview must not delete anything.
    $this->artisan('reading:prune-probe-transcripts')->assertSuccessful();
    expect(\App\Models\ReadingProbeTranscript::query()->count())->toBe(2);

    $this->artisan('reading:prune-probe-transcripts --apply')->assertSuccessful();

    expect(\App\Models\ReadingProbeTranscript::query()->whereKey($old->getKey())->exists())->toBeFalse()
        ->and(\App\Models\ReadingProbeTranscript::query()->whereKey($fresh->getKey())->exists())->toBeTrue()
        ->and(ReadingProbe::query()->count())->toBe(2);
});

it('keeps the data when the retention number is absent, zero or below the floor', function (): void {
    foreach ([null, 0, '', 'nonsense', 7] as $value) {
        config()->set('speech.retention_days', $value);

        // An absent or small value must fail to keeping the data, never to deleting today's.
        expect(\App\Services\Speech\SpeechRetention::days())->toBe(30);
    }

    config()->set('speech.retention_days', 45);
    expect(\App\Services\Speech\SpeechRetention::days())->toBe(45);
});

it('stores the mode the reading actually used, not the one it opened with', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    $this->actingAs($user);

    // The reader chose read-aloud, and openSpeech() then fell back to tapping: a refused
    // microphone, a mint the service would not answer, a socket that never opened. The
    // submit carries no recording id, which is the only proof the recognizer ran.
    $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start', [
        'marking_mode' => 'read_aloud',
    ]);
    $start->assertOk();

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => (string) $start->json('data.play_token'),
        'marks' => [['index' => 0, 'state' => 'correct']],
    ])->assertOk();

    $probe = ReadingProbe::query()->firstOrFail();

    expect($probe->marking_mode)->toBe(\App\Services\Reading\ReadingProbeSession::MODE_TAP)
        ->and($probe->speech_request_id)->toBeNull()
        ->and($probe->transcript)->toBeNull();
});

it('keeps the read-aloud mode for a reading the recognizer did run', function (): void {
    $user = readingUser();
    $passage = readingPassage();
    $requestId = str_repeat('c3d4', 8);

    $this->actingAs($user);

    $start = $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start', [
        'marking_mode' => 'read_aloud',
    ]);
    $start->assertOk();

    $this->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => (string) $start->json('data.play_token'),
        'marks' => [['index' => 0, 'state' => 'correct']],
        'speech_request_id' => $requestId,
    ])->assertOk();

    expect(ReadingProbe::query()->firstOrFail())
        ->marking_mode->toBe(\App\Services\Reading\ReadingProbeSession::MODE_READ_ALOUD)
        ->speech_request_id->toBe($requestId);
});

it('keeps a transcript no longer than its own retention when the account is deleted', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    app(\App\Services\Reading\ReadingPassageService::class)->storeProbe(
        $passage,
        $user,
        [
            'marks' => [], 'words_read' => 1, 'errors_count' => 0, 'correct_count' => 1,
            'elapsed_seconds' => 10, 'wcpm' => 6, 'accuracy' => 100,
        ],
        now()->getTimestamp(),
        null,
        \App\Services\Reading\ReadingProbeSession::MODE_READ_ALOUD,
        'bir kuni kichkina quyon',
        str_repeat('d', 32),
    );

    // The account is soft-deleted and reading_probes is not on the erasure sweep's table
    // list, so no foreign key cascade fires: the transcript outlives the deletion and the
    // prune is the only thing that ends it. Asserted so the published clause is written
    // against what the code does, not against what cascadeOnDelete suggests.
    $user->delete();

    expect(\App\Models\ReadingProbeTranscript::query()->count())->toBe(1);

    Carbon::setTestNow(now()->addDays(31));
    $this->artisan('reading:prune-probe-transcripts --apply')->assertSuccessful();
    Carbon::setTestNow();

    expect(\App\Models\ReadingProbeTranscript::query()->count())->toBe(0)
        ->and(ReadingProbe::query()->count())->toBe(1);
});

it('never writes the transcript text into the log when the insert fails', function (): void {
    $user = readingUser();
    $passage = readingPassage();
    $secret = 'bir kuni kichkina quyon bogga chiqdi';

    Log::spy();

    // The real failure shape: QueryException carries the bindings interpolated into its
    // message, so logging getMessage() would copy the whole transcript into laravel.log,
    // where the prune cannot reach it.
    Schema::drop('reading_probe_transcripts');

    $probe = app(\App\Services\Reading\ReadingPassageService::class)->storeProbe(
        $passage,
        $user,
        [
            'marks' => [], 'words_read' => 1, 'errors_count' => 0, 'correct_count' => 1,
            'elapsed_seconds' => 10, 'wcpm' => 6, 'accuracy' => 100,
        ],
        now()->getTimestamp(),
        null,
        \App\Services\Reading\ReadingProbeSession::MODE_READ_ALOUD,
        $secret,
        str_repeat('a', 32),
    );

    // The score still commits: a transcript that cannot be stored costs the reading nothing.
    expect($probe->exists)->toBeTrue();

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context) use ($secret): bool {
        return $message === 'reading.transcript_write_failed'
            && ! str_contains(json_encode($context), $secret)
            && ! array_key_exists('reason', $context)
            && array_key_exists('exception', $context);
    });
});

it('treats a recording id of the wrong shape as absent', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    foreach (['not-hex-at-all-not-hex-at-all-xx', str_repeat('f', 31), str_repeat('f', 33), 'ABCDEF0123456789abcdef0123456789'] as $candidate) {
        $probe = app(\App\Services\Reading\ReadingPassageService::class)->storeProbe(
            $passage,
            $user,
            [
                'marks' => [], 'words_read' => 1, 'errors_count' => 0, 'correct_count' => 1,
                'elapsed_seconds' => 10, 'wcpm' => 6, 'accuracy' => 100,
            ],
            now()->getTimestamp(),
            null,
            \App\Services\Reading\ReadingProbeSession::MODE_READ_ALOUD,
            null,
            $candidate,
        );

        // Stored as absent, never truncated into a key that resolves to no recording.
        expect($probe->speech_request_id)->toBeNull();
    }
});

it('sweeps a transcript whose created_at is null rather than keeping it forever', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    $probe = app(\App\Services\Reading\ReadingPassageService::class)->storeProbe(
        $passage,
        $user,
        [
            'marks' => [], 'words_read' => 1, 'errors_count' => 0, 'correct_count' => 1,
            'elapsed_seconds' => 10, 'wcpm' => 6, 'accuracy' => 100,
        ],
        now()->getTimestamp(),
        null,
        \App\Services\Reading\ReadingProbeSession::MODE_READ_ALOUD,
        'bir kuni',
        str_repeat('b', 32),
    );

    DB::table('reading_probe_transcripts')
        ->where('reading_probe_id', $probe->getKey())
        ->update(['created_at' => null]);

    $this->artisan('reading:prune-probe-transcripts --apply')->assertSuccessful();

    // A retention promise fails closed to deleting: NULL < cutoff is NULL, so without the
    // null branch this row would outlive every sweep.
    expect(\App\Models\ReadingProbeTranscript::query()->count())->toBe(0);
});

it('keeps a transcript that has not reached the cutoff', function (): void {
    $user = readingUser();
    $passage = readingPassage();

    app(\App\Services\Reading\ReadingPassageService::class)->storeProbe(
        $passage,
        $user,
        [
            'marks' => [], 'words_read' => 1, 'errors_count' => 0, 'correct_count' => 1,
            'elapsed_seconds' => 10, 'wcpm' => 6, 'accuracy' => 100,
        ],
        now()->getTimestamp(),
        null,
        \App\Services\Reading\ReadingProbeSession::MODE_READ_ALOUD,
        'bir kuni',
        str_repeat('c', 32),
    );

    Carbon::setTestNow(now()->addDays(29));
    $this->artisan('reading:prune-probe-transcripts --apply')->assertSuccessful();
    Carbon::setTestNow();

    expect(\App\Models\ReadingProbeTranscript::query()->count())->toBe(1);
});
