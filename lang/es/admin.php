<?php

return array_replace_recursive(require __DIR__.'/../en/admin.php', [
    'dashboard' => [
        'guest_experiment' => [
            'title' => 'Experimento de rondas para invitados',
            'description' => 'Resultados diarios y acumulados de registro por variante',
            'empty' => 'Aún no se han consolidado datos del experimento de invitados.',
            'hint' => 'Las aperturas de página S4 cuentan como visitas; las unidades S1–S3 como inicios de ronda. Los invitados únicos son aproximados. El regreso del día siguiente aparece tras la siguiente consolidación; las salas en tiempo real quedan fuera del experimento.',
            'cumulative' => 'Invitados acumulados y registros por invitado expuesto',
            'table_label' => 'Estadísticas del experimento de rondas para invitados',
            'date' => 'Fecha',
            'arm' => 'Variante',
            'guests' => 'Invitados',
            'exposed' => 'Expuestos',
            'page_views' => 'Visitas de página',
            'rounds' => 'Inicios de ronda',
            'rounds_per_guest' => 'Rondas / invitado',
            'limit_reached' => 'Límite alcanzado',
            'refusals' => 'Rechazos',
            'modal_delivered' => 'Modal mostrado',
            'gate_google' => 'Clics de Google',
            'gate_register' => 'Clics de registro',
            'gate_login' => 'Clics de acceso',
            'gate_clicks' => 'Clics Google / registro / acceso',
            'registrations' => 'Registros',
            'registrations_per_exposed' => 'Registros / expuesto',
            'return_rate' => 'Regreso al día siguiente',
            'significance' => 'Prueba de dos proporciones contra control',
            'threshold' => 'umbral',
        ],
    ],
]);
