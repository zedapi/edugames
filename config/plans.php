<?php

return [
    'billing_periods' => [
        'free',
        'monthly',
        'quarterly',
        'yearly',
        'gift',
    ],

    'feature_keys' => [
        'worksheet',
        'math_crossword',
        'crossword',
        'topic',
        'game_set',
        'game_free',
        'library',
        'support',
    ],

    'feature_order' => [
        'worksheet' => 10,
        'math_crossword' => 20,
        'crossword' => 30,
        'topic' => 40,
        'game_set' => 50,
        'game_free' => 70,
        'library' => 75,
        'support' => 80,
    ],

    // Features that describe access rather than a consumable quota. They are
    // never passed to MaterialUsageService, so a usage bar would be meaningless.
    // `library` is the entitlement LibraryAccessService reads; it is listed here
    // so the plan editor can grant it, and no seeded plan carries it yet.
    'access_features' => [
        'game_free',
        'library',
        'support',
    ],

    // Master switch for the game-set quota. While false the quota is seeded and
    // displayed but never consumed, so the rollout is reversible without a
    // migration. An empty or unreadable value keeps it on.
    'game_set_enforced' => match (env('PLANS_GAME_SET_ENFORCED')) {
        null, '' => true,
        default => filter_var(env('PLANS_GAME_SET_ENFORCED'), FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? true,
    },

    // Hidden anti-abuse cap on unlimited paid game-set creation; invalid values fall back to 100/30.
    'game_set_fair_use' => [
        'limit' => env('PLANS_GAME_SET_FAIR_USE_LIMIT', 100),
        'window_days' => env('PLANS_GAME_SET_FAIR_USE_WINDOW_DAYS', 30),
        // Deleted quiz-subject tombstones; never below 30 days or the window, invalid falls back to 90.
        'tombstone_retention_days' => env('PLANS_GAME_SET_TOMBSTONE_RETENTION_DAYS', 90),
    ],

    // Monthly game-set quota per paid plan: PlansSeeder seeds these rows and offer section 4
    // publishes these numbers, so a change here is an offer version bump. Plan rows edited in
    // the admin panel do not reach the sealed offer text.
    'game_set_monthly_quotas' => [
        'plus' => 25,
        'premium' => 100,
        'team' => 100,
    ],

    // Plans that meter a feature once per creation surface instead of from one
    // shared pool. The free tier grants its game_set allowance separately for
    // each game and for online-quiz subjects, so creating a jeopardy set never
    // spends the tug-of-war one. Keyed by plan code; a plan absent from here
    // keeps a single shared pool.
    'scoped_features' => [
        'free' => ['game_set'],
    ],

    // Fail-closed backstop for the free tier: if a plan_features row is ever
    // missing (e.g. removed via the admin plan editor), the free limit is
    // synthesized from here instead of silently lapsing to "unlimited". Must
    // mirror the free-plan values in database/seeders/PlansSeeder.php.
    'free_fallback_limits' => [
        'game_set' => ['limit' => 1, 'period' => 'lifetime'],
    ],
];
