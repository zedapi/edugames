<?php

namespace App\Console\Commands;

use App\Models\Profile;
use App\Services\Auth\GooglePlaceholderAvatarDetector;
use App\Services\Auth\GoogleProfileAvatarService;
use App\Services\Profile\ProfileAvatarService;
use App\Support\GoogleAvatarUrl;
use App\Support\SafeExternalFailure;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class CleanUpGoogleAvatarsCommand extends Command
{
    public const OUTCOME_CURRENT = 'current';

    public const OUTCOME_REPLACED = 'replaced';

    public const OUTCOME_PLACEHOLDER_REMOVED = 'placeholder_removed';

    public const OUTCOME_DEAD = 'dead';

    public const OUTCOME_FAILED = 'failed';

    public const OUTCOME_RATE_LIMITED = 'rate_limited';

    public const OUTCOME_BLOCKED = 'blocked';

    public const OUTCOME_CHANGED = 'changed';

    private const STOPPING_OUTCOMES = [self::OUTCOME_RATE_LIMITED, self::OUTCOME_BLOCKED];

    private const DEAD_STATUSES = [400, 404, 410];

    protected $signature = 'avatars:google-cleanup
        {--limit=0 : Stop after this many profiles; 0 means all of them}
        {--sleep-ms=200 : Pause between Google requests}
        {--ledger= : Write the run ledger to this path instead of storage/logs}
        {--after-id=0 : Start after this profile id, to step past a profile Google keeps refusing}
        {--apply : Replace low-resolution Google avatars and remove Google placeholders}';

    protected $description = 'Report (or fix with --apply) Google avatars imported at 96px and Google letter/silhouette placeholders.';

    public function handle(
        GoogleProfileAvatarService $google,
        GooglePlaceholderAvatarDetector $detector,
        ProfileAvatarService $avatars,
    ): int {
        $apply = (bool) $this->option('apply');
        $limit = max(0, (int) $this->option('limit'));
        $sleepMicroseconds = max(0, (int) $this->option('sleep-ms')) * 1000;
        $counts = array_fill_keys([
            self::OUTCOME_CURRENT,
            self::OUTCOME_REPLACED,
            self::OUTCOME_PLACEHOLDER_REMOVED,
            self::OUTCOME_DEAD,
            self::OUTCOME_FAILED,
            self::OUTCOME_RATE_LIMITED,
            self::OUTCOME_BLOCKED,
            self::OUTCOME_CHANGED,
        ], 0);
        $ledger = (string) ($this->option('ledger') ?: storage_path('logs/avatar-cleanup-'.now()->format('Ymd-His').($apply ? '' : '-report').'.tsv'));
        $handle = fopen($ledger, 'ab');

        if ($handle === false) {
            $this->components->error('Cannot open '.$ledger);

            return self::FAILURE;
        }

        chmod($ledger, 0640);
        fwrite($handle, "profile_id\tuser_id\tmedia_asset_id\tcdn_uuid\toutcome\tsource_picture\n");

        $processed = 0;

        foreach ($this->candidates()->where('id', '>', max(0, (int) $this->option('after-id')))->lazyById(100) as $profile) {
            if ($limit > 0 && $processed >= $limit) {
                break;
            }

            $processed++;
            $outcome = $this->process($profile, $apply, $google, $detector, $avatars, $sleepMicroseconds);
            $counts[$outcome]++;

            $avatar = $profile->avatar;
            $metadata = is_array($avatar?->metadata) ? $avatar->metadata : [];
            fwrite($handle, implode("\t", [
                $profile->getKey(),
                $profile->user_id,
                $avatar?->getKey(),
                (string) data_get($metadata, 'cdn.uuid', ''),
                $outcome,
                (string) ($metadata['source_picture'] ?? ''),
            ])."\n");

            if (in_array($outcome, self::STOPPING_OUTCOMES, true)) {
                break;
            }
        }

        fclose($handle);

        $this->components->twoColumnDetail('Mode', $apply ? 'apply' : 'report only');
        $this->components->twoColumnDetail('Profiles examined', (string) $processed);

        foreach ($counts as $outcome => $count) {
            $this->components->twoColumnDetail(Str::headline($outcome), (string) $count);
        }

        $this->components->twoColumnDetail('Ledger', $ledger);

        if ($counts[self::OUTCOME_RATE_LIMITED] + $counts[self::OUTCOME_BLOCKED] > 0) {
            $this->components->warn('Google refused the run; run the command again later to continue.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }

    /**
     * @return Builder<Profile>
     */
    private function candidates(): Builder
    {
        return Profile::query()
            ->whereNull('google_avatar_imported_at')
            ->whereNotNull('avatar_media_id')
            ->whereHas('user')
            ->whereHas('avatar', fn (Builder $avatar): Builder => $avatar
                ->where('kind', 'avatar')
                ->where('metadata->source', 'google'))
            ->with(['avatar', 'user']);
    }

    private function process(
        Profile $profile,
        bool $apply,
        GoogleProfileAvatarService $google,
        GooglePlaceholderAvatarDetector $detector,
        ProfileAvatarService $avatars,
        int $sleepMicroseconds,
    ): string {
        $metadata = is_array($profile->avatar?->metadata) ? $profile->avatar->metadata : [];
        $pictureUrl = trim((string) ($metadata['source_picture'] ?? ''));
        $examinedAvatarId = (int) $profile->avatar_media_id;

        if ((int) ($metadata['source_size'] ?? 0) >= GoogleAvatarUrl::FETCH_SIZE) {
            return $this->settle($profile, $apply, self::OUTCOME_CURRENT);
        }

        if (! GoogleAvatarUrl::isGoogleHosted($pictureUrl)) {
            return $this->settle($profile, $apply, self::OUTCOME_DEAD);
        }

        try {
            if ($sleepMicroseconds > 0) {
                usleep($sleepMicroseconds);
            }

            $picture = $google->fetch($pictureUrl);

            if ($picture === null) {
                return $this->settle($profile, $apply, self::OUTCOME_DEAD);
            }

            if ($picture['status'] === 429) {
                return self::OUTCOME_RATE_LIMITED;
            }

            if ($picture['status'] >= 500) {
                return self::OUTCOME_FAILED;
            }

            if (in_array($picture['status'], self::DEAD_STATUSES, true)) {
                return $this->settle($profile, $apply, self::OUTCOME_DEAD);
            }

            if ($picture['status'] >= 400) {
                return self::OUTCOME_BLOCKED;
            }

            if ($picture['binary'] === '') {
                return $this->settle($profile, $apply, self::OUTCOME_DEAD);
            }

            if ($detector->isPlaceholder($picture['binary'])) {
                if (! $apply) {
                    return self::OUTCOME_PLACEHOLDER_REMOVED;
                }

                return DB::transaction(function () use ($avatars, $profile, $examinedAvatarId): string {
                    if (! $this->stillShows($profile, $examinedAvatarId, lock: true)) {
                        return self::OUTCOME_CHANGED;
                    }

                    $avatars->delete($profile->user);

                    return $this->settle($profile, true, self::OUTCOME_PLACEHOLDER_REMOVED);
                });
            }

            if ($apply && ! $this->stillShows($profile, $examinedAvatarId, lock: false)) {
                return self::OUTCOME_CHANGED;
            }

            if ($apply) {
                $google->store(
                    $profile->user,
                    $pictureUrl,
                    (string) ($metadata['source_provider_id'] ?? ''),
                    $picture,
                );
            }

            return self::OUTCOME_REPLACED;
        } catch (Throwable $e) {
            Log::warning('google avatar cleanup failed', [
                'profile_id' => $profile->getKey(),
                ...SafeExternalFailure::context($e),
            ]);

            return self::OUTCOME_FAILED;
        }
    }

    private function stillShows(Profile $profile, int $examinedAvatarId, bool $lock): bool
    {
        $current = Profile::query()->whereKey($profile->getKey())
            ->when($lock, fn (Builder $query): Builder => $query->lockForUpdate())
            ->value('avatar_media_id');

        return (int) $current === $examinedAvatarId;
    }

    private function settle(Profile $profile, bool $apply, string $outcome): string
    {
        if ($apply) {
            Profile::query()->whereKey($profile->getKey())->update(['google_avatar_imported_at' => now()]);
        }

        return $outcome;
    }
}
