# Prüfung des Artikel-, Attribut- und Optionenimports

Stand: 2026-11-23. Grundlage: lokaler Repository-Stand, anfangs sauberer Git-Status, `AGENTS.md`, tatsächliche Controller/Models/Views, frisches Installationsschema und bestehende Regressionen. Keine produktive Datenbank, Kundenmedien oder Anwendungs-Konfigurationsdatei mit Zugangsdaten wurde für Tests verwendet. Keine Versionsänderung, Migration, Veröffentlichung oder Bereitstellung.

## Datenfluss und fachliche Regeln

Die bestehenden Routen `items/{item,attribute,option}/import` bleiben erhalten. `Application_Plugin_Acl` und `DEEC_Permission` ordnen sie dem Artikelrecht zu; `import` benötigt die bestehende Schreibberechtigung. `Application_Plugin_Client` setzt bei freigegebenen Parent-Child-Modulen bereits vor dem Controller den wirksamen Mandanten. Die Imports verwenden diesen Kontext; CSV-Felder können ihn nicht überschreiben. Berechtigungen werden nicht durch neue SaaS-Entitlements ersetzt; bestehende Modul-/Freigabeentscheidungen bleiben bestehen.

`Items_Form_Import` validiert jetzt für alle drei Wege eine einzelne CSV, maximal 10.240.000 Bytes, die bestehenden Separator-/Quote-Auswahlen und einen sitzungsgebundenen CSRF-Token. Gelesen wird ausschließlich die von PHP geprüfte temporäre Upload-Datei (`is_uploaded_file`), ohne Übernahme des Benutzernamens in einen Speicherpfad. PHP entfernt diese Datei nach dem Request. Es entstehen keine neuen dauerhaft gespeicherten Importdateien und keine überschreibbaren Dateien im Webverzeichnis. Ein enger MIME-Filter für CSV wäre wegen unterschiedlicher Excel-/Betriebssystem-MIME-Angaben ungeeignet; stattdessen werden Endung, Uploadstatus, Größe und CSV-Struktur geprüft.

Die vorhandenen Models enthalten die Importoperationen. Eine kleine modulinterne Hilfsklasse `Items_Service_CsvImport` bündelt den vorhandenen CSV-Record-Parser, Wertprüfungen, referenzierte Artikel, Transaktionsprüfungen und die Importsperre. Sie benötigt keine neue Bibliothek, keinen Hintergrundjob und keine Änderung an `DEEC_Model_DbTable_Entity` oder `Position`.

| Import | Identität und Umfang | Gewollte Ersetzung |
| --- | --- | --- |
| Artikel | Aktiver Artikel mit gleicher SKU im wirksamen Mandanten; sonst Neuanlage | Nur enthaltene normale Artikelspalten ändern Werte. Nicht enthaltene Artikel bleiben unverändert. IDs, Mandant, Auditfelder, Löschstatus und Varianten-Parent sind nicht importierbar. |
| Bilder | Spalten `image<N>url`, optional Titel/Reihenfolge | Keine URL-Spalten: unverändert. Vorhandene URL-Spalten: vollständige Bildliste. Vollständig leere Liste: ausdrückliches Leeren. |
| Downloads | Spalten `media<N>url`, optional Titel/Reihenfolge | Dieselben Regeln, unabhängig von Bildern. Downloads werden auch bei Neuanlage übernommen. |
| Attribute | Explizit genannte Artikel-SKUs, zusätzlich bestehender Sonderfall `FORM_CALC` | Vollständige neue Liste nur für genannte Artikel. Alte normale Attribute und Gruppen werden deaktiviert; historische Gruppen bleiben gespeichert. Der vorhandene parentlose `FORM_CALC`-Sonderpfad bleibt erhalten. |
| Optionen | Explizit genannte `parentsku` | Vollständige neue Liste inklusive Gruppen. Entfernte Positionen/Gruppen werden deaktiviert; nicht genannte Artikel bleiben unverändert. |

Die gesamte Datei wird strukturell geprüft. Innerhalb der Importsperre und Transaktion werden anschließend alle Werte, Platzhalter und Referenzen geprüft, bevor der erste Schreibversuch erfolgt. Datenbankfehler während einer späteren Schreiboperation rollen die gesamte Datei zurück. Erfolg wird erst nach Commit angezeigt. Die Engine-Prüfung umfasst alle vom jeweiligen Import beschreibbaren Tabellen, einschließlich bedingt beteiligter Slug-/Redirect- und eBay-Tabellen. Nichttransaktionale oder fehlende Tabellen führen zur Ablehnung.

Die gemeinsame Advisory-Sperre gilt je Datenbank und wirksamem Mandanten für **alle drei** Importarten und wird vor Transaktionsbeginn erworben. Der bisherige Sperrname `itematr-import:<hash>` bleibt aus Kompatibilitätsgründen erhalten. Nach zehn Sekunden Wartezeit erfolgt ein Fehler ohne Schreibversuch; nach normalem Fehler oder Verbindungsabbruch ist ein erneuter Import möglich. Artikel werden vor der Referenzverwendung mit `FOR UPDATE` gelesen. Andere Bearbeitungswege nehmen nicht automatisch an der Advisory-Sperre teil.

## Befunde und Korrekturen

P0: Kein separat nachgewiesener P0-Befund. Die folgenden P1-Befunde betrafen unmittelbar Datenintegrität oder nicht ausreichend geschützte Schreibvorgänge.

| Priorität | Nachgewiesene Ursache vorher | Korrektur |
| --- | --- | --- |
| P1 | Artikelimport deaktivierte nach jedem Update sämtliche Medien, auch ohne Bildspalten; Downloads wurden mitgelöscht. | Auswahl nach ausdrücklich vorhandenen URL-Spalten, Mandant, Artikelkontext und Medientyp; getrennte vollständige Ersetzung. |
| P1 | Medien wurden nach dem Artikel-Commit geändert. Fehlende Dateien wurden nur ausgegeben und fehlten anschließend in der Ersatzliste. | Alle Referenzen vorab prüfen; Artikel, Medien, lokale eBay-Listen, Slugs und Redirects gemeinsam transaktional speichern. |
| P1 | Zusammengesetzte Medienpfade akzeptierten Traversal; Dateiexistenz alleine reichte als Bildprüfung. | Bestehende `DEEC_Emailattachment::checkPath`-Regel verwenden, Symlinks/Pfadausbrüche ablehnen, reguläre lesbare Dateien im Mandantenverzeichnis und Bild-MIME prüfen. Keine physischen Mediendateien löschen. |
| P1 | Optionengruppen wurden physisch entfernt und separat von Optionen neu angelegt; keine Gesamttransaktion und keine Importsperre. | Validierte Gesamtliste, gemeinsame Transaktion/Sperre, Soft-Delete entfernter Gruppen/Optionen. |
| P1 | Der Optionenimport verwendete `addPosition` für jede Zeile: wiederholte Geschwister-Normalisierung und Abfragen; IDs wurden stets erneuert. | Vorhandene eindeutige Identitäten wiederverwenden, Reihenfolge einmal im Durchlauf vergeben, direkte bestehende `create`-/`updatePosition`-APIs verwenden. |
| P1 | Fehlende/unbekannte Parent-SKUs und unvollständige Zeilen wurden übersprungen. Der Rest konnte als Ersatzliste gespeichert werden. | Gesamte Datei vor jedem Schreibversuch ablehnen; keine aus fehlerhaften Teilmengen abgeleitete Löschung. |
| P1 | Doppelte/fehlende Header, doppelte SKUs, unzulässige Zahlen und technische Systemspalten konnten ungeprüft wirken. | Header-/Zeilenprüfung, eindeutige Artikelauflösung entsprechend Datenbank-Kollation, explizite Importfelder und schemaabhängige Werteprüfung. Mehrdeutige bestehende SKU-Zuordnungen werden abgelehnt. |
| P1 | Artikel-/Optionenupload erlaubte mehrere fremde Dateitypen; separate Uploadadapter umgingen die Formularvalidierung, Uploadfehler wurden verschluckt; CSRF fehlte auch beim Attributformular. | Einheitlich eine CSV, ausschließlich validierter temporärer Upload, CSRF und vollständig escaped Fehlerausgabe. Nach ungültigem Token rendert das Formular wieder den gültigen Sitzungstoken. |
| P1 | Roh-Referenzfelder konnten auf fremde Mandanten zeigen; Optionen verwendeten außerdem eine undefinierte Währungsliste. | Mandantengebundene Referenzlisten, Typ-/Shopprüfung bei Kategorien, geprüfte Hersteller und Währungen bei Attributen/Optionen. |
| P2 | Neue Artikel ersetzten keine Platzhalter und übernahmen keine Downloads; Nullpreise/-mengen wurden als leer übersprungen. | Gemeinsame Verarbeitung für Neu-/Bestandsartikel, CSV-/Attribut-Platzhalter einschließlich `#sku#`, explizite Nullwerte. |
| P2 | Unveränderte Shop-ID ohne Kategorie konnte die vorhandene Shopkategorie entfernen. | Bestehende `Items_Service_ShopAssignment`-Normalisierung mit vollständigem Altzustand wiederverwenden; öffentliche Slugs erhalten. |
| P2 | Alte Attributgruppen wurden physisch entfernt, obwohl alte Attributzeilen nur deaktiviert wurden. | Gruppen ebenfalls deaktivieren, sodass historische Gruppenreferenzen erhalten bleiben. |
| P2 | Unescaped Ausgaben und verfrühte/irreführende Erfolgsmeldungen. | Ergebnisse als Zähler nach Commit; HTML-Escaping im View, Datenbankdetails nur im Serverlog. |

Die allgemeine unspezifische `Media::deleteMediaByParentID`-Methode wird vom Import nicht mehr verwendet; ihre übrigen Aufrufer wurden in diesem Auftrag nicht umgebaut. Keine neuen Dateilöschmechanismen.

## Identitäten und Kompatibilität

- Artikel-SKU-Vergleiche folgen der tatsächlichen Spaltenkollation. Bestehende SKU-Schreibweisen/IDs bleiben erhalten. Kollationsgleiche neue SKUs in derselben Datei und mehrdeutige aktive Bestands-SKUs werden vor Schreibversuchen abgelehnt. Das ist auch bei Varianten wichtig: außerhalb des Imports vorhandene doppelte SKUs werden nicht nachträglich verändert oder per neuem Unique-Index verboten.
- Optionen werden primär über Gruppe plus Options-SKU identifiziert; ohne SKU über Gruppe plus Titel. Ist SKU beziehungsweise Titel im Artikel beiderseits eindeutig, bleibt die Options-ID auch bei Gruppenwechsel erhalten. Gruppen behalten bei eindeutig gleichem Titel ihre ID. Mehrdeutige bestehende Treffer erhalten neue IDs; alte Zeilen bleiben deaktiviert gespeichert. Entfernte Datensätze werden nicht später automatisch reaktiviert.
- Die Ersetzung einer Optionsliste bleibt eine vollständige Neudefinition ihrer importierbaren Felder: ausgelassene optionale Positionsfelder werden wie bei der bisherigen Neuanlage auf `NULL` gesetzt. `value` bleibt wie bisher beim Optionenimport ungenutzt. Gruppenfelder ohne CSV-Abbildung bleiben bei wiederverwendeten Gruppen erhalten. Keine Rekalkulation gespeicherter Variantenpreise oder ausgestellter Belege.
- Die bestehende Varianten-/Beleg-Verknüpfung wird nicht gelöscht. Entfällt eine dort verwendete Option aus der aktiven Liste, bleibt der historische Datensatz erhalten; neue Auswahlen müssen weiter die bestehenden aktiven Options-/Gruppenprüfungen bestehen. Eine automatische fachliche Umbuchung bestehender Varianten wäre eine separate Entscheidung.
- Reihenfolge, normale Attribute, Beschreibungen, technische Zusatzspalten, Gruppen und `FORM_CALC`-Werte bleiben unterstützt. Das vorhandene Attributverfahren zur Ersetzung anhand alter Attributbeschreibungen bleibt bestehen. Normale Attribut-IDs werden wie bisher neu angelegt; alte Datensätze bleiben deaktiviert erhalten. Der besondere `FORM_CALC`-Pfad wird weiterhin gesondert ersetzt.
- Komma/Semikolon, einfache/doppelte Quotes, UTF-8-BOM und mehrzeilige Beschreibungen bleiben unterstützt. Vollständig leere Zeilen werden ignoriert. Nichtleere verkürzte/überlange Zeilen werden abgelehnt; unbekannte technische Spalten bleiben zulässig. Spaltennamen bleiben wie bisher case-sensitive.
- Zahlen unterstützen Dezimalkomma/-punkt und die vorhandene `DECIMAL(12,4)`-Genauigkeit ohne stilles Abschneiden. Null ist gültig. `dewawidiscount` muss zwischen 0 und 100 liegen. Währungscode und bestehende Anzeigeform wie `EUR (€)` sind zulässig. Gültige Preisregelaktionen sind die vier vorhandenen DEEC-Aktionen sowie leer/`0`; Prozentabschläge werden auf 0–100 geprüft. Steueraliaswerte wie `19`, `19,0`, `19.0000` werden numerisch aufgelöst.
- Numerische Lieferzeit-IDs und vorhandene Titel werden unterstützt; ein tatsächlich vorhandener Titel hat wie im Altimport Vorrang. Leere optionale Medienreihenfolge verwendet weiterhin die Index-Reihenfolge. Metadaten ohne zugehörige URL-Spalte beziehungsweise nichtleere Metadaten bei leerer URL werden als unvollständige Angaben abgelehnt.
- Ungültiges UTF-8, NUL, schemaüberschreitende Texte und unter `utf8mb3` nicht speicherbare Zeichen führen zur Ablehnung. Es findet keine erratene CP1252-Konvertierung statt. Solche Dateien müssen explizit als UTF-8 exportiert werden. Bewusst strengere Ablehnungen sind im Bericht benannt; stummes Kürzen/Teilimportieren wird nicht als Kompatibilität erhalten.

## Vollständiges Leeren: noch offene fachliche Entscheidung

Ein fehlender Artikel oder eine Datei nur mit Header leert niemals dessen Attribute/Optionen. Ein eindeutiger vorhandener CSV-Marker zum Leeren einer solchen Liste wurde nicht gefunden. Leere Titel werden weiter abgelehnt, damit fehlerhafte Exportzeilen keine Löschung auslösen.

**Vorschlag, nicht implementiert:** zusätzliche Spalte `import_action`, Wert `clear`, genau eine alleinstehende Zeile je SKU beziehungsweise `parentsku`; sämtliche Attribut-/Optionsfelder dieser Zeile müssen leer sein. `clear` darf für denselben Artikel nicht mit normalen Zeilen gemischt werden. Alle anderen Aktionen ablehnen; nur Artikel im wirksamen Mandanten zulassen. Vor Umsetzung sind insbesondere der Umgang mit gespeicherten Varianten und der separate `FORM_CALC`-Sonderfall festzulegen. Keine neue Löschsemantik wurde stillschweigend aktiviert.

## Ausgeführte Tests

Alle Datenbanktests initialisieren eigene MariaDB-Datenverzeichnisse/Unix-Sockets unter `/tmp` mit `--skip-networking`. HTTP-/Browserprüfungen verwenden lokale Fixture-Server mit synthetischen Daten. Der normale Sandbox-Lauf konnte keinen Unix-Socket binden; die isolierten Tests wurden anschließend mit der dafür nötigen freigegebenen Ausführung erfolgreich ausgeführt.

| Befehl | Ergebnis |
| --- | --- |
| `python3 tests/items/attribute-import-db.py` | 105 bestehende Attributprüfungen bestanden. |
| `python3 tests/items/attribute-import-db.py product-import-db.php` | Vollständige 105 Attributprüfungen plus Produkt-/Rollback-/Sperr-/Lastprüfungen und echte Multipart-HTTP-Prüfungen; Endzahlen unten. |
| `php tests/items/shop-assignment.php` | 26 bestanden. |
| `php tests/items/item-reference-validation.php` | 15 bestanden. |
| `php tests/items/itemlist-regression.php` | 24 bestanden. |
| `php tests/security/permissions.php` | 450 bestanden, einschließlich Ablehnung von Import ohne Schreibrecht und Parent-Child-Kontext. |
| `php tests/security/shop-inquiry-calculation.php` | 16 bestanden. |
| `php tests/documents/calculation.php` | 736 bestanden, einschließlich PDF-Payloads und Schutz finalisierter Belege. |
| `php tests/documents/position-read.php` | 244 bestanden. |
| `php tests/security/inquiry-selection.php` | 31 Dependency-/Default-Prüfungen und kumulativ 53 Selection-/Freigabeprüfungen bestanden. |
| `php tests/site/search.php` | 168 bestanden. |
| `php tests/site/slugs.php` | 71 bestanden; zwei Quellpfadprüfungen auf den neuen tatsächlichen Importort umgestellt, zusätzlich reale Import-/Slug-Rollbacks in MariaDB geprüft. |
| `python3 tests/security/shop-inquiry-quote.py` | 770 Quote-/Transaktions-/PDF-/Replay-Prüfungen, 57 Katalog- und 95 Variantenprüfungen bestanden; HTTP- und Chromium-Katalog-/Variantenabläufe bei 390/1280 px ebenfalls bestanden. |
| `python3 tests/site/image-layout-http.py` | 132 Chromium-Prüfungen bestanden; Produktbilder bei 1365/768/500/390 px und CMS-Karten. |
| `php -l` für sämtliche 16 geänderten/neuen PHP-/PHTML-Dateien; Python-Kompilierung; `git diff --check` | Bestanden. |

Die neuen Datenbankfälle prüfen unter anderem 10 → 8 Bilder, unveränderte Bilder ohne Bildspalten, getrennte/ausdrücklich leere Downloads, Dateiexistenz/MIME/Symlinks, neue Artikel mit Platzhaltern/Downloads, Nullwerte, Dubletten, kollationsgleiche SKUs, Fremdmandanten, Systemfelder, fehlende Parent-SKU auch am Dateiende, reduzierte Listen/Gruppen, stabile Options-/Gruppen-IDs, Gruppenwechsel, historische Belege/Variantenrelationen, Fehler bei Artikel/Gruppe/Option/Entfernung/Medium/Slug, Rollback über mehrere Artikel, MyISAM-Ablehnung und Wiederholung nach Fehlern.

Unabhängige Prozesse prüfen die gemeinsame Artikel-/Optionensperre, unsichtbare uncommittete Änderungen, harten Prozessabbruch mit vollständigem Rollback/Freigabe und Wiederholung. Die ursprünglichen Attributtests prüfen zusätzlich parallele erste Imports und konsistente Lesesnapshots. Der reale Zehn-Sekunden-Sperr-Timeout wird ohne Schreibversuch/Resttransaktion geprüft.

Die HTTP-Prüfungen rufen echte Importcontroller/Formulare/Views mit PHP-Multipart-Uploads auf: gültige CSVs aller drei Importarten, ungültiger CSRF-Token mit korrigierter Wiederausgabe, Dateitypen, Anzahl, Größe, Separator, fehlende Datei, ungültiges Encoding und escaped Fehler. Sie ersetzen keinen vollständigen angemeldeten Produktions-Frontend-Test; ACL/Parent-Child-Regeln werden separat in den bestehenden Permissiontests geprüft. Kein Produktivtest.

### Lastmessung

12.000 Optionszeilen für einen Artikel in zwölf Gruppen, Erstimport und identischer Wiederholungsimport. Gemessen wird der tatsächliche Modelpfad mit MariaDB, inklusive Validierung/Transaktion; 32 MiB InnoDB-Bufferpool, PHP 8.3.6, MariaDB 10.11.14. Peak-RAM ist der PHP-Prozess einschließlich zuvor gelaufener Fixtures/Regressionen, keine zusätzliche Excel-Speichermessung.

| Durchlauf | Zeit | PHP-Peak | Leseabfragen | Schreibabfragen |
| --- | --- | --- | --- | --- |
| Erstimport | 2,435 s | 46 MiB | 12 | 12.014 |
| Identischer Wiederholungsimport | 3,766 s | 74 MiB | 12 | 12.012 |

99 Produktprüfungen plus alle 105 Attributprüfungen und 30 echte Multipart-HTTP-Prüfungen bestanden. Die Wiederholung aktualisiert 12.000 Optionen mit denselben IDs; es entstehen keine zusätzlichen aktiven Optionen. Keine Leseabfrage pro Optionszeile und keine wiederholte Geschwister-Normalisierung. Schreiboperationen bleiben linear pro Datensatz, zuzüglich Gruppen-/Deaktivierungsoperationen. Zeiten schwanken mit dem Host und sind keine Produktions-SLA.

## Geänderte Dateien

- Controller: `application/modules/items/controllers/ItemController.php`, `AttributeController.php`, `OptionController.php`.
- Formular: `application/modules/items/forms/Import.php`.
- Bestehende Models: `application/modules/items/models/DbTable/Item.php`, `Itematr.php`, `Itemopt.php`.
- Gemeinsame Importprüfungen: `application/modules/items/services/CsvImport.php`.
- Bestehende Views: `application/modules/items/views/scripts/item/import.phtml`, `attribute/import.phtml`, `option/import.phtml`.
- Tests/Runner: `tests/items/attribute-import-db.py`, `tests/items/product-import-db.php`, `tests/items/product-import-http.py`.
- Isolierte Fixtures: `tests/items/fixtures/product-import-bootstrap.php`, `product-import-worker.php`, `product-import-http.php`.
- Bestehende Slug-Regression: `tests/site/slugs.php`.
- Dokumentation: dieser Bericht und `tests/items/attribute-import-review.md`.

## Grenzen und manuelle Schritte

- Bergcold-, CF-, Daikin- und Berling-Originaldateien (`xls`, `xlsx`, `csv`) waren weder im Repository noch in den bereitgestellten Attachments vorhanden. Keine Originalinhalte wurden angenommen. Vor einem fachlichen Einsatz sind diese Dateien auf die benannten expliziten Validierungsregeln zu prüfen, insbesondere Encoding, Dubletten und mehrdeutige SKUs.
- Die reale Anwendungsdatenbank wurde absichtlich nicht inspiziert. Bestehende Installationen müssen die bereits vorgesehenen Tabellen besitzen und transaktionale Engines verwenden. Bei abweichendem Schema/Engine verweigert der Import die Verarbeitung; notwendige Korrekturen am Bestand benötigen eine gesonderte Freigabe. Kein automatisches Nachholen von Migrationen.
- Kein Unique-Index, keine Schema-/SQL-Migration und keine Änderung von Version `1.1.8`. `structure.sql` und `update-1.1.7-1.1.8.sql` bleiben unverändert. Es gibt für diese Korrekturen keinen SQL-Nachlauf.
- Bereits zuvor deaktivierte Medien oder ersetzte Options-/Gruppenidentitäten werden nicht automatisch rekonstruiert. Eine Bestandsreparatur benötigt konkreten Datenbestand und separaten Auftrag.
- Andere Bearbeitungswege beteiligen sich nicht an der gemeinsamen Importsperre. Normale InnoDB-Konflikte rollen den Import zurück. Ein Worker-/Queue-System, unterbrechbares Chunk-Commit und eine Importvorschau wurden nicht eingeführt.
- Autocommit-Leser können weiterhin zwischen separaten Abfragen unterschiedliche vollständig committete Generationen sehen; die bereits dokumentierte Inquiry-Lesegrenze bleibt bestehen. Keine uncommittete Teilliste wird sichtbar.
- Lokale eBay-Zuordnungen werden atomar aktualisiert. Ein leeres optionales eBay-Konto lässt die bestehende Zuordnung wie bisher unverändert; `0` entfernt sie ausdrücklich. Es erfolgen weder externe eBay-Aufrufe noch Tests mit echten Integrationskonten. Varianten-/historische Belegwerte werden nicht automatisch synchronisiert.

## Späterer Excel-Import: Konzept, keine Implementierung

Empfehlung für den späteren Block: drei ausdrücklich benannte Blätter **Artikel → Attribute → Optionen** in dieser Reihenfolge verarbeiten. Blattdaten zunächst normalisieren/validieren und dieselben bestehenden Modelregeln verwenden. Neue Artikel müssen für Attribut-/Parent-SKU-Auflösung verfügbar sein; Daten aus dem Attributblatt müssen vor Optionen als Platzhalter bereitstehen. Die jetzigen öffentlichen `importCsv`-Methoden verlangen jeweils ihre eigene Transaktion. Für eine gemeinsame Workbook-Transaktion muss die interne Verarbeitung künftig gezielt in Vorbereitung/Speichern innerhalb einer einzigen Sperre/Transaktion aufgeteilt werden; bloß drei Aufrufe hintereinander würden einen teilweise importierten Workbook erlauben. Das wurde hier nicht vorweggenommen.

**PhpSpreadsheet** ist der passendere Kandidat, wenn sowohl echtes BIFF-`.xls` als auch `.xlsx` verbindlich sind. Beide Reader werden unterstützt; Daten-/Blattfilter begrenzen die geladene Menge. `readDataOnly` enthält weiterhin Formeln und verliert Formatmasken, sodass Zahlen-/Datumsunterscheidung und führende SKU-Nullen bewusst behandelt werden müssen. [Offizielle Reader-Dokumentation](https://phpspreadsheet.readthedocs.io/en/latest/topics/reading-files/)

Der am Prüfdatum gelesene PhpSpreadsheet-Master verlangt PHP `^8.2` und u. a. DOM, Fileinfo, GD, mbstring, XMLReader/XMLWriter und ZIP. Die lokale CLI 8.3.6 besitzt diese Extensions; die Web-SAPI und alle unterstützten Zielinstallationen müssen vor Auswahl einer **fest gepinnten, gepflegten Releaseversion** gesondert geprüft werden. Kein Paket wurde installiert. [Offizielle Paketanforderungen](https://raw.githubusercontent.com/PHPOffice/PhpSpreadsheet/master/composer.json)

**OpenSpout** ist eine Streaming-Alternative für `.xlsx`, CSV und ODS, deckt jedoch das geforderte alte `.xls` nicht ab. Der geprüfte 4.x-Zweig verlangt PHP 8.3–8.6. Eine zweite Bibliothek nur für `.xls` würde unnötig zwei Importleser einführen; deshalb derzeit kein bevorzugter Gesamtansatz. [Offizielles Projekt](https://github.com/openspout/openspout), [4.x-Paketanforderungen](https://raw.githubusercontent.com/openspout/openspout/4.x/composer.json)

PhpSpreadsheet hält Zellen im Speicher; dokumentiert sind durchschnittlich rund 1,6 KiB je Zelle auf 64-Bit-PHP. 12.000 × 20 Zellen bedeuten rechnerisch bereits etwa 375 MiB reine Zellobjekte, zuzüglich weiterer Strukturen. Blatt-/Spalten-/Zeilenfilter, begrenzte geladene Bereiche und ein repräsentativer Workbook-Lasttest sind daher erforderlich. Diese Schätzung ist keine Messung mit den fehlenden Originaldateien. [Offizielle Speicherhinweise](https://phpspreadsheet.readthedocs.io/en/latest/topics/memory_saving/)

Formeln sind gesondert fachlich freizugeben: `getValue()` liefert die Formel, `getCalculatedValue()` berechnet sie. Vorschlag für einen ersten sicheren Excel-Block: in Identitäts-/Referenzfeldern nur Literalwerte; Formeln in Zahlenfeldern zunächst ablehnen oder einen ausdrücklich festgelegten, begrenzten Berechnungspfad mit Fehler-/Zyklus-/Laufzeitgrenzen testen. Gespeicherte Cache-Ergebnisse können veraltet sein; externe Bezüge dürfen keine Netzwerkzugriffe auslösen. Keine Excel-/Makroausführung. [Offizielle Formeldokumentation](https://phpspreadsheet.readthedocs.io/en/latest/topics/calculation-engine/)

Zusätzlich erforderlich: nur explizite Xls/Xlsx-Reader, tatsächlichen Container prüfen, keine HTML-als-XLS-Ausweichinterpretation, verschlüsselte/makrohaltige Dateien ablehnen, ZIP-Eintrags-/Entpackgrößen-/Zell-/Blattgrenzen, sichere XML-Einstellungen und keine externen Entitäten. Die Bibliothek hat standardmäßig eine DOCTYPE-/Entitätsprüfung; diese darf nicht deaktiviert werden. Temporärdateien außerhalb öffentlich erreichbarer Pfade halten und nach Abschluss entfernen. [Offizielle Reader-Sicherheit](https://phpspreadsheet.readthedocs.io/en/latest/topics/reading-files/)

Die Entscheidung über Null-Listen-Marker, Workbook-Atomizität und zulässige Formeln gehört vor die spätere Implementierung. Dieser Auftrag implementiert keinen direkten Excel-Import.

## Konsolidierte Validierungsberichte (2026-12-11)

Artikel-, Attribut- und Options-CSV sammeln erwartete Datenfehler jetzt vor dem ersten Speichern. Die vorhandenen `prepareImport()`-/`saveImport()`-Verträge, Mandantenscopes, Datenbanksortierung für SKU-Identitäten, Importsperre und Transaktion bleiben maßgeblich. Ein Fehler lehnt die gesamte Datei ab; gültige Zeilen einer fehlerhaften Datei werden nicht teilweise gespeichert. Fehlerfreie CSV werden weiterhin direkt importiert, ohne zusätzliche Bestätigung. Die Shop-Regeln aus `e8c7def9` und `907c5a70` bleiben erhalten: ausdrücklich `shopid=0` ignoriert mitgeführte Shop-Kategoriepfade/-IDs, die zentrale Normalisierung entfernt die Kategorie und deaktiviert `shopenabled`; widersprüchliche explizite Sichtbarkeitswerte werden weiter abgelehnt.

`Items_Service_ImportValidation` sammelt strukturierte Befunde und ist zugleich die bestehende `InvalidArgumentException`-Ablehnung für Aufrufer. Nur ausdrücklich als `Items_Service_ImportValueError` klassifizierte Datenfehler werden fortgesetzt. Datenbank-, Autorisierungs- und Programmfehler werden nicht zu gewöhnlichen Zeilenfehlern umgedeutet. Nicht sicher fortsetzbare CSV-Struktur oder ein Ressourcenlimit brechen ab; Bericht und Download kennzeichnen die Prüfung dann ausdrücklich als unvollständig. Unerwartete Verarbeitungsfehler zeigen keine SQL-/Serverdetails im Browser, sondern einen Hinweis auf das Serverprotokoll.

Die Berichtssumme enthält erkannte Datenzeilen, vollständig durchlaufene Prüfzeilen, betroffene Zeilen, erkannte Fehler und **0 gespeicherte Datensätze**. Je Befund werden Satznummer, physische Startzeile, SKU/Eltern-SKU, Spalte, begrenzter relevanter Wert und eine deutsche/englische Korrekturhilfe ausgegeben. Fehlende und mehrdeutige Referenzen werden getrennt; Kategoriefehler nennen das scheiternde Pfadsegment und den Shop-Kontext. Mehrere bestehende mehrdeutige SKUs werden allen betroffenen Quellzeilen zugeordnet. Datenbankseitig gleichwertige hochgeladene SKUs betreffen auch die erste Zeile der jeweiligen Dublette. Unabhängige Felder und Medienlisten werden weiter geprüft; von einer fehlgeschlagenen Voraussetzung abhängige Prüfungen entfallen, damit keine irreführenden Folgefehler entstehen. FORM_CALC und die bestehenden Ersetzungs-/Identitätsregeln bleiben erhalten.

CSV-Satznummern zählen logische Datensätze ab Kopfzeile 1 und einschließlich leerer Datensätze. Ein mehrzeiliges Feld mit Textbegrenzern ist genau ein Satz. Physische Startzeilen werden separat geführt; Summen der Datenzeilen schließen Leerzeilen und Kopfzeile aus. Bei nicht mehr lesbarer Struktur sind die erkannten Datenzeilen nur der bis dahin gelesene Teil. Arbeitsmappen verwenden weiterhin die ursprünglichen Blattzeilen.

Die HTML-Ansicht zeigt maximal 100 Befunde als umbrechende Karten. Der CSV-Download enthält alle bereits erkannten Befunde samt Summen und Vollständigkeitsstatus, auch wenn die Anzeige begrenzt ist. Werte und Kontexttexte sind jeweils auf 512 Unicode-Zeichen begrenzt, fehlerhafte UTF-8-Ausgaben werden bereinigt; HTML wird escaped. Der Export verwendet UTF-8-BOM, Semikolon, korrektes CSV-Quoting und schützt Felder mit Formelpräfixen einschließlich führender Steuer-/Leerzeichen durch ein vorangestelltes Apostroph.

Es gibt keine neue persistente Berichtstabelle und kein öffentliches Downloadverzeichnis. Die vorhandene serverseitige Session hält nur den jeweils letzten begrenzten Bericht für höchstens 15 Minuten. Download über die bestehende Importaktion verlangt deren unveränderte Schreibberechtigung sowie passende Session, Benutzer, wirksamen Mandanten, Importtyp und zufälligen Token. Neue Berichte ersetzen alte; ein neuer gültig angenommener Importversuch, Verwerfen einer Arbeitsmappe, Benutzer-/Mandantenwechsel oder Ablauf räumt den Bericht auf. Die Antwort ist `private, no-store` und `nosniff`.

Zusätzlich zur unveränderten 10.240.000-Byte-Uploadgrenze begrenzen CSV jetzt Datenzeilen auf 50.000, Kopfspalten auf 128 und Datenzellen auf 400.000. Das Berichtsbudget liegt bei 5.000 Datenbefunden bzw. etwa 4 MiB serialisierten Befunden, zuzüglich einer abschließenden Abbruchmeldung. Die Prüfung berücksichtigt das konfigurierte PHP-Speicherlimit mit Reserve. Grenztreffer erzeugen keinen abgeschnittenen, scheinbar vollständigen Bericht, sondern einen klar als unvollständig markierten Abbruch. Die Summen behaupten keine Prüfung der noch nicht durchlaufenen Zeilen.

**Excel-Grenze:** Der kombinierte Import behält seine bestehende Vorschau, Bestätigung und Abhängigkeitsreihenfolge. Die gemeinsamen Modelprüfungen sammeln Befunde innerhalb des jeweils geprüften Arbeitsblatts. Scheitert ein Blatt, werden nachgelagerte abhängige Blätter nicht mit unvollständigen Artikel-/Attribut-Platzhaltern geprüft; der Bericht nennt das Blatt und ist als unvollständig markiert. Die Summen beziehen sich dann auf dieses Blatt, nicht auf die gesamte Arbeitsmappe. Adapter-/Formelfehler, globale Workbook-Identitätsauflösung und Strukturfehler vor den Modelprüfungen bleiben fatale Einzelmeldungen mit Unvollständigkeitshinweis. Ein vollständiger blattübergreifender Sammelbericht benötigt eine eigene, abhängigkeitsbewusste Erweiterung. Es gibt keine automatische Zusammenführung vorhandener SKU-Konflikte und keine Lockerung bestehender Excel-Gates.

Verifikation ausschließlich mit synthetischen Daten am temporären MariaDB-Socket und lokalen HTTP-/Chromium-Fixtures:

- `php tests/items/import-validation.php`: Parserzählung, mehrzeilige Felder, Berichts-/Zeilenlimits, sichere Textausgabe und DE/EN-Meldungen.
- `python3 tests/items/attribute-import-db.py product-excel-db.php`: vorhandene CSV-/Attribut-/Options-, Rollback-, Tenant-, Sperr-, Upload-, Excel-Abhängigkeits-/Vorschau-/Bestätigungsfälle und 12.000-Zeilen-Lasttests; zusätzliche konsolidierte Fehler, mehrdeutige/kollationsgleiche SKUs, Referenzen, Medien, unveränderte Shop-Detachment-Regeln, fehlerhafte und gültige Zeilen ohne Schreibversuche, große Fehlerlisten und fatale Parser-/Datenbankfehler.
- Die HTTP-Erweiterung prüft vollständigen Download bei begrenzter Anzeige, Formelinjektion, HTML-Escaping, Session-/Benutzer-/Mandanten-/Importtypbindung und DE/EN-Karten bei 390/1280 px.
- `php tests/items/shop-assignment.php`, `php tests/items/item-reference-validation.php`, `php tests/security/permissions.php` sowie PHP-Syntax- und Diff-Prüfungen.

Keine Migration, kein Backfill, keine Produktionsdatenänderung, keine Versionsänderung und keine Änderung von Originalimportdateien. Eine durch fehlerhafte Quellen abgelehnte Datei muss weiterhin korrigiert und neu hochgeladen werden; der Bericht ersetzt keine fachliche Freigabe von Herstellerdaten.
