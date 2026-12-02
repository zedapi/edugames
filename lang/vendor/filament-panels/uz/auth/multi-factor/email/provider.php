<?php

return [

    'login_form' => [

        'label' => 'Elektron pochtaga kod yuborish',

        'code' => [

            'label' => 'Elektron pochtangizga yuborilgan 6 xonali kodni kiriting',

            'validation_attribute' => 'kod',

            'actions' => [

                'resend' => [

                    'label' => 'Yangi kodni elektron pochtaga yuborish',

                    'notifications' => [

                        'resent' => [
                            'title' => 'Elektron pochtangizga yangi kod yuborildi',
                        ],

                        'throttled' => [
                            'title' => 'Qayta yuborish urinishlari juda ko\'p. Yangi kod so\'rashdan oldin biroz kuting.',
                        ],

                    ],

                ],

            ],

            'messages' => [

                'invalid' => 'Kiritilgan kod noto\'g\'ri.',

            ],

        ],

    ],

];
