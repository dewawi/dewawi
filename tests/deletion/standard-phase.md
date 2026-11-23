# Fortsetzung der Standard-Löschmigration

Stand: 23.11.2026, Ausgangscommit f69f4d73, Arbeitsbaum zu Beginn sauber. Die früheren Lieferschein-/Anfragesperren und Tasks-/Campaigns-Rechteentscheidungen bleiben erhalten. Keine Produktionsdaten, Schema- oder Versionsänderungen.

## Artikel-Tagzuordnungen

Einziger verbliebener klar belegter Standardfall außerhalb der gemeinsamen Action war `items/tag/delete`: eigene Single-ID-Action, leere Erfolgsantwort, keine eigene Autorisierung bei direkter Action-Ausführung, kein Batch-/Trashvertrag. Die Daten liegen in `tagentity`, die Definitionen in `tag`; Löschen entfernt nur die Zuordnung per Softdelete und verändert weder Artikel noch Tagkatalog. Der Parent ist tatsächlich `entityid`, nicht `parentid`.

`Items_TagController` verwendet die vorhandene `DEEC_Controller_MultiEntityAction`. Add/Edit/Index bleiben bestehen; zusätzliche geerbte Actions werden im tatsächlichen Init abgelehnt. `getDb()` verwendet das bestehende Tagentity-Model, `canDeleteRow()` begrenzt auf `items/item`; die geerbte Parentprüfung erfordert ein erreichbares Item und vorhandene Item-Delete-Rechte. Owner-/Childkontext folgen den bestehenden Serverprüfungen. Kein Item-Modell als Löschziel, keine neue Modell-/Serviceebene.

Das gemeinsame Tagentity-Model kennzeichnet Zuordnungen jetzt mit ihrem tatsächlichen Parentfeld `entityid` und ausdrücklich ohne eigene Hierarchiekinder. Das verhindert sowohl Sortierung über mehrere Artikel hinweg als auch vermeintliche Hierarchiesperren bei zufällig gleichen Artikel-/Zuordnungs-IDs; Contacts-Tags teilen diesen belegten flachen Datenvertrag. Sortierung bleibt auf Owner/Modul/Controller/Entity begrenzt.

JSON und die historischen Inline-Formularaufrufe liefern nun denselben JSON-Vertrag mit `ok`, `deletedIds`, `blockedIds` und `blockedReasons`. Ungültige IDs HTTP 400, fehlende Rechte 403, fachlich nicht zugängliche Zuordnungen als HTTP-200-Teilergebnis. Das ersetzt für direkte Tag-Formulare den früheren leeren Erfolg bzw. 404 bei unerreichbaren Zeilen; generische MultiForm-/Toolbarhandler verwenden bereits diesen Vertrag. Arrays gültiger IDs sind jetzt vorgesehen. JSON-/Inlinebatches sind eine Transaktion: fachliche Sperren erlauben Teilerfolg, technische Fehler rollen alle Löschungen/Sortierungen/Hooks des Requests zurück. Wiederholte IDs oder Requests führen keinen zweiten Hook aus.

`getDeleteTargets()` enthält Items/Tag und versorgt Layouts, Frontend und Trash. `trash()` und `deleteEntity()` behalten Bestätigung, Loading und Auswahl; einzig der schon vorhandene Zielmechanismus führt jetzt zum Fachcontroller. Alte Trash-Aufrufe werden normal dorthin weitergeleitet.

## Nachweise für diesen Block

- `php tests/deletion/item-tags.php`: 119 Assertions; Einzel/Batch, Formular/JSON, gültige/fehlende Rechte, gemischter/gesperrter Kontext, fremder Mandant und Parent, gelöschter Parent, erlaubte Parentfreigabe, gleiche numerische IDs, Wiederholung, Hook genau einmal und Rollback. Vor der Umsetzung roter Verhaltenstest.
- `python3 tests/deletion/database.py`: isolierte InnoDB-Suite, vollständiges structure.sql; aktuell 292 Kaskaden-/Routingprüfungen einschließlich 45 positiver Standardziele direkt und über Trash. Neue echte Tag-Triggerfehler beweisen atomaren Rücklauf von Softdelete, Reorder und Hookeffekt. Bestehende Inquiry-Konkurrenzsuite: 27 Assertions.
- `php tests/security/item-tags.php`: 79 bestehende Sicherheits-/Kompatibilitätsfälle; der frühere negative Single-Array-Fall ist jetzt zulässiger Batchinput und wird in der neuen Suite positiv geprüft. Add-/Edit-Schutzfälle bleiben erhalten; der geänderte Antwortvertrag wird mit unveränderten Daten negativer Fälle geprüft.
- `php tests/security/contact-tags.php`: 74 Assertions bestanden.
- Browserfixture verwendet die tatsächliche serverseitige Zielliste. DE/EN, Artikel-Tag-Direktziel, Inline-Teilergebnis, Abbruch ohne Request, Listenauswahl, Fehler/Retry, Loadingfreigabe, Refresh und Übersetzungen bei 1280px und 390px.

## Abgeschlossener Legacy-Abbau

Der gesamte letzte Raw-Fallback im Trash ist entfernt: keine dynamische Modellinstanziierung, eigene Transaktion, canDelete-/Hierarchie-/Dokumententscheidung, Softdelete-Schleife oder eigene Erfolgs-/Flashlogik. Es existiert nur die normale Forward-Weiterleitung an registrierte Fachcontroller nach POST-/JSON-/ID-/Rechteprüfung und dem bisherigen technischen Ownerkontext. Kein neuer Dispatcher, Controllerwrapper oder Service wurde eingeführt. Die vorhandene zentrale Zielliste ist zugleich die Grenze der gemeinsamen Standardaction: autorisierte nicht registrierte Ziele werden vor getDb()/beginTransaction() mit 404 abgelehnt. Ohne Recht bleibt es bei 403. Gültige Einzel-/Batch-IDs und der alte JSON-id-Vertrag bleiben erhalten; zusätzliche unvalidierte Aliasse ersetzen keine bestätigte Legacy-Auswahl.

Die letzten drei Raw-Ziele sind fachlich nicht sichere Standardfälle: Client und Module sind globale Tabellen ohne `clientid`, Config unterstützt keinen Softdelete (`deletedField=null`). Adminflag und generischer Toolbarbutton definieren keine Kaskade für Mandantenhistorie, Konfiguration oder globale Modulkataloge. Die generische Modelllöschung wird daher auch direkt nicht mehr versucht. Die übrigen 13 nicht registrierten Standardrouten betreffen Projektionen/fehlende Modelle oder bereits explizit auf andere Actions begrenzte Workflows. Jede konkrete Begründung steht in status.md. Rechte-, Objekt- und bestehende Init-Sperren werden dadurch nicht aufgehoben.

Sieben Integrations-Altaktionen (Ebay Account/Index/Listing/Log/Order, Shops Account/Log) griffen auf falsche oder nicht vorhandene Itemmodelle zu oder besaßen keinen belegten Integrations-/Listing-Löschvertrag. Ihre mutierenden Altzweige und pauschalen Erfolgsflashes sind entfernt; die zuständigen Controller verweigern HTTP 403 mit strukturierter, übersetzbarer Fehlerrückmeldung. Sie bleiben beim bisherigen Controllerstamm, damit keine neuen geerbten Schreibactions freigegeben werden. Log-Leseberechtigungen für Admins bleiben erhalten; daraus folgt keine fachliche Löschfreigabe. Keine externen API-Aufrufe und keine Dateien/Tabellen werden dabei verändert. Die drei schon gesperrten Artikel-Altcontroller wurden nicht erneut umgebaut.

Das eigene Init von Admin/Media wird zusätzlich gegen Verzeichnisvorbereitung bei delete geschützt; die generische Init-Sperre aus der vorherigen Phase konnte dieses Override nicht erfassen. Tatsächliche Initialisierungen von Client/Config/Module/Index/Info/Media wurden mit einem Directory-Spy und einem Adapter geprüft, der jeden fachlichen Tabellenzugriff fehlschlagen lässt. Shipping/Shoppayment/Updates und Shops/Order behalten ihre bereits bestehenden eigenen Init-/Workflow-Allowlisten. Der Updater wurde nicht verändert.

Der Kompatibilitätsendpunkt liefert bei GET jetzt 405 mit Allow: POST, bei malformed/empty JSON oder leerem Ziel 400, ohne Recht 403 und bei autorisierten unbekannten Zielen 404. Dies vereinheitlicht die bisherigen unspezifischen HTTP-200-Fehler. Die schon gesperrten Artikelziele erhalten dort jetzt ebenfalls den generischen 404 statt des alten Trash-Sonderfalls 403; direkte Artikelcontroller bleiben bei 403. Bestehende JavaScriptfehlerbehandlung zeigt eine verständliche Ablehnung, entfernt keine Zeile und gibt Loading/Requestlocks wieder frei.

## Vollständige aktuelle Einordnung

90 deklarierte/geerbte Delete-Routen: 49 gemeinsame Ziele (45 positiv mit Installationsschema geprüft; Tasks/Campaigns ohne explizite Rechte und Lieferscheine/Anfragen fachlich gesperrt), 16 nicht registrierte Standardziele, 10 explizit gesperrte Altaktionen, sechs Positions-, vier Gruppen-, eine Preisregel- und vier Datei-/Kalenderaktionen. Für jede Route sind Quelle, tatsächlicher Methodenbesitzer und Hooks in current-routes.json abgelegt; status.md begründet die verbleibenden Fälle. Statische Gesamtinventur: 190 Methoden-, 169 Mutations- und 276 UI-/Constraint-Kandidaten. Das sind Suchkandidaten, keine Zahl funktionierender Löschbuttons. Baseline und ursprüngliche Evidence wurden nicht verändert.

### Verbleibende notwendige Sonderfälle

| Typ | Verbleibender Ablauf / konkrete Grenze |
|---|---|
| Positionen (6), Gruppen (4), Preisregelpositionen (1) | Bestehende Parentlocks, Berechnungen und Antwortverträge bleiben erhalten. Kein Standard-Softdelete auf Positionstabellen aus Trash möglich. Umstellung auf einen anderen Fachvertrag wäre zusätzliche Arbeit. |
| Calendar/Index | Vorhandene Autorisierung, CSRF, Teilnehmer-/Einladungssemantik im zuständigen Service. Kein generischer Tabellenbatch als Ersatz. |
| Contacts/Attachment, Default/Media | Vorhandene Objekt-/Owner-/Archiv-/Pfadprüfungen und Dateien. SQL kann physische Dateioperationen nicht zurückrollen; gemeinsamer JSON-Buttonvertrag ersetzt keinen Dateilebenszyklusnachweis. |
| Admin/Export | Eigene Dateiliste unter dem Benutzer-Mandantenpfad mit Dateilistenindizes; kein Entity-/JSON-Batchvertrag. Kein vollständiger Lösch-/Konkurrenztest für den Dateilistenworkflow, keine automatische Ersatzzuordnung auf Tabellen-IDs. |
| Nicht registrierte Standardziele | Konkrete Einzelbegründungen pro Route in status.md; keine Model-Aliasse oder Kaskaden geraten. Spätere Freigaben benötigen einen belegten Daten-/Fachvertrag. |
| Gesperrte Integrationen | Falsche/fehlende Modelle, globale Logdateien bzw. ungeklärter lokaler/remote Listing-/Account-/Ordervertrag; keine simulierte sichere Integrationslöschung. |

## Frontend- und Aufrufprüfung

Beide internen Layouts liefern die tatsächliche zentrale Zielkonfiguration. Gemeinsame Kopf-/Fuß-/Inline-/Edittoolbars, Listeneinzelaktionen, MultiForm-Deletebuttons und `deleteEntity()` gehen weiterhin über den bestehenden `trash()`-Handler. Registrierte Ziele verwenden direkt den Fachcontroller; ältere Clients ohne Zielkonfiguration sowie bestehende explizite Trash-Aufrufer verwenden den geprüften Forward. Die neuen Artikel-Tagfälle testen DE/EN, Bestätigung/Abbruch, Auswahl, Loading/Disabled, Teilergebnisse, unveränderte gesperrte Zeilen, Fehlerwiederholung, dynamischen Listenrefresh und erhaltene Meldungen. Ein zusätzlicher tatsächlicher Init-Test verhindert, dass die neue Tag-Vererbung copy/select/get/history unbeabsichtigt freigibt.

`js/settings.js` wird im Plain-Layout weiterhin geladen und enthält `deleteSetting()` für alte Admin/Settings-Views. Es existiert jedoch kein zuständiger SettingsController für diese Ziele; die Funktionen überschreiben weder trash() noch deleteEntity(). `js/trash.js` besitzt keinen belegten Layout-/Controller-Include. Alte deleteImage-/clients.phtml-/Settings-Aufrufquellen bleiben als verwaiste bzw. nicht belegte Quellen in der Inventur, keine funktionierenden Standardlöschungen. Diese Assets/Views wurden nicht spekulativ entfernt oder an andere Modelle umgeleitet. Weil noch solche Quellen und ältere Clients existieren, bleibt Trash als reiner Kompatibilitätsendpunkt erhalten.

## Transaktions- und Sicherheitsabnahme

Die gemeinsame Action behält bestehende IDs, ACL, Owner, Rowlocks, Objekt-/Parentprüfungen, Modellregeln und Hooks. Fachliche Ablehnungen passieren vor Hooks und Writes. Erfolgreiche Hooks laufen genau einmal innerhalb derselben Transaktion; Fehler rollen deren SQL-Effekte zurück. Die Registrierung ist eine technische Voraussetzung, keine neue Rechte- oder SaaS-Freigabe.

JSONbatches sowie MultiEntity-/Tag-Inlineformulare verwenden eine Transaktion für den ganzen Request; fachliche Sperren liefern bestätigte Teilresultate, technische Fehler leere deletedIds nach Gesamtrollback. Andere historische normale Formularbatches behalten bestätigte Einzeltransaktionen und stoppen bei technischem Fehler mit den vorherigen Commit-IDs. Diese Semantik wurde ausdrücklich beibehalten und durch pipeline.php, neue Tagsuites und InnoDB-Fehlerinjektion geprüft. Es gibt keine zweite fachliche Pipeline im Kompatibilitätscontroller.

Die vorherigen vollständigen Lieferschein-/Inquiry-Sperren sind unverändert positiv als Sperren getestet. Tasks/Campaigns bleiben ohne explizite serverseitige Rechte fail closed, unabhängig von Adminflag oder Verantwortlichkeit. Mandantenbesitz, zulässige Parentfreigabe und Userrechte werden getrennt geprüft. Ein zentraler Backend-SaaS-Entitlementdienst ist weiterhin nicht belegt; vorhandene Prüfungen wurden nicht ersetzt und keine Featurebedeutung erfunden. Neue Spalten/Freigaben oder Adminausnahmen wurden nicht eingeführt.

## Tatsächlich ausgeführte Prüfungen der gesamten Phase

| Befehl / Suite | Ergebnis |
|---|---|
| `php tests/deletion/coverage.php` | 90 statisch und per Reflection klassifizierte Routen, 49 zentrale Ziele; Modellfreiheit des Trash und Vollständigkeit der Dokumentation/Snapshot geprüft. Kein DB-Bootstrap. |
| `php tests/deletion/unsupported.php` | 172 Assertions für alle 16 nicht registrierten und sieben Integrationsrouten, Single/Batch, Formular/JSON, explizite/fehlende Rechte, Trash, keine Transaktion/Businessreads/Writes; sechs echte Admininitialisierungen, zusätzliche geerbte Tagactions und malformed/GET-Antworten. Vor Umsetzung roter Verhaltenstest. |
| `php tests/deletion/item-tags.php` | 119 Assertions, oben beschrieben. |
| `php tests/deletion/pipeline.php` | 44 Kernassertions einschließlich bestehender Formular-Einzelcommitsemantik. |
| `php tests/deletion/module-permissions.php` | 255 kumulative Assertions, einschließlich Tasks/Campaigns/Parents und Raw-Positionsmodell-Verbot. |
| `php tests/deletion/deliveryorders.php`, `inquiries.php`, `initialization.php` | 58 / 65 / 6 Assertions; bestätigte Sperren einschließlich Init-Seiteneffekten unverändert. |
| `python3 tests/deletion/database.py` | Isolierte MariaDB; bestehende InnoDB-Batch-/Konkurrenzsuite, 292 Schema-/Kaskaden-/Routingassertions und 27 Inquiry-Konkurrenzassertions bestanden. Keine vorhandene Datenbank genutzt. |
| `python3 tests/security/tenant-access-http.py` | 168 echte Apache-HTTP-Fälle in Root und Unterverzeichnis; JSON/Direkt/Trash, neue Tagsingle-/Mehrfachfälle, fehlende Rechte auch mit Adminflag, Parentsharing und fremde/inkonsistente Kontexte. |
| `python3 tests/ui/notifications.py` | Jeweils 2.019 Assertions bei 1280px/390px, tatsächliches JS und tatsächliche Zielkonfiguration, DE/EN einschließlich neuer Tagfälle und strukturierter 400/403/404/405-Ablehnungen. |
| `python3 tests/ui/button-release-audit.py --engine chromium --standard-actions` | 1.184 Assertions mit vollständigen tatsächlichen Layouts und JS; 72 DE/EN-Profile bei 320/390/768/1280px, Kopf/Fuß/Inline/Edit, Bestätigung, Auswahl, Loading, Fehler/Retry und Refresh. Kontrollierte Geschäftsantworten. |
| `php tests/ui/delete-apply-buttons.php` | 165 Grund-, 2.451 gemeinsame Renderer-/Layout- und 1.738 Delete-/Apply-Assertions. |
| `php tests/security/item-tags.php`, `contact-tags.php`, `contactpersons.php`, `tests/contacts/contact-deletion.php` | 79 / 74 / 66 / 16 Assertions bestanden. |
| `php tests/security/permissions.php`, `admin-access.php`, `tenant-access.php`, `pageblocks.php` | 450 / 68 / 269 / 74 Assertions bestanden. |
| `php tests/security/document-edits.php`, `tests/documents/calculation.php` | 7.422 / 736 Assertions bestanden. |
| `php tests/security/attachments.php`, `file-access.php` | 269 / 430 Assertions bestanden; reine Testdateien und synthetische Daten. |

PHP-Syntaxprüfungen aller 20 geänderten PHP-Dateien dieser Phase, Python-Parsing der geänderten Skripte und `git diff --check` bestanden.

`php tests/documents/lifecycle.php` wurde erneut unverändert ausgeführt und scheitert weiterhin bei Zeile 107: Die In-Memory-Fixture enthält keine Tabelle documentrevision, die der aktuelle Finalize-/Revision-Service abfragt. Der Fehler tritt beim Finalisieren auf, vor den späteren Generierungsprüfungen; die Suite enthält keine Löschaufrufe. Dies ist keine neue Regression der gemeinsamen Delete-Action und wird **nicht als bestanden** gemeldet. Ein unbelegter Ersatz für die Revisionsprüfung wurde nicht eingeführt; die separate Fixturepflege bleibt offen.

Die Dateisystem-/Datenbank-Gesamtabnahme von Export/Kalender und sämtlichen speziellen Positions-/Import-/Lager-Rennen wurde in dieser Phase nicht wiederholt. Die vorhandenen Schutzsuiten und die oben genannten kontrollierten Browserantworten sind kein vollständiges authentifiziertes Browser-/DB-E2E aller 90 Routen oder aller SaaS-/Mandantenprofile. Kein Node-Syntaxcheck (Node nicht installiert); die tatsächlichen JS-Dateien wurden in Chromium ausgeführt.

## Abschluss und verbleibender Auftrag

Die vollständige Erfassung und Vereinheitlichung der **nachweisbar sicheren Standardfälle** dieser Phase ist abgeschlossen. Kein Raw-Fallback oder zweite fachliche Löschimplementierung verbleibt im Trash. Die ausdrücklich abgegrenzten komplexen Sonderfälle und späteren Freigaben bleiben sichtbar; sie verhindern keine der jetzt verifizierten sicheren Standardumstellungen.

Keine Anwendungsversion, SQL-Struktur, Migration oder produktive Daten/Dateien geändert. Keine manuelle SQL-Ausführung nötig. Keine Veröffentlichung, kein Push, Merge, Tag oder Deployment. Lokale Commits werden im Abschlussbericht mit exakten Hashes/Messages ausgewiesen.
