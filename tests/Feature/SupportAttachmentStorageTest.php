<?php

use App\Events\SupportMessageCreated;
use App\Models\MediaAsset;
use App\Models\SupportAttachment;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\SupportTicketService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    Queue::fake();
    config([
        'edugames.media.cdn.enabled' => true,
        'edugames.media.cdn.internal_url' => 'https://cdn.test',
        'edugames.media.cdn.base_url' => 'https://cdn.test',
        'edugames.media.cdn.api_prefix' => '/api/v1',
        'edugames.media.cdn.hmac_secret' => 'test-secret',
        'edugames.media.cdn.ca_bundle' => null,
        'support.attachments.scan.enabled' => true,
        'support.attachments.scan.require_clean_result' => true,
    ]);
    $this->user = User::factory()->create();
});

function supportStorageCdn(array $uploads, ?Closure $onUpload = null): void
{
    Http::fake(function (Request $request) use (&$uploads, $onUpload) {
        if ($request->method() === 'DELETE') {
            return Http::response([], 200);
        }

        if ($onUpload !== null) {
            $onUpload();
        }

        $upload = array_shift($uploads);

        return is_int($upload)
            ? Http::response([], $upload)
            : Http::response(['data' => $upload], 201);
    });
}

function supportStorageStored(string $uuid, string $state = 'clean'): array
{
    return [
        'uuid' => $uuid,
        'status' => $state === 'clean' ? 'ready' : 'failed',
        'scan_status' => $state,
        'unavailable_reason' => $state === 'clean' ? null : $state,
        'detected_mime_type' => 'image/webp',
        'size' => 2048,
    ];
}

function supportStorageDeletes(): array
{
    return collect(Http::recorded())
        ->filter(fn (array $pair): bool => $pair[0]->method() === 'DELETE')
        ->map(fn (array $pair): string => basename((string) parse_url($pair[0]->url(), PHP_URL_PATH)))
        ->values()->all();
}

function supportStoragePayload(array $files): array
{
    return [
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Rasmlar',
        'message' => 'Uzoq yozilgan matn',
        'attachments' => $files,
    ];
}

function supportStorageTicket(User $user): SupportTicket
{
    return app(SupportTicketService::class)->createTicket($user, [
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Mavjud murojaat',
        'message' => 'Birinchi xabar',
    ]);
}

it('names the oversized picture, keeps the typed text and leaves no stored file behind', function (): void {
    [$first, $second] = [(string) Str::uuid(), (string) Str::uuid()];
    supportStorageCdn([supportStorageStored($first), supportStorageStored($second)]);

    $this->actingAs($this->user)
        ->from('/en/support/new')
        ->post('/en/support/new', supportStoragePayload([
            UploadedFile::fake()->image('one.png', 20, 20),
            UploadedFile::fake()->image('two.png', 20, 20),
            UploadedFile::fake()->image('three.png', 8160, 10),
        ]))
        ->assertRedirect('/en/support/new')
        ->assertSessionHasErrors(['attachments' => 'The picture has too many pixels. Make it smaller and attach it again.'])
        ->assertSessionHasInput('message', 'Uzoq yozilgan matn');

    expect(SupportTicket::query()->count())->toBe(0)
        ->and(MediaAsset::withTrashed()->count())->toBe(0)
        ->and(supportStorageDeletes())->toEqualCanonicalizing([$first, $second]);
});

it('answers a storage outage with a retry message and removes the files already stored', function (): void {
    $first = (string) Str::uuid();
    supportStorageCdn([supportStorageStored($first), 503, 503]);

    $this->actingAs($this->user)
        ->from('/en/support/new')
        ->post('/en/support/new', supportStoragePayload([
            UploadedFile::fake()->image('one.png', 20, 20),
            UploadedFile::fake()->create('two.pdf', 2, 'application/pdf'),
        ]))
        ->assertRedirect('/en/support/new')
        ->assertSessionHasErrors(['attachments' => 'The file could not be saved, so the message was not sent. Please try again in a moment.'])
        ->assertSessionHasInput('message', 'Uzoq yozilgan matn');

    expect(SupportTicket::query()->count())->toBe(0)
        ->and(MediaAsset::withTrashed()->count())->toBe(0)
        ->and(supportStorageDeletes())->toBe([$first]);
});

it('answers a reply with a validation error while the storage is out', function (): void {
    supportStorageCdn([503, 503]);
    $ticket = supportStorageTicket($this->user);

    $this->actingAs($this->user)
        ->postJson('/en/support/'.$ticket->public_id.'/reply', [
            'message' => 'Javob',
            'attachments' => [UploadedFile::fake()->create('two.pdf', 2, 'application/pdf')],
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.attachments.0.message', 'The file could not be saved, so the message was not sent. Please try again in a moment.');

    expect($ticket->messages()->count())->toBe(1);
});

it('answers a failed write to our own disk with the same message', function (): void {
    config(['edugames.media.cdn.enabled' => false, 'support.attachments.scan.enabled' => false]);
    Storage::fake('local');
    Storage::shouldReceive('disk')->with('local')->andReturn(Mockery::mock(['put' => false]));

    $this->actingAs($this->user)
        ->from('/en/support/new')
        ->post('/en/support/new', supportStoragePayload([UploadedFile::fake()->image('one.png', 20, 20)]))
        ->assertRedirect('/en/support/new')
        ->assertSessionHasErrors(['attachments' => 'The file could not be saved, so the message was not sent. Please try again in a moment.']);

    expect(SupportTicket::query()->count())->toBe(0);
});

it('keeps a blocked file with its row and removes only the files stored beside it', function (): void {
    [$first, $blocked] = [(string) Str::uuid(), (string) Str::uuid()];
    supportStorageCdn([supportStorageStored($first), supportStorageStored($blocked, 'blocked')]);

    $this->actingAs($this->user)
        ->post('/en/support/new', supportStoragePayload([
            UploadedFile::fake()->image('one.png', 20, 20),
            UploadedFile::fake()->image('two.png', 20, 20),
        ]))
        ->assertSessionHasErrors('attachments');

    expect(SupportTicket::query()->count())->toBe(0)
        ->and(MediaAsset::query()->pluck('uuid')->all())->toBe([$blocked])
        ->and(supportStorageDeletes())->toBe([$first]);
});

it('stores the files before the transaction and removes them when the message is not saved', function (string $action): void {
    $uuid = (string) Str::uuid();
    $levels = [];
    $ticket = supportStorageTicket($this->user);
    $outside = DB::transactionLevel();

    supportStorageCdn([supportStorageStored($uuid)], function () use (&$levels, $ticket): void {
        $levels[] = DB::transactionLevel();
        $ticket->newQuery()->whereKey($ticket->getKey())->update(['status' => SupportTicket::STATUS_CLOSED]);
    });

    $files = [UploadedFile::fake()->image('one.png', 20, 20)];
    $service = app(SupportTicketService::class);

    if ($action === 'create') {
        SupportAttachment::creating(fn () => throw new LogicException('not saved'));
    }

    expect(fn () => $action === 'create'
        ? $service->createTicket($this->user, supportStoragePayload($files))
        : $service->reply($this->user, $ticket, ['message' => 'Javob', 'attachments' => $files]))
        ->toThrow($action === 'create' ? LogicException::class : ValidationException::class);

    expect($levels)->toBe([$outside])
        ->and(SupportMessage::query()->count())->toBe(1)
        ->and(MediaAsset::withTrashed()->count())->toBe(0)
        ->and(supportStorageDeletes())->toBe([$uuid]);
})->with(['create', 'reply'])->after(fn () => SupportAttachment::flushEventListeners());

it('keeps the files of a message that was saved before a later step failed', function (): void {
    $uuid = (string) Str::uuid();
    supportStorageCdn([supportStorageStored($uuid)]);
    Event::listen(SupportMessageCreated::class, fn () => throw new LogicException('after the save'));

    expect(fn () => app(SupportTicketService::class)->createTicket(
        $this->user,
        supportStoragePayload([UploadedFile::fake()->image('one.png', 20, 20)]),
    ))->toThrow(LogicException::class);

    expect(SupportAttachment::query()->count())->toBe(1)
        ->and(MediaAsset::query()->pluck('uuid')->all())->toBe([$uuid])
        ->and(supportStorageDeletes())->toBe([]);
});

it('attaches every stored file to the saved message', function (string $action): void {
    $uuids = [(string) Str::uuid(), (string) Str::uuid()];
    $ticket = supportStorageTicket($this->user);
    supportStorageCdn(array_map(supportStorageStored(...), $uuids));
    $files = [UploadedFile::fake()->image('one.png', 20, 20), UploadedFile::fake()->create('two.pdf', 2, 'application/pdf')];
    $service = app(SupportTicketService::class);

    $message = $action === 'create'
        ? $service->createTicket($this->user, supportStoragePayload($files))->messages->first()
        : $service->reply($this->user, $ticket, ['message' => '', 'attachments' => $files]);

    expect($message->attachments->map(fn (SupportAttachment $attachment): string => $attachment->media->uuid)->all())->toBe($uuids)
        ->and(supportStorageDeletes())->toBe([]);
})->with(['create', 'reply']);

it('has the storage messages in every language', function (string $locale): void {
    foreach (['attachment_too_large', 'attachment_failed'] as $key) {
        expect(trans()->hasForLocale('support.errors.'.$key, $locale))->toBeTrue();
    }
})->with(['en', 'uz', 'ru', 'de', 'es']);
