<?php

use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\SavedItem;
use App\Models\SavedItemShareLink;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Materials\MaterialUsageService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withHeaders(trustedBrowserContextHeaders());
});

function createSavedMaterial(User $user, array $overrides = []): SavedItem
{
    $type = $overrides['item_type'] ?? 'crossword';
    $topic = $overrides['topic'] ?? 'Geometry';

    return SavedItem::query()->create(array_merge([
        'user_id' => $user->id,
        'item_type' => $type,
        'visibility' => SavedItem::VISIBILITY_PRIVATE,
        'status' => SavedItem::STATUS_DRAFT,
        'folder' => null,
        'tags' => [],
        'title' => 'Saved material',
        'payload' => [
            'version' => 1,
            'data' => [
                'metadata' => [
                    'topic' => $topic,
                ],
            ],
        ],
        'metadata' => [
            'topic' => $topic,
            'subject' => $overrides['subject_name'] ?? 'Math',
            'grade' => $overrides['grade_label'] ?? '5',
            'language' => $overrides['language'] ?? 'uz',
        ],
        'subject_name' => $overrides['subject_name'] ?? 'Math',
        'grade_label' => $overrides['grade_label'] ?? '5',
        'language' => $overrides['language'] ?? 'uz',
        'views_count' => $overrides['views_count'] ?? 0,
        'last_opened_at' => $overrides['last_opened_at'] ?? null,
        'published_at' => $overrides['published_at'] ?? null,
        'archived_at' => $overrides['archived_at'] ?? null,
    ], $overrides));
}

/**
 * A crossword carrying enough words to clear the "public needs :min items"
 * gate, so visibility tests exercise the real publish path instead of being
 * rejected for having an empty grid.
 */
function createPublishableSavedMaterial(User $user, array $overrides = []): SavedItem
{
    $words = array_map(fn (int $i): array => [
        'number' => $i,
        'direction' => 'across',
        'x' => 0,
        'y' => $i,
        'word' => 'WORD'.$i,
        'clue' => 'Clue '.$i,
        'length' => 5,
    ], range(1, GameContentService::PUBLIC_MIN_ITEMS));

    return createSavedMaterial($user, array_merge([
        'payload' => [
            'version' => 1,
            'data' => [
                'metadata' => ['topic' => 'Geometry'],
                'grid' => ['width' => 5, 'height' => 5, 'cells' => [], 'words' => $words],
            ],
        ],
    ], $overrides));
}

function spreadUpdatedAtAcrossChunkBoundary(User $user, int $olderCount): void
{
    $ids = SavedItem::query()->where('user_id', $user->id)->orderBy('id')->pluck('id')->all();

    expect($olderCount)->toBeGreaterThan(0)
        ->and($olderCount)->toBeLessThan(count($ids));

    DB::table('saved_items')
        ->whereIn('id', array_slice($ids, 0, $olderCount))
        ->update(['updated_at' => now()->subSeconds(5)]);

    DB::table('saved_items')
        ->whereIn('id', array_slice($ids, $olderCount))
        ->update(['updated_at' => now()->subSeconds(4)]);
}

it('returns saved materials dashboard data with filters and pagination', function (): void {
    $user = User::factory()->create(['name' => 'Owner']);
    $other = User::factory()->create();

    createSavedMaterial($user, [
        'title' => 'Geometry master',
        'item_type' => 'worksheet',
        'visibility' => SavedItem::VISIBILITY_PUBLIC,
        'status' => SavedItem::STATUS_PUBLISHED,
        'subject_name' => 'Geometry',
        'grade_label' => '6',
        'folder' => 'Assessments',
        'views_count' => 5,
        'tags' => ['geometry', 'grade-6'],
        'published_at' => now(),
    ]);

    createSavedMaterial($user, [
        'title' => 'Draft algebra',
        'item_type' => 'crossword',
        'subject_name' => 'Algebra',
        'folder' => 'Drafts',
    ]);

    createSavedMaterial($other, [
        'title' => 'Other owner item',
        'visibility' => SavedItem::VISIBILITY_PUBLIC,
        'status' => SavedItem::STATUS_PUBLISHED,
        'subject_name' => 'Geometry',
    ]);

    $response = $this->actingAs($user)
        ->getJson('/api/v1/materials/saved-items?visibility=public&status=published&search=Geometry&per_page=10', browserApiHeaders())
        ->assertOk()
        ->assertJsonPath('meta.pagination.total', 1)
        ->assertJsonPath('meta.filters.visibility', 'public')
        ->assertJsonPath('data.0.title', 'Geometry master')
        ->assertJsonPath('data.0.visibility', 'public')
        ->assertJsonPath('data.0.status', 'published')
        ->assertJsonPath('data.0.author.name', 'Owner');

    expect(array_key_exists('payload', $response->json('data.0')))->toBeFalse();
});

it('renders the saved materials dashboard page', function (): void {
    $user = User::factory()->create();

    createSavedMaterial($user, ['title' => 'Visible in dashboard']);

    $this->actingAs($user)
        ->get('/uz/materials/saved')
        ->assertOk()
        ->assertSee('materials-saved-shell', false)
        ->assertSee(__('materials.saved_title'), false)
        ->assertSee('Visible in dashboard', false);
});

it('serves saved materials as a fragment for client-side tab switching', function (): void {
    $user = User::factory()->create();

    createSavedMaterial($user, ['title' => 'Saved fragment']);

    $this->actingAs($user)
        ->get('/uz/materials/saved?panel=1')
        ->assertOk()
        ->assertSee('data-materials-panel="mine"', false)
        ->assertSee('Saved fragment', false)
        ->assertDontSee('<!doctype html>', false);
});

it('renders the saved materials page with localized headings', function (string $locale, string $heading): void {
    $user = User::factory()->create();

    createSavedMaterial($user, ['title' => 'Visible in dashboard']);

    $this->actingAs($user)
        ->get('/'.$locale.'/materials/saved')
        ->assertOk()
        ->assertSee($heading, false);
})->with([
    ['en', 'Saved materials'],
    ['ru', 'Сохранённые материалы'],
    ['de', 'Gespeicherte Materialien'],
    ['es', 'Materiales guardados'],
]);

it('renders localized saved materials pages without mojibake characters', function (string $locale): void {
    $user = User::factory()->create();

    createSavedMaterial($user, ['title' => 'Visible in dashboard']);

    $response = $this->actingAs($user)->get('/'.$locale.'/materials/saved');

    $response->assertOk();

    expect($response->getContent())
        ->not->toContain('�')
        ->not->toContain('пїЅ')
        ->not->toContain('вЂ');
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('updates a saved material title and visibility without touching foreign records', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $owned = createPublishableSavedMaterial($user, ['title' => 'Old title']);
    $foreign = createSavedMaterial($other, ['title' => 'Other title']);

    $response = $this->actingAs($user)
        ->patchJson('/api/v1/materials/saved-items/'.$owned->uuid, [
            'title' => 'New title',
            'visibility' => SavedItem::VISIBILITY_PUBLIC,
        ])
        ->assertOk()
        ->assertJsonPath('data.title', 'New title')
        ->assertJsonPath('data.visibility', 'public');

    expect($response->json('data'))->toBe([
        'uuid' => (string) $owned->uuid,
        'title' => 'New title',
        'visibility' => 'public',
        'updated_at' => $owned->fresh()?->updated_at?->toIso8601String(),
        'updated_at_label' => $owned->fresh()?->updated_at?->format('d.m.Y H:i'),
    ]);

    $owned->refresh();
    $foreign->refresh();

    expect($owned->title)->toBe('New title')
        ->and($owned->visibility)->toBe(SavedItem::VISIBILITY_PUBLIC)
        ->and($foreign->title)->toBe('Other title')
        ->and($foreign->visibility)->toBe(SavedItem::VISIBILITY_PRIVATE);
});

it('rejects publishing a material that has too few items instead of silently keeping it private', function (): void {
    $user = User::factory()->create();
    // An empty crossword can never satisfy the public gate.
    $empty = createSavedMaterial($user, ['title' => 'Empty crossword']);

    $this->actingAs($user)
        ->patchJson('/api/v1/materials/saved-items/'.$empty->uuid, [
            'visibility' => SavedItem::VISIBILITY_PUBLIC,
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('visibility');

    expect($empty->fresh()?->visibility)->toBe(SavedItem::VISIBILITY_PRIVATE);
});

it('applies bulk visibility and metadata actions only to the owners items', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $first = createPublishableSavedMaterial($user, ['title' => 'Private worksheet']);
    $second = createPublishableSavedMaterial($user, ['title' => 'Private crossword']);
    $foreign = createPublishableSavedMaterial($other, ['title' => 'Other user material']);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items/bulk', [
            'action' => 'make_public',
            'selection_scope' => 'items',
            'uuids' => [$first->uuid, $second->uuid, $foreign->uuid],
        ])
        ->assertOk()
        ->assertJsonPath('affected', 2);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items/bulk', [
            'action' => 'set_tags',
            'selection_scope' => 'items',
            'uuids' => [$first->uuid, $second->uuid],
            'tags' => ['premium', 'grade-5'],
        ])
        ->assertOk()
        ->assertJsonPath('affected', 2);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items/bulk', [
            'action' => 'move_folder',
            'selection_scope' => 'items',
            'uuids' => [$first->uuid, $second->uuid],
            'folder' => 'Grade 5',
        ])
        ->assertOk()
        ->assertJsonPath('affected', 2);

    $first->refresh();
    $second->refresh();
    $foreign->refresh();

    expect($first->visibility)->toBe(SavedItem::VISIBILITY_PUBLIC)
        ->and($second->visibility)->toBe(SavedItem::VISIBILITY_PUBLIC)
        ->and($first->tags)->toBe(['premium', 'grade-5'])
        ->and($second->folder)->toBe('Grade 5')
        ->and($foreign->visibility)->toBe(SavedItem::VISIBILITY_PRIVATE)
        ->and($foreign->tags)->toBe([]);
});

it('soft deletes and restores saved materials through bulk actions', function (): void {
    $user = User::factory()->create();

    $first = createSavedMaterial($user, ['title' => 'Trash me']);
    $second = createSavedMaterial($user, ['title' => 'Trash me too']);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items/bulk', [
            'action' => 'delete',
            'selection_scope' => 'items',
            'uuids' => [$first->uuid, $second->uuid],
        ])
        ->assertOk()
        ->assertJsonPath('affected', 2);

    expect($first->fresh()->trashed())->toBeTrue()
        ->and($second->fresh()->trashed())->toBeTrue();

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items/bulk', [
            'action' => 'restore',
            'selection_scope' => 'filtered',
            'filters' => [
                'status' => 'trash',
            ],
        ])
        ->assertOk()
        ->assertJsonPath('affected', 2);

    expect($first->fresh()->trashed())->toBeFalse()
        ->and($second->fresh()->trashed())->toBeFalse();
});

it('soft deletes a saved material through the individual destroy endpoint', function (): void {
    $user = User::factory()->create();
    $other = User::factory()->create();

    $owned = createSavedMaterial($user, ['title' => 'Delete me']);
    $foreign = createSavedMaterial($other, ['title' => 'Leave me']);

    $this->actingAs($user)
        ->deleteJson('/api/v1/materials/saved-items/'.$owned->uuid)
        ->assertOk();

    expect($owned->fresh()->trashed())->toBeTrue()
        ->and($foreign->fresh()->trashed())->toBeFalse();
});

it('exports selected saved materials as json', function (): void {
    $user = User::factory()->create();
    $item = createSavedMaterial($user, [
        'title' => 'Exportable material',
        'item_type' => 'worksheet',
        'visibility' => SavedItem::VISIBILITY_PUBLIC,
        'status' => SavedItem::STATUS_PUBLISHED,
        'folder' => 'Exports',
        'tags' => ['worksheet'],
        'views_count' => 7,
    ]);

    $response = $this->actingAs($user)->postJson('/api/v1/materials/saved-items/export', [
        'selection_scope' => 'items',
        'uuids' => [$item->uuid],
    ]);

    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('application/json');

    $payload = json_decode($response->streamedContent(), true, flags: JSON_THROW_ON_ERROR);

    expect($payload['count'])->toBe(1)
        ->and($payload['items'][0]['title'])->toBe('Exportable material')
        ->and($payload['items'][0]['visibility'])->toBe('public')
        ->and($payload['items'][0]['folder'])->toBe('Exports')
        ->and($payload['items'][0]['tags'])->toBe(['worksheet']);
});

it('creates expiring share links only for public saved materials', function (): void {
    $user = User::factory()->create();

    $private = createSavedMaterial($user, [
        'title' => 'Private share blocked',
        'item_type' => 'worksheet',
    ]);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items/'.$private->uuid.'/share-link')
        ->assertStatus(422);

    $public = createSavedMaterial($user, [
        'title' => 'Public worksheet',
        'item_type' => 'worksheet',
        'visibility' => SavedItem::VISIBILITY_PUBLIC,
        'status' => SavedItem::STATUS_PUBLISHED,
    ]);

    $share = $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items/'.$public->uuid.'/share-link')
        ->assertOk();

    $sharedUrl = $share->json('data.url');
    expect($sharedUrl)->toStartWith('http');
    expect($sharedUrl)->toContain('/materials/s/')
        ->and($sharedUrl)->not->toContain('signature=')
        ->and($sharedUrl)->not->toContain('expires=');

    $expiresAt = Carbon::parse((string) $share->json('data.expires_at'));
    $daysUntilExpiry = now()->diffInDays($expiresAt, absolute: true);
    expect($daysUntilExpiry)->toBeGreaterThanOrEqual(29)
        ->and($daysUntilExpiry)->toBeLessThanOrEqual(30);

    $shareLink = SavedItemShareLink::query()->where('saved_item_id', $public->getKey())->latest('id')->first();
    expect($shareLink)->not->toBeNull()
        ->and((string) $shareLink->token)->not->toBe('')
        ->and((string) $shareLink->token_hash)->toHaveLength(64);

    $sharedResponse = $this->get($sharedUrl)
        ->assertOk()
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive')
        ->assertSee('Public worksheet', false);

    expect((string) $sharedResponse->headers->get('Cache-Control'))
        ->toContain('private')
        ->toContain('no-store')
        ->toContain('max-age=0');

    $this->actingAs($user)
        ->patchJson('/api/v1/materials/saved-items/'.$public->uuid, [
            'title' => 'Public worksheet renamed',
        ])
        ->assertOk();

    $this->get($sharedUrl)
        ->assertOk()
        ->assertSee('Public worksheet renamed', false);

    $renamedShare = $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items/'.$public->uuid.'/share-link')
        ->assertOk();

    $renamedUrl = $renamedShare->json('data.url');
    expect($renamedUrl)->toBe($sharedUrl);

    $this->actingAs($user)
        ->patchJson('/api/v1/materials/saved-items/'.$public->uuid, [
            'visibility' => SavedItem::VISIBILITY_PRIVATE,
        ])
        ->assertOk();

    $this->get($renamedUrl)->assertNotFound();
});

it('keeps legacy signed shared links valid after title edits while access rules still apply', function (): void {
    $user = User::factory()->create();
    $public = createSavedMaterial($user, [
        'title' => 'Legacy shared worksheet',
        'item_type' => 'worksheet',
        'visibility' => SavedItem::VISIBILITY_PUBLIC,
        'status' => SavedItem::STATUS_PUBLISHED,
    ]);

    $legacyUrl = URL::temporarySignedRoute('materials.shared', now()->addDays(7), [
        'locale' => 'uz',
        'savedItem' => $public,
        'v' => 'legacy',
    ]);

    $this->get($legacyUrl)
        ->assertOk()
        ->assertSee('Legacy shared worksheet', false);

    $this->actingAs($user)
        ->patchJson('/api/v1/materials/saved-items/'.$public->uuid, [
            'title' => 'Legacy shared worksheet updated',
        ])
        ->assertOk();

    $this->get($legacyUrl)
        ->assertOk()
        ->assertSee('Legacy shared worksheet updated', false);

    $this->actingAs($user)
        ->patchJson('/api/v1/materials/saved-items/'.$public->uuid, [
            'visibility' => SavedItem::VISIBILITY_PRIVATE,
        ])
        ->assertOk();

    auth()->logout();

    $this->get($legacyUrl)->assertNotFound();
});

it('tracks material opens when the owner visits a saved material page', function (): void {
    $user = User::factory()->create();
    $item = createSavedMaterial($user, [
        'title' => 'Tracked crossword',
        'item_type' => 'crossword',
        'payload' => [
            'version' => 2,
            'builder' => [
                'topic' => 'History',
                'word_count' => 5,
                'custom_words' => [],
            ],
            'data' => [
                'grid' => [
                    'width' => 1,
                    'height' => 5,
                    'cells' => [['H'], ['I'], ['S'], ['T'], ['O']],
                    'words' => [],
                    'unplacedWords' => [],
                ],
                'clues' => [
                    'across' => [],
                    'down' => [],
                ],
                'metadata' => [
                    'topic' => 'History',
                ],
            ],
        ],
        'metadata' => [
            'topic' => 'History',
            'subject' => 'History',
            'grade' => '7',
            'language' => 'uz',
        ],
        'subject_name' => 'History',
        'grade_label' => '7',
    ]);

    $this->actingAs($user)
        ->get('/uz/materials/crossword/'.$item->uuid)
        ->assertOk();

    $item->refresh();

    expect($item->views_count)->toBe(1)
        ->and($item->last_opened_at)->not->toBeNull();
});

it('duplicates a full chunk of a filtered selection exactly once and never re-selects the fresh copies', function (): void {
    $this->seed(PlansSeeder::class);

    // The runaway only appears once a chunk fills (chunkById stops on a partial
    // page): with the max-id unfrozen, page 2 (id > lastId) re-selects the fresh
    // DRAFT/PRIVATE clones and duplicates them again. Size the batch to exactly
    // one full chunk so page 2 fires, and lift the crossword quota to that size so
    // the honest N clones fit while a runaway's (N+1)th consume trips the limit and
    // rolls the wrapping DB::transaction back.
    $originals = 100;

    $freePlan = Plan::query()->where('code', 'free')->firstOrFail();
    PlanFeature::query()
        ->where('plan_id', $freePlan->getKey())
        ->where('feature_key', 'crossword')
        ->update(['limit_value' => $originals, 'unlimited' => false]);

    $user = User::factory()->create();

    foreach (range(1, $originals) as $index) {
        createSavedMaterial($user, ['title' => 'Draft '.$index, 'item_type' => 'crossword']);
    }

    spreadUpdatedAtAcrossChunkBoundary($user, 60);

    $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items/bulk', [
            'action' => 'duplicate',
            'selection_scope' => 'filtered',
            'filters' => [
                'type' => 'crossword',
                'status' => 'draft',
                'visibility' => 'private',
            ],
        ])
        ->assertOk()
        ->assertJsonPath('affected', $originals);

    $user->unsetRelation('activeSubscription');
    $usage = app(MaterialUsageService::class);

    expect(SavedItem::query()->where('user_id', $user->id)->count())->toBe($originals * 2)
        ->and($usage->snapshot($user, 'crossword')['used'])->toBe($originals);
});

it('tags every row of a filtered selection that spans more than one chunk', function (): void {
    $user = User::factory()->create();
    $total = 150;

    foreach (range(1, $total) as $index) {
        createSavedMaterial($user, ['title' => 'Draft '.$index, 'item_type' => 'crossword']);
    }

    spreadUpdatedAtAcrossChunkBoundary($user, 50);

    $response = $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items/bulk', [
            'action' => 'set_tags',
            'selection_scope' => 'filtered',
            'filters' => [
                'type' => 'crossword',
                'status' => 'draft',
                'visibility' => 'private',
            ],
            'tags' => ['rechecked'],
        ])
        ->assertOk();

    $tagged = SavedItem::query()
        ->where('user_id', $user->id)
        ->get()
        ->filter(fn (SavedItem $item): bool => $item->tags === ['rechecked'])
        ->count();

    expect($tagged)->toBe($total);

    $response->assertJsonPath('affected', $total);
});

it('publishes every row of a filtered selection that spans more than one chunk', function (): void {
    $user = User::factory()->create();
    $total = 150;

    foreach (range(1, $total) as $index) {
        createPublishableSavedMaterial($user, ['title' => 'Draft '.$index]);
    }

    spreadUpdatedAtAcrossChunkBoundary($user, 50);

    $response = $this->actingAs($user)
        ->postJson('/api/v1/materials/saved-items/bulk', [
            'action' => 'make_public',
            'selection_scope' => 'filtered',
            'filters' => [
                'type' => 'crossword',
                'status' => 'draft',
                'visibility' => 'private',
            ],
        ])
        ->assertOk();

    $published = SavedItem::query()
        ->where('user_id', $user->id)
        ->where('visibility', SavedItem::VISIBILITY_PUBLIC)
        ->count();

    expect($published)->toBe($total);

    $response->assertJsonPath('affected', $total);
});
