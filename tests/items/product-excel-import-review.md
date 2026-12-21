# Direkter Excel-Gesamtimport für Artikel, Attribute und Optionen

Stand: 2026-11-23. Geprüfte Grundlage: `AGENTS.md`, sauberer lokaler Ausgangsstand bei `4e344379`, Commit `5e0b6962` (`secure product csv imports`), `product-import-review.md`, tatsächliche Controller, Formulare, Models, Import-/Berechtigungstests und `install/config/structure.sql`. Keine produktive Datenbank, Kundendaten oder Kundenmedien verwendet. Anwendungsversion **1.1.8** unverändert.

## Ergebnis und Bedienung

Die bestehende Importnavigation bietet zusätzlich **Excel-Gesamtimport** unter `items/item/import?format=excel`. Ablauf: eine Datei auswählen → erkannte Blattzuordnung/Vorschau prüfen → Import bestätigen. Die drei bisherigen CSV-Routen bleiben erhalten. Neue Oberfläche und Meldungen sind deutsch/englisch verfügbar. Es gibt keine neue Verwaltungsanwendung, Queue, Konvertierung über Fremdprogramme oder Importtabelle.

Unterstützt werden echtes OLE/BIFF-XLS und OOXML-XLSX. HTML/CSV unter einer XLS-Endung wird abgelehnt; das tatsächliche Format muss zur Endung passen. Bei BIFF vor Version 8 werden Formeln abgelehnt, weil der gewählte Reader sie nicht zuverlässig decodiert. Verschlüsselte Dateien, VBA-/XLM-Makroinhalte und XLSX-Pakete mit externen Workbook-Links, ActiveX oder eingebetteten OLE-Objekten werden abgelehnt. Es werden keine Excel-/VBA-Makros ausgeführt.

## Originaldateien: ausdrücklich nicht geprüft

Weder unter `/home/remzi/.codex/attachments` noch im Repository waren Excel-, CSV- oder Referenzarchivdateien vorhanden. Damit fehlen **bergcold.xls, berling.xls, cf(1).xls, daikin.xls und die neun CSV-Exporte**. Insbesondere wurde die originale CF-Optionsliste nicht eingelesen. Aussagen über deren tatsächliche Blattnamen, Header, Formeln, Formatierungsreste, Gruppierungen oder technische Sonderfelder wären unbelegt.

Alle neuen Dateiprüfungen verwenden selbst erzeugte synthetische XLS-/XLSX-Arbeitsmappen. Der fachliche Vergleich mit CSV prüft die importierten Werte einschließlich Artikeltext, Preis, Hersteller-SKU, Attributwert/-beschreibung/-gruppe und Optionentext/-preis/-menge/-gruppe; er ist kein Vergleich mit den fehlenden Herstellerexporten. Vor fachlichem Einsatz bleibt die Prüfung der Originaldateien erforderlich.

## Gemeinsame Architektur und Reihenfolge

`Items_Service_ExcelImport` ist ausschließlich der Dateiadapter. Er liefert je Blatt Header und Zeilen mit den ursprünglichen Zeilennummern, außerdem Warnungen und SHA-256 der Originalbytes. Fachliche Schlüssel und Spalten entsprechen dem CSV-Import; Anzeigenamen werden nicht in erfundene Importfelder übersetzt.

Die vorhandenen Models `Item`, `Itematr` und `Itemopt` besitzen jetzt `prepareImport` und `saveImport`. Ihre öffentlichen `importCsv`-Einstiege verwenden weiterhin dieselben Modelregeln und die gemeinsame Transaktionshilfe. Auch der Attribut-CSV-Leser verwendet den bereits vorhandenen gemeinsamen Record-/Headerparser. Unbekannte technische Spalten bleiben grundsätzlich erlaubt; ungültiges Encoding wird auch dort abgelehnt. Es gibt keine parallele Excel-Geschäftslogik.

`Items_Service_WorkbookImport` koordiniert genau eine Importsperre und eine Transaktion:

1. Artikelidentitäten für alle SKU-/Parent-SKU-Verweise anhand der tatsächlichen Datenbankkollation bestimmen. Geplante neue Artikel erhalten ausschließlich im Prüfplan negative IDs, noch keine Datenbankzeile.
2. Attribute einschließlich Gruppen mit dem bestehenden Model vollständig vorbereiten und validieren. Bestehende Attribut-Platzhalterregeln und der parentlose `FORM_CALC`-Sonderpfad bleiben erhalten.
3. Artikel mit den vorbereiteten neuen Attributbeschreibungen und CSV-/Excel-Zusatzspalten auflösen und validieren. Damit entstehen Bezeichnungen wie `Gerät #Nennleistung# #sku#` auch bei Neuanlage korrekt. Für ersetzte Attributlisten werden keine veralteten Attributbeschreibungen in die neue Artikelliste gemischt.
4. Optionen einschließlich Gruppen mit diesen Attributen vorbereiten. Unbekannte/fremde Eltern oder andere Fehler blockieren den ganzen Vorgang vor jedem Schreibversuch.
5. Nur nach erfolgreichem Vergleich mit der bestätigten Vorschau Artikel einmal speichern, neue IDs zuordnen, dann Attribute und Optionen speichern. Shop-/Slug-, Medien- und lokale eBay-Zuordnungen gehören zum selben Commit. Ihre beim Artikelspeichern bereits aufgelösten Werte benötigen keinen zweiten Artikelimport.

Der bestehende Options-Identitätsalgorithmus ist zusätzlich in `importPlan` zusammengezogen: Vorschau und Speichern verwenden dieselbe Entscheidung über erhaltene IDs, neue Gruppen und entfernte Datensätze. Unveränderte eindeutig passende Optionen behalten ihre IDs, auch bei Wiederholung. Es gibt keine zweite Löschberechnung im Excel-Service.

## Tabellenblätter und Werte

Pflichtsignaturen: Artikel `sku`, Attribute `sku,title`, Optionen `parentsku,title`. Header können nach einleitenden Titel-/Leerzeilen stehen. Headerreihenfolge und Blattposition sind nicht festgelegt; Dateinamen spielen keine Rolle. Namen wie Artikel/Items/Products/Produkte, Attribute/Attributes/Eigenschaften und Optionen/Options unterstützen die Erkennung. Ohne eindeutige Signatur-/Namenszuordnung bleibt der Bereich offen. Eine einfache Auswahl erlaubt auch andere Blattnamen. Explizit ungültige Auswahl wird nicht still durch eine andere ersetzt. Fehlende oder doppelte Zuordnung verhindert die Vorschau/Bestätigung.

Formatierungszellen ohne Werte werden nicht als Datensätze übernommen, auch weit außerhalb des Datenbereichs. Der XLS-Leser überspringt reine BLANK-Records vor dem Bereichsfilter, da PhpSpreadsheet 5.12 diesen Filter sonst trotz `readEmptyCells=false` aufruft. Bei XLSX wird vor einem Wegfiltern außerhalb der Grenzen geprüft, dass dort tatsächlich keine Werte/Formeln stehen, einschließlich CDATA und gemeinsam genutzter Formeln. Reale Daten außerhalb der Grenzen werden abgelehnt, niemals abgeschnitten.

- Text-SKUs und Herstellerartikelnummern behalten führende Nullen. Numerische Ganzzahlen mit reiner Nullmaske wie `000000` werden entsprechend übernommen. Andere Identitätsformate oder numerische Identitäten mit mindestens 16 Stellen werden zur ausdrücklichen Textkonvertierung zurückgewiesen, statt Zeichen zu verlieren.
- Numerische Zellen verwenden Excels 15 signifikante Stellen, ohne binäre Float-Nachlaufstellen in die Modelvalidierung zu geben. Wissenschaftliche Notation wird in Dezimalschreibweise überführt. Textwerte mit Komma oder Punkt verwenden weiterhin die gemeinsamen Dezimalprüfungen. Die vorhandene Vier-Nachkommastellen-Regel bleibt bestehen; Preise werden nicht heimlich auf die Anzeigeformatierung gerundet. Benötigte Rundung kann ausdrücklich mit `ROUND(...,4)` erfolgen.
- Datums-/Prozentformate werden zur expliziten fachlichen Angabe zurückgewiesen. Es wird kein Datum beziehungsweise Prozentwert geraten. Null bleibt ein gültiger Wert.
- UTF-8, Umlaute, Eurozeichen, HTML und mehrzeilige Texte bleiben erhalten. Schema-/Längen-/Encoding-Prüfungen der Models gelten anschließend unverändert. Leere Zeilen werden ignoriert; leere optionale Zellen in enthaltenen Spalten entsprechen leeren CSV-Feldern.

## Formeln und konkrete Grenzen

Caches werden **nicht** als alleinige Wahrheit verwendet. Unterstützte Formeln werden neu berechnet. Fehlende, abweichende oder zuvor fehlerhafte Caches sind bei erfolgreicher Neuberechnung kein Null-Ersatz; die Oberfläche zeigt die ersten 30 entsprechenden Zellwarnungen mit Blatt und Adresse. Ein gültiger unveränderter Cache erzeugt keine Warnung. Nicht berechenbare Formeln oder Excel-Fehler blockieren die Datei mit Zellbezug.

Zulässig sind interne Zell-/Bereichsreferenzen, konstante Zahlen/Texte/Wahrheitswerte, arithmetische und Vergleichsoperatoren sowie folgende Funktionsmenge:

`SUM, ROUND, ROUNDUP, ROUNDDOWN, MIN, MAX, ABS, IF, IFERROR, AND, OR, NOT, CONCATENATE, CONCAT, SUBSTITUTE, TRIM, LEFT, RIGHT, MID, LEN, TEXT, VALUE`.

Benannte Bereiche, strukturierte Tabellenreferenzen, dynamische Arrays mit mehreren Ergebnissen, volatile Funktionen, `INDIRECT`, Web-/Dateifunktionen und alle übrigen Funktionen werden abgelehnt. Diese konservative Beschränkung ist eine technische Zuverlässigkeitsgrenze; es wurde keine Herstellerformel ohne Originaldatei als unterstützt behauptet. Vor jeder Berechnung werden sämtliche Zellformeln einschließlich Hilfsblättern geprüft. Externe/fehlende Zielblätter, Zyklen, überlange Abhängigkeitsketten und übergroße Bereiche werden vor der Auswertung zurückgewiesen. Es werden keine externen Ressourcen zur Formelberechnung geladen.

**Nachgewiesene Reader-Grenze:** Der normale PhpSpreadsheet-XLS-Leser ersetzt eine nicht decodierbare BIFF-Formel intern still durch ihren Cache. Ein synthetisch beschädigter FORMULA-Record beweist dieses Verhalten. Der Excel-Adapter übersetzt solche Decodierungsfehler in eine nicht vom Reader verschluckte Importablehnung. Ein weiterer gezielt veränderter XLS-Record prüft die Ablehnung von XLM-Makroblättern. Die Bibliotheksdateien selbst bleiben unverändert.

Limits: 10.240.000 Uploadbytes, höchstens zwölf Blätter, 50.000 Zeilen und 128 Spalten, 400.000 Filter-Zellaufrufe, 20.000 Formeln, maximal 2.048 Formelbytes, 20.000 Zellen je referenziertem Bereich, insgesamt 200.000 Formelreferenzen und 64 Abhängigkeitsstufen. Der Parser prüft ein 45-Sekunden-Budget und während des Zellladens/-normalisierens die verbleibende PHP-Speicherreserve. ZIP: höchstens 1.500 Einträge, 24 MiB pro Eintrag, 64 MiB insgesamt, Kompressionsverhältnis höchstens 1.000; zusätzliche Style-/Shared-String-Grenzen. Kein produktionsbezogenes Laufzeitversprechen wird daraus abgeleitet.

XLSX wird vor dem Reader auf verschlüsselte, doppelte, pfadmanipulierte und übergroße Einträge sowie XML-DOCTYPE/ENTITY geprüft. XMLReader verwendet `LIBXML_NONET`; der Bibliotheks-XML-Schutz bleibt aktiv. Externe Bilder sind deaktiviert, die Pfad-Whitelist erlaubt keine externen Bildressourcen. Eingebettete Excel-Bilder ersetzen keine `imageNurl`-Zuordnungen.

## Schreibfreie Vorschau, Bindung und Transaktionen

Die Vorschau führt **keine INSERT-/UPDATE-/DELETE-Anweisung** aus, auch keine probeweisen Schreibversuche mit anschließendem Rollback. Sie liest gesperrten Zustand, erstellt Modelpläne und zeigt neue/aktualisierte Artikel, Attribute/Optionen, betroffene Ersatzlisten und tatsächlich geplante historische Entfernungen. Nullwerte unwesentlicher Ersatz-Zähler werden für eine kompakte Darstellung ausgeblendet.

Die geprüften Originalbytes bleiben für höchstens 30 Minuten nutzbar in einer privaten serverseitigen Zend-Session, gebunden an Benutzer und wirksamen Mandanten. Es gibt genau einen offenen Workbook-Vorgang pro Session; ein neuer Upload verwirft dessen alte Bestätigung. Zum Parsen entsteht ausschließlich eine zufällig benannte Datei mit Modus 0600 im System-Tempverzeichnis; `finally` entfernt sie auch nach Parserfehlern. Keine benutzerbenannte Datei im Webverzeichnis. Bestätigung/Abbruch entfernen die Sessionquelle; Zend-Variablenablauf und Kontextprüfung entfernen abgelaufene/fremde Vorgänge bei weiterer Sessionnutzung. Inaktive Sessiondateien unterliegen weiterhin der vorhandenen Session-Garbage-Collection, die keine sekundengenaue physische Löschfrist garantiert. Ein harter Betriebssystem-Prozessabbruch kann wie bei anderen temporären Dateien eine Tempdatei hinterlassen; kein Kunde-Medium wird dabei verändert.

Der Bestätigungsschritt verwendet einen zufälligen einmaligen Nonce und die serverseitig gespeicherte Zuordnung, niemals einen neuen Umfang aus dem Bestätigungs-POST. Datei-SHA, normalisierte Zeilen/Zeilenbezüge, Modelpläne, Vorschauzahlen, wirksamer Mandant, gelesener Datenbankzustand und SHA-256 aller referenzierten Medien müssen weiterhin übereinstimmen. Die Datei wird bei Bestätigung erneut aus denselben Bytes geparst und fachlich erneut validiert. Bei Änderung wird vor jedem Schreibversuch abgebrochen; eine neue Vorschau ist nötig. Eine verbrauchte/verworfene Bestätigung funktioniert nicht erneut.

Der gemeinsame Advisory-Lock `itematr-import:<hash>` gilt weiterhin für CSV und Excel je Datenbank/Mandant. Alle benötigten Tabellen werden auf transaktionale Engines geprüft. Die gemeinsame Transaktionshilfe setzt ausdrücklich **nur die nächste Importtransaktion** auf REPEATABLE READ, damit Schutz vor neu eingefügten Zeilen nicht von einer möglichen READ-COMMITTED-Servervorgabe abhängt. Der Session-/Serverstandard wird dadurch nicht umgestellt. Die Vorschau und der bestätigte Import sperren den gelesenen Zustand während ihres jeweiligen Vorgangs; es bleibt keine offene Transaktion während der menschlichen Prüfzeit. Keine verschachtelten Transaktionen oder Teil-Commits.

Der Zustandsvergleich ist bewusst konservativ und berücksichtigt sämtliche Zeilen des wirksamen Mandanten in den beteiligten Tabellen, auch historische Zeilen. Deshalb kann eine andere Änderung derselben Tabellen eine neue Vorschau verlangen, obwohl sie einen anderen Artikel betrifft. Die bestehenden Indizes können bei diesen `FOR UPDATE`-Abfragen größere Bereiche, gegebenenfalls auch andere Mandanten, kurzzeitig blockieren; es werden trotzdem ausschließlich Daten des wirksamen Mandanten gelesen/geschrieben. Bei sehr großen Installationen sind Umfang und Wartezeiten mit repräsentativen Beständen zu prüfen. Der Benchmark weist für die Optionsliste keine Leseabfrage je Optionszeile auf. Eine neue Index-/Migrationsarchitektur wurde nicht nebenbei eingeführt.

Dateien werden nur geprüft/referenziert, nicht physisch ersetzt oder entfernt. Damit bleiben Artikel, Attribut-/Optionslisten, Medienzuordnungen, Slugs und lokale eBay-Zuordnungen vollständig über die Datenbank rückrollbar. Echte externe eBay-Aufrufe finden nicht statt. Zeitgleiche Änderungen der Mediendatei **vor** der erneuten Prüfung werden erkannt; Dateiinhalte sind nicht Teil einer InnoDB-Transaktion und werden nach dieser Prüfung nicht dauerhaft gesperrt. Der Import selbst verändert diese Dateien nicht.

## Ersetzungs- und Berechtigungsregeln

- Nur ausdrücklich enthaltene Artikel-SKUs beziehungsweise Attribut-/Optionen-Parents werden geändert. Nicht enthaltene normale Artikelspalten und nicht betroffene Artikel bleiben erhalten.
- Bild-URL-Spalten enthalten: vollständige neue Bildliste, einschließlich ausdrücklich leerer Bildliste. Keine Bild-URL-Spalten: Bilder erhalten. Downloads sind ein eigener Bereich mit denselben bisherigen Regeln.
- Genannte Attribut-Parents erhalten ihre vollständige neue Attribut-/Gruppenliste; historische normale Zeilen bleiben deaktiviert gespeichert. Der vorhandene `FORM_CALC`-Sonderfall behält seine bisherige Behandlung. Eine Artikel-SKU `FORM_CALC` im Excel-Artikelblatt wird als reserviert abgelehnt.
- Genannte Optionen-Parents erhalten ihre vollständige neue Liste einschließlich Gruppen. Eindeutig wiedererkennbare IDs bleiben erhalten; entfernte Optionen/Gruppen bleiben historisch gespeichert. Ausgestellte Belege und gespeicherte Variantenwerte werden nicht neu berechnet.
- Leere Attribut-/Optionenblätter löschen **keine** Listen. Fehlende Pflichtblätter verhindern den Import. Kein neuer Marker zum vollständigen Leeren wurde eingeführt.
- Der getrennte Vorschlag aus `product-import-review.md` bleibt offen: ausdrücklich freizugebende Spalte `import_action=clear`, alleinstehend je SKU/Parent, keine Mischung mit normalen Zeilen; Variantenhistorie und `FORM_CALC` zuvor fachlich festlegen. Hier ausdrücklich nicht umgesetzt.
- Dieselbe geschützte `import`-Action verwendet weiterhin das Artikel-Schreibrecht, die bestehende Modul-/Feature-Prüfung und den vom Client-Plugin freigegebenen Parent-Child-Kontext. POST-Felder können Mandant/Audit-/Systemidentität nicht überschreiben. CSRF und PHP-Uploadvalidierung gelten für jeden Schritt.

## Bibliothek und Betriebsvoraussetzungen

PhpSpreadsheet **5.12.0** mit sieben per `composer.lock` festgeschriebenen Paketen. Das Manifest erlaubt ausschließlich Patchupdates der 5.12-Reihe; `composer install` bleibt beim Lockfile. Composer-Plugins sind nicht erlaubt, es wurden keine Installationsskripte ausgeführt. Neue Abhängigkeiten werden nur beim Excel-Lesen geladen; CSV lädt keinen Composer-Autoloader.

PHP mindestens 8.2; benötigte Extensions: ctype, DOM, Fileinfo, Filter, GD, iconv, libxml, mbstring, SimpleXML, XML, XMLReader, XMLWriter, ZIP und zlib. Lockfile auf PHP 8.2.99 aufgelöst. Lokale CLI: PHP 8.3.6 mit allen Anforderungen. Der lokale Apache verwendet das PHP-8.3-Modul; seine gelesenen Standardwerte sind 128M Speicher, 2M Upload und 8M POST. Es wurde kein produktives phpinfo/HTTP-Experiment durchgeführt und keine Serverkonfiguration verändert. Andere Zielserver wurden nicht zugänglich gemacht und werden nicht als geprüft behauptet.

Installation für einen später ausdrücklich autorisierten Einsatz: `composer install --no-dev --prefer-dist --no-scripts`, anschließend `composer check-platform-reqs --no-dev` in der tatsächlichen Ziel-Webumgebung. `vendor/` wird nicht eingecheckt. Apache-Zugriff auf `vendor/` und Composer-Metadaten ist in `.htaccess` gesperrt; andere Webserver müssen die entsprechenden privaten Pfade ebenfalls schützen. Große Dateien benötigen passend geprüfte Upload-/POST-/Speicherlimits; der unten gemessene gesamte Testprozess überschreitet die lokale Apache-Vorgabe von 128M. Die Grenzwerte wurden nicht automatisch angehoben.

Offizielle Grundlagen: [Release-/Security-Pflege](https://github.com/PHPOffice/PhpSpreadsheet/releases), [Reader und Dateisicherheit](https://phpspreadsheet.readthedocs.io/en/latest/topics/reading-files/), [Formelberechnung](https://phpspreadsheet.readthedocs.io/en/latest/topics/calculation-engine/), [Speicherverhalten](https://phpspreadsheet.readthedocs.io/en/latest/topics/memory_saving/). `composer audit --locked --no-dev` meldete am Prüftag keine bekannten Sicherheitsmeldungen für die gesperrten Abhängigkeiten; dies ist keine Garantie gegen unbekannte Bibliotheksfehler.

## Ausgeführte Prüfungen

Alle Datenbanktests erzeugen eigene MariaDB-Verzeichnisse/Unix-Sockets unter `/tmp`, mit `--skip-networking`, synthetischen Datensätzen und eigenen Mediendateien. HTTP-/Chromiumtests verwenden ausschließlich lokale Fixture-Server. Sandbox-Socketbeschränkungen erforderten freigegebene lokale Testausführung. Die reale DEWAWI-Datenbank wurde nicht geöffnet.

| Befehl | Ergebnis |
| --- | --- |
| `php tests/items/product-excel-parser.php` | 60 bestanden: echtes XLS/XLSX, Zuordnung, Header/Formatierungsreste, führende Nullen, Dezimalwerte/UTF-8/HTML, tatsächlich verschiedene XLSX-Caches, interne Formeln, Fehlerwerte, externe/nicht unterstützte Formeln, Zyklen/Tiefe, manipuliertes BIFF und XML/ZIP-Schutz. |
| `php tests/items/product-excel-session.php` | 14 bestanden: Originalbytes, Kontextwechsel, Ablauf, Nonce/Invalidierung, manipulierte Bytes, Größenlimit und Tempbereinigung bei Erfolg/Parserfehler. |
| `python3 tests/items/attribute-import-db.py product-excel-db.php` | Vollständige bestehende 105 Attribut-, 99 Produkt- und 30 Multipart-CSV-Prüfungen; zusätzliche Workbook-, Excel-Multipart- und Chromiumprüfungen; Endzahlen und Messwerte unten. |
| `php tests/items/shop-assignment.php` | 26 bestanden. |
| `php tests/items/item-reference-validation.php` | 15 bestanden. |
| `php tests/items/itemlist-regression.php` | 24 bestanden. |
| `php tests/security/permissions.php` | 453 bestanden, einschließlich Excel-GET/POST ohne Schreibrecht und erlaubt mit Schreibrecht; vorhandene Parent-Child-Prüfungen erhalten. |
| `php tests/security/shop-inquiry-calculation.php` | 16 bestanden. |
| `php tests/documents/calculation.php` | 742 bestanden, einschließlich PDF-Payloads und finalisierter Belege. |
| `php tests/documents/position-read.php` | 244 bestanden. |
| `php tests/security/inquiry-selection.php` | 31 Dependency-/Default- und kumulativ 53 Selection-Prüfungen bestanden. |
| `php tests/site/search.php` / `php tests/site/slugs.php` | 168 / 71 bestanden. |
| `php tests/translations/runtime.php` | 157 bestanden. |
| `python3 tests/security/shop-inquiry-quote.py` | 770 Quote-/Transaktions-/PDF-/Replay-, 57 Katalog- und 95 Variantenprüfungen; HTTP und Chromium bei 390/1280 px bestanden. |
| `python3 tests/site/image-layout-http.py` | 132 Chromium-Bild-/CMS-Layoutprüfungen bestanden. |
| `python3 tests/security/configuration-http.py` | 9.360 isolierte Apache-HTTP-Prüfungen bestanden, einschließlich privater Composer-/Vendor-Pfade in Root-/Unterverzeichnisinstallationen, vorhandener Manager-CSRF-/Upload-ARIA-Browserregression und optionaler Apache-Module. |
| PHP-Lint für alle 23 geänderten/neuen PHP/PHTML-Dateien, Syntax der drei Python-Skripte, `git diff --check` | Bestanden. |
| `composer validate --strict`, `composer check-platform-reqs --no-dev`, `composer audit --locked --no-dev` | Bestanden. |

Zusätzliche Workbookfälle prüfen u. a. strikt schreibfreie Vorschau, neue Artikel mit Attribut-Platzhaltern, den Wertvergleich mit CSV, wiederholte Imports mit denselben Options-IDs, Reduktion 10 → 8 Bilder, Bild-Erhaltung ohne Bildbereich, getrennte Downloads, vollständige Attribut-/Optionsersetzung, leere Blätter ohne Löschung, fremde Parents, kollationsgleiche neue SKU-Verweise, Daten-/Quellen-/Medienänderung zwischen Vorschau und Bestätigung, vollständigen Rollback bei Options-Schreibfehler samt Wiederholung, gemeinsame Sperre/Timeout sowie einen echten pausierten CSV- und parallelen Excel-Prozess. Der READ-COMMITTED-Fall prüft zusätzlich einen konkurrierenden normalen INSERT, der an den Importbereichssperren scheitern muss.

Die Excel-HTTP-Tests prüfen echte Multipart-Dateien, ungültigen CSRF auch bei Bestätigung, Anzahl/Typ/Größe, falsche/fehlende/doppelte Blattwahl, serverseitig gebundenen Umfang, Abbruch und Replay. Chromium lädt dieselbe PHP-View, sendet echte Multipart-Uploads und bestätigt über das tatsächlich gerenderte Formular; 390/1280 px, Deutsch/Englisch. Das ist kein Login-Test gegen eine produktive Installation; ACL und Parent-Child-Kontext sind separat geprüft.

### Abschließende Zähler und Lastmessung

Die abschließenden Zahlen werden aus dem erfolgreichen Gesamtlauf übernommen. Die synthetische Lastdatei enthält einen Artikel, ein Attribut und 12.000 Optionen in zwölf Gruppen mit sechs Optionsspalten; sie ersetzt keinen CF-Originaltest. Keine starre Zeit-SLA. PHP-Peak umfasst den gesamten nacheinander laufenden Prozess einschließlich der vorangegangenen CSV-/Rollbackfixtures; die Dateilesemessung umfasst zusätzlich die synthetische Dateierzeugung. Beim Workbook-Schreiben umfasst die Zeit Vorschau plus erneute fachliche Prüfung und Commit, jedoch nicht erneutes Einlesen in getrennten HTTP-Requests. SQL-Zähler schließen die Zustandsprüfung ein.

**41 zusätzliche Workbookprüfungen, 16 echte Excel-Multipart-/Vorschau-/Bestätigungsprüfungen und 48 Chromium-Prüfungen bestanden**, zusätzlich zu sämtlichen 105 Attribut-, 99 Produkt- und 30 bisherigen Uploadprüfungen.

| Vorgang (12.000 Optionen) | Zeit | PHP-Gesamtpeak | Leseabfragen | Schreibabfragen |
| --- | --- | --- | --- | --- |
| CSV Erstimport | 2,548 s | 48 MiB | 13 | 12.014 |
| CSV identische Wiederholung | 3,109 s | 74 MiB | 12 | 12.012 |
| XLS erzeugen + lesen | 3,173 s | 138 MiB | – | – |
| XLS Vorschau + Erstimport | 2,881 s | 139 MiB | 82 | 12.017 |
| XLS Vorschau + Wiederholung | 3,950 s | 163 MiB | 81 | 12.017 |
| XLSX erzeugen + lesen | 4,356 s | 183,1 MiB | – | – |
| XLSX Vorschau + Import | 3,416 s | 183,1 MiB | 81 | 12.017 |
| XLSX Vorschau + Wiederholung | 3,676 s | 183,1 MiB | 81 | 12.017 |

Die XLSX-Phase läuft nach XLS gegen bereits vorhandene Optionen. Die vollständigen abgefragten Optionswerte einschließlich IDs stimmen bei beiden Wiederholungen überein. PHP 8.3.6, MariaDB 10.11.14, 32-MiB-InnoDB-Bufferpool. Der letzte Lauf wurde nach der zusätzlichen REPEATABLE-READ-/Parallelitätsabsicherung vollständig erfolgreich ausgeführt. Zeiten schwanken mit der Hostlast; die 45-Sekunden-Parsergrenze ist ein Schutzbudget, keine zugesagte Gesamtlaufzeit.

## Geänderte Dateien und lokale Commits

- Gemeinsame Modelverarbeitung: `application/modules/items/models/DbTable/{Item,Itematr,Itemopt}.php`, `application/modules/items/services/CsvImport.php`.
- Excel-Eingabe/Koordination/Session: `application/modules/items/services/{ExcelImport,WorkbookImport,WorkbookUpload}.php`.
- Formular/Controller: `application/modules/items/forms/WorkbookImport.php`, `application/modules/items/controllers/ItemController.php`.
- Views: `application/modules/items/views/scripts/{item,attribute,option}/import.phtml`, `item/import-excel.phtml`.
- Übersetzungen: `languages/{de_DE,en_US}/items/import.php`.
- Abhängigkeiten/privater Zugriff: `composer.json`, `composer.lock`, `.gitignore`, `.htaccess`, kurzer Betriebshinweis in `README.md`.
- Tests: `tests/items/product-excel-{parser,session,db}.php`, `product-excel-http.py`, `attribute-import-db.py`, `tests/security/{permissions.php,configuration-http.py}`; XLS-/XLSX-, HTTP-/Browser-/Parallelitätsfixtures unter `tests/items/fixtures/`; vorhandene HTTP-Fixture `product-import-http.php` erweitert.
- Dokumentation: dieser Bericht.

Erster lokaler Commit: `7a0afed8` — `share product import preparation and persistence`. Der zweite Commit umfasst Excel, Vorschau, Tests und diesen Bericht; Hash siehe Abschlussantwort beziehungsweise `git log`. Keine Veröffentlichung, Tags, Merges oder Deployments.

## SQL, verbleibende Grenzen und manuelle Schritte

**Keine Schema-/SQL-Änderung erforderlich.** `structure.sql`, `update-1.1.7-1.1.8.sql`, Migrationshistorie und Versionsreferenzen bleiben unverändert. Kein SQL-Nachlauf und keine produktive Migration ausgeführt.

Vor Einsatz: Originaldateien bereitstellen und gegen deren CSV-Fachwerte prüfen; Composer-Abhängigkeiten auf dem Zielsystem installieren und tatsächliche Web-SAPI/Extensions/Limits verifizieren. Nicht unterstützte Herstellerformeln müssen ausdrücklich korrigiert oder durch geprüfte Festwerte ersetzt werden. Das offene vollständige Leeren von Listen benötigt weiterhin einen eigenen fachlichen Beschluss. Konservative Zustandssperren, Session-Garbage-Collection und nicht transaktionale fremde Dateibearbeitungen haben die oben genannten Grenzen. Keine dieser Einschränkungen wird als erfolgreicher Teilimport verschwiegen.

**Kein Push durchgeführt.**

## Nachtrag 2026-12-13: optionale Bereiche, vollständiger Prüfbericht und Rundung

Anlass: Praxisprüfung auf DEWAWI Cloud am 13.12.2026 (`danfoss(1).xls` ohne Optionsblatt nicht zulassbar; `bergcold(2).xls` mit 16 fehlenden Attributreferenzen für `PHE6500-79`/`PHE6500-155`, Abbruch nach dem Attributblatt; `bergcold(3).xls` mit zehn Preisen über vier Nachkommastellen). Die Originaldateien lagen in dieser Umgebung **nicht** vor. Die Abnahme erfolgte ausschließlich mit synthetischen Nachbildungen (Danfoss-artig: `items`/`attributes`/Hilfsblatt ohne Optionen; BERGCOLD-artig: 16 fehlende Attributreferenzen für zwei SKUs, Preisfehler und Optionsfehler in einer Datei). Die Prüfung der unveränderten Originale in einer isolierten Testumgebung steht weiterhin aus.

**Ursachen.** Parser, Controller und Koordinator verlangten genau drei verschiedene Blattzuordnungen; `Item::importTables()` setzte eine erste Artikelzeile voraus. Jede Modellvalidierung warf beim ersten fehlerhaften Blatt, Zell-/Formelfehler warfen für die ganze Arbeitsmappe. Numerische Excel-Ergebnisse wurden ungerundet an die Vier-Nachkommastellen-Prüfung übergeben.

**Bereiche.** Artikel, Attribute und Optionen sind unabhängig optional; mindestens ein zugeordneter Bereich mit Datenzeilen ist erforderlich. Zustände: automatisch erkannt, ausgewählt, bewusst nicht importiert (`[none]`), fehlend (kein passendes oder leeres benanntes Blatt), mehrdeutig, ungültig. Ein für einen Bereich benanntes Blatt ohne Pflichtspalten wird nie still ignoriert, sondern blockiert mit Hinweis, bis die Datei korrigiert oder „Nicht importieren“ gewählt wird. Unbenannte Blätter mit Importsignatur werden nur in Arbeitsmappen ohne benannte Importblätter automatisch übernommen, sonst ist eine Entscheidung nötig (z. B. Hilfsblatt `alt`). Ein Blatt kann nur einem Bereich dienen. Nicht importierte Bereiche und leere Blätter verändern keine bestehenden Listen. Attribut- und Optionsreferenzen müssen im selben Import angelegt werden oder aktiv im wirksamen Mandanten existieren. Die bestätigte Zuordnung (einschließlich nicht importierter Bereiche) ist serverseitig gespeichert, wird bei Bestätigung explizit erneut angewendet und ist Teil des Fingerprints; ein nachträglich hinzugefügter Bereich führt zu `ITEMS_EXCEL_CHANGED`/`ITEMS_EXCEL_MAPPING` ohne Schreibzugriff.

**Prüfbericht.** Jedes Blatt hat ein eigenes Validierungsobjekt; Fehler werden pro Blatt gesammelt und unter den bestehenden Grenzen (5.000 Fehler, 4 MiB, Speicherreserve) zusammengeführt. Zeilenidentität ist Blatt + Zeilennummer. Zell-/Formel-/Format-/Kopfzeilenfehler werden je Zelle gemeldet; die Zeile wird von fachlichen Prüfungen ausgenommen, andere Blätter bleiben prüfbar. Arbeitsmappenweite Grenzen, aktive Inhalte und ZIP/XML-Schutz brechen weiterhin vollständig ab. Abhängige Prüfungen werden übersprungen und gezählt, wenn ihre Daten unzuverlässig sind: unlesbare Artikel-SKUs → nicht auflösbare Attribut-/Optionsreferenzen; fehlerhafte oder unlesbare Attribute → nur Zeilen mit fremden `#Platzhaltern#`. Mehrdeutige Bestands-SKUs werden in jedem referenzierenden Blatt gemeldet. Status je Blatt und gesamt: vollständig, teilweise geprüft, nicht prüfbar, leer. Die Oberfläche fasst Fehler nach Blatt, Ursache, Feld und Artikelreferenz (Optionen: `parentsku`) mit Zeilenbereichen zusammen; der CSV-Bericht enthält Blatt-Summen und jede einzelne Zeile. CSV-Importe behalten ihre bisherige Einzelfehleransicht und Downloadstruktur.

**Rundung (vom Auftraggeber am 13.12.2026 ausdrücklich freigegeben).** Nur numerische Excel-Zellen (auch Formelergebnisse nach vollständiger Neuberechnung) in Spalten, deren Zieltabelle sie als `decimal(p,s)` führt, werden kaufmännisch (halb von null weg) auf die tatsächliche Skala gerundet; die Skala wird aus `information_schema` gelesen (derzeit überall 4). Die Rundung arbeitet auf der 15-stelligen Dezimaldarstellung, nicht auf Binär-Floats, und erst nach der Excel-Berechnung (keine Zwischenrundung). Unverändert bleiben Texte, als Text gespeicherte Zahlen, Identitäten (`sku`, `parentsku`, `manufacturersku`), technische Textfelder wie `value`, `dewawidiscount` (keine Tabellenspalte) und der CSV-Vertrag. Überläufe nach Rundung (z. B. `99999999.99995` → `100000000`), ungültige Zahlen und Formel-/Referenzfehler werden weiterhin abgelehnt. Die Vorschau zeigt eine Zusammenfassung je Blatt/Feld und auf Wunsch Excel- und Importwert je Zeile (erste 100); die Rundungsliste ist Teil des Fingerprints. Hinweis: Mit `dewawidiscount` wird – wie bisher im CSV-Pfad – der bereits gerundete Preis rabattiert und erneut auf vier Stellen gerundet; für exakte Nettopreise empfiehlt sich die Rabattberechnung in der Quelle. Ob der CSV-Import dieselbe Rundung erhalten soll, ist separat zu entscheiden.

**Hinweise.** Neuberechnete Formeln und unbenannte Hilfsspalten werden je Blatt, Spalte und Ursache mit Anzahl und Beispielzellen zusammengefasst und getrennt von blockierenden Fehlern als „nicht blockierend“ angezeigt.

**Tests (synthetisch, isolierte MariaDB/PHP-Server/Chromium).** `product-excel-parser.php` 172 (u. a. alle sieben Bereichskombinationen für XLS/XLSX, benannte ungültige/leere Blätter, Hilfsblatt-Mehrdeutigkeit, doppelte/manipulierte Auswahl, Fehler in mehreren Blättern, Rundungsgrenzfälle, numerische Markierung, zusammengefasste Hinweise); `product-excel-db.php` 119 (u. a. alle sieben Kombinationen je Format auf bestehenden Daten ohne Veränderung fehlender Bereiche, schreibfreie Vorschau, fremde/fehlende Referenzen ohne Artikelblatt, BERGCOLD-artiger Mehrblattbericht mit Gruppierung, abhängige Überspringungen, unlesbare SKUs/Attributblätter, mehrdeutige Bestands-SKUs, Rundung und gespeicherte Werte, Überlauf/Textdezimal, Bindung der bestätigten Bereiche, bestehende Rollback-, Sperr- und Lasttests); `product-excel-http.py` 43 HTTP- und 80 Chromium-Prüfungen bei 390/1280 px in DE/EN. Bestehende CSV-, Attribut-, Session-, Berechtigungs-, Slug-, Such- und Übersetzungsregressionen unverändert bestanden.

**Grenzen.** Die Ladeprüfung mit 12.000 Optionen benötigt durch die Zahlenmarkierung etwas mehr Speicher (XLS-Lesen: +8 MiB zurückgehaltener Speicher gegenüber dem Ausgangsstand); 85–86 statt 81–82 Leseabfragen je Durchlauf. Keine Schema-, SQL- oder Versionsänderung.

## Nachtrag 2026-12-20: leere Zellen, Änderungsvorschau und stabile Attribute

Anlass: Prüfung P1–P27 vom 19.12.2026. Ursachen: Leere Excel-Zellen leerten Preis, Einkaufspreis und Steuersatz bestehender Artikel; Spaltennamen wurden nur kleingeschrieben erkannt; unbekannte Spalten wurden stillschweigend ignoriert; unveränderte Artikel zählten als „aktualisiert“; SKUs mit Leerzeichen am Rand legten neue Artikel an; ein identischer Attributreimport historisierte alle Zeilen und vergab neue IDs.

**Leere Zellen (nur Excel; CSV unverändert).** Eine fehlende Spalte ändert nichts. Leere Zellen für `price`, `cost` und `taxid`/`tax` behalten bei bestehenden Artikeln den gespeicherten Wert. Die Auswahl „Leere Preis- und Einkaufspreiszellen leeren die gespeicherten Werte“ (Standard aus, erscheint nur bei betroffenen Zellen) gilt für die ganze Vorschau, ist Teil des Bestätigungs-Fingerabdrucks und leert nur Preis und Einkaufspreis; der Steuersatz wird nie geleert. `0` ist ein Wert. Andere leere Zellen leeren das Feld wie bisher. Neue Artikel brauchen einen Titel; leerer Steuersatz verwendet den bisherigen Standard; es werden keine Preise oder Steuersätze erfunden.

**Vorschau.** Neue, geänderte und unveränderte Artikel; geleerte Werte und ignorierte leere Zellen (geöffnet, mit Blatt, Zeile, SKU, Feld, bisherigem Wert); Preis- und Steueränderungen (bisher → neu, eingeklappt); Anzahl geänderter Felder; unbekannte Spalten je Blatt; Platzhalter ohne Wert mit Name, Zeilen und SKU; Optionen mit Aufpreis, inklusive (leer oder 0), auf Anfrage (-1) und nicht verfügbar (-2), leere Optionspreise einzeln benannt. Details sind auf 500 Einträge je Liste begrenzt, Tabellen scrollen innerhalb `.dw-import-report__sheets`. Unveränderte Artikel werden nicht geschrieben.

**Spalten und Werte.** Bekannte Spaltennamen werden unabhängig von Groß-/Kleinschreibung erkannt; nach dem Angleichen doppelte Namen sind ein Kopfzeilenfehler. Unbekannte Spalten sind ein nicht blockierender Hinweis, außer sie werden als `#Spalte#`-Platzhalter verwendet. Eigene Meldungen für nicht unterstützte Funktionen (mit Funktionsname und erlaubter Liste), Datums- und Prozentformate, Währungszeichen und Tausendertrennzeichen (auch im CSV-Import; nur die Meldung, nicht die Annahme ändert sich).

**SKUs.** Artikelnummern mit Leerzeichen am Rand werden abgelehnt (`sku_space`), außer ein bestehender Artikel hat genau diese Nummer (historische Bestände bleiben erreichbar). Keine Massenbereinigung.

**Attribute (abgestimmt mit der Produktauslegung).** Eine eingehende Zeile behält die ID einer aktiven Zeile desselben Artikels und Mandanten, deren Gruppe und gespeicherte Importwerte exakt übereinstimmen (Text unverändert, leerer Text gleich NULL, Dezimalwerte als gespeicherte Zahl). Gruppen behalten ihre ID über den Titel. Identische Listen werden nicht geschrieben; geänderte oder entfernte Zeilen/Gruppen werden wie bisher historisiert und neu angelegt. FORM_CALC bleibt beim bisherigen Ersetzen, wenn sich etwas ändert. Rückgabewert des CSV-Imports unverändert.

**Tests (synthetisch, isolierte MariaDB/PHP-Server/Chromium).** `product-excel-parser.php` 181, `product-excel-db.php` 189 (u. a. Behalten/Leeren/`0`/fehlende Spalte für XLS und XLSX, Bindung der Leeren-Auswahl, CSV-Leeren unverändert, Titelpflicht, `sku_space`, Spaltennamen, Optionspreiszustände, identischer Attributreimport ohne Schreibzugriff mit stabilen IDs, geänderte Zeile mit Historie), `product-excel-http.py` 48 HTTP- und 96 Chromium-Prüfungen bei 390/1280 px in DE/EN, Attributimport 105, Produkt-CSV 317, Optionskatalog 25, vollständige `technical-data.py`. Originaldateien von Danfoss/BERGCOLD wurden weiterhin nicht geprüft.

**Grenzen.** Keine Schema-, SQL- oder Versionsänderung. Die Auswahl zum Leeren gilt je Feld (Preis, Einkaufspreis) für alle betroffenen Zellen einer Vorschau, nicht je Zelle. Hinweise sind auf 1.000 begrenzt (Anzahl bleibt exakt). Attributzeilen ohne gespeicherte Artikelnummer oder Artikel-ID (z. B. in der Oberfläche angelegt) behalten seit 1.2.2 beim ersten Reimport ihre ID, wenn alle übrigen Werte übereinstimmen; die beiden Felder werden dabei einmalig nachgetragen (abgestimmt mit der Produktauslegung). Eine abweichende gespeicherte Artikelnummer oder Artikel-ID bleibt eine andere Zeile.

## Nachtrag 2026-12-21: gezielte Stammdatenaktualisierung (1.2.2)

**Wiederholte Importe.** Unveränderte Artikel (CSV und Excel) und Optionen werden nicht geschrieben; Änderungsdatum und -benutzer bleiben, das Ergebnis zählt sie als unverändert. Die CSV-Ergebnisse von Artikel-, Attribut- und Optionsimport sind übersetzt.

**ID-Gegenprüfung.** Eine Spalte `id` im Artikelbereich (CSV und Excel) ist nur eine Kontrolle: Der Artikel wird weiterhin über `sku` im Besitzer-Mandanten bestimmt, die ID wählt nie die zu schreibende Zeile. Eine leere ID-Zelle prüft nichts. Eine ID, die nicht zum Artikel dieser Artikelnummer gehört (anderer Artikel, fremder Mandant, gelöschter Artikel, neuer Artikel), ist ein Zeilenfehler `id_mismatch`, eine nicht ganzzahlige ID `integer`; die Datei wird dann nicht gespeichert. Bisher wurde eine `id`-Spalte stillschweigend ignoriert. Wer Dateien aus einem anderen Mandanten übernimmt, leert die ID-Spalte.

**Nur bestehende Artikel.** Die Auswahl „Nur bestehende Artikel aktualisieren, keine neuen anlegen“ (CSV-Formular; in der Excel-Vorschau, sobald die Vorschau neue Artikel enthält oder die Auswahl getroffen ist) macht unbekannte, fremde oder gelöschte Artikelnummern zu Zeilenfehlern `item_missing`. Sie ist Teil des Bestätigungs-Fingerabdrucks (zusammen mit Mandant, Datei-Hash und Zuordnung): Eine Vorschau mit anderer Auswahl oder aus einem anderen Mandanten wird mit `ITEMS_EXCEL_CHANGED` ohne Schreibzugriff abgelehnt. Ein Excel-Artikelblatt ohne Spalte `title` legt nie neue Artikel an (`item_missing` statt „Titel fehlt“) und eignet sich so für Teilaktualisierungen, z. B. nur `sku` und das zu ändernde Feld.

**Vorschau aller Änderungen.** Neben geleerten, beibehaltenen und Preis-/Steueränderungen listet die Vorschau alle übrigen geänderten Felder (eingeklappt, bisher → neu). Verweise erscheinen mit Namen und ID (z. B. Hersteller, Kategorie, Shop, Lager, Einheit), lange Texte gekürzt auf 80 Zeichen. Auch diese Liste ist auf 500 Einträge begrenzt; die Anzahl bleibt exakt.

**Tests.** Zusätzlich u. a. passende/leere/fremde/gelöschte/andere/nicht ganzzahlige IDs (CSV und Excel), neue Artikel mit ID, nur-bestehend-Modus für CSV und Excel einschließlich Bindung an die Vorschau und Mandantenwechsel, Blatt ohne Titelspalte, weitere Änderungen mit Verweisnamen und Kürzung, alle ohne Schreibzugriff bei Ablehnung; Prüfung über den echten Front-Controller (Apache/mod_php, Chromium, DE/EN, 390/1280 px).

**Leeren je Feld.** Die Auswahl zum Leeren gilt je Feld: „Leere Preiszellen leeren die gespeicherten Preise“ und „Leere Einkaufspreiszellen leeren die gespeicherten Einkaufspreise“ erscheinen jeweils nur, wenn das Feld betroffene Zellen hat oder ausgewählt ist. Die gewählten Felder sind Teil des Fingerabdrucks; eine Bestätigung mit anderer Auswahl wird abgelehnt. Der Steuersatz wird weiterhin nie geleert. Innerhalb eines Feldes gilt die Auswahl für alle betroffenen Zellen der Vorschau; einzelne Zeilen behalten ihren Wert, wenn sie nicht im Blatt stehen oder einen Wert enthalten.
