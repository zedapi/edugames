<?php

namespace App\Http\Requests\Games\Concerns;

use App\Support\ContentLanguages;

trait ReadsScalarInput
{
    private function trimmedOrRaw(mixed $value): mixed
    {
        return is_scalar($value) || $value === null ? trim((string) $value) : $value;
    }

    private function languageOrRaw(mixed $value): mixed
    {
        return is_scalar($value) ? ContentLanguages::normalize((string) $value) : $value;
    }

    private function positiveIdOrRaw(mixed $value): mixed
    {
        if (! is_scalar($value)) {
            return $value;
        }

        return (int) $value > 0 ? (int) $value : null;
    }

    /**
     * @param  array<int|string, mixed>  $values
     */
    private function hasNonScalar(array $values): bool
    {
        foreach ($values as $value) {
            if (! is_scalar($value) && $value !== null) {
                return true;
            }
        }

        return false;
    }

    private function scalarText(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
