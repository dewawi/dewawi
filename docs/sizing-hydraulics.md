# Produktauslegung: Hydraulische Auslegung

## Überblick

Die Kälteauslegung (`compressor_polynomial_cooling`, BERGCOLD-Vergleich) ergänzt jede berechnete Maschine um hydraulische Auslegungswerte: Vor- und Rücklauftemperatur, Temperaturspreizung, Volumenstrom des Bedarfs und Auslegungsvolumenstrom der Maschine. Grundlage sind zwei zentrale, getrennt gepflegte Datensätze:

- **Stoffwerte** (`fluid_properties`): Dichte, spezifische Wärmekapazität, Viskosität und Gefrierpunkt von Wasser und Wasser-Glykol, temperatur- und konzentrationsabhängig. Allgemeine Daten, keine Maschinenfaktoren.
- **Hydraulisches Auslegungsprofil** (`machine_hydraulic_design`): Standard-, Mindest- und Höchstspreizung, einmal mehreren Maschinen zugeordnet.

Optional enthält das Profil Pumpendruckstufen als Auslegungsziele (siehe [Pumpenauslegung](#pumpenauslegung)). Die Spreizung ändert weder die Kälteleistung noch Bedarfsfilter, Reserve oder Rangfolge. Die Glykolkorrektur der Kälteleistung (siehe [Glykol und erweiterte Bedingungen](sizing-fluid-conditions.md)) wird nicht ein zweites Mal angewendet: Volumenströme kommen ausschließlich aus Leistung und Stoffwerten. Fehlen Profil oder Stoffwerte, bleibt die Maschine wählbar; es werden nur keine hydraulischen Werte angezeigt.

## Rechenweg

`Items_Service_FluidHydraulics::design()` (Methode `hydraulic_design_targets_v2`), aufgerufen in `Items_Service_BergcoldSelection::describe()` für interne und öffentliche Auslegung:

1. Vorlauf `T_VL` = Austrittstemperatur des Kaltwassers aus dem Formular.
2. Spreizung des Kunden: ausdrücklich angegebene Spreizung, `T_RL − T_VL` aus einer Rücklauftemperatur oder aus einem bekannten Volumenstrom zurückgerechnet. Mehrere Angaben müssen auf 0,1 K übereinstimmen, sonst Hinweis „widersprüchlich“. Ohne Angabe gilt die Standardspreizung des Profils.
3. Massenstrom über die Enthalpie: `ṁ = Q / (h(T_RL) − h(T_VL))`, `h` = Integral von `cp` aus den Stoffwerten.
4. Volumenstrom `V = 3600 · ṁ / ρ(T_VL)` in m³/h. **Dichtebezug: Vorlauftemperatur** (Austritt der Maschine). Ein bekannter Volumenstrom des Kunden wird ebenfalls bei Vorlauftemperatur gelesen.
5. Zwei Volumenströme:
   - **Bedarf:** geforderte Kälteleistung bei Kundenspreizung (oder bekannter Volumenstrom).
   - **Maschine (Auslegungswert):** berechnete, bei Glykol bereits korrigierte Kälteleistung der Maschine bei der Kundenspreizung, begrenzt auf den Bereich des Profils (z. B. 2 K → 3 K).
6. Auslegungsbereich der Maschine: Volumenstrom bei Höchst- bis Mindestspreizung. Liegt der Bedarf außerhalb, bleibt das Modell anfragbar, mit dem Hinweis, dass eine hydraulische Anpassung (z. B. Bypass oder hydraulische Entkopplung) nötig sein kann. Ein Bypass wird nicht als Lösung unterstellt. Ausnahme Teillast: Ist der Volumenstrom nur aus einem kleineren Leistungsbedarf bei einer Spreizung innerhalb des Auslegungsbereichs abgeleitet (kein bekannter Volumenstrom), lautet der Status `part_load` ohne Anpassungshinweis. Ein angegebener Volumenstrom außerhalb des Bereichs und eine Spreizung außerhalb des Bereichs behalten den Hinweis (`below`/`above`).

Vereinfacht gilt `V = 3600 · Q / (ρ · cp · ΔT)`. Mit ρ = 999 kg/m³ und cp = 4,18 kJ/(kg·K) ergeben 20 kW bei 3/5/8 K etwa 5,75/3,45/2,16 m³/h; mit den CoolProp-Stoffwerten bei 7 °C sind es 5,718/3,432/2,146 m³/h. ARION 2400 (22,85 kW, 5 K, 7 °C): 3,921 m³/h, Auslegungsbereich 2,452–6,533 m³/h.

Stoffwerte werden zwischen Stützstellen linear interpoliert (Temperatur und Konzentration), nie extrapoliert. Vorlauf am oder unter dem Gefrierpunkt des Gemisches oder außerhalb der Tabelle: keine hydraulischen Werte, öffentlicher Hinweis „außerhalb der Stoffdaten“. Die Kälteauslegung prüft Frostabstand und Gültigkeit weiterhin selbst.

Leistung: Profil und Stoffwerte werden je Berechnung einmal geladen (je eine Abfrage für alle 45 Maschinen).

## Stoffwerte `fluid_properties`

Datei: [`fluid-properties-water-glycol.json`](fluid-properties-water-glycol.json), erzeugt mit [`tools/fluid-properties.py`](../tools/fluid-properties.py) aus CoolProp 8.1.0. CoolProp ist nur Entwicklungswerkzeug, keine Laufzeitabhängigkeit.

| Datensatz | Gemisch | Bereich | Grundlage |
| --- | --- | --- | --- |
| `fluid_water` | Wasser | 0–60 °C, Schritt 5 K | IAPWS-95 (Wagner & Pruß 2002), CoolProp HEOS, 200 kPa |
| `fluid_ethylene_glycol_water` | Ethylenglykol-Wasser, Massenanteil | −35–40 °C, 0–60 %, Schritt 5 K/5 % | Melinder 2010 (IIF-IIR), CoolProp `INCOMP::MEG` |
| `fluid_propylene_glycol_water` | Propylenglykol-Wasser, Massenanteil | −35–40 °C, 0–60 %, Schritt 5 K/5 % | Melinder 2010 (IIF-IIR), CoolProp `INCOMP::MPG` |

- Quelle je Datensatz: CoolProp-Wheel `coolprop-8.1.0-cp312-abi3-manylinux2014_x86_64…whl`, SHA-256 `5a2dad58…8fe`; Rechte: CoolProp MIT-Lizenz; Bell et al. 2014, doi:10.1021/ie4033999. Die Korrelationen gelten für reine Glykole ohne Inhibitoren; Produktdatenblätter (z. B. inhibierte Frostschutzmittel) können abweichen und sind für die endgültige Auslegung maßgeblich.
- Zellen unterhalb des Gefrierpunkts sind nur Rasterfüller (lineare Fortsetzung der zwei untersten flüssigen Stützstellen); die Rechnung verwirft jeden Zustand am oder unter dem interpolierten Gefrierpunkt.
- Gefrierpunkte (Massenanteil 0/10/20/30/40/50 %): Ethylenglykol 0/−3,36/−7,95/−14,58/−23,81/−35,99 °C, Propylenglykol −0,03/−2,87/−7,17/−12,79/−20,57/−32,19 °C.
- Prüfung gegen CoolProp direkt (unabhängige Enthalpierechnung) und die vereinfachte Formel: `php tests/items/fluid-hydraulic-design.php`.

Neu erzeugen (nur bei neuer Quellversion, dann als neue Revision mit `supersedes`):

```sh
pip install --target /tmp/cplib CoolProp==8.1.0   # oder: pip download CoolProp==8.1.0 --no-deps
PYTHONPATH=/tmp/cplib python3 tools/fluid-properties.py --wheel coolprop-8.1.0-…whl > docs/fluid-properties-water-glycol.json
php tools/technical-import.php --file=docs/fluid-properties-water-glycol.json --validate
```

## Auslegungsprofil `machine_hydraulic_design`

Datensatztyp in `technicaldataset` (bestehender JSON-Import mit Revisionen, Quellen, Prüfsummen und Entzug; keine SQL-Migration). Geprüft durch `Items_Service_FluidHydraulicSchema`.

| Feld | Inhalt |
| --- | --- |
| `contract_version` | `1` |
| `usage` | `operator_specification` (Vorgabe des Betreibers) oder `synthetic_test_only` (nie für Kundenwerte) |
| `title` | Bezeichnung |
| `temperature_spread_K` | `default`, `min`, `max` in K, `0 < min ≤ default ≤ max ≤ 50` |
| `assignment.machine_skus` | genaue Artikelnummern (höchstens 500, eindeutig) |
| `pumps` (optional) | `internal_pressure_loss_bar` und `variants[]` (siehe [Pumpenauslegung](#pumpenauslegung)) |
| `tight_reserve_below_percent` (optional) | Auslegungsziel des Betreibers: Leistungsreserven unter diesem Prozentwert gelten als knapp (`0 < x ≤ 100`). Ohne Wert wird keine Reserve als knapp eingestuft; es gibt keinen Standardwert |
| `missing_evidence` | offene Nachweise |

Eine Maschine darf nur in einem aktuellen Profil stehen; mehrere Treffer sind mehrdeutig und liefern keine Werte. Baureihenspezifische Werte: eigenes Profil mit anderem `dataset_key` und nur den Artikeln dieser Baureihe (die Artikel aus dem allgemeinen Profil entfernen). Die Spreizung ist eine Auslegungsvorgabe und unabhängig von der Grädigkeit des Verdampfers.

Datei für BERGCOLD: [`machine-hydraulic-design-bergcold.json`](machine-hydraulic-design-bergcold.json) (Standard 5 K, Bereich 3–8 K; Pumpen P2/P3/P5, D2/D3/D5, IP3 mit 0,5 bar internem Druckverlust). Quelle ist die Vorgabe [`hydraulic-design-targets-2026-12-14.txt`](hydraulic-design-targets-2026-12-14.txt) mit ihrer SHA-256-Prüfsumme.

## Pumpenauslegung

Pumpendaten im Auslegungsprofil sind **Anforderungen und Planungsannahmen beim Auslegungsvolumenstrom**, keine Pumpenkennlinien. Je Druckstufe gilt `verfügbarer Differenzdruck = Bruttodruck − interner Druckverlust der Maschine`.

| Druckstufe | Brutto | interner Verlust | verfügbar (Auslegungsziel) | Optionscodes (BERGCOLD-Profil) |
| --- | --- | --- | --- | --- |
| P2 | 2,0 bar | 0,5 bar | 1,5 bar | P2, D2 |
| P3 | 3,0 bar | 0,5 bar | 2,5 bar | P3, D3, IP3 |
| P5 | 5,0 bar | 0,5 bar | 4,5 bar | P5, D5 |

`pumps.variants[]`: `option_code` (Code der gepflegten Ausstattungsoption, eindeutig), `pressure_class` (Druckstufe), `gross_pressure_bar` (je Stufe einheitlich, ≤ 50 bar, größer als der interne Verlust), `arrangement` (`single` oder `twin_standby`), `speed_control` (`fixed` oder `variable`), `mounting` (`factory` oder `external`). Die Zuordnung von Codes zu Stufen steht ausdrücklich in den Daten; aus Codes wird nichts abgeleitet.

- **Interner Druckverlust** (`internal_pressure_loss_bar`): gilt für alle Maschinen des Profils. Andere Werte je Baureihe oder Maschine: eigenes Profil für diese Artikel.
- **Weitere Stufen** (z. B. P6, P7, P8): nur durch eine neue Profilrevision mit weiteren Varianten; ohne bestätigte Werte werden keine angelegt. Preise bleiben ausschließlich in den Ausstattungsoptionen.
- **Doppelpumpen** (eine Pumpe in Reserve) haben den Druck ihrer Stufe; die Förderleistung verdoppelt sich nicht. Frequenzgeregelte Pumpen haben ebenfalls den Wert ihrer Stufe; der Hinweis zur Anpassung an den Betriebspunkt nennt keine Einsparquote.
- **Externer Differenzdruck des Kunden** (optional): Vorschlag der kleinsten Druckstufe mit `verfügbar ≥ Angabe`, sonst „höher als die Standardpumpen“ (individuelle Prüfung). Es wird nie eine Option ausgewählt oder ein Preis hinzugefügt; „durch den Lieferanten auswählen“ bleibt möglich. Eine bindende Eignung wird nicht zugesagt.
- Pumpenwerte erscheinen nur, wenn die hydraulischen Werte berechnet wurden (Profil, Stoffwerte und widerspruchsfreie Angaben).
- Spätere Pumpenkennlinien (`pump_curve`) ersetzen die Auslegungsziele, ohne Optionspreise zu ändern.

Darstellung: In den Details jedes Modells die Druckstufen („P3, D3, IP3: ca. 2,5 bar“) mit Erläuterung; bei angegebenem Druck die passende Druckstufe in der Hauptansicht. Im Ausstattungsschritt zeigen gepflegte Optionen mit technischer Referenz `hydraulic_pump` bzw. `hydraulic_pump:<Variante>` (ohne Referenz: mit passendem Code) Auslegungsvolumenstrom und verfügbaren Differenzdruck, den Vergleich mit der Angabe, den Doppelpumpenhinweis und für frequenzgeregelte Pumpen die Erläuterung `SELECTION_EXPLAIN_VARIABLE_SPEED_PUMP` (über `_settings.selection.explanations.variable_speed_pump` überschreibbar). Eine als empfohlen gepflegte Pumpe, deren Druckstufe unter dem angegebenen Druck liegt, wird nicht als Empfehlung markiert. Zusammenfassung, E-Mail und Angebotsentwurf nennen Angabe und Vorschlag; gewählte Pumpenoptionen tragen den Auslegungsdruck ihrer Stufe. Der interne Druckverlust steht nur in der internen Nachweiszeile.

Annahmen im BERGCOLD-Profil (`missing_evidence`): D2/D3/D5 sind Doppelpumpen mit Reservepumpe derselben Stufe, IP3 ist eine frequenzgeregelte P3, alle Pumpen sind werkseitig montiert. Vor dem produktiven Import bestätigen oder korrigieren.

## Import und Zuordnung der 45 BERGCOLD-Maschinen

Einmalig je Mandant (Eigentümer der Produktauslegung), zuerst in einer Testumgebung:

1. Stoffwerte importieren (allgemein, ohne Zuordnung):

   ```sh
   php tools/technical-import.php --file=docs/fluid-properties-water-glycol.json --validate
   php tools/technical-import.php --file=docs/fluid-properties-water-glycol.json --socket=… --database=… --db-user=… --user=<Benutzer> --client=<Mandant> --write
   ```

2. Artikelnummern der 45 Maschinen (ARION, SIRIS, TIGRIS) als JSON-Array in `skus.json` ablegen – dieselbe Liste wie bei den Glykolprofilen – und eintragen:

   ```sh
   jq --slurpfile skus skus.json '.datasets[0].data.assignment.machine_skus = $skus[0]' docs/machine-hydraulic-design-bergcold.json > hydraulic-design.json
   php tools/technical-import.php --file=hydraulic-design.json --validate
   php tools/technical-import.php --file=hydraulic-design.json --socket=… --database=… --db-user=… --user=<Benutzer> --client=<Mandant> --write
   ```

3. Prüfen: In der internen „Neuen Auslegung“ zeigt eine Wasserauslegung Vor-/Rücklauf und Volumenströme; die Nachweiszeile nennt Profil und Stoffwerte mit Revision.

Ein identischer erneuter Import ändert nichts. Andere Spreizung oder neue Maschinen: neue Revision mit `"supersedes": {"dataset_key": "bergcold_hydraulic_design", "revision": <alt>}`. Gewählte Modelle mit dadurch geänderten Werten werden vor dem Absenden neu angezeigt; gespeicherte Anfragen behalten ihre Revision. Abschalten: aktuelle Revision zurückziehen.

## Formular

Ohne Formularänderung rechnet die Auslegung mit der Standardspreizung. Optional können Kunden unter „Erweiterte Betriebsbedingungen“ eine andere Spreizung, die Rücklauftemperatur oder einen bekannten Volumenstrom angeben. Die Zuordnung steht in `_settings.selection.hydraulics` (geprüft in `Shops_Model_FormConfig::bergcoldSettings`): Zahlenfelder ohne Pflicht und ohne Format, mit den Einheiten `K`, `°C`, `m³/h` und `bar`, im Schritt der Betriebsbedingungen oder davor, nicht zugleich für andere Eingaben verwendet. Jeder Schlüssel ist optional.

Vorschlag für Formular 865 (Produktivformular, in diesem Auftrag nicht geändert), im Schritt der Betriebsbedingungen nach den bestehenden Feldern:

```json
{"name": "erweitert", "type": "checkbox", "label": "Erweiterte Betriebsbedingungen angeben"},
{"name": "spreizung", "type": "number", "label": "Temperaturspreizung", "unit": "K", "depends_on": "erweitert", "depends_value": "1", "attribs": {"step": "any", "min": "1", "max": "20"}},
{"name": "ruecklauf", "type": "number", "label": "Rücklauftemperatur", "unit": "°C", "depends_on": "erweitert", "depends_value": "1", "attribs": {"step": "any"}},
{"name": "volumenstrom", "type": "number", "label": "Bekannter Volumenstrom", "unit": "m³/h", "depends_on": "erweitert", "depends_value": "1", "attribs": {"step": "any", "min": "0"}},
{"name": "differenzdruck", "type": "number", "label": "Externer Differenzdruck (Anlagenwiderstand)", "unit": "bar", "depends_on": "erweitert", "depends_value": "1", "attribs": {"step": "any", "min": "0"}}
```

```json
"hydraulics": {"spread_field": "spreizung", "return_field": "ruecklauf", "flow_field": "volumenstrom", "pressure_field": "differenzdruck"}
```

Im Formulareditor ergänzt der Vorschlag fehlende Felder genau in dieser Form, ordnet sie zu und listet die Änderung; bestehende zugeordnete Felder bleiben, die Zuordnung ist nur auf geprüfte Felder änderbar (siehe `docs/product-selection.md`).

Ein leeres Feld behält die Standardauslegung. Ist „Erweiterte Betriebsbedingungen“ nicht angehakt, werden die abhängigen Felder serverseitig verworfen (`Shops_Form_DynamicForm::getActiveValues`). Die interne „Neue Auslegung“ hat dieselben vier Angaben unter „Erweiterte Betriebsbedingungen“.

## Einstufung der Leistungsreserve

Rechnerisch passt jede Maschine, deren (ggf. glykolkorrigierte) Kälteleistung den Bedarf deckt; die Rangfolge (kleinste Reserve zuerst) bleibt unverändert. Zusätzlich stuft `Items_Service_BergcoldSelection` jede Maschine ein (`reserve` im Nachweis, Website-Hinweise):

- **Teillast** (`part_load`): Der Bedarfsvolumenstrom bei der Auslegungsspreizung liegt unter dem kleinsten Auslegungsvolumenstrom der Maschine (Höchstspreizung des Profils). Die Maschine ist deutlich größer als der Bedarf und arbeitet überwiegend in Teillast; bei BERGCOLD (5 K, 3–8 K) ab einer Leistung von etwa dem 1,6-Fachen des Bedarfs. Hinweis: „Diese Maschine ist deutlich größer als Ihr Bedarf und arbeitet überwiegend in Teillast.“
- **Knappe Reserve** (`tight`): nur mit `tight_reserve_below_percent` im Profil der Maschine. Hinweis: „Die Leistungsreserve ist knapp. …“

Es gibt keine allgemeine Mindestreserve und keine allgemeine Obergrenze. Für BERGCOLD ist kein Grenzwert für knappe Reserven hinterlegt; er ist eine Betreiberentscheidung (siehe [offene Herstellerdaten](product-selection.md#open-manufacturer-and-operator-data)). Teillastfähigkeit (Leistungsstufen, Mindestlast, Taktung) ist nicht als Herstellerdatum vorhanden und wird nicht bewertet.

## Darstellung und Nachweis

- **Website:** In der Hauptansicht jedes Modells der Auslegungsvolumenstrom. In den Details: Medium, Vor-/Rücklauf, Spreizung (mit „Standard“), Volumenstrom des Bedarfs bzw. bekannter Volumenstrom und Auslegungsbereich der Maschine. Kurze Erläuterungen zu Spreizung, Volumenstrom, Reserve, Verdichter-COP, Verdichteranzahl und Kältekreisläufen über kleine Info-Schaltflächen (Tastatur, Touch, ohne Pop-up; Texte übersetzbar und über `_settings.selection.explanations` überschreibbar). Hinweise nur bei Bedarf: widersprüchliche Angaben, außerhalb der Stoffdaten, Spreizung außerhalb des Auslegungsbereichs, hydraulische Anpassung nötig, Teillast, knappe Reserve. Profile, Revisionen, Massenströme und interne Gründe werden nicht öffentlich gezeigt.
- **Nachweis** (`hydraulics` in der Auswahl): Methode, Profil- und Stoffdatenidentität (Schlüssel, Revision, Prüfsumme), Zusammensetzung, Spreizung mit Herkunft und Bereich, Dichtebezug, Bedarf und Maschine mit Volumen- und Massenstrom, Auslegungsbereich und Hinweise. Teil der Auswahlprüfsumme; vom Browser gesendete Werte werden ignoriert, geänderte Angaben machen die Auswahl ungültig.
- **Intern, E-Mail und Angebotsentwurf:** Vor-/Rücklauf, Spreizung, Volumenströme und Anpassungshinweis in der Zusammenfassung; intern zusätzlich die Zeile „Hydraulische Grundlage“ mit Profil- und Stoffdatenrevision und Dichtebezug bzw. den Gründen, warum nichts berechnet wurde.

## Grenzen

- Auslegungswerte, keine Pumpenkennlinien, kein berechneter Druckverlust der Anlage und keine Netzberechnung. Der interne Druckverlust der Maschine ist eine Annahme (0,5 bar), kein Kennfeld. Pufferspeicher und Mindestwasserinhalt werden nicht berechnet.
- Der Mindestvolumenstrom des Verdampfers ist nicht hinterlegt; der Auslegungsbereich folgt nur aus der Spreizungsvorgabe.
- Stoffwerte reiner Glykole; Inhibitoren und Herstellerprodukte können abweichen.

## Prüfung

- `php tests/items/fluid-hydraulic-design.php`: CoolProp-Referenzen (Wasser 20 kW, ARION 22,85 kW, Ethylen-/Propylenglykol), vereinfachte Formel, Interpolation, Gefrierpunkte, Rücklauftemperatur, bekannter Volumenstrom, Widersprüche, Bereichsgrenzen, fehlende Grundlage, Vertrag; Pumpen P2/P3/P5 = 1,5/2,5/4,5 bar, Doppel- und frequenzgeregelte Pumpen ohne Verdopplung, Druckstufenvorschlag inkl. Grenzwerten, P6 nur über Daten, anderer interner Verlust, gelieferte BERGCOLD-Datei.
- `python3 tests/items/technical-data.py --php-only` (`selection-hydraulics-db.php`): Formulareinstellungen, Import, unveränderte Kälteauslegung und Rangfolge, je eine Abfrage für 45 Maschinen, öffentlich = intern = Stoffwerte, Kundenspreizung, Rücklauf, bekannter Volumenstrom, Widersprüche, Glykol ohne Doppelkorrektur, Pumpendruckstufen und Vorschlag, Teillast- und Knappheitseinstufung (nur mit Betreiberziel, ungültige Ziele abgelehnt), Ausstattungsschritt mit Pumpenzielen (keine Vorauswahl, unveränderte Preise und Prüfsumme), Nachweis und Prüfsumme, Zusammenfassung de/en, Profilrevision, Mehrdeutigkeit, synthetische und gesperrte Quellen, fremde Mandanten.
- `python3 tests/ui/inquiry-hydraulics.py`: Browserprüfung de/en, Desktop und Mobil.
