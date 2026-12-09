<?php

return [
    // The one registry. The create gallery, the deck viewer and the deck engine
    // all read this list, and every id here owns a `.th-<id>` block in the
    // viewer stylesheets plus a preview asset under `preview_path`.
    'default' => 'chalkboard',

    'ids' => [
        'chalkboard',
        'notebook',
        'kids',
        'periodic',
        'microscope',
        'oscillo',
        'euclid',
        'herbarium',
        'clinic',
        'sport',
        'bauhaus',
        'paper',
    ],

    'preview_path' => 'images/materials/presentation-templates',

    // `theme: "auto"` is resolved here, so a stored deck always names a concrete
    // template. A subject the keywords do not reach falls to `default`.
    'auto' => [
        'primary_grade_max' => 4,
        'primary' => 'kids',
        'subjects' => [
            'matem' => 'euclid',
            'algebra' => 'euclid',
            'geometr' => 'euclid',
            'kimyo' => 'periodic',
            'chem' => 'periodic',
            'biolog' => 'microscope',
            'botanika' => 'herbarium',
            'tabiat' => 'herbarium',
            'fizika' => 'oscillo',
            'phys' => 'oscillo',
            'astronom' => 'oscillo',
            'tarix' => 'paper',
            'history' => 'paper',
            'geograf' => 'paper',
            'huquq' => 'paper',
            'jismoniy' => 'sport',
            'sport' => 'sport',
            'anatom' => 'clinic',
            'tibbiyot' => 'clinic',
            'informat' => 'bauhaus',
            'texnolog' => 'bauhaus',
            'chizmachilik' => 'bauhaus',
            'san' => 'bauhaus',
            'tili' => 'notebook',
            'adabiyot' => 'notebook',
            'language' => 'notebook',
        ],
    ],
];
