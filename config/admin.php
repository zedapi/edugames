<?php

$roles = [
    'superadmin' => 'superadmin',
    'admin' => 'admin',
    'operator' => 'operator',
    'user' => 'user',
];

$permissions = [
    'admin_access' => 'admin.access',
    'users_view' => 'users.view',
    'users_create' => 'users.create',
    'users_update' => 'users.update',
    'users_delete' => 'users.delete',
    'roles_manage' => 'roles.manage',
    'plans_manage' => 'plans.manage',
    'payments_view' => 'payments.view',
    'payments_manage' => 'payments.manage',
    'subscriptions_manage' => 'subscriptions.manage',
    'withdrawals_view' => 'withdrawals.view',
    'withdrawals_manage' => 'withdrawals.manage',
    'content_moderate' => 'content.moderate',
    'content_manage' => 'content.manage',
    'support_view' => 'support.view',
    'support_reply' => 'support.reply',
    'support_assign' => 'support.assign',
    'notifications_send' => 'notifications.send',
    'library_manage' => 'library.manage',
    'games_manage' => 'games.manage',
    'referrals_manage' => 'referrals.manage',
    'live_manage' => 'live.manage',
    'audit_view' => 'audit.view',
    'settings_manage' => 'settings.manage',
];

return [
    'panel' => [
        'id' => 'admin',
        'brand' => env('ADMIN_BRAND', 'EduGames Admin'),
        'domain' => env('ADMIN_DOMAIN'),
        'path' => trim((string) env('ADMIN_PATH', 'admin'), '/'),
    ],

    'impersonation' => [
        // Entering the site as another administrator is the owner's own capability, so the
        // account that holds it is a constant rather than something an operator can set.
        'administrator_actor_id' => 2,
        'max_minutes' => 60,
    ],

    'second_factor' => [
        'email_enabled' => match (env('ADMIN_EMAIL_SECOND_FACTOR_ENABLED')) {
            null, '' => true,
            default => filter_var(env('ADMIN_EMAIL_SECOND_FACTOR_ENABLED'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
        },
    ],

    'bootstrap_superadmin' => [
        'email' => env('SUPERADMIN_EMAIL'),
        'password' => env('SUPERADMIN_PASSWORD'),
        'name' => env('SUPERADMIN_NAME', 'Superadmin'),
        'username' => env('SUPERADMIN_USERNAME'),
    ],

    'roles' => $roles,

    'permissions' => $permissions,

    'protected_roles' => array_values($roles),

    'protected_permissions' => array_values($permissions),
];
