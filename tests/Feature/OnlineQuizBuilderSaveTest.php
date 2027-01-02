<?php

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\MediaAsset;
use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\OnlineQuizService;
use App\Support\MediaAssetUrl;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Tests\Support\OnlineQuizEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Cache::flush();
    config()->set('plans.game_set_enforced', false);
});

function onlineQuizBuilderPayload(array $question = []): array
{
    $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->first();
    $gradeId = $subject?->grades->first()?->getKey() ?? EducationGrade::query()->value('id');

    return [
        'name' => 'Kimyo viktorinasi',
        'description' => '',
        'language' => 'uz',
        'grade_id' => $gradeId,
        'grade_ids' => [$gradeId],
        'subject_id' => (string) ($subject?->getKey() ?? EducationSubject::query()->value('id')),
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => [[
            'question_text' => 'Suv formulasi qanday?',
            'option_a' => 'H2O',
            'option_b' => 'CO2',
            'correct_option' => 0,
            'time_limit_sec' => 20,
            'points' => 1000,
            ...$question,
        ]],
    ];
}

function onlineQuizBuilderSubject(User $owner): OnlineQuizSubject
{
    test()->actingAs($owner)->post('/uz/games/online-quiz/subjects', onlineQuizBuilderPayload())->assertRedirect();

    return OnlineQuizSubject::query()->where('user_id', $owner->getKey())->latest('id')->firstOrFail();
}

function onlineQuizBuilderErrors(array $messages): ViewErrorBag
{
    return (new ViewErrorBag)->put('default', new MessageBag($messages));
}

dataset('online quiz builder pages', [
    'create' => [fn (User $owner): string => '/uz/games/online-quiz/create'],
    'edit' => [fn (User $owner): string => '/uz/games/online-quiz/subjects/'.onlineQuizBuilderSubject($owner)->getKey().'/edit'],
    'questions page' => [fn (User $owner): string => '/uz/games/online-quiz/subjects/'.onlineQuizBuilderSubject($owner)->getKey()],
]);

it('keeps Save clickable and disables it only while the save is in flight', function (Closure $url): void {
    $owner = User::factory()->create();
    $html = $this->actingAs($owner)->get($url($owner))->assertOk()->getContent();

    expect($html)->toContain('<button type="submit" :disabled="submitting" :aria-busy="submitting ? \'true\' : \'false\'"')
        ->and($html)->toContain('<span x-text="submitting ? \'Saqlanmoqda...\' : ')
        ->and($html)->not->toContain('hasPendingUploads()')
        ->and($html)->toContain('novalidate @submit="prepareForSubmit($event)" @keydown.enter="guardImplicitSubmit($event)"')
        ->and($html)->not->toContain('step="50"');
})->with('online quiz builder pages');

it('keeps the browser from refilling the editor with what was typed before, and leaves the create page alone', function (): void {
    $owner = User::factory()->create();
    $edit = '/uz/games/online-quiz/subjects/'.onlineQuizBuilderSubject($owner)->getKey().'/edit';
    $before = fn (string $url): string => Str::afterLast(Str::before($this->actingAs($owner)->get($url)->assertOk()->getContent(), 'novalidate @submit="prepareForSubmit($event)"'), '<form');

    expect($before($edit))->toContain('autocomplete="off"')
        ->and($before('/uz/games/online-quiz/create'))->not->toContain('autocomplete');
});

it('renders the error anchors and the question controls in the order the builder ranks its errors by', function (Closure $url): void {
    $owner = User::factory()->create();
    $html = $this->actingAs($owner)->get($url($owner))->assertOk()->getContent();

    preg_match_all('/data-builder-field="([a-z]+)"/', $html, $matches);

    $controls = [
        ':id="`onlineQuizQuestionText-',
        'data-builder-image',
        ':id="`onlineQuizOptionA-',
        ':id="`onlineQuizOptionB-',
        ':id="`onlineQuizOptionC-',
        ':id="`onlineQuizOptionD-',
        ':id="`oq-${question.uid}-correct-error`"',
        ':id="`onlineQuizTime-',
        ':id="`onlineQuizPoints-',
    ];
    $positions = array_map(fn (string $control): int|false => strpos($html, $control), $controls);

    expect(array_values(array_unique($matches[1])))->toBe(['name', 'description', 'grade', 'cover', 'language', 'subject', 'visibility', 'questions'])
        ->and($positions)->not->toContain(false)
        ->and($positions)->toBe(collect($positions)->sort()->values()->all())
        ->and($html)->toContain(':data-builder-item="question.uid"')
        ->and($html)->toContain('<label for="subject_id" data-builder-label')
        ->and($html)->toContain('id="subject_id"')
        ->and($html)->toMatch('/data-builder-field="questions" tabindex="-1"/')
        ->and(substr_count($html, 'data-builder-add-question'))->toBe(1);
})->with('online quiz builder pages');

it('wires every marked control to its error text', function (): void {
    $html = $this->actingAs(User::factory()->create())->get('/uz/games/online-quiz/create')->assertOk()->getContent();

    $errorIds = [
        'builderNameError' => 1,
        'builderDescriptionError' => 1,
        'builderGradeError' => 1,
        'builderLanguageError' => 1,
        'builderSubjectError' => 1,
        'builderQuestionsError' => 1,
        'oq-${question.uid}-text-error' => 1,
        'oq-${question.uid}-image-error' => 1,
        'oq-${question.uid}-option_a-error' => 1,
        'oq-${question.uid}-option_b-error' => 1,
        'oq-${question.uid}-option_c-error' => 1,
        'oq-${question.uid}-option_d-error' => 1,
        'oq-${question.uid}-correct-error' => 4,
        'oq-${question.uid}-time-error' => 1,
        'oq-${question.uid}-points-error' => 1,
    ];

    foreach ($errorIds as $errorId => $bindings) {
        $idAttribute = str_contains($errorId, '${') ? ':id="`'.$errorId.'`"' : 'id="'.$errorId.'"';

        expect(substr_count($html, $idAttribute))->toBe(1, $errorId.' must be the id of exactly one error text')
            ->and(preg_match_all('/aria-describedby="[^"]*'.preg_quote($errorId, '/').'[^"]*"/', $html))->toBe($bindings, $errorId.' must be referenced by every marked control');
    }
});

it('binds the mark of every field group, question card and control to the revealed error', function (): void {
    $html = $this->actingAs(User::factory()->create())->get('/uz/games/online-quiz/create')->assertOk()->getContent();

    foreach (['name', 'description', 'grade', 'cover', 'language', 'subject', 'questions'] as $field) {
        expect($html)->toMatch('/data-builder-field="'.$field.'"[^>]*:data-invalid="isMarked\\(\''.$field.'\'\\) \\? \'true\' : null"/');
    }

    foreach (['name', 'description'] as $field) {
        expect($html)->toContain(':aria-invalid="isMarked(\''.$field.'\') ? \'true\' : null"');
    }

    foreach (['text', 'option_a', 'option_b', 'option_c', 'option_d', 'time', 'points'] as $control) {
        expect($html)->toContain(':aria-invalid="isMarked(questionErrorKey(question, \''.$control.'\')) ? \'true\' : null"');
    }

    expect(substr_count($html, ':aria-invalid="isMarked(questionErrorKey(question, \'correct\')) ? \'true\' : null"'))->toBe(4)
        ->and($html)->toContain(':aria-invalid="(isMarked(&#039;subject&#039;)) ? &#039;true&#039; : null"')
        ->and($html)->toContain(':data-builder-item="question.uid" tabindex="-1" :data-invalid="isQuestionMarked(question) ? \'true\' : null"')
        ->and(substr_count($html, 'data-builder-correct'))->toBe(4)
        ->and($html)->toContain('data-builder-image')
        ->and($html)->toContain('@click="clearFieldError(index, \'image\')"');

    $describedBy = [
        ':aria-describedby="isMarked(\'name\') ? \'builderNameError builderNameServerError\' : null"',
        ':aria-describedby="isMarked(\'description\') ? \'builderDescriptionError builderDescriptionServerError\' : null"',
        ':aria-describedby="isMarked(\'grade\') ? \'builderGradeError builderGradeServerError\' : null"',
        ':aria-describedby="isMarked(\'language\') ? \'builderLanguageError builderLanguageServerError\' : null"',
        ':aria-describedby="isMarked(\'questions\') ? \'builderQuestionsError builderQuestionsServerError\' : null"',
        ':aria-describedby="isMarked(questionErrorKey(question, \'image\')) ? `oq-${question.uid}-image-error` : null"',
        ':aria-describedby="isMarked(questionErrorKey(question, \'text\')) ? `oq-${question.uid}-text-error` : null"',
        ':aria-describedby="isMarked(questionErrorKey(question, \'time\')) ? `oq-${question.uid}-time-error` : null"',
        ':aria-describedby="isMarked(questionErrorKey(question, \'points\')) ? `oq-${question.uid}-points-error` : null"',
    ];

    foreach ($describedBy as $binding) {
        expect($html)->toContain($binding);
    }

    foreach (['a', 'b', 'c', 'd'] as $option) {
        expect($html)->toContain(':aria-describedby="isMarked(questionErrorKey(question, \'option_'.$option.'\')) ? `oq-${question.uid}-option_'.$option.'-error` : null"');
    }

    expect(substr_count($html, ':aria-describedby="isMarked(questionErrorKey(question, \'correct\')) ? `oq-${question.uid}-correct-error` : null"'))->toBe(4);

    expect($html)->toContain('id="builderDescriptionError" class="mt-2 text-xs text-error-600 dark:text-error-300" x-show="descriptionError()" x-text="descriptionError()"')
        ->and($html)->toContain('id="builderQuestionsError" class="mt-1 text-xs text-error-600 dark:text-error-300" x-show="questionsError()" x-text="questionsError()"');

    foreach (['text', 'time', 'points'] as $control) {
        expect($html)->toContain(':class="isMarked(questionErrorKey(question, \''.$control.'\')) ? \'text-error-600 dark:text-error-400\' : \'text-gray-700 dark:text-gray-300\'"');
    }
});

it('binds the time and points inputs to the text the form posts and lets the cover group take focus', function (): void {
    $html = $this->actingAs(User::factory()->create())->get('/uz/games/online-quiz/create')->assertOk()->getContent();

    expect($html)->toContain('x-model="question.time_limit_sec"')
        ->and($html)->toContain('x-model="question.points"')
        ->and($html)->not->toContain('x-model.number')
        ->and($html)->toContain('data-builder-field="cover" tabindex="-1"');
});

it('shows a server line only while its server entry is unchanged and the client reports nothing for that field', function (): void {
    $messages = [
        'name' => ['Nom server xatosi.'],
        'description' => ['Tavsif server xatosi.'],
        'grade_ids' => ['Sinf server xatosi.'],
        'language' => ['Til server xatosi.'],
        'subject_id' => ['Fan server xatosi.'],
        'questions' => ['Savollar server xatosi.'],
        'cover_image' => ['Muqova server xatosi.'],
        'visibility' => ['Ko\'rinish server xatosi.'],
    ];

    $html = $this->actingAs(User::factory()->create())
        ->withSession(['errors' => onlineQuizBuilderErrors($messages)])
        ->get('/uz/games/online-quiz/create')
        ->assertOk()
        ->getContent();

    $bindings = [
        'name' => ':id="showsServerError(\'name\', titleError()) ? \'builderNameServerError\' : null" x-show="showsServerError(\'name\', titleError())"',
        'description' => ':id="showsServerError(\'description\', descriptionError()) ? \'builderDescriptionServerError\' : null" x-show="showsServerError(\'description\', descriptionError())"',
        'grade_ids' => ':id="showsServerError(\'grade\', gradeError()) ? \'builderGradeServerError\' : null" x-show="showsServerError(\'grade\', gradeError())"',
        'language' => ':id="showsServerError(\'language\', languageError()) ? \'builderLanguageServerError\' : null" x-show="showsServerError(\'language\', languageError())"',
        'subject_id' => ':id="showsServerError(\'subject\', subjectError()) ? \'builderSubjectServerError\' : null" x-show="showsServerError(\'subject\', subjectError())"',
        'questions' => ':id="showsServerError(\'questions\', questionsError()) ? \'builderQuestionsServerError\' : null" x-show="showsServerError(\'questions\', questionsError())"',
        'cover_image' => ':id="showsServerError(\'cover\', coverError) ? \'builderCoverServerError\' : null" x-show="showsServerError(\'cover\', coverError)"',
        'visibility' => ':id="showsServerError(\'visibility\') ? \'builderVisibilityServerError\' : null" x-show="showsServerError(\'visibility\')"',
    ];

    foreach ($bindings as $key => $binding) {
        $line = Str::after($html, $binding);

        expect($html)->toContain($binding)
            ->and(Str::before($line, '</'))->toContain(e($messages[$key][0]));
    }
});

it('escapes rejected old input and server messages in the builder data', function (): void {
    $payload = '</script><script>alert(1)</script>"\'';
    $owner = User::factory()->create();

    $html = $this->actingAs($owner)
        ->from('/uz/games/online-quiz/create')
        ->followingRedirects()
        ->post('/uz/games/online-quiz/subjects', onlineQuizBuilderPayload(['time_limit_sec' => $payload, 'points' => $payload, 'correct_option' => $payload]))
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain($payload)
        ->and($html)->not->toContain('<script>alert(1)</script>')
        ->and($html)->toContain('\\\\u003Cscript\\\\u003Ealert(1)\\\\u003C\\\\\\/script\\\\u003E');

    $html = $this->actingAs($owner)
        ->withSession(['errors' => onlineQuizBuilderErrors(['questions.0.'.$payload => ['Xato '.$payload]])])
        ->get('/uz/games/online-quiz/create')
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain($payload)
        ->and($html)->not->toContain('<script>alert(1)</script>')
        ->and($html)->toContain('<li>Xato '.e($payload).'</li>');
});

it('hands the builder the limit and number messages it shows', function (): void {
    $html = $this->actingAs(User::factory()->create())->get('/uz/games/online-quiz/create')->assertOk()->getContent();

    $labels = [
        'titleMax' => "Savol to'plam nomi 180 belgidan oshmasin.",
        'descriptionMax' => 'Tavsif 500 belgidan oshmasin.',
        'promptMax' => 'Savol matni 1000 belgidan oshmasin.',
        'optionMax' => 'Javob varianti 255 belgidan oshmasin.',
        'subjectGrade' => 'Tanlangan fan shu sinfga tegishli emas.',
        'timeInteger' => "Vaqt (sekund) butun son bo'lishi kerak.",
        'pointsInteger' => "Ball butun son bo'lishi kerak.",
    ];

    foreach ($labels as $label => $text) {
        expect($html)->toContain($label.': '.Js::from($text)->toHtml());
    }
});

it('renders a server error summary inside the form instead of the joined toast and hands every server key to the builder', function (Closure $url): void {
    $owner = User::factory()->create();
    $target = $url($owner);
    $messages = [
        'name' => ['Nom server xatosi.'],
        'description' => ['Tavsif server xatosi.'],
        'language' => ['Til server xatosi.'],
        'grade_ids' => ['Sinf server xatosi.'],
        'subject_id' => ['Fan server xatosi.'],
        'visibility' => ['Korinish server xatosi.'],
        'cover_media_uuid' => ['Muqova server xatosi.'],
        'questions' => ['Savollar soni server xatosi.'],
        'questions.0.question_text' => ['Savol matni server xatosi.'],
        'questions.0.option_a' => ['A varianti server xatosi.'],
        'questions.0.correct_option' => ['Togri javob server xatosi.'],
        'questions.0.time_limit_sec' => ['Vaqt server xatosi.'],
        'questions.0.points' => ['Ball server xatosi.'],
        'questions.0.image' => ['Rasm server xatosi.'],
        'theme.preset' => ['Mavzu server xatosi.'],
    ];

    $html = $this->actingAs($owner)
        ->withSession(['errors' => onlineQuizBuilderErrors($messages)])
        ->get($target)
        ->assertOk()
        ->getContent();

    $summary = Str::betweenFirst($html, 'data-builder-summary', '</ul>');

    expect($html)->toContain('role="alert"')
        ->and($summary)->toContain(e(__('games.builder.server_errors_title')))
        ->and($html)->toContain('serverErrors: '.Js::from($messages)->toHtml())
        ->and($html)->not->toContain('$store.toasts.push({ type: \'danger\'')
        ->and(strpos($html, 'data-builder-summary'))->toBeLessThan(strpos($html, 'data-builder-field="name"'))
        ->and(strpos($html, 'data-builder-summary'))->toBeGreaterThan(strpos($html, 'novalidate @submit'));

    foreach ($messages as $list) {
        expect($summary)->toContain('<li>'.e($list[0]).'</li>');
    }
})->with('online quiz builder pages');

it('renders no summary when the page has no server errors', function (Closure $url): void {
    $owner = User::factory()->create();

    $html = $this->actingAs($owner)->get($url($owner))->assertOk()->getContent();

    expect($html)->not->toContain('data-builder-summary')
        ->and($html)->toContain('serverErrors: '.Js::from([])->toHtml());
})->with('online quiz builder pages');

it('refuses a fractional time limit, fractional points and a fractional correct option on create with the integer message', function (): void {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->from('/uz/games/online-quiz/create')
        ->post('/uz/games/online-quiz/subjects', onlineQuizBuilderPayload(['time_limit_sec' => '7.5', 'points' => '150.5', 'correct_option' => '1.5']))
        ->assertRedirect('/uz/games/online-quiz/create')
        ->assertSessionHasErrors([
            'questions.0.time_limit_sec' => __('validation.integer', ['attribute' => __('online-quiz.manage.time_limit')]),
            'questions.0.points' => __('validation.integer', ['attribute' => __('online-quiz.manage.points')]),
            'questions.0.correct_option' => __('validation.integer', ['attribute' => __('online-quiz.manage.correct_option')]),
        ]);

    expect(OnlineQuizSubject::query()->count())->toBe(0);
});

it('refuses a fractional time limit, fractional points and a fractional correct option on edit with the integer message', function (): void {
    $owner = User::factory()->create();
    $subject = onlineQuizBuilderSubject($owner);
    $edit = '/uz/games/online-quiz/subjects/'.$subject->getKey().'/edit';

    $this->actingAs($owner)
        ->from($edit)
        ->put('/uz/games/online-quiz/subjects/'.$subject->getKey(), onlineQuizBuilderPayload(['time_limit_sec' => '7.5', 'points' => '150.5', 'correct_option' => '1.5']))
        ->assertRedirect($edit)
        ->assertSessionHasErrors([
            'questions.0.time_limit_sec' => __('validation.integer', ['attribute' => __('online-quiz.manage.time_limit')]),
            'questions.0.points' => __('validation.integer', ['attribute' => __('online-quiz.manage.points')]),
            'questions.0.correct_option' => __('validation.integer', ['attribute' => __('online-quiz.manage.correct_option')]),
        ]);

    expect($subject->questions()->value('time_limit_sec'))->toBe(20);
});

it('accepts points that are not a multiple of 50 on create and edit', function (): void {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games/online-quiz/subjects', onlineQuizBuilderPayload(['points' => '130', 'time_limit_sec' => '7']))
        ->assertSessionHasNoErrors();

    $subject = OnlineQuizSubject::query()->firstOrFail();
    expect($subject->questions()->value('points'))->toBe(130)
        ->and($subject->questions()->value('time_limit_sec'))->toBe(7);

    $this->actingAs($owner)
        ->put('/uz/games/online-quiz/subjects/'.$subject->getKey(), OnlineQuizEdit::opened($subject, onlineQuizBuilderPayload(['points' => '4990'])))
        ->assertSessionHasNoErrors();

    expect($subject->questions()->value('points'))->toBe(4990);
});

it('shows the rejected numbers back exactly as they were sent', function (): void {
    $owner = User::factory()->create();

    $html = $this->actingAs($owner)
        ->from('/uz/games/online-quiz/create')
        ->followingRedirects()
        ->post('/uz/games/online-quiz/subjects', array_replace_recursive(
            onlineQuizBuilderPayload(['time_limit_sec' => '7.5', 'points' => '150.5', 'correct_option' => '1.5']),
            ['questions' => [1 => ['question_text' => 'Ikkinchi savol', 'option_a' => 'A', 'option_b' => 'B', 'correct_option' => '', 'time_limit_sec' => '', 'points' => '']]],
        ))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('\u0022time_limit_sec\u0022:\u00227.5\u0022')
        ->and($html)->toContain('\u0022points\u0022:\u0022150.5\u0022')
        ->and($html)->toContain('\u0022correct_option\u0022:\u00221.5\u0022')
        ->and($html)->toContain('\u0022correct_option\u0022:null,\u0022time_limit_sec\u0022:null,\u0022points\u0022:null')
        ->and($html)->not->toContain('\u0022time_limit_sec\u0022:7,');
});

it('lists the online quiz server errors in the order of the page and leaves keys the page has no field for last', function (): void {
    $keys = ['theme.preset', 'questions.5.question_text', 'questions.1.points', 'questions.0.points', 'questions.0.time_limit_sec', 'questions.0.correct_option', 'questions.0.option_d', 'questions.0.option_c', 'questions.0.option_b', 'questions.0.option_a', 'questions.0.image', 'questions.0.question_text', 'questions.0.question_id', 'questions', 'visibility', 'subject_id', 'language', 'cover_image', 'grade_ids', 'description', 'name'];
    $oldQuestions = [
        ['question_text' => 'Bir', 'option_a' => 'A', 'option_b' => 'B', 'correct_option' => '0', 'time_limit_sec' => '20', 'points' => '1000'],
        ['question_text' => 'Ikki', 'option_a' => 'A', 'option_b' => 'B', 'correct_option' => '0', 'time_limit_sec' => '20', 'points' => '1000'],
    ];

    $html = $this->actingAs(User::factory()->create())
        ->withSession(['errors' => onlineQuizBuilderErrors(collect($keys)->mapWithKeys(fn (string $key): array => [$key => ['E '.$key]])->all()), '_old_input' => ['name' => 'Kimyo', 'questions' => $oldQuestions]])
        ->get('/uz/games/online-quiz/create')
        ->assertOk()
        ->getContent();

    preg_match_all('/<li>(.*?)<\/li>/s', Str::betweenFirst($html, 'data-builder-summary', '</ul>'), $matches);

    expect($matches[1])->toBe(array_map(fn (string $key): string => 'E '.$key, [
        'name',
        'description',
        'grade_ids',
        'cover_image',
        'language',
        'subject_id',
        'visibility',
        'questions',
        'questions.0.question_id',
        'questions.0.question_text',
        'questions.0.image',
        'questions.0.option_a',
        'questions.0.option_b',
        'questions.0.option_c',
        'questions.0.option_d',
        'questions.0.correct_option',
        'questions.0.time_limit_sec',
        'questions.0.points',
        'questions.1.points',
        'theme.preset',
        'questions.5.question_text',
    ]));
});

dataset('online quiz rejected saves', [
    'create' => [fn (User $owner): array => ['post', '/uz/games/online-quiz/subjects', '/uz/games/online-quiz/create']],
    'edit' => [function (User $owner): array {
        $id = onlineQuizBuilderSubject($owner)->getKey();

        return ['put', '/uz/games/online-quiz/subjects/'.$id, '/uz/games/online-quiz/subjects/'.$id.'/edit'];
    }],
]);

it('refuses an online quiz save whose field arrives as an array and renders the builder after the redirect', function (Closure $route, Closure $tamper, string $key, string $rule): void {
    $owner = User::factory()->create();
    [$method, $action, $page] = $route($owner);

    $this->actingAs($owner)
        ->from($page)
        ->{$method}($action, $tamper(onlineQuizBuilderPayload()))
        ->assertRedirect($page)
        ->assertSessionHasErrors($key);

    $ruleMessage = Str::after(trans('validation.'.$rule), ':attribute');

    expect(collect(session('errors')->get($key))->contains(fn (string $message): bool => str_ends_with($message, $ruleMessage)))
        ->toBeTrue($key.' carries the '.$rule.' message: '.implode(' | ', session('errors')->get($key)));

    $html = $this->actingAs($owner)->get($page)->assertOk()->getContent();

    expect($html)->toContain('data-builder-summary')
        ->and($html)->toContain('onlineQuizSubjectForm(');
})->with('online quiz rejected saves')->with([
    'name' => [fn (array $data): array => [...$data, 'name' => ['Kimyo']], 'name', 'string'],
    'description' => [fn (array $data): array => [...$data, 'description' => ['Tavsif']], 'description', 'string'],
    'language' => [fn (array $data): array => [...$data, 'language' => ['uz']], 'language', 'string'],
    'subject' => [fn (array $data): array => [...$data, 'subject_id' => [$data['subject_id']]], 'subject_id', 'string'],
    'visibility' => [fn (array $data): array => [...$data, 'visibility' => ['public']], 'visibility', 'string'],
    'grade inside grade_ids' => [fn (array $data): array => [...$data, 'grade_ids' => [$data['grade_ids']]], 'grade_ids.0', 'integer'],
    'single grade' => [fn (array $data): array => [...array_diff_key($data, ['grade_ids' => true]), 'grade_id' => [$data['grade_id']]], 'grade_ids.0', 'integer'],
    'question text' => [fn (array $data): array => array_replace_recursive($data, ['questions' => [0 => ['question_text' => ['Savol']]]]), 'questions.0.question_text', 'string'],
    'option a' => [fn (array $data): array => array_replace_recursive($data, ['questions' => [0 => ['option_a' => ['H2O']]]]), 'questions.0.option_a', 'string'],
    'option b' => [fn (array $data): array => array_replace_recursive($data, ['questions' => [0 => ['option_b' => ['CO2']]]]), 'questions.0.option_b', 'string'],
    'option c' => [fn (array $data): array => array_replace_recursive($data, ['questions' => [0 => ['option_c' => ['O2']]]]), 'questions.0.option_c', 'string'],
    'option d' => [fn (array $data): array => array_replace_recursive($data, ['questions' => [0 => ['option_d' => ['N2']]]]), 'questions.0.option_d', 'string'],
    'question id' => [fn (array $data): array => array_replace_recursive($data, ['questions' => [0 => ['question_id' => ['1']]]]), 'questions.0.question_id', 'integer'],
    'kept image id' => [fn (array $data): array => array_replace_recursive($data, ['questions' => [0 => ['existing_media_id' => ['1']]]]), 'questions.0.existing_media_id', 'integer'],
    'legacy image id' => [fn (array $data): array => array_replace_recursive($data, ['questions' => [0 => ['temp_image_id' => ['1']]]]), 'questions.0.temp_image_id', 'integer'],
    'image uuid' => [fn (array $data): array => array_replace_recursive($data, ['questions' => [0 => ['temp_image_uuid' => ['x']]]]), 'questions.0.temp_image_uuid', 'string'],
]);

it('still saves an online quiz posted without visibility and with an empty grade entry as private with its grade', function (): void {
    $owner = User::factory()->create();
    $data = onlineQuizBuilderPayload();
    $gradeId = $data['grade_ids'][0];
    unset($data['visibility']);
    $data['grade_ids'] = [$gradeId, ''];

    $this->actingAs($owner)
        ->from('/uz/games/online-quiz/create')
        ->post('/uz/games/online-quiz/subjects', $data)
        ->assertSessionHasNoErrors();

    $subject = OnlineQuizSubject::query()->where('user_id', $owner->getKey())->latest('id')->firstOrFail();

    expect($subject->visibility)->toBe('private')
        ->and($subject->selectedGradeIds())->toBe([$gradeId]);
});

it('renders the online quiz builder when an old scalar field is an array', function (Closure $url, array $old): void {
    $owner = User::factory()->create();
    $page = $url($owner);

    $html = $this->actingAs($owner)
        ->withSession(['errors' => onlineQuizBuilderErrors(['name' => ['Nomi xato.']]), '_old_input' => ['name' => 'Kimyo', ...$old]])
        ->get($page)
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-builder-summary')
        ->and($html)->toContain('onlineQuizSubjectForm(');
})->with('online quiz builder pages')->with([
    'language' => [['language' => ['uz']]],
    'grade inside grade_ids' => [['grade_ids' => [['1']]]],
    'cover uuid' => [['cover_media_uuid' => ['x']]],
    'legacy cover id' => [['cover_media_id' => ['1']]],
    'kept cover uuid' => [['existing_cover_media_uuid' => ['x']]],
    'kept legacy cover id' => [['existing_cover_media_id' => ['1']]],
    'question text' => [['questions' => [['question_text' => ['Savol']]]]],
    'option a' => [['questions' => [['option_a' => ['H2O']]]]],
    'option b' => [['questions' => [['option_b' => ['CO2']]]]],
    'option c' => [['questions' => [['option_c' => ['O2']]]]],
    'option d' => [['questions' => [['option_d' => ['N2']]]]],
    'image preview' => [['questions' => [['image_preview_url' => ['x']]]]],
    'builder image preview' => [['questions' => [['imagePreviewUrl' => ['x']]]]],
    'image name' => [['questions' => [['image_name' => ['x']]]]],
    'builder image name' => [['questions' => [['imageName' => ['x']]]]],
    'image uuid' => [['questions' => [['temp_image_uuid' => ['x']]]]],
    'legacy image id' => [['questions' => [['temp_image_id' => ['1']]]]],
]);

function openedOnlineQuiz(User $owner): OnlineQuizSubject
{
    config()->set('games.questions.free_max', GameContentService::PUBLIC_MIN_ITEMS + 1);
    test()->actingAs($owner)->post('/uz/games/online-quiz/subjects', [
        ...onlineQuizBuilderPayload(),
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'questions' => array_map(fn (int $number): array => onlineQuizRow('Savol '.$number), range(1, GameContentService::PUBLIC_MIN_ITEMS)),
    ])->assertSessionHasNoErrors();

    $quiz = OnlineQuizSubject::query()->where('user_id', $owner->getKey())->latest('id')->firstOrFail();
    expect($quiz->visibility)->toBe('public');

    return $quiz;
}

function onlineQuizRow(string $text): array
{
    return ['question_text' => $text, 'option_a' => 'A', 'option_b' => 'B', 'correct_option' => 0, 'time_limit_sec' => 20, 'points' => 1000];
}

function onlineQuizUrl(OnlineQuizSubject $quiz, string $path = ''): string
{
    return '/uz/games/online-quiz/subjects/'.$quiz->getKey().$path;
}

function onlineQuizTab(OnlineQuizSubject $quiz, array $values = []): array
{
    return [
        ...onlineQuizBuilderPayload(),
        'visibility' => $quiz->visibility,
        'questions' => $quiz->questions()->orderBy('sort_order')->get()->map(fn (OnlineQuizQuestion $question): array => [
            'question_id' => $question->getKey(),
            ...$question->only(['question_text', 'option_a', 'option_b', 'option_c', 'option_d', 'correct_option', 'time_limit_sec', 'points']),
        ])->all(),
        ...$values,
    ];
}

function onlineQuizPageRevision(string $html): string
{
    return Str::betweenFirst($html, '<input type="hidden" name="revision" value="', '"');
}

function storedOnlineQuiz(OnlineQuizSubject $quiz): array
{
    return [$quiz->fresh()->getAttributes(), $quiz->questions()->orderBy('id')->get()->map->getAttributes()->all()];
}

it('refuses a save of a quiz changed after its page was opened and keeps what was typed', function (string $page, Closure $change): void {
    $owner = User::factory()->create();
    $quiz = openedOnlineQuiz($owner);
    $html = $this->get(onlineQuizUrl($quiz, $page))->assertOk()->getContent();
    $typed = onlineQuizTab($quiz, ['revision' => onlineQuizPageRevision($html), 'name' => 'Birinchi oynada yozilgan nom']);

    $change($this, $quiz)->assertSessionHasNoErrors();
    $stored = storedOnlineQuiz($quiz);

    $this->from(onlineQuizUrl($quiz, $page))
        ->put(onlineQuizUrl($quiz), $typed)
        ->assertRedirect(onlineQuizUrl($quiz, $page))
        ->assertSessionHasErrors(['revision' => __('games.changed.set')]);

    expect(storedOnlineQuiz($quiz))->toBe($stored);

    $html = $this->get(onlineQuizUrl($quiz, $page))->assertOk()->getContent();
    $notice = Str::betweenFirst($html, 'data-builder-summary', '</a>');

    expect($html)->toContain('name: '.Js::from('Birinchi oynada yozilgan nom')->toHtml())
        ->and($html)->not->toContain(e(__('games.builder.server_errors_title')))
        ->and(onlineQuizPageRevision($html))->toBe(OnlineQuizEdit::revision($quiz))
        ->and($html)->toContain('data-returned="'.$typed['revision'].'"')
        ->and($notice)->toContain('role="alert"')
        ->and($notice)->toContain('href="http://localhost'.onlineQuizUrl($quiz, '/edit').'" target="_blank"');

    foreach ([__('games.changed.set'), __('games.changed.kept'), __('games.changed.replace', ['button' => __('games.update_set')]), __('games.changed.open')] as $line) {
        expect($notice)->toContain(e($line));
    }

    $this->put(onlineQuizUrl($quiz), [...$typed, 'revision' => onlineQuizPageRevision($html)])->assertSessionHasNoErrors();

    expect($quiz->fresh()->only(['name', 'visibility']))->toBe(['name' => 'Birinchi oynada yozilgan nom', 'visibility' => 'public'])
        ->and($quiz->questions()->orderBy('sort_order')->pluck('question_text')->all())->toBe(array_column($typed['questions'], 'question_text'));
})->with(['edit page' => '/edit', 'questions page' => ''])->with([
    'made private' => [fn ($test, OnlineQuizSubject $quiz) => $test->patch(onlineQuizUrl($quiz, '/visibility'), ['visibility' => 'private'])],
    'renamed' => [fn ($test, OnlineQuizSubject $quiz) => $test->patch(onlineQuizUrl($quiz, '/meta'), ['title' => 'Boshqa nom', 'description' => ''])],
    'described' => [fn ($test, OnlineQuizSubject $quiz) => $test->patch(onlineQuizUrl($quiz, '/meta'), ['title' => $quiz->name, 'description' => 'Boshqa tavsif'])],
    'question edited' => [fn ($test, OnlineQuizSubject $quiz) => $test->post(onlineQuizUrl($quiz, '/questions'), [...onlineQuizRow('Savol 1'), 'correct_option' => 1, 'question_id' => $quiz->questions()->min('id')])],
    'question added' => [fn ($test, OnlineQuizSubject $quiz) => $test->post(onlineQuizUrl($quiz, '/questions'), onlineQuizRow('Yangi savol'))],
    'question deleted' => [fn ($test, OnlineQuizSubject $quiz) => $test->delete(onlineQuizUrl($quiz, '/questions/'.$quiz->questions()->max('id')))],
    'saved in full' => [fn ($test, OnlineQuizSubject $quiz) => $test->put(onlineQuizUrl($quiz), OnlineQuizEdit::opened($quiz, onlineQuizTab($quiz, ['language' => 'ru'])))],
]);

it('saves from a fresh page and leaves its fingerprint alone when nothing was changed', function (): void {
    $owner = User::factory()->create();
    $quiz = openedOnlineQuiz($owner);
    $html = $this->get(onlineQuizUrl($quiz, '/edit'))->assertOk()->getContent();
    $opened = onlineQuizPageRevision($html);
    expect($html)->toContain('<input type="hidden" name="revision" value="'.$opened.'" autocomplete="off">');

    $this->put(onlineQuizUrl($quiz), onlineQuizTab($quiz, ['revision' => $opened]))
        ->assertSessionHasNoErrors()
        ->assertSessionHas('success');

    expect($opened)->toMatch('/^[a-f0-9]{64}$/')
        ->and(onlineQuizPageRevision($this->get(onlineQuizUrl($quiz))->assertOk()->getContent()))->toBe($opened)
        ->and(OnlineQuizEdit::revision($quiz))->toBe($opened);
});

it('refuses a save without a usable fingerprint and offers a fresh one', function (array $sent): void {
    $owner = User::factory()->create();
    $quiz = openedOnlineQuiz($owner);
    $stored = storedOnlineQuiz($quiz);

    $this->from(onlineQuizUrl($quiz, '/edit'))
        ->put(onlineQuizUrl($quiz), onlineQuizTab($quiz, ['name' => 'Yangi nom', ...$sent]))
        ->assertRedirect(onlineQuizUrl($quiz, '/edit'))
        ->assertSessionHasErrors('revision');

    $html = $this->get(onlineQuizUrl($quiz, '/edit'))->assertOk()->getContent();

    expect(storedOnlineQuiz($quiz))->toBe($stored)
        ->and($html)->toContain(e(__('games.changed.set')))
        ->and(onlineQuizPageRevision($html))->toBe(OnlineQuizEdit::revision($quiz));

    $this->putJson(onlineQuizUrl($quiz), onlineQuizTab($quiz, $sent))->assertUnprocessable()->assertJsonValidationErrorFor('revision');
})->with([
    'absent' => [[]],
    'empty' => [['revision' => '']],
    'another' => [['revision' => str_repeat('a', 64)]],
    'a list' => [['revision' => ['x', ['y']]]],
    'oversized' => [['revision' => str_repeat('a', 200000)]],
]);

it('keeps the fingerprint the page was opened with after another refusal', function (Closure $sent, bool $keeps): void {
    $owner = User::factory()->create();
    $quiz = openedOnlineQuiz($owner);
    $opened = OnlineQuizEdit::revision($quiz);
    $this->from(onlineQuizUrl($quiz, '/edit'))
        ->put(onlineQuizUrl($quiz), onlineQuizTab($quiz, [...$sent($opened), 'name' => '']))
        ->assertSessionHasErrors('name')
        ->assertSessionDoesntHaveErrors('revision');

    $this->app->make(OnlineQuizService::class)->updateVisibility($quiz->fresh(), 'private');
    $html = $this->get(onlineQuizUrl($quiz, '/edit'))->assertOk()->getContent();

    expect($html)->toContain(e(__('games.builder.server_errors_title')))
        ->and(onlineQuizPageRevision($html))->toBe($keeps ? $opened : '')
        ->and($html)->toContain('data-returned="'.($keeps ? $opened : '').'"');

    $this->put(onlineQuizUrl($quiz), onlineQuizTab($quiz, ['revision' => onlineQuizPageRevision($html), 'visibility' => 'public']))
        ->assertSessionHasErrors('revision');

    expect($quiz->fresh()->visibility)->toBe('private');
})->with([
    'sent' => [fn (string $opened): array => ['revision' => $opened], true],
    'absent' => [fn (string $opened): array => [], false],
    'a list' => [fn (string $opened): array => ['revision' => ['x']], false],
]);

it('leaves no row and no file of the cover a refused save brought', function (): void {
    $owner = User::factory()->create();
    $quiz = openedOnlineQuiz($owner);
    $uploaded = [];
    MediaAsset::created(function (MediaAsset $asset) use (&$uploaded): void {
        $uploaded[] = Storage::disk('local')->exists($asset->path);
    });

    $this->put(onlineQuizUrl($quiz), onlineQuizTab($quiz, ['cover_image' => UploadedFile::fake()->image('cover.png', 640, 480)]))
        ->assertSessionHasErrors('revision');

    expect($uploaded)->toBe([true])
        ->and(MediaAsset::withTrashed()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles('games/online-quiz/covers'))->toBe([]);
});

function onlineQuizMedia(User $owner, string $kind): MediaAsset
{
    $path = 'games/online-quiz/'.Str::random(12).'.webp';
    Storage::disk('local')->put($path, 'abc');

    return MediaAsset::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $owner->getKey(),
        'disk' => 'local',
        'path' => $path,
        'original_name' => basename($path),
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => $kind,
    ]);
}

function onlineQuizPictureReplaced(array $tab, User $owner): array
{
    $picture = onlineQuizMedia($owner, GameContentService::TEMP_QUESTION_IMAGE_KIND);

    return array_replace_recursive($tab, ['questions' => [[
        'temp_image_uuid' => $picture->uuid,
        'image_preview_url' => MediaAssetUrl::image($picture, 'uz'),
        'image_name' => $picture->original_name,
    ]]]);
}

function picturedOnlineQuiz(User $owner): OnlineQuizSubject
{
    $quiz = openedOnlineQuiz($owner);
    $quiz->forceFill(['cover_media_id' => onlineQuizMedia($owner, GameContentService::COVER_IMAGE_KIND)->getKey()])->save();
    $quiz->questions()->orderBy('sort_order')->take(2)->get()->each(
        fn (OnlineQuizQuestion $question) => $question->forceFill(['image_media_id' => onlineQuizMedia($owner, 'online-quiz-question-image')->getKey()])->save(),
    );

    return $quiz;
}

function onlineQuizPageValue(string $html, string $key): mixed
{
    if (preg_match('/^\s*'.$key.': (?:JSON\.parse\(\'(.*)\'\)|\'(.*)\'),$/m', $html, $match) !== 1) {
        return null;
    }

    $text = json_decode('"'.($match[2] ?? $match[1]).'"', false, 512, JSON_THROW_ON_ERROR);

    return isset($match[2]) ? $text : json_decode($text, true, 512, JSON_THROW_ON_ERROR);
}

function onlineQuizPageTab(OnlineQuizSubject $quiz, string $html): array
{
    return onlineQuizTab($quiz, [
        'name' => onlineQuizPageValue($html, 'name'),
        'revision' => onlineQuizPageRevision($html),
        'existing_cover_media_uuid' => onlineQuizPageValue($html, 'existingCoverMediaId'),
        'questions' => array_map(fn (array $question): array => [
            ...$question,
            'image_preview_url' => $question['imagePreviewUrl'],
            'image_name' => $question['imageName'],
        ], onlineQuizPageValue($html, 'questions')),
    ]);
}

function onlineQuizPictures(OnlineQuizSubject $quiz): array
{
    return $quiz->questions()->with('imageMedia')->orderBy('sort_order')->get()
        ->map(fn (OnlineQuizQuestion $question): string => (string) $question->imageMedia?->uuid)->all();
}

it('gets a page out whose pictures another save took away', function (Closure $change, bool $repeated, array $typed): void {
    $owner = User::factory()->create();
    $quiz = picturedOnlineQuiz($owner);
    $edit = onlineQuizUrl($quiz, '/edit');
    $opened = onlineQuizPageTab($quiz, $this->get($edit)->assertOk()->getContent());
    $before = MediaAsset::query()->count();
    $other = $change($opened, $owner);
    $stale = [...($repeated ? $other : $opened), ...$typed];

    $this->from($edit)->put(onlineQuizUrl($quiz), $other)->assertSessionHasNoErrors();
    $stored = storedOnlineQuiz($quiz);
    $pictures = onlineQuizPictures($quiz);
    $cover = (string) $quiz->fresh()->coverMedia?->uuid;
    expect(MediaAsset::withTrashed()->count())->toBeLessThanOrEqual($before);

    if ($typed['name'] === '') {
        $this->put(onlineQuizUrl($quiz), $stale)->assertRedirect($edit);
        expect(array_keys(session('errors')->getMessages()))->toBe(['name']);
        $stale = [...onlineQuizPageTab($quiz, $this->get($edit)->assertOk()->getContent()), 'name' => 'Birinchi oynada yozilgan nom'];
    }

    $this->put(onlineQuizUrl($quiz), $stale)->assertRedirect($edit);

    expect(array_keys(session('errors')->getMessages()))->toBe(['revision'])
        ->and(storedOnlineQuiz($quiz))->toBe($stored);

    $page = onlineQuizPageTab($quiz, $this->get($edit)->assertOk()->getContent());
    $shown = array_map(fn (array $question): string => $question['temp_image_uuid'] ?: $question['existing_media_uuid'], $page['questions']);

    expect($page['name'])->toBe('Birinchi oynada yozilgan nom')
        ->and($page['existing_cover_media_uuid'])->toBe($cover)
        ->and(array_column($page['questions'], 'question_text'))->toBe(array_column($opened['questions'], 'question_text'))
        ->and($shown)->toBe(count($pictures) === count($shown) ? $pictures : ['', ...$pictures]);

    foreach ($page['questions'] as $index => $question) {
        $picture = MediaAsset::query()->firstWhere('uuid', $shown[$index]);

        expect($question['imagePreviewUrl'])->toBe((string) MediaAssetUrl::image($picture, 'uz'))
            ->and($question['imageName'])->toBe((string) $picture?->original_name)
            ->and(array_filter([$question['existing_media_uuid'], $question['temp_image_uuid']], fn (string $uuid): bool => $uuid !== '' && MediaAsset::query()->where('uuid', $uuid)->doesntExist()))->toBe([]);
    }

    $this->put(onlineQuizUrl($quiz), $page)->assertSessionHasNoErrors();

    expect(onlineQuizPictures($quiz))->toBe($shown)
        ->and((string) $quiz->fresh()->coverMedia?->uuid)->toBe($cover)
        ->and($quiz->fresh()->name)->toBe('Birinchi oynada yozilgan nom');

    foreach (array_filter([...$shown, $cover]) as $uuid) {
        $asset = MediaAsset::query()->where('uuid', $uuid)->firstOrFail();

        expect(Storage::disk('local')->exists($asset->path))->toBeTrue();
    }
})->with([
    'picture replaced' => [onlineQuizPictureReplaced(...), false],
    'picture removed' => [fn (array $tab, User $owner): array => array_replace_recursive($tab, ['questions' => [['remove_image' => 1]]]), false],
    'question with a picture deleted' => [fn (array $tab, User $owner): array => [...$tab, 'questions' => array_slice($tab['questions'], 1)], false],
    'cover replaced' => [fn (array $tab, User $owner): array => [...$tab, 'existing_cover_media_uuid' => '', 'cover_media_uuid' => onlineQuizMedia($owner, GameContentService::TEMP_COVER_IMAGE_KIND)->uuid], false],
    'cover removed' => [fn (array $tab, User $owner): array => [...$tab, 'existing_cover_media_uuid' => '', 'remove_cover_image' => 1], false],
    'picture replaced by this very page before Back' => [onlineQuizPictureReplaced(...), true],
])->with([
    'complete' => [['name' => 'Birinchi oynada yozilgan nom']],
    'without a name' => [['name' => '']],
]);

it('keeps the stored pictures when a save names a picture or a cover that no longer exists', function (string $suffix, string|int $gone): void {
    $owner = User::factory()->create();
    $quiz = picturedOnlineQuiz($owner);
    $pictures = onlineQuizPictures($quiz);
    $cover = $quiz->cover_media_id;
    $tab = OnlineQuizEdit::opened($quiz, onlineQuizTab($quiz, ['existing_cover_media_'.$suffix => $gone]));
    $tab['questions'][0]['existing_media_'.$suffix] = $gone;

    $this->put(onlineQuizUrl($quiz), $tab)->assertSessionHasNoErrors();

    expect(onlineQuizPictures($quiz))->toBe($pictures)
        ->and($quiz->fresh()->cover_media_id)->toBe($cover)
        ->and(MediaAsset::query()->count())->toBe(3);
})->with([
    'uuid' => ['uuid', '11111111-1111-4111-8111-111111111111'],
    'legacy id' => ['id', 999999],
]);

it('still refuses a new picture or cover that is gone and never borrows the picture of another person', function (): void {
    $owner = User::factory()->create();
    $quiz = picturedOnlineQuiz($owner);
    $gone = (string) Str::uuid();
    $tab = OnlineQuizEdit::opened($quiz, onlineQuizTab($quiz));

    $this->put(onlineQuizUrl($quiz), array_replace_recursive($tab, ['cover_media_uuid' => $gone, 'questions' => [['temp_image_uuid' => $gone]]]))
        ->assertSessionHasErrors(['cover_media_uuid', 'questions.0.temp_image_uuid']);

    $foreign = onlineQuizMedia(User::factory()->create(), 'online-quiz-question-image');
    $this->put(onlineQuizUrl($quiz), array_replace_recursive($tab, ['questions' => [['existing_media_uuid' => $foreign->uuid]]]))
        ->assertSessionHasNoErrors();

    expect(onlineQuizPictures($quiz)[0])->toBe('')
        ->and($foreign->fresh())->not->toBeNull();
});

it('keeps a living picture a returned row names by its legacy id', function (): void {
    $owner = User::factory()->create();
    $quiz = openedOnlineQuiz($owner);
    $picture = onlineQuizMedia($owner, 'online-quiz-question-image');

    $html = $this->withSession(['_old_input' => ['name' => 'Kimyo', 'questions' => [[...onlineQuizRow('Savol'), 'existing_media_id' => (string) $picture->getKey()]]]])
        ->get(onlineQuizUrl($quiz, '/edit'))->assertOk()->getContent();

    expect(onlineQuizPageValue($html, 'questions')[0])->toMatchArray([
        'existing_media_uuid' => (string) $picture->getKey(),
        'imagePreviewUrl' => MediaAssetUrl::image($picture, 'uz'),
    ]);
});

it('asks for no fingerprint when a quiz is created', function (): void {
    $html = $this->actingAs(User::factory()->create())->get('/uz/games/online-quiz/create')->assertOk()->getContent();

    expect($html)->not->toContain('name="revision"');
});
