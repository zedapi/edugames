<?php

use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\LibraryBook;
use App\Models\LibraryBookGrade;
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
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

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

it('opens a paid book by the limit the plan sets for the library feature', function (?int $limit, bool $opens): void {
    $book = readerBook(['access_level' => 'paid']);
    $user = User::factory()->create();
    subscribeWithLibraryFeature($user, true);
    $user->fresh()->activeSubscription->plan->features()->where('feature_key', 'library')
        ->update(['unlimited' => false, 'limit_value' => $limit]);

    expect(app(LibraryAccessService::class)->isEntitled($user->fresh(), $book))->toBe($opens)
        ->and(app(LibraryAccessService::class)->hasFeature($user->fresh()))->toBe($opens);
})->with([
    'no limit value' => [null, false],
    'zero' => [0, false],
    'one' => [1, true],
]);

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

it('answers two saves of the same moment as saved and counts one', function (): void {
    $book = readerBook();
    $user = User::factory()->create();
    $row = ['book_id' => $book->getKey(), 'user_id' => $user->getKey(), 'identity_key' => 'u:'.$user->getKey(), 'created_at' => now()];
    $raced = false;

    DB::listen(function (QueryExecuted $query) use (&$raced, $row): void {
        if ($raced || ! str_starts_with($query->sql, 'select') || ! str_contains($query->sql, 'from "library_book_saves"')) {
            return;
        }

        $raced = true;
        LibraryBookSave::query()->create($row);
        LibraryBookEvent::query()->create([...$row, 'event_type' => LibraryBookEvent::TYPE_SAVE]);
    });

    $this->actingAs($user)->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/save')
        ->assertOk()
        ->assertJsonPath('code', 'library_book_saved')
        ->assertJsonPath('data.saved', true);

    expect($raced)->toBeTrue()
        ->and(LibraryBookSave::query()->where('book_id', $book->getKey())->count())->toBe(1)
        ->and(LibraryBookEvent::query()->where('book_id', $book->getKey())->pluck('event_type')->all())->toBe(['save']);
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

/**
 * The three ways a flag-off refusal could drift if the gate were written in the
 * controller instead of where `auth` sat in the middleware priority list: `auth` is
 * hoisted above `SubstituteBindings`, `browser.api` and `ThrottleRequests`, so a
 * controller statement would answer 404 for an unknown id, 403 for a request without the
 * browser headers, and would let a guest spend the per-IP bucket signed-in readers share.
 */
it('keeps the flag-off refusal ahead of binding, the browser guard and the rate limiter', function (): void {
    $book = readerBook();
    fakePagesMint();

    expect(config('edugames.library.guest_preview.enabled'))->toBeFalse();

    // Ahead of `SubstituteBindings`: an id that resolves to nothing is still 401.
    $this->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.Str::ulid().'/open')
        ->assertUnauthorized();

    // Ahead of `browser.api`: a POST without the browser headers is still 401, never 403.
    $this->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertUnauthorized();

    // Ahead of `ThrottleRequests`: 61 refused guest attempts spend nothing on the per-IP
    // bucket of 60 a minute, which signed-in readers on the same address share. A gate in
    // the controller would have burned it and answered this account 429.
    for ($attempt = 0; $attempt < 61; $attempt++) {
        $this->withHeaders(trustedBrowserApiHeaders())
            ->postJson('/api/v1/library/'.$book->public_id.'/open')
            ->assertUnauthorized();
    }

    $this->actingAs(User::factory()->create())
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertOk();
});

it('shows the subject and class under the reader title', function (): void {
    $subject = EducationSubject::query()->create(['name' => 'Adabiyot', 'slug' => 'adabiyot-kontekst', 'is_active' => true]);
    $grade = EducationGrade::query()->create(['number' => 5, 'code' => 'kontekst-5', 'name' => '5-sinf', 'is_active' => true]);
    $book = readerBook(['subject_id' => $subject->getKey()]);
    LibraryBookGrade::query()->create(['book_id' => $book->getKey(), 'grade_id' => $grade->getKey(), 'grade_number' => 5]);

    $this->actingAs(User::factory()->create())
        ->get('/uz/library/'.$book->active_slug.'/read')
        ->assertOk()
        ->assertSee('<p class="lr-context" title="Adabiyot · 5-sinf">Adabiyot · 5-sinf</p>', false);
});

it('renders no context line for a book without a subject and a class', function (): void {
    $book = readerBook();

    $this->actingAs(User::factory()->create())
        ->get('/uz/library/'.$book->active_slug.'/read')
        ->assertOk()
        ->assertDontSee('lr-context', false);
});

it('bounds the page slider to the guest preview and to the book for an account', function (): void {
    config()->set('edugames.library.guest_preview.enabled', true);
    config()->set('edugames.library.guest_preview.pages', 5);
    $book = readerBook();

    $slider = fn (string $html): string => preg_match('/<input type="range"[^>]*?max="(\d+)"/', $html, $found) === 1 ? $found[1] : '';

    expect($slider($this->get('/uz/library/'.$book->active_slug.'/read')->assertOk()->getContent()))->toBe('5')
        ->and($slider($this->actingAs(User::factory()->create())->get('/uz/library/'.$book->active_slug.'/read')->assertOk()->getContent()))->toBe('40');
});

it('hides the page slider for a one-page book', function (): void {
    $single = readerBook(['pages_count' => 1]);
    $many = readerBook();
    $account = User::factory()->create();

    $hidden = fn (string $html): int => preg_match('/<input type="range"[^>]*\shidden\s*>/', $html);

    expect($hidden($this->actingAs($account)->get('/uz/library/'.$single->active_slug.'/read')->assertOk()->getContent()))->toBe(1)
        ->and($hidden($this->actingAs($account)->get('/uz/library/'.$many->active_slug.'/read')->assertOk()->getContent()))->toBe(0);
});

it('gathers several unsorted classes into one range and keeps the name of an unnumbered one', function (): void {
    $subject = EducationSubject::query()->create(['name' => 'Adabiyot', 'slug' => 'adabiyot-sinflar', 'is_active' => true]);
    $book = readerBook(['subject_id' => $subject->getKey()]);

    foreach ([[11, '11-sinf'], [7, '7-sinf'], [null, 'Tayyorlov'], [5, '5-sinf'], [6, '6-sinf']] as $index => [$number, $name]) {
        $grade = EducationGrade::query()->create(['number' => $number, 'code' => 'sinflar-'.$index, 'name' => $name, 'is_active' => true]);
        LibraryBookGrade::query()->create(['book_id' => $book->getKey(), 'grade_id' => $grade->getKey(), 'grade_number' => $number]);
    }

    $this->actingAs(User::factory()->create())
        ->get('/uz/library/'.$book->active_slug.'/read')
        ->assertOk()
        ->assertSee('<p class="lr-context" title="Adabiyot · 5–7, 11-sinf, Tayyorlov">', false);
});

it('renders the hooks the reader script drives', function (): void {
    $book = readerBook();

    $html = $this->actingAs(User::factory()->create())
        ->get('/uz/library/'.$book->active_slug.'/read')
        ->assertOk()
        ->getContent();

    expect($html)->toContain('data-reader-range')
        ->toContain('data-reader-more-toggle')
        ->toMatch('/\sdata-reader-more>/')
        ->toMatch('/<a [^>]*data-reader-close\s+aria-label="Yopish">/');
});
