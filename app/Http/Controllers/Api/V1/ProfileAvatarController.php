<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Profile\UpdateAvatarRequest;
use App\Models\User;
use App\Services\Audit\UserAuditLogService;
use App\Services\Media\CdnMediaRefused;
use App\Services\Profile\ProfileAvatarService;
use App\Support\ApiResponse;
use App\Support\UserProfileData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ProfileAvatarController extends Controller
{
    public function __construct(
        private readonly ProfileAvatarService $avatars,
        private readonly UserAuditLogService $audit,
    ) {}

    public function store(UpdateAvatarRequest $request): JsonResponse
    {
        try {
            $this->avatars->update(
                $request->user(),
                $request->file('avatar'),
                $request->validated('crop'),
            );
        } catch (CdnMediaRefused $e) {
            // The file itself was refused, so retrying it changes nothing: the client is told
            // what to do instead, on the field it uploaded.
            throw ValidationException::withMessages(['avatar' => $e->userMessage()]);
        } catch (RuntimeException $e) {
            report($e);

            // Uploads are CDN-backed; failures here are an unavailable upstream,
            // not a server bug, and the client may retry.
            return ApiResponse::error('avatar_upload_failed', 'profile.avatar_upload_failed', 503);
        }

        $user = $request->user()->refresh();

        $this->audit->recordAction($user, 'profile.avatar.updated', $request);

        return ApiResponse::success(
            'avatar_updated',
            'profile.avatar_updated',
            [
                'avatar' => [
                    'url' => UserProfileData::avatarUrl($user),
                    'has_avatar' => true,
                ],
            ],
        );
    }

    public function destroy(Request $request): JsonResponse
    {
        try {
            $this->avatars->delete($request->user());
        } catch (RuntimeException $e) {
            report($e);

            return ApiResponse::error('avatar_remove_failed', 'profile.avatar_remove_failed', 500);
        }

        $this->audit->recordAction($request->user(), 'profile.avatar.deleted', $request);

        return ApiResponse::success(
            'avatar_removed',
            'profile.avatar_removed',
            [
                'avatar' => [
                    'url' => UserProfileData::defaultAvatarUrl(),
                    'has_avatar' => false,
                ],
            ],
        );
    }

    public function show(Request $request): JsonResponse
    {
        // Self-scoped: only the authenticated user's avatar is resolvable. The
        // {user} route segment is kept for backward compatibility but ignored, so
        // this endpoint can no longer confirm the existence of, or expose the
        // avatar of, an arbitrary account. Nothing in the app calls it cross-user.
        return ApiResponse::success(
            'avatar_resolved',
            'profile.avatar_resolved',
            [
                'avatar' => [
                    'url' => UserProfileData::avatarUrl($request->user()),
                ],
            ],
        );
    }
}
