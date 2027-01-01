<?php

namespace App\Services\Organizations;

use App\Enums\OrganizationRole;
use App\Mail\Organizations\OrganizationEventMail;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Support\Localization;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * One params array feeds both `message` and `message_key`, and `:actor` always
 * carries the acting person's name — never an e-mail address. Events that §13 marks
 * as e-mail also queue one, so the in-app entry and the mail never diverge.
 */
class OrganizationNotificationService
{
    public function seatActivated(User $target, Organization $organization, ?User $actor = null): void
    {
        $this->send($target, $organization, $actor, 'seat_activated', 'success', '/dashboard/organization', email: true);
    }

    public function seatSuspended(User $target, Organization $organization, ?User $actor = null): void
    {
        $this->send($target, $organization, $actor, 'seat_suspended', 'warning', '/dashboard', email: true);
    }

    public function seatRemoved(User $target, Organization $organization, ?User $actor = null): void
    {
        $this->send($target, $organization, $actor, 'seat_removed', 'warning', '/pricing', email: true);
    }

    public function seatReserved(User $target, Organization $organization, ?User $actor, string $date): void
    {
        $this->send($target, $organization, $actor, 'seat_reserved', 'success', '/dashboard', email: true, extra: ['date' => $date]);
    }

    public function licenceEnded(User $target, Organization $organization): void
    {
        $this->send($target, $organization, null, 'licence_ended', 'warning', '/dashboard', email: true);
    }

    public function licenceRefunded(User $target, Organization $organization): void
    {
        $this->send($target, $organization, null, 'licence_refunded', 'warning', '/dashboard', email: true);
    }

    public function joinRefused(User $requester, Organization $organization, ?User $actor = null): void
    {
        $this->send($requester, $organization, $actor, 'join_refused', 'warning', '/dashboard', email: true);
    }

    /**
     * On the site only: the text names the addresses, and an address never enters the queue.
     */
    public function invitesWithdrawn(User $admin, Organization $organization, string $addresses): void
    {
        $this->send($admin, $organization, null, 'invites_withdrawn', 'warning', '/dashboard/organization/members', extra: [
            'emails' => $addresses,
        ]);
    }

    public function joinRequested(User $admin, Organization $organization, User $requester): void
    {
        $this->send($admin, $organization, $requester, 'join_request', 'info', '/dashboard/organization/members');
    }

    /**
     * A licence expiry releases every seat at once, so the administrator is told
     * what that costs: how many sets across how many teachers stop being editable
     * (O-77(d), O-98). With nothing to freeze the copy stays the one already
     * published, rather than naming a zero.
     */
    public function licenceExpiring(
        User $admin,
        Organization $organization,
        int $days,
        int $sets = 0,
        int $teachers = 0,
    ): void {
        $extra = ['days' => $days];

        if ($sets > 0) {
            $extra['sets'] = $sets;
            $extra['teachers'] = $teachers;
        }

        $this->send(
            $admin,
            $organization,
            null,
            $sets > 0 ? 'licence_expiring_freeze' : 'licence_expiring',
            'warning',
            '/dashboard/organization/billing',
            email: true,
            extra: $extra,
        );
    }

    public function invoiceIssued(User $admin, Organization $organization, string $number): void
    {
        $this->send($admin, $organization, null, 'invoice_issued', 'info', '/dashboard/organization/billing', email: true, extra: [
            'number' => $number,
        ]);
    }

    public function invoicePaid(User $admin, Organization $organization, string $number): void
    {
        $this->send($admin, $organization, null, 'invoice_paid', 'success', '/dashboard/organization/billing', email: true, extra: [
            'number' => $number,
        ]);
    }

    public function invoiceOverdue(User $admin, Organization $organization, string $number): void
    {
        $this->send($admin, $organization, null, 'invoice_overdue', 'warning', '/dashboard/organization/billing', extra: [
            'number' => $number,
        ]);
    }

    public function seatReassignLimit(User $admin, Organization $organization, int $used, int $limit): void
    {
        $this->send($admin, $organization, null, 'seat_reassign_limit', 'warning', '/dashboard/organization/members', extra: [
            'used' => $used,
            'limit' => $limit,
        ]);
    }

    public function sharedAccountFlagged(User $admin, Organization $organization, string $member): void
    {
        $this->send($admin, $organization, null, 'shared_account', 'warning', '/dashboard/organization/members', extra: [
            'member' => $member,
        ]);
    }

    /**
     * Every manager of an organization, for the events addressed to "org admins".
     *
     * @return Collection<int, User>
     */
    public function managers(Organization $organization): Collection
    {
        return User::query()
            ->whereIn('id', OrganizationMember::query()
                ->select('user_id')
                ->where('organization_id', $organization->getKey())
                ->whereIn('role', OrganizationRole::managerValues()))
            ->get();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function send(
        User $target,
        Organization $organization,
        ?User $actor,
        string $key,
        string $type,
        string $path,
        bool $email = false,
        array $extra = [],
    ): void {
        if ($organization->isClosed()) {
            return;
        }

        if (str_starts_with($path, '/dashboard/organization')) {
            $path .= '?organization='.$organization->uuid;
        }

        $locale = $target->preferredLocale();
        $messageKey = 'organization.notifications.'.$key;

        $params = $extra + [
            'actor' => $this->actorName($actor, $locale),
            'organization' => $organization->name,
            'name' => trim((string) ($target->name ?: $target->username ?: '')),
            'thanks' => __('notifications.common.thanks_service', [], $locale),
        ];

        $now = now();

        $notification = Notification::query()->create([
            'sender_type' => $actor instanceof User ? User::class : Notification::SENDER_TYPE_SYSTEM,
            'sender_id' => $actor?->getKey(),
            'type' => $type,
            'title' => __($messageKey.'_title', [], $locale),
            'message' => __($messageKey, $params, $locale),
            'message_key' => $messageKey,
            'params' => $params,
            'link' => Localization::appAbsoluteUrl(Localization::path($path, $locale)),
            'created_at' => $now,
        ]);

        NotificationRecipient::query()->create([
            'notification_id' => $notification->getKey(),
            'user_id' => $target->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if ($email && filled($target->email)) {
            // Callers dispatch this inside an open transaction and `after_commit` is
            // false on every connection, so a rolled-back seat change would otherwise
            // still deliver mail about it.
            Mail::to($target->email)->queue(
                (new OrganizationEventMail($target, $key, $params, $path))->afterCommit()
            );
        }
    }

    private function actorName(?User $actor, string $locale): string
    {
        if (! $actor instanceof User) {
            return __('notifications.senders.system', [], $locale);
        }

        return trim((string) ($actor->name ?: $actor->username ?: __('notifications.senders.admin', [], $locale)));
    }
}
