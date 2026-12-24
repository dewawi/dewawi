# Tag-System – technische Bestandsanalyse (Phase 1)

Stand: 6. Dezember 2026. Ausschließlich Analyse; keine Funktions-, Daten-, Schema- oder Versionsänderung.

## 1. Ergebnis und Aussagegrenzen

Die Tabellen `tag` (Definition) und `tagentity` (Zuordnung) sind als gemeinsame Grundlage brauchbar. Eine konsistente interne Katalogverwaltung fehlt jedoch. Kontakt-Bulkfunktionen besitzen bereits Kontextprüfung, Transaktionen, Sperren und wiederholbare Ergebnisse und müssen erhalten bleiben. Einzelzuordnung, Artikel und Admin sind unterschiedlich weit modernisiert. Die vorhandene Admin-Tagverwaltung ist keine unmittelbar verwendbare ERP-Verwaltung.

Nachgewiesen sind insbesondere:

* Hinzufügen einer Kontakt- oder Artikel-Tagzeile speichert bereits eine aktive Zuordnung mit `tagid = 0`.
* Eine Namenseingabe wird über `change` gespeichert. Mehrfaches Speichern unterschiedlicher Zwischenstände erzeugt ungenutzte Definitionen. **Ein Schreibzugriff pro Tastendruck ist nicht nachgewiesen und entspricht nicht den untersuchten Handlern.**
* Ändern eines Namens im Datensatz ersetzt dessen Zuordnung; es benennt keine Definition um. Die bisherige Definition bleibt bestehen.
* URLs, E-Mail-Adressen und NBSP als alleiniger Inhalt können Definitionen werden. Dafür ist keine Verwechslung mit einem E-Mail-Feld erforderlich. Ob konkrete historische Einträge so entstanden, ist unbekannt.
* Kontakte suchen SQL-basiert nach Namen und reaktivieren gelöschte Definitionen. Artikel vergleichen aktive Namen strikt in PHP und erstellen sonst neu. Zwei parallele Kontakt-Erstellungen können denselben Namen zweimal anlegen.
* Die Datenbank verhindert weder doppelte aktive Definitionen/Zuordnungen noch verwaiste oder kontextfremde Referenzen.
* Admin-Typfilter ignoriert den Typ; Shopfilter prüft nur `shopid`. Admin-Erstellung/-Bearbeitung enthält veraltete Methodenaufrufe und Formularfelder, die dem Schema widersprechen.

Die vorhandene private Datenbankkonfiguration enthält ausschließlich einen Abschnitt `production` mit lokalem Host. Das belegt keine Entwicklungsdatenbank. **Keine Verbindung mit diesen Zugangsdaten wurde hergestellt.** Deshalb gibt es keine belastbare Aussage über Anzahl, tatsächliche Kollation, zusätzliche Spalten oder Migrationshistorie einer bestehenden Installation und keine Zuordnung der Befunde zu einzelnen Bestandsnamen. Abschnitt 6 liefert separat ausführbare, ausschließlich lesende Abfragen. Alle Datenbankexperimente verwendeten neue temporäre MariaDB-Instanzen ohne Netzwerkzugang und ausschließlich synthetische Daten.

Analysierter Codeausgangspunkt: `68fa7fd6` (`isolate archive completeness cli fixture`). Während der Analyse wurde unabhängig `773578a6` (`record phase 4a stability verification`) erstellt; dieser umfasst die anfänglich fremd geänderten README-/Architektur-Audit-Dateien. Diese Dateien wurden durch die Tag-Analyse weder bearbeitet noch gestagt. Die relevanten Befunde beziehen sich auf den lokalen Code, nicht auf eine angenommene GitHub-Version.

## 2. Architektur und vollständiger Speicherablauf

### 2.1 Kontext und Modelle

Ein interner Katalog wird faktisch durch `(clientid, module, controller, shopid = 0)` beschrieben: Kontakte `contacts/contact`, Artikel `items/item`. Öffentliche Shop-Tags verwenden `shops/category` und eine konkrete `shopid`. Eine Zuordnung trägt `clientid`, `module`, `controller`, `entityid` und `tagid`, aber **keine eigene Shop-ID**. Bei Shop-Kategorien ergibt sich die Shopgrenze aus Definition und Kategorie.

`Application_Model_DbTable_Tag` verwaltet Definitionen, `Application_Model_DbTable_Tagentity` Zuordnungen. Achtung auf die Namen: `Contacts_Model_DbTable_Tag` erbt vom Zuordnungsmodell, `Admin_Model_DbTable_Tag` verwaltet dagegen Definitionen. `Shops_Model_DbTable_Tag` und `Tagentity` lesen öffentlich über `DEEC_Model_DbTable_SiteEntity` und `SiteContext`.

`DEEC_Model_DbTable_Entity` stellt `getById()`, `getByIdForUpdate()`, `create()`, `createForParent()`, `updateById()`, `deleteById(s)()` und Ordering bereit. Die üblichen ID-Lese-/Schreibzugriffe enthalten Mandant und `deleted = 0`; rohe `fetchAll()/insert()/update()` sind dadurch nicht automatisch fachlich abgesichert. `setClientId()` überschreibt den Mandanten explizit. `Application_Plugin_Client::routeShutdown()` setzt bei freigegebenen Parent-Modulen den effektiven Eigentümer; `DEEC_Permission::getObjectContext()` prüft Modulfreigabe, Objekt und Berechtigung. Ein neuer Admin-Einstieg darf nicht einfach den Benutzer-Mandanten als Eigentümer annehmen.

### 2.2 Kontakte: Oberfläche → Controller → Datenbank

1. `Contacts_Form_Contact` definiert ein `multi`-Element `tag`. `MultiEntityLoader::populate()` lädt `Contacts_Model_DbTable_Tag::getByParentId()` → `getTagEntities()`. `DEEC_Form::renderMultiElementHtml()/renderMultiRow()/renderMultiItem()` rendern Kontext und Zeilen. Die Kontaktkarte nutzt dieselbe Grundlage im Readonly-Modus; `Contacts_ContactController::buildViewForm()` lädt die Tags ausdrücklich mit Eigentümer-ID nach.
2. `DewawiToolbar.actions['multi-add']` in `js/global.js` ruft `createEntity()` mit Parent-ID und Parent-Kontext auf: POST `/contacts/tag/add`.
3. `Contacts_TagController` erbt `DEEC_Controller_MultiEntityAction::addAction()`: Transaktion, `validateMultiCreate()`, `validateContactParent()`, `canAccessParent()`, `createForParent()` und Ordering. `getCreateDefaults()` setzt **immer `tagid = 0`**. Es wird kein eingegebener Name und keine ausgewählte Tag-ID verarbeitet. Commit erfolgt vor dem Rendern der HTML-Antwort.
4. `input` markiert die Eingabe nur als ungespeichert. Der delegierte `change`-Handler für `.dw-multiform__item` ruft `saveEntity()` → `edit()` auf: POST `/contacts/tag/edit/id/<Zuordnungs-ID>`, Feld `tag`.
5. `MultiEntityAction::editAction()` lädt Zuordnung und Parent, validiert das Teilformular und beginnt eine Transaktion. `Contacts_TagController::beforeMultiUpdate()` filtert `trim(strip_tags(...))`, entfernt `tag` aus den Werten und setzt `tagid`: leer → `0`, sonst `findOrCreate(title, 'contacts', 'contact')`.
6. `validateMultiUpdate()` prüft aktive Definition, Kontaktkontext, `shopid = 0` und eine bestehende aktive Zuordnung desselben Tags zum Parent. Bei Fehler Rollback; andernfalls `updateById()`, Commit und JSON mit `ok/id/values/display`.

`findOrCreate()` trimmt ASCII-Randzeichen, sucht innerhalb Mandant/Modul/Controller/Shop 0 mit SQL `title = ?`, sortiert `deleted ASC, id ASC`, nimmt also bevorzugt die älteste aktive Definition. Gibt es nur einen Treffer mit `deleted = 1`, wird diese ID reaktiviert. Frühere gelöschte Zuordnungen bleiben gelöscht; bereits aktive Zuordnungen zu dieser Definition werden durch die Wiederherstellung wieder sichtbar. Andere positive `deleted`-Werte werden nicht ausdrücklich behandelt. Es gibt keine Sperre vor dem Namensvergleich und keinen Unique Constraint.

Eine Eingabezeile ist **kein Katalogeditor**: Ein Wechsel von A nach B ändert nur `tagentity.tagid`; A bleibt mit derselben Bezeichnung vorhanden. Leeren setzt die aktive Zeile wieder auf 0. Es existiert kein Tag-spezifischer Cancel-/Escape-Rollback. Nur eine ausdrückliche Löschaktion entfernt die Zuordnung per Soft Delete. Abbrechen eines Dialogs/Navigieren nimmt bereits bestätigte HTTP-Schreibzugriffe nicht zurück. Rendering oder Übertragung kann nach dem Commit fehlschlagen; dann kann eine gespeicherte, im Browser nicht dargestellte Leerzeile zurückbleiben.

### 2.3 JavaScript-Ereignisse und Auswahl

| Ereignis | Nachgewiesenes Verhalten |
| --- | --- |
| Tippen / `input` | `global.js:499` markiert Dirty-/Unsaved-Status; kein Tag-POST in diesem Handler. |
| Geänderter Text verliert Fokus | Browser löst normalerweise `change` aus; Multi-Handler `global.js:384` speichert die Zeile. Auch `.editableValue` hat einen `change`-Handler (`:773`). |
| Unveränderter Fokuswechsel | Kein tagbezogener Schreibhandler nur für Fokusverlust gefunden. |
| Enter | Keine eigene Tag-Erstellungsbestätigung und kein Tag-Enter-Handler. Implizites Formular-Submit/Browser-Verhalten hängt vom Formular ab; hier nicht als eigener End-to-End-Tagtest gemessen. |
| Escape / Schließen | Globale Modalsteuerung kann schließen, aber bereits gespeicherte Definitionen/Zuordnungen nicht zurückrollen; kein Tag-Cancel-Verfahren. |
| Bestehende Auswahl | Kontakt-Bulkdialog verwendet eine Auswahl aktiver Kontakte-Tags. Einzelkontakt-Zeile ist Freitext. Artikel-API unterstützt `tagid` beim Hinzufügen. |
| Wiederholung nach unbekannter HTTP-Antwort | Globale Request-Sperren schützen laufende Clientaktionen, ersetzen aber keine serverseitige Idempotenz über Requests/Browser hinweg. |

`edit()` hat einen generischen Sonderzweig für ein positives `data.tagid`, der auf `/tag/add/tagid/...` umleitet und `parentid` sendet. Dies ist **kein einheitlich passender Auswahlvertrag**: Kontakt-Add ignoriert Tag-ID und erzeugt eine Leerzeile; Artikel-Add verlangt `itemid`, nicht lediglich `parentid`. Eine zukünftige Auswahl muss explizit auf den jeweiligen gemeinsamen Endpunkt abgestimmt werden. Die beiden Freitextformulare bieten aktuell keine durchsuchbare Bestandsauswahl, keine Vorschau und keine ausdrückliche Neuerstellungsbestätigung.

### 2.4 Artikel

`Items_TagController` erbt zwar `MultiEntityAction`, überschreibt aber `init/add/edit` und verwendet diese generischen Speicheraktionen nicht:

* `addAction()` verlangt POST, eine positive `itemid`, prüft aktiven Artikel im effektiven Mandanten und optional eine bestehende Tag-ID. Ohne ID wird eine aktive 0-Zuordnung angelegt. Ordering wird in PHP berechnet. Es gibt keine umfassende Add-Transaktion.
* `editAction()` prüft ID, stringförmigen Namen, aktive eigene Zuordnung, `items/item` und aktiven Parent. Formularfilter plus `trim(strip_tags())`; anschließend `getTags('items', 'item')` und striktes `array_search(..., true)`. Fehlender Treffer → `addTag()`, sonst Dublettenprüfung. Leerer Name → `tagid = 0`. Definitionserstellung und Zuordnungsupdate sind nicht atomar; ein Fehler nach dem Insert kann eine ungenutzte Definition hinterlassen.
* Gelöschte Definitionen werden nicht wiederverwendet. `getTags()` ohne dritten Parameter schränkt Shop-ID nicht ein. Eine aktive Definition mit `items/item, shopid > 0` ist auswählbar, obwohl der später verwendete Zuordnungs-Join nur `shopid = 0` sichtbar macht.
* `deleteAction()` nutzt die gemeinsame transaktionale Löschpipeline einschließlich `getItemTagEntity()/canDeleteRow()`, Parentprüfung und Ordering. Die Artikel-Zuordnung darf nicht den Artikel oder Katalog löschen.
* Im **aktuellen** `Items_Form_Item` fehlt ein Tag-Multifeld; `item/edit.phtml` rendert dieses Formular. `ItemEditViewModel` lädt Tags, aber der aktuelle `ItemController::buildEditViewModel()` überschreibt den Standardaufbau. Daher ist aus den alten Endpunkten kein funktionierender aktueller Artikel-Tageditor abzuleiten. Die Artikel- und Inventarlisten besitzen `renderTags()`, laden aber in ihren `buildIndexView()`-Methoden keine `tagEntities` nach. Diese Teile sind unvollständig verdrahtet, im Gegensatz zur Kontaktliste.

### 2.5 Bulk und Transaktionen

`js/contacts.js` öffnet den bestehenden Dialog und sendet `ids/tagid/operation` an `/contacts/contact/tags`. `Contacts_ContactController::tagsAction()` erlaubt maximal 100 ausgewählte Eingabe-IDs, validiert ID-Formate und Operation, sperrt Definition und alle Kontakte mit `getByIdForUpdate()`, prüft Kontext/Shop und führt `assignToContacts()` oder `removeFromContacts()` in einer Transaktion aus. Ergebnisvertrag: `ok`, `operation`, ganzzahlige `changed/unchanged`, `message`. Wiederholtes Hinzufügen erzeugt im sequenziellen Ablauf keine Dubletten, Entfernen soft-löscht alle passenden aktiven Zuordnungen. Das Recht ist `contact/edit`.

Diese Sperren serialisieren kooperierende Bulkzugriffe auf dieselbe Definition. Sie schützen nicht vor Einzelzuordnungen, die diese Sperre nicht mitnehmen. Der Import validiert seine Definition vor Transaktionsbeginn und nutzt anschließend `assignToContacts()`; seine Sperrstrategie ist nicht identisch mit Bulk. Kontakt-Einzelbearbeitung ist atomar, aber ohne Parent-/Definitions-`FOR UPDATE` beim Dublettencheck. Artikel-Add/Edit sind nicht atomar. Die Löschpipeline `DEEC_Controller_Action::deleteRows()` sperrt ausgewählte Zeilen in ID-Reihenfolge, führt Soft Delete, Ordering und Hooks in einer Transaktion aus und fängt auch `Throwable`; Multi-Add/Edit fangen nur `Exception`. Alle Pfade müssen bei späteren Katalogsperren gemeinsam berücksichtigt werden.

## 3. Inventar der Zugriffe und Abhängigkeiten

Die Inventarisierung erfolgte über Tabellenbezeichner, Modellklassen, `tagid`, `getTags`, `getTagEntities` und dynamische Formular-/Modellauflösung in `application`, `library/DEEC`, JavaScript und Installation. HTML-Elementnamen, kryptografische GCM-Tags und die separate OpenCart-Spalte `oc_product_description.tag` sind keine Zugriffe auf das DEWAWI-Tag-System. (Nachtrag: Die OpenCart-Anbindung wurde nach 1.2.2 entfernt.)

| Datei/Klasse und relevante Methoden | Lesen / Schreiben / Bedeutung |
| --- | --- |
| `application/models/DbTable/Tag.php` – `getTags`, `getSelectOptions`, `findOrCreate`, `addTag` | Eigene aktive Definitionen; SQL-Namenssuche auch gelöschter Definitionen; Wiederherstellung oder Erstellung. Geerbte CRUD-Methoden sind zusätzlich verfügbar. |
| `application/models/DbTable/Tagentity.php` – `getTagEntities`, `getTagEntitiesForParents` | Aktive eigene Zuordnungen, Join mit aktiver gleichmandantiger/-kontextiger Definition und Shop 0. Einzelabfrage LEFT JOIN behält ungültige/0-Zeilen mit NULL-Titel; Batch INNER JOIN unterdrückt sie. Keine fachliche Parentprüfung im Modell. |
| Dasselbe – `existsForParent`, `getAssignedParentIds`, `deleteForParents`, `addTagEntity`, `updateTagEntity`, `deleteTagEntity` | Dubletten-/Bulkabfragen, optional `FOR UPDATE`, Erstellen und Soft Delete. Modellaufrufer müssen gültigen Tag/Parent gewährleisten; `updateTagEntity` lässt nur `tagid` zu. |
| `contacts/models/DbTable/Tag.php` – `getByParentId`, `getSelectOptions`, `assignToContacts`, `removeFromContacts` | Zuordnungsadapter, interner Kontaktkatalog Shop 0, Bulk und Import. Keine Katalogmutation selbst. |
| `contacts/controllers/TagController.php`, `contacts/forms/Tag.php` | Transaktionale Freitextzuordnung, automatische Definitionserstellung/-reaktivierung; gemeinsame Löschung. |
| `contacts/controllers/ContactController.php` – `buildIndexView`, `tagsAction`, `executeContactImport`, `afterDelete`, `buildViewForm`, `buildEditViewModel` | Batchanzeige, Bulk, Bestands-Tagzuweisung beim bestätigten Import, Löschen der eigenen Kontakt-Zuordnungen, Karte/Bearbeitung. |
| `contacts/models/Get.php::tags`, `contacts/services/ContactEditViewModel.php::build` | Alte/zusätzliche Lesepfade zu denselben Modellen. Formularbeladung erfolgt außerdem durch `MultiEntityLoader`. |
| `contacts/forms/Contact.php`, `Toolbar.php`, `Import.php`; `contacts/views/scripts/contact/{index,edit,view,import,map}.phtml`; `contacts/models/List/Contacts.php::renderTags` | Freitext, Bestandsauswahl, Bulkdialog, HTML-escaped Badges und Filter. Listenjoin gruppiert Datensätze; die Badge-Schleife dedupliziert gleiche Titel/Zuordnungen nicht selbst. |
| `contacts/services/ContactExportService.php` – `loadRelatedData`, `createList` | Export lädt gültige Kontakt-Tags mit explizitem Eigentümer, CSV enthält Bezeichnungen. Ein Rename verändert zukünftige Exporte. |
| `contacts/models/Map.php`, `GeocodingBatch.php`, `js/contacts-map.js`, `application/cli/contact-geocoding-dry-run.php` | Kontakt-Tagfilter in Karte/Geocoding; keine Tagmutationen. Unveränderte Filter-ID-Verträge erhalten. |
| `items/controllers/TagController.php`, `items/forms/Tag.php` | Separater Artikel-Schreibpfad, oben beschrieben. |
| `items/models/Get.php::tags`, `items/services/ItemEditViewModel.php`, `items/services/ItemExportService.php::export` | Eigene Artikel-Tags lesen, Export mit kommagetrennten Namen; Artikel-Export nutzt Einzelzuordnungs-LEFT-JOIN und kann leere Werte übernehmen. |
| `items/models/List/{Items,Inventories}.php::renderTags`, `items/forms/Toolbar.php`, `items/models/Entity/Item.php` | Darstellungs-/Filterkomponenten; Badge-Beladung und Editor fehlen im aktuellen Hauptformular. Itemfilter besitzt anders als Contactconfig kein festes `tagShopId = 0`. |
| `library/DEEC/List/Query.php::applyTagFilter` | Gemeinsamer INNER JOIN auf aktive Zuordnung und eigene aktive Definition gleichen Kontexts; optional Shop-ID; Gruppierung der Hauptdatensätze verhindert vervielfachte Listeneinträge. |
| `application/controllers/helpers/Options.php::loadBySource/resolveModelClass`, `Params.php::getParams/readValue` | `source: tag` löst zuerst Modulmodell, dann Application-Modell auf. Params liest POST bzw. URL/Route vor Cookie. Das erklärt persistierende Tagfilter und direkte Links. Kein separater Tag-Favoriten-/Saved-Filter-Katalog gefunden. |
| `application/views/helpers/Tags.php`; `application/layouts/scripts/layout.phtml`; `Toolbar.php` | Sidebarlink `/.../index/tagid/<ID>`, Auswahl und Filterbeschriftung. Helper übersetzt dynamische Titel vor der Ausgabe; zwei verschiedene gespeicherte Titel könnten deshalb gleich angezeigt werden. Diese Möglichkeit wurde nicht mit Bestandsübersetzungen belegt. |
| `library/DEEC/Form.php`, `Controller/MultiEntityAction.php`, `Controller/Action.php`, `Model/DbTable/Entity.php`; `application/controllers/helpers/MultiEntityLoader.php`; `application/views/helpers/MultiForm.php` | Dynamisches Laden, Rendern, Speichern, Kopieren, Sortieren und Löschen; Modelldetails/Zeilen-ID unterscheiden sich von Definitions-ID. |
| `js/global.js`, `js/contacts.js` | Auto-Save-/Create-/Delete-/Modalverträge, Auswahl bestehender Bulk-Tags. |
| `admin/controllers/TagController.php`; `admin/models/DbTable/{Tag,Tagentity}.php`; `admin/models/Get.php`; `admin/forms/{Tag,Toolbar,ToolbarInline}.php`; `admin/models/List/Tags.php`; `admin/views/scripts/tag/{index,edit}.phtml`; `admin/views/helpers/AdminMenu.php` | Legacy-Katalogverwaltung, Inhalt/Sortierung/Slug und Löschsperre bei Verwendung. Keine Merge-/Clear-/Verwendungsstatistik. Details Abschnitt 5. |
| `shops/models/DbTable/{Tag,Tagentity}.php`; `shops/controllers/{Tag,Category}Controller.php`; `shops/views/scripts/{tag,category}/index.phtml` | Öffentliche Themenseiten und Kategorien-Verknüpfungen; `getByEntityId` prüft Definition, Shop und Kontext. `getByTagId` prüft eigene aktive Zuordnungen, der Controller lädt zuvor eine gültige Shopdefinition. Kategorien werden über die aktuelle Siteausgabe eingeschränkt. |
| `shops/models/Search.php`, `DbTable/Slug.php`, `DbTable/Slugredirect.php`; `shops/views/helpers/ShopBreadcrumbs.php`; `shops/controllers/SitemapController.php`; `library/DEEC/Site/Router.php` | Suche, Canonical, Slugauflösung/Redirects, Breadcrumb und Sitemap. `catalog`-Feature bleibt eigene Zugangsbedingung. |
| `admin/models/DbTable/{Slug,Slugredirect}.php` | Öffentliche URL-Verwaltung inklusive Tag-Ziele und Umleitungen. Kein Anlass für ERP-Rename, solche URLs zu ändern. |
| `admin/controllers/ExportController.php` | Vollständiger Mandanten-SQL-Export enthält `tag` und `tagentity`; keine fachliche Katalogbereinigung. |
| `contacts/models/DbTable/Emailattachment.php` | Dateiverwendungsprüfung kennt `admin/tag/image`, obwohl die aktuelle `tag`-Tabelle kein `image` besitzt; vorhandener Legacy-Vertrag, kein Grund für zusätzliche Tagspalten im ERP. |
| `install/config/structure.sql`, `update-1.1.0-1.1.1.sql`, `update-1.1.1-1.1.2.sql`, `tools/migrations/baseline-1.1.8.json` | Tabellen, frühere Shop-/Inhaltserweiterung und Indizes; frühere `tag.slug`-Spalte wurde wieder entfernt. Neue URL-Daten gehören in `slug`. |

Weitere Verwendungsbereiche:

* Sales- und Process-Toolbars haben `tagid` mit `source: tag`; dadurch können bestehende Definitionen dieser Kontexte gefiltert werden. Es wurde kein entsprechender zusätzlicher Tag-Schreibcontroller gefunden. Diese Kontexte dürfen nicht in Kontakt-/Artikelkataloge umgedeutet werden.
* Campaign- und Shop-Toolbars besitzen eine `tagid`-Auswahl ohne dynamische Quelle. `CampaignRecipientService::getRecipients()` setzt für Kontakte ausdrücklich `tagid = 0`, filtert Kategorien und Empfängerzustand; derzeit keine tagbasierte Kampagnensegmentierung. Nicht aufgrund eines Toolbarfeldes eine solche Funktion behaupten.
* `DEEC_PriceRule` sowie Artikel-Preisregelformular/-modell arbeiten mit Kategorien, Typ, Hersteller, Kontakt/Artikel, Preisen und Zeiträumen. Keine Tag-Abhängigkeit gefunden. Keine Kalkulation historischer Dokumente im Rahmen der Tagverwaltung vorsehen.
* Artikel-CSV-/Workbook-/Excel-/Technical-Import (`ItemController::importAction`, `items/services/{CsvImport,WorkbookImport,ExcelImport,TechnicalImport}.php`, `Item::importCsv`) enthält keinen Tag-Importpfad. Kontaktimport erstellt keine freien Namen, sondern weist nach Vorschau/Bestätigung eine ausgewählte bestehende Definition zu.
* `Itemlist`, `Stockplanning`, `Stock`, Kontaktanfragen und Shopaufträge schalten Tagfilter in ihrer Entityconfig aus; alte `Items_Model_Get::itemlists()`-Tagzweige sind kein implementierter Tagjoin.
* E-Mail-Werbesperren liegen in `DEEC_Emailsuppression`, `email_suppression*`, Versandprüfung in `DEEC_Email` und Empfängerabfragen. Tags dürfen weder Sperren erzeugen noch aufheben, und eine Tagbereinigung darf diese Tabellen/Versandzustände nicht anfassen.

Löschen/Kopieren/Wiederherstellen:

* Kontaktlöschung soft-löscht über `ContactController::afterDelete()` auch eigene `tagentity`-Zeilen; Definitionen bleiben erhalten. Aktive Zuordnungen zu vorher gelöschten Definitionen werden durch den LEFT JOIN weiterhin erfasst.
* Artikellöschung führt im vorhandenen `afterDelete()` eBay-/Slug-Nacharbeiten aus, löscht aber nicht ausdrücklich seine Tagzuordnungen. Eine Zuordnung kann damit aktiv auf einen gelöschten Artikel zeigen; gültige Verwendungszahlen müssen den Parent prüfen.
* Allgemeines `copyAction()/copyById()` kopiert die Hauptzeile, nicht automatisch Tagzuordnungen. Kontakt/Artikel haben keinen Tag-Kopierhook. Admin `afterCopy()` versucht dagegen hierarchische `tag`-Kinder mit `copyChilds(..., 'shops', 'tag')` zu kopieren; das ist nicht das Kopieren von `tagentity` und passt nicht zum aktuellen flachen Schema ohne `parentid`.
* `TrashController::addAction()` ist eine Kompatibilitätsweiterleitung zur autorisierten Löschaktion, kein Wiederherstellungsarchiv. Kein allgemeiner Tag-/Datensatz-Restoreablauf gefunden. Die spezielle Definitionsreaktivierung in `findOrCreate()` ist davon zu unterscheiden.

## 4. Ursachen, reproduzierbare Fehler und Risiken

| Befund | Beleg und Einordnung | Auswirkung |
| --- | --- | --- |
| F1 Persistierte Leerzeile | Bestehender Kontakt-Test plus zusätzliche In-Memory-Probe: `addBlankContactTag(12)` erhöht nur Zuordnungen, `tagid = 0`. Artikeltest deckt entsprechende Route ab. | Abbruch, Duplikatfehler oder Leeren können dauerhafte aktive Leerzuordnungen hinterlassen. |
| F2 Zwischenstand wird eigener Tag | Zusätzliche Probe: dieselbe Zeile nacheinander mit `Par`, `Partner` speichern. Zwei Definitionen, nur zweite zugeordnet. | Plausibler und reproduzierter Entstehungsweg für Fragmente/Schreibfehler. Historische Herkunft bleibt unbewiesen. |
| F3 Freie Adressbezeichnungen | Kontaktprobe mit `fixture@example.invalid` und `https://example.invalid/path`: beide werden unverändert Definitionen. | Keine Geschäftsregel gegen solche Inhalte; kein Beleg für technische Feldverwechslung. Nicht pauschal löschen. |
| F4 Unterschiedliche Namensgleichheit | Reales Fresh-Schema: Kontakt `Partner`, `partner`, ` Partner ` liefert dieselbe ID (`utf8mb3_general_ci`). Strikter Artikelvergleich findet `article` nicht in `Article`; zwei Definitionen sind zulässig. | Gleich aussehende/verwandte Namen, inkonsistente Wiederverwendung. Kollation der bestehenden Installation unbekannt. |
| F5 Unicode-Leerwert | Reales Modell akzeptiert allein U+00A0; `trim()` entfernt dieses Zeichen nicht. | Sichtbar leere Tags trotz Nichtleerprüfung. Keine NFC/NFKC-Normalisierung, keine Entfernung unsichtbarer Unicodezeichen; kombinierte Schreibweisen sind nicht zuverlässig gleichgesetzt. |
| F6 Race bei Definitionserstellung | Zwei reale PHP-Prozesse führen `findOrCreate('Race', ...)` aus; Testbarriere nach beiden leeren SELECTs. Beide Inserts erfolgreich, verschiedene aktive IDs. Nur `fetchRow` wird für das zeitliche Rendezvous erweitert. | Reale Race-Lücke nachgewiesen; Häufigkeit im Bestand unbekannt. |
| F7 Fehlende DB-Integrität | Reales Schema akzeptiert zwei aktive identische Zuordnungen zu nicht vorhandenem Parent 999. | Dubletten-/Waisenfreiheit hängt vollständig vom Aufrufer ab. Sequenzielle UI-Prüfung reicht bei Konkurrenz nicht. |
| F8 Automatische Reaktivierung | Kontakt-Test und Zusatzprobe: gelöschte Definition wieder aktiv, gelöschte Zuordnungen unverändert; vorher aktive alte Zuordnung bleibt aktiv. | Wiederbelebung früherer Verwendungen möglich; zentraler Löschvertrag muss das verhindern. |
| F9 Shopgrenze Artikel | Reale Probe fügt `items/item, shopid = 7` hinzu; `getTags('items','item')` enthält sie. Anzeigejoin verlangt dagegen Shop 0. | Auswählbare, später namenlos dargestellte Zuordnung. Nicht auf öffentlich gültige `shops/category`-Definitionen übertragbar. |
| F10 Adminfilter und Schema | Reale Probe: `getTags('contact')` und `getTags('item')` liefern denselben Katalog. `addTag(... parentid=0)` schlägt mit unbekannter Spalte fehl. | Ungeeignete Katalogtrennung und kaputte Legacy-Erstellung, siehe Abschnitt 5. |

Weitere aus Code belegte Risiken: kein explizites serverseitiges Namenslängenlimit passend zu `varchar(255)` in den Tagformularen; Fehler/Trunkierung hängen vom SQL-Modus ab. `utf8` im Schema bedeutet hier drei Byte, also keine allgemeine Emoji-Unterstützung. Artikel können nach einem Definitionsinsert bei späterem Speicherfehler Waisen hinterlassen; Kontakttransaktion rollt denselben Typ Fehler zurück (in realer InnoDB-Probe überprüft). Verlorene Änderungen an derselben Zuordnung sind mangels Versionsprüfung/Zeilensperre möglich. Für gleichzeitige Einzelzuordnungen zum selben Parent existiert eine Check-then-write-Lücke; diese spezifische Doppelzuordnungs-Race wurde nicht zusätzlich als Paralleltest ausgeführt.

Mehrfach angezeigte Bezeichnungen können aus mehreren Definitionen, mehreren aktiven Zuordnungen oder aus der Darstellung/Übersetzung stammen. `getTagEntitiesForParents()` und Badgeausgabe deduplizieren nicht nach Namen; `GROUP BY t.id` entfernt keine unterschiedlichen Zuordnungs-IDs. Die Hauptlisten-Gruppierung schützt nur vor mehrfachen Hauptdatensätzen. Diese Möglichkeiten müssen anhand repräsentativer Diagnosewerte unterschieden werden.

Sicherheit: Kontakt- und Artikel-Endpunkte haben Mandanten-/Parent-/Kontextprüfungen, die vorhandenen Negativtests bestehen. Globale ACL und CSRF sind zusätzlich erforderlich; direkter Controller-Test allein beweist ihre Ausführung im HTTP-Stack nicht. Admin ist über `Application_Plugin_Acl` grundsätzlich auf `user.admin` beschränkt. `Admin_Model_Get::tags(..., id)` verwendet dagegen einen rohen Join ohne Mandanten-/Definitions-Delete-/Shopprüfung und interpolierte WHERE-Werte. Der gefundene Admin-Aufruf liefert serverseitige Konstanten und eine geladene ID; eine unmittelbar ausnutzbare Fremdmandanten-URL-/SQL-Injection wurde nicht nachgewiesen. Der Lesepfad ist trotzdem keine geeignete wiederverwendbare Kernabfrage. `Admin_Model_DbTable_Tagentity::getTagentities()` enthält eine feste Shop-ID 100 und Felder, die gar nicht in `tagentity` existieren; keine produktive Nutzung dieser Methode im untersuchten Code gefunden.

## 5. Tatsächlicher Stand der Adminverwaltung

Der Menüeintrag steht nur unter **Shops** und verlinkt `/admin/tag/index/type/shop`. Die generischen ZF-Routen erlauben auch direkte URLs für `type/contact` oder `type/item`; dadurch entsteht keine funktionierende Bereichstrennung.

| Funktion | Bewertung im lokalen Code |
| --- | --- |
| Liste | Eigene aktive Definitionen, Sortierung nach `ordering`, keine echte Suche/Paginierung der Modellabfrage und keine Verwendungszahlen. `type`-Bedingung im Modell auskommentiert; `parentid` ebenfalls. Nur beim Controllerparameter `type=shop` wird `shopid` weitergegeben und als einfache Gleichheit gefiltert. `all` wird nicht eigens in „kein Shopfilter“ übersetzt. Shop 0 kann so interne Kontexte mischen. |
| Titeländerung | POST-Zweig kann ein gültiges `title` per `updateTag()` ID-erhaltend ändern; keine Zusammenführung/Uniqueness-/Vorschau-/Konkurrenzprüfung. Dieser einzelne Mechanismus ist wiederverwendbar. Er ist noch keine nutzbare gesamte Editseite. |
| Editseite GET | Ruft `$form->populate($tag)` auf. `Admin_Form_Tag` erbt vom aktuellen `DEEC_Form`, das diese Methode nicht besitzt. Reproduktion ergibt `Error: Call to undefined method Admin_Form_Tag::populate()`. Zusätzlich fehlt ein `slug`-Formelement, obwohl `$form->slug->setValue()` aufgerufen wird; View verwendet alte Element-Property-Ausgabe. |
| Neue Definition | `addAction()` ruft `getLatestOrdering()` mit drei Argumenten auf, geerbte Methode verlangt vier typisierte Argumente; Aufruf außerhalb des Transaktions-try. Außerdem kein sauberes Mapping von `type`/Shop auf `module/controller`, Formular erwartet u. a. `parentid`, Schema hat diese Spalte nicht. Kein funktionierender aktueller ERP-Createflow. |
| Formulardaten | `image`, `shortdescription`, `minidescription`, `parentid`, `type`, `language` sind im Formular, aber fehlen in `tag`; `shopid/module/controller` sind dort nicht als ERP-Kontext beschrieben. Keine Schemaerweiterung nur zur Wiederbelebung dieser Altlasten empfehlen. |
| Hierarchie/Sortierung/Kopie | Parentwechsel referenziert nicht vorhandenes `setOrdering()` und Legacy-Felder; `copyChilds()` setzt `parentid` voraus. Eigener `addAction/editAction` überschreibt generische Abläufe, daher beheben vorhandene `afterCreate/beforeEditSave/afterEditSave`-Hooks diese alten Aufrufe nicht automatisch. |
| Löschen | `canDeleteRow()` blockiert jede aktive eigene Zuordnung zum Tag. Verwendete Tags lassen sich damit gerade nicht mitsamt Zuordnungen löschen. Ungenutzte Definitionen können über die gemeinsame Löschpipeline soft-gelöscht werden; Shop-Slug wird im Hook entfernt. |
| Merge / Zuordnungen leeren | Nicht implementiert. |
| Shopinhalt und URLs | `title/header/description/footer` werden öffentlich ausgegeben. Slugänderung und Parentwechsel besitzen teilweise eigene Transaktionen. Suche, Canonical, Sitemap, Kategorie-Links und Redirects hängen daran. Diese Verträge sind zu erhalten; interne ERP-Aktionen dürfen keine Shop-Slughooks auslösen. |

Wiederverwendbar sind `DEEC_Form` mit den tatsächlichen Methoden `setValues/getElement/renderForm/isValidPartial/getFilteredValuesPartial`, `DEEC_List`, Toolbaraktionen, vorhandene Dialog-/AJAX-Verträge, tenantbezogene Entitymethoden, Übersetzungen und ACL/CSRF. Die alte komplette Admin-Form/Hierarchie ist kein geeigneter Kern. Der Shopzweig muss separat kompatibel bleiben und mit realem Fresh-Schema getestet werden; bestehende Slugtests prüfen auch Quelltextverträge und garantieren keine funktionierende GET-Editseite.

## 6. Schema, Bestandsdiagnostik und Versionsstand

### 6.1 Repository und isoliertes Schema

`structure.sql:3044` und `:3064` stimmen für Tagtabellen in Spalten/Indizes/Fremdschlüsseln mit dem eingefrorenen `baseline-1.1.8.json` überein. Im isolierten Import meldet MariaDB 10.11.14 die Alias-Kollation `utf8mb3_general_ci`.

| Tabelle | Felder / Indizes |
| --- | --- |
| `tag` | `id` INT AUTO_INCREMENT PK; `shopid` INT NOT NULL DEFAULT 0; `title/keyword/module/controller` VARCHAR(255) nullable; `header/footer/description` TEXT nullable; `ordering` DEFAULT 0; `clientid` INT NOT NULL; Erstellungs-/Änderungszeit und Benutzer; `deleted` TINYINT DEFAULT 0. Nur PK, kein Namens-/Kontextindex, kein Unique/FK. |
| `tagentity` | `id` PK; `tagid/entityid/clientid` INT NOT NULL; `module/controller` VARCHAR(255) nullable; Ordering, Metadaten und Soft Delete. Einzelindizes `tagid`, `entityid`, `module`, `controller`, `deleted`; keine zusammengesetzten Kontext-/Unique-Indizes und keine FKs. `tagid=0` ausdrücklich möglich. |

Die polymorphe `entityid` kann nicht durch einen einzigen konventionellen Fremdschlüssel auf mehrere Parenttabellen abgesichert werden. Kontext, Parent-Existenz, Mandant, Soft Delete und Shop müssen fachlich validiert werden. Es gibt keine Taghistorie mit Namens-Snapshots; Umbenennen wirkt überall auf zukünftige Darstellung/Exporte, nicht auf bereits erzeugte Dateien. SQL-Export oder Backup ist davon unabhängig.

Appversion `configs/version.php`: **1.1.8**. Git-Tag `1.1.8` und eingefrorene M1-Baseline sind vorhanden. Historisches `update-1.1.7-1.1.8.sql` wurde byteweise gegen Tag `1.1.8` verglichen: identisch, SHA-256 `3ba7aa1e20985927ca3af47240320e09dc7c945f8a05c5f585f84b1e01e636be`. Aktiver Registry-Übergang `1.1.8 → 1.1.9` enthält 001 Shipping, 002 Shipping Tax, 003 Payment, 004 Contact Geocoding, 005 Email Suppression. Keine Tagmigration dort. Das ist Entwicklungs-/Katalogstand, kein Nachweis angewandter Migrationen. `dewawi_schema_migration` und `dewawi_system_update` einer bestehenden Installation wurden nicht gelesen oder initialisiert.

### 6.2 Separat ausführbare lesende SQL-Abfragen

Die folgenden Blöcke enthalten nur `SELECT`/`SHOW`, keine DDL, temporären Tabellen, Variablen oder DML. Sie wurden syntaktisch und mit synthetischen Daten am isolierten Repository-Schema überprüft (siehe Abschnitt 9). Im gewünschten, durch den Betreiber eindeutig identifizierten Datenbankkontext ausführen; Ergebnisse ausschließlich aggregiert weitergeben. Bei großen Beständen zuerst den Abfrageplan und ein geeignetes Zeitfenster prüfen. Der hier beschriebene Auftrag hat keine Bestandsbereinigung durchgeführt.

**A – Identität und tatsächliches Schema.** Ausgabe von `DATABASE()` dient der eigenen Zuordnung, nicht der Veröffentlichung von Zugangsdaten. Erst diese Metadaten mit Abschnitt 6.1 vergleichen.

```sql
SELECT DATABASE() AS database_name, VERSION() AS server_version;
SHOW CREATE TABLE tag;
SHOW CREATE TABLE tagentity;
SHOW INDEX FROM tag;
SHOW INDEX FROM tagentity;
SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME IN ('tag','tagentity','dewawi_schema_migration','dewawi_system_update');
SELECT TABLE_NAME, COLUMN_NAME, COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT,
       CHARACTER_SET_NAME, COLLATION_NAME
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('tag','tagentity')
ORDER BY TABLE_NAME, ORDINAL_POSITION;
SELECT TABLE_NAME, COLUMN_NAME, REFERENCED_TABLE_NAME, REFERENCED_COLUMN_NAME
FROM information_schema.KEY_COLUMN_USAGE
WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('tag','tagentity')
  AND REFERENCED_TABLE_NAME IS NOT NULL;
```

M1-/M2G-Tabellen nur **falls vorhanden** mit `SHOW CREATE TABLE` prüfen und danach die bestehende lesende M1-Inspektion anhand `install/config/migrations/README.md` verwenden; keine Baseline registrieren oder Ausführung anstoßen. Eine fehlende Tabelle oder vorliegende Zielobjekte ohne passende Historie bedeuten keine genehmigte Initialisierung.

**B – Definitionen und Zuordnungen nach Eigentümer/Kontext.** `deleted_other` macht unerwartete Statuswerte sichtbar.

```sql
SELECT clientid, module, controller, shopid, COUNT(*) AS definitions,
       SUM(deleted=0) AS active, SUM(deleted=1) AS deleted,
       SUM(deleted NOT IN (0,1)) AS deleted_other,
       SUM(title IS NULL OR TRIM(title)='') AS empty_ascii_names
FROM tag GROUP BY clientid,module,controller,shopid;
SELECT clientid, module, controller, COUNT(*) AS assignments,
       SUM(deleted=0) AS active, SUM(deleted=1) AS deleted,
       SUM(deleted=0 AND tagid=0) AS active_zero,
       SUM(deleted=1 AND tagid=0) AS deleted_zero
FROM tagentity GROUP BY clientid,module,controller;
```

**C – Namensdubletten ohne Ausgabe der Namen.** Erst byteidentisch, dann nach tatsächlicher DB-Kollation. Gruppen jeweils innerhalb desselben Katalogs, nur aktive Definitionen. Keine automatische Zusammenführung ableiten.

```sql
SELECT clientid,module,controller,shopid,COUNT(*) AS duplicate_groups,
       SUM(n-1) AS excess_definitions
FROM (
  SELECT clientid,module,controller,shopid,HEX(title) AS name_key,COUNT(*) AS n
  FROM tag WHERE deleted=0 AND title IS NOT NULL
  GROUP BY clientid,module,controller,shopid,HEX(title) HAVING COUNT(*)>1
) d GROUP BY clientid,module,controller,shopid;
SELECT clientid,module,controller,shopid,COUNT(*) AS collation_groups,
       SUM(n-1) AS excess_definitions
FROM (
  SELECT clientid,module,controller,shopid,title,COUNT(*) AS n
  FROM tag WHERE deleted=0 AND title IS NOT NULL
  GROUP BY clientid,module,controller,shopid,title HAVING COUNT(*)>1
) d GROUP BY clientid,module,controller,shopid;
```

**D – Einfache normalisierte Kandidaten und Unicode-Leerwerte.** Normalisierung hier ausdrücklich nur Kleinbuchstaben, ASCII-Trim sowie Ersetzung von NBSP/Tab/CR/LF durch Leerzeichen; keine NFC/NFKC, keine allgemeine Unicode-Whitespace-/Unsichtbarkeitsanalyse und keine interne Leerzeichenverdichtung. `HEX` bewahrt den normalisierten Bytevergleich. Akzente, ähnliche Wörter, Tippfehler oder unsichtbare weitere Zeichen benötigen gesonderte lokale Sichtprüfung; „ähnlich“ heißt nicht „gleich“.

```sql
SELECT clientid,module,controller,shopid,COUNT(*) AS normalized_groups,
       SUM(n-1) AS excess_definitions
FROM (
  SELECT clientid,module,controller,shopid,
         HEX(LOWER(TRIM(REPLACE(REPLACE(REPLACE(REPLACE(title,
             CONVERT(0xC2A0 USING utf8),' '),CHAR(9),' '),CHAR(13),' '),CHAR(10),' ')))) AS name_key,
         COUNT(*) AS n
  FROM tag WHERE deleted=0 AND title IS NOT NULL
  GROUP BY clientid,module,controller,shopid,name_key HAVING COUNT(*)>1
) d GROUP BY clientid,module,controller,shopid;
SELECT clientid,module,controller,shopid,COUNT(*) AS normalized_empty
FROM tag WHERE deleted=0 AND (title IS NULL OR
  TRIM(REPLACE(REPLACE(REPLACE(REPLACE(title,
       CONVERT(0xC2A0 USING utf8),' '),CHAR(9),' '),CHAR(13),' '),CHAR(10),' '))='')
GROUP BY clientid,module,controller,shopid;
```

**E – Ungültige Definitionsreferenzen und doppelte Zuordnungen.** Die Fehlerzähler können überlappen. Für Shopkategorien prüft Block F zusätzlich die Shop-ID des Parents. NULL-Kontexte werden mit `<=>` bewusst verglichen; NULL/sonstige Bereiche werden trotzdem nicht als unterstützte ERP-Kontexte bewertet.

```sql
SELECT e.clientid,e.module,e.controller,COUNT(*) AS active_assignments,
       SUM(e.tagid=0) AS zero_tag,
       SUM(e.tagid<>0 AND t.id IS NULL) AS missing_definition,
       SUM(t.id IS NOT NULL AND t.deleted<>0) AS deleted_definition,
       SUM(t.id IS NOT NULL AND t.clientid<>e.clientid) AS foreign_tenant,
       SUM(t.id IS NOT NULL AND
           (NOT(t.module<=>e.module) OR NOT(t.controller<=>e.controller))) AS foreign_context,
       SUM(t.id IS NOT NULL AND e.module IN ('contacts','items') AND t.shopid<>0) AS nonzero_erp_shop
FROM tagentity e LEFT JOIN tag t ON t.id=e.tagid
WHERE e.deleted=0 GROUP BY e.clientid,e.module,e.controller;
SELECT clientid,module,controller,COUNT(*) AS duplicate_groups,
       SUM(n-1) AS excess_assignments
FROM (
  SELECT clientid,module,controller,entityid,tagid,COUNT(*) AS n
  FROM tagentity WHERE deleted=0 AND tagid<>0
  GROUP BY clientid,module,controller,entityid,tagid HAVING COUNT(*)>1
) d GROUP BY clientid,module,controller;
```

**F – Fehlende/gelöschte/fremde Parents und Shopverletzung.** Drei nachgewiesene fachliche Kontexte; weitere Kontexte separat inventarisieren und erst nach Prüfung auf echte Parenttabellen auflösen. Die globale ID allein beweist keinen gültigen Eigentümer.

```sql
SELECT e.clientid,e.module,e.controller,COUNT(*) AS checked,
       SUM(p.id IS NULL) AS missing_parent,
       SUM(p.id IS NOT NULL AND p.deleted<>0) AS deleted_parent,
       SUM(p.id IS NOT NULL AND p.clientid<>e.clientid) AS foreign_parent_tenant,
       SUM(p.id IS NOT NULL AND t.id IS NOT NULL AND
           e.module='shops' AND p.shopid<>t.shopid) AS foreign_shop
FROM tagentity e
LEFT JOIN (
  SELECT id,clientid,deleted,0 AS shopid,'contacts' AS module,'contact' AS controller FROM contact
  UNION ALL SELECT id,clientid,deleted,0,'items','item' FROM item
  UNION ALL SELECT id,clientid,deleted,shopid,'shops','category' FROM category
) p ON p.id=e.entityid AND p.module=e.module AND p.controller=e.controller
LEFT JOIN tag t ON t.id=e.tagid
WHERE e.deleted=0 AND ((e.module='contacts' AND e.controller='contact')
  OR (e.module='items' AND e.controller='item') OR (e.module='shops' AND e.controller='category'))
GROUP BY e.clientid,e.module,e.controller;
SELECT clientid,module,controller,COUNT(*) AS unresolved_assignments
FROM tagentity WHERE deleted=0 AND NOT (
  (COALESCE(module,'')='contacts' AND COALESCE(controller,'')='contact') OR
  (COALESCE(module,'')='items' AND COALESCE(controller,'')='item') OR
  (COALESCE(module,'')='shops' AND COALESCE(controller,'')='category'))
GROUP BY clientid,module,controller;
```

**G – Gültige eindeutige Verwendung je aktivem Tag und Katalog.** Gültig bedeutet aktive Definition, aktive Zuordnung, aktiver Parent, jeweils derselbe Eigentümer/Kontext und korrekte Shopgrenze. Gezählt werden unterschiedliche Parents, nicht Zuordnungszeilen. Unbekannte Kontexte erscheinen hier absichtlich nicht als „ungenutzt“.

```sql
SELECT clientid,module,controller,shopid,COUNT(*) AS active_definitions,
       SUM(uses>0) AS used_definitions,SUM(uses=0) AS unused_definitions,
       SUM(uses) AS unique_tag_parent_pairs
FROM (
  SELECT t.clientid,t.module,t.controller,t.shopid,t.id,
         COUNT(DISTINCT p.id) AS uses
  FROM tag t
  LEFT JOIN tagentity e ON e.tagid=t.id AND e.clientid=t.clientid
    AND e.module=t.module AND e.controller=t.controller AND e.deleted=0
  LEFT JOIN (
    SELECT id,clientid,deleted,0 AS shopid,'contacts' AS module,'contact' AS controller FROM contact
    UNION ALL SELECT id,clientid,deleted,0,'items','item' FROM item
    UNION ALL SELECT id,clientid,deleted,shopid,'shops','category' FROM category
  ) p ON p.id=e.entityid AND p.clientid=t.clientid AND p.module=t.module
    AND p.controller=t.controller AND p.deleted=0 AND p.shopid=t.shopid
  WHERE t.deleted=0 AND ((t.module='contacts' AND t.controller='contact' AND t.shopid=0)
    OR (t.module='items' AND t.controller='item' AND t.shopid=0)
    OR (t.module='shops' AND t.controller='category' AND t.shopid>0))
  GROUP BY t.clientid,t.module,t.controller,t.shopid,t.id
) u GROUP BY clientid,module,controller,shopid;
```

Für eine spätere administrative Vorschau kann die innere Abfrage G zusätzlich `t.id, uses` liefern; Namen sind für eine aggregierte Diagnose nicht erforderlich. Schreibfehler/Testeinträge/Adressen sind fachliche Prüfkandidaten, keine allein aus SQL ableitbaren Löschentscheidungen.

## 7. Empfohlene Zielarchitektur und Rechte

Die Tabellen und bestehenden Tag-IDs bleiben erhalten. Gemeinsame interne Kernlogik in den vorhandenen Application-Tag-/Tagentity-Modellen ausbauen; die Kontaktklasse bleibt dünner Adapter für ihre bestehenden Bulk-/Importverträge. Keine neue Tabelle, kein Framework und kein zweiter Updater allein für Tags. Controller koordinieren Rechte, Transaktion und JSON; Modelle stellen dieselben Kontext-/Gültigkeits-/Sperrregeln für alle Aufrufer bereit.

1. **Katalogkontext serverseitig festlegen:** erlaubte interne Bereiche `contacts/contact` und `items/item`, Shop 0, effektiver freigegebener Eigentümer aus der bestehenden Mandanten-/Modulauflösung. Keine frei vom Client gesetzte `clientid/module/controller/shopid`. Shop-Tags und bisherige sonstige Kontexte behalten eigene Verträge.
2. **Auswahl zuerst:** Bestehende Tags suchbar über vorhandene jQuery-, Formular- und AJAX-Strukturen anzeigen; Auswahl nach ID zuordnen. Ein noch nicht bestätigter Name/Zeilenentwurf bleibt im Browser. Erst „Tag erstellen“ erzeugt Definition und gegebenenfalls Zuordnung atomar. Keine dauerhaft gespeicherte 0-Zeile; leeres/abgebrochenes Edit bedeutet keinen Insert. Definitionserstellung darf nicht mehr automatisch als Nebenwirkung eines Namens-Auto-Saves erfolgen.
3. **Admin getrennt bedienen:** Im bestehenden `Admin_TagController` einen ausdrücklich internen Kontextzweig mit passender `DEEC_Form`-/Listen-Konfiguration ergänzen; Shopzweig nicht durch ERP-Felder oder neue Slugregeln ersetzen. Menüeinträge unter Kontakte/Artikel sowie direkte Links aus deren Verwaltung. Anzeige von Name, ID, gültigen eindeutigen Verwendungen und ungenutzt; keine Farben/Gruppen/Regeln/Mehrfachfilter im ersten Umfang.
4. **Rename:** Bestehende Definitions-ID erhalten; Duplikat-/Konfliktprüfung im selben Katalog. Zukünftige Links und gespeicherte `tagid`-Filter funktionieren weiter. Keine globale Umbenennung aus einer einzelnen Datensatzzeile ohne eigenes Katalogrecht.
5. **Merge:** Benutzer wählt Ziel-ID und Quell-IDs desselben Katalogs. Vorschau: gültige Parents, bereits vorhandene Zielzuordnungen, Dubletten, ungültige/historische Referenzen und Auswirkungen auf direkte Filterlinks. In einer Transaktion Quellen/Ziel sperren, aktive gültige Zuordnungen auf Ziel überführen, Überschneidungen soft-löschen und Quellen soft-löschen. Historische gelöschte Zuordnungen erhalten; keine unkontrollierte Wiederherstellung. Für direkte Quell-ID-Filter muss die Oberfläche nach Merge nachvollziehbar melden, dass die Quelle zusammengeführt/gelöscht wurde; ohne zusätzliche Aliasdaten sind alte Quelllinks nicht automatisch Ziel-Links.
6. **Clear / Delete:** „Alle Zuordnungen entfernen“ soft-löscht die eigenen aktiven Zuordnungen im gewählten Katalog, Definition bleibt. „Tag löschen“ entfernt diese Zuordnungen und soft-löscht die Definition in derselben Transaktion. Auch ungültige aktive Referenzen müssen in der Vorschau gesondert gezählt und beim eigenen konsistenten Löschumfang berücksichtigt werden; fremdmandantige Korruption nicht beiläufig mitändern. Keine physischen Deletes und keine automatischen historischen Änderungen.
7. **Konkurrenz:** Gemeinsame Sperrreihenfolge für Katalog und Parents; jeder Zuordnungspfad einschließlich Bulk/Import nimmt teil. Bestehende Definitionen in aufsteigender ID sperren, Parents stabil sortieren. Die Erstellung eines noch nicht existierenden Namens benötigt zusätzlich Serialisierung des Katalogs (z. B. vorhandene Eigentümerzeile, erst nach Prüfung des geeigneten gemeinsamen Lockobjekts) oder einen genehmigten DB-Eindeutigkeitsmechanismus; `FOR UPDATE` nur auf einer fehlenden Definition reicht als plattformübergreifende Zusage nicht. Keine neue Locktabelle voraussetzen. Deadlockfehler sauber melden.
8. **Vorschau und Konflikterkennung:** Ein nichtschreibender Preview-Request, bestätigter POST mit CSRF und erneut geprüfter Auswirkung. Unter Sperre Namen/IDs und relevante aktive Zuordnungen mit dem angezeigten Stand vergleichen; bei Änderung neue Bestätigung verlangen. Reiner `modified`-Zeitstempel reicht wegen Sekundenauflösung und zwischenzeitlich neuer Zuordnungen nicht. Ein aus dem kanonischen aktuellen Umfang gebildeter Prüffingerabdruck kann ohne neue Historientabelle verwendet werden.

Rechte getrennt betrachten: Heute hängen Einzel-Add/Edit/Delete an den Aktionen des Parentcontrollers (`add/edit/delete`), Bulk am `edit`-Recht. Diese bestehenden Verträge nicht beiläufig umstellen. Für mandantenweite Rename/Merge/Clear/Delete ist ein eigenes Katalogrecht nötig; für die erste Umsetzung ist die vorhandene Admin-Grenze die kleinste anschlussfähige Variante. Ein späteres delegiertes Katalogrecht benötigt eine ausdrücklich festgelegte Zuordnung im bestehenden Berechtigungssystem. Ein Child mit Kontaktbearbeitungsrecht erhält daraus nicht automatisch ein Recht, den gesamten Parentkatalog zu ändern. SaaS-/Site-Entitlements sind davon getrennt zu prüfen; insbesondere öffentliche `catalog`-Freigaben bleiben bestehen.

## 8. Umsetzung in drei prüfbare Phasen und SQL-Bedarf

**Phase A – Gemeinsamer interner Zuordnungs- und Namensvertrag.** Fachliche Gleichheitsregeln entscheiden, tatsächlichen Bestand diagnostizieren, gemeinsame Modellmethoden und atomare Transaktionen/Sperren für Kontakte/Artikel/Bulk/Import einführen. Namenssuche und explizite Erstellung trennen; gelöschte Definitionen nicht automatisch reaktivieren. Bestehenden Bulkvertrag erhalten. Akzeptanz: gleicher Mandant/Bereich, Parent-Freigaben, Idempotenz, Fehlerrollback, echte Paralleltests und unveränderte Import-/Export-/Shopfunktion. Bestehende Daten vorerst nicht automatisch bereinigen. Noch existierende 0-Zeilen müssen lesbar/entfernbar bleiben, dürfen aber nicht neu entstehen.

**Phase B – Auswahl und zentrale Verwaltung.** Durchsuchbare Auswahl mit bestätigtem Create; konsistenten Artikel-Editor/Badgebeladung wieder anschließen. Admininterner List-/Formzweig mit Verwendungszahlen, Rename, Preview und getrennten Rechten; direkte Einstiege und responsive Tastatur-/Dialogtests. Atomare Einzelzuordnung nach ID. Öffentliche Shopansichten und URLs unverändert testen. Akzeptanz: Tippen/Fokusverlust/Abbruch erzeugen nichts; explizites Bestätigen erzeugt genau eine Definition/Zuordnung; Umbenennung erhält ID und Filterlinks.

**Phase C – Mandantenweite Operationen und kontrollierte Bestandsbehandlung.** Merge, Clear und Delete mit Preview, Bestätigung, Umfang-/Konfliktprüfung und den gemeinsamen Sperren. Eine eventuelle Bestandsbereinigung separat anhand bestätigter Kandidaten planen und genehmigen lassen; keine heuristische automatische Zusammenführung. Akzeptanz: überschneidende Zuordnungen, leerer/ungültiger Bestand, wiederholte Requests, Konkurrenz zu Einzel/Bulk/Import/Löschung, vollständiger Rollback und historische gelöschte Zuordnungen. Vor einer Nutzung im Bestand Diagnose, Backup und konkrete Vorschau durchführen.

**SQL-Bewertung:** Für die Bedienoberfläche, ID-erhaltendes Rename und transaktionale Operationen ist zunächst keine neue Tabelle/Spalte erforderlich. Zusammengesetzte Indizes für Katalogsuche (`clientid,module,controller,shopid,deleted` plus geeignete Namenssuche) sowie Zuordnungen (`clientid,module,controller,entityid,deleted,tagid` und tagbezogene Zugriffe) sind nach echtem `EXPLAIN`/Größenprofil sinnvoll. Spaltenlängen und historische InnoDB-Indexlimits beachten: vier VARCHAR(255)-Felder einfach in einen Unique Index zu nehmen ist kein geprüfter Migrationsplan.

Ein Unique Index mit `deleted` ist bei Soft Delete keine vollständige Lösung: Er erlaubt jeweils nur einen gelöschten historischen Datensatz desselben Schlüssels. Ein Index ohne `deleted` verhindert legitime historische Mehrfachzeilen/Neuanlagen. Ein globaler Titelindex verletzt die getrennten Kataloge. Ob ein DB-Constraint für ausschließlich aktive normalisierte Namen/Zuordnungen nötig ist, hängt von Namensvertrag, unterstützten Datenbankversionen und Umfang der gemeinsamen Serialisierung ab. Keine konkrete DDL ohne diese Vorprüfung und vorherige separat freigegebene Konfliktbereinigung festschreiben.

Falls später DDL nötig wird: nächste verfügbare fortlaufende M1-Migration nach der dann aktuellen Registry, hier derzeit nach 005, und `structure.sql` synchronisieren; existierende Dateien/Baseline nicht verändern. Keine Appversion erhöhen, kein 1.1.9-Release/Bündel freigeben, keine M1-Historie aus sichtbaren Zielobjekten erfinden. In dieser Phase wurde **keine Migration erstellt**.

## 9. Ausgeführte Prüfungen und erforderliche Regressionen

PHP 8.3.6; isolierte MariaDB 10.11.14. Bestehende Testdateien wurden nicht verändert. Die ersten Aufrufe von `map.py` und `deletion/database.py` scheiterten vor Testbeginn an der Sandbox-Sperre für Unix-Sockets (`Operation not permitted`). Nach Ausführungsfreigabe liefen dieselben isolierten Runner erfolgreich. Keine Tests liefen gegen die konfigurierte Anwendungsdatenbank.

| Ausgeführter Befehl / Probe | Tatsächliches Ergebnis |
| --- | --- |
| `php tests/security/contact-tags.php` | PASS, 74 Kontakt-Tag-, Bulk-, Parent-, Sicherheits-, Darstellungs- und Filterfälle. |
| `php tests/security/item-tags.php` | PASS, 79 Sicherheits-/Kompatibilitätsfälle; erwartete `NO_PERMIT`-Ausgaben aus Negativfällen. |
| `php tests/security/contact-import-write.php` | PASS, 22 In-Memory-Import-Schreibfälle. |
| `php tests/security/contact-export.php` | PASS, 89 Exportfälle ohne Anwendungsdatenbank. |
| `php tests/deletion/item-tags.php` | PASS, 119 Zuordnungs-/Batch-/Parent-/Berechtigungs-/Kompatibilitäts-/Hook-/Rollbackprüfungen; absichtlich injizierte Fehler protokolliert. |
| `php tests/site/slugs.php` | PASS, 71 Slug-/Kollisions-/Hierarchie-/Kompatibilitätsfälle; ersetzt keinen Admin-Tag-GET-Test. |
| `php tests/site/search.php` | PASS, 168 Such-/Sichtbarkeits-/SEO-Fälle einschließlich öffentlicher Tags. |
| `php tests/security/admin-access.php` | PASS, 68 ACL-/Forbidden-Prüfungen; erwartete Ablehnungslogs. |
| `php tests/security/csrf.php` | PASS, 298 Session-/Identitäts-/Mandanten-/Parallel-Tab-/Formprüfungen. |
| `python3 -B tests/contacts/map.py` | PASS: 45 DB-, 20 HTTP-Checks; zweimal 54 Chromium-Assertions für `/erp` und `/`, jeweils 1280/390 px; zusätzlicher Stresstest mit 5248 Kontakten. Karte/Filter/Readonly-Kontaktkarte/Parentberechtigung geprüft, kein Tag-Eingabe-Browsertest. |
| `python3 -B tests/deletion/database.py` | PASS: InnoDB-Rollback/konkurrierende Löschung, `cascades.php` 294 Real-Schema-Checks, Inquiry 27, Dateien 22, Browser 1280/390 px. Taglöschkaskaden und injizierter SQL-Fehlerrollback enthalten. |
| Zusätzliche In-Memory-Kontaktprobe | PASS, 8 Assertions: persistierte Leerzeile, keine Definition durch Add, unterschiedliche gespeicherte Zwischenstände, ungenutzter Zwischenstand, E-Mail-/URL-Namen, Leeren, Definitionsreaktivierung bei alter aktiver Zuordnung. |
| Isolierte Realmodell-/SQL-Probe | PASS, 10 Befunde: SQL-Gleichheit/ASCII-Trim, abweichender Artikelvergleich, NBSP, Rollback, erlaubte doppelte Waisenzuordnung, fehlender Shopfilter, ignorierter Admintyp, ungültige Adminspalte, Methodensignatur, parallele Definitionserstellung. Nur Testbarriere erweitert `fetchRow`; Original-`findOrCreate` ausgeführt. |
| SQL-Diagnoseblöcke A–G | PASS, alle sieben Blöcke auf isoliertem Fresh-Schema ausführbar; keine Prüfung gegen repräsentative Bestandsdaten. |
| Admin-Formularprobe | `method_exists(populate)=false`, Slug-Element fehlt; Aufruf reproduziert erwarteten PHP-`Error`. |
| Historischer SQL-Vergleich | Byteidentisch zum Tag `1.1.8`. |

Die zusätzlichen Realmodellproben lagen ausschließlich unter `/tmp/dewawi-tag-audit-probe.py`; dieser lokale Analysehelfer ist kein Repository-Test und wird nicht mitcommittet. Er nutzt `tests/contacts/map-bootstrap.php` mit eigener temporärer Datenbank und eigenem Socket, importiert nur die Tagtabellen und beendet seine Instanz. Der Bestand ist damit nicht simuliert worden; es wurden gezielt Code-/Schemaeigenschaften nachgewiesen.

Reproduzierbarer minimaler In-Memory-Ablauf für F1/F2 (vom Repositoryverzeichnis, kein DB-Zugriff):

```sh
php <<'PHP'
<?php
ob_start(); require 'tests/security/contact-tags.php'; ob_end_clean();
contactTagFixtures();
$row = addBlankContactTag(12);
check(Zend_Db_Table_Abstract::$rows['tagentity'][$row]['tagid'] === 0, 'Expected blank row');
requestContactTag('edit', ['tag' => 'Par'], $row);
$old = Zend_Db_Table_Abstract::$rows['tagentity'][$row]['tagid'];
requestContactTag('edit', ['tag' => 'Partner'], $row);
$new = Zend_Db_Table_Abstract::$rows['tagentity'][$row]['tagid'];
check($old !== $new && Zend_Db_Table_Abstract::$rows['tag'][$old]['title'] === 'Par', 'Expected retained definition');
echo "PASS: blank assignment and retained intermediate definition\n";
PHP
```

Für F6 lautet die deterministische reale Interleaving-Reproduktion: zwei separate Verbindungen im selben isolierten Fresh-Schema; beide Original-SELECTs von `findOrCreate('Race','contacts','contact')` müssen vor dem ersten Insert abgeschlossen sein. Danach beide Originalmethoden fortsetzen. Ergebnis: zwei aktive IDs. Für den späteren Regressionstest muss dieses Ergebnis umgekehrt genau eine Definition und konsistente Zuordnungen ergeben.

Zusätzlich zur Wiederverwendung der obigen Suiten erforderlich:

* Browser: Tippen ohne Change, Fokusverlust, Enter, Escape, Dialogschließen, Auswahlwechsel, explizites Create, kein 0-Insert, keine Mehrfachhandler, unerwartete Antwort nach Commit, erneuter Versuch, Tastaturbedienung und 390/1280 px. Speziell Artikel-Editor tatsächlich rendern; vorhandene APItests reichen nicht.
* Namen: ASCII-/Unicode-Ränder, NBSP/unsichtbare Zeichen, Groß-/Kleinschreibung, Akzente, NFC/NFD, interne Leerzeichen, 255/256 Zeichen, SQL-Modus und echte DB-Kollation; keine automatische inhaltliche Zusammenführung ähnlicher Bezeichnungen.
* Katalogverwaltung: Admin-GET/POST gegen echtes Fresh-Schema, Bereichs-/Shopfilter, Rename-ID, belegte/ungenutzte Definitionen, eindeutige Verwendungszahlen bei Dubletten/0/Waisen/gelöschten Parents, Preview ohne Writes, alle Fehlerrollbacks.
* Sicherheit: Gast, fehlendes Katalogrecht, nur Parent-Editrecht, ungültiges CSRF, fremde Definition/Zuordnung/Parent, manipulierte Kontext-/Mandantenfelder, erlaubte Parent-Child-Freigaben und nicht freigegebene Gegenfälle, Rechte getrennt von Entitlements.
* Konkurrenz: Create/Create, Assign/Assign, Rename/Rename, Merge/Assign, Clear/Import, Delete/Bulk, Parentdelete/Assign; Sperrreihenfolge, Deadlocks, stale Preview und Wiederholungen. In-Memory-Adapter mit leeren Transaktionsmethoden sind dafür kein Beweis.
* Kompatibilität: bestehender Bulk-Responsevertrag und Maximalgröße, Kontaktimport/-export, Artikel-Export, Karte/Geocoding, URL-/Cookiefilter, Copy/Delete/etwaiger künftiger Restore, öffentliche Shop-Tags/Kategorien/Suche/SEO/Slugs/Redirects und Entitlements. E-Mail-Sperren bei allen Operationen unverändert.

Nicht ausgeführt: lesende Bestandsabfragen gegen eine repräsentative Installation, Admin-Tag-HTTP-End-to-End-Test, Tag-Eingabe-Browser-/Concurrency-Matrix und vollständige Projekt-/Migrationssuite. Dafür fehlen teilweise fertige Fixtures; bestehende Funktionsfehler wurden dokumentiert, nicht korrigiert. PHP-Lint für geänderte Anwendungsdateien entfällt, da ausschließlich dieser Markdown-Bericht geändert wird.

## 10. Offene Entscheidungen und Abschlussgrenzen

Vor Implementierung zu entscheiden:

1. Namensgleichheit: Unicode-Normalform, Groß-/Kleinschreibung, Akzente und interne Leerzeichen. Empfehlung: minimale explizite Unicode-Rand-/Normalformregel, konsistenter Vergleich; sichtbare Originalschreibweise erhalten. Keine fuzzy Zuordnung.
2. Wer darf neue Definitionen ausdrücklich erstellen: jeder berechtigte Zuordner oder nur Katalogverwalter? Bestandszuordnung und mandantenweite Änderungen bleiben getrennte Rechte.
3. Soll eine gelöschte gleichnamige Definition ausdrücklich wiederhergestellt oder eine neue Definition angelegt werden? Empfehlung: keine stille Reaktivierung; historische Zuordnungen dabei nicht automatisch wieder aktivieren.
4. Welche Meldung/Weiterleitung sollen alte Quell-ID-Filter nach Merge erhalten? Ohne neue persistente Aliasbeziehung können sie nicht dauerhaft automatisch auf das Ziel abgebildet werden.
5. Soll Kopieren eines Kontakts/Artikels später Tags übernehmen? Aktuell kein entsprechender Hook; kein stiller Funktionswechsel in dieser Analyse.
6. Wer darf bei Parent-Child-Freigaben den gemeinsam genutzten Parentkatalog verändern? Nicht allein aus `contact/edit` ableiten.
7. Welche bestehenden Datenbankversionen/Kollationen und tatsächlichen Datenkonflikte müssen mögliche Constraints unterstützen? Erst nach repräsentativer Diagnose verbindliche DDL planen.

Phase 1 endet mit diesem Bericht. Keine Datenbereinigung, keine Migration, keine Versionsänderung, kein produktiver Eingriff, keine Implementierung und kein Push. Nur `docs/tag-system-audit.md` gehört zum lokalen Analysecommit `analyze tag system architecture`.
