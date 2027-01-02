<?php

use App\Http\Requests\Games\OnlineQuizUpdateSubjectRequest;
use App\Http\Requests\Games\UpdateGameContentSetRequest;
use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\MediaAsset;
use App\Models\User;
use App\Models\UserAuditLog;
use App\Services\Games\GameBuilderDraftService;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetEdit;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    Storage::fake('public');
    $this->owner = User::factory()->create();
});

const STALE_EDITOR_GAMES = [
    'content set' => [GameContentService::GAME_TUG_OF_WAR],
    'odd one out' => [GameContentService::GAME_ODD_ONE_OUT],
    'true or false' => [GameContentService::GAME_TRUE_FALSE],
    'match pairs' => [GameContentService::GAME_MATCH_PAIRS],
    'grouping' => [GameContentService::GAME_GROUPING],
    'jeopardy' => [GameContentService::GAME_JEOPARDY],
    'tickets' => [GameContentService::GAME_TICKETS],
];

const STALE_EDITOR_PICTURES = [
    'question' => [GameContentService::GAME_TUG_OF_WAR, 'questions.0.', 'existing_media', 'temp_image', 'remove_image'],
    'statement' => [GameContentService::GAME_TRUE_FALSE, 'questions.0.', 'existing_media', 'temp_image', 'remove_image'],
    'option' => [GameContentService::GAME_ODD_ONE_OUT, 'questions.0.options.1.', 'existing_media', 'temp_image', 'remove_image'],
    'left of a pair' => [GameContentService::GAME_MATCH_PAIRS, 'questions.0.', 'left_existing_media', 'left_temp_image', 'left_remove_image'],
    'right of a pair' => [GameContentService::GAME_MATCH_PAIRS, 'questions.0.', 'right_existing_media', 'right_temp_image', 'right_remove_image'],
    'background of a group' => [GameContentService::GAME_GROUPING, 'groups.0.', 'existing_background', 'temp_background', 'remove_background'],
    'element of a group' => [GameContentService::GAME_GROUPING, 'questions.0.', 'existing_media', 'temp_image', 'remove_image'],
    'jeopardy' => [GameContentService::GAME_JEOPARDY, 'questions.0.', 'existing_media', 'temp_image', 'remove_image'],
    'ticket' => [GameContentService::GAME_TICKETS, 'questions.0.', 'existing_media', 'temp_image', 'remove_image'],
];

function staleEditorUrl(ContentSet $set, string $suffix = ''): string
{
    return '/uz/games/'.$set->uuid.$suffix;
}

function staleEditorPage(ContentSet $set, string $query = ''): string
{
    return test()->get(staleEditorUrl($set, '/edit').$query)->assertOk()->getContent();
}

function staleEditorField(string $html, string $name = 'revision'): string
{
    expect(preg_match('/<input type="hidden"[^>]* name="'.$name.'" value="([^"]*)"[^>]* autocomplete="off">/', $html, $match))->toBe(1);

    return $match[1];
}

function staleEditorForm(string $html): string
{
    expect(preg_match('/<form\b(?:"[^"]*"|[^">])*\bdata-consent-yield\b(?:"[^"]*"|[^">])*>/', $html, $match))->toBe(1);

    return $match[0];
}

function staleEditorJson(string $literal): mixed
{
    return json_decode(json_decode('"'.$literal.'"', false, 512, JSON_THROW_ON_ERROR), true, 512, JSON_THROW_ON_ERROR);
}

function staleEditorValue(string $html, string $key): mixed
{
    expect(preg_match('/^\s*'.$key.': (?:JSON\.parse\(\'(.*)\'\)|\'(.*)\'|(\w+)),$/m', $html, $match))->toBe(1);

    return match (true) {
        isset($match[3]) => json_decode($match[3]),
        isset($match[2]) => json_decode('"'.$match[2].'"', false, 512, JSON_THROW_ON_ERROR),
        default => staleEditorJson($match[1]),
    };
}

/**
 * @return array<string, mixed>
 */
function staleEditorState(string $html, string $game): array
{
    if (in_array($game, [GameContentService::GAME_JEOPARDY, GameContentService::GAME_TICKETS], true)) {
        $found = preg_match($game === GameContentService::GAME_JEOPARDY ? '/QUIZ_BOARD_BOOT = JSON\.parse\(\'(.*)\'\);/' : '/ticketsBuilder\(JSON\.parse\(\'(.*?)\'\)/', $html, $match);
        expect($found)->toBe(1);
        $boot = staleEditorJson($match[1]);

        return [
            'questions' => $boot['questions'],
            'cover' => (string) $boot[$game === GameContentService::GAME_JEOPARDY ? 'coverMediaId' : 'coverMediaUuid'],
            'existing_cover' => preg_match('/name="existing_cover_media_uuid" value="([^"]*)"/', $html, $cover) === 1 ? $cover[1] : '',
        ];
    }

    if ($game === GameContentService::GAME_GROUPING) {
        $initial = staleEditorValue($html, 'initial');

        return [
            'groups' => $initial['groups'],
            'questions' => $initial['elements'],
            'cover' => $initial['metadata']['cover_media_uuid'],
            'existing_cover' => $initial['metadata']['existing_cover_media_uuid'],
        ];
    }

    $temporary = staleEditorValue($html, 'coverIsTemporary');

    return [
        'questions' => staleEditorValue($html, $game === GameContentService::GAME_MATCH_PAIRS ? 'pairs' : 'questions'),
        'cover' => $temporary ? staleEditorValue($html, 'coverMediaId') : '',
        'existing_cover' => staleEditorValue($html, 'existingCoverMediaId'),
    ];
}

/**
 * @param  array<string, mixed>  $values
 * @return array<string, mixed>
 */
function staleEditorTab(ContentSet $set, string $html, array $values = []): array
{
    $game = (string) data_get($set->config, 'game_key');
    $state = staleEditorState($html, $game);
    $rows = fn (array $rows): array => array_map(fn (array $row): array => ['id' => $row['persistedId'] ?? $row['id'], ...Arr::except($row, ['image_url', 'image_thumb_url', 'image_srcset', 'background_url', 'background_srcset'])], $rows);

    return [
        ...GameSetFactory::payload($game, ['visibility' => 'public']),
        ...(isset($state['groups']) ? ['groups' => $rows($state['groups'])] : []),
        'questions' => $rows($state['questions']),
        'cover_media_uuid' => $state['cover'],
        'existing_cover_media_uuid' => $state['cover'] === '' ? $state['existing_cover'] : '',
        'revision' => staleEditorField($html),
        'draft_revision' => staleEditorField($html, 'draft_revision'),
        ...$values,
    ];
}

/**
 * @return array<int, mixed>
 */
function staleEditorStored(ContentSet $set): array
{
    return [
        ContentSet::query()->findOrFail($set->getKey())->getAttributes(),
        $set->items()->orderBy('id')->get()->map->getAttributes()->all(),
        ContentItemOption::query()->whereIn('item_id', $set->items()->select('id'))->orderBy('id')->get()->map->getAttributes()->all(),
    ];
}

function staleEditorMedia(User $owner, string $kind): MediaAsset
{
    $path = 'games/'.Str::random(12).'.webp';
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

/**
 * @return array{0: ContentSet, 1: string}
 */
function staleEditorPictured(User $owner, string $game, string $row, string $existing, string $temp): array
{
    $set = GameSetFactory::create($owner, $game, ['visibility' => 'public']);
    $tab = staleEditorTab($set, staleEditorPage($set), [
        'cover_media_uuid' => staleEditorMedia($owner, GameContentService::TEMP_COVER_IMAGE_KIND)->uuid,
    ]);
    data_set($tab, $row.$temp.'_uuid', staleEditorMedia($owner, GameContentService::TEMP_QUESTION_IMAGE_KIND)->uuid);

    match ($game) {
        GameContentService::GAME_MATCH_PAIRS => data_set($tab, $row.Str::before($temp, '_').'_type', 'image'),
        GameContentService::GAME_JEOPARDY => data_set($tab, $row.'content_type', 'image'),
        GameContentService::GAME_GROUPING => str_starts_with($row, 'questions') ? data_set($tab, $row.'type', 'image') : null,
        default => null,
    };

    test()->put(staleEditorUrl($set), $tab)->assertSessionHasNoErrors();

    return [$set->fresh(), $row.$existing.'_uuid'];
}

function staleEditorShown(array $tab, string $row, string $existing, string $temp, string $remove): string
{
    if (data_get($tab, $row.$temp.'_uuid')) {
        return (string) data_get($tab, $row.$temp.'_uuid');
    }

    return data_get($tab, $row.$remove) ? '' : (string) data_get($tab, $row.$existing.'_uuid');
}

it('refuses a save of a set changed after its editor was opened and keeps what was typed', function (string $game, Closure $change): void {
    $set = GameSetFactory::create($this->owner, $game, ['visibility' => 'public']);
    $opened = staleEditorPage($set);
    $typed = staleEditorTab($set, $opened, ['title' => 'Birinchi oynada yozilgan nom']);
    expect(staleEditorField($opened))->toMatch('/^[a-f0-9]{64}$/')
        ->and(staleEditorField($opened, 'draft_revision'))->toBe($typed['revision']);

    expect($change($this, $set)->assertSessionHasNoErrors()->getStatusCode())->toBeLessThan(400);
    $stored = staleEditorStored($set);
    $this->putJson('/uz/games/drafts?issued='.(int) floor(microtime(true) * 1000), ['game_key' => $game, 'content_set_uuid' => $set->uuid, 'payload' => ['v' => 2, 'form' => ['title' => 'Qoralama', 'game_key' => $game], 'questions' => [], 'revision' => $typed['revision']]])->assertOk();
    $draft = fn (): ?array => app(GameBuilderDraftService::class)->load($this->owner, $game, $set)?->payload;
    $audits = UserAuditLog::query()->count();

    $this->from(staleEditorUrl($set, '/edit'))
        ->put(staleEditorUrl($set), $typed)
        ->assertRedirect(staleEditorUrl($set, '/edit'))
        ->assertSessionHasErrors(['revision' => __('games.changed.set')]);

    expect(staleEditorStored($set))->toBe($stored)
        ->and($draft())->toMatchArray(['revision' => $typed['revision']])
        ->and(UserAuditLog::query()->count())->toBe($audits);

    $html = staleEditorPage($set);
    $notice = Str::betweenFirst($html, 'data-builder-summary', '</a>');
    $save = __(match ($game) {
        GameContentService::GAME_GROUPING => 'grouping.builder.update',
        GameContentService::GAME_TICKETS => 'tickets.builder.update_submit',
        default => 'games.update_set',
    });

    expect($html)->not->toContain(e(__('games.builder.server_errors_title')))
        ->and($html)->toContain('Birinchi oynada yozilgan nom')
        ->and(staleEditorField($html))->toBe(GameSetEdit::revision($set))
        ->and(staleEditorField($html, 'draft_revision'))->toBe($typed['revision'])
        ->and($notice)->toContain('role="alert"')
        ->and($notice)->toContain(staleEditorUrl($set, '/edit').'?saved=1" target="_blank"');

    foreach ([__('games.changed.set'), __('games.changed.kept'), __('games.changed.replace', ['button' => $save]), __('games.changed.open')] as $line) {
        expect($notice)->toContain(e($line));
    }

    $page = staleEditorTab($set, $html, ['title' => 'Birinchi oynada yozilgan nom']);
    $this->put(staleEditorUrl($set), $page)->assertSessionHasNoErrors();

    expect($set->fresh()->only(['title', 'visibility']))->toBe(['title' => 'Birinchi oynada yozilgan nom', 'visibility' => 'public'])
        ->and($set->items()->count())->toBe(count($typed['questions']) + count($typed['groups'] ?? []))
        ->and($draft())->toBeNull();
})->with(STALE_EDITOR_GAMES)->with([
    'made private' => [fn ($test, ContentSet $set) => $test->patchJson(staleEditorUrl($set, '/visibility'), ['visibility' => 'private'])],
    'renamed' => [fn ($test, ContentSet $set) => $test->patchJson(staleEditorUrl($set, '/meta'), ['title' => 'Boshqa nom', 'description' => $set->description])],
    'saved in another tab' => [fn ($test, ContentSet $set) => $test->put(staleEditorUrl($set), staleEditorTab($set, staleEditorPage($set), ['language' => 'ru']))],
]);

it('saves from a fresh page and leaves its fingerprint alone when nothing was changed', function (string $game): void {
    $set = GameSetFactory::create($this->owner, $game, ['visibility' => 'public']);
    $tab = staleEditorTab($set, staleEditorPage($set));

    $this->put(staleEditorUrl($set), $tab)->assertSessionHasNoErrors()->assertSessionHas('status', __('games.messages.updated'));

    expect(staleEditorField(staleEditorPage($set)))->toBe($tab['revision'])
        ->and(GameSetEdit::revision($set))->toBe($tab['revision']);
})->with(STALE_EDITOR_GAMES);

it('refuses a save without a usable fingerprint', function (array $sent): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR, ['visibility' => 'public']);
    $stored = staleEditorStored($set);
    $tab = [...Arr::except(staleEditorTab($set, staleEditorPage($set), ['title' => 'Yangi nom']), ['revision', 'draft_revision']), ...$sent];

    $this->putJson(staleEditorUrl($set), $tab)->assertUnprocessable()->assertJsonValidationErrorFor('revision');
    $this->put(staleEditorUrl($set), $tab)->assertSessionHasErrors('revision');

    expect(staleEditorStored($set))->toBe($stored)
        ->and(staleEditorField(staleEditorPage($set)))->toBe(GameSetEdit::revision($set));
})->with([
    'absent' => [[]],
    'null' => [['revision' => null]],
    'empty' => [['revision' => '']],
    'another' => [['revision' => str_repeat('a', 64)]],
    'a list' => [['revision' => ['x', ['y']]]],
    'true' => [['revision' => true]],
]);

it('refuses a direct service call that names no fingerprint', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);

    expect(fn () => app(GameContentService::class)->update($this->owner, $set, GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR)))
        ->toThrow(Illuminate\Validation\ValidationException::class);
});

it('keeps the fingerprint the page was opened with after another refusal', function (string $game): void {
    $set = GameSetFactory::create($this->owner, $game, ['visibility' => 'public']);
    $typed = staleEditorTab($set, staleEditorPage($set), ['title' => '']);

    $this->put(staleEditorUrl($set), $typed)->assertSessionHasErrors('title')->assertSessionDoesntHaveErrors('revision');
    app(GameContentService::class)->changeVisibility($set->fresh(), 'private');
    $html = staleEditorPage($set);

    expect($html)->toContain(e(__('games.builder.server_errors_title')))
        ->and($html)->not->toContain(e(__('games.changed.set')))
        ->and(staleEditorField($html))->toBe($typed['revision'])
        ->and(staleEditorField($html, 'draft_revision'))->toBe($typed['revision'])
        ->and($html)->toContain('data-returned="'.$typed['revision'].'"')
        ->and(staleEditorPage($set))->not->toContain('data-returned');

    $this->put(staleEditorUrl($set), staleEditorTab($set, $html))->assertSessionHasErrors('revision');
    expect($set->fresh()->visibility)->toBe('private');
})->with(STALE_EDITOR_GAMES);

it('keeps the old fingerprint for the draft through a refusal and a mistake after it', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR, ['visibility' => 'public']);
    $typed = staleEditorTab($set, staleEditorPage($set));
    app(GameContentService::class)->changeVisibility($set->fresh(), 'private');
    $this->put(staleEditorUrl($set), $typed)->assertSessionHasErrors('revision');

    $this->put(staleEditorUrl($set), staleEditorTab($set, staleEditorPage($set), ['title' => '']))->assertSessionHasErrors('title');
    $html = staleEditorPage($set);

    expect(staleEditorField($html))->toBe(GameSetEdit::revision($set))
        ->and(staleEditorField($html, 'draft_revision'))->toBe($typed['revision'])
        ->and($html)->toContain('data-returned="'.$typed['revision'].'"');
});

it('keeps a draft of an unknown version unknown through a refusal and a mistake after it', function (?string $unknown): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR, ['visibility' => 'public']);
    $typed = staleEditorTab($set, staleEditorPage($set), ['revision' => $unknown, 'draft_revision' => $unknown]);
    $this->put(staleEditorUrl($set), $typed)->assertSessionHasErrors('revision');
    $html = staleEditorPage($set);
    expect(staleEditorField($html, 'draft_revision'))->toBe('');

    $this->put(staleEditorUrl($set), ['draft_revision' => $unknown, 'title' => ''] + staleEditorTab($set, $html))->assertSessionHasErrors('title');
    $html = staleEditorPage($set);

    expect(staleEditorField($html))->toBe(GameSetEdit::revision($set))
        ->and(staleEditorField($html, 'draft_revision'))->toBe('');
})->with(['empty' => [''], 'null' => [null]]);

it('says in plain words that the set changed meanwhile', function (string $locale, string $sentence): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR, ['visibility' => 'public']);
    $typed = staleEditorTab($set, staleEditorPage($set));
    app(GameContentService::class)->changeVisibility($set->fresh(), 'private');
    $url = '/'.$locale.'/games/'.$set->uuid;

    $this->put($url, $typed)->assertSessionHasErrors(['revision' => $sentence]);
    $this->get($url.'/edit')->assertOk()->assertSee($sentence);
})->with([
    ['uz', "Savol to'plamining saqlangan nusxasi siz tahrirlashni boshlaganingizdan keyin o'zgargan bo'lishi mumkin."],
    ['ru', 'Сохранённый набор вопросов мог измениться после того, как вы начали редактирование.'],
]);

it('keeps the browser from refilling an editor with what was typed before', function (string $game): void {
    $set = GameSetFactory::create($this->owner, $game);

    expect(staleEditorForm(staleEditorPage($set)))->toContain(' autocomplete="off"');
})->with(STALE_EDITOR_GAMES);

it('opens the saved version with no draft over it', function (string $game): void {
    $set = GameSetFactory::create($this->owner, $game);
    $restores = fn (string $html): bool => match ($game) {
        GameContentService::GAME_JEOPARDY => str_contains($html, '\u0022restoreDraft\u0022:true'),
        default => staleEditorValue($html, 'restoreDraft'),
    };

    expect($restores(staleEditorPage($set)))->toBeTrue()
        ->and($restores(staleEditorPage($set, '?saved=1')))->toBeFalse()
        ->and(staleEditorField(staleEditorPage($set, '?saved=1')))->toBe(GameSetEdit::revision($set));
})->with(Arr::except(STALE_EDITOR_GAMES, 'tickets'));

it('leaves the create pages without a fingerprint', function (string $page): void {
    $html = $this->actingAs($this->owner)->get($page)->assertOk()->getContent();

    expect($html)->toContain('name="title"')
        ->and($html)->not->toContain('name="revision"')
        ->and($html)->not->toContain('revision: ')
        ->and(staleEditorForm($html))->not->toContain('autocomplete');
})->with([
    '/uz/games/create?game_key=tug_of_war',
    '/uz/games/create?game_key=match_pairs',
    '/uz/games/create?game_key=grouping',
    '/uz/games/create?game_key=jeopardy',
    '/uz/games/create?game_key=tickets',
]);

it('leaves no row and no file of the cover a refused save brought', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TICKETS);
    $uploaded = [];
    MediaAsset::created(function (MediaAsset $asset) use (&$uploaded): void {
        $uploaded[] = [$asset->disk, $asset->path, Storage::disk($asset->disk)->exists($asset->path)];
    });

    $this->put(staleEditorUrl($set), GameSetFactory::payload(GameContentService::GAME_TICKETS, ['cover_image' => UploadedFile::fake()->image('cover.png', 640, 480)]))
        ->assertSessionHasErrors('revision');

    expect($uploaded)->toHaveCount(1)
        ->and($uploaded[0][2])->toBeTrue()
        ->and(Storage::disk($uploaded[0][0])->exists($uploaded[0][1]))->toBeFalse()
        ->and(MediaAsset::withTrashed()->count())->toBe(0);
});

it('says so when a refused save took the chosen cover with it', function (string $game, Closure $sent, bool $lost): void {
    $set = GameSetFactory::create($this->owner, $game, ['visibility' => 'public']);
    $typed = staleEditorTab($set, staleEditorPage($set), $sent($this->owner));
    app(GameContentService::class)->changeVisibility($set->fresh(), 'private');

    $this->put(staleEditorUrl($set), $typed)->assertSessionHasErrors('revision');
    expect(session('errors')->get('cover_image'))->toBe($lost ? [__('games.changed.picture')] : []);

    $html = staleEditorPage($set);
    $notice = Str::betweenFirst($html, 'data-builder-summary', '</a>');

    expect(str_contains($notice, e(__('games.changed.picture'))))->toBe($lost)
        ->and(staleEditorTab($set, $html)['cover_media_uuid'] ?? '')->toBe($typed['cover_media_uuid'] ?? '');
})->with([
    'tickets' => [GameContentService::GAME_TICKETS],
    'jeopardy' => [GameContentService::GAME_JEOPARDY],
])->with([
    'sent with the form' => [fn (): array => ['cover_image' => UploadedFile::fake()->image('cover.png', 640, 480)], true],
    'sent ahead' => [fn (User $owner): array => ['cover_media_uuid' => staleEditorMedia($owner, GameContentService::TEMP_COVER_IMAGE_KIND)->uuid], false],
    'sent both ways' => [fn (User $owner): array => ['cover_media_uuid' => staleEditorMedia($owner, GameContentService::TEMP_COVER_IMAGE_KIND)->uuid, 'cover_image' => UploadedFile::fake()->image('cover.png', 640, 480)], false],
    'not chosen' => [fn (): array => [], false],
]);

it('says so when the rules refuse the save for a lost picture and the chosen cover goes too', function (Closure $cover, ?string $note): void {
    [$set, $field] = staleEditorPictured($this->owner, GameContentService::GAME_JEOPARDY, 'questions.0.', 'existing_media', 'temp_image');
    $opened = staleEditorTab($set, staleEditorPage($set));
    $other = $opened;
    data_set($other, 'questions.0.temp_image_uuid', staleEditorMedia($this->owner, GameContentService::TEMP_QUESTION_IMAGE_KIND)->uuid);
    $this->put(staleEditorUrl($set), $other)->assertSessionHasNoErrors();
    expect(MediaAsset::withTrashed()->where('uuid', data_get($opened, $field))->exists())->toBeFalse();

    $this->put(staleEditorUrl($set), [...$opened, 'cover_image' => $cover()])->assertSessionHasErrors('revision');
    $errors = session('errors');
    $said = $errors->first('cover_image');

    expect(array_diff($errors->keys(), ['revision', 'cover_image']))->not->toBeEmpty()
        ->and($said === __('games.changed.picture'))->toBe($note === 'lost')
        ->and($said !== '')->toBe($note !== null);

    $notice = Str::betweenFirst(staleEditorPage($set), 'data-builder-summary', '</a>');

    expect($notice)->toContain(e(__('games.changed.set')))
        ->and(substr_count($notice, '<p class="mt-1">'))->toBe($note === null ? 2 : 3)
        ->and(str_contains($notice, '<p class="mt-1">'.e($said).'</p>'))->toBe($note !== null);
})->with([
    'a good cover' => [fn () => UploadedFile::fake()->image('cover.png', 640, 480), 'lost'],
    'a file the rules refuse' => [fn () => UploadedFile::fake()->create('cover.pdf', 10, 'application/pdf'), 'its own reason'],
    'no cover' => [fn () => null, null],
]);

it('gets a page out whose picture another save took away', function (string $game, string $row, string $existing, string $temp, string $remove, string $change, bool $mistake): void {
    [$set, $field] = staleEditorPictured($this->owner, $game, $row, $existing, $temp);
    $opened = staleEditorTab($set, staleEditorPage($set));
    $other = $opened;
    $gone = [data_get($opened, $field), $opened['existing_cover_media_uuid']];
    expect(array_filter($gone))->toHaveCount(2);

    if ($change === 'replaced') {
        data_set($other, $row.$temp.'_uuid', staleEditorMedia($this->owner, GameContentService::TEMP_QUESTION_IMAGE_KIND)->uuid);
        $other['cover_media_uuid'] = staleEditorMedia($this->owner, GameContentService::TEMP_COVER_IMAGE_KIND)->uuid;
        $other['existing_cover_media_uuid'] = '';
    } else {
        data_set($other, $row.$remove, 1);
        data_set($other, $row.(str_starts_with($row, 'groups') || $game === GameContentService::GAME_GROUPING ? 'type' : 'content_type'), 'text');
        data_set($other, $row.Str::before($temp, '_').'_type', 'text');
        data_set($other, $row.Str::before($temp, '_').'_text', 'Rasm o‘rniga matn');
        $game === GameContentService::GAME_ODD_ONE_OUT ?: data_set($other, $row.'text', 'Rasm o‘rniga matn');
        $game === GameContentService::GAME_JEOPARDY ? data_set($other, $row.'prompt', 'Rasm o‘rniga matn') : null;
        $other['remove_cover_image'] = 1;
    }

    $this->put(staleEditorUrl($set), $other)->assertSessionHasNoErrors();
    expect(MediaAsset::withTrashed()->whereIn('uuid', $gone)->count())->toBe(0);
    $stored = staleEditorStored($set);
    $now = staleEditorTab($set, staleEditorPage($set));

    $refused = false;

    if ($mistake) {
        $this->put(staleEditorUrl($set), [...$opened, 'title' => ''])->assertSessionHasErrors('title');
        expect(implode(' ', array_keys(session('errors')->getMessages())))->not->toContain('existing_');
        $refused = session('errors')->has('revision');
        $html = staleEditorPage($set);
        $opened = staleEditorTab($set, $html);
    }

    if (! $refused) {
        $this->put(staleEditorUrl($set), $opened)->assertSessionHasErrors('revision');
        $html = staleEditorPage($set);
    }

    expect(staleEditorStored($set))->toBe($stored);

    $page = staleEditorTab($set, $html);
    $picture = staleEditorShown($page, $row, $existing, $temp, $remove);

    expect($html)->toContain(e(__('games.changed.set')))
        ->and($html)->not->toContain($gone[0])
        ->and($html)->not->toContain($gone[1])
        ->and($picture)->toBe((string) data_get($now, $field))
        ->and($page['existing_cover_media_uuid'])->toBe($now['existing_cover_media_uuid'])
        ->and($picture !== '')->toBe($change === 'replaced');

    if ($change === 'removed') {
        return;
    }

    $this->put(staleEditorUrl($set), $page)->assertSessionHasNoErrors();
    $saved = staleEditorTab($set, staleEditorPage($set));

    expect(data_get($saved, $field))->toBe($picture)
        ->and($saved['existing_cover_media_uuid'])->toBe($now['existing_cover_media_uuid'])
        ->and(MediaAsset::query()->whereIn('uuid', [$picture, $saved['existing_cover_media_uuid']])->count())->toBe(2);
})->with(STALE_EDITOR_PICTURES)->with(['replaced', 'removed'])->with(['complete' => false, 'without a title' => true]);

it('answers with the notice, and lets the page out, when a grouping picture left the set but lives on in another', function (string $row, string $existing, string $temp, string $remove): void {
    [$set, $field] = staleEditorPictured($this->owner, GameContentService::GAME_GROUPING, $row, $existing, $temp);
    $opened = staleEditorTab($set, staleEditorPage($set));
    $picture = data_get($opened, $field);
    $other = GameSetFactory::create($this->owner, GameContentService::GAME_GROUPING);
    $other->items()->firstOrFail()->forceFill(['media_id' => MediaAsset::query()->where('uuid', $picture)->value('id')])->save();

    $elsewhere = $opened;
    data_set($elsewhere, $row.$remove, 1);
    data_set($elsewhere, $row.'type', 'text');
    data_set($elsewhere, $row.'text', 'Rasm o‘rniga matn');
    $this->put(staleEditorUrl($set), $elsewhere)->assertSessionHasNoErrors();
    expect(MediaAsset::query()->where('uuid', $picture)->exists())->toBeTrue();

    $current = staleEditorField(staleEditorPage($set));
    $this->put(staleEditorUrl($set), [...$opened, 'revision' => $current])->assertSessionHasErrors('questions')->assertSessionDoesntHaveErrors('revision');
    staleEditorPage($set);

    $this->put(staleEditorUrl($set), $opened)->assertSessionHasErrors('revision');
    $html = staleEditorPage($set);

    expect($html)->toContain(e(__('games.changed.set')))->not->toContain($picture);

    $page = staleEditorTab($set, $html);
    data_set($page, $row.'type', 'text');
    data_set($page, $row.'text', 'Eski oynadagi matn');
    $this->put(staleEditorUrl($set), $page)->assertSessionHasNoErrors();
})->with([
    'group' => ['groups.0.', 'existing_background', 'temp_background', 'remove_background'],
    'element' => ['questions.0.', 'existing_media', 'temp_image', 'remove_image'],
]);

it('lets a page out whose pictured row another save deleted while the picture lives on in another set', function (string $row, string $existing, string $temp): void {
    [$set, $field] = staleEditorPictured($this->owner, GameContentService::GAME_GROUPING, $row, $existing, $temp);
    $opened = staleEditorTab($set, staleEditorPage($set));
    $picture = data_get($opened, $field);
    $asset = MediaAsset::query()->where('uuid', $picture)->firstOrFail();
    GameSetFactory::create($this->owner, GameContentService::GAME_GROUPING)->items()->firstOrFail()->forceFill(['media_id' => $asset->getKey()])->save();

    $elsewhere = $opened;
    data_set($elsewhere, $row.'id', null);
    data_set($elsewhere, $field, null);
    data_set($elsewhere, $row.'type', 'text');
    data_set($elsewhere, $row.'text', 'Rasm o‘rniga matn');
    $this->put(staleEditorUrl($set), $elsewhere)->assertSessionHasNoErrors();
    expect($asset->fresh())->not->toBeNull();

    $this->put(staleEditorUrl($set), $opened)->assertSessionHasErrors('revision');
    $html = staleEditorPage($set);
    expect($html)->not->toContain($picture);

    $page = staleEditorTab($set, $html);
    data_set($page, $row.'type', 'text');
    data_set($page, $row.'text', 'Eski oynadagi matn');
    $this->put(staleEditorUrl($set), $page)->assertSessionHasNoErrors();
})->with([
    'group' => ['groups.0.', 'existing_background', 'temp_background'],
    'element' => ['questions.0.', 'existing_media', 'temp_image'],
]);

it('keeps a picture and a cover chosen in the old tab', function (string $game, string $row, string $existing, string $temp): void {
    [$set, $field] = staleEditorPictured($this->owner, $game, $row, $existing, $temp);
    $tab = staleEditorTab($set, staleEditorPage($set));
    app(GameContentService::class)->changeVisibility($set->fresh(), 'private');
    $picture = staleEditorMedia($this->owner, GameContentService::TEMP_QUESTION_IMAGE_KIND)->uuid;
    $cover = staleEditorMedia($this->owner, GameContentService::TEMP_COVER_IMAGE_KIND)->uuid;
    data_set($tab, $row.$temp.'_uuid', $picture);

    $this->put(staleEditorUrl($set), [...$tab, 'cover_media_uuid' => $cover, 'existing_cover_media_uuid' => ''])->assertSessionHasErrors('revision');
    $page = staleEditorTab($set, staleEditorPage($set));

    expect(data_get($page, $row.$temp.'_uuid'))->toBe($picture)
        ->and($page['cover_media_uuid'])->toBe($cover);

    $this->put(staleEditorUrl($set), $page)->assertSessionHasNoErrors();
    $saved = staleEditorTab($set, staleEditorPage($set));

    expect(data_get($saved, $field))->toBe($picture)
        ->and($saved['existing_cover_media_uuid'])->toBe($cover);
})->with(STALE_EDITOR_PICTURES);

it('still refuses a new picture that is gone and a picture of another person', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $gone = (string) Str::uuid();
    $tab = staleEditorTab($set, staleEditorPage($set), ['cover_media_uuid' => $gone]);
    data_set($tab, 'questions.0.temp_image_uuid', $gone);

    $this->put(staleEditorUrl($set), $tab)->assertSessionHasErrors(['cover_media_uuid', 'questions.0.temp_image_uuid']);

    $foreign = staleEditorMedia(User::factory()->create(), GameContentService::QUESTION_IMAGE_KIND);
    $tab = staleEditorTab($set, staleEditorPage($set), ['cover_media_uuid' => '']);
    data_set($tab, 'questions.0.temp_image_uuid', '');
    data_set($tab, 'questions.0.existing_media_uuid', $foreign->uuid);
    $this->put(staleEditorUrl($set), $tab);

    expect($set->items()->whereNotNull('media_id')->count())->toBe(0)
        ->and($foreign->fresh())->not->toBeNull();
});

it('looks no picture up for more rows than the rules allow', function (string $class): void {
    $request = $class::create('/uz/games/x', 'PUT', ['questions' => array_map(fn (int $id): array => ['existing_media_id' => $id], range(1, 20000))]);
    $request->setContainer(app())->setUserResolver(fn (): User => $this->owner)->setRouteResolver(fn () => null);
    $queries = [];
    DB::listen(function ($query) use (&$queries): void {
        str_contains($query->sql, 'media_assets') ? $queries[] = $query->sql : null;
    });
    $started = hrtime(true);

    (fn () => $this->prepareForValidation())->call($request);

    expect($queries)->toBe([])
        ->and((hrtime(true) - $started) / 1e9)->toBeLessThan(5.0);
})->with([
    'game set' => [UpdateGameContentSetRequest::class],
    'online quiz' => [OnlineQuizUpdateSubjectRequest::class],
]);

it('looks each list of pictures up once, in one query', function (): void {
    $request = UpdateGameContentSetRequest::create('/uz/games/x', 'PUT', ['questions' => array_map(fn (int $id): array => ['existing_media_id' => $id, 'options' => [['existing_media_id' => 1000 + $id]]], range(1, 100))]);
    $request->setContainer(app())->setUserResolver(fn (): User => $this->owner)->setRouteResolver(fn () => null);
    $queries = 0;
    DB::listen(function ($query) use (&$queries): void {
        $queries += (int) str_contains($query->sql, 'media_assets');
    });

    (fn () => $this->prepareForValidation())->call($request);

    expect($queries)->toBe(1)
        ->and(array_filter(array_column($request->input('questions'), 'existing_media_id')))->toBe([])
        ->and(data_get($request->input('questions'), '99.options.0.existing_media_id'))->toBeNull();
});

it('sees every value the editors write', function (string $game, Closure $change): void {
    $set = GameSetFactory::create($this->owner, $game);
    $before = GameSetEdit::revision($set);

    $change($set->fresh(), $this->owner);

    expect(GameSetEdit::revision($set))->not->toBe($before);
})->with([
    'title' => ['tug_of_war', fn (ContentSet $set) => $set->update(['title' => 'Boshqa nom'])],
    'description' => ['tug_of_war', fn (ContentSet $set) => $set->update(['description' => 'Boshqa tavsif'])],
    'language' => ['tug_of_war', fn (ContentSet $set) => $set->update(['language' => 'ru'])],
    'visibility' => ['tug_of_war', fn (ContentSet $set) => $set->forceFill(['visibility' => 'public'])->save()],
    'cover' => ['tug_of_war', fn (ContentSet $set, User $owner) => $set->forceFill(['cover_media_id' => staleEditorMedia($owner, GameContentService::COVER_IMAGE_KIND)->getKey()])->save()],
    'grades' => ['tug_of_war', fn (ContentSet $set) => staleEditorConfig($set, ['grade_ids' => EducationGrade::query()->orderByDesc('id')->limit(2)->pluck('id')->all()])],
    'other grade' => ['tug_of_war', fn (ContentSet $set) => $set->forceFill(['grade_id' => null, 'config' => [...(array) $set->config, 'grade_ids' => [], 'grade_other' => $set->title]])->save()],
    'subject' => ['tug_of_war', fn (ContentSet $set) => staleEditorConfig($set, ['subject_fallback' => ''])],
    'rows' => ['jeopardy', fn (ContentSet $set) => staleEditorConfig($set, ['board_rows' => 5])],
    'points' => ['jeopardy', fn (ContentSet $set) => staleEditorConfig($set, ['point_step' => 50])],
    'categories' => ['jeopardy', fn (ContentSet $set) => staleEditorConfig($set, ['categories' => ['Tarix', 'Matematika', 'Geografiya', 'Biologiya']])],
    'background' => ['grouping', fn (ContentSet $set) => staleEditorConfig($set, ['ground' => 'ocean'])],
    'question' => ['tug_of_war', fn (ContentSet $set) => $set->items()->first()->update(['prompt' => 'Boshqa savol'])],
    'type' => ['tug_of_war', fn (ContentSet $set) => $set->items()->first()->forceFill(['type' => 'true_false'])->save()],
    'picture' => ['tug_of_war', fn (ContentSet $set, User $owner) => $set->items()->first()->forceFill(['media_id' => staleEditorMedia($owner, GameContentService::QUESTION_IMAGE_KIND)->getKey()])->save()],
    'order' => ['tug_of_war', fn (ContentSet $set) => $set->items()->first()->forceFill(['sort_order' => 99])->save()],
    'deleted question' => ['tug_of_war', fn (ContentSet $set) => $set->items()->first()->delete()],
    'option' => ['tug_of_war', fn (ContentSet $set) => $set->items()->first()->options()->first()->update(['text' => 'Boshqa javob'])],
    'right option' => ['tug_of_war', fn (ContentSet $set) => $set->items()->first()->options()->first()->forceFill(['is_correct' => false])->save()],
    'order of options' => ['tug_of_war', fn (ContentSet $set) => $set->items()->first()->options()->first()->forceFill(['sort_order' => 99])->save()],
    'picture of an option' => ['odd_one_out', fn (ContentSet $set, User $owner) => $set->items()->first()->options()->first()->forceFill(['media_id' => staleEditorMedia($owner, GameContentService::QUESTION_IMAGE_KIND)->getKey()])->save()],
    'true or false' => ['true_false', fn (ContentSet $set) => staleEditorAnswer($set, 'correct', fn (bool $correct): bool => ! $correct)],
    'left of a pair' => ['match_pairs', fn (ContentSet $set) => staleEditorAnswer($set, 'left.value', fn (): string => 'Boshqa')],
    'right of a pair' => ['match_pairs', fn (ContentSet $set) => staleEditorAnswer($set, 'right.value', fn (): string => 'Boshqa')],
    'name of a group' => ['grouping', fn (ContentSet $set) => $set->items()->first()->update(['prompt' => 'Boshqa guruh'])],
    'colour of a group' => ['grouping', fn (ContentSet $set) => staleEditorAnswer($set, 'color', fn (): string => 'rose')],
    'drawing of a group' => ['grouping', fn (ContentSet $set) => staleEditorAnswer($set, 'picture', fn (): string => 'forest')],
    'group of an element' => ['grouping', fn (ContentSet $set) => staleEditorAnswer($set, 'group_key', fn (): string => 'wild', GameContentService::ITEM_GROUPING_ELEMENT)],
    'category of a question' => ['jeopardy', fn (ContentSet $set) => staleEditorAnswer($set, 'category', fn (): string => 'Kimyo')],
    'points of a question' => ['jeopardy', fn (ContentSet $set) => staleEditorAnswer($set, 'points', fn (): int => 900)],
    'caption' => ['jeopardy', fn (ContentSet $set) => staleEditorAnswer($set, 'caption', fn (): string => 'Izoh')],
    'answer of a question' => ['jeopardy', fn (ContentSet $set) => staleEditorAnswer($set, 'answer', fn (): string => 'Boshqa')],
    'ticket' => ['tickets', fn (ContentSet $set) => staleEditorAnswer($set, 'ticket', fn (): int => 2)],
    'answer of a ticket' => ['tickets', fn (ContentSet $set) => staleEditorAnswer($set, 'answer', fn (): string => 'Boshqa')],
]);

/**
 * @param  array<string, mixed>  $values
 */
function staleEditorConfig(ContentSet $set, array $values): void
{
    $set->forceFill(['config' => [...(array) $set->config, ...$values]])->save();
}

function staleEditorAnswer(ContentSet $set, string $key, Closure $value, ?string $type = null): void
{
    $item = $set->items()->when($type, fn ($items) => $items->where('type', $type))->firstOrFail();
    $payload = (array) $item->answer_payload;
    data_set($payload, $key, $value(data_get($payload, $key)));
    $item->forceFill(['answer_payload' => $payload])->save();
}

it('does not see what the editors do not write', function (string $game, Closure $change): void {
    $set = GameSetFactory::create($this->owner, $game);
    $before = GameSetEdit::revision($set);

    $change($set->fresh());

    expect(GameSetEdit::revision($set))->toBe($before);
})->with([
    'plays and time' => ['tug_of_war', fn (ContentSet $set) => $set->forceFill(['plays_count' => 41, 'updated_at' => now()->addDay()])->save()],
    'marks of the importer' => ['tug_of_war', fn (ContentSet $set) => staleEditorConfig($set, ['official_key' => 'uz-1', 'question_max' => 3])],
    'order of config keys' => ['jeopardy', fn (ContentSet $set) => $set->forceFill(['config' => array_reverse((array) $set->config, true)])->save()],
    'numbers kept as text' => ['jeopardy', fn (ContentSet $set) => staleEditorConfig($set, ['board_rows' => '3', 'point_step' => '100'])],
    'order of answer keys' => ['match_pairs', fn (ContentSet $set) => $set->items->each(fn (ContentItem $item) => $item->forceFill(['answer_payload' => array_map(fn ($side) => is_array($side) ? array_reverse($side, true) : $side, array_reverse((array) $item->answer_payload, true))])->save())],
    'points kept as text' => ['jeopardy', fn (ContentSet $set) => staleEditorAnswer($set, 'points', fn (int $points): string => (string) $points)],
    'nothing and empty' => ['grouping', fn (ContentSet $set) => staleEditorAnswer($set, 'picture', fn (): string => '')],
    'numbering of the order' => ['tug_of_war', fn (ContentSet $set) => $set->items->each(fn (ContentItem $item) => $item->forceFill(['sort_order' => $item->sort_order * 2 + 5])->save())],
]);

it('reads the same fingerprint from any loading of equal order numbers', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_TUG_OF_WAR);
    $set->items()->update(['sort_order' => 0]);
    ContentItemOption::query()->update(['sort_order' => 0]);
    $stored = $set->fresh();
    $games = app(GameContentService::class);

    expect($games->revision($stored, $stored->items()->with('options')->reorder('id', 'desc')->get()))
        ->toBe($games->revision($stored, $stored->items()->with(['options' => fn ($options) => $options->reorder('id', 'desc')])->reorder('id')->get()));
});

it('hands a renamed category the fingerprint of what it wrote, and only to a page that was current', function (): void {
    $set = GameSetFactory::create($this->owner, GameContentService::GAME_JEOPARDY);
    $tab = staleEditorTab($set, staleEditorPage($set));
    $rename = fn (string $old, string $new, ?string $revision) => $this->patchJson('/uz/games/jeopardy/'.$set->uuid.'/category', ['old_name' => $old, 'new_name' => $new, 'revision' => $revision])->assertOk()->json('data.revision');

    $renamed = $rename('Tarix', 'Jahon tarixi', $tab['revision']);

    expect($renamed)->toBe(GameSetEdit::revision($set))
        ->and($renamed)->not->toBe($tab['revision'])
        ->and($rename('Jahon tarixi', 'Tarix fani', $tab['revision']))->toBeNull()
        ->and($rename('Tarix fani', 'Tarix', null))->toBeNull();

    $this->put(staleEditorUrl($set), [...$tab, 'revision' => $renamed])->assertSessionHasErrors('revision');
});
