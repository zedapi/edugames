<?php

namespace App\Http\Controllers;

use App\Services\Notifications\TelegramLinkService;
use App\Services\Notifications\TelegramUpdateOutbox;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TelegramWebhookController extends Controller
{
    public function __construct(
        private readonly TelegramLinkService $links,
        private readonly TelegramUpdateOutbox $outbox,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        abort_unless($this->links->isConfigured(), 404);

        $configuredSecret = trim((string) config('edugames.notifications.telegram.webhook_secret'));
        $providedSecret = trim((string) $request->header('X-Telegram-Bot-Api-Secret-Token', ''));

        abort_unless($configuredSecret !== '' && $providedSecret !== '' && hash_equals($configuredSecret, $providedSecret), 403);
        abort_unless(str_contains(strtolower((string) $request->header('Content-Type', '')), 'application/json'), 415);

        $raw = $request->getContent();
        abort_if(strlen($raw) > 65536, 413);

        $payload = json_decode($raw, true);
        abort_unless(is_array($payload), 400);

        $updateId = trim((string) ($payload['update_id'] ?? ''));
        abort_unless(preg_match('/^\d{1,20}$/', $updateId) === 1, 422);

        // insertOrIgnore hides real write errors, so a 200 here could silently drop
        // an update Telegram would never resend. Only answer once the row exists.
        if (! $this->outbox->record($updateId, $this->minimalPayload($payload)) && ! $this->outbox->exists($updateId)) {
            abort(500);
        }

        $queued = $this->outbox->queue($updateId);

        return response()->json([
            'ok' => true,
            'accepted' => $queued,
        ]);
    }

    /**
     * Keeps only the fields the processing job reads, so link tokens, manual
     * codes and free-text stay out of the queue and out of long-lived rows.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function minimalPayload(array $payload): array
    {
        $message = is_array($payload['message'] ?? null)
            ? $payload['message']
            : (is_array($payload['edited_message'] ?? null) ? $payload['edited_message'] : null);

        if (! is_array($message)) {
            return [];
        }

        $edited = ! is_array($payload['message'] ?? null);

        $chat = is_array($message['chat'] ?? null) ? $message['chat'] : [];
        $from = is_array($message['from'] ?? null) ? $message['from'] : [];

        return [
            'edited' => $edited,
            'message' => [
                'chat' => [
                    'id' => trim((string) ($chat['id'] ?? '')),
                    'type' => trim((string) ($chat['type'] ?? '')),
                ],
                'from' => [
                    'id' => trim((string) ($from['id'] ?? '')),
                    'language_code' => mb_substr(trim((string) ($from['language_code'] ?? '')), 0, 16),
                ],
                'text' => mb_substr(trim((string) ($message['text'] ?? '')), 0, 256),
            ],
        ];
    }
}
