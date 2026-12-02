<?php

namespace App\Services\Admin;

use App\Models\AdminAuditLog;
use App\Models\User;
use App\Services\Auth\AdminImpersonationService;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Support\Arr;
use JsonSerializable;

class AdminAuditLogService
{
    public function record(
        ?User $actor,
        ?User $target,
        string $action,
        ?string $summary = null,
        array $before = [],
        array $after = [],
        array $context = [],
    ): AdminAuditLog {
        [$actor, $context] = $this->resolveImpersonationActor($actor, $context);

        return AdminAuditLog::query()->create([
            'actor_user_id' => $actor?->getKey(),
            'target_user_id' => $target?->getKey(),
            'action' => trim($action),
            'summary' => filled($summary) ? trim($summary) : null,
            'before' => $this->normalizePayload($before, keepNulls: true),
            'after' => $this->normalizePayload($after, keepNulls: true),
            'context' => $this->normalizePayload($context),
        ]);
    }

    private function resolveImpersonationActor(?User $actor, array $context): array
    {
        if (! app()->bound('request')) {
            return [$actor, $context];
        }

        $request = request();
        if (! $request->hasSession()) {
            return [$actor, $context];
        }

        $impersonatorId = (int) $request->session()->get(AdminImpersonationService::SESSION_IMPERSONATOR_ID, 0);
        if ($impersonatorId <= 0) {
            return [$actor, $context];
        }

        $impersonator = User::query()->find($impersonatorId);
        if (! $impersonator instanceof User) {
            return [$actor, $context];
        }

        return [
            $impersonator,
            array_merge($context, [
                'impersonated_session' => true,
                'impersonated_subject_id' => $request->user()?->getKey(),
            ]),
        ];
    }

    private function normalizePayload(array $payload, bool $keepNulls = false): array
    {
        $normalized = (array) $this->normalizeValue($payload, $keepNulls);

        return $keepNulls ? $normalized : Arr::whereNotNull($normalized);
    }

    private function normalizeValue(mixed $value, bool $keepNulls = false): mixed
    {
        if ($value instanceof CarbonInterface) {
            return $value->toIso8601String();
        }

        if ($value instanceof Arrayable) {
            return $this->normalizeValue($value->toArray(), $keepNulls);
        }

        if ($value instanceof JsonSerializable) {
            return $this->normalizeValue($value->jsonSerialize(), $keepNulls);
        }

        if (is_array($value)) {
            $normalized = [];

            foreach ($value as $key => $item) {
                $item = $this->normalizeValue($item, $keepNulls);

                if (! $keepNulls && ($item === null || $item === [])) {
                    continue;
                }

                $normalized[$key] = $item;
            }

            return $normalized;
        }

        if (is_bool($value) || is_int($value) || is_float($value)) {
            return $value;
        }

        $text = trim((string) $value);

        return $text !== '' ? mb_substr($text, 0, 500) : null;
    }
}
