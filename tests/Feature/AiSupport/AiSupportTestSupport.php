<?php

namespace Tests\Feature\AiSupport;

use App\Models\AiSupportAttempt;
use App\Models\AiSupportRollout;
use App\Models\NotificationRecipient;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\Ai\AiSupportAttemptRunner;
use Illuminate\Support\Facades\Http;

class AiSupportTestSupport
{
    public static function enable(string $mode = 'live', array $categories = ['technical', 'content', 'suggestion', 'other'], int $percentage = 100): void
    {
        config()->set('ai_support.enabled', true);
        config()->set('ai_support.api.key', 'test-key');
        config()->set('ai_support.daily_budget_usd', 5);
        config()->set('broadcasting.default', 'null');

        AiSupportRollout::query()->whereKey(1)->update([
            'mode' => $mode,
            'percentage' => $percentage,
            'categories_live' => json_encode($categories),
        ]);
    }

    public static function staff(): User
    {
        $staff = User::factory()->create();
        $staff->givePermissionTo(config('admin.permissions.support_reply'));

        return $staff;
    }

    public static function staffNotifications(User $staff): int
    {
        return (int) NotificationRecipient::query()->where('user_id', $staff->getKey())->sum('unread_count');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function answer(array $overrides = []): array
    {
        return [
            'action' => 'answer',
            'intent' => 'how_to',
            'risk' => 'low',
            'answer' => 'Open the games catalog and choose a game, then create a set from its page.',
            'links' => ['games'],
            'claims' => [],
            'escalation_reason' => null,
            'staff_summary' => 'User asked how to create a game set.',
            ...$overrides,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public static function body(array $payload, string $stopReason = 'end_turn'): array
    {
        return [
            'id' => 'msg_test',
            'type' => 'message',
            'role' => 'assistant',
            'model' => 'claude-sonnet-5-5',
            'stop_reason' => $stopReason,
            'content' => [['type' => 'text', 'text' => json_encode($payload)]],
            'usage' => [
                'input_tokens' => 900,
                'output_tokens' => 300,
                'cache_read_input_tokens' => 20000,
                'cache_creation_input_tokens' => 0,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function fakeAnswer(array $payload = []): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(self::body(self::answer($payload)))]);
    }

    public static function createTicket(User $user, string $message = 'How do I create a game set for my class?', string $category = 'technical'): SupportTicket
    {
        test()->actingAs($user)->post('/uz/support/new', [
            'category' => $category,
            'subject' => 'Game sets',
            'message' => $message,
        ])->assertRedirect();

        return SupportTicket::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();
    }

    public static function assistantMessages(SupportTicket $ticket, string $type = SupportMessage::TYPE_MESSAGE): int
    {
        return SupportMessage::query()
            ->where('ticket_id', $ticket->getKey())
            ->where('sender_role', SupportMessage::ROLE_ASSISTANT)
            ->where('type', $type)
            ->count();
    }

    public static function attempt(SupportTicket $ticket): AiSupportAttempt
    {
        return AiSupportAttempt::query()->where('ticket_id', $ticket->getKey())->latest('id')->firstOrFail();
    }

    public static function run(AiSupportAttempt $attempt): void
    {
        app(AiSupportAttemptRunner::class)->run((int) $attempt->getKey());
    }
}
