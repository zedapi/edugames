<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Auth\GoogleProfileAvatarService;
use App\Services\Media\CdnTimeBudget;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class ImportGoogleProfileAvatar implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private const CDN_SECONDS = 45;

    public int $timeout = 80;

    public function __construct(
        public readonly int $userId,
        public readonly string $pictureUrl,
        public readonly string $providerId,
    ) {}

    public function handle(GoogleProfileAvatarService $avatars): void
    {
        $user = User::find($this->userId);
        if (! $user) {
            return;
        }

        app(CdnTimeBudget::class)->within(self::CDN_SECONDS, fn () => $avatars->syncFromUrl($user, $this->pictureUrl, $this->providerId));
    }
}
