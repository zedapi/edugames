<?php

namespace App\Services\Profile;

use App\Exceptions\AccountNoLongerErasableException;
use App\Models\AdminAuditLog;
use App\Models\PaymentReceipt;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use App\Support\AccountDeletionWindow;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * O-134: when the restore window ends, the account's identity is erased for good. The row stays —
 * eight RESTRICT keys reach `users` and the payments, consents and support history are kept — so
 * erasure means overwriting what identifies the holder, not deleting the record.
 */
class AccountErasureService
{
    public function __construct(
        private readonly AccountDeletionService $deletions,
        private readonly AdminAuditLogService $audit,
    ) {}

    /**
     * @return array<string, bool> the account's closed-window facts, for the caller's log line
     */
    public function erase(User $user, ?CarbonInterface $closedBefore = null): array
    {
        $userId = (int) $user->getKey();

        if ($userId < 1 || ! $user->trashed() || $user->self_erased_at === null) {
            throw new RuntimeException('Only a closed account its own holder deleted may be erased.');
        }

        if ($user->identity_erased_at !== null) {
            throw new RuntimeException('This account was already erased.');
        }

        if ((string) config('edugames.account_deletion.fingerprint_secret', '') === '') {
            // Fail closed: without the secret the fingerprint would be unmatchable, and the
            // erasure would hand the address a second one-time gift.
            throw new RuntimeException('No fingerprint secret is configured; the erasure wrote nothing.');
        }

        $mediaAssetIds = [];
        $giftSpent = false;

        DB::transaction(function () use ($userId, $closedBefore, &$giftSpent, &$mediaAssetIds): void {
            // Every fact the caller selected on is re-read under the lock, its window cutoff
            // included, and the address is taken from the locked row: a restore committing in
            // between — with or without a fresh close behind it — would otherwise be
            // overwritten and a live account erased with the identity the chunk read saw.
            $locked = User::query()
                ->withTrashed()
                ->whereKey($userId)
                ->lockForUpdate()
                ->first(['id', 'email', 'deleted_at', 'self_erased_at', 'identity_erased_at']);

            if ($locked === null
                || $locked->deleted_at === null
                || $locked->self_erased_at === null
                || $locked->identity_erased_at !== null
                || ($closedBefore !== null && $locked->deleted_at->greaterThan($closedBefore))) {
                throw new AccountNoLongerErasableException;
            }

            $fingerprint = AccountDeletionWindow::fingerprint(strtolower(trim((string) $locked->getAttribute('email'))));

            if ($fingerprint === null) {
                throw new RuntimeException('No fingerprint secret is configured; the erasure wrote nothing.');
            }

            $giftSpent = $this->lifetimeAllowanceSpent($userId);
            $mediaAssetIds = $this->deletions->purgeDeferredContent($userId);
            $this->rememberGiftAddress($fingerprint, $giftSpent);
            $this->clearPaymentTraces($userId);
            $this->redactIdentityAuditValues($userId);

            User::query()->withTrashed()->whereKey($userId)->update([
                'name' => 'erased',
                'email' => sprintf('erased+%d@users.invalid', $userId),
                'username' => null,
                // Random characters, never random bytes: bcrypt refuses a NUL byte.
                'password' => bcrypt(Str::random(64)),
                'remember_token' => null,
                'email_verified_at' => null,
                'locale' => null,
                'last_login_at' => null,
                'password_changed_at' => null,
                'referral_code' => null,
                'identity_erased_at' => now(),
            ]);
        });

        $this->deletions->purgeMediaAssets($mediaAssetIds, $userId);
        $this->deleteReceiptFiles($userId);
        $this->deletions->flushCaches($userId);

        // No actor: the sweep runs on a schedule. The target stays linked, because support needs
        // to see what happened to the account, and the row it points at no longer names anyone.
        $this->audit->record(
            null,
            $user,
            'user.erased',
            __('admin.audit.summaries.user_erased'),
            context: ['gift_spent' => $giftSpent],
        );

        Log::info('profile.account_erased', [
            'user_id' => $userId,
            'gift_spent' => $giftSpent,
            'media_assets' => count($mediaAssetIds),
        ]);

        return ['gift_spent' => $giftSpent];
    }

    private function redactIdentityAuditValues(int $userId): void
    {
        $redact = static function (mixed $values): ?array {
            if (! is_array($values)) {
                return null;
            }

            foreach (['name', 'username', 'email'] as $field) {
                if (isset($values[$field])) {
                    $values[$field] = null;
                }
            }

            return $values;
        };

        AdminAuditLog::query()
            ->where('target_user_id', $userId)
            ->where('action', 'user.identity_changed')
            ->get()
            ->each(function (AdminAuditLog $log) use ($redact): void {
                $log->timestamps = false;
                $log->forceFill(['before' => $redact($log->before), 'after' => $redact($log->after)])->save();
            });
    }

    /**
     * The one fact the fingerprint carries: whether this address already had its one-time gift.
     * `gift_spent` only ever turns on — an address that took the gift, was erased, registered
     * again, took nothing and was erased again must not fall back to a fresh gift.
     */
    private function rememberGiftAddress(string $fingerprint, bool $giftSpent): void
    {
        if (! Schema::hasTable('gift_address_fingerprints')) {
            // Fail closed with the missing secret above: an erasure that destroys the identity
            // without recording the address hands it a second one-time gift.
            throw new RuntimeException('The gift fingerprint table is missing; the erasure wrote nothing.');
        }

        $keyVersion = AccountDeletionWindow::keyVersion();

        // The unique key arbitrates, so two erasures of one address cannot deadlock on a gap
        // lock; gift_spent only ever turns on, so the second write cannot clear the first.
        DB::table('gift_address_fingerprints')->insertOrIgnore([
            'email_fingerprint' => $fingerprint,
            'key_version' => $keyVersion,
            'gift_spent' => $giftSpent,
            'erased_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $update = [
            'erased_at' => now(),
            'updated_at' => now(),
        ];

        if ($giftSpent) {
            $update['gift_spent'] = true;
        }

        DB::table('gift_address_fingerprints')
            ->where('email_fingerprint', $fingerprint)
            ->where('key_version', $keyVersion)
            ->update($update);
    }

    private function lifetimeAllowanceSpent(int $userId): bool
    {
        if (! Schema::hasTable('feature_usages') || ! Schema::hasTable('plan_features')) {
            return false;
        }

        return DB::table('feature_usages')
            ->join('subscriptions', 'subscriptions.id', '=', 'feature_usages.subscription_id')
            ->join('plan_features', function ($join): void {
                $join->on('plan_features.plan_id', '=', 'subscriptions.plan_id')
                    ->on('plan_features.feature_key', '=', 'feature_usages.feature_key');
            })
            ->where('feature_usages.user_id', $userId)
            ->where('plan_features.period', 'lifetime')
            ->where(fn ($spent) => $spent
                ->where('feature_usages.used_count', '>', 0)
                ->orWhere('feature_usages.credits_used', '>', 0))
            ->exists();
    }

    /**
     * D-4 keeps the amount, the date and the document number. The caller's IP and the geo
     * context it was read with are neither, on the payment or on the intent that opened it.
     */
    private function clearPaymentTraces(int $userId): void
    {
        foreach (['payments', 'payment_intents'] as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'client_ip')) {
                continue;
            }

            $values = ['client_ip' => null];

            if (Schema::hasColumn($table, 'geoip_context')) {
                $values['geoip_context'] = null;
            }

            DB::table($table)->where('user_id', $userId)->update($values);
        }
    }

    /**
     * The rendered receipt names the buyer, so the file goes. The row stays as the payment's
     * own evidence, and a re-render after erasure carries no buyer at all.
     */
    private function deleteReceiptFiles(int $userId): void
    {
        if (! Schema::hasTable('payment_receipts') || ! Schema::hasTable('payments')) {
            return;
        }

        PaymentReceipt::query()
            ->whereIn('payment_id', DB::table('payments')->where('user_id', $userId)->select('id'))
            ->get()
            ->each(function (PaymentReceipt $receipt): void {
                try {
                    Storage::disk((string) $receipt->disk)->delete((string) $receipt->path);
                } catch (Throwable $exception) {
                    Log::warning('profile.account_erasure_receipt_file_failed', [
                        'receipt_id' => (int) $receipt->getKey(),
                        'exception' => $exception::class,
                    ]);
                }
            });
    }
}
