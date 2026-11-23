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

Die weitere technische Bestandsaufnahme und der Abbau des verbliebenen Trash-Fallbacks folgen innerhalb dieser Phase; der bisherige Gesamtstatus wird dabei fortgeschrieben.
