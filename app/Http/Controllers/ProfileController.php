<?php

namespace App\Http\Controllers;

use App\Http\Resources\UserLoginHistoryResource;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Auth\DeviceSessionService;
use App\Services\Auth\LoginHistoryService;
use App\Services\Auth\SessionRevocationPolicy;
use App\Services\Mail\EmailDomainGuard;
use App\Services\Profile\CountryCatalogService;
use App\Services\Profile\ProfileSettingsService;
use App\Support\MediaAssetUrl;
use App\Support\UserProfileData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\View\View;
use League\Flysystem\PathTraversalDetected;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ProfileController extends Controller
{
    public function __construct(
        private readonly ProfileSettingsService $settings,
        private readonly DeviceSessionService $devices,
        private readonly CountryCatalogService $countries,
        private readonly LoginHistoryService $loginHistory,
        private readonly SessionRevocationPolicy $revocationPolicy,
        private readonly EmailDomainGuard $domainGuard = new EmailDomainGuard,
    ) {}

    public function show(Request $request): View
    {
        $user = $request->user();
        $profile = $user->profile()->firstOrCreate(
            [],
            [
                'display_name' => $user->name,
            ],
        );

        $profile->loadMissing(['avatar', 'country']);
        $user->setRelation('profile', $profile);

        $currentDeviceId = $this->devices->currentDeviceForRequest($request, $user)?->getKey();
        $revocationAvailableAt = $this->revocationPolicy->availableAt($request, $user);
        $loginHistory = $this->loginHistory->paginatedForUser(
            $user,
            LoginHistoryService::DEFAULT_LIMIT,
            1,
            'all',
            $currentDeviceId ? (int) $currentDeviceId : null,
        );

        return view('pages.profile', [
            'title' => __('navigation.profile'),
            'emailCannotReceiveMail' => $this->domainGuard->isBlocked((string) $user->email),
            'profileUser' => UserProfileData::toArray(
                $user,
                $this->settings->emailChangeRemainingDays($user),
                $this->pendingEmail($request)
            ),
            'countries' => $this->countries->all(),
            'emailPreferenceCategories' => EmailPreferenceController::categoriesFor($user),
            'devices' => $this->devices->listForUser($user, $request),
            'loginHistory' => $loginHistory->getCollection()
                ->map(fn (array $entry): array => (new UserLoginHistoryResource($entry))->resolve($request))
                ->values()
                ->all(),
            'loginHistoryMeta' => [
                'currentPage' => $loginHistory->currentPage(),
                'lastPage' => $loginHistory->lastPage(),
                'perPage' => $loginHistory->perPage(),
                'total' => $loginHistory->total(),
                'from' => $loginHistory->firstItem(),
                'to' => $loginHistory->lastItem(),
                'hasMorePages' => $loginHistory->hasMorePages(),
            ],
            'sessionRevocation' => [
                'allowed' => $revocationAvailableAt === null,
                'freshnessHours' => $this->revocationPolicy->freshnessHours(),
                'availableAt' => $revocationAvailableAt?->toIso8601String(),
                'availableAtLabel' => $revocationAvailableAt?->timezone((string) config('app.timezone'))->format('d.m.Y H:i'),
            ],
            'recentAuthenticationConfirmed' => $request->session()->get('recent_auth_confirmed') === true,
        ]);
    }

    public function avatar(Request $request, string $locale, string $mediaAsset): StreamedResponse|RedirectResponse
    {
        $mediaAsset = MediaAsset::query()->findOrFail((int) $mediaAsset);
        $user = $request->user() ?: Auth::user();

        abort_unless(
            $user
            && $mediaAsset->kind === 'avatar'
            && (int) $mediaAsset->user_id === (int) $user->getKey(),
            404
        );

        if (MediaAssetUrl::isCdnBacked($mediaAsset)) {
            $url = MediaAssetUrl::cdnPreviewUrl($mediaAsset);

            abort_unless($url !== null, 404);

            return redirect()->away($url, 302, [
                'Cache-Control' => 'private, max-age=3600',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return $this->avatarResponse($mediaAsset->disk, $mediaAsset->path, 'private, max-age=3600');
    }

    public function adminAvatar(Request $request, User $user, MediaAsset $mediaAsset): StreamedResponse|RedirectResponse
    {
        abort_unless($request->user()?->can('view', $user), 403);
        abort_unless(
            $mediaAsset->kind === 'avatar'
            && (int) $mediaAsset->user_id === (int) $user->getKey()
            && $user->profile()
                ->where('avatar_media_id', $mediaAsset->getKey())
                ->exists(),
            404
        );

        if (MediaAssetUrl::isCdnBacked($mediaAsset)) {
            $url = MediaAssetUrl::cdnPreviewUrl($mediaAsset);

            abort_unless($url !== null, 404);

            return redirect()->away($url, 302, [
                'Cache-Control' => 'private, max-age=3600',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        return $this->avatarResponse($mediaAsset->disk, $mediaAsset->path, 'private, max-age=3600');
    }

    public function avatarFile(string $path): StreamedResponse
    {
        $path = trim($path, '/');

        abort_unless($path !== '' && ! Str::contains($path, ['..', '\\']), 404);

        return $this->avatarResponse('local', 'avatars/'.$path, 'public, max-age=31536000, immutable');
    }

    private function pendingEmail(Request $request): ?string
    {
        $pending = $request->session()->get('profile.email_change');

        if (! is_array($pending)) {
            return null;
        }

        $email = strtolower(trim((string) ($pending['email'] ?? '')));
        $expiresAt = (int) ($pending['expires_at'] ?? 0);

        if ($email === '' || ($expiresAt > 0 && now()->timestamp > $expiresAt)) {
            $request->session()->forget('profile.email_change');

            return null;
        }

        return $email;
    }

    private function avatarResponse(string $disk, string $path, string $cacheControl): StreamedResponse
    {
        try {
            abort_unless(Storage::disk($disk)->exists($path), 404);

            return Storage::disk($disk)->response(
                $path,
                null,
                [
                    'Cache-Control' => $cacheControl,
                ],
            );
        } catch (PathTraversalDetected) {
            abort(404);
        }
    }
}
