<?php

use App\Models\LibraryBook;
use App\Models\LibraryBookEvent;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Library\LibraryAccessService;
use App\Services\Library\LibraryPreviewQuota;
use App\Support\GuestBinding;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * The preview's own suite. `LibraryReaderTest` keeps the flag-off proof, because that is
 * the behaviour production runs until the owner turns this on.
 */
beforeEach(function (): void {
    config()->set('edugames.library.enabled', true);
    config()->set('edugames.library.guest_preview.enabled', true);
    config()->set('edugames.library.guest_preview.pages', 5);
    config()->set('edugames.library.guest_preview.books_per_day', 3);
    config()->set('edugames.library.guest_preview.books_per_day_ip', 2000);
    config()->set('edugames.library.guest_preview.unbound_behaviour', 'refuse');
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.base_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    // The binding is what the daily cap counts. A real guest gets one from the reader
    // page's GET; a test that posts straight to `/open` has to carry one, and the jar is
    // per process here, so it is flushed between requests.
    Cookie::flushQueuedCookies();
});

/**
 * Local copies on purpose: Pest loads every file into one process, so a helper declared
 * twice is a fatal error for the whole suite, and a helper borrowed from another file is
 * undefined when this one runs alone (`scripts/check-test-helpers.php` guards the first
 * half, a scoped run finds the second).
 */
function previewBook(array $overrides = []): LibraryBook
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

    $slug = $overrides['active_slug'] ?? 'namuna-'.Str::lower(Str::random(8));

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

function fakePreviewMint(): void
{
    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/*/signed-url' => Http::response([
            'data' => ['url' => 'https://cdn.edugames.uz/s/'.Str::uuid().'?exp='.(time() + 600).'&sig=abc&c=300&sc=pages'],
        ]),
    ]);
}

/**
 * A guest with a durable binding, obtained the way a browser obtains one: by loading the
 * reader page, which issues it under this feature's own flag.
 */
function boundGuest(LibraryBook $book): string
{
    test()->get('/uz/library/'.$book->active_slug.'/read')->assertOk();

    $binding = (string) session('free_games.session_binding');

    expect($binding)->not->toBe('');

    Cookie::flushQueuedCookies();

    return $binding;
}

it('gives a guest a bounded session on a published free book', function (): void {
    $book = previewBook();
    fakePreviewMint();
    $binding = boundGuest($book);

    $response = test()->withCookie(GuestBinding::COOKIE, $binding)
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertOk();

    expect($response->json('data.previewPages'))->toBe(5)
        ->and($response->json('data.pagesCount'))->toBe(40);

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/signed-url')
        && ($request->data()['scope'] ?? null) === 'pages:5');
});

it('clamps the bound to the book when the book is shorter than the configured pages', function (): void {
    $book = previewBook(['pages_count' => 3, 'active_slug' => 'short-'.Str::lower(Str::random(6))]);
    fakePreviewMint();
    $binding = boundGuest($book);

    $response = test()->withCookie(GuestBinding::COOKIE, $binding)
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertOk();

    expect($response->json('data.previewPages'))->toBe(3);
});

it('refuses to mint pages zero when the configured page count is nonsense', function (): void {
    config()->set('edugames.library.guest_preview.pages', 0);

    $book = previewBook();

    expect(app(LibraryAccessService::class)->previewPages(null, $book))->toBe(1);

    config()->set('edugames.library.guest_preview.pages', 9999);

    expect(app(LibraryAccessService::class)->previewPages(null, $book))->toBe(40);
});

it('leaves an account unbounded', function (): void {
    $book = previewBook();
    $account = User::factory()->create();
    fakePreviewMint();

    $response = test()->actingAs($account)
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertOk();

    expect($response->json('data.previewPages'))->toBeNull();

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/signed-url')
        && ($request->data()['scope'] ?? null) === 'pages');
});

it('gives a guest nothing on a paid book', function (): void {
    config()->set('edugames.library.paid_access_enabled', true);

    $book = previewBook(['access_level' => 'paid', 'active_slug' => 'paid-'.Str::lower(Str::random(6))]);
    fakePreviewMint();

    expect(app(LibraryAccessService::class)->previewPages(null, $book))->toBeNull();

    // 403 and 404 — never a login redirect and never 401, so the two reasons a null can
    // arise cannot collapse into one branch again.
    test()->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertForbidden();

    test()->get('/uz/library/'.$book->active_slug.'/read')->assertNotFound();
});

it('gives a guest nothing on a withdrawn book', function (): void {
    $book = previewBook(['is_active' => false, 'active_slug' => 'gone-'.Str::lower(Str::random(6))]);
    fakePreviewMint();

    expect(app(LibraryAccessService::class)->previewPages(null, $book))->toBeNull();

    test()->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertForbidden();

    test()->get('/uz/library/'.$book->active_slug.'/read')->assertNotFound();
});

it('records one guest open per book per day, increments the public view count and mints no cookie on the post', function (): void {
    $book = previewBook();
    fakePreviewMint();
    $binding = boundGuest($book);

    $response = test()->withCookie(GuestBinding::COOKIE, $binding)
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertOk();

    // The open POST never issues a binding: `hash()` would re-queue a 400-day cookie on
    // every open. Issuing belongs to the reader page's GET, once. Session and XSRF
    // cookies are the framework's and are not what this asserts.
    expect(collect($response->headers->getCookies())
        ->map(fn ($cookie): string => $cookie->getName())
        ->contains(GuestBinding::COOKIE))->toBeFalse();

    $row = LibraryBookEvent::query()->where('book_id', $book->getKey())->sole();

    expect($row->identity_key)->toStartWith('g:')
        ->and($row->user_id)->toBeNull()
        ->and($row->ip_hash)->not->toBeNull()
        // Owner decision O-359: a guest open counts in the public number like any other.
        ->and($book->fresh()->views_count)->toBe(1);

    Cookie::flushQueuedCookies();

    test()->withCookie(GuestBinding::COOKIE, $binding)
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertOk();

    expect(LibraryBookEvent::query()->where('book_id', $book->getKey())->count())->toBe(1)
        ->and($book->fresh()->views_count)->toBe(1);
});

it('gates the fourth distinct book and keeps the book in hand open', function (): void {
    config()->set('edugames.library.guest_preview.books_per_day', 3);

    $books = collect(range(1, 4))->map(fn (int $i): LibraryBook => previewBook([
        'active_slug' => 'cap-'.$i.'-'.Str::lower(Str::random(6)),
    ]));

    fakePreviewMint();
    $binding = boundGuest($books[0]);

    foreach ($books->take(3) as $book) {
        Cookie::flushQueuedCookies();

        test()->withCookie(GuestBinding::COOKIE, $binding)
            ->withHeaders(trustedBrowserApiHeaders())
            ->postJson('/api/v1/library/'.$book->public_id.'/open')
            ->assertOk();
    }

    Cookie::flushQueuedCookies();

    test()->withCookie(GuestBinding::COOKIE, $binding)
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$books[3]->public_id.'/open')
        ->assertStatus(429)
        ->assertJsonPath('code', 'library_preview_exhausted')
        ->assertJsonPath('data.gate.reason', 'preview_quota');

    // `open()` is also the credential-renewal call, so a book already counted today must
    // keep opening: the cap excludes the book being asked for.
    Cookie::flushQueuedCookies();

    test()->withCookie(GuestBinding::COOKIE, $binding)
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$books[1]->public_id.'/open')
        ->assertOk();
});

it('counts only guest rows against the per-address ceiling, and excludes the book in hand', function (): void {
    config()->set('edugames.library.guest_preview.books_per_day', 10);
    config()->set('edugames.library.guest_preview.books_per_day_ip', 2);

    $target = previewBook(['active_slug' => 'ip-target-'.Str::lower(Str::random(6))]);
    $other = previewBook(['active_slug' => 'ip-other-'.Str::lower(Str::random(6))]);
    $third = previewBook(['active_slug' => 'ip-third-'.Str::lower(Str::random(6))]);

    $ip = '203.0.113.7';
    $ipHash = hash('sha256', $ip);
    $binding = bin2hex(random_bytes(24));
    $today = LibraryBookEvent::dedupDateFor(LibraryBookEvent::TYPE_OPEN);

    $row = function (LibraryBook $book, ?int $userId, string $identity) use ($ipHash, $today): void {
        DB::table('library_book_events')->insert([
            'book_id' => $book->getKey(),
            'user_id' => $userId,
            'identity_key' => $identity,
            'event_type' => LibraryBookEvent::TYPE_OPEN,
            'event_date' => $today,
            'ip_hash' => $ipHash,
            'created_at' => now(),
        ]);
    };

    $request = function () use ($ip, $binding): Request {
        $request = Request::create('/api/v1/library/x/open', 'POST', server: ['REMOTE_ADDR' => $ip]);
        $session = app('session')->driver();
        $session->put('free_games.session_binding', $binding);
        $request->setLaravelSession($session);

        return $request;
    };

    $quota = app(LibraryPreviewQuota::class);
    $user = User::factory()->create();

    // Two account opens from this address. They carry an `ip_hash` like any other row and
    // must not spend a guest's ceiling of 2.
    $row($other, $user->getKey(), 'u:'.$user->getKey());
    $row($third, $user->getKey(), 'u:'.$user->getKey());

    expect($quota->decide($target, $request()))->toBe(LibraryPreviewQuota::DECISION_ALLOW);

    // Two guest opens from the same address do reach it.
    DB::table('library_book_events')->whereNotNull('user_id')->delete();
    $row($other, null, 'g:'.sha1('other-visitor'));
    $row($third, null, 'g:'.sha1('third-visitor'));

    expect($quota->decide($target, $request()))->toBe(LibraryPreviewQuota::DECISION_GATE);

    // The book being asked for is excluded from its own ceiling: `open()` is also the
    // credential-renewal call, so a guest mid-read must not be thrown out.
    DB::table('library_book_events')->delete();
    $row($target, null, 'g:'.sha1('other-visitor'));
    $row($other, null, 'g:'.sha1('third-visitor'));

    expect($quota->decide($target, $request()))->toBe(LibraryPreviewQuota::DECISION_ALLOW);
});

it('refuses a guest that carries no binding with its own message, and allows one when told to', function (): void {
    $book = previewBook();
    fakePreviewMint();

    // Not the spent-day sentence: this visitor has no day to come back after.
    test()->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertStatus(429)
        ->assertJsonPath('code', 'library_preview_unbound')
        ->assertJsonPath('data.gate.reason', 'preview_unbound');

    config()->set('edugames.library.guest_preview.unbound_behaviour', 'allow');

    test()->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertOk();

    // An unrecognised value is not the permissive arm here.
    config()->set('edugames.library.guest_preview.unbound_behaviour', 'whatever');

    test()->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertStatus(429)
        ->assertJsonPath('code', 'library_preview_unbound');
});

it('treats a request with no usable address as unbound rather than as allowed', function (): void {
    config()->set('edugames.library.guest_preview.books_per_day_ip', 5);

    $book = previewBook();
    $quota = app(LibraryPreviewQuota::class);

    $request = function (): Request {
        // `recordOpen()` writes a null `ip_hash` for an empty address, and
        // `where ip_hash = null` matches nothing — so a count would read 0 for ever and
        // the ceiling would be silently inert.
        $request = Request::create('/api/v1/library/x/open', 'POST', server: ['REMOTE_ADDR' => '']);
        $session = app('session')->driver();
        $session->put('free_games.session_binding', bin2hex(random_bytes(24)));
        $request->setLaravelSession($session);

        return $request;
    };

    expect($quota->decide($book, $request()))->toBe(LibraryPreviewQuota::DECISION_UNBOUND);

    config()->set('edugames.library.guest_preview.unbound_behaviour', 'allow');

    expect($quota->decide($book, $request()))->toBe(LibraryPreviewQuota::DECISION_ALLOW);
});

it('turns a count that cannot be taken into a refusal rather than a credential', function (): void {
    $book = previewBook();

    $request = Request::create('/api/v1/library/x/open', 'POST', server: ['REMOTE_ADDR' => '203.0.113.9']);
    $session = app('session')->driver();
    $session->put('free_games.session_binding', bin2hex(random_bytes(24)));
    $request->setLaravelSession($session);

    // The event table is the counter. With it gone the count throws, and the one outcome
    // this must never take is reporting "allow".
    Schema::drop('library_book_events');

    expect(app(LibraryPreviewQuota::class)->decide($book, $request))
        ->toBe(LibraryPreviewQuota::DECISION_UNAVAILABLE);
});

it('never mints after an unavailable count', function (): void {
    $book = previewBook();
    fakePreviewMint();
    $binding = boundGuest($book);

    app()->instance(LibraryPreviewQuota::class, new class extends LibraryPreviewQuota
    {
        public function decide(LibraryBook $book, Request $request): string
        {
            return self::DECISION_UNAVAILABLE;
        }
    });

    Http::fake();
    Cookie::flushQueuedCookies();

    test()->withCookie(GuestBinding::COOKIE, $binding)
        ->withHeaders(trustedBrowserApiHeaders())
        ->postJson('/api/v1/library/'.$book->public_id.'/open')
        ->assertStatus(503)
        ->assertJsonPath('code', 'library_unavailable');

    // A credential bounded by nothing is the one thing a failed count must not produce.
    Http::assertNothingSent();
});

it('carries the library reader back from the gate it opens', function (): void {
    $book = previewBook();

    // The gate's links travel as `?path=`, filtered through an allowlist. Without the
    // library routes in it the path is dropped and a guest who signs in from the boundary
    // lands on the dashboard instead of their book.
    $path = '/uz/library/'.$book->active_slug.'/read';

    test()->withHeaders(['Sec-Fetch-Site' => 'same-origin'])
        ->get('/uz/games/continue/register?path='.urlencode($path))
        ->assertRedirect();

    expect(session('url.intended'))->toContain($path);
});

it('issues the guest binding from the preview flag alone, once, and never to a bot', function (): void {
    // The analytics cookie flag is the only issuer today, and it is off here: with the
    // dependency left in place, `refuse` would refuse every guest preview.
    config()->set('edugames.analytics.visitor_cookie_enabled', false);

    $book = previewBook();

    $response = test()->get('/uz/library/'.$book->active_slug.'/read')->assertOk();

    $cookie = collect($response->headers->getCookies())
        ->first(fn ($cookie): bool => $cookie->getName() === GuestBinding::COOKIE);

    expect($cookie)->not->toBeNull()
        ->and($cookie->isHttpOnly())->toBeTrue();

    $binding = (string) session('free_games.session_binding');

    Cookie::flushQueuedCookies();

    // A second GET re-uses the binding rather than minting a new one.
    $again = test()->withCookie(GuestBinding::COOKIE, $binding)
        ->get('/uz/library/'.$book->active_slug.'/read')
        ->assertOk();

    expect(collect($again->headers->getCookies())
        ->first(fn ($cookie): bool => $cookie->getName() === GuestBinding::COOKIE))->toBeNull()
        ->and((string) session('free_games.session_binding'))->toBe($binding);

    Cookie::flushQueuedCookies();

    $bot = test()->withHeaders(['User-Agent' => 'Googlebot/2.1 (+http://www.google.com/bot.html)'])
        ->get('/uz/library/'.$book->active_slug.'/read')
        ->assertOk();

    expect(collect($bot->headers->getCookies())
        ->first(fn ($cookie): bool => $cookie->getName() === GuestBinding::COOKIE))->toBeNull();
});

it('renders the bound, the gate host and the gate stylesheet on the reader page', function (): void {
    $book = previewBook();

    $html = (string) test()->get('/uz/library/'.$book->active_slug.'/read')->assertOk()->getContent();

    expect($html)->toContain('data-preview-pages="5"')
        ->toContain('data-guest-gate')
        ->toContain('data-guest-gate-dialog')
        // The stage is what the gate seals with `inert`, so a keyboard cannot tab into
        // the blurred page behind the dialog.
        ->toContain('data-guest-gate-seal')
        ->toContain(e(__('library.reader.gate_title')))
        // The gate's stylesheet lives on a shared chunk, not on the reader entry's own
        // `css` list, so this is asserted from the page rather than from the manifest.
        ->toMatch('/<link[^>]+href="[^"]*guest-gate[^"]*\.css"/');
});

it('offers the preview action on the detail page and keeps the sign-in wall when the flag is off', function (): void {
    $book = previewBook();

    $html = (string) test()->get('/uz/library/'.$book->active_slug)->assertOk()->getContent();

    expect($html)->toContain(e(__('library.card.read_preview')))
        ->toContain(e(__('library.detail.preview_note', ['pages' => 5])));

    config()->set('edugames.library.guest_preview.enabled', false);

    $off = (string) test()->get('/uz/library/'.$book->active_slug)->assertOk()->getContent();

    expect($off)->toContain(e(__('library.detail.sign_in')))
        ->not->toContain(e(__('library.card.read_preview')));
});

it('keeps progress and bookmarks account-only while the preview is on', function (): void {
    $book = previewBook();
    fakePreviewMint();
    $binding = boundGuest($book);

    foreach (['progress', 'save'] as $action) {
        Cookie::flushQueuedCookies();

        test()->withCookie(GuestBinding::COOKIE, $binding)
            ->withHeaders(trustedBrowserApiHeaders())
            ->postJson('/api/v1/library/'.$book->public_id.'/'.$action, ['page' => 2])
            ->assertUnauthorized();
    }
});

it('leaves the shared gate component its own close control when nothing overrides it', function (): void {
    // The library passes a reading invitation for this control; a game passes nothing and
    // must keep "keep playing". Without this, an override that stops short of a default
    // would ship an empty label on nine game pages.
    $html = Blade::render('<x-game.guest-gate :state="$state" :force="true" />', [
        'state' => ['variant' => 'control', 'blocked' => false, 'show_modal' => false],
    ]);

    expect($html)->toContain(e(__('games.guest_gate.action_dismiss')))
        ->toContain('data-guest-gate-dismiss')
        ->not->toContain(e(__('library.reader.gate_dismiss')));
});
