<?php

use App\Enums\SubscriptionStatus;
use App\Models\SavedItem;
use App\Models\User;
use App\Services\Auth\UserAuthService;
use App\Services\Legal\ConsentContext;
use App\Services\Materials\MaterialUsageService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

// A consent act seals itself against the published archive, which is a deploy step (G-27),
// so every case that takes consent holds the rows production holds before the first account.
beforeEach(fn () => publishLegalArchive());

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    $this->withHeaders(trustedBrowserContextHeaders());
});

function savedItemsGateUser(string $suffix = 'a'): User
{
    return app(UserAuthService::class)->createPasswordUser([
        'name' => 'Saved Gate',
        'username' => 'savedgate'.$suffix,
        'email' => 'savedgate'.$suffix.'@example.com',
        'password' => 'Str0ngPass!',
    ], new ConsentContext('registration', 'uz'));
}

/**
 * A refunded purchase is returned to the free plan as a terminal row: the free grant
 * does not expire, so an ended entitlement is the state that leaves an account with
 * none at all.
 */
function savedItemsGateEndEntitlement(User $user): void
{
    $subscription = $user->activeSubscription()->firstOrFail();
    $subscription->forceFill([
        'status' => SubscriptionStatus::Refunded->value,
        'current_period_ends_at' => now()->subDay(),
        'ends_at' => now()->subDay(),
    ])->save();
    $user->unsetRelation('activeSubscription');
}

function savedItemsGateWorksheetBody(): array
{
    return [
        'item_type' => 'worksheet',
        'title' => 'Qoshish mashqi',
        'payload' => [
            'version' => 1,
            'data' => [
                'config' => ['operation' => 'addition'],
                'problems' => [],
                'metadata' => ['topic' => 'Qoshish'],
            ],
        ],
    ];
}

function savedItemsGateCrossword(User $user, string $title = 'Krossvord'): SavedItem
{
    return SavedItem::query()->create([
        'user_id' => $user->id,
        'item_type' => 'crossword',
        'visibility' => SavedItem::VISIBILITY_PRIVATE,
        'status' => SavedItem::STATUS_DRAFT,
        'title' => $title,
        'payload' => [
            'version' => 3,
            'data' => [
                'grid' => ['width' => 3, 'height' => 3, 'cells' => [['G', 'A', 'P']], 'words' => []],
                'metadata' => ['topic' => $title],
            ],
        ],
        'metadata' => ['topic' => $title],
    ]);
}

it('refuses a saved-item store with no active subscription', function (): void {
    $user = savedItemsGateUser();
    savedItemsGateEndEntitlement($user);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', savedItemsGateWorksheetBody())
        ->assertStatus(402)
        ->assertJsonPath('message', __('billing.subscription_required'));

    expect(SavedItem::query()->where('user_id', $user->id)->count())->toBe(0);
});

it('refuses a saved-item store once the worksheet quota is exhausted', function (): void {
    $user = savedItemsGateUser();
    $usage = app(MaterialUsageService::class);

    foreach (range(1, 10) as $ignored) {
        $usage->consume($user, 'worksheet');
    }

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', savedItemsGateWorksheetBody())
        ->assertStatus(422)
        ->assertJsonPath('message', __('materials.errors.limit_reached'));

    $user->unsetRelation('activeSubscription');

    expect(SavedItem::query()->where('user_id', $user->id)->count())->toBe(0)
        ->and($usage->snapshot($user, 'worksheet')['used'])->toBe(10);
});

it('stores a saved item for an entitled user and charges the quota once', function (): void {
    $user = savedItemsGateUser();

    $created = $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', savedItemsGateWorksheetBody())
        ->assertOk()
        ->json('data');

    $usage = app(MaterialUsageService::class);

    expect(SavedItem::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and($usage->snapshot($user, 'worksheet')['used'])->toBe(1);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', array_merge(savedItemsGateWorksheetBody(), [
            'saved_uuid' => $created['uuid'],
            'title' => 'Qoshish mashqi yangilandi',
        ]))
        ->assertOk()
        ->assertJsonPath('data.uuid', $created['uuid']);

    $user->unsetRelation('activeSubscription');

    expect(SavedItem::query()->where('user_id', $user->id)->count())->toBe(1)
        ->and($usage->snapshot($user, 'worksheet')['used'])->toBe(1);
});

it('refuses a bulk duplicate with no active subscription', function (): void {
    $user = savedItemsGateUser();
    $item = savedItemsGateCrossword($user);
    savedItemsGateEndEntitlement($user);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items/bulk', [
            'action' => 'duplicate',
            'selection_scope' => 'items',
            'uuids' => [$item->uuid],
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', __('materials.errors.limit_reached'));

    expect(SavedItem::query()->where('user_id', $user->id)->count())->toBe(1);
});

it('refuses the whole bulk duplicate when the quota cannot cover every clone', function (): void {
    $user = savedItemsGateUser();
    $first = savedItemsGateCrossword($user, 'Birinchi');
    $second = savedItemsGateCrossword($user, 'Ikkinchi');

    $usage = app(MaterialUsageService::class);
    $usage->consume($user, 'crossword');
    $usage->consume($user, 'crossword');

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items/bulk', [
            'action' => 'duplicate',
            'selection_scope' => 'items',
            'uuids' => [$first->uuid, $second->uuid],
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', __('materials.errors.limit_reached'));

    $user->unsetRelation('activeSubscription');

    expect(SavedItem::query()->where('user_id', $user->id)->count())->toBe(2)
        ->and($usage->snapshot($user, 'crossword')['used'])->toBe(2);
});

it('answers a database failure on store with the generic 500 and rolls the quota back', function (): void {
    $user = savedItemsGateUser();

    $this->mock(\App\Services\Materials\SavedMaterialService::class)
        ->shouldReceive('save')
        ->once()
        ->andThrow(new \Illuminate\Database\QueryException(
            'sqlite',
            'insert into "saved_items" ("title") values (?)',
            [],
            new RuntimeException('UNIQUE constraint failed: feature_usages.period'),
        ));

    $response = $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items', savedItemsGateWorksheetBody())
        ->assertStatus(500)
        ->assertJsonPath('message', __('materials.errors.unexpected'));

    expect($response->getContent())->not->toContain('saved_items')
        ->and($response->getContent())->not->toContain('UNIQUE constraint');

    $user->unsetRelation('activeSubscription');

    expect(app(MaterialUsageService::class)->snapshot($user, 'worksheet')['used'])->toBe(0);
});

it('reverts every already-charged clone when the quota runs out mid-batch', function (): void {
    $user = savedItemsGateUser();
    $items = [
        savedItemsGateCrossword($user, 'Birinchi'),
        savedItemsGateCrossword($user, 'Ikkinchi'),
        savedItemsGateCrossword($user, 'Uchinchi'),
    ];

    $usage = app(MaterialUsageService::class);
    $usage->consume($user, 'crossword');

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items/bulk', [
            'action' => 'duplicate',
            'selection_scope' => 'items',
            'uuids' => array_map(fn (SavedItem $item): string => $item->uuid, $items),
        ])
        ->assertStatus(422)
        ->assertJsonPath('message', __('materials.errors.limit_reached'));

    $user->unsetRelation('activeSubscription');

    expect(SavedItem::query()->where('user_id', $user->id)->count())->toBe(3)
        ->and($usage->snapshot($user, 'crossword')['used'])->toBe(1);
});

it('duplicates and meters each clone for an entitled user', function (): void {
    $user = savedItemsGateUser();
    $item = savedItemsGateCrossword($user);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items/bulk', [
            'action' => 'duplicate',
            'selection_scope' => 'items',
            'uuids' => [$item->uuid],
        ])
        ->assertOk()
        ->assertJsonPath('affected', 1);

    $usage = app(MaterialUsageService::class);

    expect(SavedItem::query()->where('user_id', $user->id)->count())->toBe(2)
        ->and($usage->snapshot($user, 'crossword')['used'])->toBe(1);
});
