# Vollständige Lieferschein-Löschsperre

Fachentscheidung und Umsetzung: 23.11.2026. `sales/deliveryorder` darf vollständig nicht gelöscht werden, einschließlich Entwürfen ohne nachweisbare Lagerverknüpfung. Fehlende Verknüpfungen beweisen nicht das Ausbleiben früherer Lagerbewegungen. Die spätere Freigabe ist ein separater fachlicher Auftrag.

`Sales_DeliveryorderController::canDeleteRow()` verweigert die Löschung. Die allgemeine Pipeline behält ihre vorherigen Berechtigungs-, Mandanten-, Objekt- und Dokumentprüfungen sowie den JSON-Teilergebnisvertrag. Fachliche Ablehnung erfolgt vor `beforeDelete()`, Softdelete, Reihenfolgeänderungen und `afterDelete()`; es gibt keine Positionslöschung, Lagerkorrektur oder sonstige Folgearbeit. Formularaufrufe behalten den Redirect mit Flashmeldung, JSON liefert `ok=false`, leere `deletedIds` und `blockedIds`/`blockedReasons`. Entwürfe erhalten eine verständliche DE/EN-Sperrmeldung. Bereits ausgestellte/abgeschlossene/stornierte Belege behalten zusätzlich den allgemeinen Readonly-Grund. Fehlende Delete-Rechte bleiben HTTP 403.

Die zentrale Zielliste führt direkte Buttons und alte `trash/add`-Requests zum selben Fachcontroller. Kein zweiter Geschäftsablauf verbleibt in Trash.

## Prüfung der entfernten Legacy-Logik

Der alte Trash-Zweig rief `Items_Model_DbTable_Ledger::getLedgers()` und `deleteLedger()` auf; beide APIs existieren nicht. Die vorherige SQL-Fixture belegte deshalb lediglich Fehler 500 und Rollback, keine funktionierende Rückbuchung. Die vorhandenen Referenzfelder des Ledgers belegen keine verlässliche historische Lieferscheinzuordnung. Es wurde weder eine Ersatzzuordnung geraten noch eine neue Ledger-Methode implementiert.

Mit der Weiterleitung entfielen der Lieferschein-Ledgerzweig und der generische Positionszweig. Für die vier verbliebenen Altziele Inquiry/Client/Config/Module existieren keine entsprechenden `*pos`-Modelle; der Zweig hatte dort keine Wirkung. Die ursprüngliche statische Inventur bleibt unverändert.

Vor einer späteren Freigabe sind tatsächliche Lager-Schreibwege, Herkunft und Bedeutung historischer Referenzen, Buchungs- und Stornofälle, Entwurfsübergänge, Mandantenbesitz sowie konkurrierende Lageränderungen anhand belastbarer Quellen zu untersuchen. Erst danach darf ein belegter atomarer Rückbuchungsvertrag beschlossen werden. Keine automatische Nacharbeit an vorhandenen Daten.

## Verifikation

- `php tests/deletion/deliveryorders.php`: 58 neue Assertions; zuvor rot, nach Umsetzung grün. Einzel-/Mehrfach-, direkte JSON-/Formular- und Trash-Requests, Entwürfe mit/ohne synthetische Referenz, ausgestellte/abgeschlossene/stornierte Belege, fehlende Rechte, fremde/fehlende IDs. Der Adapter protokolliert jeden Updateversuch; Hooks würden den Test gezielt scheitern lassen. Keine Schreibversuche oder Hookaufrufe bei Ablehnung.
- `python3 tests/deletion/database.py`: isolierte InnoDB-Transaktions-/Konkurrenzsuite und 276 Assertions mit vollständigem `structure.sql`; direkte und weitergeleitete Sperren mit Snapshots von Lieferscheinen, Positionen, Gruppen, Ledger, Beständen und Planung.
- `python3 tests/ui/notifications.py`: jeweils 1.987 Prüfungen bei 1280px und 390px, einschließlich DE/EN-Sperrgrund, Deduplizierung, unveränderten Zeilen und ausbleibender Navigation/Erfolgsmeldung.

Keine Schemaänderung, Migration, Versionsänderung oder manuelle Datenbanknacharbeit erforderlich. Tests verwenden ausschließlich isolierte Fixtures; kein Produktionszugriff, kein Push.

Ergänzung im nachfolgenden Anfrage-Absicherungsblock: Auch die tatsächliche Controller-Initialisierung überspringt jetzt jede Anhang-/Cacheverzeichnisvorbereitung bei Delete-Requests; `php tests/deletion/initialization.php` prüft dies mit gültigen und fehlenden Rechten (sechs Assertions). Damit ist auch der vor der Fachprüfung mögliche Dateisystemseiteneffekt ausgeschlossen.
