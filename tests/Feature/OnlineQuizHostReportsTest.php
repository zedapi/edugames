<?php

use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\OnlineQuizReportService;
use App\Services\Games\OnlineQuizService;
use App\Services\Profile\AccountDeletionService;
use App\Services\Profile\AccountErasureService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->withHeaders(trustedBrowserContextHeaders());
});

function hostReportSet(User $author, string $name, string $visibility = 'public'): OnlineQuizSubject
{
    return OnlineQuizSubject::query()->create([
        'user_id' => $author->getKey(),
        'name' => $name,
        'slug' => str($name)->slug()->toString(),
        'language' => 'uz',
        'visibility' => $visibility,
        'is_active' => true,
    ]);
}

function hostReportSession(OnlineQuizSubject $set, ?User $host, string $pin, string $pupil): int
{
    $roomId = (int) DB::table('online_quiz_rooms')->insertGetId([
        'room_pin' => $pin,
        'subject_id' => $set->getKey(),
        'subject_name' => $set->name,
        'host_user_id' => $host?->getKey(),
        'host_name' => 'Teacher',
        'status' => 'finished',
        'total_questions' => 1,
        'started_at' => now()->subMinutes(20),
        'ended_at' => now()->subMinutes(5),
    ]);

    DB::table('online_quiz_room_players')->insert([
        'room_id' => $roomId, 'participant_id' => 'p1', 'nickname' => $pupil, 'avatar_code' => 'cat',
        'score' => 900, 'correct_count' => 1, 'answer_count' => 1, 'rank_position' => 1,
    ]);
    DB::table('online_quiz_answers')->insert([
        'room_id' => $roomId, 'participant_id' => 'p1', 'question_id' => 1, 'selected_option' => 1, 'is_correct' => 1, 'answered_at' => now(),
    ]);
    DB::table('online_quiz_room_question_stats')->insert([
        'room_id' => $roomId, 'question_id' => 1, 'question_text_snapshot' => 'Savol '.$pin,
        'question_options_snapshot' => '["Bir","Ikki"]', 'option_counts' => '[0,1]', 'correct_option' => 1,
        'total_players' => 1, 'answered_count' => 1, 'correct_count' => 1, 'correct_rate' => 100,
    ]);

    return $roomId;
}

function hostReportRows(int $roomId): array
{
    return [
        DB::table('online_quiz_rooms')->where('id', $roomId)->count(),
        DB::table('online_quiz_room_players')->where('room_id', $roomId)->count(),
        DB::table('online_quiz_answers')->where('room_id', $roomId)->count(),
        DB::table('online_quiz_room_question_stats')->where('room_id', $roomId)->count(),
    ];
}

it('lists only the sessions the signed-in teacher hosted, whoever owns the set', function (): void {
    [$author, $host] = User::factory()->count(2)->create()->all();
    $foreign = hostReportSet($author, 'Hayvonlar');
    $own = hostReportSet($host, 'Mevalar', 'private');
    hostReportSession($foreign, $host, '111111', 'Pupil-Alisher');
    hostReportSession($own, $host, '222222', 'Pupil-Valijon');
    hostReportSession($foreign, $author, '333333', 'Pupil-Samandar');
    hostReportSession($foreign, null, '444444', 'Pupil-Nodirbek');

    $this->actingAs($host)
        ->get('/uz/games/online-quiz/reports')
        ->assertOk()
        ->assertSee('PIN 111111')->assertSee('Hayvonlar')->assertSee('Pupil-Alisher')
        ->assertSee('PIN 222222')->assertSee('Mevalar')->assertSee('Pupil-Valijon')
        ->assertDontSee('PIN 333333')->assertDontSee('Pupil-Samandar')
        ->assertDontSee('PIN 444444')->assertDontSee('Pupil-Nodirbek');
});

it('opens a hosted session of another author without the set itself', function (): void {
    $author = User::factory()->create(['name' => 'Muallif Ism', 'email' => 'set-author@example.test']);
    $host = User::factory()->create();
    $set = hostReportSet($author, 'Hayvonlar');
    $room = hostReportSession($set, $host, '111111', 'Pupil-Alisher');

    $this->actingAs($host)
        ->get('/uz/games/online-quiz/reports/'.$room)
        ->assertOk()
        ->assertSee('Savol 111111')
        ->assertSee('Pupil-Alisher')
        ->assertDontSee('set-author@example.test')
        ->assertDontSee('Muallif Ism')
        ->assertDontSee('/games/online-quiz/subjects/'.$set->getKey(), false);
});

it('refuses a session to everyone but its host', function (): void {
    [$author, $host, $third] = User::factory()->count(3)->create()->all();
    $room = hostReportSession(hostReportSet($author, 'Hayvonlar'), $host, '111111', 'Pupil-Alisher');

    foreach ([$author, $third] as $user) {
        $this->actingAs($user)->get('/uz/games/online-quiz/reports/'.$room)->assertForbidden();
        $this->actingAs($user)->delete('/uz/games/online-quiz/reports/'.$room)->assertForbidden();
    }

    expect(hostReportRows($room))->toBe([1, 1, 1, 1]);
});

it('refuses a session that has no recorded host', function (): void {
    $author = User::factory()->create();
    $room = hostReportSession(hostReportSet($author, 'Hayvonlar'), null, '111111', 'Pupil-Alisher');

    $this->actingAs($author)->get('/uz/games/online-quiz/reports/'.$room)->assertForbidden();
    $this->actingAs($author)->delete('/uz/games/online-quiz/reports/'.$room)->assertForbidden();

    expect(hostReportRows($room))->toBe([1, 1, 1, 1]);
});

it('keeps another host out of the report the author opens for the set', function (): void {
    [$author, $host] = User::factory()->count(2)->create()->all();
    $set = hostReportSet($author, 'Hayvonlar');
    $foreignRoom = hostReportSession($set, $host, '111111', 'Pupil-Alisher');
    hostReportSession($set, $author, '333333', 'Pupil-Samandar');

    $this->actingAs($author)
        ->get('/uz/games/online-quiz/subjects/'.$set->getKey().'/reports?session='.$foreignRoom)
        ->assertOk()
        ->assertSee('PIN 333333')
        ->assertDontSee('PIN 111111')
        ->assertDontSee('Pupil-Alisher')
        ->assertDontSee('Savol 111111');
});

it('keeps the set pages closed to a host who does not own the set', function (): void {
    [$author, $host] = User::factory()->count(2)->create()->all();
    $set = hostReportSet($author, 'Hayvonlar');
    hostReportSession($set, $host, '111111', 'Pupil-Alisher');
    $this->actingAs($host);

    foreach (['', '/edit', '/reports'] as $page) {
        $this->get('/uz/games/online-quiz/subjects/'.$set->getKey().$page)->assertForbidden();
    }

    $this->delete('/uz/games/online-quiz/subjects/'.$set->getKey())->assertForbidden();
});

it('deletes every result table of one session and nothing of another', function (): void {
    [$author, $host] = User::factory()->count(2)->create()->all();
    $set = hostReportSet($author, 'Hayvonlar');
    $deleted = hostReportSession($set, $host, '111111', 'Pupil-Alisher');
    $kept = hostReportSession($set, $host, '222222', 'Pupil-Valijon');
    $authorRoom = hostReportSession($set, $author, '333333', 'Pupil-Samandar');

    $this->actingAs($host)
        ->delete('/uz/games/online-quiz/reports/'.$deleted)
        ->assertRedirect('/uz/games/online-quiz/reports')
        ->assertSessionHas('success', "Sessiya o'chirildi.");

    expect(hostReportRows($deleted))->toBe([0, 0, 0, 0])
        ->and(hostReportRows($kept))->toBe([1, 1, 1, 1])
        ->and(hostReportRows($authorRoom))->toBe([1, 1, 1, 1])
        ->and(OnlineQuizSubject::query()->whereKey($set->getKey())->exists())->toBeTrue();

    $this->get('/uz/games/online-quiz/reports/'.$deleted)->assertNotFound();
});

it('scopes the report and the deletion to the host inside the services', function (): void {
    [$author, $host] = User::factory()->count(2)->create()->all();
    $room = hostReportSession(hostReportSet($author, 'Hayvonlar'), $host, '111111', 'Pupil-Alisher');

    app(OnlineQuizService::class)->deleteHostedSession($author, $room);

    expect(hostReportRows($room))->toBe([1, 1, 1, 1])
        ->and(app(OnlineQuizReportService::class)->hostedSessionReport($author, $room)['selected_session'])->toBeNull()
        ->and(app(OnlineQuizReportService::class)->hostedSessionReport($host, $room)['selected_session'])->not->toBeNull();
});

it('blocks the deletion while an administrator is acting as the host', function (): void {
    [$admin, $host] = User::factory()->count(2)->create()->all();
    $room = hostReportSession(hostReportSet($host, 'Mevalar'), $host, '111111', 'Pupil-Alisher');

    $this->actingAs($host)
        ->withSession(impersonationSession($admin, $host))
        ->delete('/uz/games/online-quiz/reports/'.$room)
        ->assertSessionHas('impersonation_blocked');

    expect(hostReportRows($room))->toBe([1, 1, 1, 1]);
});

it('returns to the set report a session was deleted from', function (): void {
    $owner = User::factory()->create();
    $set = hostReportSet($owner, 'Mevalar', 'private');
    $room = hostReportSession($set, $owner, '222222', 'Pupil-Valijon');
    $url = '/uz/games/online-quiz/reports/'.$room.'?subject='.$set->getKey();

    $page = $this->actingAs($owner)
        ->get('/uz/games/online-quiz/subjects/'.$set->getKey().'/reports')
        ->assertOk()
        ->getContent();

    expect(str_replace('\\/', '/', $page))->toContain($url);

    $this->delete($url)->assertRedirect('/uz/games/online-quiz/subjects/'.$set->getKey().'/reports');

    expect(hostReportRows($room))->toBe([0, 0, 0, 0]);
});

it('keeps the report of a host whose set went private or was deleted by its author', function (): void {
    [$author, $host] = User::factory()->count(2)->create()->all();
    $set = hostReportSet($author, 'Hayvonlar');
    $room = hostReportSession($set, $host, '111111', 'Pupil-Alisher');
    $authorRoom = hostReportSession($set, $author, '333333', 'Pupil-Samandar');
    $unhosted = hostReportSession($set, null, '444444', 'Pupil-Nodirbek');

    $set->forceFill(['visibility' => 'private'])->save();
    $this->actingAs($host)->get('/uz/games/online-quiz/reports/'.$room)->assertOk()->assertSee('Pupil-Alisher');

    app(OnlineQuizService::class)->deleteSubject($set);

    expect(OnlineQuizSubject::query()->whereKey($set->getKey())->exists())->toBeFalse()
        ->and(hostReportRows($authorRoom))->toBe([0, 0, 0, 0])
        ->and(hostReportRows($unhosted))->toBe([0, 0, 0, 0])
        ->and(hostReportRows($room))->toBe([1, 1, 1, 1]);

    $this->get('/uz/games/online-quiz/reports')->assertOk()->assertSee('PIN 111111')->assertSee('Hayvonlar');
    $this->get('/uz/games/online-quiz/reports/'.$room)->assertOk()->assertSee('Savol 111111');
    $this->delete('/uz/games/online-quiz/reports/'.$room)->assertRedirect('/uz/games/online-quiz/reports');

    expect(hostReportRows($room))->toBe([0, 0, 0, 0]);
});

function hostReportClosureFixture(): array
{
    test()->seed(PlansSeeder::class);
    config([
        'edugames.account_deletion.window_days' => 30,
        'edugames.account_deletion.effective_from' => null,
        'edugames.account_deletion.fingerprint_secret' => 'account-fingerprint-test-secret',
        'edugames.account_deletion.fingerprint_key_version' => 1,
    ]);

    $author = User::factory()->create(['name' => 'Muallif Ism', 'email' => 'set-author@example.test']);
    $host = User::factory()->create();
    $set = hostReportSet($author, 'Hayvonlar');
    $hostSet = hostReportSet($host, 'Mevalar');
    $question = OnlineQuizQuestion::query()->create([
        'subject_id' => $set->getKey(), 'question_text' => 'Savol', 'option_a' => 'Bir', 'option_b' => 'Ikki',
        'option_c' => '', 'option_d' => '', 'correct_option' => 1, 'time_limit_sec' => 20, 'points' => 1000, 'sort_order' => 1,
    ]);
    $rooms = [
        'kept' => hostReportSession($set, $host, '111111', 'Pupil-Alisher'),
        'joined' => hostReportSession($hostSet, $host, '222222', 'Pupil-Valijon'),
        'own' => hostReportSession($set, $author, '333333', 'Pupil-Samandar'),
        'hostless' => hostReportSession($set, null, '444444', 'Pupil-Nodirbek'),
        'elsewhere' => hostReportSession($hostSet, $author, '555555', 'Pupil-Olimjon'),
    ];

    foreach (['online_quiz_answers', 'online_quiz_room_question_stats'] as $table) {
        DB::table($table)->whereIn('room_id', [$rooms['kept'], $rooms['own'], $rooms['hostless']])->update(['question_id' => $question->getKey()]);
        DB::table($table)->insert(['room_id' => 999999, 'question_id' => $question->getKey()] + ($table === 'online_quiz_answers' ? ['participant_id' => 'p9'] : ['question_text_snapshot' => 'q']));
    }

    DB::table('online_quiz_room_players')->insert(['room_id' => $rooms['joined'], 'participant_id' => 'author', 'nickname' => 'Muallif', 'avatar_code' => 'cat', 'user_id' => $author->getKey()]);
    DB::table('online_quiz_answers')->insert(['room_id' => $rooms['joined'], 'participant_id' => 'author', 'question_id' => 2]);

    return [$author, $host, $set, $rooms];
}

function hostReportExpectClosed(User $host, array $rooms): void
{
    expect(hostReportRows($rooms['kept']))->toBe([1, 1, 1, 1])
        ->and(hostReportRows($rooms['joined']))->toBe([1, 1, 1, 1])
        ->and(hostReportRows($rooms['own']))->toBe([0, 0, 0, 0])
        ->and(hostReportRows($rooms['hostless']))->toBe([0, 0, 0, 0])
        ->and(hostReportRows($rooms['elsewhere']))->toBe([0, 0, 0, 0]);

    test()->actingAs($host)
        ->get('/uz/games/online-quiz/reports/'.$rooms['kept'])
        ->assertOk()
        ->assertSee('Pupil-Alisher')
        ->assertSee('Savol 111111')
        ->assertDontSee('Muallif Ism')
        ->assertDontSee('set-author@example.test');
}

it('keeps the sessions of other hosts when the author closes the account at once', function (): void {
    [$author, $host, $set, $rooms] = hostReportClosureFixture();
    config(['edugames.account_deletion.enabled' => false]);

    app(AccountDeletionService::class)->delete($author);

    expect(OnlineQuizSubject::query()->whereKey($set->getKey())->exists())->toBeFalse()
        ->and(DB::table('online_quiz_answers')->where('room_id', 999999)->count())->toBe(0)
        ->and(DB::table('online_quiz_room_question_stats')->where('room_id', 999999)->count())->toBe(0);
    hostReportExpectClosed($host, $rooms);
});

it('keeps the sessions of other hosts through the restore window and the erasure of the author', function (): void {
    [$author, $host, $set, $rooms] = hostReportClosureFixture();
    config(['edugames.account_deletion.enabled' => true]);

    app(AccountDeletionService::class)->delete($author);

    expect(OnlineQuizSubject::query()->whereKey($set->getKey())->exists())->toBeTrue();
    hostReportExpectClosed($host, $rooms);

    $this->travel(31)->days();
    app(AccountErasureService::class)->erase(User::onlyTrashed()->whereKey($author->getKey())->firstOrFail());

    expect(OnlineQuizSubject::query()->whereKey($set->getKey())->exists())->toBeFalse()
        ->and(DB::table('online_quiz_answers')->where('room_id', 999999)->count())->toBe(0);
    hostReportExpectClosed($host, $rooms);
});

it('names the open action of a listed session in every locale', function (string $locale, string $label): void {
    $host = User::factory()->create();
    hostReportSession(hostReportSet($host, 'Mevalar'), $host, '222222', 'Pupil-Valijon');

    $page = $this->actingAs($host)->get('/'.$locale.'/games/online-quiz/reports')->assertOk();

    $page->assertSee('aria-label="'.$label.': Mevalar · PIN 222222"', false);
    expect(preg_match('/<\/svg>\s*'.$label.'\s*<\/a>/u', $page->getContent()))->toBe(1);
})->with([['uz', 'Ochish'], ['en', 'Open'], ['ru', 'Открыть'], ['de', 'Öffnen'], ['es', 'Abrir']]);

it('says how many of the latest quizzes the report covers', function (string $locale, string $text): void {
    $this->actingAs(User::factory()->create())
        ->get('/'.$locale.'/games/online-quiz/reports')
        ->assertOk()
        ->assertSee($text);
})->with([
    ['uz', "Siz o'tkazgan so'nggi 200 ta jonli viktorina natijalari"],
    ['en', 'Results of the latest 200 live quizzes you ran'],
    ['ru', 'Результаты последних 200 живых викторин, которые вы провели'],
    ['de', 'Ergebnisse der letzten 200 Live-Quizrunden, die Sie geleitet haben'],
    ['es', 'Resultados de los últimos 200 cuestionarios en vivo que dirigió'],
]);

it('loads as many quizzes as the report says', function (): void {
    $host = User::factory()->create();
    $set = hostReportSet($host, 'Mevalar');
    DB::table('online_quiz_rooms')->insert(array_map(fn (int $number): array => [
        'room_pin' => (string) (300000 + $number),
        'subject_id' => $set->getKey(),
        'subject_name' => $set->name,
        'host_user_id' => $host->getKey(),
        'host_name' => 'Teacher',
        'status' => 'finished',
        'total_questions' => 1,
        'created_at' => now()->subMinutes($number),
    ], range(1, 201)));

    expect(app(OnlineQuizReportService::class)->hostedReport($host)['sessions'])->toHaveCount(200);
});

it('sends a guest to sign in', function (string $method, string $path): void {
    $room = hostReportSession(hostReportSet(User::factory()->create(), 'Hayvonlar'), User::factory()->create(), '111111', 'Pupil-Alisher');

    $this->{$method}('/uz/games/online-quiz/reports'.str_replace('{room}', (string) $room, $path))
        ->assertRedirect('/uz/login');

    expect(hostReportRows($room))->toBe([1, 1, 1, 1]);
})->with([
    'the list' => ['get', ''],
    'one session' => ['get', '/{room}'],
    'the deletion' => ['delete', '/{room}'],
]);

it('links the hosted reports from the question-set page in every locale', function (string $locale, string $label): void {
    $this->actingAs(User::factory()->create())
        ->get('/'.$locale.'/games/online-quiz')
        ->assertOk()
        ->assertSee('/'.$locale.'/games/online-quiz/reports"', false)
        ->assertSee($label);
})->with([
    ['uz', "Men o'tkazgan viktorinalar"],
    ['en', 'Quizzes I hosted'],
    ['ru', 'Проведённые мной викторины'],
    ['de', 'Von mir geleitete Quizrunden'],
    ['es', 'Cuestionarios que dirigí'],
]);

it('shows an empty list before the first hosted quiz', function (): void {
    $this->actingAs(User::factory()->create())
        ->get('/en/games/online-quiz/reports')
        ->assertOk()
        ->assertSee('No sessions recorded yet')
        ->assertSee('Open a live room with any question set to see its results here.');
});
