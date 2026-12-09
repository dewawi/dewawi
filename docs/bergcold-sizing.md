# BERGCOLD-Leistungsfindung mit festen Temperaturannäherungen

## Implementierter Umfang

Der private Diensteinstieg ist `Items_Service_TechnicalDataset::evaluateBergcold($catalog, $request, $mode)`. Er liest vorhandene Artikel und technische Revisionen. Er importiert, aktiviert oder verändert keine Artikel, Dateien, Revisionen, Freigaben oder Belege. Die spätere opt-in-Anfrageintegration, der private Modellvergleich und die bewusste Speicherung einer Auswahl sind in [bergcold-inquiry.md](bergcold-inquiry.md) beschrieben. Bestehende ERP-Berechnungen verwenden weiterhin ihre bisherigen Verfahren.

`Items_Service_Bergcold` bildet ausschließlich den Kühlbetrieb mit `Te = water_outlet_degC - 5` und `Tc = ambient_degC + 15` ab. Die Annäherungen können nicht überschrieben werden. Jeder im gewählten Katalogeintrag aufgeführte Verdichter ist eine aktive physische Instanz. Teilbestückungen benötigen eigene, belegte Stufeneinträge; es gibt keine implizite Vollast- oder Stufenauswahl.

Die Einzelberechnung verwendet unverändert D3 (`CompressorPolynomial`, einschließlich Kennlinienbedingungen und Einsatzgrenzen). Die Summierung verwendet die vorhandene `MachineStage::aggregate()`-Funktion, die dafür jetzt öffentlich aufrufbar ist. Kälteleistung und Leistungsaufnahme werden in kW summiert. Der Maschinen-Verdichter-COP ist `Summe Kälteleistung / Summe Verdichterleistungsaufnahme`, kein Mittelwert der Einzel-COPs. Eine fehlende oder ungültige Einzelberechnung verhindert vollständige Summen. Die bestehenden Prüfungen auf übereinstimmende Kältemittel, Temperaturbezüge und Kennlinienbedingungen bleiben erhalten. Nur für ausdrückliche mathematische D3-Referenzen darf die gemeinsame Kennlinienbasis unvollständig sein; dies wird als `incomplete_curve_basis_mathematical_reference_only` ausgewiesen. Die bisherigen Maschinenrechner verwenden unverändert die strenge Voreinstellung.

Die Ergebnisse sind Verdichterbeiträge unter den festen Temperaturannahmen. Sie sind keine freigegebene nutzbare Maschinenkälteleistung und enthalten keine Hilfsenergien. `eligible` bleibt immer `false`, `technical_machine_status` bleibt `not_released`, `useful_machine_cooling_capacity.value` bleibt `null`. Auch gültige freigegebene Verdichterpunkte bewirken keine Maschinenfreigabe. Vorhandene Maschinen-, Angebots- und Anfragefreigaben werden nicht verändert. Zusätzliche Verdampfer-, Verflüssiger- oder Expansionsorganmodelle sind nicht erforderlich und wurden nicht ergänzt.

## Zuordnungskatalog

Der niedrige Berechnungsvertrag verwendet ein explizites, überprüfbares Katalogobjekt. Neue interne Auslegungen erzeugen dieses Objekt aus den [vorhandenen Artikelattributen und aktiven Archiven](bergcold-attributes.md); manuell gepflegte Zuordnungsdateien sind intern nicht mehr erforderlich. Die getrennte Website-Publikation behält ihren ausdrücklich gehashten Dateikatalog. Der Artikelabgleich nutzt den vorhandenen mandantengebundenen SKU-Resolver aus `CsvImport`, ausschließlich lesend innerhalb der bestehenden technischen Transaktion und Mandantensperre.

Der Katalog ist ein `stdClass` mit geschlossenem Feldvertrag:

| Feld | Inhalt |
| --- | --- |
| `format` | `dewawi-bergcold-assignments` |
| `format_version` | Integer `1` |
| `ownerid` | Tatsächlicher Eigentümer des Artikelmoduls; keine vorbelegte Mandanten-ID |
| `catalog_key`, `revision` | Prüfbare Katalogkennung und positive ganzzahlige Revision |
| `source` | Bestehender technischer Quellenvertrag: `filename`, `sha256`, `locator` oder `sheet`; optional dessen weitere vorhandene Quellenfelder |
| `machines` | Liste mit höchstens 100 Maschinen-/Stufeneinträgen |

Jeder Maschineneintrag enthält `sku`, `manufacturersku`, `stage_key`, `source_locator` und `compressors`. Optional sind `circuit_count` und `circuit_source_locator` gemeinsam erlaubt; ohne Beleg wird keine Kreiszahl angezeigt. Das Paar `sku` / `stage_key` muss eindeutig sein. Die angegebene Artikelnummer und Herstellerartikelnummer müssen exakt einem aktiven Artikel des berechtigten Artikeleigentümers entsprechen. Basisartikel und Varianten werden nicht automatisch gegeneinander ausgetauscht.

Jeder Eintrag in `compressors` enthält genau:

| Feld | Inhalt |
| --- | --- |
| `instance_key` | Innerhalb der Maschinenstufe eindeutige physische Instanz |
| `sku`, `manufacturersku` | Exakte Artikelnummer und Herstellerartikelnummer des Verdichters |
| `polynomial` | Objekt mit `dataset_key`, positiver `revision`, `sha256` des gespeicherten unveränderlichen technischen Payloads |
| `condition_set` | Exakter gespeicherter Kennliniensatz; beim Danfoss-Adapter ist dies der Quellblattname, z. B. `Standardbedingungen` / `Ausgewählte Bedingungen` oder `Standard conditions` / `Selected conditions` |
| `source_locator` | Belegstelle für diese konkrete Bestückung |

Eine Stufe enthält 1 bis 100 Instanzen. Gleiche Verdichterartikel dürfen mehrfach mit verschiedenen Instanzkennungen vorkommen. Es gibt keine geschätzten Mengen. Bei zwei Verdichtern werden zwei Instanzen angegeben. Der technische Datensatz muss zum Artikelmodell passen; vorhandene technische Dateibindungen müssen ebenfalls auf genau diesen Artikel zeigen. Datensatzkennung, Revision und SHA-256 werden geprüft; weder die neueste noch eine aktive Revision wird stillschweigend gewählt. Der Danfoss-Adapter verwendet `standard` / `selected` als Endung der Datensatzkennung, speichert aber den Blattnamen als `condition_set`. Beide Katalogangaben sind deshalb aus der tatsächlich gespeicherten Revision zu übernehmen; keine Übersetzung oder automatische Austauschregel wird angewendet. Die rein synthetischen Fixtures verwenden dagegen die Satznamen `standard` / `selected`.

Quellenhash und Katalogrevision dokumentieren die bereitgestellte Zuordnung. Der Dienst gibt zusätzlich den Hash des normalisierten vollständigen Katalogs zurück. Diese Herkunftsnachweise ersetzen keine technische Freigabe und bestätigen nicht automatisch den Inhalt eines externen Quelldokuments. Ein produktiver Aufrufer muss den fachlich geprüften Katalog bereitstellen; keine frei bearbeitbare Shop-Eingabe daraus machen.

## Aufruf und Berechtigungen

```php
$catalog = Items_Service_TechnicalJson::decode($reviewedCatalogJson);
$request = (object)[
    'machine_sku' => $machineSku,
    'stage_key' => $stageKey,
    'operating_mode' => 'cooling',
    'water_outlet_degC' => '10',
    'ambient_degC' => '35'
];
$result = (new Items_Service_TechnicalDataset())->evaluateBergcold($catalog, $request, 'mathematical_reference');
```

Temperaturen werden wie bei D3 als Dezimaltext oder Integer übergeben, einschließlich wissenschaftlicher Schreibweise. Nicht endliche Werte, Temperaturen am/unter dem absoluten Nullpunkt, ungültige abgeleitete Verdichtertemperaturen und `Te >= Tc` werden abgewiesen. Eingaben, deren Dezimalwert bereits beim Übergang zu binary64 sichtbar verändert würde, werden ausdrücklich abgewiesen. Die Annäherungsrechnung selbst verwendet binary64 wie der vorhandene D3-Rechenkern; keine höhere numerische Genauigkeit wird behauptet.

`technical` ist der Standardmodus. Er benötigt die vorhandenen Rechte `items/item/view` und `items/technicaldataset/view`. Zusätzlich muss `compressor_contexts` im Request für jede aktive Instanz die tatsächlichen Betriebsbedingungen enthalten. Ein Kontext folgt dem bestehenden D3-Vertrag: `manufacturer_name`, `manufacturer_revision`, `model`, `refrigerant`, `conditions`, `temperature_basis`, `electrical`. Er wird gegen die Kennlinie geprüft und nicht aus ihr als Maschinenzustand angenommen. Ohne Freigabe, vollständige Einsatzgrenzen oder passenden Kontext liefert D3 keine technische Berechnung. Der BERGCOLD-Dienst bleibt auch bei gültigen Verdichterpunkten auf `review_required`/`not_released`.

`mathematical_reference` benötigt zusätzlich `items/technicaldataset/import` und `items/item/edit`, entsprechend dem bisherigen D3-Zugriff. Der Modus kann mathematische Referenzwerte aus Entwürfen und bei fehlenden Einsatzgrenzen liefern; Gründe wie `revision_not_approved`, `operating_envelope_missing` und `mathematical_reference_only` bleiben sichtbar. Der vorhandene Danfoss-Adapter lässt beispielsweise Temperaturbezüge und elektrische Ausführung ausdrücklich unbekannt. Sind die Basisangaben aller beteiligten Kennlinien identisch, dürfen auch solche Werte rein mathematisch summiert werden; ihre technische Kompatibilität bleibt ungeprüft und wird bei unvollständiger Summenbasis ausdrücklich markiert. Unterschiedliche Basisangaben werden weiterhin nicht gemischt. Ein optional übergebener Kontext muss trotzdem zur Kennlinie passen. Bekannte überschrittene Einsatzgrenzen und zurückgezogene Kennlinien liefern auch in diesem Modus keine Werte. Die Berechnung bleibt rein lesend, obwohl dieser Modus die bestehenden Importrechte voraussetzt.

Der aktuelle Benutzer muss authentifiziert und aktiv sein. Kataloge sind an den tatsächlichen Artikeleigentümer gebunden. Berechtigte Eltern-Kind-Freigaben des Artikelmoduls bleiben möglich; andere Mandanten, nicht freigegebene Kindbestände und Site-Kontexte sind gesperrt. Es wurden keine Berechtigungen oder SaaS-Funktionen erweitert.

## Fehler und Ergebnisinterpretation

- Fehlender Maschinen-/Stufeneintrag, leere Bestückung, doppelte Instanz oder doppelte Zuordnung: explizite Ausnahme, keine Auswahlheuristik.
- Fehlende, gelöschte oder mehrdeutige Artikel, fremde Artikel, geänderte Herstellerartikelnummer oder falsche Dateibindung: explizite Ausnahme.
- Fehlende Kennlinie, falsche Revision, falscher Hash oder anderer Kennliniensatz: explizite Ausnahme, kein Rückgriff auf andere Kennlinien und keine Teilsumme.
- Unbekannter Betriebsmodus oder ungültige Temperaturen: `InvalidArgumentException`.
- Fehlende Freigabe, fehlende Einsatzgrenzen, unpassender Betriebszustand, nichtphysikalische Ergebnisse oder inkompatible Summenbasis: D3-/Summendiagnosen in `reasons`, `violations` und den Einzelresultaten; nicht vollständige Summen bleiben `null`.
- Bekannte Einsatzgrenzenüberschreitung oder widersprüchlicher Kontext: `unsuitable`. Fehlende Nachweise oder fehlender Kontext: `review_required`.

Unter `compressors[instance_key].evaluation` stehen die ursprünglichen D3-Einzelresultate einschließlich Quellen-, Revisions-, Freigabe- und Grenznachweisen. `compressor_sums` enthält die Summen und den daraus gebildeten COP. Die vorhandene Summierungsfunktion führt optionale Größen nur nach ihren bisherigen Regeln zusammen; Strom und Austrittstemperaturen werden nicht als Maschinenwerte summiert.

## Lokaler Nachweis und produktiv offene Daten

`tests/items/fixtures/bergcold.php` erzeugt ausschließlich synthetische Artikelzuordnungen und Kennlinien. Die Referenz bei Wasseraustritt 10 °C und Umgebung 35 °C ergibt Te = 5 °C, Tc = 50 °C. Zwei verschiedene synthetische Verdichter liefern 10,5 + 20,5 = 31 kW und 2,5 + 5,5 = 8 kW; der Verdichter-COP beträgt 3,875. Das sind keine BERGCOLD-Produktdaten.

Die neuen DB-Prüfungen laufen über `python3 tests/items/technical-data.py` mit dessen temporärer MariaDB, `--skip-networking` und ausschließlich synthetischen Daten. Sie prüfen Einzel- und Mehrverdichterbetrieb, Verhältnis der Summen, explizite Kennliniensätze, Fehlerfälle, D3-Freigabesemantik, Mandanten-/Rechtegrenzen und unveränderte Artikel-/Belegdaten. D3- und Maschinenstufenregressionen laufen zusätzlich mit `php tests/items/compressor-polynomial.php` und `php tests/items/machine-stage.php`.

Die produktiven 26 Verdichterartikel, 52 Polynomdatensätze und 55 Maschinenartikel wurden nicht eingesehen oder lokal vorausgesetzt. Weder die produktive Datenbank noch produktive Artikeldateien wurden verwendet. Die im Auftrag genannten Produktiv-IDs sind keine Codekonstanten und keine Grundlage der Fixtures. Ein produktiver Datenabgleich ist weiterhin offen.

Für eine spätere produktive Verwendung sind erforderlich:

1. Vom Datenverantwortlichen belegte Zuordnungen je konkretem Maschinenartikel/Variante und aktiver Stufe: Verdichterartikel und jede physische Instanz, mit Quellenbelegen. Keine Bestückung aus Modellnamen oder Leistungsklassen ableiten.
2. Tatsächliche Artikelnummern und Herstellerartikelnummern sowie der berechtigte Artikeleigentümer für den Katalog.
3. Exakte vorhandene Kennliniensatzkennungen (`standard`/`selected`), Revisionen und Payload-Hashes im technischen Bestand; gegebenenfalls vorhandene Artikeldateibindungen prüfen. Es erfolgt kein automatischer Import.
4. Für technische Verdichterpunkte: nachgewiesene Betriebsbedingungen, Temperaturbezüge, elektrische Ausführung, Einsatzgrenzen und bestehende technische Freigaben. Fehlende Daten bleiben Freigabesperren.
5. Gesonderte fachliche Prüfung mit realen Daten. Eine technische Freigabe der gesamten Maschinenleistung ist durch diese Annäherungsfunktion nicht implementiert und muss über die dafür vorgesehenen bestehenden Freigabeverfahren erfolgen.

Keine Migration, Versionsänderung, automatische Revisionserzeugung oder manuelle Datenbanknacharbeit ist Bestandteil dieser Implementierung. Die vorhandene technische Infrastruktur muss installiert sein. Kein Push, kein Deployment, keine Produktivänderung.
