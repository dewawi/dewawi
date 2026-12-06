# Interne Tags – Phase 2

Stand: 6. Dezember 2026. Grundlage: `docs/tag-system-audit.md`, Commit `b826c130`. Der ursprüngliche Bericht einschließlich seiner sieben lesenden SQL-Diagnoseblöcke bleibt unverändert. Diese Phase implementiert Zuordnung und bestätigte Neuerstellung für Kontakte und Artikel, keine zentrale Katalogadministration.

Implementierung und Tests sind lokal in `5baa04a0` – `share internal tag assignment and selection` gesichert. Es wurde kein Push, Merge, Tagging oder Deployment durchgeführt.

## Ergebnis und Speichervertrag

Die bisherige Kombination aus persistierter Leerzeile und Namens-Auto-Save konnte Zwischenstände als eigene Definitionen zurücklassen. Kontakt- und Artikelcontroller verglichen Namen unterschiedlich; eine fehlende Eindeutigkeitsbedingung erlaubte parallele Doppelerstellungen. Gemeinsame Modelle und ein gemeinsamer HTTP-Controller behandeln jetzt beide Bereiche gleich:

* `contacts/contact`, Shop 0; `items/item`, Shop 0. Bestehende Tabellen und IDs bleiben erhalten.
* `Application_Model_DbTable_Tag::getCatalog()` liest gültige aktive Definitionen und durchsucht sie anhand desselben Unicode-Vergleichs wie die Erstellung. `selectInternal()` prüft ID, Eigentümer, aktiven Zustand, Bereich und Shop.
* `createConfirmed()` darf eine Definition ausdrücklich erstellen. Genau ein aktiver Namensmatch wird wiederverwendet; mehrere Treffer führen zu einem verständlichen Konflikt. Gelöschte Definitionen werden weder gesucht noch reaktiviert. Eine bestätigte Neuanlage eines gelöschten Namens erhält eine neue ID. Historische Namen und Zuordnungen werden nicht umgeschrieben.
* `Application_Model_DbTable_Tagentity::assignTag()` und `assignToParents()` verbinden Definition, Parentprüfung und idempotente Zuordnung. Vorhandene Mehrfachzuordnungen werden nicht bereinigt. Entfernen betrifft die Zuordnung, nicht die Definition.
* `Contacts_Model_DbTable_Tag` bleibt Adapter für Kontakt-Bulk und Import. Alte `findOrCreate()`-/Freitext-Updatepfade lehnen automatische Erstellung ausdrücklich ab. Interne Aufrufe von `addTagEntity()` verwenden ebenfalls die gemeinsame Zuordnungslogik.
* `DEEC_Controller_TagAction` enthält den gemeinsamen HTTP-Ablauf; die beiden Modulcontroller legen nur ihren Bereich fest. Diese gemeinsame Controllerbasis ersetzt die bisherigen zwei unterschiedlichen Implementierungen und ist keine zusätzliche Service-/Repository-Architektur.

HTTP-Verträge:

| Route | Verhalten |
| --- | --- |
| `GET /contacts/tag/get?parentid=ID&q=TEXT`, entsprechend `items` | Lesende Suche nach aktiven eigenen Tags; liefert IDs, Originalbezeichnungen, Zahl exakter Matches, Konfliktmeldung und zulässige Create-Aktion. Keine Änderung durch Eingabe oder Suche. |
| `POST /MODULE/tag/add`, `parentid`, `tagid` | Bestehende Definition ausdrücklich nach ID zuordnen. Wiederholung liefert dieselbe aktive Zuordnung. Der bisherige Artikelparameter `itemid` ist weiterhin als Parent-ID zulässig. |
| `POST /MODULE/tag/add`, `parentid`, `title`, `confirm=1` | Bestätigte Erstellung bzw. eindeutige Wiederverwendung und erste Zuordnung in einer Transaktion. |
| `POST /MODULE/tag/delete`, `ids[]` | Bestehende gemeinsame Löschpipeline, einschließlich Berechtigungsprüfung, Soft Delete und Ergebnisvertrag. Auch vorhandene ungültige/0-Zuordnungen eines zugänglichen Parents bleiben erkennbar und entfernbar. |
| `POST /MODULE/tag/edit` | Freitextänderung wird abgelehnt; keine automatische Definition, Umbenennung oder neue 0-Zuordnung. Tag-`copy` und `sort` eröffnen keinen alternativen Schreibweg. |
| `POST /contacts/contact/tags` | Bestehender Bulkvertrag mit `ok`, `operation`, `changed`, `unchanged`, `message`, bisheriger Maximalgröße 100 und den bisherigen Berechtigungen. |

Frei übermittelte Eigentümer-/Kontextfelder werden nicht zur Eigentümerbestimmung benutzt. Unpassende oder zusätzliche Schreibfelder werden abgewiesen. Der Eigentümer und die Parentberechtigung stammen aus `DEEC_Permission::getObjectContext()` und der bestehenden Modulfreigabe. Es gelten weiter Parent-`add` für Zuordnung/Erstellung, Parent-`delete` für Entfernen und Contact-`edit` für Bulk. Die globale ACL und der bestehende CSRF-Plugin schützen HTTP-Anfragen zusätzlich.

Ein Mitarbeiter kann im eigenen ausgewählten Mandantenkatalog ausdrücklich erstellen. Ein Child mit freigegebenem Parent-Modul darf bestehende Tags dieses Eigentümers zuordnen, aber keine Definition in dessen Katalog erzeugen. Die Modellprüfung vergleicht dazu den ausgewählten Benutzer-Mandanten mit dem tatsächlichen Katalogeigentümer; sie leitet aus Parent-Bearbeitungsrechten kein Katalogerstellungsrecht ab. Neue Rollen oder Verwaltungsrechte wurden nicht eingeführt.

Die alten Admin-Modelle schließen interne ERP-Definitionen aus ID-bezogenen Schreibzielen aus und lehnen deren Erstellung ab. Die öffentlichen Shop-Kontexte bleiben erreichbar. Die bekannten allgemeinen Legacy-Fehler der Shopadministration wurden nicht modernisiert; insbesondere wurde keine zentrale ERP-Tagverwaltung oder Merge-/Rename-/Clear-Aktion ergänzt.

## Namensvertrag

Voraussetzungen sind PHP `intl` und `mbstring`; beide sind im geprüften PHP 8.3.6 vorhanden. Fehlen sie, gibt es keinen ASCII-Ersatzvergleich.

1. UTF-8 prüfen, NFC normalisieren, führende/nachfolgende Unicode-Trenn- und Leerzeichen entfernen.
2. Leere oder ausschließlich unsichtbare Inhalte zurückweisen, einschließlich Unicode-Buchstabenfüllern und Braille-Leerzeichen. Steuer-/Format-/sonstige Unicode-C-Zeichen sind nicht erlaubt; interne Leerzeichen werden nicht verdichtet oder ersetzt.
3. Höchstens 255 Unicode-Zeichen und nur Zeichen des bestehenden `utf8`/`utf8mb3`-Schemas zulassen. Supplementary-Plane-Zeichen wie Emoji werden verständlich zurückgewiesen, nicht durch SQL ersetzt oder abgeschnitten. Die Phase erweitert den Zeichensatz nicht.
4. Vergleichsschlüssel in PHP mit Unicode Case Folding (`MB_CASE_FOLD`), danach NFC bilden. Keine Abhängigkeit von `utf8_general_ci`, keine Akzententfernung und kein unscharfer Vergleich. Die sichtbare Schreibweise des ersten Tags bleibt erhalten; bei historischen Definitionen wird nur für den Vergleich normalisiert.

Beispiele: `Café`, NFC/NFD-Varianten und `CAFÉ` sind gleich; `Cafe` ist verschieden. `Ä`/`ä` und `ẞ`/`ß` werden gemeinsam verglichen. Unicode Full Case Folding umfasst auch die standardisierte Expansion `ß → ss`. `I/i`, `İ/i + kombinierender Punkt` und `ı` bleiben entsprechend den Unicode-Schlüsseln unterscheidbar; es wird keine sprachabhängige türkische SQL-Kollation angenommen. `A B` und `A  B` bleiben verschieden.

Bei historischen Namensdubletten werden alle gültigen Kandidaten nach ID angeboten; die Suche meldet den Konflikt. Eine ausdrücklich gewählte ID bleibt zuweisbar. Es gibt keine Auswahl „des ersten Treffers“ und keine automatische Zusammenführung.

## Sperren, Transaktionen und Löschen

Der gemeinsame Sperrvertrag verwendet die **vorhandene aktive Eigentümerzeile in `client`**, per parameterisiertem `SELECT ... FOR UPDATE` innerhalb derselben Datenbanktransaktion. Fehlt diese Zeile, schlägt die Operation fehl. Es wird kein fehlender Definitionsdatensatz als Mutex verwendet.

Die Sperre ist bewusst gröber als ein einzelner Katalog: Sie serialisiert beide internen Kataloge desselben Eigentümers. Das erfordert weder neue Tabellen noch zusätzliche Historie und koppelt die Freigabe automatisch an Commit/Rollback. Voraussetzung ist das bestehende InnoDB-Schema für die beteiligten Tabellen. Unterschiedliche Eigentümer werden fachlich getrennt geprüft; bestehende fehlende Indizes können zusätzlich breite InnoDB-Scansperren verursachen.

Reihenfolge:

1. Transaktion beginnen, Eigentümerzeile sperren.
2. Ggf. Namen/Definition aktuell lesen bzw. Definition sperren. Namenssuche bei Erstellung verwendet einen aktuellen sperrenden Read, damit auch in einer bereits laufenden Transaktion kein alter Snapshot zur Doppelerstellung führt.
3. Parentzeilen in stabiler ID-Reihenfolge prüfen/sperren.
4. Zuordnungen lesen und schreiben; erst anschließend Commit.

Daran nehmen Einzelzuordnung, bestätigtes Create, Bulk, Import und reguläre Kontakt-/Artikellöschung teil. Import nimmt die Eigentümersperre vor seinen ersten Parentänderungen und validiert den ausgewählten Tag nochmals unter Sperre. `DEEC_Controller_Action::beforeDeleteTransaction()` ist ein leerer Erweiterungspunkt vor den generischen Parent-Zeilensperren; Kontakt-, Artikel- und Tagcontroller verwenden ihn für dieselbe Eigentümersperre. Andere Controller behalten ihr bisheriges Verhalten.

Kontaktlöschung behält ihre bisherige Soft-Delete-Kaskade. Artikellöschung entfernt jetzt zusätzlich alle aktiven eigenen `items/item`-Tagzuordnungen. Das betrifft auch ungültige aktive Zuordnungen; gelöschte Zuordnungen und Definitionen bleiben historisch erhalten. Kopieren von Kontakten/Artikeln übernimmt weiterhin keine Tags.

`transaction()` im Definitionsmodell beginnt/committet nur eine eigene Transaktion; in Bulk/Import beteiligt sich die Operation an der umgebenden Transaktion. Fehler werden weitergereicht und von deren äußerem Ablauf vollständig zurückgerollt. SQL-/PHP-Fehler erzeugen keine Erfolgsmeldung. Die bisherige leere Freitextzeile wird nicht mehr angelegt. Wiederholtes bestätigtes Create nach unbekanntem HTTP-Ergebnis findet die inzwischen aktive Definition und die bestehende Zuordnung wieder. Bestehende Delete-Wiederholungsergebnisse der gemeinsamen Löschpipeline bleiben erhalten.

## Oberfläche und betroffene Komponenten

`DEEC_Form` besitzt den Darstellungstyp `tags`; dessen Wert ist kein persistierbares Feld des Parents. `MultiEntityLoader` lädt passende Zuordnungen für beide Bereiche. Die Standardformulare `Contacts_Form_Contact` und `Items_Form_Item` rendern denselben Picker, auch in Readonly-Ansichten.

Die Oberfläche zeigt einzelne Tags mit DEEC-SVG-Entfernen-Buttons, kennt bereits zugeordnete Ergebnisse und bietet Suche, explizite ID-Auswahl und die beschriftete Aktion „Tag … neu erstellen“. Es gibt keine Änderung durch Tippen, gewöhnliches `change`, Fokusverlust, Escape, Abbrechen oder Enter ohne ausgewählte Aktion. Pfeiltasten wählen bewusst ein Ergebnis, Enter führt diese Auswahl aus. Weiteres Tippen verwirft eine vorherige Auswahl sofort, auch während der Suchverzögerung. Escape/Abbrechen verwirft den Eingabeentwurf. Während eines Schreibrequests verhindert die UI doppelte Bestätigung; die Datenbanklogik schützt zusätzlich über Requests hinweg.

`js/tags.js` verwendet das vorhandene jQuery/AJAX-/CSRF-System. Drei gezielte Ausnahmen in `js/global.js` nehmen nur Pickerfelder vom allgemeinen Auto-Save/Dirty-Markieren aus. Dynamische Bezeichnungen werden als Text bzw. mit HTML-Escaping ausgegeben und nicht übersetzt; das gilt auch für Toolbar-/Bulk-Auswahloptionen, aktive Filteranzeigen und das Kontaktimportfeld. Fehlerhafte Antworten erzeugen weder Chips noch falsche Erfolgsmeldungen.

`application/views/helpers/Tags.php` verwendet die bestehende Sidebar als einklappbare, durchsuchbare Liste mit erkennbarem aktivem Filter und Reset-Link. Gleiche normalisierte Namen erhalten zur Unterscheidung eine ID. Ungültige/gelöschte Filter werden nicht als ungefilterte Gesamtauswahl interpretiert: positive fehlende IDs bleiben restriktive Joins, ungültige Werte ergeben eine leere Ergebnismenge. Artikelabfragen beschränken Definitionen ausdrücklich auf Shop 0.

Artikel- und vorhandene Inventarlisten laden ihre bisher fehlenden Tagdaten nach. **Einschränkung:** Das aktuelle Repository-Fresh-Schema besitzt keine `inventory`-Tabelle, obwohl ein entsprechendes Legacy-Modell/Controller vorhanden ist. Die Datenbeladung für den bestehenden Kontext `items/inventory` ist ergänzt, ein vollständiger Fresh-Install-Inventarlistenbetrieb kann damit nicht nachgewiesen werden. Es wurde keine Tabelle erfunden oder Migration angelegt.

Wesentliche Dateien:

* Kern: `application/models/DbTable/{Tag,Tagentity}.php`, `contacts/models/DbTable/Tag.php`, `library/DEEC/Controller/TagAction.php`, beide Modul-Tagcontroller.
* Bestandspfade: `contacts/controllers/ContactController.php`, `items/controllers/{Item,Inventory}Controller.php`, `admin/models/DbTable/Tag.php`, `library/DEEC/Controller/Action.php`.
* Form/Listen/UI: `library/DEEC/Form.php`, `application/controllers/helpers/MultiEntityLoader.php`, beide Hauptformulare, `items/models/Entity/Item.php`, `library/DEEC/List/Query.php`, Sidebar- und Toolbarhelper, beide ERP-Layouts, `js/tags.js`, drei Auto-Save-Ausnahmen und `css/ui.css`.
* Meldungen: deutsche/englische Default-Übersetzungen. Tests: `tests/tags/` und gezielte Erweiterungen der bestehenden Kontakt-/Artikel-/Import-/Löschfixtures.

Während der Arbeit wurden unabhängig Editor-/Medienänderungen in `7f811ffc` und `52a62167` committed. Diese Änderungen gehören nicht zur Tagimplementierung. Insbesondere enthält der Tagdiff in `js/global.js` ausschließlich die drei Picker-Ausnahmen.

## Testnachweise

Die ursprünglichen Datenbankprüfungen liefen gegen neu erzeugte temporäre MariaDB-10.11.14-Instanzen mit Socket unter `/tmp` und `--skip-networking`, ausschließlich mit Repository-Schema und synthetischen Daten. Die private Anwendungsdatenbankkonfiguration wurde nicht verwendet. Die PHP-/Browserfixtures sind auf ihren temporären Testpfad beschränkt.

| Prüfung | Ergebnis |
| --- | --- |
| `python3 -B tests/tags/run.py` | 59 Real-Schema-Assertions zu Unicode/NFC/NFD, Akzenten, deutschen/türkischen Zeichen, Leerzeichen/Unsichtbarkeit, Länge, bestehenden Dubletten, gelöschten Definitionen, expliziter ID-Auswahl, Wiederholung, Kontext/Eigentümer, historischen 0-Zeilen, Rollback durch Triggerfehler, Legacy-Adminschutz, unveränderten dynamischen Bezeichnungen und ungültigen Filtern. |
| Derselbe Runner, getrennte PHP-Prozesse/Verbindungen | Acht deterministische Sperrprüfungen: Create/Create, Assign/Assign, Create/Bulk, Assign/Import, Remove/Assign, Parentdelete/Assign, Assign/Parentdelete sowie Artikel-Assign/Delete. Der zweite Prozess muss nachweislich warten; anschließend werden Eindeutigkeit, Rollback-/Löschzustand und wiederholte unbekannte HTTP-Ergebnisse überprüft. |
| Derselbe Runner, echter HTTP-Stack | ACL/CSRF, unbestätigte/Legacy-/manipulierte Requests, fehlende Rechte, fremde Parents, Parent-Child-Auswahl ohne Parent-Create, Suche und wiederholte bestätigte Erstellung. Bestehender Bulkvertrag einschließlich Maximalgröße und Zähler. |
| Derselbe Runner, Chromium | Tatsächlich gerenderte DEEC-Kontakt-/Artikelformulare bei 390 und 1280 px: Tippen, Blur, Enter ohne Auswahl, Pfeil-/Enter-Auswahl, Escape, Abbrechen, Create, doppelte Bestätigung, ID-Auswahl, Remove, fehlerhafte Antwort, Auto-Save-Abgrenzung, Sidebar-Suche und Readonly. Bestehender Bulkdialog mit Auswahl, Add/Remove und echter AJAX-Listenaktualisierung bei beiden Breiten. Screenshots visuell geprüft. |
| `php tests/security/contact-tags.php` | PASS, 74 Fälle; bestehende Bulk-/Sicherheits-/Darstellungs-/Filterabdeckung erhalten und alte automatische Create-Erwartungen durch ausdrückliche Bestätigung bzw. Ablehnung ersetzt. |
| `php tests/security/item-tags.php` | PASS, 80 Fälle; Negativ-, Sharing-, Query-/Export-/Löschfälle erhalten, neue ID-/Create-/Legacyverträge geprüft. |
| `php tests/security/contact-import-write.php` | PASS, 22 Importfälle. |
| `php tests/security/contact-export.php` | PASS, 89 Exportfälle. |
| `php tests/deletion/item-tags.php` | PASS, 119 Lösch-/Parent-/Kontext-/Hook-/Rollbackfälle. |
| `python3 -B tests/deletion/database.py` | PASS: echte InnoDB-Batch-/Konkurrenztests, 294 Kaskaden-/Routenfälle, 27 Inquiry- und 22 Dateifälle; bestehende Browserprüfung bei 1280/390 px. Absichtlich injizierte Fehler werden erwartet protokolliert. |
| `python3 -B tests/contacts/map.py` | PASS: 45 DB-, 20 HTTP-Fälle; jeweils 54 Chromium-Assertions unter `/erp` und `/`, beide Breiten; Stressprüfung mit 5248 Kontakten. |
| `php tests/site/slugs.php` | PASS, 71 Fälle. |
| `php tests/site/search.php` | PASS, 168 Fälle einschließlich öffentlicher Tags. |
| `php tests/security/csrf.php` | PASS, 298 Fälle. |
| `php tests/security/admin-access.php` | PASS, 68 ACL-/Forbidden-Fälle. |
| `php tests/ui/filter-buttons.php` | PASS: 165 Button-, 2547 Toolbar-/Layout- und 3142 Filterfälle. Der Toolbar-Testadapter unterstützt jetzt die echte Sidebar-Katalogabfrage; bestehende Assertions bleiben erhalten. |
| `python3 -B tests/ui/filter-buttons.py --case=contacts/contact`, entsprechend `items/item` | PASS: jeweils 196 bestehende Browser-Assertions für Filterchips, Tastatur, Disclosure, Suche, Fehler und Wiederholung in Deutsch/Englisch bei 320/390/768/1280 px. |
| PHP-Syntaxprüfung | PASS für alle 34 auftragsbezogenen PHP-/View-Dateien einschließlich neuer Fixtures. `git diff --check` ohne Befund. Ein separater `node --check` konnte mangels installiertem Node.js nicht laufen; die Skripte wurden durch die Chromium-Prüfungen ausgeführt. |

Die In-Memory-Adapter wurden um den neuen Sperraufruf und Transaktionszustand ergänzt; sie sind ausdrücklich kein Locknachweis. Die echten Paralleltests übernehmen diesen Nachweis. Testeinrichtung und neue Browserfälle wurden während der Entwicklung korrigiert; die Tabelle nennt die abschließend bestandenen Prüfungen. Keine vollständige Projekt-/Migrations-/Releaseabnahme und keine Prüfung an repräsentativen Kundendaten behauptet.

## SQL-Bedarf, Grenzen und manuelle Prüfung

Keine Migration, keine Tabellen-/Indexänderung, keine Versionsänderung und keine Bestandsbereinigung. Version bleibt `1.1.8`; Registry 001–005, historische Updates und M1-Baseline sind unverändert. M1-/M2G-Historien wurden weder gelesen noch initialisiert.

Die Kontrollabfrage `EXPLAIN` für den Katalog meldet auf dem kleinen synthetischen Bestand `type=index`, `key=PRIMARY`, etwa 20 Zeilen: Der vorhandene Primärschlüssel muss gescannt werden. Für größere Kataloge sind passende zusammengesetzte Kontextindizes gesondert zu bewerten. Die Unicode-Namensgleichheit wird bewusst nicht der bisherigen DB-Kollation überlassen. Die grobe Eigentümersperre kann bei großen Importen und mehreren gleichzeitigen Tagaktionen desselben Mandanten Wartezeiten verursachen. Deadlocks/Lock-Timeouts führen zum Fehler/Rollback; es gibt keine automatische unsichere Wiederholung und keinen Fallback ohne Sperre. Ein späterer, gesondert genehmigter Index-/Constraintplan muss Soft-Delete-Historie und historische Konflikte berücksichtigen.

Vor Nutzung auf einer bestehenden Installation: `intl`/`mbstring` und InnoDB-Voraussetzungen kontrollieren, die unveränderten lesenden Audit-Abfragen auf dem eindeutig identifizierten Bestand ausführen und die tatsächlichen Kataloggrößen/Schemazustände prüfen. Keine Diagnose als Erlaubnis zur Bereinigung auslegen. Neue Fehlermeldungen bei Namenskonflikten oder unzulässigen historischen Namen erfordern eine ausdrückliche ID-Auswahl bzw. spätere administrative Klärung, keine automatische Reparatur.

Es wurden keine Kampagnenempfänger, Preisregeln, Belegberechnungen, E-Mail-Werbesperren, öffentlichen Shop-URLs oder Entitlements geändert. Phase 2 endet hier; zentrale Administration, Rename, Merge und mandantenweites Clear/Delete bleiben Phase 3.

## Ergänzende MariaDB-10.5.29-Prüfung – 2026-12-06

Der unveränderte vollständige Tag-Runner `python3 -B tests/tags/run.py` wurde nach Abschluss von Phase 4A auf exakt **MariaDB 10.5.29** erneut ausgeführt und endete mit **Exit 0**. Eine portable offizielle Binary, privat entpackte Laufzeitbibliotheken und ein nur für den Testprozess gesetzter Suchpfad ermöglichten den Lauf mit frischer temporärer Datenbank, synthetischen Daten und `--skip-networking`. Keine bestehende Datenbankinstallation wurde aktualisiert, ersetzt oder umkonfiguriert.

Alle Tag-Prüfungen aus Phase 2, 3 und 4A bestanden, einschließlich SQL, Eigentümersperren/23 echter Parallelfälle, Vorschau/Bestätigung, Transaktionen/Rollback, Diagnose/Bereinigung, größerer Bestände, EXPLAIN und Chromium bei 390/1280 px. Kein Kompatibilitätsfehler der Tag-Implementierung festgestellt. Laufzeitnachweis, Umfang, Messwerte, Hostabhängigkeiten und Grenzen stehen im [ergänzten Phase-4A-Bericht](tag-system-phase4a.md#mariadb-10529-nachpruefung). Die früheren Messwerte oben bleiben Nachweise ihrer damaligen 10.11-Abnahme; es handelt sich um keine produktive Betriebsabnahme.

Dieser Nachprüfungsauftrag ändert ausschließlich Dokumentation. Anwendung und Tests bleiben unverändert, Version weiterhin 1.1.8. Keine Produktionsverbindung, Migration, Bereinigung, kein Push und kein Deployment.
