<?php

namespace App\Console\Commands;

use App\Enums\MailSendResult;
use App\Models\EmailVerificationReminder;
use App\Models\User;
use App\Services\Auth\VerificationReminderMailService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SendVerificationRemindersCommand extends Command
{
    protected $signature = 'auth:send-verification-reminders {--limit=} {--dry-run}';

    protected $description = 'Remind unverified e-mail signups to finish verifying, once a day after signup and once again after three days.';

    private const POOL_FACTOR = 4;

    private const POOL_CEILING = 500;

    public function handle(VerificationReminderMailService $mail): int
    {
        $settings = (array) config('edugames.auth.verification_reminder', []);
        $configuredLimit = max(1, (int) ($settings['per_run_limit'] ?? 50));
        // A manual --limit may only tighten the configured cap: a larger burst is a
        // reviewable config change, not a console argument outside withoutOverlapping.
        $requested = $this->option('limit');
        $limit = ($requested === null || $requested === '')
            ? $configuredLimit
            : max(1, min((int) $requested, $configuredLimit));
        $maxAgeHours = (int) ($settings['max_age_hours'] ?? 168);
        $dryRun = (bool) $this->option('dry-run');

        $stages = [
            EmailVerificationReminder::STAGE_FIRST => (int) ($settings['first_after_hours'] ?? 24),
            EmailVerificationReminder::STAGE_SECOND => (int) ($settings['second_after_hours'] ?? 72),
        ];

        $sent = 0;
        $refused = 0;
        $failed = 0;
        $lost = 0;

        $gapHours = max(1, $stages[EmailVerificationReminder::STAGE_SECOND] - $stages[EmailVerificationReminder::STAGE_FIRST]);

        foreach ($stages as $stage => $afterHours) {
            foreach ($this->candidates($stage, $afterHours, $maxAgeHours, $gapHours)->limit(min($limit * self::POOL_FACTOR, self::POOL_CEILING))->get() as $user) {
                if ($sent >= $limit) {
                    break 2;
                }

                $reason = $mail->refusalReason($user);

                if ($dryRun) {
                    $this->line($reason === null
                        ? sprintf('would send user_id=%d stage=%d', $user->getKey(), $stage)
                        : sprintf('would skip user_id=%d stage=%d reason=%s', $user->getKey(), $stage, $reason));

                    $reason === null ? $sent++ : $refused++;

                    continue;
                }

                // Claim before the send so a permanently unsendable address stops
                // re-entering the oldest-first queue (DB-01). The claim survives a
                // refusal with outcome=refused; only a successful send marks
                // outcome=sent, which is what unlocks stage 2 (SR-02).
                if (! $this->claim($user, $stage)) {
                    $lost++;

                    continue;
                }

                if ($reason !== null) {
                    $this->markOutcome($user, $stage, EmailVerificationReminder::OUTCOME_REFUSED);
                    $refused++;
                    $this->line(sprintf('skip user_id=%d stage=%d reason=%s', $user->getKey(), $stage, $reason));

                    continue;
                }

                $result = $mail->send($user, $stage);

                if ($result === MailSendResult::Sent) {
                    $this->markOutcome($user, $stage, EmailVerificationReminder::OUTCOME_SENT);
                    $sent++;

                    continue;
                }

                if ($result === MailSendResult::Failed) {
                    $this->release($user, $stage);
                    $failed++;

                    continue;
                }

                $this->markOutcome($user, $stage, EmailVerificationReminder::OUTCOME_REFUSED);
                $refused++;
            }
        }

        $summary = [
            'sent' => $sent,
            'refused' => $refused,
            'failed' => $failed,
            'claimed_elsewhere' => $lost,
            'dry_run' => $dryRun,
        ];

        if (! $dryRun) {
            Log::info('auth.verification_reminders.run', $summary);
        }

        $this->line(sprintf(
            '%ssent=%d refused=%d failed=%d claimed_elsewhere=%d',
            $dryRun ? 'dry run: ' : '',
            $sent,
            $refused,
            $failed,
            $lost,
        ));

        return self::SUCCESS;
    }

    private function claim(User $user, int $stage): bool
    {
        $now = now();

        return DB::table('email_verification_reminders')->insertOrIgnore([
            [
                'user_id' => (int) $user->getKey(),
                'stage' => $stage,
                'outcome' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]) === 1;
    }

    private function markOutcome(User $user, int $stage, string $outcome): void
    {
        EmailVerificationReminder::query()
            ->where('user_id', $user->getKey())
            ->where('stage', $stage)
            ->update([
                'outcome' => $outcome,
                'updated_at' => now(),
            ]);
    }

    private function release(User $user, int $stage): void
    {
        EmailVerificationReminder::query()
            ->where('user_id', $user->getKey())
            ->where('stage', $stage)
            ->delete();
    }

    /**
     * @return Builder<User>
     */
    private function candidates(int $stage, int $afterHours, int $maxAgeHours, int $gapHours): Builder
    {
        $query = User::query()
            ->where('registered_via', 'email')
            ->whereNull('email_verified_at')
            ->whereNull('self_erased_at')
            ->where('is_ban', false)
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->where('created_at', '<=', now()->subHours($afterHours))
            ->where('created_at', '>=', now()->subHours($maxAgeHours))
            ->whereDoesntHave('verificationReminders', function (Builder $reminders) use ($stage): void {
                $reminders->where('stage', $stage);
            })
            ->orderBy('created_at');

        // The gap, not the loop order, is what keeps the two mails apart: an account old
        // enough for both stages would otherwise take them in one run. Stage 2 also
        // requires a successful stage-1 send — a refused claim must not unlock the
        // "last reminder" copy as the recipient's first mail.
        if ($stage === EmailVerificationReminder::STAGE_SECOND) {
            $query->whereHas('verificationReminders', function (Builder $reminders) use ($gapHours): void {
                $reminders->where('stage', EmailVerificationReminder::STAGE_FIRST)
                    ->where('outcome', EmailVerificationReminder::OUTCOME_SENT)
                    ->where('created_at', '<=', now()->subHours($gapHours));
            });
        }

        return $query;
    }
}
