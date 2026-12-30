# Upgrade auf DEWAWI 1.3.3

Diese Anleitung führt eine bestehende Installation von **1.3.2** oder **1.3.1** auf **1.3.3**; beide haben denselben
Datenbankstand. Installationen mit **1.3.0** oder älter folgen zuerst [upgrade-1.3.1.md](upgrade-1.3.1.md) und
spielen dabei gleich die Dateien von 1.3.3 ein. Änderungen im Einzelnen: [CHANGELOG](../CHANGELOG.md).

Der Übergang `1.3.1-1.3.3` ist noch in Entwicklung; diese Anleitung wächst mit seinen Schritten. Was jeder Schritt
anlegt, beschreibt der [Migrationskatalog](../install/config/migrations/README.md):

| Schritt | Inhalt |
| --- | --- |
| `001` | Verarbeitung von Herstellerunterlagen: Formatregeln, Vorgänge, gelesene Dateien und Seitenbereiche |
| `002` | Bezugsbedingung als Teil der Kennung von Merkmalswerten und Vorlagenzeilen; **Terminal** |
| `003` | E-Mail: Zustellberichte erkennen (Ergebnis und betroffene Nachricht); **Terminal** |
| `004` | Nachweis der aus Herstellerunterlagen übernommenen Artikelfelder |
| `005` | Kennzeichen „öffentlich“ für Bezugsbedingungen; Werte an Betriebspunkten erscheinen öffentlich erst nach Freigabe ihrer Bedingung |
| `006` | Index für das Lesen der Merkmale eines Artikels (schnellere Produkt- und Kategorieseiten); **Terminal** |
| `007` | E-Mail: Art der nötigen Rückmeldung (schriftlich, Rückruf, Handlung, intern) |
| `008` | Wortlaut der Bezugsbedingungen in weiteren Sprachen |
| `009` | Titel der Merkmale und Merkmalsgruppen in weiteren Sprachen |

## 1. Voraussetzungen

- Unverändert: PHP 8.2 oder neuer (64 Bit), MariaDB 10.5, 10.6, 10.11 oder 11.4, Composer 2.
- **Terminal**: `002` baut die Tabelle `itematr` (Artikelmerkmale) neu, `003` die Tabelle `mailmessage` (E-Mails), `006`
  legt einen Index auf `itematr` an, die eine indizierte berechnete Spalte hat. Ein Plan mit diesem Schritt läuft deshalb
  über den Terminalbefehl, auch wenn die übrigen Schritte für sich im Browser laufen könnten.
- **Dauer** auf einem Testserver: für `002` etwa 1 Sekunde je 100 000 Merkmalszeilen (MariaDB 10.11 und 10.5); so lange
  warten Änderungen an Merkmalen, Lesezugriffe nicht. `003` braucht etwa 20 Sekunden (MariaDB 10.11) bis
  25 Sekunden (10.5) je GB der Tabelle `mailmessage`; so lange warten E-Mail-Abruf und -Synchronisation, Lesen geht
  bis auf kurze Momente weiter. `006` braucht 1,6–4,7 Sekunden bei 2 Millionen Merkmalszeilen; Lesen und Schreiben
  warten dabei nicht. `001`, `004` und `007` brauchen Sekundenbruchteile.
- **Speicherplatz**: Auf dem Datenbankserver muss mindestens so viel Platz frei sein, wie `itematr` und `mailmessage`
  zusammen belegen.

## 2. Vor dem Upgrade

1. **Sicherung** von Datenbank und Dateien vom selben Zeitpunkt anlegen und prüfen
   ([Sicherungsumfang](../tools/updates/DATABASE.md#backup-scope)). Die Sicherung ist wegen des Tabellenumbaus Pflicht.
2. **Migrationsstand prüfen** (nur lesen):

   ```sql
   SELECT migration_id, status FROM dewawi_schema_migration WHERE migration_id LIKE '1.3.1-1.3.3/%';
   ```

   Erwartet: kein Ergebnis, bei Entwicklungsständen aus `master` nur Schritte mit Status `completed`. Ein Eintrag
   mit Status `failed` oder `started` blockiert das Update; dann zuerst den [Abgleich](sql-migration-reconciliation.md)
   klären, nichts von Hand löschen.
3. **Keine anderen Zugriffe**: Während des Updates greift nichts anderes auf die Datenbank zu, also keine Sicherung,
   keine Berichte und keine SQL-Clients. Die Wartung hält nur die Anfragen der Anwendung an.

## 3. Dateien und Datenbank

Dateien ersetzen und `composer install --no-dev` ausführen wie in [upgrade-1.3.1.md, Abschnitt 3](upgrade-1.3.1.md#3-dateien-aktualisieren),
mit dem Quellcodearchiv des Tags `1.3.3`; danach das Datenbank-Update wie in
[Abschnitt 4](upgrade-1.3.1.md#4-datenbank-update): **Updates vorbereiten**, **Update für Terminal freigeben** und den
angezeigten Befehl einmal im Programmverzeichnis ausführen. Der Plan enthält die Schritte `1.3.1-1.3.3/001` und
folgende.

## 4. Wenn `002` anhält

- Hält eine lange Transaktion die Artikelmerkmale offen, wartet `002` bis zu 120 Sekunden; so lange warten auch
  Lesezugriffe auf Merkmale. Danach wird `002` als fehlgeschlagen vermerkt, und das Update hält an.
- Wird der Lauf zwischen den beiden Anweisungen von `002` abgebrochen, sind die Vorlagenzeilen schon geändert, die
  Artikelmerkmale noch nicht. Den Stand klärt nur der [Abgleich](sql-migration-reconciliation.md); nichts wird
  automatisch wiederholt. Vor jedem weiteren Versuch den tatsächlichen Stand prüfen oder die Sicherung zurückspielen.

## 5. Nach dem Update

Alle bestehenden Merkmalswerte bleiben, wie sie waren, mit Instanzen, Verlauf, Quellen und Prüfstatus. Kein Wert wird
einem Betriebspunkt zugeordnet; ein Merkmal kann ab jetzt je Bezugsbedingung einen eigenen Wert haben.

Vorhandene E-Mails bleiben unverändert. Zustellberichte, die nach dem Update abgerufen werden, nennen ihr Ergebnis und
die betroffene Nachricht; früher abgerufene Berichte bleiben ohne diesen Hinweis. Versandstatus, Zuordnung und
Vorgang einer Nachricht ändern sich nie durch einen Bericht.

KI-Hinweise, die nach dem Update entstehen, nennen die Art der nötigen Rückmeldung (schriftlich antworten, Rückruf,
eine andere Handlung, interne Arbeit). Frühere Hinweise bleiben ohne diese Angabe und werden nicht neu geprüft; sie
erscheinen und bereiten Antworten vor wie bisher. Antwortvorschläge auf Anfrage bleiben
möglich, nichts wird automatisch gesendet.
