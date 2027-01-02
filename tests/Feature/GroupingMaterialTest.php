<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Support\GameBackground;
use App\Support\GroupPicture;
use App\Support\MediaAsset;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Js;
use Tests\Support\GameSetFactory;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Cache::flush();
    Storage::fake('local');
    $this->owner = User::factory()->create();
});

function materialGroups(array $first = [], array $second = []): array
{
    return [
        ['key' => 'wild', 'name' => 'Yovvoyi', 'color' => 'amber', ...$first],
        ['key' => 'home', 'name' => 'Uy', 'color' => 'emerald', ...$second],
    ];
}

function materialPayload(array $overrides = []): array
{
    return GameSetFactory::payload(GameContentService::GAME_GROUPING, [
        'groups' => materialGroups(),
        'questions' => array_map(static fn (int $i): array => [
            'group_key' => $i % 2 ? 'wild' : 'home', 'type' => 'text', 'text' => 'Karta '.$i,
        ], range(1, 10)),
        ...$overrides,
    ]);
}

function materialSet(User $owner, array $overrides = []): ContentSet
{
    return GameSetFactory::create($owner, GameContentService::GAME_GROUPING, materialPayload($overrides));
}

function materialUpload(User $user, string $name = 'rasm.png'): string
{
    return (string) test()->actingAs($user)->post('/uz/games/questions/image/upload', [
        'image' => UploadedFile::fake()->image($name, 800, 600),
    ])->assertOk()->json('data.media_uuid');
}

function firstGroup(ContentSet $set): ContentItem
{
    return $set->items()->where('type', GameContentService::ITEM_GROUPING_GROUP)->orderBy('sort_order')->firstOrFail();
}

function savedGroups(ContentSet $set, array $first): array
{
    $ids = $set->items()->where('type', GameContentService::ITEM_GROUPING_GROUP)->orderBy('sort_order')->pluck('id');

    return materialGroups(['id' => $ids[0], ...$first], ['id' => $ids[1]]);
}

function builderSeed(string $value): string
{
    return substr(Js::from($value)->toHtml(), 1, -1);
}

it('stores the chosen picture and feeds it to the play page and to the editor', function (): void {
    $set = materialSet($this->owner, ['groups' => materialGroups(['picture' => 'savanna'])]);
    $service = app(GameContentService::class);
    $play = $service->groupingData($set, 'uz')['groups'];
    $editor = $service->groupingEditorData($set, 'uz')['groups'];

    expect(firstGroup($set)->answer_payload)->toBe(['key' => 'wild', 'color' => 'amber', 'picture' => 'savanna'])
        ->and($play[0]['background_url'])->toBe(GroupPicture::url('savanna'))
        ->and($play[0]['background_srcset'])->toBe(GroupPicture::srcset('savanna'))
        ->and($play[0])->not->toHaveKey('picture')
        ->and($play[1]['background_url'])->toBe('')
        ->and($editor[0]['picture'])->toBe('savanna')
        ->and($editor[1]['picture'])->toBe('');
});

it('changes the picture, keeps it when the field is absent and removes it when the field is empty', function (): void {
    $set = materialSet($this->owner, ['groups' => materialGroups(['picture' => 'savanna'])]);
    $save = fn (array $first) => $this->actingAs($this->owner)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, materialPayload(['groups' => savedGroups($set, $first)])))
        ->assertRedirect()->assertSessionHasNoErrors();

    $save(['picture' => 'jungle']);
    expect(firstGroup($set)->answer_payload['picture'])->toBe('jungle');

    $save([]);
    expect(firstGroup($set)->answer_payload['picture'])->toBe('jungle');

    $save(['picture' => '']);
    expect(firstGroup($set)->answer_payload)->toBe(['key' => 'wild', 'color' => 'amber']);
});

it('refuses a picture that is not in the list', function (mixed $picture): void {
    $this->actingAs($this->owner)
        ->post('/uz/games', materialPayload(['groups' => materialGroups(['picture' => $picture])]))
        ->assertSessionHasErrors('groups.0.picture');

    expect(ContentSet::query()->count())->toBe(0);
})->with([
    'unknown' => 'volcano',
    'ground without a picture' => 'classroom',
    'path' => '../../../.env',
    'markup' => '"><script>alert(1)</script>',
    'array' => [['savanna']],
]);

it('shows no picture and no error for a stored key that left the list', function (): void {
    $set = materialSet($this->owner);
    $group = firstGroup($set);
    $group->forceFill(['answer_payload' => [...$group->answer_payload, 'picture' => 'volcano']])->save();

    expect(app(GameContentService::class)->groupingEditorData($set->fresh(), 'uz')['groups'][0])
        ->toMatchArray(['background_url' => '', 'background_srcset' => '', 'picture' => '']);

    $this->actingAs($this->owner)->get('/uz/games/grouping/'.$set->uuid)->assertOk()->assertDontSee('volcano');
    $this->actingAs($this->owner)->get('/uz/games/'.$set->uuid.'/edit')->assertOk()->assertDontSee('volcano');
});

it('keeps the upload and stores no key when a request carries both', function (): void {
    $upload = materialUpload($this->owner);
    $set = materialSet($this->owner, ['groups' => materialGroups(['picture' => 'savanna', 'temp_background_uuid' => $upload])]);
    $group = firstGroup($set);

    expect($group->media?->uuid)->toBe($upload)
        ->and($group->answer_payload)->toBe(['key' => 'wild', 'color' => 'amber'])
        ->and(app(GameContentService::class)->groupingEditorData($set, 'uz')['groups'][0]['picture'])->toBe('');
});

it('replaces an upload by our picture and our picture by an upload', function (): void {
    $set = materialSet($this->owner, ['groups' => materialGroups(['temp_background_uuid' => $upload = materialUpload($this->owner)])]);

    $this->actingAs($this->owner)->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, materialPayload(['groups' => savedGroups($set, [
        'existing_background_uuid' => $upload, 'remove_background' => 1, 'picture' => 'winter',
    ])])))->assertSessionHasNoErrors();

    expect(firstGroup($set)->media_asset_id)->toBeNull()
        ->and(firstGroup($set)->answer_payload['picture'])->toBe('winter');

    $second = materialUpload($this->owner, 'ikkinchi.png');
    $this->actingAs($this->owner)->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, materialPayload(['groups' => savedGroups($set, [
        'temp_background_uuid' => $second,
    ])])))->assertSessionHasNoErrors();

    expect(firstGroup($set)->media?->uuid)->toBe($second)
        ->and(firstGroup($set)->answer_payload)->toBe(['key' => 'wild', 'color' => 'amber']);
});

it('refuses the upload of somebody else even beside a picture of ours', function (): void {
    $foreign = materialUpload(User::factory()->create());

    $this->actingAs($this->owner)
        ->post('/uz/games', materialPayload(['groups' => materialGroups(['picture' => 'savanna', 'temp_background_uuid' => $foreign])]))
        ->assertSessionHasErrors();

    expect(ContentSet::query()->count())->toBe(0);
});

it('brings the picture and the ground back after a failed save on both builder pages', function (): void {
    $set = materialSet($this->owner, ['ground' => 'ocean', 'groups' => materialGroups(['picture' => 'savanna'])]);
    $create = '/uz/games/create?game=grouping';
    $edit = '/uz/games/'.$set->uuid.'/edit';

    $this->actingAs($this->owner)->from($create)->followingRedirects()
        ->post('/uz/games', materialPayload(['title' => '', 'ground' => 'tea', 'groups' => materialGroups(['picture' => 'jungle'])]))
        ->assertSee(builderSeed('"picture":"jungle"'), false)
        ->assertSee(builderSeed('"ground":"tea"'), false);

    $this->actingAs($this->owner)->from($edit)->followingRedirects()
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, materialPayload(['title' => '', 'ground' => '', 'groups' => savedGroups($set, ['picture' => ''])])))
        ->assertSee(builderSeed('"ground":""'), false)
        ->assertDontSee(builderSeed('"picture":"savanna"'), false);

    $this->actingAs($this->owner)->from($edit)->followingRedirects()
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, materialPayload(['title' => '', 'groups' => savedGroups($set, [])])))
        ->assertSee(builderSeed('"ground":"ocean"'), false)
        ->assertSee(builderSeed('"picture":"savanna"'), false);
});

it('gives the flags of a replayed form back as true and false', function (): void {
    $set = materialSet($this->owner, ['groups' => materialGroups(['temp_background_uuid' => $upload = materialUpload($this->owner)])]);

    foreach (['0' => 'false', '1' => 'true'] as $sent => $read) {
        $this->actingAs($this->owner)->from('/uz/games/'.$set->uuid.'/edit')->followingRedirects()
            ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, materialPayload([
                'title' => '',
                'remove_cover_image' => (string) $sent,
                'groups' => savedGroups($set, ['existing_background_uuid' => $upload, 'remove_background' => (string) $sent]),
            ])))
            ->assertSee(builderSeed('"remove_background":'.$read), false)
            ->assertSee(builderSeed('"remove_cover_image":'.$read), false)
            ->assertDontSee(builderSeed('"remove_background":"'.$sent.'"'), false);
    }
});

it('stores the ground, keeps it when absent and removes it when empty', function (): void {
    $set = materialSet($this->owner, ['ground' => 'ocean']);
    $before = $set->config;
    $save = fn (array $fields) => $this->actingAs($this->owner)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, materialPayload($fields)))
        ->assertRedirect()->assertSessionHasNoErrors();

    expect($before['ground'])->toBe('ocean');

    $save([]);
    expect($set->fresh()->config['ground'])->toBe('ocean');

    $save(['ground' => 'tea']);
    expect($set->fresh()->config['ground'])->toBe('tea');

    $save(['ground' => '']);
    expect($set->fresh()->config)->not->toHaveKey('ground')
        ->toHaveKeys(array_keys(array_diff_key($before, ['ground' => true])));
});

it('refuses an unknown ground and ignores the field in another game', function (): void {
    $this->actingAs($this->owner)
        ->post('/uz/games', materialPayload(['ground' => 'url(https://evil.example)']))
        ->assertSessionHasErrors('ground');

    $posted = GameSetFactory::create($this->owner, GameContentService::GAME_MATCH_PAIRS, ['ground' => 'ocean']);
    $served = app(GameContentService::class)->create(
        $this->owner,
        GameSetFactory::payload(GameContentService::GAME_MATCH_PAIRS, ['ground' => 'ocean']),
    );

    expect($posted->config)->not->toHaveKey('ground')
        ->and($served->config)->not->toHaveKey('ground');
});

it('gives the ground of the set to the play page and nothing once it is gone or unknown', function (): void {
    $set = materialSet($this->owner, ['ground' => 'ocean']);
    $play = fn (): string => $this->actingAs($this->owner)->get('/uz/games/grouping/'.$set->uuid)->assertOk()->getContent();

    expect($play())->toContain('config.set = {"id":"'.$set->uuid.'","ground":"ocean"}');

    foreach ([['ground' => 'sunrise'], ['ground' => ['ocean']], []] as $value) {
        $set->forceFill(['config' => [...array_diff_key($set->config, ['ground' => true]), ...$value]])->save();

        expect($play())->not->toContain('config.set = ')->not->toContain('sunrise');
    }
});

it('leaves the background of every other game as it was, byte for byte', function (string $scope): void {
    app()->setLocale('uz');
    $data = ['cspNonce' => 'harness', 'scope' => $scope];
    $plain = view('partials.game-background', $data)->render();
    $source = file_get_contents(resource_path('views/partials/game-background.blade.php'));
    $before = preg_replace('/^@if \(\$bgSet\)\n.*?^@endif\n/ms', '', $source, 1, $removed);

    expect($removed)->toBe(1)
        ->and(view('partials.game-background', [...$data, 'ground' => null])->render())->toBe($plain)
        ->and(Illuminate\Support\Facades\Blade::render($before, $data))->toBe($plain)
        ->and(view('partials.game-background', [...$data, 'ground' => ['id' => 'x', 'ground' => 'tea']])->render())->not->toBe($plain);
})->with(['page', 'surface']);

it('escapes the title and the group names in the builder', function (): void {
    $nasty = '"><img src=x onerror=alert(1)>';
    $set = materialSet($this->owner, ['title' => $nasty, 'groups' => materialGroups(['name' => $nasty, 'picture' => 'savanna'])]);

    $this->actingAs($this->owner)->get('/uz/games/'.$set->uuid.'/edit')->assertOk()->assertDontSee('<img src=x', false);
    $this->actingAs($this->owner)->get('/uz/games/grouping/'.$set->uuid)->assertOk()->assertDontSee('<img src=x', false);
});

it('names every picture in the five languages', function (): void {
    $grounds = array_diff(GameBackground::ids(), ['classroom', 'plain']);
    $listed = array_keys(array_filter(GroupPicture::options(), static fn (array $option): bool => $option['tab'] === GroupPicture::GROUNDS_TAB));

    expect($listed)->toBe(array_values($grounds))
        ->and(GroupPicture::ids())->toHaveCount(36);

    foreach (['uz', 'ru', 'en', 'de', 'es'] as $locale) {
        app()->setLocale($locale);

        foreach (GroupPicture::options() as $id => $option) {
            expect(GroupPicture::name($id))->not->toContain('.')
                ->and(__('grouping.pictures.tabs.'.$option['tab']))->not->toContain('grouping.pictures');
        }
    }
});

it('ships every picture in three widths within its size', function (): void {
    foreach (GroupPicture::ids() as $id) {
        foreach ([600 => 32, 900 => 60, 1200 => 90] as $width => $limit) {
            $path = GroupPicture::path($id, $width);
            $file = public_path('assets/'.$path);

            expect(is_file($file))->toBeTrue($path)
                ->and(filesize($file))->toBeLessThanOrEqual($limit * 1024, $path)
                ->and(array_slice((array) getimagesize($file), 0, 2))->toBe([$width, intdiv($width * 3, 4)], $path)
                ->and(MediaAsset::resolve($path))->not->toBe($path);
        }
    }
});

function savedCards(ContentSet $set): array
{
    return $set->items()->where('type', GameContentService::ITEM_GROUPING_ELEMENT)->orderBy('sort_order')->get()
        ->map(static fn (ContentItem $item): array => [
            'id' => $item->getKey(),
            'group_key' => $item->answer_payload['group_key'],
            'type' => $item->answer_payload['content_type'],
            'text' => $item->answer_payload['content_type'] === 'text' ? $item->prompt : $item->answer_payload['caption'],
        ])->all();
}

function savedRows(ContentSet $set): array
{
    return [
        $set->fresh()->getAttributes(),
        $set->items()->orderBy('id')->get()->map->getAttributes()->all(),
        App\Models\MediaAsset::query()->orderBy('id')->get()->map->getAttributes()->all(),
    ];
}

it('refuses one identifier in two rows and leaves the set as it was', function (string $rows, bool $asText, string $attribute): void {
    $set = materialSet($this->owner, [
        'groups' => materialGroups(['temp_background_uuid' => materialUpload($this->owner)]),
        'questions' => [
            ['group_key' => 'wild', 'type' => 'image', 'text' => 'Sher', 'temp_image_uuid' => materialUpload($this->owner, 'sher.png')],
            ['group_key' => 'home', 'type' => 'image', 'text' => 'Mushuk', 'temp_image_uuid' => materialUpload($this->owner, 'mushuk.png')],
            ...array_map(static fn (int $i): array => ['group_key' => $i % 2 ? 'wild' : 'home', 'type' => 'text', 'text' => 'Karta '.$i], range(3, 10)),
        ],
    ]);
    $payload = materialPayload(['groups' => savedGroups($set, []), 'questions' => savedCards($set)]);
    $before = savedRows($set);
    $payload[$rows][1]['id'] = $asText ? (string) $payload[$rows][0]['id'] : $payload[$rows][0]['id'];

    app()->setLocale('uz');

    $message = __('validation.distinct', ['attribute' => __($attribute)]);
    $response = $this->actingAs($this->owner)->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))
        ->assertSessionHasErrors([$rows.'.0.id' => $message, $rows.'.1.id' => $message]);

    expect(savedRows($set))->toBe($before)
        ->and(implode(' ', $response->baseResponse->getSession()->get('errors')->all()))->not->toContain($rows)->not->toContain('.id');

    $this->actingAs($this->owner)->post('/uz/games', $payload)
        ->assertSessionHasErrors([$rows.'.1.id' => $message]);
    expect(ContentSet::query()->count())->toBe(1);
})->with([
    'two groups' => ['groups', false, 'grouping.group'],
    'two groups, a text beside a number' => ['groups', true, 'grouping.group'],
    'two cards' => ['questions', false, 'grouping.element_content'],
    'two cards, a text beside a number' => ['questions', true, 'grouping.element_content'],
]);

it('saves several new groups and cards that carry no identifier', function (array $blank): void {
    config(['games.questions.free_max' => 60]);
    $set = materialSet($this->owner);
    $kept = savedCards($set);

    $this->actingAs($this->owner)->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, materialPayload([
        'groups' => [
            ...savedGroups($set, []),
            ['key' => 'sea', 'name' => 'Dengiz', 'color' => 'blue', ...$blank],
            ['key' => 'sky', 'name' => 'Osmon', 'color' => 'rose', ...$blank],
        ],
        'questions' => [
            ...$kept,
            ...array_map(static fn (string $key): array => ['group_key' => $key, 'type' => 'text', 'text' => 'Yangi '.$key, ...$blank], ['sea', 'sky', 'wild']),
        ],
    ])))->assertRedirect()->assertSessionHasNoErrors();

    $cards = savedCards($set);

    expect($set->items()->where('type', GameContentService::ITEM_GROUPING_GROUP)->count())->toBe(4)
        ->and($cards)->toHaveCount(13)
        ->and(array_slice($cards, 0, 10))->toBe($kept)
        ->and(array_column(array_slice($cards, 10), 'group_key'))->toBe(['sea', 'sky', 'wild']);
})->with([
    'missing' => [[]],
    'null' => [['id' => null]],
    'empty' => [['id' => '']],
]);
