# Produktauslegung: Glykol und erweiterte Betriebsbedingungen

## Überblick

Die Kälteauslegung (`compressor_polynomial_cooling`, BERGCOLD-Vergleich) rechnet Wasser wie bisher aus Verdichterkennlinien. Für Wasser-Glykol (Ethylen- oder Propylenglykol) korrigiert sie das unveränderte Wasserergebnis anschließend mit einem zentral gepflegten Korrekturprofil der Maschine. Erst danach werden Bedarfsdeckung, Leistungsreserve und Rangfolge berechnet. Sonderpreise, Ausstattung und Angebotsablauf bleiben unverändert.

- Wasser: Verdichterrechnung und Leistungswerte unverändert. Empfohlen werden nur frostsichere Betriebspunkte (siehe [Frostschutz des Betriebspunkts](#frostschutz-des-betriebspunkts)); Nachweise enthalten seit `bergcold_comparison_absolute_deviation_v2` die Frost- und Reserveprüfung.
- Wasser-Glykol mit zugeordnetem, nutzbarem Profil: reguläre Modellvorschläge mit „Kälteleistung (Auslegungswert)“, Reserve, Preis und Ausstattung, ohne manuelle Freigabe je Anfrage.
- Maschine ohne passendes Profil: wird für dieses Medium nicht empfohlen; andere Maschinen bleiben verfügbar. Es wird nie still mit Wasserwerten gerechnet.
- Keine Maschine berechenbar oder anderes Medium: Anfrage ohne Modellauswahl wie bisher, mit verständlichem Grund (z. B. zu nahe am Gefrierpunkt).
- Historische Anfragen und gespeicherte Auswahlen werden nie neu berechnet.

## Rechenweg

1. Eingaben und Medium aus den vorhandenen Formularfeldern bestimmen (`Shops_Service_InquirySelection::coolingInputs`). Glykolart, Konzentrationsbasis und Anteil (0 < x ≤ 100) müssen vollständig sein; sonst manuelle Auslegung (`fluid_not_verified`).
2. Verdichterrechnung unverändert (Wasserreferenz `compressor_sums`).
3. Profil der Maschine suchen: genau ein aktuelles Profil, das die Artikelnummer ausdrücklich nennt, mit derselben Glykolart und Konzentrationsbasis und dem Kältemittel der Kennlinien. Mehrere Treffer sind mehrdeutig und sperren die Maschine.
4. Faktoren für den Anteil (und ggf. die Austrittstemperatur) linear zwischen dokumentierten Stützstellen interpolieren, nie extrapolieren.
5. `Q_korrigiert = Q_Wasserreferenz × Faktor_Kälteleistung`.
6. Frostschutz des Betriebspunkts prüfen (Wasser und Wasser-Glykol, siehe unten).
7. Reserve und Bedarfsdeckung mit `Q_korrigiert`.
8. Filter (Bedarf gedeckt) und Rangfolge (kleinste Reserve) mit `Q_korrigiert`.

Der Leistungsaufnahmefaktor wird nur angewendet, wenn seine Basis `compressor_power_input` ist (die Rechnung kennt nur Verdichterleistung). Andernfalls bleibt die Leistungsaufnahme leer. Bei Glykol wird kein Verdichter-COP ausgegeben. Durchfluss- und Druckverlustfaktoren des Profils werden dokumentiert, aber nicht gerechnet. Volumenströme berechnet die hydraulische Auslegung allein aus der korrigierten Kälteleistung und den Stoffwerten (siehe [Hydraulische Auslegung](sizing-hydraulics.md)); ein Profilfaktor wird nicht zusätzlich angewendet.

Ein Profil wird je Berechnung einmal geladen (eine Abfrage für alle Maschinen). Ein Profil, dessen aktuelle Revision zurückgezogen ist, wirkt nicht mehr; ältere Revisionen werden nicht ersatzweise verwendet.

## Frostschutz des Betriebspunkts

Ein berechenbarer Punkt und eine gültige Verdichter-Einsatzgrenze belegen nicht, dass die Maschine dort betrieben werden darf. `Items_Service_BergcoldSelection::frost()` (`outlet_and_evaporating_temperature_above_freezing_v1`) prüft deshalb für jede Maschine im gemeinsamen Kern (Website und interne Auslegung) zwei notwendige Bedingungen mit klar definierten Bezugspunkten:

| Bezugspunkt | Bedingung | Grund |
| --- | --- | --- |
| Austrittstemperatur des Mediums | muss über dem Gefrierpunkt liegen | Medium bleibt flüssig (`frost_outlet_at_or_below_freezing_point`) |
| Verdampfungstemperatur der Methode `Te = Austritt − 5 K` (derselbe Punkt wie für die Leistung) | darf nicht unter dem Gefrierpunkt liegen | Verdampferwand liegt zwischen `Te` und Medium; darunter kann das Medium im Verdampfer gefrieren (`frost_evaporating_temperature_below_freezing_point`) |

Gefrierpunkt: reines Wasser 0 °C (physikalische Konstante); Wasser-Glykol der interpoliert Gefrierpunkt des zugeordneten Korrekturprofils (Planungsdaten). Der Frostabstand des Profils (`freeze_margin_K`, bezogen auf die Austrittstemperatur) gilt unverändert zusätzlich.

Folgen (keine pauschale Mindesttemperatur und keine pauschale Frostreserve):

- Wasser: Austritt 5 °C (`Te` 0 °C) wird empfohlen, 4,9 °C, 2 °C, 0 °C und darunter nicht. Diese Grenze folgt aus der festen 5-K-Annäherung der Methode, nicht aus einer Herstellerfreigabe.
- 15 % Ethylenglykol (Gefrierpunkt −5,5 °C): Austritt −0,5 °C (`Te` −5,5 °C) zulässig, −0,6 °C nicht; der D2A-Fall Austritt −2,4 °C / `Te` −7,4 °C wird nicht empfohlen.
- Website: Keine Maschine wird vorgeschlagen; der Hinweis nennt die Frostgefahr (Wasser) bzw. den zu geringen Abstand zum Gefrierpunkt (Glykol). Die Anfrage ohne Modellauswahl bleibt möglich.
- Intern: Die abgelehnten Maschinen nennen den Frostgrund.
- Nachweis: `frost_protection` je Kandidat mit Gefrierpunkt, Herkunft, Austritts- und Verdampfungstemperatur und `manufacturer_release: not_confirmed`.

Nicht berücksichtigt (fehlende Herstellerdaten, keine Freigabe): Temperaturgleit von R454B (Taupunkt- gegenüber Blasenpunkttemperatur), Bauart des Verdampfers, Frostschutzregelung und Mindestdurchfluss. Bei bestätigten Herstellergrenzen werden sie als Daten ergänzt, nicht als feste Zahl im Code.

## Datenvertrag `machine_fluid_correction`

Datensatztyp in `technicaldataset` (bestehender JSON-Import, Revisionen, Quellen, Prüfsummen, Freigabe und Entzug). Keine SQL-Migration: `dataset_type` ist bereits ein freies Feld. Geprüft durch `Items_Service_FluidCorrection::data()`.

| Feld | Inhalt |
| --- | --- |
| Kopf (`dataset_key`, `revision`, `manufacturer_name`, `manufacturer_revision`, `data_owner`, `source`, `sources`) | Schlüssel, unveränderliche Revision, Datenverantwortung, Quelldokument mit SHA-256, Fundstelle und Revision |
| `contract_version` | `1` |
| `usage` | `planning_estimate` (Planungsprofil), `technically_confirmed` (technisch bestätigt) oder `synthetic_test_only` |
| `title`, `reference_series` | Bezeichnung; Hersteller, Baureihe, Kältemittel und Fundstelle der Referenz |
| `mixture`, `concentration_basis` | `ethylene_glycol_water`/`propylene_glycol_water`; `mass_fraction`/`volume_fraction`. `null` = unbekannt (rechnet nicht) |
| `reference_basis` | `water_same_outlet_temperature` (gerechnet), `water_same_mean_temperature` (nicht unterstützt) oder `null` |
| `power_input_basis` | `compressor_power_input`, `unit_power_input` oder `null` |
| `temperatures_degC` | optionale Temperaturachse (Austrittstemperatur); `null` = nur Konzentrationsachse |
| `rows[]` | `concentration_percent`, `freezing_degC`, `cooling_capacity`, `power_input`, `volume_flow`, `pressure_loss` (jeweils `null` = unbekannt, nie 1) und bei Temperaturachse `fluid_outlet_degC`; vollständiges Raster, streng aufsteigend |
| `freeze_margin_K`, `fluid_outlet_degC` | Mindestabstand zum Gefrierpunkt; Gültigkeitsbereich der Austrittstemperatur |
| `assignment` | `machine_skus` (genaue Artikelnummern, höchstens 500) und `refrigerants` |
| `missing_evidence`, `calculation_basis` | offene Nachweise; Rechenbasis als Text |

Nutzungsstufen: Ein Planungsprofil rechnet ohne Freigabe, sobald es einer Maschine zugeordnet ist; Ergebnisse tragen intern die Stufe `planning`. Freigeben (`approve`) lässt sich nur ein vollständiges `technically_confirmed`-Profil ohne offene Nachweise; erst dann lautet die Stufe `confirmed`. Die Bestätigung der Gesamtmaschine bleibt davon getrennt.

Quellenregeln: Ein Import mit `production_import_allowed: false` wird intern genutzt, aber nie öffentlich. Öffentliche Auswahlen mit ausdrücklich freigegebenen Quellen (Rechteprüfungen älterer Veröffentlichungen) nutzen nur Profile dieser Quellen; ein abgewiesenes Profil sperrt nur die Maschinen, die es nennt. Profile anderer Mandanten werden nie gelesen; Untermandanten lesen Profile des Hauptmandanten über die bestehende Artikelfreigabe.

## Planungsprofile Ethylen- und Propylenglykol

Datei: [`machine-fluid-correction-glycol-planning.json`](machine-fluid-correction-glycol-planning.json), zwei Profile (`glycol_ethylene_mass_planning`, `glycol_propylene_mass_planning`), Revision 1, Massen-%, 5–50 %.

| Inhalt | Grundlage |
| --- | --- |
| Kälteleistung, Verdichter-Leistungsaufnahme, Druckverlust Verdampfer | Airedale SpiraChill Cooling Only 80.3–240.6, Technical Bulletin v.1.0 (05.2023), S. 20, „% … glycol by weight“, R32; SHA-256 der am 14.12.2026 geladenen Datei `d6cd218c…5f96` |
| Durchfluss | nicht angegeben (`null`) |
| Gefrierpunkte Ethylenglykol | Airedale druckt für beide Glykole dieselbe Tabelle; je Zeile gilt der wärmere Wert aus Airedale und MAXA HWA1-A Rev. 05, S. 41 (10–50 %, linear, 0 °C für Wasser) |
| Gefrierpunkte Propylenglykol | je Zeile der wärmere Wert aus Airedale und einer Propylenglykol-Gefrierpunkttabelle nach Gewichts-% (SHA-256 `ac07776f…b3c1`) |
| Frostabstand, Gültigkeitsbereich | Planungsannahmen: 5 K; Austrittstemperatur −10 bis 20 °C. Die Betriebsgrenzen der Maschine (Verdichter-Einsatzgrenzen, veröffentlichte Eingabebereiche) gelten unverändert |
| Bezug | Annahme: Wasser bei gleicher Austrittstemperatur (Airedale nennt 12/7 °C als Datenbedingung) |

Plausibilisierung: MAXA HWA1-A (R410A) nennt für 10/20/30/40/50 % die Leistungsfaktoren 0,985/0,980/0,970/0,965/0,955; Airedale Ethylenglykol 0,994/0,986/0,976/0,964/0,950, Propylenglykol 0,990/0,976/0,960/0,939/0,916. Die Größenordnung stimmt überein; Propylenglykol mindert die Leistung stärker. Trane CG-PRC015-E4 (Zertifikat des Servers abgelaufen) und Johnson Controls 150.72-ICOM6 (Datei zu groß für den Abruf) konnten nicht verglichen werden.

Offene Punkte (`missing_evidence`): Übertragbarkeit auf BERGCOLD/R454B, Bezugsgröße, Anwendungsgrenzen, Frostabstand, fehlender Durchflussfaktor, Nutzungsrechte. Das Airedale-Dokument untersagt die Vervielfältigung („Reproduction, even in part, is FORBIDDEN © CLIVET S.p.A.“); die Nutzung der Faktoren ist vor dem produktiven Import zu bestätigen. Die Profile sind Planungswerte, keine bestätigten BERGCOLD-Messwerte.

Die vorbereitete MAXA-Referenz [`machine-fluid-correction-reference.json`](machine-fluid-correction-reference.json) bleibt eine Vergleichsgrundlage: Glykolart und Basis sind dort unbekannt, sie rechnet daher nicht und ist nicht öffentlich nutzbar.

## Gemeinsame Zuordnung zu den BERGCOLD-Baureihen

Einmalig je Mandant (Eigentümer der Produktauslegung):

1. Artikelnummern der Maschinen ermitteln, die für Glykol angeboten werden (genaue SKUs aus der Maschinenauswahl der Produktauslegung; keine Ableitung aus ähnlichen Bezeichnungen). Kältemittel der Kennlinien prüfen (vorbelegt: `R454B`).
2. Dieselbe Liste in beide Profile eintragen, z. B.:

   ```sh
   jq --slurpfile skus skus.json '.datasets[].data.assignment.machine_skus = $skus[0]' docs/machine-fluid-correction-glycol-planning.json > glycol-planning.json
   ```

   (`skus.json` enthält ein JSON-Array der Artikelnummern.) Baureihenspezifische Profile sind möglich: eigenes Profil mit anderem `dataset_key` und nur den Artikeln dieser Baureihe; eine Maschine darf je Glykolart und Basis nur in einem Profil stehen.
3. Offline prüfen: `php tools/technical-import.php --file=glycol-planning.json --validate`
4. Probelauf und Import in den Mandanten (ohne `--write` nur Probelauf): `php tools/technical-import.php --file=glycol-planning.json --socket=… --database=… --db-user=… --user=<Benutzer> --client=<Mandant> --write`

Danach rechnen interne Auslegung und Website sofort mit Glykol; weitere Freigaben sind nicht nötig. Ein identischer erneuter Import ändert nichts. Neue Maschinen oder geänderte Faktoren: neue Revision mit `"supersedes": {"dataset_key": …, "revision": <alt>}` importieren. Neue Berechnungen nutzen sofort die neue Revision; gewählte Modelle mit geänderten Werten werden vor dem Absenden zur Prüfung neu angezeigt, gespeicherte Nachweise behalten die verwendete Revision. Abschalten: aktuelle Revision zurückziehen.

## Formular

Öffentliche Formulare nutzen die vorhandenen Felder; die Zuordnung steht in `_settings.selection.fluid` (geprüft in `Shops_Model_FormConfig::bergcoldSettings`). Beispiel:

```json
"fluid": {"medium_field": "medium", "water": ["wasser"], "glycol": ["glykol"],
  "type_field": "glykol_typ", "types": {"eg": "ethylene_glycol_water", "pg": "propylene_glycol_water"},
  "concentration_field": "glykol_anteil", "concentration_basis": "mass_fraction"}
```

- Felder müssen im Schritt der Betriebsbedingungen oder davor stehen; Medium und Glykolart als Auswahl, Anteil als Zahl mit Einheit `%`. Die Werte müssen in den Feldoptionen vorkommen; Wasser- und Glykolwerte dürfen sich nicht überschneiden.
- Die Basis ist fest (`concentration_basis`) oder kommt aus einem Auswahlfeld (`basis_field` mit `bases`). Massen- und Volumenprozent werden nie gleichgesetzt; das Feld sollte z. B. „Glykolanteil (Massen-%)“ heißen. Glykolfelder werden über `depends_on` nur bei Wasser-Glykol gezeigt.
- Formulare ohne `fluid` verhalten sich wie bisher (jedes andere Medium und jede Glykolangabe → manuelle Auslegung). `form_calc`, Varianten und andere Formulare sind unverändert.
- Für Formular 865 (Produktivumgebung) ist die Einstellung noch nicht gesetzt; sie wird mit den tatsächlichen Optionswerten des Formulars ergänzt (keine Änderung produktiver Daten in diesem Auftrag).

Interne „Neue Auslegung“: Medium, Glykolart (Ethylen-/Propylenglykol) und „Glykolanteil (Massen-%)“; die Glykolfelder erscheinen nur bei Wasser-Glykol und bleiben bei Fehlern und Wiederaufnahme erhalten. Glykolangaben zu anderen Medien werden nicht gespeichert.

## Darstellung und Nachweis

- **Website:** „Kälteleistung (Auslegungswert)“, Reserve, Preis/Sonderpreis und Ausstattung wie bei Wasser; ein allgemeiner Hinweis („Die Auslegungswerte basieren auf Ihren angegebenen Betriebsbedingungen. Die endgültige Gerätekonfiguration wird im Angebot bestätigt.“). In den Details: Medium mit Anteil und Kälteleistung mit Wasser; Leistungsaufnahme und COP nur, wenn sie zur Rechnung passen. Faktoren, Profile, Quellen und Prüfstände werden nicht öffentlich gezeigt. Leeres Ergebnis: Hinweis auf zu geringen Abstand zum Gefrierpunkt, nicht berechenbaren Anteil oder allgemein nicht berechenbares Gemisch.
- **Nachweis** (`fluid_correction` in der Auswahl): Medium, Glykolart, Anteil und Basis, Profilschlüssel, Revision, Prüfsumme, Stufe, Quelle, verwendete Faktoren, Grenzen, Bezugsbasis, Wasserreferenz, korrigierte Leistung und offene Prüfungen. Teil der Auswahlprüfsumme; vom Browser gesendete Faktoren oder Leistungen werden ignoriert.
- **Intern:** Vergleich und gespeicherte Auswahl zeigen Wasserreferenz × Faktor, Stufe, Profil mit Revision und Quelle sowie offene Prüfungen. E-Mail-Zusammenfassung und Angebotsentwurf übernehmen Medium und Auslegungswert; die internen Notizen des Entwurfs enthalten Glykolkorrektur und Prüfhinweis.

## Weitere Betriebsbedingungen

Diese Angaben ergänzen die Auslegung später, ohne Angebote zu blockieren. Bis dahin werden sie in der Anfrage oder Notiz erfasst und manuell bewertet.

| Größe | Benötigt | Vorhandene Grundlage |
| --- | --- | --- |
| Ein-/Austrittstemperatur, ΔT, Durchfluss | Fluid und Stoffwerte; Durchfluss = Leistung / (ρ · cp · ΔT) | umgesetzt: [Hydraulische Auslegung](sizing-hydraulics.md) |
| Druckverlust der Maschine | Kennfeld je Modell und Fluid | `pressure_loss_map` |
| Externe Förderhöhe, Pumpe | Pumpenkennlinie, Anlagenverlust | `pump_curve`, `hydraulic_path` |
| Pufferspeicher | Mindestwasserinhalt laut Hersteller (Verdichterstufen, Taktzeit) | fehlt; Option bzw. Herstellerangabe |
| Schall | Schallleistung/-druck je Modell und Option, Abstand | fehlt; Attribut oder Datensatz |
| Gesamtleistungsaufnahme | Verdichter + Ventilatoren + Pumpe + Steuerung | nur Verdichter berechnet; Gesamtmaschinendaten fehlen |
| Wirkung von Optionen | z. B. Pumpe/Druckverlust, Schallhaube/Leistung | Optionen ohne technische Wirkung (siehe [Preise, Optionen und Angebotsprozess](sizing-commercial-data.md)) |

## Benötigte Herstellerdaten

Für jede angebotene Baureihe:

- Eigene Glykolkorrekturtabellen (ersetzen die Planungsprofile) für Leistung, Leistungsaufnahme, Durchfluss und Druckverlust je Glykolart und Konzentration, mit Bezugsgröße und Grenzen.
- Minimale Austrittstemperatur und Frostschutzanforderungen je Medium und Konzentration (Bezugspunkt: Austritt, Verdampfungs-Tau- oder Blasenpunkt), Frostschutzregelung und Mindestdurchfluss des Verdampfers; erforderliche Optionen bei Glykolbetrieb.
- Wasserseitige Druckverlustkennfelder und Kennlinien der Pumpenoptionen.
- Gesamtmaschinenleistung und Leistungsaufnahme (statt nur Verdichterkennlinien), Mindestwasserinhalt, Schalldaten je Option.
- Dokumentversion, Seite und Gültigkeitsbereich für jede Tabelle.

## Prüfung

- `php tests/items/fluid-correction.php`: Vertrag, Stützstellen, Interpolation (35 % → 0,9675/0,975/1,12/1,235), Referenzfall 30 % (22,85 kW → 22,1645 kW, Reserve 2,1645 kW / 10,8225 %), Grenzen, Gefrierabstand, Leistungsbasis und die gelieferten Planungsprofile.
- `python3 tests/items/technical-data.py --php-only`: Import, Revisionen, Freigabe/Entzug, Mandanten (`fluid-correction-db.php`); öffentliche und interne Auslegung mit 45 Maschinen, Filter und Rangfolge, eine Profilabfrage je Berechnung, Nachweis, Profiländerung, Quellen, Mehrdeutigkeit, Kältemittel, Formularbewertung (`selection-fluid-db.php`); interne „Neue Auslegung“ mit Glykol (`inquiry-sizing-db.php`).
- `php tests/security/inquiry-selection.php`: Formulare ohne `fluid`-Einstellung (unverändertes Verhalten).
