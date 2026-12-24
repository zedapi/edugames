<?php

return [
    'back_home' => 'Zur Startseite',
    'contact_email' => 'support@edugames.uz',
    'updated_label' => 'Zuletzt aktualisiert',
    'updated_format' => 'D. MMMM Y',
    'version_label' => 'Version',
    'contact_title' => 'Kontakt',
    'contact_text' => 'Für rechtliche Fragen, Abonnements, Erstattungen oder Kontoprüfungen verwenden Sie bitte die verifizierte Support-Adresse unten.',
    'default_description' => 'Lesen Sie die Plattformregeln, die Datenverarbeitungsbedingungen und die zahlungsbezogenen Vorgaben, die für diese Seite gelten.',
    'need_help_title' => 'Brauchen Sie Hilfe?',
    'need_help_text' => 'Wenn Sie den Support wegen eines Kontos oder einer Zahlung kontaktieren, geben Sie bitte die zugehörige E-Mail-Adresse, das Zahlungsdatum und eine kurze Beschreibung an.',
    'consent' => [
        'title' => 'Rechtliche Dokumente',
        'description' => 'Für Ihr Konto ist keine Annahme der aktuellen Dokumente gespeichert, bestätigen Sie diese daher einmalig, bevor Sie fortfahren.',
        'required' => 'Nehmen Sie die aktuellen rechtlichen Dokumente an, um fortzufahren.',
        'checkbox' => 'Ich akzeptiere die Dokumente :offer und :terms und willige in die in den :privacy beschriebene Verarbeitung meiner personenbezogenen Daten ein.',
        'submit' => 'Annehmen',
        'unavailable' => 'Die Dokumente können derzeit nicht akzeptiert werden. Bitte versuchen Sie es in Kürze erneut.',
        'changed_intro' => 'Die folgenden Dokumente müssen in ihrer aktuellen Fassung akzeptiert werden:',
        'exit_intro' => 'Wenn Sie nicht akzeptieren möchten:',
        'exit_logout' => 'Abmelden',
        'exit_delete' => 'Konto löschen',
    ],
    'changes' => [
        'privacy_2026_12_17' => 'Die Datenschutzerklärung beschreibt jetzt Schach: die öffentliche Ranglistenseite, wie eine Meldung über einen anderen Spieler gespeichert wird und dass eine bereits geöffnete Schachverbindung nach einer Abmeldung, einer Sperrung oder einer Kontolöschung noch bis zu 300 Sekunden bestehen bleiben kann.',
        'offer_2026_12_05' => 'Das Angebot hält nun fest, dass ein von der Plattform gewährtes persönliches Angebot bei Verlängerungen erhalten bleibt: ein damit eröffnetes Abonnement wird in jeder weiteren Periode mit demselben ermäßigten Betrag abgebucht. Ein vom Nutzer eingegebener Rabattcode gilt weiterhin nur für die erste Zahlung.',
        'offer_2026_09_18' => 'Das Angebot beschreibt jetzt die automatische Verlängerung mit einer lokalen Karte (Uzcard oder Humo): das Speichern der Karte ist freiwillig, der Betrag bleibt der Betrag, mit dem das Abonnement eröffnet wurde, und ein Rabattcode gilt nur für die erste Zahlung.',
        'privacy_2026_09_19' => 'Die Datenschutzerklärung listet jetzt auf, was beim Speichern einer lokalen Karte aufbewahrt wird: das verschlüsselte Token, die letzten vier Ziffern der Kartennummer, Kartentyp und Ablaufdatum sowie eine maskierte Telefonnummer. Kartennummer und CVV-Code werden nicht gespeichert.',
        'privacy_2026_09_18' => 'Die Datenschutzerklärung beschreibt keinen gesonderten Widerruf der Einwilligung und keinen pausierten Kontostatus mehr. Die Annahme der Dokumente ist Teil der Registrierung; wer nicht mehr zustimmt, löscht das Konto.',
    ],
    'archive' => [
        'title' => 'Frühere Fassungen',
        'description' => 'Alle veröffentlichten Fassungen von :document mit dem Datum ihres Inkrafttretens. Der heute gültige Text bleibt auf der Dokumentseite.',
        'title_for' => 'Frühere Fassungen von :document',
        'version_title' => ':document, Fassung :version',
        'link' => 'Frühere Fassungen',
        'current_document' => 'Aktuelles Dokument',
        'effective_label' => 'In Kraft getreten am',
        'current_badge' => 'Derzeit gültig',
        'open' => 'Diese Fassung lesen',
        'no_summary' => 'Für diese Fassung wurde keine Änderungsübersicht veröffentlicht.',
        'empty_title' => 'Noch keine archivierten Fassungen',
        'empty_text' => 'Für dieses Dokument gibt es noch keine archivierte Fassung, daher ist nur der heute gültige Text verfügbar.',
        'only_current' => 'Bisher ist nur die geltende Fassung archiviert, daher gibt es noch keine frühere Fassung zum Nachlesen.',
        'past_notice' => 'Dies ist eine archivierte Fassung, in Kraft getreten am :date. Sie ist nicht der heute gültige Text.',
        'current_notice' => 'Dies ist der archivierte Text der heute gültigen Fassung, in Kraft getreten am :date.',
        'missing_locale_title' => 'Diese Fassung liegt in Ihrer Sprache nicht vor',
        'missing_locale_text' => 'Diese Fassung wurde nicht in der Sprache veröffentlicht, in der Sie die Seite lesen. Öffnen Sie das aktuelle Dokument oder wechseln Sie die Sprache der Oberfläche.',
        'changes' => [
            'title' => 'Was sich geändert hat',
            'description' => 'Die jüngsten Änderungen an den Dokumenten der Plattform, neueste zuerst.',
            'empty_title' => 'Noch keine Änderungen veröffentlicht',
            'empty_text' => 'Sobald ein Dokument neu veröffentlicht wird, erscheint hier mit Datum, was sich geändert hat.',
        ],
    ],
    'pages' => [
        'offer' => [
            'title' => 'Öffentliches Angebot',
            'icon' => 'article',
            'description' => 'Legt die grundlegenden Bedingungen für EduGames.uz, den Leistungsumfang und die Aktivierung bezahlter Funktionen fest.',
            'sections' => [
                [
                    'title' => '1. Geltungsbereich des Angebots',
                    'body' => 'Dieses öffentliche Angebot definiert die allgemeinen Bedingungen für die Nutzung von EduGames.uz. Mit der Registrierung, dem Kauf eines Tarifs oder der fortgesetzten Nutzung der Plattform akzeptiert der Nutzer diese Bedingungen.',
                ],
                [
                    'title' => '2. Plattformdienste',
                    'body' => 'EduGames.uz bietet Lernspiele, interaktive Tests, Materialien, einen Blog, Videolektionen, Profilwerkzeuge und zugehörige Hilfsdienste. Einige Funktionen sind öffentlich verfügbar, andere erfordern ein Konto oder einen aktiven kostenpflichtigen Tarif. EduGames.uz ist der einzige Verkäufer auf dieser Plattform: Verkauft wird hier der Zugang zu einem EduGames.uz-Tarif, und zwar von EduGames.uz im eigenen Namen; außer dem Zahlungsprovider, der bei einzelnen Zahlungsmethoden als Verkäufer der Transaktion auftritt (Abschnitt 6), verkauft niemand sonst auf der Plattform. Die Plattform ist kein Marktplatz. Nutzer können über sie nichts anbieten, verkaufen oder weiterverkaufen — weder untereinander noch an Besucher —, und die Plattform nimmt niemals eine Zahlung im Namen eines Nutzers oder eines fremden Verkäufers entgegen. Ein Spielset, ein Fragenset oder ein anderes von einem Nutzer erstelltes Material ist ein Werkzeug für dessen eigenen Unterricht und kein Produkt, das die Plattform zum Verkauf stellt; dafür wird dem Nutzer nichts gezahlt.',
                ],
                [
                    'title' => '3. Konto und Zugriff',
                    'body' => 'Der Nutzer ist für die Richtigkeit der bei der Registrierung angegebenen Daten und für die Sicherheit des Kontos verantwortlich. Bei Missbrauch, Betrug oder Regelverstößen kann der Zugriff eingeschränkt oder beendet werden.',
                ],
                [
                    'title' => '4. Bezahlte Tarife, Aktivierung und automatische Verlängerung',
                    'body' => 'Preis, Laufzeit und enthaltene Funktionen eines Tarifs werden auf der Pricing- und der Checkout-Seite angezeigt. Die Zahl neuer Spielsätze ist je Tarif pro Monat begrenzt: :plus_game_sets pro Monat bei Plus, :premium_game_sets pro Monat bei Premium und :team_game_sets pro Monat bei Team; das Kontingent erneuert sich jeden Monat, gerechnet ab dem Tag, an dem der bezahlte Zeitraum begonnen hat, gelöschte Sätze geben es nicht zurück. Bei VIP sind Spielsätze bei üblicher Nutzung im Unterricht unbegrenzt; um Missbrauch zu verhindern, können in einem beliebigen Zeitraum von :fair_use_days Tagen höchstens :fair_use_sets neue Spielsätze erstellt werden, gelöschte Sätze werden dabei mitgezählt. Wer mehr braucht, kann dies über den Support anfragen. Der Preis bei Zahlung mit einer internationalen Karte kann höher sein als bei den anderen Zahlungsmethoden; die Differenz wird vor der Bestätigung der Zahlung als eigene Zeile auf der Checkout-Seite angezeigt. Nach Bestätigung der Zahlung durch den Provider wird der gewählte Tarif nach den aktuellen Tarifregeln im Konto aktiviert. Ein mit einer internationalen Karte gekaufter Tarif wird als Abonnement eingerichtet: Nach Ablauf der Tariflaufzeit wird derselbe Betrag automatisch erneut von derselben Karte abgebucht. Der Betrag und der Verlängerungszeitraum — ein, drei oder zwölf Monate — werden vor der Zahlung angezeigt, und der Nutzer bestätigt sie, bevor die Zahlung beginnt. Geht eine Verlängerungsabbuchung nicht durch, versucht es der Zahlungsprovider für einen festgelegten Zeitraum erneut; geht sie auch in diesem Zeitraum nicht durch, endet der Tarif. Der Betrag eines bestehenden Abonnements bleibt der Betrag, mit dem es eröffnet wurde; eine spätere Änderung des Tarifpreises wirkt sich darauf nicht von selbst aus. Die Preise werden in usbekischen Sum angegeben, und genau dieser Betrag steht auf der Zahlungsseite. Bei einer Zahlung mit einer internationalen Karte wickelt der Verkäufer der Transaktion die Zahlung in seiner eigenen Abrechnungswährung zu seinem eigenen Kurs ab; der von der Karte abgebuchte Sum-Betrag kann daher leicht vom angezeigten Betrag abweichen und sich von einer Verlängerung zur nächsten ändern. Unverändert bleibt für ein bestehendes Abonnement der Betrag in der Abrechnungswährung des Verkäufers. Die kartenausgebende Bank kann darüber hinaus eine eigene Umrechnung vornehmen. Das Abonnement kündigen Sie auf der Zahlungsseite in Ihrem Konto. Nach der Kündigung erfolgt keine weitere Abbuchung, und der Tarif läuft bis zum Ende des bereits bezahlten Zeitraums weiter. Bei Zahlung mit einer lokalen Karte (Uzcard oder Humo) wird die Karte bei Click gespeichert und diese Zahlung schaltet die automatische Verlängerung ein: Die gespeicherte Karte wird einen Tag vor Ende des laufenden Zeitraums für den nächsten Zeitraum belastet. Wird die automatische Verlängerung ausgeschaltet, endet der Tarif mit dem Zeitraum und es wird nichts weiter abgebucht. Der Betrag bleibt der Betrag, mit dem das Abonnement eröffnet wurde: eine spätere Änderung des Tarifpreises wirkt sich darauf nicht aus. Ein vom Nutzer eingegebener Rabattcode gilt nur für die erste Zahlung, Verlängerungen werden zum vollen Preis abgebucht. Ausgenommen ist ein persönliches Angebot, das die Plattform selbst gewährt: ein damit eröffnetes Abonnement behält den ermäßigten Betrag bei jeder Verlängerung, und dieser Betrag bleibt der Betrag, mit dem das Abonnement eröffnet wurde. Schlägt eine Abbuchung fehl, wird sie bis zu dreimal wiederholt; gelingt keine, endet der Tarif. Die automatische Verlängerung kann jederzeit auf der Zahlungsseite im Konto ausgeschaltet und die gespeicherte Karte dort vollständig entfernt werden.',
                ],
                [
                    'title' => '5. Ablauf des Tarifs und Zugriff auf Ihre Materialien',
                    'body' => 'Nach Ablauf eines bezahlten Tarifzeitraums gilt Folgendes:',
                    'items' => [
                        'Vom Nutzer erstellte Materialien werden nicht automatisch gelöscht. Sie bleiben im Rahmen der Plattformfunktionen les- und spielbar.',
                        'Für das Konto gilt wieder das Kontingent des kostenlosen Tarifs. Das kostenlose Kontingent wird einmal pro Konto gewährt und nicht periodisch erneuert.',
                        'Das Bearbeiten von Materialien oberhalb des kostenlosen Kontingents ist eingeschränkt, bis wieder ein aktiver bezahlter Tarif besteht. Alles Übrige bleibt offen: Ansehen, Spielen, Umschalten zwischen öffentlich und privat sowie Löschen.',
                        'Der Nutzer behält das Recht, eigene Materialien jederzeit zu löschen. Das Löschen eines Materials stellt ein bereits verbrauchtes Kontingent des kostenlosen Tarifs nicht wieder her und gewährt kein neues.',
                        'Wird ein bezahlter Tarif erneut aktiviert, ist das Bearbeiten im Rahmen der Bedingungen dieses Tarifs wieder möglich.',
                    ],
                ],
                [
                    'title' => '6. Verkäufer der Transaktion und Zahlungsbelege',
                    'body' => 'Wer Verkäufer ist, hängt von der Zahlungsmethode ab. Bei den lokalen Zahlungsmethoden ist EduGames.uz der Verkäufer. Bei einer Zahlung mit einer internationalen Karte tritt der Zahlungsprovider Lemon Squeezy als Verkäufer auf: Die Zahlung läuft über ihn, und die Abbuchung erscheint auf der Kartenabrechnung als «LEMSQZY* EDUGAMESUZ». Verkäufer einer solchen Zahlung ist Link, LLC (vormals Lemon Squeezy LLC), ein in den Vereinigten Staaten registriertes Unternehmen, das unter dem Namen Lemon Squeezy auftritt; die vollständigen Angaben stehen auf der Rechnung, die es zu dieser Zahlung ausstellt. Zu einer solchen Zahlung gibt es zwei Dokumente — den Beleg, den EduGames.uz auf der Zahlungsseite im Konto ausstellt, und die Rechnung, die Lemon Squeezy im eigenen Namen ausstellt. Beide werden auf dieser Zahlungsseite heruntergeladen, die Rechnung des Providers, sofern er eine ausstellt. Fragen zur Abbuchung selbst — die Zeile auf der Kartenabrechnung, die Rechnung des Providers oder ein Streit über die Zahlung — beantwortet der Zahlungsprovider und sind über die von ihm ausgestellte Rechnung erreichbar; Fragen zum Tarif, zum Konto und zum Zugang beantwortet EduGames.uz unter der in Abschnitt 8 genannten Adresse. Unabhängig von der Zahlungsmethode wird ausschließlich der Zugang zu einem EduGames.uz-Tarif bezahlt, und dahinter steht stets EduGames.uz als Anbieter: Abgesehen von dem oben genannten Zahlungsprovider wird kein Teil eines abgebuchten Betrags für einen Nutzer oder einen anderen Verkäufer eingezogen. Abgesehen von einer Erstattung nach der Erstattungsrichtlinie zahlt die Plattform Nutzern nichts: weder Entgelt noch Lizenzgebühr, Umsatzbeteiligung oder sonstige Vergütung, weder für Inhalte noch für die Nutzung der Plattform.',
                ],
                [
                    'title' => '7. Verfügbarkeit des Dienstes',
                    'body' => 'Die Plattform wird laufend gepflegt, dennoch können vorübergehende Unterbrechungen durch Wartung, Provider-Ausfälle, Sicherheitsprüfungen oder andere technische Ursachen auftreten. EduGames.uz kann Funktionen bei Bedarf ändern, verbessern oder einstellen.',
                ],
                [
                    'title' => '8. Kontakt',
                    'body' => 'Fragen zu diesem Angebot, zur Nutzung des Dienstes, zur Tarifaktivierung oder zum Konto können an :email gesendet werden.',
                ],
            ],
        ],
        'refund' => [
            'title' => 'Erstattungsrichtlinie',
            'icon' => 'credit-card',
            'description' => 'Erläutert, wer eine Erstattung beantragen kann, die Antragsfrist, das Prüfungsziel und den Ablauf nach einer Entscheidung.',
            'sections' => [
                [
                    'title' => '1. Berechtigte Zahlungen',
                    'body' => 'Eine Erstattung kann nur der Inhaber eines authentifizierten Kontos für einen bezahlten persönlichen Tarif beantragen, unabhängig davon, mit welcher Zahlungsmethode gezahlt wurde. Organisationslizenzen sind über dieses Antragsverfahren nicht erstattungsfähig. Für Zahlungen, die der Nutzer selbst ausgelöst hat, erhält jedes Konto insgesamt nur eine Erstattung, solange das Konto besteht, über alle solchen Zahlungen und alle Zahlungsmethoden hinweg. Eine automatische Verlängerungsabbuchung — eine Zahlung, die der Nutzer in diesem Moment nicht ausgelöst hat und die das Abonnement selbst vornimmt — wird darauf nicht angerechnet: Innerhalb eines beliebigen Zeitraums von 12 aufeinanderfolgenden Monaten können höchstens zwei solche Abbuchungen erstattet werden, und diese Grenze wird getrennt von der oben genannten einmaligen Erstattung gezählt. In beiden Fällen gilt die Frist aus Abschnitt 2. Die Erstattung einer Verlängerungsabbuchung kündigt das Abonnement nicht: Es läuft weiter, und die nächste Verlängerungsabbuchung erfolgt wie vorgesehen. Es kann jeweils nur ein Antrag offen sein, und zu jeder Zahlung ist nur ein Antrag möglich: Sobald zu einer Zahlung eine Entscheidung festgehalten wurde, kann diese Zahlung nicht erneut eingereicht werden. Eine Zahlung, die vollständig durch einen Rabatt gedeckt war, und eine Zahlung, deren Bestätigungszeitpunkt nie erfasst wurde, können nicht eingereicht werden. Wurde der nicht genutzte Teil einer Zahlung auf den Preis eines höheren Tarifs angerechnet, kann diese Zahlung nicht einzeln erstattet werden, solange die Zahlung für den höheren Tarif besteht. Für die Zahlung des höheren Tarifs kann nach dieser Richtlinie eine Erstattung beantragt werden.',
                ],
                [
                    'title' => '2. Antragsfrist',
                    'body' => 'Reichen Sie den Antrag spätestens sieben Kalendertage nach dem Zeitpunkt der Zahlungsbestätigung ein; die Frist wird nach der Zeitzone Asia/Tashkent berechnet. Der siebte Kalendertag ist eingeschlossen, und die Frist endet mit dem Ablauf dieses Tages.',
                ],
                [
                    'title' => '3. So reichen Sie den Antrag ein',
                    'body' => 'Melden Sie sich an, öffnen Sie die Zahlungsseite Ihres Kontos und nutzen Sie bei der betreffenden Zahlung die Schaltfläche für den Erstattungsantrag; geben Sie dabei den Grund an. Mit dem Absenden wird automatisch ein Supportvorgang eröffnet, und die Prüfung erfolgt in diesem Vorgang. Auf einem anderen Weg kann ein Erstattungsantrag nicht erfasst werden.',
                ],
                [
                    'title' => '4. Prüfungsziel',
                    'body' => 'Der Support strebt an, eine Entscheidung innerhalb von drei Werktagen zu dokumentieren. Samstag und Sonntag sind keine Werktage, und fällt die Frist auf einen gesetzlichen Feiertag, verschiebt sie sich auf den nächsten Arbeitstag. Ein abgelehnter Antrag wird im selben Supportvorgang mit der schriftlichen Begründung der Entscheidung beantwortet.',
                ],
                [
                    'title' => '5. Genehmigung und Auszahlung',
                    'body' => 'Eine genehmigte Erstattung erstattet den vollen Betrag dieser Zahlung; sie ist nie teilweise und nie zeitanteilig. Wie das Geld zurückkommt, hängt von der Zahlungsmethode ab. Bei einer Zahlung mit einer internationalen Karte erstattet der Verkäufer der Transaktion den Betrag auf dieselbe Karte, mit der gezahlt wurde; eine Bankverbindung wird daher nicht abgefragt. Nach Angaben des Providers kann eine Erstattung bis zu zehn Tage brauchen, bis sie auf der Kartenabrechnung erscheint. Bei den lokalen Zahlungsmethoden gibt es keine automatische Rückbuchung: Nach der Genehmigung fragt der Support im selben Supportvorgang die Bankverbindung für die Rücküberweisung ab, und Mitarbeiter führen die Überweisung manuell aus. Wie lange eine solche Gutschrift dauert, hängt vom Bankkanal ab, den EduGames.uz nicht kontrolliert.',
                ],
                [
                    'title' => '6. Sicherheitshinweis',
                    'body' => 'Bei den lokalen Zahlungsmethoden kann der Support nach der Karten- oder Kontonummer für die Rücküberweisung fragen, und nur innerhalb des offiziellen Supportvorgangs; für die Erstattung einer Zahlung mit einer internationalen Karte sind solche Angaben nicht nötig und der Support fragt nicht danach. Senden Sie niemals ein Passwort, einen SMS-Einmalcode, die CVV/CVC-Prüfnummer, die Karten-PIN oder das Ablaufdatum zusammen mit der Prüfnummer; Mitarbeiter fragen nie danach.',
                ],
                [
                    'title' => '7. Kontakt',
                    'body' => 'Fragen zu dieser Richtlinie oder zu einem bereits eingereichten Antrag können an :email gesendet werden. Der Antrag selbst wird ausschließlich über die in Abschnitt 3 beschriebene Schaltfläche erfasst.',
                ],
            ],
        ],
        'privacy' => [
            'title' => 'Datenschutzerklärung',
            'icon' => 'shield-check',
            'description' => 'Erklärt, welche Daten erhoben werden, warum sie verarbeitet werden, wie die Kontolöschung funktioniert und wann eine begrenzte Weitergabe an Dritte möglich ist.',
            'sections' => [
                [
                    'title' => '1. Allgemeine Grundsätze',
                    'body' => 'EduGames.uz verarbeitet Nutzerdaten für den Betrieb der Plattform, die Sicherheit, die Bereitstellung kostenloser und kostenpflichtiger Funktionen, die Verbesserung der Servicequalität und die Kontoverwaltung. Diese Seite erklärt, welche Daten gespeichert werden können und wie sie genutzt werden.',
                ],
                [
                    'title' => '2. Welche Daten erhoben werden können',
                    'items' => [
                        'Profildaten wie Name, Benutzername, E-Mail-Adresse, Land, Avatar und Kontoeinstellungen.',
                        'Authentifizierungs- und Sicherheitsdaten wie Passwort-Hash, Sitzungen, Anmeldeverlauf, gerätebezogene Informationen, Bestätigungsversuche und Schutzprotokolle.',
                        'Vom Nutzer erstellte Inhalte wie Spiele, Tests, Materialien, Themen, Support-Nachrichten, Anhänge und andere Bildungsinhalte innerhalb der Plattform.',
                        'Betriebsdaten wie IP-Adresse, Browser- und Gerätedetails, Benachrichtigungshistorie und Aktivitätseinträge, die für Sicherheit, Moderation und Fehlersuche erforderlich sind.',
                        'Tarif- und Zahlungsdaten wie ausgewählter Tarif, Zahlungsreferenzen, Providerantworten, Promo-Nutzung und Verlauf des Abonnementstatus.',
                        'Daten des Erstattungsantrags wie der Grund, den Sie beim Absenden angeben und der verschlüsselt gespeichert wird, sowie nach der Genehmigung einer Erstattung für eine Zahlung mit einer lokalen Zahlungsmethode die Bank- oder Kartendaten, die der Support im Supportvorgang erfragt, damit Mitarbeiter die Überweisung manuell ausführen. Eine Zahlung mit einer internationalen Karte wird über den Zahlungsprovider auf dieselbe Karte zurückerstattet, sodass solche Daten nicht erhoben werden.',
                        'Lesedaten der Bibliothek, etwa welche Titel ein Konto geöffnet hat (ein Eintrag pro Buch und Tag), die zuletzt gelesene Seite und gesetzte Lesezeichen; die Öffnungseinträge werden nach :library_event_days Tagen gelöscht.',
                        'Daten von nicht angemeldeten Besuchern, die an einer langlebigen Kennung im Browser statt an einem Konto hängen. Dazu gehören erstens Daten aus kostenlosen Spielen, etwa der vor einer Runde eingegebene Spielername und die erreichte Punktzahl; sie dienen nur der Bestenliste dieses Spiels und werden :guest_days Tage nach der Runde gelöscht. Zweitens die Leseproben der Bibliothek: welche Titel dieser Browser geöffnet hat (ein Eintrag pro Buch und Tag) sowie die Adresse und die Browser-Signatur des Zugriffs in gehashter Form. Diese Einträge dienen dazu, die Öffnungen zu zählen und das Tageslimit für die Zahl der Leseproben anzuwenden, und werden nach :library_event_days Tagen gelöscht; die Leseposition eines Besuchers bleibt im Browser selbst und nicht auf unseren Servern.',
                        'Schach-Ranglisten: Der Spielername (der Benutzername), die Schachwertung, die Liga und die Anzahl der Partien eines Spielers erscheinen auf der Schach-Ranglistenseite, die jeder ohne Anmeldung öffnen kann und die von Suchmaschinen indexiert werden darf.',
                        'Schach-Meldungen: Meldet ein Spieler einen anderen, werden die Partie, die Kennungen beider Konten, der aus einer festen Liste gewählte Grund und der Zeitpunkt des Absendens gespeichert; ein Administrator liest die Meldung. Eine Meldung wird gelöscht, sobald eines der beiden Konten gelöscht wird.',
                    ],
                ],
                [
                    'title' => '3. Warum die Daten verwendet werden',
                    'items' => [
                        'Zur Registrierung von Konten, zur Authentifizierung von Nutzern und zum Schutz des Plattformzugangs.',
                        'Zur Bereitstellung von Lernspielen, Materialien, Videolektionen, Blog-Inhalten und anderen Nutzerfunktionen.',
                        'Zur Verwaltung von Abonnements, Prüfung von Zahlungen, Erkennung von Missbrauch und Bearbeitung von Abrechnungs- oder Erstattungsanfragen.',
                        'Zur Analyse technischer Probleme, Prüfung verdächtiger Aktivität und Verbesserung der Stabilität der Plattform.',
                        'Zur Empfehlung regionaler Standardwerte anhand von Verbindungsdaten, während Änderungen am Profil unter Kontrolle des Nutzers bleiben.',
                        'Zum Versand von Konto-, Sicherheits- und Zahlungsnachrichten an die im Konto hinterlegte Adresse sowie von Produktneuigkeiten zu Funktionen und Releases, Angeboten und Aktionen und Community-Nachrichten, die der Kontoinhaber jeweils jederzeit abbestellen kann.',
                    ],
                ],
                [
                    'title' => '4. Cookies, Sitzungen und Analytik',
                    'body' => 'Die Plattform verwendet erforderliche Cookies und Sitzungstechnologien für den Login-Status, die Kontosicherheit, Rate Limiting und die grundlegende Funktionsfähigkeit. Zur Auswertung von Traffic und Nutzungstrends können auch Analyse- oder Messwerkzeuge eingesetzt werden. Das Deaktivieren erforderlicher Cookies kann Authentifizierung, Checkout und andere zentrale Abläufe beeinträchtigen.',
                ],
                [
                    'title' => '5. Kontolöschung',
                    'body' => 'Der Nutzer kann die Löschung des Kontos in den Kontoeinstellungen starten. Für E-Mail/Passwort-Konten ist das aktuelle Passwort erforderlich, für mit Google verbundene Konten die entsprechende Google-Bestätigung.',
                    'items' => [
                        'Nach der Kontolöschung können Profil, nutzergenerierte Inhalte, Supportverlauf und Anhänge von der Plattform entfernt werden.',
                        'Supportvorgänge, die Nachrichten darin und die Einträge zu Erstattungsanträgen sind davon ausgenommen: Sie bleiben als Nachweis zu Zahlungen und Streitfällen erhalten, werden bei der Kontolöschung nicht entfernt, und es gibt keinen automatischen Vorgang, der sie bereinigt; die an diese Nachrichten angehängten Dateien werden mit dem Konto gelöscht.',
                        'Zugehörige Activity-, Login-, Notification-, Referral- und Billing-Einträge können im Rahmen der jeweiligen Systemmöglichkeiten ebenfalls bereinigt werden.',
                        'Die Löschung gilt auf Anwendungsebene als irreversibel. Nach Abschluss wird der Nutzer abgemeldet und kann sich mit dem gelöschten Konto nicht mehr anmelden.',
                        'Einige Daten bei Zahlungsprovidern, Infrastrukturdiensten oder Analyse-Anbietern können aufgrund eigener Aufbewahrungspflichten bestehen bleiben.',
                        'Der Nachweis, dass die rechtlichen Dokumente angenommen wurden, bleibt nach der Löschung als Beleg dieser Annahme erhalten; die damit gespeicherte IP-Adresse und Browser-Kennung werden gelöscht. Bei aktiven Konten werden diese Kennungen :days Tage nach der Annahme automatisch gelöscht.',
                        'Auf dieser Plattform gibt es weder einen gesonderten Widerruf der Einwilligung noch einen pausierten Kontostatus. Die Annahme der Dokumente ist Teil der Registrierung, daher hält ein Konto diese Annahme oder es wird gelöscht: Wer nicht mehr zustimmt, löscht das Konto wie oben beschrieben im Profil.',
                        'Nach einer Abmeldung, einer Sperrung oder einer Kontolöschung kann eine bereits geöffnete Schachverbindung noch bis zu 300 Sekunden bestehen bleiben, bevor sie endet.',
                    ],
                ],
                [
                    'title' => '6. Speicherung und begrenzte Weitergabe',
                    'body' => 'EduGames.uz nutzt technische und organisatorische Schutzmaßnahmen, um unbefugten Zugriff zu reduzieren. Wenn für den Betrieb erforderlich, können Daten in begrenztem Umfang an Hosting-, E-Mail-, Zahlungs-, Analyse- und andere Infrastrukturanbieter weitergegeben werden, jedoch nur soweit dies für die Bereitstellung der Plattform notwendig ist.',
                    'items' => [
                        'EduGames.uz speichert weder die Kartennummer noch den CVV-Code. Bei einer Zahlung mit einer internationalen Karte erreichen die Kartendaten EduGames.uz überhaupt nicht: Kartennummer und E-Mail-Adresse werden auf der eigenen Seite des Zahlungsproviders eingegeben, und zwischen beiden Seiten werden nur ein Verweis auf den Kauf und die vom Provider zurückgegebene Kundenkennung übermittelt.',
                        'Wird eine lokale Karte für die automatische Verlängerung gespeichert, wird die Kartennummer auf einer Seite von EduGames.uz eingegeben und an das Zahlungssystem weitergegeben, aber nicht gespeichert; gespeichert werden das verschlüsselte Token des Zahlungssystems, die letzten vier Ziffern der Kartennummer, Kartentyp und Ablaufdatum sowie eine maskierte Telefonnummer. Eine gespeicherte Karte kann jederzeit auf der Zahlungsseite entfernt werden.',
                        'E-Mails werden über einen von EduGames.uz betriebenen Mailserver versendet. Kann dieser Server eine Nachricht nicht zustellen, kann stattdessen ein externer E-Mail-Versanddienstleister eingesetzt werden, an den Empfängeradresse und Nachrichteninhalt übergeben werden.',
                        'Belegt ein Konto einen Platz aus einer Organisationslizenz, sehen die Administratoren dieser Organisation Kontoname, E-Mail-Adresse und die Funktionsnutzung der von ihnen bezahlten Plätze.',
                        'Verbindet ein Kontoinhaber Telegram-Benachrichtigungen, werden Titel, Text und Link jeder an Telegram gesendeten Benachrichtigung an Telegram Messenger übermittelt, der sie an das verknüpfte Telegram-Konto zustellt; dies gilt nur für Konten, die Telegram verknüpft haben.',
                        'Erstellt eine Lehrkraft Kreuzworträtsel oder Themenaufgaben mit künstlicher Intelligenz, werden die eingegebenen Wörter, der Thementext sowie die angegebenen Fach- und Klassenbezeichnungen zur Erstellung der Aufgabe an den Dienst OpenAI (USA) übermittelt; geben Sie in diese Texte keine personenbezogenen Daten ein.',
                    ],
                ],
                [
                    'title' => '7. Service-E-Mails',
                    'body' => 'Die im Konto hinterlegte E-Mail-Adresse wird für Nachrichten zum Dienst verwendet. Diese Nachrichten teilen sich in vier Arten auf, und der Kontoinhaber entscheidet, welche davon ankommen.',
                    'items' => [
                        'Konto- und Sicherheitsnachrichten wie Anmeldehinweise, Bestätigungen, Belege und Kontoänderungen sind Teil des Dienstes, werden immer zugestellt und lassen sich nicht abschalten, solange das Konto besteht.',
                        'Produktneuigkeiten zu Funktionen und Releases, Angebote und Aktionen sowie Community-Nachrichten werden ohne gesonderte Anforderung an die im Konto hinterlegte Adresse gesendet. Die drei Arten sind unabhängig voneinander: Wird eine abgeschaltet, bleiben die beiden anderen bestehen.',
                        'Hat der Kontoinhaber eine dieser drei Arten abgeschaltet, wird sie nur auf seinen eigenen Wunsch wieder aktiviert. Der Betreiber kann einen solchen Wunsch erfassen, wenn ihm ein Nachweis dafür vorliegt; Herkunft und Nachweis werden in dem unten beschriebenen Protokoll gespeichert, und ein vom Kontoinhaber selbst erklärter Widerspruch kann vom Betreiber nicht aufgehoben werden.',
                        'Produktneuigkeiten, Angebote und Community-Nachrichten lassen sich auf zwei Wegen beenden: über den Abmeldelink, den jede solche Nachricht enthält und der ohne Anmeldung funktioniert, und über die E-Mail-Einstellungen im Profil im Bereich Sicherheit. Konto- und Sicherheitsnachrichten enthalten keinen solchen Link.',
                        'Jede Wahl wird doppelt festgehalten: als aktuelle Einstellung am Konto und als Eintrag in einem Protokoll, das nicht überschrieben wird. Der Eintrag enthält die Kategorie, die Wahl, ihre Herkunft, einen etwaigen Nachweisvermerk und den Administrator, der sie erfasst hat, die Oberflächensprache, einen Einweg-Hash der IP-Adresse und den Zeitpunkt. Die aktuelle Einstellung wird gespeichert, solange das Konto besteht, und mit dem Konto gelöscht. Der Protokolleintrag wird nicht gelöscht: Er bleibt als Nachweis dafür erhalten, auf welcher Grundlage die Adresse angeschrieben wurde; bei der Kontolöschung werden daraus die Oberflächensprache und der IP-Hash entfernt.',
                        'Eine Adresse, die ein Mailanbieter dauerhaft ablehnt oder die als unerwünscht gemeldet wird, wird auf eine Sperrliste gesetzt; an sie werden keine Produktneuigkeiten, Angebote oder Community-Nachrichten mehr versendet. Nachrichten zu Konto, Sicherheit und Abrechnung — Anmeldehinweise, Passwort-Zurücksetzungen, Belege und andere Servicebenachrichtigungen — werden weiterhin wie oben beschrieben zugestellt. Diese Liste speichert nicht die Adresse selbst, sondern einen Einweg-Hash davon; der Hash wird :suppression_days Tage ab dem Tag der Eintragung aufbewahrt und bleibt auch nach der Löschung des Kontos bestehen; solange das Konto besteht, ist der Eintrag mit ihm verknüpft, um es von Massensendungen auszuschließen, und diese Verknüpfung wird mit dem Konto entfernt.',
                        'Bei einer Zahlung mit einer internationalen Karte kann der Zahlungsprovider dem Nutzer Nachrichten im eigenen Namen senden — etwa einen Zahlungsbeleg oder den Hinweis, dass eine Kartenabbuchung nicht durchgegangen ist. Solche Nachrichten werden nicht im Namen von EduGames.uz versendet und gehören nicht zu den oben genannten Arten: Sie lassen sich weder über die Profileinstellungen von EduGames.uz noch über den Abmeldelink steuern.',
                    ],
                ],
                [
                    'title' => '8. Kontakt',
                    'body' => 'Fragen zum Datenschutz, zur Datenverarbeitung oder zur Prüfung kontobezogener Daten können an :email gesendet werden.',
                ],
            ],
        ],
        'terms' => [
            'title' => 'Nutzungsbedingungen',
            'icon' => 'lock',
            'description' => 'Definiert Regeln für die Kontonutzung, zulässiges Verhalten, Rechte an Inhalten, bezahlten Zugriff und die Grenzen der Plattformverantwortung.',
            'sections' => [
                [
                    'title' => '1. Annahme der Bedingungen',
                    'body' => 'Durch die Nutzung von EduGames.uz akzeptiert der Nutzer diese Bedingungen. Wenn der Nutzer ihnen nicht zustimmt, sollte die Plattform nicht weiter verwendet werden.',
                ],
                [
                    'title' => '2. Verantwortung für das Konto',
                    'body' => 'Der Nutzer muss seine Zugangsdaten vertraulich behandeln und ist für Handlungen verantwortlich, die über sein Konto erfolgen. Bei Missbrauch, Identitätsvortäuschung oder wiederholten Regelverstößen kann der Zugriff eingeschränkt werden.',
                ],
                [
                    'title' => '3. Zulässige Nutzung',
                    'body' => 'Die Plattform darf nicht für rechtswidrige Handlungen, Betrug, Zugangsdatenmissbrauch, schädliche Automatisierung, Spam oder die missbräuchliche Nutzung von Bildungs- und Abrechnungsfunktionen verwendet werden. Versuche, technische, sicherheitsbezogene oder tarifliche Beschränkungen zu umgehen, sind unzulässig.',
                ],
                [
                    'title' => '4. Inhalte und geistiges Eigentum',
                    'body' => 'Plattform-Branding, Interface-Assets und geschützte Serviceinhalte bleiben Eigentum von EduGames.uz oder seiner Lizenzgeber. Der Nutzer ist für hochgeladene oder erstellte Inhalte verantwortlich und muss über die erforderlichen Nutzungsrechte verfügen.',
                    'items' => [
                        'Nutzer behalten die Rechte an den Inhalten, die sie erstellen oder auf die Plattform hochladen.',
                        'Nutzer räumen der Plattform eine nicht ausschließliche, unentgeltliche und räumlich unbeschränkte Lizenz in dem Umfang ein, der für die Erbringung des Dienstes erforderlich ist: diese Inhalte zu speichern, technisch zu verarbeiten, anzuzeigen und anderen Nutzern im Rahmen der Plattformfunktionen zugänglich zu machen. Die Lizenz ist auf diese Zwecke beschränkt.',
                        'Die vorstehende Lizenz wird allein zur Erbringung des Dienstes eingeräumt: Sie ist kein Kauf-, Vertriebs- oder Agenturvertrag. EduGames.uz stellt Nutzerinhalte nicht zum Verkauf, lizenziert sie außerhalb der oben beschriebenen Plattformfunktionen an niemanden und zahlt dafür weder Entgelt noch Lizenzgebühr, Umsatzbeteiligung oder sonstige Vergütung. Ebenso können Nutzer über die Plattform weder Inhalte noch ein Konto noch den Zugang dazu verkaufen — weder an andere Nutzer noch an Besucher.',
                        'Wird ein Konto gelöscht, werden die Daten, die seine Inhaberin oder seinen Inhaber identifizieren, aus den Inhalten entfernt. Bereits veröffentlichte Inhalte selbst können zu technischen und betrieblichen Zwecken aufbewahrt werden.',
                    ],
                ],
                [
                    'title' => '5. Bezahlte Dienste',
                    'body' => 'Für Abonnements und andere bezahlte Möglichkeiten gelten folgende Grundsätze:',
                    'items' => [
                        'Preis, Laufzeit und Inhalt richten sich nach den aktuellen Tarifinformationen.',
                        'Die Tariffunktionen werden nach der Zahlungsbestätigung aktiviert. Bei einer einmaligen Zahlung endet der Tarif mit dem Ablauf des gekauften Zeitraums; bei einem Abonnement löst das Ende des Zeitraums eine automatische Abbuchung aus und der Tarif läuft weiter; geht diese Abbuchung nicht durch, wiederholt der Zahlungsprovider sie für einen festgelegten Zeitraum, und der Tarif endet erst, wenn sie auch in diesem Zeitraum nicht durchgeht.',
                        'Erstattungsentscheidungen richten sich nach der Erstattungsrichtlinie, Providerbeschränkungen und den Fakten des Einzelfalls.',
                        'Endet ein Tarifzeitraum, werden die Materialien nicht gelöscht: Sie bleiben les- und spielbar, während das Bearbeiten der Materialien oberhalb des kostenlosen Kontingents eingeschränkt ist, bis wieder ein aktiver Tarif besteht. Das kostenlose Kontingent wird einmal pro Konto gewährt, und das Löschen eines Materials stellt ein bereits verbrauchtes Kontingent nicht wieder her.',
                    ],
                ],
                [
                    'title' => '6. Änderungen und Unterbrechungen des Dienstes',
                    'body' => 'EduGames.uz kann Funktionen, Preise, Oberflächen und technische Abläufe bei Bedarf ändern. Außerdem können vorübergehende Verlangsamungen oder Ausfälle durch Wartung, Providerprobleme oder Sicherheitsmaßnahmen auftreten.',
                ],
                [
                    'title' => '7. Haftungsbeschränkung',
                    'body' => 'EduGames.uz bemüht sich um einen zuverlässigen Service, garantiert jedoch nicht in allen Situationen eine unterbrechungsfreie Verfügbarkeit. Soweit nach den anwendbaren Vorschriften zulässig, ist die Haftung für mittelbare Schäden, Auswirkungen von Downtime oder Ausfälle dritter Provider begrenzt.',
                ],
                [
                    'title' => '8. Service-E-Mails',
                    'body' => 'Der Kontoinhaber erhält Service-E-Mails an die im Konto hinterlegte Adresse. Konto-, Sicherheits- und Zahlungsnachrichten sind Teil des Dienstes und werden immer zugestellt. Produktneuigkeiten, Angebote und Aktionen sowie Community-Nachrichten werden ohne gesonderte Anforderung an die im Konto hinterlegte Adresse gesendet. Diese drei Arten lassen sich jederzeit über den Abmeldelink in der Nachricht oder über die E-Mail-Einstellungen im Profil beenden, ohne dass dies Konto-, Sicherheits- oder Zahlungsnachrichten betrifft. Was bei einer solchen Wahl festgehalten wird, beschreibt die Datenschutzerklärung. Bei einer Zahlung mit einer internationalen Karte kann der Zahlungsprovider dem Nutzer Nachrichten im eigenen Namen senden — etwa einen Zahlungsbeleg oder den Hinweis, dass eine Kartenabbuchung nicht durchgegangen ist. Solche Nachrichten werden nicht im Namen von EduGames.uz versendet und gehören nicht zu den oben genannten Arten: Sie lassen sich weder über die Profileinstellungen von EduGames.uz noch über den Abmeldelink steuern.',
                ],
                [
                    'title' => '9. Kontakt',
                    'body' => 'Fragen zu den Nutzungsbedingungen können an :email gesendet werden.',
                ],
            ],
        ],
        'cookies' => [
            'title' => 'Cookie-Richtlinie',
            'icon' => 'authentication',
            'description' => 'Erklärt, welche Cookies für die Plattform erforderlich sind, wie Analysetools genutzt werden können und was sich bei Deaktivierung von Cookies ändert.',
            'sections' => [
                [
                    'title' => '1. Erforderliche Cookies',
                    'body' => 'EduGames.uz verwendet erforderliche Cookies und Sitzungsspeicher für den Login-Status, Betrugsschutz, die Integrität von CSRF/Sitzung, die Fortsetzung von Sprach- oder Regionseinstellungen und andere grundlegende Plattformfunktionen. Ein gesondertes langlebiges Cookie wird für nicht angemeldete Gäste gesetzt: Es enthält eine zufällige Kennung, die das eigene Ergebnis dieses Gastes zwischen den Runden in der Bestenliste eines kostenlosen Spiels hält und die außerdem erkennt, welche Bibliothekstitel der Browser öffnet, damit diese Öffnungen gezählt und das Tageslimit für Leseproben angewendet werden können. Es trägt keine Profildaten; die zugehörigen Ranglisteneinträge werden :guest_days Tage nach der Runde gelöscht, die Öffnungseinträge der Bibliothek :library_event_days Tage nach der Öffnung.',
                ],
                [
                    'title' => '2. Performance und Analytik',
                    'body' => 'Analyse- oder Messtechnologien können verwendet werden, um Traffic, Funktionsnutzung und Servicequalität besser zu verstehen. Diese Daten helfen dabei, Probleme zu erkennen und die Plattform schrittweise zu verbessern. Wenn Sie über einen Marketing-Link kommen, speichert ein Cookie :attribution_days Tage lang, um welche Kampagne es sich handelte, damit Ihre Registrierung dieser Kampagne zugeordnet werden kann; es dient nicht dazu, ein Profil über Sie zu erstellen, und wird nicht an die Inhaber der Kampagne weitergegeben.',
                ],
                [
                    'title' => '3. Browsersteuerung',
                    'body' => 'Der Nutzer kann Cookies in den Browsereinstellungen verwalten. Das Deaktivieren erforderlicher Cookies kann jedoch Authentifizierung, Zahlungsabläufe und andere zentrale Teile der Plattform beeinträchtigen.',
                ],
            ],
        ],
    ],
];
