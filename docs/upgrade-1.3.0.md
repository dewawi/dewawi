# Upgrade auf DEWAWI 1.3.0


Diese Anleitung führt eine bestehende Installation von **1.2.2** auf **1.3.0**. Installationen mit **1.2.1**,
**1.2.0** oder **1.1.9** gehen in einem Durchgang direkt auf 1.3.0 (Abschnitt 6); ältere Installationen folgen
zuerst den veröffentlichten Upgrades bis 1.1.9. Änderungen im Einzelnen: [CHANGELOG](../CHANGELOG.md).

1.3.0 enthält vier Datenbankschritte im Übergang `1.2.2-1.3.0`. Sie legen nur eine neue Tabelle und neue Spalten an;
bestehende Daten werden nicht geändert:

| Schritt | Inhalt |
| --- | --- |
| `001` | `mailmessage.filecount` und `mailworker.filecursor`: Zahl der Anhänge ohne eingebettete Bilder; der E-Mail-Abruf zählt bestehende Nachrichten nach |
| `002` | `mailmessage.serverdeleted` und `mailfolder.deletedsync`: von einem anderen Mailprogramm zum Löschen markierte Nachrichten; der erste Abruf prüft jeden Ordner einmal vollständig |
| `003` | `item.archivepublic`: Archivseite für nicht mehr lieferbare Produkte; für alle bestehenden Artikel aus |
| `004` | Tabelle `itemrelation`: Nachfolger, Ersatz, Alternativen, Zubehör und Ersatzteile eines Artikels; leer |

## 1. Voraussetzungen

- Unverändert: PHP 8.2 oder neuer (64 Bit), MariaDB 10.5, 10.6, 10.11 oder 11.4, dazu Composer 2 auf dem
  Rechner, der die Quellen einspielt.
- Datenbankkonto: SELECT, INSERT, UPDATE, DELETE, **CREATE** und **ALTER** auf der DEWAWI-Datenbank. Die
  Update-Seite nennt fehlende Rechte mit Namen.
- **Terminal**: Die Schritte `001` und `002` bauen die Tabelle `mailmessage` um, weil sie einen Volltextindex
  hat. Ein Plan mit ihnen läuft deshalb immer über den Terminalbefehl (Abschnitt 4), auch wenn `003` und
  `004` für sich im Browser laufen könnten. Die Dauer wächst mit der Zahl gespeicherter Nachrichten: etwa
  0,2 Sekunden je 1 000 Nachrichten und Schritt auf einem Testserver, abhängig von Platte und Last. `003`
  und `004` brauchen Sekundenbruchteile.

## 2. Vor dem Upgrade

1. **Sicherung** von Datenbank und Dateien vom selben Zeitpunkt anlegen und prüfen; Umfang wie für 1.2.0
   ([Sicherungsumfang](../tools/updates/DATABASE.md#backup-scope)), insbesondere `configs/mail-credentials.key`
   und `files/library/`.
2. **Migrationsstand prüfen** (nur lesen):

   ```sql
   SELECT migration_id, status FROM dewawi_schema_migration WHERE migration_id LIKE '1.2.2-%';
   ```

   Erwartet: kein Ergebnis. Installationen, die Entwicklungsstände aus `master` nach dem Tag 1.2.2 eingespielt
   haben, zeigen hier Schritte des Übergangs; die Update-Seite führt dann nur die fehlenden aus. Das
   Versionslabel entscheidet über keinen Schritt; maßgeblich ist allein `dewawi_schema_migration`. Ein
   Eintrag mit Status `failed` oder `started` blockiert das Update; dann vor dem Update den Abgleich klären
   ([Abgleich](sql-migration-reconciliation.md)), nichts von Hand löschen.

   **Installationen mit Entwicklungsständen aus `master`**: Zeigt die Abfrage `1.2.2-1.3.0/001` und `002` mit
   Status `completed`, enthält der Plan nur noch `003` und `004`. Er läuft dann meist direkt im Browser
   (Abschnitt 4, Schritt 2).

## 3. Dateien aktualisieren

Die Quellen von 1.3.0 entpacken und die Programmdateien ersetzen; eigene `configs/`, `files/` und `media/`
behalten, die neue `.htaccess` mit hochladen. Danach im Programmverzeichnis

```sh
composer install --no-dev
```

ausführen (ohne `vendor/` startet die Anwendung nicht). **Das Datenbank-Update unmittelbar anschließen**: Bis
dahin weist die Anwendung darauf hin, dass ein Datenbank-Update aussteht; der E-Mail-Abruf wartet und ruft
nichts ab, es gehen keine Daten verloren.

## 4. Datenbank-Update

Mit dem Konto des Betreibers der Installation anmelden; nur ihm zeigt *Administration → System* den Eintrag
*Updates*.

1. *Administration → System → Updates*: **Updates vorbereiten**. Der Plan enthält `1.2.2-1.3.0/001`–`004` und
   nennt `001` als Grund für den Terminalbefehl.
2. **Update für Terminal freigeben**. Oben auf der Seite erscheint der vollständige Befehl
   (`php tools/update-hosting.php …`) mit **Befehl kopieren**. Enthält der Plan nur `003` und `004`, bietet
   die Seite auf geeigneten Servern stattdessen **Gesamten Auftrag freigeben und ausführen** an; dann
   entfallen die Schritte 3 und 4. Geeignet sind nur die Reihen MariaDB 10.5 ab 10.5.29 und 10.11 ab 10.11.14,
   jeweils ohne Galera-Cluster; auf 10.6, 11.4 und anderen Reihen läuft das Update immer im Terminal, und die
   Seite nennt den Grund.
3. Den Befehl einmal im Programmverzeichnis als Benutzer des Webservers ausführen. Er hält neue Anfragen an,
   führt die Schritte der Reihe nach aus, prüft die Historie und beendet die Wartung erst nach dem bestätigten
   Erfolg.
4. **Status neu lesen**: Die Seite meldet, dass die Datenbank auf dem aktuellen Stand ist.

**Alternativ im Terminal**: `php tools/migrate.php --config=… --environment=… --command=plan` und danach
`--command=apply`. Migrationen nie direkt in die Datenbank importieren.

**Konsolidierte Datei** (optional, nur Terminal): `update-1.2.2-1.3.0.sql` enthält dieselben Migrationen
001–004 mit ihren Prüfsummen. Nach Prüfung der veröffentlichten SHA-256
([Versionshinweise](release-1.3.0.md)) wird sie mit
`php tools/migrate.php --config=… --environment=… --command=plan --bundle=update-1.2.2-1.3.0.sql` geprüft
und mit `--command=apply` ausgeführt; eine vom Katalog abweichende Datei wird vor jeder Ausführung
abgelehnt. Sie schreibt dieselbe Migrationshistorie wie die Einzelschritte, bereits ausgeführte Schritte
werden übersprungen. Sie gilt nur für den Übergang von 1.2.2; ältere Installationen nutzen den Plan der
Update-Seite (Abschnitt 6). Nie direkt in die Datenbank importieren.

Fehlerfall und Sperren wie bei 1.2.0 ([upgrade-1.2.0.md](upgrade-1.2.0.md#4-datenbank-update)): Ein
angenommener, aber fehlgeschlagener Lauf bleibt in Wartung und wird nicht automatisch wiederholt. Ein
abgebrochener Schritt kann teilweise ausgeführt sein; vor jedem weiteren Versuch den tatsächlichen Stand
prüfen ([Abgleich](sql-migration-reconciliation.md)).

## 5. Nach dem Update

- **E-Mail**: Der erste Abruf nach dem Update zählt die Anhänge bestehender Nachrichten nach (in Portionen je
  Start) und prüft jeden Ordner einmal vollständig auf Löschmarkierungen anderer Mailprogramme; er dauert
  deshalb etwas länger. DEWAWI liest diese Markierungen nur, es setzt oder entfernt sie nie und löscht keine
  Nachricht auf dem Server.
- **Artikel**: Kein Artikel hat nach dem Update eine Archivseite; sie erscheint erst, wenn sie beim Artikel
  freigegeben wird. Artikelbeziehungen sind leer, bis sie angelegt werden.
- **Betrieb**: Die bisherige gemeinsame Datei `logs/ebay.log` enthält Einträge aller Mandanten; löschen, wenn sie
  nicht mehr gebraucht wird. Installationen, die vor 1.1.1 eingerichtet wurden, prüfen die Alt-Tabelle
  `shopaccount`, löschen sie und ändern noch gültige Zugänge im Zielshop (siehe *Sicherheit* im
  [CHANGELOG](../CHANGELOG.md)).

## 6. Upgrade von 1.2.1, 1.2.0 und 1.1.9

- **1.2.1**: Der Plan umfasst `1.2.1-1.2.2/001`–`004` und `1.2.2-1.3.0/001`–`004` in einem Durchgang; Ablauf wie in
  Abschnitt 4.
- **1.2.0**: Zusätzlich `1.2.0-1.2.1/001` davor; Ablauf wie in Abschnitt 4, ohne erneute Betreiberbestimmung.
- **1.1.9**: Folgt [upgrade-1.2.0.md](upgrade-1.2.0.md) mit den Quellen 1.3.0: Der Plan umfasst
  `1.1.9-1.2.0/001`–`038`, `1.2.0-1.2.1/001`, `1.2.1-1.2.2/001`–`004` und `1.2.2-1.3.0/001`–`004` in einem Durchgang,
  im **Terminal**. Danach bleibt die Installation in Wartung, bis der **Betreiber der Installation** bestimmt
  ist ([upgrade-1.2.0.md, Abschnitt 5](upgrade-1.2.0.md#5-nach-dem-update)).

## 7. Bekannte Einschränkungen

Siehe [CHANGELOG](../CHANGELOG.md), Abschnitt 1.3.0, *Bekannte Einschränkungen*.
