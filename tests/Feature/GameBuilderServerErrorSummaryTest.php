<?php

use App\Models\ContentSet;
use App\Models\User;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Js;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Str;
use Illuminate\Support\ViewErrorBag;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
});

function builderErrorBag(array $messages): ViewErrorBag
{
    return (new ViewErrorBag)->put('default', new MessageBag($messages));
}

dataset('summary builder pages', [
    'question set create' => [fn (User $owner): string => '/uz/games/create?game=tug_of_war'],
    'question set edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'tug_of_war')->uuid.'/edit'],
    'match pairs create' => [fn (User $owner): string => '/uz/games/create?game=match_pairs'],
    'match pairs edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'match_pairs')->uuid.'/edit'],
    'grouping create' => [fn (User $owner): string => '/uz/games/create?game=grouping'],
    'grouping edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'grouping')->uuid.'/edit'],
    'tickets create' => [fn (User $owner): string => '/uz/games/create?game=tickets'],
    'tickets edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'tickets')->uuid.'/edit'],
    'jeopardy create' => [fn (User $owner): string => '/uz/games/create?game=jeopardy'],
    'jeopardy edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'jeopardy')->uuid.'/edit'],
]);

it('renders a server error summary inside the form instead of the joined toast', function (Closure $url): void {
    $owner = User::factory()->create();
    $messages = ['subject_id' => ['Tanlangan fan shu sinfga tegishli emas.'], 'questions.0.prompt' => ['Savol matni kerak.']];

    $html = $this->actingAs($owner)
        ->withSession(['errors' => builderErrorBag($messages)])
        ->get($url($owner))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-builder-summary')
        ->and($html)->toContain('role="alert"')
        ->and($html)->toContain(e(__('games.builder.server_errors_title')))
        ->and($html)->toContain('<li>Tanlangan fan shu sinfga tegishli emas.</li>')
        ->and($html)->toContain('<li>Savol matni kerak.</li>')
        ->and($html)->toContain(Str::betweenFirst(Js::from($messages)->toHtml(), "JSON.parse('", "')"))
        ->and($html)->not->toContain('$store.toasts.push({ type: \'danger\'');
})->with('summary builder pages');

it('renders no summary when the page has no server errors', function (Closure $url): void {
    $owner = User::factory()->create();

    $html = $this->actingAs($owner)->get($url($owner))->assertOk()->getContent();

    expect($html)->not->toContain('data-builder-summary');
})->with('summary builder pages');

it('keeps the joined error toast on pages that are not a builder', function (): void {
    $html = $this->actingAs(User::factory()->create())
        ->withSession(['errors' => builderErrorBag(['title' => ['Nom kerak.']])])
        ->get('/uz/profile')
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain('data-builder-summary')
        ->and($html)->toContain('$store.toasts.push({ type: \'danger\'');
});

it('escapes server error messages in the summary and in the builder data', function (string $game): void {
    $payload = '<img src=x onerror=alert(1)>';

    $html = $this->actingAs(User::factory()->create())
        ->withSession(['errors' => builderErrorBag(['questions.0.options.'.$payload.'.text' => ['Variant '.$payload.' juda uzun.']])])
        ->get('/uz/games/create?game='.$game)
        ->assertOk()
        ->getContent();

    expect($html)->toContain('<li>Variant '.e($payload).' juda uzun.</li>')
        ->and($html)->not->toContain($payload);
})->with(['tug_of_war', 'grouping', 'tickets', 'jeopardy']);

it('keeps every server error listed: the summary has no collapsed state', function (): void {
    $html = $this->actingAs(User::factory()->create())
        ->withSession(['errors' => builderErrorBag(['title' => ['Nom kerak.']])])
        ->get('/uz/games/create?game=match_pairs')
        ->assertOk()
        ->getContent();

    $summary = Str::betweenFirst($html, 'data-builder-summary', '</ul>');

    expect($summary)->toContain('<li>Nom kerak.</li>')
        ->and($summary)->toMatch('/<svg[^>]*aria-hidden="true"/')
        ->and($summary)->not->toContain('x-show')
        ->and($summary)->not->toContain('x-cloak');
});

dataset('jeopardy redirect keys', [
    'title' => ['title'],
    'description' => ['description'],
    'language' => ['language'],
    'grade_id' => ['grade_id'],
    'grade_ids' => ['grade_ids'],
    'grade_ids.N' => ['grade_ids.0'],
    'subject_id' => ['subject_id'],
    'visibility' => ['visibility'],
    'cover_image' => ['cover_image'],
    'cover_media_uuid' => ['cover_media_uuid'],
    'cover_media_id' => ['cover_media_id'],
    'existing_cover_media_uuid' => ['existing_cover_media_uuid'],
    'existing_cover_media_id' => ['existing_cover_media_id'],
    'remove_cover_image' => ['remove_cover_image'],
    'board_rows' => ['board_rows'],
    'point_step' => ['point_step'],
    'categories' => ['categories'],
    'categories.N' => ['categories.1'],
    'questions' => ['questions'],
    'questions.N.category' => ['questions.1.category'],
    'questions.N.points' => ['questions.1.points'],
    'questions.N.content_type' => ['questions.1.content_type'],
    'questions.N.prompt' => ['questions.1.prompt'],
    'questions.N.caption' => ['questions.1.caption'],
    'questions.N.answer' => ['questions.1.answer'],
    'questions.N.image' => ['questions.1.image'],
    'questions.N.temp_image_uuid' => ['questions.1.temp_image_uuid'],
    'questions.N.existing_media_uuid' => ['questions.1.existing_media_uuid'],
]);

it('lists every jeopardy redirect key in the summary and hands it, with the posted slots, to the builder', function (string $key, Closure $url): void {
    $owner = User::factory()->create();
    $message = 'Server xatosi '.$key.'.';
    $oldQuestions = [
        ['category' => 'Tarix', 'points' => '100', 'content_type' => 'text', 'prompt' => 'Savol', 'answer' => 'Javob'],
        ['category' => ' Geografiya ', 'points' => '200', 'content_type' => 'text', 'prompt' => 'Savol', 'answer' => 'Javob'],
    ];

    $html = $this->actingAs($owner)
        ->withSession(['errors' => builderErrorBag([$key => [$message]]), '_old_input' => ['title' => 'Doska', 'categories' => ['Tarix', 'Geografiya', 'Matematika'], 'questions' => $oldQuestions]])
        ->get($url($owner))
        ->assertOk()
        ->getContent();

    $summary = Str::betweenFirst($html, 'data-builder-summary', '</ul>');
    $boot = Str::betweenFirst($html, 'window.QUIZ_BOARD_BOOT = ', '</script>');

    expect($summary)->toContain('<li>'.e($message).'</li>')
        ->and($boot)->toContain(Str::between(Js::from([$key => [$message]])->toHtml(), "JSON.parse('{", "}')"))
        ->and($boot)->toContain(Str::between(Js::from(['postedQuestionSlots' => [['category' => 'Tarix', 'points' => 100], ['category' => 'Geografiya', 'points' => 200]]])->toHtml(), "JSON.parse('{", "}')"))
        ->and($boot)->toContain(Str::between(Js::from(['rejectedSubmission' => true])->toHtml(), "JSON.parse('{", "}')"))
        ->and($html)->not->toContain('$store.toasts.push({ type: \'danger\'');
})->with('jeopardy redirect keys')->with([
    'create' => [fn (User $owner): string => '/uz/games/create?game=jeopardy'],
    'edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'jeopardy')->uuid.'/edit'],
]);

it('tells the jeopardy builder a page without old input or errors is not a rejected submission', function (Closure $url): void {
    $owner = User::factory()->create();
    $html = $this->actingAs($owner)->get($url($owner))->assertOk()->getContent();
    $boot = Str::betweenFirst($html, 'window.QUIZ_BOARD_BOOT = ', '</script>');

    expect($boot)->toContain(Str::between(Js::from(['serverErrors' => [], 'postedQuestionSlots' => [], 'rejectedSubmission' => false])->toHtml(), "JSON.parse('{", "}')"));
})->with([
    'create' => [fn (User $owner): string => '/uz/games/create?game=jeopardy'],
    'edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'jeopardy')->uuid.'/edit'],
]);

dataset('jeopardy rejected saves', [
    'create' => [fn (User $owner): array => ['post', '/uz/games', '/uz/games/create?game=jeopardy']],
    'edit' => [function (User $owner): array {
        $uuid = GameSetFactory::create($owner, 'jeopardy')->uuid;

        return ['put', '/uz/games/'.$uuid, '/uz/games/'.$uuid.'/edit'];
    }],
]);

it('escapes a hostile posted category in the jeopardy builder boot after a rejected save', function (Closure $route): void {
    $owner = User::factory()->create();
    [$method, $action, $page] = $route($owner);
    $payload = '</script><img src=x onerror=alert(1)>';
    $data = GameSetFactory::payload('jeopardy');
    $data['questions'][0]['category'] = $payload;

    $html = $this->actingAs($owner)
        ->from($page)
        ->followingRedirects()
        ->{$method}($action, $data)
        ->assertOk()
        ->getContent();

    $boot = Str::betweenFirst($html, 'window.QUIZ_BOARD_BOOT = ', '</script>');

    expect($html)->toContain('data-builder-summary')
        ->and($html)->not->toContain('<img src=x onerror=alert(1)>')
        ->and($boot)->not->toContain('<img')
        ->and($boot)->toContain(Str::between(Js::from(['category' => $payload, 'points' => 100])->toHtml(), "JSON.parse('{", "}')"));
})->with('jeopardy rejected saves');

it('renders the jeopardy builder after a rejected save whose category fields arrive as arrays', function (Closure $route): void {
    $owner = User::factory()->create();
    [$method, $action, $page] = $route($owner);
    $data = GameSetFactory::payload('jeopardy');
    $data['questions'][0]['category'] = ['Tarix'];

    $html = $this->actingAs($owner)
        ->from($page)
        ->followingRedirects()
        ->{$method}($action, $data)
        ->assertOk()
        ->getContent();

    $boot = Str::betweenFirst($html, 'window.QUIZ_BOARD_BOOT = ', '</script>');

    expect($html)->toContain('data-builder-summary')
        ->and($boot)->toContain(Str::between(Js::from(['postedQuestionSlots' => [['category' => '', 'points' => 100]]])->toHtml(), "JSON.parse('{", "}]}')"));
})->with('jeopardy rejected saves');

it('renders the jeopardy builder when old categories and question fields are arrays', function (Closure $url): void {
    $owner = User::factory()->create();
    $oldQuestions = [
        ['id' => ['1'], 'category' => ['Tarix'], 'points' => '100', 'content_type' => ['text'], 'prompt' => ['Savol'], 'caption' => ['Izoh'], 'answer' => ['Javob'], 'imageName' => ['rasm.png']],
        ['category' => 'Geografiya', 'points' => '100', 'content_type' => 'text', 'prompt' => 'Savol', 'answer' => 'Javob'],
    ];

    $html = $this->actingAs($owner)
        ->withSession(['errors' => builderErrorBag(['categories.0' => ['Kategoriya xatosi.']]), '_old_input' => ['title' => 'Doska', 'categories' => [['Tarix'], 'Geografiya', 'Matematika'], 'questions' => $oldQuestions]])
        ->get($url($owner))
        ->assertOk()
        ->getContent();

    $boot = Str::betweenFirst($html, 'window.QUIZ_BOARD_BOOT = ', '</script>');

    expect($boot)->toContain(Str::between(Js::from(['categories' => ['Geografiya', 'Matematika']])->toHtml(), "JSON.parse('{", "}')"))
        ->and($boot)->toContain(Str::between(Js::from(['postedQuestionSlots' => [['category' => '', 'points' => 100], ['category' => 'Geografiya', 'points' => 100]]])->toHtml(), "JSON.parse('{", "}')"))
        ->and($boot)->toContain(Str::between(Js::from(['persistedId' => '', 'category' => '', 'points' => 100, 'content_type' => '', 'prompt' => '', 'caption' => '', 'answer' => '', 'imageName' => ''])->toHtml(), "JSON.parse('{", "}')"));
})->with([
    'create' => [fn (User $owner): string => '/uz/games/create?game=jeopardy'],
    'edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'jeopardy')->uuid.'/edit'],
]);

it('keeps every old-input jeopardy category at the index the server keys its errors by', function (Closure $url, array $posted, array $expected): void {
    $owner = User::factory()->create();

    $html = $this->actingAs($owner)
        ->withSession(['errors' => builderErrorBag(['categories.1' => ['Har bir kategoriya nomi noyob bo\'lishi kerak.']]), '_old_input' => ['title' => 'Doska', 'categories' => $posted, 'questions' => []]])
        ->get($url($owner))
        ->assertOk()
        ->getContent();

    $boot = Str::betweenFirst($html, 'window.QUIZ_BOARD_BOOT = ', '</script>');

    expect($boot)->toContain(Str::between(Js::from(['categories' => $expected])->toHtml(), "JSON.parse('{", "}')"));
})->with([
    'create' => [fn (User $owner): string => '/uz/games/create?game=jeopardy'],
    'edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'jeopardy')->uuid.'/edit'],
])->with([
    'exact duplicate' => [['K1', 'K1', 'K3'], ['K1', 'K1', 'K3']],
    'padded duplicate' => [[' K1 ', 'K1', 'K3'], ['K1', 'K1', 'K3']],
    'empty category dropped like the server drops it' => [['K1', '', 'K1', 'K3'], ['K1', 'K1', 'K3']],
]);

dataset('jeopardy fields posted as arrays', [
    'title' => [fn (array $data): array => [...$data, 'title' => ['Doska']], 'title', 'string'],
    'description' => [fn (array $data): array => [...$data, 'description' => ['Tavsif']], 'description', 'string'],
    'language' => [fn (array $data): array => [...$data, 'language' => ['uz']], 'language', 'string'],
    'subject' => [fn (array $data): array => [...$data, 'subject_id' => ['other']], 'subject_id', 'string'],
    'visibility' => [fn (array $data): array => [...$data, 'visibility' => ['public']], 'visibility', 'string'],
    'grade inside grade_ids' => [fn (array $data): array => [...$data, 'grade_ids' => [$data['grade_ids']]], 'grade_ids.0', 'integer'],
    'single grade' => [fn (array $data): array => [...array_diff_key($data, ['grade_ids' => true]), 'grade_id' => [$data['grade_id']]], 'grade_ids.0', 'integer'],
    'category' => [fn (array $data): array => array_replace_recursive($data, ['categories' => [1 => ['Geografiya']]]), 'categories.1', 'string'],
    'every field of a question row' => [fn (array $data): array => array_replace($data, ['questions' => array_replace($data['questions'], [0 => array_map(fn (mixed $value): array => [$value], $data['questions'][0])])]), 'questions.0.prompt', 'string'],
    'question row as text' => [fn (array $data): array => array_replace($data, ['questions' => array_replace($data['questions'], [0 => 'Savol'])]), 'questions.0.category', 'required'],
    'content type' => [fn (array $data): array => array_replace_recursive($data, ['questions' => [0 => ['content_type' => ['text']]]]), 'questions.0.content_type', 'string'],
    'prompt' => [fn (array $data): array => array_replace_recursive($data, ['questions' => [0 => ['prompt' => ['Savol']]]]), 'questions.0.prompt', 'string'],
    'image uuid' => [fn (array $data): array => array_replace_recursive($data, ['questions' => [0 => ['content_type' => 'image', 'temp_image_uuid' => ['x']]]]), 'questions.0.temp_image_uuid', 'string'],
    'legacy image id' => [fn (array $data): array => array_replace_recursive($data, ['questions' => [0 => ['content_type' => 'image', 'temp_image_id' => ['1']]]]), 'questions.0.temp_image_id', 'integer'],
    'kept image uuid' => [fn (array $data): array => array_replace_recursive($data, ['questions' => [0 => ['content_type' => 'image', 'existing_media_uuid' => ['x']]]]), 'questions.0.existing_media_uuid', 'string'],
]);

it('refuses a jeopardy save whose field arrives as an array and renders the builder after the redirect', function (Closure $route, Closure $tamper, string $key, string $rule): void {
    $owner = User::factory()->create();
    [$method, $action, $page] = $route($owner);

    $this->actingAs($owner)
        ->from($page)
        ->{$method}($action, $tamper(GameSetFactory::payload('jeopardy')))
        ->assertRedirect($page)
        ->assertSessionHasErrors($key);

    $ruleMessage = Str::after(trans('validation.'.$rule), ':attribute');

    expect(collect(session('errors')->get($key))->contains(fn (string $message): bool => str_ends_with($message, $ruleMessage)))
        ->toBeTrue($key.' carries the '.$rule.' message: '.implode(' | ', session('errors')->get($key)));

    $html = $this->actingAs($owner)->get($page)->assertOk()->getContent();

    expect($html)->toContain('data-builder-summary')
        ->and($html)->toContain('window.QUIZ_BOARD_BOOT = ');
})->with('jeopardy rejected saves')->with('jeopardy fields posted as arrays');

it('still saves a jeopardy set posted without visibility and with an empty grade entry as private with its grade', function (): void {
    $owner = User::factory()->create();
    $data = GameSetFactory::payload('jeopardy');
    $gradeId = $data['grade_ids'][0];
    unset($data['visibility']);
    $data['grade_ids'] = [$gradeId, ''];

    $this->actingAs($owner)
        ->from('/uz/games/create?game=jeopardy')
        ->post('/uz/games', $data)
        ->assertSessionHasNoErrors();

    $set = ContentSet::query()->where('owner_id', $owner->getKey())->latest('id')->firstOrFail();

    expect($set->visibility)->toBe('private')
        ->and(data_get($set->config, 'grade_ids'))->toBe([$gradeId]);
});

it('renders the jeopardy builder when an old scalar field is an array', function (Closure $url, array $old): void {
    $owner = User::factory()->create();

    $html = $this->actingAs($owner)
        ->withSession(['errors' => builderErrorBag(['title' => ['Nomi xato.']]), '_old_input' => ['board_rows' => '3', 'point_step' => '100', ...$old]])
        ->get($url($owner))
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-builder-summary')
        ->and($html)->toContain('window.QUIZ_BOARD_BOOT = ');
})->with([
    'create' => [fn (User $owner): string => '/uz/games/create?game=jeopardy'],
    'edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'jeopardy')->uuid.'/edit'],
])->with([
    'title' => [['title' => ['Doska']]],
    'description' => [['description' => ['Tavsif']]],
    'language' => [['language' => ['uz']]],
    'grade inside grade_ids' => [['grade_ids' => [['1']]]],
    'single grade' => [['grade_id' => ['1']]],
    'subject' => [['subject_id' => ['other']]],
    'cover uuid' => [['cover_media_uuid' => ['x']]],
    'legacy cover id' => [['cover_media_id' => ['1']]],
    'kept cover uuid' => [['existing_cover_media_uuid' => ['x']]],
    'cover preview' => [['cover_preview_url' => ['x']]],
    'question row as text' => [['questions' => ['Savol']]],
    'question image uuid' => [['questions' => [['category' => 'Tarix', 'points' => '100', 'content_type' => 'image', 'temp_image_uuid' => ['x']]]]],
]);

function builderSummaryItems(string $html): array
{
    preg_match_all('/<li>(.*?)<\/li>/s', Str::betweenFirst($html, 'data-builder-summary', '</ul>'), $matches);

    return $matches[1];
}

it('lists the jeopardy server errors in the order of the page: fields, board, category headers, then cells row by row', function (Closure $url): void {
    $owner = User::factory()->create();
    $categories = ['Tarix', 'Ona tili', 'TARIX'];
    $oldQuestions = [];

    foreach ($categories as $category) {
        foreach ([100, 200, 300] as $points) {
            $oldQuestions[] = ['category' => $category, 'points' => (string) $points, 'content_type' => 'text', 'prompt' => 'Savol', 'answer' => 'Javob'];
        }
    }

    $oldQuestions[4]['category'] = 'Ona  tili';
    $oldQuestions[7]['category'] = ' tarix ';
    $oldQuestions[] = ['category' => 'Tarix', 'points' => '0', 'content_type' => 'text', 'prompt' => 'Savol', 'answer' => 'Javob'];
    $oldQuestions[] = ['category' => 'Tarix', 'points' => '400', 'content_type' => 'text', 'prompt' => 'Savol', 'answer' => 'Javob'];
    $oldQuestions[] = ['category' => 'Fizika', 'points' => '100', 'content_type' => 'text', 'prompt' => 'Savol', 'answer' => 'Javob'];
    $keys = ['questions.2.prompt', 'questions.6.prompt', 'questions.0.prompt', 'questions.3.prompt', 'questions.4.answer', 'questions.4.caption', 'questions.4.prompt', 'questions.7.caption', 'questions.20.prompt', 'questions.10.prompt', 'questions.11.prompt', 'questions.9.prompt', 'game_key', 'categories.1', 'categories.7', 'questions', 'categories', 'point_step', 'board_rows', 'visibility', 'subject_id', 'language', 'remove_cover_image', 'existing_cover_media_id', 'existing_cover_media_uuid', 'cover_media_id', 'cover_media_uuid', 'cover_image', 'grade_ids.0', 'grade_ids', 'grade_id', 'description', 'title'];

    $html = $this->actingAs($owner)
        ->withSession(['errors' => builderErrorBag(collect($keys)->mapWithKeys(fn (string $key): array => [$key => ['E '.$key]])->all()), '_old_input' => ['title' => 'Doska', 'board_rows' => '3', 'point_step' => '100', 'categories' => $categories, 'questions' => $oldQuestions]])
        ->get($url($owner))
        ->assertOk()
        ->getContent();

    expect(builderSummaryItems($html))->toBe(array_map(fn (string $key): string => 'E '.$key, [
        'title',
        'description',
        'grade_ids.0',
        'grade_ids',
        'grade_id',
        'remove_cover_image',
        'existing_cover_media_id',
        'existing_cover_media_uuid',
        'cover_media_id',
        'cover_media_uuid',
        'cover_image',
        'language',
        'subject_id',
        'visibility',
        'categories.7',
        'questions',
        'categories',
        'point_step',
        'board_rows',
        'categories.1',
        'questions.0.prompt',
        'questions.3.prompt',
        'questions.6.prompt',
        'questions.7.caption',
        'questions.4.prompt',
        'questions.4.caption',
        'questions.4.answer',
        'questions.2.prompt',
        'questions.20.prompt',
        'questions.10.prompt',
        'questions.11.prompt',
        'questions.9.prompt',
        'game_key',
    ]));
})->with([
    'create' => [fn (User $owner): string => '/uz/games/create?game=jeopardy'],
    'edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'jeopardy')->uuid.'/edit'],
]);

it('keeps the server rule order in the summary of a builder that gives no page order', function (): void {
    $html = $this->actingAs(User::factory()->create())
        ->withSession(['errors' => builderErrorBag(['questions.0.prompt' => ['E prompt'], 'title' => ['E title']])])
        ->get('/uz/games/create?game=tug_of_war')
        ->assertOk()
        ->getContent();

    expect(builderSummaryItems($html))->toBe(['E prompt', 'E title']);
});
