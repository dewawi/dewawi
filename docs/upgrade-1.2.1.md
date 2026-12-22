# Upgrade auf DEWAWI 1.2.1

Diese Anleitung führt eine bestehende Installation von **1.2.0** auf **1.2.1**. Installationen mit **1.1.9**
gehen in einem Durchgang direkt auf 1.2.1 (Abschnitt 6); ältere Installationen folgen zuerst den
veröffentlichten Upgrades bis 1.1.9. Änderungen im Einzelnen: [CHANGELOG](../CHANGELOG.md).

Für das Upgrade das Installationspaket `dewawi-1.2.1.zip` verwenden (nachträglich gebaut am 22.12.2026, siehe
[release-1.2.1.md](release-1.2.1.md)). Es enthält genau die Quellen des Tags `1.2.1`, dazu die
Snapshot-Referenz 1.2.1 und die Versionsangabe **1.2.1**. Wer stattdessen die Quellen des Tags direkt
eingespielt hat, sieht noch die Versionsangabe **1.2.0**, und die Update-Seite markiert den Übergang 1.2.0 →
1.2.1 als „Unveröffentlicht“. Das ändert nichts am Ablauf: Maßgeblich ist allein die Migrationshistorie der
Datenbank.

1.2.1 enthält Fehlerbehebungen, Sicherheitskorrekturen, Verbesserungen und neue Funktionen und genau einen
Datenbankschritt: `1.2.0-1.2.1/001` ergänzt die Tabelle `mailsuggest` um die leeren Spalten `notes` und
`previous` (für die Überarbeitung von Antwortvorschlägen). Bestehende Daten werden nicht geändert.

## 1. Voraussetzungen

- Unverändert gegenüber 1.2.0: PHP 8.2 oder neuer, MariaDB 10.5, 10.6, 10.11 oder 11.4
  ([upgrade-1.2.0.md](upgrade-1.2.0.md#1-voraussetzungen)).
- Datenbankkonto: Für 1.2.0 → 1.2.1 genügen SELECT, INSERT, UPDATE, DELETE und **ALTER** auf der
  DEWAWI-Datenbank, dazu CREATE, solange die Tabelle `dewawi_system_update` fehlt (Installationen ohne
  bisherigen Update-Lauf im Browser). Ab 1.2.1 verlangt die Update-Seite nur noch die Rechte, die die offenen Schritte wirklich
  brauchen, und nennt fehlende mit Namen; Rechte auf Datenbanknamen mit maskiertem Unterstrich
  (`kunde\_dewawi`) werden erkannt.
- **Browser oder Terminal**: Der Schritt läuft im Browser, wenn der Server MariaDB **10.5.29** oder neuer
  bzw. **10.11.14** oder neuer ist, kein Galera-Cluster läuft, `innodb_instant_alter_column_allowed` nicht
  `never` ist und PHP `max_execution_time` 0 oder mindestens 25 Sekunden erlaubt. Sonst zeigt die
  Update-Seite den Terminalbefehl (Abschnitt 4).

## 2. Vor dem Upgrade

1. **Sicherung** von Datenbank und Dateien vom selben Zeitpunkt anlegen und prüfen; Umfang wie für 1.2.0
   ([Sicherungsumfang](../tools/updates/DATABASE.md#backup-scope)), insbesondere `configs/mail-credentials.key`
   und `files/library/`.
2. **Migrationsstand prüfen** (nur lesen):

   ```sql
   SELECT migration_id, status FROM dewawi_schema_migration WHERE migration_id LIKE '1.2.0-%';
   ```

   Erwartet: kein Ergebnis. Ein Eintrag `1.2.0-1.3.0/001` stammt aus einem unveröffentlichten
   Entwicklungsstand und darf auf einer dauerhaft genutzten Datenbank nicht vorkommen; dann vor dem Update
   den Abgleich klären ([Abgleich](sql-migration-reconciliation.md)), nichts von Hand löschen.

### Installationen mit neueren `master`-Ständen als 1.2.0

Wer nach dem 20.12.2026 Code aus `master` eingespielt hat, sieht die Versionsangabe **1.2.0** (Stände bis
22.12.2026) oder **1.2.1** (spätere Stände). Das Versionslabel steht nicht in der Datenbank und
entscheidet über keinen Schritt; maßgeblich ist allein
`dewawi_schema_migration`. Liefert die Abfrage oben kein Ergebnis und fehlen die Spalten `mailsuggest.notes`
und `mailsuggest.previous`, läuft das Update wie bei einer unveränderten 1.2.0-Installation: Paket einspielen,
`1.2.0-1.2.1/001` ausführen.

## 3. Dateien aktualisieren

Wie bei 1.2.0 ([upgrade-1.2.0.md](upgrade-1.2.0.md#3-dateien-aktualisieren)): vollständiges Paket entpacken,
eigene `configs/`, `files/`, `media/` behalten, die neue `.htaccess` mit hochladen. Composer wird nicht
benötigt. **Das Datenbank-Update unmittelbar anschließen**: Bis dahin zeigen Nachrichten im Posteingang, zu
denen Antwortvorschläge angeboten werden (Mandanten mit KI, Benutzer mit Antwortrecht), statt der Nachricht
den Hinweis, dass ein Datenbank-Update aussteht; Antwortvorschläge lassen sich bis dahin nicht anfordern,
überarbeiten oder übernehmen. Es gehen keine Daten verloren. Der KI-Worker und alle übrigen Bereiche
arbeiten weiter.

## 4. Datenbank-Update

1. *Administration → System → Updates*: Plan vorbereiten. Er enthält genau `1.2.0-1.2.1/001`.
2. Plan freigeben und, wenn die Seite es anbietet, im Browser starten. Der Lauf pausiert die Installation
   nur für die Dauer des Schritts (Sekunden) und beendet die Wartung nach dem bestätigten Erfolg selbst.
   Betreiber und Rechte bleiben unverändert; eine erneute Betreiberbestimmung ist **nicht** nötig.
3. Zeigt die Seite stattdessen einen Terminalbefehl (`php tools/update-hosting.php …`), diesen einmal als
   Benutzer des Webservers ausführen.

**Alternativ im Terminal**: `php tools/migrate.php --config=… --environment=… --command=plan` und danach
`--command=apply`. Optional mit der konsolidierten Datei `update-1.2.0-1.2.1.sql` aus den Release-Dateien
(SHA-256 prüfen): `--command=plan --bundle=update-1.2.0-1.2.1.sql`, dann `--command=apply
--bundle=update-1.2.0-1.2.1.sql`. Sie schreibt dieselbe Historie wie der einzelne Schritt; eine Datei, die
um ein Byte vom Katalog abweicht, wird vor jeder Ausführung abgewiesen. Migrationen und diese Datei nie direkt
in die Datenbank importieren.

Fehlerfall und Sperren wie bei 1.2.0 ([upgrade-1.2.0.md](upgrade-1.2.0.md#4-datenbank-update)): ein
angenommener, aber fehlgeschlagener Lauf bleibt in Wartung und wird nicht automatisch wiederholt.

## 5. Nach dem Update

- **E-Mail-Zustellmeldungen (Amazon SES/SNS)**: Wer Zustellmeldungen über `/email-delivery` empfängt, prüft in
  AWS, ob das HTTPS-Abonnement bestätigt ist; sonst die Bestätigung erneut anfordern oder das Abonnement neu
  anlegen. DEWAWI bestätigt es dann selbst.
- **KI-Antwortvorschläge** starten jetzt sofort und lassen sich überarbeiten; jede Überarbeitung zählt als
  eine KI-Anfrage des Tageslimits. Der Cron-Eintrag für `mail-ai.php` bleibt für Massenprüfungen und
  wartende Anfragen nötig.
- Keine weiteren manuellen Schritte.

## 6. Upgrade von 1.1.9

Eine 1.1.9-Installation folgt [upgrade-1.2.0.md](upgrade-1.2.0.md) mit dem Paket 1.2.1: Der Plan umfasst
`1.1.9-1.2.0/001`–`038` und `1.2.0-1.2.1/001` in einem Durchgang und läuft im **Terminal**. Danach bleibt die
Installation in Wartung, bis der **Betreiber der Installation** bestimmt ist
([upgrade-1.2.0.md, Abschnitt 5](upgrade-1.2.0.md#5-nach-dem-update)). Die Rechte- und Vorbereitungsschritte
aus dieser Anleitung gelten unverändert.

## 7. Bekannte Einschränkungen

Siehe [CHANGELOG](../CHANGELOG.md), Abschnitt 1.2.1, *Bekannte Einschränkungen*.
