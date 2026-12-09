<?php

return [
    'title' => 'Benachrichtigungen',
    'common' => [
        'thanks_service' => 'Vielen Dank, dass Sie EduGames.uz nutzen.',
        'thanks_choice' => 'Vielen Dank, dass Sie EduGames.uz gewählt haben.',
        'thanks_support' => 'Vielen Dank für Ihre Unterstützung.',
    ],
    'page_title' => 'Benachrichtigungen',
    'page_subtitle' => 'Hier erscheinen Ihre neuesten Hinweise und Aktualisierungen.',
    'view_all' => 'Alle anzeigen',
    'mark_all_read' => 'Alle als gelesen markieren',
    'all_marked_read' => 'Alle Benachrichtigungen wurden als gelesen markiert.',
    'delete' => 'Löschen',
    'deleted' => 'Benachrichtigung gelöscht.',
    'delete_confirm_title' => 'Benachrichtigung löschen?',
    'delete_confirm_text' => 'Diese Benachrichtigung wird dauerhaft gelöscht.',
    'delete_confirm_yes' => 'Löschen',
    'delete_confirm_no' => 'Abbrechen',
    'summary' => ':total Benachrichtigungen, :unread ungelesen',
    'summary_no_unread' => ':total Benachrichtigungen',
    'empty_title' => 'Noch nichts vorhanden',
    'empty_text' => 'Neue Nachrichten erscheinen hier.',
    'empty_message' => 'Kein Nachrichtentext verfügbar.',
    'back_to_notifications' => 'Zurück zu den Benachrichtigungen',
    'read' => 'Gelesen',
    'unread' => 'Ungelesen',
    'open_link' => 'Link öffnen',
    'browser_push' => [
        'title' => 'Browser Push',
        'description' => 'Erhalten Sie wichtige Hinweise auch dann, wenn dieser Tab geschlossen ist.',
        'enable' => 'Aktivieren',
        'disable' => 'Deaktivieren',
        'enabled' => 'Browser Push ist für dieses Gerät aktiviert.',
        'disabled' => 'Browser Push ist für dieses Gerät derzeit aus.',
        'unsupported' => 'Dieser Browser unterstützt keine Push-Benachrichtigungen.',
        'blocked' => 'Die Benachrichtigungsberechtigung ist blockiert. Aktivieren Sie sie in den Browser-Einstellungen.',
        'syncing' => 'Status wird geprüft...',
        'prompt' => 'Aktivieren Sie es für sofortige Hinweise im Browser.',
        'subscribed' => 'Browser Push aktiviert.',
        'unsubscribed' => 'Browser Push deaktiviert.',
        'enable_failed' => 'Browser Push konnte nicht aktiviert werden.',
        'disable_failed' => 'Browser Push konnte nicht deaktiviert werden.',
    ],
    'untitled' => 'Unbenannte Benachrichtigung',
    'permission_request' => 'fordert die Berechtigung zur Änderung an',
    'project' => 'Projekt',
    'minutes_ago' => 'vor :count Minuten',
    'types' => [
        'info' => 'Info',
        'success' => 'Erfolg',
        'warning' => 'Warnung',
        'error' => 'Fehler',
    ],
    'billing' => [
        'payment_success_title' => 'Zahlung erfolgreich abgeschlossen',
        'payment_success_started_title' => 'Tarif :tarifname ist aktiv',
        'payment_success_extended_title' => 'Abo :tarifname wurde verlängert',
        'premium_eyebrow' => 'Ihr Tarif',
        'premium_valid_until' => 'Bis :date',
        'premium_cta' => 'Funktionen entdecken',
        'payment_receipt_cta' => 'Zahlungsverlauf',
        'renew_cta' => 'Tarif verlängern',
        'payment_success_message' => 'Herzlichen Glückwunsch — der Tarif <b>:plan</b> ist jetzt in Ihrem Konto aktiv. Ihre Zahlung über :amount :currency wurde bestätigt.',
        'payment_success_started_message' => 'Herzlichen Glückwunsch, <b>:name</b> — der Tarif <b>":tarifname"</b> ist jetzt in Ihrem Konto aktiv.
Alle <b>:tarifname</b>-Funktionen stehen Ihnen ab sofort offen.
<b>Gültig bis:</b> :expire_date
<b>Gezahlter Betrag:</b> :amount :currency
<a href=":support_url">Falls diese Zahlung nicht von Ihnen stammt, melden Sie sich sofort bei uns</a>
<b>Zahlungs-ID:</b> <code>:payment_id</code>
<b>Zahlungsart:</b> :provider · :platform
<b>:thanks</b>',
        'payment_success_extended_message' => 'Herzlichen Glückwunsch, <b>:name</b> — Ihr Abo <b>":tarifname"</b> wurde verlängert, ohne Unterbrechung.
Alle <b>:tarifname</b>-Funktionen bleiben Ihnen offen.
<b>Neues Enddatum:</b> :expire_date
<b>Bisheriges Enddatum:</b> :previous_expire_date
<b>Gezahlter Betrag:</b> :amount :currency
<a href=":support_url">Falls diese Zahlung nicht von Ihnen stammt, melden Sie sich sofort bei uns</a>
<b>Zahlungs-ID:</b> <code>:payment_id</code>
<b>Zahlungsart:</b> :provider · :platform
<b>:thanks</b>',
        'payment_failed_title' => 'Zahlung nicht abgeschlossen',
        'subscription_renewal_held_title' => 'Zahlung nicht bestätigt',
        'subscription_renewal_held_message' => 'Wir konnten Ihre Kartenverlängerung nicht bestätigen, deshalb ist der Zugang pausiert. Sie können jetzt erneut zahlen. Geht die frühere Abbuchung doch noch durch, wird sie Ihrem Tarif als zusätzlicher Zeitraum hinzugefügt — es geht nichts verloren.',
        'payment_success_queued_title' => ':tarifname verlängert sich am :start_date',
        'payment_success_queued_message' => 'Ihre Verlängerung von <b>":tarifname"</b> ist bezahlt. Sie beginnt am :start_date und gilt bis :expire_date; bis dahin bleibt Ihr aktueller Tarif bestehen. Bezahlt: :amount :currency. Zahlungs-ID: <code>:payment_id</code>.',
        'payment_failed_message' => 'Ihre Zahlung über :amount :currency für den Tarif :plan konnte nicht abgeschlossen werden. Zahlungs-ID: :payment_id. Versuchen Sie es erneut oder kontaktieren Sie den Support.',
        'subscription_granted_title' => 'Ihnen wurde der Tarif „:plan“ zugewiesen',
        'subscription_granted_message' => 'Herzlichen Glückwunsch, <b>:name</b> — der Tarif <b>":plan"</b> ist auf Ihrem Konto aktiv.
Alle im Tarif enthaltenen Funktionen stehen ab sofort zur Verfügung.
<b>Gültig bis:</b> :date
<b>Aktivierungsart:</b> zugewiesen von :actor
<a href=":support_url">Wenn Sie diese Aktivierung nicht erwartet haben, melden Sie sich sofort bei uns</a>
<b>:thanks</b>',
        'subscription_granted_payment_message' => 'Herzlichen Glückwunsch, <b>:name</b> — der Tarif <b>":plan"</b> ist auf Ihrem Konto aktiv.
Alle im Tarif enthaltenen Funktionen stehen ab sofort zur Verfügung.
<b>Gültig bis:</b> :date
<b>Zahlungsbetrag:</b> :amount :currency
<b>Zahlungsnummer:</b> <code>:payment_id</code>
<b>Aktiviert von:</b> :actor
<a href=":support_url">Wenn Sie diese Zahlung nicht veranlasst haben, melden Sie sich sofort bei uns</a>
<b>:thanks</b>',
        'subscription_revoked_title' => 'Administrator hat ein Abo widerrufen',
        'subscription_granted_queued_message' => 'Herzlichen Glückwunsch, <b>:name</b> — der Tarif <b>":plan"</b> beginnt am :start und gilt bis :date. Bis dahin bleibt Ihr aktueller Tarif bestehen. Zugewiesen von :actor. <a href=":support_url">Wenn Sie das nicht erwartet haben, kontaktieren Sie uns sofort</a>
<b>:thanks</b>',
        'subscription_granted_payment_queued_message' => 'Herzlichen Glückwunsch, <b>:name</b> — der Tarif <b>":plan"</b> beginnt am :start und gilt bis :date. Bis dahin bleibt Ihr aktueller Tarif bestehen. Betrag: :amount :currency. Zahlungs-ID: <code>:payment_id</code>. Zugewiesen von :actor. <a href=":support_url">Wenn Sie diese Zahlung nicht getätigt haben, kontaktieren Sie uns sofort</a>
<b>:thanks</b>',
        'subscription_revoked_message' => ':actor hat das Abo :plan in Ihrem Konto widerrufen. Der Zahlungsverlauf bleibt erhalten. Wenden Sie sich bei Fragen an den Support.',
        'subscription_auto_renew_stopped_title' => 'Automatische Verlängerung ausgeschaltet',
        'subscription_auto_renew_stopped_message' => ':actor hat Ihr Konto auf den Tarif :plan umgestellt. Die automatische Verlängerung wurde ausgeschaltet, weil der von Ihnen vereinbarte Preis nicht mehr gilt — bezahlen Sie den nächsten Zeitraum, um sie wieder einzuschalten.',
        'subscription_expiring_freeze_message' => 'Ihr Tarif :plan endet am :date. Verbleibende Zeit: :days Tag(e). Danach bleiben :sets Ihrer Sets lesbar und spielbar, können aber nicht mehr bearbeitet werden. Erneuern Sie früh, um sie weiter zu bearbeiten.',
        'subscription_ends_today_freeze_message' => 'Ihr Tarif :plan endet heute, am :date. Danach bleiben :sets Ihrer Sets lesbar und spielbar, können aber nicht mehr bearbeitet werden. Erneuern Sie jetzt, um sie weiter zu bearbeiten.',
        'subscription_lapsed_title' => 'Ihr Tarif ist abgelaufen',
        'subscription_lapsed_message' => 'Ihr Tarif :plan endete am :date. Ihre Sets sind weiterhin vorhanden und spielbar — erneuern Sie den Tarif, um sie wieder zu bearbeiten.',
        'subscription_lapsed_freeze_message' => 'Ihr Tarif :plan endete am :date, und :sets Ihrer Sets sind jetzt schreibgeschützt. Nichts wurde gelöscht und sie bleiben spielbar — erneuern Sie den Tarif, um sie wieder zu bearbeiten.',
        'subscription_plan_change_title' => 'Ihr Tarif wechselt bald',
        'subscription_plan_change_message' => 'Ihr Tarif :current endet am :date; danach gilt :next bis :end.',
        'subscription_plan_change_charge_message' => 'Ihr Tarif :current endet am :date; um dieses Datum wird Ihre gespeicherte Karte für :next belastet.',
        'subscription_plan_change_today_message' => 'Ihr Tarif :current endet heute; danach gilt :next bis :end.',
        'subscription_plan_change_today_charge_message' => 'Ihr Tarif :current endet heute; die Abbuchung für :next von Ihrer gespeicherten Karte steht noch aus.',
        'subscription_plan_change_today_charge_title' => 'Ihr Tarifwechsel steht aus',
        'subscription_plan_change_today_title' => 'Ihr Tarif wechselt heute',
        'subscription_expiring_title' => 'Ihr Abo endet bald',
        'subscription_expiring_message' => 'Ihr Tarif :plan endet am :date. Verbleibend: :days Tag(e). Verlängern Sie rechtzeitig, um den Zugriff zu behalten.',
        'subscription_ends_today_title' => 'Ihr Abo endet heute',
        'subscription_ends_today_message' => 'Ihr Tarif :plan endet heute, am :date. Verlängern Sie jetzt, um den Zugriff ohne Unterbrechung zu behalten.',
        'free_expiring_title' => 'Ihr kostenloser Zeitraum endet bald',
        'free_expiring_message' => 'Ihr kostenloser Zeitraum endet am :date. Verbleibend: :days Tag(e). Wählen Sie einen Tarif, um weiterhin Spiele und Materialien zu erstellen und zu bearbeiten.',
        'free_ends_today_title' => 'Ihr kostenloser Zeitraum endet heute',
        'free_ends_today_message' => 'Ihr kostenloser Zeitraum endet heute, am :date. Wählen Sie einen Tarif, um weiter zu erstellen und zu bearbeiten; bereits Erstelltes bleibt verfügbar.',
        'subscription_ended_title' => 'Ihr Abonnement ist beendet',
        'subscription_ended_message' => 'Ihr Abonnement :plan ist beendet und die kostenpflichtigen Funktionen stehen nicht mehr zur Verfügung. Sie können den Zugang jederzeit durch die Wahl eines Tarifs wiederherstellen.',
        'renewal_failed_title' => 'Automatische Verlängerung fehlgeschlagen',
        'renewal_failed_without_period_title' => 'Automatische Verlängerung fehlgeschlagen',
        'renewal_failed_message' => 'Die automatische Abbuchung für :plan über :provider ist fehlgeschlagen. Die Karte wird automatisch erneut versucht, und Ihr Zugang bleibt bis :expire_date erhalten. Wenden Sie sich an den Support, wenn die Karte ersetzt werden muss.',
        'renewal_failed_without_period_message' => 'Die automatische Abbuchung für :plan über :provider ist fehlgeschlagen. Die Karte wird automatisch erneut versucht. Wenden Sie sich an den Support, wenn die Karte ersetzt werden muss.',
    ],
    'account' => [
        'new_device_title' => 'Anmeldung von einem neuen Gerät',
        'new_device_message' => "Ihr Konto wurde über einen Browser angemeldet, den wir bisher nicht gesehen haben.\n<b>Browser:</b> :device\n<b>Standort:</b> :location\n<b>Zeit:</b> :time\nFalls Sie das nicht waren, ändern Sie Ihr Passwort und beenden Sie diese aktive Sitzung in Ihrem Profil.",
        'known_device_title' => 'Anmeldung von einem neuen Ort',
        'known_device_message' => "Ihr Konto wurde über einen bekannten Browser angemeldet, aber über ein Netzwerk, das wir bisher nicht gesehen haben.\n<b>Browser:</b> :device\n<b>Standort:</b> :location\n<b>Zeit:</b> :time\nFalls Sie das nicht waren, ändern Sie Ihr Passwort und beenden Sie diese aktive Sitzung in Ihrem Profil.",
        'verified_title' => 'Konto verifiziert',
        'verified_message' => 'Ein Administrator hat Ihr Konto verifiziert. Verifizierungsgebundene Funktionen sind jetzt verfügbar.',
        'unverified_title' => 'Verifizierungsstatus aktualisiert',
        'unverified_message' => 'Ein Administrator hat Ihren Verifizierungsstatus entfernt. Kontaktieren Sie den Support, wenn Sie Hilfe benötigen.',
        'banned_title' => 'Kontozugriff eingeschränkt',
        'banned_message' => 'Ein Administrator hat den Zugriff auf Ihr Konto vorübergehend eingeschränkt. Wenn Sie dies für einen Fehler halten, kontaktieren Sie den Support.',
        'unbanned_title' => 'Kontozugriff wiederhergestellt',
        'unbanned_message' => 'Ein Administrator hat den Zugriff auf Ihr Konto wiederhergestellt. Sie können sich erneut anmelden.',
        'role_changed_title' => 'Kontorolle aktualisiert',
        'role_changed_message' => 'Ein Administrator hat Ihre Kontorolle auf :role geändert.',
        'password_changed_title' => 'Kontopasswort geändert',
        'password_changed_message' => ':actor hat Ihr Kontopasswort über den Adminbereich geändert. Bestehende Sitzungen wurden beendet.',
        'email_preferences_title' => 'E-Mail-Einstellungen geändert',
        'email_preferences_message' => 'Ein Administrator hat geändert, welche E-Mail-Kategorien Ihr Konto erhält. Sie können sie in Ihrem Profil selbst prüfen und ändern.',
        'password_reset_requested_title' => 'Passwortzurücksetzung angefordert',
        'password_reset_requested_message' => ':actor hat im Adminbereich eine Passwortzurücksetzung angefordert. Die Anweisungen wurden an Ihre E-Mail-Adresse gesendet.',
        'email_changed_title' => 'E-Mail-Adresse des Kontos geändert',
        'email_changed_message' => 'Die E-Mail-Adresse Ihres Kontos wurde auf :email geändert. Falls Sie das nicht waren, wenden Sie sich sofort an den Support.',
        'placeholder_email_title' => 'Geben Sie Ihre E-Mail-Adresse an',
        'placeholder_email_message' => 'Ihr Konto wurde ohne E-Mail-Adresse von der alten Website übernommen. Hinterlegen Sie im Profil Ihre echte E-Mail-Adresse, um Ihr Passwort zurücksetzen und wichtige Nachrichten erhalten zu können.',
    ],
    'senders' => [
        'system' => 'System',
        'admin' => 'Administrator',
        'operator' => 'Operator',
        'user' => 'Benutzer',
    ],
    'relative' => [
        'second' => '{1} :count Sekunde|[2,*] :count Sekunden',
        'minute' => '{1} :count Minute|[2,*] :count Minuten',
        'hour' => '{1} :count Stunde|[2,*] :count Stunden',
        'day' => '{1} :count Tag|[2,*] :count Tage',
        'month' => '{1} :count Monat|[2,*] :count Monate',
        'year' => '{1} :count Jahr|[2,*] :count Jahre',
        'ago' => 'zuvor',
        'from_now' => 'später',
    ],
    'email_categories' => [
        'transactional' => 'Konto und Sicherheit',
        'transactional_help' => 'Anmeldehinweise, Belege und Kontoänderungen.',
        'updates' => 'Produkt-Updates',
        'updates_help' => 'Neues zu Funktionen, Releases und Serviceänderungen.',
        'promotions' => 'Angebote und Aktionen',
        'promotions_help' => 'Rabatte, Kampagnen und saisonale Angebote.',
        'social' => 'Community',
        'social_help' => 'Aktivität von Lehrkräften und Gruppen, denen Sie folgen.',
    ],
    'email' => [
        'greeting' => 'Hallo :name',
        'open' => 'Öffnen',
        'unsubscribe' => 'Abmelden',
        'category_note_opt_out' => 'Dies ist eine :category-Nachricht zu Ihrem Konto. Sie können sie jederzeit abbestellen.',
        'sender_note' => 'Gesendet von :app.',
        'unsubscribe_confirm_title' => 'Von :category abmelden?',
        'unsubscribe_confirm_description' => 'Sie erhalten diese Nachrichten nicht mehr: :category',
        'unsubscribe_action' => 'Abmelden',
        'unsubscribed_title' => 'Sie sind abgemeldet',
        'unsubscribed_description' => 'Wir senden Ihnen keine :category-Nachrichten mehr.',
        'resubscribe_action' => 'Erneut anmelden',
        'back_home' => 'Startseite',
        'unsubscribed_status' => 'Ihre Auswahl ist gespeichert.',
        'resubscribed_status' => 'Ihre Auswahl ist gespeichert.',
        'acting_on_address' => 'Dies betrifft :email',
        'all_preferences' => 'Alle Einstellungen',
        'link_expired_title' => 'Dieser Link funktioniert nicht mehr',
        'link_expired_description' => 'Abmeldelinks laufen ab und lassen sich nur aus der Nachricht öffnen, mit der sie gekommen sind. Öffnen Sie Ihre Einstellungen, um zu ändern, was Sie erhalten.',
        'transactional_note' => 'Konto- und Sicherheitsnachrichten werden immer zugestellt und lassen sich nicht abschalten.',
    ],
];
