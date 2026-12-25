<?php

return [
    'hub_title' => 'Tickets-Spiel',
    'hub_description' => 'Erstelle Ticket-Sets: Füge jedem Ticket Fragen und Antworten hinzu und spiele sie dann in der Klasse.',

    'create_title' => 'Neues Ticket-Set',
    'edit_title' => ':title bearbeiten',

    'play_title' => ':title — Tickets',
    'play_button' => 'Spielen',

    'meta_tickets' => ':count Tickets',
    'meta_questions' => ':count Fragen',

    'placeholders' => [
        'title' => 'z. B. Geschichte — Prüfungstickets',
        'description' => 'Eine kurze Beschreibung des Sets (optional).',
    ],

    'builder' => [
        'board_title' => 'Tickets',
        'board_subtitle' => 'Füge jedem Ticket eine Frage und eine Antwort hinzu. Ein Ticket kann bis zu :max Fragen enthalten.',
        'summary' => ':tickets Tickets · :questions Fragen',
        'add_ticket' => 'Ticket hinzufügen',
        'ticket_number' => 'Ticket Nr. :number',
        'remove_ticket' => 'Ticket entfernen',
        'question_image' => 'Fragenbild',
        'add_image' => 'Bild hinzufügen',
        'replace_image' => 'Bild ersetzen',
        'add_question' => 'Frage hinzufügen',
        'question_number' => 'Frage :number',
        'remove_question' => 'Frage entfernen',
        'question_field' => 'Frage',
        'answer_field' => 'Antwort',
        'question_placeholder' => 'Gib deine Frage ein...',
        'answer_placeholder' => 'Gib die richtige Antwort ein...',
        'max_questions_hint' => 'Bis zu :max Fragen pro Ticket',
        'empty_hint' => 'Noch keine Tickets. Füge ein Ticket hinzu, um zu beginnen.',
        'create_submit' => 'Set speichern',
        'update_submit' => 'Änderungen speichern',
        'ready_hint' => 'Bereit zum Speichern.',
        'incomplete_hint' => 'Jedes Ticket braucht mindestens eine vollständige Frage und Antwort.',
    ],

    'board_title' => 'Ticket-Inhalt',
    'board_subtitle' => 'Die Tickets in diesem Set und ihre Fragen.',
    'board_empty' => 'Dieses Set hat noch keine Fragen.',
    'show_ticket' => 'Ticket Nr. :number',

    'play' => [
        'total' => 'Gesamt',
        'opened' => 'Geöffnet',
        'ticket_label' => 'Ticket',
        'question_number' => 'Frage :number',
        'answer_label' => 'Antwort',
        'reveal' => 'Antwort anzeigen',
        'hide' => 'Antwort verbergen',
        'empty' => 'Dieses Set hat noch keine Tickets.',
        'reset' => 'Markierungen zurücksetzen',
        'reset_title' => 'Ticket-Markierungen',
        'reset_confirm' => 'Die Markierungen aller geöffneten Tickets zurücksetzen?',
        'back' => 'Zurück',
        'home' => 'Startseite',
        'settings' => 'Ansichtseinstellungen',
        'close' => 'Schließen',
        'open_ticket' => 'Ticket öffnen',
        'questions_count' => ':count Fragen',
        'finished_title' => 'Alle Tickets geöffnet',
        'finished_text' => 'In der nächsten Runde sind alle Tickets wieder da.',
    ],

    'validation' => [
        'questions_required' => 'Füge mindestens eine Frage zu mindestens einem Ticket hinzu.',
        'min_tickets' => 'Es müssen mindestens :min Tickets vorhanden sein.',
        'max_tickets' => 'Es dürfen nicht mehr als :max Tickets vorhanden sein.',
        'max_questions' => 'Ticket :ticket hat mehr als :max Fragen.',
        'ticket_incomplete' => 'Jedes Ticket braucht mindestens eine Frage mit Antwort.',
        'question_required' => 'Geben Sie die Frage zu dieser Antwort ein.',
        'question_max' => 'Die Frage darf höchstens :max Zeichen lang sein.',
        'answer_required' => 'Geben Sie die Antwort auf diese Frage ein.',
        'answer_max' => 'Die Antwort darf höchstens :max Zeichen lang sein.',
    ],
];
