<?php

use App\Models\MediaAsset;
use App\Models\SupportAttachment;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.media.cdn.enabled', true);
    config()->set('edugames.media.cdn.internal_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.base_url', 'https://cdn.test');
    config()->set('edugames.media.cdn.api_prefix', '/api/v1');
    config()->set('edugames.media.cdn.hmac_secret', 'test-secret');
    config()->set('edugames.media.cdn.ca_bundle', null);
    config()->set('support.attachments.scan.enabled', true);
    config()->set('support.attachments.scan.require_clean_result', true);
});

function supportScanTicketPayload(UploadedFile $file): array
{
    return [
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Attachment scan delegation',
        'message' => 'One attachment, one scanner.',
        'attachments' => [$file],
    ];
}

it('leaves the scan to the cdn that stores the attachment', function (): void {
    // A local scanner that refuses everything: reaching it at all fails the request,
    // so a created ticket is proof the CDN-backed upload never called it.
    config()->set('support.attachments.scan.binary', PHP_BINARY);
    config()->set('support.attachments.scan.arguments', ['-r', 'exit(1);']);

    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response([
            'data' => [
                'uuid' => (string) Str::uuid(),
                'status' => 'ready',
                'scan_status' => 'clean',
                'detected_mime_type' => 'application/pdf',
                'size' => 2048,
            ],
        ], 201),
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/support/new', supportScanTicketPayload(
            UploadedFile::fake()->create('report.pdf', 2, 'application/pdf'),
        ))
        ->assertSessionHasNoErrors();

    expect(SupportTicket::query()->count())->toBe(1)
        ->and(SupportAttachment::query()->count())->toBe(1)
        ->and(MediaAsset::query()->value('disk'))->toBe('cdn');
});

it('refuses an attachment the cdn reports infected and takes the bytes back', function (): void {
    config()->set('support.attachments.scan.binary', PHP_BINARY);
    config()->set('support.attachments.scan.arguments', ['-r', 'exit(0);']);
    config()->set('edugames.media.cdn.poll_ready_attempts', 1);
    config()->set('edugames.media.cdn.poll_ready_sleep_ms', 50);

    $quarantined = [
        'uuid' => (string) Str::uuid(),
        'status' => 'quarantined',
        'scan_status' => 'infected',
        'unavailable_reason' => 'infected',
        'detected_mime_type' => 'application/pdf',
        'size' => 2048,
    ];

    Http::fake([
        'https://cdn.test/api/v1/media/upload' => Http::response(['data' => $quarantined], 201),
        'https://cdn.test/api/v1/media/*' => Http::response(['data' => $quarantined], 200),
    ]);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/support/new', supportScanTicketPayload(
            UploadedFile::fake()->create('report.pdf', 2, 'application/pdf'),
        ))
        ->assertSessionHasErrors('attachments');

    $deleted = collect(Http::recorded())
        ->contains(fn (array $pair): bool => $pair[0] instanceof Request && $pair[0]->method() === 'DELETE');

    expect(SupportTicket::query()->count())->toBe(0)
        ->and(SupportAttachment::query()->count())->toBe(0)
        ->and(MediaAsset::query()->count())->toBe(0)
        ->and($deleted)->toBeTrue();
});

it('still scans locally when the bytes stay on our own disk', function (): void {
    config()->set('edugames.media.cdn.enabled', false);
    config()->set('support.attachments.scan.binary', PHP_BINARY);
    config()->set('support.attachments.scan.arguments', ['-r', 'exit(1);']);

    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/support/new', supportScanTicketPayload(
            UploadedFile::fake()->create('report.pdf', 2, 'application/pdf'),
        ))
        ->assertSessionHasErrors('attachments');

    expect(SupportTicket::query()->count())->toBe(0);
});
