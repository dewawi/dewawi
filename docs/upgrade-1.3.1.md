# Upgrade auf DEWAWI 1.3.1

Diese Anleitung führt eine bestehende Installation von **1.3.0** auf **1.3.1**. Installationen mit **1.2.2**,
**1.2.1**, **1.2.0** oder **1.1.9** gehen in einem Durchgang direkt auf 1.3.1 (Abschnitt 6); ältere Installationen
folgen zuerst den veröffentlichten Upgrades bis 1.1.9. Änderungen im Einzelnen: [CHANGELOG](../CHANGELOG.md).

1.3.1 enthält sechzehn Datenbankschritte im Übergang `1.3.0-1.3.1`. Sie legen neue Tabellen und Spalten an; bestehende
Daten werden nicht geändert, neue Spalten bleiben leer oder auf ihrem Vorgabewert, neue Tabellen leer. Was jeder
Schritt anlegt, beschreibt der [Migrationskatalog](../install/config/migrations/README.md):

| Schritt | Inhalt |
| --- | --- |
| `001` | Artikelgeneration und frühere oder andere Bezeichnungen eines Artikels (`itemalias`) für Suche und Import |
| `002` | Dokumentart, Sprache, Revision und Gültigkeit einer Download-Datei |
| `003` | Suchmaschinentitel und -beschreibung einer Produktseite |
| `004` | Zeitraum des Sonderpreises |
| `005` | Einkaufs- und Verkaufsfreigabe eines Artikels (bestehende Artikel bleiben freigegeben) |
| `006` | Kennung, Datentyp und Sichtbarkeit technischer Merkmale; **Terminal** |
| `007` | Hersteller-Preislisten und Listenpreise |
| `008` | Produktionspartner eines Artikels |
| `009` | Lieferanten eines Artikels und Lieferantenkonditionen |
| `010` | Protokoll bestätigter Produktimporte |
| `011` | Zustand der Produkte im Produktfeed einer Website |
| `012` | Website-Texte eines Artikels in weiteren Sprachen |
| `013` | Vorbereitete Antwortvorschläge im Posteingang (für alle Firmen und Postfächer aus) |
| `014` | Einheit numerischer Merkmale; **Terminal** |
| `015` | Bezugsbedingungen, Herkunft und Prüfung von Merkmalswerten; **Terminal** |
| `016` | Merkmalsvorlagen je technischer Produktgruppe; **Terminal** |

## 1. Voraussetzungen

- Unverändert: PHP 8.2 oder neuer (64 Bit), MariaDB 10.5, 10.6, 10.11 oder 11.4. Composer 2 braucht nur, wer das
  Quellcodearchiv statt des Installationspakets einspielt.
- Datenbankkonto: SELECT, INSERT, UPDATE, DELETE, **CREATE** und **ALTER** auf der DEWAWI-Datenbank. Die Update-Seite
  nennt fehlende Rechte mit Namen.
- **Terminal**: Die Schritte `006`, `014` und `015` bauen die Tabelle `itematr` (Artikelmerkmale) um, `016` die
  Tabellen `item` und `category`. Ein Plan mit ihnen läuft deshalb immer über den Terminalbefehl (Abschnitt 4),
  auch wenn die übrigen Schritte für sich im Browser laufen könnten. Während eines Umbaus warten Änderungen an
  der jeweiligen Tabelle, Lesezugriffe nicht; der Terminalbefehl hält ohnehin alle neuen Anfragen an.
- **Dauer** auf einem Testserver, abhängig von Platte und Last: je 100 000 Merkmalszeilen etwa 1 Sekunde für `006`,
  0,5 Sekunden für `014` und 1 Sekunde für `015`; je 100 000 Artikel etwa 1,5 Sekunden für `016`. Die übrigen
  Schritte brauchen Sekundenbruchteile. Eine Installation mit 535 Artikeln und knapp 7 000 Merkmalszeilen braucht
  für den ganzen Übergang wenige Sekunden.
- **Speicherplatz**: Jeder Umbau legt die Tabelle neu an; auf dem Datenbankserver muss mindestens so viel Platz frei
  sein, wie `item` und `itematr` zusammen belegen.

## 2. Vor dem Upgrade

1. **Sicherung** von Datenbank und Dateien vom selben Zeitpunkt anlegen und prüfen; Umfang wie für 1.2.0
   ([Sicherungsumfang](../tools/updates/DATABASE.md#backup-scope)), insbesondere `configs/mail-credentials.key` und
   `files/library/`. Die Sicherung ist wegen der Tabellenumbauten Pflicht, auch wenn die Update-Seite einen Teil der
   Schritte im Browser anbieten würde.
2. **Migrationsstand prüfen** (nur lesen):

   ```sql
   SELECT migration_id, status FROM dewawi_schema_migration WHERE migration_id LIKE '1.3.0-%';
   ```

   Erwartet: kein Ergebnis. Das Versionslabel entscheidet über keinen Schritt; maßgeblich ist allein
   `dewawi_schema_migration`. Ein Eintrag mit Status `failed` oder `started` blockiert das Update; dann vor dem
   Update den Abgleich klären ([Abgleich](sql-migration-reconciliation.md)), nichts von Hand löschen.

   **Installationen mit Entwicklungsständen aus `master`** nach dem Tag 1.3.0 zeigen hier bereits ausgeführte
   Schritte des Übergangs mit Status `completed`; die Update-Seite führt dann nur die fehlenden aus.

## 3. Dateien aktualisieren

Das **Installationspaket** `dewawi-1.3.1-<Commit>.zip` entpacken und die Programmdateien ersetzen; eigene `configs/`,
`files/` und `media/` behalten, die neue `.htaccess` mit hochladen. Das Paket enthält die Laufzeitbibliotheken
(`vendor/`); Composer ist nicht nötig. Vorher die Prüfsumme mit `SHA256SUMS` vergleichen.

Wer stattdessen das **Quellcodearchiv** des Tags verwendet, führt danach im Programmverzeichnis

```sh
composer install --no-dev
```

aus (ohne `vendor/` startet die Anwendung nicht). **Das Datenbank-Update unmittelbar anschließen**: Bis dahin
weist die Anwendung darauf hin, dass ein Datenbank-Update aussteht; es gehen keine Daten verloren.

## 4. Datenbank-Update

Mit dem Konto des Betreibers der Installation anmelden; nur ihm zeigt *Administration → System* den Eintrag
*Updates*.

1. *Administration → System → Updates*: **Updates vorbereiten**. Der Plan enthält `1.3.0-1.3.1/001`–`016` und nennt
   `006` als Grund für den Terminalbefehl.
2. **Update für Terminal freigeben**. Oben auf der Seite erscheint der vollständige Befehl
   (`php tools/update-hosting.php …`) mit **Befehl kopieren**.
3. Den Befehl einmal im Programmverzeichnis als Benutzer des Webservers ausführen. Er hält neue Anfragen an, führt
   die Schritte der Reihe nach aus, prüft die Historie und beendet die Wartung erst nach dem bestätigten Erfolg.
4. **Status neu lesen**: Die Seite meldet, dass die Datenbank auf dem aktuellen Stand ist.

**Alternativ im Terminal**: `php tools/migrate.php --config=… --environment=… --command=plan` und danach
`--command=apply`. Migrationen nie direkt in die Datenbank importieren.

**Konsolidierte Datei** (optional, nur Terminal): `update-1.3.0-1.3.1.sql` enthält dieselben Migrationen 001–016 mit
ihren Prüfsummen. Nach Prüfung der veröffentlichten SHA-256 ([Versionshinweise](release-1.3.1.md)) wird sie mit
`php tools/migrate.php --config=… --environment=… --command=plan --bundle=update-1.3.0-1.3.1.sql` geprüft und mit
`--command=apply` ausgeführt; eine vom Katalog abweichende Datei wird vor jeder Ausführung abgelehnt. Sie schreibt
dieselbe Migrationshistorie wie die Einzelschritte, bereits ausgeführte Schritte werden übersprungen. Sie gilt nur
für den Übergang von 1.3.0; ältere Installationen nutzen den Plan der Update-Seite (Abschnitt 6). Nie direkt in die
Datenbank importieren.

Fehlerfall und Sperren wie bei 1.2.0 ([upgrade-1.2.0.md](upgrade-1.2.0.md#4-datenbank-update)): Ein angenommener,
aber fehlgeschlagener Lauf bleibt in Wartung und wird nicht automatisch wiederholt. Ein abgebrochener Schritt kann
teilweise ausgeführt sein, besonders ein Tabellenumbau; vor jedem weiteren Versuch den tatsächlichen Stand prüfen
([Abgleich](sql-migration-reconciliation.md)) oder die Sicherung zurückspielen.

## 5. Nach dem Update

- **Artikel und Merkmale**: Alle bestehenden Artikel und Merkmale zeigen sich wie vorher. Merkmale haben noch keine
  Kennung, Einheit, Bezugsbedingung oder Prüfung, Artikel keine technische Produktgruppe, Aliasse, Lieferanten oder
  Listenpreise; Sichtbarkeiten bleiben bei der bisherigen Regel jedes Ausgabekanals. Einkauf und Verkauf bleiben für
  jeden Artikel freigegeben.
- **Websites**: Produktseiten, Feed und Downloads bleiben, wie sie waren, bis Suchmaschinentexte, Übersetzungen,
  Feed-Zustand oder Angaben zu Download-Dateien gepflegt werden.
- **E-Mail**: Vorbereitete Antwortvorschläge sind für jede Firma und jedes Postfach aus, bis eine Administratorin
  oder ein Administrator sie einschaltet.

## 6. Upgrade von 1.2.2, 1.2.1, 1.2.0 und 1.1.9

- **1.2.2**: Der Plan umfasst `1.2.2-1.3.0/001`–`004` und `1.3.0-1.3.1/001`–`016` in einem Durchgang, im Terminal;
  Ablauf wie in Abschnitt 4. Der erste E-Mail-Abruf danach verhält sich wie nach dem Upgrade auf 1.3.0
  ([upgrade-1.3.0.md, Abschnitt 5](upgrade-1.3.0.md#5-nach-dem-update)).
- **1.2.1**: Zusätzlich `1.2.1-1.2.2/001`–`004` davor; **1.2.0**: zusätzlich `1.2.0-1.2.1/001`; Ablauf wie in
  Abschnitt 4, ohne erneute Betreiberbestimmung.
- **1.1.9**: Folgt [upgrade-1.2.0.md](upgrade-1.2.0.md) mit den Quellen 1.3.1: Der Plan umfasst `1.1.9-1.2.0/001`–`038`
  und alle späteren Übergänge bis `1.3.0-1.3.1/016` in einem Durchgang, im **Terminal**. Danach bleibt die
  Installation in Wartung, bis der **Betreiber der Installation** bestimmt ist
  ([upgrade-1.2.0.md, Abschnitt 5](upgrade-1.2.0.md#5-nach-dem-update)).

## 7. Bekannte Einschränkungen

Siehe [CHANGELOG](../CHANGELOG.md), Abschnitt 1.3.1, *Bekannte Einschränkungen*.
