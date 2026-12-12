# Produktauslegung: Glykol und erweiterte Betriebsbedingungen

## Ausgangslage

Die Kälteauslegung (`compressor_polynomial_cooling`, BERGCOLD-Vergleich) rechnet ausschließlich mit drei Eingaben: Mediumaustrittstemperatur, maximaler Außenlufttemperatur und Kältebedarf. Die Leistungen beruhen auf Verdichterkennlinien und der vorläufigen 5-K-/15-K-Annäherung. Sie gelten für Wasser, eine Glykolkorrektur gibt es nicht.

Vor dieser Änderung wirkten die Formularfelder `medium`, `glykol_typ`, `glykol_anteil` usw. nur bei der älteren Formularberechnung (`form_calc`). Dort sperrt die Angabe `fluid_not_verified` die automatische Freigabe. In der Kälteauslegung wurden diese Felder dagegen ignoriert: Ein Kunde mit Wasser-Glykol erhielt öffentlich und intern Wasserleistungen als Empfehlung, die Auswahl wurde gespeichert und als Angebotsposition übernommen. Damit wurde stillschweigend mit Wasserwerten gerechnet.

## Umgesetzte Sperre

`Shops_Service_InquirySelection::fluidReview()` ist die gemeinsame Regel für `form_calc` und die Kälteauslegung:

- Ist ein Medium angegeben, wird nur „Wasser“ oder „Water“ (Optionsbezeichnung, ohne Groß-/Kleinschreibung) gerechnet. Andere Werte wie „Wasser/Glykol“, „Sole“ oder ein frei eingegebener Text werden manuell geprüft. Das gilt auch für eine leere Angabe, wenn ein Medium abgefragt wird.
- Jede Angabe in `glykol_typ` oder `glykol_anteil` führt ebenfalls zur manuellen Prüfung, auch „0“.
- Formulare ohne Mediumfeld bleiben unverändert (Wasser).

Wirkung:

- **Öffentlich:** Es wird keine Berechnung ausgeführt und kein Modell angezeigt. Stattdessen erscheint der Hinweis „Für Wasser-Glykol-Gemische und andere Medien legen wir das Gerät individuell aus …“, und die Anfrage kann ohne Modellauswahl gesendet werden. Die Anfrage speichert den Grund `fluid_not_verified`. Eine bereits gewählte Modellkennung wird abgewiesen. Das kann vorkommen, wenn das Medium erst in einem späteren Formularschritt abgefragt wird; der Kunde erhält dann die bestehende Meldung, ohne Modellauswahl zu senden. Mediumfelder gehören deshalb in den Schritt der Betriebsbedingungen.
- **Intern (Anfrage und „Neue Auslegung“):** Der Vergleich zeigt keine Wasserleistungen, sondern den Hinweis, das Gerät anhand der Herstellerunterlagen manuell auszulegen. Speichern einer Auswahl wird serverseitig abgewiesen (409). Kundenzuordnung und Angebotsentwurf bleiben möglich; der Entwurf enthält dann keine berechnete Position.
- **Neue Auslegung:** Das Formular hat das Pflichtfeld „Medium“ (Wasser vorausgewählt, Wasser-Glykol-Gemisch, anderes Medium). Andere Medien werden mit allen Bedingungen gespeichert; Glykolart und Konzentration stehen in der Notiz.
- Bereits gespeicherte Auswahlen und historische Anfragen werden nicht neu bewertet oder verändert.

## Zielstruktur für Glykolkorrekturen (vorbereitet, nicht umgesetzt)

Stoffwerte und gerätespezifische Korrekturen bleiben getrennt und revisionsgebunden in den vorhandenen technischen Datensätzen (`technicaldataset`: Import, Quellen, Prüfsummen, Freigabe und Entzug). Neue Tabellen oder SQL-Migrationen sind nicht nötig.

| Baustein | Status | Inhalt |
| --- | --- | --- |
| `fluid_properties` | vorhanden (D5A) | Fluidprodukt, Ethylen-/Propylenglykol, Massen- oder Volumenanteil, Raster für Dichte, cp, Viskosität und Gefriergrenzen; ohne Extrapolation |
| `pressure_loss_map`, `pump_curve`, `hydraulic_path` | vorhanden (D5A) | Druckverlust je Fluidrevision, Pumpenkennlinie und Kreislaufbilanz |
| Gerätekorrektur (z. B. `machine_fluid_correction`) | fehlt | herstellerbezogene Korrekturfaktoren einer Baureihe oder eines Modells |

Ein künftiger Vertrag für die Gerätekorrektur braucht mindestens:

- Bindung an Artikel, Modell oder Baureihe und Kältemittel sowie Herstellerdokument, Revision, Seite und Tabelle.
- Fluidbezug: Glykolart, Konzentrationsbasis (Masse/Volumen), gegebenenfalls exakte `fluid_properties`-Revision.
- Achsen: Konzentration, bei Bedarf Austrittstemperatur, jeweils streng aufsteigend und ohne Extrapolation.
- Faktoren je Stützstelle: Kälteleistung, Leistungsaufnahme, Durchfluss und Druckverlust. Fehlende Faktoren bleiben unbekannt und werden nicht mit 1 ersetzt.
- Ausdrücklich angegebene Bezugsgröße: z. B. gegenüber Wasser bei gleicher Austrittstemperatur oder bei gleicher mittlerer Temperatur. Hersteller verwenden unterschiedliche Bezüge.
- Gültigkeitsgrenzen: minimale Austrittstemperatur je Konzentration, Frostabstand und Konzentrationsbereich.
- `usage` (`synthetic_test_only`/`source_documented`), Freigabestatus und `missing_evidence`.

Eine Glykolleistung darf erst ausgegeben werden, wenn für die gewählte Maschine ein freigegebener Korrekturdatensatz derselben Glykolart und Konzentrationsbasis vorliegt und alle Eingaben innerhalb der Grenzen liegen. Andernfalls bleibt die manuelle Prüfung bestehen. Faktoren aus anderen Herstellerunterlagen dürfen nicht auf fremde Maschinen übertragen werden. Die im Auftrag genannten Beispiele (Daikin AGZ-3, S. 11, Tabellen 4/5; Trane CG-PRC048B-GB, S. 20) zeigen nur, wie solche Tabellen aufgebaut sind. Ihre Werte wurden nicht übernommen.

## Weitere Betriebsbedingungen

Diese Angaben ergänzen die Auslegung später, ohne Angebote zu blockieren. Bis dahin werden sie in der Anfrage oder Notiz erfasst und manuell bewertet.

| Größe | Benötigt | Vorhandene Grundlage |
| --- | --- | --- |
| Ein-/Austrittstemperatur, ΔT, Durchfluss | Fluid und Stoffwerte; Durchfluss = Leistung / (ρ · cp · ΔT) | `fluid_properties`, D5A-Enthalpierechnung |
| Druckverlust der Maschine | Kennfeld je Modell und Fluid | `pressure_loss_map` |
| Externe Förderhöhe, Pumpe | Pumpenkennlinie, Anlagenverlust | `pump_curve`, `hydraulic_path` |
| Pufferspeicher | Mindestwasserinhalt laut Hersteller (Verdichterstufen, Taktzeit) | fehlt; Option bzw. Herstellerangabe |
| Schall | Schallleistung/-druck je Modell und Option, Abstand | fehlt; Attribut oder Datensatz |
| Gesamtleistungsaufnahme | Verdichter + Ventilatoren + Pumpe + Steuerung | nur Verdichter berechnet; Gesamtmaschinendaten fehlen |
| Wirkung von Optionen | z. B. Pumpe/Druckverlust, Schallhaube/Leistung | Optionen ohne technische Wirkung (siehe [Preise, Optionen und Angebotsprozess](sizing-commercial-data.md)) |

## Benötigte Herstellerdaten

Für jede angebotene Baureihe:

- Glykolkorrekturtabellen für Leistung, Leistungsaufnahme, Durchfluss und Druckverlust je Glykolart und Konzentration, mit Bezugsgröße und Grenzen.
- Minimale Austrittstemperatur und Frostschutzanforderungen je Konzentration; erforderliche Optionen bei Glykolbetrieb.
- Wasserseitige Druckverlustkennfelder und Kennlinien der Pumpenoptionen.
- Gesamtmaschinenleistung und Leistungsaufnahme (statt nur Verdichterkennlinien), Mindestwasserinhalt, Schalldaten je Option.
- Dokumentversion, Seite und Gültigkeitsbereich für jede Tabelle.

## Prüfung

- `php tests/security/inquiry-selection.php`: Regel für Wasser, Glykol, leeres oder unbekanntes Medium und Glykolfelder; Kälteauslegung ohne Berechnungsaufruf, abgewiesene Modellwahl und öffentlicher Hinweis.
- `python3 tests/items/technical-data.py --bergcold-selection-only`: interne Auslegung mit Glykol oder anderem Medium (gespeichert, kein Vergleich, Speichern abgewiesen), öffentliche Anfragen mit Glykolangaben, ausdrücklich Wasser weiterhin berechnet, HTTP-Weg der neuen Auslegung.
