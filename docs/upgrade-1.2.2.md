# Upgrade auf DEWAWI 1.2.2

Diese Anleitung führt eine bestehende Installation von **1.2.1** auf **1.2.2**. Installationen mit **1.2.0**
oder **1.1.9** gehen in einem Durchgang direkt auf 1.2.2 (Abschnitt 6); ältere Installationen folgen zuerst
den veröffentlichten Upgrades bis 1.1.9. Änderungen im Einzelnen: [CHANGELOG](../CHANGELOG.md).

1.2.2 wird als Quellcodearchiv des Tags `1.2.2` veröffentlicht, ohne eigenes Installationspaket (siehe
[release-1.2.2.md](release-1.2.2.md)). Die Archive enthalten kein `vendor/`: nach dem Einspielen der Quellen
im Programmverzeichnis `composer install --no-dev` ausführen; es installiert genau die Versionen aus dem
mitgelieferten `composer.lock`. Anders als bei 1.2.1 tragen die Quellen des Tags die Versionsangabe
**1.2.2** und die Snapshot-Referenz selbst.

1.2.2 enthält Fehlerbehebungen, Sicherheitskorrekturen, Verbesserungen und neue Funktionen und vier
Datenbankschritte im Übergang `1.2.1-1.2.2`. Sie legen nur neue Tabellen und leere Spalten an; bestehende
Daten werden nicht geändert:

| Schritt | Inhalt |
| --- | --- |
| `001` | `shop.favicon` (Website-Symbol) |
| `002` | Tabellen `brand` und `itemlifecyclelog`, Spalten `item.brandid`, `item.seriesid`, `item.lifecycle`, `item.discontinuedate`; bestehende Artikel sind danach *aktiv*, ohne Marke, Baureihe und Datum |
| `003` | `task.processid` (Zuordnung einer Aufgabe zu einem Vorgang) |
| `004` | `libraryversion.mailmessageid` (Herkunft einer aus einer E-Mail übernommenen Datei) |

## 1. Voraussetzungen

- Unverändert: PHP 8.2 oder neuer (64 Bit), MariaDB 10.5, 10.6, 10.11 oder 11.4, dazu Composer 2 auf dem
  Rechner, der die Quellen einspielt.
- Datenbankkonto: SELECT, INSERT, UPDATE, DELETE, **CREATE** und **ALTER** auf der DEWAWI-Datenbank. Die
  Update-Seite nennt fehlende Rechte mit Namen.
- **Browser oder Terminal**: Die Schritte laufen im Browser, wenn der Server zur Reihe MariaDB 10.5 ab **10.5.29**
  oder zur Reihe 10.11 ab **10.11.14** gehört (10.6, 11.4 und andere Reihen immer im Terminal) und kein
  Galera-Cluster läuft, `innodb_instant_alter_column_allowed` nicht
  `never` ist und PHP `max_execution_time` 0 oder mindestens 30 Sekunden erlaubt. Sonst den Terminalbefehl
  verwenden (Abschnitt 4). Mit 25 bis 29 Sekunden bietet 1.2.2 den Browser zwar an, der Start kann aber an der
  Laufzeit scheitern, mit 25 Sekunden immer: Die Seite meldet dann, der Schritt benötige einen betreuten
  Terminallauf, und zeigt den Terminalbefehl; es wurde nichts ausgeführt, und die Freigabe bleibt bis zu ihrem
  Ablauf für den Terminalbefehl gültig.

## 2. Vor dem Upgrade

1. **Sicherung** von Datenbank und Dateien vom selben Zeitpunkt anlegen und prüfen; Umfang wie für 1.2.0
   ([Sicherungsumfang](../tools/updates/DATABASE.md#backup-scope)), insbesondere `configs/mail-credentials.key`
   und `files/library/`.
2. **Migrationsstand prüfen** (nur lesen):

   ```sql
   SELECT migration_id, status FROM dewawi_schema_migration WHERE migration_id LIKE '1.2.1-%';
   ```

   Erwartet: kein Ergebnis. Installationen, die Entwicklungsstände aus `master` nach dem Tag 1.2.1 eingespielt
   und Schritte des Übergangs schon ausgeführt haben, zeigen hier diese Schritte; die Update-Seite führt dann
   nur die fehlenden aus. Das Versionslabel entscheidet über keinen Schritt; maßgeblich ist allein
   `dewawi_schema_migration`. Ein Eintrag mit Status `failed` oder `started` blockiert das Update; dann vor
   dem Update den Abgleich klären ([Abgleich](sql-migration-reconciliation.md)), nichts von Hand löschen.

### Installationen aus dem Tag-Archiv 1.2.1

Eine Neuinstallation aus dem Quellcodearchiv des Tags `1.2.1` zeigt die Version **1.2.0** und hat keine
Migrationshistorie. Solche Datenbanken werden durch das Update nicht automatisch aktualisiert; die
Update-Seite verlangt stattdessen einen Abgleich nach
[sql-migration-reconciliation.md](sql-migration-reconciliation.md). Upgrades bestehender 1.2.0- und
1.2.1-Installationen mit Migrationshistorie sind nicht betroffen.

## 3. Dateien aktualisieren

Quellcodearchiv des Tags `1.2.2` entpacken und die Programmdateien ersetzen; eigene `configs/`, `files/`,
`media/` behalten, die neue `.htaccess` mit hochladen. Danach im Programmverzeichnis

```sh
composer install --no-dev
```

ausführen (ohne `vendor/` startet die Anwendung nicht). **Das Datenbank-Update unmittelbar anschließen**: Bis
dahin weist die Anwendung darauf hin, dass ein Datenbank-Update aussteht; es gehen keine Daten verloren.

## 4. Datenbank-Update

1. *Administration → System → Updates*: Plan vorbereiten. Er enthält `1.2.1-1.2.2/001`–`004`.
2. Plan freigeben und, wenn die Seite es anbietet, im Browser starten. Der Lauf pausiert die Installation
   nur für die Dauer der Schritte (Sekunden) und beendet die Wartung nach dem bestätigten Erfolg selbst.
   Betreiber und Rechte bleiben unverändert; eine erneute Betreiberbestimmung ist **nicht** nötig.
3. Ist der Server beim Start im Browser stark ausgelastet, kann der Start abgewiesen werden; die Seite zeigt
   dann „Freigegeben – Start ausstehend“. Die Freigabe bleibt bestehen: erneut *Jetzt im Browser starten* oder
   den angezeigten Befehl im Terminal ausführen.
4. Zeigt die Seite stattdessen einen Terminalbefehl (`php tools/update-hosting.php …`), diesen einmal als
   Benutzer des Webservers ausführen.

**Alternativ im Terminal**: `php tools/migrate.php --config=… --environment=… --command=plan` und danach
`--command=apply`. Migrationen nie direkt in die Datenbank importieren.

Fehlerfall und Sperren wie bei 1.2.0 ([upgrade-1.2.0.md](upgrade-1.2.0.md#4-datenbank-update)): ein
angenommener, aber fehlgeschlagener Lauf bleibt in Wartung und wird nicht automatisch wiederholt.

## 5. Nach dem Update

- **Artikel**: Alle bestehenden Artikel haben den Produktstatus *aktiv*; Websites und Shops zeigen wie bisher
  alle freigegebenen Artikel. Erst wer einen Artikel auf *ausgelaufen*, *archiviert* oder *in Entwicklung*
  setzt, nimmt ihn aus Websites, Suche, Sitemap, Produkt-Feed und Warenkorb.
- **Websites**: Das Website-Symbol (Favicon) und die Standardtexte im Reiter *E-Mails* sind optional; ohne
  Einstellung bleibt alles wie bisher.

### E-Mail-KI: Cron und Webserver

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

## 6. Upgrade von 1.2.0 und 1.1.9

- **1.2.0**: Der Plan umfasst `1.2.0-1.2.1/001` und `1.2.1-1.2.2/001`–`004` in einem Durchgang; Ablauf wie in
  Abschnitt 4, ohne erneute Betreiberbestimmung.
- **1.1.9**: Folgt [upgrade-1.2.0.md](upgrade-1.2.0.md) mit den Quellen 1.2.2: Der Plan umfasst
  `1.1.9-1.2.0/001`–`038`, `1.2.0-1.2.1/001` und `1.2.1-1.2.2/001`–`004` in einem Durchgang und läuft im
  **Terminal**. Danach bleibt die Installation in Wartung, bis der **Betreiber der Installation** bestimmt ist
  ([upgrade-1.2.0.md, Abschnitt 5](upgrade-1.2.0.md#5-nach-dem-update)).

## 7. Bekannte Einschränkungen

Siehe [CHANGELOG](../CHANGELOG.md), Abschnitt 1.2.2, *Bekannte Einschränkungen*.
