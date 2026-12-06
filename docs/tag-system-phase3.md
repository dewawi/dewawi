# Interne Tag-Verwaltung – Phase 3

Stand: 6. Dezember 2026. Grundlage: `docs/tag-system-audit.md` (`b826c130`) und `docs/tag-system-phase2.md` (`5baa04a0`, `7dca0fda`). Beide Berichte bleiben unverändert. Arbeitsausgangspunkt war `33903c24`; die zwischenzeitliche Editor-Dokumentation gehört nicht zu dieser Phase.

Lokaler Implementierungs-/Testcommit: **`771b7068` – `manage internal tag catalogs`**. Dieser Bericht wird separat mit `document internal tag management verification` gesichert. Der während der Arbeit unabhängig erstellte PDF-Commit `774a0d13` gehört nicht zur Tag-Verwaltung.

## Architektur, Oberfläche und Rechte

Der neue, abgegrenzte Admin-Einstieg `/admin/internaltag/index/catalog/contacts` bzw. `items` verwendet `DEEC_Controller_AdminAction`, `DEEC_Form`, `DEEC_List`, die bestehenden Pagination-Helper, SVG-Buttons, jQuery/AJAX, Meldungen und die gemeinsame Modalsteuerung. Ein eigener Controller verhindert, dass die interne Verwaltung in die nicht modernisierten Shop-/Slug-/Hierarchieabläufe des alten `Admin_TagController` gerät. Es gibt keine neue Service-/Repository-Schicht, zusätzliche Bibliothek oder Tabelle.

Der Eigentümeradministrator kann getrennt nach Katalog erstellen, umbenennen, zusammenführen, alle Zuordnungen entfernen und vollständig löschen. Die Liste zeigt ID, literal escaped Bezeichnung, unterschiedliche gültige Verwendungen, aktive Referenzzeilen, Erstellung/Änderung und Aktionen. Sie bietet Suche, Alle/Verwendet/Ungenutzt, Sortierung und Seiten mit 10/25/50/100 Tags. Die Gesamtzahlen beziehen sich auf den gesamten aktiven Katalog. Verwendungszahlen öffnen die bestehende Datensatzliste mit Tag-ID-Filter. Die Gruppenabfrage zählt `COUNT(DISTINCT parent.id)` und schließt fehlende, gelöschte oder fremde Parents aus. Eine Liste mit null gültigen Verwendungen kann weiterhin aktive Referenzen besitzen.

Navigation: Admin-Menü unter Kontakte/Artikel, direkte Links in der Tag-Sidebar und im gemeinsamen Kontakt-/Artikelpicker. Links und API verwenden dieselbe `Tag::canManage()`-Prüfung: vorhandener Administratorstatus, positiver ausgewählter Benutzermandant und Übereinstimmung mit dem aus der Modulfreigabe abgeleiteten Katalogeigentümer. Das Modell prüft zusätzlich seinen expliziten Mandanten. Ein Child-Administrator darf den freigegebenen Parent-Katalog nicht verwalten. Es wird kein vom Request übermittelter Eigentümer oder Shop übernommen. Neue Rollen oder ein erfundenes SaaS-Feature wurden nicht eingeführt; die bestehenden Modulfreigaben und öffentlichen Site-Entitlements bleiben getrennt.

Der Controller erlaubt ausschließlich `index`, `preview` und `apply`; geerbte CRUD-, Copy-, Sort-, Export- und Select-Routen sind nicht verfügbar. Die alte Admin-Tagliste schließt interne Definitionen aus. Ihre ID-Schreibzugriffe bleiben gesperrt; zusätzliche Modellprüfungen verhindern die Umdeutung öffentlicher Definitionen/Zuordnungen in interne Kontexte. Der alte Admin-Zuordnungsadapter schließt interne Ziele ebenfalls aus. Die Trash-Kompatibilitätsroute kann keine interne Katalogoperation ohne Vorschau auslösen. Die bestehenden Kontakte-/Artikel-Zuordnungsendpunkte samt Berechtigungen, bestätigtem Create und Bulkvertrag bleiben erhalten.

Die Katalogprüfung vergleicht Kontextwerte exakt, unabhängig von der schreibungsunabhängigen DB-Kollation. Die gemeinsame Phase-2-Katalogausgabe prüft diese Werte jetzt ebenso strikt wie die dort bereits vorhandene ID-Auswahl; nichtkanonische historische Kontextwerte werden nicht als gültige Definitionen wiederverwendet. Der Namensvertrag selbst bleibt unverändert.

## Operationen und historische Daten

* **Neu:** Die Phase-2-Namensnormalisierung wird unverändert aufgerufen. Genau ein aktiver Match wird mit unveränderter Schreibweise wiederverwendet; mehrere Matches sind ein Konflikt. Ein gelöschter Name erhält eine neue Definition. Ein Tag ohne Zuordnung ist ausdrücklich gültig.
* **Umbenennen:** ID und sämtliche Zuordnungen bleiben erhalten. Eine ausdrücklich gewünschte neue Schreibweise einschließlich Recasing ist möglich; ein anderer normalisiert gleichnamiger aktiver Tag blockiert den Vorgang. Keine automatische Zusammenführung. Die Vorschau nennt die gültigen betroffenen Datensätze.
* **Leeren:** Sämtliche aktiven eigenen Referenzen des ausgewählten Tags werden soft-gelöscht; die Definition bleibt bestehen. Die Vorschau benennt gültige Parents, aktive Zeilen, Dubletten und ungültige eigene Referenzen.
* **Merge:** Ein oder mehrere Quellen werden in einen vorhandenen gültigen Ziel-Tag desselben Katalogs überführt. Nur fehlende gültige Zielzuordnungen werden in Batches zu höchstens 500 Zeilen eingefügt. Überschneidungen und Quelldubletten führen zu keinen zusätzlichen Zielzeilen. Eigene Quellreferenzen zu fehlenden/gelöschten Parents werden im bestätigten Umfang soft-gelöscht. Anschließend werden die Quelldefinitionen soft-gelöscht. Vorhandene Zielzeilen einschließlich historischer Dubletten und ungültiger eigener Zielreferenzen bleiben erhalten; letztere werden separat ausgewiesen. Die Vorschau nennt Quellen/Ziel, betroffene Parents, vorhandene/neue Zielzuordnungen, redundante Quellzeilen, endgültige gültige Zielverwendungen und zu löschende Definitionen. Nach Erfolg gibt es einen Link zum Ziel-Filter.
* **Vollständig löschen:** Aktive eigene Referenzen und anschließend Definitionen werden in derselben Transaktion soft-gelöscht. Kontakte/Artikel selbst werden nicht verändert.
* **Ungenutzte gesammelt löschen:** Auswahl bis 100 Tags; Vorschau und erneute gesperrte Prüfung verlangen keinerlei aktive Referenzen. Null gültige Verwendungen allein reichen ausdrücklich nicht aus.

Jede betroffene aktive Referenz mit fremdem Mandanten, falschem Kontext oder einem tatsächlich fremden Parent bewirkt einen Integritätskonflikt. Es werden keine fremden Zeilen geändert oder vertraulichen Parentdaten ausgegeben. Bereits gelöschte Zeilen werden weder reaktiviert noch umgeschrieben. Bestehende ungültige Tags/Referenzen werden nicht automatisch bereinigt. Vorhandene Phase-2-Leerzuordnungen bleiben dort erkennbar und entfernbar.

## Vorschau, Sperren, Wiederholung und Rollback

`GET /admin/internaltag/preview` akzeptiert einen erlaubten Katalog, eine Operation, Definitions-IDs, gegebenenfalls neuen Namen und Ziel-ID. Es entstehen keine Datenbankänderungen. Die lesende Transaktion endet vor der Antwort; während der Benutzerbestätigung bleibt keine Transaktion offen.

Der Server speichert den kanonischen Operationsumfang, einen SHA-256-Fingerabdruck und die Vorschau unter einem zufälligen 192-Bit-Token im bestehenden Zend-Session-Speicher. Gültigkeit: 15 Minuten, höchstens 20 Vorschauen/Ergebnisse pro Sitzung. Bindung an Benutzer-ID, Benutzermandant und Katalog. Zum Browser gelangen nur Token, eigene Definitionsnamen/IDs und aggregierte Auswirkungen, keine internen Parentlisten oder Fingerabdrücke.

`POST /admin/internaltag/apply` verlangt gültiges CSRF, genau Token und `confirm=1`; übermittelte neue Operationsdaten werden abgewiesen. Rechte und Kontext werden erneut geprüft. Die Operation verwendet ausschließlich den Phase-2-Vertrag `Tag::transaction()` / `lockCatalog()`: vorhandene aktive Eigentümerzeile in `client` per `FOR UPDATE`, dann Definitionen in ID-Reihenfolge, anschließend Referenzen/Parentidentität in stabiler Reihenfolge. Aktuelle sperrende Reads verhindern die Verwendung eines alten Transaktionssnapshots. Sämtliche Einzel-, Bulk-, Import- und Parent-Löschpfade verwenden bereits dieselbe Eigentümersperre.

Der Fingerabdruck enthält Definitionszustände sowie alle relevanten aktiven Zuordnungs-IDs, Tag-/Parent-/Kontextwerte und Parentzustände. Für Create/Rename wird außerdem der aktive Katalog zur Konfliktprüfung einbezogen. Änderungen an Zusammensetzung oder IDs bei gleicher Anzahl werden erkannt. Änderungen außerhalb des betroffenen Umfangs lösen bei Create/Rename bewusst konservativ eine neue Bestätigung aus. Veraltete Vorschauen führen zu HTTP 409 und verlangen eine neue Vorschau. Relevante Integritätsfehler bleiben blockierend.

Definition und Zuordnungen werden innerhalb derselben Transaktion geändert. Jeder Fehler führt zum vollständigen Rollback. Es gibt keinen Lock-Fallback oder automatische Wiederholung nach Deadlock/Timeout. Nach einem Commit wird das Ergebnis in der Sitzung gespeichert: Derselbe Token liefert bei unveränderten Rechten das belegte ursprüngliche Ergebnis. Geht die Sitzung/Quittung nach einem Commit verloren, ist kein Erfolg belegbar; ein erneuter Versuch muss eine neue Vorschau verlangen. Es wird keine dauerhafte Migrations-/Operationshistorie erfunden.

Während Requests sind Eingaben/Bestätigungen gesperrt. Abbrechen, Escape, Tippen und Fokusverlust schreiben nichts. Antwortstruktur und Zahlen werden vor einer Erfolgsreaktion geprüft. Ein fehlgeschlagener oder unklarer Request aktualisiert die Liste nicht. Die Dialoge sind mit den vorhandenen Fokus-, Escape- und Tab-Regeln bedienbar. Deutsche und englische Texte wurden ergänzt; dynamische Namen werden nicht übersetzt.

## Alte Filter und Kompatibilität

Rename erhält alle ID-Links. Gelöschte/Merge-Quellen bleiben restriktive Filter: Die gemeinsame Listen-/Exportabfrage liefert keine Datensätze. Sidebar, Filterchips und Tag-Auswahl zeigen „Tag nicht verfügbar“ mit ID; Zurücksetzen ist ausdrücklich möglich. Es gibt keine Alias-/Redirecttabelle.

Die Kontaktkarte behält eine syntaktisch gültige, nicht mehr verfügbare positive Tag-ID ebenfalls im Filter und liefert null Treffer. Sie zeigt Hinweis, ausgewählte fehlende ID und Reset-Link. Falsch formatierte Filter werden weiterhin abgewiesen; Kategorie-/Rollen-/Länderprüfungen bleiben unverändert. Bulk bearbeitet weiterhin ausschließlich ausdrücklich ausgewählte, autorisierte Kontakte.

Öffentliche Shop-Tags, Slugs, Redirects, Suchfunktionen, Kategorien, bestehende Exportdateien, historische Belege, Preisregeln und E-Mail-Werbesperren werden durch diese Operationen nicht verändert. Der weiterhin fehlende `inventory`-Tabellenbestand im Fresh-Schema wurde erneut bestätigt; keine Inventartabelle oder Migration wurde ergänzt. Ein vollständiger Inventarlisten-End-to-End-Nachweis bleibt offen.

## Dateien und Testnachweise

Wesentliche Quelldateien:

* `application/models/DbTable/Tag.php`: Rechte, aggregierte Liste, Vorschau, Fingerabdruck und transaktionale Ausführung.
* `application/models/DbTable/Tagentity.php`: gesperrtes Leeren und gebündelte Merge-Inserts.
* `application/modules/admin/controllers/InternaltagController.php`, `forms/Internaltag.php`, `models/List/Internaltags.php`, `views/scripts/internaltag/index.phtml`: HTTP-, Session-, Listen-, Formular- und Darstellungskontrakt.
* `application/modules/admin/models/DbTable/{Tag,Tagentity}.php`, `views/helpers/AdminMenu.php`: Legacy-Grenze und Navigation.
* `application/views/helpers/{Tags,Toolbar}.php`, `library/DEEC/Form.php`: Einstieg und fehlende Filterwerte.
* `application/modules/contacts/{models/Map.php,controllers/ContactController.php,views/scripts/contact/map.phtml}`: restriktive alte Kartenfilter mit Hinweis und Reset.
* `js/internal-tags.js`, `css/ui.css`, deutsche/englische Default-Übersetzungen.
* `tests/tags/management*`, `tests/tags/performance.php`, erweiterter vorhandener Runner/HTTP-/Bootstrap, `tests/contacts/map.{php,py}` und vollständige Katalogkontextdaten im bestehenden Toolbar-Testadapter.

Alle Datenbanktests verwendeten ausschließlich frisch erzeugte temporäre MariaDB-Instanzen mit `--skip-networking`, Repository-Schema und synthetischen Daten. Private Anwendungszugangsdaten und Produktionsbestände wurden nicht verwendet.

| Prüfung | Ergebnis |
| --- | --- |
| `python3 -B tests/tags/run.py` | Phase-2-Kernprüfung mit 59 Assertions, acht ursprüngliche Parallelfälle, tatsächliches HTTP/ACL/CSRF und bestehende Formular-/Bulk-Browserfälle bleiben erhalten. Zusätzlich Verwaltungs-Kernprüfung, acht Admin-Parallelfälle, Admin-HTTP, Performance und tatsächliche Verwaltungsansichten für beide Kataloge bei 390/1280 px. |
| Admin-Kernprüfung | 93 Assertions: unterschiedliche gültige Verwendungen, Dubletten, fehlende/gelöschte/fremde Parents, exakter Katalogkontext trotz DB-Kollation, Create ohne Zuordnung, eindeutige Wiederverwendung, Recasing/Rename, Konflikte, Merge mit mehreren Quellen, ungültige Zielreferenzen, Leeren/Delete/Unused, gleicher Zähler bei veränderter Zusammensetzung und neuen Zuordnungs-IDs, injizierter vollständiger Merge-Rollback, historische Zeilen, Shop-/Sperrbestand und Inventargrenze. |
| Admin-Konkurrenz | Rename/Create, Merge/Assign, Merge/Bulk, Merge/Parentdelete, Clear/Import, Delete/Assign, Admin/Admin und Assign/Merge. Getrennte Prozesse/Verbindungen; der zweite Prozess muss nachweislich an der Eigentümersperre warten. Der letzte Fall erkennt anschließend die veraltete Vorschau. |
| Admin-HTTP/Chromium | Eigentümeradmin, Mitarbeiter, Child-Admin, Gast, CSRF, Kontextmanipulation, unbestätigte/abgelaufene Vorschau, Replay, Legacy-/Trash- und geerbte Routen. Browser: Neu/Rename/Multi-Source-Merge/Clear/Delete/Unused-Auswahl, explizite Vorschau/Bestätigung, Cancel/Escape, doppelte Bestätigung, fehlerhafte Preview-/Apply-Antwort, Ziel-Link, Layout und Javascriptfehler. Screenshots visuell geprüft. |
| Bestehende PHP-Suiten | Kontakt-Tags 74, Artikel-Tags 80, Kontaktimport 22, Kontaktexport 89, Tag-/Parent-Löschung 119, Slugs 71, Sitesuche 168, Admin-ACL 68, CSRF 298; Toolbar/Filter 165/2547/3142 Prüfungen bestanden. |
| `python3 -B tests/deletion/database.py` | Bestehende echte InnoDB-/Paralleltests, 294 Kaskaden-/Kompatibilitätsfälle, 27 Inquiry-, 22 Dateifälle und Datei-Browser bei 390/1280 px bestanden. Injektionsfehler sind erwartete Negativfälle. |
| `python3 -B tests/contacts/map.py` | 46 Datenbank- und 22 HTTP-Prüfungen; Browser unter `/erp` und `/` bei 390/1280 px, jeweils 54 Assertions; Stress mit 5248 Kontakten bestanden. Zusätzliche Prüfung des leeren Bestands und Hinweises bei fehlender Tag-ID. |
| `python3 -B tests/security/email-suppression.py` | Wiederholung ohne parallele Testdatenbanken: 86/86 bestanden, Chromium bei 320/1024 px bestanden. Erster Lauf: 85 bestanden und ein temporärer MariaDB-Fehler beim Entfernen einer Aria-Temporärdatei unter `/tmp`; keine Codeänderung an der Werbesperre. |
| Syntax und Diff | PHP-Lint für alle 26 auftragsbezogenen PHP-/View-Dateien bestanden; Python-Dateien syntaktisch geprüft; `git diff --check` ohne Befund. JavaScript wurde in Chromium ausgeführt; ein separater Node.js-Check war mangels installiertem Node.js nicht verfügbar. |

Ein Wiederholungslauf wurde nach Kern-/Parallel-/Performancetests mit SIGTERM beendet. Der anschließende vollständige Lauf mit ungepufferter Ausgabe endete mit Exit 0 und sämtlichen oben genannten Admin-Browserfällen; es blieb kein fehlgeschlagener Tag-Test offen.

## Performance und Voraussetzungen für eine Produktivfreigabe

Gemessen mit PHP 8.3.6 und MariaDB 10.11.14, 32-MB-InnoDB-Buffer, 35.000 zusätzlichen synthetischen Kontakten, 12.000 Quell- und 4.000 bestehenden Zielzuordnungen. Der Merge benötigt 8.000 neue Zielzeilen. Abschließender vollständiger Abnahmelauf: Liste **121,65 ms**, lesende Vorschau **356,61 ms**, gesamte gesperrte Apply-Transaktion **898,70 ms**. Andere Läufe lagen beispielsweise bei 47,69 / 163,28 / 704,36 ms, 94,60 / 210,02 / 1159,26 ms und 213,95 / 401,09 / 1901,41 ms; Code- und lokale Laststände variierten während der Arbeit. Abfragezahlen: **1 / 4 / 26**, einschließlich Transaktions-/Lockaufrufen. Die 16 Insert-Batches erklären die größenabhängige Anzahl; es gibt keine Einzelabfrage oder Einzeltransaktion je Parent. Laufzeiten sind lokale Warmdaten-Messungen, keine Produktionsgarantie.

`EXPLAIN` der Listenabfrage: Definition `t`: `type=index`, `key=PRIMARY`, geschätzt 66 Zeilen; Zuordnung `e`: `type=ref`, `key=tagid`; Parent `p`: `type=eq_ref`, `key=PRIMARY`, eine Zeile. Der vorhandene Kontextindex für Definitionen fehlt weiterhin. Ein zusammengesetzter Definitions-/Zuordnungsindex ist für größere Kataloge gesondert anhand tatsächlicher Größen und Pläne zu bewerten. Es wurde keine Schemaänderung vorgenommen und keine Migration angelegt.

Die Eigentümersperre serialisiert beide internen Kataloge und bestehende Imports desselben Mandanten. Ein langer Import kann die Verwaltung entsprechend warten lassen; die gemessene Apply-Dauer ist keine Obergrenze. Listen/Vorschauen laden den jeweiligen Definitionskatalog bzw. betroffene Referenzen in Speicher; extreme Katalog-/Referenzgrößen benötigen gesonderte Lastmessungen.

Vor Produktivnutzung: eindeutig identifizierte Installation und tatsächliches Schema prüfen, `intl`/`mbstring` und InnoDB kontrollieren, die unveränderten sieben lesenden Auditblöcke ausführen, Konflikte separat bewerten, Sicherung und Wiederherstellbarkeit sowie Session-Speicherung kontrollieren und die Rechte/Navigation an den tatsächlich eingesetzten Mandantenfreigaben abnehmen. Erst danach konkrete Operationen anhand ihrer Vorschau ausdrücklich bestätigen. Daraus folgt keine Erlaubnis zur automatischen Bestandsbereinigung.

Version bleibt **1.1.8**. Historische SQL-Dateien, M1-Baseline, Registry und M1-/M2G-Historien wurden nicht verändert oder initialisiert. Keine Produktivdatenänderung, kein Push, Merge, Tagging oder Deployment. Phase 4 und produktive Bereinigung wurden nicht begonnen.

## Ergänzende MariaDB-10.5.29-Prüfung – 2026-12-06

Der unveränderte vollständige Tag-Runner `python3 -B tests/tags/run.py` wurde nach Abschluss von Phase 4A auf exakt **MariaDB 10.5.29** erneut ausgeführt und endete mit **Exit 0**. Eine portable offizielle Binary, privat entpackte Laufzeitbibliotheken und ein nur für den Testprozess gesetzter Suchpfad ermöglichten den Lauf mit frischer temporärer Datenbank, synthetischen Daten und `--skip-networking`. Keine bestehende Datenbankinstallation wurde aktualisiert, ersetzt oder umkonfiguriert.

Alle Tag-Prüfungen aus Phase 2, 3 und 4A bestanden, einschließlich SQL, Eigentümersperren/23 echter Parallelfälle, Vorschau/Bestätigung, Transaktionen/Rollback, Diagnose/Bereinigung, größerer Bestände, EXPLAIN und Chromium bei 390/1280 px. Kein Kompatibilitätsfehler der Tag-Implementierung festgestellt. Laufzeitnachweis, Umfang, Messwerte, Hostabhängigkeiten und Grenzen stehen im [ergänzten Phase-4A-Bericht](tag-system-phase4a.md#mariadb-10529-nachpruefung). Die früheren Messwerte oben bleiben Nachweise ihrer damaligen 10.11-Abnahme; es handelt sich um keine produktive Betriebsabnahme.

Dieser Nachprüfungsauftrag ändert ausschließlich Dokumentation. Anwendung und Tests bleiben unverändert, Version weiterhin 1.1.8. Keine Produktionsverbindung, Migration, Bereinigung, kein Push und kein Deployment.
