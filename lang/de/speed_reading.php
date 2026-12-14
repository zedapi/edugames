<?php

return [
    'hub_title' => 'Lesegeschwindigkeit',
    'hub_description' => 'Ein Kind liest einen Text laut vor, die Lehrkraft markiert die Wörter, und das Ergebnis sind richtig gelesene Wörter pro Minute.',
    'create_title' => 'Neuer Text',
    'edit_title' => 'Text bearbeiten',
    'history_title' => 'Meine Messungen',
    'create_subtitle' => 'Schreiben Sie den Text selbst oder lassen Sie ihn von der KI entwerfen, dann speichern Sie ihn.',
    'edit_subtitle' => 'Text, Klassenangabe und Sichtbarkeit lassen sich ändern.',

    'delete_confirm_title' => 'Text löschen?',
    'delete_confirm_body' => 'Der Text verschwindet aus der Liste. Bereits gespeicherte Messungen bleiben.',

    'actions' => [
        'new_passage' => 'Neuer Text',
        'open' => 'Öffnen',
        'edit' => 'Bearbeiten',
        'delete' => 'Löschen',
        'history' => 'Meine Messungen',
        'history_short' => 'Meine Messungen',
        'back_to_list' => 'Zurück zur Textliste',
        'save' => 'Speichern',
        'cancel' => 'Abbrechen',
        'generate' => 'Mit KI schreiben',
        'search' => 'Suchen',
    ],

    'fields' => [
        'title' => 'Titel',
        'language' => 'Sprache des Textes',
        'grade' => 'Klasse',
        'body' => 'Text',
        'visibility' => 'Sichtbarkeit',
        'cover_image' => 'Titelbild',
        'remove_cover_image' => 'Titelbild entfernen',
        'topic' => 'Thema',
        'word_count' => 'Ungefähre Wortzahl',
    ],

    'placeholders' => [
        'title' => 'Zum Beispiel: Ein Tag im Herbstpark',
        'body' => 'Text hier schreiben oder einfügen …',
        'grade' => '3. Klasse',
        'topic' => 'Zum Beispiel: Natur, Freundschaft, Weltraum',
    ],

    'hints' => [
        'body' => 'Schreiben Sie den Text, den das Kind laut liest. Trennen Sie Absätze durch eine Leerzeile.',
        'grade' => 'Ein Etikett zum Filtern, zum Beispiel „3. Klasse“.',
        'cover_image' => 'Ein Bild, das auf der Textkarte angezeigt wird.',
        'visibility' => 'Einen privaten Text sehen nur Sie, ein öffentlicher steht allen offen.',
    ],

    'visibility' => [
        'private' => 'Privat',
        'public' => 'Öffentlich',
    ],

    'filters' => [
        'tabs_label' => 'Textliste',
        'mine' => 'Meine Texte',
        'all_languages' => 'Alle Sprachen',
        'all_grades' => 'Alle Klassen',
        'search_placeholder' => 'Nach Titel suchen',
        'clear' => 'Filter zurücksetzen',
    ],

    'board' => [
        'start' => 'Starten',
        'finish' => 'Beenden',
        'restart' => 'Neu beginnen',
        'mark_error' => 'Fehler',
        'state_correct' => 'richtig',
        'state_error' => 'Fehler',
        'mode_hint' => 'Tippen Sie das gelesene Wort an — nur das hervorgehobene Wort wird markiert.',
        'marked' => 'Markiert',
        'errors' => 'Fehler',
        'exit_confirm_title' => 'Messung verlassen?',
        'exit_confirm_body' => 'Die Markierungen dieser Messung werden nicht gespeichert.',
        'exit_confirm_action' => 'Verlassen',
        'prepare_title' => 'Bereit zum Lesen',
        'prepare_description' => 'Wählen Sie die Dauer, danach startet das Lesen nach einem 3-2-1-Countdown.',
        'duration' => 'Dauer',
        'duration_option' => ':count Min.',
        'reader' => 'Wer liest?',
        'reader_placeholder' => 'Name des Kindes',
        'reader_hint' => 'Optional — das Ergebnis wird unter diesem Namen gespeichert.',
        'countdown_go' => 'Los',
        'remaining' => 'Restzeit',
        'state_current' => 'nächstes',
        'font_smaller' => 'Text verkleinern',
        'font_larger' => 'Text vergrößern',
        'fullscreen_enter' => 'Vollbild',
        'fullscreen_exit' => 'Vollbild verlassen',
        'guest_notice' => 'Melden Sie sich an, um das Ergebnis zu speichern.',
    ],

    'result' => [
        'reader' => 'Lesende Person',
        'title' => 'Ergebnis',
        'wcpm' => 'Richtige Wörter pro Minute',
        'accuracy' => 'Genauigkeit',
        'words_read' => 'Gelesene Wörter',
        'correct' => 'Richtig',
        'errors' => 'Fehler',
        'elapsed' => 'Benötigte Zeit',
        'seconds' => 'Sekunden',
    ],

    'generate' => [
        'description' => 'Thema und ungefähre Länge angeben — die KI schreibt den Text.',
        'title' => 'Einen Text mit KI schreiben',
        'waiting' => 'Der Text wird geschrieben…',
        'done' => 'Der Text ist fertig. Prüfen Sie ihn vor dem Speichern.',
    ],

    'history' => [
        'reader' => 'Lesende Person',
        'empty_title' => 'Noch keine Lesung gespeichert',
        'subtitle' => 'Datum, Tempo und Genauigkeit jeder gespeicherten Messung.',
        'empty' => 'Lesen Sie einen Text laut zu Ende, dann werden Tempo und Genauigkeit hier gespeichert.',
        'date' => 'Datum',
        'passage' => 'Text',
        'wcpm' => 'Wörter pro Minute',
        'accuracy' => 'Genauigkeit',
        'deleted_passage' => 'Gelöschter Text',
    ],

    'list' => [
        'empty_mine_title' => 'Sie haben noch keine Texte',
        'empty_mine' => 'Schreiben Sie einen Text, dann erscheint er hier.',
        'empty_title' => 'Noch kein Text',
        'empty_filtered_title' => 'Kein Text passt zu den Filtern',
        'empty_filtered' => 'Setzen Sie die Filter zurück, um die ganze Liste zu sehen.',
        'empty' => 'Hier erscheinen öffentliche Texte. Ihre eigenen Texte landen ebenfalls in dieser Liste.',
        'own_badge' => 'Ihrer',
        'word_count' => ':count Wörter',
    ],

    'messages' => [
        'started' => 'Die Messung hat begonnen.',
        'saved' => 'Das Ergebnis ist gespeichert.',
        'passage_saved' => 'Der Text ist gespeichert.',
        'passage_deleted' => 'Der Text ist gelöscht.',
    ],

    'errors' => [
        'sign_in_to_save' => 'Melden Sie sich an, um ein Ergebnis zu speichern.',
        'no_words_marked' => 'Es wurde kein Wort markiert, daher gibt es nichts zu berechnen.',
        'body_too_short' => 'Der Text ist zu kurz: schreiben Sie mindestens zehn Wörter.',
        'body_too_long' => 'Der Text ist zu lang: höchstens :max Wörter.',
        'run_too_long' => 'Die Messung lief zu lange, es wurde nichts gespeichert. Beginnen Sie neu.',
        'topic_required' => 'Nennen Sie das Thema des Textes.',
        'save_failed' => 'Das Ergebnis konnte nicht gespeichert werden. Versuchen Sie es erneut.',
    ],
];
