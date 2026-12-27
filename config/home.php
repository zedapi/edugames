<?php

return [
    'cards' => [
        'layout' => env('HOME_CARDS_LAYOUT', 'subjects'),
        'enabled' => filter_var(env('HOME_CARDS_EXPERIMENT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'experiment' => [
            'id' => env('HOME_CARDS_EXPERIMENT_ID', 'five-games-2026-12'),
            'salt' => env('HOME_CARDS_EXPERIMENT_SALT', ''),
        ],
        'limits' => [
            'keys_per_day' => 100000,
            'cohorts_per_day' => 20000,
            'cohorts_total' => 300000,
        ],
        'pool_ttl_seconds' => 600,
        'pool_min_questions' => 10,
        'pools' => json_decode((string) file_get_contents(database_path('official-sets/home-card-pools.json')), true, 32, JSON_THROW_ON_ERROR)['pools'],
    ],
    'hero' => [
        'season' => [
            'first_day' => '2026-12-27',
            'last_day' => '2027-01-05',
        ],
        'count_until' => env('HOME_HERO_COUNT_UNTIL', '2027-01-10'),
    ],
];
