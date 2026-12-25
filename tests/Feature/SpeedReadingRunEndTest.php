<?php

use App\Models\AdminAuditLog;
use App\Models\ReadingPassage;
use App\Models\ReadingProbe;
use App\Models\User;
use App\Services\Reading\ReadingPassageService;
use App\Services\Reading\ReadingPassageText;
use App\Services\Reading\ReadingProbeScorer;
use App\Services\Reading\ReadingProbeSession;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
    Carbon::setTestNow(Carbon::parse('2026-12-24 19:41:00'));
});

afterEach(function (): void {
    Carbon::setTestNow();
});

function runEndPassage(int $words = 46): ReadingPassage
{
    $body = implode(' ', array_map(static fn (int $index): string => 'soz'.$index, range(1, $words)));

    return ReadingPassage::query()->create([
        'public_id' => (string) Str::uuid(),
        'user_id' => null,
        'title' => 'Kuz',
        'language' => 'uz',
        'body' => $body,
        'word_count' => ReadingPassageText::wordCount($body),
        'visibility' => ReadingPassage::VISIBILITY_PUBLIC,
        'source' => ReadingPassage::SOURCE_MANUAL,
    ]);
}

function runEndStart(ReadingPassage $passage, int $duration = 60, string $mode = ReadingProbeSession::MODE_READ_ALOUD): string
{
    return (string) test()->postJson('/uz/games/speed-reading/'.$passage->public_id.'/start', [
        'marking_mode' => $mode,
        'duration' => $duration,
    ])->assertOk()->json('data.play_token');
}

function runEndClock(ReadingPassage $passage, string $token, string $event): TestResponse
{
    return test()->postJson('/uz/games/speed-reading/'.$passage->public_id.'/clock', [
        'play_token' => $token,
        'event' => $event,
    ]);
}

/**
 * @return list<array{index: int, state: string}>
 */
function runEndMarks(int $correct, int $errors = 0): array
{
    $marks = [];

    for ($index = 0; $index < $correct + $errors; $index++) {
        $marks[] = ['index' => $index, 'state' => $index < $correct ? 'correct' : 'error'];
    }

    return $marks;
}

function runEndSubmit(ReadingPassage $passage, string $token, array $marks, array $extra = []): TestResponse
{
    return test()->postJson('/uz/games/speed-reading/'.$passage->public_id.'/probes', [
        'play_token' => $token,
        'marks' => $marks,
        ...$extra,
    ]);
}

function runEndCorrect(ReadingPassage $passage, string $probe, array $marks): TestResponse
{
    return test()->patchJson('/uz/games/speed-reading/'.$passage->public_id.'/probes/'.$probe, ['marks' => $marks]);
}

it('counts the time read and not the time after it', function (bool $guest): void {
    $guest || $this->actingAs(User::factory()->create());
    $passage = runEndPassage();
    $token = runEndStart($passage);

    $this->travel(40)->seconds();
    runEndClock($passage, $token, 'end')->assertNoContent();
    $this->travel(26)->seconds();

    $response = runEndSubmit($passage, $token, runEndMarks(33, 13))->assertOk();

    expect($response->json('data.elapsed_seconds'))->toBe(40)
        ->and($response->json('data.wcpm'))->toBe(50)
        ->and($response->json('data.accuracy'))->toBe(72)
        ->and($response->json('data.time_is_limit'))->toBeFalse();
})->with(['account' => false, 'guest' => true]);

it('never counts more than the chosen length, and says when that length is a guess', function (bool $guest): void {
    $guest || $this->actingAs(User::factory()->create());
    $passage = runEndPassage();

    $token = runEndStart($passage);
    $this->travel(120)->seconds();
    $unended = runEndSubmit($passage, $token, runEndMarks(30))->assertOk();
    expect($unended->json('data.elapsed_seconds'))->toBe(60)
        ->and($unended->json('data.time_is_limit'))->toBeTrue();

    $token = runEndStart($passage);
    $this->travel(63)->seconds();
    runEndClock($passage, $token, 'end')->assertNoContent();
    $ended = runEndSubmit($passage, $token, runEndMarks(30))->assertOk();
    expect($ended->json('data.elapsed_seconds'))->toBe(60)
        ->and($ended->json('data.time_is_limit'))->toBeFalse();
})->with(['account' => false, 'guest' => true]);

it('counts the whole length when the page lost the end, and keeps an end that did arrive', function (): void {
    $this->actingAs(User::factory()->create());
    $passage = runEndPassage();

    $token = runEndStart($passage);
    $this->travel(45)->seconds();
    $lost = runEndSubmit($passage, $token, runEndMarks(30), ['clock_lost' => true])->assertOk();
    expect($lost->json('data.elapsed_seconds'))->toBe(60)
        ->and($lost->json('data.time_is_limit'))->toBeTrue();

    $token = runEndStart($passage);
    $this->travel(40)->seconds();
    runEndClock($passage, $token, 'end')->assertNoContent();
    $this->travel(5)->seconds();
    $arrived = runEndSubmit($passage, $token, runEndMarks(30), ['clock_lost' => true])->assertOk();
    expect($arrived->json('data.elapsed_seconds'))->toBe(40)
        ->and($arrived->json('data.time_is_limit'))->toBeFalse();
});

it('refuses a run handed in after an hour, with and without its end', function (bool $ended): void {
    $this->actingAs(User::factory()->create());
    $passage = runEndPassage();
    $token = runEndStart($passage);

    $this->travel(40)->seconds();
    ! $ended || runEndClock($passage, $token, 'end')->assertNoContent();
    $this->travel(3561)->seconds();

    runEndSubmit($passage, $token, runEndMarks(30))
        ->assertStatus(422)
        ->assertJsonPath('code', 'reading_run_too_long');
    expect(ReadingProbe::query()->count())->toBe(0);
})->with(['without' => false, 'with' => true]);

it('starts the clock again when somebody listens, once', function (bool $guest): void {
    $guest || $this->actingAs(User::factory()->create());
    $passage = runEndPassage();
    $token = runEndStart($passage);

    $this->travel(5)->seconds();
    runEndClock($passage, $token, 'begin')->assertNoContent();
    $this->travel(20)->seconds();
    runEndClock($passage, $token, 'begin')->assertNoContent();
    $this->travel(20)->seconds();
    runEndClock($passage, $token, 'end')->assertNoContent();
    $this->travel(10)->seconds();
    runEndClock($passage, $token, 'end')->assertNoContent();
    runEndClock($passage, $token, 'begin')->assertNoContent();

    expect(runEndSubmit($passage, $token, runEndMarks(30))->assertOk()->json('data.elapsed_seconds'))->toBe(40);
})->with(['account' => false, 'guest' => true]);

it('moves the start only within thirty seconds', function (bool $guest): void {
    $guest || $this->actingAs(User::factory()->create());
    $passage = runEndPassage();

    $token = runEndStart($passage);
    $this->travel(30)->seconds();
    runEndClock($passage, $token, 'begin')->assertNoContent();
    $this->travel(10)->seconds();
    expect(runEndSubmit($passage, $token, runEndMarks(5))->json('data.elapsed_seconds'))->toBe(10);

    $token = runEndStart($passage);
    $this->travel(31)->seconds();
    runEndClock($passage, $token, 'begin')->assertStatus(409)->assertJsonPath('code', 'reading_clock_late');
    $this->travel(9)->seconds();
    expect(runEndSubmit($passage, $token, runEndMarks(5))->json('data.elapsed_seconds'))->toBe(40);
})->with(['account' => false, 'guest' => true]);

it('refuses the clock of a run that is spent, unknown or somebody else\'s', function (): void {
    $passage = runEndPassage();
    $this->actingAs(User::factory()->create());
    $foreign = runEndStart($passage);

    $this->actingAs(User::factory()->create());
    $spent = runEndStart($passage);
    runEndSubmit($passage, $spent, runEndMarks(5))->assertOk();

    foreach ([$foreign, $spent, str_repeat('a', 40)] as $token) {
        foreach (['begin', 'end'] as $event) {
            runEndClock($passage, $token, $event)->assertStatus(403)->assertJsonPath('code', 'invalid_play_token');
        }
    }

    runEndClock($passage, $spent, 'pause')->assertStatus(422);

    app('auth')->guard()->logout();
    runEndClock($passage, $foreign, 'end')->assertStatus(403);
});

it('keeps the clock of a private passage from another account', function (): void {
    $owner = User::factory()->create();
    $passage = runEndPassage();
    $passage->update(['user_id' => $owner->getKey(), 'visibility' => ReadingPassage::VISIBILITY_PRIVATE]);

    $this->actingAs(User::factory()->create());
    runEndClock($passage, str_repeat('a', 40), 'end')->assertNotFound();
});

it('counts the marks again with the time that was stored', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    $passage = runEndPassage();
    $token = runEndStart($passage);
    $this->travel(40)->seconds();
    runEndClock($passage, $token, 'end');
    $probe = (string) runEndSubmit($passage, $token, runEndMarks(33, 13), [
        'reader_name' => 'Anvar',
        'speech_request_id' => str_repeat('a', 32),
    ])->assertOk()->json('data.probe_id');
    $before = ReadingProbe::query()->firstOrFail();

    $this->travel(29)->minutes();
    $written = [];
    DB::listen(function (QueryExecuted $query) use (&$written): void {
        if (str_starts_with($query->sql, 'update "reading_probes"')) {
            $written[] = $query->sql;
        }
    });
    $response = runEndCorrect($passage, $probe, runEndMarks(40, 6))->assertOk();

    expect($written)->toHaveCount(1)
        ->and($written[0])->toContain('"started_at" = ?');

    expect($response->json('data'))->toMatchArray([
        'saved' => true,
        'probe_id' => $probe,
        'wcpm' => 60,
        'accuracy' => 87,
        'words_read' => 46,
        'correct_count' => 40,
        'errors_count' => 6,
        'elapsed_seconds' => 40,
        'reader_name' => 'Anvar',
    ]);

    $after = ReadingProbe::query()->sole();
    expect($after->wcpm)->toBe(60)
        ->and($after->accuracy)->toBe(87)
        ->and($after->words_read)->toBe(46)
        ->and($after->correct_count)->toBe(40)
        ->and($after->errors_count)->toBe(6)
        ->and($after->marks)->toHaveCount(46)
        ->and($after->marks[35]['state'])->toBe('correct')
        ->and($after->elapsed_seconds)->toBe(40)
        ->and($after->reader_name)->toBe('Anvar')
        ->and($after->marking_mode)->toBe($before->marking_mode)
        ->and($after->started_at->equalTo($before->started_at))->toBeTrue()
        ->and($after->submitted_at->equalTo($before->submitted_at))->toBeTrue();
});

it('refuses a correction that is not the reader\'s, late, or incomplete', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);
    $passage = runEndPassage();
    $token = runEndStart($passage);
    $this->travel(40)->seconds();
    $probe = (string) runEndSubmit($passage, $token, runEndMarks(10))->assertOk()->json('data.probe_id');
    $stored = ReadingProbe::query()->sole()->getAttributes();

    $gap = [['index' => 0, 'state' => 'correct'], ['index' => 2, 'state' => 'correct']];
    runEndCorrect($passage, $probe, $gap)->assertStatus(422)->assertJsonPath('code', 'reading_marks_gap');
    runEndCorrect($passage, $probe, [['index' => 900, 'state' => 'correct']])->assertStatus(422)->assertJsonPath('code', 'no_words_marked');
    runEndCorrect($passage, $probe, [['index' => 0, 'state' => 'skipped']])->assertStatus(422);
    runEndCorrect($passage, $probe, [])->assertStatus(422);
    runEndCorrect(runEndPassage(), $probe, runEndMarks(5))->assertNotFound();

    $this->actingAs(User::factory()->create());
    runEndCorrect($passage, $probe, runEndMarks(5))->assertNotFound();

    app('auth')->guard()->logout();
    runEndCorrect($passage, $probe, runEndMarks(5))->assertUnauthorized();

    $this->actingAs($user);
    $this->travel(31)->minutes();
    $late = runEndCorrect($passage, $probe, runEndMarks(5))->assertStatus(403)->assertJsonPath('code', 'reading_correction_closed');
    expect($late->json('message'))->toContain('30 daqiqa')
        ->and(ReadingProbe::query()->sole()->getAttributes())->toBe($stored);
});

it('keeps an administrator who has entered as a user from rewriting that user\'s result', function (): void {
    $reader = User::factory()->create();
    $this->actingAs($reader);
    $passage = runEndPassage();
    $probe = (string) runEndSubmit($passage, runEndStart($passage), runEndMarks(10))->assertOk()->json('data.probe_id');
    $stored = ReadingProbe::query()->sole()->getAttributes();
    $administrator = User::factory()->create();

    $this->withSession([
        'admin.impersonator_id' => $administrator->getKey(),
        'admin.impersonator_name' => $administrator->name,
        'admin.impersonation_target_id' => $reader->getKey(),
    ]);
    runEndCorrect($passage, $probe, runEndMarks(5))
        ->assertStatus(403)
        ->assertJsonPath('code', 'impersonation_blocked')
        ->assertJsonPath('message_key', 'common.impersonation.blocked')
        ->assertJsonPath('message', __('common.impersonation.blocked', [], 'uz'));

    expect(ReadingProbe::query()->sole()->getAttributes())->toBe($stored)
        ->and(AdminAuditLog::query()->where('action', 'user.impersonation_critical_action_blocked')->count())->toBe(1);

    $this->withSession(['admin.impersonator_id' => null]);
    runEndCorrect($passage, $probe, runEndMarks(5))->assertOk();
    expect(ReadingProbe::query()->sole()->correct_count)->toBe(5);
});

it('scores an administrator\'s reading inside a user\'s account and leaves that history alone', function (): void {
    $reader = User::factory()->create();
    $this->actingAs($reader);
    $passage = runEndPassage();
    $administrator = User::factory()->create();

    $this->withSession([
        'admin.impersonator_id' => $administrator->getKey(),
        'admin.impersonator_name' => $administrator->name,
        'admin.impersonation_target_id' => $reader->getKey(),
    ]);
    $token = runEndStart($passage);
    $this->travel(30)->seconds();
    runEndSubmit($passage, $token, runEndMarks(10))
        ->assertOk()
        ->assertJsonPath('code', 'reading_probe_scored')
        ->assertJsonPath('data.saved', false)
        ->assertJsonPath('data.probe_id', null)
        ->assertJsonPath('data.correct_count', 10)
        ->assertJsonPath('data.wcpm', 20);

    expect(ReadingProbe::query()->count())->toBe(0);

    $this->withSession(['admin.impersonator_id' => null]);
    runEndSubmit($passage, runEndStart($passage), runEndMarks(10))->assertOk()->assertJsonPath('data.saved', true);
    expect(ReadingProbe::query()->count())->toBe(1);
});

it('answers a list longer than a passage can be without reading its marks', function (): void {
    $this->actingAs(User::factory()->create());
    $passage = runEndPassage();
    $token = runEndStart($passage);
    $probe = (string) runEndSubmit($passage, $token, runEndMarks(10))->assertOk()->json('data.probe_id');
    $unreadable = array_fill(0, ReadingPassageText::MAX_WORDS + 1, ['index' => 'x']);

    expect(array_keys(runEndSubmit($passage, runEndStart($passage), $unreadable)->assertStatus(422)->json('errors')))->toBe(['marks'])
        ->and(array_keys(runEndCorrect($passage, $probe, $unreadable)->assertStatus(422)->json('errors')))->toBe(['marks'])
        ->and(runEndCorrect($passage, $probe, array_slice($unreadable, 1))->assertStatus(422)->json('errors'))->toHaveKey('marks.0.index');
});

it('corrects nothing on a passage the reader may no longer read', function (): void {
    $reader = User::factory()->create();
    $this->actingAs($reader);
    $passage = runEndPassage();
    $probe = (string) runEndSubmit($passage, runEndStart($passage), runEndMarks(10))->assertOk()->json('data.probe_id');
    $passage->update(['user_id' => User::factory()->create()->getKey(), 'visibility' => ReadingPassage::VISIBILITY_PRIVATE]);

    runEndCorrect($passage, $probe, runEndMarks(5))->assertNotFound();
    expect(ReadingProbe::query()->sole()->words_read)->toBe(10);
});

it('stores the counts of the marks it stores, when two corrections meet', function (): void {
    $this->actingAs(User::factory()->create());
    $passage = runEndPassage();
    runEndSubmit($passage, runEndStart($passage), runEndMarks(33, 13))->assertOk();
    $service = app(ReadingPassageService::class);
    $scorer = app(ReadingProbeScorer::class);

    // Both requests read the row before either wrote it.
    $first = ReadingProbe::query()->sole();
    $second = ReadingProbe::query()->sole();
    $service->correctProbe($first, $scorer->score(runEndMarks(34, 12), 46, $first->elapsed_seconds));
    $service->correctProbe($second, $scorer->score(array_reverse(array_map(
        static fn (array $mark): array => ['index' => 45 - $mark['index'], 'state' => $mark['state']],
        runEndMarks(33, 13),
    )), 46, $second->elapsed_seconds));

    $stored = ReadingProbe::query()->sole();
    expect($stored->marks[0]['state'])->toBe('error')
        ->and($stored->correct_count)->toBe(33)
        ->and($stored->errors_count)->toBe(13);
});

it('tells the truth about who marked the words, in every language', function (string $locale, string $sentence): void {
    expect(trans('speed_reading.result.read_aloud', [], $locale).' '.trans('speed_reading.result.read_aloud_correct', [], $locale))->toBe($sentence);
})->with([
    ['uz', "So'zlarni kompyuter eshitib belgiladi. Xato belgilangan so'zni o'zingiz tuzatishingiz mumkin."],
    ['ru', 'Слова отметил компьютер по тому, что услышал. Неверно отмеченное слово можно исправить.'],
    ['en', 'The computer marked the words as it heard them. You can correct a word it marked wrongly.'],
    ['de', 'Der Computer hat die Wörter nach dem Gehörten markiert. Ein falsch markiertes Wort können Sie korrigieren.'],
    ['es', 'El ordenador marcó las palabras según lo que oyó. Puede corregir una palabra mal marcada.'],
]);
