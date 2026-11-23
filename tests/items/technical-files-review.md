# N2A: technische Daten aus Artikeldateien

Stand: 23.11.2026. Implementierung und Tests arbeiten mit dem vorhandenen FileManager, D2B und D3. Keine neue Uploadverwaltung, Abhängigkeit, Berechnungsengine oder SQL-Migration.

## Artikeldateien und Revisionen

Der tatsächlich verwendete Ordner ist `files/items/{Mandant-Ziffer1}/{Mandant-Ziffer2}/{Mandant}/{Artikel-Ziffer1}/{Artikel-Ziffer2}/{Artikel}`. Bei einstelligen IDs ist die zweite Ziffer `0`. `DEEC_Directory::getUrl()` liefert diesen bestehenden Pfad. Maßgeblich ist der berechtigte Items-Owner, einschließlich bestehender Parent-Child-Freigaben. Der bisherige, derzeit ungenutzte `ItemEditViewModel` mit `files/items/{id}` ist nicht die Speichergrundlage dieser Funktion.

Beispiel für Mandant 100 und Artikel 3500:

```text
files/items/1/0/100/3/5/3500/
  source.xls                  vorhandener FileManager-Upload
  technical/
    .lock                     Schreibsperre
    r1/
      source.xls              unveränderte Originalbytes dieser Revision
      data.json               normalisierte Revision
      sha256                  SHA-256 von data.json
    r2/ ...
    active.json               explizit ausgewählte Artikelrevision
```

Bei JSON-Quellen heißt das archivierte Original `source.json`. Die hochgeladene Datei bleibt unverändert. Auch wenn sie später ersetzt oder gelöscht wird, behält die frühere Revision ihre eigene Originalkopie. Fehlt diese Kopie oder stimmen ihre Bytes nicht mit dem gespeicherten Originalhash überein, scheitert der Zugriff. Dasselbe gilt für veränderte oder fehlende normalisierte Dateien.

`data.json` verwendet `format=dewawi-article-technical`, `format_version=1`. Es enthält Artikel/Owner, Revisionsnummer, Erstellungszeit und Benutzer, ursprünglichen Dateinamen und SHA-256, Datentyp sowie vollständige, mit `TechnicalSchema` geprüfte Datensätze. Darin stehen technische Modellidentität, Kältemittel, Schema-/Herstellerstand, Quellenbedingungen, Einheiten und normalisierte Daten. Danfoss-Standardbedingungen und ausgewählte Bedingungen erhalten eigene stabile Datenkennungen innerhalb derselben Dateirevision.

Eine Artikelsperre verhindert konkurrierende Veröffentlichungen. Vollständig geschriebene und synchronisierte Dateien werden aus einem zufälligen Staging-Verzeichnis durch `rename` veröffentlicht; die Dateien erhalten Modus 0444. Der FileManager verweigert Änderungen am reservierten `technical`-Bereich, einschließlich rekursiver Änderungen, Clipboard-Zielen und ZIP-/TAR-Extraktionszielen. Bestehende Bilder und gewöhnliche Artikeldateien bleiben über die bisherigen Wege bearbeitbar. Lesen und Herunterladen verwenden die bestehenden Artikeldateirechte; es gibt keine zusätzliche Danfoss-Geheimhaltungsstruktur.

Revisionen werden nicht überschrieben. Aktiv/historisch wird aus `active.json` abgeleitet, ohne alte Revisionsdateien zu ändern. Aktivierung ersetzt den Zeiger atomar. Ein Artikel hat einen explizit ausgewählten technischen Quellenstand; sämtliche älteren Datensätze bleiben über Typ, Kennung und genaue Revision zugänglich.

## Einheitlicher Zugriff und D2B

```php
$record = (new Items_Service_TechnicalDataset())->load($datasetType, $datasetKey, $revision);
```

Dieser Zugang liefert einen vollständig validierten Datensatz für bestehende Datenbankpakete und normalisierte Dateipakete. Die Eingabeformate sind für Verbraucher unerheblich. Der Zugang ersetzt keine fachliche Freigabe: Berechnungen verwenden weiterhin `evaluateCompressor`, `evaluateMachineStage` und die vorhandenen D4–D7-Dienste mit ihren Kontext-, Graph-, Freigabe- und Revisionsprüfungen.

D2B erhält lediglich das optionale Feld `file_ref={itemid, revision, sha256}` im vorhandenen Payload. Für Dateipakete bleibt `record.data` in der Datenbank leer; Koeffizienten werden dort nicht nochmals gespeichert. Der D2B-Hash bindet den Dateiverweis und die Artikelidentität. Beim Lesen werden Dateihash, archiviertes Original, Typ, Kennung, Revision, Header und Artikelbindung geprüft und die Daten vor der bestehenden fachlichen Validierung aufgelöst. D3-Ergebnisse tragen Dateireferenz und gegebenenfalls die konkrete Kältemittelzuordnungsregel als Nachweis. Datenbankbasierte Pakete behalten ihr bisheriges Verhalten.

Dateidaten können weder direkt noch über eine `component_spec.polynomial_ref` an ein anderes Verdichterprofil gebunden werden. Mehrere Maschinen dürfen denselben berechtigten Verdichterartikel und exakt denselben Kennlinienstand referenzieren. Eine neue Aktivierung verändert keine bestehenden Profil-, Maschinen-, Inquiry- oder Angebotsreferenzen.

Das Erzeugen registriert die normalisierten Daten als D2B-Entwürfe. Eine Aktivierung ist davon getrennt und erteilt keine technische Freigabe. Scheitert die Datenbankregistrierung nach erfolgreicher Archivierung, bleibt die inaktive Revision sichtbar; erneute Aktivierung versucht die idempotente Registrierung erneut. Dateiarchiv und SQL werden nicht als gemeinsame Transaktion ausgegeben.

## Eingabeadapter und alle 26 Danfoss-Dateien

Der eng begrenzte XLS-Adapter unterstützt die vorhandenen Coolselector-Exporte mit Standard- und ausgewählten Bedingungen, dokumentierter Te/Tc-C0–C9-Gleichung, Modell, Kältemittel, Drehzahl, Frequenz, Überhitzung/RGT, Unterkühlung, Polynomversion, verfügbaren Größen und Einheiten. Unbekannte Layouts, Größen, Einheiten, Reihenfolgen, zusätzliche Datenzeilen, fehlende Koeffizienten, Formeln, Makroblätter und verschlüsselte Dateien werden zurückgewiesen. Es werden keine freien Quellformeln ausgewertet. Koeffizienten werden als Dezimaltext gespeichert; die 17-stellige Darstellung erhält den ursprünglichen XLS-binary64-Wert.

Vorschau und Bestätigung prüfen die Quelle ausdrücklich erneut; normale Berechnungen lesen ausschließlich die normalisierten JSON-Daten und prüfen Hashes, ohne XLS erneut zu parsen. Die UI bietet außerdem einen klar begrenzten JSON-Adapter für genau einen Datensatz im bestehenden `dewawi-technical-import`-Format. Bestehende CSV-Adapter können solche Pakete liefern; es gibt keinen neuen allgemeinen CSV- oder Pluginmechanismus. Fachliche Abhängigkeiten und symbolische Artikelzuordnungen anderer Datentypen verwenden weiterhin den bestehenden D2B-Importvertrag.

Die 26 privaten Originaldateien unter `/home/remzi/dewawi-selection-sources/danfoss/` wurden vollständig gelesen: 52 Bedingungssätze, 2.100 Originalkoeffizienten und 210 unabhängige direkte Polynomsubstitutionen bei Te=5/Tc=50. Alle Vergleiche bestanden. Die beiden älteren DSH-Dateien außerhalb dieses Unterordners wurden nicht überschrieben. Herstellerdateien, normalisierte Herstellerdaten und Koeffizienten wurden weder in Git aufgenommen noch in eine vorhandene Datenbank importiert.

Nur für `HRH029U4`, `HRH032U4`, `HRH034U4`, `HRH038U4`, `HRH044U4` mit Originalkältemittel R410A wird das Berechnungskältemittel auf R454B gesetzt. Die Metadaten behalten `source_refrigerant=R410A` und `rule=project_hrh_r410a_r454b_v1`. Kein Koeffizient und kein Berechnungsergebnis wird skaliert oder angepasst. Andere Modelle und bereits vorhandene R454B-Exporte erhalten diese Regel nicht. Ein späterer echter R454B-Export erzeugt eine neue Revision ohne diese Ersatzzuordnung; die alte Revision behält ihre ursprünglichen Nachweise.

Die gelieferten Exporte enthalten keine unabhängigen Hersteller-Referenzbetriebspunkte, keine explizite Tau-/Siede-/Mittelwerttemperaturbasis und keine vollständigen elektrischen bzw. Einsatzgrenzennachweise. Diese Werte werden nicht erfunden. Die vorhandenen D3-/D4-Freigabe- und Aggregationssperren bleiben wirksam. Die direkte Polynomsubstitution ist eine mathematische Prüfung und kein Hersteller-Leistungsnachweis. Formular 865 bleibt im Regressionstest `manual` mit `automatic_quote=false`.

## Oberfläche und Nutzung

Auf der bestehenden Artikelbearbeitung steht **Technische Artikeldaten** mit **Quellen und Revisionen laden / aktualisieren** bereit. Original im vorhandenen Datei-Tab hochladen, Quelle und Datentyp wählen, validierte Vorschau prüfen, Revision ausdrücklich erzeugen, anschließend ausdrücklich aktiv auswählen. Vorschau zeigt die normalisierten Daten einschließlich aller Koeffizienten und Quellenbedingungen. Die vorhandenen Revisionen zeigen Kennungen, Modell/Kältemittel, Zeit und Dateihash. Formulare verwenden jQuery, AJAX, `data-autosave=false`, bestehende Karten-/Button-Stile sowie deutsche und englische Texte; es gibt keine zweite Artikelbearbeitungsseite.

Notwendige Voraussetzungen: Artikel-Herstellerartikelnummer und Quellmodell müssen genau übereinstimmen. Lesen erfordert die bestehenden Artikel-/technischen Leserechte; Vorschau, Erzeugung und Aktivierung zusätzlich Artikelbearbeitung und technischen Import. Schreib-POSTs verlangen den Sitzungstoken. Der Dienst prüft aktuelle Anmeldung, aktives Benutzerkonto, berechtigten ausgewählten Mandanten, Items-Owner und tatsächlichen Artikel serverseitig. HTTP-Fehler sind 403/405/409/422 und enthalten keine Pfade oder Koeffizienten fremder Artikel.

Komponentenprofile werden mit den ausgegebenen exakten `dataset_key`-/`revision`-Referenzen über den bestehenden D2B-Import verbunden. Es werden keine Maschinenartikel oder Profile automatisch angelegt. Ein Wechsel bereits verwendeter Profile/Maschinen benötigt wie bisher neue ausdrücklich gebundene Revisionen. Aktivierung allein schreibt historische Prüfungen nicht um.

## Verifikation

- `php tests/items/danfoss-private.php /home/remzi/dewawi-selection-sources/danfoss`: 26 Dateien, 52 Sätze, 2.100 Koeffizienten, 210 direkte Substitutionen, alle fünf Projektmodelle bestanden; Originalhashes vor/nach dem Test identisch.
- `python3 tests/items/technical-data.py`: vollständige isolierte Fresh-/1.1.7-Upgrade-, D2B-, D3-, D4-, D5-, D6-, D7A-, D7B1- und D7B2A-Regression einschließlich vorhandener HTTP-/Chromium-Prüfungen. Keine Verbindung zu einer vorhandenen Datenbank.
- `python3 tests/items/technical-data.py --article-files-only`: gezielte N2A-Datei-/D2B-/D3-/D4- und Rechteprüfungen sowie lokale HTTP- und Chromium-Prüfung des vorhandenen FileManager-XLS-Uploads und des vollständigen UI-Ablaufs bei 390/1280px. Einschließlich unveränderter Original-/Rechenrevisionen, spätem R454B-Export, JSON-Quelle, konkurrierender Veröffentlichung, fehlenden/manipulierten Dateien, Hashes, Traversal/Symlinks, direkter/indirekter falscher Artikelbindung, fremdem Mandanten, fehlenden Rechten, Parent-Child-Kontext, mehreren Maschinen und unveränderten Bildern/anderen Dateien.
- N2A umfasst 177 Dienst-/Integrationsassertions sowie die separaten HTTP-/Chromium-Prüfungen. Die zusätzlichen neun mathematischen Skripte `compressor-polynomial.php`, `machine-stage.php`, `thermal-circuit.php`, `thermal-machine.php`, `fluid-hydraulics.php`, `hydraulic-distribution.php`, `operating-mode.php`, `thermohydraulic-circuit.php`, `thermohydraulic-polynomial.php` unter `tests/items/` bestanden mit insgesamt 1.234 Assertions und 2.760 unabhängigen D3-Vergleichen.
- `php tests/security/file-access.php`: 430 bestehende Datei-, Mandanten-, Veröffentlichungs-, Manager-, Upload- und Header-Prüfungen bestanden. Die ausgegebenen SMTP-/Archivfehlermeldungen gehören zu den vorgesehenen Negativfällen.
- PHP-Syntaxprüfung aller geänderten/neuen PHP-/PHTML-Dateien bestanden. JavaScript wird im echten Chromium ausgeführt. Ein zusätzlicher `node --check` war mangels installiertem `node` nicht verfügbar.
- `technical-csv.php` benötigt den bestehenden Testrunner und dessen Fixtures; der versehentliche Direktaufruf scheiterte ohne `technicalBundle()`. Im Gesamtlauf wird die Datei korrekt eingebunden und geprüft.

Die Sandbox verbietet lokale MariaDB-/HTTP-Sockets; die entsprechenden Testläufe verwenden dafür die freigegebene Ausführung außerhalb der Sandbox, weiterhin ausschließlich mit temporären Datenbanken und synthetischen Daten unter `/tmp`.

## Geänderte Dateien und Betrieb

- Dienste: `application/modules/items/services/{DanfossPolynomial,TechnicalFiles,TechnicalDataset,TechnicalSchema}.php`.
- Artikelaktion/Oberfläche: `application/modules/items/controllers/ItemController.php`, `application/modules/items/views/scripts/item/{edit,technical}.phtml`, `js/item-technical.js`, `css/ui.css`, `languages/{de_DE,en_US}/items/item.php`.
- Bestehende Datei-/Rechtewege: `application/views/helpers/FileManager.php`, `application/controllers/MediaController.php`, `application/modules/contacts/models/DbTable/Emailattachment.php`, `library/DEEC/Permission.php`.
- Tests: `tests/items/{technical-data.php,technical-data.py,technical-files-db.php,danfoss-private.php}`, `tests/items/fixtures/danfoss.php`, `tests/security/fixtures/item-technical-http.php`, `tests/ui/item-technical.py`, dieser Bericht.

Keine SQL-Änderungen und keine manuelle Migration erforderlich; bereits ganz oder teilweise ausgeführte 1.1.8-Migrationen werden nicht erneut gestartet. Die vorhandenen D2B-Tabellen und bisherigen technischen Rechte müssen bereits installiert sein. Der reservierte Artikelunterordner `technical` muss für die Anwendung neu anlegbar sein; falls dort bereits fachfremde Dateien liegen, müssen diese vor Nutzung bewusst in einen anderen gewöhnlichen Artikelunterordner verschoben werden. Der Dienst übernimmt vorhandene fremde Inhalte nicht als technische Revisionen.

Die ausdrücklich fehlenden Hersteller-Nachweise bleiben fachlich offen. Es wurden keine Produktivdatenbank, Releaseversion, Tags oder Deployments geändert. Kein Push.
