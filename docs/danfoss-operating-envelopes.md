# Danfoss R454B: konservative Betriebsgrenzen und abgeleitete Revisionen

## Herstellerbelege und Ablesung

Die folgenden Dateien wurden lokal vollständig gehasht. Die genannten Seiten wurden als gerenderte PDF-Seiten einschließlich Legenden und Achsen geprüft. Polygone sind bewusst nach innen versetzte, ganzzahlige **Te/Tc-Teilmengen** der Grafiken, keine behaupteten exakten OEM-Grenzwerte und keine Maschinenfreigabe. Geknickte Ober-/Unterkanten bleiben erhalten; es werden keine pauschalen Rechtecke eingesetzt. Bei den nicht tabellierten Schnittpunkten ist die grafische Ablesung ungefähr; die nach innen versetzten Endpunkte vermeiden eine Freigabe auf der unscharfen Hersteller-Strichkante. Außerhalb dieser Teilmengen wird nichts interpoliert oder extrapoliert.

| Dokument | Stand | Vollständiger PDF-SHA-256 |
| --- | --- | --- |
| `AB288965961751en-001701.pdf` | Januar 2025 | `508a2f644232d070bcbd8601e1a15cf4ceb154f3da654b6483f2f7dc89acc59d` |
| `AB470335763668en-000202.pdf` | Juni 2025 | `bf2d11822f7003536bf101602c25b303a70527286cd344df2f3dec52707d9578` |

Die Original-PDFs gehören nicht ins Repository. `DEWAWI_DANFOSS_ENVELOPE_DIR` bezeichnet das reale Verzeichnis mit genau diesen Dateinamen. Veränderte Dokumentbytes werden abgewiesen. Die Dateien sind Herstellerbelege, keine Erklärung über Rechte zur öffentlichen Verwertung.

## Exakte Modellzuordnung

Die 26 folgenden Coolselector-Modellidentitäten sind auch in den lokal vorhandenen Herstellerexporten enthalten. Es gibt keinen Artikel-ID-/SKU-Präfixfilter. Die Batch-Ermittlung muss ihre tatsächlichen Artikel ausschließlich aus validierten BERGCOLD-Zuordnungen beziehen. Ein unbekannter Ausführungssuffix wird nicht normalisiert oder erraten.

| Gruppe | Exakte `manufacturersku` | Grafik und verwendete Grenze |
| --- | --- | --- |
| HRH | HRH029U4, HRH032U4, HRH034U4, HRH038U4, HRH044U4, HRH051U4B, HRH054U4B | H/DCJ S. 32, oberste R454B-Grafik, restriktive gestrichelte SH11K-Kante |
| HLH/HLJ | HLH061T4B, HLH068T4B, HLJ072T4B, HLJ075T4B, HLJ083T4B | H/DCJ S. 33, **mittlere R454B-Grafik**, SH11K; obere R410A-Grafik nicht verwendet |
| DCJ | DCJ091T4B, DCJ106T4B, DCJ121T4B | H/DCJ S. 34, R454B-Grafik SH11K; S. 33 R410A-Grafik nicht verwendet |
| DSH090–105 | DSH090-4, DSH105-4 | DSH S. 19, Abb. 7, restriktive SH30K-Kante |
| DSH120–184 | DSH120-4, DSH140-4, DSH161-4, DSH184-4 | DSH S. 19, Abb. 8, SH30K |
| DSH240–600 | DSH240-4, DSH295-4, DSH381-4, DSH485-4, DSH600-4 | DSH S. 20, Abb. 9, SH30K; abweichende untere/rechte Schräge beibehalten |

HRH029U1 und HRH038U1 haben auf S. 32 eigene Diagramme und sind ausdrücklich nicht mit U4 austauschbar. Die HLH068T1-Ausnahme mit maximal 60 °C Tc betrifft nicht die hier aufgeführten T4B-Modelle. Die Ausführungs-/Evolutionsbezüge folgen zusätzlich H/DCJ S. 6, 14–17, 20 und der A/B-Tabelle S. 34. Bei DSH unterscheidet S. 8 R410A-only-Motorschutz und R454B-geeignete Ausführungen: die abgekürzte Exportidentität `DSH…-4` beweist keine vollständige reale Hardwarebestückung. Diese bleibt ein manueller technischer Prüfpunkt.

Die Umsetzung akzeptiert ausschließlich die vorhandenen 50-Hz-/2900-rpm-Kennlinien. Vorhandene elektrische Angaben müssen zu dreiphasigem Code 4 bei 380–415 V passen; fehlende Angaben werden nicht ergänzt. Die ursprünglichen Sättigungstemperaturbezüge, einschließlich `null`, bleiben erhalten. Maximal 150 °C Heißgastemperatur, Motorschutz, Spannungsbedingungen und Anlagenregelung bleiben gesonderte technische Anforderungen; ein Te/Tc-Polygon ersetzt diese Nachweise nicht.

Die SH11K-Grafiken werden nur für nachgewiesene Überhitzungen von 5 bis einschließlich 11 K verwendet, konservativ gegenüber der ebenfalls gezeigten SH5K-Kante. Bei DSH wird die restriktive SH30K-Kante für den dokumentierten Bereich 5–30 K verwendet (DSH S. 18; H/DCJ S. 31/36 zur allgemeinen Überhitzungsanforderung). RGT-Kennlinien oder andere Bedingungen werden nicht automatisch übersetzt.

**Konkrete Beleglücke:** Die fünf lokal vorhandenen HRH029/032/034/038/044-Standarddatensätze nennen 11,1 K und ursprünglich R410A; die bereits bestehende R454B-Planungszuordnung wird unverändert mitgeführt. Die ausgewählten Bedingungen nennen 8 K. Eine SH11K-Kante wird nicht auf 11,1 K extrapoliert. Diese fünf Standarddatensätze behalten daher ihre fehlende Betriebsgrenze und einen ausdrücklichen Prüfhinweis; die passenden ausgewählten 8-K-Datensätze können ein Polygon erhalten. Es sind 26 ausgewählte Zuordnungen und insgesamt 47 von 52 Bedingungssätzen abgedeckt, keine pauschale Freigabe aller 52 Datensätze. Die allgemeine Angabe 5–30 K ersetzt keine gezeichnete höhere SH-Grenzkurve.

## Nachprüfbare konservative Koordinaten

Alle Paare sind `(Te °C, Tc °C)`. Die technischen Definitionen liegen in `application/modules/items/configs/danfoss-envelopes.json`; `source_locator` nennt Dokument, Stand, Seite und Grafik.

| Gruppe | Polygonpunkte in Umlaufrichtung |
| --- | --- |
| HRH | (-24,28), (11,28), (11,64), (7,64) |
| HLH/HLJ | (-26,28), (11,28), (11,67), (6,67) |
| DCJ | (-26,20), (4,20), (20,36), (20,59), (12,64), (2,64), (-26,33) |
| DSH090–105 | (-27,11), (4,11), (24,31), (24,54), (14,67), (10,67), (-27,24) |
| DSH120–184 | (-27,11), (4,11), (24,31), (24,56), (14,67), (10,67), (-27,30) |
| DSH240–600 | (-27,11), (-1,11), (14,26), (24,41), (24,64), (14,67), (11,67), (-27,29) |

`php tests/items/danfoss-envelope.php` prüft alle sechs Gruppen, alle 26 Modellidentitäten, Geometrie, Innen-/Außen-/Randpunkte und unpassende Ausführungen/Bedingungen. Es verwendet synthetische Koeffizienten. Ein erfolgreiches Polygonergebnis ist weiterhin eine vorläufige mathematische Referenz und keine Garantie nutzbarer Maschinenleistung.
