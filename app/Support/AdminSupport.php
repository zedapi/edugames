<?php

namespace App\Support;

use App\Http\Middleware\RestrictAdminDomain;
use Filament\FilamentManager;
use Illuminate\Http\Request;

class AdminSupport
{
    /**
     * The panel answers on its own hostname whenever `ADMIN_DOMAIN` is set, so a link
     * built from the current request host — or from `APP_URL` in a queued job — points
     * at a route that no longer exists there. Every admin link is built from here.
     */
    public static function panelUrl(string $path = ''): string
    {
        $base = self::panelBaseUrl();
        $tail = trim($path, '/');

        return $tail === '' ? $base : $base.'/'.$tail;
    }

    /**
     * The panel origin when it answers on a hostname other than the application's, else null.
     */
    public static function separatePanelOrigin(): ?string
    {
        if (trim((string) config('admin.panel.domain')) === '') {
            return null;
        }

        $panelOrigin = self::panelOrigin();
        $appHost = strtolower((string) (parse_url(self::appUrl(), PHP_URL_HOST) ?: ''));
        $panelHost = strtolower((string) (parse_url($panelOrigin, PHP_URL_HOST) ?: ''));

        if ($panelHost === '' || $panelHost === $appHost || preg_match('/^[a-z0-9.-]+$/', $panelHost) !== 1) {
            return null;
        }

        return $panelOrigin;
    }

    private static function panelBaseUrl(): string
    {
        $panelPath = trim((string) config('admin.panel.path', 'admin'), '/');

        // Filament's getUrl() falls back to url() on the request host when the panel has no
        // `home` route, so a hostname-scoped panel is built from its configured origin.
        if (trim((string) config('admin.panel.domain')) !== '') {
            return rtrim(self::panelOrigin().'/'.$panelPath, '/');
        }

        // Through the manager, not the facade: the facade's `@method` annotation types this
        // as non-nullable, but with `isStrict: false` it returns null for an unknown panel.
        $panel = app(FilamentManager::class)->getPanel(config('admin.panel.id'), isStrict: false);
        $base = rtrim((string) ($panel?->getUrl() ?? ''), '/');

        return $base !== '' ? $base : rtrim(self::panelOrigin().'/'.$panelPath, '/');
    }

    public static function isPanelRequest(Request $request): bool
    {
        if (RestrictAdminDomain::isPanelHost($request)) {
            return true;
        }

        $path = trim((string) config('admin.panel.path', 'admin'), '/');

        return $path !== '' && $request->is($path, $path.'/*');
    }

    private static function panelOrigin(): string
    {
        $appUrl = self::appUrl();
        $domain = trim((string) config('admin.panel.domain'));

        if ($domain === '') {
            return rtrim($appUrl, '/');
        }

        $host = (string) (parse_url($domain, PHP_URL_HOST) ?: $domain);
        $scheme = (string) (parse_url($appUrl, PHP_URL_SCHEME) ?: 'https');

        return $scheme.'://'.$host;
    }

    private static function appUrl(): string
    {
        return trim((string) (config('app.public_url') ?: config('app.url')));
    }

    public static function isReady(): bool
    {
        $tables = config('permission.table_names', []);

        return DatabaseReadiness::tables([
            $tables['roles'] ?? 'roles',
            $tables['permissions'] ?? 'permissions',
            $tables['model_has_roles'] ?? 'model_has_roles',
            $tables['role_has_permissions'] ?? 'role_has_permissions',
        ], 'admin_permissions');
    }
}
