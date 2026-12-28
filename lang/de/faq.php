<?php

return [
    'eyebrow' => 'Fragen und Antworten',
    'title' => 'Häufige Fragen',
    'subtitle' => 'Antworten auf die häufigsten Fragen zur Nutzung der Plattform, zum Konto, zu den Materialien und zur Bezahlung.',
    'contact_title' => 'Keine Antwort gefunden?',
    'contact_text' => 'Schreiben Sie dem Support: die Antwort kommt direkt in Ihre Anfrage.',
    'contact_action' => 'Support kontaktieren',
    'sections' => [
        'platform' => [
            'title' => 'Über die Plattform',
        ],
        'games' => [
            'title' => 'Spiele und Fragensets',
        ],
        'account' => [
            'title' => 'Konto und Anmeldung',
            'items' => [
                'password' => [
                    'question' => 'Wie ändere ich mein Passwort?',
                    'answer' => 'Öffnen Sie auf der Profilseite den Bereich Sicherheit, klicken Sie auf die Schaltfläche zum Ändern des Passworts und geben Sie das aktuelle und das neue Passwort ein. Das neue Passwort braucht mindestens 8 Zeichen mit mindestens einem Buchstaben und einer Ziffer und muss sich vom alten unterscheiden. Nach dem Speichern werden die Sitzungen auf Ihren anderen Geräten beendet. Ein über Google erstelltes Konto ohne eigenes Passwort wird nicht nach einem aktuellen gefragt, sondern bestätigt über Google. Liegt die Anmeldung länger zurück, wird die Identität vor dem Öffnen des Dialogs noch einmal bestätigt.',
                ],
                'password_forgot' => [
                    'question' => 'Was mache ich, wenn ich mein Passwort vergessen habe?',
                    'answer' => 'Nutzen Sie auf der Anmeldeseite den Link für ein vergessenes Passwort: an die E-Mail-Adresse des Kontos wird ein Bestätigungscode gesendet, mit dem Sie ein neues Passwort setzen. Ein Code gilt 15 Minuten.',
                ],
                'email' => [
                    'question' => 'Kann ich meine E-Mail-Adresse ändern?',
                    'answer' => 'Ja. Öffnen Sie auf der Profilseite den Dialog zum Bearbeiten der Daten und tragen Sie die neue Adresse im E-Mail-Block ein; der Bestätigungscode geht an die neue Adresse und gilt 15 Minuten. Die Adresse lässt sich einmal in 14 Tagen ändern, gerechnet ab dem Tag, an dem die aktuelle Adresse zuletzt bestätigt wurde - bei einem neuen Konto ist das der Tag der Registrierung. Wie viele Tage bleiben, steht auf der Profilseite.',
                ],
                'language' => [
                    'question' => 'Wie wechsle ich die Sprache der Website?',
                    'answer' => 'Das Sprachmenü ist in der oberen Leiste. Wenn Sie angemeldet sind, wird die gewählte Sprache im Konto gespeichert. Die Website gibt es auf Usbekisch, Russisch, Englisch, Deutsch und Spanisch.',
                ],
                'sessions' => [
                    'question' => 'Kann ich sehen, von welchen Geräten mein Konto genutzt wurde?',
                    'answer' => 'Der Bereich Sitzungen auf der Profilseite listet die Geräte auf; Sie können ein Gerät oder alle anderen abmelden. Der Bereich Verlauf zeigt die letzten Anmeldungen und die fehlgeschlagenen Versuche.',
                ],
                'delete' => [
                    'question' => 'Wie wird ein Konto gelöscht?',
                    'answer' => 'Im Bereich Sicherheit der Profilseite gibt es das Löschen des Kontos. Ein mit einer E-Mail-Adresse registriertes Konto bestätigt es mit dem aktuellen Passwort, ein über Google erstelltes über Google. Das Profil und alles, was Sie nicht veröffentlicht hatten, werden entfernt und das Konto lässt sich nicht mehr nutzen; bereits veröffentlichte Fragensets bleiben auf der Website (Abschnitt 4 der Nutzungsbedingungen). Ein Konto mit Mitarbeiterrechten kann sich nicht selbst löschen.',
                ],
            ],
        ],
        'content' => [
            'title' => 'Materialien, Bibliothek und Video',
            'title_without_videos' => 'Materialien und Bibliothek',
            'items' => [
                'materials' => [
                    'question' => 'Welche Materialien kann ich erstellen?',
                    'answer' => 'Im Bereich der Materialien entstehen Kreuzworträtsel, Mathe-Kreuzworträtsel, Arbeitsblätter und Aufgaben zu einem Thema, die zum Drucken heruntergeladen werden. Jede Erstellung zählt gegen das Tariflimit für dieses Material.',
                ],
                'saved' => [
                    'question' => 'Wo liegen die Materialien, die ich erstellt habe?',
                    'answer' => 'Im Bereich der gespeicherten Materialien: sie lassen sich wieder öffnen, umbenennen, zum Drucken exportieren, per Link teilen oder löschen.',
                ],
                'library' => [
                    'question' => 'Wie funktioniert die Bibliothek?',
                    'answer' => 'Die Bücher der Bibliothek werden direkt im Browser gelesen, es muss nichts installiert werden. Welche Bücher offen sind, hängt vom Tarif ab.',
                ],
                'videos' => [
                    'question' => 'Wer veröffentlicht die Videolektionen?',
                    'answer' => 'Videolektionen werden im Bereich der Videolektionen angesehen. Veröffentlichen darf nur ein Konto, dem ein Administrator dieses Recht gegeben hat.',
                ],
            ],
        ],
        'billing' => [
            'title' => 'Tarife und Bezahlung',
            'items' => [
                'payment_methods' => [
                    'question' => 'Wie bezahle ich einen Tarif?',
                    'answer' => 'Den Tarif wählen Sie auf der Preisseite und die Zahlung schließen Sie auf der Kassenseite ab. Die verfügbaren Zahlungsmittel (Click, Paynet, Uzcard, Humo und weitere) werden auf der Kassenseite selbst angezeigt.',
                ],
                'receipt' => [
                    'question' => 'Was tue ich, wenn ich einen Zahlungsbeleg brauche?',
                    'answer' => 'Die Zahlungsseite bewahrt einen Eintrag zu jeder Zahlung auf, und von dort lässt sich der Beleg herunterladen.',
                ],
                'period' => [
                    'question' => 'Wann endet mein Tarif und wie viel ist von den Limits übrig?',
                    'answer' => 'Der aktuelle Tarif, die restliche Laufzeit und die Tariflimits stehen im Dashboard.',
                ],
                'refund' => [
                    'question' => 'Kann eine Zahlung zurückerstattet werden?',
                    'answer' => 'Die Bedingungen stehen auf der Seite zur Rückerstattungsrichtlinie. Eine Rückerstattung wird über eine Support-Anfrage beantragt.',
                ],
                'team' => [
                    'question' => 'Gibt es eine Lizenz für mehrere Lehrkräfte einer Schule oder eines Zentrums?',
                    'answer' => 'Ja, eine Lizenz für mehrere Plätze wird im Teambereich der Preisseite gekauft, größere Organisationen stellen eine eigene Anfrage. Verwaltet wird die Lizenz im Bereich der Organisation, wo Mitglieder, Nutzung und Abrechnung zu sehen sind.',
                ],
            ],
        ],
        'support' => [
            'title' => 'Hilfe',
            'items' => [
                'contact' => [
                    'question' => 'Wie erreiche ich den Support?',
                    'answer' => 'Angemeldet öffnen Sie eine neue Anfrage im Support-Bereich. Ohne Anmeldung schreiben Sie über das Formular auf der Kontaktseite.',
                ],
                'reply' => [
                    'question' => 'Wo sehe ich die Antwort?',
                    'answer' => 'Die Antwort wird in der Anfrage selbst geschrieben und erscheint in den Benachrichtigungen auf der Website.',
                ],
            ],
        ],
    ],
];
