<?php

return array_replace_recursive(require __DIR__.'/../en/admin.php', [
    'dashboard' => [
        'guest_experiment' => [
            'title' => 'Experiment für Gast-Runden',
            'description' => 'Tägliche und kumulierte Registrierungsergebnisse nach Variante',
            'empty' => 'Noch keine Daten zum Gast-Experiment zusammengeführt.',
            'hint' => 'S4-Seitenöffnungen zählen als Seitenaufrufe; S1–S3 als Rundenstarts. Eindeutige Gäste sind Näherungswerte. Die Rückkehr am Folgetag erscheint nach dem nächsten Lauf; Echtzeit-Räume gehören nicht zum Experiment.',
            'cumulative' => 'Kumulierte Gäste und Registrierungen je erreichtem Gast',
            'table_label' => 'Statistik des Gast-Runden-Experiments',
            'date' => 'Datum',
            'arm' => 'Variante',
            'guests' => 'Gäste',
            'exposed' => 'Erreicht',
            'page_views' => 'Seitenaufrufe',
            'rounds' => 'Rundenstarts',
            'rounds_per_guest' => 'Runden / Gast',
            'limit_reached' => 'Limit erreicht',
            'refusals' => 'Ablehnungen',
            'modal_delivered' => 'Modal angezeigt',
            'gate_google' => 'Google-Klicks',
            'gate_register' => 'Registrierungs-Klicks',
            'gate_login' => 'Anmelde-Klicks',
            'gate_clicks' => 'Google / Registrierung / Anmeldung',
            'registrations' => 'Registrierungen',
            'registrations_per_exposed' => 'Registrierungen / erreicht',
            'return_rate' => 'Rückkehr am Folgetag',
            'significance' => 'Zweistichproben-Test gegen Kontrolle',
            'threshold' => 'Schwelle',
        ],
    ],
]);
