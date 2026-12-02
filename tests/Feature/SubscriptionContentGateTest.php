<?php

use App\Enums\SubscriptionStatus;
use App\Models\ContentSet;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\SubscriptionReminderService;
use App\Services\Games\GameContentService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Cache::flush();
});

function lapsedSubscriptionFor(User $user, string $planCode): Subscription
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();
    $past = now()->copy()->subMonths(2);

    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => $planCode === 'free' ? 'free' : 'payment',
        'starts_at' => $past,
        'ends_at' => $past->copy()->addMonth(),
        'current_period_starts_at' => $past,
        'current_period_ends_at' => $past->copy()->addMonth(),
    ]);
}

it('opens the game builder again once the elapsed free grant resumes', function (): void {
    $user = User::factory()->create();
    $free = lapsedSubscriptionFor($user, 'free');
    $anchor = $free->current_period_starts_at->format('Y-m-d H:i:s');

    $this->actingAs($user)->get('/uz/games/create')->assertOk();

    // The resume must not mint a replacement subscription, and the anchor the
    // usage buckets are keyed on must not move with the window.
    expect($user->subscriptions()->count())->toBe(1)
        ->and($free->refresh()->current_period_starts_at->format('Y-m-d H:i:s'))->toBe($anchor)
        ->and($free->current_period_ends_at->greaterThan(now()))->toBeTrue();
});

it('drops a lapsed paid subscriber to free instead of locking them out', function (): void {
    $user = User::factory()->create();
    lapsedSubscriptionFor($user, 'plus');

    $this->actingAs($user)->get('/uz/games/create')->assertOk();

    expect($user->activeSubscription()->with('plan')->first()?->plan?->code)->toBe('free');
});

it('lets the owner edit an existing set again once the elapsed free grant resumes', function (): void {
    $user = User::factory()->create();
    lapsedSubscriptionFor($user, 'plus');
    $free = lapsedSubscriptionFor($user, 'free');

    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $user->getKey(),
        'type' => GameContentService::SET_TYPE,
        'title' => 'Eski toplam',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'status' => 'published',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    $this->actingAs($user)->get('/uz/games/'.$set->uuid.'/edit')->assertOk();

    // The paid row keeps its own history: only the free grant is re-opened.
    expect($user->subscriptions()->count())->toBe(2)
        ->and($user->activeSubscription()->first()?->id)->toBe($free->getKey());
});

it('keeps playing and viewing open to a lapsed owner', function (): void {
    $user = User::factory()->create();
    lapsedSubscriptionFor($user, 'plus');
    lapsedSubscriptionFor($user, 'free');

    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $user->getKey(),
        'type' => GameContentService::SET_TYPE,
        'title' => 'Eski toplam',
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    // Students open a shared link without an account, so play never gates on billing.
    $this->actingAs($user)->get('/uz/games/'.$set->uuid)->assertOk();
    $this->get('/uz/games/'.$set->uuid)->assertOk();
});

it('lets an active subscriber through the gate', function (): void {
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    $this->actingAs($user)->get('/uz/games/create')->assertOk();
});

it('never warns a free grant about an expiry it does not have', function (): void {
    $user = User::factory()->create(['locale' => 'uz']);
    $free = Plan::query()->where('code', 'free')->firstOrFail();
    $paidUser = User::factory()->create(['locale' => 'uz']);
    $paid = Plan::query()->where('code', 'plus')->firstOrFail();

    foreach ([[$user, $free, 'free'], [$paidUser, $paid, 'payment']] as [$owner, $plan, $source]) {
        Subscription::query()->create([
            'user_id' => $owner->getKey(),
            'plan_id' => $plan->getKey(),
            'status' => SubscriptionStatus::Active->value,
            'source' => $source,
            'starts_at' => now()->subDays(27),
            'ends_at' => now()->addDays(3),
            'current_period_starts_at' => now()->subDays(27),
            'current_period_ends_at' => now()->addDays(3),
        ]);
    }

    expect(app(SubscriptionReminderService::class)->sendDueReminders())->toBe(1);

    $recipients = NotificationRecipient::query()->pluck('user_id')->all();

    expect($recipients)->toBe([$paidUser->getKey()])
        ->and(Notification::query()->latest('id')->first()?->message_key)
        ->toBe('notifications.billing.subscription_expiring_message');
});

it('still tells a paid subscriber to renew', function (): void {
    $user = User::factory()->create(['locale' => 'uz']);
    $plan = Plan::query()->where('code', 'vip')->firstOrFail();

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subMonths(11),
        'ends_at' => now()->addDays(3),
        'current_period_starts_at' => now()->subMonths(11),
        'current_period_ends_at' => now()->addDays(3),
    ]);

    app(SubscriptionReminderService::class)->sendDueReminders();

    $notification = Notification::query()->latest('id')->first();

    expect($notification)->not->toBeNull()
        ->and($notification->message_key)->toBe('notifications.billing.subscription_expiring_message');
});

function contentSetFor(User $user, string $visibility = GameContentService::VISIBILITY_PRIVATE): ContentSet
{
    return ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $user->getKey(),
        'type' => GameContentService::SET_TYPE,
        'title' => 'Eski toplam',
        'description' => 'Eski tavsif',
        'visibility' => $visibility,
        'status' => 'published',
        'items_count' => 12,
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);
}

/**
 * A refunded purchase is returned to the free plan as a terminal row, so the account
 * holds no entitlement and no further free grant is due to it.
 */
function userWithoutEntitlement(): User
{
    $user = User::factory()->create();
    $free = Plan::query()->where('code', 'free')->firstOrFail();

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $free->getKey(),
        'status' => SubscriptionStatus::Refunded->value,
        'source' => 'payment',
        'starts_at' => now()->copy()->subMonths(2),
        'ends_at' => now(),
        'current_period_starts_at' => now()->copy()->subMonths(2),
        'current_period_ends_at' => now(),
    ]);

    return $user;
}

it('refuses every content mutation path for an account with no active subscription and leaves visibility open', function (): void {
    $user = userWithoutEntitlement();
    $set = contentSetFor($user, GameContentService::VISIBILITY_PUBLIC);
    $subject = OnlineQuizSubject::query()->create([
        'user_id' => $user->getKey(),
        'name' => 'Eski mavzu',
        'slug' => 'eski-mavzu-'.Str::random(6),
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'config' => [],
        'is_active' => true,
    ]);
    $question = OnlineQuizQuestion::query()->create([
        'subject_id' => $subject->getKey(),
        'question_text' => 'Poytaxt qaysi shahar?',
        'option_a' => 'Toshkent',
        'option_b' => 'Samarqand',
        'option_c' => 'Buxoro',
        'option_d' => 'Xiva',
        'correct_option' => 0,
    ]);

    $this->actingAs($user)
        ->putJson('/uz/games/'.$set->uuid, ['title' => 'Yangi sarlavha'])
        ->assertStatus(402)
        ->assertJson(['message' => __('billing.subscription_required')]);

    $this->actingAs($user)
        ->patchJson('/uz/games/'.$set->uuid.'/meta', ['title' => 'Yangi sarlavha'])
        ->assertStatus(402)
        ->assertJson(['message' => __('billing.subscription_required')]);

    $this->actingAs($user)
        ->delete('/uz/games/online-quiz/subjects/'.$subject->getKey().'/questions/'.$question->getKey())
        ->assertRedirect()
        ->assertSessionHas('error', __('billing.subscription_required'));

    $this->actingAs($user)
        ->patchJson('/uz/games/'.$set->uuid.'/visibility', ['visibility' => GameContentService::VISIBILITY_PRIVATE])
        ->assertOk();

    expect($set->fresh()->title)->toBe('Eski toplam')
        ->and(OnlineQuizQuestion::query()->whereKey($question->getKey())->exists())->toBeTrue()
        ->and($set->fresh()->visibility)->toBe(GameContentService::VISIBILITY_PRIVATE);
});
