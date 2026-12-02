<?php

use App\Filament\Resources\LibraryBooks\LibraryBookResource;
use App\Filament\Resources\LibraryBooks\Pages\EditLibraryBook;
use App\Filament\Resources\LibraryBooks\Pages\ListLibraryBooks;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Library\LibraryBookManagementService;
use App\Services\Media\CdnMediaRefused;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    Filament::setCurrentPanel('admin');
});

function libraryAdmin(string $role = 'superadmin'): User
{
    $admin = User::factory()->admin()->create();
    $admin->assignRole(config('admin.roles.'.$role));

    return $admin->fresh();
}

function libraryAdminBook(User $operator): LibraryBook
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
        'slug' => 'adabiyot-5-sinf',
        'active_slug' => 'adabiyot-5-sinf',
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
