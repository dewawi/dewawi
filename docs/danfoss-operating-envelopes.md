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

## Unveränderliche Ableitung im bestehenden Archivdienst

`TechnicalFiles::envelopePreview()` prüft die ausdrücklich aktive Referenz, Archiv-/Original-XLS-Hash, beide registrierten Datensatzbindungen, Zustände, genaues Modell und die Hersteller-PDFs. Die Vorschau zeigt den nächsten freien Revisionsstand aus Archivverzeichnis **und** technischer Registrierung. Bereits passend erzeugte Archive werden zum Wiederaufnehmen erkannt. Unvollständige oder widersprüchliche Archive werden nicht repariert oder überschrieben.

`createEnvelope()` übernimmt die Archivdaten und die ursprünglichen XLS-Bytes unverändert. Es ergänzt ausschließlich passende `data.operating_envelope`-Polygone und Herstellerbelege in `sources`. Alle Bedingungssätze behalten ihre ursprünglichen Daten; nur Revisionsnummer und `supersedes` verweisen auf die neue Revision bzw. ihren Vorgänger. Die fünf unbewiesenen HRH-Standardpolygone werden nicht ergänzt. `derivation` im bestehenden `data.json` hält Elternreferenz, Definitionenhash, Hash der unveränderten Polynomdaten und die vollständige Änderungsliste fest. Die Leseprüfung rekonstruiert daraus den erlaubten Nachfolger und verweigert jede andere Änderung. Elternketten sind auf 16 Ebenen begrenzt.

Die Dateien bleiben im bestehenden `technical/rN`-Archiv mit `source.xls`, `data.json` und `sha256`. Neue Archive werden unter Dateilock über die vorhandene temporäre Veröffentlichung geschrieben und schreibgeschützt. Historische Archive und SQL-Revisionszeilen bleiben unangetastet. Neue Datensätze werden über das bestehende `TechnicalDataset::importJson()` registriert und bleiben `draft`. `activateEnvelope()` ist eine getrennte Operation; sie verlangt weiterhin dieselbe geprüfte Quelle und einen erfolgreich registrierten, nicht zurückgezogenen Nachfolger. Der technische Mandantenlock schützt die einzelne Datei-/Registrierungsoperation, ohne eine fiktive gemeinsame Datei-/SQL-Transaktion zu behaupten.

Scheitert die Registrierung nach einer Dateierstellung, bleibt das belegbare neue Archiv erhalten und wird als `registration_failed` mit Referenz gemeldet. Ein erneuter Erstellungsaufruf verwendet genau dieses Archiv und die idempotente Registrierung. Es entsteht keine zusätzliche Revision und keine automatische Aktivierung. Eine zwischenzeitlich geänderte aktive Quelle oder geänderte Belege erfordern eine neue Vorschau.

Die beiden PDF-Originale werden einmal in dem geschützten, dauerhaft bereitzuhaltenden Dokumentverzeichnis aufbewahrt und bei der Ableitung sowie beim Lesen des Nachfolgers gehasht. Sie werden nicht 26-mal kopiert und nicht als angeblich unveränderter XLS-Import ausgegeben. Die neuen Archivdaten binden ihre genaue PDF-Identität über `sources` und `derivation`. Ein fehlender/veränderter Beleg sperrt den Nachfolger; r1 bleibt unabhängig von später hinzugefügten PDF-Belegen lesbar. Die Dateinamen dürfen nicht durch neue Dokumentstände mit anderen Bytes ersetzt werden.

Die vorhandenen Rechen-/XLS-Dateigrenzen bleiben bestehen. Für die beiden vollständigen PDF-Belege gibt es eine eigene Grenze von 8 MiB je Dokument, weil die Originaldateien 7.755.993 bzw. 6.546.307 Bytes groß sind. Im öffentlichen Vergleich zählen sie **einmal pro unterschiedlichem Dokumentpfad** zum unveränderten gemeinsamen 16-MiB-Dateibudget. Die Prüfsummen werden am Ende des Berechnungs-/Speichervorgangs erneut kontrolliert. Es werden keine Kandidaten still übersprungen, um ein erschöpftes Dateibudget zu verdecken.

Lokaler Integrationstest mit ausschließlich synthetischen Artikeln/XLS-Archiven und den bereitgestellten Herstellerbelegen:

```sh
DEWAWI_DANFOSS_ENVELOPE_DIR=/path/to/identified/pdfs python3 tests/items/technical-data.py --envelope-revisions-only
```

Dieser Test verwendet eine eigene temporäre Datenbank und eigene Kopien der PDF-Belege. Er prüft 26 Nachfolger, alle 52 Bedingungssätze, exakte C0–C9-Erhaltung, unveränderte r1-/XLS-Bytes, explizite Aktivierung, Wiederholungen, falsche Modelle/Rechte/Mandanten, Eltern-Kind-Freigaben, manipulierte Elternarchive/PDFs und konkurrierende Dateisperren/Mandantenlocks. Ohne die beiden identifizierten PDFs kann dieser zusätzliche lokale Integrationstest nicht laufen; die datenbankfreien Geometrieprüfungen benötigen sie nicht.

## Eine Stapelvorschau, Erstellung und getrennte Aktivierung

Der bestehende technische Artikeldialog enthält **Danfoss-Betriebsgrenzen als Stapelrevision**. Ein beliebiger berechtigter Artikel desselben Item-Owners dient als Einstieg; es werden die Verdichter **aller gültigen, ausdrücklich markierten BERGCOLD-Maschinen** dieses Owners ermittelt. Die Anzahl 26 ist kein Codefilter. Ausgeschlossene Maschinen werden mit Ablehnungsgrund gezeigt. Es gelten dieselben privaten Artikel-/Technikrechte wie beim bisherigen XLS-Import (`item/view`, `item/edit`, `technicaldataset/view`, `technicaldataset/import`), einschließlich berechtigter Eltern-Kind-Freigaben. Gäste und Site-Kontexte bleiben ausgeschlossen.

Nach separat autorisierter Bereitstellung der realen Daten und der beiden geschützten PDFs sind die Bedienungsschritte:

1. **Technische Artikeldaten → Quellen und Revisionen laden / aktualisieren → Danfoss-Betriebsgrenzen als Stapelrevision → Gemeinsame Vorschau laden.** SKU/Herstellermodell, aktive Basis, Zielrevision, beide Bedingungssätze, genaue PDF-/Seitenbelege und Hashes, unveränderte Polynomdaten sowie sämtliche Warnungen prüfen. Die Vorschau ist lesend und für diesen Benutzer/Owner 15 Minuten gültig.
2. Erstellung ausdrücklich mit dem ersten Kontrollkästchen bestätigen und **Geprüfte Revisionen erstellen / fortsetzen** einmal absenden. Der Aufruf bearbeitet alle geeigneten Verdichter. Pro Artikel werden registriert/noch nicht aktiv, fehlgeschlagen oder gesperrt und die Gesamtzahlen ausgewiesen. Es wird keine Aktivierung daraus abgeleitet.
3. Die Ergebnisse prüfen, dann das **zweite**, getrennte Kontrollkästchen bestätigen und **Erstellte Revisionen aktivieren** einmal absenden. Nur nachweislich erfolgreich registrierte Zielrevisionen dieses Plans dürfen aktiviert werden. Veraltete öffentliche Attributsnapshots werden dadurch gesperrt; dies veröffentlicht keine neue Website-Leistung.

Bei einem Teilfehler bleiben erfolgreiche Archive und ihre Referenzen erhalten. **Erstellung / fortsetzen** verwendet dieselben Archive und registriert idempotent nach; anschließend kann die separate Aktivierung wiederholt werden. Ein vor Erstellen abgesetzter Aktivierungsaufruf erzeugt keine Archive. Nach Ablauf, CSV-Reimport, Änderung von Quelle, Modell, Attributen oder aktiver Referenz muss die Vorschau erneuert werden. Nach einer neuen Vorschau ist der Erstellungs-/Registrierungsschritt erneut erforderlich, auch für bereits vorhandene Archive. Er erzeugt keine Duplikate. Bereits passend ergänzte aktive Revisionen werden als aktiv gemeldet und erhalten keine weitere Revision. Gleichzeitige unvereinbare Artikel-/Mandantenoperationen liefern einen Konflikt statt Überschreiben. Es gibt keine gemeinsame Alles-oder-nichts-Transaktion für alle 26 Artikel.

Ab `r1` ist das Ziel normalerweise `r2`; existieren weitere Datei- oder registrierte Revisionen, wird die nächste freie Nummer gewählt. Die Originalquelle bleibt das unveränderte XLS. Zusätzliche PDF-Quellen, Polygone und `derivation` erklären die Ergänzung ausdrücklich. Weder Koeffizienten, Dezimalgenauigkeit, Temperaturbezüge, Kältemittel-Planungsanmerkungen noch Betriebsbedingungen werden dabei korrigiert oder ergänzt. Ein expliziter unbekannter elektrischer Ausführungscode wird abgewiesen; fehlende Ausführung bleibt als fehlender Nachweis erkennbar.

## Lokaler Gesamtumfang und reale offene Punkte

Der Integrationstest ergänzt 45 synthetische Maschinen mit 129 Verdichterinstanzen aus allen 26 belegten Modellen. Er prüft einen absichtlichen Registrierungs-Teilfehler, Fortsetzen ohne Zusatzrevision, getrennte Aktivierung, CSV-Reimport, fremden Benutzer/Owner, unveränderte historische Ergebnisse, veraltete und neu erzeugte öffentliche Version-2-Snapshots, eigenständige XLS-/PDF-Nutzungsrechte, Top-3-Auswahl und die Fälle A–D. Die tatsächlichen HTTP-/Chromium-Prüfungen verwenden den vorhandenen technischen Dialog und die öffentliche Anfrage bei 390/1280 px. Der Gesamtaufruf `DEWAWI_DANFOSS_ENVELOPE_DIR=/path/to/identified/pdfs python3 tests/items/technical-data.py` bindet diese zusätzlichen Prüfungen neben den bisherigen technischen und Inquiry-Regressionen ein. Ohne PDFs wird der Zusatz im Gesamtlauf ausdrücklich als nicht ausgeführt gemeldet.

Die **produktiven 26 Archive und 45 Artikelzuordnungen sind lokal nicht verfügbar und wurden nicht erstellt, aktiviert oder verändert**. Der lokale Vergleich der separat bereitgestellten 26 Hersteller-XLS-Dateien prüft deren 52 Bedingungssätze nur lesend. Die Archiv-/Stapelvalidierung verwendet eigene synthetische Werte, keine kopierten produktiven Datensätze. Der reale Abgleich muss genaue Herstelleridentität, bestehende Attributzuordnung, explizit aktive Archive und registrierte Datensätze bestätigen. Die SH11,1-Lücke bei fünf HRH-Standardbedingungen bleibt offen. Reale Hardwareausführung, Schutz/Regelung, Sättigungstemperaturbezug, Frostschutz und Maschinenfreigabe werden nicht aus dem Polygon abgeleitet. Für öffentliche Nutzung bleiben konkrete Quellenrechte und die separate Website-Freigabe erforderlich; der kürzeste anschließende Ablauf steht in [bergcold-publication.md](bergcold-publication.md). Keine SQL-Migration oder manuelle SQL-Reparatur ist erforderlich.
