<?php

use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\SupportTicketService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('broadcasting.default', 'null');
    $this->seed(RolesAndPermissionsSeeder::class);
});

it('hands the page the read pointer the visit started with, not the one it leaves behind', function () {
    $staff = User::factory()->admin()->create();
    $owner = User::factory()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'O\'qilmagan ajratgich sinovi',
        'message' => 'Birinchi xabar.',
        'attachments' => [],
    ]);

    $ownMessage = $ticket->messages()->firstOrFail();
    $staffReply = $service->reply($staff, $ticket->refresh(), ['message' => 'Xodim javobi.', 'attachments' => []], asStaff: true);

    expect($service->lastReadMessageIdFor($owner, $ticket))->toBe((int) $ownMessage->getKey());

    $response = $this->actingAs($owner)
        ->get('/uz/support/'.$ticket->public_id)
        ->assertOk();

    // The staff reply arrived after the owner last read, so this open must still
    // report the older pointer: it is what places the divider above that reply.
    expect($response->viewData('lastReadMessageId'))->toBe((int) $ownMessage->getKey())
        ->and($response->viewData('lastReadMessageId'))->toBeLessThan((int) $staffReply->getKey());

    // The same open marked the thread read, so a second visit has nothing unread.
    $second = $this->actingAs($owner)
        ->get('/uz/support/'.$ticket->public_id)
        ->assertOk();

    expect($second->viewData('lastReadMessageId'))->toBe((int) $staffReply->getKey());
});

it('reports no unread pointer for a participant who never opened the ticket', function () {
    $owner = User::factory()->create();
    $stranger = User::factory()->admin()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Hech kim ochmagan murojaat',
        'message' => 'Birinchi xabar.',
        'attachments' => [],
    ]);

    expect($service->lastReadMessageIdFor($stranger, $ticket->refresh()))->toBe(0);
});
