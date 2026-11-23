# Abschlussprüfung der Positionssets und Projektbelege

Stand: 23.11.2026. Grundlage sind die lokalen Commits `f8ab912a` und `4e344379`. Beide zuvor unvollständigen Gesamttests bestehen jetzt vollständig. Die Änderungen betreffen Test-Fixtures und zwei fehlende DE/EN-Beschriftungen des Prozess-PDFs. Berechnung, Revisionslogik, Wartungsschutz und PDF-Renderer wurden nicht verändert.

## Ursachen der Testabbrüche

`calculation-db.py` reproduzierte den Fehler `Table 'dewawi_calculation_test.documentrevision' doesn't exist`. `Sales_Service_DocumentFinalizeService::finalize()` prüft über `DocumentRevisionService::relation()` bestehende Revisionen. Die isolierte Datenbank enthielt diese Tabelle nicht. Die Fixture übernimmt jetzt ausschließlich die benötigten Definitionen von `documentrevision` und `permission` aus `install/config/structure.sql`. Das Quote-Bearbeitungsrecht ist nötig, damit der Rollback-Test tatsächlich die injizierte Berechnungsausnahme erreicht. Ein zusätzlicher Zähler sichert diesen Prüfpfad ab; eine bloße Berechtigungsablehnung würde den Test nicht mehr erfüllen.

Die Archiv-Fixtures starteten die CLI-Dateien aus dem Repository. Deren `DEEC_UpdateMaintenance::protectInstallation()` läuft **vor** der Auswertung von `--config` und `--base`; die isolierte Datenbankkonfiguration erreichte diesen vorgeschalteten Schutz daher nicht. Die Tests verwenden jetzt unveränderte Kopien der drei CLI-Einstiege unter ihrer temporären Installation, mit vollständiger Adapter-/Socket-Konfiguration. `APPLICATION_ENV` ist für die Testprozesse ausdrücklich gesetzt; eine externe Report-Verzeichnisvariable wird nicht übernommen. Der produktive Wartungszustand wurde dafür weder abgefragt noch geändert.

Vier isolierte Proben prüfen die Schutzwirkung: unvollständige Installation blockiert, vollständige Installation frei, aktiver Datenbank-Wartungsstatus blockiert, nach Abschluss wieder frei. `DEEC_UpdateMaintenance`, `DEEC_UpdateDatabase`, `index.php` und die produktiven CLI-Dateien bleiben unverändert. Fixture-Korrekturen: `2022c738` – `complete isolated document regression fixtures`.

## Ausgeführte Gesamttests und Regressionen

Alle folgenden Abschlussläufe bestanden:

| Tatsächlich ausgeführter Befehl | Ergebnis |
| --- | --- |
| `python3 tests/documents/calculation-db.py` | 41 Assertions; Berechnung, Steuerbefreiung, tatsächlicher Berechnungs-Rollback, Elternsperren, konkurrierender Abschluss desselben Belegs und verschiedener Rechnungen, getrennte Mandantenzähler, Wiederholung, Fehler/Rollback/Retry und verweigerte Zugriffe |
| `python3 tests/documents/document-archive-integrity-db.py` | 657 Assertions im gesamten PHP-Lauf; zusätzlich SMTP-Anhangvergleich und acht DE/EN-Browserfälle bei 375/1440 Pixeln |
| `php tests/documents/position-sets.php` | 522 Prüfungen über alle neun Belegarten |
| `php tests/documents/position-sets-pdf.php` | 1.204 reale TCPDF-Prüfungen über alle neun Belegarten, DE/EN, A/B/C, Preise ausgeblendet, Umbruch und bestehendes ungruppiertes Layout |
| `php tests/documents/calculation.php sales` | 742 Prüfungen |
| `php tests/documents/calculation.php purchases` | 718 Prüfungen |
| `php tests/documents/calculation.php processes` | 712 Prüfungen |
| `php tests/documents/lifecycle.php` | 879 Prüfungen |
| `php tests/documents/pdf.php` | 208 Prüfungen zum unveränderten Originalabruf, Archiv und Mandantenschutz |
| `php tests/security/permissions.php` | 453 Prüfungen |
| `php tests/security/tenant-access.php` | 269 Prüfungen |
| `php -l` für die acht geänderten PHP-Dateien; Python-AST-Prüfung beider Testskripte | bestanden |
| `git diff --check` | bestanden |

Die 657 Archiv-Assertions umfassen 168 Archiv-/CLI-Prüfungen einschließlich der vier Wartungsproben, 27 Recovery-Assessment-, 40 Revisions-, 84 Rechnungskorrektur- und 338 historische Recovery-Prüfungen. Die separat ausgegebenen 93 parserfreien Prüfungen sind Teil der 338 und werden nicht nochmals addiert. Erwartete Negativfälle protokollieren abgelehnte Korrekturen und injizierte Fehler.

Alle Datenbanken stammen aus kurzlebigen MariaDB-Instanzen unter `/tmp` mit `--skip-networking`. Der SMTP-Testserver ist lokal und erhält nur synthetische Nachrichten. Der Archivtest bestätigt unveränderte Bytes, Zeitstempel beziehungsweise gespeicherte Geschäftszeilen, eigene Revisionspositionen/-gruppen, Archividentitäten, Prüfsummen, Rollbacks, Wiederholung und Konkurrenz. Der Anhangvergleich bestätigt die exakten Original- und Korrekturbytes. Produktive Kundendaten und Archive wurden nicht verwendet oder verändert.

## Gerenderte PDF-Varianten

`position-sets-visual.php` verwendet echte `Calculate`-, Preisregel- und DEEC/TCPDF-Funktionen mit synthetischen Positionen. Nur die Preisregel-Datenquelle wird durch feste Testregeln ersetzt; es gibt keinen Datenbankzugriff. Das Projekt FROST 450 umfasst acht Haupt- und vier Unterpositionen, drei benannte Titel, zwei ungruppierte Positionen, lange technische Beschreibungen, 8,5 % vererbten Rabatt, einen festen Preisnachlass, vier Nachkommastellen und 19/7 % Umsatzsteuer. Ein Technikabschnitt ist für den mehrseitigen Umbruchstress bewusst wiederholt.

| Variante | Seiten DE | Seiten EN |
| --- | ---: | ---: |
| Projektangebot mit Gruppen | 10 | 10 |
| Gleiches Projektangebot ohne Gruppen | 10 | 9 |
| Auftragsbestätigung mit Gruppen | 5 | 5 |
| Rechnung mit Gruppen | 5 | 5 |
| Lieferschein mit Gruppen ohne Preise | 5 | 4 |
| Bestellung mit Gruppen | 5 | 5 |
| Prozessbeleg mit Gruppen | 5 | 5 |

Alle 88 Seiten der 14 Varianten wurden mit Poppler bei 100 dpi tatsächlich gerastert. Die Übersichten aller Varianten wurden visuell gesichtet. Zusätzlich wurden insbesondere Angebotsseiten 5, 7 und 8 (DE), die Schlussübersicht auf Seite 8 (EN) und die korrigierten Prozessköpfe beider Sprachen als Einzelbilder kontrolliert. Deckblatt, Produktbeschreibung, technische Angaben, enthaltene/optionale Ausstattung, Positions-/Deckblatt-/Galeriebilder, Verkaufsbedingungen und Fußzeilen bleiben vorhanden. Gruppentitel stehen mit dem Anfang der zugehörigen Positionen; lange Beschreibungen laufen über Seiten weiter. Die acht Hauptpositionen und vier Unterpositionen bleiben in der Positionsliste zugeordnet und erscheinen dort jeweils einmal.

| Nettogruppe | Calculate und PDF |
| --- | ---: |
| Ohne Gruppe | 2.200,00 € |
| Titel 01 Kälteanlagen | 156.414,00 € |
| Titel 02 Hydraulische Installation | 18.698,68 € |
| Titel 03 Montage und Inbetriebnahme | 17.350,00 € |
| Gesamt netto | 194.662,68 € |
| Steuer 19 % / 7 % | 36.919,41 € / 24,50 € |
| Gesamtbetrag | 231.606,59 € |

Die bisherige Gesamtbetragsbox erscheint genau einmal. Die Schlussübersicht erläutert die enthaltenen Nettogruppen. Beide Lieferscheine enthalten weder Währung/Preise noch Gruppen-Zwischensummen oder Schlussübersicht.

Die beiden ungruppierten Angebote wurden zusätzlich mit dem PDF-Renderer aus `f8ab912a` erzeugt, also dem Stand vor der PDF-Gruppierung. Alle 19 Vergleichsseiten haben dieselben Abmessungen und pixelidentische RGB-Raster. Zusammen mit den 88 aktuellen Seiten wurden damit 107 Abschlussseiten gerastert. Die neuen Raster-/Inhaltsprüfungen ergeben 293 bestandene Checks einschließlich dieses Vergleichs; die Referenzerzeugung hat weitere 32 Inhalts-/Rasterchecks.

## Gefundener Darstellungsfehler

Die Prozess-PDFs zeigten `DOCUMENTS_PROCESS_ID` und `DOCUMENTS_PROCESS_DATE` statt Beschriftungen. Die Schlüsseltexte brachen im schmalen Kopfbereich um. Je zwei Einträge in `languages/de_DE/default/document.php` und `languages/en_US/default/document.php` beheben dies. Der neue Prüfpfad reproduziert den Fehler an den vorher erzeugten Prozess-PDFs und lehnt ungelöste Dokumentenschlüssel ab. Die neu gerenderten Köpfe sind in DE/EN lesbar; ein Eingriff in den Renderer war nicht erforderlich.

## Befehle und Artefakte der visuellen Kontrolle

Die folgenden Befehle wurden tatsächlich ausgeführt. Die Seitenbilder, PDF-Dateien, Calculate-Werte und Prüfergebnisse liegen im angegebenen temporären Verzeichnis:

```sh
php tests/documents/position-sets-visual.php /tmp/dewawi-positionset-review-20261123a/before
python3 tests/documents/position-sets-visual.py /tmp/dewawi-positionset-review-20261123a/before
php tests/documents/position-sets-visual.php /tmp/dewawi-positionset-review-20261123a/after
php tests/documents/position-sets-visual.php /tmp/dewawi-positionset-review-20261123a/baseline baseline
python3 tests/documents/position-sets-visual.py /tmp/dewawi-positionset-review-20261123a/baseline
python3 tests/documents/position-sets-visual.py /tmp/dewawi-positionset-review-20261123a/after /tmp/dewawi-positionset-review-20261123a/baseline
```

Der erste Rasterlauf bestand mit 246 Checks. Nach Ergänzung der Schlüsselprüfung schlägt die erneute Prüfung der unveränderten Vorher-PDFs erwartungsgemäß am DE-Prozesskopf fehl. Die Abschlussprüfung der neu erzeugten PDFs besteht. Unterordner enthalten `page-*.png` und `overview.png`; `manifest.json` enthält die synthetischen Eingaben/Calculate-Ergebnisse, `render-review.json` die abgeschlossenen Checks. Erforderlich sind PHP mit GD/TCPDF, Poppler, Python mit Pillow und der lokale Git-Baselinecommit. Zum Wiederholen einen neuen Pfad unter `/tmp/dewawi-positionset-review-*` wählen; der Generator überschreibt keine bestehenden Prüfverzeichnisse.

## Grenzen und Betrieb

Die Sichtprüfung umfasst die genannten synthetischen Projektvarianten, keine kundenspezifischen Templates oder produktiven Originale. Bestehende feste deutsche Einleitungs-/Optionstexte und die TOC-Angabe „Seite“ bleiben in Teilen des englischen DEEC-Layouts deutsch. Mengen mit vier Nachkommastellen können die schmale Mengenspalte weiterhin zweizeilig belegen; dieses Altverhalten ist auch im pixelidentischen ungruppierten Vergleich enthalten. Beides wurde außerhalb der gezielten Prozesskopfkorrektur beibehalten.

Es gibt keine offen fehlgeschlagene Abschlussprüfung. Temporäre Bilder und PDFs sind keine eingecheckten Binärfixtures; die beiden Skripte erzeugen sie reproduzierbar neu. Keine SQL-Migration, keine Versionsänderung und keine manuelle Datenbanknacharbeit. Parallel vorhandene Änderungen am Artikelimport bleiben unberührt. Kein Push, Merge, Tag oder Deployment.
