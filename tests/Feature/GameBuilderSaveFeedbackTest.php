<?php

use App\Models\User;
use App\Support\ContentLanguages;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
});

it('keeps the save button clickable and disables it only while a save is in flight', function (string $game): void {
    $html = $this->actingAs(User::factory()->create())->get('/uz/games/create?game='.$game)->assertOk()->getContent();

    expect($html)->toContain('<button type="submit" :disabled="isSaving()" :aria-busy="isSaving() ? \'true\' : \'false\'"')
        ->and($html)->not->toContain(':disabled="!canSubmit()"')
        ->and($html)->toContain('novalidate')
        ->and($html)->toContain('@keydown.enter="guardImplicitSubmit($event)"')
        ->and($html)->toContain('x-text="isSaving() ? \''.__('games.builder.saving').'\' : ');
})->with(['tug_of_war', 'match_pairs', 'grouping']);

it('renders the jeopardy save button with a hidden busy label the builder reveals', function (): void {
    $html = $this->actingAs(User::factory()->create())->get('/uz/games/create?game=jeopardy')->assertOk()->getContent();

    expect($html)->toContain('id="jeopardyBuilderSubmitBtn" type="submit" disabled aria-busy="false"')
        ->and($html)->toContain('<span data-submit-busy hidden>'.__('games.builder.saving').'</span>');
});

dataset('builder pages', [
    'question set create' => [fn (User $owner): string => '/uz/games/create?game=tug_of_war', 'alpine'],
    'question set edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'tug_of_war')->uuid.'/edit', 'alpine'],
    'match pairs create' => [fn (User $owner): string => '/uz/games/create?game=match_pairs', 'alpine'],
    'match pairs edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'match_pairs')->uuid.'/edit', 'alpine'],
    'grouping create' => [fn (User $owner): string => '/uz/games/create?game=grouping', 'alpine'],
    'grouping edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'grouping')->uuid.'/edit', 'alpine'],
    'jeopardy create' => [fn (User $owner): string => '/uz/games/create?game=jeopardy', 'boot'],
    'jeopardy edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'jeopardy')->uuid.'/edit', 'boot'],
]);

it('hands the builder the translated notice for a server draft refused as superseded', function (Closure $url, string $channel): void {
    $owner = User::factory()->create();
    $html = $this->actingAs($owner)->get($url($owner))->assertOk()->getContent();
    $notice = __('games.draft_superseded');
    $fragment = $channel === 'alpine'
        ? 'draftSuperseded: '.Js::from($notice)->toHtml()
        : Str::between(Js::from(['draft_superseded' => $notice])->toHtml(), "JSON.parse('{", "}')");

    expect($html)->toContain($fragment);
})->with('builder pages');

it('renders the error anchors in the page order the builder ranks its errors by', function (string $game, array $order): void {
    $html = $this->actingAs(User::factory()->create())->get('/uz/games/create?game='.$game)->assertOk()->getContent();

    preg_match_all('/data-builder-field="([a-z]+)"/', $html, $matches);

    expect(array_values(array_unique($matches[1])))->toBe($order)
        ->and($html)->toContain('<label for="subject_id" data-builder-label')
        ->and($html)->toContain('id="subject_id"')
        ->and($html)->toMatch('/aria-describedby="[^"]*builderSubjectError/')
        ->and($html)->toContain('id="builderSubjectError"');
})->with([
    'question set' => ['tug_of_war', ['title', 'description', 'grade', 'cover', 'language', 'subject', 'visibility', 'questions', 'legacy']],
    'match pairs' => ['match_pairs', ['title', 'description', 'grade', 'cover', 'language', 'subject', 'visibility', 'pairs']],
    'grouping' => ['grouping', ['title', 'description', 'grade', 'cover', 'language', 'subject', 'visibility', 'ground', 'groups', 'elements']],
    'tickets' => ['tickets', ['title', 'description', 'grade', 'cover', 'language', 'subject', 'visibility', 'tickets']],
]);

it('wires every marked control to its error text', function (string $game, array $errorIds): void {
    $html = $this->actingAs(User::factory()->create())->get('/uz/games/create?game='.$game)->assertOk()->getContent();

    foreach ($errorIds as $errorId => $bindings) {
        $idAttribute = str_contains($errorId, '${') ? ':id="`'.$errorId.'`"' : 'id="'.$errorId.'"';

        expect(substr_count($html, $idAttribute))->toBe(1, $errorId.' must be the id of exactly one error text')
            ->and(preg_match_all('/aria-describedby="[^"]*'.preg_quote($errorId, '/').'[^"]*"/', $html))->toBe($bindings, $errorId.' must be referenced by every marked control');
    }
})->with([
    'question set' => ['tug_of_war', ['builderTitleError' => 1, 'builderDescriptionError' => 1, 'builderGradeError' => 1, 'builderLanguageError' => 1, 'builderSubjectError' => 1, 'q-${question.id}-prompt-error' => 1, 'q-${question.id}-options-error' => 1, 'q-${question.id}-correct-error' => 1, 'q-${question.id}-correct-bool-error' => 2, 'builderQuestionsError' => 1]],
    'match pairs' => ['match_pairs', ['builderTitleError' => 1, 'builderDescriptionError' => 1, 'builderGradeError' => 1, 'builderLanguageError' => 1, 'builderSubjectError' => 1, 'p-${pair.id}-left-text-error' => 1, 'p-${pair.id}-right-text-error' => 1, 'p-${pair.id}-left-image-error' => 1, 'p-${pair.id}-right-image-error' => 1, 'builderPairsError' => 1]],
    'grouping' => ['grouping', ['builderTitleError' => 1, 'builderDescriptionError' => 1, 'builderGradeError' => 1, 'builderLanguageError' => 1, 'builderSubjectError' => 1, '${group.clientId}-name-error' => 1, '${element.clientId}-content-error' => 2, '${element.clientId}-caption-error' => 1, '${element.clientId}-group-error' => 1, 'builderGroupsError' => 1, 'builderElementsError' => 1]],
    'tickets' => ['tickets', ['builderTitleError' => 1, 'builderDescriptionError' => 1, 'builderGradeError' => 1, 'builderLanguageError' => 1, 'builderSubjectError' => 1, '${question.uid}-question-error' => 1, '${question.uid}-answer-error' => 1, 'builderTicketsError' => 1, '${ticket.uid}-ticket-error' => 1]],
]);

it('keeps the tickets save button clickable and lets the builder own the submit', function (): void {
    $html = $this->actingAs(User::factory()->create())->get('/uz/games/create?game=tickets')->assertOk()->getContent();

    expect($html)->toContain('<button type="submit" :disabled="submitting" :aria-busy="submitting ? \'true\' : \'false\'"')
        ->and($html)->not->toContain('! isValid || submitting')
        ->and($html)->toContain('\\u0022minQuestions\\u0022:'.(int) config('games.questions.min'))
        ->and($html)->toContain('@submit="prepareForSubmit($event)"')
        ->and($html)->toContain('@keydown.enter="guardImplicitSubmit($event)"')
        ->and($html)->toContain('novalidate');
});

it('lets the jeopardy builder own the submit and anchors every field in the page order it ranks its errors by', function (): void {
    $html = $this->actingAs(User::factory()->create())->get('/uz/games/create?game=jeopardy')->assertOk()->getContent();

    preg_match_all('/data-builder-field="([a-z]+)"/', $html, $matches);

    expect($matches[1])->toBe(['title', 'description', 'grade', 'cover', 'language', 'subject', 'visibility', 'board'])
        ->and($html)->toContain('<form id="jeopardyBuilderForm" method="POST" action="'.route('games.store', ['locale' => 'uz']).'" novalidate')
        ->and($html)->toContain('<div class="builder-anchor" data-builder-field="subject" tabindex="-1">')
        ->and($html)->toContain('<div class="qb-head builder-anchor" data-builder-field="board" tabindex="-1">')
        ->and($html)->toContain('<div class="builder-anchor" data-builder-field="grade" role="group" aria-labelledby="jeopardyGradeLabel">')
        ->and($html)->toContain('<div class="builder-anchor" data-builder-field="visibility" role="group" aria-labelledby="jeopardyVisibilityLabel">')
        ->and($html)->toMatch('/<input id="jeopardyTitle"[^>]*\sdata-builder-control\s/')
        ->and($html)->toMatch('/<textarea id="jeopardyDescription"[^>]*\sdata-builder-control\s/')
        ->and($html)->toMatch('/<select id="jeopardySubjectSelect"[^>]*\sdata-builder-control\s/')
        ->and($html)->toContain('role="group" aria-labelledby="jeopardyLanguageLabel" data-builder-control')
        ->and($html)->toContain('<label for="jeopardyTitle" data-builder-label')
        ->and($html)->toContain('<label for="jeopardySubjectSelect" data-builder-label')
        ->and($html)->toContain('<div id="jeopardyGradeLabel" data-builder-label')
        ->and($html)->toContain('<h2 class="qb-title" data-builder-label>')
        ->and($html)->toContain('<textarea id="qbQuestionText" rows="4" maxlength="2000"')
        ->and($html)->toContain('<input type="text" id="qbImageCaption" maxlength="255"')
        ->and($html)->toContain('<textarea id="qbAnswerText" rows="3" maxlength="2000"');

    foreach (['title', 'description', 'grade', 'cover', 'language', 'subject', 'visibility', 'board'] as $field) {
        $anchor = Str::before(Str::after($html, 'data-builder-field="'.$field.'"'), 'data-builder-field="');
        $errorId = 'jeopardy'.ucfirst($field).'Error';

        expect(substr_count($html, 'id="'.$errorId.'"'))->toBe(1, $errorId.' must be the id of exactly one error text')
            ->and(str_contains($anchor, '<p id="'.$errorId.'" data-builder-error'))->toBeTrue($errorId.' must sit inside the '.$field.' anchor');
    }
});

it('gives every jeopardy field anchor the error tint and header clearance, tints one label in each, and keeps each error text hidden and empty until the builder fills it', function (): void {
    $html = $this->actingAs(User::factory()->create())->get('/uz/games/create?game=jeopardy')->assertOk()->getContent();
    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);

    foreach (['title', 'description', 'grade', 'cover', 'language', 'subject', 'visibility', 'board'] as $field) {
        $anchors = $xpath->query('//*[@data-builder-field="'.$field.'"]');
        expect($anchors->length)->toBe(1, 'one '.$field.' anchor');

        $anchor = $anchors->item(0);
        $errorText = $xpath->query('//p[@id="jeopardy'.ucfirst($field).'Error"]')->item(0);

        expect(preg_split('/\s+/', trim((string) $anchor->getAttribute('class'))))->toContain('builder-anchor')
            ->and($xpath->query('.//*[@data-builder-label]', $anchor)->length)->toBe(1, 'one tinted label in the '.$field.' anchor')
            ->and($errorText?->hasAttribute('hidden'))->toBeTrue('the '.$field.' error text is hidden until filled')
            ->and(trim((string) $errorText?->textContent))->toBe('');
    }
});

it('hands the jeopardy builder every validation message and the content-language codes in the page locale', function (Closure $url): void {
    $owner = User::factory()->create();
    $html = $this->actingAs($owner)->get($url($owner))->assertOk()->getContent();
    $boot = Str::betweenFirst($html, 'window.QUIZ_BOARD_BOOT = ', '</script>');
    $labels = [
        'title_required' => "Savol to'plam nomini kiriting.",
        'title_min' => "Savol to'plam nomi kamida 3 belgidan iborat bo'lsin.",
        'title_max' => "Savol to'plam nomi 150 belgidan oshmasin.",
        'description_max' => 'Tavsif 300 belgidan oshmasin.',
        'grade_required' => "Savol to'plami uchun sinfni tanlang.",
        'language_required' => "Savol to'plami uchun tilni tanlang.",
        'subject_required' => "Savol to'plami uchun fanni tanlang.",
        'subject_grade' => 'Tanlangan fan shu sinfga tegishli emas.',
        'category_max' => __('jeopardy.validation.category_max', ['max' => 120]),
        'complete_board' => "Jeopardy doskasidagi barcha kataklarni to'ldiring.",
        'prompt_max' => __('jeopardy.validation.prompt_max', ['max' => 2000]),
        'caption_max' => __('jeopardy.validation.caption_max', ['max' => 255]),
        'answer_max' => __('jeopardy.validation.answer_max', ['max' => 2000]),
        'no_changes' => __('games.builder.no_changes'),
    ];

    expect(__('games.builder.no_changes'))->toBe("Saqlash uchun o'zgarish yo'q.")
        ->and(__('jeopardy.validation.category_max', ['max' => 120]))->toBe('Kategoriya nomi 120 belgidan oshmasin.');

    foreach ($labels as $key => $message) {
        expect($boot)->toContain(Str::between(Js::from([$key => $message])->toHtml(), "JSON.parse('{", "}')"));
    }

    expect($boot)->toContain(Str::between(Js::from(['languageCodes' => ContentLanguages::codes()])->toHtml(), "JSON.parse('{", "}')"));
})->with([
    'create' => [fn (User $owner): string => '/uz/games/create?game=jeopardy'],
    'edit' => [fn (User $owner): string => '/uz/games/'.GameSetFactory::create($owner, 'jeopardy')->uuid.'/edit'],
]);

it('words the new jeopardy save messages in every locale', function (string $locale, array $expected): void {
    foreach ($expected as $key => $message) {
        expect(__($key, ['max' => 9], $locale))->toBe($message);
    }
})->with([
    'uz' => ['uz', ['games.builder.no_changes' => "Saqlash uchun o'zgarish yo'q.", 'jeopardy.validation.category_max' => 'Kategoriya nomi 9 belgidan oshmasin.', 'jeopardy.validation.prompt_max' => 'Savol matni 9 belgidan oshmasin.', 'jeopardy.validation.caption_max' => 'Rasm izohi 9 belgidan oshmasin.', 'jeopardy.validation.answer_max' => 'Javob 9 belgidan oshmasin.']],
    'ru' => ['ru', ['games.builder.no_changes' => 'Нет изменений для сохранения.', 'jeopardy.validation.category_max' => 'Название категории не должно превышать 9 символов.', 'jeopardy.validation.prompt_max' => 'Текст вопроса не должен превышать 9 символов.', 'jeopardy.validation.caption_max' => 'Подпись к изображению не должна превышать 9 символов.', 'jeopardy.validation.answer_max' => 'Ответ не должен превышать 9 символов.']],
    'de' => ['de', ['games.builder.no_changes' => 'Keine Änderungen zum Speichern.', 'jeopardy.validation.category_max' => 'Der Kategoriename darf höchstens 9 Zeichen lang sein.', 'jeopardy.validation.prompt_max' => 'Der Fragetext darf höchstens 9 Zeichen lang sein.', 'jeopardy.validation.caption_max' => 'Die Bildunterschrift darf höchstens 9 Zeichen lang sein.', 'jeopardy.validation.answer_max' => 'Die Antwort darf höchstens 9 Zeichen lang sein.']],
    'es' => ['es', ['games.builder.no_changes' => 'No hay cambios para guardar.', 'jeopardy.validation.category_max' => 'El nombre de la categoría no puede superar 9 caracteres.', 'jeopardy.validation.prompt_max' => 'El texto de la pregunta no puede superar 9 caracteres.', 'jeopardy.validation.caption_max' => 'El pie de imagen no puede superar 9 caracteres.', 'jeopardy.validation.answer_max' => 'La respuesta no puede superar 9 caracteres.']],
    'en' => ['en', ['games.builder.no_changes' => 'No changes to save.', 'jeopardy.validation.category_max' => 'A category name may not be longer than 9 characters.', 'jeopardy.validation.prompt_max' => 'The question text may not be longer than 9 characters.', 'jeopardy.validation.caption_max' => 'The image caption may not be longer than 9 characters.', 'jeopardy.validation.answer_max' => 'The answer may not be longer than 9 characters.']],
]);

it('keeps the es jeopardy copy in the formal register and the Ingrese form of the games messages', function (string $key, array $replace, string $expected): void {
    expect(__($key, $replace, 'es'))->toBe($expected);
})->with([
    'hub_description' => ['jeopardy.hub_description', [], 'Cree tableros Jeopardy multilingües con preguntas de texto e imagen, guárdelos y póngalos en marcha al instante en clase.'],
    'settings_subtitle' => ['jeopardy.settings_subtitle', [], 'Defina título, idioma, curso, asignatura, portada y toda la cuadrícula antes de publicar.'],
    'board_preview_subtitle' => ['jeopardy.board_preview_subtitle', [], 'Revise categorías, puntos y estado de preguntas antes de iniciar.'],
    'overview_subtitle' => ['jeopardy.overview_subtitle', [], 'Revise los metadatos, categorías y estructura de filas antes de jugar.'],
    'board_empty_text' => ['jeopardy.board_empty_text', [], 'Cree un tablero o cambie los filtros para ver conjuntos compatibles.'],
    'placeholders.title' => ['jeopardy.placeholders.title', [], 'Ingrese un título para el tablero Jeopardy'],
    'placeholders.description' => ['jeopardy.placeholders.description', [], 'Agregue una descripción breve para estudiantes o docentes'],
    'builder.board_subtitle' => ['jeopardy.builder.board_subtitle', [], 'Haga clic en cualquier casilla para agregar pregunta, respuesta o imagen.'],
    'builder.question_placeholder' => ['jeopardy.builder.question_placeholder', [], 'Ingrese la pregunta...'],
    'builder.answer_placeholder' => ['jeopardy.builder.answer_placeholder', [], 'Ingrese la respuesta correcta...'],
    'builder.category_placeholder' => ['jeopardy.builder.category_placeholder', [], 'Ingrese el nombre de la categoría...'],
    'labels.select_subject' => ['jeopardy.builder.labels.select_subject', [], 'Seleccione la asignatura'],
    'labels.select_grade_first' => ['jeopardy.builder.labels.select_grade_first', [], 'Seleccione primero un curso'],
    'labels.play_disabled' => ['jeopardy.builder.labels.play_disabled', [], 'Complete todas las casillas antes de iniciar el juego.'],
    'labels.category_required' => ['jeopardy.builder.labels.category_required', [], 'Ingrese un nombre de categoría.'],
    'labels.max_categories_reached' => ['jeopardy.builder.labels.max_categories_reached', ['count' => 5], 'Puede agregar hasta 5 categorías.'],
    'labels.image_required' => ['jeopardy.builder.labels.image_required', [], 'Suba una imagen.'],
    'labels.question_required' => ['jeopardy.builder.labels.question_required', [], 'Ingrese el texto de la pregunta.'],
    'labels.answer_required' => ['jeopardy.builder.labels.answer_required', [], 'Ingrese la respuesta correcta.'],
    'labels.board_ready' => ['jeopardy.builder.labels.board_ready', [], 'Todas las casillas están listas. Ya puede iniciar el juego.'],
    'labels.board_ready_sub' => ['jeopardy.builder.labels.board_ready_sub', [], 'Guarde el conjunto cuando esté listo.'],
    'labels.board_incomplete' => ['jeopardy.builder.labels.board_incomplete', [], 'Complete todas las casillas antes de guardar.'],
    'labels.board_missing' => ['jeopardy.builder.labels.board_missing', ['count' => 4], 'Agregue 4 preguntas más para completar el tablero.'],
    'labels.max_rows_reached' => ['jeopardy.builder.labels.max_rows_reached', ['count' => 6], 'Puede agregar hasta 6 filas.'],
    'labels.rename_category_hint' => ['jeopardy.builder.labels.rename_category_hint', [], 'Actualice el nombre una vez y aplíquelo a todas las casillas.'],
    'labels.math_required' => ['jeopardy.builder.labels.math_required', [], 'Ingrese una fórmula.'],
    'play.confirm_message' => ['jeopardy.play.confirm_message', [], '¿Desea continuar?'],
    'validation.complete_board' => ['jeopardy.validation.complete_board', [], 'Complete todas las casillas del tablero Jeopardy.'],
    'validation.prompt_required' => ['jeopardy.validation.prompt_required', [], 'Ingrese el texto de la pregunta.'],
    'validation.image_required' => ['jeopardy.validation.image_required', [], 'Suba una imagen para las preguntas con imagen.'],
]);

it('leaves no informal imperative or other text-entry verb in the es jeopardy copy', function (): void {
    $strings = Arr::flatten((array) trans('jeopardy', [], 'es'));

    expect($strings)->not->toBeEmpty();

    foreach ($strings as $string) {
        expect((string) $string)->not->toMatch('/\b(Escribe|Escriba|Introduzca|Sube|Agrega|Completa|Guarda|Revisa|Crea|Define|Haz|Selecciona|Actualiza|aplícalo|guardalos|ponlos|puedes|Puedes|Quieres|tu|tus|ti)\b/u');
    }
});
