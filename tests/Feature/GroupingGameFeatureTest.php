<?php

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(EducationSeeder::class);
    Cache::flush();
    Storage::fake('local');
});

function groupingPayload(array $overrides = []): array
{
    $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->first();
    $gradeId = $subject?->grades->first()?->getKey() ?? EducationGrade::query()->value('id');

    return array_replace([
        'game_key' => GameContentService::GAME_GROUPING,
        'title' => 'Hayvonlarni guruhlash',
        'description' => 'Hayvonlarni yashash joyiga ko‘ra ajrating.',
        'language' => 'uz',
        'grade_id' => $gradeId,
        'grade_ids' => [$gradeId],
        'subject_id' => (string) ($subject?->getKey() ?? 'other'),
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'groups' => [
            ['key' => 'domestic', 'name' => 'Uy hayvonlari', 'color' => 'emerald'],
            ['key' => 'wild', 'name' => 'Yovvoyi hayvonlar', 'color' => 'amber'],
        ],
        'questions' => [
            ['group_key' => 'domestic', 'type' => 'text', 'text' => 'Mushuk'],
            ['group_key' => 'wild', 'type' => 'text', 'text' => 'Sher'],
        ],
    ], $overrides);
}

it('creates and renders a complete grouping set through the standard game flow', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->get('/uz/games/create?game=grouping')
        ->assertOk()
        ->assertSee('groupingBuilder', false);

    $this->actingAs($owner)
        ->post('/uz/games', groupingPayload())
        ->assertRedirect();

    $set = ContentSet::query()->with('items')->firstOrFail();

    expect(data_get($set->config, 'game_key'))->toBe(GameContentService::GAME_GROUPING)
        ->and($set->items_count)->toBe(2)
        ->and($set->items->where('type', GameContentService::ITEM_GROUPING_GROUP))->toHaveCount(2)
        ->and($set->items->where('type', GameContentService::ITEM_GROUPING_ELEMENT))->toHaveCount(2);

    $this->actingAs($owner)
        ->get('/uz/games/grouping?tab=me')
        ->assertOk()
        ->assertSee('Hayvonlarni guruhlash')
        ->assertSee(__('games.play'))
        ->assertSee('Savollar');
    $this->actingAs($owner)
        ->get('/uz/games/grouping')
        ->assertOk()
        ->assertSee('Hayvonlarni guruhlash')
        ->assertSee(__('games.my_sets'));
    $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee('Mushuk')
        ->assertSee('Boshlash')
        // The elements now render as a table; the redundant "Savollar" sub-header was
        // dropped in favour of the header-card counts and the table column headers.
        ->assertSee('Element mazmuni')
        ->assertSee('Uy hayvonlari');
    $this->actingAs($owner)->get('/uz/games/'.$set->uuid.'/edit')->assertOk()->assertSee('Uy hayvonlari');
    $this->actingAs($owner)
        ->get('/uz/games/grouping/'.$set->uuid)
        ->assertOk()
        ->assertSee('groupingGame', false)
        ->assertSee('data-return-selected', false)
        ->assertSee('data-check', false);
});

it('keeps the saved subject selected when the grouping editor renders dynamic options', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)->post('/uz/games', groupingPayload())->assertRedirect();
    $set = ContentSet::query()->firstOrFail();

    $response = $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid.'/edit')
        ->assertOk()
        ->assertSee('name="subject_id"', false);

    expect($response->getContent())
        ->toContain('\u0022subject_id\u0022:'.(string) $set->subject_id)
        ->and(file_get_contents(resource_path('js/grouping-builder.js')))
        ->toContain('this.syncSubjectSelectElement();')
        ->toContain('this.$nextTick(() => {')
        ->toContain('select._x_model.set(value)');
});

it('keeps element assignments server authoritative during play', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)->post('/uz/games', groupingPayload())->assertRedirect();
    $set = ContentSet::query()->with('items')->firstOrFail();
    $element = $set->items->firstWhere('type', GameContentService::ITEM_GROUPING_ELEMENT);

    // The player is the one being graded, so the play payload must not carry the
    // answer key; placements are scored through the endpoint below instead.
    $this->actingAs($owner)
        ->get('/uz/games/grouping/'.$set->uuid)
        ->assertOk()
        ->assertDontSee('group_key', false);

    // The show page and the editor still resolve it for privileged viewers.
    $publicData = app(GameContentService::class)->groupingData($set, 'uz');
    expect(collect($publicData['elements'])->pluck('group_key')->filter())->not->toBeEmpty();

    $this->actingAs($owner)
        ->postJson('/uz/games/grouping/'.$set->uuid.'/check', ['element_id' => $element->getKey(), 'group_key' => 'domestic'])
        ->assertOk()
        ->assertJsonPath('data.correct', true);

    $this->actingAs($owner)
        ->postJson('/uz/games/grouping/'.$set->uuid.'/check', ['element_id' => $element->getKey(), 'group_key' => 'wild'])
        ->assertOk()
        ->assertJsonPath('data.correct', false);
});

it('lets a logged-out guest play and check a public grouping set with no answer key in the payload', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)->post('/uz/games', groupingPayload())->assertRedirect();
    $set = ContentSet::query()->with('items')->firstOrFail();
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();

    $elements = $set->items
        ->where('type', GameContentService::ITEM_GROUPING_ELEMENT)
        ->keyBy('prompt');

    // Guest opens the shared public link: the play screen loads and carries no
    // answer key, so there is nothing to read out of the payload.
    $this->get('/uz/games/grouping/'.$set->uuid)
        ->assertOk()
        ->assertDontSee('group_key', false);

    // Guest completes a full round exactly as the browser posts it, and the
    // server — not the client — decides which placements are correct.
    $this->postJson('/uz/games/grouping/'.$set->uuid.'/check', [
        'placements' => [
            ['element_id' => $elements->get('Mushuk')->getKey(), 'group_key' => 'domestic'],
            ['element_id' => $elements->get('Sher')->getKey(), 'group_key' => 'wild'],
        ],
    ])
        ->assertOk()
        ->assertJsonPath('data.all_correct', true)
        ->assertJsonPath('data.correct_count', 2);
});

it('checks a complete grouping layout in one server authoritative request', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)->post('/uz/games', groupingPayload())->assertRedirect();
    $set = ContentSet::query()->with('items')->firstOrFail();
    $elements = $set->items
        ->where('type', GameContentService::ITEM_GROUPING_ELEMENT)
        ->keyBy('prompt');

    $this->actingAs($owner)
        ->postJson('/uz/games/grouping/'.$set->uuid.'/check', [
            'placements' => [
                ['element_id' => $elements->get('Mushuk')->getKey(), 'group_key' => 'domestic'],
                ['element_id' => $elements->get('Sher')->getKey(), 'group_key' => 'domestic'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.results.0.correct', true)
        ->assertJsonPath('data.results.1.correct', false)
        ->assertJsonPath('data.correct_count', 1)
        ->assertJsonPath('data.incorrect_count', 1)
        ->assertJsonPath('data.all_correct', false);

    $this->actingAs($owner)
        ->postJson('/uz/games/grouping/'.$set->uuid.'/check', [
            'placements' => [
                ['element_id' => $elements->get('Mushuk')->getKey(), 'group_key' => 'domestic'],
                ['element_id' => $elements->get('Sher')->getKey(), 'group_key' => 'wild'],
            ],
        ])
        ->assertOk()
        ->assertJsonPath('data.correct_count', 2)
        ->assertJsonPath('data.incorrect_count', 0)
        ->assertJsonPath('data.all_correct', true);

    $this->actingAs($owner)
        ->postJson('/uz/games/grouping/'.$set->uuid.'/check', [
            'placements' => [
                ['element_id' => $elements->get('Mushuk')->getKey(), 'group_key' => 'domestic'],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('placements');

    $this->actingAs($owner)
        ->postJson('/uz/games/grouping/'.$set->uuid.'/check', [
            'placements' => [
                ['element_id' => $elements->get('Mushuk')->getKey(), 'group_key' => 'unknown'],
                ['element_id' => $elements->get('Sher')->getKey(), 'group_key' => 'wild'],
            ],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('placements');

    expect(file_get_contents(resource_path('js/grouping-game.js')))
        ->toContain('await fetchWithTimeout(this.checkUrl')
        ->toContain('this.results.set(Number(result.element_id), correct)')
        ->toContain("card.addEventListener('pointerdown'")
        ->toContain('document.elementFromPoint(clientX, clientY)')
        ->toContain('requestAnimationFrame(() => this.runDragFrame())')
        ->toContain("ghost.classList.add('gg-drag-ghost')")
        ->toContain("card.classList.toggle('is-correct'")
        ->toContain("card.classList.toggle('is-incorrect'");

    expect(file_get_contents(resource_path('css/components/game-view-controls.css')))
        ->toContain('var(--app-bottom-nav-height, 0px)');

    expect(file_get_contents(resource_path('css/grouping-game.css')))
        ->toContain("@import '../css/components/game-view-controls.css';")
        ->toContain('--gg-consent-clearance: var(--gvc-consent-clearance);')
        ->toContain('touch-action: none;');
});

it('claims only owner uploaded images for grouping backgrounds and elements', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $groupImage = $this->actingAs($owner)->post('/uz/games/questions/image/upload', [
        'image' => UploadedFile::fake()->image('group.png', 800, 500),
    ])->assertOk()->json('data.media_uuid');
    $elementImage = $this->actingAs($owner)->post('/uz/games/questions/image/upload', [
        'image' => UploadedFile::fake()->image('lion.png', 500, 500),
    ])->assertOk()->json('data.media_uuid');
    $foreignImage = $this->actingAs($other)->post('/uz/games/questions/image/upload', [
        'image' => UploadedFile::fake()->image('foreign.png', 500, 500),
    ])->assertOk()->json('data.media_uuid');

    $invalid = groupingPayload();
    $invalid['questions'][0] = [
        'group_key' => 'domestic', 'type' => 'image', 'temp_image_uuid' => $foreignImage,
    ];
    $this->actingAs($owner)->post('/uz/games', $invalid)->assertSessionHasErrors('questions');

    $payload = groupingPayload();
    $payload['groups'][0]['temp_background_uuid'] = $groupImage;
    $payload['questions'][1] = [
        'group_key' => 'wild', 'type' => 'image', 'text' => 'Sher', 'temp_image_uuid' => $elementImage,
    ];
    $this->actingAs($owner)->post('/uz/games', $payload)->assertRedirect();

    $set = ContentSet::query()->with('items.media')->firstOrFail();
    expect($set->items->firstWhere('type', GameContentService::ITEM_GROUPING_GROUP)->media?->kind)
        ->toBe(GameContentService::QUESTION_IMAGE_KIND)
        ->and($set->items->where('type', GameContentService::ITEM_GROUPING_ELEMENT)->last()->media?->kind)
        ->toBe(GameContentService::QUESTION_IMAGE_KIND);
});

it('updates grouping groups and elements and removes deleted items', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner)->post('/uz/games', groupingPayload())->assertRedirect();
    $set = ContentSet::query()->with('items')->firstOrFail();
    $editor = app(GameContentService::class)->groupingEditorData($set, 'uz');

    $payload = groupingPayload([
        'title' => 'Yangilangan guruhlash',
        'groups' => [
            ['id' => $editor['groups'][0]['id'], 'key' => 'domestic', 'name' => 'Uyda yashaydi', 'color' => 'blue'],
            ['id' => $editor['groups'][1]['id'], 'key' => 'wild', 'name' => 'Tabiatda yashaydi', 'color' => 'rose'],
        ],
        'questions' => [
            ['id' => $editor['elements'][0]['id'], 'group_key' => 'domestic', 'type' => 'text', 'text' => 'It'],
            ['group_key' => 'wild', 'type' => 'text', 'text' => 'Yo‘lbars'],
        ],
    ]);

    $this->actingAs($owner)->put('/uz/games/'.$set->uuid, $payload)->assertRedirect();

    $fresh = $set->fresh('items');
    expect($fresh->title)->toBe('Yangilangan guruhlash')
        ->and($fresh->items_count)->toBe(2)
        ->and($fresh->items->where('type', GameContentService::ITEM_GROUPING_GROUP)->pluck('prompt')->all())
        ->toBe(['Uyda yashaydi', 'Tabiatda yashaydi'])
        ->and($fresh->items->where('type', GameContentService::ITEM_GROUPING_ELEMENT)->pluck('prompt')->all())
        ->toBe(['It', 'Yo‘lbars']);
});

it('keeps a stored group picture when the saving form does not know the field', function () {
    $owner = User::factory()->create();
    $this->actingAs($owner)->post('/uz/games', groupingPayload())->assertRedirect();

    $set = ContentSet::query()->firstOrFail();
    $groups = $set->items()->where('type', GameContentService::ITEM_GROUPING_GROUP)->orderBy('sort_order')->get();
    $groups[0]->forceFill(['answer_payload' => [...$groups[0]->answer_payload, 'picture' => 'savanna']])->save();
    $set->forceFill(['config' => [...$set->config, 'ground' => 'ocean']])->save();

    $payload = groupingPayload();
    $payload['groups'] = $groups->map(fn (ContentItem $group): array => [
        'id' => $group->id,
        'key' => $group->answer_payload['key'],
        'name' => 'Yangi '.$group->prompt,
        'color' => $group->answer_payload['color'],
    ])->all();

    $this->actingAs($owner)->put('/uz/games/'.$set->uuid, $payload)->assertRedirect();

    expect($groups[0]->fresh()->answer_payload)->toBe(['key' => 'domestic', 'color' => 'emerald', 'picture' => 'savanna'])
        ->and($groups[0]->fresh()->prompt)->toBe('Yangi Uy hayvonlari')
        ->and($groups[1]->fresh()->answer_payload)->toBe(['key' => 'wild', 'color' => 'amber'])
        ->and($set->fresh()->config['ground'] ?? null)->toBe('ocean');
});

it('enforces private access, ownership, validation, and grouping delete redirect', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $invalid = groupingPayload(['groups' => [['key' => 'one', 'name' => 'One', 'color' => 'blue']]]);

    $this->actingAs($owner)->post('/uz/games', $invalid)->assertSessionHasErrors('groups');
    $this->actingAs($owner)->post('/uz/games', groupingPayload())->assertRedirect();
    $set = ContentSet::query()->firstOrFail();

    $this->actingAs($other)->get('/uz/games/'.$set->uuid)->assertForbidden();
    $this->actingAs($other)->get('/uz/games/'.$set->uuid.'/edit')->assertForbidden();
    $this->actingAs($other)->delete('/uz/games/'.$set->uuid)->assertForbidden();

    $this->actingAs($owner)
        ->delete('/uz/games/'.$set->uuid)
        ->assertRedirect('/uz/games/grouping?tab=me');
    $this->assertSoftDeleted('content_sets', ['id' => $set->getKey()]);
});

it('provides grouping interface copy in every enabled locale', function () {
    foreach (array_keys((array) config('localization.enabled', [])) as $locale) {
        app()->setLocale($locale);

        expect(__('grouping.title'))->not->toBe('grouping.title')
            ->and(__('grouping.builder.add_group'))->not->toBe('grouping.builder.add_group')
            ->and(__('grouping.play_ui.complete_title'))->not->toBe('grouping.play_ui.complete_title')
            ->and(__('grouping.play_ui.check'))->not->toBe('grouping.play_ui.check')
            ->and(__('grouping.validation.complete_submission'))->not->toBe('grouping.validation.complete_submission');
    }
});
