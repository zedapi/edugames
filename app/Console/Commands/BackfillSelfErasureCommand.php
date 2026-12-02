<?php

namespace App\Console\Commands;

use App\Models\AdminAuditLog;
use App\Models\User;
use App\Models\UserAuditLog;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class BackfillSelfErasureCommand extends Command
{
    public const SELF_DELETION_ACTION = 'profile.account.deleted';

    public const ADMIN_ACTIONS = ['user.deleted', 'user.restored'];

    private const PROVEN = 'proven';

    private const ADMIN = 'admin';

    private const UNPROVEN = 'unproven';

    protected $signature = 'users:backfill-self-erasure
        {--apply : Write self_erased_at for the proven accounts (without this flag the command only reports)}
        {--chunk=500 : Accounts read per pass}';

    protected $description = 'Mark deleted accounts whose own deletion an audit row proves as self-erased, so an admin cannot restore them (O-163). Reports by default; idempotent.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $chunk = max(1, min(2000, (int) $this->option('chunk')));
        $proven = [];
        $admin = [];
        $unprovenGoogle = [];
        $unprovenOther = [];
        $marked = 0;

        User::onlyTrashed()
            ->whereNull('self_erased_at')
            ->select(['id', 'registered_via', 'deleted_at'])
            ->chunkById($chunk, function (Collection $users) use ($apply, &$proven, &$admin, &$unprovenGoogle, &$unprovenOther, &$marked): void {
                $ids = $users->modelKeys();

                $selfRows = UserAuditLog::query()
                    ->whereIn('user_id', $ids)
                    ->where('action', self::SELF_DELETION_ACTION)
                    ->get(['user_id', 'actor_user_id', 'created_at'])
                    ->groupBy('user_id');

                $adminRows = AdminAuditLog::query()
                    ->whereIn('target_user_id', $ids)
                    ->whereIn('action', self::ADMIN_ACTIONS)
                    ->get(['target_user_id', 'action', 'created_at'])
                    ->groupBy('target_user_id');

                $chunkProven = [];

                foreach ($users as $user) {
                    $id = (int) $user->getKey();
                    $verdict = $this->classify($user, $selfRows->get($id, collect()), $adminRows->get($id, collect()));

                    if ($verdict === self::PROVEN) {
                        $chunkProven[] = $id;
                    } elseif ($verdict === self::ADMIN) {
                        $admin[] = $id;
                    } elseif ((string) $user->registered_via === 'google') {
                        $unprovenGoogle[] = $id;
                    } else {
                        $unprovenOther[] = $id;
                    }
                }

                $proven = [...$proven, ...$chunkProven];

                if ($apply && $chunkProven !== []) {
                    $marked += User::onlyTrashed()
                        ->whereKey($chunkProven)
                        ->whereNull('self_erased_at')
                        ->toBase()
                        ->update(['self_erased_at' => DB::raw('deleted_at')]);
                }
            });

        $this->components->twoColumnDetail('Mode', $apply ? 'apply' : 'report only');
        $this->components->twoColumnDetail('Proven self-deletions', (string) count($proven));
        $this->components->twoColumnDetail('Deleted by an admin (never marked)', (string) count($admin));
        $this->components->twoColumnDetail('Unproven, Google sign-up', (string) count($unprovenGoogle));
        $this->components->twoColumnDetail('Unproven, other sign-up', (string) count($unprovenOther));

        if ($apply) {
            $this->components->twoColumnDetail('Marked now', (string) $marked);
            Log::info('users.self_erasure_backfilled', ['marked' => $marked, 'proven' => count($proven)]);
        }

        $this->line('Proven ids: '.implode(',', $proven));
        $this->line('Unproven Google ids: '.implode(',', $unprovenGoogle));
        $this->line('Unproven other ids: '.implode(',', $unprovenOther));

        return self::SUCCESS;
    }

    private function classify(User $user, Collection $selfRows, Collection $adminRows): string
    {
        $userId = (int) $user->getKey();
        $own = $selfRows->filter(fn (UserAuditLog $row): bool => (int) $row->actor_user_id === $userId);
        $impersonated = $selfRows->reject(fn (UserAuditLog $row): bool => (int) $row->actor_user_id === $userId);
        $ownAt = $own->map(fn (UserAuditLog $row): int => Carbon::parse($row->created_at)->getTimestamp())->max();

        if ($ownAt !== null) {
            $deletedAt = $user->deleted_at?->getTimestamp();
            $laterAdmin = $adminRows->contains(fn (AdminAuditLog $row): bool => Carbon::parse($row->created_at)->getTimestamp() >= $ownAt);
            $laterImpersonated = $impersonated->contains(fn (UserAuditLog $row): bool => Carbon::parse($row->created_at)->getTimestamp() >= $ownAt);

            if ($deletedAt !== null && $deletedAt >= $ownAt && ! $laterAdmin && ! $laterImpersonated) {
                return self::PROVEN;
            }
        }

        if ($impersonated->isNotEmpty() || $adminRows->contains(fn (AdminAuditLog $row): bool => $row->action === 'user.deleted')) {
            return self::ADMIN;
        }

        return self::UNPROVEN;
    }
}
