<?php

return [
    'cards' => [
        'enabled' => filter_var(env('HOME_CARDS_EXPERIMENT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'experiment' => [
            'id' => env('HOME_CARDS_EXPERIMENT_ID', 'home-cards-2026-12'),
            'salt' => env('HOME_CARDS_EXPERIMENT_SALT', ''),
        ],
        'limits' => [
            'keys_per_day' => 100000,
            'cohorts_per_day' => 20000,
            'cohorts_total' => 300000,
        ],
        'pool_ttl_seconds' => 600,
        'pool_min_questions' => 20,
        'pools' => [
            'true_false_math' => [
                'game' => 'true_false',
                'sources' => [
                    'uz' => [
                        'math-uz-true-false-01',
                        'math-uz-true-false-02',
                        'math-uz-true-false-03',
                        'math-uz-true-false-04',
                        'math-uz-true-false-05',
                    ],
                    'en' => [
                        'math-en-true-false-01',
                        'math-en-true-false-02',
                        'math-en-true-false-03',
                        'math-en-true-false-04',
                        'math-en-true-false-05',
                    ],
                    'ru' => [
                        'math-ru-true-false-01',
                        'math-ru-true-false-02',
                        'math-ru-true-false-03',
                        'math-ru-true-false-04',
                        'math-ru-true-false-05',
                    ],
                    'de' => [
                        'math-de-true-false-01',
                        'math-de-true-false-02',
                        'math-de-true-false-03',
                        'math-de-true-false-04',
                        'math-de-true-false-05',
                    ],
                    'es' => [
                        'math-es-true-false-01',
                        'math-es-true-false-02',
                        'math-es-true-false-03',
                        'math-es-true-false-04',
                        'math-es-true-false-05',
                    ],
                ],
            ],
            'odd_one_out_math' => [
                'game' => 'odd_one_out',
                'sources' => [
                    'uz' => [
                        'math-uz-odd-one-out-01',
                        'math-uz-odd-one-out-02',
                        'math-uz-odd-one-out-03',
                        'math-uz-odd-one-out-04',
                        'math-uz-odd-one-out-05',
                    ],
                    'en' => [
                        'math-en-odd-one-out-01',
                        'math-en-odd-one-out-02',
                        'math-en-odd-one-out-03',
                        'math-en-odd-one-out-04',
                        'math-en-odd-one-out-05',
                    ],
                    'ru' => [
                        'math-ru-odd-one-out-01',
                        'math-ru-odd-one-out-02',
                        'math-ru-odd-one-out-03',
                        'math-ru-odd-one-out-04',
                        'math-ru-odd-one-out-05',
                    ],
                    'de' => [
                        'math-de-odd-one-out-01',
                        'math-de-odd-one-out-02',
                        'math-de-odd-one-out-03',
                        'math-de-odd-one-out-04',
                        'math-de-odd-one-out-05',
                    ],
                    'es' => [
                        'math-es-odd-one-out-01',
                        'math-es-odd-one-out-02',
                        'math-es-odd-one-out-03',
                        'math-es-odd-one-out-04',
                        'math-es-odd-one-out-05',
                    ],
                ],
            ],
            'jeopardy_math' => [
                'game' => 'jeopardy',
                'sources' => [
                    'uz' => [
                        'math-uz-arithmetic-board-01',
                        'math-uz-arithmetic-board-02',
                        'math-uz-arithmetic-board-03',
                    ],
                    'en' => [
                        'math-en-arithmetic-board-01',
                        'math-en-arithmetic-board-02',
                        'math-en-fractions-decimals-medium',
                    ],
                    'ru' => [
                        'math-ru-arithmetic-board-01',
                        'math-ru-arithmetic-board-02',
                        'math-ru-fractions-decimals-medium',
                    ],
                    'de' => [
                        'math-de-arithmetic-board-01',
                        'math-de-arithmetic-board-02',
                        'math-de-fractions-decimals-medium',
                    ],
                    'es' => [
                        'math-es-arithmetic-board-01',
                        'math-es-arithmetic-board-02',
                        'math-es-fractions-decimals-medium',
                    ],
                ],
            ],
            'true_false_english' => [
                'game' => 'true_false',
                'sources' => [
                    'en' => [
                        'en-grammar-there-is-are-a1',
                        'en-grammar-comparatives-a2',
                        'en-grammar-prepositions-a2',
                        'en-grammar-can-cant-a1',
                        'en-grammar-present-tenses-a2',
                    ],
                ],
            ],
            'odd_one_out_english' => [
                'game' => 'odd_one_out',
                'sources' => [
                    'en' => [
                        'en-odd-one-out-pictures-01',
                        'en-odd-one-out-pictures-02',
                        'en-odd-one-out-pictures-03',
                        'en-odd-one-out-pictures-04',
                        'en-odd-one-out-pictures-05',
                    ],
                ],
            ],
            'jeopardy_english' => [
                'game' => 'jeopardy',
                'sources' => [
                    'en' => [
                        'en-vocab-everyday-board-a1',
                        'en-vocab-word-power-board-a2',
                        'en-grammar-mixed-board-a2',
                    ],
                ],
            ],
        ],
    ],
];
