<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\MediaAsset;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
    config()->set('edugames.game_online.token_secret', 'test-online-token-secret');
    config()->set('edugames.game_online.internal_secret', 'test-online-internal-secret');
});

function gamePayload(array $overrides = []): array
{
    $subject = EducationSubject::query()
        ->with('grades:id')
        ->whereHas('grades')
        ->first();
    $gradeId = $subject?->grades->first()?->getKey()
        ?? $subject?->grade_id
        ?? EducationGrade::query()->value('id');
    $subjectId = $subject?->getKey() ?? EducationSubject::query()->value('id');

    return array_replace_recursive([
        'title' => 'Matematika arqon tortish',
        'description' => 'Oddiy test savollari',
        'language' => 'uz',
        'grade_id' => $gradeId,
        'subject_id' => $subjectId,
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        // 10 questions by default so public fixtures satisfy the ≥10 gate.
        // Index 0 (test) and 1 (yes_no) are kept for tests that target them.
        'questions' => array_merge([
            [
                'type' => 'test',
                'prompt' => '2 + 2 nechchi?',
                'correct_option' => 1,
                'options' => [
                    ['text' => '3'],
                    ['text' => '4'],
                    ['text' => '5'],
                    ['text' => '6'],
                ],
            ],
            [
                'type' => 'yes_no',
                'prompt' => 'Yer dumaloqmi?',
                'correct_bool' => true,
            ],
        ], manyGameQuestions(8)),
    ], $overrides);
}

/**
 * A set needs at least GameContentService::PUBLIC_MIN_ITEMS questions before
 * it may be public. Public-set fixtures use this to satisfy that gate.
 *
 * @return array<int, array<string, mixed>>
 */
function manyGameQuestions(int $count = 10): array
{
    return array_map(fn (int $index): array => [
        'type' => 'test',
        'prompt' => 'Savol '.($index + 1),
        'correct_option' => 1,
        'options' => [
            ['text' => 'A'.$index],
            ['text' => 'B'.$index],
            ['text' => 'C'.$index],
            ['text' => 'D'.$index],
        ],
    ], range(0, $count - 1));
}

/**
 * Paid plans do not define the `tug_of_war` feature at all, so the allowance is
 * not limited: the owner may keep more than one set and more than
 * `games.questions.free_max` questions in it.
 */
function grantUnlimitedTugAccess(User $user, string $planCode = 'premium'): Subscription
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();
    $now = now();

    return Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => $now,
        'ends_at' => $now->copy()->addMonths((int) $plan->duration_months)->endOfDay(),
        'current_period_starts_at' => $now,
        'current_period_ends_at' => $now->copy()->addMonth()->endOfDay(),
    ]);
}

it('requires at least one game question', function () {
    $user = User::factory()->create();
    $payload = gamePayload();
    $payload['questions'] = [];

    $this->actingAs($user)
        ->post('/uz/games', $payload)
        ->assertSessionHasErrors('questions');

    expect(ContentSet::query()->count())->toBe(0);
});

it('requires an explicit true false answer before saving a question set', function () {
    $user = User::factory()->create();
    $payload = gamePayload();
    unset($payload['questions'][1]['correct_bool']);

    $this->actingAs($user)
        ->post('/uz/games', $payload)
        ->assertSessionHasErrors('questions.1.correct_bool');
});

it('replaces and deletes temporary game question images immediately', function () {
    $user = User::factory()->create();

    $firstUpload = $this->actingAs($user)
        ->post('/uz/games/questions/image/upload', [
            'image' => UploadedFile::fake()->image('first.png', 640, 640),
        ])
        ->assertOk()
        ->json('data');

    $firstAsset = MediaAsset::query()->where('uuid', (string) $firstUpload['media_uuid'])->firstOrFail();

    Storage::disk('local')->assertExists($firstAsset->path);

    $secondUpload = $this->actingAs($user)
        ->post('/uz/games/questions/image/upload', [
            'image' => UploadedFile::fake()->image('second.png', 640, 640),
            'replace_media_uuid' => (string) $firstAsset->uuid,
        ])
        ->assertOk()
        ->json('data');

    expect(MediaAsset::query()->find($firstAsset->getKey()))->toBeNull();
    Storage::disk('local')->assertMissing($firstAsset->path);

    $secondAsset = MediaAsset::query()->where('uuid', (string) $secondUpload['media_uuid'])->firstOrFail();

    $this->actingAs($user)
        ->delete('/uz/games/temp-media/'.$secondAsset->uuid)
        ->assertOk();

    expect(MediaAsset::query()->find($secondAsset->getKey()))->toBeNull();
    Storage::disk('local')->assertMissing($secondAsset->path);
});

it('renders the games index card details and play action', function () {
    $this->get('/uz/games')
        ->assertOk()
        ->assertSeeInOrder([
            __('games.tug_of_war_hub_title'),
            __('baraban.catalog_title'),
            __('games.colors_title'),
            __('games.memory_title'),
            __('games.flags_title'),
            __('games.online_title'),
        ])
        ->assertSee(__('games.tug_of_war_hub_title'))
        ->assertSee(__('games.tug_of_war_description'))
        ->assertSee(__('baraban.catalog_title'))
        ->assertSee(__('baraban.catalog_description'))
        ->assertSee(__('games.start_game'))
        ->assertSee('/uz/games/tug-of-war', false)
        ->assertSee('/uz/games/baraban', false)
        ->assertSee('images/games/c545d98f-daf5-54c5-9ae5-242f9104753b.webp');
});

it('localizes the games index catalog copy for non-default locales', function () {
    $this->get('/ru/games')
        ->assertOk()
        ->assertSee(__('games.flags_title', [], 'ru'))
        ->assertSee(__('games.online_title', [], 'ru'))
        ->assertDontSee('Online Tug of War');

    $this->get('/de/games')
        ->assertOk()
        ->assertSee(__('games.games_hub_subtitle', [], 'de'))
        ->assertSee(__('games.online_title', [], 'de'))
        ->assertDontSee('Choose a game and start learning.');

    $this->get('/es/games')
        ->assertOk()
        ->assertSee(__('games.games_hub_subtitle', [], 'es'))
        ->assertSee(__('games.online_title', [], 'es'))
        ->assertDontSee('Choose a game and start learning.');
});

it('renders free game pages inside the shared app layout', function () {
    $this->get('/uz/games/colors')
        ->assertOk()
        ->assertSee('window.__FREE_GAME_CONFIG__', false)
        ->assertSee(__('games.colors_title'))
        ->assertSee('images/games/e6c11fe0-ce0c-53c5-a5e9-9d40c253faca.webp');

    $this->get('/uz/games/flags')
        ->assertOk()
        ->assertSee('window.__FREE_GAME_CONFIG__', false)
        ->assertSee(__('games.flags_title'))
        ->assertSee('images/games/feef7752-34fb-5a27-a7e9-bf0adc141454.webp');

    $this->get('/uz/games/memory')
        ->assertOk()
        ->assertSee('window.__FREE_GAME_CONFIG__', false)
        ->assertSee(__('games.memory_title'))
        ->assertSee('images/games/d622881f-09d9-5ce2-ae0d-9b575a7bf957.webp');
});

it('renders the online game pages and issues socket tokens', function () {
    $this->get('/uz/games/online')
        ->assertOk()
        ->assertSee('data-token-url="'.url('/api/game-online/token'), false);

    $this->post('/api/game-online/token')
        ->assertOk()
        ->assertJsonPath('ok', true);

    $this->actingAs(User::factory()->create())
        ->get('/uz/games/online/new')
        ->assertOk()
        ->assertSee('window.__GAME_ONLINE__', false)
        ->assertSee('tokenRefreshUrl', false)
        ->assertSee('api/game-online/token', false);

    $response = $this->post('/api/game-online/token');

    $response->assertOk()
        ->assertJsonPath('ok', true);

    expect((string) $response->json('token'))->toContain('.');
});

it('returns online catalog data for the internal realtime endpoint', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', gamePayload())
        ->assertRedirect();

    $set = ContentSet::query()->firstOrFail();

    $this->get('/api/game-online/catalog?user_id='.$user->getKey(), [
        'X-Game-Online-Secret' => 'test-online-internal-secret',
    ])
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('subjects.0.id', $set->getKey())
        ->assertJsonPath('subjects.0.questionCount', 10);

    $this->get('/api/game-online/content-sets/'.$set->getKey().'?user_id='.$user->getKey(), [
        'X-Game-Online-Secret' => 'test-online-internal-secret',
    ])
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('subject.id', $set->getKey())
        ->assertJsonCount(10, 'questions');
});

it('does not expose an owned content set to a different user via the internal endpoint', function () {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload())
        ->assertRedirect();

    $set = ContentSet::query()->firstOrFail();

    // Valid internal secret, but the caller claims a non-owner user_id. The
    // shared secret only guards the transport; owner scoping (owner_id) must
    // still deny the data. The owner would get 200 here (asserted above), so a
    // 422 for the stranger proves ownership — not an empty set — is the reason.
    $this->get('/api/game-online/content-sets/'.$set->getKey().'?user_id='.$stranger->getKey(), [
        'X-Game-Online-Secret' => 'test-online-internal-secret',
    ])
        ->assertStatus(422)
        ->assertJsonPath('ok', false);
});

it('creates a reusable game question set with uuid routes', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', gamePayload([
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
        ]))
        ->assertRedirect();

    $set = ContentSet::query()->with('items.options')->firstOrFail();

    expect($set->uuid)->not->toBeNull()
        ->and($set->type)->toBe(GameContentService::SET_TYPE)
        ->and($set->visibility)->toBe(GameContentService::VISIBILITY_PUBLIC)
        ->and($set->items_count)->toBe(10)
        ->and($set->items)->toHaveCount(10);

    $this->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee('Matematika arqon tortish');
});

it('defaults new game content visibility to private when the request omits it', function () {
    $user = User::factory()->create();
    $payload = gamePayload();
    unset($payload['visibility']);

    $this->actingAs($user)
        ->post('/uz/games', $payload)
        ->assertRedirect();

    expect(ContentSet::query()->latest('id')->firstOrFail()->visibility)
        ->toBe(GameContentService::VISIBILITY_PRIVATE);
});

it('keeps a set private until it holds at least ten questions even when public is requested', function () {
    // The free plan grants a single tug-of-war set, so each boundary case needs
    // its own owner. Ten questions is also the free per-set ceiling, which keeps
    // both sides of the ≥10 visibility gate reachable on the free plan.
    $nineOwner = User::factory()->create();
    $tenOwner = User::factory()->create();

    // Nine questions + public requested → forced private.
    $payload = gamePayload(['visibility' => GameContentService::VISIBILITY_PUBLIC]);
    $payload['questions'] = manyGameQuestions(9);

    $this->actingAs($nineOwner)->post('/uz/games', $payload)->assertRedirect();

    $nine = ContentSet::query()->latest('id')->firstOrFail();
    expect($nine->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE)
        ->and($nine->items_count)->toBe(9);

    // Ten questions + public requested → public.
    $payload = gamePayload([
        'title' => 'Public with ten',
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);
    $payload['questions'] = manyGameQuestions(10);

    $this->actingAs($tenOwner)->post('/uz/games', $payload)->assertRedirect();

    $ten = ContentSet::query()->latest('id')->firstOrFail();
    expect($ten->visibility)->toBe(GameContentService::VISIBILITY_PUBLIC)
        ->and($ten->items_count)->toBe(10);
});

it('rejects a free plan tug of war set with more than ten questions', function () {
    $user = User::factory()->create();

    $payload = gamePayload();
    $payload['questions'] = manyGameQuestions(11);

    $this->actingAs($user)
        ->post('/uz/games', $payload)
        ->assertSessionHasErrors('questions');

    expect(ContentSet::query()->count())->toBe(0);
});

it('allows exactly ten questions on the free tug of war allowance', function () {
    $user = User::factory()->create();

    $payload = gamePayload();
    $payload['questions'] = manyGameQuestions(10);

    $this->actingAs($user)
        ->post('/uz/games', $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(ContentSet::query()->latest('id')->firstOrFail()->items_count)->toBe(10);
});

it('blocks a free plan owner from growing a tug of war set past ten questions', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', gamePayload())
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();
    expect($set->items_count)->toBe(10);

    $payload = gamePayload();
    $payload['questions'] = manyGameQuestions(11);

    $this->actingAs($user)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))
        ->assertSessionHasErrors('questions');

    expect($set->fresh()->items_count)->toBe(10);
});

it('does not cap tug of war questions for an owner without the free allowance', function () {
    $user = User::factory()->create();
    grantUnlimitedTugAccess($user);

    $payload = gamePayload();
    $payload['questions'] = manyGameQuestions(11);

    $this->actingAs($user)
        ->post('/uz/games', $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(ContentSet::query()->latest('id')->firstOrFail()->items_count)->toBe(11);
});

it('rejects a paid plan tug of war set with more than sixty questions', function () {
    $user = User::factory()->create();
    grantUnlimitedTugAccess($user);

    $payload = gamePayload();
    $payload['questions'] = manyGameQuestions(61);

    $this->actingAs($user)
        ->post('/uz/games', $payload)
        ->assertSessionHasErrors('questions');

    expect(ContentSet::query()->count())->toBe(0);
});

it('allows exactly sixty questions on a paid tug of war plan', function () {
    $user = User::factory()->create();
    grantUnlimitedTugAccess($user);

    $payload = gamePayload();
    $payload['questions'] = manyGameQuestions(60);

    $this->actingAs($user)
        ->post('/uz/games', $payload)
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    expect(ContentSet::query()->latest('id')->firstOrFail()->items_count)->toBe(60);
});

it('blocks a paid plan owner from growing a tug of war set past sixty questions', function () {
    $user = User::factory()->create();
    grantUnlimitedTugAccess($user);

    $payload = gamePayload();
    $payload['questions'] = manyGameQuestions(60);

    $this->actingAs($user)
        ->post('/uz/games', $payload)
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();
    expect($set->items_count)->toBe(60);

    $payload['questions'] = manyGameQuestions(61);

    $this->actingAs($user)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, $payload))
        ->assertSessionHasErrors('questions');

    expect($set->fresh()->items_count)->toBe(60);
});

it('advertises the paid tug of war question ceiling to the builder', function () {
    $user = User::factory()->create();
    grantUnlimitedTugAccess($user);

    $this->actingAs($user)
        ->get('/uz/games/create?game=tug_of_war')
        ->assertOk()
        ->assertSee('max: 60', false);
});

it('rejects a hub visibility toggle to public below the minimum question count', function () {
    $user = User::factory()->create();

    $payload = gamePayload();
    $payload['questions'] = manyGameQuestions(9);
    $this->actingAs($user)->post('/uz/games', $payload)->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();

    $this->actingAs($user)
        ->patchJson('/uz/games/'.$set->uuid.'/visibility', [
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
        ])
        ->assertStatus(422)
        ->assertJsonPath('data.visibility', GameContentService::VISIBILITY_PRIVATE);

    expect($set->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);
});

it('protects private games and lets owners update visibility', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload())
        ->assertRedirect();

    $set = ContentSet::query()->firstOrFail();

    $this->actingAs($viewer)
        ->get('/uz/games/tug-of-war/'.$set->uuid)
        ->assertNotFound();

    $this->actingAs($owner)
        ->get('/uz/games/tug-of-war/'.$set->uuid)
        ->assertOk();

    $this->actingAs($owner)
        ->patch('/uz/games/'.$set->uuid.'/visibility', [
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
        ])
        ->assertRedirect();

    $this->actingAs($viewer)
        ->get('/uz/games/tug-of-war/'.$set->uuid)
        ->assertOk();
});

it('renders owner hub cards with private and public sets plus play action', function () {
    // Two tug-of-war sets for one owner exceed the free 1-set allowance, so the
    // hub fixture is owned by a paid (unlimited) plan.
    $owner = User::factory()->create();
    grantUnlimitedTugAccess($owner);

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload())
        ->assertRedirect();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload([
            'title' => 'Published owner set',
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
        ]))
        ->assertRedirect();

    $this->actingAs($owner)
        ->get('/uz/games/tug-of-war?tab=me')
        ->assertOk()
        ->assertSee('Matematika arqon tortish')
        ->assertSee('Published owner set')
        ->assertSee('Oddiy test savollari')
        ->assertSee(__('games.by_author', ['name' => $owner->name]))
        ->assertSee(__('games.play_tug_of_war'))
        ->assertSee(trans_choice('games.questions_count', 10, ['count' => 10]));
});

it('loads both public and my-sets panels in one request with a client-side tab strip', function () {
    $viewer = User::factory()->create();

    $response = $this->actingAs($viewer)
        ->get('/uz/games/jeopardy')
        ->assertOk()
        ->assertSee('role="tablist"', false)
        ->assertSee('hub-panel-public', false)
        ->assertSee('hub-panel-me', false);

    expect($response->viewData('publicSets'))->not->toBeNull()
        ->and($response->viewData('mineSets'))->not->toBeNull();
});

it('renders the baraban hub and standalone play page for baraban sets', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload([
            'game_key' => 'baraban',
            'title' => 'Baraban test toplami',
            'subject_id' => 'other',
        ]))
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();

    $this->actingAs($owner)
        ->get('/uz/games/baraban?tab=me')
        ->assertOk()
        ->assertSee(__('baraban.page_title'))
        ->assertSee('Baraban test toplami')
        ->assertSee(__('games.play'));

    $this->actingAs($owner)
        ->get('/uz/games/baraban/'.$set->uuid)
        ->assertOk()
        ->assertSee('window.__BARABAN__', false)
        ->assertSee(__('baraban.manage_rosters'))
        ->assertSee(__('baraban.question_open'))
        ->assertSee(__('baraban.winner_title'))
        ->assertDontSee('id="launchOverlay"', false)
        // Standalone document: none of the dashboard hub card chrome leaks into it.
        ->assertDontSee('bg-brand-500', false);
});

it('lets guests start a public baraban set without signing in', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload([
            'game_key' => 'baraban',
            'title' => 'Public Baraban set',
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
            'subject_id' => 'other',
        ]))
        ->assertRedirect();

    auth()->logout();

    $set = ContentSet::query()->latest('id')->firstOrFail();
    $playPath = '/uz/games/baraban/'.$set->uuid;

    $this->get('/uz/games/baraban?tab=public')
        ->assertOk()
        ->assertSee($playPath, false);

    $this->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee($playPath, false)
        ->assertSee(__('baraban.play'));

    $this->get($playPath)
        ->assertOk()
        ->assertDontSee('id="rosterManageBtn"', false);
});

it('returns secure standardized baraban question bundles for authenticated owners', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload([
            'game_key' => 'baraban',
            'title' => 'Baraban savollari',
            'subject_id' => 'other',
        ]))
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();

    $image = MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'disk' => 'local',
        'path' => 'questions/baraban-open.png',
        'original_name' => 'baraban-open.png',
        'mime_type' => 'image/png',
        'size_bytes' => 256,
        'kind' => GameContentService::QUESTION_IMAGE_KIND,
    ]);

    $firstItem = $set->items()->orderBy('sort_order')->firstOrFail();
    $firstItem->options()->delete();
    $firstItem->update([
        'type' => GameContentService::ITEM_OPEN,
        'prompt' => 'Ochiq savol',
        'media_id' => $image->getKey(),
        'answer_payload' => [
            'kind' => 'open_text',
            'accepted_answers' => ['Monitor'],
        ],
    ]);

    $response = $this->actingAs($owner)
        ->getJson('/uz/games/baraban/'.$set->uuid.'/questions')
        ->assertOk()
        ->json();

    expect($response['success'] ?? false)->toBeTrue()
        ->and($response['answer_salt'] ?? '')->not->toBe('')
        ->and($response['questions'] ?? [])->toHaveCount(10)
        ->and($response['questions'][0]['format'] ?? '')->toBe('open')
        ->and($response['questions'][0]['prompt'] ?? '')->toBe('Ochiq savol')
        ->and($response['questions'][0]['questionImage'] ?? '')->not->toBe('')
        ->and(array_key_exists('accepted_answers', $response['questions'][0] ?? []))->toBeFalse()
        ->and(array_key_exists('correctAnswer', $response['questions'][0] ?? []))->toBeFalse()
        ->and(array_key_exists('correct_labels', $response['questions'][1] ?? []))->toBeFalse()
        ->and(array_key_exists('correct_texts', $response['questions'][1] ?? []))->toBeFalse()
        ->and(array_key_exists('is_correct', $response['questions'][1]['options'][0] ?? []))->toBeFalse();
});

it('ships baraban answers only as salted hashes the browser can verify', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload([
            'game_key' => 'baraban',
            'title' => 'Baraban hashed answers',
            'subject_id' => 'other',
        ]))
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();

    $firstItem = $set->items()->orderBy('sort_order')->firstOrFail();
    $firstItem->options()->delete();
    $firstItem->update([
        'type' => GameContentService::ITEM_OPEN,
        'prompt' => 'Ochiq savol',
        'answer_payload' => [
            'kind' => 'open_text',
            'accepted_answers' => ['Monitor'],
        ],
    ]);

    $response = $this->actingAs($owner)
        ->getJson('/uz/games/baraban/'.$set->uuid.'/questions')
        ->assertOk()
        ->json();

    $salt = (string) $response['answer_salt'];

    // Open question: the digest matches the normalised accepted answer, and the
    // plain text never appears anywhere in the payload.
    $openQuestion = collect($response['questions'])
        ->firstWhere('format', 'open');

    expect($openQuestion['answer_hashes'] ?? [])
        ->toContain(hash('sha256', $salt.':monitor'))
        ->and(json_encode($response))->not->toContain('Monitor');

    // Choice questions ship no key at all: the candidate set is visible, so any
    // digest the browser could compare against would reveal the answer. Grading
    // happens server-side through the one-use capability instead.
    $correctTextByPrompt = $set->items()->with('options')->get()
        ->filter(fn ($item): bool => $item->type !== GameContentService::ITEM_OPEN)
        ->mapWithKeys(fn ($item): array => [
            trim((string) $item->prompt) => trim((string) $item->options->firstWhere('is_correct', true)?->text),
        ]);

    $choiceQuestions = collect($response['questions'])
        ->where('format', 'single_choice');

    expect($choiceQuestions)->not->toBeEmpty();

    foreach ($choiceQuestions as $question) {
        expect($question)->not->toHaveKey('answer_hashes')
            ->and($question['grade_token'])->toBeString()->toHaveLength(40);

        $encoded = (string) json_encode($question, JSON_UNESCAPED_UNICODE);

        foreach ($question['options'] as $option) {
            expect(substr_count($encoded, $option['id']))->toBe(1);
        }

        $expectedText = $correctTextByPrompt[$question['prompt']];
        $correctOption = collect($question['options'])->firstWhere('text', $expectedText);
        $wrongOption = collect($question['options'])->firstWhere(
            fn (array $option): bool => $option['text'] !== $expectedText,
        );

        // The server, holding the key, grades a wrong pick as wrong…
        $this->actingAs($owner)
            ->postJson('/uz/games/baraban/answer', [
                'grade_token' => $question['grade_token'],
                'option_id' => $wrongOption['id'],
            ])
            ->assertOk()
            ->assertJsonPath('correct', false)
            ->assertJsonPath('correct_option_ids', [$correctOption['id']]);

        // …and the capability is spent, so it cannot be probed option by option.
        $this->actingAs($owner)
            ->postJson('/uz/games/baraban/answer', [
                'grade_token' => $question['grade_token'],
                'option_id' => $correctOption['id'],
            ])
            ->assertStatus(409);
    }

    // The salt is regenerated per bundle, so digests are not a stable target.
    $second = $this->actingAs($owner)
        ->getJson('/uz/games/baraban/'.$set->uuid.'/questions')
        ->assertOk()
        ->json();

    expect($second['answer_salt'])->not->toBe($salt);
});

it('no longer exposes the removed baraban preview endpoint', function () {
    expect(Route::has('games.baraban.preview'))->toBeFalse();

    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload([
            'game_key' => 'baraban',
            'title' => 'Baraban removed endpoints',
            'subject_id' => 'other',
        ]))
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();

    $this->actingAs($owner)
        ->getJson('/uz/games/baraban/'.$set->uuid.'/preview')
        ->assertNotFound();
});

it('tells the author where the new set lives after saving it', function () {
    $owner = User::factory()->create();
    grantUnlimitedTugAccess($owner);

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload())
        ->assertRedirect()
        ->assertSessionHas('status', __('games.my_games.created_flash'))
        ->assertSessionHas('status_action.url', route('games.mine', ['locale' => 'uz']));
});

it('defaults the tug of war hub to the public tab and keeps the owners private set out of it', function () {
    // The owner needs a private *and* a public set, which exceeds the free 1-set
    // allowance; the foreign owner stays on the free plan with a single set.
    $owner = User::factory()->create(['name' => 'Owner']);
    grantUnlimitedTugAccess($owner);
    $other = User::factory()->create(['name' => 'Other']);

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload([
            'title' => 'Private owner set',
            'subject_id' => 'other',
        ]))
        ->assertRedirect();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload([
            'title' => 'Public owner set',
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
            'subject_id' => 'other',
        ]))
        ->assertRedirect();

    $this->actingAs($other)
        ->post('/uz/games', gamePayload([
            'title' => 'Public foreign set',
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
            'subject_id' => 'other',
        ]))
        ->assertRedirect();

    $html = $this->actingAs($owner)
        ->get('/uz/games/tug-of-war')
        ->assertOk()
        ->assertSee('Public owner set')
        ->assertSee('Public foreign set')
        ->getContent();

    // Both panels ship in one response now (the tab toggle is client-side), so
    // the owner's private set belongs to the my-sets panel and must never be
    // rendered inside the public one.
    // Anchor on the panel ids, not the tab buttons' aria-controls (which appear
    // earlier), so the slice is the real public panel.
    $publicPanel = Str::before(Str::after($html, 'id="hub-panel-public"'), 'id="hub-panel-me"');

    expect($publicPanel)->toContain('Public owner set')
        ->and($publicPanel)->not->toContain('Private owner set');
});

it('renders create form with grades ordered from 0 through 11 and the configured minimum question slots', function () {
    $user = User::factory()->create();

    $response = $this->actingAs($user)
        ->get('/uz/games/create?game=tug-of-war')
        ->assertOk()
        ->assertSee('min: '.config('games.questions.min'), false)
        ->assertDontSee(__('games.draft_file_notice'))
        ->assertSee(__('games.clear_short'))
        ->assertSee(__('games.create_subtitle'))
        // The page header carries the single title + subtitle; the settings panel no
        // longer repeats a heading/description underneath it.
        ->assertDontSee(__('games.catalog_optional_hint'))
        ->assertDontSee(__('games.tabs.multi_answer'))
        ->getContent();
    $normalizedResponse = str_replace('\/', '/', $response);

    expect($normalizedResponse)
        ->toContain('action="'.route('games.store', ['locale' => 'uz']).'"')
        ->toContain(route('games.drafts.save', ['locale' => 'uz']))
        ->not->toContain('action="'.route('games.create', ['locale' => 'uz', 'game' => 'tug-of-war']).'"')
        ->not->toContain('draftSyncUrl: "'.route('games.create', ['locale' => 'uz', 'game' => 'tug-of-war']).'"')
        ->not->toContain("draftSyncUrl: '".route('games.create', ['locale' => 'uz', 'game' => 'tug-of-war'])."'");

    // Grade chips render the plain number (no "-sinf" suffix); the submitted
    // value is still the grade id.
    preg_match_all('/>\s*([0-9]{1,2})\s*<\/button>/u', $response, $matches);

    expect(array_values(array_unique($matches[1] ?? [])))
        ->toBe(['0', '1', '2', '3', '4', '5', '6', '7', '8', '9', '10', '11']);
});

it('does not spend the create limiter on frequent server draft autosaves', function () {
    $user = User::factory()->create();

    for ($attempt = 1; $attempt <= 12; $attempt++) {
        $this->actingAs($user)
            ->putJson('/uz/games/drafts?issued='.(int) floor(microtime(true) * 1000), [
                'game_key' => GameContentService::GAME_TUG_OF_WAR,
                'content_set_uuid' => null,
                'payload' => [
                    'v' => 2,
                    'form' => [
                        'title' => 'Draft attempt '.$attempt,
                        'game_key' => GameContentService::GAME_TUG_OF_WAR,
                        'visibility' => GameContentService::VISIBILITY_PUBLIC,
                    ],
                    'questions' => [],
                ],
            ])
            ->assertOk();
    }
});

it('removes the legacy top header from tug of war play view', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload())
        ->assertRedirect();

    $set = ContentSet::query()->firstOrFail();

    $this->actingAs($owner)
        ->get('/uz/games/tug-of-war/'.$set->uuid)
        ->assertOk()
        ->assertDontSee('id="gameTitle"', false)
        ->assertDontSee('id="gameSubtitle"', false)
        ->assertSee('view-home-btn', false);
});

it('serves tug of war questions with single correct hashes', function () {
    $user = User::factory()->create();
    $service = app(GameContentService::class);

    $this->actingAs($user)
        ->post('/uz/games', gamePayload())
        ->assertRedirect();

    $set = ContentSet::query()->with('items.options')->firstOrFail();

    $response = $this->actingAs($user)
        ->getJson('/uz/games/tug-of-war/'.$set->uuid.'/questions')
        ->assertOk()
        ->json();

    expect($response)->toHaveCount(10)
        ->and($response[0]['h'])->toBe($service->fastHash('4'))
        ->and($response[1]['h'])->toBe($service->fastHash(__('games.true_label', [], 'uz')));
});

it('soft deletes a set and redirects back to the owner hub', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload([
            'title' => 'Delete me',
            'subject_id' => 'other',
        ]))
        ->assertRedirect();

    $set = ContentSet::query()->firstOrFail();

    $this->actingAs($owner)
        ->delete('/uz/games/'.$set->uuid)
        ->assertRedirect('/uz/games/tug-of-war?tab=me');

    $this->assertSoftDeleted('content_sets', ['id' => $set->getKey()]);

    $this->actingAs($owner)
        ->get('/uz/games/tug-of-war?tab=me')
        ->assertOk()
        ->assertDontSee('Delete me');
});

it('forbids admins from managing another users question set', function () {
    $owner = User::factory()->create();
    $admin = User::factory()->admin()->create();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload([
            'title' => 'Owner only set',
            'subject_id' => 'other',
        ]))
        ->assertRedirect();

    $set = ContentSet::query()->firstOrFail();

    $this->actingAs($admin)
        ->get('/uz/games/'.$set->uuid.'/edit')
        ->assertForbidden();

    $this->actingAs($admin)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, gamePayload([
            'title' => 'Admin update attempt',
            'subject_id' => 'other',
        ])))
        ->assertForbidden();

    $this->actingAs($admin)
        ->patchJson('/uz/games/'.$set->uuid.'/visibility', [
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
        ])
        ->assertForbidden();

    $this->actingAs($admin)
        ->delete('/uz/games/'.$set->uuid)
        ->assertForbidden();

    expect($set->fresh()->title)->toBe('Owner only set')
        ->and($set->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);
});

it('stores the other subject fallback when no mapped subject is selected', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', gamePayload([
            'title' => 'Fallback subject set',
            'subject_id' => 'other',
        ]))
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();

    expect($set->subject_id)->toBeNull()
        ->and(data_get($set->config, 'subject_fallback'))->toBe('other');

    $this->actingAs($user)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee(__('games.other_subject'));
});

it('keeps the saved subject bound on the edit form', function () {
    $user = User::factory()->create();
    $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->firstOrFail();
    $grade = $subject->grades->firstOrFail();

    $this->actingAs($user)
        ->post('/uz/games', gamePayload([
            'title' => 'Bound subject set',
            'grade_id' => $grade->getKey(),
            'subject_id' => (string) $subject->getKey(),
        ]))
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();

    $html = $this->actingAs($user)
        ->get('/uz/games/'.$set->uuid.'/edit')
        ->assertOk()
        ->getContent();

    expect($html)->toMatch('/grade_id\\s*:\\s*["\\\']'.preg_quote((string) $grade->getKey(), '/').'["\\\']/')
        ->toMatch('/subject_id\\s*:\\s*["\\\']'.preg_quote((string) $subject->getKey(), '/').'["\\\']/');
});

it('preserves the existing visibility on update when the request sends an invalid value', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', gamePayload([
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
        ]))
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();

    $this->actingAs($user)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, gamePayload([
            'title' => 'Still public',
            'visibility' => 'invalid-visibility',
        ])))
        ->assertRedirect();

    expect($set->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PUBLIC);
});

it('filters public tug of war sets by grade and subject', function () {
    // Both the matching and the non-matching set belong to one owner, which
    // exceeds the free 1-set allowance; without a paid plan the second set would
    // never be created and the filter assertion below would pass vacuously.
    $owner = User::factory()->create();
    grantUnlimitedTugAccess($owner);
    $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->firstOrFail();
    $grade = $subject->grades->firstOrFail();
    $otherGrade = EducationGrade::query()->whereKeyNot($grade->getKey())->firstOrFail();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload([
            'title' => 'Matching public set',
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
            'grade_id' => $grade->getKey(),
            'subject_id' => (string) $subject->getKey(),
        ]))
        ->assertRedirect();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload([
            'title' => 'Different grade set',
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
            'grade_id' => $otherGrade->getKey(),
            'subject_id' => 'other',
        ]))
        ->assertRedirect();

    $this->get('/uz/games/tug-of-war?tab=public&grade='.$grade->getKey().'&subject='.$subject->getKey())
        ->assertOk()
        ->assertSee('Matching public set')
        ->assertDontSee('Different grade set')
        ->assertDontSee('Muallif: Qobilbek');
});

it('facets the subject filter to subjects that actually have published sets', function () {
    $owner = User::factory()->create();
    grantUnlimitedTugAccess($owner);

    $subjectWithContent = EducationSubject::query()->with('grades:id')->whereHas('grades')->firstOrFail();
    $grade = $subjectWithContent->grades->firstOrFail();
    $subjectWithoutContent = EducationSubject::query()
        ->whereKeyNot($subjectWithContent->getKey())
        ->whereHas('grades', fn ($query) => $query->whereKey($grade->getKey()))
        ->first();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload([
            'title' => 'Faceted content set',
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
            'grade_id' => $grade->getKey(),
            'subject_id' => (string) $subjectWithContent->getKey(),
        ]))
        ->assertRedirect();

    $availability = $this->get('/uz/games/tug-of-war?tab=public')
        ->assertOk()
        ->viewData('subjectAvailability');

    expect($availability[$grade->getKey()] ?? [])->toContain($subjectWithContent->getKey());

    // A subject that is academically valid for the grade but has no set must not
    // be offered by the faceted filter.
    if ($subjectWithoutContent) {
        expect($availability[$grade->getKey()] ?? [])->not->toContain($subjectWithoutContent->getKey());
    }
});

it('paginates the tug of war hub by the configured hub page size', function () {
    config()->set('games.hub_per_page', 20);

    $owner = User::factory()->create();
    $subject = EducationSubject::query()
        ->with('grades:id')
        ->whereHas('grades')
        ->firstOrFail();
    $grade = $subject->grades->firstOrFail();

    foreach (range(1, 21) as $index) {
        ContentSet::query()->create([
            'public_id' => sprintf('tug-public-%02d', $index),
            'uuid' => (string) Str::uuid(),
            'owner_id' => $owner->getKey(),
            'grade_id' => $grade->getKey(),
            'subject_id' => $subject->getKey(),
            'type' => GameContentService::SET_TYPE,
            'title' => sprintf('Public tug set %02d', $index),
            'slug' => sprintf('public-tug-set-%02d', $index),
            'description' => 'Pagination fixture',
            'language' => 'uz',
            'visibility' => GameContentService::VISIBILITY_PUBLIC,
            'status' => 'published',
            'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
            'items_count' => 10,
            'plays_count' => 0,
            'created_at' => now()->subMinutes(30 - $index),
            'updated_at' => now()->subMinutes(30 - $index),
        ]);
    }

    $paginator = $this->get('/uz/games/tug-of-war?tab=public')
        ->assertOk()
        ->viewData('publicSets');

    expect($paginator->perPage())->toBe(20)
        ->and($paginator->count())->toBe(20)
        ->and($paginator->lastPage())->toBe(2)
        ->and($paginator->url(2))->toContain('public_page=2')
        ->and($paginator->url(2))->not->toContain('tab=')
        ->and($paginator->url(2))->toEndWith('#hub-panel-public');
});

// Regression: media purges belong after the commit. When the update transaction
// rolls back, the restored rows must still point at files that exist — a purge
// that already ran inside the transaction leaves them dangling.
it('keeps replaced cover media on disk when the update transaction rolls back', function () {
    $owner = User::factory()->create();
    grantUnlimitedTugAccess($owner);

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload([
            'cover_image' => UploadedFile::fake()->image('cover.png', 640, 640),
        ]))
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();
    $cover = $set->coverMedia;

    expect($cover)->not->toBeNull();
    Storage::disk('local')->assertExists($cover->path);

    $service = app(GameContentService::class);

    try {
        \Illuminate\Support\Facades\DB::transaction(function () use ($service, $owner, $set): void {
            $service->update($owner, $set->fresh(), gamePayload(['remove_cover_image' => true]), revision: null);

            throw new RuntimeException('force rollback');
        });
    } catch (RuntimeException) {
    }

    Storage::disk('local')->assertExists($cover->path);
    expect(MediaAsset::query()->whereKey($cover->getKey())->exists())->toBeTrue();
});

// Sibling of the rollback case above: without an outer transaction the service's
// own commit fires the afterCommit purge, which the deferral must not lose.
it('purges removed cover media after the update transaction commits', function () {
    $owner = User::factory()->create();
    grantUnlimitedTugAccess($owner);

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload([
            'cover_image' => UploadedFile::fake()->image('cover.png', 640, 640),
        ]))
        ->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();
    $cover = $set->coverMedia;

    expect($cover)->not->toBeNull();
    Storage::disk('local')->assertExists($cover->path);

    app(GameContentService::class)->update($owner, $set->fresh(), gamePayload(['remove_cover_image' => true]), revision: null);

    Storage::disk('local')->assertMissing($cover->path);
    expect(MediaAsset::query()->whereKey($cover->getKey())->exists())->toBeFalse();
});

it('gives a set page one canonical, one cluster member and a switcher that stays on it', function (string $setLanguage, string $canonicalLocale): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', gamePayload(['visibility' => GameContentService::VISIBILITY_PUBLIC]))
        ->assertRedirect();

    $set = ContentSet::query()->firstOrFail();
    $set->forceFill(['language' => $setLanguage])->save();
    $own = "http://localhost/{$canonicalLocale}/games/{$set->uuid}";

    $html = $this->get("/{$canonicalLocale}/games/{$set->uuid}")->assertOk()->getContent();

    expect($html)
        ->toContain('<link rel="canonical" href="'.$own.'">')
        ->toContain('hreflang="'.$canonicalLocale.'" href="'.$own.'"')
        ->toContain('hreflang="x-default" href="'.$own.'"');

    foreach (array_diff(['uz', 'ru', 'en', 'de', 'es'], [$canonicalLocale]) as $other) {
        expect($html)
            ->not->toContain('hreflang="'.$other.'"')
            ->not->toContain("/{$other}/games/{$set->uuid}");
    }
})->with([
    'uz set' => ['uz', 'uz'],
    'ru set' => ['ru', 'ru'],
    'set language not enabled' => ['kk', 'uz'],
]);

it('lists a set whose language is not enabled under the site default locale whatever the requester speaks', function (string $acceptLanguage): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', gamePayload(['visibility' => GameContentService::VISIBILITY_PUBLIC]))
        ->assertRedirect();
    auth()->logout();

    $set = ContentSet::query()->firstOrFail();
    $set->forceFill(['language' => 'kk', 'status' => 'published'])->save();
    Cache::flush();

    $xml = $this->withHeaders(['Accept-Language' => $acceptLanguage])->get('/sitemap.xml')->assertOk()->getContent();

    expect($xml)->toContain("/uz/games/{$set->uuid}");
    expect($xml)->not->toContain("/{$acceptLanguage}/games/{$set->uuid}");
})->with(['ru', 'de']);

it('redirects a set page asked for in another locale to the set language', function (string $setLanguage, string $viewLocale, string $canonicalLocale): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', gamePayload(['visibility' => GameContentService::VISIBILITY_PUBLIC]))
        ->assertRedirect();

    $set = ContentSet::query()->firstOrFail();
    $set->forceFill(['language' => $setLanguage])->save();

    $this->actingAs($user)
        ->get("/{$viewLocale}/games/tug-of-war/{$set->uuid}")
        ->assertRedirect("http://localhost/{$canonicalLocale}/games/tug-of-war/{$set->uuid}")
        ->assertStatus(301);

    $this->actingAs($user)
        ->get("/{$viewLocale}/games/{$set->uuid}")
        ->assertRedirect("http://localhost/{$canonicalLocale}/games/{$set->uuid}")
        ->assertStatus(301);
})->with([
    'uz set played in ru' => ['uz', 'ru', 'uz'],
    'ru set played in uz' => ['ru', 'uz', 'ru'],
    'kk set played in de' => ['kk', 'de', 'uz'],
]);

it('offers the language control on a set page in every locale and gives the set no second address', function (string $locale): void {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload(['visibility' => GameContentService::VISIBILITY_PUBLIC]))
        ->assertRedirect();

    $set = ContentSet::query()->firstOrFail();
    $set->forceFill(['language' => $locale])->save();

    $setPage = $this->actingAs($owner)->get("/{$locale}/games/{$set->uuid}")->assertOk()->getContent();
    $hub = $this->actingAs($owner)->get("/{$locale}/games")->assertOk()->getContent();

    // Escaped, or the uz apostrophe turns both assertions into no-ops.
    $label = e((string) trans('navigation.change_language', [], $locale));

    expect($setPage)->toContain($label)
        ->and($hub)->toContain($label);

    foreach (['uz', 'ru', 'en', 'de', 'es'] as $other) {
        if ($other !== $locale) {
            expect($setPage)->not->toContain("/{$other}/games/{$set->uuid}");
        }
    }
})->with(['uz', 'ru', 'en', 'de', 'es']);

it('refuses a private set in another locale without disclosing its language', function (): void {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', gamePayload(['visibility' => GameContentService::VISIBILITY_PRIVATE]))
        ->assertRedirect();

    $set = ContentSet::query()->firstOrFail();
    $set->forceFill(['language' => 'ru'])->save();

    auth()->logout();

    foreach (['published', 'draft'] as $status) {
        $set->forceFill(['status' => $status])->save();

        foreach (["/uz/games/{$set->uuid}", "/uz/games/tug-of-war/{$set->uuid}"] as $path) {
            $html = (string) $this->get($path)->assertNotFound()->getContent();

            expect($html)->not->toContain('/ru/games/')
                ->and($html)->not->toContain('hreflang=')
                ->and($html)->toContain('<link rel="canonical" href="http://localhost'.$path.'">')
                ->and($html)->toContain('<meta property="og:url" content="http://localhost'.$path.'">');
        }
    }
});

it('points a set play page at the set page as its one canonical and publishes no cluster of its own', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', gamePayload(['visibility' => GameContentService::VISIBILITY_PUBLIC]))
        ->assertRedirect();

    $set = ContentSet::query()->firstOrFail();
    $set->forceFill(['language' => 'uz'])->save();
    $setPage = "http://localhost/uz/games/{$set->uuid}";

    $html = $this->actingAs($user)->get("/uz/games/tug-of-war/{$set->uuid}")->assertOk()->getContent();

    expect($html)
        ->toContain('<link rel="canonical" href="'.$setPage.'">')
        ->toContain('<meta property="og:url" content="'.$setPage.'">')
        ->not->toContain('hreflang=');

    $setHtml = $this->actingAs($user)->get("/uz/games/{$set->uuid}")->assertOk()->getContent();

    expect($setHtml)
        ->toContain('<link rel="canonical" href="'.$setPage.'">')
        ->toContain('hreflang="uz" href="'.$setPage.'"')
        ->toContain('hreflang="x-default" href="'.$setPage.'"');
});

it('covers every set play route with the content-language canonical', function (): void {
    $playRoutes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => str_starts_with((string) $route->getName(), 'games.')
            && str_ends_with((string) $route->getName(), '.play')
            && in_array('contentSet', $route->parameterNames(), true))
        ->map(fn ($route): string => (string) $route->getName())
        ->values();

    expect($playRoutes)->not->toBeEmpty();
    expect(array_diff($playRoutes->all(), \App\Support\Localization::CONTENT_SET_ROUTES))->toBe([]);
});
