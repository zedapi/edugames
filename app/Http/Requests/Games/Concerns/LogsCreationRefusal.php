<?php

namespace App\Http\Requests\Games\Concerns;

use App\Models\User;
use App\Services\Games\GameSetQuota;
use App\Support\GameCreationLog;
use Illuminate\Contracts\Validation\Validator;

trait LogsCreationRefusal
{
    abstract protected function creationSurface(): ?string;

    protected function failedValidation(Validator $validator): void
    {
        $user = $this->user();
        $user = $user instanceof User ? $user : null;

        GameCreationLog::refused(
            GameCreationLog::REASON_VALIDATION,
            $this->creationSurface(),
            $user === null ? null : app(GameSetQuota::class)->planCode($user),
            $user,
            GameCreationLog::fieldNames($validator->errors()->keys()),
        );

        parent::failedValidation($validator);
    }
}
