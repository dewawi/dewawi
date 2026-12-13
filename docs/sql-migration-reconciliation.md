# SQL-Inventur und kontrollierter Migrationsabgleich

Stand: 05.12.2026. Veröffentlichung bleibt **1.1.8**. Kein Release, Deployment,
Produktivlauf oder automatischer Abgleich wird durch diese Dokumentation freigegeben.

## Geprüfte Herkunft und vollständige Inventur

Ausgangspunkt ist das lokale Release-Tag `1.1.8` mit Commit
`7ceb5e6b3c278d45eba2881ee1b4ff22edf8282c`. Der Arbeitsbaum war zu Beginn sauber.
Verglichen wurden die gesamte SQL-Historie `1.1.8..02427c7f`, alle Änderungen unter
`install/config`, der tatsächliche Katalog und die im Anwendungscode hinzugefügten
DDL-Anweisungen. `data.sql` und die übrigen historischen Upgrade-Dateien besitzen
seit dem Release keine Änderungen. Die eingefrorene M1-Referenz bleibt unverändert.

| Herkunft seit Release | Vollständiger fachlicher SQL-Umfang | M1-Zuordnung / Ergebnis |
| --- | --- | --- |
| `e5e1eb40` | `shop.shippingcurrency`, `shop.pickupenabled`; eindeutige Indizes `shipping_clientid_id` an `shop` und `item`; `shopshippingclass`, `shopshippingzone`, `shopshippingtariff`, `shopitemshipping`, `shopshippingcombination`, jeweils einschließlich aller Spalten, Indizes und mandanten-/shopbezogenen Fremdschlüssel | **001-shop-shipping.sql**, bereits korrekt registriert, unverändert |
| `2812d8a9` | `shop.shippingtaxpolicy` | **002-shop-shipping-tax.sql**, bereits korrekt registriert, unverändert |
| `14a9d8c5` | `shop.paymentconfigured`; `shoppaymentmethod`, `shoppaymentcredit` mit deren Indizes | **003-shop-payment.sql**, bereits korrekt registriert, unverändert |
| `02427c7f` | `address.geoversion` CHAR(32) NULL, `geostatus` VARCHAR(16) NULL, `geoattempts` TINYINT UNSIGNED NOT NULL DEFAULT 0, `geonext` BIGINT UNSIGNED NOT NULL DEFAULT 0, `geoaccuracy` VARCHAR(16) NULL; Index `geocoding_due(clientid,geostatus,geonext)`; `contact_geocoding_quota(id,keyhash,day,credits,next_at)` mit Primärschlüssel und InnoDB/utf8mb4 | **004-contact-geocoding.sql**, neu registriert nach 003; 7 DDL-Anweisungen; keine DML oder Koordinatenänderung |
| `46252d0c` | `email_suppression`, `email_suppression_event`, `email_suppression_state`; `emailmessage.purpose`, `emailmessage.senderclientid`; Übernahme auch gelöschter gesperrter Altadressen je Mandant mit Normalisierung, Audit-Ereignissen, Synchronisierung der bisherigen `email`-Felder und geprüftem Bereitschaftsmarker | **005-email-suppression.sql**, neu registriert nach 004; 9 DDL-/DML-Anweisungen; betreuter technischer Lauf erforderlich |

Die historischen SQL-Ergänzungen stammen nachweislich erst aus den beiden letzten
oben genannten Commits. Nach Entfernung des Geocoding-Anhangs wurde am 05.12.2026
auch der doppelte E-Mail-Anhang entfernt. `update-1.1.7-1.1.8.sql` entspricht jetzt
**bytegenau dem Release-Tag `1.1.8`**; keine veröffentlichte historische Anweisung
wurde geändert. Alle fünf Einzelmigrationen und der Katalog bleiben unverändert.
Für E-Mail-Sperren gibt es ausschließlich den regulären M1-Pfad über 005.
Installationen, die den früheren Anhang bereits importiert haben, benötigen den
unten beschriebenen Abgleich; weder den alten Anhang noch 005 blind wiederholen.

005 verwendet statische DDL statt dynamischem SET/PREPARE/EXECUTE. Der bisherige
abschließende SELECT-Bericht ist durch eine unter M1s strengem SQL-Modus wirksame
Validierung beim Schreiben des NOT-NULL-Bereitschaftsmarkers ersetzt: unvollständige
Normalisierung/Auditdaten dürfen weder den Versand aktivieren noch M1-Erfolg erzeugen.
Bestehende Freigaben oder Sperren werden nicht durch automatische Reparatur verändert.
MariaDB mit REGEXP_REPLACE beziehungsweise geeignetes MySQL 8 ist erforderlich.

Zwei weitere, bewusst **nicht fachliche** Tabellen werden von den vorhandenen
kontrollierten Einrichtungspfaden verwaltet: `dewawi_schema_migration` durch M1
und `dewawi_system_update` durch M2G. Die Prüfung der produktiven PHP-Differenzen
findet keine weiteren neuen Feature-DDL außerhalb des SQL-Bestands. Diese
Infrastruktur ist weder eine fehlende Feature-Migration noch eine zweite Historie.

`structure.sql` entspricht dem Gesamtergebnis 001–005; ein vollständiger isolierter
Schemaabgleich prüft Tabellen, Typen, Defaults, Nullbarkeit, Engines, Kollationen,
Indizes und Fremdschlüssel. Es ist keine Änderung am bereits passenden Schema nötig.
Das frische E-Mail-Bereitschaftssignal ist nur bei fehlenden ungeprüften Altsperren
erlaubt; bestehende Daten werden dadurch nicht als migriert angenommen.

## Zustände und zulässiges Verhalten

| Tatsächlicher Zustand | Verhalten / nächster Schritt |
| --- | --- |
| Vollständige veröffentlichte 1.1.8-Basis; keine Featureobjekte | Historische Datenübernahmen separat nachweisen, M1-Basis gegebenenfalls ausdrücklich registrieren. 001–005 in Katalogreihenfolge vorbereiten und jeweils freigeben. |
| 001–003 korrekt in M1; Geocoding fehlt vollständig | 004 ist der nächste Schritt. Vorprüfung liest sämtliche Zielobjekte; danach explizite Freigabe. |
| Geocoding teilweise manuell vorhanden, auch nur Index oder Quotentabelle | Vorprüfung von M1 und M2G stoppt vor der ersten DDL-Anweisung von 004 mit `ambiguous`. Keine neuen Felder und kein Historieneintrag für 004. Gesonderter Abgleich erforderlich. |
| Geocoding vollständig manuell vorhanden, ohne M1-Eintrag | Derselbe Konflikt; bloße Schema-Gleichheit beweist keine M1-Ausführung. Kein Überspringen und keine automatische Erfolgsregistrierung. |
| 004 korrekt abgeschlossen und Prüfsummen/Abhängigkeiten unverändert | Als abgeschlossen anzeigen, unverändert lassen und nicht wiederholen. 005 ist gegebenenfalls ausstehend. |
| Neuinstallation mit aktuellem Zielschema, ohne Featurehistorie | Die Installation erstellt keine fiktiven M1-Featureeinträge. Baselineprüfung allein kann Zusatzobjekte akzeptieren, die nächste Featureausführung blockiert jedoch an bereits vorhandenen Objekten. Separat freizugebende Snapshot-/Historieninitialisierung nötig. |
| M1 `started`/`failed`, auch nach letztem DDL ohne Abschluss | Weiterhin gesperrt; Wartung und Beweise erhalten. Keine automatische Fortsetzung, Wiederholung oder Rücksetzung. |
| Vorinstallierte E-Mail-Sperren / Spalten aus dem alten Pfad | Entsprechend separat mit 005 und dessen Datenübernahme-/Auditvoraussetzungen abgleichen; keine DDL oder Datenübernahme blind wiederholen. |

Die additive Vorprüfung ist eine Konfliktschranke für die vorhandenen Katalogformen,
kein allgemeiner SQL-Beweis und keine Erkennung sämtlicher möglicher Schemaabweichungen.
Historieneinträge allein bescheinigen den damaligen Lauf; sie beweisen keinen
später unverändert gebliebenen Istzustand. Direkte externe Schreiber müssen gestoppt sein.

## Gesondert freizugebender Abgleichweg

1. Zunächst **nur lesen**: Installation/Datenbank eindeutig bestimmen, eingesetzten
   Code/Katalog mit Prüfsummen sichern, M1- und M2G-Zustand einschließlich Zeitpunkten,
   Anweisungsnummern, Fehlern und bisherigen Betriebsprotokollen erfassen. Keine
   Anmeldedaten oder Kundendaten in öffentliche Berichte übernehmen.
2. `SHOW CREATE TABLE address`, `SHOW FULL COLUMNS FROM address`,
   `SHOW INDEX FROM address` und gegebenenfalls
   `SHOW CREATE TABLE contact_geocoding_quota` mit **allen sieben** Anweisungen von
   004 abgleichen: Typen, Länge, unsigned, Default, Nullbarkeit, Indexreihenfolge,
   Primärschlüssel, Engine und Kollation. Nicht nur Tabellennamen zählen.
   Vorhandene Koordinaten/Revisionen und Quotendaten unverändert sichern und den
   Erhalt überprüfbar protokollieren. Für 005 entsprechend alle drei Tabellen,
   beide Nachrichtenspalten sowie Sperr-/Freigabe-/Auditdaten und den Marker prüfen.
3. Eine Abgleichmatrix pro Anweisung erstellen: nachweislich ausgeführt, fehlend,
   abweichend oder unklar; Herkunft und Beweisreferenz nennen. `statement_number`
   wird vor Ausführung geschrieben und beweist daher nicht den Erfolg dieses
   Schrittes. Vorhandene Objekte und NULL-Statusfelder beweisen keine Ausführung.
4. **Vor jeder Änderung eigene Betreiberfreigabe einholen:** aktuelle Sicherung,
   nachgewiesene Wiederherstellbarkeit, Schreibpause einschließlich Fremdjobs und
   alter Anfragen, konkreter geprüfter Maßnahmenplan, Daten-/Koordinatenerhalt,
   Rückfallplan und Verantwortlicher. Die Freigabe dieser Entwicklungsaufgabe ist
   ausdrücklich keine Freigabe für diesen installationsbezogenen Eingriff.
5. Der vorhandene M1 hat **keinen Adopt-/Repair-/Resume-Befehl**. Deshalb lässt sich
   ein manueller Teil-/Vollzustand derzeit nicht über die normale Updateoberfläche
   nachregistrieren. Ein eigener SQL-INSERT/UPDATE in die Historie würde eine
   nicht erfolgte M1-Ausführung vortäuschen und ist kein zulässiger Abgleichweg.
   Ein überprüfter Wiederherstellungspfad kann eine bekannte konsistente
   Vormigrationssicherung in einer isolierten Kopie herstellen, den echten M1-Lauf
   durchführen und unter gesondertem Plan alle seitdem entstandenen Geschäftsdaten
   verlustfrei berücksichtigen. Die Freigabe muss diese Datenübernahme und deren
   Prüfung einschließen; kein blindes Zurückspielen alter Daten über aktuelle.
   Ist das nicht möglich, bleibt der Zustand gesperrt, bis eine gesondert
   beauftragte, beweisgebundene Übernahme-/Recovery-Lösung vorhanden ist. Hier wird
   weder ein solcher Befehl entwickelt noch ein Historieneintrag erfunden.
6. Erst nach nachgewiesen konsistenter Wiederherstellung tatsächliches Schema,
   Daten und beide Metadatenbestände erneut prüfen. Erfolgsprotokoll referenzieren;
   Wartung ausschließlich über den dafür zulässigen Abschlussweg aufheben.
   Keine Datenbankobjekte oder Historie zur Umgehung einer Sperre löschen.

## E-Mail-Anhang: gesonderter Abgleich bereits importierter Zustände

Der frühere Anhang ist ausschließlich als historische Referenz in Commit
`9a4be649` verfügbar. Er ist kein freigegebener SQL-Lauf mehr. Die Testwerkzeuge
lesen diese Referenz nur zum Aufbau eigener Wegwerfdatenbanken; es gibt keine
neue offizielle Kopie und keinen alternativen Reparaturpfad.

Vorbereitung und Ausführung von 005 müssen bereits bei einer einzelnen vorhandenen
Nachrichtenspalte oder Sperrtabelle stoppen. Zu unterscheiden sind insbesondere:

| Zustand ohne 005-Historie | Erforderlicher Nachweis / Verhalten |
| --- | --- |
| Einzelne Tabelle oder Spalte vorhanden | Definition gegen 005 prüfen; fehlende Schritte auflisten. Keine erste CREATE-Anweisung ausführen, keine Historie ergänzen. |
| Vollständige DDL, keine Übernahme | Alle drei Sperrtabellen einschließlich Indizes/Engine/Kollation, `purpose` und `senderclientid` prüfen; Datenübernahme nicht aus DDL ableiten. |
| Sperrzeilen übernommen, Audit oder Marker fehlt | Quelle einschließlich gelöschter Zeilen, normalisierte Schlüssel je Mandant, Audit und Marker getrennt prüfen. Nicht fortsetzen oder Erfolg markieren. |
| Alter Anhang vollständig mit Marker `(1,1)` importiert | Marker und Tabellenexistenz beweisen keinen M1-Lauf. Aktuelle Daten, Audit und Herkunft prüfen; 005 bleibt blockiert. |
| Nach manuellem Import tatsächlich entsperrte Adressen | `active=0`, `releasedat`, `releasedby`, `releasereason` und passendes `release`-Ereignis sichern. Auch veraltete gelöschte `email`-Zeilen dürfen diese Freigaben nicht erneut sperren. |

Ausschließlich lesend erfassen: `SHOW CREATE TABLE` für `email`, `emailmessage`
und alle drei Sperrtabellen; vorhandene M1/M2G-Datensätze; Quelle/Duplikate je
Mandant; Sperr- und Freigabezeiten, Akteure, Gründe und Auditereignisse. Für aktive
Altsperren muss der normalisierte Schlüssel in der dauerhaften Tabelle nachweisbar
sein. Nicht gesperrte Quellzeilen allein beweisen keine historische Entsperrung;
keine Freigabe oder Auditgeschichte daraus erfinden. Leere oder internationale
Altadressen brauchen eine gesonderte Bewertung. Ein Marker ohne vollständige,
konsistente Quellen- und Auditnachweise genügt nicht zur Versandfreigabe.

Die oben beschriebene Abgleichmatrix, Sicherung, verifizierte Wiederherstellbarkeit,
Schreibpause und installationsbezogene Betreiberfreigabe sind vor jedem Eingriff
verpflichtend. Sperren, Freigaben und Auditbelege bleiben erhalten. Der vorhandene
M1 besitzt keinen Adopt-/Repair-/Resume-Befehl: kein Löschen vorhandener Tabellen,
kein SQL-Replay und kein INSERT/UPDATE von Erfolgseinträgen zur Umgehung der Sperre.
Wenn keine konsistente Vormigrationssicherung samt geprüftem verlustfreiem
Datenübernahmeplan vorhanden ist, bleibt der Zustand bis zu einer gesondert
beauftragten Recovery-Lösung gesperrt. Dieser Auftrag führt keinen solchen
Betriebseingriff aus.

## Updateoberfläche und Betriebsgrenzen

Das Öffnen der Updateseite ist rein lesend; auch die dort angezeigte Ausführungsart
(Browser oder Terminal) des vollständigen Plans wird ohne Zustandsänderung ermittelt.
Erst „Updates vorbereiten“ (bzw. „Basisregistrierung vorbereiten“) kann M2G-Zustand
einrichten und andere Anwendungszugriffe sperren. Die anschließende Freigabe
registriert entweder allein die geprüfte Basis oder führt den **vollständigen**
geordneten Plan aller ausstehenden Migrationen durch M1 aus; gespeicherte ältere
Einzelschrittaufträge behalten ihren Umfang. Ein ungeklärter Zielzustand
(`ambiguous`) oder eine fehlgeschlagene Migration sperrt den gesamten Plan vor bzw.
ab der betroffenen Migration. 004 ist grundsätzlich additive DDL; die tatsächlichen
Größen-, Laufzeit-, MariaDB- und Rechteprüfungen bleiben maßgeblich. 005 enthält
DML; ein Plan mit 005 läuft über den freigegebenen Terminalbefehl.
Details: [M2G](../tools/updates/DATABASE.md).

Keine Migration aktiviert Geoapify, erteilt Datenschutzfreigaben oder richtet Cron
ein. Das Geocoding-Schema muss vor Nutzung der neuen Speicherkette vollständig
sein. Bei fehlenden Adressfeldern nennt die Statusanzeige das erforderliche
Datenbankupdate; fehlgeschlagenes Auto-Save darf keine Adress-/Koordinatenänderung
hinterlassen. Betriebsfreigaben bleiben in [automatic-geocoding.md](automatic-geocoding.md).

## Verifikation der Bereinigung vom 05.12.2026

Ausgangscommit: `853aa8df`, Arbeitsbaum zu Beginn sauber. Die historische Datei ist
bytegleich zum Tag `1.1.8`; SHA-256:
`3ba7aa1e20985927ca3af47240320e09dc7c945f8a05c5f585f84b1e01e636be`.
Alle fünf Einzelmigrationen einschließlich 005 und `registry.json` wurden auch
byteweise gegen den Ausgangsstand geprüft und nicht verändert. Kein neues SQL,
keine Prüfsummenänderung, keine neue Migration oder Anwendungsversion.

| Tatsächlich ausgeführte Prüfung | Ergebnis |
| --- | --- |
| `python3 -B tests/install/migrations.py` | PASS, 266 Prüfungen; echte veröffentlichte 1.1.8-Basis → 001–005; gesamtes Zielschema gleich Neuinstallation; abgeschlossene Migrationen unverändert; kein Replay nach Fehler/Abbruch |
| Historische E-Mail-Zustände innerhalb derselben M1-Suite | PASS, sechs getrennte Fälle: einzelne Spalte, einzelne Tabelle, vollständige DDL ohne Übernahme, Übernahme ohne Audit/Marker, vollständig importierter Anhang und anschließend tatsächlich entsperrte Adresse; zwei M1-Ausführungsversuche je Zustand bleiben vor DDL/DML gesperrt; Schema, Geschäftsdaten, Sperren, Freigaben, Audit, Marker und Historie bleiben unverändert |
| Datenintegrität von 005 innerhalb derselben M1-Suite | PASS, gelöschte Sperrquellen, Dubletten, Mandantentrennung, unverändert freie/entsperrte Quelladressen, Audit ohne Duplikate, Freigabe samt Akteur/Grund/Zeit; isolierter Test der unveränderten DML-Klauseln lässt auch veraltete gelöschte Quellen keine belegte Freigabe erneut sperren; Abschlussmarker verweigert fehlendes Audit und ungeprüfte internationale Normalisierung |
| `python3 -B tests/install/import-db.py` | PASS, veröffentlichtes 1.1.7 → 1.1.8 und danach M1 001–005 entspricht Neuinstallation mit 135 Anwendungstabellen, historischer Straßenindex erhalten; alte Datei erhält Sperrquellen unverändert, erst M1 übernimmt sie samt Audit und Marker; zusätzlich 66 UOM-Prüfungen |
| `python3 -B tests/security/email-suppression.py` | PASS, 86 Sicherheits-/Parallelitäts-/Kompatibilitätsfälle sowie Chromium bei 320/1024 px; ehemaliger Anhang ausschließlich eingefrorene temporäre historische Fixture aus Git, kein produktiver Migrationsweg |
| `python3 -B tests/security/email-message-status-db.py` | PASS, 31 Prüfungen mit echtem Schema |
| `python3 -B tests/admin/update-database.py` | PASS im isolierten Wiederholungslauf, 371 M2G-Prüfungen einschließlich des echten 005-Laufs; der erste Lauf endete beim Kontowechsel mit `MySQL server has gone away`, im Wiederholungslauf nicht reproduziert; der unveränderte Export von `853aa8df` besteht ebenfalls mit 371 Prüfungen |
| `php tests/security/smtp-routing.php` | PASS, 15 Prüfungen ohne SMTP-Verbindung |
| `php tests/security/quote-email.php` | PASS, 364 Prüfungen |
| `php tests/security/email-history.php` | PASS, 233 Prüfungen |
| `php tests/security/email-contactperson-assignment.php` | PASS, 54 Prüfungen |
| `php tests/security/shop-email-recipients.php` / `shop-email-content.php` | PASS, 57 / 94 Prüfungen |
| `php tests/security/system-updates.php` / `admin-access.php` / `bootstrap-auth.php` / `permissions.php` | PASS, 122 / 68 / 29 / 453 Prüfungen |
| `php tests/security/contact-import-write.php` | FAIL, vorhandene In-Memory-Fixture: `Call to undefined method ContactImportWriteConnection::prepare()` im Geocoding-Pfad. Im unveränderten Export des Ausgangscommits `853aa8df` identisch mit Exit 255 reproduziert. Keine dieser Anwendungsklassen oder dieser Test wurden geändert; gesonderte Fixture-Korrektur bleibt offen. |
| PHP-Syntax, Python-AST, Arbeitsbaum-/Staging-Prüfung | PASS für beide geänderten PHP- und Python-Dateien; historische SQL-Gleichheit und unveränderte 001–005/Katalog zusätzlich geprüft |

SQL ausschließlich auf Wegwerf-MariaDB 10.11.14 unter `/tmp` ohne Netzwerklistener,
HTTP nur Loopback, simulierter Mailtransport. PHP 8.3.6 und Chromium. Kein separater
MySQL-Server, Zielhosting, Produktionszugriff oder echte SMTP-Übergabe geprüft.
Die Laufzeit-Sicherheitsfälle für fehlende Tabellen, ungültige Freigaben, Mandanten-
und Rechteverletzungen bleiben aktiv. Es gibt keine automatische Übernahme oder
Historienkorrektur für vorinstallierte Zustände. Vor einem Betriebseingriff gilt die
separat freizugebende Abgleichanleitung oben; kein Eingriff ist hiermit freigegeben.

Geänderte Dateien dieser Bereinigung:

- `AGENTS.md`
- `install/config/update-1.1.7-1.1.8.sql`
- `tests/install/import-db.php`
- `tests/install/migrations/catalog.py`
- `tests/security/email-suppression.php`
- `tests/security/email-suppression.py`
- `tests/security/email-suppression.md`
- `tools/migrations/README.md`
- `docs/sql-migration-reconciliation.md`

## Lokale Verifikation der Migrationsregistrierung vom 04.12.2026

PHP 8.3.6, MariaDB 10.11.14, Chromium. SQL ausschließlich gegen separat gestartete
Wegwerfserver unter `/tmp` mit `--skip-networking`; HTTP ausschließlich Loopback.
Providerantworten und Mailtransport sind simuliert. Die Sandbox blockierte zunächst
Testsockets; die tatsächlichen erfolgreichen Läufe erfolgten mit freigegebener
lokaler Socket-Ausführung. Es wurde keine bestehende Datenbank angesprochen.

| Ausgeführter Befehl | Ergebnis |
| --- | --- |
| `python3 -B tests/install/migrations.py` | PASS, 214 Prüfungen einschließlich realer 001–005, vollständiger Schema-Gleichheit, manueller Teil-/Vollzustände, Neuinstallation ohne erfundene Historie, Abbruch zwischen echten Geocoding-DDLs, Prüfsummen, Reihenfolge, Sperren und fehlender automatischer Wiederholung |
| `python3 -B tests/install/import-db.py` | PASS, veröffentlichtes 1.1.7 → 1.1.8 plus M1 001–005 entspricht frischer Installation mit 135 Anwendungstabellen; historischer Straßenindex erhalten; zusätzlich 66 UOM-Prüfungen |
| `python3 -B tests/admin/update-database.py` | PASS, 371 M2G-Prüfungen; echter Katalog einschließlich 004 und betreuter 005-Ausführung, rein lesender POST mit SELECT-Konto, unveränderter aktiver Plan/Wartung, Indexkonflikt vor DDL, Fehler-/Abbruch-/Rechte-/CSRF-/Parallelitätsprüfungen; Chromium DE/EN bei 1280/390/320 px |
| `python3 -B tests/admin/update-worker.py` | PASS, 867 M2B/M2C/M2D-Prüfungen einschließlich Baselinefreigabe, Replay, Fehlern, Abbruch, Parallelität und Chromium; anschließend erneut 701 M2E- und 100 M2F-Prüfungen |
| `python3 -B tests/admin/update-worker.py --hosting-only` | PASS, 701 M2E-, 33 M2F-Speicher- und 100 M2F-Browser-/Integrationsprüfungen |
| `python3 -B tests/admin/updates.py` | PASS, 334 lesende Update-, Historien-, ACL-, SELECT-only- und Chromium-Prüfungen |
| `python3 -B tests/admin/update-shop-integration.py` | PASS, 137 Update-/Shop-Prüfungen plus 134 Bestell-/ERP-, 45 Versand- und 45 Versandsteuerprüfungen auf derselben tatsächlich migrierten Datenbank |
| `python3 -B tests/contacts/automatic-geocoding.py` | PASS, 45 Karten-, 87 automatische Geocoding-/Migrations-/Worker-/ACL-/Formularprüfungen und 12 Browserprüfungen für Desktop/Mobil, echtes Auto-Save, Polling und Wiederöffnen; fehlendes Schema zeigt Handlungsbedarf und fehlgeschlagene Speicherung erhält Adressen/Koordinaten |
| `python3 -B tests/contacts/external-geocoding.py` | PASS, 36.568 Prüfungen des entfernbaren Werkzeugs mit 27.863 synthetischen Adressen, 28 simulierten Batches und sechs Budgetfenstern; zusätzlich bestehende Diagnose-/Deferral-/Stadtgenauigkeitsprüfungen |
| `python3 -B tests/contacts/geocoding.py` | PASS, 454 manuelle Geocoding-/SQL-/Parallelitäts- und 281 Format-/Kompatibilitätsprüfungen |
| `php tests/contacts/contact-add.php` | PASS, 17 Fälle |
| `php tests/contacts/contact-deletion.php` | PASS, 16 Fälle |
| `python3 -B tests/security/email-suppression.py` | PASS, 86 Sicherheitsfälle einschließlich historischem Block, gelöschten Sperren, Normalisierung, Freigabeerhalt und Versandblockade bei Fehlern; Chromium bei 320/1024 px |
| `php tests/security/system-updates.php` | PASS, 122 Administrator-/Identitäts-/Mandanten-/ACL-Fälle |
| `php tests/security/admin-access.php` | PASS, 68 Fälle |
| `php tests/security/bootstrap-auth.php` | PASS, 29 Fälle |
| `php tests/security/permissions.php` | PASS, 453 Fälle |
| `php tests/translations/runtime.php` | PASS, 157 Prüfungen |
| `python3 -B tests/translations/audit-test.py` | PASS, 30 Tests |
| PHP-Syntaxprüfung aller geänderten PHP/PHTML-Dateien; Python-AST und Katalog-JSON | PASS, 13 PHP/PHTML-Dateien, 7 Python-Dateien |

Die bisherigen M1-Tests prüfen nun die tatsächlich veröffentlichte SQL-Basis aus
Tag `1.1.8`. Die Installerprüfung ergänzt daran den echten M1-Katalog und blendet
nur dessen zentrale Historientabelle beim fachlichen Schema-Vergleich aus. Die
alten singulären Katalogannahmen in M2A/M2D wurden durch die vollständige aktuelle
ID-Liste ersetzt. Keine negative Sicherheitsprüfung wurde entfernt. Die frühere
Geocoding-Wiederholbarkeitsprüfung wurde durch die verbindliche Abweisung manueller
Teil-/Vollzustände und unterbrochener M1-Läufe ersetzt.

Ein separater MySQL-Server und die tatsächliche Zielhosting-Umgebung wurden nicht
geprüft. Reale Mehrbenutzer-Betriebssystemisolation, Backups, Restores und fremde
Schreiber benötigen weiterhin Betriebsabnahme. Keine Geoapify-/Cron-Aktivierung,
Produktivänderung, Versionsanhebung, Veröffentlichung oder Push.

## Dateien der Migrationsregistrierung vom 04.12.2026

`structure.sql`, Migrationen 001–003, eingefrorene Referenz und Anwendungsversion
bleiben unverändert. Die Änderungen vom 04.12.2026 betreffen diese 30 Dateien:

```text
AGENTS.md
application/modules/admin/controllers/UpdatesController.php
application/modules/admin/views/scripts/updates/database.phtml
application/modules/admin/views/scripts/updates/summary.phtml
application/modules/contacts/models/AutomaticGeocoding.php
docs/automatic-geocoding.md
docs/sql-migration-reconciliation.md
install/config/migrations/1.1.8-1.1.9/004-contact-geocoding.sql
install/config/migrations/1.1.8-1.1.9/005-email-suppression.sql
install/config/migrations/README.md
install/config/migrations/registry.json
install/config/update-1.1.7-1.1.8.sql
languages/de_DE/admin/updates.php
languages/de_DE/contacts/geocoding.php
languages/en_US/admin/updates.php
languages/en_US/contacts/geocoding.php
tests/admin/update-baseline.py
tests/admin/update-database.py
tests/admin/update-shop-integration.py
tests/admin/updates.py
tests/contacts/automatic-geocoding.php
tests/install/import-db.php
tests/install/import-db.py
tests/install/migrations.py
tests/install/migrations/catalog.py
tools/migrations/Inspector.php
tools/migrations/Migrator.php
tools/migrations/README.md
tools/updates/DATABASE.md
tools/updates/Database.php
```
