# Produktauslegung: Hydraulische Auslegung

## Überblick

Die Kälteauslegung (`compressor_polynomial_cooling`, BERGCOLD-Vergleich) ergänzt jede berechnete Maschine um hydraulische Auslegungswerte: Vor- und Rücklauftemperatur, Temperaturspreizung, Volumenstrom des Bedarfs und Auslegungsvolumenstrom der Maschine. Grundlage sind zwei zentrale, getrennt gepflegte Datensätze:

- **Stoffwerte** (`fluid_properties`): Dichte, spezifische Wärmekapazität, Viskosität und Gefrierpunkt von Wasser und Wasser-Glykol, temperatur- und konzentrationsabhängig. Allgemeine Daten, keine Maschinenfaktoren.
- **Hydraulisches Auslegungsprofil** (`machine_hydraulic_design`): Standard-, Mindest- und Höchstspreizung, einmal mehreren Maschinen zugeordnet.

Die Spreizung ändert weder die Kälteleistung noch Bedarfsfilter, Reserve oder Rangfolge. Die Glykolkorrektur der Kälteleistung (siehe [Glykol und erweiterte Bedingungen](sizing-fluid-conditions.md)) wird nicht ein zweites Mal angewendet: Volumenströme kommen ausschließlich aus Leistung und Stoffwerten. Fehlen Profil oder Stoffwerte, bleibt die Maschine wählbar; es werden nur keine hydraulischen Werte angezeigt.

## Rechenweg

`Items_Service_FluidHydraulics::design()` (Methode `hydraulic_design_targets_v1`), aufgerufen in `Items_Service_BergcoldSelection::describe()` für interne und öffentliche Auslegung:

1. Vorlauf `T_VL` = Austrittstemperatur des Kaltwassers aus dem Formular.
2. Spreizung des Kunden: ausdrücklich angegebene Spreizung, `T_RL − T_VL` aus einer Rücklauftemperatur oder aus einem bekannten Volumenstrom zurückgerechnet. Mehrere Angaben müssen auf 0,1 K übereinstimmen, sonst Hinweis „widersprüchlich“. Ohne Angabe gilt die Standardspreizung des Profils.
3. Massenstrom über die Enthalpie: `ṁ = Q / (h(T_RL) − h(T_VL))`, `h` = Integral von `cp` aus den Stoffwerten.
4. Volumenstrom `V = 3600 · ṁ / ρ(T_VL)` in m³/h. **Dichtebezug: Vorlauftemperatur** (Austritt der Maschine). Ein bekannter Volumenstrom des Kunden wird ebenfalls bei Vorlauftemperatur gelesen.
5. Zwei Volumenströme:
   - **Bedarf:** geforderte Kälteleistung bei Kundenspreizung (oder bekannter Volumenstrom).
   - **Maschine (Auslegungswert):** berechnete, bei Glykol bereits korrigierte Kälteleistung der Maschine bei der Kundenspreizung, begrenzt auf den Bereich des Profils (z. B. 2 K → 3 K).
6. Auslegungsbereich der Maschine: Volumenstrom bei Höchst- bis Mindestspreizung. Liegt der Bedarf außerhalb, bleibt das Modell anfragbar, mit dem Hinweis, dass eine hydraulische Anpassung (z. B. Bypass oder hydraulische Entkopplung) nötig sein kann. Ein Bypass wird nicht als Lösung unterstellt.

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
| `missing_evidence` | offene Nachweise |

Eine Maschine darf nur in einem aktuellen Profil stehen; mehrere Treffer sind mehrdeutig und liefern keine Werte. Baureihenspezifische Werte: eigenes Profil mit anderem `dataset_key` und nur den Artikeln dieser Baureihe (die Artikel aus dem allgemeinen Profil entfernen). Die Spreizung ist eine Auslegungsvorgabe und unabhängig von der Grädigkeit des Verdampfers.

Datei für BERGCOLD: [`machine-hydraulic-design-bergcold.json`](machine-hydraulic-design-bergcold.json) (Standard 5 K, Bereich 3–8 K). Quelle ist die Vorgabe [`hydraulic-design-targets-2026-12-14.txt`](hydraulic-design-targets-2026-12-14.txt) mit ihrer SHA-256-Prüfsumme.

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

Ohne Formularänderung rechnet die Auslegung mit der Standardspreizung. Optional können Kunden unter „Erweiterte Betriebsbedingungen“ eine andere Spreizung, die Rücklauftemperatur oder einen bekannten Volumenstrom angeben. Die Zuordnung steht in `_settings.selection.hydraulics` (geprüft in `Shops_Model_FormConfig::bergcoldSettings`): Zahlenfelder ohne Pflicht und ohne Format, mit den Einheiten `K`, `°C` und `m³/h`, im Schritt der Betriebsbedingungen oder davor, nicht zugleich für andere Eingaben verwendet. Jeder Schlüssel ist optional.

Vorschlag für Formular 865 (Produktivformular, in diesem Auftrag nicht geändert), im Schritt der Betriebsbedingungen nach den bestehenden Feldern:

```json
{"name": "erweitert", "type": "checkbox", "label": "Erweiterte Betriebsbedingungen angeben"},
{"name": "spreizung", "type": "number", "label": "Temperaturspreizung", "unit": "K", "depends_on": "erweitert", "depends_value": "1", "attribs": {"step": "any", "min": "1", "max": "20"}},
{"name": "ruecklauf", "type": "number", "label": "Rücklauftemperatur", "unit": "°C", "depends_on": "erweitert", "depends_value": "1", "attribs": {"step": "any"}},
{"name": "volumenstrom", "type": "number", "label": "Bekannter Volumenstrom", "unit": "m³/h", "depends_on": "erweitert", "depends_value": "1", "attribs": {"step": "any", "min": "0"}}
```

```json
"hydraulics": {"spread_field": "spreizung", "return_field": "ruecklauf", "flow_field": "volumenstrom"}
```

Ein leeres Feld behält die Standardauslegung. Ist „Erweiterte Betriebsbedingungen“ nicht angehakt, werden die abhängigen Felder serverseitig verworfen (`Shops_Form_DynamicForm::getActiveValues`). Die interne „Neue Auslegung“ hat dieselben drei Angaben unter „Erweiterte Betriebsbedingungen“.

## Darstellung und Nachweis

- **Website:** In der Hauptansicht jedes Modells der Auslegungsvolumenstrom. In den Details: Medium, Vor-/Rücklauf, Spreizung (mit „Standard“), Volumenstrom des Bedarfs bzw. bekannter Volumenstrom und Auslegungsbereich der Maschine. Kurze Erläuterungen zu Spreizung, Volumenstrom, Reserve, Verdichter-COP, Verdichteranzahl und Kältekreisläufen über kleine Info-Schaltflächen (Tastatur, Touch, ohne Pop-up; Texte übersetzbar und über `_settings.selection.explanations` überschreibbar). Hinweise nur bei Bedarf: widersprüchliche Angaben, außerhalb der Stoffdaten, Spreizung außerhalb des Auslegungsbereichs, hydraulische Anpassung nötig. Profile, Revisionen, Massenströme und interne Gründe werden nicht öffentlich gezeigt.
- **Nachweis** (`hydraulics` in der Auswahl): Methode, Profil- und Stoffdatenidentität (Schlüssel, Revision, Prüfsumme), Zusammensetzung, Spreizung mit Herkunft und Bereich, Dichtebezug, Bedarf und Maschine mit Volumen- und Massenstrom, Auslegungsbereich und Hinweise. Teil der Auswahlprüfsumme; vom Browser gesendete Werte werden ignoriert, geänderte Angaben machen die Auswahl ungültig.
- **Intern, E-Mail und Angebotsentwurf:** Vor-/Rücklauf, Spreizung, Volumenströme und Anpassungshinweis in der Zusammenfassung; intern zusätzlich die Zeile „Hydraulische Grundlage“ mit Profil- und Stoffdatenrevision und Dichtebezug bzw. den Gründen, warum nichts berechnet wurde.

## Grenzen

- Auslegungswerte, keine Pumpenkennlinien, kein Druckverlust der Anlage und keine Netzberechnung. Pufferspeicher und Mindestwasserinhalt werden nicht berechnet.
- Der Mindestvolumenstrom des Verdampfers ist nicht hinterlegt; der Auslegungsbereich folgt nur aus der Spreizungsvorgabe.
- Stoffwerte reiner Glykole; Inhibitoren und Herstellerprodukte können abweichen.

## Prüfung

- `php tests/items/fluid-hydraulic-design.php`: CoolProp-Referenzen (Wasser 20 kW, ARION 22,85 kW, Ethylen-/Propylenglykol), vereinfachte Formel, Interpolation, Gefrierpunkte, Rücklauftemperatur, bekannter Volumenstrom, Widersprüche, Bereichsgrenzen, fehlende Grundlage, Vertrag.
- `python3 tests/items/technical-data.py --php-only` (`selection-hydraulics-db.php`): Formulareinstellungen, Import, unveränderte Kälteauslegung und Rangfolge, je eine Abfrage für 45 Maschinen, öffentlich = intern = Stoffwerte, Kundenspreizung, Rücklauf, bekannter Volumenstrom, Widersprüche, Glykol ohne Doppelkorrektur, Nachweis und Prüfsumme, Zusammenfassung de/en, Profilrevision, Mehrdeutigkeit, synthetische und gesperrte Quellen, fremde Mandanten.
- `python3 tests/ui/inquiry-hydraulics.py`: Browserprüfung de/en, Desktop und Mobil.
