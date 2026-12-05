# Abgleich einer abweichenden 1.1.8-Datenbankbasis

Stand: 05.12.2026. Grundlage sind ausschließlich die vom Betreiber bereits
mitgeteilten SQL-Diagnosen: MariaDB 10.5.29, Datenbankname `cloud`, zehn
Abweichungen. Codex hat keine Verbindung zu dieser Datenbank hergestellt und
fordert keine Kundendaten, Zugangsdaten oder Signaturinhalte an. Der Datenbankname
ist eine Diagnoseangabe, keine freigegebene Verbindungsadresse.

Veröffentlichte Referenz: Tag `1.1.8`, Commit
`7ceb5e6b3c278d45eba2881ee1b4ff22edf8282c`, eingefrorene Definition in
`tools/migrations/baseline-1.1.8.json`. Referenz, historische SQL-Datei,
Einzelmigrationen 001–005, Katalog und Anwendungsversion bleiben unverändert.
Dies ist ein gesondert freizugebender Reparaturplan für Voraussetzungen der Basis,
keine neue Migration, keine 006 und kein alternativer Updater.

## Bewertung der zehn Unterschiede

| Gemeldeter Zustand | Referenz / Codebezug | Lösung und Grenze |
| --- | --- | --- |
| `archive` fehlt; `xarchive` leer und strukturell passend | `archive`: InnoDB/utf8, `id` INT AUTO_INCREMENT PK, `year` INT NOT NULL, `month` VARCHAR(255) NOT NULL, `data` TEXT NOT NULL, `clientid` INT NOT NULL. `Statistics_Model_DbTable_Archive` verwendet den Namen `archive`; das ist die Legacy-Statistiktabelle. | Kein Tabellenalias in M1: der Code braucht den richtigen Namen. Nach vollständigem Struktur-, Leerstands- und Abhängigkeitsnachweis `RENAME TABLE xarchive TO archive`. Bereits vorhandenes `archive`, abweichende Definition, Daten oder Abhängigkeiten führen zum Abbruch. |
| `config.sesfeedbacktopicarn`-Index fehlt | Nicht eindeutiger vollständiger BTREE auf `sesfeedbacktopicarn`; `Config::getBySesFeedbackTopicArn()` sucht darüber den Feedback-Mandanten. | Fehlendes Schemaelement. Index nur ergänzen, wenn unter keinem Namen eine vollständig gleichwertige Definition vorhanden ist. Bei vorhandenem Äquivalent dessen Umbenennung gesondert prüfen, nicht duplizieren. |
| `internet.contactid` indiziert `parentid` | Referenzname `parentid`; einfacher nicht eindeutiger BTREE ohne Präfix, aufsteigend. Adress-/Mehrfachdatenmodell arbeitet mit `parentid`; kein entsprechender Indexhint im untersuchten Anwendungscode. | Genau dieser bekannte Alias wird nur bei vollständiger Definitionsgleichheit akzeptiert. Kein zusätzlicher Index und keine Datenänderung. |
| `phone.contactid` indiziert `parentid` | Entsprechend `internet`. | Dieselbe eng begrenzte Prüfung, nur für dieses Tabellen-/Namenspaar. |
| `warehouse.active` indiziert `activated` | Referenzname `activated`; einfacher nicht eindeutiger vollständiger aufsteigender BTREE. Warehouse-Modelle verwenden dieselbe Tabelle. | Nur dieser bekannte Alias bei vollständiger Gleichheit; keine Duplizierung. |
| `item.shopid DEFAULT 0` | INT NOT NULL **ohne Default**. Shopzuordnung wird in Artikel-/Shopkontexten verarbeitet. | Kein gleichwertiger Default: ausgelassene Werte verhalten sich unterschiedlich. Nur Default entfernen, bestehende Werte einschließlich 0 erhalten. Implizite Inserts müssen anschließend wie auf der veröffentlichten Basis scheitern; Integrationen vorher prüfen. |
| `slug.entityid DEFAULT 0` | INT NOT NULL ohne Default; `Admin_Model_DbTable_Slug` verwendet die Entitäts-ID zusammen mit Modul, Controller, Shop und Mandant. | Nur Default entfernen. Keine Umdeutung oder Löschung vorhandener 0-Werte. Derselbe Integrationshinweis wie bei `item.shopid`. |
| `shopinquiryform.quotetemplateid TEXT NULL`, gemeldeter vorhandener Wert `100` | INT NOT NULL ohne Default. `InquiryController` liest eine positive ID über den mandantenbezogenen, aktiven, nicht gelöschten `Shops_Model_DbTable_Template`; 0 wählt den vorhandenen Fallback. | TEXT/NULL ist kein Schemaäquivalent. Vor Konvertierung alle Zeilen auf NULL, leere/nicht kanonische Werte und Wertebereich prüfen. Nur bei null Fehlern zu INT NOT NULL ändern. `100` bleibt 100. Keine automatische NULL→0-Umsetzung oder Wahl einer anderen Vorlage. |
| `task.contactpersonid` fehlt | INT NULL DEFAULT NULL. Die veröffentlichte Basis enthält die optionale Personenzuordnung; aktuelles Task-Modell darf diese Basis nicht durch eine schwächere Definition ersetzen. | Spalte ergänzen, bisherige Zeilen erhalten NULL. Keine historische Personenzuordnung erfinden. |
| `user.emailsignature LONGTEXT`, vier Werte >65.535 Byte, Maximum 128.430 Byte | Referenz TEXT NULL DEFAULT NULL in utf8/utf8_general_ci. Bootstrap übernimmt den Wert; E-Mail-Helper und `DEEC_Email` setzen ihn ohne entsprechende 65.535-Byte-Grenze in den Nachrichtentext ein. | LONGTEXT erhalten. Nur für genau diese Spalte akzeptiert M1 die größere Kapazität, wenn Nullbarkeit, Default, Extra, Zeichensatz, Kollation und Generierung ansonsten exakt stimmen. Niemals auf TEXT verkürzen, abschneiden oder per SUBSTRING konvertieren. |

Die Kompatibilitätsprüfung akzeptiert damit ausschließlich vier bekannte
Schemaäquivalente. Sie korrigiert keine Objekte oder Daten und registriert keine
Historie. Die sechs verbleibenden Abweichungen bleiben Fehler. Ein falsch
definierter kanonischer Index wird auch dann nicht akzeptiert, wenn daneben ein
korrekter Alias existiert. Beliebige Indexnamen, zusammengesetzte/eindeutige/
präfixierte/falsch sortierte Indizes oder andere Textspalten werden nicht allgemein
freigegeben. Auch MEDIUMTEXT wird nicht als neue pauschale Ausnahme eingeführt.

`verifyBaseline()` gibt weiterhin das tatsächliche Schema zurück. Die gebundene
Plan-Prüfsumme enthält die realen Indexnamen und LONGTEXT-Definition, keine fiktiv
normalisierte Referenz. Alle übrigen Typ-, Default-, Tabellen-, Engine-,
Kollations-, Index- und Fremdschlüsselprüfungen sowie die M1/M2G-Ausführungsschranken
bleiben maßgeblich. Eine erfolgreiche Basisprüfung beweist weiterhin keine
historischen Datenübernahmen.

## Noch nötige Informationen ausschließlich lesend ermitteln

Die kopierfertigen Abfragen stehen in
[sql-baseline-1.1.8-check.sql](sql-baseline-1.1.8-check.sql). Sie enthalten nur
SELECT und SHOW. Der Betreiber führt sie bei Bedarf selbst aus; Ergebnisse und
optionale Signatur-Manifeste bleiben dort. Es werden keine Kundendaten an Codex
übermittelt oder zur Vervollständigung dieser Entwicklung vorausgesetzt.

Entscheidend fehlen in der Zusammenfassung noch diese Nachweise:

- Vollständige Definitionen einschließlich Zeichensätzen, Nullbarkeit, Defaults,
  Schlüsselreihenfolge/Präfixen und Engine; Namensgleichheit oder einzelne
  Spaltennamen genügen nicht. Der komplette Datenbankbestand muss die unveränderte
  eingefrorene Referenz erfüllen, nicht lediglich diese zehn Positionen.
- Existiert `archive` inzwischen? Ist `xarchive` tatsächlich leer und exakt passend,
  gibt es eingehende/ausgehende Fremdschlüssel, Trigger, Views, Routinen oder Events?
  Fehlende Metadatenrechte oder nicht sichtbare Definitionen bedeuten Abbruch,
  nicht „keine Abhängigkeiten“. Externe SQL-Clients/Jobs sind zusätzlich betrieblich
  zu prüfen; ein SQL-Katalog kann deren Abhängigkeiten nicht vollständig beweisen.
- Besteht der SES-Index vielleicht unter anderem Namen? Die Indexabfrage zeigt
  alle Indexteile. Bei einem vollständig gleichen Index wird kein zweiter gebaut.
  Bei bloßem Namensunterschied ist statt ADD INDEX nur eine nach Vorlageprüfung
  individuell freigegebene Umbenennung zulässig, zum Beispiel:
  `ALTER TABLE config RENAME INDEX tatsächlich_geprüfter_name TO sesfeedbacktopicarn;`
  Der tatsächliche Name muss aus den lesenden Ergebnissen stammen.
- Wie viele Formularzeilen sind NULL, leer oder nicht kanonisch numerisch? Der
  gemeldete einzige vorhandene Wert 100 beweist keine vollständige NULL-Freiheit.
  Die Abfrage prüft auch Überlauf und verdeckte Zeichen. Nach fehlerfreier
  Typprüfung werden positive Vorlagenreferenzen beziehungsweise der 0-Fallback
  gegen den bestehenden Mandanten-/Aktiv-/Löschkontext geprüft. Unklare Referenzen
  nicht durch eine neue Vorlagen-ID ersetzen.
- Sind M1-/M2G-Infrastruktur oder bereits gestartete/fehlgeschlagene Aufträge
  vorhanden? Die Abfragen zur Historie nur ausführen, wenn deren Tabellen existieren.
  Ungeklärte Historie, Checksummen oder Wartungs-/Auftragszustände zuerst separat
  aufklären. Keine Registrierung aus Tabellenexistenz oder Versionsnummer ableiten.

Wenn die Tabelleninventur eine vorhandene M1-Historie bestätigt, kann der Betreiber
lokal diese rein lesende Abfrage kopieren:

```sql
SELECT migration_id, checksum, definition_checksum, status, statement_number,
       started_at, completed_at, error_code
FROM dewawi_schema_migration
ORDER BY started_at, migration_id;
```

Nur bei ebenfalls vorhandener M2G-Tabelle:

```sql
SELECT id FROM dewawi_system_update ORDER BY id;
```

Bei einer nicht vorhandenen Tabelle die jeweilige Abfrage auslassen, nichts
anlegen. Vorhandene Aufträge oder unklare Definitionen über den bestehenden
Updater/Betriebsablauf prüfen; keine Payloads oder Sitzungsdaten an Codex senden.

Die Datentypprüfung verlangt bewusst kanonische nichtnegative Dezimaldarstellung
im Bereich 0…2147483647, ohne führende Nullen, Leerraum, Zeilenumbruch oder Vorzeichen.
Ein unklarer Wert ist ein Abbruchgrund, keine automatische Bereinigungsregel.

## Gesonderter SQL-Abgleichplan

Die prüfbare Vorlage steht in
[sql-baseline-1.1.8-reconcile.sql](sql-baseline-1.1.8-reconcile.sql). Ihr anfängliches
SIGNAL verhindert einen gewöhnlichen Gesamtimport. Das ist kein Schutz gegen einen
bewusst fortsetzenden SQL-Client: kein `--force`, kein „Fehler ignorieren“, kein
unbeaufsichtigter Dateiimport. Der Betreiber darf erst nach Prüfung und eigener
Freigabe einzelne passende Anweisungen in derselben kontrollierten Sitzung wählen.
Codex führt diese Anweisungen ausschließlich in Wegwerfdatenbanken aus.

Vor Freigabe: Installation und Datenbank eindeutig bestimmen, verwendeten
Code-/Referenzstand sichern, vollständige Sicherung und Wiederherstellbarkeit
nachweisen, aktuelle Vorher-Manifeste erstellen und alle Schreiber einschließlich
alter Anfragen, Cron, Importen und direkter Integrationen stoppen. Die Datenbank-
Wartung allein ersetzt diese Betriebsvoraussetzungen nicht. DDL und Metadatenlocks
brauchen ein Wartungsfenster; DDL kann implizit committen und ist nicht als gesamter
Plan transaktional zurückrollbar.

Anschließend nur nach erfülltem Einzelnachweis:

1. Strengen Session-SQL-Modus verwenden. Aufgezeichnete Einstellungen und
   `foreign_key_checks=1` prüfen; Prüfungen nicht abschalten.
2. Leeres, exakt geprüftes `xarchive` nach `archive` umbenennen. Wenn Daten oder
   Abhängigkeiten vorhanden sind, ist dieser Zweig nicht freigegeben. Keine Tabelle
   löschen oder blind eine Ersatz-/Doppeltabelle anlegen.
3. Fehlenden SES-Index ergänzen **oder** ein nachweislich gleiches vorhandenes
   Äquivalent gezielt umbenennen. Nicht beide Alternativen ausführen.
4. Nur die beiden falschen Defaults entfernen. Typ/Nullbarkeit und vorhandene
   Geschäftswerte bleiben erhalten. Anwendungen/Integrationen, die Pflichtwerte
   auslassen, vor Freigabe gegen das veröffentlichte Verhalten prüfen.
5. `quotetemplateid` nur bei vollständig fehlerfreier Prüfung zu INT NOT NULL
   konvertieren. Der Wert 100 bleibt unverändert; es wird keine Vorlage angelegt,
   freigegeben, umgehängt oder mandantenübergreifend geteilt.
6. Fehlendes `task.contactpersonid` als INT NULL ergänzen. NULL dokumentiert hier
   die fehlende historische Zuordnung, nicht eine rekonstruierte Kontaktperson.

Es gibt keine DDL-Anweisung für die drei gleichwertigen bestehenden Indizes und
keine Typverkleinerung oder Datenänderung der Signaturen.

## Nachher-Prüfungen und zwingende Abbruchbedingungen

Nach **jedem** Schritt den tatsächlichen Zustand erneut lesen und mit dessen
Vorher-Manifest vergleichen. Vorhandensein eines Objekts ist kein Beweis, dass die
vorherige Anweisung vollständig und korrekt ausgeführt wurde.

- `archive` hat exakt die eingefrorene Definition und weiterhin 0 Zeilen;
  `xarchive` existiert nach dem freigegebenen Umbenennungszweig nicht mehr.
- Der SES-Index ist genau einmal vollständig unter dem Referenznamen vorhanden.
  Die drei akzeptierten Aliasindizes sind unverändert und haben keine zusätzlich
  angelegten kanonischen Duplikate.
- `item.shopid` und `slug.entityid` sind weiterhin INT NOT NULL ohne Default;
  Zeilenzahlen und bestehende 0-Werte sind unverändert.
- `quotetemplateid` ist INT NOT NULL ohne Default; Anzahl und Bedeutung sämtlicher
  Werte und Vorlagenreferenzen stimmen. Task-Zeilenzahl bleibt unverändert, alle
  bisherigen `contactpersonid`-Werte der neu ergänzten Spalte sind NULL.
- Sämtliche Signaturen haben vor/nach dem Abgleich und vor/nach 001–005 dieselben
  lokalen Byte-Längen und SHA-256-Hashes. Im gemeldeten Ausgangsbestand bleiben die
  vier großen Werte einschließlich maximal 128.430 Byte erhalten. Die Grenze
  65.535 ist keine Erlaubnis, größere Signaturen zu löschen oder zu kürzen.
- Der normale kontrollierte lesende M1-Plan muss die vollständige Basis akzeptieren.
  Erst anschließend die Basis über den vorhandenen Prozess ausdrücklich prüfen/
  registrieren und jede weitere Migration regulär freigeben. Keine direkten
  INSERT/UPDATEs von Historieneinträgen. Für manuell vorinstallierte 001–005 gelten
  zusätzlich die Sperren aus [SQL-Migrationsabgleich](sql-migration-reconciliation.md).

**Abbruch** bei jedem unerwarteten Diagnoseergebnis, fehlender Sichtbarkeit,
NULL/ungültiger Vorlage, ungeklärter Abhängigkeit, Daten-/Hashänderung, zusätzlichen
Schemaabweichung, SQL-Fehler oder Warnung, Sperr-/Timeoutfehler oder unklarer
Historie. Wartung und Beweise erhalten; weder den gesamten Plan noch die letzte
DDL blind wiederholen. Zuerst jeden bereits wirksamen Schritt anhand tatsächlicher
Definitionen und Daten feststellen und einen neuen einzeln freigegebenen Plan
festlegen. Ein Zurückspielen alter Sicherungen darf zwischenzeitliche Geschäftsdaten
nicht überschreiben; Wiederherstellung benötigt einen eigenen geprüften Ablauf.

## Isolierte Verifikation und Grenzen

Die synthetische Fixture bildet alle zehn genannten Unterschiede auf einer echten
veröffentlichten 1.1.8-Testbasis nach. Vier Signaturen überschreiten 65.535 Byte,
eine enthält Mehrbytezeichen; das Maximum beträgt 128.430 Byte. Die Tests führen
den gesonderten Plan nur auf ihrem eigenen temporären MariaDB-Server aus und
prüfen danach den vollständigen M1-Lauf 001–005, Datenhashes, unveränderte
Historie bei Wiederholung, lesende Prüfung mit SELECT-Konto und Negativfälle der
engen Kompatibilitätsregeln. Die eingefrorene Referenz und die fünf registrierten
SQL-Dateien bleiben unverändert.

Die lokal verfügbare MariaDB ist **10.11.14**, nicht die gemeldete **10.5.29**.
Eine erfolgreiche lokale Prüfung ist keine bestätigte Ausführung auf 10.5.29 oder
auf dem Zielhosting. Die genaue Zielversion benötigt vor einer Betriebsfreigabe
einen gesonderten Test auf einer isolierten Kopie mit ausschließlich synthetischen
Daten; dafür sind keine Kundendaten und kein Produktivzugriff erforderlich.

Tatsächlich ausgeführte Prüfungen am 05.12.2026:

| Befehl / Prüfung | Ergebnis |
| --- | --- |
| `python3 -B tests/install/migrations.py` | PASS, 335 M1-Prüfungen einschließlich realem Katalog, zehn synthetischen Abweichungen, engem Vergleich, Abgleichplan, langen Signaturen, Planfingerprint, 001–005, Fehler-/Abbruch-/Parallelitäts- und Historienprüfungen |
| `python3 -B tests/install/migrations.py --baseline-compatibility-only` | PASS, 76 abschließende gezielte Prüfungen; zusätzlich vollständige lesende Betreiberabfragen ausgeführt und alternativen SES-Index-Rename geprüft |
| `python3 -B tests/install/import-db.py` | PASS, veröffentlichtes historisches Upgrade plus M1 entspricht Neuinstallation über 135 Tabellen, geerbter Straßenindex erhalten; zusätzlich 66 UOM-Fälle einschließlich simuliertem Fehler/Rollback |
| `python3 -B tests/admin/update-database.py` | PASS, 371 M2G-Prüfungen einschließlich Baseline, Freigaben, echter 005-Ausführung, Wartung, Fehlern, Parallelität und Chromium DE/EN bei 1280/390/320 px |
| PHP-Syntax von `tools/migrations/Migrator.php`, Python-AST beider Testdateien, Arbeitsbaum-/Staging-Whitespace | PASS |
| Unveränderte Referenz, Struktur, historisches SQL, Migrationen 001–005, Katalog und Anwendungsversion | PASS, byteweise gegen Ausgangsstand `feb11712` geprüft |

Vorher enthielt die Fixture exakt die zehn gemeldeten Differenzen. Die vier
kompatiblen Varianten bleiben im tatsächlichen Schema und seinem Fingerprint;
die übrigen sechs verhindern die Basisprüfung bis zur einzelnen Korrektur.
Geprüft wurden auch NULL/leere/ungültige/überlaufende Vorlagenwerte,
unbekannte Indexnamen, falsche Spalten, Eindeutigkeit/Zusammensetzung,
ein falscher kanonischer Index neben richtigem Alias, falsche Signatur-Nullbarkeit,
Default/Kollation, MEDIUMTEXT und LONGTEXT an einer anderen Spalte.
Nach 001–005 ist das Schema bis auf genau die vier beschriebenen kompatiblen
Varianten identisch zur vollständigen Neuinstallationsstruktur. Bereits
abgeschlossene Historie wird nicht erneut geschrieben. Es gibt keinen
Produktivlauf und keine aus Tabellen abgeleitete Erfolgseintragung.

Geänderte Dateien dieses Auftrags:

- `tools/migrations/Migrator.php`
- `tools/migrations/README.md`
- `tests/install/migrations.py`
- `tests/install/migrations/baseline-compatibility.py`
- `docs/sql-baseline-1.1.8.md`
- `docs/sql-baseline-1.1.8-check.sql`
- `docs/sql-baseline-1.1.8-reconcile.sql`

Offen bleibt ausschließlich die betriebliche Abnahme: tatsächliche,
ausschließlich lesende Vorabnachweise beim Betreiber, isolierter Test auf
MariaDB 10.5.29, Backup/Restore und Schreibpause sowie eine gesonderte Freigabe
der konkreten Korrekturen. Aus dieser Entwicklungsprüfung folgt keine
Produktivfreigabe. Kein Push, Deployment, Release, Tag oder Versionswechsel.
