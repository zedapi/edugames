<?php

use App\Models\ContentSet;
use App\Models\OnlineQuizSubject;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\ContentFreeze;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use App\Support\Localization;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    $this->seed(PlansSeeder::class);
    config()->set('plans.game_set_enforced', true);
});

/**
 * `created_at` is forced after insert and deliberately runs against the id order:
 * the newest set holds the lowest id, so a rank that read `id` instead of
 * `created_at` would keep the wrong set editable and the assertions below would
 * fail. That inversion is what makes the owner's rule observable.
 */
function freezeSet(User $owner, string $gameKey, string $title, int $daysOld): ContentSet
{
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => $title,
        'type' => GameContentService::SET_TYPE,
        'visibility' => 'private',
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => $gameKey],
    ]);

    $set->forceFill(['created_at' => now()->subDays($daysOld)])->save();

    return $set->fresh();
}

function freezeFixture(User $owner): array
{
    // ids ascend 1,2,3 while created_at descends: newest first, oldest last.
    $newest = freezeSet($owner, GameContentService::GAME_TUG_OF_WAR, 'Eng yangi', 0);
    $oldest = freezeSet($owner, GameContentService::GAME_TUG_OF_WAR, 'Eng eski', 30);
    $middle = freezeSet($owner, GameContentService::GAME_TUG_OF_WAR, 'O\'rtadagi', 15);

    return [$newest, $middle, $oldest];
}

it('keeps the newest set editable and freezes the rest once the allowance is spent', function (): void {
    $owner = User::factory()->create();
    [$newest, $middle, $oldest] = freezeFixture($owner);

    $this->actingAs($owner)
        ->get('/uz/games/'.$newest->uuid.'/edit')
        ->assertOk();

    foreach ([$middle, $oldest] as $frozen) {
        $this->actingAs($owner)
            ->get('/uz/games/'.$frozen->uuid.'/edit')
            ->assertForbidden();
    }
});

it('refuses every write path on a frozen set', function (): void {
    $owner = User::factory()->create();
    [, , $oldest] = freezeFixture($owner);

    $this->actingAs($owner)
        ->patch('/uz/games/'.$oldest->uuid.'/meta', ['title' => 'Yangi nom', 'description' => 'Tavsif'])
        ->assertForbidden();

    $this->actingAs($owner)
        ->put('/uz/games/'.$oldest->uuid, ['title' => 'Yangi nom'])
        ->assertForbidden();
});

/**
 * O-75 and O-77(d): the freeze takes editing and nothing else. A set the owner
 * can neither hide nor delete would be a lock-in, not a limit.
 */
it('leaves reading, the visibility toggle and deletion open on a frozen set', function (): void {
    $owner = User::factory()->create();
    [, , $oldest] = freezeFixture($owner);

    $this->actingAs($owner)->get('/uz/games/'.$oldest->uuid)->assertOk();

    $oldest->forceFill(['visibility' => 'public'])->save();

    $this->actingAs($owner)
        ->patchJson('/uz/games/'.$oldest->uuid.'/visibility', ['visibility' => 'private'])
        ->assertOk();

    expect($oldest->fresh()->visibility)->toBe('private');

    $this->actingAs($owner)
        ->delete('/uz/games/'.$oldest->uuid)
        ->assertRedirect();

    expect(ContentSet::query()->whereKey($oldest->getKey())->exists())->toBeFalse();
});

it('freezes nothing for an account the quota does not meter', function (): void {
    $owner = User::factory()->create();
    [, , $oldest] = freezeFixture($owner);

    // The grant is minted lazily, so it must exist before the grandfather flag
    // can be written onto it.
    app(FreeSubscriptionService::class)->ensure($owner);

    expect(Subscription::query()->where('user_id', $owner->getKey())
        ->update(['legacy_unlimited_game_sets' => true]))->toBe(1);

    $this->actingAs($owner)
        ->get('/uz/games/'.$oldest->uuid.'/edit')
        ->assertOk();
});

/**
 * Each surface holds its own allowance, so a spent tug-of-war bucket may not
 * reach a set created for another game.
 */
it('counts the allowance per surface', function (): void {
    $owner = User::factory()->create();
    freezeFixture($owner);
    $baraban = freezeSet($owner, GameContentService::GAME_BARABAN, 'Baraban', 20);

    $this->actingAs($owner)
        ->get('/uz/games/'.$baraban->uuid.'/edit')
        ->assertOk();
});

it('freezes an online-quiz subject beyond the allowance and keeps its visibility toggle open', function (): void {
    $owner = User::factory()->create();

    $newest = OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => 'Eng yangi mavzu',
        'slug' => 'eng-yangi-mavzu',
        'language' => 'uz',
        'visibility' => 'private',
    ]);
    $oldest = OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => 'Eng eski mavzu',
        'slug' => 'eng-eski-mavzu',
        'language' => 'uz',
        'visibility' => 'private',
    ]);
    $oldest->forceFill(['created_at' => now()->subDays(30)])->save();

    $this->actingAs($owner)
        ->get('/uz/games/online-quiz/subjects/'.$newest->getKey().'/edit')
        ->assertOk();

    $this->actingAs($owner)
        ->get('/uz/games/online-quiz/subjects/'.$oldest->getKey().'/edit')
        ->assertForbidden();

    $oldest->forceFill(['visibility' => 'public'])->save();

    $this->actingAs($owner)
        ->patchJson('/uz/games/online-quiz/subjects/'.$oldest->getKey().'/visibility', ['visibility' => 'private'])
        ->assertOk();

    expect($oldest->fresh()->visibility)->toBe('private');
});

/**
 * The owner has to be able to see the state and the way out of it, so the hub
 * card carries the badge, keeps both edit entries visible but disabled, and
 * names the reason with a link to the plans.
 */
it('marks a frozen card read-only and offers the way back', function (): void {
    $owner = User::factory()->create();
    [$newest, , $oldest] = freezeFixture($owner);
    $oldest->forceFill(['visibility' => 'public'])->save();
    $newest->forceFill(['visibility' => 'public'])->save();

    $html = $this->actingAs($owner)->get('/uz/games/tug-of-war?tab=me')->assertOk()->getContent();

    expect($html)
        ->toContain(e(__('games.frozen.badge')))
        ->toContain(e(__('games.frozen.reason')))
        ->toContain(e(__('games.frozen.cta')))
        // The disabled entry is what tells the owner the action still exists.
        ->toContain('cursor-not-allowed')
        // The editable set keeps a live link, so the page is not frozen wholesale.
        ->toContain(Localization::path('/games/'.$newest->uuid.'/edit'))
        ->not->toContain(Localization::path('/games/'.$oldest->uuid.'/edit'));
});

/**
 * REG-02: a frozen set reached by direct navigation used to refuse with a bare
 * 403. The reason is owner-only — a stranger on the same route learns nothing
 * about whose plan lapsed.
 */
it('names the reason on a frozen set and withholds it from a stranger', function (): void {
    $owner = User::factory()->create();
    [, , $oldest] = freezeFixture($owner);

    $this->actingAs($owner)
        ->get('/uz/games/'.$oldest->uuid.'/edit')
        ->assertForbidden()
        ->assertSee(__('games.frozen.reason', [], 'uz'));

    $this->actingAs(User::factory()->create())
        ->get('/uz/games/'.$oldest->uuid.'/edit')
        ->assertForbidden()
        ->assertDontSee(__('games.frozen.reason', [], 'uz'));
});

/**
 * O-77(b): a paid plan applies its limits for its period; the read-only state is the free
 * fallback (O-77(c)/(d)). A subscriber holding more sets than the plan's per-period allowance
 * keeps every one of them editable while the plan is live.
 */
it('never freezes the sets of an account on a paid plan', function (): void {
    $owner = User::factory()->create();
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $limit = (int) PlanFeature::query()
        ->where('plan_id', $plus->getKey())
        ->where('feature_key', GameSetQuota::FEATURE)
        ->value('limit_value');

    Subscription::query()->create([
        'user_id' => $owner->getKey(),
        'plan_id' => $plus->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subDays(10),
        'ends_at' => now()->addDays(20),
        'current_period_starts_at' => now()->subDays(10),
        'current_period_ends_at' => now()->addDays(20),
    ]);

    $oldest = freezeSet($owner, GameContentService::GAME_TUG_OF_WAR, 'Eng eski', 400);

    foreach (range(1, $limit) as $index) {
        freezeSet($owner, GameContentService::GAME_TUG_OF_WAR, 'Set '.$index, $limit - $index);
    }

    $this->actingAs($owner)
        ->get('/uz/games/'.$oldest->uuid.'/edit')
        ->assertOk();

    $subject = OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => 'Eng eski fan',
        'slug' => 'eng-eski-fan',
        'visibility' => 'private',
    ]);
    $subject->forceFill(['created_at' => now()->subDays(400)])->save();

    foreach (range(1, $limit) as $index) {
        OnlineQuizSubject::query()->create([
            'user_id' => $owner->getKey(),
            'name' => 'Fan '.$index,
            'slug' => 'fan-'.$index,
            'visibility' => 'private',
        ]);
    }

    expect(app(ContentFreeze::class)->subjectFrozen($owner->fresh(), $subject->fresh()))->toBeFalse();
});
