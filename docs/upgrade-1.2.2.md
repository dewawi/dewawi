# Upgrade auf DEWAWI 1.2.2 (Entwurf)

**Stand: in Entwicklung, noch nicht veröffentlicht.** Diese Anleitung wird für das Upgrade von **1.2.1** auf
**1.2.2** fortgeschrieben und wächst mit jedem fertigen Block. Sie ersetzt bis zur Veröffentlichung keine
Freigabe; maßgeblich für den Inhalt von 1.2.2 ist der Abschnitt *Unreleased* im [CHANGELOG](../CHANGELOG.md).
Für ältere Installationen gelten zuerst die veröffentlichten Upgrades bis 1.2.1
([upgrade-1.2.1.md](upgrade-1.2.1.md)).

## Installationen aus dem Tag-Archiv 1.2.1

Eine Neuinstallation aus dem Quellcodearchiv des Tags `1.2.1` zeigt die Version **1.2.0** und hat keine
Migrationshistorie. Solche Datenbanken werden durch das Update nicht automatisch aktualisiert; die
Update-Seite verlangt stattdessen einen Abgleich nach
[sql-migration-reconciliation.md](sql-migration-reconciliation.md). Upgrades bestehender 1.2.0- und
1.2.1-Installationen mit Migrationshistorie sind nicht betroffen. Nach dem Einspielen der Quellen
`composer install --no-dev` ausführen; die Archive enthalten kein `vendor/`.

## E-Mail-KI: Cron und Webserver

Betrifft nur Installationen, die KI-Hinweise oder Antwortvorschläge im E-Mail-Posteingang nutzen. Kosten,
Tageslimit und Datenschutz ändern sich dadurch nicht. Details:
[E-Mail-Posteingang, Betrieb](mail-inbox.md#operator-checklist).

1. **Cron-Takt auf eine Minute.** Den bestehenden Eintrag für `application/cli/mail-ai.php --mode=run`
   von `*/5 * * * *` auf `* * * * *` umstellen:

   ```cron
   * * * * * APPLICATION_ENV=production /usr/bin/php8.2 /pfad/zu/dewawi/application/cli/mail-ai.php --mode=run
   ```

   Den Eintrag ersetzen, keinen zweiten hinzufügen. Ein Lauf, der startet, während ein anderer noch läuft,
   endet mit `busy` und schickt nichts doppelt. Der alte 5-Minuten-Takt funktioniert weiter, Prüfungen und
   Vorschläge im Hintergrund kommen dann nur später an. Der Eintrag für `mail-sync.php` bleibt unverändert.
   Nach den ersten Läufen mit `--mode=status` prüfen (ohne Netzwerkzugriff).

2. **Zeitlimits des Webservers.** Eine sofortige KI-Anfrage aus dem Browser wartet bis zu 30 Sekunden auf
   einen freien Platz und läuft danach höchstens 120 Sekunden.
   - PHP-FPM: `request_terminate_timeout` muss 0 (Standard) oder mindestens **150 Sekunden** sein. Ein
     kürzerer Wert beendet den Prozess ohne Aufräumen; die Anfrage bleibt dann bis zum Aufräumen des
     Hintergrunddienstes *unklar*.
   - Kürzere Grenzen eines vorgeschalteten Webservers oder Proxys (z. B. nginx `fastcgi_read_timeout`,
     Apache `ProxyTimeout`, oft 60 Sekunden) beenden nur das Warten des Browsers. Die Anfrage läuft weiter,
     die Seite liest den Stand selbst nach und zeigt das Ergebnis, sobald es da ist. Eine Erhöhung ist
     nicht nötig.

Das Upgrade ändert an der Konfiguration produktiver Server nichts von selbst; beide Punkte setzt der
Betreiber bei Bedarf.
