<?php

use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\OnlineGameService;
use App\Services\Games\OnlineQuizService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

const MINIMUM_QUIZ_TOKEN_SECRET = 'quiz-minimum-secret-333';

beforeEach(function (): void {
    config()->set('edugames.online_quiz.token_secret', MINIMUM_QUIZ_TOKEN_SECRET);
    config()->set('edugames.game_online.token_secret', 'game-minimum-secret-444');
});

/**
 * @return array<string, mixed>
 */
function quizMinimumNode(string $script, array $environment = []): array
{
    $process = new Process(['node', '-e', $script], base_path(), $environment);
    $process->setTimeout(30);
    $process->mustRun();

    return json_decode(trim($process->getOutput()), true, flags: JSON_THROW_ON_ERROR);
}

/**
 * @return array{fallback: int, claim: int}
 */
function quizMinimumReadByNode(string $token): array
{
    return quizMinimumNode(<<<'JS'
        const { parseSignedSocketToken } = require("./realtime/lib/socket-token.cjs");
        const { DEFAULT_MIN_QUESTIONS, minQuestionsFromClaim } = require("./realtime/lib/quiz-minimum.cjs");
        const payload = parseSignedSocketToken(process.env.QUIZ_TOKEN, {
            secret: process.env.QUIZ_SECRET,
            audience: "online-quiz",
            purpose: "socket-auth",
            maxTtlSeconds: 300,
        });
        if (!payload) throw new Error("token rejected");
        console.log(JSON.stringify({ fallback: DEFAULT_MIN_QUESTIONS, claim: minQuestionsFromClaim(payload.min_questions) }));
        JS, ['QUIZ_TOKEN' => $token, 'QUIZ_SECRET' => MINIMUM_QUIZ_TOKEN_SECRET]);
}

/**
 * @param  list<array{0: string, 1: string, 2: string, 3: string, 4: int}>  $rows
 */
function quizMinimumSubject(User $owner, array $rows): OnlineQuizSubject
{
    $subject = OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => 'Minimum subject '.Str::random(6),
        'slug' => 'minimum-subject-'.Str::random(8),
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'is_active' => true,
    ]);

    foreach (array_values($rows) as $index => [$a, $b, $c, $d, $correct]) {
        OnlineQuizQuestion::query()->create([
            'subject_id' => $subject->getKey(),
            'question_text' => 'Question '.($index + 1),
            'option_a' => $a,
            'option_b' => $b,
            'option_c' => $c,
            'option_d' => $d,
            'correct_option' => $correct,
            'time_limit_sec' => 20,
            'points' => 1000,
            'sort_order' => $index + 1,
        ]);
    }

    return $subject;
}

/**
 * @return list<array{0: string, 1: string, 2: string, 3: string, 4: int}>
 */
function quizMinimumPlayableRows(int $count): array
{
    return array_fill(0, $count, ['4', '5', '', '', 0]);
}

it('keeps the quiz minimum in its own key at five and leaves the shared games minimum alone', function (): void {
    expect(config('games.online_quiz.min_questions'))->toBe(5)
        ->and(config('games.questions.min'))->toBe(5)
        ->and(app(OnlineQuizService::class)->minQuestions())->toBe(5);

    config()->set('games.questions.min', 2);
    expect(app(OnlineQuizService::class)->minQuestions())->toBe(5);

    config()->set('games.online_quiz.min_questions', 7);
    expect(app(OnlineQuizService::class)->minQuestions())->toBe(7)
        ->and(config('games.questions.min'))->toBe(2);
});

it('fails closed to five when the quiz minimum is absent or not positive', function (mixed $configured): void {
    config()->set('games.online_quiz.min_questions', $configured);

    expect(app(OnlineQuizService::class)->minQuestions())->toBe(OnlineQuizService::DEFAULT_MIN_QUESTIONS)
        ->and(OnlineQuizService::DEFAULT_MIN_QUESTIONS)->toBe(5);
})->with([
    'absent' => [null],
    'zero' => [0],
    'negative' => [-3],
    'empty string' => [''],
]);

it('signs the Laravel minimum into the quiz token and the Node server reads the same number', function (int $configured): void {
    config()->set('games.online_quiz.min_questions', $configured);
    $user = User::factory()->create();

    $token = (string) $this->actingAs($user)
        ->post('/api/online-quiz/token')
        ->assertOk()
        ->json('token');

    $node = quizMinimumReadByNode($token);

    expect($node['claim'])->toBe($configured)
        ->and($node['claim'])->toBe(app(OnlineQuizService::class)->minQuestions())
        ->and($node['fallback'])->toBe(OnlineQuizService::DEFAULT_MIN_QUESTIONS);
})->with([
    'shipped value' => [5],
    'changed value' => [8],
]);

it('keeps the Node fallback equal to the Laravel minimum so a token without the claim fails closed to it', function (): void {
    $request = Request::create('/api/online-quiz/token', 'POST');
    $request->setLaravelSession(app('session')->driver());
    $request->session()->start();

    $token = app(OnlineGameService::class)->buildSocketToken(
        $request,
        User::factory()->create(),
        tokenSecret: MINIMUM_QUIZ_TOKEN_SECRET,
        audience: 'online-quiz',
    );

    $node = quizMinimumReadByNode($token);

    expect($node['claim'])->toBe(5)
        ->and($node['claim'])->toBe(config('games.online_quiz.min_questions'))
        ->and($node['fallback'])->toBe(config('games.online_quiz.min_questions'));
});

it('puts the quiz minimum only into the quiz token', function (): void {
    $user = User::factory()->create();
    $claims = static function (string $token): array {
        [$payload] = explode('.', $token, 2);

        return json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);
    };

    $quiz = $claims((string) $this->actingAs($user)->post('/api/online-quiz/token')->assertOk()->json('token'));
    $game = $claims((string) $this->actingAs($user)->post('/api/game-online/token')->assertOk()->json('token'));

    expect($quiz['min_questions'])->toBe(5)
        ->and($game)->not->toHaveKey('min_questions');
});

it('never lets an extra claim replace a field the token already carries', function (): void {
    $request = Request::create('/api/online-quiz/token', 'POST');
    $request->setLaravelSession(app('session')->driver());
    $request->session()->start();
    $user = User::factory()->create();

    $token = app(OnlineGameService::class)->buildSocketToken(
        $request,
        $user,
        tokenSecret: MINIMUM_QUIZ_TOKEN_SECRET,
        audience: 'online-quiz',
        claims: ['uid' => 999999, 'aud' => 'online-game', 'role' => 'admin', 'min_questions' => 5],
    );
    [$payload] = explode('.', $token, 2);
    $claims = json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true);

    expect($claims['uid'])->toBe($user->getKey())
        ->and($claims['aud'])->toBe('online-quiz')
        ->and($claims['role'])->toBe('user')
        ->and($claims['min_questions'])->toBe(5);
});

it('judges every stored row playable exactly as the Node server does', function (): void {
    $rows = [
        'two options, A correct' => ['4', '5', '', '', 0],
        'correct points at blank C' => ['4', '5', '', '', 2],
        'one option only' => ['4', '', '', '', 0],
        'A and B blank, C and D filled, D correct' => ['', '', '6', '7', 3],
        'spaces-only A, B correct' => ['   ', '5', '6', '', 1],
        'spaces-only A is the correct one' => ['   ', '5', '', '', 0],
        'all four, D correct' => ['4', '5', '6', '7', 3],
        'C correct with C filled' => ['4', '5', '6', '', 2],
        'blank A is the correct one, B and C filled' => ['', '5', '6', '', 0],
        'correct option 7 reads as D, D filled' => ['4', '5', '', '7', 7],
        'correct option 7 reads as D, D blank' => ['4', '5', '6', '', 7],
        'correct option 255 reads as D, D filled' => ['4', '5', '', '7', 255],
        'tab and newline only B, A correct' => ['4', "\t\n", '', '', 0],
    ];
    $expected = [true, false, false, true, true, false, true, true, false, true, false, true, false];
    $blankCodes = quizMinimumNode(<<<'JS'
        const codes = [];
        for (let code = 0; code <= 0xffff; code += 1) {
            if (String.fromCharCode(code).trim() === "") codes.push(code);
        }
        console.log(JSON.stringify(codes));
        JS);
    expect($blankCodes)->toHaveCount(25);
    foreach ($blankCodes as $code) {
        $blank = mb_chr($code, 'UTF-8');
        $rows[sprintf('U+%04X-only A is the correct one', $code)] = [$blank.$blank, '5', '6', '', 0];
        $expected[] = false;
    }
    $subject = quizMinimumSubject(User::factory()->create(), array_values($rows));
    $ids = $subject->questions()->orderBy('sort_order')->pluck('id')->all();
    $playableIds = $subject->questions()->playable()->pluck('id')->all();
    $sql = array_map(fn (int $id): bool => in_array($id, $playableIds, true), $ids);

    $node = quizMinimumNode(<<<'JS'
        const { playableRowOptions } = require("./realtime/lib/quiz-options.cjs");
        const rows = JSON.parse(process.env.QUIZ_ROWS);
        console.log(JSON.stringify(rows.map(([option_a, option_b, option_c, option_d, correct_option]) =>
            playableRowOptions({ option_a, option_b, option_c, option_d, correct_option }) !== null)));
        JS, ['QUIZ_ROWS' => json_encode(array_values($rows), JSON_THROW_ON_ERROR)]);

    $builder = quizMinimumNode(<<<'JS'
        import(require("node:url").pathToFileURL(require("node:path").resolve("resources/js/lib/online-quiz-playable.js")).href).then(({ isPlayableQuizQuestion }) => {
            const rows = JSON.parse(process.env.QUIZ_ROWS);
            console.log(JSON.stringify(rows.map(([option_a, option_b, option_c, option_d, correct_option]) =>
                isPlayableQuizQuestion({ option_a, option_b, option_c, option_d, correct_option }))));
        });
        JS, ['QUIZ_ROWS' => json_encode(array_values($rows), JSON_THROW_ON_ERROR)]);
    $php = array_map(
        static fn (array $row): bool => OnlineQuizQuestion::isPlayableRow(array_combine(
            ['option_a', 'option_b', 'option_c', 'option_d', 'correct_option'],
            $row,
        )),
        array_values($rows),
    );

    expect(array_combine(array_keys($rows), $sql))->toBe(array_combine(array_keys($rows), $node))
        ->and(array_combine(array_keys($rows), $php))->toBe(array_combine(array_keys($rows), $node))
        ->and(array_combine(array_keys($rows), $builder))->toBe(array_combine(array_keys($rows), $node))
        ->and($node)->toBe($expected);
});

it('reads a builder row with no correct option as not playable and clamps the index like the server', function (): void {
    $row = ['option_a' => '4', 'option_b' => '5', 'option_c' => '', 'option_d' => ''];

    expect(OnlineQuizQuestion::isPlayableRow([...$row, 'correct_option' => null]))->toBeFalse()
        ->and(OnlineQuizQuestion::isPlayableRow([...$row, 'correct_option' => '']))->toBeFalse()
        ->and(OnlineQuizQuestion::isPlayableRow([...$row, 'correct_option' => 0]))->toBeTrue()
        ->and(OnlineQuizQuestion::isPlayableRow([...$row, 'correct_option' => -1]))->toBeTrue()
        ->and(OnlineQuizQuestion::isPlayableRow([...$row, 'option_a' => '', 'correct_option' => -1]))->toBeFalse()
        ->and(OnlineQuizQuestion::isPlayableRow([...$row, 'option_b' => '', 'option_c' => '6', 'correct_option' => -1]))->toBeTrue();
});

it('counts only playable questions in the subject builder of a saved subject', function (): void {
    $owner = User::factory()->create();
    $rows = quizMinimumPlayableRows(5);
    $rows[4] = ['4', "\u{00A0}", '', '', 0];
    $subject = quizMinimumSubject($owner, $rows);

    $this->actingAs($owner)->get('/uz/games/online-quiz/subjects/'.$subject->getKey().'/edit')
        ->assertOk()
        ->assertSee('<span x-text="questionsCountLabel()">4 ta savol</span>', false)
        ->assertSee('<span x-text="readinessLabel()">Tayyor emas</span>', false)
        ->assertSee("Jonli xona uchun yana 1 ta savolni to'ldiring.")
        ->assertSee('<span x-text="incompleteQuestionsLabel()">1 ta savol to&#039;liq emas (№ 5). Savolda kamida ikkita javob va to&#039;ldirilgan to&#039;g&#039;ri javob bo&#039;lishi kerak.</span>', false)
        ->assertSee('<span x-text="goToIncompleteLabel()">5-savolga o&#039;tish</span>', false)
        ->assertDontSee('<span x-text="questionsCountLabel()">5 ta savol</span>', false);

    $subject->questions()->where('sort_order', 5)->update(['option_b' => '5']);

    $this->actingAs($owner)->get('/uz/games/online-quiz/subjects/'.$subject->getKey().'/edit')
        ->assertOk()
        ->assertSee('<span x-text="questionsCountLabel()">5 ta savol</span>', false)
        ->assertSee('<span x-text="readinessLabel()">Tayyor</span>', false)
        ->assertSee('<span x-text="incompleteQuestionsLabel()"></span>', false);
});

it('counts, asks for and names incomplete questions with the Russian plural forms on the first paint of the builder', function (): void {
    $owner = User::factory()->create();
    $rows = quizMinimumPlayableRows(5);
    $rows[1] = ['4', '', '', '', 0];
    $rows[3] = ['4', '5', '', '', 2];
    $subject = quizMinimumSubject($owner, $rows);

    $html = $this->actingAs($owner)->get('/ru/games/online-quiz/subjects/'.$subject->getKey().'/edit')->assertOk()->getContent();
    expect(substr_count($html, '<span x-text="questionsCountLabel()">3 вопроса</span>'))->toBe(2);

    $this->actingAs($owner)->get('/ru/games/online-quiz/subjects/'.$subject->getKey().'/edit')
        ->assertOk()
        ->assertSee('Заполните ещё 2 вопроса перед запуском.')
        ->assertSee('<span x-text="incompleteQuestionsLabel()">2 вопроса не заполнены (№ 2, 4). В каждом вопросе нужны два ответа и заполненный правильный ответ.</span>', false)
        ->assertSee('<span x-text="goToIncompleteLabel()">К вопросу 2</span>', false);

    $shortOwner = User::factory()->create();
    $short = quizMinimumSubject($shortOwner, [['4', '5', '', '', 0], ['4', '', '', '', 0]]);

    $this->actingAs($shortOwner)->get('/ru/games/online-quiz/subjects/'.$short->getKey().'/edit')
        ->assertOk()
        ->assertSee('<span x-text="questionsCountLabel()">1 вопрос</span>', false)
        ->assertSee('Добавьте ещё 4 вопроса перед запуском.')
        ->assertDontSee('перед запуском.|', false)
        ->assertSee('<span x-text="incompleteQuestionsLabel()"></span>', false);

    $manyOwner = User::factory()->create();
    $many = quizMinimumSubject($manyOwner, [['4', '5', '', '', 0], ...array_fill(0, 7, ['4', '', '', '', 0])]);

    $this->actingAs($manyOwner)->get('/ru/games/online-quiz/subjects/'.$many->getKey().'/edit')
        ->assertOk()
        ->assertSee('<span x-text="incompleteQuestionsLabel()">7 вопросов не заполнено (№ 2, 3, 4, 5, 6, …). В каждом вопросе нужны два ответа и заполненный правильный ответ.</span>', false);

    $readyOwner = User::factory()->create();
    $ready = quizMinimumSubject($readyOwner, [...quizMinimumPlayableRows(5), ['4', '', '', '', 0]]);

    $this->actingAs($readyOwner)->get('/ru/games/online-quiz/subjects/'.$ready->getKey().'/edit')
        ->assertOk()
        ->assertSee('<span x-text="readinessLabel()">Готово</span>', false)
        ->assertSee('<span x-text="incompleteQuestionsLabel()"></span>', false);
});

it('names an incomplete row of a set at the row limit, and nothing for a full set of playable rows', function (): void {
    $max = (int) config('games.questions.max', 100);
    $owner = User::factory()->create();
    $rows = quizMinimumPlayableRows($max);
    $rows[56] = ['4', '', '', '', 0];
    $subject = quizMinimumSubject($owner, $rows);

    $this->actingAs($owner)->get('/uz/games/online-quiz/subjects/'.$subject->getKey().'/edit')
        ->assertOk()
        ->assertSee('<span x-text="questionsCountLabel()">'.($max - 1).' ta savol</span>', false)
        ->assertSee('<span x-text="incompleteQuestionsLabel()">1 ta savol to&#039;liq emas (№ 57). Savolda kamida ikkita javob va to&#039;ldirilgan to&#039;g&#039;ri javob bo&#039;lishi kerak.</span>', false)
        ->assertSee('<span x-text="goToIncompleteLabel()">57-savolga o&#039;tish</span>', false);

    $fullOwner = User::factory()->create();
    $full = quizMinimumSubject($fullOwner, quizMinimumPlayableRows($max));

    $this->actingAs($fullOwner)->get('/uz/games/online-quiz/subjects/'.$full->getKey().'/edit')
        ->assertOk()
        ->assertSee('<span x-text="incompleteQuestionsLabel()"></span>', false)
        ->assertSee('<span x-text="goToIncompleteLabel()"></span>', false);
});

it('picks the same plural form in the builder as trans_choice does, in all five locales', function (): void {
    $keys = ['questions', 'need_more_questions', 'complete_more_questions', 'incomplete_questions'];
    $locales = ['en', 'uz', 'ru', 'de', 'es'];
    $counts = range(0, 125);
    $lines = [];
    $expected = [];

    foreach ($locales as $locale) {
        foreach ($keys as $key) {
            $lines[$locale][$key] = Lang::get('online-quiz.manage.'.$key, [], $locale);
            foreach ($counts as $count) {
                $expected[$locale][$key][] = trans_choice('online-quiz.manage.'.$key, $count, ['count' => $count, 'list' => 'L'], $locale);
            }
        }
    }

    $builder = quizMinimumNode(<<<'JS'
        import(require("node:url").pathToFileURL(require("node:path").resolve("resources/js/lib/plural-choice.js")).href).then(({ choosePlural }) => {
            const lines = JSON.parse(process.env.QUIZ_LINES);
            const counts = JSON.parse(process.env.QUIZ_COUNTS);
            const picked = {};
            for (const [locale, keys] of Object.entries(lines)) {
                picked[locale] = {};
                for (const [key, line] of Object.entries(keys)) {
                    picked[locale][key] = counts.map((count) => choosePlural(line, count, locale).replace(":count", String(count)).replace(":list", "L"));
                }
            }
            console.log(JSON.stringify(picked));
        });
        JS, ['QUIZ_LINES' => json_encode($lines, JSON_THROW_ON_ERROR), 'QUIZ_COUNTS' => json_encode($counts, JSON_THROW_ON_ERROR)]);

    $synthetic = ['{0} none|[1,4] few :count|[5,*] many :count', '[*,1] low :count|[2,*] high :count', '{1} one|other :count', '{} empty|plain :count'];
    $syntheticExpected = [];
    foreach ($locales as $locale) {
        foreach ($synthetic as $index => $line) {
            foreach ($counts as $count) {
                $syntheticExpected[$locale][$index][] = str_replace(':count', (string) $count, app('translator')->getSelector()->choose($line, $count, $locale));
            }
        }
    }
    $syntheticBuilder = quizMinimumNode(<<<'JS'
        import(require("node:url").pathToFileURL(require("node:path").resolve("resources/js/lib/plural-choice.js")).href).then(({ choosePlural }) => {
            const lines = JSON.parse(process.env.QUIZ_LINES);
            const counts = JSON.parse(process.env.QUIZ_COUNTS);
            const picked = {};
            for (const locale of ["en", "uz", "ru", "de", "es"]) {
                picked[locale] = lines.map((line) => counts.map((count) => choosePlural(line, count, locale).replace(":count", String(count))));
            }
            console.log(JSON.stringify(picked));
        });
        JS, ['QUIZ_LINES' => json_encode($synthetic, JSON_THROW_ON_ERROR), 'QUIZ_COUNTS' => json_encode($counts, JSON_THROW_ON_ERROR)]);

    expect($syntheticBuilder)->toBe($syntheticExpected);

    expect($builder)->toBe($expected)
        ->and(trans_choice('online-quiz.manage.need_more_questions', 2, ['count' => 2], 'uz'))->toBe("Jonli xona uchun yana 2 ta savol qo'shing.")
        ->and(trans_choice('online-quiz.manage.questions', 0, ['count' => 0], 'uz'))->toBe('0 ta savol')
        ->and(trans_choice('online-quiz.manage.questions', 21, ['count' => 21], 'ru'))->toBe('21 вопрос')
        ->and(trans_choice('online-quiz.manage.questions', 22, ['count' => 22], 'ru'))->toBe('22 вопроса')
        ->and(trans_choice('online-quiz.manage.questions', 11, ['count' => 11], 'ru'))->toBe('11 вопросов')
        ->and(trans_choice('online-quiz.manage.need_more_questions', 1, ['count' => 1], 'ru'))->toBe('Добавьте ещё 1 вопрос перед запуском.')
        ->and(trans_choice('online-quiz.manage.need_more_questions', 1, ['count' => 1], 'en'))->toBe('Add 1 more question before going live.')
        ->and(trans_choice('online-quiz.manage.need_more_questions', 1, ['count' => 1], 'de'))->toBe('Fügen Sie 1 weitere Frage hinzu, bevor Sie live gehen.')
        ->and(trans_choice('online-quiz.manage.need_more_questions', 1, ['count' => 1], 'es'))->toBe('Añada 1 pregunta más antes de empezar en vivo.')
        ->and(trans_choice('online-quiz.manage.complete_more_questions', 1, ['count' => 1], 'ru'))->toBe('Заполните ещё 1 вопрос перед запуском.')
        ->and(trans_choice('online-quiz.manage.complete_more_questions', 3, ['count' => 3], 'uz'))->toBe("Jonli xona uchun yana 3 ta savolni to'ldiring.")
        ->and(trans_choice('online-quiz.manage.incomplete_questions', 1, ['count' => 1, 'list' => '7'], 'ru'))
        ->toBe('1 вопрос не заполнен (№ 7). В вопросе нужны два ответа и заполненный правильный ответ.')
        ->and(trans_choice('online-quiz.manage.incomplete_questions', 1, ['count' => 1, 'list' => '7'], 'de'))
        ->toBe('1 Frage ist unvollständig (Nr. 7). Eine Frage braucht zwei Antworten und eine ausgefüllte richtige Antwort.')
        ->and(trans_choice('online-quiz.manage.incomplete_questions', 1, ['count' => 1, 'list' => '7'], 'es'))
        ->toBe('1 pregunta está incompleta (n.º 7). Una pregunta necesita dos respuestas y la respuesta correcta rellenada.')
        ->and(Lang::get('online-quiz.manage.go_to_incomplete_question', ['number' => 7], 'uz'))->toBe("7-savolga o'tish");
});

it('counts only playable questions for readiness on every surface', function (): void {
    $owner = User::factory()->create();
    $rows = quizMinimumPlayableRows(5);
    $rows[4] = ['4', '5', '', '', 2];
    $subject = quizMinimumSubject($owner, $rows);
    $needOne = trans_choice('online-quiz.manage.need_more_questions', 1, ['count' => 1]);

    expect($subject->questions()->count())->toBe(5)
        ->and(app(OnlineQuizService::class)->readiness($subject))->toBe([
            'question_count' => 4,
            'minimum' => 5,
            'can_play' => false,
        ]);

    $catalog = collect($this->actingAs($owner)->getJson('/api/online-quiz/subjects')->assertOk()->json('data'))
        ->firstWhere('id', $subject->getKey());
    expect($catalog['question_count'])->toBe(4)
        ->and($catalog['can_play'])->toBeFalse();

    $this->actingAs($owner)->get('/uz/games/online-quiz?visibility=private&status=ready')
        ->assertOk()
        ->assertDontSee($subject->name);
    $this->actingAs($owner)->get('/uz/games/online-quiz?visibility=private&status=draft')
        ->assertOk()
        ->assertSee($subject->name)
        ->assertSee($needOne);
    $this->actingAs($owner)->get('/uz/my-games?tab=quiz')
        ->assertOk()
        ->assertSee($subject->name)
        ->assertSee($needOne)
        ->assertSee('4 ta savol')
        ->assertDontSee('[2,*]', false);
    $this->actingAs($owner)->get('/uz/games/online-quiz?visibility=private&status=draft')
        ->assertSee('4 ta savol')
        ->assertDontSee('[2,*]', false);
});

it('marks a subject ready once it has the minimum of playable questions', function (): void {
    $owner = User::factory()->create();
    $subject = quizMinimumSubject($owner, quizMinimumPlayableRows(5));
    $needOne = trans_choice('online-quiz.manage.need_more_questions', 1, ['count' => 1]);

    $catalog = collect($this->actingAs($owner)->getJson('/api/online-quiz/subjects')->assertOk()->json('data'))
        ->firstWhere('id', $subject->getKey());
    expect($catalog['question_count'])->toBe(5)
        ->and($catalog['can_play'])->toBeTrue();

    $this->actingAs($owner)->get('/uz/games/online-quiz?visibility=private&status=ready')
        ->assertOk()
        ->assertSee($subject->name)
        ->assertDontSee($needOne);
    $this->actingAs($owner)->get('/uz/games/online-quiz?visibility=private&status=draft')
        ->assertOk()
        ->assertDontSee($subject->name);
    $this->actingAs($owner)->get('/uz/my-games?tab=quiz')
        ->assertOk()
        ->assertSee($subject->name)
        ->assertDontSee($needOne);
});

it('tells a host replaying a set that is gone to pick another one in the lobby, beside its own Back to lobby control, in all five locales', function (): void {
    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        expect(Lang::has('online-quiz.js.replay_subject_unavailable', $locale, false))->toBeTrue($locale)
            ->and(Lang::has('online-quiz.js.replay_back_to_lobby', $locale, false))->toBeTrue($locale)
            ->and(Lang::get('online-quiz.js.replay_back_to_lobby', [], $locale))
            ->toBe(Lang::get('online-quiz.live.room_final_close', [], $locale));
    }

    expect(Lang::get('online-quiz.js.replay_subject_unavailable', [], 'uz'))
        ->toBe("Bu savol to'plami endi mavjud emas. Lobbiga qayting va boshqa to'plamni tanlang.")
        ->and(Lang::get('online-quiz.js.replay_back_to_lobby', [], 'uz'))->toBe('Lobbiga qaytish')
        ->and(Lang::get('online-quiz.js.replay_subject_unavailable', [], 'ru'))
        ->toBe('Этот набор вопросов больше недоступен. Вернитесь в лобби и выберите другой набор.');
});
