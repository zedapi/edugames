<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\UserSessionResource;
use App\Services\Audit\UserAuditLogService;
use App\Services\Auth\DeviceSessionService;
use App\Services\Auth\SessionRevocationPolicy;
use App\Support\ApiResponse;
use DomainException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use RuntimeException;

class UserDeviceController extends Controller
{
    public function __construct(
        private readonly DeviceSessionService $devices,
        private readonly SessionRevocationPolicy $revocationPolicy,
        private readonly UserAuditLogService $audit,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return ApiResponse::success(
            'devices_listed',
            'profile.devices_listed',
            $this->sessionPayload($request),
        );
    }

    public function destroyOthers(Request $request): JsonResponse
    {
        if ($response = $this->freshnessBlock($request)) {
            return $response;
        }

        $this->devices->revokeOtherSessions($request->user(), $request);

        $this->audit->recordAction($request->user(), 'auth.session.revoked_others', $request);

        return ApiResponse::success(
            'other_devices_revoked',
            'profile.other_devices_revoked',
            $this->sessionPayload($request),
        );
    }

    public function destroy(Request $request, int $device): JsonResponse
    {
        // Own-session refusal is not a freshness decision, so it is resolved
        // first; the gate below only guards ending someone else's session.
        if ($this->devices->currentDeviceForRequest($request)?->id === $device) {
            return ApiResponse::error('current_device_revoke_forbidden', 'profile.current_device_revoke_forbidden', 409);
        }

        if ($response = $this->freshnessBlock($request)) {
            return $response;
        }

        try {
            $this->devices->revoke($request->user(), $device, $request);
        } catch (ModelNotFoundException) {
            return ApiResponse::error('device_not_found', 'profile.device_not_found', 404);
        } catch (DomainException $e) {
            if ($e->getMessage() === 'current_device') {
                return ApiResponse::error('current_device_revoke_forbidden', 'profile.current_device_revoke_forbidden', 409);
            }

            throw $e;
        } catch (RuntimeException $e) {
            if ($e->getMessage() === 'session_driver_unsupported') {
                return ApiResponse::error('device_session_unavailable', 'profile.device_session_unavailable', 503);
            }

            throw $e;
        }

        $this->audit->recordAction($request->user(), 'auth.session.revoked', $request, [
            'entity_type' => 'user_device',
            'entity_id' => $device,
        ]);

        return ApiResponse::success(
            'device_revoked',
            'profile.device_revoked',
            $this->sessionPayload($request),
        );
    }

    private function freshnessBlock(Request $request): ?JsonResponse
    {
        $availableAt = $this->revocationPolicy->availableAt($request, $request->user());

        if ($availableAt === null) {
            return null;
        }

        return ApiResponse::error(
            'session_too_fresh',
            'profile.session_revoke_too_fresh',
            409,
            data: $this->sessionPayload($request),
            replace: [
                'hours' => $this->revocationPolicy->freshnessHours(),
                'time' => $availableAt->timezone((string) config('app.timezone'))->format('d.m.Y H:i'),
            ],
        );
    }

    private function sessionPayload(Request $request): array
    {
        $devices = $this->devices->listForUser($request->user(), $request);
        $sessions = collect([$devices['current'] ?? null])
            ->merge($devices['others'] ?? [])
            ->filter()
            ->map(fn (array $session): array => (new UserSessionResource($session))->resolve($request))
            ->values()
            ->all();

        $availableAt = $this->revocationPolicy->availableAt($request, $request->user());

        return [
            'sessions' => $sessions,
            'devices' => $devices,
            'revocation' => [
                'allowed' => $availableAt === null,
                'freshnessHours' => $this->revocationPolicy->freshnessHours(),
                'availableAt' => $availableAt?->toIso8601String(),
                'availableAtLabel' => $availableAt?->timezone((string) config('app.timezone'))->format('d.m.Y H:i'),
            ],
        ];
    }
}
