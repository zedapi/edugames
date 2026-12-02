<?php

namespace App\Services\Materials;

use App\Models\User;

class CrosswordUsageService
{
    public function __construct(private readonly MaterialUsageService $usage) {}

    public function snapshot(User $user): array
    {
        return $this->usage->snapshot($user, 'crossword');
    }

    public function consume(User $user): array
    {
        return $this->usage->consume($user, 'crossword');
    }

    public function rollback(User $user): bool
    {
        return $this->usage->rollback($user, 'crossword');
    }
}
