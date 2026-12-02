<?php

use App\Models\AiMaterialAttempt;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\SupportTicketService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

/*
 * Guards the IDOR boundary in routes/channels.php: a user must never be able to
 * authorize a private channel scoped to another user's id. These callbacks are
 * the object-level authorization boundary for realtime notifications and the
 * per-user broadcast channel, so a regression here silently leaks another
 * user's stream.
 *
 * The suite defaults BROADCAST_CONNECTION=null, whose broadcaster short-circuits
 * /broadcasting/auth to 200 without running the channel callback. We switch to
 * the enforcing 'pusher' broadcaster (dummy creds — authorization computes an
 * HMAC locally and never touches the network) so the callback is actually run.
 */
beforeEach(function (): void {
    config()->set('broadcasting.default', 'pusher');
    config()->set('broadcasting.connections.pusher', [
        'driver' => 'pusher',
        'key' => 'test-key',
        'secret' => 'test-secret',
        'app_id' => 'test-app',
        'options' => ['cluster' => 'mt1'],
    ]);

    // Broadcast::channel() binds callbacks to whichever driver is default when
    // routes/channels.php first loads — the null driver at boot. Re-loading the
    // real channel file now binds those same callbacks onto the enforcing pusher
    // driver, so /broadcasting/auth actually runs them instead of denying every
    // request for lack of a registered channel.
    require base_path('routes/channels.php');
});

it("forbids authorizing another user's notification channel", function (): void {
    $me = User::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($me)
        ->post('/broadcasting/auth', [
            'channel_name' => 'private-users.'.$other->getKey().'.notifications',
            'socket_id' => '1234.5678',
        ])
        ->assertForbidden();
});

it("forbids authorizing another user's private user channel", function (): void {
    $me = User::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($me)
        ->post('/broadcasting/auth', [
            'channel_name' => 'private-App.Models.User.'.$other->getKey(),
            'socket_id' => '1234.5678',
        ])
        ->assertForbidden();
});

/*
 * Positive control: the same callbacks must still authorize the owner. Without
 * this, the forbid-tests above could pass simply because authorization always
 * fails (e.g. a broken callback), masking a real regression.
 */
it("authorizes a user's own notification channel", function (): void {
    $me = User::factory()->create();

    $this->actingAs($me)
        ->post('/broadcasting/auth', [
            'channel_name' => 'private-users.'.$me->getKey().'.notifications',
            'socket_id' => '1234.5678',
        ])
        ->assertOk();
});

it("authorizes a user's own private user channel", function (): void {
    $me = User::factory()->create();

    $this->actingAs($me)
        ->post('/broadcasting/auth', [
            'channel_name' => 'private-App.Models.User.'.$me->getKey(),
            'socket_id' => '1234.5678',
        ])
        ->assertOk();
});

it('forbids an unauthenticated guest from authorizing a private channel', function (): void {
    $target = User::factory()->create();

    $this->post('/broadcasting/auth', [
        'channel_name' => 'private-users.'.$target->getKey().'.notifications',
        'socket_id' => '1234.5678',
    ])->assertForbidden();
});

/*
 * The support ticket channel is the one channel whose callback is a policy
 * rather than an id comparison, and it carries a whole conversation between a
 * customer and staff. Until these cases it was the only channel in
 * routes/channels.php with no authorization test.
 */
it("forbids a stranger from authorizing someone else's ticket channel", function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $ticket = app(SupportTicketService::class)->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Hisobim boyicha savol',
        'message' => 'Toʻlov tushmadi.',
        'attachments' => [],
    ]);

    $this->actingAs($stranger)
        ->post('/broadcasting/auth', [
            'channel_name' => 'private-support.ticket.'.$ticket->public_id,
            'socket_id' => '1234.5678',
        ])
        ->assertForbidden();
});

it('authorizes the ticket owner on their own ticket channel', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $ticket = app(SupportTicketService::class)->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Hisobim boyicha savol',
        'message' => 'Toʻlov tushmadi.',
        'attachments' => [],
    ]);

    $this->actingAs($owner)
        ->post('/broadcasting/auth', [
            'channel_name' => 'private-support.ticket.'.$ticket->public_id,
            'socket_id' => '1234.5678',
        ])
        ->assertOk();
});

it('authorizes support staff on a ticket they did not open', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $staff = User::factory()->admin()->create();
    $ticket = app(SupportTicketService::class)->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Hisobim boyicha savol',
        'message' => 'Toʻlov tushmadi.',
        'attachments' => [],
    ]);

    $this->actingAs($staff)
        ->post('/broadcasting/auth', [
            'channel_name' => 'private-support.ticket.'.$ticket->public_id,
            'socket_id' => '1234.5678',
        ])
        ->assertOk();
});

it('forbids authorizing a ticket channel whose public id does not exist', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $me = User::factory()->create();

    $this->actingAs($me)
        ->post('/broadcasting/auth', [
            'channel_name' => 'private-support.ticket.doesnotexist',
            'socket_id' => '1234.5678',
        ])
        ->assertForbidden();
});

/*
 * Broadcast::routes() exempts this endpoint from CSRF verification and registers
 * it for GET as well as POST, so any third-party page can drive an authenticated
 * session at a callback that queries the database. The limiter is the only brake
 * on that, and it is registered in bootstrap/app.php rather than by the default
 * withRouting(channels:) wiring, which gives the route the `web` group alone.
 */
it('throttles the broadcasting auth endpoint', function (): void {
    $me = User::factory()->create();
    $other = User::factory()->create();
    $payload = [
        'channel_name' => 'private-users.'.$other->getKey().'.notifications',
        'socket_id' => '1234.5678',
    ];

    $this->actingAs($me);

    for ($attempt = 1; $attempt <= 60; $attempt++) {
        $this->post('/broadcasting/auth', $payload)->assertForbidden();
    }

    $this->post('/broadcasting/auth', $payload)->assertStatus(429);
});

it("forbids authorizing another teacher's AI generation attempt channel", function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    $attempt = AiMaterialAttempt::query()->create([
        'public_id' => (string) Illuminate\Support\Str::ulid(),
        'user_id' => $owner->getKey(),
        'kind' => AiMaterialAttempt::KIND_CROSSWORD,
        'status' => AiMaterialAttempt::STATUS_QUEUED,
        'locale' => 'uz',
    ]);

    $this->actingAs($other)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'private-materials.attempt.'.$attempt->public_id,
            'socket_id' => '1234.5678',
        ])
        ->assertForbidden();

    $this->actingAs($owner)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'private-materials.attempt.'.$attempt->public_id,
            'socket_id' => '1234.5678',
        ])
        ->assertOk();

    $this->actingAs($owner)
        ->postJson('/broadcasting/auth', [
            'channel_name' => 'private-materials.attempt.'.Illuminate\Support\Str::ulid(),
            'socket_id' => '1234.5678',
        ])
        ->assertForbidden();
});
