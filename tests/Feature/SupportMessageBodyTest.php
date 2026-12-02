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

function supportBodyTicket(User $owner): SupportTicket
{
    return app(SupportTicketService::class)->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Uzun xabar sinovi',
        'message' => 'Birinchi xabar.',
        'attachments' => [],
    ]);
}

it('carries a long announcement through the reply endpoint and back out whole', function () {
    $owner = User::factory()->create();
    $ticket = supportBodyTicket($owner);
    $limit = (int) config('support.messages.max_length');

    // Cyrillic and emoji: the worst case for a byte column behind encryption.
    $body = mb_substr(str_repeat('❗️Таълим кредити олиш учун аризани my.gov.uz орқали бериш мумкин. ', 200), 0, $limit);

    expect(mb_strlen($body))->toBe($limit);

    $this->actingAs($owner)
        ->postJson('/uz/support/'.$ticket->public_id.'/reply', ['message' => $body])
        ->assertOk()
        ->assertJsonPath('data.message.message', $body);

    $stored = $ticket->messages()->latest('id')->firstOrFail();

    expect(mb_strlen($stored->message))->toBe($limit)
        ->and($stored->message)->toBe($body);
});

it('refuses a body past the configured ceiling instead of storing a truncated one', function () {
    $owner = User::factory()->create();
    $ticket = supportBodyTicket($owner);
    $limit = (int) config('support.messages.max_length');

    $this->actingAs($owner)
        ->postJson('/uz/support/'.$ticket->public_id.'/reply', ['message' => str_repeat('Т', $limit + 1)])
        ->assertStatus(422)
        ->assertJsonPath('errors.message.0.code', 'max');

    expect($ticket->messages()->count())->toBe(1);
});

it('keeps the longest allowed body inside the text column it is encrypted into', function () {
    $limit = (int) config('support.messages.max_length');

    // Four bytes per character is the worst an emoji body can cost.
    $worstCase = str_repeat('🙂', $limit);
    $stored = 'enc:'.Illuminate\Support\Facades\Crypt::encryptString($worstCase);

    expect(mb_strlen($worstCase))->toBe($limit)
        ->and(strlen($stored))->toBeLessThan(65535);
});
