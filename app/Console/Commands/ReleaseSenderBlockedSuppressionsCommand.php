<?php

namespace App\Console\Commands;

use App\Models\EmailSuppression;
use App\Support\SenderReputationRefusal;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Releases suppressions recorded before the webhook could tell a refusal of this
 * host's sending reputation from a refusal of the recipient. Evidence in the row
 * decides: only a refusal quoting one of the configured sending addresses is
 * released, and only out of `bounce`. A `complaint` is the recipient's own act, an
 * `invalid` is the receiving side's verdict on the mailbox, and a `manual` is an
 * operator's decision, so none of the three is ours to overturn from a text match.
 * Reading `bounce` alone also makes the reverse exact: every row this command
 * released was `bounce`, so restoring that one value undoes the whole run.
 */
class ReleaseSenderBlockedSuppressionsCommand extends Command
{
    protected $signature = 'notifications:release-sender-blocked-suppressions {--apply}';

    protected $description = 'Re-mark suppressions whose refusal names our own sending host as non-suppressing.';

    public function handle(): int
    {
        $senders = SenderReputationRefusal::sendingIps();

        if ($senders === []) {
            $this->error('edugames.mail.sending_ips is empty: set MAIL_SENDING_IPS before running this.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');

        $this->line(sprintf(
            '%s sending addresses: %s',
            $apply ? 'apply' : 'dry run',
            implode(', ', $senders),
        ));

        $rows = EmailSuppression::query()
            ->where('reason', EmailSuppression::REASON_BOUNCE)
            ->whereNotNull('note')
            ->orderBy('id')
            ->get(['id', 'user_id', 'reason', 'note', 'suppressed_at']);

        // The note is provider prose, so the matcher runs in PHP rather than as a SQL
        // LIKE: one rule decides here and at the webhook, and they cannot drift.
        $matched = $rows->filter(fn (EmailSuppression $row): bool => SenderReputationRefusal::matches($row->note));

        foreach ($matched as $row) {
            $this->line(sprintf(
                'id=%d user_id=%s reason=%s suppressed_at=%s note=%s',
                (int) $row->getKey(),
                $row->user_id === null ? '-' : (string) $row->user_id,
                (string) $row->reason,
                $row->suppressed_at->toDateTimeString(),
                (string) $row->note,
            ));
        }

        $this->line(sprintf('candidates=%d of %d bounce rows with a refusal note', $matched->count(), $rows->count()));

        if (! $apply) {
            $this->line('Nothing was changed. Re-run with --apply to release these rows.');

            return self::SUCCESS;
        }

        $ids = $matched->map(fn (EmailSuppression $row): int => (int) $row->getKey())->all();

        if ($ids === []) {
            return self::SUCCESS;
        }

        // Re-marked, never deleted: the refusal and its evidence stay on the list, and the
        // new reason is both the release and the record of why the row stopped suppressing.
        // `suppressed_at` is the event time and drives retention, so only `updated_at` moves.
        $released = EmailSuppression::query()
            ->whereIn('id', $ids)
            ->update(['reason' => EmailSuppression::REASON_SENDER_BLOCKED]);

        Log::info('notifications.email.sender_blocked_released', [
            'released' => $released,
            'ids' => $ids,
        ]);

        $this->info(sprintf('released=%d', $released));

        return self::SUCCESS;
    }
}
