# Tag-System Phase 4A – Integrität und kontrollierte Bereinigung

Stand: 2026-12-06. Entwicklung für 1.1.9; der Anwendungscode bleibt auf **1.1.8**.

## Umfang und Ausgangslage

`/admin/internaltag` bietet getrennt für Kontakt- und Artikel-Tags einen aufklappbaren Bereich „Datenintegrität“ und eine explizite technische Bereinigung. Phase-2-Kataloge und Phase-3-Verwaltung bleiben die Grundlage. Kein neues Framework, keine Migration, kein zusätzlicher Index, keine Versionsänderung.

Die vom Betreiber gelieferten produktiven Befunde für Mandant 100 wurden ausschließlich als Testmuster verwendet. Es gab keine Verbindung zur Datenbank `cloud`, keinen Produktionszugriff und keine produktive Bereinigung. Die dort berichteten 16.957 Kontakt-Zuordnungen und die Laufzeit von 116,466 Sekunden der allgemeinen UNION-Diagnose sind **Betreiberangaben**, keine hier erneut erhobenen Messungen. [Ursprünglicher Audit](tag-system-audit.md), [Phase 2](tag-system-phase2.md) und [Phase 3](tag-system-phase3.md) bleiben unverändert.

## Diagnose und fachlicher Vertrag

Die Diagnose liest aktive eigene Definitionen sowie aktive eigene Zuordnungen im **binär exakten** Kontext `contacts/contact` beziehungsweise `items/item`. Die jeweils zuständige Parenttabelle wird ausschließlich aus dieser festen Zuordnung bestimmt. Definitionen müssen zusätzlich Shop 0 haben. Es gibt keine UNION über verschiedene Parenttabellen und keine Parent-Materialisierung über alle Mandanten.

Angezeigt werden Definitionen, verwendete/ungenutzte Tags, aktive Zuordnungszeilen, gültige eindeutige Tag-Parent-Paare, Leerzuordnungen, überzählige Dubletten, Zuordnungen zu nachweislich gelöschten eigenen Parents, fehlende/gelöschte Definitionen und fehlende Parents. Fremde Definitionen, fremde Parents und eingehende Referenzen mit abweichendem Mandanten/Modul/Controller werden separat gezählt. Die Rückrichtung umfasst auch eigene bereits gelöschte Definitionen. Unbekannte Löschzustände werden als ungeklärt ausgewiesen.

Ein gültiges Paar verlangt eine aktive eigene Definition in genau diesem internen Katalog und einen aktiven eigenen Parent. Unterschiedliche Tag-IDs bleiben unterschiedliche Definitionen. Die Namensbewertung wird zusätzlich vorgenommen und ändert diese vorhandenen Beziehungen nicht.

Namen verwenden tatsächlich `Tag::nameKey()` aus Phase 2: Normalisierung/Validierung, NFC und vollständiges Unicode Case Folding über mbstring, einschließlich der dortigen Längen-, Zeichen- und BMP-Grenzen. Die Tests unterscheiden `Cafe` von `Café` und erkennen NFC/NFD, `Straße`/`STRASSE` sowie `İ`/`i` mit kombinierendem Punkt. Eine Datenbankkollation ist dafür kein Ersatz. Ungültige Namen und Konfliktgruppen zeigen nur eigene IDs/Titel, mit vorhandener Umbenennung beziehungsweise Link zur gefilterten Liste für ein bewusstes Zusammenführen. Ungenutzte Definitionen führen zur bestehenden Liste `usage=unused`.

Die Detailzähler dürfen sich überlappen. Sicherheitskonflikte und ungeklärte Referenzen werden nach Zuordnungs-ID zusammengefasst. Fremde Parentdaten und fremde Tag-Titel werden weder gelesen noch ausgegeben; Fremdbezüge erscheinen ausschließlich als Zähler.

## Bereinigungsregeln

Drei Checkboxen sind einzeln oder gemeinsam auswählbar:

1. **Leerzuordnungen:** aktive eigene Zeilen mit `tagid=0` soft-löschen, sofern der Parent eindeutig eigen und aktiv oder nachweislich gelöscht ist.
2. **Dubletten:** nur wiederholte gültige Paare desselben Tags und Parents im eigenen exakten Katalog. Erhalten bleibt die erste bestehende Zeile nach `ordering ASC, id ASC`. Die übrigen werden soft-gelöscht. Bereits gelöschte historische Zeilen nehmen nicht an der Auswahl teil. Vorschau: Anzahl erhaltener Paare und bis zu 20 Beispiele der erhaltenen IDs mit Reihenfolge.
3. **Gelöschte Parents:** aktive eigene Zeilen zu einem vorhandenen eigenen Parent mit `deleted=1` soft-löschen. Weder Parent noch Definition verändern oder wiederherstellen.

Die Ausführung bildet die Vereinigung der Kandidaten-IDs. Beispiel im Lasttest: 84 Leerzuordnungen + 5 Dubletten + 72 gelöschte Parents − 10 Überschneidungen = **151 tatsächlich geänderte Zeilen**. Das sind synthetische Testzahlen, keine erwarteten Produktionszahlen. Eine Dublette an einem gelöschten Parent gehört allein zur Parent-Kategorie, weil sie kein gültiges aktives Paar ist.

**Konservative Konfliktgrenze:** Bereits ein Sicherheitskonflikt oder eine ungeklärte Referenz sperrt die gesamte technische Bereinigung dieses Katalogs. Keine Teilreparatur bei fremden, fehlenden oder gelöschten Definitionen, fehlenden/fremden Parents oder unbekannten Zuständen. Namen und ungenutzte Definitionen werden ausschließlich angezeigt und blockieren die klar bestimmte technische Bereinigung nicht. Shop-Tags und andere Kontexte bleiben außerhalb des Umfangs.

## Rechte, Vorschau und Atomarität

Wiederverwendet werden `Tag::canManage()/requireManagement()`, die bestehende aktive Eigentümerzeile als gemeinsame Sperre beider internen Kataloge, `Tag::transaction()` und der vorhandene Admin-Preview-/Apply-Controller. Ausschließlich Administratoren des tatsächlichen Katalogeigentümers dürfen Diagnose und Bereinigung ausführen. Parent-Child-Freigaben für Lesen/Zuordnen erweitern diese Verwaltungsberechtigung nicht.

Die GET-Vorschau erzeugt keine Datenbankänderung. Der Server speichert den vollständigen Plan in der bestehenden Session, gebunden an Benutzer-ID, Mandant und Katalog: 15 Minuten Gültigkeit, höchstens 20 Einträge, zufälliges 24-Byte-Token. Der Browser bekommt keine Kandidaten-ID-Liste und keinen Fingerabdruck. Apply verlangt POST, CSRF und `confirm=1`; nur Token und Bestätigung werden als Nutzdaten akzeptiert. Bedingungen, Kontextüberschreibungen und frei übermittelte Zuordnungs-IDs bestimmen keine Ausführung.

Unter Eigentümersperre werden Definitionen, Zuordnungen und Parentzustände erneut mit sperrenden Reads gelesen. Der inkrementelle SHA-256-Fingerabdruck umfasst konkrete Definitionen und alle gelesenen Zuordnungs-/Parentzustände, nicht nur Anzahlen. Auch ein Austausch bei gleichbleibender Anzahl oder eine veränderte Reihenfolge invalidiert die Vorschau. Ein zwischenzeitlich eingetretener Integritätskonflikt sperrt ebenfalls ohne Änderungen.

Updates erfolgen in Blöcken von höchstens 500 eindeutigen IDs, erneut eingeschränkt auf Eigentümer, exakten Kontext und aktive Zeilen. Die betroffene Zeilenanzahl muss stimmen. Alle Blöcke liegen in derselben Transaktion. Ein erzwungener Fehler im zweiten Block rollt den ersten vollständig zurück. Kein physisches Löschen und keine Hintergrundbereinigung. Wiederholte Apply-Requests erhalten den bestehenden gespeicherten Erfolgsbeleg, ohne erneut zu schreiben; die vorhandene Session-Speicherung und ihre Request-Serialisierung bleiben Voraussetzung.

## Geänderte Dateien

- `application/models/DbTable/Tag.php`: Diagnose, Unicode-Konflikte, Kandidaten, Fingerabdruck, Erweiterung des bestehenden Preview-/Apply-Vertrags um `cleanup`.
- `application/models/DbTable/Tagentity.php`: direkte katalogbezogene Joins, Gegenrichtungsprüfung und begrenzte Soft-Delete-Updates.
- `application/modules/admin/controllers/InternaltagController.php`: Diagnose im Index, Kategorien in der Vorschau, Requestvalidierung.
- `application/modules/admin/forms/Internaltag.php`, `application/modules/admin/views/scripts/internaltag/{index,_integrity}.phtml`: vorhandene Buttons/Dialoge, Diagnose und Checkboxen.
- `js/internal-tags.js`, `css/ui.css`: bestehende jQuery-Dialogsteuerung und responsive Darstellung.
- `languages/{de_DE,en_US}/default/{common,messages}.php`: Bezeichnungen und Meldungen.
- `tests/tags/{bootstrap,http,worker,management-worker}.php`, `tests/tags/run.py`: bestehende isolierte Testumgebung um weitere synthetische Eigentümer und Workerparameter ergänzt; Standardlauf behält Phase 2/3 vollständig bei. `--integrity-only` ist ein gezielter zusätzlicher Testmodus.
- `tests/tags/integrity.php`, `integrity.py`, `integrity-performance.php`: Integrität, HTTP, Parallelität, Chromium und Lastmessung.

## Verifikation

Ausschließlich temporäre lokale MariaDB-Instanzen mit Socket ohne Netzwerk, synthetische Daten und lokale HTTP-Testserver. Alle folgenden ausgeführten Prüfungen bestanden:

| Aufruf / Bereich | Ergebnis |
|---|---|
| `python3 -B tests/tags/run.py` | Phase 2: 59 Kernprüfungen, 8 echte Rennen, HTTP und tatsächliche Picker/Bulk-Dialoge bei 390/1280 px. Phase 3: 93 Modellprüfungen, HTTP, 8 Admin-Rennen, 35.000-Kontakt-Lasttest und 4 Admin-Browserkombinationen. Zusätzlich 176 Phase-4A-Modellprüfungen, Cleanup-HTTP, 7 echte Rennen, Lasttest und 4 Cleanup-Browserkombinationen. |
| `python3 -B tests/tags/run.py --integrity-only` (abschließend erweitert) | 59 Kern- und 176 Integritätsprüfungen; alle Cleanup-HTTP-/Parallel-/Browserprüfungen erneut bestanden. 35 Last-/SQL-Prüfungen einschließlich Abgleich der vier unten dokumentierten SELECTs für beide Kataloge. Expliziter Abbrechen-Button und Umbenennung eines ungültigen Namens direkt aus der Diagnose zusätzlich im Browser geprüft. |
| `php tests/security/contact-tags.php`, `item-tags.php` | 74 / 80 Prüfungen. |
| `php tests/security/contact-import-write.php`, `contact-export.php` | 22 / 89 Prüfungen. |
| `php tests/security/admin-access.php`, `csrf.php` | 68 / 298 Prüfungen. |
| `php tests/deletion/item-tags.php` | 119 Prüfungen. |
| `python3 -B tests/deletion/database.py` | Isolierter Batch-Rollback/Parallelität, 294 Kaskaden-/Routenprüfungen, 27 Inquiry- und 22 Datei-Prüfungen, Datei-E2E bei 390/1280 px. |
| `python3 -B tests/contacts/map.py` | 46 DB-, 22 HTTP-, zweimal 54 Chromium-Prüfungen für Root und `/erp`, beide Bildschirmbreiten; Lasttest mit 5.248 Kontakten bestanden. |
| `php tests/site/slugs.php`, `search.php` | 71 / 168 Shop-/Website-Prüfungen. |
| `php tests/ui/filter-buttons.php` | 165 / 2.547 / 3.142 Prüfungen. |
| `python3 -B tests/security/email-suppression.py` | Alle 86 Sperrprüfungen sowie Chromium bei 320/1024 px bestanden. E-Mail-Implementierung und deren Tests vollständig unverändert. |
| PHP-Lint, Python-Parse, `git diff --check` | Alle geänderten PHP-/PHTML-Dateien, Python-Testdateien und Diff geprüft. |

Phase-4A umfasst pro Katalog den Einzelnachweis jeder Fehlerart und der Vereinigungsmenge, Erhalt nach Reihenfolge/ID, getrennte Definitionen trotz ähnlicher Namen, unveränderte gelöschte Historien/Parents/Definitionen/Shop-Kontexte, unbekannte Zustände, ausgehende und eingehende Kontext-/Mandantenfehler, fehlende/gelöschte Definitionen und Parents. Auch zusätzliche 501 Fehlerzeilen mit Triggerfehler im zweiten Updateblock werden atomar zurückgerollt. Das beabsichtigte SIGNAL/Fehlerlogging in Rollbacktests ist kein offener Testfehler.

HTTP prüft CSRF, Bestätigung, injizierte Bedingungen/IDs/Kontexte, Eigentümer-/Child-/Katalogbindung, fehlende Adminrechte, gleiche Anzahlen bei ausgetauschten IDs, spätere Konflikte und gespeicherte Erfolgsbelege. Die sieben neuen echten MariaDB-Rennen sind Cleanup gegen Einzelzuordnung, Bulk, tatsächlichen Import, Merge und tatsächliche Parent-Löschung sowie Einzelzuordnung und Parent-Löschung vor einem bereits erstellten Cleanup-Plan. Der zweite Worker muss jeweils an der Eigentümersperre warten; alte Pläne werden danach verworfen.

Chromium prüft beide Kataloge bei 390/1280 px: Diagnosezähler, einzelne und kombinierte Auswahl, tatsächliche eindeutige Mengen/Überschneidung, keine Preview-Schreibzugriffe, Escape und Abbrechen, Kategorienwechsel invalidiert Token, veraltete und fehlerhafte Antworten, doppelte Bestätigung, aktualisierte Diagnose, keine JS-Fehler und kein horizontaler Seitenüberlauf. Mobile Dialogvorschau visuell anhand Screenshot geprüft.

Keine ausstehende fehlgeschlagene Regression. Die obigen Ergebnisse stammen aus der ursprünglichen Abnahme auf MariaDB 10.11. Die zunächst fehlende MariaDB-10.5-Prüfung wurde mit der [nachfolgenden Nachprüfung](#mariadb-10529-nachpruefung) ergänzt. Die produktive Web-/Eigentümer-/Betriebsabnahme bleibt offen.

## Performance und Abfragepläne

Der Lasttest ergänzt 35.000 eigene Kontakte, über 17.000 aktive Zuordnungen, mehrere Mandanten und getrennte Kataloge. Leerzuordnungen, Dubletten, gelöschte Parents, Überschneidungen, ungültige Namen, Unicode-Konflikte und historische Zeilen sind enthalten. Der vollständige Lauf enthält zusätzlich den bisherigen Phase-3-Bestand mit 35.000 Kontakten eines anderen Eigentümers.

Diagnose und Vorschau verwenden jeweils drei SELECTs plus BEGIN/COMMIT, ohne N+1. Die vorhandene aggregierte Verwaltungsliste bleibt ein SELECT. Apply verwendet zusätzlich Eigentümersperren und die benötigten Updateblöcke. Die Paarzählung nutzt die sortierten Zuordnungen direkt; der Fingerabdruck wird zeilenweise gehasht, ohne einen zusätzlichen serialisierten Gesamtsnapshot.

Die Messung zählt alle vom Zend-Profiler erfassten Abfragen einschließlich Transaktionsbefehlen. Speicher: PHP `memory_get_usage(true)`-Differenz und Prozessmaximum; letzteres umfasst auch vorherige Testschritte und ist keine isolierte Request-RSS-Messung. Sperrdauer: Beginn des ersten Eigentümer-Lock-SELECTs bis Ende COMMIT, einschließlich möglicher Wartezeit. Rohdaten des vollständigen Laufs: `/tmp/dewawi-tag-integrity-performance-full.json`, letzter gezielter Lauf: `/tmp/dewawi-tag-integrity-performance.json`; Bilder: `/tmp/dewawi-tag-integrity-{contacts,items}-{390,1280}.png`.

Messung des vollständigen Laufs auf MariaDB 10.11.14: 35.000 zusätzlich erzeugte eigene Kontakte, **17.158 aktive eigene Zuordnungen**, 17.007 gültige Paare. Bereinigung: 151 Zeilen, gültige Paare/Verwendung/Definitionen unverändert. Ein lokaler Durchlauf, keine Hochrechnung auf Produktion.

| Schritt | Laufzeit ms | Abfragen inkl. Transaktion | Speicher-Differenz MiB | bisheriges Prozessmaximum MiB |
|---|---:|---:|---:|---:|
| Vorhandene Verwaltungsliste | 55,01 | 1 | 0 | 6 |
| Integritätsdiagnose | 233,66 | 5 | 32 | 38 |
| Cleanup-Vorschau | 181,01 | 5 | 0 | 38 |
| Cleanup-Apply | 302,23 | 10 | 0 | 38 |

Gemessene Eigentümersperre: **301,98 ms**. Null zusätzliche Allokation bedeutet Wiederverwendung bereits reservierter PHP-Speicherblöcke, nicht speicherfreie Verarbeitung. Die Gegenprobe ohne großen Phase-3-Fremdmandantenbestand ergab 160,05 / 223,13 / 224,47 ms für Diagnose / Vorschau / Apply und ebenfalls 38 MiB Maximum. Der unveränderte Phase-3-Lasttest bestand mit 16.000 Zuordnungen: Liste 28,76 ms (1 Query), Merge-Vorschau 103,01 ms (4), Merge-Apply 546,55 ms (26).

EXPLAIN aus dem vollständigen Lauf (Schätzwerte, nach Bereinigung; keine zusätzlichen Indizes):

| Abfrage | Tabellenzugriffe / Schlüssel | Zusätze |
|---|---|---|
| Verwaltungsliste | `t`: index/PRIMARY, ca. 117; `e`: ref/filter über tagid/deleted, ca. 278 (50%); `p`: eq_ref/PRIMARY, 1 | Using where; rowid filter |
| Eigene aktive Definitionen | `tag`: index/PRIMARY, ca. 117 | Using where |
| Eigene Zuordnungen | `e`: ALL, ca. 41.232; `t` und `p`: jeweils eq_ref/PRIMARY, 1 | Using where; Using filesort |
| Gegenrichtung | `e`: index/PRIMARY, ca. 41.232; `t`: eq_ref/PRIMARY, 1 | Using where |

Im gezielten Lauf wählt die Gegenrichtung stattdessen `t`: ALL (ca. 52), danach `e`: ref/tagid (ca. 29), mit temporary/filesort. Das zeigt die Datenabhängigkeit der Pläne. Der teure allgemeine Parent-UNION entfällt, ein Zuordnungsscan wird jedoch ausdrücklich nicht ausgeschlossen.

## Effizientere ausschließlich lesende SQL-Diagnose

Diese SELECTs ersetzen die allgemeine UNION-Diagnose durch getrennte Katalogabfragen. Beispiel **Kontakte, Eigentümer 100**; den bestätigten Eigentümer explizit einsetzen. Für Artikel `contact` als Tabelle durch `item`, `contacts` durch `items` und den Controllerliteral `contact` durch `item` ersetzen. Keine `inventory`-Tabelle voraussetzen. Jede Abfrage bleibt separat lesend; ein konsistenter gemeinsamer Snapshot kann im Diagnosewerkzeug als lesende Transaktion ausgeführt werden. Keine Reparatur aus diesen Ergebnissen ableiten.

Definitionen und tatsächliche Verwendung:

```sql
SELECT COUNT(*) AS definitions,
       COALESCE(SUM(uses > 0), 0) AS used,
       COALESCE(SUM(uses = 0), 0) AS unused
FROM (
    SELECT t.id,
           COUNT(DISTINCT CASE WHEN e.clientid = t.clientid
                 AND BINARY e.module = 'contacts' AND BINARY e.controller = 'contact'
                 AND p.clientid = t.clientid AND p.deleted = 0 THEN p.id END) AS uses
    FROM tag t
    LEFT JOIN tagentity e ON e.tagid = t.id AND e.deleted = 0
    LEFT JOIN contact p ON p.id = e.entityid
    WHERE t.clientid = 100 AND BINARY t.module = 'contacts'
      AND BINARY t.controller = 'contact' AND t.shopid = 0 AND t.deleted = 0
    GROUP BY t.id
) d;
```

Aktive eigene Zuordnungen, technische Kategorien und ausgehende Konflikte:

```sql
SELECT COUNT(*) AS active_assignments,
       COALESCE(SUM(e.tagid = 0), 0) AS empty,
       COALESCE(SUM(e.tagid <> 0 AND t.id IS NULL), 0) AS missing_definitions,
       COALESCE(SUM(t.id IS NOT NULL AND t.deleted <> 0), 0) AS deleted_definitions,
       COALESCE(SUM(p.id IS NULL), 0) AS missing_parents,
       COALESCE(SUM(p.clientid = 100 AND p.deleted = 1), 0) AS deleted_parents,
       COALESCE(SUM(t.id IS NOT NULL AND (t.clientid <> 100 OR t.shopid <> 0
                 OR NOT(BINARY t.module <=> 'contacts')
                 OR NOT(BINARY t.controller <=> 'contact'))), 0) AS foreign_definitions,
       COALESCE(SUM(p.id IS NOT NULL AND p.clientid <> 100), 0) AS foreign_parents,
       COUNT(DISTINCT CASE WHEN t.clientid = 100 AND t.shopid = 0 AND t.deleted = 0
                 AND BINARY t.module = 'contacts' AND BINARY t.controller = 'contact'
                 AND p.clientid = 100 AND p.deleted = 0
                 THEN CONCAT(e.tagid, ':', e.entityid) END) AS valid_pairs
FROM tagentity e
LEFT JOIN tag t ON t.id = e.tagid
LEFT JOIN contact p ON p.id = e.entityid
WHERE e.clientid = 100 AND BINARY e.module = 'contacts'
  AND BINARY e.controller = 'contact' AND e.deleted = 0;
```

Nur überzählige gültige Dubletten, ohne ähnliche Definitionen zusammenzufassen:

```sql
SELECT COALESCE(SUM(pair_rows - 1), 0) AS duplicates
FROM (
    SELECT COUNT(*) AS pair_rows
    FROM tagentity e
    JOIN tag t ON t.id = e.tagid AND t.clientid = 100 AND t.shopid = 0
              AND BINARY t.module = 'contacts' AND BINARY t.controller = 'contact' AND t.deleted = 0
    JOIN contact p ON p.id = e.entityid AND p.clientid = 100 AND p.deleted = 0
    WHERE e.clientid = 100 AND BINARY e.module = 'contacts'
      AND BINARY e.controller = 'contact' AND e.deleted = 0
    GROUP BY e.tagid, e.entityid
    HAVING COUNT(*) > 1
) d;
```

Gegenrichtung, auch bei gelöschten eigenen Definitionen:

```sql
SELECT COUNT(*) AS inbound_conflicts
FROM tag t
JOIN tagentity e ON e.tagid = t.id AND e.deleted = 0
WHERE t.clientid = 100 AND BINARY t.module = 'contacts'
  AND BINARY t.controller = 'contact' AND t.shopid = 0
  AND (e.clientid <> 100 OR NOT(BINARY e.module <=> 'contacts')
       OR NOT(BINARY e.controller <=> 'contact'));
```

Die Kategorien überlappen; ihre Summen ergeben keine Bereinigungsmenge. Die UI berechnet diese aus eindeutigen IDs und prüft zusätzlich unbekannte Zustände. Unicode-Namenskonflikte müssen weiterhin durch den PHP-Vertrag geprüft werden. `GROUP BY title` unter `utf8_general_ci` liefert keinen solchen Nachweis. Die SQL-Alternative ist keine Bereinigungsanweisung.

## MariaDB-Kompatibilität und Grenzen

Bei der ursprünglichen Phase-4A-Abnahme stand ausschließlich MariaDB **10.11.14** zur Verfügung, ohne Docker/Podman oder separate 10.5-Binary. Daher fehlte damals ein ausgeführter MariaDB-10.5.29-Nachweis. Die nachfolgende Nachprüfung ergänzt ihn mit einer portablen 10.5.29-Binary. Die oben dokumentierten 10.11-Messungen bleiben historische Vergleichswerte. Keine bestehende Datenbankinstallation wurde aktualisiert, ersetzt oder umkonfiguriert.

Die Diagnose materialisiert den eigenen Katalogzustand zur exakten Fingerabdruckprüfung; Aufwand und Speicher wachsen mit dessen Zuordnungsmenge. Es gibt keine materialisierte Vereinigung aller Parenttabellen. Die vorhandenen Einzelindizes erlauben dennoch je nach Datenverteilung einen Scan der Zuordnungstabelle und Filesort; der Betrieb mit sehr vielen Mandanten muss separat gemessen werden. Sperrende Reads können dabei mehr Zeilen sperren als die reine Änderungsmenge. Es wurde kein zusätzlicher Index eingeführt. Bereinigung benutzt dieselbe Eigentümersperre wie bisher und blockiert während ihrer Transaktion auch konkurrierende Änderungen am anderen internen Katalog desselben Eigentümers.

<a id="mariadb-10529-nachpruefung"></a>

## Abschließende MariaDB-10.5.29-Nachprüfung – 2026-12-06

**Ergebnis: Der unveränderte vollständige Tag-Runner für Phase 2, 3 und 4A bestand auf exakt `10.5.29-MariaDB` mit Exit 0. Kein SQL- oder funktionaler Kompatibilitätsfehler in der geprüften Tag-Suite festgestellt.** Geprüfter Repositorystand: `950126d9`, einschließlich Implementierung `f193b1bc`. Dieser Nachprüfungsauftrag ändert ausschließlich die Berichte zu Phase 2/3/4A; Anwendung, Testcode, Schema und Version bleiben unverändert.

### Isolierte Bereitstellung und Laufzeitnachweis

Eine zusätzliche lokale Installation oder Containerplattform war nicht nötig. Verwendet wurde das offizielle [MariaDB-10.5.29-Archiv](https://archive.mariadb.org/mariadb-10.5.29/bintar-linux-systemd-x86_64/), Datei `mariadb-10.5.29-linux-systemd-x86_64.tar.gz`. Die heruntergeladene Datei wurde gegen die dort veröffentlichte `sha256sums.txt` geprüft: `b1e3cb49086fadffb9d0025ee77170eaa868db67a0a0d468fcfb06e903cdf3f8`.

Archiv und Hilfsdateien liegen ausschließlich unter `/tmp/dewawi-mariadb105-check-zx61460l`. `ldd` zeigte auf diesem Ubuntu-24.04-Host fehlende `libaio.so.1`, `libncurses.so.5` und `libtinfo.so.5`. Die passenden Pakete `libaio1_0.3.113-4_amd64.deb`, `libncurses5_6.4-4_amd64.deb` und `libtinfo5_6.4-4_amd64.deb` wurden aus dem offiziellen Debian-Archiv ([libaio](https://deb.debian.org/debian/pool/main/liba/libaio/), [ncurses](https://deb.debian.org/debian/pool/main/n/ncurses/)) geladen und mit `dpkg-deb -x` privat unter `compat/` entpackt. Keine Paketinstallation, keine Ausführung von Paket-Installationsskripten und keine Änderung an Systembibliotheken.

Zwei kurzlebige Wrapper unter `shim/` leiten ausschließlich `mariadb-install-db` und `mariadbd` auf das entpackte Archiv um und ergänzen dessen `--basedir`. Der Client stammt ebenfalls aus dem Archiv. Nur der Testprozess und seine Kinder erhalten den passenden `PATH` und `LD_LIBRARY_PATH`. Der bestehende Runner und seine synthetischen Daten wurden vollständig unverändert verwendet:

```sh
TAG_MARIADB_DIR=/tmp/dewawi-mariadb105-check-zx61460l
PATH="$TAG_MARIADB_DIR/shim:$TAG_MARIADB_DIR/mariadb-10.5.29-linux-systemd-x86_64/bin:$PATH" \
LD_LIBRARY_PATH="$TAG_MARIADB_DIR/compat/lib/x86_64-linux-gnu:$TAG_MARIADB_DIR/compat/usr/lib/x86_64-linux-gnu" \
PYTHONUNBUFFERED=1 python3 -B tests/tags/run.py
```

Die einmalige Start-/Protokollhülle `/tmp/dewawi-run-tags-mariadb105.py` führte genau diesen Runner aus und las zusätzlich dessen Servermetadaten. Es gibt keine neue Testinfrastruktur im Repository. Das MariaDB-Installationsskript und der Server erhielten `--no-defaults`; Datenverzeichnis, Socket, PID-Datei und temporäre SQL-Dateien stammen ausschließlich aus dem vom Runner neu erzeugten Verzeichnis `/tmp/dewawi-tags-50su7tg0`. Testdatenbank: `dewawi_tags`, aufgebaut aus `install/config/structure.sql`. Private Anwendungszugangsdaten wurden nicht verwendet.

SQL-seitig während des Laufs bestätigt:

| Merkmal | Tatsächlicher Wert |
|---|---|
| Server / Client | `10.5.29-MariaDB` / Client Distrib `10.5.29-MariaDB` |
| Serverrevision laut Startlog | `c461188ca6ad6ec3a54201eb87ebd75797d296df` |
| Netzwerk | `@@skip_networking=1`, Serverlog Port 0; ausschließlich eigener Unix-Socket |
| Transaktionsisolation | `REPEATABLE-READ` |
| SQL-Modus | `STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_AUTO_CREATE_USER,NO_ENGINE_SUBSTITUTION` |
| Tabellen `client`, `contact`, `item`, `tag`, `tagentity` | Jeweils InnoDB und `utf8_general_ci` |
| Serverdefault / Anwendungstestverbindung | Serverdefault `latin1_swedish_ci`; Tabellen ausdrücklich `utf8_general_ci`, PHP-Testadapter ausdrücklich `charset=utf8` |
| PHP / InnoDB-Buffer | PHP 8.3.6, 32 MiB Buffer Pool |

Der Runner beendete HTTP- und Datenbank-Testserver selbst; das Testdatenverzeichnis samt Socket wurde anschließend entfernt. Die entpackten Dateien und Nachweise unter `/tmp` sind temporäre Artefakte, kein eingerichteter Dienst. Keine Verbindung zu `cloud` oder einer anderen produktiven Datenbank, kein Einsatz produktiver Daten.

### Ausgeführte Prüfungen

| Bereich | Ergebnis auf 10.5.29 |
|---|---|
| Phase 2 | 59 Real-Schema-Kernprüfungen, alle 8 echten Eigentümersperr-/Parallelfälle, HTTP mit ACL/CSRF/Parent-Child-Grenzen sowie Picker-/Bulk-Browserfälle bei 390/1280 px bestanden. |
| Phase 3 | 93 Verwaltungsprüfungen, HTTP mit Vorschau/Bestätigung/Replay/veraltetem Zustand, alle 8 Admin-Parallelfälle, großer Merge und beide Kataloge im Browser bei 390/1280 px bestanden. |
| Phase 4A | 176 Integritäts-/Bereinigungsprüfungen, HTTP mit Manipulation/CSRF/Bindung/Replay, alle 7 echten Cleanup-Rennen, 35 Last-/SQL-Prüfungen und beide Kataloge im Browser bei 390/1280 px bestanden. |
| SQL und Atomarität | Fresh-Schema, tatsächliche Modellabfragen, sperrende Reads, bestätigte Writes sowie injizierte Rollbacks einschließlich Fehler im zweiten Cleanup-Updateblock bestanden. Die vier lesenden SQL-Diagnosen wurden für beide Kataloge gegen die Modellzähler abgeglichen. |
| Zusammensetzung und Historie | Überlappung, deterministischer Dubletten-Erhalt, veraltete Vorschau bei gleicher Anzahl, unveränderte historische Zeilen/Definitionen/Parents und fremde/ungeklärte Referenzen bestanden. |
| Parallelität | Insgesamt 23 echte Rennen aus Phase 2/3/4A; der zweite Worker musste an der Eigentümersperre warten. Beabsichtigte Stale-Preview-Abbrüche sind bestandene Negativfälle, keine fehlgeschlagenen Writes. |

Der vollständige Lauf endete mit **Exit 0**, 47 `PASS:`-Zeilen und ohne fehlgeschlagene Assertion. Die 10.5-Nachprüfung umfasst die vorhandene Tag-Suite. Die übrigen Import-/Export-/Karten-/Shop-/E-Mail-Regressionsnachweise in der ursprünglichen Tabelle oben gelten weiterhin für die damalige 10.11-Abnahme; sie wurden in diesem abgegrenzten Auftrag nicht separat auf 10.5 wiederholt. Tatsächliche Bulk-/Import-/Parent-Löschpfade sind Bestandteil der hier ausgeführten Tag-Paralleltests.

### Performance und EXPLAIN auf 10.5.29

Vorhandener Phase-3-Bestand: 35.000 zusätzliche Kontakte, 12.000 Quell- und 4.000 Zielzuordnungen; Merge fügt 8.000 fehlende Zielzuordnungen hinzu. Liste **64,78 ms** (1 Abfrage), Merge-Vorschau **157,97 ms** (4), gesperrtes Merge-Apply **682,82 ms** (26). Listen-EXPLAIN: `t` index/PRIMARY (geschätzt 51), `e` ref/tagid (2), `p` eq_ref/PRIMARY (1).

Vorhandener Phase-4A-Bestand: weitere 35.000 Kontakte eines anderen synthetischen Eigentümers, **17.158 aktive eigene Zuordnungen**, 17.007 gültige Paare; getrennte Kataloge und mehrere Mandanten. Bereinigung von 84 Leerzeilen + 5 Dubletten + 72 Parent-Referenzen − 10 Überschneidungen = **151 eindeutigen Zeilen**. Gültige Paare, Verwendung und Definitionen bleiben unverändert.

| Schritt | Laufzeit ms | Abfragen inkl. Transaktion | Speicher-Differenz MiB | Prozessmaximum MiB |
|---|---:|---:|---:|---:|
| Liste | 229,79 | 1 | 0 | 6 |
| Diagnose | 407,75 | 5 | 32 | 38 |
| Cleanup-Vorschau | 450,81 | 5 | 0 | 38 |
| Cleanup-Apply | 771,35 | 10 | 0 | 38 |

Gemessene Eigentümersperre: **771,00 ms**. Definition der Messgrößen wie im ursprünglichen Performanceabschnitt. Ein einzelner lokaler Durchlauf; unterschiedliche Cache-/Last-/Buildzustände erlauben keinen isolierten Leistungsvergleich der Serverversionen oder eine Produktionsgarantie.

EXPLAIN des Phase-4A-Laufs, Schätzwerte nach Bereinigung:

| Abfrage | Zugriffe / Schlüssel | Zusätze |
|---|---|---|
| Liste | `t`: index/PRIMARY, ca. 117; `e`: ref/filter über tagid/deleted, ca. 293 (50%); `p`: eq_ref/PRIMARY, 1 | Using where; rowid filter |
| Definitionen | `tag`: index/PRIMARY, ca. 117 | Using where |
| Eigene Zuordnungen | `e`: ALL, ca. 40.730; `t`/`p`: eq_ref/PRIMARY, 1 | Using where; Using filesort |
| Gegenrichtung | `e`: index/PRIMARY, ca. 40.730; `t`: eq_ref/PRIMARY, 1 | Using where |

Die bereits dokumentierten Scans und möglichen breiten InnoDB-Sperren bleiben bestehen. Es gibt keinen neuen N+1-Effekt oder Bedarf an einer funktionalen Anpassung aus diesem Test. Ein Indexvorschlag wäre ein gesonderter Auftrag und wurde hier nicht umgesetzt.

### Beobachtungen, Nachweise und verbleibende Grenzen

- **Kein Fehler der Tag-Implementierung festgestellt.** Für den geprüften SQL-Modus und das synthetische Repository-Schema besteht jetzt ein tatsächlicher 10.5.29-Nachweis für Phase 2/3/4A, Transaktionen, Parallelität und Rollback. Keine Anwendungs- oder Schemaänderung vorgeschlagen oder vorgenommen.
- **Hostabhängigkeiten:** Die ältere portable Binary benötigt die oben genannten alten Bibliotheks-SONAMEs. Die private Extraktion löste dieses Startproblem ohne Eingriff in die installierte 10.11-Laufzeit. Dies ist eine Bereitstellungsanforderung dieses Testhosts, kein Tag-SQL-Fehler.
- **Runner-Logdatei:** MariaDB 10.5.29 ergänzt beim vorhandenen `--log-error=.../log` die Endung `.err`. Der erfolgreiche Lauf ist davon unbeeinträchtigt; bei einem frühen Serverfehler würde der Runner derzeit den Pfad ohne Endung lesen. Vorschlag für eine spätere Runnerpflege: eine explizite `.err`-Endung vorgeben. Keine Testcodeänderung in diesem Auftrag.
- **Grenze:** Offizieller generischer Linux-Build, kein Nachbau des produktiven Distributions-/Paketbuilds. Produktive PHP-Weblaufzeit, Eigentümerzeile, Berechtigungs-/Sessionkonfiguration, SQL-Modus, übrige Datenbankeinstellungen und Wiederherstellbarkeit bleiben installationsbezogen abzunehmen. Der erfolgreiche Test autorisiert keine produktive Bereinigung.

Nachweise unter `/tmp/dewawi-mariadb105-check-zx61460l/`: `tag-tests-10.5.29.log`, `server-metadata.txt`, `server-startup.log`, `server-arguments.txt`, `phase3-performance.json`, `phase4a-performance.json`, SHA-256-Liste und portable Laufzeit. Die fachlichen Ergebnisse und Messwerte sind hier festgehalten, da `/tmp` nicht dauerhaft ist.

## Betreibercheckliste vor einer separat autorisierten Produktionseinführung

- [ ] **Tatsächliche PHP-Weblaufzeit** des VHosts/Pools feststellen, nicht nur CLI: PHP-Version, `extension_loaded('intl')`, `class_exists('Normalizer')`, `extension_loaded('mbstring')`, `defined('MB_CASE_FOLD')`, `memory_limit` und wirksame Session-Konfiguration in einer kontrollierten temporären Diagnose prüfen; Diagnose anschließend entfernen. Weblaufzeit wurde hier nicht produktiv bestätigt.
- [ ] Für `client`, `tag`, `tagentity`, `contact` und `item` InnoDB sowie vorhandene Spalten/Indizes bestätigen. Kein eigenmächtiges DDL.
- [ ] Den Katalogeigentümer aus der tatsächlich freigeschalteten Modulzuordnung bestimmen; dessen aktive Zeile `client.id=<owner>, deleted=0` lesend bestätigen. Produktive Eigentümerzeile bisher nicht abschließend bestätigt.
- [ ] Schreibbare, langlebige Session-Speicherung und deren Request-Serialisierung mit mehreren Tabs sowie Wiederholung bestätigen. Benutzer-/Mandantenwechsel müssen Tokens abgrenzen.
- [x] Die vollständige Tag-Suite wurde auf einer **isolierten MariaDB-10.5.29-Umgebung** einschließlich Plänen, Last, Parallelität und Rollback erfolgreich ausgeführt; siehe Nachprüfung. Die produktive Installation wurde dabei weder geprüft noch verändert.
- [ ] Aktuelle Datensicherung und tatsächlich erprobte Wiederherstellung sicherstellen; Entwicklungsnachweise sind kein Nachweis produktiver Wiederherstellbarkeit.
- [ ] Nur lesend beide internen Kataloge diagnostizieren; eigene Werte dokumentieren, Sicherheits-/Referenzkonflikte separat untersuchen. Keine Produktionszahlen oder Kollationskonflikte als automatisch sichere Löschmenge übernehmen.
- [ ] Oberfläche mit berechtigtem Eigentümer-Admin manuell abnehmen: Namen/ungenutzt-Links, Kategorieauswahl, eindeutige Mengen, Erhalt-Reihenfolge, Abbruch, veraltete Vorschau, Bestätigung; unberechtigten Admin/Child ausschließen.
- [ ] Erst nach gesonderter betrieblicher Freigabe gezielt Fehlerarten auswählen, aktuelle Vorschau prüfen und kontrolliert bestätigen. Anschließend Diagnose und gültige Verwendung vergleichen; keine Shop-Tags einbeziehen.

Keine Migration oder manuelle SQL-Bereinigung erforderlich oder ausgeführt. Keine automatische Fortsetzung mit Produktion oder Mehrfachfiltern.

## Lokale Commits

- `f193b1bc` – `add internal tag integrity cleanup`: Modelle, vorhandene Admin-Verwaltung, Dialog, Übersetzungen und Darstellung.
- `950126d9` – `verify and document tag integrity cleanup`: Testfixtures, Regressionen, Lastmessung, SQL-Abgleich und ursprünglicher Bericht.

Arbeitsstand zu Beginn sauber, keine fremden Änderungen aufgenommen. Vor beiden Commits Status, relevante Diffs und Staged Diff geprüft; explizite Pfadlisten verwendet. Kein Push, Merge, Tag oder Deployment.
