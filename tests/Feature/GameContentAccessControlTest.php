<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

if (! function_exists('qaGamePayload')) {
    function qaManyQuestions(int $count = 10): array
    {
        return array_map(fn (int $i): array => [
            'type' => 'test',
            'prompt' => 'Savol '.($i + 1),
            'correct_option' => 1,
            'options' => [
                ['text' => 'A'.$i],
                ['text' => 'B'.$i],
                ['text' => 'C'.$i],
                ['text' => 'D'.$i],
            ],
        ], range(0, $count - 1));
    }

    function qaGamePayload(array $overrides = []): array
    {
        $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->first();
        $gradeId = $subject?->grades->first()?->getKey() ?? EducationGrade::query()->value('id');
        $subjectId = $subject?->getKey() ?? EducationSubject::query()->value('id');

        return array_replace_recursive([
            'title' => 'Arqon tortish to\'plami',
            'description' => 'QA test to\'plami: sinov uchun tayyorlangan savollar.',
            'game_key' => GameContentService::GAME_TUG_OF_WAR,
            'language' => 'uz',
            'grade_id' => $gradeId,
            'subject_id' => $subjectId,
            'visibility' => GameContentService::VISIBILITY_PRIVATE,
            'questions' => qaManyQuestions(10),
        ], $overrides);
    }
}

function qaCreateSet(User $owner, array $overrides = []): ContentSet
{
    test()->actingAs($owner)
        ->post('/uz/games', qaGamePayload(array_merge(['subject_id' => 'other'], $overrides)))
        ->assertRedirect();

    return ContentSet::query()->latest('id')->firstOrFail();
}

it('forbids a non-owner from saving a draft bound to another users content set', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = qaCreateSet($owner);

    $this->actingAs($stranger)
        ->putJson('/uz/games/drafts?issued='.(int) floor(microtime(true) * 1000), [
            'game_key' => GameContentService::GAME_TUG_OF_WAR,
            'content_set_uuid' => $set->uuid,
            'payload' => ['form' => ['title' => 'Injected draft']],
        ])
        ->assertForbidden();
});

it('forbids a non-owner from loading a draft bound to another users content set', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = qaCreateSet($owner);

    $this->actingAs($stranger)
        ->getJson('/uz/games/drafts?game_key='.GameContentService::GAME_TUG_OF_WAR.'&content_set_uuid='.$set->uuid)
        ->assertForbidden();
});

it('forbids a non-owner from clearing a draft bound to another users content set', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = qaCreateSet($owner);

    $this->actingAs($stranger)
        ->deleteJson('/uz/games/drafts', [
            'game_key' => GameContentService::GAME_TUG_OF_WAR,
            'content_set_uuid' => $set->uuid,
        ])
        ->assertForbidden();
});

it('returns 404 when a draft references an owned set that does not support the game key', function (): void {
    $owner = User::factory()->create();
    $set = qaCreateSet($owner);

    // Owner is allowed to manage the set, but it is a tug-of-war set: binding a
    // jeopardy draft to it must fail the supportsGame gate with 404, not 403.
    $this->actingAs($owner)
        ->putJson('/uz/games/drafts?issued='.(int) floor(microtime(true) * 1000), [
            'game_key' => GameContentService::GAME_JEOPARDY,
            'content_set_uuid' => $set->uuid,
            'payload' => ['form' => ['title' => 'Wrong game']],
        ])
        ->assertNotFound();
});

it('forbids a non-owner from renaming a set via the meta endpoint and leaves it unchanged', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = qaCreateSet($owner, ['title' => 'Owner original title']);

    $this->actingAs($stranger)
        ->patchJson('/uz/games/'.$set->uuid.'/meta', [
            'title' => 'Hijacked title',
        ])
        ->assertForbidden();

    expect($set->fresh()->title)->toBe('Owner original title');
});

it('lets the owner rename a set via the meta endpoint and persists the change', function (): void {
    $owner = User::factory()->create();
    $set = qaCreateSet($owner, ['title' => 'Before rename']);

    $this->actingAs($owner)
        ->patchJson('/uz/games/'.$set->uuid.'/meta', [
            'title' => 'After rename',
            'description' => 'Fresh description for the renamed set.',
        ])
        ->assertOk()
        ->assertJsonPath('data.title', 'After rename');

    $fresh = $set->fresh();

    expect($fresh->title)->toBe('After rename')
        ->and($fresh->description)->toBe('Fresh description for the renamed set.');
});

// updateMeta is the second writer of the same column, so the floor the builders
// enforce holds here too and an empty description is refused, never stored null.
it('refuses a meta update whose description is shorter than the shared floor', function (): void {
    $owner = User::factory()->create();
    $set = qaCreateSet($owner, ['title' => 'Valid original title']);
    $before = $set->description;

    $this->actingAs($owner)
        ->patchJson('/uz/games/'.$set->uuid.'/meta', [
            'title' => 'After rename',
            'description' => 'Too short',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['description']);

    $this->actingAs($owner)
        ->patchJson('/uz/games/'.$set->uuid.'/meta', [
            'title' => 'After rename',
            'description' => '',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['description']);

    expect($set->fresh()->description)->toBe($before)
        ->and($set->fresh()->title)->toBe('Valid original title');
});

it('rejects a meta update whose title is shorter than the minimum length', function (): void {
    $owner = User::factory()->create();
    $set = qaCreateSet($owner, ['title' => 'Valid original title']);

    $this->actingAs($owner)
        ->patchJson('/uz/games/'.$set->uuid.'/meta', [
            'title' => 'ab',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('title');

    expect($set->fresh()->title)->toBe('Valid original title');
});

it('hides a private set from a guest but shows it once it is public', function (): void {
    $owner = User::factory()->create();
    $set = qaCreateSet($owner, ['title' => 'Private then public']);

    // qaCreateSet authenticates the owner; drop back to a genuine guest.
    auth()->logout();

    $this->get('/uz/games/'.$set->uuid)->assertForbidden();

    // 10 questions satisfies the publish gate, so this genuinely becomes public.
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();

    $this->get('/uz/games/'.$set->uuid)->assertOk()->assertSee('Private then public');
});

it('blocks viewing an unpublished set even for its owner and even when marked public', function (): void {
    $owner = User::factory()->create();
    $set = qaCreateSet($owner, ['title' => 'Unpublished set']);

    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'draft',
    ])->save();

    auth()->logout();
    $this->get('/uz/games/'.$set->uuid)->assertForbidden();

    $this->actingAs($owner)->get('/uz/games/'.$set->uuid)->assertForbidden();
});

it('returns 404 when playing a soft-deleted set', function (): void {
    $owner = User::factory()->create();
    $set = qaCreateSet($owner);

    $set->delete();

    $this->actingAs($owner)
        ->get('/uz/games/tug-of-war/'.$set->uuid)
        ->assertNotFound();
});

it('returns 404 when opening a set through a play route it cannot be played as', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TRUE_FALSE);

    // true_false -> match_pairs is never offered, so the route must reject it with a
    // 404 rather than silently render an empty board.
    $this->actingAs($owner)
        ->get('/uz/games/match-pairs/'.$set->uuid)
        ->assertNotFound();
});

/*
 * The show page is the URL the hub's share action hands to students, so the
 * correct answers must never reach a viewer who is not the owner or an admin.
 *
 * Assertions are scoped to the question list because the shared layout chrome
 * also uses `success-*` classes: a whole-page assertion would pass or fail for
 * reasons unrelated to the answer pills. WP-7.4 turned the table into a list,
 * so the slice is taken from the list that carries the rows.
 */
function qaAnswersTable(\Illuminate\Testing\TestResponse $response): string
{
    $html = (string) $response->getContent();
    $start = strpos($html, '<ul class="mt-4 space-y-3"');
    $end = strrpos($html, '</ul>');

    expect($start)->not->toBeFalse();
    expect($end)->not->toBeFalse();

    return substr($html, $start, $end - $start);
}

function qaAssertAnswersHidden(\Illuminate\Testing\TestResponse $response): void
{
    $table = qaAnswersTable($response->assertOk());

    // The option texts still render; only the correct marker is withheld.
    expect($table)->toContain('A0');
    expect($table)->toContain('B0');

    // No reveal binding, no highlight class, nothing marking B0 as correct.
    expect($table)->not->toContain('showAnswers');
    expect($table)->not->toContain('border-success-200');
    expect($table)->not->toContain('text-success-800');
    expect($table)->not->toContain('is_correct');

    // Nothing to toggle, so the control itself is gone.
    $response->assertDontSee(__('games.show_answers'));
}

function qaAssertAnswersVisible(\Illuminate\Testing\TestResponse $response): void
{
    $table = qaAnswersTable($response->assertOk());

    expect($table)->toContain('showAnswers');
    expect($table)->toContain('border-success-200');

    $response->assertSee(__('games.show_answers'));
}

it('never marks the correct answer on the show page of a public set for a guest', function (): void {
    $owner = User::factory()->create();
    $set = qaCreateSet($owner, ['title' => 'Public answer leak probe']);

    // 10 questions satisfies the publish gate, so this genuinely becomes public.
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();

    // qaCreateSet authenticates the owner; drop back to a genuine guest.
    auth()->logout();

    qaAssertAnswersHidden($this->get('/uz/games/'.$set->uuid));
});

it('never marks the correct answer on the show page for a signed-in non-owner', function (): void {
    $owner = User::factory()->create();
    $set = qaCreateSet($owner, ['title' => 'Non-owner answer leak probe']);
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();

    $stranger = User::factory()->create();

    qaAssertAnswersHidden($this->actingAs($stranger)->get('/uz/games/'.$set->uuid));
});

it('marks the correct answer on the show page for the set owner', function (): void {
    $owner = User::factory()->create();
    $set = qaCreateSet($owner, ['title' => 'Owner sees answers']);

    $response = $this->actingAs($owner)->get('/uz/games/'.$set->uuid);

    qaAssertAnswersVisible($response);

    // Projector safety: the reveal toggle still defaults to off. The page scope
    // also owns the Play chooser's state since WP-6.
    $response->assertSee('showAnswers: false', escape: false);
});

it('marks the correct answer on the show page for a content admin', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $set = qaCreateSet($owner, ['title' => 'Admin sees answers']);

    $admin = User::factory()->create();
    $admin->givePermissionTo(config('admin.permissions.content_manage'));

    qaAssertAnswersVisible($this->actingAs($admin->fresh())->get('/uz/games/'.$set->uuid));
});

/*
 * `show()` renders a different view per game key, so every one of them has to
 * withhold the answer key from guests and non-owners; on public sets only the
 * owner gets the teacher toggle (admins use the builder or act as the owner).
 * The markers below are zero padded because an unpadded `QA-LEFT-1` is a substring
 * of `QA-LEFT-10`, which would make a `toContain` assertion lie.
 */

function qaGradeId(): int
{
    $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->first();

    return (int) ($subject?->grades->first()?->getKey() ?? EducationGrade::query()->value('id'));
}

/**
 * Creates the set as its owner, publishes it, then drops back to a genuine
 * guest so the caller starts from the same place a shared link does.
 */
function qaPublicSet(User $owner, array $payload): ContentSet
{
    test()->actingAs($owner)->post('/uz/games', $payload)->assertRedirect();

    $set = ContentSet::query()->latest('id')->firstOrFail();
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->save();

    auth()->logout();

    return $set;
}

/**
 * Each game's set is sized past PUBLIC_MIN_ITEMS (10) so the public visibility
 * it is given is one the product would really grant.
 */
function qaJeopardyPayload(): array
{
    $categories = ['Tarix', 'Geografiya', 'Matematika', 'Biologiya'];
    $questions = [];

    foreach ($categories as $category) {
        foreach ([1, 2, 3] as $level) {
            $questions[] = [
                'category' => $category,
                'points' => $level * 100,
                'content_type' => 'text',
                'prompt' => 'QA-JEOPARDY-PROMPT-'.$category.'-'.$level,
                'answer' => 'QA-JEOPARDY-ANSWER-'.$category.'-'.$level,
            ];
        }
    }

    return [
        'game_key' => GameContentService::GAME_JEOPARDY,
        'title' => 'Jeopardy javob probasi',
        'description' => 'QA jeopardy taxtasi: sinov uchun tayyorlangan savollar.',
        'language' => 'uz',
        'grade_id' => qaGradeId(),
        'grade_ids' => [qaGradeId()],
        'subject_id' => 'other',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'board_rows' => 3,
        'point_step' => 100,
        'categories' => $categories,
        'questions' => $questions,
    ];
}

function qaTicketsPayload(): array
{
    $questions = [];

    foreach (range(1, 10) as $index) {
        $questions[] = [
            'ticket' => $index <= 5 ? 1 : 2,
            'question' => sprintf('QA-TICKETS-QUESTION-%02d', $index),
            'answer' => sprintf('QA-TICKETS-ANSWER-%02d', $index),
        ];
    }

    return [
        'game_key' => GameContentService::GAME_TICKETS,
        'title' => 'Bilet javob probasi',
        'description' => 'QA bilet to\'plami: sinov uchun tayyorlangan savollar.',
        'language' => 'uz',
        'grade_id' => qaGradeId(),
        'grade_ids' => [qaGradeId()],
        'subject_id' => 'other',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => $questions,
    ];
}

function qaGroupingPayload(): array
{
    $questions = [];

    foreach (range(1, 10) as $index) {
        $questions[] = [
            'group_key' => $index <= 5 ? 'domestic' : 'wild',
            'type' => 'text',
            'text' => sprintf('QA-ELEMENT-%02d', $index),
        ];
    }

    return [
        'game_key' => GameContentService::GAME_GROUPING,
        'title' => 'Guruhlash javob probasi',
        'description' => 'QA guruhlash to\'plami: sinov uchun savollar to\'plami.',
        'language' => 'uz',
        'grade_id' => qaGradeId(),
        'grade_ids' => [qaGradeId()],
        'subject_id' => 'other',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'groups' => [
            ['key' => 'domestic', 'name' => 'QA-GROUP-DOMESTIC', 'color' => 'emerald'],
            ['key' => 'wild', 'name' => 'QA-GROUP-WILD', 'color' => 'amber'],
        ],
        'questions' => $questions,
    ];
}

function qaMatchPairsPayload(): array
{
    return [
        'game_key' => GameContentService::GAME_MATCH_PAIRS,
        'title' => 'Juftlik javob probasi',
        'description' => 'QA juftlik to\'plami: sinov uchun savollar to\'plami.',
        'language' => 'uz',
        'grade_id' => qaGradeId(),
        'grade_ids' => [qaGradeId()],
        'subject_id' => 'other',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => array_map(fn (int $index): array => [
            'left_type' => 'text',
            'left_text' => sprintf('QA-LEFT-%02d', $index),
            'right_type' => 'text',
            'right_text' => sprintf('QA-RIGHT-%02d', $index),
        ], range(1, 10)),
    ];
}

/**
 * True when a single table row carries both values, which is what makes a
 * match-pairs row a readable answer key.
 */
function qaRowJoinsValues(string $html, string $left, string $right): bool
{
    $rows = preg_split('/<tr\b/i', $html) ?: [];
    array_shift($rows);

    foreach ($rows as $row) {
        $end = strpos($row, '</tr>');
        $row = $end === false ? $row : substr($row, 0, $end);

        if (str_contains($row, $left) && str_contains($row, $right)) {
            return true;
        }
    }

    return false;
}

it('never renders a jeopardy answer on the show page for a guest or a signed-in non-owner', function (): void {
    $owner = User::factory()->create();
    $set = qaPublicSet($owner, qaJeopardyPayload());

    foreach ([null, User::factory()->create()] as $viewer) {
        $response = ($viewer ? $this->actingAs($viewer) : $this)
            ->get('/uz/games/'.$set->uuid)
            ->assertOk();

        // The board really did render, so the missing answer below is a gate
        // rather than an empty page.
        $response->assertSee('QA-JEOPARDY-PROMPT-Tarix-1');
        $response->assertDontSee('QA-JEOPARDY-ANSWER-Tarix-1');
        $response->assertDontSee('QA-JEOPARDY-ANSWER-Biologiya-3');
    }
});

it('renders jeopardy answers on the show page for the owner only when the set is public', function (): void {
    $owner = User::factory()->create();
    $set = qaPublicSet($owner, qaJeopardyPayload());

    $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee('QA-JEOPARDY-ANSWER-Tarix-1');
});

it('withholds jeopardy answers on the show page from a content admin when the set is public', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $set = qaPublicSet($owner, qaJeopardyPayload());

    $admin = User::factory()->create();
    $admin->givePermissionTo(config('admin.permissions.content_manage'));

    $response = $this->actingAs($admin->fresh())->get('/uz/games/'.$set->uuid)->assertOk();

    $response->assertDontSee('QA-JEOPARDY-ANSWER-Tarix-1');
    $response->assertDontSee(__('games.show_answers'));
});

it('never renders a ticket answer on the show page for a guest or a signed-in non-owner', function (): void {
    $owner = User::factory()->create();
    $set = qaPublicSet($owner, qaTicketsPayload());

    foreach ([null, User::factory()->create()] as $viewer) {
        $response = ($viewer ? $this->actingAs($viewer) : $this)
            ->get('/uz/games/'.$set->uuid)
            ->assertOk();

        $response->assertSee('QA-TICKETS-QUESTION-01');
        $response->assertDontSee('QA-TICKETS-ANSWER-01');
        $response->assertDontSee('QA-TICKETS-ANSWER-10');
    }
});

it('renders ticket answers on the show page for the owner only when the set is public', function (): void {
    $owner = User::factory()->create();
    $set = qaPublicSet($owner, qaTicketsPayload());

    $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee('QA-TICKETS-ANSWER-01');
});

it('withholds ticket answers on the show page from a content admin when the set is public', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $set = qaPublicSet($owner, qaTicketsPayload());

    $admin = User::factory()->create();
    $admin->givePermissionTo(config('admin.permissions.content_manage'));

    $response = $this->actingAs($admin->fresh())->get('/uz/games/'.$set->uuid)->assertOk();

    $response->assertDontSee('QA-TICKETS-ANSWER-01');
    $response->assertDontSee(__('games.show_answers'));
});

it('never reveals the correct group on the grouping show page for a guest or a signed-in non-owner', function (): void {
    $owner = User::factory()->create();
    $set = qaPublicSet($owner, qaGroupingPayload());

    foreach ([null, User::factory()->create()] as $viewer) {
        $response = ($viewer ? $this->actingAs($viewer) : $this)
            ->get('/uz/games/'.$set->uuid)
            ->assertOk();

        // The elements are the puzzle and stay visible; the group each one
        // belongs to is the answer key and must not.
        $response->assertSee('QA-ELEMENT-01');
        $response->assertDontSee('QA-GROUP-DOMESTIC');
        $response->assertDontSee('QA-GROUP-WILD');
    }
});

it('reveals the correct group on the grouping show page for the owner only when the set is public', function (): void {
    $owner = User::factory()->create();
    $set = qaPublicSet($owner, qaGroupingPayload());

    $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertSee('QA-GROUP-DOMESTIC')
        ->assertSee('QA-GROUP-WILD');
});

it('withholds grouping answer labels on the show page from a content admin when the set is public', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $set = qaPublicSet($owner, qaGroupingPayload());

    $admin = User::factory()->create();
    $admin->givePermissionTo(config('admin.permissions.content_manage'));

    $response = $this->actingAs($admin->fresh())->get('/uz/games/'.$set->uuid)->assertOk();

    $response->assertDontSee('QA-GROUP-DOMESTIC');
    $response->assertDontSee('QA-GROUP-WILD');
    $response->assertDontSee(__('games.show_answers'));
});

it('never joins a match pair into one row on the show page for a guest or a signed-in non-owner', function (): void {
    $owner = User::factory()->create();
    $set = qaPublicSet($owner, qaMatchPairsPayload());

    foreach ([null, User::factory()->create()] as $viewer) {
        $html = (string) ($viewer ? $this->actingAs($viewer) : $this)
            ->get('/uz/games/'.$set->uuid)
            ->assertOk()
            ->getContent();

        // Both sides stay on the page: the values are not the secret, the
        // correspondence between them is.
        expect($html)->toContain('QA-LEFT-01');
        expect($html)->toContain('QA-RIGHT-01');

        expect(qaRowJoinsValues($html, 'QA-LEFT-01', 'QA-RIGHT-01'))->toBeFalse();
        expect(qaRowJoinsValues($html, 'QA-LEFT-07', 'QA-RIGHT-07'))->toBeFalse();
    }
});

it('joins each match pair into one row on the show page for the owner only when the set is public', function (): void {
    $owner = User::factory()->create();
    $set = qaPublicSet($owner, qaMatchPairsPayload());

    $html = (string) $this->actingAs($owner)
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect(qaRowJoinsValues($html, 'QA-LEFT-01', 'QA-RIGHT-01'))->toBeTrue();
    expect(qaRowJoinsValues($html, 'QA-LEFT-07', 'QA-RIGHT-07'))->toBeTrue();
});

it('does not join match pairs on the show page for a content admin when the set is public', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $set = qaPublicSet($owner, qaMatchPairsPayload());

    $admin = User::factory()->create();
    $admin->givePermissionTo(config('admin.permissions.content_manage'));

    $html = (string) $this->actingAs($admin->fresh())
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect(qaRowJoinsValues($html, 'QA-LEFT-01', 'QA-RIGHT-01'))->toBeFalse();
    expect(str_contains($html, __('games.show_answers')))->toBeFalse();
});
