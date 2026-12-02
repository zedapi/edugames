<?php

namespace App\Support;

use App\Models\Country;
use App\Models\User;
use App\Services\Notifications\TelegramLinkService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Throwable;

class UserProfileData
{
    public static function toArray(User $user, int $emailChangeRemainingDays = 0, ?string $pendingEmail = null): array
    {
        $user->loadMissing('profile.avatar', 'profile.country', 'telegramConnection');

        $profile = $user->profile;
        $country = $profile?->country;

        return [
            'name' => (string) ($user->name ?: $profile?->display_name ?: ''),
            'username' => (string) ($user->username ?? ''),
            'email' => $user->hasPlaceholderEmail() ? '' : (string) ($user->email ?? ''),
            'id' => UserPublicId::fromInternalId($user->getKey()),
            'isVerified' => (bool) $user->is_verified,
            'avatarUrl' => self::avatarUrl($user),
            'defaultAvatarUrl' => self::defaultAvatarUrl(),
            'hasAvatar' => $profile?->avatar !== null,
            'country' => self::countryData($country),
            'emailChange' => [
                'remainingDays' => max(0, $emailChangeRemainingDays),
                'pendingEmail' => $pendingEmail ? strtolower(trim($pendingEmail)) : null,
            ],
            'security' => self::securityData($user),
            'telegram' => self::telegramData($user),
        ];
    }

    public static function securityData(User $user): array
    {
        $registeredVia = strtolower(trim((string) $user->getAttribute('registered_via')));

        return [
            'requiresCurrentPassword' => ! ($user->registered_via === 'google' && $user->password_changed_at === null),
            'accountDeletionMethod' => $registeredVia === 'google' ? 'google' : 'password',
            'passwordChangedAt' => $user->password_changed_at?->toIso8601String(),
            'passwordChangedLabel' => $user->password_changed_at?->format('d.m.Y H:i'),
            'lastLoginAt' => $user->last_login_at?->toIso8601String(),
            'lastLoginLabel' => $user->last_login_at?->format('d.m.Y H:i'),
        ];
    }

    public static function defaultAvatarUrl(): string
    {
        return self::url('/images/placeholders/default.svg');
    }

    public static function avatarUrl(?User $user): string
    {
        if (! $user) {
            return self::defaultAvatarUrl();
        }

        $user->loadMissing('profile.avatar');

        $avatar = $user->profile?->avatar;
        if (! $avatar) {
            return self::defaultAvatarUrl();
        }

        if ($avatar->kind !== 'avatar') {
            return self::defaultAvatarUrl();
        }

        $url = MediaAssetUrl::image($avatar, self::avatarLocale($user));
        if (MediaAssetUrl::isCdnBacked($avatar)) {
            return $url ?? self::defaultAvatarUrl();
        }

        if (! self::avatarAssetExists((string) $avatar->disk, (string) $avatar->path, $avatar->updated_at?->getTimestamp())) {
            return self::defaultAvatarUrl();
        }

        return $url ?? self::defaultAvatarUrl();
    }

    public static function avatarThumbUrl(?User $user): string
    {
        if ($user) {
            $user->loadMissing('profile.avatar');

            $avatar = $user->profile?->avatar;
            if ($avatar && $avatar->kind === 'avatar' && MediaAssetUrl::isCdnBacked($avatar)) {
                $thumb = MediaAssetUrl::cdnVariantUrl($avatar, 'thumb');
                if ($thumb !== null) {
                    return $thumb;
                }
            }
        }

        return self::avatarUrl($user);
    }

    public static function absoluteAvatarUrl(?User $user): string
    {
        return Localization::configuredAbsoluteUrl(self::avatarUrl($user));
    }

    public static function adminAvatarUrl(?User $user): string
    {
        if (! $user) {
            return self::defaultAvatarUrl();
        }

        $user->loadMissing('profile.avatar');

        $avatar = $user->profile?->avatar;
        if (! $avatar || $avatar->kind !== 'avatar') {
            return self::defaultAvatarUrl();
        }

        if (MediaAssetUrl::isCdnBacked($avatar)) {
            return MediaAssetUrl::cdnPreviewUrl($avatar) ?? self::defaultAvatarUrl();
        }

        if (! self::avatarAssetExists((string) $avatar->disk, (string) $avatar->path, $avatar->updated_at?->getTimestamp())) {
            return self::defaultAvatarUrl();
        }

        try {
            return self::requestAbsoluteUrl(route('admin.users.avatar', [
                'user' => $user,
                'mediaAsset' => $avatar,
            ], false));
        } catch (Throwable) {
            return self::absoluteAvatarUrl($user);
        }
    }

    public static function avatarRefreshUrl(?User $user): ?string
    {
        if (! $user || ! $user->getKey()) {
            return null;
        }

        return route('api.users.avatar.show', ['user' => $user], false);
    }

    public static function countryFlag(?string $code): ?string
    {
        $code = strtoupper(trim((string) $code));

        if (! preg_match('/^[A-Z]{2}$/', $code) || ! function_exists('mb_chr')) {
            return null;
        }

        return mb_chr(127397 + ord($code[0]), 'UTF-8').mb_chr(127397 + ord($code[1]), 'UTF-8');
    }

    public static function countryData(?Country $country): ?array
    {
        if (! $country) {
            return null;
        }

        return [
            'id' => (int) $country->getKey(),
            'title' => $country->name,
            'code' => $country->code,
            'flag' => self::countryFlag($country->code),
            'flagUrl' => FlagIcon::url(code: $country->code),
        ];
    }

    public static function roleLabel(User $user): string
    {
        $user->loadMissing('roles');

        $roles = $user->roles
            ->pluck('name')
            ->map(fn (mixed $name): string => trim((string) $name))
            ->filter()
            ->values();

        if ($roles->isNotEmpty()) {
            return $roles->implode(', ');
        }

        return (string) config('admin.roles.user', 'user');
    }

    public static function telegramData(User $user): array
    {
        return app(TelegramLinkService::class)->statusForConnection($user->telegramConnection);
    }

    private static function url(string $path): string
    {
        $path = '/'.ltrim($path, '/');

        if (app()->runningInConsole()) {
            return $path;
        }

        $request = app()->bound('request') ? app('request') : null;

        if (! $request instanceof Request) {
            return $path;
        }

        return rtrim($request->getSchemeAndHttpHost(), '/').$path;
    }

    private static function requestAbsoluteUrl(string $path): string
    {
        $path = '/'.ltrim($path, '/');
        $request = app()->bound('request') ? app('request') : null;

        if ($request instanceof Request) {
            return rtrim($request->getSchemeAndHttpHost(), '/').$path;
        }

        return Localization::configuredAbsoluteUrl($path);
    }

    private static function avatarAssetExists(string $disk, string $path, ?int $updatedAt): bool
    {
        if ($disk === '' || $path === '') {
            return false;
        }

        return Cache::remember(
            'avatar.asset.exists.'.sha1($disk.'|'.$path.'|'.($updatedAt ?? 0)),
            now()->addMinutes(30),
            fn (): bool => Storage::disk($disk)->exists($path),
        );
    }

    private static function avatarLocale(User $user): string
    {
        $route = request()->route();
        $routeLocale = $route && str_contains($route->uri(), '{locale')
            ? Localization::normalize((string) $route->parameter('locale'))
            : null;

        if (Localization::isEnabled($routeLocale)) {
            return $routeLocale;
        }

        $userLocale = Localization::normalize((string) ($user->locale ?? $user->preferred_locale ?? ''));

        if (Localization::isEnabled($userLocale)) {
            return $userLocale;
        }

        return Localization::enabledLocales()[0] ?? Localization::defaultLocale();
    }
}
