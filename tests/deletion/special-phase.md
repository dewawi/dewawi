# Spezialaktionen, UI-Konsistenz und Regression

Stand: 23.11.2026. Ausgangspunkt `5f4b8078`, Arbeitsbaum zu Beginn sauber. Dieser Abschnitt prüft die 15 zuvor verbliebenen Spezialaktionen und den UI-Vertrag der 26 gesperrten/nicht registrierten Ziele. Die gemeinsame Standardpipeline und der reine Trash-Forward wurden nicht erneut umgebaut. Ausschließlich synthetische Daten, eigene MariaDB-/HTTP-/SMTP-Prozesse und Dateien unter `/tmp`; keine Produktionsdaten, Versions- oder Schemaänderung.

## Ergebnis und aktuelle Inventur

**90 Routen: 49 Pipelineziele, 16 nicht registrierte Standardziele, 11 ausdrücklich gesperrte Wege und 14 erhaltene Spezialaktionen.** Letztere sind sechs Positions-, vier Gruppen-, eine Preisregel-, zwei Datei- und eine Kalenderaction. Export wechselt nach Prüfung von special zu blocked. Die Zahl der ursprünglichen Routen bleibt unverändert; Methoden-/Mutations-/UI-Kandidaten sind davon getrennte Suchzähleinheiten in `current-routes.json`. Baseline und ursprüngliche Evidence bleiben unverändert. `coverage.php` prüft Scanner, Reflection, zentrale Zielliste, dokumentierte Routen und unveränderliche Blockaden; Trash bleibt modellfrei.

Die 49 Pipelineziele enthalten weiterhin die vollständig gesperrten Lieferscheine und fail-closed gesperrten Anfragen. Tasks/Campaigns haben im vorhandenen SQL-Schema keine expliziten Permission-Spalten und bleiben dadurch gesperrt. Positive Tests konfigurieren Rechte ausschließlich über den vorhandenen Mechanismus in isolierten Speicherfixtures. Keine neuen Spalten, Adminausnahmen oder impliziten Freigaben.

## Prüfung aller 15 ursprünglichen Spezialaktionen

Die Tabelle benennt tatsächliche Aufrufer, Implementierungen und abhängige Daten. Die anschließend beschriebenen Verträge gelten für die zugehörigen Tabellenzeilen. Alle Routen haben den Suffix `/delete`; keine wird zusätzlich als Trashziel registriert.

| Route | Aufrufer und verantwortliche Implementierung | Daten / Folgearbeit / Ergebnis |
|---|---|---|
| `items/position` | ToolbarPositions, Positionszeile/Auswahl → `deletePosition()` → `Items_PositionController`, geerbte `DEEC_Controller_PositionAction` | `Itematr`/`Itemopt`, bestehende Set-/Masterzuordnung, Reorder/Reload; Positionsvertrag P |
| `sales/position` | ToolbarPositions/Inline → `deletePosition()` → `Sales_PositionController`, PositionAction | Tatsächliches Beleg-`*pos`-Model, Master-/Unterpositionen, Reorder und Calculate; P |
| `purchases/position` | ToolbarPositions/Inline → `Purchases_PositionController`, PositionAction | `Quoterequestpos`/`Purchaseorderpos`, Reorder/Calculate; P |
| `processes/position` | ToolbarPositions/Inline → `Processes_PositionController`, PositionAction | `Processpos`, Reorder/Calculate; P |
| `tasks/position` | ToolbarPositions/Inline → `Tasks_PositionController`, PositionAction | `Taskpos`, Parentrecht zwingend explizit, Berechnung; P |
| `campaigns/position` | ToolbarPositions/Inline → `Campaigns_PositionController`, PositionAction | `Campaignpos`, Parentrecht zwingend explizit, Berechnung; P |
| `items/positionset` | ToolbarPositionSets → `deleteSet()` → `Items_PositionsetController` | `Itematrset`/`Itemoptset` plus tatsächliche Positionen und OrderingSet; G |
| `sales/positionset` | ToolbarPositionSets → `Sales_PositionsetController` | Zugehöriges Beleg-`*posset` und Positionen, OrderingSet/Calculate; G |
| `purchases/positionset` | ToolbarPositionSets → `Purchases_PositionsetController` | `Quoterequestposset`/`Purchaseorderposset`, Positionen/Calculate; G |
| `processes/positionset` | ToolbarPositionSets → `Processes_PositionsetController` | `Processposset`/`Processpos`, OrderingSet/Calculate; G |
| `items/pricerulepos` | Erhaltener JS-Einstieg `deletePriceRule()` → `Items_PriceruleposController` | `Pricerulepos`, tatsächliche Position und deren Parentbeleg/Calculate. Kein aktiver Templateaufrufer des JS-Einstiegs gefunden; Vertrag R bleibt direkt geschützt |
| `contacts/attachment` | Upload- und E-Mailpartials → `deleteAttachment()` → `Contacts_AttachmentController`, `Contacts_Model_DbTable_Emailattachment`, `DEEC_Emailattachment` | Eigene Metadatenzeile, bestätigter Parent-/Storageowner, Originalschutz und physische Datei; F |
| `default/media` | Tatsächlicher Media-Viewhelper/Admin-ToolbarInline → `DewawiToolbar.deleteMedia()` → `MediaController`, `Application_Model_DbTable_Media` | Itembilder/-downloads bzw. Admin-Kategorie/Slide; Datei, Softdelete und Geschwisterreorder; M |
| `calendar/index` | Kalenderdetail: POST-Formular mit `data-calendar-delete` → `IndexController`, `Calendar_Model_DbTable_Event` | Owner-/Teilnehmer-/Einladungsmodell, scoped SQL-Softdelete; C unverändert |
| `admin/export` | Exportlisten-Toolbar/Inline; alte direkte Action benutzte einen Dateilistenindex | **Gesperrt:** kein stabiler Dateibezeichner. Keine physische Löschung; Erstellung und Download unverändert |

### P: Positionen

Die bestehende gemeinsame PositionAction bleibt fachlich zuständig. POST, ausdrückliche Formularbestätigung `delete=Yes`, normalisierte positive IDs sowie gültiger Modul-/Parent-/Typkontext sind erforderlich. Die rohe Parent-ID wird vor einer Integerumwandlung geprüft; `10junk` darf kein Parent 10 werden. Eigene Delete-ACL wird auf den tatsächlichen Parent aufgelöst; Owner und autorisiertes Parent-Child-Sharing kommen aus den bestehenden Objektprüfungen. Tasks/Campaigns benötigen ausdrücklich konfigurierte Löschrechte.

Die gesamte Auswahl verwendet eine Transaktion: Parentlock mit Historien-/Statusschutz, Positionslocks mit Parentvergleich, bestehende Positions-/Masterfolgen und genau eine Berechnung/Reload. Technische Fehler oder ein falscher Parent rollen die komplette Auswahl einschließlich Berechnung zurück. Keine generische Standardkaskade und kein zusätzlicher Hook. Antworten bleiben `ok` plus bestehende Save-/Berechnungsfelder; fehlerhafte Methode jetzt 405/Allow POST, fehlende Bestätigung oder manipulierte Parent-ID 400 mit übersetzbarem JSON. Sonstige bestehende fachliche `ok=false`-Antworten bleiben erhalten.

Die sechs Routen sind in `special-positions.php` positiv und negativ geprüft, zusätzlich durch `module-permissions.php`, `document-edits.php` und die echten Calculate-Suiten für Sales/Purchases/Processes. Vollständige Auswahl-/Fehlerverträge im Browser verwenden das tatsächliche JS mit kontrollierten Antworten. Keine pauschale Behauptung einer SQL-/Browserabnahme jeder möglichen Beleg-/Typkombination.

### G: Positionsgruppen

Alle vier bestehenden Controller bleiben erhalten. Sie prüfen die bestehende auf den Parent aufgelöste Delete-ACL, erlaubte Modul-/Parent-/Typkombinationen vor dynamischer Modellauflösung, strikte Single-Set-ID sowie rohe URL- und Formular-Parent-IDs. Parent und Set werden unter Lock abgeglichen; ein fremder Owner oder ein anderes Dokument kann nicht über eine passende numerische ID erreicht werden. Historische Belege und abgeschlossene Prozesse bleiben geschützt.

Eine Transaktion umfasst Positionen, Gruppe, Reihenfolge und gegebenenfalls Berechnung. Fehler werden nach Rollback jetzt als sicheres JSON zurückgegeben: fachlicher Konflikt 409, technische Fehler 500; kein unstrukturiertes Exception-HTML. Erfolg erhält `reloadPositions` und die bestehenden Berechnungswerte. Gruppenauswahl erfolgt über den bestehenden Single-Set-Endpunkt; es wird kein unbewiesener Mehrgruppenbatch erfunden. Echte SQL-Triggerfehler für Item-atr und -opt belegen unveränderte Positionen, Gruppe und Reihenfolge nach Fehlschlag. Calculate-Suiten prüfen die übrigen drei Controller einschließlich Rollback.

### R: Preisregelpositionen

Vorher reichten die Itemrouten-Rechte und Parent-Editzugriff bei Sales/Purchases/Processes aus; nur Tasks/Campaigns verlangten zusätzlich Parent-Delete. Jetzt sind für jeden tatsächlichen Parent dessen ausdrückliche Delete-Rechte erforderlich, zusätzlich zur bestehenden Preisregel-/Itemroute und Objekt-/Editprüfung. Ein Item-Delete-Recht berechtigt nicht zum Entfernen einer Preisregel aus einem fremden oder nur bearbeitbaren Beleg.

Nach dem Parentlock wird auch die Preisregel unter Lock erneut gelesen und ihre Modul-/Controller-/Positionszuordnung abgeglichen. Kontextänderung oder ein inzwischen gelöschter Datensatz führt zu keiner zweiten Berechnung. Regeldelete und Calculate bleiben in einer Transaktion; Fehler liefern den bisherigen `ok=false`-Vertrag. Der bestehende JS-Einstieg verwendet jetzt die vorhandene Positionsqueue mit DE/EN-Bestätigung, Requestlock, Loading, sicherer Fehleranzeige und Retry. Kein neuer Dispatcher oder Service.

### F/M: Dateien und SQL

Attachment-Delete verlangt jetzt auch bei fehlender Modulkonfiguration ausdrückliche Parent-Delete-Rechte. Die Daten zur Anzeige enthalten ein daraus abgeleitetes `deletable`; Upload-/E-Mailpartials behalten Auswahl und Download, zeigen aber keine unzulässige Löschaktion. Originalarchive bleiben unveränderlich. Zusätzlich wird vor der Löschung der tatsächliche Beleg unter Lock aktuell geprüft: Eine gleichzeitig erfolgende Freigabe darf ihre nun geschützte Originaldatei nicht verlieren. Der SQL-Konkurrenztest hält die Freigabetransaktion offen, weist wartende Löschung nach und prüft danach unveränderte Datei und Attachmentzeile.

Attachments behalten ihren vorhandenen Batchvertrag: vollständiger Autorisierungs-/Pfad-/Originalpreflight, danach **ein Commit pro Datei**. Ein späterer technischer Fehler kann frühere erfolgreiche Dateien nicht zurückrollen. Die Antwort nennt jetzt genau diese bestätigten `deletedIds` und die übrigen `blockedIds`; bei Teilerfolg HTTP 200 mit `ok=false`, ohne bestätigten Erfolg 500. Dadurch entfernt das vorhandene Frontend nur tatsächlich gelöschte Dateien. Ungültige Auswahl 400, unzugängliche Objekte weiterhin ohne Informationspreisgabe abgelehnt. Arrays werden strikt normalisiert und dedupliziert.

Media-Delete erfordert weiterhin einen AJAX-POST, eine strikte Single-ID und den tatsächlichen Parent-Deletezugriff. Die frühere reine Editprüfung genügt nicht. Der zulässige Datenowner wird serverseitig aus Modulfreigabe und Client abgeleitet; autorisiertes Childsharing verwendet diesen Owner auch für Dateipfad und Reorder. Fremde Owner und manipulierte Pfade werden abgewiesen. Die ACL erlaubt ausschließlich authentifizierten Aufrufen die Weitergabe an diese vorhandene objektbezogene Autorisierung; ein erfundenes `default/media`-Permissionfeld wird nicht eingeführt. Gast-, Edit-only-, Fremdmandanten- und positives Childsharing sind getestet.

Bei beiden Dateitypen: Rowlock, erneute fachliche Prüfung und Sperre vorhandener gleicher Dateireferenzen; nur die letzte Referenz darf den Payload entfernen. Die Datei wird im selben Verzeichnis reversibel auf einen `.deleting-<rowid>-<random>`-Namen verschoben; die ID erlaubt später die Zuordnung eines verbliebenen Payloads zur Metadatenzeile. Erst dann Metadatenänderung und Commit; bei SQL-/Reorderfehler Rücklauf der Transaktion und Wiederherstellung des ursprünglichen Dateinamens. Die Wiederherstellung erzeugt den Namen atomar per Hardlink ohne Überschreiben eines inzwischen neu belegten Pfads; bei Konflikt bleiben beide Payloads erhalten und der Fehler wird protokolliert. Ein gezielter Dateikollisionstest prüft genau diesen Fall. Nach Commit wird die verschobene Datei entfernt. Media antwortet weiterhin mit `ok` und bestätigter `id`; der Browser entfernt das Bild ausschließlich bei `ok=true` mit passender ID. Fehler/Timeout geben Loading und Requestlocks frei, Doppelklicks senden keine zweite Löschung.

**Grenzen:** SQL und Dateisystem sind keine gemeinsame verteilte Transaktion. Prozessabbruch zwischen Verschiebung und Commit, unklarer Commitausgang, fehlgeschlagene Wiederherstellung oder Postcommit-Unlink benötigen Untersuchung der protokollierten Fehler und gegebenenfalls verbliebener `.deleting-*`-Dateien. Postcommit-Cleanupfehler ändern den bereits bestätigten logischen Erfolg nicht. Keine automatische Bereinigungs-/Recoveryarchitektur oder unbewiesene Reparatur wurde hinzugefügt. Parallel vorhandene Referenzen und konkurrierende Attachmentlöschungen sind geprüft; beliebige externe Dateischreiber und Neuanlagen über alle Import-/Uploadwege sind damit nicht vollständig serialisiert. Bei normal erfolgreichem Betrieb ist kein manueller Schritt nötig.

### C: Kalender und Exportentscheidung

Der Kalender war bereits ein korrekter eigener Ablauf und wurde nicht umgeschrieben. Delete verlangt eigenes Delete-Recht, Ownership im aktuellen Mandanten, POST und CSRF. Ein einzelnes scoped SQL-Update setzt Softdelete; keine mehrteilige fachliche Kaskade benötigt dafür eine neue Transaktion. Teilnehmer-/Einladungsdaten werden nicht durch einen generischen Entitydelete ersetzt. Löschen löst keinen automatischen SMTP-Versand aus; explizite Absage/Einladung bleiben eigene Workflows. DB-, HTTP-, Privacy-, Konkurrenz-, SMTP-/ICS- und Browserregressionen sind vollständig über den vorhandenen Runner ausgeführt.

Die alte Exportaction nahm eine Zahl als Index einer neu sortierten Dateiliste. Neue Exporte oder gleiche Zeitstempel können die Zuordnung ändern; die Listeneinträge besitzen kein stabiles `id`-Feld. Der allgemeine Toolbar-/Trashweg war außerdem kein gültiger Dateilöschvertrag. Diese kritische Zuordnung wird weder übernommen noch geraten: direkte Action 403, kein Dateiscan/Unlink im Deletezweig, kein Löschbutton. Ein späterer Auftrag muss stabile, tenantgebundene Dateiidentifikation, Pfad-/Symlinkschutz, Konkurrenzverhalten und Bestätigung definieren. Bestehende Exporterzeugung und Downloads bleiben erhalten; GoBD-SQL-/UI-Regressionssuite ist grün.

## Abgleich aller 16 nicht registrierten und zehn zuvor gesperrten Ziele

Die Tabelle beschreibt den belegten UI-Ausgangszustand, nicht 26 behauptete funktionierende Löschbuttons. Gemeinsame Renderer unterdrücken Delete für diese Ziele unabhängig vom Benutzer/Adminflag; Backendblockaden bleiben bestehen. `special-ui.php` prüft alle Ziele DE/EN in Kopf-, Fuß- und Inlineausgabe sowie erhaltene Edit-/Copyaktionen. Die vier noch vorhandenen rohen `Button('delete')`-Aufrufe wurden gezielt entfernt.

| Ziel | Belegter UI-Zustand / Ergebnis / Alternative |
|---|---|
| `admin/client` | Standardtoolbar bot Delete trotz undefiniertem globalem Mandantenlöschvertrag; jetzt ausgeblendet. Mandantenverwaltung/Bearbeitung erhalten |
| `admin/config` | Eigene Edittoolbar ist bereits null; kein belegter funktionierender Deleteworkflow. Allgemeiner Renderer ebenfalls gesperrt; Konfigurationsspeicherung erhalten |
| `admin/module` | Standardtoolbar konnte Delete für globalen Katalog anbieten; jetzt ausgeblendet. Keine erfundene Modulbereinigung |
| `admin/index` | Navigationsansicht ohne eigenes Löschobjekt/Toolbarworkflow; geerbte Delete-Action ist kein UI-Vertrag |
| `admin/info` | Explizite Admin-Standardtoolbar enthielt irreführendes Delete; jetzt ausgeblendet. Informationsansicht erhalten |
| `admin/media` | Verwaltungsansicht ohne Admin-Media-Entitydelete; kein eigener zulässiger Standarddelete. Kontextbezogene `default/media`-Galerielöschung bleibt als gültige Alternative erhalten |
| `admin/shipping` | Eigene Toolbar bereits null; Init erlaubt nur definierte Konfigurationsactions. Speichern/Versandworkflow unverändert |
| `admin/shoppayment` | Eigene Toolbar bereits null; eigenständige Konfiguration statt Entitydelete. Zahlungsverwaltung erhalten |
| `admin/updates` | Operatorworkflow mit eigener Action-Allowlist und null Toolbar. Freigegebene Wartungs-/Abbruchaktionen unverändert |
| `items/stock` | `Items_Form_ToolbarStock` entfernt Delete bereits ausdrücklich. Bestandsprojektion und belegte Korrektur-/Ledgerworkflows erhalten; kein erfundener Stock-Entitydelete |
| `items/variant` | Index leitet nach `items/item`; kein eigener Variant-Deletebutton. Der autorisierte Artikelworkflow bleibt erreichbar |
| `shops/order` | Eigene Ordertoolbar/Inline, `delete=false`; kein Delete vorgesehen. Status-/Übernahme-/Bearbeitungsworkflow erhalten |
| `statistics/customer` | Statistics-Toolbar mit Filtern/Export, kein eigenes Delete. Projektion ohne Customer-Entitydelete |
| `statistics/quote` | Statistics-Toolbar ohne Delete; eigentliche Angebote weiter im autorisierten Salesworkflow |
| `statistics/reporting` | Bericht ohne belegten fachlichen Deleteaufrufer; geerbte Action bleibt unregistriert |
| `statistics/turnover` | Statistics-Toolbar ohne Delete; Umsatzprojektion und Filter/Export erhalten |
| `items/attribute` | Legacy-Artikel-/Standardtoolbar darf keinen falschen Itemdelete auslösen; Delete jetzt verborgen. Echte Attributpositionen weiterhin über `items/position` im geprüften Itemkontext |
| `items/option` | Legacy-Artikel-/Standardtoolbar Delete verborgen. Echte Optionspositionen weiter über den bestehenden Positionsablauf; keine Freigabe dieser Alt-Action |
| `items/inventory` | Items-Toolbar/Inline bot Delete bei falschem Modellvertrag; jetzt ausgeblendet. Inventur-/Bearbeitungsfunktionen bleiben erhalten. Nachtrag: die seit 1.1.3 tabellenlose Altinventur nach 1.3.2 entfernt (VM-04); die Inventur läuft über das Lagerbuch |
| `ebay/account` | Roher Deletebutton in Accountliste entfernt; generische Toolbar verborgen. Kontoansicht/-bearbeitung erhalten |
| `ebay/index` | Übersicht ohne eigenen verifizierten Deleteworkflow; generischer Delete verborgen. Account-/Listingnavigation erhalten |
| `ebay/listing` | Roher Deletebutton entfernt, generischer Delete verborgen. Kein geratenes lokales/Remote-Listingdelete |
| `ebay/log` | Nur Loganzeige ohne belegten zulässigen Deletebutton. Kein globaler Logdatei-Unlink als Ersatz |
| `ebay/order` | Roher Deletebutton entfernt, generischer Delete verborgen. Orderanzeige und sonstige Aktionen erhalten |
| `shops/account` | Roher Deletebutton entfernt; generischer Delete verborgen. Kontoverwaltung erhalten. Nachtrag: mit der OpenCart-Anbindung nach 1.2.2 entfernt |
| `shops/log` | Nur Loganzeige ohne zulässigen Löschvertrag; keine Dateibereinigung erfunden. Nachtrag: mit der OpenCart-Anbindung nach 1.2.2 entfernt |

Zusätzlich sind Delete für `admin/export`, `sales/deliveryorder` und `contacts/inquiry` im Renderer verborgen. Bei historischen Dokumentzeilen wird Inline-Delete unterdrückt, während Edit/Copy und bestehende Storno-/Original-/Archivfunktionen erhalten bleiben. Der Zeilenrenderer übergibt das tatsächliche Modul/Controllerziel vor der Rechteprüfung und erzeugt Attribute genau einmal. Buttons für Tasks/Campaigns ohne explizite Rechte verschwinden ebenso wie ihre serverseitige Löschmöglichkeit. Draft-Positionsbearbeitung bleibt im bisherigen eigenen Vertrag; daraus folgt keine Freigabe einer Lieferscheinlöschung.

Kopf-/Fußtoolbars, Listen-/Inline-/Editaktionen, Auswahl und dynamischer AJAX-Refresh verwenden weiterhin bestehende jQuery-/data-attribute-Konventionen. Positions-/Gruppen-/Preisregellöschung hat jetzt eine übersetzte Bestätigung mit Abbruch ohne Request. Medien erhalten Requestlock und Loading; bestätigte Erfolge, unbekannte Antworten, falsche IDs und Fehler/Retry sind getestet. Kein neues Buttonsystem, keine neuen DE/EN-Schlüssel erforderlich.

`trash()`/`deleteEntity()` bleiben kompatibel und leiten registrierte Ziele direkt bzw. über den vorhandenen Forward weiter. Verwaiste Settings-/alte Image-/Trash-Assets werden nicht ohne belegte Aufrufer-/Objektzuordnung auf neue Modelle umgebogen. Kein weiterer Legacycontroller oder neuer Wrapper. Der TrashController wurde in dieser Phase nicht verändert und bleibt wegen älterer Clients bestehen.

## Lifecycle-Fixture

Der unveränderte Test wurde zuerst erneut ausgeführt und scheiterte reproduzierbar an der fehlenden In-Memory-Tabelle `documentrevision`, die der bestehende Lifecycle-/Revisionsschutz abfragt. Diese synthetischen Belegfixtures haben keine Revisionen; eine leere Tabelle entspricht dem Installationsschema und diesem Testzustand. Ergänzt wurde ausschließlich `$adapter->rows['documentrevision'] = []`; keine Produktionsprüfung abgeschwächt. Danach bestand der **vollständige** `php tests/documents/lifecycle.php` mit **879 Assertions**, einschließlich Kopie, Fortführung, Finalisierung und Mandantenisolierung.

## Tatsächlich ausgeführte Tests

Alle nachfolgenden Prüfungen sind erfolgreich ausgeführt. Absichtlich injizierte SQL-/SMTP-Fehler sind erwartete Negativfälle und keine verschwiegenen Testfehler.

| Suite / Befehl | Ergebnis und Aussage |
|---|---|
| `php tests/deletion/coverage.php` | 90 klassifizierte Routen, 49 zentrale Ziele, dokumentierte Blockaden, modellfreier Trash; aktuelle Snapshotdatei geprüft |
| `pipeline.php`, `module-permissions.php`, `deliveryorders.php`, `inquiries.php`, `initialization.php`, `unsupported.php`, `item-tags.php` unter `tests/deletion` | 44 / 257 / 58 / 65 / 6 / 172 / 119 Assertions; direkte/Trash-, Einzel-/Batch-, Rechte-/Tenant-/Parent-, Hook-/Rollback- und No-write-Verträge |
| `php tests/deletion/special-positions.php` | 118 zusätzliche Assertions: sechs Positionsrouten, vier Gruppen, Preisregel-Parentrechte, readonly/falscher Parent, Calculate-Rollback, Tasks-/Campaigns-Anhänge und UI-Löschbarkeit |
| `php tests/deletion/special-ui.php` | 363 zusätzliche DE/EN-Assertions für alle gesperrten/unregistrierten Ziele, Kopf/Fuß/Inline, erhaltene Edit-/Copyaktionen, Tasks/Campaigns und historische Belegzeilen |
| `python3 tests/deletion/database.py` | Eigene MariaDB mit vollständigem structure.sql: bestehende InnoDB-Batch-/Raceprüfung, 294 Cascade-/Routingchecks, 27 Inquiry-/Schreiber-Konkurrenzchecks und 22 neue Datei-/Rollback-/Original-/Sharing-/Konkurrenzchecks, einschließlich live beobachtetem Parent-FOR-UPDATE-Warten während der Freigabe |
| Derselbe DB-Runner, reale Galerie-E2E | Tatsächlicher Media-Helper samt URL-Erzeugung, Admin-ToolbarInline, global.js und ui.css → HTTP mit realer ACL → echte Controller/Models → MariaDB und physische Fixturedatei → DOM; Abbruch, Bestätigung und Doppelklickschutz bei 1280/390px bestanden |
| `php tests/security/permissions.php`, `admin-access.php`, `tenant-access.php`, `pageblocks.php` | 450 / 68 / 269 / 74 Assertions bestanden |
| `python3 tests/security/tenant-access-http.py` | 168 echte Apache-HTTP-Fälle in Root und Unterverzeichnis; ACL/Objekt/JSON/Trash/Sharing und fremde Kontexte |
| `php tests/security/document-edits.php` | 7.422 Assertions für historische Belege, Childroutes, Schreibschutz, Locks und Rechte |
| `php tests/documents/calculation.php sales`, `purchases`, `processes` | 736 / 712 / 706; bestehende Berechnung/PDF und Gruppenrollback; geänderte strukturierte Deletefehler mit unveränderten Daten geprüft |
| `php tests/documents/lifecycle.php` | 879; vollständige Suite nach Fixturekorrektur bestanden |
| `php tests/security/attachments.php`, `file-access.php` | 273 Attachment- plus 364 eingebundene Mailchecks / 430 Filechecks; Upload-/Download-/Original-/Pfad-/Berechtigungs- und Uploadbuttonvertrag |
| `python3 tests/security/attachment-http.py` | Vollständige vorhandene Apache-/Upload-/Manager-/Dateiregression bestanden; Tenant, Objekt, Methode, Traversal, Symlink, Cache und weiter öffentlich erreichbare veröffentlichte Medien |
| `php tests/security/item-tags.php`, `contact-tags.php`, `contactpersons.php`, `tests/contacts/contact-deletion.php` | 79 / 74 / 66 / 16; vorhandene Nebenflüsse erhalten |
| `python3 tests/calendar/run.py` | 100 DB-/Zeit-/Privacy-/Migrations-, 98 Reminder-, 158 Teilnehmer-/ICS-/SMTP-, 36 Usability- sowie 43/35/90/38 HTTP-Assertions; alle vier Browserabläufe bei 1280/390px bestanden, einschließlich realer CRUD-/Persistenz-/CSRF-/Privacy-/Mailabläufe |
| `python3 tests/ui/notifications.py` | Je 2.031 Assertions bei 1280/390px, DE/EN mit echtem JS und kontrollierten Antworten; neue Medienfehler/Bestätigung/Retry und Positions-/Set-/Preisregelabbruch |
| `python3 tests/ui/button-release-audit.py --engine chromium --standard-actions` | 1.184 Assertions, 72 vollständige Layout-/JS-Profile DE/EN bei 320/390/768/1280px, Auswahl, Loading, Fehler/Retry und AJAX-Refresh; kontrollierte Geschäftsantworten |
| `python3 tests/ui/button-release-audit.py --engine chromium --standard-areas` | 1.606 Assertions, 72 vollständige MVC-/HTTP-Profile DE/EN bei 320/390/768/1280px; erhaltene Bearbeitungs-/Filter-/Auswahl-/Sortier-/Exportaktionen |
| `php tests/ui/delete-apply-buttons.php` | 165 Grund-, 2.451 Toolbar-/Layout- und 1.738 Delete-/Apply-Assertions |
| `python3 tests/documents/gobd-export-db.py`, `gobd-export-ui.py` | 705 SQL-/Original-/Permissionchecks; tatsächliche Exportansicht DE/EN bei 375/1440px mit Filtern, Erzeugungsparametern, Flash, Reset und AJAX-Refresh bestanden |

Die Datei-HTTP-Fixture musste außerdem dem aktuellen Shopresolver entsprechen: synthetische Shopzeilen besitzen jetzt ausdrücklich `deleted=0`; die öffentliche Katalogfixture ist ausdrücklich aktiviert. Vorher lieferte der Public-Media-Positivtest mangels passender Shopfixture 404. Keine Produktionsfreigabe oder Resolverprüfung wurde dafür gelockert. Die echten Dateibrowsertests initialisieren View und MVC-Defaultroute wie im normalen Bootstrap; sie ersetzen diese nicht durch eine erfundene Produkt-URL.

### Nachweisgrenzen und offene Entscheidungen

Keine pauschale Liveabnahme sämtlicher 90 Routen, sämtlicher Positionstypkombinationen oder kundenspezifischer Rollen-/SaaS-Konfigurationen. Die Standardbrowserprüfungen verwenden kontrollierte Geschäftsantworten; echte HTTP-/DB-/Datei-E2E und Kalenderabläufe sind in der Tabelle ausdrücklich getrennt. Firefox, Stromausfall-/Prozesskillversuche und sämtliche konkurrierenden Import-/Neuanlagewege wurden nicht abgenommen. Node ist nicht vorhanden; tatsächliches JavaScript wurde in Chromium ausgeführt.

Offen bleiben ausschließlich die benannten Fach-/Architekturentscheidungen: sichere Lieferschein-Lagerzuordnung und spätere Löschfreigabe als eigener Auftrag; vollständige Kommunikationszuordnung der Anfragen; eigentliches Tasks-/Campaigns-Rechtekonzept; freizugebende globale Admin-/Integrationslöschverträge; stabile Exportdateiidentifikation; gegebenenfalls dauerhafte Recovery für nicht transaktionale Dateisystemfehler. Bestehende allgemeine Löschrouten haben keine neu eingeführte generische CSRF-Infrastruktur; Kalender und Dateimanager behalten ihre eigenen Tokenprüfungen. UI-Bestätigung ist kein CSRF-Nachweis. Ein zentraler Backend-SaaS-Entitlementdienst ist weiterhin nicht nachgewiesen und wurde nicht erfunden oder ersetzt.

### Betroffene Dateien und Abschluss

Produktiv geändert: `MediaController`, dessen Media-Model und ACL-Delegation; `AttachmentController`/`Emailattachment` mit Upload-/Downloadpartials; vier Positionsetcontroller, `PriceruleposController`, gemeinsame `PositionAction`; `DEEC_Form`/`DEEC_List`, `js/global.js` sowie vier belegte rohe Legacy-Deletebuttons in eBay-/Shopviews. `DEEC_Controller_Action`, MultiEntity und Trash behalten die vorhandene Architektur. PHP-Syntax aller 29 geänderten PHP-/Viewdateien, Parsing der geänderten Python-Skripte und `git diff --check` sind erfolgreich. Weitere Änderungen betreffen ausschließlich Regressionstests, Fixtures und Löschdokumentation; vollständige Dateiliste im lokalen Git-Diff/Commit.

Keine SQL-Migration und keine reguläre manuelle Datenbanknacharbeit erforderlich. Keine Versionsänderung, kein Push, Merge, Tag oder Deployment. Die lokalen Commits werden im Abschlussbericht mit Hash und exakter Message ausgewiesen. Dieser begrenzte Abschnitt ist abgeschlossen; die offenen Fachfreigaben werden dadurch nicht vorweggenommen.
