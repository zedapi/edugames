<?php

use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Support\LegacySupportSqlImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('imports support tickets messages and status history while skipping missing attachment files', function (): void {
    User::factory()->create([
        'id' => 1,
        'email' => 'admin@example.com',
        'username' => 'adminuser',
    ]);
    User::factory()->create([
        'id' => 42,
        'email' => 'owner@example.com',
        'username' => 'owneruser',
        'locale' => 'en',
    ]);

    $path = storage_path('framework/testing/legacy-support-'.Str::uuid().'.sql');
    File::ensureDirectoryExists(dirname($path));
    File::put($path, <<<'SQL'
INSERT INTO `support_tickets` (`id`, `public_id`, `user_id`, `category`, `subject`, `status`, `priority`, `assigned_admin_id`, `last_message_at`, `created_at`, `updated_at`, `closed_at`) VALUES
(10, 'e68fc999-4ffd-4e88-95bc-afb3fa498817', 42, 'financial', 'Need billing help', 'answered', 'normal', 1, '2026-02-11 08:46:20', '2026-02-11 03:19:40', '2026-02-11 08:46:20', NULL);
INSERT INTO `support_ticket_messages` (`id`, `ticket_id`, `sender_id`, `sender_role`, `reply_to_id`, `is_deleted`, `deleted_at`, `deleted_by`, `message`, `created_at`, `updated_at`) VALUES
(100, 10, 42, 'user', NULL, 0, NULL, NULL, 'My payment did not activate.', '2026-02-11 03:19:40', NULL),
(101, 10, 1, 'admin', NULL, 0, NULL, NULL, 'We activated it manually.', '2026-02-11 08:46:20', NULL);
INSERT INTO `support_ticket_status_history` (`id`, `ticket_id`, `old_status`, `new_status`, `actor_id`, `actor_role`, `note`, `created_at`) VALUES
(200, 10, NULL, 'new', 42, 'user', 'Ticket yaratildi', '2026-02-11 03:19:40'),
(201, 10, 'new', 'answered', 1, 'admin', 'Status yangilandi', '2026-02-11 08:46:20');
INSERT INTO `support_ticket_attachments` (`id`, `message_id`, `original_name`, `stored_name`, `storage_path`, `mime_type`, `size_bytes`, `created_at`) VALUES
(300, 100, 'missing.png', 'missing.png', '2026/02/missing.png', 'image/png', 1234, '2026-02-11 03:19:40');
SQL);

    $this->artisan('legacy:import-support', ['source' => $path, '--uploads' => storage_path('framework/testing/no-uploads')])
        ->expectsOutputToContain('PREVIEW')
        ->assertSuccessful();

    $this->artisan('legacy:import-support', [
        'source' => $path,
        '--uploads' => storage_path('framework/testing/no-uploads'),
        '--apply' => true,
    ])
        ->expectsConfirmation('Apply the legacy support import?', 'yes')
        ->expectsOutputToContain('APPLIED')
        ->assertSuccessful();

    $ticket = SupportTicket::query()->find(10);

    expect($ticket)->not->toBeNull()
        ->and($ticket?->number)->toBe('SUP-10')
        ->and($ticket?->category)->toBe('billing')
        ->and($ticket?->subject)->toBe('Need billing help')
        ->and($ticket?->status)->toBe('answered')
        ->and(SupportMessage::query()->count())->toBe(2)
        ->and(SupportMessage::query()->find(100)?->message)->toBe('My payment did not activate.')
        ->and(DB::table('support_ticket_events')->where('kind', 'status')->count())->toBe(2)
        ->and(DB::table('support_participants')->count())->toBe(2)
        ->and(DB::table('support_ticket_events')->where('kind', 'assignment')->count())->toBe(1)
        ->and(DB::table('support_attachments')->count())->toBe(0);

    File::delete($path);
});

it('imports only missing support tickets without changing existing tickets', function (): void {
    User::factory()->create(['id' => 42, 'email' => 'owner-delta@example.com', 'username' => 'ownerdelta', 'locale' => 'uz']);

    $path = storage_path('framework/testing/legacy-support-delta-'.Str::uuid().'.sql');
    File::put($path, <<<'SQL'
INSERT INTO `support_tickets` (`id`, `public_id`, `user_id`, `category`, `subject`, `status`, `priority`, `assigned_admin_id`, `last_message_at`, `created_at`, `updated_at`, `closed_at`) VALUES
(10, 'e68fc999-4ffd-4e88-95bc-afb3fa498817', 42, 'financial', 'Need billing help', 'answered', 'normal', NULL, '2026-02-11 08:46:20', '2026-02-11 03:19:40', '2026-02-11 08:46:20', NULL);
INSERT INTO `support_ticket_messages` (`id`, `ticket_id`, `sender_id`, `sender_role`, `reply_to_id`, `is_deleted`, `deleted_at`, `deleted_by`, `message`, `created_at`, `updated_at`) VALUES
(100, 10, 42, 'user', NULL, 0, NULL, NULL, 'My payment did not activate.', '2026-02-11 03:19:40', NULL);
INSERT INTO `support_ticket_status_history` (`id`, `ticket_id`, `old_status`, `new_status`, `actor_id`, `actor_role`, `note`, `created_at`) VALUES
(200, 10, NULL, 'new', 42, 'user', 'Ticket yaratildi', '2026-02-11 03:19:40');
SQL);

    try {
        $importer = LegacySupportSqlImporter::make($path, storage_path('framework/testing/no-uploads'));
        $importer->apply();

        SupportTicket::query()->whereKey(10)->update(['subject' => 'Current subject']);
        SupportMessage::query()->whereKey(100)->delete();

        $report = $importer->applyMissing();

        expect($report['tickets']['existing'])->toBe(1)
            ->and($report['tickets']['inserted'])->toBe(0)
            ->and(SupportTicket::query()->whereKey(10)->value('subject'))->toBe('Current subject')
            ->and(SupportMessage::query()->whereKey(100)->exists())->toBeFalse();
    } finally {
        File::delete($path);
    }
});

it('resolves support attachments from the legacy storage/support tree', function (): void {
    User::factory()->create([
        'id' => 1,
        'email' => 'admin2@example.com',
        'username' => 'adminuser2',
    ]);
    User::factory()->create([
        'id' => 52,
        'email' => 'owner2@example.com',
        'username' => 'owneruser2',
        'locale' => 'uz',
    ]);

    $path = storage_path('framework/testing/legacy-support-path-'.Str::uuid().'.sql');
    $uploadsRoot = storage_path('framework/testing/legacy-support-storage-'.Str::uuid());
    File::ensureDirectoryExists(dirname($path));
    File::ensureDirectoryExists($uploadsRoot.'/support/2026/02');
    File::copy(base_path('tests/Fixtures/avatar-fixture.png'), $uploadsRoot.'/support/2026/02/found.png');

    File::put($path, <<<'SQL'
INSERT INTO `support_tickets` (`id`, `public_id`, `user_id`, `category`, `subject`, `status`, `priority`, `assigned_admin_id`, `last_message_at`, `created_at`, `updated_at`, `closed_at`) VALUES
(20, 'e68fc999-4ffd-4e88-95bc-afb3fa498818', 52, 'technical', 'Attachment test', 'answered', 'normal', 1, '2026-02-11 08:46:20', '2026-02-11 03:19:40', '2026-02-11 08:46:20', NULL);
INSERT INTO `support_ticket_messages` (`id`, `ticket_id`, `sender_id`, `sender_role`, `reply_to_id`, `is_deleted`, `deleted_at`, `deleted_by`, `message`, `created_at`, `updated_at`) VALUES
(110, 20, 52, 'user', NULL, 0, NULL, NULL, 'See attachment.', '2026-02-11 03:19:40', NULL);
INSERT INTO `support_ticket_status_history` (`id`, `ticket_id`, `old_status`, `new_status`, `actor_id`, `actor_role`, `note`, `created_at`) VALUES
(210, 20, NULL, 'answered', 1, 'admin', 'Imported', '2026-02-11 08:46:20');
INSERT INTO `support_ticket_attachments` (`id`, `message_id`, `original_name`, `stored_name`, `storage_path`, `mime_type`, `size_bytes`, `created_at`) VALUES
(310, 110, 'found.png', 'found.png', '2026/02/found.png', 'text/plain', 999999, '2026-02-11 03:19:40');
SQL);

    $this->artisan('legacy:import-support', [
        'source' => $path,
        '--uploads' => $uploadsRoot,
        '--apply' => true,
    ])
        ->expectsConfirmation('Apply the legacy support import?', 'yes')
        ->expectsOutputToContain('APPLIED')
        ->assertSuccessful();

    $attachment = DB::table('support_attachments')->first();
    $media = DB::table('media_assets')->first();

    expect($attachment)->not->toBeNull()
        ->and($media)->not->toBeNull()
        ->and($media?->disk)->toBe('local')
        ->and($media?->mime_type)->toBe('image/png')
        ->and((int) $media?->size_bytes)->toBe(File::size(base_path('tests/Fixtures/avatar-fixture.png')))
        ->and((string) $media?->path)->toContain('support/LSPT');

    File::delete($path);
    File::deleteDirectory($uploadsRoot);
});

it('refuses support attachment paths that escape the uploads root', function (): void {
    User::factory()->create([
        'id' => 62,
        'email' => 'owner62@example.com',
        'username' => 'owneruser62',
        'locale' => 'uz',
    ]);

    $path = storage_path('framework/testing/legacy-support-traversal-'.Str::uuid().'.sql');
    $uploadsRoot = storage_path('framework/testing/legacy-support-storage-'.Str::uuid());
    $escapedPath = dirname($uploadsRoot).'/escaped.png';
    File::ensureDirectoryExists(dirname($path));
    File::ensureDirectoryExists($uploadsRoot);
    File::copy(base_path('tests/Fixtures/avatar-fixture.png'), $escapedPath);

    File::put($path, <<<'SQL'
INSERT INTO `support_tickets` (`id`, `public_id`, `user_id`, `category`, `subject`, `status`, `priority`, `assigned_admin_id`, `last_message_at`, `created_at`, `updated_at`, `closed_at`) VALUES
(30, 'e68fc999-4ffd-4e88-95bc-afb3fa498819', 62, 'technical', 'Traversal test', 'answered', 'normal', NULL, '2026-02-11 08:46:20', '2026-02-11 03:19:40', '2026-02-11 08:46:20', NULL);
INSERT INTO `support_ticket_messages` (`id`, `ticket_id`, `sender_id`, `sender_role`, `reply_to_id`, `is_deleted`, `deleted_at`, `deleted_by`, `message`, `created_at`, `updated_at`) VALUES
(120, 30, 62, 'user', NULL, 0, NULL, NULL, 'See attachment.', '2026-02-11 03:19:40', NULL);
INSERT INTO `support_ticket_attachments` (`id`, `message_id`, `original_name`, `stored_name`, `storage_path`, `mime_type`, `size_bytes`, `created_at`) VALUES
(320, 120, 'escaped.png', 'escaped.png', '../escaped.png', 'image/png', 100, '2026-02-11 03:19:40');
SQL);

    $this->artisan('legacy:import-support', [
        'source' => $path,
        '--uploads' => $uploadsRoot,
        '--apply' => true,
    ])
        ->expectsConfirmation('Apply the legacy support import?', 'yes')
        ->expectsOutputToContain('APPLIED')
        ->assertSuccessful();

    expect(DB::table('support_attachments')->count())->toBe(0)
        ->and(DB::table('media_assets')->where('original_name', 'escaped.png')->exists())->toBeFalse();

    File::delete($path);
    File::delete($escapedPath);
    File::deleteDirectory($uploadsRoot);
});

it('uploads imported support attachments through the cdn as private media when enabled', function (): void {
    Storage::fake('local');

    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.base_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    config()->set('edugames.media.cdn.poll_ready_attempts', 1);
    config()->set('edugames.media.cdn.poll_ready_sleep_ms', 50);

    $uuid = (string) Str::uuid();
    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response([
            'data' => [
                'uuid' => $uuid,
                'type' => 'image',
                'status' => 'ready',
                'visibility' => 'private',
                'scan_status' => 'clean',
                'mime_type' => 'image/png',
                'detected_mime_type' => 'image/png',
                'size' => 1234,
                'preview_url' => null,
                'variants' => null,
                'width' => 96,
                'height' => 96,
                'duration' => null,
                'created_at' => '2026-07-12T09:14:00Z',
            ],
        ], 201),
    ]);

    User::factory()->create([
        'id' => 72,
        'email' => 'owner72@example.com',
        'username' => 'owneruser72',
        'locale' => 'uz',
    ]);

    $path = storage_path('framework/testing/legacy-support-cdn-'.Str::uuid().'.sql');
    $uploadsRoot = storage_path('framework/testing/legacy-support-storage-'.Str::uuid());
    File::ensureDirectoryExists(dirname($path));
    File::ensureDirectoryExists($uploadsRoot.'/support/2026/02');
    File::copy(base_path('tests/Fixtures/avatar-fixture.png'), $uploadsRoot.'/support/2026/02/cdn.png');

    File::put($path, <<<'SQL'
INSERT INTO `support_tickets` (`id`, `public_id`, `user_id`, `category`, `subject`, `status`, `priority`, `assigned_admin_id`, `last_message_at`, `created_at`, `updated_at`, `closed_at`) VALUES
(40, 'e68fc999-4ffd-4e88-95bc-afb3fa498820', 72, 'technical', 'CDN test', 'answered', 'normal', NULL, '2026-02-11 08:46:20', '2026-02-11 03:19:40', '2026-02-11 08:46:20', NULL);
INSERT INTO `support_ticket_messages` (`id`, `ticket_id`, `sender_id`, `sender_role`, `reply_to_id`, `is_deleted`, `deleted_at`, `deleted_by`, `message`, `created_at`, `updated_at`) VALUES
(130, 40, 72, 'user', NULL, 0, NULL, NULL, 'See attachment.', '2026-02-11 03:19:40', NULL);
INSERT INTO `support_ticket_attachments` (`id`, `message_id`, `original_name`, `stored_name`, `storage_path`, `mime_type`, `size_bytes`, `created_at`) VALUES
(330, 130, 'cdn.png', 'cdn.png', '2026/02/cdn.png', 'image/png', 100, '2026-02-11 03:19:40');
SQL);

    $this->artisan('legacy:import-support', [
        'source' => $path,
        '--uploads' => $uploadsRoot,
        '--apply' => true,
    ])
        ->expectsConfirmation('Apply the legacy support import?', 'yes')
        ->expectsOutputToContain('APPLIED')
        ->assertSuccessful();

    $media = DB::table('media_assets')->first();

    expect($media)->not->toBeNull()
        ->and($media?->disk)->toBe('cdn')
        ->and($media?->path)->toBe('cdn/'.$uuid)
        ->and($media?->user_id)->toBe(72)
        ->and($media?->mime_type)->toBe('image/png');

    expect(Storage::disk('local')->allFiles())->toBe([]);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://cdn.test/api/v1/media/upload'
        && $request->header('X-Edugames-User-Id')[0] === '72'
        && $request->header('X-Edugames-Permissions')[0] === 'media.upload,media.download');

    File::delete($path);
    File::deleteDirectory($uploadsRoot);
});
