# Migrationsstatus pro Route

Quellen: unveränderte Ausgangsmatrix `routes.md`, aktuelle statische Inventur und `DEEC_Controller_Action::getDeleteTargets()`. Stand 23.11.2026. **Keine vollständige fachliche oder dynamische Gesamtabnahme.** 49 Ziele verwenden die Pipeline, davon vollständig fachlich gesperrte Lieferscheine und derzeit mangels verlässlicher Ausschlussnachweise gesperrte Anfragen, 45 mit positiven Tests gegen structure.sql und zwei (Tasks/Campaigns) im unveränderten Schema absichtlich gesperrt. Bei diesen beiden wurden ausdrücklich konfigurierte Berechtigungen ausschließlich in isolierten In-Memory-Fixtures positiv geprüft; das autorisiert keine neuen Permission-Spalten.

| Route | Aktueller Zustand | Nachweis / Restbedarf |
|---|---|---|
| `admin/category/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/client/delete` | Nicht als UI-Ziel migriert | Explizit verbliebene Trash-Ziele; Client/Module ohne normale tenantbezogene Entity-Semantik, Config ohne Softdelete. Keine Globalsystemobjekte automatisch freigeben |
| `admin/config/delete` | Nicht als UI-Ziel migriert | Explizit verbliebene Trash-Ziele; Client/Module ohne normale tenantbezogene Entity-Semantik, Config ohne Softdelete. Keine Globalsystemobjekte automatisch freigeben |
| `admin/country/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/currency/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/deliverytime/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/export/delete` | Notwendiger Spezialablauf erhalten | Attachments/File-access grün; Kalender-/Export-Gesamtworkflow hier nicht vollständig neu ausgeführt; Datei/DB-Atomarität offen |
| `admin/footer/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/index/delete` | Nicht als UI-Ziel migriert | Geerbte Action ohne passendes Standardmodell, mit Init-/ACL-Sperre oder ohne nachgewiesenen Deletebutton; siehe Ausgangsmatrix. Kein fehlendes Modell erfunden |
| `admin/info/delete` | Nicht als UI-Ziel migriert | Geerbte Action ohne passendes Standardmodell, mit Init-/ACL-Sperre oder ohne nachgewiesenen Deletebutton; siehe Ausgangsmatrix. Kein fehlendes Modell erfunden |
| `admin/manufacturer/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/media/delete` | Nicht als UI-Ziel migriert | Geerbte Action ohne passendes Standardmodell, mit Init-/ACL-Sperre oder ohne nachgewiesenen Deletebutton; siehe Ausgangsmatrix. Kein fehlendes Modell erfunden |
| `admin/menu/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/menuitem/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/module/delete` | Nicht als UI-Ziel migriert | Explizit verbliebene Trash-Ziele; Client/Module ohne normale tenantbezogene Entity-Semantik, Config ohne Softdelete. Keine Globalsystemobjekte automatisch freigeben |
| `admin/page/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/pageblock/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/paymentmethod/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/permission/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/shipping/delete` | Nicht als UI-Ziel migriert | Geerbte Action ohne passendes Standardmodell, mit Init-/ACL-Sperre oder ohne nachgewiesenen Deletebutton; siehe Ausgangsmatrix. Kein fehlendes Modell erfunden |
| `admin/shippingmethod/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/shop/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/shoppayment/delete` | Nicht als UI-Ziel migriert | Geerbte Action ohne passendes Standardmodell, mit Init-/ACL-Sperre oder ohne nachgewiesenen Deletebutton; siehe Ausgangsmatrix. Kein fehlendes Modell erfunden |
| `admin/slide/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/slug/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/tag/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/taxrate/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/template/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/uom/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/updates/delete` | Nicht als UI-Ziel migriert | Geerbte Action ohne passendes Standardmodell, mit Init-/ACL-Sperre oder ohne nachgewiesenen Deletebutton; siehe Ausgangsmatrix. Kein fehlendes Modell erfunden |
| `admin/user/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `admin/warehouse/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `calendar/index/delete` | Notwendiger Spezialablauf erhalten | Attachments/File-access grün; Kalender-/Export-Gesamtworkflow hier nicht vollständig neu ausgeführt; Datei/DB-Atomarität offen |
| `campaigns/campaign/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | HTTP 403 ohne explizite Rechte (auch Admin/Verantwortlicher); positive/negative In-Memory-Tests für Hauptobjekt, Position, Preisregel und Kommentare; kein neues Rechtekonzept |
| `campaigns/position/delete` | Spezialablauf erhalten; eigene Löschberechtigung, strikte IDs und Parentvergleich unter Lock ergänzt | calculation, document-edits, module-permissions; keine vollständige Browser-/SQL-Abnahme jeder Positionstypkombination |
| `contacts/address/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `contacts/attachment/delete` | Notwendiger Spezialablauf erhalten | Attachments/File-access grün; Kalender-/Export-Gesamtworkflow hier nicht vollständig neu ausgeführt; Datei/DB-Atomarität offen |
| `contacts/bankaccount/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `contacts/contact/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `contacts/contactperson/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `contacts/email/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `contacts/inquiry/delete` | Gemeinsame Action und Trash-Weiterleitung; Model schützt Status, Angebote und technische Dokumentation; ungeklärte Kommunikation fail closed | inquiries.php / inquiries-db.php: keine Mutation, Shop-Owner bleibt korrekt; konkurrierende Status-/Quote-/Review-Schreiber geprüft. Keine positive Löschfreigabe mangels Kommunikationszuordnung; siehe inquiries.md |
| `contacts/internet/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `contacts/phone/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `contacts/tag/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `default/comment/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `default/media/delete` | Notwendiger Spezialablauf erhalten | Attachments/File-access grün; Kalender-/Export-Gesamtworkflow hier nicht vollständig neu ausgeführt; Datei/DB-Atomarität offen |
| `ebay/account/delete` | Legacy erhalten; ACL sperrt fehlende Module fail closed; bestehende ausdrückliche Log-Adminregel erhalten | Falsche/fehlende Item-Modelle bzw. ungesicherter API-/Integrationsvertrag; kein erfundener Ersatz. Kein vollständiger positiver Löschtest |
| `ebay/index/delete` | Legacy erhalten; ACL sperrt fehlende Module fail closed; bestehende ausdrückliche Log-Adminregel erhalten | Falsche/fehlende Item-Modelle bzw. ungesicherter API-/Integrationsvertrag; kein erfundener Ersatz. Kein vollständiger positiver Löschtest |
| `ebay/listing/delete` | Legacy erhalten; ACL sperrt fehlende Module fail closed; bestehende ausdrückliche Log-Adminregel erhalten | Falsche/fehlende Item-Modelle bzw. ungesicherter API-/Integrationsvertrag; kein erfundener Ersatz. Kein vollständiger positiver Löschtest |
| `ebay/log/delete` | Legacy erhalten; ACL sperrt fehlende Module fail closed; bestehende ausdrückliche Log-Adminregel erhalten | Falsche/fehlende Item-Modelle bzw. ungesicherter API-/Integrationsvertrag; kein erfundener Ersatz. Kein vollständiger positiver Löschtest |
| `ebay/order/delete` | Legacy erhalten; ACL sperrt fehlende Module fail closed; bestehende ausdrückliche Log-Adminregel erhalten | Falsche/fehlende Item-Modelle bzw. ungesicherter API-/Integrationsvertrag; kein erfundener Ersatz. Kein vollständiger positiver Löschtest |
| `items/attribute/delete` | HTTP 403 im direkten Controller und in Trash; keine Datenänderung | Vorher falsches Item-Modell. Negativtests mit normalen Benutzern/Admin. Fachlichen Ersatz gesondert belegen; Imports unverändert |
| `items/inventory/delete` | HTTP 403 im direkten Controller und in Trash; keine Datenänderung | Vorher falsches Item-Modell. Negativtests mit normalen Benutzern/Admin. Fachlichen Ersatz gesondert belegen; Imports unverändert |
| `items/item/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `items/itemlist/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `items/ledger/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `items/option/delete` | HTTP 403 im direkten Controller und in Trash; keine Datenänderung | Vorher falsches Item-Modell. Negativtests mit normalen Benutzern/Admin. Fachlichen Ersatz gesondert belegen; Imports unverändert |
| `items/position/delete` | Spezialablauf erhalten; eigene Löschberechtigung, strikte IDs und Parentvergleich unter Lock ergänzt | calculation, document-edits, module-permissions; keine vollständige Browser-/SQL-Abnahme jeder Positionstypkombination |
| `items/positionset/delete` | Spezialablauf erhalten; eigene ACL, strikte ID und Parent/Setlock; Items jetzt eine atomare Transaktion | calculation in sales/purchases/processes; echte atr/opt-SQL-Fehler/Rollback und Reorder |
| `items/pricerule/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `items/pricerulepos/delete` | Spezialablauf mit Berechnung erhalten; eigene ACL und zusätzliche Tasks-/Campaigns-Löschrechte | module-permissions, calculation, document-edits; vollständige SQL-/UI-Abnahme aller Preisregelkontexte offen |
| `items/stock/delete` | Nicht als UI-Ziel migriert | Geerbte Action ohne passendes Standardmodell, mit Init-/ACL-Sperre oder ohne nachgewiesenen Deletebutton; siehe Ausgangsmatrix. Kein fehlendes Modell erfunden |
| `items/stockplanning/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `items/tag/delete` | Gemeinsame Action über MultiEntity; UI direkt; Trash leitet weiter | item-tags.php 119 gezielte Assertions; bestehende Tag-Sicherheitssuite und positive SQL-Direkt-/Kompatibilitätstests; Parent/Context, Reorder und Fehler-Rollback belegt |
| `items/variant/delete` | Nicht als UI-Ziel migriert | Geerbte Action ohne passendes Standardmodell, mit Init-/ACL-Sperre oder ohne nachgewiesenen Deletebutton; siehe Ausgangsmatrix. Kein fehlendes Modell erfunden |
| `processes/position/delete` | Spezialablauf erhalten; eigene Löschberechtigung, strikte IDs und Parentvergleich unter Lock ergänzt | calculation, document-edits, module-permissions; keine vollständige Browser-/SQL-Abnahme jeder Positionstypkombination |
| `processes/positionset/delete` | Spezialablauf erhalten; eigene ACL, strikte ID und Parent/Setlock; Items jetzt eine atomare Transaktion | calculation in sales/purchases/processes; echte atr/opt-SQL-Fehler/Rollback und Reorder |
| `processes/process/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `purchases/position/delete` | Spezialablauf erhalten; eigene Löschberechtigung, strikte IDs und Parentvergleich unter Lock ergänzt | calculation, document-edits, module-permissions; keine vollständige Browser-/SQL-Abnahme jeder Positionstypkombination |
| `purchases/positionset/delete` | Spezialablauf erhalten; eigene ACL, strikte ID und Parent/Setlock; Items jetzt eine atomare Transaktion | calculation in sales/purchases/processes; echte atr/opt-SQL-Fehler/Rollback und Reorder |
| `purchases/purchaseorder/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `purchases/quoterequest/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `sales/creditnote/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `sales/deliveryorder/delete` | Gemeinsame Action; vollständige fachliche Löschsperre einschließlich Entwürfen; UI direkt und Trash-Weiterleitung | deliveryorders.php und isolierte SQL-Tests: keine Änderungen/Folgearbeiten; bestehende ACL/Readonly-Prüfungen erhalten. Ledgerzuordnung separat untersuchen; siehe deliveryorders.md |
| `sales/invoice/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `sales/position/delete` | Spezialablauf erhalten; eigene Löschberechtigung, strikte IDs und Parentvergleich unter Lock ergänzt | calculation, document-edits, module-permissions; keine vollständige Browser-/SQL-Abnahme jeder Positionstypkombination |
| `sales/positionset/delete` | Spezialablauf erhalten; eigene ACL, strikte ID und Parent/Setlock; Items jetzt eine atomare Transaktion | calculation in sales/purchases/processes; echte atr/opt-SQL-Fehler/Rollback und Reorder |
| `sales/quote/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `sales/reminder/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `sales/salesorder/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | Positiver SQL-Test direkt und über Kompatibilitätsroute; getDeleteTargets darf nur die zentrale Action aufrufen |
| `shops/account/delete` | Legacy erhalten; ACL sperrt fehlende Module fail closed; bestehende ausdrückliche Log-Adminregel erhalten | Falsche/fehlende Item-Modelle bzw. ungesicherter API-/Integrationsvertrag; kein erfundener Ersatz. Kein vollständiger positiver Löschtest |
| `shops/log/delete` | Legacy erhalten; ACL sperrt fehlende Module fail closed; bestehende ausdrückliche Log-Adminregel erhalten | Falsche/fehlende Item-Modelle bzw. ungesicherter API-/Integrationsvertrag; kein erfundener Ersatz. Kein vollständiger positiver Löschtest |
| `shops/order/delete` | Nicht als UI-Ziel migriert | Geerbte Action ohne passendes Standardmodell, mit Init-/ACL-Sperre oder ohne nachgewiesenen Deletebutton; siehe Ausgangsmatrix. Kein fehlendes Modell erfunden |
| `statistics/customer/delete` | Nicht als UI-Ziel migriert | Geerbte Action ohne passendes Standardmodell, mit Init-/ACL-Sperre oder ohne nachgewiesenen Deletebutton; siehe Ausgangsmatrix. Kein fehlendes Modell erfunden |
| `statistics/quote/delete` | Nicht als UI-Ziel migriert | Geerbte Action ohne passendes Standardmodell, mit Init-/ACL-Sperre oder ohne nachgewiesenen Deletebutton; siehe Ausgangsmatrix. Kein fehlendes Modell erfunden |
| `statistics/reporting/delete` | Nicht als UI-Ziel migriert | Geerbte Action ohne passendes Standardmodell, mit Init-/ACL-Sperre oder ohne nachgewiesenen Deletebutton; siehe Ausgangsmatrix. Kein fehlendes Modell erfunden |
| `statistics/turnover/delete` | Nicht als UI-Ziel migriert | Geerbte Action ohne passendes Standardmodell, mit Init-/ACL-Sperre oder ohne nachgewiesenen Deletebutton; siehe Ausgangsmatrix. Kein fehlendes Modell erfunden |
| `tasks/position/delete` | Spezialablauf erhalten; eigene Löschberechtigung, strikte IDs und Parentvergleich unter Lock ergänzt | calculation, document-edits, module-permissions; keine vollständige Browser-/SQL-Abnahme jeder Positionstypkombination |
| `tasks/task/delete` | Gemeinsame Action; UI direkt; Trash leitet normal weiter | HTTP 403 ohne explizite Rechte (auch Admin/Verantwortlicher); positive/negative In-Memory-Tests für Hauptobjekt, Position, Preisregel und Kommentare; kein neues Rechtekonzept |

## Zählung

| Kategorie | Routen |
|---|---|
| pipeline | 49 |
| unmigrated | 16 |
| special | 4 |
| position | 6 |
| legacy | 7 |
| blocked | 3 |
| group | 4 |
| price | 1 |
| tag | 0 |

Trash besitzt zusätzlich zur Weiterleitung nur noch **drei ausdrücklich zugelassene Altziele**: admin/client, admin/config und admin/module. Alle anderen nicht migrierten dynamischen Modellnamen werden abgelehnt; insbesondere sales/quotepos und tasks/taskpos können keine Parent-/Belegsperren umgehen. Die drei fehlerhaften Artikelziele erhalten HTTP 403. Die Listen sind keine Rechtefreigaben: Route-ACL und Objektscope bleiben erforderlich.

Die notwendigen Spezialactions (Dateien, Kalender, Positionen/Preisregeln/Gruppen) sind keine neu eingeführte zweite generische Pipeline. Die Restimplementierung im Trash ist ausdrücklich Übergangscode und verhindert die Erklärung einer vollständigen Ablösung.
