<?php

use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\OnlineQuizService;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    $this->seed(PlansSeeder::class);
    $this->owner = User::factory()->create();
    $this->subject = OnlineQuizSubject::query()->create([
        'user_id' => $this->owner->getKey(),
        'name' => 'Additions',
        'slug' => 'additions',
        'language' => 'uz',
        'visibility' => 'private',
    ]);
});

function quizAdditionRow(string $text): array
{
    return [
        'question_text' => $text,
        'option_a' => 'A',
        'option_b' => 'B',
        'option_c' => '',
        'option_d' => '',
        'correct_option' => 0,
        'time_limit_sec' => 20,
        'points' => 1000,
    ];
}

function fillQuizSubject(OnlineQuizSubject $subject, int $from, int $to): void
{
    foreach (range($from, $to) as $position) {
        OnlineQuizQuestion::query()->create([
            'subject_id' => $subject->getKey(),
            'sort_order' => $position,
            ...quizAdditionRow('Question '.$position),
        ]);
    }
}

it('keeps the free ceiling when another question lands after the form was checked', function (): void {
    fillQuizSubject($this->subject, 1, 9);
    $raced = false;

    DB::listen(function (QueryExecuted $query) use (&$raced): void {
        if ($raced || ! str_contains($query->sql, 'count(*)') || ! str_contains($query->sql, '"online_quiz_questions"')) {
            return;
        }

        $raced = true;
        fillQuizSubject($this->subject, 10, 10);
    });

    $this->actingAs($this->owner)
        ->post('/uz/games/online-quiz/subjects/'.$this->subject->getKey().'/questions', quizAdditionRow('Eleventh'))
        ->assertSessionHasErrors(['questions' => __('games.errors.question_limit_reached', ['max' => 10], 'uz')]);

    expect($raced)->toBeTrue()
        ->and($this->subject->questions()->count())->toBe(10);
});

it('gives a question its place after one saved at the same moment', function (): void {
    fillQuizSubject($this->subject, 1, 2);
    $raced = false;

    Event::listen(TransactionBeginning::class, function () use (&$raced): void {
        if ($raced) {
            return;
        }

        $raced = true;
        fillQuizSubject($this->subject, 3, 3);
    });

    $question = app(OnlineQuizService::class)->saveQuestion($this->subject, quizAdditionRow('Fourth'));

    expect($raced)->toBeTrue()
        ->and((int) $question->sort_order)->toBe(4);
});

it('locks the subject before anything else is read while a question is added', function (): void {
    fillQuizSubject($this->subject, 1, 2);
    $connection = DB::connection();
    $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
    {
        protected function compileLock(Builder $query, $value): string
        {
            return $value === true ? '/* for update */' : '';
        }
    });
    $log = [];
    Event::listen(TransactionBeginning::class, function () use (&$log): void {
        $log[] = 'BEGIN';
    });
    DB::listen(function (QueryExecuted $query) use (&$log): void {
        $log[] = $query->sql;
    });

    app(OnlineQuizService::class)->saveQuestion($this->subject, quizAdditionRow('Third'));

    $first = $log[array_search('BEGIN', $log, true) + 1];

    expect($first)->toContain('from "online_quiz_subjects"')
        ->and($first)->toContain('/* for update */');
});

it('still saves an edit on a subject that is at its ceiling', function (): void {
    fillQuizSubject($this->subject, 1, 12);
    $last = $this->subject->questions()->where('sort_order', 12)->firstOrFail();

    $saved = app(OnlineQuizService::class)->saveQuestion($this->subject, [
        ...quizAdditionRow('Edited'),
        'question_id' => $last->getKey(),
    ]);

    expect($saved->question_text)->toBe('Edited')
        ->and((int) $saved->sort_order)->toBe(12)
        ->and($this->subject->questions()->count())->toBe(12);
});
