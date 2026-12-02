<?php

return [
    'site_default' => env('APP_LOCALE', 'uz'),

    'enabled' => [
        'uz' => [
            'name' => 'Uzbek',
            'native' => "O'zbekcha",
            'regional' => 'uz_UZ',
        ],
        'ru' => [
            'name' => 'Russian',
            'native' => 'Русский',
            'regional' => 'ru_RU',
        ],
        'en' => [
            'name' => 'English',
            'native' => 'English',
            'regional' => 'en_US',
        ],
        'de' => [
            'name' => 'German',
            'native' => 'Deutsch',
            'regional' => 'de_DE',
        ],
        'es' => [
            'name' => 'Spanish',
            'native' => 'Español',
            'regional' => 'es_ES',
        ],
    ],

    'admin_enabled' => [
        'uz' => [
            'name' => 'Uzbek',
            'native' => "O'zbekcha",
            'regional' => 'uz_UZ',
        ],
        'en' => [
            'name' => 'English',
            'native' => 'English',
            'regional' => 'en_US',
        ],
    ],

    'future' => [
        'fr' => ['name' => 'French', 'native' => 'Français', 'regional' => 'fr_FR'],
        'ar' => ['name' => 'Arabic', 'native' => 'العربية', 'regional' => 'ar_AR', 'rtl' => true],
        'zh' => ['name' => 'Chinese', 'native' => '中文', 'regional' => 'zh_CN'],
        'pt' => ['name' => 'Portuguese', 'native' => 'Português', 'regional' => 'pt_PT'],
    ],

    'rtl' => ['ar'],
];
