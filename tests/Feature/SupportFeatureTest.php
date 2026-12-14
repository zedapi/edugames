<?php

use App\Events\SupportParticipantUpdated;
use App\Models\NotificationRecipient;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\SupportTicketEvent;
use App\Models\User;
use App\Services\Security\MalwareScanner;
use App\Services\Support\SupportTicketService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function () {
    config()->set('broadcasting.default', 'null');
});

it('lets a user create a support ticket without priority and stores private attachments', function () {
    Storage::fake('local');

    $user = User::factory()->create();
    $file = UploadedFile::fake()->create('error.txt', 2, 'text/plain');

    $this->actingAs($user)
        ->post('/uz/support/new', [
            'category' => SupportTicket::CATEGORY_TECHNICAL,
            'subject' => 'Video dars ochilmayapti',
            'message' => 'Darsni ochganimda xatolik chiqyapti.',
            'priority' => 'high',
            'attachments' => [$file],
        ])
        ->assertRedirect();

    expect(Schema::hasColumn('support_tickets', 'priority'))->toBeFalse();

    $ticket = SupportTicket::query()->with('messages.attachments.media')->firstOrFail();
    $message = $ticket->messages->first();
    $attachment = $message->attachments->first();
    $rawTicket = DB::table('support_tickets')->where('id', $ticket->getKey())->first();

    expect($ticket->subject)->toBe('Video dars ochilmayapti')
        ->and($ticket->status)->toBe(SupportTicket::STATUS_NEW)
        ->and($ticket->category)->toBe(SupportTicket::CATEGORY_TECHNICAL)
        ->and($ticket->number)->toStartWith('SUP-')
        ->and($rawTicket->subject)->toStartWith('enc:')
        ->and($rawTicket->subject)->not->toBe('Video dars ochilmayapti')
        ->and($rawTicket->category)->toStartWith('enc:')
        ->and($rawTicket->status)->toStartWith('enc:')
        ->and($rawTicket->category_key)->toBe(SupportTicket::categoryKey(SupportTicket::CATEGORY_TECHNICAL))
        ->and($rawTicket->status_key)->toBe(SupportTicket::statusKey(SupportTicket::STATUS_NEW))
        ->and($message->sender_role)->toBe(SupportMessage::ROLE_USER)
        ->and(DB::table('support_messages')->where('id', $message->getKey())->value('message'))->toStartWith('enc:')
        ->and(DB::table('support_messages')->where('id', $message->getKey())->value('message'))->not->toBe('Darsni ochganimda xatolik chiqyapti.')
        ->and($attachment)->not->toBeNull()
        ->and($attachment->uuid)->not->toBeNull()
        ->and($attachment->media->disk)->toBe('local')
        ->and($attachment->media->kind)->toBe('support-attachment');

    Storage::disk('local')->assertExists($attachment->media->path);

    $this->actingAs($user)
        ->get('/uz/support/'.$ticket->public_id)
        ->assertOk()
        ->assertSee('Video dars ochilmayapti')
        ->assertSee('Darsni ochganimda xatolik chiqyapti.');
});

it('keeps prepared support create attachments bound to the native file input before submit', function () {
    $source = file_get_contents(resource_path('js/app.js'));
    $start = strpos($source, 'window.supportAttachmentUpload = (config = {}) => ({');
    $segment = $start === false ? '' : substr($source, $start, 5000);

    expect($start)->not->toBeFalse()
        ->and(preg_match('/await this\\.ingestSelectedFiles\\(files, \\{\\s*append: true,\\s*input,\\s*resetInput: false,\\s*\\}\\);/m', $segment))->toBe(1);
});

it('rejects support attachments when malware scanning fails closed', function () {
    Storage::fake('local');

    config()->set('support.attachments.scan.enabled', true);
    config()->set('support.attachments.scan.require_clean_result', true);
    config()->set('support.attachments.scan.binary', PHP_BINARY);
    config()->set('support.attachments.scan.arguments', ['-r', 'exit(1);']);

    $user = User::factory()->create();
    $file = UploadedFile::fake()->create('invoice.pdf', 2, 'application/pdf');

    $this->actingAs($user)
        ->post('/uz/support/new', [
            'category' => SupportTicket::CATEGORY_TECHNICAL,
            'subject' => 'Scan check',
            'message' => 'Attachment should fail.',
            'attachments' => [$file],
        ])
        ->assertSessionHasErrors('attachments');

    expect(SupportTicket::query()->count())->toBe(0);
});

it('fails closed when the malware scanner binary is unavailable', function () {
    config()->set('support.attachments.scan.enabled', true);
    config()->set('support.attachments.scan.require_clean_result', true);
    config()->set('support.attachments.scan.binary', base_path('missing-clamscan-binary'));
    config()->set('support.attachments.scan.database', '');

    $file = UploadedFile::fake()->create('invoice.pdf', 2, 'application/pdf');

    expect(fn () => app(MalwareScanner::class)->assertClean($file))
        ->toThrow(ValidationException::class);
});

it('fails closed when malware scanning times out', function () {
    config()->set('support.attachments.scan.enabled', true);
    config()->set('support.attachments.scan.require_clean_result', true);
    config()->set('support.attachments.scan.binary', PHP_BINARY);
    config()->set('support.attachments.scan.database', '');
    config()->set('support.attachments.scan.arguments', ['-r', 'usleep(1500000);']);
    config()->set('support.attachments.scan.timeout', 1);

    $file = UploadedFile::fake()->create('invoice.pdf', 2, 'application/pdf');

    expect(fn () => app(MalwareScanner::class)->assertClean($file))
        ->toThrow(ValidationException::class);
});

it('accepts a clean malware scan result', function () {
    config()->set('support.attachments.scan.enabled', true);
    config()->set('support.attachments.scan.require_clean_result', true);
    config()->set('support.attachments.scan.binary', PHP_BINARY);
    config()->set('support.attachments.scan.database', '');
    config()->set('support.attachments.scan.arguments', ['-r', 'exit(0);']);

    $file = UploadedFile::fake()->create('invoice.pdf', 2, 'application/pdf');

    expect(fn () => app(MalwareScanner::class)->assertClean($file))->not->toThrow(Throwable::class);
});

it('prevents other users from viewing tickets and protected attachments', function () {
    Storage::fake('local');

    $owner = User::factory()->create();
    $viewer = User::factory()->create();

    $ticket = app(SupportTicketService::class)->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_ACCOUNT,
        'subject' => 'Akkaunt muammosi',
        'message' => 'Shaxsiy murojaat.',
        'attachments' => [UploadedFile::fake()->create('private.txt', 1, 'text/plain')],
    ]);

    $attachment = $ticket->messages()->firstOrFail()->attachments()->firstOrFail();
    $secureUrl = app(SupportTicketService::class)->presentAttachment($attachment)['url'];

    expect($secureUrl)
        ->toContain((string) $attachment->uuid)
        ->not->toContain('/support/attachments/'.$attachment->getKey());

    $this->actingAs($viewer)
        ->get('/uz/support/'.$ticket->public_id)
        ->assertForbidden();

    $this->actingAs($owner)
        ->get($secureUrl)
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $this->actingAs($owner)
        ->get((string) parse_url($secureUrl, PHP_URL_PATH))
        ->assertForbidden();

    $this->actingAs($viewer)
        ->get($secureUrl)
        ->assertNotFound();

    $this->actingAs($viewer)
        ->get('/uz/support/attachments/'.$attachment->getKey())
        ->assertNotFound();
});

it('marks image attachments as directly previewable in the support payload', function () {
    Storage::fake('local');

    $owner = User::factory()->create();

    $ticket = app(SupportTicketService::class)->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Image preview',
        'message' => 'Preview should open inside the chat thread.',
        'attachments' => [UploadedFile::fake()->image('preview.png', 640, 360)],
    ]);

    $attachment = $ticket->messages()->firstOrFail()->attachments()->firstOrFail();
    $payload = app(SupportTicketService::class)->presentAttachment($attachment);

    expect($payload['mimeType'])->toStartWith('image/')
        ->and($payload['previewUrl'])->toBe($payload['url']);
});

it('enforces the support permission matrix for ticket visibility and message deletion', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $unrelated = User::factory()->create();
    $viewOnly = User::factory()->create();
    $replyOnly = User::factory()->create();
    $assignOnly = User::factory()->create();

    $viewOnly->givePermissionTo(config('admin.permissions.support_view'));
    $replyOnly->givePermissionTo(config('admin.permissions.support_reply'));
    $assignOnly->givePermissionTo(config('admin.permissions.support_assign'));

    $ticket = app(SupportTicketService::class)->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_ACCOUNT,
        'subject' => 'Permission matrix',
        'message' => 'Only authorized support staff may access this ticket.',
        'attachments' => [],
    ]);
    $message = $ticket->messages()->firstOrFail();

    $this->actingAs($viewOnly)->get('/uz/support/'.$ticket->public_id)->assertOk();
    $this->actingAs($replyOnly)->get('/uz/support/'.$ticket->public_id)->assertOk();
    $this->actingAs($assignOnly)->get('/uz/support/'.$ticket->public_id)->assertOk();
    $this->actingAs($unrelated)->get('/uz/support/'.$ticket->public_id)->assertForbidden();

    expect($viewOnly->can('deleteMessage', [$ticket, $message]))->toBeFalse()
        ->and($replyOnly->can('deleteMessage', [$ticket, $message]))->toBeTrue()
        ->and($assignOnly->can('deleteMessage', [$ticket, $message]))->toBeFalse()
        ->and($unrelated->can('deleteMessage', [$ticket, $message]))->toBeFalse()
        ->and($viewOnly->can('delete', $ticket))->toBeFalse()
        ->and($replyOnly->can('delete', $ticket))->toBeTrue()
        ->and($assignOnly->can('delete', $ticket))->toBeFalse()
        ->and($unrelated->can('delete', $ticket))->toBeFalse();
});

it('revokes signed attachment access immediately after the source message is deleted', function () {
    Storage::fake('local');
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $admin = User::factory()->admin()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Attachment revocation',
        'message' => 'Delete bilan attachment yopilishi kerak.',
        'attachments' => [UploadedFile::fake()->create('proof.pdf', 4, 'application/pdf')],
    ]);

    $message = $ticket->messages()->firstOrFail();
    $attachment = $message->attachments()->firstOrFail();
    $secureUrl = $service->presentAttachment($attachment)['url'];

    $this->actingAs($owner)
        ->get($secureUrl)
        ->assertOk();

    $this->actingAs($admin)
        ->deleteJson('/uz/support/'.$ticket->public_id.'/messages/'.$message->getKey())
        ->assertOk()
        ->assertJsonPath('data.message.isDeleted', true);

    $this->actingAs($owner)
        ->get($secureUrl)
        ->assertNotFound();
});

it('sets support security headers and rejects unsafe support request headers', function () {
    $user = User::factory()->create();
    $permissionsPolicy = 'accelerometer=(), camera=(), geolocation=(), gyroscope=(), magnetometer=(), microphone=(), payment=(), usb=(), browsing-topics=()';

    $this->actingAs($user)
        ->get('/uz/support')
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
        ->assertHeader('Permissions-Policy', $permissionsPolicy);

    $this->actingAs($user)
        ->withHeader('User-Agent', str_repeat('A', 513))
        ->get('/uz/support')
        ->assertStatus(400);
});

it('prevents ticket owners from closing and blocks replies after staff closes', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $user = User::factory()->create();
    $admin = User::factory()->admin()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($user, [
        'category' => SupportTicket::CATEGORY_OTHER,
        'subject' => 'Yopiladigan murojaat',
        'message' => 'Boshlangich xabar.',
        'attachments' => [],
    ]);

    $this->actingAs($user)
        ->postJson('/uz/support/'.$ticket->public_id.'/close')
        ->assertForbidden();

    expect($user->can('close', $ticket))->toBeFalse();

    $this->actingAs($admin)
        ->postJson('/uz/support/'.$ticket->public_id.'/close')
        ->assertOk()
        ->assertJsonPath('data.ticket.status', SupportTicket::STATUS_CLOSED);

    $this->actingAs($user)
        ->get('/uz/support/'.$ticket->public_id)
        ->assertOk()
        ->assertSee(__('support.closed_reply_notice'));

    $this->actingAs($user)
        ->post('/uz/support/'.$ticket->public_id.'/reply', [
            'message' => 'Yopilgandan keyingi javob.',
        ])
        ->assertForbidden();

    expect($ticket->fresh()->status)->toBe(SupportTicket::STATUS_CLOSED)
        ->and($ticket->fresh()->messages()->count())->toBe(1);
});

it('lets support staff reply as staff and notifies the ticket owner', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $admin = User::factory()->admin()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_CONTENT,
        'subject' => 'Kontent savoli',
        'message' => 'Dars haqida savol.',
        'attachments' => [],
    ]);

    $reply = $service->reply($admin, $ticket, [
        'message' => 'Tekshirib javob berdik.',
        'attachments' => [],
    ], true);

    expect($reply->sender_role)->toBe(SupportMessage::ROLE_ADMIN)
        ->and($ticket->fresh()->status)->toBe(SupportTicket::STATUS_ANSWERED)
        ->and(NotificationRecipient::query()->where('user_id', $owner->getKey())->exists())->toBeTrue();
});

it('lets support staff delete user messages and exposes a visible message action trigger', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $admin = User::factory()->admin()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_CONTENT,
        'subject' => 'Admin delete test',
        'message' => 'Bu xabar admin tomonidan o‘chiriladi.',
        'attachments' => [],
    ]);

    $message = $ticket->messages()->firstOrFail();

    $this->actingAs($admin)
        ->get('/uz/support/'.$ticket->public_id)
        ->assertOk()
        ->assertSee('data-message-action-trigger', false);

    $this->actingAs($admin)
        ->deleteJson('/uz/support/'.$ticket->public_id.'/messages/'.$message->getKey())
        ->assertOk()
        ->assertJsonPath('data.message.id', $message->getKey())
        ->assertJsonPath('data.message.isDeleted', true)
        ->assertJsonPath('data.message.canDelete', false);

    expect(SupportMessage::query()->findOrFail($message->getKey())->deleted_by_id)->toBe($admin->getKey())
        ->and(SupportMessage::query()->findOrFail($message->getKey())->deleted_at)->not->toBeNull();
});

it('assigns tickets only to support staff who can reply', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $admin = User::factory()->admin()->create();
    $plainUser = User::factory()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Biriktirish testi',
        'message' => 'Ticket biriktirish tekshiruvi.',
        'attachments' => [],
    ]);

    expect(fn () => $service->assignTo($admin, $ticket, $plainUser))
        ->toThrow(ValidationException::class);

    $assignedTicket = $service->assignTo($admin, $ticket, $admin);

    expect($assignedTicket->assigned_admin_id)->toBe($admin->getKey())
        ->and(SupportTicketEvent::query()
            ->assignments()
            ->where('ticket_id', $ticket->getKey())
            ->where('actor_id', $admin->getKey())
            ->where('assigned_admin_id', $admin->getKey())
            ->exists())->toBeTrue()
        ->and($ticket->participants()
            ->where('user_id', $admin->getKey())
            ->where('role', SupportMessage::ROLE_ADMIN)
            ->exists())->toBeTrue();
});

it('suppresses active chat notifications and keeps one unread notification per support ticket', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $admin = User::factory()->admin()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Notification dedupe',
        'message' => 'Boshlangich xabar.',
        'attachments' => [],
    ]);

    $service->markPresent($owner, $ticket);
    $service->reply($admin, $ticket, [
        'message' => 'Owner chat ichida turgan paytdagi javob.',
        'attachments' => [],
    ], true);

    expect(NotificationRecipient::query()
        ->where('user_id', $owner->getKey())
        ->whereNull('read_at')
        ->count())->toBe(0);

    $ticket->participants()
        ->where('user_id', $owner->getKey())
        ->update(['last_seen_at' => now()->subMinutes(2)]);

    $service->reply($admin, $ticket, [
        'message' => 'Offline owner uchun birinchi javob.',
        'attachments' => [],
    ], true);

    $service->reply($admin, $ticket, [
        'message' => 'Offline owner uchun ikkinchi javob.',
        'attachments' => [],
    ], true);

    $recipient = NotificationRecipient::query()
        ->with('notification')
        ->where('user_id', $owner->getKey())
        ->whereNull('read_at')
        ->sole();

    expect($recipient->ticket_id)->toBe($ticket->getKey())
        ->and($recipient->group_key)->toBe('support-thread:ticket:'.$ticket->getKey())
        ->and($recipient->unread_count)->toBe(2)
        ->and($recipient->notification?->title)->toContain('2')
        ->and($recipient->notification?->message)->toContain($ticket->subject);

    $service->markNotificationsRead($owner, $ticket);

    $recipient->refresh();

    expect($recipient->read_at)->not->toBeNull()
        ->and($recipient->group_key)->toBeNull()
        ->and($recipient->unread_count)->toBe(0)
        ->and(NotificationRecipient::query()
            ->where('user_id', $owner->getKey())
            ->whereNull('read_at')
            ->count())->toBe(0);
});

it('allows attachment-only replies and stores support files privately', function () {
    Storage::fake('local');

    $owner = User::factory()->create();
    $service = app(SupportTicketService::class);
    $ticket = $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_BILLING,
        'subject' => 'Fayl ilova qilish',
        'message' => 'Boshlangich xabar.',
        'attachments' => [],
    ]);
    $file = UploadedFile::fake()->create('receipt.pdf', 8, 'application/pdf');

    $this->actingAs($owner)
        ->withHeader('Accept', 'application/json')
        ->post('/uz/support/'.$ticket->public_id.'/reply', [
            'attachments' => [$file],
        ])
        ->assertOk()
        ->assertJsonPath('data.message.attachments.0.mimeType', 'application/pdf');

    $message = SupportMessage::query()
        ->where('ticket_id', $ticket->getKey())
        ->latest('id')
        ->with('attachments.media')
        ->firstOrFail();
    $attachment = $message->attachments->first();

    expect($message->message)->toBe('')
        ->and($attachment)->not->toBeNull()
        ->and($attachment->media->disk)->toBe('local')
        ->and($attachment->media->kind)->toBe('support-attachment');

    Storage::disk('local')->assertExists($attachment->media->path);
});

it('hides staff presence from users and exposes user last seen to staff', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create([
        'is_verified' => true,
        'username' => 'ticketowner',
    ]);
    $admin = User::factory()->admin()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Presence privacy',
        'message' => 'Boshlangich xabar.',
        'attachments' => [],
    ]);

    Event::fake([SupportParticipantUpdated::class]);

    $service->markPresent($admin, $ticket, typing: true);

    Event::assertNotDispatched(SupportParticipantUpdated::class);

    $ownerCounterpart = $service->presentCounterpart(
        SupportTicket::query()->with(['participants.user.profile.avatar'])->findOrFail($ticket->getKey()),
        $owner,
    );

    expect($ownerCounterpart['presenceVisible'])->toBeFalse()
        ->and($ownerCounterpart['online'])->toBeFalse()
        ->and($ownerCounterpart['typing'])->toBeFalse()
        ->and($ownerCounterpart['lastReadMessageId'])->toBe(0)
        ->and($ownerCounterpart['lastSeenAt'])->toBeNull();

    $service->markPresent($owner, $ticket, typing: true);

    Event::assertDispatched(SupportParticipantUpdated::class);

    $staffCounterpart = $service->presentCounterpart(
        SupportTicket::query()->with(['participants.user.profile.avatar'])->findOrFail($ticket->getKey()),
        $admin,
    );

    expect($staffCounterpart['presenceVisible'])->toBeTrue()
        ->and($staffCounterpart['isVerified'])->toBeTrue()
        ->and($staffCounterpart['username'])->toBeNull()
        ->and($staffCounterpart['online'])->toBeTrue()
        ->and($staffCounterpart['typing'])->toBeTrue()
        ->and($staffCounterpart['lastSeenAt'])->not->toBeNull()
        ->and($staffCounterpart['lastSeenAtHuman'])->not->toBeNull();

    $ownerMessage = $ticket->messages()->with(['sender.profile.avatar', 'ticket'])->firstOrFail();
    $messagePayload = $service->presentMessage($ownerMessage, $admin->getKey());

    expect($messagePayload['senderIsVerified'])->toBeTrue()
        ->and($messagePayload['senderUsername'])->toBeNull();

    $chatHtml = $this->actingAs($owner)->get('/uz/support/'.$ticket->public_id)->assertOk()->getContent();

    expect($chatHtml)->toContain('message.senderIsVerified')
        ->and($chatHtml)->toContain('images/icons/verified.svg');
});

it('allows repeated support presence heartbeats without throttling normal chat usage', function () {
    $owner = User::factory()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Presence heartbeat',
        'message' => 'Boshlangich xabar.',
        'attachments' => [],
    ]);

    $this->actingAs($owner)->postJson('/uz/support/'.$ticket->public_id.'/presence')->assertOk();
    $this->actingAs($owner)->postJson('/uz/support/'.$ticket->public_id.'/presence', ['typing' => true])->assertOk();
    $this->actingAs($owner)->postJson('/uz/support/'.$ticket->public_id.'/presence', ['typing' => false])->assertOk();
});

it('lets support staff reopen and reply to a closed ticket', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $admin = User::factory()->admin()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_ACCOUNT,
        'subject' => 'Yopilgan ticket',
        'message' => 'Boshlangich xabar.',
        'attachments' => [],
    ]);

    $service->close($admin, $ticket);

    $this->actingAs($admin)
        ->postJson('/uz/support/'.$ticket->public_id.'/reopen')
        ->assertOk()
        ->assertJsonPath('data.ticket.status', SupportTicket::STATUS_IN_REVIEW);

    $this->actingAs($admin)
        ->postJson('/uz/support/'.$ticket->public_id.'/close')
        ->assertOk();

    $this->actingAs($admin)
        ->postJson('/uz/support/'.$ticket->public_id.'/reply', [
            'message' => 'Yopilgandan keyin staff javobi.',
        ])
        ->assertOk()
        ->assertJsonPath('data.message.senderRole', SupportMessage::ROLE_ADMIN)
        ->assertJsonPath('data.ticket.status', SupportTicket::STATUS_ANSWERED);

    $ticket->refresh();

    expect($ticket->status)->toBe(SupportTicket::STATUS_ANSWERED)
        ->and($ticket->closed_at)->toBeNull()
        ->and($ticket->messages()->count())->toBe(2);
});

it('does not let support staff edit a user message', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $admin = User::factory()->admin()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_ACCOUNT,
        'subject' => 'User xabari',
        'message' => 'Foydalanuvchi yozgan matn.',
        'attachments' => [],
    ]);

    $message = $ticket->messages()->firstOrFail();

    $this->actingAs($admin)
        ->patchJson('/uz/support/'.$ticket->public_id.'/messages/'.$message->getKey(), [
            'message' => 'Admin tahriri.',
        ])
        ->assertForbidden();

    expect($message->fresh()->message)->toBe('Foydalanuvchi yozgan matn.');
});

it('lets ticket owners edit and delete their own messages while the ticket is open and blocks those actions after closure', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $admin = User::factory()->admin()->create();
    $service = app(SupportTicketService::class);

    $ticket = $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Chat amallari',
        'message' => 'Birinchi xabar.',
        'attachments' => [],
    ]);

    $firstMessage = $ticket->messages()->firstOrFail();

    $replyId = $this->actingAs($owner)
        ->postJson('/uz/support/'.$ticket->public_id.'/reply', [
            'message' => 'Birinchi xabarga javob.',
            'reply_to_id' => $firstMessage->getKey(),
        ])
        ->assertOk()
        ->assertJsonPath('data.message.replyTo.id', $firstMessage->getKey())
        ->json('data.message.id');

    $this->actingAs($owner)
        ->patchJson('/uz/support/'.$ticket->public_id.'/messages/'.$replyId, [
            'message' => 'Tahrirlangan javob.',
        ])
        ->assertOk()
        ->assertJsonPath('data.message.message', 'Tahrirlangan javob.')
        ->assertJsonPath('data.message.canEdit', true)
        ->assertJsonPath('data.message.canDelete', true);

    $message = SupportMessage::query()->findOrFail($replyId);

    expect($message->reply_to_id)->toBe($firstMessage->getKey())
        ->and($message->message)->toBe('Tahrirlangan javob.')
        ->and($message->edited_at)->not->toBeNull();

    $secondReplyId = $this->actingAs($owner)
        ->postJson('/uz/support/'.$ticket->public_id.'/reply', [
            'message' => "Ochilgan ticketdagi o'chiriladigan javob.",
        ])
        ->assertOk()
        ->json('data.message.id');

    $this->actingAs($owner)
        ->deleteJson('/uz/support/'.$ticket->public_id.'/messages/'.$secondReplyId)
        ->assertOk()
        ->assertJsonPath('data.message.isDeleted', true)
        ->assertJsonPath('data.message.canDelete', false);

    expect(SupportMessage::query()->findOrFail($secondReplyId)->deleted_at)->not->toBeNull();

    $this->actingAs($admin)
        ->postJson('/uz/support/'.$ticket->public_id.'/close')
        ->assertOk();

    $this->actingAs($owner)
        ->patchJson('/uz/support/'.$ticket->public_id.'/messages/'.$replyId, [
            'message' => 'Yopilgandan keyingi tahrir.',
        ])
        ->assertForbidden();

    $this->actingAs($owner)
        ->deleteJson('/uz/support/'.$ticket->public_id.'/messages/'.$replyId)
        ->assertForbidden();

    expect($message->fresh()->message)->toBe('Tahrirlangan javob.')
        ->and($message->fresh()->deleted_at)->toBeNull();
});

it('renders a long support thread with a bounded query count and a cursor for older messages', function () {
    Storage::fake('local');
    config()->set('support.messages.page_size', 10);

    $user = User::factory()->create();
    $ticket = SupportTicket::query()->create([
        'public_id' => 'sup-window-001',
        'user_id' => $user->getKey(),
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Long thread',
        'status' => SupportTicket::STATUS_NEW,
        'locale' => 'uz',
        'last_message_at' => now(),
    ]);

    foreach (range(1, 40) as $index) {
        SupportMessage::query()->create([
            'ticket_id' => $ticket->getKey(),
            'sender_id' => $user->getKey(),
            'sender_role' => SupportMessage::ROLE_USER,
            'message' => 'Message '.$index,
            'created_at' => now()->addSeconds($index),
            'updated_at' => now()->addSeconds($index),
        ]);
    }

    $render = function () use ($user): array {
        $queries = 0;
        $listener = function () use (&$queries): void {
            $queries++;
        };
        DB::listen($listener);

        $response = $this->actingAs($user)->get('/uz/support/sup-window-001')->assertOk();

        return [$queries, $response];
    };

    [$before, $response] = $render();

    expect($response->viewData('messages'))->toHaveCount(10);
    expect($response->viewData('hasOlderMessages'))->toBeTrue();
    expect($response->viewData('messages')->last()->message)->toBe('Message 40');

    foreach (range(41, 120) as $index) {
        SupportMessage::query()->create([
            'ticket_id' => $ticket->getKey(),
            'sender_id' => $user->getKey(),
            'sender_role' => SupportMessage::ROLE_USER,
            'message' => 'Message '.$index,
            'created_at' => now()->addSeconds($index),
            'updated_at' => now()->addSeconds($index),
        ]);
    }

    // Tripling the thread must not add render work: the window is fixed and the
    // attachment relations are hydrated up front instead of per row.
    [$after] = $render();

    expect($after)->toBeLessThanOrEqual($before);
});

it('serves older support messages through the cursor endpoint and refuses foreign tickets', function () {
    Storage::fake('local');
    config()->set('support.messages.page_size', 10);

    $user = User::factory()->create();
    $outsider = User::factory()->create();
    $ticket = SupportTicket::query()->create([
        'public_id' => 'sup-window-002',
        'user_id' => $user->getKey(),
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Long thread',
        'status' => SupportTicket::STATUS_NEW,
        'locale' => 'uz',
        'last_message_at' => now(),
    ]);

    foreach (range(1, 25) as $index) {
        SupportMessage::query()->create([
            'ticket_id' => $ticket->getKey(),
            'sender_id' => $user->getKey(),
            'sender_role' => SupportMessage::ROLE_USER,
            'message' => 'Message '.$index,
            'created_at' => now()->addSeconds($index),
            'updated_at' => now()->addSeconds($index),
        ]);
    }

    $oldestRendered = $this->actingAs($user)
        ->get('/uz/support/sup-window-002')
        ->assertOk()
        ->viewData('messages')
        ->first();

    $payload = $this->actingAs($user)
        ->getJson('/uz/support/sup-window-002/messages?before='.$oldestRendered->getKey())
        ->assertOk()
        ->json('data');

    expect($payload['messages'])->toHaveCount(10)
        ->and($payload['hasOlderMessages'])->toBeTrue()
        ->and(collect($payload['messages'])->pluck('id'))
        ->each->toBeLessThan($oldestRendered->getKey());

    $this->actingAs($outsider)
        ->getJson('/uz/support/sup-window-002/messages')
        ->assertForbidden();
});

/**
 * SEC-01 (`reports/full-audit/2026-09-28-security.md`): the unassigned fan-out takes its
 * recipients from a staff-id list cached for 60 seconds. A staffer whose reply permission is
 * taken away inside that window must not receive the new ticket's subject.
 */
it('notifies no staffer whose reply permission was revoked after the staff list was cached', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $owner = User::factory()->create();
    $revoked = User::factory()->admin()->create();
    $kept = User::factory()->admin()->create();
    $service = app(SupportTicketService::class);

    expect($service->assignableUsers()->pluck('id')->all())
        ->toContain($revoked->getKey(), $kept->getKey());

    $revoked->syncRoles([]);

    $service->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Revoked staff fan-out',
        'message' => 'Staff list is still cached.',
        'attachments' => [],
    ]);

    expect(NotificationRecipient::query()->where('user_id', $revoked->getKey())->exists())->toBeFalse()
        ->and(NotificationRecipient::query()->where('user_id', $kept->getKey())->exists())->toBeTrue();
});

it('refuses a staff reply from an actor without the support reply permission instead of filing it as a user message', function () {
    $owner = User::factory()->create();
    $ticket = app(SupportTicketService::class)->createTicket($owner, [
        'category' => SupportTicket::CATEGORY_TECHNICAL,
        'subject' => 'Saqlash ishlamayapti',
        'message' => 'Yordam bering.',
    ]);
    $messages = SupportMessage::query()->where('ticket_id', $ticket->getKey())->count();
    $status = $ticket->fresh()->status;

    $actor = User::factory()->create();

    expect($actor->hasAdminPermission(config('admin.permissions.support_reply')))->toBeFalse()
        ->and(fn () => app(SupportTicketService::class)->reply($actor, $ticket, ['message' => 'Xodim javobi.'], true))
        ->toThrow(AuthorizationException::class);

    expect(SupportMessage::query()->where('ticket_id', $ticket->getKey())->count())->toBe($messages)
        ->and($ticket->fresh()->status)->toBe($status);
});

// The ticket list used to render twice — a six-column table above lg that
// scrolled sideways and clipped its own status column, and a card list below
// it — from one duplicated data block. One treatment now serves every width.
it('renders the ticket list once, with no sideways-scrolling table', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $user = User::factory()->create();
    app(SupportTicketService::class)->createTicket($user, [
        'category' => 'other',
        'subject' => 'Jeopardy',
        'message' => 'Savollarni to\'liq kiritganmizmi?',
    ]);

    $html = (string) $this->actingAs($user)
        ->get('/uz/support')
        ->assertOk()
        ->getContent();

    expect($html)->not->toContain('<table')
        ->and($html)->not->toContain('hidden lg:block overflow-x-auto')
        ->and(substr_count($html, 'x-show="scopeMatches('))->toBe(1);
});
