<?php

use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Library\LibraryBookManagementService;
use App\Services\Library\LibraryCoverUrlService;
use App\Support\MediaAssetUrl;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.base_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
});

function takedownAsset(User $owner, string $kind): MediaAsset
{
    $uuid = (string) Str::uuid();

    return MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $owner->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => $kind === 'library-pdf' ? 'book.pdf' : 'cover.webp',
        'mime_type' => $kind === 'library-pdf' ? 'application/pdf' : 'image/webp',
        'size_bytes' => 2048,
        'kind' => $kind,
        'metadata' => ['cdn' => [
            'uuid' => $uuid,
            'status' => 'ready',
            'scan_status' => 'clean',
            'visibility' => 'private',
            'pages' => $kind === 'library-pdf' ? 12 : null,
        ]],
    ]);
}

function takedownBook(User $owner, bool $withCover = false): LibraryBook
{
    $pdf = takedownAsset($owner, 'library-pdf');
    $cover = $withCover ? takedownAsset($owner, 'library-cover') : null;

    return LibraryBook::query()->create([
        'public_id' => (string) Str::ulid(),
        'slug' => 'kitob-'.Str::lower(Str::random(6)),
        'active_slug' => 'kitob-'.Str::lower(Str::random(6)),
        'book_type' => 'textbook',
        'access_level' => 'free',
        'language' => 'uz',
        'title' => 'Takedown kitob',
        'pdf_media_id' => $pdf->getKey(),
        'cover_media_id' => $cover?->getKey(),
        'pages_count' => 12,
        'source_url' => 'https://example.test/book.pdf',
        'is_active' => true,
        'created_by_id' => $owner->getKey(),
    ]);
}

function blockResponse(string $uuid, int $status, string $purge): array
{
    return [
        'https://cdn.edugames.uz/api/v1/media/'.$uuid.'/block' => Http::response([
            'data' => [
                'uuid' => $uuid,
                'status' => $status === 422 ? 'failed' : 'failed',
                'scan_status' => 'clean',
                'unavailable_reason' => 'blocked',
                'edge_purge' => $purge,
            ],
        ], $status),
    ];
}

/**
 * The object read back after a 422. `validation_failed` is the body for both a block on
 * an asset that was never servable and a request the service itself refused, so this is
 * what decides between them.
 */
function mediaReadResponse(string $uuid, string $status, ?string $reason): array
{
    return [
        'https://cdn.edugames.uz/api/v1/media/'.$uuid => Http::response([
            'data' => [
                'uuid' => $uuid,
                'status' => $status,
                'scan_status' => 'clean',
                'unavailable_reason' => $reason,
            ],
        ]),
    ];
}

it('withdraws the book before the block and keeps the withdrawal when the cdn fails', function (): void {
    $owner = User::factory()->create();
    $book = takedownBook($owner);
    $uuid = (string) data_get($book->pdfMedia->metadata, 'cdn.uuid');

    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/'.$uuid.'/block' => Http::response(['detail' => 'down'], 500),
    ]);

    $outcome = app(LibraryBookManagementService::class)->softDelete($book);

    $fresh = LibraryBook::withTrashed()->find($book->getKey());

    expect($outcome)->toBe('incomplete')
        ->and($fresh->trashed())->toBeTrue()
        ->and($fresh->is_active)->toBeFalse()
        ->and($fresh->active_slug)->toBeNull()
        ->and($fresh->takedown_outcome)->toBe('incomplete')
        ->and($fresh->takedown_attempted_at)->not->toBeNull();
});

it('records nothing served when the cdn answers 422', function (): void {
    $owner = User::factory()->create();
    $book = takedownBook($owner);
    $uuid = (string) data_get($book->pdfMedia->metadata, 'cdn.uuid');

    Http::fake(blockResponse($uuid, 422, '') + mediaReadResponse($uuid, 'failed', 'encode_failed'));

    expect(app(LibraryBookManagementService::class)->softDelete($book))->toBe('nothing_served')
        ->and(LibraryBook::withTrashed()->find($book->getKey())->takedown_outcome)->toBe('nothing_served');
});

it('refuses to call a takedown finished when the 422 refused the request, not the asset', function (): void {
    $owner = User::factory()->create();
    $book = takedownBook($owner);
    $uuid = (string) data_get($book->pdfMedia->metadata, 'cdn.uuid');

    Http::fake(blockResponse($uuid, 422, '') + mediaReadResponse($uuid, 'ready', null));

    expect(app(LibraryBookManagementService::class)->softDelete($book))->toBe('incomplete')
        ->and(LibraryBook::withTrashed()->find($book->getKey())->takedown_outcome)->toBe('incomplete');
});

it('counts an unreadable object as still served', function (): void {
    $owner = User::factory()->create();
    $book = takedownBook($owner);
    $uuid = (string) data_get($book->pdfMedia->metadata, 'cdn.uuid');

    Http::fake(blockResponse($uuid, 422, '') + [
        'https://cdn.edugames.uz/api/v1/media/'.$uuid => Http::response(['detail' => 'down'], 500),
    ]);

    expect(app(LibraryBookManagementService::class)->softDelete($book))->toBe('incomplete')
        ->and(LibraryBook::withTrashed()->find($book->getKey())->takedown_outcome)->toBe('incomplete');
});

it('treats any incomplete asset as an incomplete takedown', function (): void {
    $owner = User::factory()->create();
    $book = takedownBook($owner, true);
    $pdf = (string) data_get($book->pdfMedia->metadata, 'cdn.uuid');
    $cover = (string) data_get($book->coverMedia->metadata, 'cdn.uuid');

    Http::fake(blockResponse($pdf, 200, 'ok') + blockResponse($cover, 200, 'failed'));

    expect(app(LibraryBookManagementService::class)->softDelete($book))->toBe('incomplete');
});

it('stops minting a cover url after the file is blocked', function (): void {
    $owner = User::factory()->create();
    $book = takedownBook($owner, true);
    $pdf = (string) data_get($book->pdfMedia->metadata, 'cdn.uuid');
    $cover = (string) data_get($book->coverMedia->metadata, 'cdn.uuid');

    Http::fake(blockResponse($pdf, 200, 'ok') + blockResponse($cover, 200, 'ok'));

    expect(app(LibraryBookManagementService::class)->softDelete($book))->toBe('successful');

    Http::fake();

    expect(app(LibraryCoverUrlService::class)->forBook($book->fresh(['coverMedia'])))->toBeNull();

    Http::assertNothingSent();
});

it('keeps the takedown attempt after a restore and clears it only when the block is lifted', function (): void {
    $owner = User::factory()->create();
    $book = takedownBook($owner);
    $uuid = (string) data_get($book->pdfMedia->metadata, 'cdn.uuid');

    Http::fake(blockResponse($uuid, 200, 'ok'));

    app(LibraryBookManagementService::class)->softDelete($book);
    $restored = app(LibraryBookManagementService::class)->restore(LibraryBook::withTrashed()->find($book->getKey()));

    expect($restored->takedown_outcome)->toBe('successful')
        ->and($restored->trashed())->toBeFalse();

    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/'.$uuid.'/unblock' => Http::response([
            'data' => [
                'uuid' => $uuid,
                'status' => 'ready',
                'scan_status' => 'clean',
                'edge_purge' => 'ok',
            ],
        ], 200),
    ]);

    expect(app(LibraryBookManagementService::class)->liftBlock($restored->fresh()))->toBe('lifted');

    $fresh = $restored->fresh('pdfMedia');

    expect($fresh->takedown_outcome)->toBe('lifted')
        ->and(MediaAssetUrl::cdnTerminalUnusable((array) data_get($fresh->pdfMedia->metadata, 'cdn')))->toBeNull();
});

it('deletes a blocked file and both media rows on force delete', function (): void {
    $owner = User::factory()->create();
    $book = takedownBook($owner, true);
    $pdfId = $book->pdf_media_id;
    $coverId = $book->cover_media_id;
    $pdf = (string) data_get($book->pdfMedia->metadata, 'cdn.uuid');
    $cover = (string) data_get($book->coverMedia->metadata, 'cdn.uuid');

    Http::fake(blockResponse($pdf, 200, 'ok') + blockResponse($cover, 200, 'ok') + [
        'https://cdn.edugames.uz/api/v1/media/'.$pdf => Http::response(['data' => []], 200),
        'https://cdn.edugames.uz/api/v1/media/'.$cover => Http::response(['data' => []], 200),
    ]);

    app(LibraryBookManagementService::class)->softDelete($book);
    app(LibraryBookManagementService::class)->forceDelete(LibraryBook::withTrashed()->find($book->getKey()));

    expect(LibraryBook::withTrashed()->find($book->getKey()))->toBeNull()
        ->and(MediaAsset::query()->find($pdfId))->toBeNull()
        ->and(MediaAsset::query()->find($coverId))->toBeNull();

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE' && str_contains($request->url(), $pdf));
    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE' && str_contains($request->url(), $cover));
});

/**
 * A bodyless POST goes out as `[]` under `application/json` — a JSON array. The CDN's block
 * endpoint reads an object, so the array was refused with 422 before the asset was examined,
 * and this application reads 422 as "nothing was being served": every takedown reported itself
 * complete while the file stayed served. Measured on staging 2026-12-06, where four block calls
 * answered 422 in under 2 ms, one of them for a document the reader had just served 54 pages of.
 */
it('sends the block as a json object, which is what the cdn contract reads', function (): void {
    $owner = User::factory()->create();
    $book = takedownBook($owner, true);
    $pdf = (string) data_get($book->pdfMedia->metadata, 'cdn.uuid');
    $cover = (string) data_get($book->coverMedia->metadata, 'cdn.uuid');

    Http::fake(blockResponse($pdf, 200, 'ok') + blockResponse($cover, 200, 'ok'));

    expect(app(LibraryBookManagementService::class)->softDelete($book))->toBe('successful');

    Http::assertSent(function ($request) use ($pdf): bool {
        if ($request->method() !== 'POST' || ! str_contains($request->url(), $pdf.'/block')) {
            return false;
        }

        $body = $request->body();
        $decoded = json_decode($body, true);

        return $body !== '[]'
            && is_array($decoded)
            && ! array_is_list($decoded)
            && array_key_exists('reason', $decoded);
    });
});

it('blocks both stored files and does not delete them', function (): void {
    $owner = User::factory()->create();
    $book = takedownBook($owner, true);
    $pdf = (string) data_get($book->pdfMedia->metadata, 'cdn.uuid');
    $cover = (string) data_get($book->coverMedia->metadata, 'cdn.uuid');

    Http::fake(blockResponse($pdf, 200, 'ok') + blockResponse($cover, 200, 'ok'));

    expect(app(LibraryBookManagementService::class)->softDelete($book))->toBe('successful');

    Http::assertSent(fn ($request): bool => $request->method() === 'POST' && str_contains($request->url(), $pdf.'/block'));
    Http::assertSent(fn ($request): bool => $request->method() === 'POST' && str_contains($request->url(), $cover.'/block'));
    Http::assertNotSent(fn ($request): bool => $request->method() === 'DELETE');
});
