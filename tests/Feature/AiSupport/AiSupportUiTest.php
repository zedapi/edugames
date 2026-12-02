<?php

use App\Filament\Resources\SupportTickets\Pages\ListSupportTickets;
use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\Models\AiSupportAttempt;
use App\Models\AiSupportSession;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Auth\AdminImpersonationService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\AiSupport\AiSupportTestSupport as Ai;

uses(RefreshDatabase::class);

/**
 * @return array<string, mixed>
 */
function aiPageConfig(string $html): array
{
    preg_match("/supportTicketPage\\(JSON\\.parse\\('(.*?)'\\)\\)/s", $html, $match);

    return json_decode((string) json_decode('"'.($match[1] ?? '').'"'), true) ?? [];
}

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();
    $this->staff = Ai::staff();
    $this->user = User::factory()->create();
});

it('labels the AI answer and offers the owner the two buttons, in every locale', function (string $locale): void {
    Ai::enable();
    Ai::fakeAnswer();
    $ticket = Ai::createTicket($this->user);

    $html = $this->actingAs($this->user)->get('/'.$locale.'/support/'.$ticket->public_id)->assertOk()->getContent();
    $config = aiPageConfig($html);
    $assistant = collect($config['messages'] ?? [])->firstWhere('isAssistant', true);

    expect($config['isTicketOwner'] ?? null)->toBeTrue()
        ->and($config['ticket']['aiFeedbackAvailable'] ?? null)->toBeTrue()
        ->and($config['labels']['aiLabel'] ?? null)->toBe(__('support.assistant_label', [], $locale))
        ->and($config['labels']['aiHelped'] ?? null)->toBe(__('support.ai.helped', [], $locale))
        ->and($config['labels']['aiNeedAdmin'] ?? null)->toBe(__('support.ai.need_admin', [], $locale))
        ->and($config['urls']['aiFeedback'] ?? null)->toEndWith('/support/'.$ticket->public_id.'/ai-feedback')
        ->and($assistant)->not->toBeNull()
        ->and($assistant['canEdit'])->toBeFalse()
        ->and($assistant['canDelete'])->toBeFalse()
        ->and($assistant['senderName'])->toBe(__('support.assistant_sender', [], $locale));
    expect($html)->toContain('x-if="message.isAssistant"')->toContain('sendAiFeedback(\'need_admin\')');
})->with(['en', 'uz', 'ru', 'de', 'es']);

it('resolves the ticket when the owner says the answer helped and stops the AI', function (): void {
    Ai::enable();
    Ai::fakeAnswer();
    $ticket = Ai::createTicket($this->user);

    $this->actingAs($this->user)
        ->postJson('/uz/support/'.$ticket->public_id.'/ai-feedback', ['feedback' => 'helped'])
        ->assertOk()
        ->assertJsonPath('data.ticket.aiFeedbackAvailable', false);

    expect($ticket->fresh()->status)->toBe(SupportTicket::STATUS_RESOLVED)
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('state'))->toBe(AiSupportSession::STATE_RESOLVED_BY_AI)
        ->and(Ai::staffNotifications($this->staff))->toBe(0);

    $this->actingAs($this->user)->postJson('/uz/support/'.$ticket->public_id.'/reply', ['message' => 'Actually one more thing'])->assertOk();

    expect(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('state'))->toBe(AiSupportSession::STATE_HUMAN_OWNED)
        ->and(Ai::staffNotifications($this->staff))->toBe(1);
});

it('hands the ticket to staff once when the owner asks for an admin', function (): void {
    Ai::enable();
    Ai::fakeAnswer();
    $ticket = Ai::createTicket($this->user);

    $this->actingAs($this->user)->postJson('/uz/support/'.$ticket->public_id.'/ai-feedback', ['feedback' => 'need_admin'])->assertOk();
    $this->actingAs($this->user)->postJson('/uz/support/'.$ticket->public_id.'/ai-feedback', ['feedback' => 'need_admin'])->assertStatus(409);

    expect(Ai::staffNotifications($this->staff))->toBe(1)
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('terminal_reason'))->toBe('user_requested')
        ->and(SupportMessage::query()->where('ticket_id', $ticket->getKey())->where('sender_role', SupportMessage::ROLE_SYSTEM)->get()
            ->filter(fn (SupportMessage $message): bool => $message->message === __('support.ai.handoff_notice', ['number' => $ticket->number ?: $ticket->public_id], 'uz'))
            ->count())->toBe(1);
});

it('refuses feedback from anyone but the owner, under impersonation, or with an unknown value', function (): void {
    Ai::enable();
    Ai::fakeAnswer();
    $ticket = Ai::createTicket($this->user);

    $this->actingAs(User::factory()->create())->postJson('/uz/support/'.$ticket->public_id.'/ai-feedback', ['feedback' => 'helped'])->assertForbidden();
    $this->actingAs($this->staff)->postJson('/uz/support/'.$ticket->public_id.'/ai-feedback', ['feedback' => 'helped'])->assertForbidden();
    $this->actingAs($this->user)->postJson('/uz/support/'.$ticket->public_id.'/ai-feedback', ['feedback' => 'love'])->assertUnprocessable();

    $this->partialMock(AdminImpersonationService::class, fn ($mock) => $mock->shouldReceive('isActive')->andReturn(true));
    $this->actingAs($this->user)->postJson('/uz/support/'.$ticket->public_id.'/ai-feedback', ['feedback' => 'helped'])->assertStatus(403);

    expect(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('state'))->toBe(AiSupportSession::STATE_AI_ACTIVE);
});

it('SEC-02 never shows a shadow draft to the owner in the ticket list', function (): void {
    Ai::enable('shadow');
    Ai::fakeAnswer(['answer' => 'Secret draft text for staff']);
    $ticket = Ai::createTicket($this->user);

    expect(Ai::assistantMessages($ticket, SupportMessage::TYPE_INTERNAL_NOTE))->toBe(1);

    $this->actingAs($this->user)->get('/uz/support')
        ->assertOk()
        ->assertDontSee('[AI draft]')
        ->assertDontSee('Secret draft text for staff');
});

it('UI-03 hides the feedback buttons from an impersonating admin', function (): void {
    Ai::enable();
    Ai::fakeAnswer();
    $ticket = Ai::createTicket($this->user);
    $this->partialMock(AdminImpersonationService::class, fn ($mock) => $mock->shouldReceive('isActive')->andReturn(true));

    $config = aiPageConfig($this->actingAs($this->user)->get('/uz/support/'.$ticket->public_id)->assertOk()->getContent());

    expect($config['isTicketOwner'])->toBeFalse();
});

it('UI-04 tells staff when the AI has already answered', function (): void {
    Ai::enable();
    Ai::fakeAnswer();
    $ticket = Ai::createTicket($this->user);

    expect(SupportTicketResource::aiStateKey($ticket->fresh()->load('aiSession')))->toBe('ai_answered');
});

it('offers no feedback and runs no AI query while the feature is off', function (): void {
    $ticket = Ai::createTicket($this->user);

    $config = aiPageConfig($this->actingAs($this->user)->get('/uz/support/'.$ticket->public_id)->assertOk()->getContent());

    expect($config['ticket']['aiFeedbackAvailable'] ?? null)->toBeFalse();

    $this->actingAs($this->user)->postJson('/uz/support/'.$ticket->public_id.'/ai-feedback', ['feedback' => 'helped'])->assertStatus(409);
});

it('shows staff the AI state and lets them send an edited shadow draft as their reply', function (): void {
    Ai::enable('shadow');
    Ai::fakeAnswer();
    $ticket = Ai::createTicket($this->user);
    $admin = User::factory()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    expect(SupportTicketResource::aiStateKey($ticket->fresh()->load('aiSession')))->toBe('shadow')
        ->and(SupportTicketResource::latestAiDraft($ticket))->not->toBeNull();

    Livewire::test(ListSupportTickets::class)
        ->assertSee(__('support.ai.states.shadow'))
        ->mountAction(TestAction::make('ai_draft')->table($ticket))
        ->assertActionDataSet(['message' => Ai::answer()['answer']]);

    Livewire::test(ListSupportTickets::class)
        ->callAction(TestAction::make('ai_draft')->table($ticket), ['message' => 'Edited by staff: open the games catalog.'])
        ->assertHasNoActionErrors();

    $reply = SupportMessage::query()->where('ticket_id', $ticket->getKey())->where('type', SupportMessage::TYPE_MESSAGE)->latest('id')->firstOrFail();

    expect($reply->sender_role)->not->toBe(SupportMessage::ROLE_ASSISTANT)
        ->and($reply->message)->toBe('Edited by staff: open the games catalog.')
        ->and(AiSupportAttempt::query()->where('ticket_id', $ticket->getKey())->value('adopted_by_message_id'))->toBe($reply->getKey())
        ->and(SupportTicketResource::aiStateKey($ticket->fresh()->load('aiSession')))->toBe('handed_off');
});
