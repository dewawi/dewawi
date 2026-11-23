# Herstellerimport – Bereinigung und Freigabeentscheidungen

Stand: 2026-11-23. Grundlage sind der saubere lokale Stand bei `4ce5efb1`, `AGENTS.md`, die drei vorhandenen Importberichte und die tatsächlichen CSV-/Excel-/Model-/Schema-/Berechnungswege. Die Korrekturen aus `0ae48388` wurden geprüft und erhalten. Importarchitektur, Ersetzungssemantik, Identitäten und Preisregeln bleiben unverändert. Keine Versionsänderung, SQL-Migration, Produktivdaten- oder Konfigurationsänderung.

**Ergebnis:** Die technischen Diagnosemängel sind behoben. Bergcold, Berling und CF bleiben wegen nicht automatisch entscheidbarer Quellfehler gesperrt. Daikin besteht erneut die technische Abnahme mit synthetischen Referenzen; reale Referenzen, der gewünschte Datenstand und die tatsächliche Zielumgebung sind weiter zu bestätigen. Insgesamt besteht weiterhin ein **No-Go für den allgemeinen Produktivimport der gelieferten Originale**.

## Originale, Nachweise und private Korrekturliste

Das vorhandene Archiv wurde erneut geprüft und neu ausschließlich in ein privates temporäres Verzeichnis extrahiert. SHA-256 des Archivs:

`aeb91bea72dc478a9a6d003ff47d7835ab3ef4e8a8ab77394b3fd064495f4e0c`

CRC und alle 13 README-Prüfsummen stimmen. Die vollständigen Dateiprüfsummen im [Abnahmebericht](product-import-acceptance.md#originaldateien-und-integritätsnachweis) gelten unverändert. Nach sämtlichen Tests wurden Archiv und alle 13 extrahierten Originale erneut gehasht: unverändert.

| Original | Erneut geprüfte Importmengen Artikel / Attribute / Optionen | SHA-256 |
| --- | --- | --- |
| bergcold.xls | 41 / 757 / 20 | `0e73fe12629f22ed166df345070b9cd2276ae894d36503962cf9ab4014b332fd` |
| berling.xls | 212 / 1.671 / 1 | `f536e6368008628366821891c4f2284f20cc41bd79e9917d1489c15a6d79e5c9` |
| cf(1).xls | 296 / 8.854 / 11.806, ungültige Zeilen enthalten | `ee1f1007d65e102511896f11be5a522a02b3ac8053401dc48b68157d89e29c8d` |
| daikin.xls | 109 / 1.854 / 0 | `4db7f917681650c538f35af02e4be7d45252f028f62cc987c66cd642a2f38c51` |

Alle neun CSV-Dateien wurden erneut mit dem vorhandenen Parser gelesen: `bergcold-{items,attributes,options}.csv`, `cf-{items,attributes,options}(1).csv`, `daikin-{items,attributes,options}.csv`. Die neuen normalisierten Excel-Ergebnisse stimmen mit den bei der vorherigen Abnahme geprüften Quellen überein. Für Berling liegt weiterhin kein CSV vor.

Private Unterlagen: `/tmp/dewawi-import-remediation-y9m2i4jy/`, Verzeichnis 0700, Dateien 0600. Insbesondere:

- `correction-list.csv` und `correction-list.json`: zellenbezogene Befunde mit genau einer der fünf Kategorien, Hersteller, Datei, Blatt, ursprünglicher Zeile/Spalte, Feld, Ursache, Auswirkung und nächstem Schritt. Für dateiweite Betriebs-/Diagnosebefunde ist die Zellposition nicht anwendbar.
- `duplicate-records.json`: tatsächliche SKUs, Zeilen und Unterschiede; `price-details.json`: betroffene Preise/Formeln; `reference-requirements.json`: konkrete Referenzbezeichnungen. Diese Herstellerwerte gehören ausschließlich in die privaten Unterlagen.
- `candidates/manifest.json`: nachvollziehbare Testtransformation mit Eingabe-/Ausgabeprüfsumme und zeilenweiser Änderungsliste; `REVIEW-INSTRUCTIONS.txt`: Korrekturplan und Reproduktionshinweise.
- Rohanalysen, Datenbank-/Apache-Ergebnisse und Kontrollsnapshots bleiben dort beziehungsweise im vorherigen privaten Prüfverzeichnis. Die Testdatenbanken wurden mit separatem Datadir/Socket und `--skip-networking` erzeugt und wieder entfernt. Keine produktiven Zugangsdaten wurden verwendet.

Die Unterlagen sind temporär und müssen bei Bedarf privat gesichert werden. Keine Originale, korrigierten Arbeitsmappen, Herstellerdatensätze oder Datenbankdumps sind Bestandteil dieses Commits. Der folgende Bericht enthält ausschließlich Mengen, Feldnamen, Koordinaten und aggregierte Ergebnisse.

## Aufgearbeitete Herstellerbefunde

### Bergcold

| Kategorie | Fundstelle und Umfang | Ursache / Wirkung | Konkreter nächster Schritt |
| --- | --- | --- | --- |
| Quellfehler | `items!AT30:AV46`: 51 Zellen in 17 Artikelzeilen, `image15url` bis `image17url` | Alle enthalten HTML-Text mit Steuerzeichen statt Bilddateinamen. 34 Zellen in AU/AV überschreiten zusätzlich die URL-Feldlänge. Derselbe Inhalt steht an allen 51 Stellen im CSV. Keine Fehlinterpretation durch den Adapter. | Datenverantwortlicher muss bestimmen, in welches Textfeld diese Inhalte gehören und welche tatsächlichen Medienreferenzen gewünscht sind. Kein HTML entfernen und keinen Dateinamen ableiten. |
| Quellfehler | `items!G49,G51,G54,G55,G57:G62`, Feld `price`, zehn Artikel | Berechnete Werte überschreiten vier Nachkommastellen. Neun zugrunde liegende H-Zellen enthalten bereits höher präzise Zahlen; auch bei exakter Dezimalmultiplikation der gespeicherten 15-signifikanten Eingaben benötigen alle zehn Produkte mehr als vier Nachkommastellen. Kein bloßer nachgewiesener Adapter-Gleitkommafehler. | Bestätigte Endpreise oder eine ausdrücklich genehmigte Regel für dieses Feld liefern; keine automatische Rundung. |
| Fehlende Referenz | 58 weitere Bildverweise und 13 benötigte Bestandseltern | Keine echten Bilddateien oder Mandantenbestände mitgeliefert. Testdateien beweisen nur die technische Zuordnung. | Originaldateien und reale Eltern-/Hersteller-/Einheiten-/Kategorie-/Shopzuordnungen prüfen. |
| Fachliche Entscheidung | XLS/CSV-Bestand und Preise | CSV enthält 119 / 3.415 / 2.160 Datensätze gegenüber 41 / 757 / 20 im XLS. Zehn gemeinsame Artikelpreise, elf Attributbeschreibungen und alle 20 gemeinsamen Optionspreise unterscheiden sich. | Maßgebliche Quelle und vollständige Ersatzlisten bestätigen. |

Der erste echte Gesamtimportfehler lautet jetzt `items: CSV row 30: invalid image path (image15url)`. Es gab null Schreibabfragen; der komplette Datenbanksnapshot blieb gleich. Die Untersuchung endet ausdrücklich nicht bei dieser ersten Zelle. Eine sichere vollständige Bergcold-Bereinigung ist ohne Medien- und Preisentscheidung nicht möglich.

### Berling

Vier SKU-Dublettenpaare in `items`: **162/184, 164/185, 165/186, 167/187**, jeweils Spalte A (`sku`). Alle acht SKU-Zellen sind tatsächliche Quellliterale; Blatt-/Spaltenzuordnung und Formelberechnung erzeugen diese Dubletten nicht.

Alle vier Paare unterscheiden sich in **B `manufacturersku`, E `title`, H `price`, I `cost`**. Es gibt keine vollständig identischen Artikelduplikate, die hier automatisch entfernt werden könnten. Die unterschiedlichen Herstellerartikelnummern unterscheiden diese Paare technisch, begründen aber keine neue fachliche Artikelidentität: Im Gesamtblatt sind nur 51 von 212 Herstellerartikelnummern befüllt. Auch die Daten beweisen nicht, welche Zeilen als Varianten oder eigenständige Artikel zu führen sind.

- **Quellfehler:** widersprüchliche Artikel mit derselben vorhandenen SKU; erster Abbruch bei Zeile 184, null Schreibabfragen, unveränderter Datenbanksnapshot.
- **Fachliche Entscheidung:** getrennte, vom Hersteller bestätigte SKUs oder ausdrücklich festgelegter maßgeblicher Datensatz. Bei neuen SKUs müssen Attribute und Optionen konsistent zugeordnet werden. Keine Zusammenführung und keine neue Identitätsregel.
- **Fehlende Referenz:** 247 im Attribut-/Optionsbestand benötigte Eltern sind nicht im Artikelblatt enthalten. Ihre realen Mandantenidentitäten sind nicht belegt.

Mangels CSV wird keine nicht vorhandene Gegenprobe behauptet. Eine fachliche Einordnung als Variante wurde nicht erfunden.

### CF

| Kategorie | Blatt / Feld / Umfang | Ursache und notwendige Behandlung |
| --- | --- | --- |
| Quellfehler | `items!A231,A232,A233,A237`, `sku` | Vier nichtleere Artikelzeilen ohne Artikelnummer. Originalidentität anfordern; weder Nachbarwert noch Herstellerartikelnummer automatisch übernehmen. |
| Quellfehler | `attributes`, B `title`: 365; A `sku`: 190; insgesamt 554 Zeilen mit mindestens einem fehlenden Pflichtfeld | Vollständige Positionen stehen privat. Erste fehlende Titel bei Zeile 6030, erste fehlende SKU bei 7272. Leere Hilfszeilen erklären diese befüllten Datensätze nicht. |
| Quellfehler | `options`, A `parentsku`: 250; D `title`: 16 | 234 Zeilen haben einen Titel, aber keinen Elternartikel. Eine Fortschreibung des vorherigen Parents wäre eine nicht belegte Fachentscheidung. |
| Quellfehler | 117 mehrfach verwendete Optionsidentitäten, 126 zusätzliche Zeilen | **13 Gruppen vollständig identisch, 22 Zusatzzeilen; 104 Gruppen widersprüchlich, 104 Zusatzzeilen.** Konflikte betreffen jeweils D `title` und H `price`; Schlüssel bleibt Elternartikel + F `set` + B `sku`, ohne SKU stattdessen Titel. Nicht pauschal deduplizieren. |
| Quellfehler | Drei exakte Attributduplikate | Alle benannten normalisierten Felder identisch. Nur eine ausdrücklich geprüfte Testbereinigung ist vorbereitet; keine allgemeine automatische Deduplizierung im Importer. |
| Quellfehler | `items`, F `price`, G `specialprice`, H `cost`: je 229 Werte; `options`, H `price`: 2.976 Werte | Werte passen nicht verlustfrei in `DECIMAL(12,4)`. Keine Preisrundung oder Auswahl eines anderen Datenstands ohne Entscheidung. |
| Quellfehler | `items!AL13`, `media1url` | Absolute/protokollbasierte Downloadreferenz entspricht nicht dem vorhandenen relativen lokalen Medienvertrag. Originaldatei und erlaubte Zielreferenz klären; kein automatischer Download. |
| Fehlende Referenz | 1.030 nicht enthaltene Bestandseltern, 832 sonstige Medienverweise; 96 Platzhaltervorkommen ohne belegten nichtleeren Quellwert | Reale Eltern/Attribute/Assets prüfen. 28 Vorkommen betreffen Artikeltexte/-bildtitel, 68 Optionsbeschreibungen. Fehlende Werte werden nicht erfunden. |
| Fachliche Entscheidung | 126 Kombinationen aus Attributtitel und Elternartikel mit unterschiedlichen Beschreibungen; davon 22 in Optionen tatsächlich als Platzhalter verwendet | Gruppierte Attribute können fachlich legitim sein. Unqualifizierte Platzhalter wählen nach dem bestehenden Vertrag einen Wert; gewünschte Bedeutung muss geklärt werden. Keine neue Platzhaltersprache. |

Die gegenwärtige Optionsidentität erlaubt dieselbe SKU in verschiedenen Gruppen. **22** Eltern-/Options-SKU-Kombinationen kommen in mehreren Gruppen vor und wurden deshalb nicht als gruppenübergreifende Dubletten zusammengeführt. **1.924** sonst pflichtfeldgültige Optionszeilen besitzen keine eigene SKU und verwenden den bestehenden Titel-Ersatzschlüssel. Nach Auflösung der belegten eingehenden Attributplatzhalter bleiben Titel, Gruppen und Options-SKUs und damit die 117 Konfliktgruppen unverändert; die verwendeten uneindeutigen Platzhalter betreffen andere Optionsfelder. Fehlende Pflichtfelder, gruppenbezogene Identitäten und gruppenübergreifende Mehrdeutigkeit sind unterschiedliche Sachverhalte.

Alle ursprünglichen Zeilen- und Spaltenangaben sowie tatsächlichen Identitäten stehen in der privaten Liste. Die vollständige Originalmappe und die rein um identische Zeilen reduzierte Testfassung scheitern bei `items!231: sku / ITEMS_EXCEL_REQUIRED`, jeweils ohne Schreibabfrage und ohne Datenänderung. Weitere Befunde wurden unabhängig davon analysiert; ein Teilimport wird nicht als Gesamtimport ausgegeben.

### Daikin

Technisch erneut bestanden: 109 Artikel, 1.854 Attribute, leeres Optionenblatt, 218 Bildzuordnungen. 1.744 Feld-/Referenzprüfungen bestätigen gespeicherte Artikelwerte einschließlich beider Hauptpreise und Herstellerartikelnummern; darunter 654 platzhalterhaltige Felder. Alle 1.854 Attribute stimmen in Elternartikel, Titel und Beschreibung, einschließlich konsistenter Positionseltern und gesetzter Gruppen.

**Fehlende Referenz:** Für eine reale Abnahme sind der konkrete Hersteller, die Einheit, EUR/defaultmäßiger Steuersatz für Neuanlagen, die Artikel- und Shopkategoriepfade einschließlich Elternkategorien und Slugs, der Shop sowie ein bereits vorhandener Attributelternartikel im wirksamen Mandanten zu bestätigen. Die Quelle enthält acht unterschiedliche Artikelkategorie-Endpfade und sechs Shopkategorie-Endpfade; die synthetische Teststruktur umfasste 23 Kategorien einschließlich Zwischenknoten. Davon erhalten neun Shopkategorien und 87 Artikel einen aktiven Slug, insgesamt 96; dies präzisiert die Aufschlüsselung des vorigen Berichts. 87 Artikel haben eine aktive Shopzuordnung; bei zwölf weiteren befüllten Shopkategoriepfaden steht `shopid=0`, sodass die vorhandene Normalisierung die Shopkategorie leert. Diese Regel bleibt unverändert. Die 218 Bildzuordnungen sind mit synthetischen Inhalten getestet, die Originalbilder fehlen.

`supplier`, `EAN`, `downloads` und benannte Kalkulationshilfen werden nicht durch erfundene Aliase zu Lieferanten-, GTIN- oder Downloadreferenzen. Insbesondere ist `downloads` kein `mediaNurl`. Diese technische Spaltensemantik muss zum gewünschten Einsatz passen; das ist eine **fachliche Entscheidung**, kein automatisch zu behebender Referenzfehler.

**Fachliche Entscheidung zum Bestand:** 1.854 XLS- gegenüber 1.717 CSV-Attributen; 1.547 gemeinsame eindeutige Attribute stimmen, 307 nur XLS, 170 nur CSV. 67 CSV-Optionszeilen gegenüber null XLS-Optionen. Ein leeres Optionenblatt erhält bestehende Optionen und löscht sie nicht. Die echten Daikin-Originale können wegen ihres leeren Optionsblatts keine eigene Aussage über nicht vorhandene Options-IDs liefern.

## XLS-/CSV-Vergleich und Preispräzision

Alle CSVs haben weiterhin lesbare konsistente Strukturen. CF-CSV scheitert fachlich an denselben Pflichtfeldern. Die Vergleiche verwenden neu berechnete XLS-Werte und nur eindeutige gemeinsame Identitäten, ohne mehrdeutige Treffer willkürlich auszuwählen.

CF: gemeinsame eindeutige Artikel unterscheiden sich in `price` 231-mal, `specialprice` 279-mal, `cost` 288-mal; 918 Attributbeschreibungen und 3.944 Optionspreise unterscheiden sich. Es handelt sich nicht pauschal um einen Unterschied von zwei gegen vier Nachkommastellen. Kein CSV-Endpreis wurde automatisch auf das XLS übertragen.

Daikin: `price` und `specialprice` stimmen für alle 109 Artikel numerisch mit CSV überein. Auch die neu berechneten technischen `x…`-Felder und Herstellerartikelnummern stimmen. Der genauere Vergleich präzisiert den vorigen Bericht: Die Unterschiede bei `LISTENPREIS`, `%` und `AUFP. EBAY` sind nach numerischer Normalisierung Darstellungsunterschiede, keine zusätzlichen fachlichen Preisabweichungen. Dagegen unterscheiden sich `EK` in 105 und `NETTO EBAY`, `BRUTTO EBAY`, `GEBÜHREN`, `PAYPAL`, `MARGE`, `MARGE EBAY` in jeweils 109 eindeutigen Zeilen tatsächlich numerisch. Welcher Kalkulationsstand maßgeblich ist, bleibt fachlich zu bestätigen.

Die tatsächlichen in der isolierten MariaDB erstellten Tabellen wurden über `information_schema.COLUMNS` geprüft: `item`, `itematr`, `itemopt`, `quotepos`, `salesorderpos`, `invoicepos` verwenden für die betreffenden Dezimalfelder **DECIMAL(12,4)**. Damit lassen sich Beträge bis **99.999.999,9999** und vier Nachkommastellen verlustfrei darstellen; der Import lehnt höhere signifikante Nachkommastellen und Betrag ≥ 100.000.000 ab. Nachlaufende Nullen sind kein Präzisionsverlust. Das gilt insbesondere für Einkaufspreis `cost`, Verkaufspreis `price`, Sonderpreis `specialprice` und Optionspreise. Keine globale Spaltenänderung ist begründet oder umgesetzt.

Bestehende Berechnungen wurden im Code verfolgt und regressionsgeprüft:

- `Items_Service_CsvImport::discount`: ausdrücklich vorhandener `dewawidiscount` wird geprüft und der resultierende Importpreis nach dem bestehenden Vertrag auf vier Nachkommastellen formatiert. Hersteller-Hilfsspalten wie `RABATT 1` werden nicht automatisch als dieses Feld interpretiert.
- `PriceRule` berechnet die bestehenden prozentualen/festen Regeln auf den Einzelpreis. Der gemeinsame `Calculate`-Helper verwendet diese Preise für Angebote, Aufträge und Rechnungen; Positionsnetto wird auf zwei Stellen gerundet, Steuer je Steuersatzgruppe gerundet und die gerundeten Gruppen zum Belegtotal addiert. Die Einzelpreisanzeige verwendet je nach Wert zwei oder vier Stellen. Diese Beleg-/Darstellungsrundung definiert keine neue Hersteller-Importregel.
- Bereits ausgestellte Belege und gespeicherte Variantenwerte werden durch Produktimporte nicht neu berechnet. Mock-/Controller- und echte MariaDB-Regressionsfälle einschließlich Finalisierung, Mandantenschutz und Rollback bestanden.

**Konkreter Vorschlag:** Das Vierstellen-Speichermodell und bestehende Belegberechnungen erhalten. Hersteller muss je betroffenem Preisfeld verbindliche Endwerte liefern oder eine Regel für den letzten Berechnungsschritt freigeben, etwa ausdrücklich genehmigtes `ROUND(Endpreis,4)` in einer neuen Herstellerquelle. Vor Freigabe müssen Rundungsmodus, negative Werte, Zwischenrabatte und getrennte Behandlung von Einkauf/Verkauf/Sonder-/Optionspreis feststehen. Danach bereinigte Quelle mit neuem Hash erneut vergleichen und importieren. Falls fachlich mehr als vier Stellen erforderlich sind, ist eine gesonderte systemweite Anforderung einschließlich Beleg-/PDF-/Shopfolgen nötig. Bis dahin bleiben die Werte gesperrt. Aus den Dateien allein lässt sich keine zulässige Rundungsregel ableiten.

## Sicher vorbereitete Testbereinigung

Leere Hilfszeilen/-spalten werden bereits vom bestehenden Adapter korrekt behandelt; dafür wurde kein neuer Modus eingeführt. Vollständig identische CF-Datensätze lassen sich gesondert nachweisen: drei Attribut- und 22 Optionszusatzzeilen. Widersprüchliche Artikel/Optionen, fehlende Fachwerte, unbekannte Dateien und Preise bleiben unberührt.

Der erste Versuch, ausschließlich diese Zeilen in einer nativen XLS-Kopie zu leeren, bestand die verbindliche Vergleichskontrolle nicht: Der Bibliotheks-Schreibweg veränderte daneben 193 Artikeltitel und 29 Attributbeschreibungen. Diese Ausgabe wurde ausdrücklich als **verworfen** markiert und nicht importiert. DEWAWI schreibt Originaldateien beim normalen Import nicht zurück; es wurde kein sachfremder XLS-Writer-Umbau begonnen.

Die verfügbare **reine Testfassung** `cf-identical-duplicates-only.normalized.xlsx` enthält stattdessen die exakt bereits berechneten Importstrings, mit eingefrorenen Formelergebnissen, ohne Hilfsblätter und unter Erhalt der ursprünglichen Zeilennummern. Nur die 25 identischen Zusatzzeilen fehlen. Erneutes Lesen bestätigt jedes verbleibende normalisierte Feld exakt. Manifest und Erzeugungsskript liegen privat. Das ist keine neue Hersteller-Stammdatei und keine fachliche Bereinigungsfreigabe. Der echte Gesamtimport dieser Testfassung wird wegen der übrigen Quellenfehler weiterhin ohne Datenänderung abgelehnt.

## Technische Diagnosekorrekturen

Kategorie **Importerfehler** für die nachgewiesenen Diagnosemängel:

1. Nach einem Datenfehler erschien auch bei gültiger Blattzuordnung die irreführende Aufforderung, andere Blätter zuzuordnen. Die bestehende View zeigt diese Meldung jetzt nur bei tatsächlich unvollständiger/mehrdeutiger Zuordnung.
2. Medienfehler verloren die betroffene Quellspalte. Die vorhandenen Model-Exceptions nennen jetzt beispielsweise `image15url`, auch bei fehlenden Dateien, unzulässigen Pfaden oder Doppelreferenzen. Attribut-/Optionsdubletten nennen die relevanten Identitätsfelder.
3. Häufige vorhandene Modelmeldungen erscheinen in der Excel-View auf Deutsch/Englisch mit verständlichem Grund und Handlungshinweis. `CSV row` wird bei Excel als Zeile angezeigt; Blatt/Zeile/Feld bleiben erhalten. Ressourcenfehler verweisen zusätzlich auf Serverlimits. Ausgabe bleibt HTML-escaped.

Keine neue Fehlerverwaltung, Sammelvorschau oder Importbetriebsart. Die kompakte Oberfläche hält am ersten blockierenden Fehler an und erlaubt keine Bestätigung. Die vollständige Herstellerkorrekturliste dieses Auftrags liegt außerhalb des Repository. CSV- und Excel-Fachvalidierung, Transaktionen, Importsperren und Ersetzungsregeln sind gleich geblieben.

Geändert: bestehende Models `Item.php`, `Itematr.php`, `Itemopt.php`; `views/scripts/item/import-excel.phtml`; DE-/EN-Importübersetzungen; `tests/items/product-excel-http.py`. Die neuen HTTP-Fälle prüfen sieben Fehlerarten je Sprache einschließlich erhaltenem Kontext, fehlender falscher Zuordnungswarnung und gesperrter Bestätigung. Lokaler Korrekturcommit: `708874ad` – `clarify product import error diagnostics`.

## Erneute funktionale Abnahme

| Prüfung | Tatsächliches Ergebnis |
| --- | --- |
| Bergcold, Berling, CF jeweils mit getrennten passenden synthetischen Referenzen | Bekannte Quellfehler kontrolliert abgewiesen, jeweils null Schreibabfragen, vollständige Snapshots unverändert. Kein Erst-/Wiederholungs-Gesamtimport behauptet. |
| Reduzierte CF-Testfassung | Gleiche Pflichtfeldablehnung ohne Schreibabfrage oder Datenänderung. |
| Daikin Erstimport | Vorschau 109 neue Artikel, 1.854 Attribute, null Optionen; null Vorschau-Schreibabfragen; Bestätigung erfolgreich. |
| Daikin unveränderte Wiederholung | 109 Aktualisierungen; fachliche Werte, aktive Mengen, Gruppen, Shopdaten und Medien gleich. Attribut-/Medien-IDs werden entsprechend der vorhandenen Historisierung erneuert und nicht als stabil behauptet. |
| Gezielt veränderte Daikin-Kopien | Einzelpreis geändert; ein Attribut hinzugefügt; Bildliste zehn → acht; Bildspalten weggelassen; Download unabhängig von Bildern geändert. Beabsichtigte Bereiche korrekt, Vergleichsbereiche gleich. |
| 20 originale Bergcold-Optionen im isolierten gemeinsamen Optionsmodell | Erstimport/Wiederholung mit stabilen IDs/Gruppen, Entfernung einer Option → 19 aktive Optionen, alter Datensatz historisiert. Komponentenbeleg, kein erfolgreicher Bergcold-Gesamtimport. |
| Fehler im Optionen-INSERT einer Daikin-Testkopie nach vorherigen Artikel-/Attributschreibversuchen | Vollständiger Snapshot nach 4.562 versuchten Schreibabfragen identisch, Transaktion geschlossen; Wiederholung nach Entfernen des Testtriggers erfolgreich. |
| Historie / Mandant | Synthetische ausgestellte Belegposition mit Artikelbezug und fremder Kontrollmandant unverändert. |
| Oberfläche / Sicherheit | Reale Multipart-Controller/Form/View-Tests, DE/EN, CSRF, Replay, manuelle Zuordnung und Chromium bei 390/1280 px bestanden. Zwischenzeitliche Quellen-/DB-/Medienänderungen und parallele CSV-/Excel-Prozesse in den vorhandenen Regressionen sicher behandelt. |

Medienzuordnungen und lokale Shop-/Slug-/eBay-Daten bleiben innerhalb derselben Datenbanktransaktion. Der Import lädt keine externen Dateien herunter, sendet keine Nachrichten und löscht keine physischen Medien. Echte Herstellerassets wurden nicht vorgetäuscht. Keine Verbindung zu Produktivdatenbanken oder Änderung produktiver Referenzen.

## Messungen und begründetes Betriebsprofil

Einzelmessungen auf dem lokalen Testsystem, keine SLA. Frischer Adapterprozess mit 512 MiB: Bergcold 1,001 s / 42,2 MiB, Berling 0,503 s / 18,0 MiB, CF 9,639 s / 158,0 MiB bis zum Pflichtfeldfehler, Daikin 0,759 s / 22,0 MiB. Der separate CF-Versuch mit 256 MiB erreicht denselben Pflichtfeldfehler nach 14,441 s bei 158,0 MiB; kein Ressourcenabbruch. Laufzeiten schwanken unter paralleler lokaler Arbeit.

Die MariaDB-Messung mit bereits eingelesenen Daikin-Daten: Vorschau erst 0,488 s, wiederholt 0,962 s; Bestätigung erst 1,555 s, wiederholt 4,088 s. Lese-/Schreibabfragen: Vorschau 498/0 beziehungsweise 1.043/0, Bestätigung 1.611/4.560 beziehungsweise 1.981/4.560. Dessen Prozesspeak 72–76 MiB enthält vorherige Hersteller- und Kandidatendaten und ist kein isolierter Daikin-Speicherbedarf.

Über den separaten Apache mit installiertem `apache2handler` und realen INI-Dateien:

| Vorgang | Requestzeit | PHP-Peak | Lese-/Schreibabfragen |
| --- | --- | --- | --- |
| Daikin Upload/Vorschau, lokales unverändertes Profil | 1,901 s | 24,0 MiB | 498 / 0 |
| Daikin Bestätigung, lokales Profil | 3,015 s | 24,0 MiB | 1.611 / 4.560 |
| Daikin Wiederholungsvorschau, temporäres Startprofil | 1,476 s | 33,9 MiB | 1.043 / 0 |
| Daikin Wiederholungsbestätigung, Startprofil | 2,872 s | 30,0 MiB | 1.981 / 4.560 |
| CF Upload/Lesen, Startprofil, bis Pflichtfeldablehnung | 6,695 s | 157,9 MiB | 0 / 0 |

Vollständiger erster Daikin-Webdurchlauf 4,916 s, Wiederholung 4,347 s, ohne menschliche Prüfzeit. Bergcold und CF scheitern im lokalen 2M-Uploadprofil vor dem Parser. Im Apache-Test wurde nur ein frischer Daikin-Referenzbestand verwendet; Bergcold/Berling werden dort wegen unbekannter Eltern abgewiesen. Das ersetzt nicht die oben dokumentierten herstellerspezifischen DB-Prüfungen mit passenden synthetischen Bestandseltern.

Synthetischer Kontrolllasttest mit 12.000 gültigen Optionen: XLS-Lesen 2,060 s / 143,0 MiB, XLSX 2,665 s / kumulativer Prozesspeak 187,1 MiB; Vorschau plus Bestätigung 2,411/3,500 s für XLS Erst-/Wiederholung und 3,261/3,363 s für XLSX. Je Excel-DB-Durchlauf 81–82 Lese- und 12.017 Schreibabfragen. Dieser Test ersetzt keinen erfolgreichen CF-Gesamtimport mit 8.854 Attributen und 11.806 nichtleeren Optionsdatensätzen.

**Lokal erneut geprüft:** PHP 8.3.6, Apache 2.4.58/mod_php, PhpSpreadsheet 5.12.0 und die gesperrten Composer-Abhängigkeiten. `composer validate --strict` und `check-platform-reqs` bestanden, einschließlich der 14 benötigten Extensions und 64-Bit-PHP. Kein Composer-Install/-Update. Mindestversion des Adapters bleibt PHP 8.2. Lokale Webwerte weiterhin 2M Upload, 8M POST, 128M Speicher, 30 s Ausführung, 60 s Eingabe. Tempdatei-Prüfung 0600 und Logmarker erfolgreich, `/tmp` rund 159 GiB frei. Der Test-Apache läuft als Entwicklungsbenutzer, nicht als produktiver `www-data`.

### Konkretes Startprofil für die spätere Zielabnahme

Das folgende Profil wurde ausschließlich in einem separaten Apache-Prozess getestet und nicht auf einen laufenden Server angewandt:

```ini
file_uploads = On
upload_max_filesize = 10M
post_max_size = 12M
memory_limit = 256M
max_execution_time = 60
max_input_time = 60
log_errors = On
display_errors = Off
```

Begründung aus den Messungen: 10M deckt die vorhandene Anwendungsgrenze von 10.240.000 Bytes ab; 12M POST lässt Multipart-Overhead zu. Die aktuellen größten Originale liegen unter vier MiB. 256M deckt den gemessenen CF-Lesebedarf von 158 MiB einschließlich der 32-MiB-Adapterreserve ab; auch der größte beobachtete synthetische Prozesspeak plus Reserve liegt darunter. 60 s Ausführung liegt über den beobachteten Einzelrequests; der Adapter besitzt weiterhin sein eigenes 45-Sekunden-Lesebudget. Hinzu kommen mögliche Datenbank-/Lockwartezeiten. 60 s Eingabe wurde beibehalten und muss zur tatsächlichen Uploadverbindung passen. Die größere POST- gegenüber Dateigrenze entspricht dem [PHP-Uploadvertrag](https://www.php.net/manual/en/ini.core.php#ini.post-max-size). Das PHP-Ausführungslimit ist je nach Unix-Build kein verlässliches Gesamtlaufzeitlimit einschließlich I/O; Backend-/Gateway-Zeitgrenzen separat prüfen. [PHP-Zeitlimits](https://www.php.net/manual/en/info.configuration.php#ini.max-execution-time)

**Begrenzung:** Dieses Profil belegt das Einlesen/Abweisen von CF und den Daikin-Import. Der vollständige gültige CF-Import ist wegen der Quellenfehler noch nicht messbar. 256M und 60 s sind deshalb ein begründetes Startprofil für die Zielabnahme, keine Garantie für einen bereinigten kompletten CF-Bestand oder die maximal mögliche Arbeitsmappe. Nicht vorsorglich beliebig hohe Speicher-/Workerwerte setzen.

Bei FPM als vorgeschlagener Ausgangspunkt: `request_terminate_timeout=90s`; beim vorgeschalteten FastCGI-/HTTP-Proxy eine größere Antwortwartezeit, beispielsweise 100 s, damit der Backend-Abbruch zuerst greift. FPM beendet bei diesem Timeout den Worker. Die Werte sind aus dem getesteten 60-s-Profil mit Abstand abgeleitet, nicht am tatsächlichen FPM-Zielsystem gemessen. [FPM-Konfiguration](https://www.php.net/manual/en/install.fpm.configuration.php#request-terminate-timeout)

Eine konfigurierte Body-Grenze muss mindestens dem 12M-POST-Profil entsprechen, beispielsweise Apache `LimitRequestBody 12582912` oder Nginx `client_max_body_size 12m`. 60 s Body-/Eingabezeit muss anhand realer Verbindung und der jeweiligen Direktiven geprüft werden; insbesondere misst Nginx `client_body_timeout` die Pause zwischen Lesevorgängen, nicht die gesamte Übertragung. Diese Proxywerte sind vorgeschlagene, noch nicht am tatsächlichen Zielsystem getestete Betreiberwerte. Lokal ist mod_php vorhanden, keine zugänglich belegte FPM-/Nginx-Zielumgebung. [Apache-Body-Grenze](https://httpd.apache.org/docs/2.4/mod/core.html#limitrequestbody), [Nginx-Body-Limits](https://nginx.org/en/docs/http/ngx_http_core_module.html#client_body_timeout)

Start der Abnahme mit **einem gleichzeitig ausgeführten Import**. Gleichzeitige Mandanten werden vom bestehenden Mandantenlock nicht global begrenzt; normale Änderungen können durch breite `FOR UPDATE`-Bereiche warten. `pm.max_children` beziehungsweise Apache `MaxRequestWorkers` muss aus realem RAM, Basis-RSS, Datenbank/OS-Reserve und gemessener Importlast abgeleitet werden; der lokale Wert 150 ist keine Empfehlung für 150 × 256M. Keine neue Importqueue oder Importmodus-Einstellung wurde eingeführt.

Uploads, Parser-Tempdateien, Sessionbytes und gegebenenfalls Proxy-Bodypuffer benötigen getrennte Kapazität. Die Quelle kann bis zum Sitzungsablauf gespeichert bleiben; freier Speicher muss auch mehrere offene Vorschauen, Datenbankhistorie und Logs berücksichtigen. Es gibt deshalb ohne Anzahl offener Vorgänge, reales Sessionbackend und reale Worker-/RAM-Daten keinen seriösen pauschalen Gesamtspeicherwert. Webbenutzer muss ausschließlich seine tatsächlichen Temp-/Session-/Logverzeichnisse verwenden können; Cache/Session-Verzeichnisse privat halten. Keine öffentliche Diagnose bereitstellen.

Lesende Betreiberprüfungen im tatsächlichen Deploymentverzeichnis:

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
rg -n '^[[:space:]]*(upload_max_filesize|post_max_size|memory_limit|max_execution_time|max_input_time|upload_tmp_dir|sys_temp_dir|session.save_path|session.save_handler|log_errors|display_errors|error_log|open_basedir)' /etc/php
rg -n '^[[:space:]]*(Timeout|MaxRequestWorkers|RequestReadTimeout|LimitRequestBody|ProxyTimeout)' /etc/apache2
df -h /tmp /var/www/dewawi
df -i /tmp /var/www/dewawi
sudo -u www-data test -w /tmp
```

Zusätzlich über einen bereits geschützten lokalen Web-SAPI-Diagnoseweg nur PHP-Version/SAPI, geladene INI-Dateien, die aufgeführten effektiven Limits, Extensions sowie tatsächliche Temp-/Session-/Logpfade abfragen. Deren Rechte mit `sudo -u <Webbenutzer> test -w <tatsächliches Verzeichnis>` prüfen. CLI-Werte allein beweisen keine Webwerte. Bei tatsächlich eingesetztem FPM passenden `php-fpm… -tt`-Test und Poolwerte `pm.max_children`, `request_terminate_timeout`, `php_admin_value[memory_limit]` prüfen; bei Nginx/Proxy relevante Limits aus `nginx -T` beziehungsweise vorhandener Proxykonfiguration. Vollständige Konfigurationen können Geheimnisse enthalten und gehören nicht in den Bericht. RAM/cgroup-Grenzen, Fehlerlogs und DB-Wartezeiten während der späteren autorisierten Lastabnahme lesen. Kein Produktivtest oder automatisches Hochsetzen durch diesen Auftrag.

## Tatsächlich erneut ausgeführte Regressionen

| Suite | Ergebnis |
| --- | --- |
| `php tests/items/product-excel-parser.php` | 76 bestanden |
| `php tests/items/product-excel-session.php` | 14 bestanden |
| `python3 tests/items/attribute-import-db.py product-excel-db.php` | 105 Attribut-, 99 Produkt-, 41 Excel-DB-, 30 CSV-Upload-, **33 Excel-HTTP-** und 48 Chromium-Prüfungen bestanden |
| `shop-assignment.php`, `item-reference-validation.php`, `itemlist-regression.php` | 26 / 15 / 24 bestanden |
| `tests/security/permissions.php`, `inquiry-selection.php`, `shop-inquiry-calculation.php` | 453 / 53 kumulativ / 16 bestanden |
| `tests/documents/calculation.php`, `position-read.php` | 742 / 244 bestanden |
| `python3 tests/documents/calculation-db.py` | 41 echte MariaDB-Prüfungen bestanden, einschließlich Steuer-/Rundungsberechnung, Finalisierung, paralleler Rechnungen, Mandantenschutz und Rollback |
| `python3 tests/security/shop-inquiry-quote.py` | 770 Quote-/Transaktions-/PDF-Fälle, 57 Katalog-, 95 Variantenprüfungen sowie HTTP-/Chromiumabläufe bei 390/1280 px bestanden |
| `tests/site/search.php`, `slugs.php` | 168 / 71 bestanden |
| `python3 tests/site/image-layout-http.py` | 132 bestanden |
| `tests/translations/runtime.php` | 157 bestanden |
| `python3 tests/security/configuration-http.py` | 9.398 Apache-Fälle, 4.389 inventarisierte PHP-/Include-Dateien sowie Manager-CSRF-/Upload-ARIA-Browserregression bestanden |
| PHP-Lint aller sechs geänderten PHP-/PHTML-Dateien, Python-Syntax, `git diff --check` | Bestanden |
| Composer-Validierung / Plattformprüfung | Bestanden |

Excel-Summe: **212** = 76 Parser + 14 Session + 41 DB + 33 HTTP + 48 Browser. Keine Originaldatenprüfung wird in diese synthetische Summe hineingezählt. Die Originalablehnungen sind erwartete Schutzfälle; erfolgreiche Gesamtimporte der drei ungültigen Hersteller werden nicht behauptet. Der verworfene native Kopierschreibversuch ist keine bestandene Transformation. Die übrigen aufgeführten Regressionen haben keine offenen Fehler.

## Kompakte Entscheidungstabelle

| Entscheidung | Betroffener Umfang | Benötigte Antwort / Vorschlag | Bis dahin |
| --- | --- | --- | --- |
| Medien | Bergcold HTML in 51 URL-Zellen; CF absolute Downloadreferenz; echte Assets aller betroffenen Hersteller fehlen | Vom Datenverantwortlichen bestätigte Zuordnung zu Text-/Medienfeldern und tatsächliche relative Dateinamen liefern. Betreiber validiert tenantgebundene Originaldateien, MIME und Leserechte. | Keine Pfadkorrektur, kein Download, keine erfundenen Dateien. |
| Preisrundung / Endwerte | Bergcold zehn Artikelpreise; CF je 229 Einkaufs-/Verkaufs-/Sonderpreise und 2.976 Optionspreise | Je Feld maßgebliche Quelle und bestätigte Endwerte oder finalen Vierstellen-Rundungsschritt einschließlich Modus/negativer Werte/Rabattreihenfolge genehmigen. | Import blockiert; bestehende Preise, DECIMAL-Spalten und Belege unverändert. |
| Artikelidentität | Vier widersprüchliche Berling-Paare; vier CF-Artikel ohne SKU | Hersteller bestätigt getrennte SKUs oder maßgeblichen Datensatz und konsistente Attribut-/Optionsreferenzen. Unterschiedliche Herstellerartikelnummern sind ein Hinweis, keine automatische neue Identitätsregel. | Keine Zusammenführung, Auffüllung oder neue Variantenregel. |
| Optionsidentität | CF 104 widersprüchliche Gruppen, 250 fehlende Eltern, 16 fehlende Titel | Je Konflikt Elternartikel, Gruppe und bestehende SKU-/Titelidentität fachlich bestätigen; unterschiedliche Optionen bei Bedarf mit bestätigten Identitäten neu liefern. 13 identische Gruppen separat behandeln. | Keine gruppenübergreifende Deduplizierung oder Parent-Fortschreibung. |
| Platzhalter | CF unterschiedliche Beschreibungen für 126 Eltern-/Titelkombinationen, davon 22 tatsächlich in Optionen benutzt; 96 unbelegte Vorkommen | Gewünschte Quellwerte und eindeutige Bedeutung der tatsächlich verwendeten Platzhalter bestätigen. | Bestehender Vertrag unverändert; keine erfundenen Attribute. |
| Dateistand / Ersetzung | Unterschiedliche Bergcold-/Daikin-Mengen und CF-/Daikin-Kalkulationen; Daikin null XLS- gegenüber 67 CSV-Optionen | Maßgebliche Quelle und vollständigen Ersatzumfang bestätigen. Gewünschtes Erhalten bestehender Optionen bei leerem Blatt ausdrücklich abnehmen. | Keine Mischung beider Stände und kein neuer Löschmarker. |
| Reale Referenzen / Betrieb | Alle Hersteller, besonders Daikin fachlich noch ohne reale Referenzen | Zielmandant und konkrete Hersteller-/Einheiten-/Kategorie-/Shop-/Bestandsartikel-/Medienzuordnungen bestätigen; Betreiber prüft das Startprofil und die reale Parallelität. | Keine produktive Freigabe aus synthetischen Referenzen ableiten. |

## Freigabeempfehlung je Hersteller und verbleibende Grenzen

| Hersteller | Empfehlung | Voraussetzung für erneute Bewertung |
| --- | --- | --- |
| Bergcold | **No-Go** | HTML-/Medienzuordnung, tatsächliche Assets, zehn Endpreise und maßgeblichen XLS-/CSV-Umfang klären. |
| Berling | **No-Go** | Alle vier widersprüchlichen SKU-Paare fachlich auflösen und Referenzen konsistent liefern. |
| CF | **No-Go** | Pflichtfelder, Eltern, Optionskonflikte, Preise, Downloadreferenz und tatsächlich benutzte uneindeutige Platzhalter klären; danach vollständigen gültigen Import einschließlich Speicherbedarf erneut messen. Die reine Dublettenkopie reicht nicht. |
| Daikin | **Technisch bestanden; Go mit Auflagen für eine autorisierte Abnahmeinstallation** | Reale Mandanten-/Medienreferenzen, maßgeblichen Datenstand, leeres Optionenblatt und Zielserverprofil bestätigen. Bis dahin keine fachliche Produktivfreigabe. |

Die neue Untersuchung präzisiert die vorherige Abnahme; sie ersetzt keine fehlenden Herstellerentscheidungen durch Programmänderungen. Keine zusätzlichen Importmodi, keine neue Verwaltungsarchitektur, keine neue Identitäts- oder Preisregel. Kein SQL-Nachlauf und keine Versionsänderung erforderlich. Keine Produktivdaten/-medien oder laufende Serverkonfiguration verändert. **Kein Push, Merge, Tag oder Deployment durchgeführt.**
