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
});

it('never hands a support payload the user row a participant is stored under', function () {
    $staff = User::factory()->admin()->create();
    $customer = User::factory()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($customer, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Identifikator sinovi',
        'message' => 'Birinchi xabar.',
        'attachments' => [],
    ]);

    $ticket->forceFill(['assigned_admin_id' => $staff->getKey()])->save();
    $service->reply($staff, $ticket->refresh(), ['message' => 'Xodim javobi.', 'attachments' => []], asStaff: true);

    $response = $this->actingAs($customer)
        ->postJson('/uz/support/'.$ticket->public_id.'/reply', ['message' => 'Rahmat, tushunarli.'])
        ->assertOk();

    $response->assertJsonMissingPath('data.message.senderId')
        ->assertJsonMissingPath('data.ticket.assignedAdmin.userId');

    $encoded = $response->getContent();

    foreach ([$staff->getKey(), $customer->getKey()] as $userId) {
        expect($encoded)->not->toContain('"senderRef":"'.$userId.'"')
            ->and($encoded)->not->toContain('"ref":"'.$userId.'"');
    }

    expect($response->json('data.ticket.assignedAdmin.ref'))
        ->toBe($service->participantRef($ticket, $staff->getKey()))
        ->and($response->json('data.message.senderRef'))
        ->toBe($service->participantRef($ticket, $customer->getKey()));
});

it('gives the same participant a different reference in every ticket', function () {
    $staff = User::factory()->admin()->create();
    $service = app(SupportTicketService::class);

    $first = $service->createTicket($staff, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Birinchi murojaat',
        'message' => 'Birinchi xabar.',
        'attachments' => [],
    ]);

    $second = $service->createTicket($staff, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Ikkinchi murojaat',
        'message' => 'Ikkinchi xabar.',
        'attachments' => [],
    ]);

    expect($service->participantRef($first, $staff->getKey()))
        ->not->toBe($service->participantRef($second, $staff->getKey()))
        ->and($service->participantRef($first, null))->toBeNull()
        ->and($service->participantRef(null, $staff->getKey()))->toBeNull();
});

it('addresses a support attachment by its uuid alone', function () {
    Storage::fake('local');

    $customer = User::factory()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($customer, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Ilova sinovi',
        'message' => 'Faylni yuboraman.',
        'attachments' => [UploadedFile::fake()->create('dalil.pdf', 4, 'application/pdf')],
    ]);

    $attachment = $ticket->messages()->firstOrFail()->attachments()->firstOrFail();
    $payload = $service->presentAttachment($attachment);

    expect($payload)->not->toHaveKey('id')
        ->and($payload['uuid'])->toBe($attachment->uuid);
});

it('hands staff the counterpart as a reference rather than a user row', function () {
    $staff = User::factory()->admin()->create();
    $customer = User::factory()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($customer, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Hamkor sinovi',
        'message' => 'Birinchi xabar.',
        'attachments' => [],
    ]);

    $counterpart = $service->presentCounterpart($ticket->refresh(), $staff);

    expect($counterpart)->not->toBeNull()
        ->and($counterpart)->not->toHaveKey('userId')
        ->and($counterpart['ref'])->toBe($service->participantRef($ticket, $customer->getKey()));
});
