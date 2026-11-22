# C5C – Shop-Zahlungsarten und Rechnungskaufschutz

Stand: 2026-11-22. Ausgangsstand `16510539`, Arbeitsverzeichnis anfangs sauber. Anwendungsversion unverändert **1.1.8**. Kein Produktivzugriff, SMTP-Versand an echte Empfänger oder Deployment.

## Bestand und Identitätsentscheidung

`paymentmethod` ist ein mandantenbezogener ERP-Stamm mit Bezeichnungen, keine technische Zahlungsanbieter- oder Kreditkonfiguration. `salesorder.paymentmethod` speichert den **Text**, keine Fremdschlüssel-ID. Es gibt dort kein geeignetes strukturiertes Feld für die hier benötigten Zahlungshinweise und individuellen Rechnungsziele; diese werden zusätzlich in `salesorder.info` übernommen. Vorhandene Zahlungs-/Belegstatus bleiben unverändert.

`contact.paymentmethod` und `contact.paymentterm` sind Stammdaten ohne ausdrückliche shopbezogene Kreditfreigabe. `Shops_Model_DbTable_Email::findContactIdByEmail()` ist ein Zuordnungshinweis, keine Identitätsprüfung. Bestehende `shopaccount`-Datensätze enthalten Integrationszugänge; sie sind keine öffentlichen Kundenkonten. Der öffentliche Site-Router und Gastcheckout besitzen keine verifizierte Kundenanmeldung. Eine ERP-Anmeldung ist ebenfalls kein Nachweis der Identität des bestellenden Käufers.

**Öffentlicher Rechnungskauf ist daher vollständig gesperrt**, auch bei bekannter Kunden-E-Mail, Kundennummer, Firmenname, aktivem Kreditdatensatz oder behaupteter Identität in Request/Registry. Es wurde keine Anmeldung oder Identitätsplattform improvisiert. Ein späterer öffentlicher Rechnungskauf benötigt eine gesonderte Implementierung einer authentifizierten, widerrufbaren und mandanten-/shopgebundenen Kundenidentität. Auch als „nur verifizierte Kunden“ konfigurierte Vorkasse-/Abholmethoden sind bis dahin öffentlich nicht verfügbar.

## Administration und Datenmodell

Unter **Administration → Shops → Shop bearbeiten → Shop-Zahlungsarten** führt der neue Tab zur bestehenden ERP-Oberfläche. Native Formulare mit explizitem Speichern, vorhandene DEEC-Komponenten, serverseitige Validierung und CSRF; kein konkurrierender Auto-Save-Ablauf.

- `shop.paymentconfigured`: standardmäßig 0. Bestehende Shops bleiben im sichtbar gekennzeichneten **Legacy-Zahlungsbetrieb**, ohne automatische Abschaltung oder erfundene Zahlungsart. Der Betreiber aktiviert den konfigurierten Betrieb ausdrücklich. Das Anlegen einer Zahlungsart aktiviert ihn nicht. Bei bereits konfiguriertem Betrieb führt das Deaktivieren aller geeigneten Methoden **nicht** zurück in den Legacy-Modus.
- `shoppaymentmethod`: Shop/Mandant, technische Art, Anzeigename, Aktivierung, Reihenfolge, Gäste/verifizierte Kunden, Lieferung/Abholung, Hinweise, Empfänger/IBAN/Verwendungszweck, optionales Rechnungsziel, ERP-Zuordnung samt zulässigem ERP-Mandanten, Erstellungs-/Änderungsnachweis. Neue Einträge sind inaktiv. Bezeichnungen bestimmen niemals die technische Art.
- `shoppaymentcredit`: eindeutige Freigabe je Shop/Mandant/Kontaktmandant/interner Kontakt-ID, aktiv/inaktiv, optionales individuelles Rechnungsziel, Erstellungs-/Änderungsnachweis. Ein leeres Kundenziel übernimmt das Ziel der Shop-Rechnungsart; ein gepflegtes Kundenziel überschreibt es. Identität und Bonität werden dadurch nicht automatisch bestätigt. Keine Kreditlimits oder automatische Bonitätsprüfung implementiert.

Bestehende ERP-Zahlungsarten und Kontaktfelder wurden nicht umgedeutet. Keine automatische Übernahme von Kontaktstammdaten als Freigabe. Keine neue globale Berechtigung. Shop-Administration erfordert bestehende Adminrechte und autorisierte Modulmandanten; Kreditverwaltung zusätzlich Kontakt-Leserechte und den zulässigen Kontaktmandanten. Parent-Child-Freigaben bleiben explizit. Eine bloße Artikel-/Kontaktfreigabe erteilt keine Zahlungsadministration. Bankdaten stammen ausschließlich aus der vom Betreiber gespeicherten Shopkonfiguration; vorhandene Kundenbankkonten werden nicht als Shopkonto veröffentlicht.

## Verfügbarkeit und Kundenablauf

| Art | Öffentlicher Checkout | Bedingungen |
| --- | --- | --- |
| Vorkasse / Banküberweisung | Ja | Aktiv, Gastfreigabe, passende Versandoption, gültige ERP-Zuordnung, Hinweise, Empfänger, formal gültige IBAN und Verwendungszweckhinweis. |
| Zahlung bei Abholung | Ja | Zusätzlich ausdrücklich aktivierte Selbstabholung und vom Kunden gewählte Abholung. Bei Lieferung nie verfügbar. |
| Kauf auf Rechnung | Nein | Fehlende verifizierte öffentliche Kundenidentität. Administrative Vorbereitung und kontrollierte manuelle ERP-Übernahme verfügbar. |

Der vorhandene zweistufige Checkout bleibt bestehen. Nur zulässige Methoden erscheinen in der aktuellen Auswahl; beim Wechsel Lieferung/Abholung aktualisiert vorhandenes jQuery die Auswahl ohne weitere Checkout-Stufe. Eine einzige geeignete Methode kann vorausgewählt werden. Mehrere Methoden erfordern Auswahl. Die Prüfung zeigt Bezeichnung, gespeicherte Hinweise und gegebenenfalls Überweisungsdaten deutlich vor dem verbindlichen Abschluss.

Bei fehlender Auswahl/Verfügbarkeit gibt es keinen verbindlichen Abschluss; Hinweis und Kontaktmöglichkeit erscheinen. Unbekannte Fracht oder Steuer bleiben nach C5B unverbindliche Anfragefälle. Katalog und Warenkorb werden nicht deaktiviert. Zahlung ist stets **unbestätigt**: Bestellung, Abholung oder ERP-Übernahme erzeugen weder Zahlungseingang noch Transaktion oder automatische Zahlungseingangs-E-Mail.

Vor Abschluss werden aktuelle Konfiguration, Versandoption, ERP-Zuordnung und verfügbare Methoden erneut bestimmt. Der Payment-Stand geht in den vorhandenen Review-Fingerprint und die erneute Transaktionsprüfung ein. Konfigurationsänderungen sperren dieselbe Shopzeile wie der endgültige Abschluss. Änderungen an Methoden oder Bedingungen erzwingen erneute Prüfung. Checkout-Sitzungen bleiben durch den bestehenden Shop-/Mandantenkontext getrennt. Fremde Methoden-IDs und manipulierte Bank-/Zahlungsbedingungen werden nicht übernommen. Verlorene Antworten werden mit dem vorhandenen rein lesenden Statusabruf wiederhergestellt; kein erneuter Bestell- oder Mailversand.

## Snapshots und ERP

Neue öffentliche Bestellungen haben **Snapshotversion 4** mit `payment.version = 1`: Shop-/Mandantenkontext, technische Art, gespeicherte Bezeichnung/Hinweise/Überweisungsdaten/Bedingungen, ERP-Referenz und damaliger ERP-Text, Freigabestand, Konfigurationshash, Versandoption, `identity: null`, `payment_status: unconfirmed`. Artikel- und Frachtsnapshots sowie Steuerregel-/Rundungsvertrag bleiben unverändert. Historische Bestellungen der Versionen **1, 2 und 3** bleiben lesbar und übernehmbar.

Die normale ERP-Übernahme verwendet gespeicherte Bedingungen und den damaligen ERP-Text. Eine Umbenennung oder Änderung aktueller Shopkonditionen verändert diese nicht. Die referenzierte ERP-Zahlungsart muss weiterhin dem zulässigen Vertriebsmandanten gehören und darf nicht gelöscht sein; andernfalls kontrollierte Ablehnung und manuelle Klärung statt stillschweigender Umzuordnung. Keine Aufschläge und keine Änderungen an Artikel-, Versand-, Steuer- oder Gesamtsummen. Die bestehenden Summen-/Steuergruppenprüfungen und vollständigen Rollbacks bleiben maßgeblich.

**Manueller Rechnungskauf:** Ein berechtigter ERP-Bearbeiter wählt den zulässigen bestehenden Kontakt und bestätigt ausdrücklich die tatsächliche Identitätsprüfung bei der Übernahme. Zusätzlich müssen aktive, exakt shop-/kontaktbezogene Kreditfreigabe und genau eine passende aktive Rechnungsart vorhanden sein. Gelöschte Kontakte, fremde Mandanten/Shops, fehlende oder entzogene Freigaben werden abgewiesen. Rechte, Kontakt, Shop und Freigabe werden innerhalb der Übernahmetransaktion geprüft/gesperrt. Maßgebliche Zahlungsbedingungen, Operator-ID, Kontakt-ID, Freigabe-ID/-stand und Prüfzeitpunkt werden im ERP-Entwurf dokumentiert. Die ursprüngliche Shopbestellung bleibt unverändert. Dies ist eine dokumentierte **manuelle** Prüfung, keine technische Verifizierung des Kunden und keine Bonitätszusage. Der bestehende Bearbeitungs-/Ausgabeprozess des ERP-Entwurfs bleibt erforderlich.

Zahlungsdaten erscheinen konsistent in Formular/Prüfung, unmittelbarer Erfolgsseite und gespeicherten Details, Kunden- und interner E-Mail, ERP-Shopbestellungsansicht sowie übertragenem Auftrag. Der vorhandene E-Mail-Platzhalter `#PAYMENT_METHOD#` verwendet die gespeicherte Bezeichnung. Technische Zahlungs-IDs und Browser-Bankfelder gelangen nicht in die Kundendetailtabelle. Lange Hinweise werden auch auf schmalen Erfolgsseiten umgebrochen.

## Go-live

C5A prüft jetzt Schema, gültige aktive Methoden, Liefer-/Abholverfügbarkeit und fehlende öffentliche Identität. Unvollständige Vorkasseinformationen oder nicht unterstützte Arten werden mit betroffenen Einträgen blockiert. Eine reine Rechnungs-/Verifiziert-Konfiguration macht den Gastcheckout nicht bereit. Legacy-Zahlungsbetrieb wird als manuell zu prüfende Warnung ausgewiesen; es wird kein Shop automatisch aktiviert oder deaktiviert. Die technische Prüfung bestätigt weder Eigentum am Bankkonto noch tatsächliche Identität/Bonität oder eine rechtliche Betriebsfreigabe.

## Ausgeführte Tests

Ausschließlich isolierte temporäre MariaDB-/HTTP-Instanzen, synthetische Mandanten/Kontakte/Bestellungen, simulierte E-Mails und temporäre Chromiumprofile. Keine bestehenden/produktiven Datenbanken. Ausgangsstand enthält die bereits abgeschlossene Updater-Arbeit `16510539`; C5C verändert keinen M1–M2F-Code.

| Befehl / Teilprüfung | Tatsächliches Ergebnis |
| --- | --- |
| `python3 -B tests/security/shop-checkout-db.py` | Vollständig bestanden: 17 Checkout-DB-, 80 Warenkorb-, 130 Bestell-/ERP-, 296 Bestell-HTTP-/Browser-, 75 öffentliche Checkout-, 154 Checkout-Chromium-, 114 kombinierte Legacy-/Versand-HTTP-, 47 Versand-Chromium-, 41 Steuer-HTTP-, 88 Steuer-Chromium-, 30 neue Zahlungs-HTTP- und zunächst 98 Zahlungs-Chromiumfälle; 45 C4B-, 45 C5B- sowie zunächst 63 neue Zahlungs-DB-Fälle. |
| Abschließende gezielte Wiederholungen mit denselben Checkout-/PHP-Fixtures | Neue Prüfungen erweitert: zuletzt 67 Zahlungs-DB-Fälle, 30 Zahlungs-HTTP- und 103 Zahlungs-Chromiumfälle bestanden; zusätzlich längere Zahlungshinweise, beschädigte Snapshotstruktur, Go-live-Integration und individuelles/default Rechnungsziel. Basis-DB-Fälle 17/80/130 und C4B/C5B 45/45 erneut bestanden. |
| `python3 -B tests/security/shop-shipping-db.py` | Endgültige Frischinstallation und M1-Upgrade einschließlich 003 schemagleich; wiederholtes Apply ohne erneute Ausführung. 70 Versand-DB-, 144 Go-live-DB-, 101 Go-live-HTTP-/Chromium-, 147 Versand-HTTP-/Chromium- und 98 neue Zahlungsadmin-HTTP-/Chromiumfälle bestanden. |
| `python3 -B tests/install/migrations.py` | 124 bestehende M1-Fälle bestanden: historische Baseline, Prüfsummen, Reihenfolge, Wiederholbarkeit, Teilfehler, Parallelität und HTTP-Schutz. |
| `python3 -B tests/install/import-db.py` | Vollständige Installation, historische Upgradegleichheit über die 124 Basistabellen, Fehlerbehandlung und 66 UOM-Fälle bestanden. Die simulierte UOM-Ausnahme gehört zum bestandenen Rollbacktest. Die abschließende 003-Schemaverifikation erfolgt im Versand-Runner oben. |
| `php tests/security/shop-email-content.php`, `shop-email-recipients.php` | Zuletzt 94 / 57 Fälle bestanden: gespeicherte Zahlungswahl/Bankdaten, DE/EN, Escaping, beide Empfänger, ignorierte Browserwerte, unbestätigter Zahlungsstatus, bestehende SMTP-Negativfälle ohne echte Zustellung. |
| `php tests/security/permissions.php`, `tenant-access.php` | 450 / 269 Fälle bestanden. |
| `php tests/security/shop-shipping.php`, `shop-shipping-tax.php` | 404 / 118 unveränderte Versand-/Steuerreferenzfälle bestanden. |
| `php tests/security/shop-inquiries.php`, `contact-inquiries.php`, `shop-inquiry-calculation.php`, `inquiry-dynamic-form.php` | 58 / 47 / 16 / 31 Fälle bestanden. |
| `python3 -B tests/security/shop-inquiry-quote.py` | Anfrage-/Archiv-/Rollback-/Retryfälle, 57 Katalog-, 95 Varianten- und 770 Anfrage-/Transaktions-/Datenschutz-/PDF-/Replayfälle sowie reale Formular-/Katalog-/Varianten-HTTP- und Desktop-/Mobilbrowserfälle bestanden. Ein erster temporärer MariaDB-Initialisierungslauf brach bei einer Aria-Temporärdatei ab; ein frischer vollständiger Wiederholungslauf besteht. |
| `php tests/documents/calculation.php`, `pdf-totals.php` | 736 / 244 Berechnungs-/PDF-Fälle bestanden. |
| `python3 -B tests/documents/calculation-db.py` | **Vorhandener Fehler:** Testfixture besitzt keine Tabelle `documentrevision`; Belegfinalisierung scheitert. Bereits vor C5C/C5B reproduziert, relevante Fixture-/Revisionsdateien im Ausgangsstand unverändert. Nicht als bestanden gewertet und nicht im Zahlungsartenauftrag verändert. Die gezielten Shop-/ERP-Übernahmen bestehen. |
| `php tests/translations/runtime.php`, `cleanup.php` | 157 / 86 Laufzeit-/Cleanupfälle bestanden. |
| `php tests/items/shop-assignment.php` | 26 Zuordnungsfälle bestanden. |
| `php tests/site/robots-sitemap.php`, `seo-metadata.php`, `slugs.php`, `search.php`, `cms-structure.php`, `public-errors.php` | 37 / 63 / 71 / 168 / 200 / 10 Fälle bestanden. |
| `python3 -B tests/site/frontend-assets-http.py` | 79 Chromiumfälle für bestehende jQuery-/Frontend-Komponenten bestanden. |
| PHP-/PHTML-Syntax, Python-AST und `git diff --check` | Bestanden. Neue produktive JavaScript-Abläufe durch tatsächliches Chromium geprüft. |

Neue Sicherheitsfälle umfassen: keine/eine/mehrere Zahlungsarten; Vorkasse und Abholung; aktive/inaktive/unzulässige Methoden; bekannte E-Mail trotz fehlender Käuferauthentifizierung; manipulierte Kontakt-/Kunden-/Methoden-IDs, Bankdaten und Bedingungen; fremde Shops/Mandanten; explizite Parent-Child-Rechte; gesonderte Kontaktrechte; gelöschte und nicht freigegebene Kontakte; Entzug der Kreditfreigabe; manuelle Rechnungsübernahme; Review-Änderungen; Replay/Doppelabschluss; Netzwerkantwortverlust ohne zweiten Schreibvorgang; unveränderte historische Snapshots/ERP-Summen; unbestätigter Zahlungsstatus. Die IBAN-Prüfung nutzt ausdrücklich das IBAN-Land, unabhängig vom Land der DE/EN-Oberfläche.

## SQL und manuelle Nacharbeit

Neue autorisierte, unveröffentlichte Einzelmigration: `install/config/migrations/1.1.8-1.1.9/003-shop-payment.sql`, abhängig von `002-shop-shipping-tax.sql`. Registry und `structure.sql` sind synchron. 001/002, historische Update-Dateien und die eingefrorene 1.1.8-Baseline bleiben unverändert. Keine Anwendungsversion geändert.

Vor einer gesondert autorisierten Installation den tatsächlichen Stand von `shop.paymentconfigured`, beiden neuen Tabellen und zentraler Migrationshistorie prüfen. Regulär ausstehende 003 über den vorhandenen kontrollierten M1-Weg ausführen. Bei bereits vorhandenen Elementen ohne passende erfolgreiche Historie oder fehlgeschlagenem/teilweisem Lauf zuerst den konkreten Zustand klären; das nicht idempotente `ALTER TABLE`/`CREATE TABLE` nicht ungeprüft erneut ausführen. Kein automatischer HTTP-SQL-Lauf und keine alternative offizielle Migration.

Danach je Shop ERP-Zuordnung, tatsächlichen Zahlungsempfänger, IBAN, Verwendungszweck und Hinweise fachlich prüfen; erforderliche Methoden aktivieren und den konfigurierten Zahlungsbetrieb ausdrücklich einschalten. Formal gültige IBAN bedeutet keinen Eigentums-/Empfängernachweis. Lieferung und Abholung getrennt abnehmen. Für manuellen Rechnungskauf zulässigen Kontakt, tatsächliche Identität, Verantwortlichkeit, aktive Kundenfreigabe und Fälligkeit prüfen; je Versandoption genau eine aktive Rechnungsart konfigurieren. Die manuelle Prüfung bleibt organisatorische Aufgabe des berechtigten ERP-Bearbeiters.

Offen für einen gesonderten Folgeauftrag: vertrauenswürdige öffentliche Kundenidentität und ihre serverseitige Anbindung. Keine PSP-, Kreditkarten-, Bankkontoabfrage-, SEPA-, Bonitäts- oder Zahlungsledgerfunktion; keine Zahlungsaufschläge, keine ALBIS-Änderung.

## Betroffene Dateien

- Administration: neuer `ShoppaymentController`, `Shoppayment`-DEEC-Form, `admin/views/scripts/shoppayment/`, Shop-Tab, `js/shoppayment.js`, Go-live-Service und DE/EN-Texte.
- Regeln/Daten: neue `Shops_Service_PaymentConfiguration`, vorhandene `OrderSnapshot`, `OrderWorkflow` und Checkout-/Order-Controller sowie Checkout-Form.
- Kommunikation: Checkout-/ERP-/Erfolgsseitenpartiale, neues `checkout/_payment.phtml`, `js/shops.js`, gezielter Textumbruch in `css/shop.css`, vorhandener Email-Helper und Shopübersetzungen.
- Schema: 003, Registry, `structure.sql`.
- Regressionen: neues `shop-payment-db.php`, Zahlungsadmin-HTTP-Runner, öffentlicher Payment-Browserrunner/-HTTP-Runner; bestehende Checkout-/Versand-/Mail-Fixtures und Runner erweitert. C5A-/C5B-Berichte verweisen auf den aktuellen Vertrag.

Kein Push, Release, Tag, Deployment, produktiver SQL-Lauf oder Versionswechsel. Keine weitere Funktion nach C5C begonnen.
