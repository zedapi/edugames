<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Services\Media\CdnMediaRefused;
use App\Services\Profile\ProfileAvatarService;
use App\Support\GoogleAvatarUrl;
use App\Support\SafeExternalFailure;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

class GoogleProfileAvatarService
{
    private const REFUSAL_COOLDOWN_DAYS = 7;

    private const MAX_DOWNLOAD_BYTES = 5_242_880;

    private const MAX_PICTURE_DIMENSION = 1024;

    public function __construct(
        private readonly ProfileAvatarService $avatars,
    ) {}

    public function sync(User $user, array $profile): bool
    {
        return $this->syncFromUrl($user, $this->pictureUrlFromProfile($profile), $this->providerIdFromProfile($profile));
    }

    public function syncFromUrl(User $user, string $pictureUrl, string $providerId): bool
    {
        try {
            if ($pictureUrl === '' || ! $this->shouldImport($user, $pictureUrl)) {
                return false;
            }

            $picture = $this->fetch($pictureUrl);

            if ($picture === null || $picture['binary'] === '') {
                return false;
            }

            $this->store($user, $pictureUrl, $providerId, $picture);

            return true;
        } catch (CdnMediaRefused $e) {
            // A refusal is not an import, so it writes no import stamp: it pauses the retry for a
            // week instead, which both stops the re-upload on every sign-in and lets a lifted
            // block come back on its own
            Cache::put(self::refusalKey($user), true, now()->addDays(self::REFUSAL_COOLDOWN_DAYS));

            Log::warning('google avatar refused', [
                'user_id' => $user->getKey(),
                'reason' => $e->safeReason(),
            ]);

            return false;
        } catch (Throwable $e) {
            Log::warning('google avatar sync failed', [
                'user_id' => $user->getKey(),
                ...SafeExternalFailure::context($e),
            ]);

            return false;
        }
    }

    /**
     * @return array{binary: string, content_type: string, status: int}|null
     */
    public function fetch(string $pictureUrl): ?array
    {
        $response = $this->downloadAvatar(GoogleAvatarUrl::sized($pictureUrl));

        if ($response === null) {
            return null;
        }

        $contentType = strtolower(trim((string) $response->header('Content-Type')));
        $binary = $response->body();

        if (! $response->successful()
            || (int) $response->header('Content-Length') > self::MAX_DOWNLOAD_BYTES
            || ! str_starts_with($contentType, 'image/')
            || $binary === ''
            || strlen($binary) > self::MAX_DOWNLOAD_BYTES
            || ! $this->withinPictureDimensions($binary)) {
            return ['binary' => '', 'content_type' => $contentType, 'status' => $response->status()];
        }

        return ['binary' => $binary, 'content_type' => $contentType, 'status' => $response->status()];
    }

    /**
     * @param  array{binary: string, content_type: string, status: int}  $picture
     */
    public function store(User $user, string $pictureUrl, string $providerId, array $picture): void
    {
        $profile = $this->avatars->updateFromBinary(
            $user,
            $picture['binary'],
            $this->filenameFromUrl($pictureUrl, $picture['content_type']),
            $picture['content_type'],
            [
                'source' => 'google',
                'source_picture' => $pictureUrl,
                'source_fetch_url' => GoogleAvatarUrl::sized($pictureUrl),
                'source_size' => GoogleAvatarUrl::requestsFetchSize(GoogleAvatarUrl::sized($pictureUrl)) ? GoogleAvatarUrl::FETCH_SIZE : null,
                'source_provider_id' => $providerId,
            ],
        );

        $profile->forceFill(['google_avatar_imported_at' => now()])->save();
    }

    private static function refusalKey(User $user): string
    {
        return 'profile:google-avatar-refused:'.$user->getKey();
    }

    public function pictureUrlFromProfile(array $profile): string
    {
        return $this->firstProfileValue($profile, [
            'picture',
            'avatar_url',
            'user_metadata.picture',
            'user_metadata.avatar_url',
        ]);
    }

    public function providerIdFromProfile(array $profile): string
    {
        return $this->firstProfileValue($profile, [
            'sub',
            'provider_id',
            'user_metadata.sub',
            'user_metadata.provider_id',
        ]);
    }

    private function withinPictureDimensions(string $binary): bool
    {
        $size = @getimagesizefromstring($binary);

        return $size !== false && $size[0] <= self::MAX_PICTURE_DIMENSION && $size[1] <= self::MAX_PICTURE_DIMENSION;
    }

    private function shouldImport(User $user, string $pictureUrl): bool
    {
        if (! GoogleAvatarUrl::isGoogleHosted($pictureUrl)) {
            return false;
        }

        $user->loadMissing('profile.avatar');

        $profile = $user->profile;

        return $profile?->google_avatar_imported_at === null
            && $profile?->avatar === null
            && ! Cache::has(self::refusalKey($user));
    }

    private function downloadAvatar(string $url, int $redirectCount = 0): ?Response
    {
        if (! GoogleAvatarUrl::isGoogleHosted($url) || $redirectCount > 1) {
            return null;
        }

        $response = Http::accept('image/*')
            ->connectTimeout(5)
            ->timeout(10)
            ->withOptions(['allow_redirects' => false])
            ->get($url);

        if ($response->redirect()) {
            $location = trim((string) $response->header('Location'));

            if ($location === '') {
                return null;
            }

            return $this->downloadAvatar($location, $redirectCount + 1);
        }

        return $response;
    }

    private function firstProfileValue(array $profile, array $keys): string
    {
        foreach ($keys as $key) {
            $value = data_get($profile, $key);

            if (is_scalar($value)) {
                $value = trim((string) $value);

                if ($value !== '') {
                    return $value;
                }
            }
        }

        return '';
    }

    private function filenameFromUrl(string $url, string $contentType): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        $filename = trim((string) basename((string) $path));

        if ($filename !== '' && str_contains($filename, '.')) {
            return $filename;
        }

        $extension = match (Str::before($contentType, ';')) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => 'webp',
        };

        return 'google-avatar.'.$extension;
    }
}
