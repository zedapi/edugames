<?php

namespace App\Support;

/**
 * The feature flag hides every entry point — pricing tab, checkout, console, API and
 * navigation — so rollback is a flag flip and not a deploy.
 *
 * The value comes from `config('organizations.enabled')`, which
 * `AdminSettingsService` already overlays with the superadmin's stored setting at
 * boot. Reading config keeps one mechanism instead of two competing caches.
 */
final class OrganizationSupport
{
    public static function isEnabled(): bool
    {
        return (bool) config('organizations.enabled', false);
    }
}
