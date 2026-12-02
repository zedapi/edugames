<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Auth\SignInAlertMailService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendSignInAlertMailJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    /**
     * @param  array<string, mixed>  $context
     */
    public function __construct(
        private readonly int $userId,
        private readonly array $context,
        private readonly bool $isNewDevice,
    ) {}

    public function handle(SignInAlertMailService $mail): void
    {
        $user = User::query()->find($this->userId);

        if (! $user instanceof User) {
            return;
        }

        $mail->send($user, $this->context, $this->isNewDevice);
    }
}
