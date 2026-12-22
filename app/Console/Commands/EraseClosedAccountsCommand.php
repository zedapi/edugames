<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Profile\AccountErasureService;
use App\Support\AccountDeletionWindow;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

class EraseClosedAccountsCommand extends Command
{
    protected $signature = 'profile:erase-closed-accounts
        {--apply : Erase the accounts (without this flag the command only reports what it would erase)}
        {--chunk=50 : Accounts read per pass}
        {--limit= : Stop after this many accounts}';

    protected $description = 'Erase the identity of accounts their holder closed more than the restore window ago (O-134). Reports by default; idempotent.';

    public function handle(): int
    {
        if (! AccountDeletionWindow::enabled()) {
            $this->warn('The deletion window is off; nothing is erased.');

            return self::SUCCESS;
        }

        if (AccountDeletionWindow::fingerprint('probe@example.test') === null) {
            $this->error('No fingerprint secret is configured; erasing now would hand every erased address a second gift.');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('apply');
        $chunk = max(1, min(500, (int) $this->option('chunk')));
        $limit = $this->option('limit') === null ? null : max(1, (int) $this->option('limit'));
        $cutoff = AccountDeletionWindow::closedBefore();
        $effectiveFrom = AccountDeletionWindow::effectiveFrom();

        if ($effectiveFrom === null) {
            // D-5: without the cut-off the selection is every account its holder ever closed,
            // and erasing those is an owner-approved change, never a sweep that runs on its own.
            if ($apply) {
                $this->error('No effective date is configured; erasing now would sweep every account closed before the window shipped.');

                return self::FAILURE;
            }

            $this->warn('No effective date is configured: the preview below ignores it, and --apply refuses.');
        }

        $query = User::onlyTrashed()
            ->whereNotNull('self_erased_at')
            ->whereNull('identity_erased_at')
            ->where('deleted_at', '<=', $cutoff);

        if ($effectiveFrom !== null) {
            // Accounts closed before the window was published were deleted under the old,
            // irreversible promise: erasing them is a mass change the owner approves, not a
            // sweep that runs on its own.
            $query->where('deleted_at', '>=', $effectiveFrom);
        }

        $seen = 0;
        $erased = 0;
        $failed = 0;

        $query->orderBy('id')->chunkById($chunk, function (Collection $users) use ($apply, $limit, &$seen, &$erased, &$failed): bool {
            foreach ($users as $user) {
                if ($limit !== null && $seen >= $limit) {
                    return false;
                }

                $seen++;

                if (! $apply) {
                    $this->line(sprintf('would erase #%d (closed %s)', $user->getKey(), (string) $user->deleted_at));

                    continue;
                }

                try {
                    app(AccountErasureService::class)->erase($user);
                    $erased++;
                } catch (Throwable $exception) {
                    $failed++;
                    report($exception);
                    $this->error(sprintf('#%d could not be erased: %s', $user->getKey(), $exception->getMessage()));
                }
            }

            return true;
        });

        $this->info(sprintf(
            '%s: %d account(s) past the %d-day window, %d erased, %d failed.',
            $apply ? 'Erased' : 'Preview',
            $seen,
            AccountDeletionWindow::windowDays(),
            $erased,
            $failed,
        ));

        if ($apply) {
            Log::info('profile.erase_closed_accounts', [
                'seen' => $seen,
                'erased' => $erased,
                'failed' => $failed,
            ]);
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
