<?php

use App\Models\LibraryBook;
use App\Models\LibraryBookEvent;
use App\Models\LibraryBookSave;
use App\Models\LibraryReadingProgress;
use App\Models\MediaAsset;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Library\LibraryAccessService;
use App\Services\Library\LibraryCatalogueService;
use App\Services\Library\LibraryProgressService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('stores annotations per account, book and page and validates their boundaries', function (): void {
    $book = readerBook();
    $otherBook = readerBook();
    $user = User::factory()->create();
    $otherUser = User::factory()->create();
    $url = '/api/v1/library/'.$book->public_id.'/annotations/2';
    $strokes = [['id' => 'stroke-1', 'tool' => 'pen', 'points' => [[100, 200], [300.5, 400]]]];

    $this->actingAs($user)->withHeaders(trustedBrowserApiHeaders())->putJson($url, ['strokes' => $strokes, 'revision' => 0])->assertOk();
    $this->putJson($url, ['strokes' => [], 'revision' => 0])->assertStatus(409);
    $this->getJson($url)->assertOk()->assertJsonPath('strokes.0.points.1.0', 300.5);
    $this->getJson('/api/v1/library/'.$book->public_id.'/annotations/3')->assertOk()->assertJsonPath('strokes', []);
    $this->getJson('/api/v1/library/'.$otherBook->public_id.'/annotations/2')->assertOk()->assertJsonPath('strokes', []);
    $this->actingAs($otherUser)->getJson($url)->assertOk()->assertJsonPath('strokes', []);
    $this->actingAs($user)->putJson($url, ['revision' => 1, 'strokes' => [['id' => 'bad', 'tool' => 'pen', 'points' => [[-1, 200]]]]])->assertUnprocessable();
    $this->putJson($url, ['revision' => 1, 'strokes' => [['id' => 'bad', 'tool' => 'script', 'points' => [[1, 2]]]]])->assertUnprocessable();
    $this->getJson('/api/v1/library/'.$book->public_id.'/annotations/41')->assertNotFound();
    $this->putJson($url, ['strokes' => [], 'revision' => 1])->assertOk();
    $this->getJson($url)->assertOk()->assertJsonPath('strokes', []);
    $book->update(['is_active' => false]);
    $this->getJson($url)->assertNotFound();
});

it('refuses a payload whose points pass every per-stroke rule but blow the page budget', function (): void {
    $book = readerBook();
    $user = User::factory()->create();
    $strokes = [];

    // 41 strokes of 500 points each clear `max:200` and `max:500` and only the budget
    // over the whole page stands between the reader and 20 500 stored points.
    for ($index = 0; $index < 41; $index++) {
        $strokes[] = ['id' => 'stroke-'.$index, 'tool' => 'pen', 'points' => array_fill(0, 500, [1, 2])];
    }

    $this->actingAs($user)->withHeaders(trustedBrowserApiHeaders())
        ->putJson('/api/v1/library/'.$book->public_id.'/annotations/2', ['strokes' => $strokes, 'revision' => 0])
        ->assertUnprocessable();
});

it('denies annotation access without a readable account and limits request size', function (): void {
    $book = readerBook(['access_level' => 'paid']);
    $url = '/api/v1/library/'.$book->public_id.'/annotations/1';
    $this->withHeaders(trustedBrowserApiHeaders())->getJson($url)->assertUnauthorized();
    $account = User::factory()->create();
    $this->actingAs($account)->getJson($url)->assertNotFound();
    subscribeWithLibraryFeature($account, true);
    $this->actingAs($account->fresh())->getJson($url)->assertOk();
    $this->putJson($url, ['revision' => 0, 'strokes' => array_fill(0, 201, ['id' => 'same', 'tool' => 'pen', 'points' => [[1, 2]]])])->assertUnprocessable();
    $this->putJson($url, ['revision' => 0, 'strokes' => [['id' => 'stroke', 'tool' => 'pen', 'points' => array_fill(0, 501, [1, 2])]]])->assertUnprocessable();
});

beforeEach(function (): void {
    config()->set('edugames.library.enabled', true);
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.base_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
});

function readerBook(array $overrides = []): LibraryBook
{
    $owner = User::factory()->create(['email_verified_at' => now()]);
    $uuid = (string) Str::uuid();

    $asset = MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'book.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 4096,
        'kind' => 'library-pdf',
        'metadata' => ['cdn' => ['uuid' => $uuid, 'status' => 'ready', 'scan_status' => 'clean', 'pages' => 40]],
    ]);

    $slug = $overrides['active_slug'] ?? 'kitob-'.Str::lower(Str::random(8));

    return LibraryBook::query()->create(array_merge([
        'public_id' => (string) Str::ulid(),
        'slug' => $slug,
        'active_slug' => $slug,
        'book_type' => 'textbook',
        'access_level' => 'free',
        'language' => 'uz',
        'title' => 'Adabiyot 5-sinf',
        'pdf_media_id' => $asset->getKey(),
        'pages_count' => 40,
        'is_active' => true,
        'created_by_id' => $owner->getKey(),
    ], $overrides));
}

function fakePagesMint(?int $exp = null): void
{
    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/*/signed-url' => Http::response([
            'data' => ['url' => 'https://cdn.edugames.uz/s/'.Str::uuid().'?exp='.($exp ?? time() + 600).'&sig=abc&c=300&sc=pages'],
        ]),
    ]);
}

function subscribeWithLibraryFeature(User $user, bool $withFeature): void
{
    $plan = Plan::query()->create([
        'code' => 'reader-'.Str::lower(Str::random(6)),
        'name' => 'Reader',
        'price' => 1000,
        'duration_days' => 30,
        'is_active' => true,
    ]);

    if ($withFeature) {
        PlanFeature::query()->create([
            'plan_id' => $plan->getKey(),
            'feature_key' => LibraryAccessService::FEATURE_KEY,
            'unlimited' => true,
        ]);
    }

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
        'ends_at' => now()->addMonth(),
    ]);
}

function subscribeToPlanCode(User $user, string $code): void
{
    $plan = Plan::query()->where('code', $code)->firstOrFail();

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
        'ends_at' => now()->addMonth(),
    ]);
}

/**
 * The gate must fail closed on every absent case: an unreadable access level, an inactive
 * book, a missing subscription and a plan with no `library` row each deny.
 */
it('denies a book whose access level cannot be read', function (): void {
    $book = readerBook(['access_level' => 'nonsense']);

    expect(app(LibraryAccessService::class)->isEntitled(null, $book))->toBeFalse();
});

it('denies a withdrawn book to everyone but a manager', function (): void {
    $book = readerBook(['is_active' => false]);

    expect(app(LibraryAccessService::class)->isEntitled(null, $book))->toBeFalse()
        ->and(app(LibraryAccessService::class)->isEntitled(User::factory()->create(), $book))->toBeFalse();
});

it('denies a guest a published free book and allows a signed-in account', function (): void {
    $book = readerBook();
    $account = User::factory()->create();

    expect(app(LibraryAccessService::class)->isEntitled(null, $book))->toBeFalse()
        ->and(app(LibraryAccessService::class)->isEntitled($account, $book))->toBeTrue();
});

it('denies a paid book to a guest and to a plan carrying no library feature', function (): void {
    $book = readerBook(['access_level' => 'paid']);
    $user = User::factory()->create();
    subscribeWithLibraryFeature($user, false);

    expect(app(LibraryAccessService::class)->isEntitled(null, $book))->toBeFalse()
        ->and(app(LibraryAccessService::class)->isEntitled($user->fresh(), $book))->toBeFalse();
});

it('allows a paid book only when the plan carries the library feature row', function (): void {
    $book = readerBook(['access_level' => 'paid']);
    $user = User::factory()->create();
    subscribeWithLibraryFeature($user, true);

    expect(app(LibraryAccessService::class)->isEntitled($user->fresh(), $book))->toBeTrue();
});

/**
 * The CDN answers `403` on the bare `/s/{uuid}` for a `pages` credential, so the suffix
 * has to be inserted before the query string. Appending it after produces a URL that
 * looks right and answers nothing.
 */
it('builds a page url with the suffix before the query string', function (): void {
    $book = readerBook();
    fakePagesMint();

    $response = $this->actingAs(User::factory()->create())
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open');

    $template = $response->assertOk()->json('data.pageUrlTemplate');

    expect($template)->toContain('/p/{n}.webp?')
        ->and($template)->toContain('sc=pages')
        ->and($template)->toContain('&s={s}')
        ->and($template)->not->toContain('.webp&exp');
});

it('asks the cdn for the page scope and never for the document one', function (): void {
    $book = readerBook();
    fakePagesMint();

    $this->actingAs(User::factory()->create())
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertOk();

    Http::assertSent(function ($request): bool {
        return str_contains($request->url(), '/signed-url')
            && ($request->data()['scope'] ?? null) === 'pages'
            && ($request->data()['cache_seconds'] ?? null) === 300;
    });
});

/**
 * The renewal loop this pins: cached for its full remaining life, a mint is still served
 * when it has seconds left, so a client that renews on "about to expire" asks again, gets
 * the same dying URL back, and loops until the window rolls.
 */
it('stops serving a cached mint before the client would renew on it', function (): void {
    $book = readerBook();
    fakePagesMint(time() + 30);

    $account = User::factory()->create();
    $response = $this->actingAs($account)->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')->assertOk();

    expect($response->json('data.renewAfter'))->toBeLessThan(time());

    $this->actingAs($account)->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')->assertOk();

    Http::assertSentCount(2);
});

it('refuses the reader session for a withdrawn book', function (): void {
    $book = readerBook(['is_active' => false]);
    fakePagesMint();

    $this->actingAs(User::factory()->create())
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertForbidden();

    Http::assertNothingSent();
});

/**
 * The controller already answers a session it cannot build with 503 and the reader retries
 * on it. Letting the mint's exception out answered the same outage with a 500, which the
 * client treats as permanent.
 */
it('answers a cdn outage with a retryable refusal rather than a server error', function (): void {
    $book = readerBook();

    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/*/signed-url' => Http::response(['detail' => 'boom'], 500),
    ]);

    $this->actingAs(User::factory()->create())
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertStatus(503);
});

it('counts one view per identity per day however often the book is opened', function (): void {
    $book = readerBook();
    $user = User::factory()->create();
    fakePagesMint();

    $this->actingAs($user)->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')->assertOk();
    $this->actingAs($user)->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')->assertOk();

    expect(LibraryBookEvent::query()->where('book_id', $book->getKey())->count())->toBe(1)
        ->and($book->fresh()->views_count)->toBe(1);
});

it('sends a guest to sign in for the reader page and hides it when the flag is off', function (): void {
    $book = readerBook();

    $this->get('/uz/library/'.$book->active_slug.'/read')
        ->assertRedirect('/uz/login');

    expect(session('url.intended'))->toContain('/library/'.$book->active_slug.'/read');

    config()->set('edugames.library.enabled', false);

    $this->get('/uz/library/'.$book->active_slug.'/read')->assertNotFound();

    config()->set('edugames.library.enabled', true);

    $this->actingAs(User::factory()->create())
        ->get('/uz/library/'.$book->active_slug.'/read')
        ->assertOk();
});

it('hides the reader page for a withdrawn book', function (): void {
    $book = readerBook(['is_active' => false]);

    $this->actingAs(User::factory()->create())
        ->get('/uz/library/'.$book->active_slug.'/read')
        ->assertNotFound();
});

it('toggles the bookmark as a row and refuses a guest', function (): void {
    $book = readerBook();
    $user = User::factory()->create();
    $url = '/api/v1/library/'.$book->public_id.'/save';

    $this->withHeaders(trustedBrowserApiHeaders())->postJson($url)->assertUnauthorized();

    $this->actingAs($user)->withHeaders(trustedBrowserApiHeaders())
        ->postJson($url)->assertOk()->assertJsonPath('data.saved', true);

    $this->actingAs($user)->withHeaders(trustedBrowserApiHeaders())
        ->postJson($url)->assertOk()->assertJsonPath('data.saved', false);

    expect(LibraryBookSave::query()->where('book_id', $book->getKey())->count())->toBe(0)
        ->and(LibraryBookEvent::query()->where('event_type', LibraryBookEvent::TYPE_UNSAVE)->count())->toBe(1);
});

/**
 * An absent page count is not "unbounded": there is nothing to clamp against, so the
 * write is refused rather than trusted.
 */
it('refuses progress for a book of unknown length', function (): void {
    $book = readerBook(['pages_count' => null]);
    $user = User::factory()->create();

    expect(app(LibraryProgressService::class)->remember($book, $user, 12))->toBeNull();
});

it('clamps progress to the book and skips a write that moves nothing', function (): void {
    $book = readerBook();
    $user = User::factory()->create();
    $progress = app(LibraryProgressService::class);

    $progress->remember($book, $user, 900);
    $row = LibraryReadingProgress::query()->where('book_id', $book->getKey())->firstOrFail();

    expect($row->last_page)->toBe(40);

    $before = $row->updated_at;
    $progress->remember($book, $user, 40);

    expect($row->fresh()->updated_at->eq($before))->toBeTrue();
});

it('refuses every guest open before a session exists', function (): void {
    $free = readerBook();
    $withdrawn = readerBook(['is_active' => false, 'active_slug' => 'withdrawn-'.Str::lower(Str::random(6))]);
    fakePagesMint();

    $this->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$free->public_id.'/open')
        ->assertUnauthorized();

    $this->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$withdrawn->public_id.'/open')
        ->assertUnauthorized();

    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/*/signed-url' => Http::response(['detail' => 'boom'], 500),
    ]);

    $this->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$free->public_id.'/open')
        ->assertUnauthorized();
});

it('keeps one open per account per book per day without touching the book timestamp', function (): void {
    $book = readerBook();
    $user = User::factory()->create();
    $before = $book->fresh()->updated_at;
    fakePagesMint();

    $this->actingAs($user)->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')->assertOk();
    $this->actingAs($user)->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')->assertOk();

    expect(LibraryBookEvent::query()->where('book_id', $book->getKey())->where('identity_key', 'u:'.$user->getKey())->count())->toBe(1)
        ->and($book->fresh()->views_count)->toBe(1)
        ->and($book->fresh()->updated_at->eq($before))->toBeTrue();
});

it('removes a bookmark after the account loses the entitlement that added it', function (): void {
    $book = readerBook(['access_level' => 'paid']);
    $user = User::factory()->create();
    subscribeWithLibraryFeature($user, false);
    $url = '/api/v1/library/'.$book->public_id.'/save';

    $this->actingAs($user)->withHeaders(trustedBrowserApiHeaders())
        ->postJson($url)
        ->assertForbidden();

    LibraryBookSave::query()->create([
        'book_id' => $book->getKey(),
        'user_id' => $user->getKey(),
        'identity_key' => 'u:'.$user->getKey(),
        'created_at' => now(),
    ]);

    $this->actingAs($user)->withHeaders(trustedBrowserApiHeaders())
        ->postJson($url)
        ->assertOk()
        ->assertJsonPath('data.saved', false);

    expect(LibraryBookSave::query()->where('book_id', $book->getKey())->count())->toBe(0);
});

it('throttles the open endpoint per account and not across accounts on one address', function (): void {
    $book = readerBook();
    $first = User::factory()->create();
    $second = User::factory()->create();
    fakePagesMint();
    $url = '/api/v1/library/'.$book->public_id.'/open';

    for ($i = 0; $i < 20; $i++) {
        $this->actingAs($first)->withHeaders(trustedBrowserApiHeaders())->postJson($url)->assertOk();
    }

    $this->actingAs($first)->withHeaders(trustedBrowserApiHeaders())->postJson($url)->assertStatus(429);
    $this->actingAs($second)->withHeaders(trustedBrowserApiHeaders())->postJson($url)->assertOk();
});

it('keeps the reader page and the open endpoint on separate buckets', function (): void {
    $book = readerBook();
    $user = User::factory()->create();
    fakePagesMint();

    for ($i = 0; $i < 20; $i++) {
        $this->actingAs($user)->get('/uz/library/'.$book->active_slug.'/read')->assertOk();
    }

    $this->actingAs($user)->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertOk();
});

it('opens a paid title for each entitled plan', function (string $code): void {
    $this->seed(\Database\Seeders\PlansSeeder::class);
    $book = readerBook(['access_level' => 'paid']);
    $user = User::factory()->create();
    subscribeToPlanCode($user, $code);
    fakePagesMint();

    $this->actingAs($user->fresh())->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertOk();
})->with(['plus', 'premium', 'vip', 'team']);

it('refuses a paid title for a free account', function (): void {
    $this->seed(\Database\Seeders\PlansSeeder::class);
    $book = readerBook(['access_level' => 'paid']);
    $user = User::factory()->create();
    subscribeToPlanCode($user, 'free');
    fakePagesMint();

    $this->actingAs($user->fresh())->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertForbidden();

    $card = app(LibraryCatalogueService::class)->cardPayload($book->fresh(), 'uz', $user->fresh());

    expect($card['isEntitled'])->toBeFalse();
});

it('refuses a paid title when the plan carries no feature row', function (): void {
    $book = readerBook(['access_level' => 'paid']);
    $user = User::factory()->create();
    subscribeWithLibraryFeature($user, false);
    fakePagesMint();

    $this->actingAs($user->fresh())->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertForbidden();
});

it('answers 404 for a withdrawn book even to a manager', function (): void {
    $book = readerBook();
    $slug = $book->active_slug;
    $manager = User::factory()->admin()->create();
    $manager->givePermissionTo(config('admin.permissions.library_manage'));
    $uuid = (string) data_get($book->pdfMedia->metadata, 'cdn.uuid');

    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/'.$uuid.'/block' => Http::response([
            'data' => [
                'uuid' => $uuid,
                'status' => 'failed',
                'scan_status' => 'clean',
                'unavailable_reason' => 'blocked',
                'edge_purge' => 'ok',
            ],
        ], 200),
    ]);

    app(\App\Services\Library\LibraryBookManagementService::class)->softDelete($book);

    $this->actingAs($manager)
        ->get('/uz/library/'.$slug.'/read')
        ->assertNotFound();

    $this->actingAs($manager)->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertNotFound();
});
