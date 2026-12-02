<?php

namespace App\Http\Controllers;

use App\Models\EmailSuppression;
use App\Models\User;
use App\Services\Notifications\EmailAudienceResolver;
use App\Support\EmailBounceToken;
use App\Support\SenderReputationRefusal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

/**
 * Delivery feedback from the sending provider.
 *
 * A bulk sender that keeps mailing an address the provider already rejected is
 * how a domain loses its reputation, so a hard bounce or a complaint suppresses
 * the address permanently rather than being retried by the delivery attempt. A
 * refusal of this host's own sending reputation is the opposite case: the address
 * is sound, so it is recorded without suppressing anyone.
 */
class EmailEventWebhookController extends Controller
{
    /**
     * The provider's event names, mapped to the reason recorded against the
     * suppression unless the refusal text names this host's own sender. Anything
     * else is acknowledged and ignored: a soft bounce or a delivery receipt must
     * never remove a recipient.
     */
    private const SUPPRESSING_EVENTS = [
        'hard_bounce' => EmailSuppression::REASON_BOUNCE,
        'hardbounce' => EmailSuppression::REASON_BOUNCE,
        'bounce' => EmailSuppression::REASON_BOUNCE,
        'blocked' => EmailSuppression::REASON_BOUNCE,
        'spam' => EmailSuppression::REASON_COMPLAINT,
        'complaint' => EmailSuppression::REASON_COMPLAINT,
        'invalid_email' => EmailSuppression::REASON_INVALID,
        'invalid' => EmailSuppression::REASON_INVALID,
    ];

    public function __construct(
        private readonly EmailAudienceResolver $audience,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $configuredSecret = trim((string) config('edugames.notifications.email.webhook_secret'));

        abort_if($configuredSecret === '', 404);

        $providedSecret = trim((string) $request->header('X-Webhook-Secret'));

        abort_unless($providedSecret !== '' && hash_equals($configuredSecret, $providedSecret), 403);

        $raw = $request->getContent();
        abort_if(strlen($raw) > 65536, 413);

        $payload = json_decode($raw, true);
        abort_unless(is_array($payload), 400);

        // Providers post either one event or a batch; both shapes are accepted.
        $events = array_is_list($payload) ? $payload : [$payload];
        $suppressed = 0;
        $senderBlocked = 0;
        $unattributed = 0;

        foreach ($events as $event) {
            if (! is_array($event)) {
                continue;
            }

            $name = strtolower(trim((string) ($event['event'] ?? $event['type'] ?? '')));
            $reason = self::SUPPRESSING_EVENTS[$name] ?? null;

            if ($reason === null) {
                continue;
            }

            // The bounce mailbox accepts mail from anyone, so the address a report
            // names proves nothing. Only the VERP token minted onto the envelope
            // sender at send time identifies a recipient this platform mailed, and
            // a report that carries none is dropped rather than trusted.
            $user = EmailBounceToken::resolve((string) ($event['token'] ?? ''));

            if (! $user instanceof User) {
                $unattributed++;

                continue;
            }

            $note = mb_substr(trim((string) ($event['reason'] ?? '')), 0, 255) ?: null;

            // Within the bounce family the event name cannot tell the two apart: a refusal of
            // our own sending reputation arrives as `blocked` from one provider and as a plain
            // 550 from the next, so the refusal text decides between them. It decides nothing
            // outside that family. A complaint is the recipient's own act, and an `invalid` is
            // the receiving side's verdict on the mailbox itself (5.1.1/5.1.2/5.1.10 at the
            // ingress), which quotes the connecting address as a matter of course; re-reading
            // either as our reputation would fail open on the boundary this list protects.
            if ($reason === EmailSuppression::REASON_BOUNCE && SenderReputationRefusal::matches($note)) {
                $reason = EmailSuppression::REASON_SENDER_BLOCKED;
                $senderBlocked++;
            } else {
                $suppressed++;
            }

            $this->audience->suppress((string) $user->email, $reason, $note);
        }

        // The address itself is the identifying value here, so only the counts
        // and the event names reach the log.
        Log::info('notifications.email.feedback_received', [
            'events' => count($events),
            'suppressed' => $suppressed,
            'sender_blocked' => $senderBlocked,
            'unattributed' => $unattributed,
        ]);

        // Louder than the line above on purpose: this is the only signal that the sending
        // host is on a receiving side's block list, and it suppresses nobody, so without
        // it a listing would show up as nothing at all.
        if ($senderBlocked > 0) {
            Log::warning('notifications.email.sender_reputation_refused', [
                'events' => $senderBlocked,
            ]);
        }

        return response()->json([
            'ok' => true,
            'suppressed' => $suppressed,
            'sender_blocked' => $senderBlocked,
            'unattributed' => $unattributed,
        ]);
    }
}
