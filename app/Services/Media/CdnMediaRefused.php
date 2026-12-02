<?php

namespace App\Services\Media;

use App\Support\SafeFailureReason;
use RuntimeException;

/**
 * A stored upload the CDN will never serve: blocked by moderation, infected, undecodable or
 * already deleted. It carries the client-facing reason and the CDN's own identifier so a
 * refusal the uploader disputes can be looked up, and never a moderation label or score.
 */
final class CdnMediaRefused extends RuntimeException implements SafeFailureReason
{
    public function __construct(
        public readonly string $reason,
        public readonly ?string $mediaUuid = null,
        public readonly ?string $kind = null,
    ) {
        parent::__construct('cdn_media_refused_'.$reason);
    }

    /**
     * The short code the uploader quotes to support. Eight characters of the CDN uuid identify
     * the object in the admin console without handing out a usable delivery path.
     */
    public function reference(): ?string
    {
        return $this->mediaUuid === null ? null : substr($this->mediaUuid, 0, 8);
    }

    public function safeReason(): string
    {
        return 'cdn_media_refused_'.$this->reason;
    }

    /**
     * The sentence the uploader reads. One mapping for every surface, so a refusal is worded the
     * same in the builder, the profile, a ticket, the blog and the library.
     */
    public function userMessage(): string
    {
        return self::messageFor($this->reason, $this->reference());
    }

    public static function messageFor(string $reason, ?string $reference): string
    {
        return match ($reason) {
            // Without a reference there is no code to quote, so the sentence does not ask for one.
            'blocked' => $reference === null
                ? __('uploads.image_blocked_no_reference')
                : __('uploads.image_blocked', ['ref' => $reference]),
            'infected' => __('uploads.image_infected'),
            default => __('uploads.image_encode_failed'),
        };
    }
}
