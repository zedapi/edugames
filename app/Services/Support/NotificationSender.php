<?php

namespace App\Services\Support;

use App\Models\User;

final readonly class NotificationSender
{
    private function __construct(public ?User $user) {}

    public static function user(User $user): self
    {
        return new self($user);
    }

    public static function assistant(): self
    {
        return new self(null);
    }

    public function isAssistant(): bool
    {
        return $this->user === null;
    }

    public function id(): ?int
    {
        return $this->user === null ? null : (int) $this->user->getKey();
    }
}
