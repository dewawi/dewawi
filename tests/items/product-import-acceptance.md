# Produktimport – Originaldaten und Betriebsabnahme

Prüfdatum: 2026-11-23. Empfehlung: **No-Go für den allgemeinen Produktivimport der vorliegenden Originaldateien.** Daikin besteht den technischen Gesamtimport mit eigens angelegten Testreferenzen; Bergcold, Berling und CF enthalten blockierende Quelldatenfehler. Die lokale Webkonfiguration reicht außerdem nicht für alle Dateien. Diese Empfehlung erteilt keine Release- oder Deploymentfreigabe.

Nachtrag 2026-12-13: Optionale Arbeitsblätter, vollständiger mehrblättriger Prüfbericht und die freigegebene Rundung numerischer Excel-Dezimalwerte sind in `product-excel-import-review.md` beschrieben; die dortigen Originaldateien `danfoss(1).xls` und `bergcold(2|3).xls` wurden in dieser Umgebung nicht geprüft.

## Prüfgrundlage und Isolation

Berücksichtigt wurden `AGENTS.md`, die Implementierungen `5e0b6962`, `7a0afed8`, `57d081ff`, der neuere lokale Stand einschließlich `4811b19c` sowie `product-import-review.md` und `product-excel-import-review.md`. Parallel hinzugekommene Dokumentregressionsänderungen wurden nicht in diesen Auftrag übernommen. Versionsnummer und SQL-Dateien bleiben unverändert.

Das zunächst fehlende Referenzarchiv wurde nach Bereitstellung durch den Auftraggeber tatsächlich geprüft. Ausschließlich private temporäre Verzeichnisse wurden für Originale, ausdrücklich veränderte Testkopien, Analysen und Testmedien verwendet. Das Originalverzeichnis hat Modus 0700, die extrahierten Originaldateien 0600. Keine Originaldatei, Herstellerdatensätze oder Datenbankdumps wurden in das Repository übernommen.

MariaDB wurde mit eigenem temporären Datadir, eigenem Socket und `--skip-networking` gestartet. Die benötigten Tabellen stammen aus `install/config/structure.sql`; es wurde keine Anwendungskonfiguration mit Produktivzugang verwendet. Referenzen, Kontrollmandant, Belegpositionen und Medieninhalte sind synthetisch. Die Testdatenbank wurde vom Runner wieder entfernt. Keine Verbindung zu Produktivdatenbanken, keine Veränderung produktiver Medien oder Dienste.

Automatisierte technische Ergebnisse, noch offene fachliche Entscheidungen und betriebliche Voraussetzungen werden nachfolgend getrennt ausgewiesen.

## Originaldateien und Integritätsnachweis

Archiv: `dewawi-import-referenzdateien.zip`, 1.668.651 Bytes, SHA-256:

`aeb91bea72dc478a9a6d003ff47d7835ab3ef4e8a8ab77394b3fd064495f4e0c`

14 Einträge einschließlich README; CRC-Prüfung erfolgreich. Keine Pfadtraversierung, absoluten Pfade, doppelten Einträge, Symlinks, verschlüsselten Einträge oder auffälligen Entpackgrößen. Alle 13 SHA-256-Werte stimmen mit der enthaltenen README überein. Archiv und extrahierte Originale wurden nach den Tests erneut gehasht und sind unverändert.

| Datei | SHA-256 |
| --- | --- |
| bergcold.xls | `0e73fe12629f22ed166df345070b9cd2276ae894d36503962cf9ab4014b332fd` |
| berling.xls | `f536e6368008628366821891c4f2284f20cc41bd79e9917d1489c15a6d79e5c9` |
| cf(1).xls | `ee1f1007d65e102511896f11be5a522a02b3ac8053401dc48b68157d89e29c8d` |
| daikin.xls | `4db7f917681650c538f35af02e4be7d45252f028f62cc987c66cd642a2f38c51` |
| bergcold-items.csv | `923c4d2882c1a0ae82b26696f8f999d2be3b4fb2ae9cf775d317a73b6c12f2be` |
| bergcold-attributes.csv | `4343cb0d9247dfdff9fa70bb334118f598bc4104239f61255f1034efbd625c7b` |
| bergcold-options.csv | `15623d9feccb7eed7d401b5be72501c10ef577c76799318a2eeb8122bb5d5bb7` |
| cf-items(1).csv | `747c0d6367368285fffd40d935f4a320bdebb654ca09006b4f90d950ae61124a` |
| cf-attributes(1).csv | `cf484f118bb963a5f0108a5cb0312e79be083e362181dd37ce2e0c1bab3beb64` |
| cf-options(1).csv | `dff50eaf34b5fb7697ee3a41a15ca1ee326db77f457ff03af72ec02ea2a5a608` |
| daikin-items.csv | `f6371f097dbf99bfdb7675899979c069ec83790376a56ad2380b27206c17dfd3` |
| daikin-attributes.csv | `2edbfd1409e19003676a4051f0d7be3650bc6af5c213d26a26784a5b7776793d` |
| daikin-options.csv | `d158dcb020487f923520762d7541ffe4f2e763aa71f233be0c98352ad2bf1a72` |

## Tatsächliche Arbeitsmappenstruktur

Alle vier Dateien sind echte XLS-Dateien. Alle Importüberschriften stehen in Zeile 1. Automatische Zuordnung: `items` → Artikel, `attributes` → Attribute, `options` → Optionen. Hilfsblätter sind keine Importtabellen. Angegeben ist die belegte Blattgrenze einschließlich Formatierung/Hilfszellen; daraus folgt keine entsprechende Anzahl importierbarer Datensätze.

| Hersteller | Blätter und Grenzen | Nichtleere Importdatensätze: Artikel / Attribute / Optionen |
| --- | --- | --- |
| Bergcold | `items!AV70`, `attributes!G3229`, `options!AA2166`, `alt!AL4901` | 41 / 757 / 20 |
| Berling | `items!AI213`, `attributes!D1672`, `options!H2`, `sql!K279`, `alt!AM80` | 212 / 1.671 / 1 |
| CF | `items!AL297`, `attributes!K8857`, `options!L11817`, `alt!AC4958`, `Sheet5!I116` | 296 / 8.854 / 11.806; ungültige Zeilen enthalten |
| Daikin | `items!BJ110`, `attributes!D1855`, `options!X1`, `sql!K279` | 109 / 1.854 / 0 |

CF hat 11.816 Optionszeilen nach der Kopfzeile, davon zehn leer. Es wurden keine ungültigen Datensätze herausgefiltert und als erfolgreich importierter Teilbestand ausgegeben. Daikin-Optionen enthalten ausschließlich die Kopfzeile.

Die Spaltenreihenfolge ist tatsächlich unterschiedlich: Daikin-Attribute beginnen mit `title,sku,description,set`; bei Daikin-Optionen steht `sku` vor `parentsku`. Die Zuordnung anhand der Überschriften funktioniert. Keine doppelten nichtleeren Überschriften in den Original-Importtabellen. Leere Überschriften markieren vorhandene Hilfsspalten. Leere Importzeilen werden übersprungen; Daten in Hilfsspalten bilden keinen eigenen Importdatensatz.

## Nachgewiesene Adapterfehler und Korrekturen

1. Der Adapter prüfte bisher jede Formel und jeden Fehlerwert sämtlicher Blätter. Dadurch verhinderten beispielsweise Berling und Daikin mit unbenutztem `sql!A2` beziehungsweise CF mit `Sheet5!I59` den Import, obwohl diese Zellen für die Importwerte nicht benötigt werden. Jetzt werden zuerst die Tabellen zugeordnet, danach sämtliche Importzellen und deren vollständige transitiven Formelabhängigkeiten geprüft. Unbenutzte Hilfsblätter werden nicht berechnet. Benötigte Fehlerwerte, nicht unterstützte Funktionen, Zyklen und externe Formelreferenzen bleiben gesperrt. Nicht dekodierbare XLS-Formeln werden auch bei einer stillen Cache-Ersetzung durch den Bibliotheksreader erkannt, sobald sie benötigt werden.
2. Nichtleere unbenannte Hilfsspalten wurden pauschal abgelehnt, obwohl der vorhandene CSV-Vertrag solche Spalten nicht als Felder übernimmt. Sie werden jetzt mit Blatt-/Zellwarnung ignoriert und bleiben als mögliche Berechnungsabhängigkeiten verfügbar. Benannte technische Spalten bleiben für Platzhalter verfügbar. Warnungen bleiben insgesamt auf 30 begrenzt.
3. Ein reiner Locale-Präfix wie `[$-409]` machte eine sonst eindeutige Ganzzahl-/Nullenmaske uneindeutig. Nur dieser Präfix wird bei der Zahlenformatprüfung entfernt. Führende Nullen bleiben erhalten; Währungsangaben wie `[$USD-409]` werden nicht entfernt. Datums-, Prozent- und uneindeutige Artikelnummernformate bleiben gesperrt.

Bei mehrdeutiger Zuordnung werden zunächst nur Metadaten geliefert. Erst die explizite Auswahl wird eingelesen und berechnet. Zur Bestätigung wird die serverseitig gespeicherte Zuordnung verwendet; manipulierte POST-Zuordnungen ersetzen sie nicht. Rich-Text-Überschriften bleiben auch nach der vorgezogenen Erkennung unterstützt und sind für XLS/XLSX geprüft. Bestehende Transaktionen, Sperren, Preisvalidierung, Identitätsregeln und Berechtigungen wurden nicht geändert.

Geänderte Implementierung: `ExcelImport.php`, `WorkbookUpload.php`, `ItemController.php`, DE-/EN-Importübersetzungen. Synthetische Regressionen: `product-excel-parser.php`, `product-excel-http.py`. Lokaler Korrekturcommit: `0ae48388` – `fix excel worksheet and helper column validation`. Keine neue Architektur oder Abhängigkeit.

## Datenqualität und Vergleich mit CSV

Verglichen wurden tatsächliche Neuberechnungsergebnisse mit den gelieferten CSV-Dateien, nicht ausschließlich gespeicherte Excel-Caches. CSV wurde mit dem vorhandenen Parser, Komma und doppelten Anführungszeichen gelesen; mehrzeilige HTML-Felder und vorhandene Escape-Konventionen wurden berücksichtigt. Alle CSV-Dateien sind UTF-8 und haben konsistente logische Satzbreiten. „Strukturell lesbar“ bedeutet noch keinen fachlich gültigen Datenbankimport. Vergleiche gemeinsamer Datensätze verwenden eindeutige Identitäten; mehrdeutige Schlüssel werden nicht willkürlich zugeordnet.

| Hersteller | XLS gegen CSV | Einordnung |
| --- | --- | --- |
| Bergcold | CSV: 119 Artikel, 3.415 Attribute, 2.160 Optionen; XLS: 41 / 757 / 20. 31 gemeinsame Artikel vollständig gleich; zehn abweichende `price`-Werte. Von 757 gemeinsamen Attributen 746 gleich, elf Beschreibungsabweichungen. Alle 20 gemeinsamen Optionen haben abweichende Preise. | Unterschiedlicher Umfang und Rechen-/Datenstand; keine Gleichwertigkeit der gesamten Dateien. Zehn XLS-Artikelpreise überschreiten die erlaubten vier Nachkommastellen. |
| Berling | Keine mitgelieferten CSV-Dateien. Vier doppelte Artikel-SKU-Paare in 212 Zeilen. | Separat geprüft; keine CSV-Gegenprobe behauptet. Doppelte Artikelidentitäten sind ungültige Quelldaten. |
| CF | CSV ebenfalls 296 / 8.854 / 11.806 nichtleere Datensätze. Unterschiede gemeinsamer eindeutiger Artikel: `price` 231, `specialprice` 279, `cost` 288. 918 Attributbeschreibungen und 3.944 Optionspreise abweichend. | Keine pauschale Rundungsdifferenz: Vergleich nach zwei Nachkommastellen erklärt nur 1 / 10 / 3 der genannten Artikelpreisabweichungen und 20 Optionspreisabweichungen. Fachliche Quellfreigabe erforderlich. |
| Daikin | 109 gemeinsame Artikel; `price`, `specialprice`, neu berechnete `manufacturersku` und technische `x…`-Werte stimmen mit CSV überein. Benannte Kalkulationshilfen wie `LISTENPREIS`, `EK`, `NETTO EBAY`, `PAYPAL` weichen ab. Attribute: XLS 1.854, CSV 1.717; 1.547 gemeinsame eindeutige Attribute stimmen nach Neuberechnung überein, 307 nur XLS, 170 nur CSV. CSV 67 Optionszeilen, XLS keine. | Hauptpreise technisch bestätigt; abweichender Umfang und technische Kalkulationsstände müssen fachlich bestätigt werden. Das leere XLS-Optionsblatt ersetzt nicht automatisch die 67 CSV-Optionen. |

Weitere konkrete Quellbefunde:

- Bergcold `items`, Zeile 30: Steuerzeichen in `image15url`, `image16url`, `image17url`; der gemeinsame Medienpfadvalidator lehnt ab. Keine automatische Pfadbereinigung. Zehn der 33 nichtleeren Artikelpreise sind zu präzise, beispielsweise Zeilen 49, 51, 54–55. Keine automatische Rundung.
- Berling: erster Abbruch wegen doppelter Artikel-SKU bei `items`, Zeile 184. Keine automatische Deduplizierung.
- CF: fehlende Artikel-SKU in Zeilen 231, 232, 233 und 237. 554 Attributzeilen ohne mindestens ein Pflichtfeld, darunter 365 ohne Titel und 190 ohne SKU, mit einer Überschneidung. Drei exakte Attributduplikate unter den sonst pflichtfeldgültigen Zeilen. 250 Optionszeilen ohne Parent-SKU; 16 ohne Titel. 117 mehrfach verwendete Optionsidentitäten mit insgesamt 126 zusätzlichen Zeilen nach der bestehenden Eltern-/Gruppen-/SKU-oder-Titel-Regel. Artikel: jeweils 229 zu präzise Werte in `price`, `specialprice`, `cost`; Optionen: 2.976 zu präzise Preise. Diese Analyse ist keine Freigabe eines gefilterten Teilimports.
- Die CF-CSV-Dateien scheitern an denselben Pflichtfeldproblemen: Artikelzeile 231, Attributzeile 6030, Optionszeile 6234. Zeilennummern des CSV-Parsers zählen logische Sätze einschließlich Kopfzeile, keine physischen HTML-Textzeilen.

Nicht mitgelieferte Bestandsartikel, Hersteller, Einheiten, Kategorien, Shops und Medien sind fehlende Testreferenzen und kein Beweis für einen Parserfehler. Sie wurden ausschließlich in der isolierten Datenbank angelegt. Die tatsächliche Verfügbarkeit und Zuordnung beim Betreiber ist weiterhin offen. Das Archiv enthält keine Originalbild- oder Downloaddateien. Daikins technisches Feld `downloads` ist kein Ersatz für den bestehenden Downloadvertrag `mediaNurl`; dafür wurde keine neue Semantik erfunden.

## Formeln, Caches, Preise und Nummern

In den untersuchten Originalformeln sind gespeicherte Ergebnisse vorhanden; sie sind teilweise veraltet. Beispielsweise enthalten Daikin-Textreferenzen zwischengespeicherte Nullwerte. Die tatsächliche Neuberechnung ändert 696 solcher ausgewählten Ergebnisse: sechs Artikelfelder je 109 Artikel sowie 42 Attributbeschreibungen. Das rechtfertigt keine Übernahme alter Caches als fachliche Wahrheit. Die beiden Hauptpreisfelder stimmen nach Neuberechnung trotzdem für alle 109 Artikel mit CSV überein.

Die benötigten CF-Formeln einschließlich `TEXT`, `ROUND`, `ROUNDUP`, `IF` und internen Zellreferenzen werden unterstützt. Ein zunächst naiver Funktionsscan erkannte Textfragmente innerhalb von Zeichenketten als Funktionsnamen; nach Ausschluss der Zeichenketten besteht hier keine zusätzliche nicht unterstützte `DB`-Funktion. Benötigte Originalwerte enthalten keine Excel-Fehlerwerte. Unbenutzte `sql`-Blätter enthalten hingegen `ISBLANK` und zahlreiche Fehlerzellen; CF hat außerdem Fehlerwerte im unbenutzten `Sheet5`. Diese werden nicht zur Preisquelle gemacht.

Es wurden keine benötigten externen Arbeitsmappenverknüpfungen gefunden. Die unveränderte Funktionsfreigabeliste bleibt verbindlich; nicht unterstützte benötigte Formeln und externe Referenzen werden durch synthetische Negativfälle geprüft. Fehlende Caches, veraltete Caches, fehlerhafte XLS-Formeldekodierung, führende Nullen, Zahlenformate und Neuberechnung sind ebenfalls regressionsgesichert.

Excel-Werte werden weiterhin mit bis zu 15 signifikanten Stellen normalisiert; die bestehende fachliche Vier-Nachkommastellen-Grenze wird nicht durch implizites Runden umgangen. Hersteller-Rabatt-/Hilfsspalten und DEWAWI-Preisregeln wurden nicht umgedeutet. Welche Datei und welche Kalkulationswerte fachlich maßgeblich sind, muss der Datenverantwortliche entscheiden.

## Originalimporte mit MariaDB

Pro Hersteller wurden getrennte synthetische Referenzbestände vorbereitet, darunter 13 / 247 / 1.030 / 1 Bestandseltern für Bergcold / Berling / CF / Daikin. Shop-Kategorien erhielten reguläre Test-Slugs; vorhandene Medienpfade wurden mit synthetischen Testinhalten belegt. Daraus folgt keine fachliche Bestätigung realer Bestandsartikel oder Assets.

| Original | Vorschau / Erstimport | Wiederholung |
| --- | --- | --- |
| Bergcold | Abbruch `items: CSV row 30: invalid image path`; null Schreibabfragen, Datenbanksnapshot unverändert. | Kein zulässiger Gesamtimport; nicht als bestanden ausgewiesen. |
| Berling | Abbruch `items: CSV row 184: duplicate item SKU`; null Schreibabfragen, Snapshot unverändert. | Kein zulässiger Gesamtimport; nicht als bestanden ausgewiesen. |
| CF | Abbruch `items!231: sku / ITEMS_EXCEL_REQUIRED`; null Schreibabfragen, Snapshot unverändert. | Kein zulässiger Gesamtimport; nicht als bestanden ausgewiesen. |
| Daikin | Vorschau 109 neue Artikel, 1.854 Attribute, null Optionen, 110 Attributeltern, 109 Bildlisten. Null Schreibabfragen. Bestätigung erfolgreich. | 109 Aktualisierungen, fachliche Werte und aktive Mengen unverändert. Keine zusätzlichen aktiven Gruppen, Shop-Slugs oder Medien. |

Daikin-Endbestand einschließlich synthetischem Bestandselternartikel: 110 Artikel, 1.854 Attribute und 1.854 Attributgruppen, null Optionen/-gruppen, 218 Medienzuordnungen, 96 Slugs einschließlich 23 Kategorien. Die Gruppenmenge folgt der Quelle: die 17 Gruppennamen je Artikel bilden hier jeweils einzelne Attributgruppen; es handelt sich nicht um zusätzliche Gruppen durch Wiederholung. Attribut- und Medienzeilen werden nach dem bestehenden Listenvertrag historisiert/erneuert; deren technische IDs werden nicht als stabil behauptet.

Zusätzlicher Abgleich der tatsächlich gespeicherten Daikin-Werte: 1.744 Feld-/Referenzprüfungen, darunter 654 platzhalterhaltige Textfelder; Artikelnummern, Herstellerartikelnummern, Texte, `price` und `specialprice` stimmen mit der berechneten Quelle überein. Alle 1.854 Attribute stimmen in Elternartikel, Titel und Beschreibung; `parentid` und `itemid` sind konsistent, Gruppen gesetzt. Shop-Zuordnungen folgen der vorhandenen Normalisierung: Bei `shopid=0` wird die Shopkategorie geleert, auch wenn ein Quellpfad befüllt ist. Das betrifft hier zwölf Artikel und ist keine neue Importregel.

Daikin hat keine Originaloptionen. Die Erhaltung von Options-IDs wird deshalb ausdrücklich separat mit den 20 echten Bergcold-Optionsdatensätzen und synthetischen Bestandseltern im gemeinsamen Optionsmodell geprüft: 20 angelegt, 20 wiedererkannt, IDs und Gruppen gleich. Eine Originalkopie mit einer entfernten Option verkleinert den aktiven Bestand auf 19; der entfernte Datensatz bleibt historisiert erhalten. Das ist ein Komponentenbeleg, kein erfolgreicher Bergcold-Gesamtimport.

### Gezielt veränderte Originalkopien

Ausschließlich temporäre XLS-Kopien; Originale unverändert. Erfolgreich geprüft:

- Ein Daikin-Artikelpreis geändert: ausschließlich der beabsichtigte fachliche Wert verändert.
- Ein neues Daikin-Attribut: 1.854 → 1.855; Artikel, Medien und Shop-Slugs gleich.
- Bergcold-Option entfernt und bestehende Optionsgruppe verkleinert: 20 → 19; stabile verbleibende IDs, entfernte Zeile historisiert, keine zusätzliche Gruppe.
- Daikin-Bildliste zunächst zehn, anschließend acht: erwartete Bildzuordnungen; Artikel und Attribute gleich.
- Bildüberschriften vollständig weggelassen: vorhandene acht Bildzuordnungen bleiben bestehen.
- Download über `media1url` geändert, Bildüberschriften weggelassen: Downloadzuordnung geändert, sämtliche Bildzuordnungen gleich.
- Daikin-Kopie mit synthetischer Option und Fehlertrigger beim Optionen-INSERT: 4.562 versuchte Schreibabfragen einschließlich zuvor verarbeiteter Artikel und Attribute; vollständiger Snapshot aller beteiligten Testtabellen vor/nach Fehler identisch, Transaktion geschlossen. Nach Entfernen des Testtriggers ist derselbe Import erfolgreich wiederholbar.
- Synthetische historische Belegposition mit Verweis auf einen importierten Artikel und fremder Kontrollmandant bleiben nach den Änderungen unverändert.

Medienoperationen ändern Zuordnungen in derselben Datenbanktransaktion. Der Importpfad führt keine externen Uploads, E-Mails oder Integrationsaufrufe aus und löscht keine physischen Mediendateien. Die allgemeinen Regressionen belegen auch den Erhalt physischer Dateien bei Listenverkleinerung. Synthetische Dateien werden nur von der Testvorbereitung angelegt, nicht als angeblich getestete Herstellerassets ausgegeben.

## Upload, Vorschau, Bestätigung und Schutzmechanismen

Zusätzlich zur Modellebene wurde ein separater lokaler Apache mit installiertem PHP-Modul, echten Multipart-Anfragen und den vorhandenen Import-Controllern, Formularen und Views gestartet. Der temporäre Fixture-Zugang ersetzt den normalen Login; ACL und Mandantenrechte wurden separat mit den bestehenden Berechtigungstests geprüft. Laufender Webserver und dessen Konfiguration wurden nicht verändert.

Zwei getrennte Profile: unveränderte lokale Apache-PHP-INI sowie ausschließlich temporär `upload_max_filesize=12M`, `post_max_size=16M`, `memory_limit=512M`, `max_execution_time=90`. Das zweite Profil dient dem Funktionstest und ist keine ausgerollte Kapazitätszusage.

Alle vier Originaldateien wurden in beiden Profilen hochgeladen. Jede Vorschau beziehungsweise Ablehnung hatte null Schreibabfragen. Im lokalen Profil blockiert PHP Bergcold und CF bereits wegen der Uploadgröße. Im Kapazitätsprofil erreicht CF den Pflichtfeldfehler. Für die Apache-Tests wurde bewusst nur ein frischer Daikin-Referenzbestand angelegt: Bergcold und Berling scheitern dort bereits an unbekannten Bestandseltern. Diese Apache-Fehler ersetzen nicht die oben dokumentierte Prüfung mit vollständigen herstellerspezifischen Testreferenzen.

Daikin: vollständige Vorschau und erfolgreiche Bestätigung im lokalen Profil; erneute Vorschau/Bestätigung als Aktualisierung im Kapazitätsprofil. Artikel-/Attribut-/Medienzahlen sowie die alten zu ersetzenden Mengen stimmen. Ungültiges CSRF und Wiederholung einer verbrauchten Bestätigung wurden jeweils ohne Schreibabfragen abgewiesen.

Die aktuell erneut ausgeführten synthetischen Regressionen prüfen zusätzlich: manipulierte Dateibindung, veränderten Dateihash/Importumfang, zwischenzeitliche Artikel- und Mediendateiänderungen, nichttransaktionale Tabellen, bereichsfremde Eltern, Mandantenwechsel, Ablauf/Sitzungsbindung, manuelle Tabellenzuordnung, geplante Ersetzungen, Abbruch, CSRF, Replay und responsive DE-/EN-Oberfläche. Ein real pausierter CSV-Schreiber und zweiter Excel-Prozess serialisieren am gemeinsamen Importlock; auch bei READ COMMITTED bleibt die Schutztransaktion wirksam. Diese Fälle sind synthetische Sicherheitsbelege, keine erfolgreichen CF-/Berling-/Bergcold-Gesamtimporte.

## Gemessene Performance

Einzelmessungen auf diesem lokalen System, ohne SLA oder künstlichen Bestanden-Grenzwert. „Lesen“ umfasst sicheren Adapter, Neuberechnung und Zeilenprüfung im frischen PHP-Prozess mit 512 MiB. DB-Zeiten verwenden bereits eingelesene Daten; Webzeiten enthalten das erneute Einlesen pro Request. Peaks sind pro Prozess/Request und dürfen nicht addiert werden. Nebenläufige lokale Arbeit und Cachezustand beeinflussen die Messungen.

| Original | Lesen, Sekunden | Peak MiB | DB-Vorschau, Sekunden; Lese-/Schreibabfragen | Bestätigung |
| --- | ---: | ---: | --- | --- |
| Bergcold | 1,229 | 42,2 | 0,047; 55 / 0, dann Quellfehler | Nicht durchgeführt |
| Berling | 0,532 | 18,0 | 0,154; 281 / 0, dann Quellfehler | Nicht durchgeführt |
| CF | 9,680 bis Pflichtfeldfehler | 158,0 | 0,0002; 0 / 0 | Nicht durchgeführt |
| Daikin | 1,432 | 22,0 | Erst 0,460; 498 / 0; wiederholt 1,002; 1.043 / 0 | Erst 2,564; 1.611 / 4.560; wiederholt 3,355; 1.981 / 4.560 |

Die DB-Messung lief nach den anderen Herstellern im selben Testprozess: Daikin-Peak 44,0 MiB beim Erstimport, 50,0 MiB nach Wiederholung. Reine Lese- plus DB-Phasen ergeben rechnerisch 4,456 Sekunden beim Erstimport beziehungsweise 5,789 Sekunden bei Wiederholung; diese Summen sind kein realer Webdurchlauf und enthalten kein zweites Lesen zur Bestätigung.

Tatsächliche Apache-Requests Daikin, ohne menschliche Prüfzeit:

| Profil / Vorgang | Requestzeit s | Peak MiB | Lese-/Schreibabfragen |
| --- | ---: | ---: | --- |
| Lokale INI, Upload mit Erstvorschau | 1,154 | 24,0 | 498 / 0 |
| Lokale INI, Bestätigung | 2,967 | 24,0 | 1.611 / 4.560 |
| Temporäres Kapazitätsprofil, Wiederholungsvorschau | 1,192 | 33,9 | 1.043 / 0 |
| Temporäres Kapazitätsprofil, Wiederholungsbestätigung | 3,596 | 32,0 | 1.981 / 4.560 |

Gemessener vollständiger erster Webdurchlauf 4,121 Sekunden, Wiederholung 4,788 Sekunden. Im Kapazitätsprofil benötigt CF 4,787 Sekunden und 157,9 MiB bis zur sicheren Pflichtfeldablehnung. Die Abweichung zur frischen CLI-Messung wird nicht als Optimierung behauptet. Unter 128 MiB endet der separate CF-Leseversuch schon nach 2,835 Sekunden bei 96,3 MiB mit `ITEMS_EXCEL_LIMIT` wegen der 32-MiB-Sicherheitsreserve.

Vergleich: Der unverändert ausgeführte synthetische Lasttest mit 12.000 gültigen Optionen besteht. Im letzten Kontrolllauf: XLS-Lesen 6,557 Sekunden / 143,0 MiB; Vorschau plus Bestätigung initial 2,640 Sekunden, wiederholt 3,453 Sekunden. XLSX-Lesen 7,892 Sekunden / 187,1 MiB; Vorschau plus Bestätigung initial 4,525 Sekunden, wiederholt 4,843 Sekunden. 81–82 Lese- und 12.017 Schreibabfragen je Excel-DB-Durchlauf. Ein früherer erfolgreicher Kontrolllauf lag bei 4,201 Sekunden XLS-Lesen und 5,732 Sekunden XLSX-Lesen; die lokalen Zeiten schwanken. Die Tests laufen in einem gemeinsamen Prozess, daher ist dessen kumulativer Peak kein isolierter XLSX-Bedarf. Kein erfolgreicher Import von 11.816 originalen CF-Optionszeilen wird aus diesem Lasttest abgeleitet.

## Servervoraussetzungen und verbleibende Betreiberprüfung

Lokal geprüft: PHP 8.3.6 CLI und `apache2handler`, Apache 2.4.58 mit mod_php; PhpSpreadsheet 5.12.0 vorhanden. `composer validate --strict` und `composer check-platform-reqs` erfolgreich, einschließlich 64-Bit-PHP und aller 14 geforderten Erweiterungen. Es wurde keine neue Composer-Installation oder Aktualisierung ausgeführt. Mindestvoraussetzung des Adapters bleibt PHP 8.2.

| Einstellung / Ressource | Lokal ermittelter Stand | Bedeutung |
| --- | --- | --- |
| Apache-PHP-INI | `/etc/php/8.3/apache2/php.ini` einschließlich tatsächlicher `conf.d` | Im privaten Apache mit diesem SAPI geprüft; CLI-Werte wurden nicht als Webnachweis verwendet. |
| Upload / POST | 2M / 8M | Bergcold 3.868.160 Bytes und CF 4.046.848 Bytes werden beim echten Upload abgewiesen; 3-MiB-Kontrollupload liefert ebenfalls `UPLOAD_ERR_INI_SIZE`. |
| Webspeicher | 128M | CF erreicht bereits beim Lesen die Reservegrenze; für alle Originale unzureichend. Temporäre 512M sind nur getestetes Einzelprozessprofil. |
| Webzeitlimits | `max_execution_time=30`, `max_input_time=60` | Daikin-Einzelrequests liegen darunter; kein Nachweis für bereinigtes CF oder gleichzeitige Last. Adapter hat zusätzlich eigenes 45-Sekunden-Lesebudget. |
| Apache | Timeout 300, KeepAliveTimeout 5, prefork MaxRequestWorkers 150 | Gesamter RAM-Bedarf bei mehreren Importen ist offen; 150 Prozesse mit großem PHP-Limit sind keine tragfähige Importkapazitätsplanung. |
| RequestReadTimeout | Header 20–40 s, Body 10 s, jeweils minrate 500 | Auf dem Zielserver einschließlich eventueller Proxies zu prüfen. |
| CLI | `memory_limit=-1`, Zeitlimit 0 | Nicht mit den Weblimits gleichzusetzen; Testprozesse hatten explizit 512M. |
| Temporärdateien | PHP verwendet `/tmp`; Modus 1777, etwa 159 GiB frei | Privates Anlegen/Schreiben/Lesen/Löschen mit 0600 erfolgreich. Rechte des späteren produktiven Webbenutzers nicht durch diesen Test bewiesen. |
| Protokollierung | `log_errors=On`, `display_errors=Off`, Standard-Apache-Errorlog | Marker im privaten Apache-Fehlerlog nachgewiesen. Produktionsziel, Aufbewahrung und Zugriffsschutz offen. |
| FPM / Nginx | Lokal keine entsprechenden Programme/Konfigurationen gefunden | Eine externe Zielumgebung oder vorgeschaltete Infrastruktur ist dadurch nicht ausgeschlossen. |

Der isolierte Apache lief als Entwicklungsbenutzer (UID 1000); der installierte reguläre Apache ist für `www-data` konfiguriert. Produktive Temp-, Session- und Logrechte wurden nicht unter dessen Identität verändert oder behauptet. Keine gesonderten vollständigen Deploymentinformationen für einen entfernten Zielserver verfügbar.

Sperren und Vorschauzustand: Der gemeinsame CSV-/Excel-Lock serialisiert Importe eines Mandanten; breite Zustandsabfragen und Zeilensperren können normale Bearbeitungen zeitweilig blockieren. Relevante Änderungen zwischen Vorschau und Bestätigung erfordern eine neue Vorschau. Es gibt keinen hier eingeführten globalen Worker-/Mandanten-Kapazitätsbegrenzer. Speicher für parallele Mandanten, Session-Speicherung der Uploadbytes, Datenbankgröße und Wartezeiten sind auf dem Zielsystem zu dimensionieren.

Vor einer Betriebsfreigabe muss der Betreiber die effektiven Werte **lesend** prüfen. Beispiele im tatsächlichen Deploymentverzeichnis; PHP-/Webservernamen und Benutzer müssen zum Ziel passen:

```sh
php -v
php --ini
php -m
composer validate --strict
composer check-platform-reqs
apache2ctl -t
apache2ctl -M
apache2ctl -S
apache2ctl -t -D DUMP_RUN_CFG
rg -n '^(export APACHE_RUN_USER|export APACHE_RUN_GROUP)' /etc/apache2/envvars
rg -n '^[[:space:]]*(Timeout|KeepAliveTimeout|MaxRequestWorkers|MaxConnectionsPerChild|RequestReadTimeout|LimitRequestBody|ProxyTimeout)' /etc/apache2
rg -n '^[[:space:]]*(upload_max_filesize|post_max_size|memory_limit|max_execution_time|max_input_time|upload_tmp_dir|sys_temp_dir|session.save_path|log_errors|display_errors|error_log|open_basedir)' /etc/php
sudo -u www-data test -w /tmp
df -h /tmp /var/www/dewawi
df -i /tmp /var/www/dewawi
```

Die statischen Suchergebnisse beweisen keine effektiven Webwerte. Über einen bereits zugriffsgeschützten lokalen Diagnoseweg im tatsächlichen Web-SAPI gezielt `PHP_VERSION`, `PHP_SAPI`, `php_ini_loaded_file()`, `php_ini_scanned_files()`, die oben aufgeführten INI-Werte, `extension_loaded()` und `sys_get_temp_dir()` abfragen. Kein öffentliches `phpinfo()` bereitstellen. Schreibrechte für das dabei tatsächlich ermittelte Upload-/Temp-, Session- und Logverzeichnis zusätzlich mit `sudo -u <Webbenutzer> test -w <Verzeichnis>` prüfen; Dateipfade nicht ungeprüft vom CLI übernehmen.

Bei FPM zusätzlich passenden `php-fpm… -tt`-Konfigurationstest und die relevanten Poolwerte `pm.max_children`, `request_terminate_timeout`, `php_admin_value[memory_limit]` sowie Log-/Sessionrechte prüfen. Bei Nginx/Proxy relevante effektive Direktiven aus `nginx -T` beziehungsweise der vorhandenen Proxykonfiguration prüfen, insbesondere `client_max_body_size`, `client_body_timeout`, `fastcgi_read_timeout`, `proxy_read_timeout`. Vollständige Konfigurationen können Zugangsdaten enthalten und gehören nicht in diesen Bericht.

Danach mit separat freigegebenen, bereinigten Quellen und realen Referenzen auf einer dafür autorisierten Testinstallation einen Multipart-Durchlauf sowie die geplante Parallelität unter Beobachtung von RAM, Logs, DB-Wartezeiten und freiem Speicher wiederholen. Keine Serverwerte wurden im Rahmen dieses Auftrags produktiv geändert.

## Tatsächlich ausgeführte Regressionen

Alle folgenden aktuellen Läufe erfolgreich; keine nicht ausgeführte Prüfung wird mitgezählt:

| Suite | Ergebnis |
| --- | --- |
| `php tests/items/product-excel-parser.php` | 76 Parser-/Formel-/Format-/Sicherheitsprüfungen |
| `php tests/items/product-excel-session.php` | 14 Sitzungs-/Kontext-/Cleanupprüfungen |
| `python3 tests/items/attribute-import-db.py product-excel-db.php` | 105 Attribut-, 99 Produkt-, 41 Excel-DB-, 30 CSV-Upload-, 19 Excel-HTTP- und 48 Chromium-Prüfungen |
| `shop-assignment.php`, `item-reference-validation.php`, `itemlist-regression.php` | 26 / 15 / 24 |
| `tests/security/permissions.php` | 453 |
| `inquiry-selection.php`, `shop-inquiry-calculation.php` | 53 kumulativ / 16 |
| `tests/documents/calculation.php`, `position-read.php` | 742 / 244 einschließlich PDF-Nutzdaten und Schutz abgeschlossener Belege |
| `tests/security/shop-inquiry-quote.py` | 770 Quote-/Transaktions-/PDF-Prüfungen, 57 Katalog- und 95 Variantenprüfungen; HTTP und Chromium bei 390/1280 px |
| `tests/site/search.php`, `slugs.php` | 168 / 71 |
| `tests/site/image-layout-http.py` | 132 Chromium-Medien-/Layoutprüfungen |
| `tests/translations/runtime.php` | 157 |
| `tests/security/configuration-http.py` | 9.396 Apache-Fälle; 4.388 inventarisierte PHP-/Include-Dateien; Manager-CSRF und Upload-ARIA im Browser |
| Geänderte PHP-Dateien / Python-Test / Diff | PHP-Lint erfolgreich, Python-Syntax erfolgreich, `git diff --check` erfolgreich |
| Composer | Validierung und Plattformanforderungen erfolgreich |

Die früheren 179 Excel-Prüfungen haben damit 198 aktuelle Nachfolger: 76 Parser + 14 Session + 41 DB + 19 HTTP + 48 Browser. Attribut-/Produkt-/CSV-Uploadzahlen bleiben zusätzlich ausgewiesen. Die Originaldatenprüfungen und der private Apache-Kapazitätsversuch sind separate Nachweise, keine Erhöhung dieser synthetischen Testzahlen. Private Analyse-/Testläufe enthalten Herstellerwerte und bleiben außerhalb des Repository; der Bericht enthält nur Prüfsummen, Strukturen, Zellen, Mengen und aggregierte Befunde.

## Fachliche Restentscheidungen und Freigabe

**Automatisiert nachgewiesen:** sicherer Adapter mit den drei genannten Korrekturen; Daikin-Erst-/Wiederholungsimport unter synthetischen Referenzbedingungen; benannte Originalkopien; vollständiger Rollback; Preis-/Text-/Attributabgleich; gemeinsame Sperren, Vorschauintegrität, Mandanten- und Berechtigungsschutz in den aufgeführten Regressionen.

**Noch fachlich abzunehmen:** maßgeblicher XLS-/CSV-Datenstand, tatsächlich gewollte Artikel-/Attribut-/Optionsmengen, technische Kalkulationsabweichungen, Preispräzision und erlaubte Rundung, Bereinigung der Bergcold-Medienpfade, Auflösung der Berling-Duplikate sowie CF-Pflichtfelder und Optionsidentitäten. Ein leerer Daikin-Optionsbestand und das nicht als Downloadreferenz behandelte `downloads`-Feld müssen ausdrücklich zur gewünschten Nutzung passen. Die Quelle wurde dafür nicht stillschweigend geändert.

**Noch operativ zu erfüllen:** tatsächliche Zielserverwerte, geeignete Upload-/Speicher-/Zeitlimits, Rechte unter dem Webbenutzer, geschützte Sessions/Logs, reale Referenzen und Assets sowie Kapazität bei gleichzeitigen Bearbeitungen. Das temporäre Kapazitätsprofil ist keine Produktionskonfiguration.

Deshalb **No-Go für die allgemeine Betriebsfreigabe mit diesen Originalen**. Daikin hat einen bedingten technischen Erfolgsnachweis; eine fachliche oder produktive Gesamtfreigabe folgt daraus nicht. Für die anderen drei Hersteller sind erfolgreiche Gesamtimporte und Wiederholungen offen, weil die Originale korrekt abgelehnt werden. Nach verbindlicher Quellbereinigung und Betreiberprüfung ist eine gesonderte Abnahme der dann neuen Datei-Prüfsummen erforderlich. Keine SQL-Migration, kein manueller Datenbankeingriff und keine Versionsänderung aus diesem Auftrag erforderlich. Kein Push, Merge, Tag oder Deployment durchgeführt.
