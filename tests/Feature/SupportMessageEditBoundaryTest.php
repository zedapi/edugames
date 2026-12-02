<?php

use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\SupportTicketService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('broadcasting.default', 'null');
    $this->seed(RolesAndPermissionsSeeder::class);
    Storage::fake('local');
});

function supportTicketWithAttachmentOnlyReply(User $owner): array
{
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Ilova bilan murojaat',
        'message' => 'Birinchi xabar matni.',
        'attachments' => [],
    ]);

    $message = $service->reply($owner, $ticket->refresh(), [
        'message' => '',
        'attachments' => [UploadedFile::fake()->create('dalil.pdf', 4, 'application/pdf')],
    ]);

    return [$ticket, $message];
}

it('never offers an edit on a message whose only content is an attachment', function () {
    $owner = User::factory()->create();
    [, $message] = supportTicketWithAttachmentOnlyReply($owner);
    $service = app(SupportTicketService::class);

    expect(trim((string) $message->message))->toBe('')
        ->and($message->attachments()->count())->toBe(1);

    $payload = $service->presentMessage($message->fresh(), (int) $owner->getKey());

    expect($payload['canEdit'])->toBeFalse()
        ->and($payload['canDelete'])->toBeTrue()
        ->and($payload['rawMessage'])->toBe('');
});

it('keeps editing a message that carries text', function () {
    $owner = User::factory()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Matnli murojaat',
        'message' => 'Birinchi xabar matni.',
        'attachments' => [],
    ]);

    $message = $ticket->messages()->firstOrFail();
    $payload = $service->presentMessage($message, (int) $owner->getKey());

    expect($payload['canEdit'])->toBeTrue()
        ->and($payload['rawMessage'])->toBe('Birinchi xabar matni.');
});

it('refuses the empty body an attachment-only edit would post', function () {
    $owner = User::factory()->create();
    [$ticket, $message] = supportTicketWithAttachmentOnlyReply($owner);

    $this->actingAs($owner)
        ->patchJson('/uz/support/'.$ticket->public_id.'/messages/'.$message->getKey(), ['message' => ''])
        ->assertStatus(422)
        ->assertJsonPath('errors.message.0.code', 'required');
});
