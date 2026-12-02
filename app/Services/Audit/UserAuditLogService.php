<?php

namespace App\Services\Audit;

use App\Models\User;
use App\Models\UserAuditLog;
use App\Services\Auth\AdminImpersonationService;
use App\Support\RequestId;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Throwable;

class UserAuditLogService
{
    public function record(?User $user, string $action, array $context = []): void
    {
        if (! $user instanceof User) {
            return;
        }

        try {
            UserAuditLog::query()->create([
                'user_id' => $user->getKey(),
                'actor_user_id' => $this->actorId($user),
                'action' => $this->limit($action, 120),
                'method' => $this->limit($context['method'] ?? null, 12),
                'route_name' => $this->limit($context['route_name'] ?? null),
                'path' => $this->limit($context['path'] ?? null, 500),
                'status_code' => $this->statusCode($context['status_code'] ?? null),
                'request_id' => $this->requestId(),
                'ip_hash' => $this->hashValue($context['ip'] ?? null),
                'user_agent_hash' => $this->hashValue($context['user_agent'] ?? null),
                'metadata' => $this->metadata($context['metadata'] ?? []),
                'created_at' => now(),
            ]);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function recordAuth(User $user, string $action, Request $request, array $metadata = []): void
    {
        $this->recordAction($user, $action, $request, $metadata);
    }

    public function recordAction(User $user, string $action, Request $request, array $metadata = [], ?int $statusCode = null): void
    {
        $this->record($user, $action, [
            'method' => $request->method(),
            'route_name' => $request->route()?->getName(),
            'path' => $request->route()?->uri() ?? trim($request->path(), '/'),
            'status_code' => $statusCode,
            'ip' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'metadata' => $metadata,
        ]);
    }

    /**
     * The subject of a row is the account the action landed on; the actor is who
     * performed it. They differ only inside an impersonated session, where an admin
     * acts as someone else — recording the subject alone attributes an admin's action
     * to the account it was taken against. Mirrors `AdminAuditLogService`.
     */
    private function actorId(User $user): int
    {
        if (! app()->bound('request')) {
            return (int) $user->getKey();
        }

        $request = request();

        if (! $request->hasSession()) {
            return (int) $user->getKey();
        }

        $impersonatorId = (int) $request->session()->get(AdminImpersonationService::SESSION_IMPERSONATOR_ID, 0);

        return $impersonatorId > 0 ? $impersonatorId : (int) $user->getKey();
    }

    private function requestId(): ?string
    {
        return RequestId::current();
    }

    private function metadata(mixed $metadata): array
    {
        if (! is_array($metadata)) {
            return [];
        }

        return Arr::whereNotNull([
            'ajax' => isset($metadata['ajax']) ? (bool) $metadata['ajax'] : null,
            'expects_json' => isset($metadata['expects_json']) ? (bool) $metadata['expects_json'] : null,
            'result' => $this->limit($metadata['result'] ?? null, 80),
            'flow' => $this->limit($metadata['flow'] ?? null, 80),
            'failure_reason' => $this->limit($metadata['failure_reason'] ?? null, 80),
            'auth_method' => $this->limit($metadata['auth_method'] ?? null, 32),
            'user_device_id' => $this->positiveInt($metadata['user_device_id'] ?? null),
            'entity_type' => $this->limit($metadata['entity_type'] ?? null, 80),
            'entity_id' => $this->positiveInt($metadata['entity_id'] ?? null),
            'uuid' => $this->limit($metadata['uuid'] ?? null, 80),
            'public_id' => $this->limit($metadata['public_id'] ?? null, 120),
            'game_key' => $this->limit($metadata['game_key'] ?? null, 80),
            'item_type' => $this->limit($metadata['item_type'] ?? null, 80),
            'visibility' => $this->limit($metadata['visibility'] ?? null, 80),
            'status' => $this->limit($metadata['status'] ?? null, 80),
            'items_count' => $this->nonNegativeInt($metadata['items_count'] ?? null),
            'provider' => $this->limit($metadata['provider'] ?? null, 80),
            'plan_code' => $this->limit($metadata['plan_code'] ?? null, 80),
            'payment_intent_id' => $this->limit($metadata['payment_intent_id'] ?? null, 120),
            'auto_renew' => isset($metadata['auto_renew']) ? (bool) $metadata['auto_renew'] : null,
            'bulk_action' => $this->limit($metadata['bulk_action'] ?? null, 80),
            'affected_count' => $this->nonNegativeInt($metadata['affected_count'] ?? null),
            'target_email_hash' => $this->hashLike($metadata['target_email_hash'] ?? null),
        ]);
    }

    private function hashValue(mixed $value): ?string
    {
        $normalized = trim((string) $value);

        return $normalized !== '' ? hash('sha256', $normalized) : null;
    }

    private function limit(mixed $value, int $limit = 255): ?string
    {
        $normalized = trim((string) $value);

        return $normalized !== '' ? mb_substr($normalized, 0, $limit) : null;
    }

    private function statusCode(mixed $value): ?int
    {
        $statusCode = (int) $value;

        return $statusCode >= 100 && $statusCode <= 599 ? $statusCode : null;
    }

    private function positiveInt(mixed $value): ?int
    {
        $normalized = (int) $value;

        return $normalized > 0 ? $normalized : null;
    }

    private function nonNegativeInt(mixed $value): ?int
    {
        $normalized = (int) $value;

        return $normalized >= 0 ? $normalized : null;
    }

    private function hashLike(mixed $value): ?string
    {
        $normalized = strtolower(trim((string) $value));

        return preg_match('/^[a-f0-9]{64}$/', $normalized) === 1 ? $normalized : null;
    }
}
