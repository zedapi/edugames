<?php

use App\Models\Plan;
use App\Models\SavedItem;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
});

function uuidRoutesMaterialPlan(User $user): void
{
    $plan = Plan::query()->create([
        'code' => 'uuid-routes-test',
        'name' => 'Uuid routes test',
        'price_minor' => 0,
        'currency' => 'UZS',
        'billing_period' => 'test',
        'duration_months' => 1,
        'is_public' => false,
        'is_active' => true,
        'is_recommended' => false,
        'sort_order' => 1,
    ]);

    $plan->features()->create(['feature_key' => 'worksheet', 'limit_value' => 20, 'unlimited' => false, 'period' => 'monthly']);

    Subscription::query()->create([
        'user_id' => $user->id,
        'plan_id' => $plan->id,
        'status' => 'active',
        'source' => 'test',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);
}

it('shows only the owners saved material by uuid', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $item = SavedItem::query()->create([
        'user_id' => $owner->id,
        'item_type' => 'crossword',
        'title' => 'Cars',
        'payload' => ['version' => 3, 'data' => ['grid' => ['width' => 1, 'height' => 1, 'cells' => [['A']], 'words' => []], 'metadata' => ['topic' => 'Cars']]],
        'metadata' => ['topic' => 'Cars'],
    ]);

    $this->actingAs($owner)->get('/uz/materials/crossword/'.$item->uuid)->assertOk();
    $this->actingAs($other)->get('/uz/materials/crossword/'.$item->uuid)->assertNotFound();
});

it('stores material and returns a uuid view url', function (): void {
    $user = User::factory()->create();
    uuidRoutesMaterialPlan($user);

    $response = $this->actingAs($user)->postJson('/api/v1/materials/saved-items', [
        'item_type' => 'worksheet',
        'title' => 'Math',
        'payload' => [
            'version' => 1,
            'data' => [
                'config' => ['operation' => 'addition'],
                'problems' => [],
                'metadata' => ['topic' => 'Math'],
            ],
        ],
    ]);

    $response->assertOk()
        ->assertJsonPath('data.type', 'worksheet')
        ->assertJsonStructure(['data' => ['uuid', 'view_url'], 'view_url']);
});

it('sends a legacy saved crossword link to the canonical uuid route', function () {
    $user = User::factory()->create();

    $item = SavedItem::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->getKey(),
        'item_type' => 'crossword',
        'title' => 'Eski havola krossvordi',
        'visibility' => SavedItem::VISIBILITY_PRIVATE,
        'status' => SavedItem::STATUS_PUBLISHED,
        'payload' => ['data' => ['grid' => ['width' => 3, 'height' => 3, 'cells' => [['G', 'A', 'P']], 'words' => []]]],
        'metadata' => [],
    ]);

    $this->actingAs($user)
        ->get('/uz/materials/crossword?saved='.$item->getKey())
        ->assertRedirect('/uz/materials/crossword/'.$item->uuid);
});
