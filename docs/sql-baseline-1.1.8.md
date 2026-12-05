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
| `archive` fehlt; `xarchive` leer und strukturell passend | `archive`: InnoDB/utf8, `id` INT AUTO_INCREMENT PK, `year` INT NOT NULL, `month` VARCHAR(255) NOT NULL, `data` TEXT NOT NULL, `clientid` INT NOT NULL. `Statistics_Model_DbTable_Archive` verwendet den Namen `archive`; das ist die Legacy-Statistiktabelle. | Kein Tabellenalias in M1: der Code braucht den richtigen Namen. Nach Nachweis, dass der Name `archive` weder Tabelle noch View bezeichnet, die veröffentlichte Tabelle separat neu anlegen. `xarchive` samt Inhalt, Definition, Namen und Abhängigkeiten unverändert erhalten. Kein RENAME, Kopieren oder Löschen. Ein bereits vorhandenes `archive` verlangt erneute Zustandsprüfung; CREATE nicht wiederholen. |
| `config.sesfeedbacktopicarn`-Index fehlt | Nicht eindeutiger vollständiger BTREE auf `sesfeedbacktopicarn`; `Config::getBySesFeedbackTopicArn()` sucht darüber den Feedback-Mandanten. | Fehlendes Schemaelement. Index nur ergänzen, wenn unter keinem Namen eine vollständig gleichwertige Definition vorhanden ist. Bei vorhandenem Äquivalent dessen Umbenennung gesondert prüfen, nicht duplizieren. |
| `internet.contactid` indiziert `parentid` | Referenzname `parentid`; einfacher nicht eindeutiger BTREE ohne Präfix, aufsteigend. Adress-/Mehrfachdatenmodell arbeitet mit `parentid`; kein entsprechender Indexhint im untersuchten Anwendungscode. | Genau dieser bekannte Alias wird nur bei vollständiger Definitionsgleichheit akzeptiert. Kein zusätzlicher Index und keine Datenänderung. |
| `phone.contactid` indiziert `parentid` | Entsprechend `internet`. | Dieselbe eng begrenzte Prüfung, nur für dieses Tabellen-/Namenspaar. |
| `warehouse.active` indiziert `activated` | Referenzname `activated`; einfacher nicht eindeutiger vollständiger aufsteigender BTREE. Warehouse-Modelle verwenden dieselbe Tabelle. | Nur dieser bekannte Alias bei vollständiger Gleichheit; keine Duplizierung. |
| `item.shopid DEFAULT 0` | INT NOT NULL **ohne Default**. Shopzuordnung wird in Artikel-/Shopkontexten verarbeitet. | Kein gleichwertiger Default: ausgelassene Werte verhalten sich unterschiedlich. Nur Default entfernen, bestehende Werte einschließlich 0 erhalten. Das Artikelmodell setzt den bisherigen Standard 0 bei ausgelassenem Shop explizit; vorhandene Zuordnungen bleiben erhalten. Externe direkte SQL-Schreiber vorher prüfen. |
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
- Existiert `archive` inzwischen als Tabelle oder View? Definition, Zeilenzahl und
  Abhängigkeiten von `xarchive` vor und nach dem Schritt lokal dokumentieren.
  Eingehende/ausgehende Fremdschlüssel, Trigger, Views, Routinen und Events erfassen.
  Bekannte Abhängigkeiten ausschließlich zu `xarchive` bleiben bestehen und verhindern
  die separate Anlage nicht. Verweise auf das bisher fehlende `archive` erfordern
  gesonderte Prüfung, weil die Anlage deren Verhalten ändern kann.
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
SIGNAL bricht einen gewöhnlichen Gesamtimport ab. Sämtliche Maßnahmen sind zusätzlich
auskommentiert: auch ein fortsetzender Client führt damit keine Korrektur aus.
Kein `--force`, kein „Fehler ignorieren“, kein unbeaufsichtigter Dateiimport.
Nicht alle Kommentare entfernen; genau EINEN freigegebenen STEP-Block kopieren
und dessen Anweisungen entkommentieren. Der Betreiber darf erst nach Prüfung und eigener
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
2. Nur bei nachweislich fehlendem `archive` und geprüften namensbezogenen
   Abhängigkeiten die Tabelle aus dem STEP `archive` anlegen. Die Definition stammt
   aus Tag 1.1.8; die Kollation ist explizit festgelegt, damit der Serverstandard
   sie nicht verändert. Kein IF NOT EXISTS: Kollisionen müssen sichtbar scheitern.
   `xarchive` bleibt auch bei Inhalt und eigenen Abhängigkeiten unverändert erhalten.
   Der Plan übernimmt keinerlei Daten von dort.
3. Fehlenden SES-Index ergänzen **oder** ein nachweislich gleiches vorhandenes
   Äquivalent gezielt umbenennen. Nicht beide Alternativen ausführen.
4. Nur die beiden falschen Defaults entfernen. Typ/Nullbarkeit und vorhandene
   Geschäftswerte bleiben erhalten. Die geprüften Artikelmodell- und Controllerkorrekturen müssen
   im verwendeten Codestand enthalten sein. Direkte Integrationen müssen Pflichtwerte selbst setzen;
   unbekannte Schreiber sind ein Abbruchgrund.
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

- `archive` hat exakt die eingefrorene Definition und 0 Zeilen. `xarchive`
  existiert weiterhin mit identischer Definition, Inhalt und Abhängigkeiten;
  dessen bisherige Nutzer arbeiten weiter unter demselben Namen.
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

Die ursprüngliche Prüfung in `34fddcc1` verwendete ausschließlich **10.11.14**.
Die Nachprüfung unten ergänzt eine isolierte **10.5.29**-Instanz. Keine dieser
Prüfungen ist eine Ausführung auf dem Zielhosting oder eine Betriebsfreigabe.

Ursprüngliche Prüfungen aus `34fddcc1` (10.11.14):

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
Nach 001–005 ist das Anwendungsschema bis auf genau die vier beschriebenen
kompatiblen Varianten identisch zur vollständigen Neuinstallationsstruktur;
zusätzlich bleibt die vorhandene Tabelle `xarchive` unverändert erhalten. Bereits
abgeschlossene Historie wird nicht erneut geschrieben. Es gibt keinen
Produktivlauf und keine aus Tabellen abgeleitete Erfolgseintragung.

Dateien des ursprünglichen Abgleichs (`34fddcc1`):

- `tools/migrations/Migrator.php`
- `tools/migrations/README.md`
- `tests/install/migrations.py`
- `tests/install/migrations/baseline-compatibility.py`
- `docs/sql-baseline-1.1.8.md`
- `docs/sql-baseline-1.1.8-check.sql`
- `docs/sql-baseline-1.1.8-reconcile.sql`

Betrieblich erforderlich bleiben: tatsächliche,
ausschließlich lesende Vorabnachweise beim Betreiber, Backup/Restore, Schreibpause
und eine gesonderte Freigabe der konkreten Korrekturen. Aus dieser Entwicklungsprüfung folgt keine
Produktivfreigabe. Kein Push, Deployment, Release, Tag oder Versionswechsel.


## Nachprüfung von 34fddcc1 vor einer gesonderten Betriebsfreigabe

Der ursprüngliche RENAME-Zweig ist zurückgenommen. `xarchive` ist kein frei
verfügbarer Ersatzname. Das neue CREATE verändert weder seine Daten noch seine
Abhängigkeiten. Geprüft werden auch befülltes `xarchive`, eingehender Fremdschlüssel,
View und Trigger. Die neue leere `archive` ist ausschließlich für den im Code
verwendeten veröffentlichten Tabellennamen bestimmt. Der bekannte Leerstand von
`xarchive` ist keine Voraussetzung für dessen Erhalt und keine Erlaubnis zum Löschen.

### Schreibwege nach DROP DEFAULT

| Schreibweg | Befund / Absicherung |
| --- | --- |
| Normale Artikelanlage (`Items_ItemController::getCreateData`) | Setzt shopid 0 explizit. Veraltetes Schreiben der nicht vorhandenen Artikelspalte `quantity` entfernt. |
| Ältere Option-/Attribut-Anlage (`addAction`) | Ließen shopid aus. Gemeinsames `Items_Model_DbTable_Item::insert` setzt nun ausschließlich bei fehlendem Schlüssel 0. Reale Aktionen unter strengem SQL-Modus geprüft. |
| `create`, `addItem`, direkte Modell-Inserts | Derselbe Standard gilt für alle drei APIs. Explizite Shop-IDs bleiben bestehen; explizites NULL bleibt ein Fehler. |
| Artikelkopie / ältere Option-, Attribut-, Inventurkopien | Übernehmen den vollständigen Artikel einschließlich shopid. Veraltete `quantity`-Zuweisungen entfernt; `copyById` und reale ältere Kopieraktionen werden gegen das strenge Schema geprüft. |
| Varianten (`Items_Service_Variant::create`) | Übernimmt shopid aus dem mandantenbezogenen Elternartikel und schreibt über `Item::create`; tatsächliche Variantenanlage getestet. |
| CSV / Excel (`prepareImport`, `saveImport`, `WorkbookImport`) | Neue Artikel bekommen explizit shopid 0; bestehende Zuordnungen werden übernommen. Vorhandene DB-/HTTP-Importregressionen verwenden bereits das veröffentlichte Schema ohne diesen Default. |
| Slug-Anlage/-Änderung (`addSlug`, `saveSlug`, `updateSlug`) | Setzen entityid explizit; Aufrufer sind Artikel/Importe, Seiten, Kategorien, Menüpunkte und Tags. Entitätskopien übergeben ihre neue ID; Kopie einer vollständigen Slug-Zeile behält die vorhandene ID. Kein zusätzlicher Standard eingeführt. |
| Updates, Auto-Save, Massenänderungen | Ändern angegebene Felder; DROP DEFAULT schreibt keine Bestandszeile um. |
| Direkte SQL-Integrationen / fremde Module | Im untersuchten Anwendungscode keine rohen item-/slug-Inserts außerhalb der Modelle gefunden. Externe Schreiber kann diese Prüfung nicht erfassen. Betreiber muss sie vor Freigabe prüfen; fehlende Pflichtwerte müssen explizit gesetzt werden. |

Die vorhandenen eBay-Kopieraktionen referenzieren eine im Repository nicht
vorhandene Klasse `Ebay_Model_DbTable_Item`. Sie übernehmen zwar die vollständige
Zeile, sind aber damit kein nachgewiesen funktionierender Schreibpfad und wurden
im Rahmen dieses begrenzten Auftrags nicht repariert. Einsatz dieses Pfades
erfordert eigene Klärung vor Freigabe.

### Vorlagen und Typkonvertierung

Die lesenden Prüfungen müssen sowohl 0 NULL/ungültige Werte als auch 0 fehlende
positive Vorlagen und 0 fehlende Fallbacks liefern. `100` bleibt dieselbe ID;
fehlende, mandantenfremde, deaktivierte und gelöschte Vorlagen sperren die Freigabe.
0 bleibt der bewusste mandantenbezogene Fallback, kein Ersatz für ungeklärte Werte.
Ein im Controller-Array fehlendes Feld verwendet wie bisher diesen Fallback;
ein gespeicherter NULL-Wert bleibt vor der Typkonvertierung ein Abbruchgrund.
Leere Zeichenfolge, `0100`, `100x`, negatives Vorzeichen, Zeilenumbruch, NULL und
INT-Überlauf werden vor DDL abgewiesen. Strenge DDL verwirft NULL, `100x` und
Überlauf ohne erfolgreiche Typänderung. Keine automatische Datenkorrektur.

### DDL-Fehler, Wiederholung und Abbruch

MariaDB 10.5 führt den Plan nicht als atomaren Gesamtvorgang aus. Eine verlorene
Verbindung oder ein Fehler darf daher nie als Rollback interpretiert werden.
Nach jedem einzeln ausgeführten STEP unmittelbar `SHOW WARNINGS` und die
passenden lesenden Metadaten-/Datenprüfungen ausführen. Warnungen, SQLSTATE/Fehler,
Timeout oder Verbindungsverlust: sofort anhalten, Wartung und Protokoll erhalten.
In einer neuen lesenden Sitzung jeden möglichen Schritt als unverändert, exakt
erreicht oder unklar einordnen. Ein exakt vorhandenes Ziel wird nicht erneut
ausgeführt; bei unklarem/abweichendem Zustand keine Fortsetzung. Nur nach erneuter
Einzelfreigabe den nachweislich noch fehlenden Schritt wählen. DROP DEFAULT und
MODIFY können bei Wiederholung erfolgreich erscheinen; das ist kein Nachweis
einer korrekten vorigen Ausführung. CREATE/ADD-Kollisionen werden nicht kaschiert.

Der M1-Plan bleibt nach dem ersten CREATE wegen der anderen fehlenden Elemente
gesperrt und legt keine Historie an. Er erlaubt nach dem vollständigen Abgleich
nur die bestehende ausdrückliche Basisregistrierung. Gestartete/fehlgeschlagene
001–005 bleiben den bestehenden Fehler-/Abbruchsperren unterworfen.

### Testumgebung dieser Nachprüfung

Zusätzlich zum Systemserver wurde der offizielle MariaDB-10.5.29-Binärtarball
unter `/tmp/dewawi-mariadb-10.5.29` verwendet, SHA-256
`b1e3cb49086fadffb9d0025ee77170eaa868db67a0a0d468fcfb06e903cdf3f8`.
Quelle: [MariaDB-Archiv](https://archive.mariadb.org/mariadb-10.5.29/bintar-linux-systemd-x86_64/).
Keine Systeminstallation, keine bestehende Datenbank: eigener temporärer Datadir,
Socket und `--skip-networking`. Der Teststarter kann ausschließlich für Tests
über `DEWAWI_MARIADB_TEST_BASEDIR` auf diesen Server zeigen. Eine lokale
Bibliotheksverknüpfung zu libaio liegt ebenfalls nur unter `/tmp`.

Ausgeführte Nachprüfung am 05.12.2026:

| Prüfung | Ergebnis |
| --- | --- |
| Vollständiges `tests/install/migrations.py`, `DEWAWI_MARIADB_TEST_BASEDIR` auf 10.5.29 | PASS, 361 M1-Prüfungen: veröffentlichte Basis, realer Katalog 001–005, Schemavergleich zur Neuinstallation, Checksummen, Abbrüche, getöteter Prozess, teilweise wirksame DDL, parallele Sperren und keine automatischen Wiederholungen |
| `--baseline-compatibility-only` auf 10.5.29 und 10.11.14 | PASS, je 98 Abgleichprüfungen plus 23 reale Anwendungsschreibprüfungen: xarchive mit Daten/FK/View/Trigger, Namenskollisionen, vorhandene inkompatible Tabelle, Wiederholungsfehler, Zustand nach erstem CREATE, Vorlagenkonvertierung/-scoping, lesende Prüfung und Warnungsfreiheit jeder Korrektur |
| `tests/items/attribute-import-db.py product-excel-db.php`, 10.11.14 | PASS: 105 Attribut-, 99 CSV-, 41 Excel-, 30 Multipart/CSRF-, 33 Excel-HTTP- und 48 Chromium-Prüfungen, einschließlich 12.000 Optionen, Mandanten, Rollback und Wiederholung |
| `tests/security/shop-inquiry-quote.py`, 10.11.14 | PASS: 780 Angebotsfälle plus 57 Katalog-/95 Variantenprüfungen, HTTP und Browser 390/1280 px; gültige 100, fremde/fehlende/inaktive/gelöschte Vorlagen ohne Geschäftszustandsänderung, 0/fehlender Array-Schlüssel als eigener Fallback |
| `tests/install/import-db.py`, 10.11.14 | PASS: Upgrade/Neuinstallation über 135 Tabellen, historischer Zusatzindex erhalten; 66 UOM-Fälle einschließlich erwartetem simuliertem Fehler und Rollback |
| `tests/admin/update-database.py`, 10.11.14 | PASS, 371 M2G-Prüfungen einschließlich Wartung, Freigaben, Rechte, SQL-Ausführung, Fehlern und Browser |
| `tests/site/slugs.php` | PASS, 71 Fälle |
| `tests/security/csrf.php`, `permissions.php`, `database-expressions.php` | PASS, 298 / 453 / 47 Fälle |
| Syntax aller sieben betroffenen PHP-Dateien, Python-AST, Diff-Whitespace | PASS |
| Eingefrorene Referenz, Katalog, Migrationen 001–005, Struktur und historisches SQL gegen `34fddcc1`; historisches SQL zusätzlich gegen Tag 1.1.8 | Unverändert; keine 006 und keine Versionsänderung |

Die Angebotsfixture hatte zuvor die Tabellen aus 005 nicht angelegt. Diese
Testvoraussetzung wurde ergänzt; die Anwendung erhält dafür keine Umgehung.
Anfängliche Teststarts in der Sandbox konnten keinen Unix-Socket öffnen; die
Tests liefen anschließend mit erlaubtem temporärem Socket; der Datenbankserver
bot keinen Netzwerklistener an.
Die Betriebsabnahme bleibt offen: Betreiber prüft den tatsächlichen Zustand
lesend, externe Schreiber und gegebenenfalls den bestehenden eBay-Pfad,
Backup/Restore und Schreibpause. Danach jeden konkreten Schritt einzeln
freigeben; kein Gesamtimport und keine automatische Fortsetzung.

Dateien dieser Nachprüfung:

- `application/modules/items/models/DbTable/Item.php`
- `application/modules/items/controllers/ItemController.php`
- `application/modules/items/controllers/OptionController.php`
- `application/modules/items/controllers/AttributeController.php`
- `application/modules/items/controllers/InventoryController.php`
- `docs/sql-baseline-1.1.8.md`
- `docs/sql-baseline-1.1.8-check.sql`
- `docs/sql-baseline-1.1.8-reconcile.sql`
- `tests/install/migrations.py`
- `tests/install/migrations/baseline-compatibility.py`
- `tests/install/migrations/baseline-writes.php`
- `tests/security/shop-inquiry-quote.php`

Kein Produktivzugriff, keine produktive SQL-Ausführung, kein Push, Deployment,
Tag, Release oder Versionswechsel.
