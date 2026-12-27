<?php

namespace App\Providers\Filament;

use App\Filament\Auth\AdminEmailAuthentication;
use App\Filament\Pages\Auth\AdminLogin;
use App\Filament\Pages\Auth\AdminRequestPasswordReset;
use App\Filament\Pages\LiveBroadcast;
use App\Http\Controllers\Live\LivePreviewController;
use App\Http\Middleware\EnforceRememberCookieLifetime;
use App\Http\Middleware\EnsureAdminSecondFactorPassed;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SetPanelAuthGuard;
use App\Http\Middleware\SetRobotsHeader;
use App\Http\Middleware\SyncAuthenticatedDevice;
use App\Notifications\Auth\AdminPanelSignInCodeNotification;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Theme;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Facades\FilamentAsset;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Foundation\Vite;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        $path = config('admin.panel.path');

        if ($path === '' && trim((string) config('admin.panel.domain')) === '') {
            throw new \RuntimeException('ADMIN_PATH may be empty only when ADMIN_DOMAIN is set.');
        }

        return $panel
            ->default()
            ->id(config('admin.panel.id'))
            ->path($path)
            ->domain(config('admin.panel.domain'))
            ->brandName(config('admin.panel.brand'))
            ->favicon(fn (): string => asset('favicon.svg'))
            ->brandLogo(fn (): string => asset('images/logo/logo-b.svg'))
            ->darkModeBrandLogo(fn (): string => asset('images/logo/logo-w.svg'))
            ->brandLogoHeight('1.75rem')
            ->font('Onest', asset('fonts/app-onest/fonts.css'), LocalFontProvider::class, [
                asset('fonts/app-onest/Onest-Regular.woff2'),
                asset('fonts/app-onest/Onest-Medium.woff2'),
                asset('fonts/app-onest/Onest-SemiBold.woff2'),
                asset('fonts/app-onest/Onest-Bold.woff2'),
            ])
            ->strictAuthorization()
            ->maxContentWidth(Width::Full)
            ->theme(Theme::make('admin-theme')->html(function (): HtmlString {
                $baseTheme = FilamentAsset::getTheme('app');
                $overrideTheme = app(Vite::class)('resources/css/filament/admin/theme.css');

                return new HtmlString(
                    ($baseTheme?->getHtml()->toHtml() ?? '').$overrideTheme->toHtml()
                );
            }))
            ->renderHook(
                PanelsRenderHook::HEAD_END,
                fn (): HtmlString => app(Vite::class)('resources/js/pages/live-broadcast.js'),
                scopes: LiveBroadcast::class,
            )
            ->login(AdminLogin::class)
            ->passwordReset(AdminRequestPasswordReset::class)
            ->multiFactorAuthentication([
                AdminEmailAuthentication::make()->codeNotification(AdminPanelSignInCodeNotification::class),
            ])
            ->authGuard('admin')
            ->authenticatedRoutes(function (): void {
                Route::get('/live-broadcast/preview', LivePreviewController::class)->name('live-broadcast.preview');
            })
            ->colors([
                'primary' => Color::Blue,
            ])
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('18rem')
            ->collapsedSidebarWidth('5.5rem')
            ->navigationGroups([
                NavigationGroup::make()
                    ->label(fn (): string => __('admin.groups.access'))
                    ->icon(Heroicon::OutlinedUsers),
                NavigationGroup::make()
                    ->label(fn (): string => __('admin.groups.billing'))
                    ->icon(Heroicon::OutlinedBanknotes),
                NavigationGroup::make()
                    ->label(fn (): string => __('admin.groups.operations'))
                    ->icon(Heroicon::OutlinedLifebuoy),
                NavigationGroup::make()
                    ->label(fn (): string => __('admin.groups.content'))
                    ->icon(Heroicon::OutlinedRectangleStack),
                NavigationGroup::make()
                    ->label(fn (): string => __('admin.groups.organizations'))
                    ->icon(Heroicon::OutlinedBuildingLibrary),
                NavigationGroup::make()
                    ->label(fn (): string => __('admin.groups.system'))
                    ->icon(Heroicon::OutlinedCog6Tooth)
                    ->collapsible(false),
            ])
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            // App\Filament\Pages\Dashboard registers its widgets explicitly, so
            // no panel-level widget list is needed. Account and profile actions
            // stay in the topbar rather than the analytical card grid.
            ->widgets([])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                EnforceRememberCookieLifetime::class,
                SetPanelAuthGuard::class,
                AuthenticateSession::class,
                SetLocale::class,
                SetRobotsHeader::class,
                SyncAuthenticatedDevice::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->authMiddleware([
                EnsureAdminSecondFactorPassed::class,
            ], isPersistent: true);
    }
}
