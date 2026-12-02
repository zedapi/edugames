<?php

namespace App\Support;

/**
 * Tells a refusal aimed at this platform's sending host apart from one aimed at the
 * recipient. The receiving side quotes the connecting address when it is our
 * reputation it refuses — `messages from [1.2.3.4] weren't sent`, a postmaster case
 * URL keyed on `i=ip&v=1.2.3.4` — while an organisation-policy rejection names only
 * the recipient. The first clears once we are delisted and must never remove a user.
 *
 * Only full IPv4 addresses are honoured, never a network prefix: a prefix also
 * matches a receiving server that happens to sit in the same range, which would read
 * a genuine recipient refusal as our own. A value that is not an address is dropped
 * rather than matched loosely, so a mis-set config reclassifies nothing.
 */
class SenderReputationRefusal
{
    public static function matches(?string $refusal): bool
    {
        $text = trim((string) $refusal);

        if ($text === '') {
            return false;
        }

        foreach (self::sendingIps() as $sender) {
            // Bounded on both sides, so a longer address this one merely prefixes --
            // `144.76.201.780`, `1144.76.201.78` -- is not read as ours. A trailing dot
            // is allowed through: the address ends many a provider's sentence.
            $pattern = '/(?<![\d.])'.preg_quote($sender, '/').'(?!\d)(?!\.\d)/';

            if (preg_match($pattern, $text) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    public static function sendingIps(): array
    {
        $configured = config('edugames.mail.sending_ips', []);

        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }

        if (! is_array($configured)) {
            return [];
        }

        $senders = [];

        foreach ($configured as $sender) {
            $value = trim((string) $sender);

            if (filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $senders[] = $value;
            }
        }

        return array_values(array_unique($senders));
    }
}
