<?php

use App\Filament\Resources\LibraryBooks\LibraryBookResource;
use App\Filament\Resources\LibraryBooks\Pages\CreateLibraryBook;
use App\Filament\Resources\LibraryBooks\Pages\EditLibraryBook;
use App\Filament\Resources\LibraryBooks\Pages\ListLibraryBooks;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Library\LibraryBookManagementService;
use App\Services\Library\LibraryCdnReadMemo;
use App\Services\Media\CdnMediaRefused;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel('admin');
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.base_url', 'https://cdn.edugames.uz');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    Http::fake();
    app()->forgetInstance(LibraryCdnReadMemo::class);
});

function libraryAdmin(string $role = 'superadmin'): User
{
    $admin = User::factory()->admin()->create();
    $admin->assignRole(config('admin.roles.'.$role));

    return $admin->fresh();
}

function libraryAdminBook(User $operator, string $suffix = ''): LibraryBook
{
    $uuid = (string) Str::uuid();

    $asset = MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $operator->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'textbook.pdf',
        'mime_type' => 'application/pdf',
        'size_bytes' => 2048,
        'kind' => 'library-pdf',
        'metadata' => ['cdn' => [
            'uuid' => $uuid,
            'status' => 'ready',
            'scan_status' => 'clean',
            'visibility' => 'private',
            'pages' => 12,
        ]],
    ]);

    return LibraryBook::query()->create([
        'public_id' => (string) Str::ulid(),
        'slug' => 'adabiyot-5-sinf'.$suffix,
        'active_slug' => 'adabiyot-5-sinf'.$suffix,
        'book_type' => 'textbook',
        'access_level' => 'free',
        'language' => 'uz',
        'title' => 'Adabiyot 5-sinf',
        'pdf_media_id' => $asset->getKey(),
        'pages_count' => 12,
        'source_url' => 'https://example.test/adabiyot-5.pdf',
        'is_active' => false,
        'created_by_id' => $operator->getKey(),
    ]);
}

/**
 * The trashed filter and the bulk actions read the *Any policy methods; a missing
 * deleteAny() makes the list answer 500 rather than hide a button.
 */
it('renders the library list with its trashed filter and bulk actions', function (): void {
    $admin = libraryAdmin();
    libraryAdminBook($admin);

    Livewire::actingAs($admin, 'admin')
        ->test(ListLibraryBooks::class)
        ->assertSuccessful()
        ->assertSee('Adabiyot 5-sinf');
});

it('renders the edit page and fills the form from the record', function (): void {
    $admin = libraryAdmin();
    $book = libraryAdminBook($admin);

    Livewire::actingAs($admin, 'admin')
        ->test(EditLibraryBook::class, ['record' => $book->public_id])
        ->assertSuccessful()
        ->assertFormSet(['title' => 'Adabiyot 5-sinf', 'language' => 'uz']);
});

it('publishes and unpublishes through the service, never the model', function (): void {
    $admin = libraryAdmin();
    $book = libraryAdminBook($admin);

    Livewire::actingAs($admin, 'admin')
        ->test(EditLibraryBook::class, ['record' => $book->public_id])
        ->callAction('publish');

    expect($book->fresh()->is_active)->toBeTrue();

    Livewire::actingAs($admin, 'admin')
        ->test(EditLibraryBook::class, ['record' => $book->public_id])
        ->callAction('unpublish');

    expect($book->fresh()->is_active)->toBeFalse();
});

it('refuses to publish a book whose file reported no page count', function (): void {
    $admin = libraryAdmin();
    $book = libraryAdminBook($admin);
    $asset = $book->pdfMedia;
    $cdn = (array) data_get($asset->metadata, 'cdn');
    $cdn['pages'] = null;
    $asset->forceFill(['metadata' => ['cdn' => $cdn]])->save();
    $book->forceFill(['pages_count' => null])->save();

    Livewire::actingAs($admin, 'admin')
        ->test(EditLibraryBook::class, ['record' => $book->public_id])
        ->callAction('publish');

    expect($book->fresh()->is_active)->toBeFalse();
});

it('releases the slug when the record is trashed from the panel', function (): void {
    $admin = libraryAdmin();
    $book = libraryAdminBook($admin);

    Livewire::actingAs($admin, 'admin')
        ->test(EditLibraryBook::class, ['record' => $book->public_id])
        ->callAction('delete');

    $trashed = LibraryBook::withTrashed()->find($book->getKey());

    expect($trashed->trashed())->toBeTrue()
        ->and($trashed->active_slug)->toBeNull();
});

it('gates the resource on library.manage rather than on any admin role', function (): void {
    $admin = libraryAdmin();
    $ordinary = User::factory()->create(['email_verified_at' => now()]);

    expect(LibraryBookResource::canViewAny())->toBeFalse();

    $this->actingAs($admin, 'admin');
    expect(LibraryBookResource::canViewAny())->toBeTrue();

    $this->actingAs($ordinary, 'admin');
    expect(LibraryBookResource::canViewAny())->toBeFalse();
});

/**
 * The migration is additive and has not run anywhere yet, so "the tables are absent" is
 * the state of every host rather than an edge case. Hiding the sidebar entry leaves the
 * route registered, and a bookmarked or typed URL then reached a list that queries a
 * table that does not exist.
 */
it('refuses the resource entirely while the tables are absent', function (): void {
    $this->actingAs(libraryAdmin(), 'admin');

    expect(LibraryBookResource::canAccess())->toBeTrue();

    config()->set('edugames.readiness.library', false);

    expect(LibraryBookResource::canAccess())->toBeFalse()
        ->and(LibraryBookResource::shouldRegisterNavigation())->toBeFalse();
});

/**
 * The form's own required fields, so a save reaches the service instead of stopping at
 * `subject_id`. Without them a form assertion passes for the wrong reason.
 */
function libraryFormPayload(array $overrides = []): array
{
    $subject = EducationSubject::query()->firstOrCreate(
        ['slug' => 'adabiyot'],
        ['name' => 'Adabiyot', 'is_active' => true],
    );
    $grade = EducationGrade::query()->firstOrCreate(
        ['number' => 5],
        ['code' => 'g5', 'name' => '5-sinf'],
    );

    return array_merge([
        'subject_id' => $subject->getKey(),
        'grade_ids' => [$grade->getKey()],
    ], $overrides);
}

/**
 * The service stores `https://` only and drops anything else. Without a rule at the field
 * an `http://` link passes the form, is silently nulled, and the operator believes the
 * provenance was recorded.
 */
it('refuses an http provenance url at the field instead of nulling it', function (): void {
    $admin = libraryAdmin();
    $book = libraryAdminBook($admin);

    Livewire::actingAs($admin, 'admin')
        ->test(EditLibraryBook::class, ['record' => $book->public_id])
        ->fillForm(libraryFormPayload(['source_url' => 'http://example.test/adabiyot-5.pdf']))
        ->call('save')
        ->assertHasFormErrors(['source_url']);

    expect($book->fresh()->source_url)->toBe('https://example.test/adabiyot-5.pdf');
});

/**
 * `publish()` guards the gate on the way in; the edit page has to guard it on the way out,
 * and has to say so rather than answering with an unhandled exception.
 */
it('halts an edit that would clear the provenance of a published book', function (): void {
    $admin = libraryAdmin();
    $book = libraryAdminBook($admin);
    $book->forceFill(['is_active' => true])->save();

    Livewire::actingAs($admin, 'admin')
        ->test(EditLibraryBook::class, ['record' => $book->public_id])
        ->fillForm(libraryFormPayload(['source_url' => null, 'rights_note' => null]))
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $stored = $book->fresh();

    expect($stored->source_url)->toBe('https://example.test/adabiyot-5.pdf')
        ->and($stored->is_active)->toBeTrue();
});

/** The same edit is legitimate once the book is not listed. */
it('allows the same edit while the book is unpublished', function (): void {
    $admin = libraryAdmin();
    $book = libraryAdminBook($admin);

    Livewire::actingAs($admin, 'admin')
        ->test(EditLibraryBook::class, ['record' => $book->public_id])
        ->fillForm(libraryFormPayload(['source_url' => null, 'rights_note' => null]))
        ->call('save')
        ->assertHasNoFormErrors();

    expect($book->fresh()->source_url)->toBeNull();
});

it('halts an edit whose cover the CDN refuses, keeping the operator other edits', function (): void {
    $admin = libraryAdmin();
    $book = libraryAdminBook($admin);

    app()->bind(LibraryBookManagementService::class, function () {
        return new class extends LibraryBookManagementService
        {
            public function __construct() {}

            public function update(User $operator, LibraryBook $book, array $data, ?UploadedFile $pdf = null, ?UploadedFile $cover = null, bool $removeCover = false): LibraryBook
            {
                throw new CdnMediaRefused('blocked', 'abcdef1234', LibraryBookManagementService::COVER_KIND);
            }
        };
    });

    $component = Livewire::actingAs($admin, 'admin')
        ->test(EditLibraryBook::class, ['record' => $book->public_id])
        ->fillForm(libraryFormPayload(['title' => 'Yangi sarlavha']))
        ->call('save');

    $component->assertHasNoFormErrors();
    $component->assertNoRedirect();

    // Read once, straight from the mailbox: since Filament v5.12 the notifications component
    // only pulls on a document GET that is not a Livewire request, so mounting it here returns
    // an empty collection. This is the same flush-then-pull the component itself performs, and
    // it drains the mailbox, so a second read would find nothing left.
    $mailbox = app(\Filament\Notifications\NotificationMailbox::class);
    $mailbox->flush();
    $titles = collect($mailbox->tryPull() ?? [])
        ->map(fn (array $notification): string => (string) \Filament\Notifications\Notification::fromArray($notification)->getTitle())
        ->all();

    // The refusal is reported, and the save is halted with it, so Filament never reports success
    // beside it and never drops the other fields the operator edited.
    expect($titles)->toContain(__('uploads.upload_refused_title'))
        ->and($titles)->not->toContain(__('filament-panels::resources/pages/edit-record.notifications.saved.title'));

    // The save was halted, so the title the operator typed was not written either.
    expect($book->fresh()->title)->toBe('Adabiyot 5-sinf');
});

function libraryNotificationBodies(): array
{
    // The same path Filament's own assertNotified() takes: the mailbox is flushed, then
    // the component pulls. Mounting alone leaves it empty outside a GET document request.
    app(\Filament\Notifications\NotificationMailbox::class)->flush();

    $store = new \Filament\Notifications\Livewire\Notifications;
    $store->mount();
    $store->pullNotifications();

    return $store->notifications
        ->map(fn (Notification $notification): string => (string) $notification->getBody())
        ->all();
}

it('names the reason publishing was refused', function (string $setup, string $body): void {
    $admin = libraryAdmin();
    $book = libraryAdminBook($admin);

    if ($setup === 'provenance') {
        $book->forceFill(['source_url' => null, 'rights_note' => null])->save();
    }

    if ($setup === 'processing') {
        $asset = $book->pdfMedia;
        $cdn = (array) data_get($asset->metadata, 'cdn');
        $cdn['status'] = 'processing';
        $cdn['scan_status'] = 'pending';
        $cdn['pages'] = null;
        $asset->forceFill(['metadata' => ['cdn' => $cdn]])->save();
        $book->forceFill(['pages_count' => null])->save();
        Http::fake([
            'https://cdn.edugames.uz/api/v1/media/*' => Http::response([
                'data' => ['status' => 'processing', 'scan_status' => 'pending', 'pages' => null],
            ]),
        ]);
    }

    if ($setup === 'unreadable') {
        $asset = $book->pdfMedia;
        $cdn = (array) data_get($asset->metadata, 'cdn');
        $cdn['pages'] = null;
        $asset->forceFill(['metadata' => ['cdn' => $cdn]])->save();
        $book->forceFill(['pages_count' => null])->save();
    }

    Livewire::actingAs($admin, 'admin')
        ->test(EditLibraryBook::class, ['record' => $book->public_id])
        ->callAction('publish');

    expect($book->fresh()->is_active)->toBeFalse()
        ->and(libraryNotificationBodies())->toContain($body);
})->with([
    'provenance' => [
        'provenance',
        'Avval manbasini qayd eting: manba havolasi, huquqlar izohi yoki ikkalasi. Chop etilgan kitob takedown so\'roviga javob bera olishi shart.',
    ],
    'not ready' => [
        'processing',
        'Fayl hali qayta ishlanmoqda. Yuklash tugashini kuting va qayta urinib ko\'ring.',
    ],
    'unreadable page count' => [
        'unreadable',
        'Fayl tayyor, lekin uning sahifa sonini o\'qib bo\'lmadi. PDF faylni almashtiring.',
    ],
]);

it('shows the page count once the asset has settled', function (): void {
    $admin = libraryAdmin();
    $book = libraryAdminBook($admin);
    $asset = $book->pdfMedia;
    $cdn = (array) data_get($asset->metadata, 'cdn');
    $cdn['pages'] = 137;
    $asset->forceFill(['metadata' => ['cdn' => $cdn]])->save();
    $book->forceFill(['pages_count' => 4])->save();

    Http::fake();

    Livewire::actingAs($admin, 'admin')
        ->test(EditLibraryBook::class, ['record' => $book->public_id])
        ->assertSee('137');

    Http::assertNothingSent();
});

it('states which access level a new book defaults to', function (): void {
    $admin = libraryAdmin();

    config()->set('edugames.library.paid_access_enabled', false);

    Livewire::actingAs($admin, 'admin')
        ->test(CreateLibraryBook::class)
        ->assertFormSet(['access_level' => 'free'])
        ->assertSee('To\'lov o\'chiq. Pullik taklif etilmaydi, shuning uchun yangi kitob bepul bo\'ladi.');

    config()->set('edugames.library.paid_access_enabled', true);

    Livewire::actingAs($admin, 'admin')
        ->test(CreateLibraryBook::class)
        ->assertFormSet(['access_level' => 'paid'])
        ->assertSee('To\'lov yoqilgan. Yangi kitob sukut bo\'yicha pullik bo\'ladi.');
});

it('shows the takedown result beside the live block indicator', function (): void {
    $admin = libraryAdmin();
    $book = libraryAdminBook($admin);
    $uuid = (string) data_get($book->pdfMedia->metadata, 'cdn.uuid');

    Http::swap(new \Illuminate\Http\Client\Factory);
    Http::fake([
        'https://cdn.edugames.uz/*' => Http::response([
            'data' => [
                'uuid' => $uuid,
                'status' => 'failed',
                'scan_status' => 'clean',
                'unavailable_reason' => 'blocked',
                'edge_purge' => 'ok',
            ],
        ], 200),
    ]);

    Livewire::actingAs($admin, 'admin')
        ->test(EditLibraryBook::class, ['record' => $book->public_id])
        ->callAction('delete');

    expect(implode("\n", libraryNotificationBodies()))->toContain('Ochib qo\'yilgan sahifa brauzer keshida yana 300 soniya ko\'rinishi mumkin.');

    Livewire::actingAs($admin, 'admin')
        ->test(ListLibraryBooks::class)
        ->filterTable('trashed', true)
        ->assertSee('Bloklangan')
        ->assertSee('Hozir bloklangan');
});

it('names the book whose bulk takedown did not finish', function (): void {
    $admin = libraryAdmin();
    $failed = libraryAdminBook($admin, '-a');
    $failed->forceFill(['title' => 'Tugallanmagan kitob'])->save();
    $done = libraryAdminBook($admin, '-b');
    $done->forceFill(['title' => 'Bloklangan kitob'])->save();

    $failedUuid = (string) data_get($failed->pdfMedia->metadata, 'cdn.uuid');

    Http::swap(new \Illuminate\Http\Client\Factory);
    Http::fake([
        'https://cdn.edugames.uz/api/v1/media/'.$failedUuid.'/*' => Http::response(['detail' => 'no'], 500),
        'https://cdn.edugames.uz/*' => Http::response([
            'data' => [
                'status' => 'failed',
                'scan_status' => 'clean',
                'unavailable_reason' => 'blocked',
                'edge_purge' => 'ok',
            ],
        ], 200),
    ]);

    Livewire::actingAs($admin, 'admin')
        ->test(ListLibraryBooks::class)
        ->callTableBulkAction('delete', [$failed, $done]);

    $bodies = implode("\n", libraryNotificationBodies());

    expect($bodies)->toContain('Tugallanmagan kitob')
        ->and($bodies)->toContain('olib tashlash tugallanmadi')
        ->and($bodies)->not->toContain('Fayl bloklandi')
        ->and($bodies)->not->toContain('Bloklangan kitob');
});

it('lifts a block on a restored book without hiding the earlier attempt until the lift is stored', function (): void {
    $admin = libraryAdmin();
    $book = libraryAdminBook($admin);
    $asset = $book->pdfMedia;
    $cdn = (array) data_get($asset->metadata, 'cdn');
    $cdn['status'] = 'failed';
    $cdn['unavailable_reason'] = 'blocked';
    $asset->forceFill(['metadata' => ['cdn' => $cdn]])->save();
    $book->forceFill([
        'is_active' => false,
        'takedown_outcome' => 'successful',
        'takedown_attempted_at' => now(),
    ])->save();

    Http::swap(new \Illuminate\Http\Client\Factory);
    Http::fake([
        'https://cdn.edugames.uz/*' => Http::response([
            'data' => [
                'uuid' => $cdn['uuid'],
                'status' => 'ready',
                'scan_status' => 'clean',
                'edge_purge' => 'ok',
            ],
        ], 200),
    ]);

    Livewire::actingAs($admin, 'admin')
        ->test(EditLibraryBook::class, ['record' => $book->public_id])
        ->callAction('liftBlock');

    $fresh = $book->fresh();
    $projection = (array) data_get($fresh->pdfMedia->metadata, 'cdn');

    expect($fresh->takedown_outcome)->toBe('lifted')
        ->and($projection['status'])->toBe('ready')
        ->and($projection['unavailable_reason'] ?? null)->toBeNull();
});

function libraryAdminCover(LibraryBook $book): MediaAsset
{
    $uuid = (string) Str::uuid();

    $cover = MediaAsset::query()->create([
        'uuid' => $uuid,
        'user_id' => $book->created_by_id,
        'disk' => 'cdn',
        'path' => 'cdn/'.$uuid,
        'original_name' => 'cover.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 1024,
        'kind' => 'library-cover',
        'metadata' => ['cdn' => [
            'uuid' => $uuid,
            'status' => 'ready',
            'scan_status' => 'clean',
            'visibility' => 'private',
        ]],
    ]);

    $book->forceFill(['cover_media_id' => $cover->getKey()])->save();

    return $cover;
}

it('says nothing was being served when the file was never ready', function (): void {
    $admin = libraryAdmin();
    $book = libraryAdminBook($admin);
    $uuid = (string) data_get($book->pdfMedia->metadata, 'cdn.uuid');

    Http::swap(new \Illuminate\Http\Client\Factory);
    Http::fake([
        'https://cdn.edugames.uz/*/block' => Http::response(['detail' => 'not ready'], 422),
        'https://cdn.edugames.uz/*' => Http::response(['data' => [
            'uuid' => $uuid,
            'status' => 'processing',
            'scan_status' => 'pending',
            'unavailable_reason' => null,
        ]], 200),
    ]);

    Livewire::actingAs($admin, 'admin')
        ->test(EditLibraryBook::class, ['record' => $book->public_id])
        ->callAction('delete');

    expect(implode("\n", libraryNotificationBodies()))->toContain('Fayl CDN da xizmat qilinmagan.');
});

it('releases both media rows from the edit page force delete', function (): void {
    $admin = libraryAdmin();
    $book = libraryAdminBook($admin);
    $cover = libraryAdminCover($book);
    $pdfId = $book->pdf_media_id;
    $coverId = $cover->getKey();
    $pdf = (string) data_get($book->pdfMedia->metadata, 'cdn.uuid');
    $coverUuid = (string) data_get($cover->metadata, 'cdn.uuid');

    Http::swap(new \Illuminate\Http\Client\Factory);
    Http::fake([
        'https://cdn.edugames.uz/*/block' => Http::response([
            'data' => [
                'status' => 'failed',
                'scan_status' => 'clean',
                'unavailable_reason' => 'blocked',
                'edge_purge' => 'ok',
            ],
        ], 200),
        'https://cdn.edugames.uz/*' => Http::response(['data' => []], 200),
    ]);

    app(LibraryBookManagementService::class)->softDelete($book);

    Livewire::actingAs($admin, 'admin')
        ->test(EditLibraryBook::class, ['record' => $book->public_id])
        ->callAction('forceDelete');

    expect(LibraryBook::withTrashed()->find($book->getKey()))->toBeNull()
        ->and(MediaAsset::query()->find($pdfId))->toBeNull()
        ->and(MediaAsset::query()->find($coverId))->toBeNull();

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE' && str_contains($request->url(), $pdf));
    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE' && str_contains($request->url(), $coverUuid));
});

it('releases both media rows on a bulk force delete', function (): void {
    $admin = libraryAdmin();
    $first = libraryAdminBook($admin, '-a');
    $second = libraryAdminBook($admin, '-b');
    $firstCover = libraryAdminCover($first);
    $secondCover = libraryAdminCover($second);
    $ids = [$first->pdf_media_id, $firstCover->getKey(), $second->pdf_media_id, $secondCover->getKey()];

    Http::swap(new \Illuminate\Http\Client\Factory);
    Http::fake([
        'https://cdn.edugames.uz/*/block' => Http::response([
            'data' => [
                'status' => 'failed',
                'scan_status' => 'clean',
                'unavailable_reason' => 'blocked',
                'edge_purge' => 'ok',
            ],
        ], 200),
        'https://cdn.edugames.uz/*' => Http::response(['data' => []], 200),
    ]);

    $service = app(LibraryBookManagementService::class);
    $service->softDelete($first);
    $service->softDelete($second);

    Livewire::actingAs($admin, 'admin')
        ->test(ListLibraryBooks::class)
        ->filterTable('trashed', true)
        ->callTableBulkAction('forceDelete', [
            LibraryBook::withTrashed()->find($first->getKey()),
            LibraryBook::withTrashed()->find($second->getKey()),
        ]);

    expect(LibraryBook::withTrashed()->whereIn('id', [$first->getKey(), $second->getKey()])->count())->toBe(0);

    foreach ($ids as $id) {
        expect(MediaAsset::query()->find($id))->toBeNull();
    }

    expect(collect(Http::recorded())->filter(fn (array $pair): bool => $pair[0]->method() === 'DELETE'))->toHaveCount(4);
});
