# C5A – Shop-Go-live-Prüfung und Stabilisierung

Prüfdatum: 2026-11-22. Anwendungsversion unverändert **1.1.8**.

**C5C-Fortschreibung:** Die aktuelle Prüfung umfasst zusätzlich konfigurierte Zahlungsarten, Liefer-/Abholverfügbarkeit und den fehlenden öffentlichen Identitätsnachweis für Rechnungskauf. Legacy-Zahlungsbetrieb bleibt gekennzeichnet. Details, SQL und aktuelle Regressionen: [C5C-Prüfbericht](shop-payment.md).

**Fortschreibung durch C5B (2026-11-22):** Der folgende Bericht dokumentiert den damaligen C5A-Stand. Für neue Abschlüsse entfällt die Legacy-Ausnahme: Unbekannte Fracht oder Steuer führt zur unverbindlichen Anfrage, ohne Anfragefunktion zum Kontakthinweis. Katalog und Warenkorb bleiben verfügbar; historische Bestellungen bleiben unverändert. Die aktuelle Go-live-Prüfung berücksichtigt das ausdrücklich bestätigte DE-Steuerprofil, gemischte Versandsteuer und weiterhin ungeklärte Auslandslieferungen. Aktueller Vertrag, Quellen, Migration und Regressionen: [C5B-Prüfbericht](shipping-tax.md).

## Ergebnis und Geltungsbereich

Die unten genannten technischen Prüfungen sind mit synthetischen Daten und isolierten Datenbanken bestanden. Sie erteilen **keine produktive Freigabe für Renocold oder einen anderen realen Shop**. Produktive Shopdaten, Tarife, Bestellungen, Benutzer, SMTP- und Zahlungsdienste wurden nicht verwendet oder verändert. Es gab kein Deployment.

Unter **Administration → Websites → Website bearbeiten → Go-live-Prüfung** wird der gespeicherte Zustand des ausgewählten Shops lesend geprüft. Nach Auto-Save die Seite neu laden. Die kompakte Zusammenfassung zeigt „Bereit“, „Warnung / manuell prüfen“ oder „Blockiert“; aufklappbare Prüfhinweise nennen Einstellungen, betroffene Artikel-/Kategorie-IDs und fehlende Schemaelemente. Ein separater technischer Status berücksichtigt die ausdrücklich manuellen Abnahmen nicht. Diese bleiben in der Gesamtbewertung Warnungen. Es gibt keine automatische Aktivierung, Reparatur, Migration oder gespeicherte Produktionsfreigabe.

## Tatsächlich gefundene und behobene Fehler

1. **Fehlendes Versand-Schema:** Der C4B-Loader konnte bei gesetzter Versandwährung fehlende Versandtabellen ungeprüft abfragen; bei fehlender `shop.shippingcurrency` entstand außerdem ein Zugriff auf einen nicht vorhandenen Array-Schlüssel. Der neue Metadatencheck erkennt Tabellen und benötigte Spalten, bevor konfigurierte Versanddaten gelesen werden. Konfigurierte Checkouts liefern bei fehlendem Schema `quote_required` mit unbekanntem Betrag, ohne Legacy-Freigabe. Die Go-live-Prüfung blockiert verbindlichen Checkout. Fehlende Versandwährung erhält den ausdrücklich gekennzeichneten Legacy-Ablauf; die Prüfung meldet ihn als Blocker für einen vollständig konfigurierten Bestellshop.
2. **Gelöschte Shops in der Hostauflösung:** Aktiv markierte, gelöschte Shopzeilen konnten öffentlich aufgelöst werden oder eine gültige Zuordnung mehrdeutig machen. Die bestehende Resolverabfrage schließt gelöschte Shops jetzt aus. Regressionen prüfen sowohl alleinstehende gelöschte Shops als auch den Konflikt mit einem aktiven Shop.
3. **Übersetzungs-Cleanup-Fixture:** Der Warenkorb wurde ohne `siteContext` gerendert und verursachte einen Fatal Error. Nur die Fixture erhielt einen synthetischen Kontext; ihre Erwartung wurde auf den inzwischen verwendeten Warenkorb-Preishinweis aktualisiert. Kein produktiver Kontext-/Warenkorbcode wurde hierfür verändert.
4. **Veraltete CMS-Testassertion:** Die Prüfung erwartete `.text(title)`, obwohl das vorhandene JavaScript bereits `.text(item.title)` verwendet. Die Assertion prüft nun den tatsächlich verwendeten sicheren Textaufbau für Titel **und** Artikelnummer. Der Produktionscode blieb hierfür unverändert.
5. **Neue Go-live-Ansicht bei 320 Pixeln:** Der Browsertest fand überlange Prüftexte. Die neue Ansicht bricht Texte und technische Details um; Desktop-/Mobilregressionen bestehen.

## Technisch bestanden

Alle folgenden Befehle wurden tatsächlich ausgeführt. Datenbank- und HTTP-Runner starten ausschließlich temporäre MariaDB-/HTTP-Instanzen; Browser verwenden temporäre Profile und Mail-Fixtures.

| Befehl | Ergebnis |
| --- | --- |
| `python3 -B tests/security/shop-checkout-db.py` | Bestanden: 17 Checkout-Transaktionsfälle, 80 Warenkorbfälle, 130 persistente Bestell-/ERP-Fälle, 296 Bestell-HTTP-/Browserfälle, 63 öffentliche Checkoutfälle, 154 Checkout-Chromiumfälle, 102 kombinierte Legacy-/Versand-HTTP-Fälle, 47 Versand-Chromiumfälle und 45 C4B-Snapshot-/Steuer-/ERP-/Transaktionsfälle. |
| `python3 -B tests/security/shop-shipping-db.py` | Bestanden: bestehender Neuinstallations-/Upgrade-Schemavergleich und wiederholter Apply, 70 Versand-Persistenz-/Rechtefälle, 147 Versand-HTTP-/Browserfälle sowie die neuen Go-live-Prüfungen unten. Keine Änderung am Updater oder seinen Migrationen. |
| Darin: `tests/shops/shop-go-live-db.php` | 130 Prüfungen: vollständige Konfiguration, zwei Artikel/Versandgruppen, deaktivierter Checkout, reiner Anfragebetrieb, unbekannte Legacy-Fracht, fehlende Klassen-/Tarifzuordnung, manuelle Fracht, fehlende Verpackungsdaten, ungültige Preise/Währungen/Steuern/Kategorien/Länder, beschädigtes Tarif-JSON, fehlende Tabellen und einzelne Spalten, Bildpfade/gesperrte Dateitypen/Symlinks, Fremdmandanten, geerbte Module, historische Bestellungen, unveränderte Geschäftsdaten und DE/EN-/Escaping-Ausgabe. |
| Darin: `tests/shops/shop-go-live-http.py` | 101 Prüfungen über die tatsächliche Shopbearbeitung: Berechtigungen, keine SMTP-Geheimnisse oder Schreibfelder in der Prüfung, gleichzeitig fehlende Versandtabellen ohne Absturz, vorhandene Tabinteraktion, aufklappbare Hinweise, DE/EN und 1280/390/320 Pixel ohne Überlauf. |
| `php tests/security/shop-shipping.php` | 404 Rechenkernfälle bestanden. |
| `php tests/site/seo-metadata.php`, `robots-sitemap.php`, `slugs.php`, `cms-structure.php`, `search.php`, `legacy-redirects.php`, `technical-baseline.php`, `public-errors.php` im selben Verzeichnis | 63 / 37 / 71 / 200 / 168 / 61 / 132 / 10 Fälle bestanden. |
| `python3 -B tests/site/frontend-assets-http.py` | 79 Chromiumfälle zu Abhängigkeiten, Navigation, Komponenten, AJAX und responsiver Darstellung bestanden. |
| `python3 -B tests/site/cart-http.py` | 132 Chromiumfälle zu Desktop/Mobil, Fokus, Konkurrenz und Netzfehlern bestanden. |
| `python3 -B tests/site/image-layout-http.py` | 132 Chromiumfälle zu Produktbildern und CMS-Karten bestanden. |
| `python3 -B tests/site/accessibility-http.py` | 98 Chromiumfälle zu Tastatur, Fokus, ARIA, Formularen, Warenkorb und responsiver Darstellung bestanden. Kein Ersatz für manuelle Accessibility-Abnahme. |
| `python3 -B tests/site/crawler-http.py`, `https-canonical-http.py` im selben Verzeichnis | 39 HTTP-Crawler-/SEO-Fälle und 35 isolierte HTTP-/HTTPS-/Host-/Headerfälle bestanden. |
| `php tests/security/permissions.php`, `tenant-access.php`, `shop-inquiries.php`, `contact-inquiries.php`, `shop-email-content.php`, `shop-email-recipients.php`, `shop-inquiry-calculation.php`, `inquiry-dynamic-form.php` im selben Verzeichnis | 450 / 269 / 58 / 47 / 84 / 52 / 16 / 31 Fälle bestanden. Mailprüfungen verwenden keinen echten SMTP-Versand. |
| `php tests/items/shop-assignment.php` | 26 Zuordnungsfälle bestanden. |
| `python3 -B tests/security/shop-inquiry-quote.py` | 770 Anfrage-/Transaktions-/Datenschutz-/PDF-/Replayfälle und 95 Variantenfälle sowie tatsächliche Formular-/Katalog-/Varianten-HTTP-Prüfungen und Chromium für zwei Produktfamilien bei 390/1280 Pixeln bestanden. |
| `php tests/translations/runtime.php`, `php tests/translations/cleanup.php` | 157 Laufzeitfälle und 86 Cleanupfälle bestanden. |

C1–C4B bleiben erhalten: serverseitige Preise und Fracht; bekannte Fracht in Summen; Anfrage statt verbindlicher Bestellung bei `quote_required`; kein Abschluss bei `unavailable`; Selbstabholung nur bei Freigabe; Review-/Idempotenz-/CSRF-/Sessionprüfungen; unveränderliche Snapshots einschließlich Version 1; ERP-Übernahme anhand gespeicherter Beträge mit unveränderten Rechten. Einzelheiten der bestehenden Steuergrenzen: [C4B-Prüfbericht](../security/shop-checkout-shipping.md).

PHP-Syntax aller zwölf geänderten/neuen PHP-/PHTML-Dateien, Python-Syntax der drei geänderten/neuen Pythondateien und `git diff --check` sind bestanden. Im abschließenden Lauf blieb kein Fehler oder ausgelassener oben aufgeführter Test. Die anfängliche Socket-Sandboxbeschränkung wurde durch die autorisierte Ausführung der weiterhin isolierten Runner aufgelöst.

Die neuen Versandproben verwenden Menge 1 je bestellbarem Artikel und einen gemeinsamen Warenkorb in allen gespeicherten Lieferländern. Das prüft Zuordnungen und Berechenbarkeit, bestätigt aber weder reale Tarife noch jede zulässige Menge und jede mögliche Artikelkombination. Nicht bestellbare, zugeordnete Katalogartikel können wie bisher sichtbar sein; tatsächliche Verfügbarkeit wird nicht aus Lagerbeständen zertifiziert.

## Blockiert

Nachgewiesene Blockierfälle der Prüfung sind unter anderem: inaktiver/falsch zugeordneter Shop, ungültige/mehrdeutige URL, fehlende Startseite, ungültige Grundeinstellungen, widersprüchliche Modulmandanten, fehlender Katalog für Checkout, ungültige Preise oder Kategoriezuordnungen, fehlende Benachrichtigungskonfiguration/Vorlagen und ungültige aktivierte Anfrageformulare.

Für verbindlichen Checkout blockieren zusätzlich fehlendes Versand-Schema, unbekannte Legacy-Fracht, fehlende/mehrdeutige Versandkonfiguration, fehlende Artikel-/Tarifzuordnung, nicht berechenbare Fracht, unbekannte Artikelsteuer und ein nicht eindeutig gepflegtes Mandantenland. Ein deaktivierter Checkout ist bei Unternehmens- und Anfragewebsites eine bewusste Betriebsart: Zahlungsarten, Versandtarife und Fracht werden dann nicht verlangt, Recht, Abwicklung und Kundenablauf werden für Website-/Anfragebetrieb erklärt. Eine fehlende Versandmigration bei reinem Website-/Anfragebetrieb bleibt eine Warnung; die Prüfung schaltet nichts um.

**Ein tatsächlicher produktiver Blockerbestand für Renocold wurde nicht ermittelt**, da keine produktive Datenbank oder reale Shopkonfiguration untersucht wurde. Die synthetischen Blockierfälle sind keine Aussage darüber, welche Einstellungen dort fehlen. Die tatsächliche Prüfung und fachliche Freigabe bleiben offen.

## Manuell erforderlich – wiederverwendbare Abnahme je Shop

Shop/Mandant: __________ · URL: __________ · Datum: __________ · Verantwortlich: __________

| Abnahme | Nachweis / Entscheidung |
| --- | --- |
| Gespeicherten Go-live-Bericht neu laden und alle technischen Blocker einzeln beheben | __________ |
| Tatsächliches Schema und ausgeführte/teilweise ausgeführte C4A.2-Änderungen ausschließlich lesend feststellen | __________ |
| SaaS-Freigaben, Administrator-/ERP-Rechte und Parent-Child-Vereinbarungen bestätigen | __________ |
| DNS, Host-/Port-/Basispfad, TLS, Redirects, Indexierung und öffentliche Erreichbarkeit kontrollieren | __________ |
| Startseite, CMS, Menüs, Kategorien/Unterkategorien, leere Kategorien, Suche/Filter, Produkte, Bilder, Varianten und Lieferzeiten prüfen | __________ |
| Produktpreise, tatsächliche Verfügbarkeit, Versandklassen, reale Tarife, Lieferländer, Paket-/Palettengrenzen und Selbstabholung fachlich freigeben | __________ |
| Vollständigen Desktop-/Smartphone-Kundenablauf, einschließlich Bestätigung, Frachtanfrage, Kontakt und kontrollierter Fehlerfälle abnehmen | __________ |
| Shop-SMTP, E-Mailvorlagen, Kunden-/interne Zustellung und verantwortliche Bearbeiter mit ausdrücklich freigegebenen Testempfängern prüfen | __________ |
| Zahlungs-/Abwicklungsverfahren passend zum vorhandenen Checkout festlegen; keine Zahlungsintegration voraussetzen | __________ |
| Anbieter-/Kontaktangaben, Datenschutz, rechtliche Informationsseiten, Bestell-/Versand-/Zahlungshinweise und ihre Verlinkung fachlich/rechtlich abnehmen | __________ |
| Canonicals, historische URLs, Weiterleitungen und Sitemap mit realen Shopinhalten prüfen | __________ |
| Manuelle Accessibility-/Geräteabnahme sowie bestehende Betriebs-/Backup-/Rollback-Nachweise bestätigen | __________ |
| Verbindlichen Bestellbetrieb oder alternative Anfrage-/Bestellabwicklung ausdrücklich freigeben und Zuständigkeit dokumentieren | __________ |

Bekannte Steuergrenzen bleiben bestehen: bekannte Steuern und übereinstimmendes Rechnungs-/Liefer-/Mandantenland; positive Versandkosten benötigen einen einheitlichen Artikelsteuersatz. Ausland sowie positive Fracht bei gemischten Steuersätzen führen zur Anfrage. Nullversand und freigegebene Selbstabholung werden nach den bestehenden C4B-Regeln behandelt. Eine Erweiterung dieser Fälle ist ein gesonderter Auftrag.

Ein vorhandener Administratorzugang beweist keine gebuchten SaaS-Funktionen. Ein automatischer Abonnementsnachweis ist in dieser Prüfung nicht verfügbar. Rechtliche Inhalte werden unabhängig von ihrer Existenz immer zur manuellen Abnahme gestellt.

## Dateien und Datenbanknacharbeit

- Shop-Administration: `application/modules/admin/controllers/ShopController.php`, `services/ShopReadiness.php`, `views/scripts/shop/edit.phtml`, `views/scripts/shop/_readiness.phtml`.
- Öffentlicher Schutz: `application/modules/shops/services/ShippingConfiguration.php`, `library/DEEC/Site/Resolver.php`.
- Darstellung: `css/ui.css`, `languages/de_DE/admin/admin.php`, `languages/en_US/admin/admin.php`.
- Regressionen: die zwei neuen `tests/shops/shop-go-live-*`-Runner, bestehender Versand-DB-/HTTP-Runner samt HTTP-Fixture, `tests/translations/cleanup.php` und `tests/site/cms-structure.php`.

Keine SQL-Datei, kein Migrationssystem M1–M2F und keine Versionsreferenz wurden geändert. C5A benötigt keine eigene Migration. Falls C4A.2 noch fehlt oder teilweise angewendet wurde, ist vor einer gesondert autorisierten Datenbankänderung der tatsächliche Zustand zu prüfen und ausschließlich das Fehlende im bestehenden offiziellen Upgradeweg zu behandeln. Keinesfalls eine komplette nicht idempotente historische Migration ungeprüft wiederholen. Diese Arbeit führt keine Datenbanknacharbeit automatisch aus.

Kein Push, kein Deployment, keine produktiven Datenänderungen.


## Bearbeitbare redaktionelle Befunde – 2026-11-22

Gemeinsamer lokaler Ausgangsstand `14a9d8c5`, einschließlich vorhandener
Zahlungsentwicklung, und Integrationsnachweis `e34fd8df`. Die vorhandene
ShopController-Einbindung genügt; kein neuer Prüfendpunkt und kein Crawler.

Artikel-/Kategorieprüfungen für Preis, Kategoriezuordnung, leere Blattkategorien,
Hauptbild, Versandprobe und Steuer liefern Datensatzart, ID, vorhandene Bezeichnung
und konkreten Grund. Links verwenden vorhandene interne Editrouten. Artikel
benötigen das tatsächliche Artikel-Editrecht; Adminziele verwenden die bestehende
Administratorberechtigung. Der Linkscope entspricht dem Client.id-Scope der
bestehenden Editcontroller; Modulsharing wird nicht durch einen neuen URL-Parameter
erweitert. Fremde Mandanten/Shopzuordnungen bleiben ausgeschlossen.

Drei getrennte redaktionelle Hinweise betreffen fehlende öffentliche Artikeltitel,
fehlenden sichtbaren Beschreibungstext und aktive CMS-Seiten ohne verwendbaren
Inhalt. Nur Artikel mit shopenabled=1 werden als öffentliche Produkte berücksichtigt, wenn ihre
aktive Shopkategorie öffentlich erreichbar ist. Die Katalogzahl zählt freigegebene,
nicht gelöschte Produkte; Verfügbarkeit zeigt freigegeben / zugeordnet. Zugeordnete,
gesperrte Bestandsvarianten sind zulässig und erzeugen keine öffentlichen
Preis-/Inhalts-/Bild-/Versandfehler. Die beiden Artikelzahlen müssen nicht übereinstimmen. Beschreibung/Fallback entsprechen
der Produkt-/Kategoriedarstellung; leere Tags, Entities, Unicode-Leerzeichen und
versteckte Script-/Style-Inhalte zählen nicht als Text. Vorhandene
removeEmptyHeadings-/Search::cleanText-Normalisierung wird wiederverwendet.

CMS berücksichtigt Legacy-Inhalt, aktive typisierte Rootblöcke, aktive Karten unter
aktiven Eltern, gültige öffentliche Bilder und verfügbare Kontakt-/Kategorieblöcke.
Die bestehenden Blockrenderer bleiben maßgeblich. Ihr optionaler dritter Parameter
nimmt bereits gesammelt geladene Kinder auf; bisherige öffentliche Aufrufe ändern
sich nicht. Fremde, gelöschte, inaktive, verwaiste oder unbrauchbare Blöcke belegen
keinen verwendbaren Inhalt. Ein Inhaltshinweis ist keine rechtliche Abnahme.

Jede datensatzbezogene Befundart zeigt höchstens 20 deterministische Details,
zusätzlich Gesamtzahl und Anzahl ausgeblendeter Befunde. Die Bewertung basiert auf
allen geprüften Zeilen; es gibt keine abgeschnittene Stichprobenprüfung. Redaktion
steht in einem eigenen aufklappbaren Abschnitt und beeinflusst keine technische
Checkoutfreigabe. Kein Inhalt, Status oder Freigabefeld wird gespeichert.

Der große synthetische Katalog belegte ein bestehendes N+1 in
ShippingConfiguration::load: 30 Abfragen wurden bei 1.000 zusätzlichen Zuordnungen
zu 1.030. Eine einzige Sammelabfrage ersetzt diese Artikelabfragen unter denselben
Mandanten-, Shop- und Löschfiltern. Einzelversandproben erhalten nach vollständiger
Konfigurationsvalidierung nur ihre tatsächlich gewählte Artikelzeile/Zuordnung;
der gemeinsame Warenkorb verwendet weiterhin die vollständige Konfiguration.
Nachher: konstant 29 Abfragen für 1.004 Shopartikel (1.002 bestellbar) und 100
zusätzliche vollständig aus verschachtelten Blöcken aufgebaute Seiten, 0,116 s,
12 MiB zusätzlicher Peak im lokalen Testprozess. Vor der begrenzten Einzelprobe
benötigte derselbe große Katalog trotz Querykorrektur noch rund 3,06 s. Das sind
lokale Messungen, keine Hosting- oder Größen-Garantie. Keine Geschäftsregel geändert.

Tatsächlich bestanden:

- `python3 -B tests/security/shop-shipping-db.py`: Frisch-/Upgradegleichheit,
  Replay, 70 Versand-Persistenz-/Rechte-, 221 Go-live-DB-, 139 Go-live-HTTP-/Chromium-,
  147 Versand-HTTP-/Chromium- und 98 vorhandene Zahlungs-HTTP-/Chromiumprüfungen.
- Die erweiterten Go-live-Fälle prüfen leeres HTML, tatsächliche Fallbacks,
  Katalogartikel ohne Warenkorbfunktion, Block-/Bild-/Kind-/Legacyseiten,
  Berechtigungsentzug, richtige Artikel-/Kategorie-/Seitenlinks, Gesamtzahlen,
  ausgeblendete Details, feste Queryzahl und ausschließlich lesendes SQL.
- Browser DE/EN bei 1280/390/320 Pixeln: vorhandener Go-live-Tab, beide Disclosure-
  Abschnitte, lange escaped Sonderzeichentitel, erlaubter Datensatzlink,
  Tastaturfokus, sichtbare Summen und kein horizontaler Überlauf.
- `python3 -B tests/admin/update-shop-integration.py` nach Queryänderung erneut:
  101 gemeinsame Update-/Wartungsprüfungen plus 134/45/45 Checkout-/Versand-/Steuer-
  und ERP-Regressionsfälle bestanden.
- `php tests/security/shop-shipping.php` / `shop-shipping-tax.php`: 404 / 118.
  `php tests/site/cms-structure.php` / `search.php`: 200 / 168.
  `php tests/security/permissions.php`: 450. Übersetzungsruntime/Cleanup: 157 / 86.
  PHP-/PHTML-Lint, Python-AST und Diff-Whitespace bestanden.

Die Fixture musste ihren bestehenden Router-/Locale-Kontext bereitstellen und die
vorhandene eindeutige Berechtigungszeile ändern; keine Sicherheitsassertion wurde
entfernt. Die Großkatalogregression schlug vor der Querykorrektur reproduzierbar
mit 30→1030 fehl und besteht mit 29→29. Ein Browser-Fixturescript enthielt zunächst
einen schließenden Script-Tag im Teststring; der String ist jetzt korrekt aufgeteilt.
Nur die abschließenden vollständigen Läufe werden als bestanden gewertet.

Geändert: ShopReadiness.php, shop/_readiness.phtml, ShippingConfiguration.php,
RenderPageBlocks.php, DE/EN-Adminübersetzungen und die beiden vorhandenen
Go-live-Testprogramme samt diesem Bericht. Kein SQL-/Baseline-/Versionswechsel,
kein neuer Updateweg und kein SQL-Nacharbeitsbedarf. Reale Inhalte, Tarife,
rechtliche und betriebliche Abnahme sowie reale Geräte-/Hostingabnahme bleiben
manuell. Keine Produktivfreigabe, Provideraufrufe, produktiven Datenänderungen,
kein Push und kein Deployment.

## Produkte ohne Preis – 2026-12-19

Das Artikelformular speichert einen eingegebenen Preis 0 als „kein Preis“ (`DEEC_Filter`
ohne `preserveZero`). Ein gespeicherter Preis 0 entsteht nur durch Importe oder direkte
Daten und bedeutet fachlich ebenfalls „Preis noch nicht bekannt“; einen Zustand für
bewusst kostenlose Shopartikel gibt es im Datenmodell nicht. Deshalb gilt einheitlich:

- Bestellbar ist nur ein positiver Preis oder Sonderpreis in EUR
  (`Shops_Model_ShoppingCart::itemPrice`). Warenkorb, gespeicherte Session-Warenkörbe
  (Entfernen mit sichtbarem Hinweis) und Checkout verwenden dieselbe Regel.
- Ohne Preis und Sonderpreis (`onRequest`) zeigen Produktseite, Kategorieliste und
  Anfragevorschläge „Auf Anfrage“ ohne Warenkorbschaltfläche; Anfragen bleiben möglich.
- Go-live: Ohne Checkout ist ein fehlender Preis kein Befund. Mit Checkout listet
  „Produkte ohne Preis“ die Artikel als Warnung, wenn Produktanfragen eingeschaltet
  sind, sonst als Sperre (sichtbares Produkt ohne nächste Aktion). Negative, zu hohe
  oder nicht in EUR angegebene Preise bleiben eine Preissperre.

Offene fachliche Entscheidung: Sollen kostenlose Artikel (z. B. Muster oder Beigaben)
online bestellbar sein, braucht es eine ausdrückliche Kennzeichnung am Artikel; Preis 0
allein reicht dafür nicht. Historische Bestellungen, Angebote und Rechnungen behalten
ihre gespeicherten Beträge; nichts wird neu berechnet.
