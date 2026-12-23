<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Auth\AuthCodeService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendPasswordResetCodeJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(
        public readonly int $userId,
        public readonly string $mailLocale,
    ) {}

    public function handle(AuthCodeService $codes): void
    {
        $user = User::query()->find($this->userId);

        if (! $user instanceof User) {
            return;
        }

        $codes->issue($user, AuthCodeService::PURPOSE_PASSWORD_RESET, $this->mailLocale);
    }
}
