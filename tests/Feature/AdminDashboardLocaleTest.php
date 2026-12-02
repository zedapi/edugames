<?php

use App\Support\Localization;

/**
 * The Filament panel is restricted to uz/en (config/localization.php
 * admin_enabled + Localization::detectAdmin), so admin.* is carried in those
 * two locales only. Strings that render OUTSIDE the panel — the impersonation
 * banner and the public menu, where ru/de/es are live — live under common.*
 * instead, precisely so admin.* can stay uz/en.
 */
function flattenKeys(array $items, string $prefix = ''): array
{
    $keys = [];

    foreach ($items as $key => $value) {
        $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
        $keys = is_array($value)
            ? array_merge($keys, flattenKeys($value, $path))
            : array_merge($keys, [$path]);
    }

    return $keys;
}

function dashboardKeys(string $locale): array
{
    $file = base_path("lang/$locale/admin.php");

    if (! is_file($file)) {
        return [];
    }

    return flattenKeys((require $file)['dashboard'] ?? []);
}

it('restricts the admin panel to uzbek and english', function (): void {
    expect(Localization::adminEnabledLocales())->toBe(['uz', 'en']);
});

it('ships an admin translation file for the admin locales only', function (): void {
    foreach (Localization::adminEnabledLocales() as $locale) {
        expect(base_path("lang/$locale/admin.php"))->toBeFile();
    }

    // No panel renders in these, so a file here would be dead weight that
    // drifts out of step with English and never gets seen.
    foreach (['ru', 'de', 'es'] as $locale) {
        expect(is_file(base_path("lang/$locale/admin.php")))
            ->toBeFalse("lang/$locale/admin.php must not exist: the panel is uz/en only");
    }
});

it('carries dashboard translations for exactly the admin locales', function (): void {
    $uz = dashboardKeys('uz');
    $en = dashboardKeys('en');

    sort($uz);
    sort($en);

    expect($uz)->not->toBeEmpty()
        ->and($uz)->toBe($en);

    foreach (['ru', 'de', 'es'] as $locale) {
        expect(dashboardKeys($locale))->toBeEmpty();
    }
});

it('falls back to english rather than leaking a raw key in a non-admin locale', function (): void {
    foreach (['ru', 'de', 'es'] as $locale) {
        app()->setLocale($locale);

        expect(__('admin.dashboard.title'))->toBe('Dashboard')
            ->and(__('admin.navigation.users'))->toBe('Users')
            ->and(__('admin.dashboard.states.error'))->not->toContain('admin.dashboard');
    }
});

it('keeps every string that renders outside the panel translated in all public locales', function (): void {
    // The impersonation banner and the public menu render these while ru/de/es
    // are live, so they must never depend on the deleted admin.* files.
    $required = [
        'admin_panel',
        'impersonation.active_title',
        'impersonation.active_description',
        'impersonation.leave_action',
        'impersonation.stopped',
    ];

    foreach (Localization::enabledLocales() as $locale) {
        $common = require base_path("lang/$locale/common.php");

        foreach ($required as $key) {
            expect(data_get($common, $key))->not->toBeEmpty("$locale is missing common.$key");
        }
    }
});

it('renders the impersonation banner in the viewer locale, not english', function (): void {
    $samples = [
        'ru' => 'Админ-панель',
        'de' => 'Adminbereich',
        'es' => 'Panel de administración',
    ];

    foreach ($samples as $locale => $expected) {
        expect(__('common.admin_panel', [], $locale))->toBe($expected)
            ->and(__('common.impersonation.active_title', [], $locale))->not->toBe('Admin impersonation is active');
    }
});

it('leaves no reference to the moved admin keys', function (): void {
    $roots = [app_path(), resource_path('views')];
    $offenders = [];

    foreach ($roots as $root) {
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root));

        foreach ($files as $file) {
            if (! $file->isFile() || ! in_array($file->getExtension(), ['php'], true)) {
                continue;
            }

            $contents = (string) file_get_contents($file->getPathname());

            // What moved are translation keys, so only a translation call site is a
            // stale reference. A log event name and a cache key of the same shape are
            // stable identifiers that dashboards and already-stored cache entries hold.
            if (preg_match('/(?:__|trans|trans_choice|@lang|Lang::get)\(\s*[\'"]admin\.(?:impersonation\.|navigation\.panel)/', $contents)) {
                $offenders[] = $file->getPathname();
            }
        }
    }

    expect($offenders)->toBe([]);
});
