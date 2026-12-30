<?php

namespace App\Jobs;

use App\Mail\Organizations\OrganizationInviteMail;
use App\Models\OrganizationInvite;
use App\Services\Mail\EmailDomainGuard;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class SendOrganizationInviteEmailJob implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    public function __construct(
        private readonly int $inviteId,
        private readonly string $token,
        private readonly ?string $locale = null,
    ) {}

    public function handle(EmailDomainGuard $domainGuard): void
    {
        $invite = OrganizationInvite::query()
            ->with('organization')
            ->find($this->inviteId);

        if (! $invite instanceof OrganizationInvite || $invite->email === null) {
            return;
        }

        if ($invite->status !== OrganizationInvite::STATUS_PENDING || $invite->organization?->isSuspended() !== false) {
            return;
        }

        if ($domainGuard->isBlocked((string) $invite->email)) {
            $invite->forceFill(['mail_blocked_at' => now()])->save();

            Log::info('organization.invite.blocked', [
                'organization_id' => (int) $invite->organization_id,
                'invite_id' => (int) $invite->getKey(),
            ]);

            return;
        }

        Mail::to($invite->email)->send(new OrganizationInviteMail($invite, $this->token, $this->locale));

        Log::info('organization.invite.sent', [
            'organization_id' => (int) $invite->organization_id,
            'invite_id' => (int) $invite->getKey(),
        ]);
    }
}
