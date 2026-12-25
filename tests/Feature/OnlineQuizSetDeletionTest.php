<?php

use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\OnlineQuizService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
});

function quizSetWithSession(User $owner, string $name): array
{
    $subject = OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => $name,
        'slug' => $name,
        'language' => 'uz',
        'visibility' => 'private',
    ]);

    $roomId = (int) DB::table('online_quiz_rooms')->insertGetId([
        'room_pin' => Str::random(6),
        'subject_id' => $subject->getKey(),
        'subject_name' => $name,
        'host_user_id' => $owner->getKey(),
        'host_name' => 'host',
    ]);

    DB::table('online_quiz_room_players')->insert(['room_id' => $roomId, 'participant_id' => 'p1', 'nickname' => 'nick', 'avatar_code' => 'a']);
    DB::table('online_quiz_answers')->insert(['room_id' => $roomId, 'participant_id' => 'p1', 'question_id' => 1]);
    DB::table('online_quiz_room_question_stats')->insert(['room_id' => $roomId, 'question_id' => 1, 'question_text_snapshot' => 'q']);

    return [$subject, $roomId];
}

function quizSessionRows(int $roomId): array
{
    return [
        DB::table('online_quiz_rooms')->where('id', $roomId)->count(),
        DB::table('online_quiz_room_players')->where('room_id', $roomId)->count(),
        DB::table('online_quiz_answers')->where('room_id', $roomId)->count(),
        DB::table('online_quiz_room_question_stats')->where('room_id', $roomId)->count(),
    ];
}

it('removes the session results with a deleted question set and keeps those of another set', function (): void {
    $owner = User::factory()->create();
    [$deleted, $deletedRoom] = quizSetWithSession($owner, 'first');
    [, $keptRoom] = quizSetWithSession($owner, 'second');

    app(OnlineQuizService::class)->deleteSubject($deleted);

    expect(quizSessionRows($deletedRoom))->toBe([0, 0, 0, 0])
        ->and(quizSessionRows($keptRoom))->toBe([1, 1, 1, 1]);
});

it('locks the question set before deleting its session results', function (): void {
    $owner = User::factory()->create();
    [$subject] = quizSetWithSession($owner, 'locked');
    $connection = DB::connection();
    $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value)
        {
            return '/* locked */';
        }
    });
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        $statements[] = $query->sql;
    });

    app(OnlineQuizService::class)->deleteSubject($subject);

    $lock = array_key_first(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'from "online_quiz_subjects"') && str_contains($sql, '/* locked */')));
    $delete = array_key_first(array_filter($statements, fn (string $sql): bool => str_starts_with($sql, 'delete from')));

    expect($lock)->not->toBeNull()->and($lock)->toBeLessThan($delete);
});

it('counts the session rows of missing sets left without a host account and deletes nothing', function (): void {
    [$owner, $closedHost] = User::factory()->count(2)->create()->all();
    [$gone, $hostedRoom] = quizSetWithSession($owner, 'gone');
    [$hostlessSet, $hostlessRoom] = quizSetWithSession($owner, 'hostless');
    [$closedSet, $closedRoom] = quizSetWithSession($owner, 'closed-host');
    quizSetWithSession($owner, 'kept');
    DB::table('online_quiz_rooms')->where('id', $hostlessRoom)->update(['host_user_id' => null]);
    DB::table('online_quiz_rooms')->where('id', $closedRoom)->update(['host_user_id' => $closedHost->getKey()]);
    $closedHost->delete();
    DB::table('online_quiz_subjects')->whereIn('id', [$gone->getKey(), $hostlessSet->getKey(), $closedSet->getKey()])->delete();

    $this->artisan('games:report-orphan-quiz-results')
        ->expectsTable(['table', 'rows'], [
            ['online_quiz_rooms', 2],
            ['online_quiz_room_players', 2],
            ['online_quiz_answers', 2],
            ['online_quiz_room_question_stats', 2],
        ])
        ->assertSuccessful();

    expect(quizSessionRows($hostedRoom))->toBe([1, 1, 1, 1])
        ->and(quizSessionRows($hostlessRoom))->toBe([1, 1, 1, 1])
        ->and(quizSessionRows($closedRoom))->toBe([1, 1, 1, 1]);
});

it('warns in every locale that session results are deleted with the set', function (): void {
    $words = ['en' => 'results', 'uz' => 'natijalari', 'ru' => 'результаты', 'de' => 'Ergebnisse', 'es' => 'resultados'];

    foreach ($words as $locale => $word) {
        expect(trans('online-quiz.manage.delete_subject_text', [], $locale))->toContain($word);
    }
});
