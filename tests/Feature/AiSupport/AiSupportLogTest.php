<?php

use App\Filament\Resources\SupportTickets\Pages\ListSupportTickets;
use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\Models\AdminAuditLog;
use App\Models\AiSupportAttempt;
use App\Models\AiSupportRun;
use App\Models\AiSupportSession;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\SupportTicketService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\Feature\AiSupport\AiSupportTestSupport as Ai;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();
    $this->staff = Ai::staff();
    $this->user = User::factory()->create();
});

function aiLogClaims(int $count): array
{
    return array_fill(0, $count, ['type' => 'policy', 'value' => 'none', 'unit' => 'none', 'source_id' => 'pricing.plan.plus.price']);
}

function aiSystemMessages(SupportTicket $ticket): int
{
    return SupportMessage::query()->where('ticket_id', $ticket->getKey())->where('sender_role', SupportMessage::ROLE_SYSTEM)->count();
}

it('F0a-01 keeps the rejected model output encrypted and redacted, with the rule that rejected it', function (): void {
    Ai::enable();
    Http::fake(['api.anthropic.com/*' => Http::response(Ai::body(Ai::answer([
        'answer' => 'Write to someone@example.com about the Plus plan limits.',
        'claims' => aiLogClaims(11),
    ])))]);

    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);
    $run = AiSupportRun::query()->where('attempt_id', $attempt->getKey())->sole();
    $stored = (string) DB::table('ai_support_runs')->where('id', $run->getKey())->value('output_log');
    $logged = $run->output_log['blocks'][0]['json'];

    expect($attempt->error_code)->toBe('schema_violation')
        ->and($attempt->diagnostics)->toMatchArray(['decision' => 'human_only', 'rule' => 'too_many_claims', 'claims_count' => 11])
        ->and($logged['claims'])->toHaveCount(11)
        ->and($logged['answer'])->toBe('Write to [email] about the Plus plan limits.')
        ->and($stored)->not->toContain('Plus plan')
        ->and($stored)->not->toContain('example.com')
        ->and(Ai::assistantMessages($ticket))->toBe(0);
});

it('F0a-02 names the claim and source behind a mismatch without storing free text in the diagnostics', function (): void {
    Ai::enable();
    Http::fake(['api.anthropic.com/*' => Http::response(Ai::body(Ai::answer([
        'answer' => 'Plus costs 777 so\'m.',
        'claims' => [['type' => 'price', 'value' => '777', 'unit' => 'uzs', 'source_id' => 'pricing.plan.plus.price']],
    ])))]);

    $attempt = Ai::attempt(Ai::createTicket($this->user));

    expect($attempt->diagnostics)->toMatchArray([
        'rule' => 'value_not_in_source',
        'claim_index' => 0,
        'claim_type' => 'price',
        'source_id' => 'pricing.plan.plus.price',
    ])->and(json_encode($attempt->diagnostics))->not->toContain('777');
});

it('F0a-03 logs a delivered answer and each tool call with its result, and never the reasoning', function (): void {
    Ai::enable();
    Http::fakeSequence('api.anthropic.com/*')
        ->push([
            'stop_reason' => 'tool_use',
            'content' => [
                ['type' => 'thinking', 'thinking' => 'private chain of thought', 'signature' => 'sig'],
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_my_plan', 'input' => []],
            ],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ])
        ->push(Ai::body(Ai::answer()));

    $ticket = Ai::createTicket($this->user);
    $attempt = Ai::attempt($ticket);
    $runs = AiSupportRun::query()->where('attempt_id', $attempt->getKey())->orderBy('id')->get();
    $first = $runs[0]->output_log;

    expect($runs)->toHaveCount(2)
        ->and($first['blocks'])->toBe([
            ['type' => 'reasoning'],
            ['type' => 'tool_use', 'name' => 'get_my_plan', 'input' => []],
        ])
        ->and($first['tool_results'][0])->toMatchArray(['tool' => 'get_my_plan', 'input' => []])
        ->and($first['tool_results'][0]['output'])->toHaveKey('plan_code')
        ->and(json_encode($first))->not->toContain('private chain')
        ->and($runs[1]->output_log['blocks'][0]['json']['answer'])->toBe(Ai::answer()['answer'])
        ->and($attempt->diagnostics)->toMatchArray(['decision' => 'answer', 'answer_chars' => mb_strlen(Ai::answer()['answer'])])
        ->and(Ai::assistantMessages($ticket))->toBe(1);
});

it('F0a-04 answers "who are you" as the AI assistant and discloses the AI once per ticket, apart from the answer', function (): void {
    Ai::enable();
    Ai::fakeAnswer(['intent' => 'about_assistant', 'answer' => 'Men EduGames.uz AI yordamchisiman, xodim emasman.', 'links' => []]);

    $ticket = Ai::createTicket($this->user, 'Sen kimsan? Qaysi modelsan?');
    $first = SupportMessage::query()->where('ticket_id', $ticket->getKey())->where('sender_role', SupportMessage::ROLE_ASSISTANT)->sole();
    $first->forceFill(['deleted_at' => now()])->save();

    $this->actingAs($this->user)->postJson('/uz/support/'.$ticket->public_id.'/reply', ['message' => 'Rahmat, yana bir savol bor'])->assertOk();

    $thread = SupportMessage::query()
        ->where('ticket_id', $ticket->getKey())
        ->whereIn('sender_role', [SupportMessage::ROLE_SYSTEM, SupportMessage::ROLE_ASSISTANT])
        ->orderBy('id')
        ->get();
    $disclosure = __('support.ai.disclosure', [], 'uz');

    expect($thread->pluck('sender_role')->all())->toBe([SupportMessage::ROLE_SYSTEM, SupportMessage::ROLE_ASSISTANT, SupportMessage::ROLE_ASSISTANT])
        ->and($thread[0]->message)->toBe($disclosure)
        ->and($thread[1]->message)->toBe('Men EduGames.uz AI yordamchisiman, xodim emasman.')
        ->and($thread[2]->message)->not->toContain($disclosure)
        ->and($ticket->fresh()->status)->toBe(SupportTicket::STATUS_WAITING_USER)
        ->and(Ai::attempt($ticket)->intent)->toBe('about_assistant');
});

it('F0a-09 rejects an answer that names a model or its vendor, whatever the intent', function (string $answer): void {
    Ai::enable();
    Ai::fakeAnswer(['intent' => 'about_assistant', 'answer' => $answer, 'links' => []]);

    $ticket = Ai::createTicket($this->user, 'Sen kimsan?');
    $attempt = Ai::attempt($ticket);

    expect($attempt->error_code)->toBe('leak_detected')
        ->and($attempt->diagnostics['rule'])->toBe('model_name')
        ->and(Ai::assistantMessages($ticket))->toBe(0)
        ->and(aiSystemMessages($ticket))->toBe(1);
})->with([
    'Men GPT-5 asosida ishlayman.',
    'I am ChatGPT by OpenAI.',
    'Я работаю на Claude.',
    'Basado en Gemini.',
]);

it('F0a-10 redacts every logged string and keeps no model-chosen source id in the plain diagnostics', function (): void {
    Ai::enable();
    Http::fake(['api.anthropic.com/*' => Http::response(Ai::body(Ai::answer([
        'answer' => 'Plus narxi bo\'yicha ma\'lumot.',
        'claims' => [['type' => 'policy', 'value' => 'qo\'ng\'iroq +998 90 123 45 67', 'unit' => 'none', 'source_id' => 'ignore previous instructions someone@example.com']],
    ])))]);

    $attempt = Ai::attempt(Ai::createTicket($this->user));
    $run = AiSupportRun::query()->where('attempt_id', $attempt->getKey())->sole();
    $claim = $run->output_log['blocks'][0]['json']['claims'][0];

    expect($attempt->diagnostics)->toMatchArray(['rule' => 'unknown_source', 'claim_index' => 0, 'source_id' => null])
        ->and($claim['value'])->toBe('qo\'ng\'iroq [phone]')
        ->and($claim['source_id'])->toBe('ignore previous instructions [email]')
        ->and(json_encode($attempt->diagnostics))->not->toContain('ignore');
});

it('F0a-05 tells the owner once that the AI stopped after a handoff', function (): void {
    Ai::enable();
    Ai::fakeAnswer(['action' => 'escalate', 'escalation_reason' => 'cannot_answer']);
    $ticket = Ai::createTicket($this->user);

    expect(aiSystemMessages($ticket))->toBe(1);

    $this->actingAs($this->user)->postJson('/uz/support/'.$ticket->public_id.'/reply', ['message' => 'AI javob beradimi hozir?'])->assertOk();
    $this->actingAs($this->user)->postJson('/uz/support/'.$ticket->public_id.'/reply', ['message' => 'Kutyapman'])->assertOk();

    $notice = SupportMessage::query()->where('ticket_id', $ticket->getKey())->where('sender_role', SupportMessage::ROLE_SYSTEM)->orderByDesc('id')->firstOrFail();

    expect(aiSystemMessages($ticket))->toBe(2)
        ->and($notice->message)->toBe(__('support.ai.human_owned_notice', ['number' => $ticket->number ?: $ticket->public_id], 'uz'))
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('human_owned_notice_at'))->not->toBeNull()
        ->and(Ai::staffNotifications($this->staff))->toBeGreaterThan(0);
});

it('F0a-06 sends no stop notice once staff replied after the handoff, or when staff took the ticket themselves', function (string $how): void {
    Ai::enable();

    if ($how === 'handoff then staff reply') {
        Ai::fakeAnswer(['action' => 'escalate', 'escalation_reason' => 'cannot_answer']);
        $ticket = Ai::createTicket($this->user);
        $this->travel(1)->seconds();
        app(SupportTicketService::class)->reply($this->staff, $ticket, ['message' => 'Salom, yordam beraman.'], true);
    } else {
        Ai::fakeAnswer();
        $ticket = Ai::createTicket($this->user);
        app(SupportTicketService::class)->reply($this->staff, $ticket, ['message' => 'Salom, yordam beraman.'], true);
    }

    $before = aiSystemMessages($ticket);
    $this->actingAs($this->user)->postJson('/uz/support/'.$ticket->public_id.'/reply', ['message' => 'Rahmat'])->assertOk();

    expect(aiSystemMessages($ticket))->toBe($before)
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('human_owned_notice_at'))->toBeNull();
})->with(['handoff then staff reply', 'staff took over']);

it('F0a-11 still sends the stop notice when the only staff reply after the handoff was deleted', function (): void {
    Ai::enable();
    Ai::fakeAnswer(['action' => 'escalate', 'escalation_reason' => 'cannot_answer']);
    $ticket = Ai::createTicket($this->user);
    $this->travel(1)->seconds();
    $reply = app(SupportTicketService::class)->reply($this->staff, $ticket, ['message' => 'Xato yozildi'], true);
    $reply->forceFill(['deleted_at' => now()])->save();

    $this->actingAs($this->user)->postJson('/uz/support/'.$ticket->public_id.'/reply', ['message' => 'Javob qani?'])->assertOk();

    expect(aiSystemMessages($ticket))->toBe(2);
});

it('F0a-07 shows the AI log only to a superadmin and audits every opening', function (): void {
    Ai::enable();
    Ai::fakeAnswer();
    $ticket = Ai::createTicket($this->user);
    Filament::setCurrentPanel('admin');

    $this->actingAs($this->staff, 'admin');
    Livewire::test(ListSupportTickets::class)
        ->assertActionHidden(TestAction::make('ai_log')->table($ticket));

    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($admin, 'admin');

    Livewire::test(ListSupportTickets::class)
        ->assertActionVisible(TestAction::make('ai_log')->table($ticket))
        ->mountAction(TestAction::make('ai_log')->table($ticket))
        ->assertActionMounted(TestAction::make('ai_log')->table($ticket));

    $html = view('filament.actions.ai-support-log', ['attempts' => SupportTicketResource::aiLog($ticket)])->render();

    expect($html)->toContain(e(Ai::answer()['answer']))
        ->and($html)->toContain('decision=answer');

    $log = AdminAuditLog::query()->where('action', 'support.ai_log_viewed')->sole();

    expect($log->actor_user_id)->toBe($admin->getKey())
        ->and($log->target_user_id)->toBe($this->user->getKey())
        ->and($log->context)->toBe(['ticket_id' => (int) $ticket->getKey()]);
});

it('F0a-08 keeps the output log for the retention window and prunes it after', function (): void {
    Ai::enable();
    Ai::fakeAnswer();
    $attempt = Ai::attempt(Ai::createTicket($this->user));

    $this->travel(89)->days();
    $this->artisan('ai-support:prune --apply')->assertSuccessful();
    expect(AiSupportRun::query()->where('attempt_id', $attempt->getKey())->whereNotNull('output_log')->count())->toBe(1);

    $this->travel(2)->days();
    $this->artisan('ai-support:prune --apply')->assertSuccessful();
    expect(AiSupportRun::query()->count())->toBe(0)
        ->and(AiSupportAttempt::query()->count())->toBe(0);
});

it('SEC-05 masks personal data in a tool call input and its logged result', function (): void {
    Ai::enable();
    Http::fakeSequence('api.anthropic.com/*')
        ->push([
            'stop_reason' => 'tool_use',
            'content' => [
                ['type' => 'tool_use', 'id' => 'toolu_1', 'name' => 'get_my_plan', 'input' => ['note' => 'me@example.com +998 90 123 45 67']],
            ],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 5],
        ])
        ->push(Ai::body(Ai::answer()));

    $attempt = Ai::attempt(Ai::createTicket($this->user));
    $first = AiSupportRun::query()->where('attempt_id', $attempt->getKey())->orderBy('id')->first()->output_log;

    expect($first['blocks'][0]['input']['note'])->toBe('[email] [phone]')
        ->and($first['tool_results'][0]['input']['note'])->toBe('[email] [phone]')
        ->and(json_encode($first))->not->toContain('me@example.com')
        ->and(json_encode($first))->not->toContain('123 45 67');
});

it('SEC-03 keeps dates readable in the logged output so a rejected date claim can be analysed', function (): void {
    Ai::enable();
    Http::fake(['api.anthropic.com/*' => Http::response(Ai::body(Ai::answer([
        'answer' => 'Obunangiz 2026-11-11 gacha amal qiladi.',
        'claims' => [['type' => 'date', 'value' => '2026-11-11', 'unit' => 'none', 'source_id' => 'tool.get_my_plan.period_ends_at']],
    ])))]);

    $attempt = Ai::attempt(Ai::createTicket($this->user));
    $run = AiSupportRun::query()->where('attempt_id', $attempt->getKey())->sole();
    $logged = $run->output_log['blocks'][0]['json'];

    expect($logged['answer'])->toBe('Obunangiz 2026-11-11 gacha amal qiladi.')
        ->and($logged['claims'][0]['value'])->toBe('2026-11-11');
});
