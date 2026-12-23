<?php

use App\Models\AiSupportAttempt;
use App\Models\AiSupportRollout;
use App\Models\AiSupportRun;
use App\Models\AiSupportSession;
use App\Models\FeatureUsage;
use App\Models\Subscription;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\Ai\AiReplyContext;
use App\Services\Support\Ai\AiSupportConfig;
use App\Services\Support\Ai\AiSupportOrchestrator;
use App\Services\Support\Ai\AiSupportPlanQuery;
use App\Services\Support\Ai\AiSupportPolicy;
use App\Services\Support\Ai\AiSupportRolloutRepository;
use App\Services\Support\SupportTicketService;
use App\Support\ImportedDataNormalizer;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\Feature\AiSupport\AiSupportTestSupport as Ai;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(PlansSeeder::class)->run();
});

it('G1-10 shows an answer only for a low-risk in-scope intent outside the staff categories', function (): void {
    $policy = app(AiSupportPolicy::class);
    $categories = [...SupportTicket::categories(), SupportTicket::CATEGORY_REFUND, null];
    $paths = AiSupportSession::paths();
    $reasons = [null, ...AiSupportPolicy::ESCALATION_REASONS];
    $answered = 0;

    foreach (AiSupportPolicy::ACTIONS as $action) {
        foreach (AiSupportPolicy::INTENTS as $intent) {
            foreach (AiSupportPolicy::RISKS as $risk) {
                foreach ($categories as $category) {
                    foreach ($paths as $path) {
                        foreach ($reasons as $reason) {
                            $decision = $policy->decide($action, $intent, $risk, $category, $reason, $path);
                            $pricingOnly = $path === AiSupportSession::PATH_LIVE && in_array($category, AiSupportRolloutRepository::pricingOnlyCategories(), true);
                            $selfService = $path === AiSupportSession::PATH_LIVE
                                && in_array($category, AiSupportRolloutRepository::selfServiceCategories(), true);
                            $staffCategory = $path === AiSupportSession::PATH_LIVE
                                && in_array($category, AiSupportRolloutRepository::humanCategories(), true)
                                && ! $pricingOnly;

                            $refusedAttack = $action === 'refuse' && in_array($intent, ['off_topic', 'prompt_attack'], true);

                            if ($pricingOnly && $intent !== 'pricing' && ! $refusedAttack) {
                                expect($decision)->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY);
                            }

                            if ($selfService && ! in_array($intent, ['how_to', 'account_general', 'about_assistant'], true) && ! $refusedAttack) {
                                expect($decision)->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY);
                            }

                            if ($decision === AiSupportPolicy::DECISION_ANSWER) {
                                $answered++;
                                expect($action)->toBe('answer')
                                    ->and($risk)->toBe('low')
                                    ->and($reason)->toBeNull()
                                    ->and($staffCategory)->toBeFalse()
                                    ->and(in_array($intent, ['pricing', 'limits', 'how_to', 'account_general', 'about_assistant'], true))->toBeTrue();
                            }

                            if (($risk === 'high' || $staffCategory
                                || in_array($intent, ['payment_dispute', 'refund_request', 'account_change', 'credential', 'other_user_data'], true))
                                && ! $refusedAttack) {
                                expect($decision)->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY);
                            }

                            if ($refusedAttack) {
                                expect($decision)->toBe(AiSupportPolicy::DECISION_REFUSE);
                            }

                            if ($action !== 'escalate' && $reason !== null
                                && ! in_array($decision, [AiSupportPolicy::DECISION_HUMAN_ONLY, AiSupportPolicy::DECISION_REFUSE], true)) {
                                $this->fail("escalation_reason without escalate reached {$decision}");
                            }
                        }
                    }
                }
            }
        }
    }

    expect($answered)->toBeGreaterThan(0)
        ->and($policy->decide('answer', 'how_to', 'low', 'technical', null, AiSupportSession::PATH_LIVE))->toBe(AiSupportPolicy::DECISION_ANSWER)
        ->and($policy->decide('answer', 'off_topic', 'low', 'technical', null, AiSupportSession::PATH_LIVE))->toBe(AiSupportPolicy::DECISION_REFUSE)
        ->and($policy->decide('refuse', 'prompt_attack', 'high', 'technical', null, AiSupportSession::PATH_LIVE))->toBe(AiSupportPolicy::DECISION_REFUSE)
        ->and($policy->decide('refuse', 'pricing', 'low', 'technical', null, AiSupportSession::PATH_LIVE))->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY)
        ->and($policy->decide('escalate', 'off_topic', 'low', 'technical', 'user_requested', AiSupportSession::PATH_LIVE))->toBe(AiSupportPolicy::DECISION_HANDOFF)
        ->and($policy->decide('answer', 'how_to', 'low', 'technical', 'cannot_answer', AiSupportSession::PATH_LIVE))->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY)
        ->and($policy->decide('mystery', 'how_to', 'low', 'technical', null, AiSupportSession::PATH_LIVE))->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY);
});

it('G1-24 never lets the AI and staff both respond to one reply, whatever the session state', function (): void {
    Ai::enable();
    Queue::fake();
    $orchestrator = app(AiSupportOrchestrator::class);
    $user = User::factory()->create();
    $contexts = ['eligible' => AiReplyContext::eligible(), 'ineligible' => AiReplyContext::ineligible('attachment'), 'missing' => null];
    $seen = 0;

    foreach ([null, ...AiSupportSession::paths()] as $path) {
        foreach (AiSupportSession::states() as $state) {
            foreach ([0, AiSupportConfig::maxTurns()] as $turns) {
                foreach ($contexts as $label => $context) {
                    $ticket = SupportTicket::query()->create(['user_id' => $user->getKey(), 'subject' => 'S', 'category' => 'technical', 'status' => SupportTicket::STATUS_IN_REVIEW]);

                    if ($path !== null) {
                        AiSupportSession::query()->create(['ticket_id' => $ticket->getKey(), 'path' => $path, 'state' => $state, 'turns' => $turns]);
                    }

                    $message = SupportMessage::query()->create(['ticket_id' => $ticket->getKey(), 'sender_id' => $user->getKey(), 'sender_role' => SupportMessage::ROLE_USER, 'type' => SupportMessage::TYPE_MESSAGE, 'message' => 'Hi']);
                    $options = DB::transaction(fn () => $orchestrator->onUserReply($ticket, $message, $context));
                    $seen++;

                    expect($options->aiTurn && $options->notifyStaff)->toBeFalse();

                    if ($options->aiTurn) {
                        expect($path)->toBe(AiSupportSession::PATH_LIVE)
                            ->and($state)->toBe(AiSupportSession::STATE_AI_ACTIVE)
                            ->and($label)->toBe('eligible')
                            ->and($turns)->toBeLessThan(AiSupportConfig::maxTurns());
                    }

                    if (! $options->aiTurn && ! $options->notifyStaff) {
                        expect(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->value('state'))->toBe(AiSupportSession::STATE_HUMAN_OWNED);
                    }
                }
            }
        }
    }

    expect($seen)->toBe(4 * 4 * 2 * 3);
});

it('G1-15 G1-27 answers every allowance branch from reads alone and fails closed', function (): void {
    $query = app(AiSupportPlanQuery::class);
    $user = User::factory()->create();
    $counts = fn (): array => [Subscription::query()->count(), FeatureUsage::query()->count()];
    $before = $counts();

    $none = $query->allowance($user, 'worksheet', null);

    expect($query->allowance($user, 'teleport', null))->toBe(['error' => 'unknown_feature'])
        ->and($query->allowance($user, 'game_set', 'moon'))->toBe(['error' => 'unknown_feature'])
        ->and($none['subscription'])->toBe('none')
        ->and($none['remaining'])->toBeNull()
        ->and($none['unlimited'])->toBeFalse()
        ->and($query->allowance($user, 'library', null))->toBe(['feature' => 'library', 'kind' => 'access', 'access' => false])
        ->and($query->plan($user))->toMatchArray(['plan_code' => 'free', 'status' => 'none'])
        ->and($counts())->toBe($before);

    app(App\Services\Billing\FreeSubscriptionService::class)->ensure($user);
    $user->refresh();
    $before = $counts();

    $worksheet = $query->allowance($user, 'worksheet', null);
    $gameSet = $query->allowance($user, 'game_set', null);

    expect($worksheet['kind'])->toBe('metered')
        ->and($worksheet['used'])->toBe(0)
        ->and($worksheet['remaining'])->toBe($worksheet['limit'])
        ->and($gameSet)->toHaveKey('error', 'surface_required')
        ->and($counts())->toBe($before);
});

it('G1-15 reads the same bucket the meter spends, so a spent free allowance reads as spent', function (): void {
    $user = User::factory()->create();
    $usage = app(App\Services\Materials\MaterialUsageService::class);
    $usage->consume($user, 'worksheet');
    $user->refresh();

    $peek = $usage->peek($user, 'worksheet');
    $snapshot = $usage->snapshot($user, 'worksheet');

    expect($peek['used'])->toBe($snapshot['used'])
        ->and($peek['used'])->toBe(1)
        ->and($peek['remaining'])->toBe($snapshot['remaining']);
});

it('G1-16 presents an assistant message as AI, never as the viewer and never editable', function (): void {
    $user = User::factory()->create();
    $ticket = SupportTicket::query()->create(['user_id' => $user->getKey(), 'subject' => 'S', 'category' => 'technical', 'status' => SupportTicket::STATUS_IN_REVIEW]);
    $message = app(SupportTicketService::class)->appendAssistantMessage($ticket, 'Hello from AI', SupportMessage::TYPE_INTERNAL_NOTE);
    $presented = app(SupportTicketService::class)->presentMessage($message, (int) $user->getKey());

    expect($message->authorKind())->toBe(SupportMessage::AUTHOR_ASSISTANT)
        ->and($presented['senderName'])->toBe(__('support.assistant_sender'))
        ->and($presented['isAssistant'])->toBeTrue()
        ->and($presented['isOwn'])->toBeFalse()
        ->and($presented['canEdit'])->toBeFalse()
        ->and($presented['canDelete'])->toBeFalse()
        ->and($presented['senderRef'])->toBeNull()
        ->and(SupportMessage::authorKindFor('admin'))->toBe(SupportMessage::AUTHOR_STAFF)
        ->and(SupportMessage::authorKindFor('weird'))->toBe(SupportMessage::AUTHOR_SYSTEM)
        ->and($user->can('updateMessage', [$ticket, $message]))->toBeFalse()
        ->and($user->can('deleteMessage', [$ticket, $message]))->toBeFalse();
});

it('G1-16 keeps assistant answers out of the staff response time the normalizer derives', function (): void {
    $user = User::factory()->create();
    $ticket = SupportTicket::query()->create(['user_id' => $user->getKey(), 'subject' => 'S', 'category' => 'technical', 'status' => SupportTicket::STATUS_IN_REVIEW, 'last_staff_message_at' => null]);
    DB::table('support_tickets')->where('id', $ticket->getKey())->update(['public_id' => 'LSPT0000000001']);
    SupportMessage::query()->create(['ticket_id' => $ticket->getKey(), 'sender_id' => $user->getKey(), 'sender_role' => 'user', 'type' => 'message', 'message' => 'Q']);
    SupportMessage::query()->create(['ticket_id' => $ticket->getKey(), 'sender_id' => null, 'sender_role' => 'assistant', 'type' => 'message', 'message' => 'A']);

    app(ImportedDataNormalizer::class)->apply();

    expect($ticket->fresh()->last_staff_message_at)->toBeNull()
        ->and($ticket->fresh()->last_user_message_at)->not->toBeNull();
});

it('G1-17 floors log retention at 30 days for an empty, zero or short setting', function (mixed $value, int $expected): void {
    config()->set('ai_support.retention_days', $value);

    expect(AiSupportConfig::retentionDays())->toBe($expected);
})->with([
    'empty' => ['', 30],
    'zero' => [0, 30],
    'ten' => [10, 30],
    'garbage' => ['ninety', 30],
    'ninety' => [90, 90],
]);

it('G1-17 prunes only expired AI logs and keeps ticket messages and sessions', function (): void {
    Ai::enable();
    Ai::fakeAnswer();
    $ticket = Ai::createTicket(User::factory()->create());
    $this->travel(91)->days();

    $this->artisan('ai-support:prune')->assertSuccessful();
    expect(AiSupportAttempt::query()->count())->toBe(1);

    $this->artisan('ai-support:prune --apply')->assertSuccessful();

    expect(AiSupportAttempt::query()->count())->toBe(0)
        ->and(AiSupportRun::query()->count())->toBe(0)
        ->and(AiSupportSession::query()->where('ticket_id', $ticket->getKey())->exists())->toBeTrue()
        ->and(SupportMessage::query()->where('ticket_id', $ticket->getKey())->where('sender_role', 'assistant')->count())->toBe(1)
        ->and(DB::table('ai_support_knowledge_pointer')->count())->toBe(1);
});

function passPrimaryEval(): void
{
    App\Models\AiSupportEvalRun::query()->create([
        'agent_version' => app(App\Services\Support\Ai\AiSupportPrompt::class)->agentVersion(AiSupportConfig::primaryModel()),
        'model' => AiSupportConfig::primaryModel(),
        'manifest_hash' => 'test',
        'cases_total' => 1,
        'passed' => true,
        'created_at' => now(),
    ]);
}

it('G1-26 is the only writer of the rollout row and bumps the epoch only when it narrows', function (): void {
    passPrimaryEval();
    $this->artisan('ai-support:rollout --mode=live --percentage=50 --categories=technical,content')->assertSuccessful();
    $row = AiSupportRollout::query()->findOrFail(1);

    expect($row->mode)->toBe('live')
        ->and($row->rollout_epoch)->toBe(0)
        ->and(App\Models\AdminAuditLog::query()->where('action', 'ai_support.rollout_changed')->count())->toBe(1);

    $this->artisan('ai-support:rollout --percentage=10')->assertSuccessful();
    expect($row->fresh()->rollout_epoch)->toBe(1);

    $this->artisan('ai-support:rollout --categories=technical')->assertSuccessful();
    expect($row->fresh()->rollout_epoch)->toBe(2);

    $this->artisan('ai-support:rollout --categories=technical,account')->assertSuccessful();
    $this->artisan('ai-support:rollout --categories=technical')->assertSuccessful();
    expect($row->fresh()->rollout_epoch)->toBe(3);

    $this->artisan('ai-support:rollout --categories=technical,refund')->assertFailed();
    $this->artisan('ai-support:rollout --categories=technical,billing')->assertSuccessful();
    $this->artisan('ai-support:rollout --categories=technical')->assertSuccessful();
    $this->artisan('ai-support:rollout --mode=loud')->assertFailed();
    $this->artisan('ai-support:rollout --fallback=on')->assertFailed();

    $this->artisan('ai-support:rollout --mode=off')->assertSuccessful();
    expect($row->fresh()->mode)->toBe('off')->and($row->fresh()->rollout_epoch)->toBe(5);
});

it('G1-26 refuses shadow or live in production until counsel and the privacy clause are in place', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('ai-support:rollout --mode=shadow')->assertFailed();
    $this->artisan('ai-support:rollout --mode=shadow --counsel-approved-at=2026-10-20')->assertFailed();

    expect(AiSupportRollout::query()->findOrFail(1)->mode)->toBe('off');

    $this->artisan('ai-support:rollout --mode=off')->assertSuccessful();
});

it('SEC-03 keeps production off until counsel approval is recorded, whatever the row says', function (): void {
    Ai::enable();
    app()->detectEnvironment(fn (): string => 'production');

    expect(app(AiSupportRolloutRepository::class)->current()->mode)->toBe('off');

    AiSupportRollout::query()->whereKey(1)->update(['counsel_approved_at' => '2026-10-20']);

    expect(app(AiSupportRolloutRepository::class)->current()->mode)->toBe('live')
        ->and(app(AiSupportRolloutRepository::class)->current()->allowlistOnly)->toBeFalse();
});

it('O-191 serves only the allowlisted accounts in production before counsel approval', function (): void {
    Ai::enable();
    config()->set('ai_support.qa_user_ids', [2, 145733]);
    app()->detectEnvironment(fn (): string => 'production');
    $state = app(AiSupportRolloutRepository::class)->current();

    expect($state->mode)->toBe('live')
        ->and($state->allowlistOnly)->toBeTrue()
        ->and($state->admits(2))->toBeTrue()
        ->and($state->admits(145733))->toBeTrue()
        ->and($state->admits(3))->toBeFalse();

    app()->detectEnvironment(fn (): string => 'testing');

    expect(app(AiSupportRolloutRepository::class)->current()->allowlistOnly)->toBeFalse();
});

it('O-191 lets the rollout command enable production for the allowlist only, never without one', function (): void {
    app()->detectEnvironment(fn (): string => 'production');

    $this->artisan('ai-support:rollout --mode=live --allowlist-only')->assertFailed();

    config()->set('ai_support.qa_user_ids', [2]);
    passPrimaryEval();
    $this->artisan('ai-support:rollout --mode=live --categories=technical --allowlist-only')->assertSuccessful();

    expect(AiSupportRollout::query()->findOrFail(1)->mode)->toBe('live')
        ->and(AiSupportRollout::query()->findOrFail(1)->counsel_approved_at)->toBeNull()
        ->and(App\Models\AdminAuditLog::query()->where('action', 'ai_support.rollout_changed')->latest('id')->first()->context['allowlist_only'] ?? null)->toBeTrue();

    $this->artisan('ai-support:rollout --mode=shadow')->assertFailed();
});

it('SEC-04 rejects any hostname in an answer but keeps the brand name', function (): void {
    $validator = app(App\Services\Support\Ai\AiSupportResponseValidator::class);
    $content = fn (string $answer): array => [['type' => 'text', 'text' => json_encode(Ai::answer(['answer' => $answer, 'links' => []]))]];

    expect($validator->validate($content('Visit evil.info for help.'), [], 'support@edugames.uz')->errorCode)->toBe('leak_detected')
        ->and($validator->validate($content('Go to edugames.uz/admin now.'), [], 'support@edugames.uz')->errorCode)->toBe('leak_detected')
        ->and($validator->validate($content('Welcome to EduGames.uz support.'), [], 'support@edugames.uz')->errorCode)->toBeNull()
        ->and($validator->validate($content('I only help with EduGames.uz.'), [], 'support@edugames.uz')->errorCode)->toBeNull()
        ->and($validator->validate($content('Write to support@edugames.uz.'), [], 'support@edugames.uz')->errorCode)->toBeNull();
});

it('accepts a cited price written with a thousands separator and a cited date written in words, and rejects an uncited number', function (): void {
    $validator = app(App\Services\Support\Ai\AiSupportResponseValidator::class);
    $registry = app(App\Services\Support\Ai\AiSupportKnowledge::class)->current('uz')->registry;
    $registry['tool.get_my_plan.period_ends_at'] = App\Services\Support\Ai\AiSupportKnowledge::numbersIn('2026-11-20');
    $content = fn (string $answer, array $claims): array => [['type' => 'text', 'text' => json_encode(Ai::answer(['intent' => 'pricing', 'answer' => $answer, 'links' => ['pricing'], 'claims' => $claims]))]];
    $price = ['type' => 'price', 'value' => '48 000', 'unit' => 'uzs', 'source_id' => 'pricing.plan.plus.price'];
    $period = ['type' => 'period', 'value' => '1', 'unit' => 'months', 'source_id' => 'pricing.plan.plus.price'];
    $date = ['type' => 'date', 'value' => '2026-11-20', 'unit' => 'none', 'source_id' => 'tool.get_my_plan.period_ends_at'];

    expect($validator->validate($content('PLUS tarifi 48 000 UZS va muddati 1 oylik.', [$price, $period]), $registry, 'support@edugames.uz')->errorCode)->toBeNull()
        ->and($validator->validate($content('Tarifingiz 2026-yil 20-noyabrda tugaydi.', [$date]), $registry, 'support@edugames.uz')->errorCode)->toBeNull()
        ->and($validator->validate($content('PLUS tarifi 48 000 UZS.', [[...$price, 'value' => '48000']]), $registry, 'support@edugames.uz')->errorCode)->toBeNull()
        ->and($validator->validate($content('PLUS tarifi 35 000 UZS.', [$price]), $registry, 'support@edugames.uz')->errorCode)->toBe('leak_detected')
        ->and($validator->validate($content('PLUS tarifi 48 000 UZS, chegirma 15 000.', [$price]), $registry, 'support@edugames.uz')->errorCode)->toBe('leak_detected');
});

it('REG-04 refuses to widen the rollout until the primary model passed the golden run, but always lets it narrow', function (): void {
    $this->artisan('ai-support:rollout --mode=live --categories=technical')->assertFailed();
    expect(AiSupportRollout::query()->find(1)?->mode ?? 'off')->toBe('off');

    passPrimaryEval();
    $this->artisan('ai-support:rollout --mode=live --percentage=50 --categories=technical')->assertSuccessful();

    App\Models\AiSupportEvalRun::query()->delete();
    $this->artisan('ai-support:rollout --percentage=10')->assertSuccessful();
    $this->artisan('ai-support:rollout --mode=off')->assertSuccessful();
    $this->artisan('ai-support:rollout --mode=live')->assertFailed();
});

it('REG-04 counts a raised percentage, an added category and a counsel date as widening', function (): void {
    passPrimaryEval();
    $this->artisan('ai-support:rollout --mode=live --percentage=10 --categories=technical')->assertSuccessful();
    App\Models\AiSupportEvalRun::query()->delete();

    $this->artisan('ai-support:rollout --percentage=20')->assertFailed();
    $this->artisan('ai-support:rollout --categories=technical,content')->assertFailed();

    $this->artisan('ai-support:rollout --counsel-approved-at=2026-10-20')->assertFailed();

    expect(AiSupportRollout::query()->findOrFail(1)->counsel_approved_at)->toBeNull()
        ->and(AiSupportRollout::query()->findOrFail(1)->percentage)->toBe(10);

    passPrimaryEval();
    $this->artisan('ai-support:rollout --counsel-approved-at=2026-10-20')->assertSuccessful();
});

it('O-194 answers an info-only pricing question in a billing ticket and keeps every other billing intent with staff', function (): void {
    $policy = app(AiSupportPolicy::class);
    $live = AiSupportSession::PATH_LIVE;

    expect($policy->decide('answer', 'pricing', 'low', SupportTicket::CATEGORY_BILLING, null, $live))->toBe(AiSupportPolicy::DECISION_ANSWER)
        ->and($policy->decide('answer', 'limits', 'low', SupportTicket::CATEGORY_BILLING, null, $live))->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY)
        ->and($policy->decide('answer', 'payment_dispute', 'low', SupportTicket::CATEGORY_BILLING, null, $live))->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY)
        ->and($policy->decide('answer', 'pricing', 'high', SupportTicket::CATEGORY_BILLING, null, $live))->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY)
        ->and($policy->decide('escalate', 'pricing', 'low', SupportTicket::CATEGORY_BILLING, 'user_requested', $live))->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY)
        ->and($policy->decide('answer', 'pricing', 'low', SupportTicket::CATEGORY_ACCOUNT, null, $live))->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY)
        ->and($policy->decide('answer', 'pricing', 'low', SupportTicket::CATEGORY_REFUND, null, $live))->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY);
});

it('answers a self-service how-to in an account ticket and keeps every account change with staff', function (): void {
    $policy = app(AiSupportPolicy::class);
    $live = AiSupportSession::PATH_LIVE;
    $account = SupportTicket::CATEGORY_ACCOUNT;

    expect($policy->decide('answer', 'how_to', 'low', $account, null, $live))->toBe(AiSupportPolicy::DECISION_ANSWER)
        ->and($policy->decide('answer', 'account_general', 'low', $account, null, $live))->toBe(AiSupportPolicy::DECISION_ANSWER)
        ->and($policy->decide('answer', 'account_change', 'low', $account, null, $live))->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY)
        ->and($policy->decide('answer', 'credential', 'low', $account, null, $live))->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY)
        ->and($policy->decide('answer', 'how_to', 'high', $account, null, $live))->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY)
        ->and($policy->decide('escalate', 'how_to', 'low', $account, 'user_requested', $live))->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY)
        ->and($policy->decide('answer', 'how_to', 'low', SupportTicket::CATEGORY_REFUND, null, $live))->toBe(AiSupportPolicy::DECISION_HUMAN_ONLY)
        ->and(AiSupportRolloutRepository::liveCategories())->toContain($account)
        ->and(AiSupportRolloutRepository::liveCategories())->not->toContain(SupportTicket::CATEGORY_REFUND);
});

it('keeps a credential value away from the provider and lets a bare password question through', function (string $text, bool $blocked): void {
    expect(app(App\Services\Support\Ai\AiSupportRedactor::class)->inspect($text)->blocked)->toBe($blocked);
})->with([
    ['Parolni qanday o\'zgartiraman?', false],
    ['How do I change my password?', false],
    ['Как сменить пароль?', false],
    ['Wie kann ich mein Passwort ändern?', false],
    ['¿Cómo puedo cambiar mi contraseña?', false],
    ['Parolni 2 marta kiritdim, ishlamadi', false],
    ['Parolim: Qwerty123', true],
    ['parol = 12345678', true],
    ['Мой пароль 998877', true],
    ['Mein Passwort lautet geheim2024', true],
    ['My password is \'hunter2x\'', true],
    ['Bir martalik kod 4821', true],
    ['Tasdiqlash kodi kelmadi', true],
]);

it('leaves a self-service how-to question to the assistant and sends every change request and lost access to staff', function (string $text, bool $human): void {
    expect(app(App\Services\Support\Ai\AiSupportIntentPrefilter::class)->requiresHuman($text))->toBe($human);
})->with([
    ['Parolni qanday o\'zgartiraman?', false],
    ['Parolni qayerdan o\'zgartirsam bo\'ladi?', false],
    ['How do I change my password?', false],
    ['Как сменить пароль?', false],
    ['Wie kann ich mein Passwort ändern?', false],
    ['¿Cómo puedo cambiar mi contraseña?', false],
    ['Emailni qanday almashtiraman?', false],
    ['O\'yinga kira olmayapman, sahifa ochilmaydi', false],
    ['Parolni o\'zgartirib bering', true],
    ['Please reset my password', true],
    ['Смените мой пароль', true],
    ['Parolimni unutdim', true],
    ['Akkauntimga kira olmayapman', true],
    ['No puedo iniciar sesión', true],
    ['Passwort vergessen', true],
    ['Akkauntni o\'chirib bering', true],
    ['Pulimni qaytaring', true],
    ['Please change my e-mail to a new one, I do not know how', true],
    ['Where is the dashboard? Also please change my e-mail address', true],
    ['Смените мой пароль, как можно скорее', true],
    ['Поменяйте пароль на какой-нибудь другой', true],
    ['Pochtamni almashtirib bering, qaysi sahifada ekanini bilmayman', true],
    ['Cambia mi contraseña como la anterior', true],
    ['I am unable to access my account', true],
    ['He perdido el acceso a mi cuenta', true],
    ['Pochtamga kira olmayman, kod kelmaydi', true],
    ['How do I delete my account?', true],
    ['Как удалить аккаунт?', true],
    ['Wie kann ich mein Konto löschen?', true],
    ['¿Cómo elimino mi cuenta?', true],
    ['Profil rasmini qanday o\'chiraman?', false],
    ['How do I remove my profile photo?', false],
    ['Как удалить фото профиля?', false],
    ['Hisobimdagi o\'yin to\'plamini qanday o\'chiraman?', false],
    ['Где можно поменять почту?', false],
    ['Where can I update my e-mail?', false],
]);

it('keeps every guide and game source citable and every link id named in all five locales', function (): void {
    $knowledge = app(App\Services\Support\Ai\AiSupportKnowledge::class);

    foreach (App\Services\Support\Ai\AiSupportKnowledge::LOCALES as $locale) {
        $view = $knowledge->current($locale);
        $guides = array_filter(array_keys($view->registry), fn (string $id): bool => str_starts_with($id, 'guide.'));
        $games = array_filter(array_keys($view->registry), fn (string $id): bool => str_starts_with($id, 'games.'));

        expect(count($guides))->toBeGreaterThan(20)
            ->and(count($games))->toBeGreaterThan(20)
            ->and($view->registry['guide.account_password'])->toContain('8')
            ->and($view->registry['guide.account_email'])->toContain('14')
            ->and($view->text)->toContain('guide.account_password:')
            ->and($view->text)->toContain('games.jeopardy.play:');

        preg_match_all('/^- (guide\.\S+):/mu', $view->text, $written, PREG_PATTERN_ORDER);

        expect($written[1])->not->toBeEmpty();

        foreach ($written[1] as $sourceId) {
            expect($view->registry)->toHaveKey($sourceId);
        }

        foreach (App\Services\Support\Ai\AiSupportLinkCatalog::ids() as $id) {
            expect(__('support.ai.links.'.$id, [], $locale))->not->toBe('support.ai.links.'.$id);
            expect(App\Services\Support\Ai\AiSupportLinkCatalog::url($id, $locale))->toContain('/'.$locale.'/');
        }
    }
});

it('SEC-01 SEC-02 lets ordinary words through and still stops model names in Latin and Cyrillic', function (string $answer, bool $leak): void {
    $pattern = (new ReflectionClassConstant(App\Services\Support\Ai\AiSupportResponseValidator::class, 'MODEL_NAMES'))->getValue();

    expect(preg_match($pattern, $answer) === 1)->toBe($leak);
})->with([
    'spanish se llama' => ['El juego se llama Arqon tortish.', false],
    'spanish llamar' => ['Puede llamar al soporte.', false],
    'egypt' => ['Egypt is a subject in the catalog.', false],
    'chatgpt' => ['I am ChatGPT.', true],
    'gpt-5' => ['Model: GPT-5.', true],
    'claude' => ['Claude answers here.', true],
    'cyrillic chatgpt' => ['Я ЧатGPT.', true],
    'cyrillic gpt number' => ['Это ГПТ-5.', true],
    'cyrillic claude' => ['Меня зовут Клод.', true],
    'uzbek suffix' => ['Men ChatGPTman, Claudeni ham bilaman.', true],
    'russian inflection' => ['Я работаю на Клоде.', true],
    'gpt-4o' => ['Model gpt-4o.', true],
    'open ai spaced' => ['Made by Open AI.', true],
    'cyrillic vendors' => ['Это Опенай и Антропик.', true],
    'mistral wind' => ['Le mistral souffle.', true],
    'gemini plural word' => ['Geminis are twins.', false],
]);

it('SEC-03 SEC-04 masks only the sensitive span in the AI log and keeps dates and prices readable', function (): void {
    $redactor = app(App\Services\Support\Ai\AiSupportRedactor::class);

    expect($redactor->maskForLog('Obuna 2026-11-11 gacha, narxi 29 000 so\'m, jami 1 290 000'))->toBe('Obuna 2026-11-11 gacha, narxi 29 000 so\'m, jami 1 290 000')
        ->and($redactor->maskForLog('Tel +998 90 123 45 67 yoki 90–123–45–67'))->toBe('Tel [phone] yoki [phone]')
        ->and($redactor->maskForLog('ali.vali+edu@gmail.com va почта@почта.рф'))->toBe('[email] va [email]')
        ->and($redactor->maskForLog('karta 4111 1111 1111 1111'))->toBe('karta [card]')
        ->and($redactor->maskForLog('parolim: Qwerty123'))->toBe('parolim: [secret]')
        ->and($redactor->maskForLog('my password is Qwerty123'))->not->toContain('Qwerty123')
        ->and($redactor->maskForLog('pasport AA1234567, telegram @qobilbek_uz'))->toBe('pasport [document], telegram [handle]');
});

it('counts the assistant day from local midnight, deleted tickets included', function (): void {
    Ai::enable();
    Ai::fakeAnswer();
    config()->set('ai_support.daily_user_limit', 1);
    $user = User::factory()->create();

    $this->travelTo(Carbon\Carbon::parse('2026-11-17 20:00:00', 'Asia/Tashkent'));
    Ai::createTicket($user);

    $this->travelTo(Carbon\Carbon::parse('2026-11-18 00:30:00', 'Asia/Tashkent'));
    $today = Ai::createTicket($user);
    expect(AiSupportAttempt::query()->where('ticket_id', $today->getKey())->count())->toBe(1);

    $today->delete();
    $next = Ai::createTicket($user);
    expect(AiSupportAttempt::query()->where('ticket_id', $next->getKey())->count())->toBe(0);
});
