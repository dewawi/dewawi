# Prüf- und Übergabebericht

Aktueller Stand 23.11.2026: **Die begrenzte Standardphase ist abgeschlossen; Trash enthält nur noch autorisierte Kompatibilitätsweiterleitung.** Aktuelle vollständige Ergebnisse, Tests und Grenzen: [standard-phase.md](standard-phase.md), [status.md](status.md), [current-routes.json](current-routes.json).

Die folgenden Abschnitte bis zu den datierten Ergänzungen dokumentieren den historischen Zwischenstand vom 22.11.2026. Dessen frühere Zahlen, Legacyfreigaben und offenen Standardwege werden durch den aktuellen Phasenbericht ersetzt.

## Inventur und Ergebnis

- Vor Laufzeitänderungen gesicherte Inventur: 90 deklarierte/geerbte Delete-Routen, 171 Methoden-Kandidaten, 187 Mutationsstellen-Kandidaten und 279 UI-/Constraint-Kandidaten. Keine Gleichsetzung dieser Zahlen mit funktionierenden Buttons. Reproduzierbarer Scanner, Baseline, Belegliste und vollständige Routenmatrix liegen in diesem Verzeichnis.
- Gemeinsame technische Pipeline in DEEC_Controller_Action; MultiEntity verwendet dieselbe Action. Bestehende fachliche Hooks bleiben erhalten, notwendige Kontakt-/Positions-/Listing-Kaskaden liegen jetzt in fachlichen Hooks. SQL-Fehler und Throwables liefern keine zurückgerollten deletedIds. JSON-Batches und bisherige Formular-Einzeltransaktionen sind ausdrücklich unterschieden.
- 46 Frontendziele migriert, darunter Tasks/Campaigns mit konsequenter Sperre bei fehlenden expliziten Rechten. 44 Ziele wurden positiv gegen das vollständige Installationsschema direkt und über den Legacy-Aufruf geprüft. Tasks/Campaigns sind im unveränderten Schema ohne eigenes Rechtekonzept absichtlich nicht freigegeben; positive konfigurierte Rechte ausschließlich im Speicher getestet.
- Items-Gruppen atomar gemacht; alle vorhandenen Gruppencontroller prüfen Rechte und gelockte Parent-/Setzuordnung. Positionen prüfen ebenfalls ihre eigene Delete-ACL und Parentzuordnung. Gemeinsame ID-Normalisierung statt lossy intval-Konvertierung.
- Drei gefährliche Artikel-Alt-Actions und deren Trash-Ziele gesperrt: attribute/option/inventory hatten einen Artikel mit gleicher ID gelöscht. Itemlist übernimmt die geprüfte gemeinsame Action. Beliebige Model-Namen sind keine Trash-Ziele mehr.
- Trash bleibt als Kompatibilitätsweiterleitung sowie für fünf explizite Altziele erhalten. Die vorhandenen Kontakt-/Artikel-/Ledger-/Benutzer-/Pageblock-Sonderfallzweige sind nach geprüfter Migration entfernt. [status.md](status.md) dokumentiert **jede** Ausgangsroute und die verbleibenden Gründe.

## Tatsächlich ausgeführte Prüfungen

| Befehl / Suite | Ergebnis und Grenze |
|---|---|
| PHP/PHTML `php -l` für alle geänderten PHP-/Viewdateien seit Ausgangscommit | 38 Dateien, keine Syntaxfehler |
| `php tests/deletion/inventory.php` | Erfolgreich; aktuelle statische Erfassung 90 Routen, 186 Methoden-, 180 Mutations-, 277 UI-/Constraint-Kandidaten; keine DB-Verbindung |
| `php tests/deletion/pipeline.php` | 44 Assertions; IDs, Teilerfolg, Rollback, Hooks, Tenant, Locks, historische Daten und Fehlerantworten |
| `php tests/deletion/module-permissions.php` | 255 kumulative Assertions einschließlich der 44 Kernprüfungen; positive/negative Tasks-/Campaigns-Rechte, Admin/Verantwortlicher, Formular/JSON, Hauptobjekte, Positionen, Preisregeln, Kommentare, Gruppen und gesperrte Raw-/Artikelziele |
| `python3 tests/deletion/database.py` | Isolierte MariaDB mit InnoDB, echte Transaktionen und zwei gleichzeitigen PHP-Workern: derselbe Datensatz/Hook wird genau einmal gelöscht/ausgeführt. Zusätzlich 266 Assertions mit echtem structure.sql einschließlich Kaskaden, Teilresultaten, Historie, 44 positiven Direkt-/Kompatibilitätszielen und Gruppen-Fehlerinjektion. Enthält ausdrücklich einen **negativen Test des weiterhin defekten Lieferschein-Legacywegs**, keine positive Lieferscheinabnahme |
| `python3 tests/security/tenant-access-http.py` | 134 Apache-Fälle, Root und Unterverzeichnis; Formular/JSON, ACL, Objekt-/Mandantenschutz, unbekannte Module, Tasks/Campaigns auch mit Adminflag, validierte Legacy-Auswahl und Raw-Positionsmodell-Verbot |
| `python3 tests/ui/button-release-audit.py --engine chromium --standard-actions` | Final 1.184 Assertions / 72 DE/EN-Profile, 320/390/768/1280 px; tatsächliche Renderer und global.js, Bestätigung/Abbruch, Auswahl/Inline, Loading, Fehler/Retry, Teilresultate, Refresh und Detailnavigation; Geschäftsantworten kontrollierte Fixtures |
| `python3 tests/ui/button-release-audit.py --engine chromium --standard-areas` | 1.606 Assertions / 72 weitere DE/EN-Profile; vollständige MVC-/HTTP-Fixtures für Process, Pricerule und Shop einschließlich nachgeladener Inhalte. Geschäfts-Schreibantworten simuliert |
| `php tests/ui/delete-apply-buttons.php` | 165 Grund-, 2.451 gemeinsame Toolbar-/Layout- und 1.738 Delete-/Apply-Assertions |
| `php tests/security/permissions.php` | 450 Fälle |
| `php tests/security/admin-access.php` | 68 Fälle |
| `php tests/security/tenant-access.php` | 269 Fälle |
| `php tests/security/pageblocks.php` | 74 Fälle; einschließlich Hierarchie, Ordering und gemischter Auswahl. Fremde IDs werden jetzt ausdrücklich als blockedIds geführt |
| `php tests/contacts/contact-deletion.php` | 16 Fälle einschließlich bisherigem Trash-Aufruf und normaler Weiterleitung |
| `php tests/security/contactpersons.php` / `contact-tags.php` | 66 / 74 Fälle |
| `php tests/security/item-tags.php` / `tests/items/itemlist-regression.php` | 80 / 24 Fälle |
| `php tests/documents/calculation.php` mit sales / purchases / processes | 736 / 712 / 706 Assertions; bestehende Preis-/Steuer-/PDF- und Position-/Gruppenverträge |
| `php tests/security/document-edits.php` | 7.422 Assertions; historische Schreibsperren, Kindrouten, Tenant und Locks |
| `php tests/items/stock-planning.php` | Bestandsplanungs-Regression grün |
| `php tests/site/slugs.php` / `cms-structure.php` | 71 / 200 Fälle |
| `php tests/security/attachments.php` | 269 Attachmentfälle; eingebundene Quote-E-Mail-Suite zusätzlich 364 Fälle. Ausschließlich temporäre Testdateien |
| `php tests/security/file-access.php` | 430 Fälle; private/öffentliche Dateien, Tenant, Manager, Upload und Header. Keine Aussage über atomaren Dateilebenszyklus |
| `python3 tests/install/import-db.py` | Vollinstallation und Upgrade 1.1.7 stimmen über 124 Tabellen überein; Fehlerpfade grün; zusätzliche 66 UOM-Assertions einschließlich Löschen |
| `php tests/security/configuration.php` | Nach Ausführung mit temporärem Socket: 22 Entry-Point- und 152 Error-Handling-Fälle grün |
| `git diff --check` | Keine Whitespacefehler |

Testserver liefen ausschließlich unter kontrollierten /tmp-Pfaden mit synthetischen Fixtures. Die Sandbox verbot zunächst Unix-/HTTP-Sockets; die entsprechenden Prüfungen wurden anschließend mit separater Sandboxfreigabe erfolgreich ausgeführt. Kein Test wurde gegen eine bestehende oder produktive Datenbank gestartet.

## Fehlgeschlagene oder fehlende Nachweise

- `php tests/documents/lifecycle.php` scheitert vorbestehend bei tests/documents/lifecycle.php:107 an der fehlenden Fixture-Tabelle documentrevision (TypeError in array_filter). Der identische Fehler wurde mit unveränderten Quellen aus cf1689f0 in /tmp reproduziert. Nicht als bestanden gezählt; fachfremde Fixtures nicht umgeschrieben.
- Node ist nicht installiert; `node --check js/global.js` war nicht ausführbar. Das tatsächliche JavaScript wurde in den oben genannten Chromium-Suiten ausgeführt.
- Kein vollständiges authentifiziertes Browser-/Datenbank-E2E für alle 90 Routen, alle Mandanten-/Featureprofile und alle Positionstypen. Kein umfassender Nachweis gegen parallele Referenz-Neuanlage, Importe oder Bestandsänderungen. Die Browserassertions sind keine produktive Geschäftsprozessabnahme.
- Kalender-/Export-Gesamtabnahme, Integrations-Altcontroller, Items/Tag-Batchvertrag, globale Adminobjekte und Dateisystem-/DB-Atomarität bleiben offen; siehe status.md und README.md.
- Ein zentraler serverseitiger SaaS-Entitlementdienst ist für diese Backendoperationen nicht belegt. ACL-Tests ersetzen dessen unabhängige Prüfung nicht.
- Die Kaskaden verwenden den geprüften Entityowner. Default-Kommentare/Dateien können in einem anderen berechtigten Child-Mandanten liegen; fremde Tenantdaten werden nicht pauschal mitgelöscht. Die gewünschte Aufbewahrung/Kaskade solcher privaten Bezüge bedarf gesonderten Nachweises.

## Datenbank, Version, Git und nächste Entscheidungen

Keine Schema- oder Migrationsdatei geändert; Anwendungsversion 1.1.8 beibehalten. Keine manuelle SQL-Ausführung erforderlich. Keine Produktionsdaten oder Originaldateien gelöscht. Keine Permission-Spalten oder impliziten Adminfreigaben ergänzt.

Lokale Abschnitte: `7c1b9375 document deletion routes and migration risks`, `93b1dfa3 unify transactional entity deletion checks`, `8fb50b06 preserve business cascades in deletion hooks`; der nachfolgende Routing-/Absicherungscommit ist über die Git-Historie identifizierbar.

Vor endgültiger Ablösung sind insbesondere die konkrete Lager-/Stornosemantik für Lieferscheine, Aufbewahrung abgeschlossener Anfragen/Snapshots, das gesonderte Tasks-/Campaigns-/SaaS-Rechtekonzept sowie der sichere Dateilebenszyklus zu klären. Die beiden fachlichen Löschregeln wurden konkret angefragt. Es wurde **kein Push, Merge, Tag oder Deployment** ausgeführt.

## Geänderte Dateien
- `application/controllers/TrashController.php`
- `application/layouts/scripts/layout.phtml`
- `application/layouts/scripts/plain.phtml`
- `application/modules/campaigns/controllers/CampaignController.php`
- `application/modules/contacts/controllers/ContactController.php`
- `application/modules/contacts/models/DbTable/Contactperson.php`
- `application/modules/ebay/models/DbTable/Listing.php`
- `application/modules/items/controllers/AttributeController.php`
- `application/modules/items/controllers/InventoryController.php`
- `application/modules/items/controllers/ItemController.php`
- `application/modules/items/controllers/ItemlistController.php`
- `application/modules/items/controllers/OptionController.php`
- `application/modules/items/controllers/PositionsetController.php`
- `application/modules/items/controllers/PriceruleposController.php`
- `application/modules/processes/controllers/PositionsetController.php`
- `application/modules/processes/controllers/ProcessController.php`
- `application/modules/purchases/controllers/PositionsetController.php`
- `application/modules/sales/controllers/PositionsetController.php`
- `application/modules/tasks/controllers/TaskController.php`
- `application/plugins/Acl.php`
- `application/plugins/State.php`
- `js/global.js`
- `library/DEEC/Controller/Action.php`
- `library/DEEC/Controller/DocumentAction.php`
- `library/DEEC/Controller/MultiEntityAction.php`
- `library/DEEC/Controller/PositionAction.php`
- `library/DEEC/Model/DbTable/Entity.php`
- `library/DEEC/Model/DbTable/Position.php`
- `library/DEEC/Permission.php`
- `tests/contacts/contact-deletion.php`
- `tests/deletion/README.md`
- `tests/deletion/baseline.json`
- `tests/deletion/cascades.php`
- `tests/deletion/database.php`
- `tests/deletion/database.py`
- `tests/deletion/evidence.md`
- `tests/deletion/inventory.php`
- `tests/deletion/module-permissions.php`
- `tests/deletion/pipeline.php`
- `tests/deletion/report.md`
- `tests/deletion/routes.md`
- `tests/deletion/status.md`
- `tests/documents/calculation.php`
- `tests/items/itemlist-regression.php`
- `tests/security/fixtures/tenant-access.php`
- `tests/security/pageblocks.php`
- `tests/security/tenant-access-http.py`
- `tests/ui/delete-apply-browser.py`
- `tests/ui/standard-area-browser.py`

## Ergänzung 23.11.2026: Lieferscheine

Die bestätigte vollständige Löschsperre ist über die gemeinsame Pipeline einschließlich Trash-Weiterleitung umgesetzt; 47 Ziele sind jetzt zentral zugeordnet, vier verbleiben im Raw-Legacyweg. Die frühere Beschreibung von fünf Altzielen und ungeklärter Lieferscheinregel ist damit überholt. Prüfung, Einschränkungen und konkrete Tests stehen in [deliveryorders.md](deliveryorders.md).

## Ergänzung 23.11.2026: Anfragen und Initialisierung

48 Ziele sind jetzt der gemeinsamen Fachcontroller-Pipeline zugeordnet, drei explizite Raw-Legacyziele verbleiben. `contacts/inquiry` nutzt das Model für Status-, Angebots- und Dokumentationsschutz. Wegen nachgewiesener Lücken in der E-Mail-Zuordnung ist derzeit auch bei `new`/`in_progress` keine verlässliche Ausschlussprüfung möglich: konsequente Sperre, keine vermutete Freigabe. Positive Autorisierung und negative fachliche Fälle sind geprüft; eine positive Anfrage-Löschung wird ausdrücklich nicht als möglich oder getestet behauptet. Weitere Belege und Prüfzahlen: [inquiries.md](inquiries.md).

Die gemeinsame Controller-Initialisierung bereitet bei Delete-Requests keine Anhang-/Cacheverzeichnisse mehr vor. Der neue Test `initialization.php` reproduzierte den bisherigen Seiteneffekt vor der Änderung und besteht jetzt mit den tatsächlichen Produktions-Initialisierungen von Lieferschein und Anfrage. Keine SQL-, Versions- oder Migrationsänderung; keine produktiven Daten/Dateien verwendet. Die verbleibenden Grenzen des ursprünglichen Gesamtauftrags gelten weiterhin.

## Aktualisierte Spezialaktions- und UI-Abnahme

Der nachfolgende Abschnitt ist abgeschlossen: [special-phase.md](special-phase.md). Er aktualisiert Datei-/Kalender-/Browsernachweise und repariert den Lifecycle-Testaufbau. Aktuell 90 Routen: 49 Pipelineziele, 16 nicht registrierte, 11 gesperrte sowie 14 erhaltene Spezialaktionen. Historische Ergebnisse oben ersetzen diese aktuelle Einordnung nicht.
