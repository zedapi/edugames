<?php

use App\Support\UploadPolicy;

// An unset, zero, negative or unparsable window is absent, not "prune harder": it falls
// back to the documented 90 days rather than the 30-day floor a bare max() would pick.
$onlineHistoryRetentionDays = (int) env('ONLINE_GAME_HISTORY_RETENTION_DAYS', 90);
$onlineHistoryRetentionDays = $onlineHistoryRetentionDays > 0 ? max(30, $onlineHistoryRetentionDays) : 90;

return [
    'default_game' => 'tug_of_war',

    'hub_per_page' => 24,

    // The old site's only tug-of-war game (/game/arqon) was the math demo.
    'legacy_demo_plays' => [
        'tug_of_war' => [
            'math' => ['free_game_key' => 'tug_of_war', 'until' => '2026-10-09'],
        ],
    ],

    'supported_games' => [
        'tug_of_war' => [
            'label' => 'games.tug_of_war_hub_title',
            'description' => 'games.tug_of_war_description',
            'image' => 'images/games/b12d909c-863c-54ce-8bbb-5a06231abc40.webp',
            'hub_route_name' => 'games.tug-of-war.hub',
            'play_route_name' => 'games.tug-of-war.play',
        ],
        'baraban' => [
            'label' => 'baraban.catalog_title',
            'description' => 'baraban.catalog_description',
            'image' => 'images/games/5ab70730-bfd3-5af9-b7a0-610cb8134c7e.webp',
            'hub_route_name' => 'games.baraban.hub',
            'play_route_name' => 'games.baraban.play',
        ],
        'match_pairs' => [
            'label' => 'games.match_pairs_hub_title',
            'description' => 'games.match_pairs_description',
            'image' => 'images/games/47988719-cbb8-56b1-83c8-d2563fad860d.webp',
            'hub_route_name' => 'games.match-pairs.hub',
            'play_route_name' => 'games.match-pairs.play',
        ],
        'grouping' => [
            'label' => 'grouping.title',
            'description' => 'grouping.description',
            'image' => 'images/games/45d96247-db9a-542a-aa4e-7ac0ff7cb19b.webp',
            'hub_route_name' => 'games.grouping.hub',
            'play_route_name' => 'games.grouping.play',
        ],
        'jeopardy' => [
            'label' => 'jeopardy.hub_title',
            'description' => 'jeopardy.hub_description',
            'image' => 'images/games/ac598e37-6d8a-5bc9-a3c5-961d2ef8a15e.webp',
            'hub_route_name' => 'games.jeopardy.hub',
            'play_route_name' => 'games.jeopardy.play',
        ],
        'tickets' => [
            'label' => 'tickets.hub_title',
            'description' => 'tickets.hub_description',
            'image' => 'images/games/284d4466-5e63-50f3-a9a0-6994b2dfe18c.webp',
            'hub_route_name' => 'games.tickets.hub',
            'play_route_name' => 'games.tickets.play',
        ],
        'true_false' => [
            'label' => 'true_false.hub_title',
            'description' => 'true_false.hub_description',
            'image' => 'images/games/ea2d78f1-b624-5827-a24d-1eac104cc0b0.webp',
            'hub_route_name' => 'games.true-false.hub',
            'play_route_name' => 'games.true-false.play',
        ],
        'odd_one_out' => [
            'label' => 'odd_one_out.hub_title',
            'description' => 'odd_one_out.hub_description',
            'image' => 'images/games/odd-one-out.webp',
            'hub_route_name' => 'games.odd-one-out.hub',
            'play_route_name' => 'games.odd-one-out.play',
        ],
    ],

    // Which games a set authored for one game may also be *played* as. This is
    // policy data, not code: a reviewer must be able to read the whole matrix in
    // one place. It never affects authoring — `supportsGame()` stays strict, so
    // a projected set is still only editable in its own builder.
    //
    // protection: how the answer key reaches the browser during play.
    //   server_graded > digest > plaintext. A projection of a private set into a
    //   strictly weaker posture is refused for anyone who is not the owner; a public
    //   set opens in every target (owner decision E1, 2026-10-12).
    //     server_graded - answer never sent; graded by a check endpoint
    //     digest        - salted hash; only real for open-text answers
    //     plaintext     - host-driven reveal; showing the answer is the feature
    //
    // min_items: the fewest items the target can play once its incompatible items are left out.
    //
    // requires: extra preconditions the playable items must satisfy.
    //   distractors       - >= 3 items, and >= 2 distinct answers among non-boolean items
    //   groupable_answers - buckets, distinct answers or true/false statements form a legal group count
    //   board_shape       - a legal jeopardy board fits; leftover items rotate between boards
    'projection' => [
        'tug_of_war' => [
            'protection' => 'digest',
            'min_items' => 3,
            'accepts_from' => [
                'baraban' => [],
                'true_false' => [],
                'match_pairs' => ['distractors'],
                'grouping' => ['distractors'],
                'jeopardy' => ['distractors'],
                'tickets' => ['distractors'],
            ],
        ],
        'baraban' => [
            'protection' => 'digest',
            'min_items' => 3,
            'accepts_from' => [
                'tug_of_war' => [],
                'true_false' => [],
                'match_pairs' => ['distractors'],
                'grouping' => ['distractors'],
                'jeopardy' => ['distractors'],
                'tickets' => ['distractors'],
            ],
        ],
        'true_false' => [
            'protection' => 'server_graded',
            'min_items' => 3,
            'accepts_from' => [
                'tug_of_war' => ['distractors'],
                'baraban' => ['distractors'],
                'match_pairs' => ['distractors'],
                'grouping' => ['distractors'],
                'jeopardy' => ['distractors'],
                'tickets' => ['distractors'],
            ],
        ],
        // true_false is never a source: its answer side holds two values, so pairs cannot be unique.
        'match_pairs' => [
            'protection' => 'plaintext',
            'min_items' => 3,
            'accepts_from' => [
                'grouping' => [],
                'tug_of_war' => [],
                'baraban' => [],
                'jeopardy' => [],
                'tickets' => [],
            ],
        ],
        'grouping' => [
            'protection' => 'server_graded',
            'min_items' => 4,
            'accepts_from' => [
                'match_pairs' => ['groupable_answers'],
                'jeopardy' => ['groupable_answers'],
                'tickets' => ['groupable_answers'],
                'tug_of_war' => ['groupable_answers'],
                'baraban' => ['groupable_answers'],
                'true_false' => ['groupable_answers'],
            ],
        ],
        'jeopardy' => [
            'protection' => 'plaintext',
            'min_items' => 6,
            'accepts_from' => [
                'grouping' => ['board_shape'],
                'tickets' => ['board_shape'],
                'match_pairs' => ['board_shape'],
                'tug_of_war' => ['board_shape'],
                'baraban' => ['board_shape'],
                'true_false' => ['board_shape'],
            ],
        ],
        'tickets' => [
            'protection' => 'plaintext',
            'min_items' => 3,
            'accepts_from' => [
                'tug_of_war' => [],
                'baraban' => [],
                'grouping' => [],
                'jeopardy' => [],
                'match_pairs' => [],
                'true_false' => [],
            ],
        ],
    ],

    // odd_one_out has no projection entry on purpose: the four items of a question share a rule,
    // a generic multiple-choice question projected into it would have no rule, and
    // ProjectionPolicy::eligibility() already denies an unlisted target with not_offered.
    'catalog' => [
        'tug_of_war' => [
            'guest_playable' => true,
            'label' => 'games.tug_of_war_hub_title',
            'description' => 'games.tug_of_war_description',
            'image' => 'images/games/b12d909c-863c-54ce-8bbb-5a06231abc40.webp',
            'route_name' => 'games.tug-of-war.hub',
        ],
        'baraban' => [
            'guest_playable' => true,
            'label' => 'baraban.catalog_title',
            'description' => 'baraban.catalog_description',
            'image' => 'images/games/5ab70730-bfd3-5af9-b7a0-610cb8134c7e.webp',
            'route_name' => 'games.baraban.hub',
        ],
        'match_pairs' => [
            'guest_playable' => true,
            'label' => 'games.match_pairs_hub_title',
            'description' => 'games.match_pairs_description',
            'image' => 'images/games/47988719-cbb8-56b1-83c8-d2563fad860d.webp',
            'route_name' => 'games.match-pairs.hub',
        ],
        'grouping' => [
            'guest_playable' => true,
            'label' => 'grouping.title',
            'description' => 'grouping.description',
            'image' => 'images/games/45d96247-db9a-542a-aa4e-7ac0ff7cb19b.webp',
            'route_name' => 'games.grouping.hub',
        ],
        'jeopardy' => [
            'guest_playable' => true,
            'label' => 'jeopardy.hub_title',
            'description' => 'jeopardy.hub_description',
            'image' => 'images/games/ac598e37-6d8a-5bc9-a3c5-961d2ef8a15e.webp',
            'route_name' => 'games.jeopardy.hub',
        ],
        'tickets' => [
            'guest_playable' => true,
            'label' => 'tickets.hub_title',
            'description' => 'tickets.hub_description',
            'image' => 'images/games/284d4466-5e63-50f3-a9a0-6994b2dfe18c.webp',
            'route_name' => 'games.tickets.hub',
        ],
        'true_false' => [
            'guest_playable' => true,
            'label' => 'true_false.hub_title',
            'description' => 'true_false.hub_description',
            'image' => 'images/games/ea2d78f1-b624-5827-a24d-1eac104cc0b0.webp',
            'route_name' => 'games.true-false.hub',
        ],
        'odd_one_out' => [
            'guest_playable' => true,
            'label' => 'odd_one_out.hub_title',
            'description' => 'odd_one_out.hub_description',
            'image' => 'images/games/odd-one-out.webp',
            'route_name' => 'games.odd-one-out.hub',
        ],
        'colors' => [
            'guest_playable' => true,
            'label' => 'games.colors_title',
            'description' => 'games.colors_description',
            'image' => 'images/games/e6c11fe0-ce0c-53c5-a5e9-9d40c253faca.webp',
            'route_name' => 'games.free.show',
            'route_params' => ['game' => 'colors'],
        ],
        'memory' => [
            'guest_playable' => true,
            'label' => 'games.memory_title',
            'description' => 'games.memory_description',
            'image' => 'images/games/d622881f-09d9-5ce2-ae0d-9b575a7bf957.webp',
            'route_name' => 'games.free.show',
            'route_params' => ['game' => 'memory'],
        ],
        'mental-arithmetic' => [
            'guest_playable' => true,
            'label' => 'games.mental_arithmetic_title',
            'description' => 'games.mental_arithmetic_description',
            'image' => 'images/games/cde61391-feb9-51f3-aeed-06a12a4a1168.webp',
            'route_name' => 'games.free.show',
            'route_params' => ['game' => 'mental-arithmetic'],
        ],
        'flags' => [
            'guest_playable' => true,
            'label' => 'games.flags_title',
            'description' => 'games.flags_description',
            'image' => 'images/games/feef7752-34fb-5a27-a7e9-bf0adc141454.webp',
            'route_name' => 'games.free.show',
            'route_params' => ['game' => 'flags'],
        ],
        'online_tug_of_war' => [
            'guest_playable' => true,
            'label' => 'games.online_title',
            'description' => 'games.online_description',
            'image' => 'images/games/c545d98f-daf5-54c5-9ae5-242f9104753b.webp',
            'route_name' => 'games.online',
        ],
        'speed_reading' => [
            'guest_playable' => true,
            'label' => 'speed_reading.hub_title',
            'description' => 'speed_reading.hub_description',
            'image' => 'images/games/speed-reading.webp',
            'route_name' => 'games.speed-reading.hub',
        ],
        ...(filter_var(env('CHESS_ENABLED', false), FILTER_VALIDATE_BOOL) ? [
            'chess' => [
                'guest_playable' => false,
                'label' => 'chess.meta.title',
                'description' => 'chess.meta.description',
                'image' => 'images/games/chess.webp',
                'route_name' => 'games.chess.hub',
            ],
        ] : []),
        'online_quiz' => [
            'guest_playable' => false,
            'label' => 'games.online_quiz_title',
            'description' => 'games.online_quiz_description',
            'image' => 'images/games/13a179b2-a9e7-51d6-a963-e720c87783c1.webp',
            'route_name' => 'games.online-quiz.hub',
            'guest_route_name' => 'games.online-quiz.live',
        ],
    ],

    'free_games' => [
        'colors' => [
            'view' => 'pages.games.free.colors',
            'label' => 'games.colors_title',
            'description' => 'games.colors_description',
            'image' => 'images/games/e6c11fe0-ce0c-53c5-a5e9-9d40c253faca.webp',
            'asset_base' => 'assets/free-games/colors',
            'leaderboard_route' => 'games.free.rankings',
        ],
        'flags' => [
            'view' => 'pages.games.free.flags',
            'label' => 'games.flags_title',
            'description' => 'games.flags_description',
            'image' => 'images/games/feef7752-34fb-5a27-a7e9-bf0adc141454.webp',
            'asset_base' => 'assets/free-games/flags',
            'leaderboard_route' => 'games.free.rankings',
            'question_counts' => [20, 30, 50, 200],
        ],
        'memory' => [
            'view' => 'pages.games.free.memory',
            'label' => 'games.memory_title',
            'description' => 'games.memory_description',
            'image' => 'images/games/d622881f-09d9-5ce2-ae0d-9b575a7bf957.webp',
            'asset_base' => 'assets/free-games/memory',
            'leaderboard_route' => 'games.free.rankings',
        ],
        'mental-arithmetic' => [
            'view' => 'pages.games.free.mental-arithmetic',
            'label' => 'games.mental_arithmetic_title',
            'description' => 'games.mental_arithmetic_description',
            'image' => 'images/games/cde61391-feb9-51f3-aeed-06a12a4a1168.webp',
            'asset_base' => 'assets/free-games/mental-arithmetic',
            'leaderboard_route' => 'games.free.rankings',
        ],
    ],

    'free_games_multiplayer' => [
        'plus_only' => (bool) env('FREE_GAMES_MULTIPLAYER_PLUS_ONLY', false),
    ],

    // Upload ceilings below follow the admin-managed image limit
    // (Settings → Limits → edugames.media.photo_max_kb).
    'cover' => [
        'max_kb' => UploadPolicy::configuredImageMaxKb(),
        'mimetypes' => UploadPolicy::displayImageMimetypes(),
        'max_width' => 4096,
        'max_height' => 4096,
    ],

    'questions' => [
        // A set needs at least 5 questions before it can be created/activated.
        'min' => 5,
        'max' => 100,
        // How many questions one set may hold on the free plan, across every
        // creation surface: the eight games and online-quiz subjects. The
        // `game_set` plan feature carries the *set* allowance, not a question
        // count, so the per-set ceiling lives here. GameSetQuota raises it to
        // the smallest shape a surface can publish, which only jeopardy needs.
        'free_max' => 10,
        // The same per-set ceiling on every other plan.
        'paid_max' => 60,
        'image_max_kb' => UploadPolicy::configuredImageMaxKb(),
        'image_mimetypes' => UploadPolicy::displayImageMimetypes(),
        'image_max_width' => 4096,
        'image_max_height' => 4096,
    ],

    'builder' => [
        'image_reuse_enabled' => (bool) env('GAMES_IMAGE_REUSE_ENABLED', false),
    ],

    'jeopardy' => [
        'min_categories' => 3,
        'max_categories' => 5,
        'min_rows' => 3,
        'projection_min_rows' => 2,
        'default_rows' => 5,
        'max_rows' => 6,
        'point_step' => 100,
        'max_teams' => 6,
    ],

    'grouping' => [
        'min_groups' => 2,
        'max_groups' => 8,
        'min_elements' => 2,
        'max_elements' => 100,
        'pictures' => [
            'farmyard' => ['tab' => 'nature'],
            'savanna' => ['tab' => 'nature'],
            'jungle' => ['tab' => 'nature'],
            'desert' => ['tab' => 'nature'],
            'polar' => ['tab' => 'nature'],
            'river' => ['tab' => 'nature'],
            'mountains' => ['tab' => 'nature'],
            'sky' => ['tab' => 'nature'],
            'spring' => ['tab' => 'seasons'],
            'summer' => ['tab' => 'seasons'],
            'autumn' => ['tab' => 'seasons'],
            'winter' => ['tab' => 'seasons'],
            'orchard' => ['tab' => 'food'],
            'vegetable_garden' => ['tab' => 'food'],
            'kitchen' => ['tab' => 'food'],
            'living_room' => ['tab' => 'places'],
            'street' => ['tab' => 'places'],
            'playground' => ['tab' => 'places'],
            'market' => ['tab' => 'places'],
            'blackboard' => ['tab' => 'school'],
            'exercise_book' => ['tab' => 'school'],
            'blocks' => ['tab' => 'school'],
            'laboratory' => ['tab' => 'school'],
            'library' => ['tab' => 'school'],
            'meadow' => ['tab' => 'grounds'],
            'ocean' => ['tab' => 'grounds'],
            'space' => ['tab' => 'grounds'],
            'forest' => ['tab' => 'grounds'],
            'tulips' => ['tab' => 'grounds'],
            'samarkand' => ['tab' => 'grounds'],
            'courtyard' => ['tab' => 'grounds'],
            'khiva' => ['tab' => 'grounds'],
            'peacock' => ['tab' => 'grounds'],
            'steppe' => ['tab' => 'grounds'],
            'canyon' => ['tab' => 'grounds'],
            'tea' => ['tab' => 'grounds'],
        ],
    ],

    'tickets' => [
        'min_tickets' => 1,
        'max_tickets' => 60,
        'min_questions_per_ticket' => 1,
        'max_questions_per_ticket' => 5,
    ],

    'odd_one_out' => [
        // O-449: five questions are enough to publish this game, against ten everywhere
        // else. One round still serves up to `round_questions`, so a five-question public
        // set plays a five-question round.
        'public_min_items' => 5,

        // One round is ten questions whatever the set holds: the prototype's shape, and the
        // only way two players of one bank set get comparable rounds.
        'round_questions' => 10,

        // Human-plausibility floors for a ranked round, not a skill judgement: a round
        // faster than this per correct answer, or with two answers closer than this gap,
        // is stored nowhere. They stand in for the wall-clock bounds a free game's submit
        // path applies, which a server-scored result skips.
        'min_seconds_per_answer' => 1.0,
        'min_answer_gap_seconds' => 0.5,
    ],

    'speed_reading' => [
        // The lengths the reading board's start dialog offers, in seconds. Thirty seconds
        // is the owner's shortest choice (2026-12-20); five minutes was dropped.
        'durations' => [30, 60, 120, 180],
    ],

    'online_quiz' => [
        'min_questions' => 5,
    ],

    'stats' => [
        'store' => env('CACHE_STORE', 'database'),
        'ttl_buffer_minutes' => 180,
        // Lease for the daily analytics fold, not for a single statement: the whole
        // Redis-to-MySQL pass runs under it, row by row and day by day. A lease shorter
        // than the pass expires under the holder and lets a second worker into the same
        // day. DailyAnalyticsService::flushLockSeconds() clamps to this floor.
        'lock_seconds' => 120,
    ],

    'hub_cache' => [
        'store' => env('CACHE_STORE', 'database'),
        'ttl_seconds' => 1800,
        'lock_seconds' => 10,
    ],

    'free_game_rankings' => [
        // A guest row belongs to a browser, not to an account, so account deletion never reaches
        // it and nothing else bounds its growth. `free-games:prune-rankings` is that bound.
        'guest_retention_days' => (int) env('FREE_GAME_GUEST_RANKING_RETENTION_DAYS', 365),

        // The Redis copy is an accelerator over the same rows. Without a TTL its hashes outlive
        // every row that produced them; the sorted set carries the same window so an expiry
        // rebuilds the whole board from the database instead of serving a partial one.
        'cache_ttl_days' => (int) env('FREE_GAME_LEADERBOARD_CACHE_DAYS', 30),
    ],

    'online_history' => [
        // The realtime server writes both tables and nothing in the app reads them, so the
        // sweep ships disabled until the owner decides expose-or-stop-persisting.
        'prune_enabled' => (bool) env('ONLINE_GAME_HISTORY_PRUNE_ENABLED', false),
        'retention_days' => $onlineHistoryRetentionDays,
    ],

    'drafts' => [
        'server_debounce_ms' => 7000,
    ],

    // Curated backgrounds a teacher can pick. This is policy data: every game
    // reads this list, and the order here is the order of the picker.
    //
    // Referenced only by key. The identifier that arrives from storage or a
    // query string is validated against this allowlist before use (see
    // App\Support\GameBackground) and is never interpolated into CSS. An
    // unknown identifier falls back to `default`.
    //
    // `scene` pictures are moving ones, addressed through the media manifest.
    // Each entry carries its own wash opacity for light and dark theme
    // (`wash_light` / `wash_dark`), which keeps text on translucent panels
    // readable.
    'backgrounds' => [
        'default' => 'meadow',

        'groups' => ['general', 'national'],

        'options' => [
            'meadow' => [
                'type' => 'scene',
                'group' => 'general',
                'wide' => 'game-backgrounds/meadow-wide.webp',
                'tall' => 'game-backgrounds/meadow-tall.webp',
                'thumb' => 'game-backgrounds/meadow-tile.webp',
                'ground' => '#8dd2fd',
                'wash_light' => 0,
                'wash_dark' => 0.52,
            ],
            'ocean' => [
                'type' => 'scene',
                'group' => 'general',
                'wide' => 'game-backgrounds/ocean-wide.webp',
                'tall' => 'game-backgrounds/ocean-tall.webp',
                'thumb' => 'game-backgrounds/ocean-tile.webp',
                'ground' => '#2adbe7',
                'wash_light' => 0,
                'wash_dark' => 0.52,
            ],
            'space' => [
                'type' => 'scene',
                'group' => 'general',
                'wide' => 'game-backgrounds/space-wide.webp',
                'tall' => 'game-backgrounds/space-tall.webp',
                'thumb' => 'game-backgrounds/space-tile.webp',
                'ground' => '#3a4ad0',
                'wash_light' => 0,
                'wash_dark' => 0.52,
            ],
            'forest' => [
                'type' => 'scene',
                'group' => 'general',
                'wide' => 'game-backgrounds/forest-wide.webp',
                'tall' => 'game-backgrounds/forest-tall.webp',
                'thumb' => 'game-backgrounds/forest-tile.webp',
                'ground' => '#e6edba',
                'wash_light' => 0,
                'wash_dark' => 0.52,
            ],
            'tulips' => [
                'type' => 'scene',
                'group' => 'general',
                'wide' => 'game-backgrounds/tulips-wide.webp',
                'tall' => 'game-backgrounds/tulips-tall.webp',
                'thumb' => 'game-backgrounds/tulips-tile.webp',
                'ground' => '#a6ddfc',
                'wash_light' => 0,
                'wash_dark' => 0.52,
            ],
            'classroom' => [
                'type' => 'image',
                'group' => 'general',
                'image' => 'images/games/29b63230-6348-5dfe-9a39-1e0c3122e1cb.webp',
                'thumb' => 'game-backgrounds/classroom-tile.webp',
                'position' => 'center',
                'wash_light' => 0.36,
                'wash_dark' => 0.60,
            ],
            'plain' => [
                'type' => 'plain',
                'group' => 'general',
            ],
            'samarkand' => [
                'type' => 'scene',
                'group' => 'national',
                'wide' => 'game-backgrounds/samarkand-wide.webp',
                'tall' => 'game-backgrounds/samarkand-tall.webp',
                'thumb' => 'game-backgrounds/samarkand-tile.webp',
                'ground' => '#c6d4e3',
                'wash_light' => 0,
                'wash_dark' => 0.52,
            ],
            'courtyard' => [
                'type' => 'scene',
                'group' => 'national',
                'wide' => 'game-backgrounds/courtyard-wide.webp',
                'tall' => 'game-backgrounds/courtyard-tall.webp',
                'thumb' => 'game-backgrounds/courtyard-tile.webp',
                'ground' => '#e3dabc',
                'wash_light' => 0,
                'wash_dark' => 0.52,
            ],
            'khiva' => [
                'type' => 'scene',
                'group' => 'national',
                'wide' => 'game-backgrounds/khiva-wide.webp',
                'tall' => 'game-backgrounds/khiva-tall.webp',
                'thumb' => 'game-backgrounds/khiva-tile.webp',
                'ground' => '#5a5d9a',
                'wash_light' => 0,
                'wash_dark' => 0.52,
            ],
            'peacock' => [
                'type' => 'scene',
                'group' => 'national',
                'wide' => 'game-backgrounds/peacock-wide.webp',
                'tall' => 'game-backgrounds/peacock-tall.webp',
                'thumb' => 'game-backgrounds/peacock-tile.webp',
                'ground' => '#dadac4',
                'wash_light' => 0,
                'wash_dark' => 0.52,
            ],
            'steppe' => [
                'type' => 'scene',
                'group' => 'national',
                'wide' => 'game-backgrounds/steppe-wide.webp',
                'tall' => 'game-backgrounds/steppe-tall.webp',
                'thumb' => 'game-backgrounds/steppe-tile.webp',
                'ground' => '#7ac6f9',
                'wash_light' => 0,
                'wash_dark' => 0.52,
            ],
            'canyon' => [
                'type' => 'scene',
                'group' => 'national',
                'wide' => 'game-backgrounds/canyon-wide.webp',
                'tall' => 'game-backgrounds/canyon-tall.webp',
                'thumb' => 'game-backgrounds/canyon-tile.webp',
                'ground' => '#d4d2d2',
                'wash_light' => 0,
                'wash_dark' => 0.52,
            ],
            'tea' => [
                'type' => 'scene',
                'group' => 'national',
                'wide' => 'game-backgrounds/tea-wide.webp',
                'tall' => 'game-backgrounds/tea-tall.webp',
                'thumb' => 'game-backgrounds/tea-tile.webp',
                'ground' => '#d0a0ad',
                'wash_light' => 0,
                'wash_dark' => 0.52,
            ],
        ],
    ],
];
