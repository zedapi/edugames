<?php

use App\Jobs\RunAiSupportAttempt;
use App\Models\AiSupportAttempt;
use App\Models\AiSupportRollout;
use App\Models\AiSupportRun;
use App\Models\AiSupportSession;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Auth\AdminImpersonationService;
use App\Services\Support\Ai\AiSupportAttemptRunner;
use App\Services\Support\Ai\AiSupportOrchestrator;
use App\Services\Support\SupportTicketService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AiSupport\AiSupportTestSupport as Ai;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();
    $this->staff = Ai::staff();
    $this->user = User::factory()->create();
});

it('G1-01 writes no AI row, calls nothing and notifies staff as before while the env flag is off', function (): void {
    Http::fake();
    AiSupportRollout::query()->whereKey(1)->update(['mode' => 'live', 'percentage' => 100, 'categories_live' => json_encode(['technical'])]);
    config()->set('ai_support.api.key', 'test-key');

    $ticket = Ai::createTicket($this->user);

    expect(AiSupportSession::query()->count())->toBe(0)
        ->and(AiSupportAttempt::query()->count())->toBe(0)
        ->and(Ai::staffNotifications($this->staff))->toBe(1);
    Http::assertNothingSent();

    Ai::enable('off');
    Ai::createTicket($this->user);

    expect(AiSupportSession::query()->count())->toBe(0);
    Http::assertNothingSent();
});

it('G1-19 answers a live ticket without notifying staff and leaves it waiting on the user', function (): void {
    Ai::enable();
    Ai::fakeAnswer();

    $ticket = Ai::createTicket($this->user);
    $session = AiSupportSession::query()->where('ticket_id', $ticket->getKey())->firstOrFail();
    $attempt = Ai::attempt($ticket);

    expect(Ai::staffNotifications($this->staff))->toBe(0)
        ->and(Ai::assistantMessages($ticket))->toBe(1)
        ->and($ticket->fresh()->status)->toBe(SupportTicket::STATUS_WAITING_USER)
        ->and($session->path)->toBe(AiSupportSession::PATH_LIVE)
        ->and($session->state)->toBe(AiSupportSession::STATE_AI_ACTIVE)
        ->and($session->awaiting_ai_since)->toBeNull()
        ->and($attempt->status)->toBe(AiSupportAttempt::STATUS_COMPLETED)
        ->and($attempt->answered_agent_version)->toBe($attempt->agent_version)
        ->and(AiSupportRun::query()->where('attempt_id', $attempt->getKey())->value('cost_usd_micros'))->toBeGreaterThan(0);

    $reply = SupportMessage::query()->where('ticket_id', $ticket->getKey())->where('sender_role', SupportMessage::ROLE_ASSISTANT)->firstOrFail();

    expect($reply->message)->toContain('/uz/games');
});

it('G1-22 notifies staff exactly once on a shadow ticket however the draft ends', function (array $payload, string $stop): void {
    Ai::enable('shadow');
    Http::fake(['api.anthropic.com/*' => Http::response(Ai::body(Ai::answer($payload), $stop))]);

    $ticket = Ai::createTicket($this->user);

    expect(app(SupportTicketService::class)->notifyStaffOnce($ticket, null, $this->user))->toBeFalse()
        ->and(Ai::staffNotifications($this->staff))->toBe(1)
        ->and(Ai::assistantMessages($ticket))->toBe(0)
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('path'))->toBe(AiSupportSession::PATH_SHADOW);
})->with([
    'clean draft' => [[], 'end_turn'],
    'policy human only' => [['intent' => 'refund_request'], 'end_turn'],
    'flagged claim' => [['answer' => 'The plus plan costs 12345 so\'m.', 'claims' => [['type' => 'price', 'value' => '12345', 'unit' => 'uzs', 'source_id' => 'pricing.plan.plus.price']]], 'end_turn'],
    'refusal' => [[], 'refusal'],
]);

it('G1-11 sends nothing to the provider when the text holds a secret and hands the ticket to staff', function (string $message): void {
    Ai::enable();
    Http::fake();

    $ticket = Ai::createTicket($this->user, $message);

    Http::assertNothingSent();
    expect(AiSupportAttempt::query()->count())->toBe(0)
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('path'))->toBe(AiSupportSession::PATH_HUMAN_ONLY)
        ->and(Ai::staffNotifications($this->staff))->toBe(1);
})->with([
    'card number' => 'My card 4111 1111 1111 1111 was charged twice',
    'sms code' => 'The sms kod is 4821, what do I do?',
    'api token' => 'Key sk-live_abcdefghijklmnopqrstuvwx leaked',
    'sms code inflected' => 'SMS-kodni kiritdim 123456 lekin ishlamadi',
    'code via sms' => 'SMS orqali kelgan kod ishlamayapti',
    'confirmation code uz' => 'Tasdiqlash kodi 482913 kelmadi',
    'confirmation code ru' => 'Код подтверждения не приходит',
    'card with slashes' => 'Karta 4111/1111/1111/1111 dan pul yechildi',
    'card with commas' => 'card 4111,1111,1111,1111 charged',
    'card with underscores' => 'card 4111_1111_1111_1111 charged',
    'telegram bot token' => 'bot 123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsawZ2 broke',
    'github token' => 'token ghp_abcdefghijklmnopqrstuvwxyz0123 leaked',
]);

it('G1-09 keeps an impersonating admin off the AI path on create', function (): void {
    Ai::enable();
    Http::fake();
    $this->partialMock(AdminImpersonationService::class, fn ($mock) => $mock->shouldReceive('isActive')->andReturn(true));

    $ticket = Ai::createTicket($this->user);

    Http::assertNothingSent();
    expect(AiSupportAttempt::query()->count())->toBe(0)
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('terminal_reason'))->toBe('impersonation');
});

it('G1-23 refuses an AI turn on a reply the gate rejects and never calls the provider', function (string $case): void {
    Ai::enable();
    Ai::fakeAnswer();
    $ticket = Ai::createTicket($this->user);
    Http::fake();
    $payload = ['message' => 'And how do I share it with students?'];

    match ($case) {
        'impersonation' => $this->partialMock(AdminImpersonationService::class, fn ($mock) => $mock->shouldReceive('isActive')->andReturn(true)),
        'mode lowered' => AiSupportRollout::query()->whereKey(1)->update(['mode' => 'shadow']),
        'env off' => config()->set('ai_support.enabled', false),
        'redactor' => $payload['message'] = 'My card 4111 1111 1111 1111 please check',
        'daily limit' => config()->set('ai_support.daily_user_limit', 1),
        'breaker' => DB::table('ai_support_daily_usage')->updateOrInsert(['day' => now('Asia/Tashkent')->toDateString()], ['cost_usd_micros' => 6_000_000, 'runs' => 1]),
    };

    $this->actingAs($this->user)->postJson('/uz/support/'.$ticket->public_id.'/reply', $payload)->assertOk();

    Http::assertNothingSent();
    expect(AiSupportAttempt::query()->where('ticket_id', $ticket->getKey())->count())->toBe(1)
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('state'))->toBe(AiSupportSession::STATE_HUMAN_OWNED)
        ->and(Ai::staffNotifications($this->staff))->toBe(1);

    $this->actingAs($this->user)->postJson('/uz/support/'.$ticket->public_id.'/reply', ['message' => 'Any news?'])->assertOk();
    Http::assertNothingSent();
})->with(['impersonation', 'mode lowered', 'env off', 'redactor', 'daily limit', 'breaker']);

it('G1-20 lets no stale worker write while another worker holds a fresh lease', function (): void {
    Ai::enable();
    Queue::fake();
    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);

    Http::fake(function () use ($attempt) {
        DB::table('ai_support_attempts')->where('id', $attempt->getKey())->update([
            'lease_token' => '00000000-0000-4000-8000-000000000000',
            'lease_expires_at' => now()->addMinute(),
        ]);

        return Http::response(Ai::body(Ai::answer()));
    });

    Ai::run($attempt);

    expect(Ai::assistantMessages($ticket))->toBe(0)
        ->and($attempt->fresh()->status)->toBe(AiSupportAttempt::STATUS_RUNNING)
        ->and($attempt->fresh()->lease_token)->toBe('00000000-0000-4000-8000-000000000000')
        ->and(Ai::staffNotifications($this->staff))->toBe(0);
});

it('G1-02 lets a redelivered job write nothing once the attempt is finished', function (): void {
    Ai::enable();
    Ai::fakeAnswer();
    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);

    Ai::run($attempt);
    (new RunAiSupportAttempt((int) $attempt->getKey()))->handle(app(AiSupportAttemptRunner::class));

    expect(Ai::assistantMessages($ticket))->toBe(1)
        ->and(AiSupportRun::query()->count())->toBe(1);
});

it('G1-20 fences a stale worker whose lease another worker took over', function (): void {
    Ai::enable();
    Queue::fake();
    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);
    $calls = 0;

    Http::fake(function () use (&$calls, $attempt) {
        $calls++;

        if ($calls === 1) {
            DB::table('ai_support_attempts')->where('id', $attempt->getKey())->update(['lease_expires_at' => now()->subSecond()]);
            Ai::run($attempt->fresh());
        }

        return Http::response(Ai::body(Ai::answer()));
    });

    Ai::run($attempt);

    expect(Ai::assistantMessages($ticket))->toBe(1)
        ->and($calls)->toBe(2)
        ->and($attempt->fresh()->status)->toBe(AiSupportAttempt::STATUS_COMPLETED)
        ->and($attempt->fresh()->attempt_no)->toBe(2);
});

it('G1-03 supersedes an answer when the user wrote again during the call', function (): void {
    Ai::enable();
    Queue::fake();
    $ticket = Ai::createTicket($this->user);
    $first = Ai::attempt($ticket);
    $user = $this->user;

    Http::fake(function () use ($ticket, $user) {
        app(SupportTicketService::class)->reply($user, $ticket, ['message' => 'Also: how do I print it?'], false, App\Services\Support\Ai\AiReplyContext::eligible());

        return Http::response(Ai::body(Ai::answer()));
    });

    Ai::run($first);

    expect(Ai::assistantMessages($ticket))->toBe(0)
        ->and($first->fresh()->status)->toBe(AiSupportAttempt::STATUS_SUPERSEDED)
        ->and($first->fresh()->superseded_reason)->toBe('new_user_message')
        ->and(AiSupportAttempt::query()->where('ticket_id', $ticket->getKey())->count())->toBe(2)
        ->and(Ai::staffNotifications($this->staff))->toBe(0);
});

it('G1-28 makes no provider call for a message that is no longer the latest when the job starts', function (): void {
    Ai::enable();
    Queue::fake();
    Ai::fakeAnswer();
    $ticket = Ai::createTicket($this->user);
    $first = Ai::attempt($ticket);

    app(SupportTicketService::class)->reply($this->user, $ticket, ['message' => 'Second question'], false, App\Services\Support\Ai\AiReplyContext::eligible());

    Ai::run($first);

    Http::assertSentCount(0);
    expect($first->fresh()->superseded_reason)->toBe('new_user_message');

    Ai::run(Ai::attempt($ticket));

    expect(Ai::assistantMessages($ticket))->toBe(1);
});

it('G1-04 stops the AI for good when staff reply or take the ticket during the call', function (string $how): void {
    Ai::enable();
    Queue::fake();
    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);
    $staff = $this->staff;

    Http::fake(function () use ($how, $ticket, $staff) {
        $how === 'reply'
            ? app(SupportTicketService::class)->reply($staff, $ticket, ['message' => 'Hello, I will help.'], true)
            : app(SupportTicketService::class)->assignTo(tap(User::factory()->create(), fn (User $u) => $u->givePermissionTo(config('admin.permissions.support_assign'))), $ticket, $staff);

        return Http::response(Ai::body(Ai::answer()));
    });

    Ai::run($attempt);

    expect(Ai::assistantMessages($ticket))->toBe(0)
        ->and($attempt->fresh()->superseded_reason)->toBe('staff_activity')
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('state'))->toBe(AiSupportSession::STATE_HUMAN_OWNED);
})->with(['reply', 'assign']);

it('G1-05 writes nothing on a ticket closed or deleted during the call', function (string $how): void {
    Ai::enable();
    Queue::fake();
    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);
    $user = $this->user;

    Http::fake(function () use ($how, $ticket, $user) {
        match ($how) {
            'close' => app(SupportTicketService::class)->close($user, $ticket),
            'delete' => SupportTicket::query()->whereKey($ticket->getKey())->first()->delete(),
            'status outside the service' => SupportTicket::query()->whereKey($ticket->getKey())->first()->forceFill(['status' => SupportTicket::STATUS_CLOSED])->save(),
        };

        return Http::response(Ai::body(Ai::answer()));
    });

    Ai::run($attempt);

    expect(Ai::assistantMessages($ticket))->toBe(0)
        ->and($attempt->fresh()->status)->toBe(AiSupportAttempt::STATUS_SUPERSEDED);
})->with(['close', 'delete', 'status outside the service']);

it('G1-21 hands a live ticket to staff once when the user edits or deletes the message during the call', function (string $how): void {
    Ai::enable();
    Queue::fake();
    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);
    $message = SupportMessage::query()->findOrFail($attempt->message_id);
    $user = $this->user;

    Http::fake(function () use ($how, $ticket, $message, $user) {
        $how === 'edit'
            ? app(SupportTicketService::class)->updateMessage($user, $ticket, $message, 'Actually, how do I delete a set?')
            : app(SupportTicketService::class)->deleteMessage($user, $ticket, $message);

        return Http::response(Ai::body(Ai::answer()));
    });

    Ai::run($attempt);

    expect(Ai::assistantMessages($ticket))->toBe(0)
        ->and(Ai::staffNotifications($this->staff))->toBe(1)
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('terminal_reason'))->toBe('message_changed');
})->with(['edit', 'delete']);

it('G1-07 stops an in-flight answer when the rollout is lowered and hands the ticket over once', function (string $change): void {
    Ai::enable();
    Queue::fake();
    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);

    Http::fake(function () use ($change) {
        match ($change) {
            'mode' => AiSupportRollout::query()->whereKey(1)->update(['mode' => 'off']),
            'epoch' => AiSupportRollout::query()->whereKey(1)->update(['rollout_epoch' => DB::raw('rollout_epoch + 1')]),
            'env' => config()->set('ai_support.enabled', false),
        };

        return Http::response(Ai::body(Ai::answer()));
    });

    Ai::run($attempt);

    expect(Ai::assistantMessages($ticket))->toBe(0)
        ->and(Ai::staffNotifications($this->staff))->toBe(1)
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('state'))->toBe(AiSupportSession::STATE_HUMAN_OWNED);
})->with(['mode', 'epoch', 'env']);

it('G1-12 hands every failure class to staff exactly once and shows the user no answer', function (Closure $response, string $code): void {
    Ai::enable();
    Queue::fake();
    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);
    Http::fake(['api.anthropic.com/*' => $response]);

    Ai::run($attempt);

    expect(Ai::assistantMessages($ticket))->toBe(0)
        ->and(Ai::staffNotifications($this->staff))->toBe(1)
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('state'))->toBe(AiSupportSession::STATE_HUMAN_OWNED)
        ->and(SupportMessage::query()->where('ticket_id', $ticket->getKey())->where('sender_role', SupportMessage::ROLE_SYSTEM)->count())->toBe(1);

    $fresh = $attempt->fresh();
    expect($fresh->error_code ?? $fresh->superseded_reason)->toBe($code);
})->with([
    'timeout' => [fn () => fn () => throw new Illuminate\Http\Client\ConnectionException('timeout'), 'provider_timeout'],
    '5xx' => [fn () => Http::response([], 500), 'provider_5xx'],
    '429' => [fn () => Http::response([], 429), 'provider_429'],
    'overloaded' => [fn () => Http::response([], 529), 'provider_overloaded'],
    '4xx' => [fn () => Http::response([], 400), 'provider_4xx'],
    'refusal' => [fn () => Http::response(Ai::body(Ai::answer(), 'refusal')), 'refusal'],
    'max tokens' => [fn () => Http::response(Ai::body(Ai::answer(), 'max_tokens')), 'max_tokens'],
    'malformed' => [fn () => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => 'not json']]]), 'malformed_output'],
    'schema' => [fn () => Http::response(Ai::body(['action' => 'answer'])), 'schema_violation'],
    'unknown block' => [fn () => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'image', 'source' => []]]]), 'unknown_block'],
    'claim mismatch' => [fn () => Http::response(Ai::body(Ai::answer(['answer' => 'It costs 777 so\'m.', 'claims' => [['type' => 'price', 'value' => '777', 'unit' => 'uzs', 'source_id' => 'pricing.plan.plus.price']]]))), 'claim_mismatch'],
    'leak' => [fn () => Http::response(Ai::body(Ai::answer(['answer' => 'See https://evil.example for details.']))), 'leak_detected'],
    'link' => [fn () => Http::response(Ai::body(Ai::answer(['links' => ['admin_panel']]))), 'link_violation'],
    'policy' => [fn () => Http::response(Ai::body(Ai::answer(['intent' => 'payment_dispute']))), 'policy_human_only'],
    'escalate' => [fn () => Http::response(Ai::body(Ai::answer(['action' => 'escalate', 'escalation_reason' => 'user_requested']))), 'model_escalated'],
    'tool rounds' => [fn () => Http::response(['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'toolu_x', 'name' => 'get_my_plan', 'input' => []]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]), 'max_tool_rounds'],
]);

it('G1-12 hands over at job time when the key is gone or the budget ran out, without calling the provider', function (string $case, string $code): void {
    Ai::enable();
    Queue::fake();
    Http::fake();
    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);

    $case === 'key'
        ? config()->set('ai_support.api.key', '')
        : DB::table('ai_support_daily_usage')->updateOrInsert(['day' => now('Asia/Tashkent')->toDateString()], ['cost_usd_micros' => 9_000_000, 'runs' => 1]);

    Ai::run($attempt);

    Http::assertNothingSent();
    expect($attempt->fresh()->error_code)->toBe($code)
        ->and(Ai::staffNotifications($this->staff))->toBe(1);
})->with([['key', 'config_invalid'], ['budget', 'circuit_breaker']]);

it('sends only the redacted ticket text, never profile fields, contact details or staff notes', function (): void {
    Ai::enable();
    Ai::fakeAnswer();
    $user = User::factory()->create(['name' => 'Zarina Unique-Name', 'email' => 'zarina.unique@example.test']);

    $ticket = Ai::createTicket($user, 'How do I create a set? Write me at ali.parent@example.test or call +998 90 123 45 67');

    Http::assertSent(function (Illuminate\Http\Client\Request $request) use ($ticket): bool {
        $body = $request->body();

        return str_contains($body, '[email]')
            && str_contains($body, '[phone]')
            && ! str_contains($body, 'ali.parent@example.test')
            && ! str_contains($body, '123 45 67')
            && ! str_contains($body, 'Zarina Unique-Name')
            && ! str_contains($body, 'zarina.unique@example.test')
            && ! str_contains($body, (string) $ticket->number)
            && ! str_contains($body, '"user_id"');
    });
});

it('SR-01 hands a live ticket to staff when its owner deleted the account, and the sweeper keeps going', function (): void {
    Ai::enable();
    Queue::fake();
    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);
    $this->user->delete();
    Http::fake(['api.anthropic.com/*' => Http::response([], 400)]);

    Ai::run($attempt);

    expect(Ai::staffNotifications($this->staff))->toBe(1)
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('state'))->toBe(AiSupportSession::STATE_HUMAN_OWNED);

    $second = Ai::createTicket(User::factory()->create());
    $third = Ai::createTicket(User::factory()->create());
    SupportTicket::query()->whereKey($second->getKey())->first()->user()->first()->delete();
    $this->travel(301)->seconds();

    $this->artisan('ai-support:sweep')->assertSuccessful();

    expect(AiSupportSession::query()->whereIn('ticket_id', [$second->getKey(), $third->getKey()])->pluck('state')->unique()->all())
        ->toBe([AiSupportSession::STATE_HUMAN_OWNED]);
});

it('G1-13 rolls back a failed final write and leaves one handoff, never a half answer', function (): void {
    Ai::enable();
    Queue::fake();
    Ai::fakeAnswer();
    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);

    SupportMessage::creating(function (SupportMessage $message): void {
        if ($message->sender_role === SupportMessage::ROLE_ASSISTANT) {
            throw new RuntimeException('disk full');
        }
    });

    Ai::run($attempt);

    expect(Ai::assistantMessages($ticket))->toBe(0)
        ->and($attempt->fresh()->status)->toBe(AiSupportAttempt::STATUS_FAILED)
        ->and(Ai::staffNotifications($this->staff))->toBe(1);
});

it('G1-18 sweeps a stuck attempt and an orphaned session to staff once', function (): void {
    Ai::enable();
    Queue::fake();
    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);
    $this->travel(301)->seconds();

    $this->artisan('ai-support:sweep')->assertSuccessful();
    $this->artisan('ai-support:sweep')->assertSuccessful();

    expect($attempt->fresh()->error_code)->toBe('timeout_sweeper')
        ->and(Ai::staffNotifications($this->staff))->toBe(1);

    $orphan = Ai::createTicket(User::factory()->create());
    AiSupportAttempt::query()->where('ticket_id', $orphan->getKey())->delete();
    $this->travel(301)->seconds();

    $this->artisan('ai-support:sweep')->assertSuccessful();

    expect(AiSupportSession::query()->where('ticket_id', $orphan->getKey())->value('terminal_reason'))->toBe('orphan_session')
        ->and(Ai::staffNotifications($this->staff))->toBe(2);
});

it('G1-26 hands a dead-lettered attempt to staff from the failed hook', function (): void {
    Ai::enable();
    Queue::fake();
    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);

    (new RunAiSupportAttempt((int) $attempt->getKey()))->failed(new RuntimeException('killed'));
    (new RunAiSupportAttempt((int) $attempt->getKey()))->failed(new RuntimeException('killed again'));

    expect($attempt->fresh()->error_code)->toBe('job_failed')
        ->and(Ai::staffNotifications($this->staff))->toBe(1);
});

it('G1-29 treats a new day without a usage row as unspent and an unreadable counter as open', function (): void {
    Ai::enable();
    Ai::fakeAnswer();

    $ticket = Ai::createTicket($this->user);
    expect(Ai::assistantMessages($ticket))->toBe(1);

    config()->set('ai_support.daily_budget_usd', '');
    Http::fake();
    $second = Ai::createTicket(User::factory()->create());

    Http::assertNothingSent();
    expect(AiSupportSession::query()->where('ticket_id', $second->getKey())->value('terminal_reason'))->toBe('circuit_breaker');
});

it('G1-25 uses the fallback model only when enabled and evaluated, and records the version that answered', function (): void {
    Ai::enable();
    Queue::fake();
    $prompt = app(App\Services\Support\Ai\AiSupportPrompt::class);
    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);
    $models = [];

    Http::fake(function (ClientRequest $request) use (&$models) {
        $models[] = $request['model'];

        return count($models) === 1 ? Http::response([], 529) : Http::response(Ai::body(Ai::answer()));
    });

    AiSupportRollout::query()->whereKey(1)->update(['fallback_enabled' => true]);
    App\Models\AiSupportEvalRun::query()->create([
        'agent_version' => $prompt->agentVersion('claude-haiku-4-5'),
        'model' => 'claude-haiku-4-5',
        'manifest_hash' => str_repeat('a', 64),
        'cases_total' => 80,
        'passed' => true,
        'created_at' => now(),
    ]);

    Ai::run($attempt);

    expect($models)->toBe(['claude-sonnet-5-5', 'claude-haiku-4-5'])
        ->and($attempt->fresh()->answered_agent_version)->toBe($prompt->agentVersion('claude-haiku-4-5'))
        ->and($attempt->fresh()->agent_version)->toBe($prompt->agentVersion('claude-sonnet-5-5'))
        ->and(AiSupportRun::query()->where('attempt_id', $attempt->getKey())->pluck('agent_version')->all())
        ->toBe([$prompt->agentVersion('claude-sonnet-5-5'), $prompt->agentVersion('claude-haiku-4-5')]);

    $other = Ai::createTicket(User::factory()->create());
    AiSupportRollout::query()->whereKey(1)->update(['fallback_enabled' => false]);
    $models = [];
    Ai::run(Ai::attempt($other));

    expect($models)->toBe(['claude-sonnet-5-5', 'claude-sonnet-5-5']);
});

it('G1-08 never creates a second attempt for the same message, whatever the agent version', function (): void {
    Ai::enable();
    Queue::fake();
    $ticket = Ai::createTicket($this->user);
    $message = SupportMessage::query()->findOrFail(Ai::attempt($ticket)->message_id);

    config()->set('ai_support.max_tokens', 999);

    expect(app(AiSupportOrchestrator::class)->queueAttempt($ticket, $message, AiSupportAttempt::PURPOSE_LIVE, 0))->toBeNull()
        ->and(AiSupportAttempt::query()->where('message_id', $message->getKey())->count())->toBe(1);
});

it('G1-14 answers the first question after a price change with the new knowledge version', function (): void {
    Ai::enable();
    Ai::fakeAnswer();
    $first = Ai::createTicket($this->user);
    $before = Ai::attempt($first)->knowledge_version;

    App\Models\Plan::query()->where('code', 'plus')->update(['price_minor' => 7_900_000]);

    $second = Ai::createTicket(User::factory()->create());
    $after = Ai::attempt($second)->knowledge_version;
    $view = app(App\Services\Support\Ai\AiSupportKnowledge::class)->current('uz');

    expect($after)->not->toBe($before)
        ->and($after)->toBe($view->version)
        ->and($view->text)->toContain('79 000');
});

it('G1-06 keeps every user turn of a live conversation in one session up to the turn limit', function (): void {
    Ai::enable();
    Ai::fakeAnswer();
    config()->set('ai_support.max_turns', 2);
    $ticket = Ai::createTicket($this->user);

    $this->actingAs($this->user)->postJson('/uz/support/'.$ticket->public_id.'/reply', ['message' => 'And how do I share it?'])->assertOk();

    expect(Ai::assistantMessages($ticket))->toBe(2)
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('turns'))->toBe(2)
        ->and(Ai::staffNotifications($this->staff))->toBe(0);

    $this->actingAs($this->user)->postJson('/uz/support/'.$ticket->public_id.'/reply', ['message' => 'One more question please'])->assertOk();

    expect(Ai::assistantMessages($ticket))->toBe(2)
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('terminal_reason'))->toBe('max_turns')
        ->and(Ai::staffNotifications($this->staff))->toBe(1);
});

it('G1-12 stops a tool loop after two rounds, three provider calls in all', function (): void {
    Ai::enable();
    Queue::fake();
    $ticket = Ai::createTicket($this->user);
    Http::fake(['api.anthropic.com/*' => Http::response(['stop_reason' => 'tool_use', 'content' => [['type' => 'tool_use', 'id' => 'toolu_x', 'name' => 'get_my_plan', 'input' => []]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]])]);

    Ai::run(Ai::attempt($ticket));

    Http::assertSentCount(3);
    expect(Ai::attempt($ticket)->error_code)->toBe('max_tool_rounds');
});

function aiCreateInProduction(User $user): SupportTicket
{
    $data = ['category' => 'technical', 'subject' => 'Game sets', 'message' => 'How do I create a game set for my class?'];
    $request = Illuminate\Http\Request::create('/uz/support/new', 'POST');
    $request->setLaravelSession(app('session.store'));
    $options = app(App\Services\Support\Ai\AiSupportGate::class)->forCreate($request, $user, $data);

    return app(SupportTicketService::class)->createTicket($user, $data, options: $options);
}

it('O-191 answers the allowlisted owner and keeps every other user off the provider in production', function (): void {
    Ai::enable();
    Ai::fakeAnswer();
    config()->set('ai_support.qa_user_ids', [(int) $this->user->getKey()]);
    app()->detectEnvironment(fn (): string => 'production');

    $otherTicket = aiCreateInProduction(User::factory()->create());

    Http::assertSentCount(0);
    expect(AiSupportSession::query()->where('ticket_id', $otherTicket->getKey())->exists())->toBeFalse()
        ->and(Ai::staffNotifications($this->staff))->toBe(1);

    $ownTicket = aiCreateInProduction($this->user);

    Http::assertSentCount(1);
    expect(Ai::assistantMessages($ownTicket))->toBe(1);
});

it('O-191 drops an allowlist attempt at job time once the user leaves the allowlist', function (): void {
    Ai::enable();
    Queue::fake();
    config()->set('ai_support.qa_user_ids', [(int) $this->user->getKey()]);
    app()->detectEnvironment(fn (): string => 'production');
    $ticket = aiCreateInProduction($this->user);
    Http::fake();

    config()->set('ai_support.qa_user_ids', [999999]);
    Ai::run(Ai::attempt($ticket));

    Http::assertNothingSent();
    expect(Ai::attempt($ticket)->superseded_reason)->toBe('mode_off');
});

it('O-191 refuses an AI turn on a reply once the user leaves the allowlist', function (): void {
    Ai::enable();
    Ai::fakeAnswer();
    config()->set('ai_support.qa_user_ids', [(int) $this->user->getKey()]);
    app()->detectEnvironment(fn (): string => 'production');
    $ticket = aiCreateInProduction($this->user);
    Http::assertSentCount(1);

    config()->set('ai_support.qa_user_ids', [999999]);
    $request = Illuminate\Http\Request::create('/uz/support/x/reply', 'POST');
    $request->setLaravelSession(app('session.store'));
    $data = ['message' => 'One more question'];
    $context = app(App\Services\Support\Ai\AiSupportGate::class)->replyContext($request, $this->user, $ticket, $data);
    app(SupportTicketService::class)->reply($this->user, $ticket, $data, false, $context);

    Http::assertSentCount(1);
    expect($context->eligible)->toBeFalse()
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('state'))->toBe(AiSupportSession::STATE_HUMAN_OWNED);
});
