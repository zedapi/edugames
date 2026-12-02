<?php

namespace App\Listeners;

use App\Support\EmailBounceToken;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Address;

/**
 * Points the envelope sender at the mailbox the feedback handler owns, so a
 * bounce reaches the suppression list instead of a human inbox. DMARC is
 * published with aspf=s: an envelope sender off the From domain fails SPF
 * alignment, so a mismatch is skipped rather than applied.
 *
 * The recipient's own token is carried in the address (VERP) wherever one can
 * be minted, because that token is what later proves a delivery report is about
 * a message this platform actually sent.
 */
class ApplyMailReturnPath
{
    public function handle(MessageSending $event): void
    {
        // Read and removed before any early return below. A header left on a message this
        // listener declines to stamp would hand the recipient the token the webhook treats
        // as proof the platform mailed them.
        $carried = $this->takeCarriedToken($event);

        $returnPath = trim((string) config('mail.return_path.address', ''));

        if ($returnPath === '') {
            return;
        }

        $from = $event->message->getFrom()[0] ?? null;

        if (! $from instanceof Address) {
            return;
        }

        $domain = $this->domainOf($returnPath);

        if ($domain === '' || $domain !== $this->domainOf($from->getAddress())) {
            return;
        }

        $event->message->returnPath(new Address($this->verpOrPlain($returnPath, $event, $carried)));
    }

    /**
     * A token identifies one recipient, so it is only minted for a message that
     * has exactly one. Anything else keeps the plain mailbox and its bounces are
     * dropped by the webhook rather than attributed to a guess.
     *
     * A sender that already holds the recipient — the broadcast path holds the whole
     * `User` — carries the token in a header rather than making this re-derive it from
     * the address, which is one `users` lookup per message across a 33k run.
     */
    private function verpOrPlain(string $returnPath, MessageSending $event, ?string $carried): string
    {
        $to = $event->message->getTo();

        if (count($to) !== 1) {
            return $returnPath;
        }

        if ($carried !== null) {
            return EmailBounceToken::returnPathWithToken($returnPath, $carried) ?? $returnPath;
        }

        return EmailBounceToken::returnPath($returnPath, $to[0]->getAddress()) ?? $returnPath;
    }

    /**
     * Read once and removed: the token is an internal hand-off between the sender and
     * this listener, and a header that reached the recipient would hand them a value the
     * webhook treats as proof.
     */
    private function takeCarriedToken(MessageSending $event): ?string
    {
        $headers = $event->message->getHeaders();

        if (! $headers->has(EmailBounceToken::CARRIER_HEADER)) {
            return null;
        }

        $token = trim((string) $headers->get(EmailBounceToken::CARRIER_HEADER)?->getBodyAsString());
        $headers->remove(EmailBounceToken::CARRIER_HEADER);

        return $token === '' ? null : $token;
    }

    private function domainOf(string $email): string
    {
        $at = strrpos($email, '@');

        return $at === false ? '' : strtolower(substr($email, $at + 1));
    }
}
