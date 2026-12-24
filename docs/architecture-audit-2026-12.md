# DEWAWI Architektur und Abhängigkeiten Audit Dezember 2026

Stand: 04.12.2026. Grundlage ist der lokale Entwicklungsstand unter `/var/www/dewawi`, ausgehend von `02427c7f`, einschließlich der vorhandenen lokalen Arbeiten. Die freigegebene Anwendungsversion bleibt **1.1.8**. Dieses Audit ist keine Veröffentlichung und keine Freigabe eines Datenbankstands.

Nachtrag vom 05.12.2026: ZF1 Future **1.28.0** und PHPMailer **7.4.1** sind integriert. Die folgenden Auditbefunde und damaligen Testergebnisse bleiben als historische Baseline erhalten; der aktuelle Implementierungs- und Prüfstand steht im [Phase-1-Abschluss](#phase-1-abschluss-am-05122026).

Weiterer Nachtrag vom 05.12.2026: Die administrative Ressourcenbereinigung und der verbindliche zentrale CSRF-Schutz sind umgesetzt. Der aktuelle Stand einschließlich CSP-Vorbereitung und Regression steht im [Phase-2-Abschluss](#phase-2-abschluss-am-05122026). Die ursprünglichen Auditbefunde und Phase-1-Nachweise darunter sind historische, unveränderte Befunde.

Nachtrag vom 06.12.2026: ERP, Plain/Popups und beide Manager verwenden nun jQuery **4.1.0** ohne Migrate; Manager-UI ist **1.14.2**. Öffentliche Site und Shop bleiben auf jQuery 3.7.1 / Bootstrap 4.6.2. Der aktuelle Versions-, Kompatibilitäts-, Test- und Nacharbeitsstand steht im [Phase-3-Abschluss](#phase-3-abschluss-am-06122026). Alle vorherigen Abschnitte bleiben historische Befunde.

Weiterer Nachtrag vom 06.12.2026: Die drei technischen Restfehler aus Phase 3 sind in Phase 4A behoben; nachgewiesen ungenutzte Komponenten einschließlich Datejs sind entfernt, Leaflet wird bedarfsabhängig geladen und der Manager-Headerfehler ohne Ausgabepufferung ist korrigiert. Maßgeblich ist der [Phase-4A-Abschluss](#phase-4a-abschluss-am-06122026). Die folgenden älteren Befunde und Ergebnisse bleiben als historische Nachweise erhalten.

Nachtrag Phase 4B vom 06.12.2026: TinyMCE **8.11.1 Community** ersetzt 5.2.1; der bedingte externe CKEditor-5-Managerpfad verwendet dieselbe lokale Distribution. Lizenz-/Quellcodebereitstellung, Speichervertrag und Abschlussprüfungen stehen im [Phase-4B-Abschluss](#phase-4b-abschluss-am-06122026). Frühere Versionsangaben und Ergebnisse darunter beschreiben ihren jeweiligen historischen Stand.

Nachtrag Phase 4C vom 06.12.2026: TCPDF **7.0.29 / tc-lib-pdf 8.90.1** wurden isoliert geprüft. Der Wechsel ist wegen nachgewiesener Speicher-/Tabellen-/Inhaltsabweichungen **nicht freigegeben**; die Laufzeit bleibt TCPDF 6.8.0. Die [Phase-4C-Prüfung](#phase-4c-kompatibilitätsprüfung-am-06122026) unterscheidet Kandidatenfehler von der Gesamtregression mit zwei vorbestehenden Tag-Testfehlern. Veröffentlichung 1.1.8 am 20.11.2026; aktuelle Arbeiten gehören zur Entwicklungslinie 1.1.9, während der freigegebene Versionsmarker 1.1.8 bleibt.

## Ergebnis

DEWAWI kann als modularer Monolith schrittweise modernisiert werden. Die eigenen Formular-, Listen-, Beleg-, Berechtigungs- und Shopkomponenten sind dafür bereits eine brauchbare Grundlage. Ein Wechsel zu React oder einem neuen PHP-Framework wäre derzeit deutlich umfangreicher als die belegten Probleme erfordern.

Die dringenden Arbeiten betreffen die manuell eingebundenen Bibliotheken: ERP-jQuery 1.12.4 und TinyMCE 5.2.1 sind überholt; ZF1 Future 1.23.5 liegt vor einem aktuellen Sicherheitsfix; PHPMailer 6.12.0 liegt vor dem Sicherheitsrelease vom heutigen 4. Dezember. TCPDF 6.8.0 gehört zu einem inzwischen ungewarteten Zweig. Der Filemanager bringt zwei Kopien eines umfangreichen alten Pakets und nicht durchgehend festgelegte externe Ressourcen mit. Diese Komponenten erscheinen nicht im normalen Composer-Audit.

Das öffentliche CMS-/Shop-Frontend ist bereits separat modernisiert: jQuery 3.7.1 und Bootstrap 4.6.2 mit SRI, eigene Shopskripte, Medien-, Consent-, Checkout- und Accessibility-Regeln. Bootstrap 4 ist dennoch außerhalb der regulären Wartung. Der Installer nutzt Blueprint CSS 1.0; dort wurde keine jQuery-Einbindung gefunden.

Ein direkter ERP-Wechsel auf jQuery 4.1.0 ist **nachweislich nicht kompatibel**: Eine isolierte Browserprobe mit den vorhandenen Plugins erzeugt Fehler bei `$.isFunction` im Cookie-Plugin und `$.trim` in `getCreateResponse`. Dieselben kleinen Proben funktionieren mit 3.7.1. Das ist ein Beleg für eine gestufte Migration, keine vollständige Freigabe für 3.7.1.

Es wurde kein neuer, durchgängig belegter P0-Angriffspfad gegen die Anwendung nachgewiesen. Bestätigte Bibliotheks-Advisories, konkrete fehlende Schutzprüfungen und noch ungeklärte Ausnutzbarkeit sind unten getrennt. Ein grünes Composer-Audit bedeutet hier ausdrücklich keine umfassende Sicherheitsfreigabe.

## Umfang und Nachweise

Untersucht wurden die Bibliotheksverzeichnisse, Root-Composer-Dateien und tatsächlich installierten Pakete, alle gemeinsamen Layouts, die Einbindung über View-Helper und Controller, zentrale DEEC-Komponenten, JavaScript und exemplarische Geschäftsabläufe. Die Aufrufstellen sind zusätzlich im [Assetinventar](architecture-audit-assets.tsv) erfasst. Der [maschinenlesbare Nachweis](architecture-audit-evidence.json) enthält lokale Versionsmarker mit SHA256, Composer-Versionen, Messwerte, Browserproben und Testläufe.

Die Bestandsaufnahme deckt alle direkten Bibliotheksfamilien unter `library/`, alle sieben Root-Composer-Pakete und die sichtbaren Manager-CDN-Abhängigkeiten ab. Unterbibliotheken von Zend, TCPDF, TinyMCE und dem Manager werden ihrem Distributionspaket zugeordnet; das ist kein vollständiges transientes SBOM jedes eingebetteten Codeschnipsels. Bei minifizierten Paketen ohne belastbare Versionskennung steht ausdrücklich „Snapshot unbekannt“. Weder eine README-Angabe noch eine API-Version wurde zu einer erfundenen Releaseversion erklärt. Lokale Änderungen innerhalb manuell gepflegter Vendorbäume wurden nicht vollständig gegen jedes Upstream-Tag verglichen.

Berücksichtigt wurden insbesondere [der bisherige Modernisierungsbericht](../TECHNICAL_MODERNIZATION.md), die Reviews zu [öffentlichen PHP-Einstiegen](../tests/security/public-php-security-review.md), [Dateizugriffen](../tests/security/file-access-security-review.md), [Mandantenzugriffen](../tests/security/tenant-access-security-review.md), [Fehlerbehandlung](../tests/security/error-handling-review.md), [UI](../tests/ui/button-release-audit.md), [Shop-Go-live](../tests/shops/shop-go-live.md) und [Excel-Import](../tests/items/product-excel-import-review.md). Dort dokumentierte geschlossene Probleme werden nicht erneut als offene Befunde geführt.

Produktivdatenbanken, Kundendaten und externe Versanddienste wurden nicht verwendet. HTTP-/DB-Tests starteten eigene Instanzen unter `/tmp`; Mailannahme und Versandfehler stammen aus Fixtures. Der tatsächliche Betrieb einschließlich Reverse Proxy, aller Browser, aller optionalen Integrationen und aller SaaS-Verträge ist damit nicht freigegeben. Im Arbeitsverzeichnis fanden während des Audits weitere fremde Änderungen und Staging-Vorgänge statt; für eigene Commits wurden ausschließlich explizite eigene Pfade verwendet.

## Bibliotheksinventar

Aufwände sind grobe Entwicklungs- und Testschätzungen in Personentagen (PT), ohne Deployment. „Entfernen“ meint eine nach Aufrufer- und Regressionstest freizugebende Folgearbeit. In diesem Auftrag wurde kein Bibliothekspaket entfernt oder ausgetauscht.

### PHP und Backend

| Komponente und lokaler Ist-Stand | Speicherort und tatsächliche Verwendung | Wartung, Ziel und Entfernung |
| --- | --- | --- |
| **Zend Framework 1 / ZF1 Future 1.23.5** | `library/Zend/Version.php:35`; `index.php`, `application/Bootstrap.php`, Controller, Helper, DB-Tabellen, Views, Formulare, Sessions. Ein gemeinsamer Zend-Baum, keine zweite installierte ZF1-Distribution. | Lokaler 1.23.5-Marker, keine README-Version 1.22.0. Fork wird weiter gepflegt; [Releaseübersicht](https://github.com/Shardj/zf1-future/releases) zeigt 1.28.0. Zuerst Sicherheitsfix ab 1.27.2 und dessen Verhaltensänderung prüfen; kein blindes Ersetzen des Baums. 3–6 PT. Vollständige Entfernung nur über mehrere fachliche Schritte. |
| **TCPDF 6.8.0** | `library/Tcpdf/include/tcpdf_static.php:58`; `DEEC_Pdf::bootstrapTcpdf()` in `library/DEEC/Pdf.php:501`; Angebote, Rechnungen, Einkauf, Prozesse, Kopien und Archiv-/Diagnoseausgaben. Barcode-/QR-/Fontcode gehört zur Distribution. | [Upstream-Sicherheitsrichtlinie](https://github.com/tecnickcom/TCPDF/security): 6.x erhält keine Sicherheitsfixes; 7.x ist nur eine Kompatibilitätsfassade über `tc-lib-pdf`. Ziel: separat geprüfte Brücke bzw. `tc-lib-pdf`, 8–15 PT mit Layout- und Archivtests. Kein ersatzloses Entfernen. |
| **PHPMailer 6.12.0** | `library/PHPMailer/PHPMailer.php:771`; `library/DEEC/Email.php:117` lädt PHPMailer, SMTP und Exception direkt. Dokument-, Kontakt-, Shop-, Kampagnen- und Kalendermails laufen über den vorhandenen Mailpfad. | [7.4.0 vom 04.12.2026](https://github.com/PHPMailer/PHPMailer/releases/tag/v7.4.0) enthält mehrere Sicherheitskorrekturen. Ziel mindestens 7.4.0 nach Prüfung der 7.x-Änderungen und des zentralen Envelope-/Suppression-Pfads, 2–4 PT. Entfernung ohne Ersatz nicht sinnvoll. |
| **pChart PHP7-Fork, genaue Releaseversion nicht belegt** | `library/pChart/composer.json` nennt `bozhinov/pchart2.0-for-php7`; README beschreibt 2.3/2.4-Entwicklung. `statistics/models/Quote.php:4`, `Turnover.php:4`, `Customer.php:4` laden die namespaceten Klassen direkt. | Kein Beleg für README-Angabe 2.1.4. [Forkhinweise](https://github.com/bozhinov/pChart2.0-for-PHP7) und lokaler Smoke zeigen PHP-GD-Kompatibilitätsbedarf. Vierargumentiges `imagefilledpolygon` erzeugt auf PHP 8.3 eine Deprecation. Erst gezielter Kompatibilitätspatch oder gepflegter Forkvergleich, 2–4 PT. Chart-Ersatz nur bei zusätzlichem Produktnutzen. |
| **OpenCart-Adapter ohne Versionsmarker** | `library/OpenCart/opencart.php`; `library/DEEC/Shop.php:30` verbindet sich mit einem externen Shop und synchronisiert Produkte/Medien/Optionen. | Kleiner integrationsspezifischer Adapter, kein Beleg einer vollständigen OpenCart-Distribution oder einer bestimmten OpenCart-Shopversion. Remote-Schema, Fehlerfälle und unterstützte Shopversion müssen je Integration verifiziert werden. 3–6 PT für Stabilisierung, Entfernung nur bei fachlicher Stilllegung. Nachtrag: nach 1.2.2 fachlich stillgelegt und entfernt. |
| **eBay-Adapter ohne Versionsmarker** | `library/eBay/ebay.php`; `library/DEEC/Ebay.php:23,64` und eBay-Modul. | Kein nachgewiesenes versioniertes offizielles SDK. API-Verträge, OAuth und bestehende Prototypen gesondert prüfen, 3–8 PT. Keine echten API-Schreibaufrufe ausgeführt; nicht ohne Ersatz entfernen. |
| **PHP Image Magician 1.5.1 und FTP-Helfer** | Jeweils in `library/{FileManager,MediaManager}/include/`; Bildverarbeitung über `php_image_magician.php`, FTP über `FtpClient`, `FtpWrapper`, `FtpException`, `ftp_class.php`, MIME-Helfer. | Zwei eingebettete Kopien. Image-Marker 1.5.1, FTP-/MIME-Releaseversionen nicht belegt. Auch eingebettete Bilddecoder-Anteile haben keine vollständige Provenienz. Keine separate Supportzusage verifiziert. Mit dem Manager gemeinsam ersetzen/entflechten, 5–10 PT für den Gesamtblock. |

### Root Composer Abhängigkeiten

`composer.json` verlangt `phpoffice/phpspreadsheet: ~5.12.0` und simuliert für die Auflösung PHP `8.2.99`. Diese Plattformangabe ist **keine** Laufzeitprüfung. `composer.lock` und `vendor/composer/installed.json` stimmen für alle sieben Pakete überein.

| Paket | Gelockt und installiert | Verwendung und Entscheidung |
| --- | --- | --- |
| `phpoffice/phpspreadsheet` | **5.12.0** | `application/modules/items/services/ExcelImport.php:3–12,27`: konkrete XLS-/XLSX-Reader, Formelauswertung und Formatierung. `WorkbookImport` nutzt die gemeinsame Importpersistenz. Beibehalten, 5.12-Patches nach gezielter Prüfung. |
| `composer/pcre` | **3.4.0** | Transitive Regex-Hilfe. Kein eigener Anwendungsaufruf gefunden; über PhpSpreadsheet verwaltet. |
| `maennchen/zipstream-php` | **3.1.2** | Transitive Paketfunktion; Plattform benötigt 64 Bit. Nicht allein wegen fehlender direkter Aufrufstelle entfernen. |
| `markbaker/complex` | **3.0.2** | Transitive mathematische Funktionen der Tabellenverarbeitung. Beibehalten. |
| `markbaker/matrix` | **3.0.1** | Transitive Matrixfunktionen. Beibehalten. |
| `phpoffice/wmf` | **0.2.1** | Transitive WMF-Unterstützung. Vom Reader verwendete Formate und Sicherheitsgrenzen werden durch Importkonfiguration eingeschränkt. |
| `psr/simple-cache` | **3.0.0** | Transitives Cache-Interface. Kein eigener Cache-Neubau erforderlich. |

Composer 2.11.3 wurde mit offizieller SHA256-Prüfsumme nur nach `/tmp` geladen. `validate --no-check-publish`, `check-platform-reqs --lock` und `audit --locked --format=json`, jeweils ohne Plugins/Skripte, waren erfolgreich. Audit: keine Advisories, keine aufgegebenen Pakete gemeldet. Die zusätzliche lesende Packagist-Abfrage bestätigt: aktuelle bekannte PhpSpreadsheet-Advisories betreffen ältere Versionsbereiche, nicht die gesperrte 5.12.0. Das garantiert keine Freiheit von unbekannten Schwachstellen.

Der Excel-Adapter begrenzt Uploadgröße, Zeilen/Spalten/Zellen und ZIP-Inhalte, wählt die Reader explizit und schaltet externe Bilder aus. Diese vorhandenen Regeln beibehalten. Der eigene `DEEC_Export_Xlsx` schreibt dagegen per `ZipArchive`; er ist nicht automatisch ein PhpSpreadsheet-Aufrufer. Ein Entfernen des Composer-Pakets würde den Excel-Import brechen. Aufwand für normale Paketpflege einschließlich Parser-/Importtests etwa 1–2 PT pro freizugebendem Update. Herkunft und Changelogs: [PhpSpreadsheet](https://github.com/PHPOffice/PhpSpreadsheet), [ZipStream](https://github.com/maennchen/ZipStream-PHP), [PCRE](https://github.com/composer/pcre), [Complex](https://github.com/MarkBaker/PHPComplex), [Matrix](https://github.com/MarkBaker/PHPMatrix), [WMF](https://github.com/PHPOffice/WMF), [PSR Cache](https://github.com/php-fig/simple-cache).

### ERP JavaScript und CSS

| Komponente | Version und Einbindung | Bewertung, Ziel und Aufwand |
| --- | --- | --- |
| **jQuery Core** | **1.12.4**, `library/jQuery/jquery-1.12.4.min.js`, `layout.phtml:50`, `plain.phtml:41`. Sämtliche ERP-/Popup-JavaScript-Komponenten bauen darauf auf. | 1.x ist [nicht unterstützt](https://jquery.com/support/). Ziel 4.1.0, mit zeitlich begrenztem Zwischenschritt 3.7.1; kompletter ERP-/Manager-Migrationsblock etwa 6–12 PT. Vollständige Entfernung derzeit hoher Aufwand ohne belegten Nutzen. |
| **formatCurrency** | **1.4.0**, Min-/Quell-/Pack-Version im gleichen Verzeichnis; Layout lädt nur `.min.js` und eine Locale. Aufrufe in `global.js:900,907`, Positions-/Preisformatierung. | Paket alt; aktueller Wartungsstand nicht belastbar nachgewiesen. Locale- und Rundungsvertrag erhalten. `Intl.NumberFormat` ersetzt nur die Darstellung, nicht automatisch das localeabhängige Parsen. Migration 2–3 PT; erst dann entfernbar. |
| **Datepicker von Fengyuan Chen** | **1.0.9**, `library/jQuery/datepicker/datepicker.min.js`, Locale und CSS; `global.js:920–949`, Kalender/Filterfelder. **Kein jQuery-UI-Datepicker im ERP-Layout.** | [Seit 2022 archiviert und nicht gewartet](https://github.com/fengyuanchen/datepicker). Datumseingaben schrittweise mit nativen Date-Feldern oder geprüftem kleinen Widget ablösen, 2–4 PT; Locale-/Filtervertrag prüfen. |
| **TextChange** | Unversionierter ZURB-Snapshot, Header Copyright 2010; `jquery.textchange.min.js`. Direkte Registrierung auf Edit-Feldern und Preis-/Kostenanzeige in `global.js:345,353,906`. | Verwendet `bind/unbind`, Polling-Timer. Kein aktueller Supportnachweis. Durch `input/change` ersetzen, nachdem Dirty-State, Paste, Editor und dynamische Felder getestet sind, 1–2 PT. |
| **jQuery Cookie** | **1.4.1**, `jquery.cookie.js`; Filter-/Kategorie-/Toolbarzustand, z. B. `global.js:876`. | [Archiviert, durch JS Cookie abgelöst](https://github.com/carhartl/jquery-cookie). Benutzt `$.isFunction`, bricht unter jQuery 4.1.0. Native Cookie-Hilfe oder gepflegter Nachfolger nach Pfad-/Wertekompatibilität, 1–2 PT; kein Ersatz von Auth-Cookies durch LocalStorage. |
| **Autosize** | **3.0.9**, trotz Dateiname ein eigenständiges `window.autosize`, kein `$.fn`-Plugin; `global.js:966`. | [Projekt](https://github.com/jackmoore/autosize); lokaler Altstand, konkrete Sicherheitslücke nicht nachgewiesen. Aktuelles 6.x separat prüfen oder CSS `field-sizing` erst nach Browserprüfung einsetzen; 0,5–1 PT. |
| **Datejs** | **1.0 Alpha-1**, Build 13.11.2007; beide ERP-Layouts laden `date.js`. `date2.js` liegt zusätzlich vor und wird nicht eingebunden. | [Historisches Projekt](https://github.com/datejs/Datejs); globale Änderungen an Date-APIs. In First-Party-JS kein expliziter Datejs-Aufruf gefunden; `new Date` allein benötigt Datejs nicht. Entfernungskandidat, aber vorher Locale-/Datums-/Pluginverhalten ohne die globalen Erweiterungen testen, 1–2 PT. |
| **Leaflet** | **1.9.4**, CSS/JS auf jeder normalen ERP-Seite; `js/contacts-map.js` verwendet die API für Kontaktkarten. | [Aktuelles stabiles 1.x, 2.0 noch Beta](https://github.com/Leaflet/Leaflet/releases). Beibehalten; auf Kartenkontexte begrenztes Laden wäre sinnvoll, 0,5–1 PT mit Karten-/Navigationsprüfung. Kein Beta-Wechsel. |
| **jQuery UI lokal** | **1.11.4**, `library/jQuery/UI/`, mehrere CSS-/JS-Varianten und Theme. Keine aktive Einbindung aus ERP-Layouts, Helpern oder Installer gefunden. | Nicht mit dem Manager-CDN 1.12.1 verwechseln. Löschkandidat nach gesondertem Paket-/Demo-/Referenztest; falls weiterhin benötigt Ziel [1.14.2](https://github.com/jquery/jquery-ui/releases). 0,5–1 PT. |
| **jQuery Demo-Kopien** | **1.10.2** in `UI/external/jquery/jquery.js`, **1.4.2** in `formatCurrency/external/jquery-1.4.2.min.js`. | Keine reguläre Anwendungseinbindung gefunden. Demo-/Altbestand, kein Beleg für doppeltes Laden auf derselben ERP-Seite. Gemeinsam mit ungenutzten Demos prüfen und entfernen, 0,5 PT. |
| **Jeditable** | `jquery.jeditable.mini.js`, genaue Version ohne Marker unbekannt. | Keine Einbindung gefunden. Die Klasse `.editable` in `global.js` ist eine eigene Implementierung und beweist keine Verwendung dieses Plugins. Entfernungskandidat, 0,5 PT. |
| **X-editable** | **1.5.1**, `jqueryui-editable/js/` mit Quell-/Min-Version und CSS. | Keine Anwendungseinbindung gefunden; nicht für bestehendes Inline-Editing erforderlich. Entfernungskandidat, 0,5 PT. |
| **miniCSS** | `library/miniCSS/mini-default.min.css`, **keine verifizierbare lokale Releasekennung**. | Keine Einbindung oder CSS-Import im Anwendungscode gefunden. README 3.0.1 war unbestätigt. Aktuelles ERP verwendet `css/ui.css`. Entfernungskandidat statt Framework-Update, 0,5 PT. [Upstream](https://github.com/Chalarangelo/mini.css). |
| **CKEditor** | **4.4.3**, `library/CKEditor/ckeditor.js`; inklusive Samples, WSC-/SCAYT-Plugins, jQuery-Adapter. | Keine aktive Anwendungseinbindung gefunden; CKEditor-Kompatibilitätszweige im Manager sind kein Editor-Load. [CKEditor 4 regulär EOL seit Juni 2023](https://ckeditor.com/docs/ckeditor4/latest/support/index.html). Kein Update auf einen zweiten Editor nötig; zuerst entfernen prüfen, 0,5–1 PT. |
| **elFinder** | `library/elFinder/`, PHP meldet **API 2.0**, genaue Distribution nicht verifiziert. | Alter Aufruf in `js/settings.js:166` auf `connector.php`, dessen Datei fehlt; der Minimalconnector ist über HTTP gesperrt. Keine aktive elFinder-JS-Einbindung gefunden. Toter Integrationszweig, vor Entfernung Popup-/Dateikontexte testen, 1–2 PT. API-Version nicht als Releaseversion verwenden. |
| **Simple Tree Menu** | `js/simpletreemenu.js`, unversionierter älterer Snapshot; beide ERP-Layouts, TreeMenu-Helper. | Cookie-Persistenz, Klick-/Baumlogik. Herkunft/aktueller Support nicht sicher verifiziert. Kleiner nativer Baum ist denkbar, aber Tastatur-/Fokus-/Persistenzvertrag vorher definieren, 1–2 PT. |

`js/trash.js` ist eine zusätzliche alte First-Party-Implementierung mit zehn synchronen XHR-Stellen, wird aber in den untersuchten Layouts und Anwendungsaufrufern nicht geladen. `js/settings.js` wird im Plain-Layout geladen und enthält einen weiteren synchronen Request sowie den alten elFinder-Zweig. Nicht alle vorhandenen Altdateien sind aktive Laufzeitabhängigkeiten.

### Editor, öffentliche Website und Installer

| Komponente | Ist-Stand und Aufruf | Bewertung und Ziel |
| --- | --- | --- |
| **TinyMCE** | **5.2.1**, Header in `library/TinyMCE/tinymce.min.js`; zentraler Helper `application/views/helpers/TinyMCE.php:10,17`. `.editor` unter anderem bei Kontakten, Angeboten, Einkauf, Prozessen, Kampagnen und CMS-/Artikelinhalten. Lokale Plugins, Theme, Icons und Sprachen gehören zur Distribution. | TinyMCE 5 ist [regulär nicht mehr unterstützt](https://www.tiny.cloud/docs/tinymce/5/); besondere LTS-Verträge sind keine Eigenschaft dieses lokalen Pakets. Ziel unterstütztes TinyMCE 8.x, am Prüftag 8.11 laut [Supportmatrix](https://www.tiny.cloud/docs/tinymce/latest/support/), oder separat geprüfte Alternative. 3–6 PT für Plugins, Sprachpakete, readOnly, Sanitizing und Auto-Save. Lizenz-/SaaS-Nutzung vor Wahl klären; kein pauschaler Versionssprung in diesem Audit. |
| **Öffentliches jQuery** | **3.7.1** von `code.jquery.com`, `site.phtml:179`, SHA384-SRI; getrenntes Dokument vom ERP. | 3.x erhält laut Hersteller nur noch kritische Fixes. Ziel ebenfalls 4.1.x nach Bootstrap-/Shopprüfung; das vorhandene öffentliche 3.7.1 ist kein erfolgreicher ERP-Migrationstest. |
| **Öffentliches Bootstrap** | **4.6.2** CSS und `bootstrap.bundle.min.js` von jsDelivr, beide SRI; `site.phtml:50,180`. Bundle enthält Popper, kein zusätzlicher Popper-Load im Layout. | [Regulär EOL seit 01.01.2023](https://getbootstrap.com/docs/4.6/end-of-life/). Ziel Bootstrap 5.3.x mit geprüfter Patchversion zum Umsetzungszeitpunkt oder schmalere bestehende eigene Komponenten, 4–8 PT. Navigation, Collapse, Modals, Formulare und CSS-Klassen ändern sich. |
| **Blueprint CSS** | **1.0**, `install/css/blueprint/screen.css` Header; Screen/Print, IE-Bestand, Fancy-Type-/Button-Plugins in `install/templates/header.php:9–14`. | Historisches CSS, aktuelle Wartung nicht belegt. Installer kann später dieselben vorhandenen UI-Grundbausteine nutzen; 1–2 PT. Kein jQuery oder miniCSS im Installer nachgewiesen. |
| **Eigene Oberflächen** | `css/ui.css`, `css/shop.css`, `js/global.js`, `js/shops.js`; keine externen Pakete. | Beibehalten und zentral verbessern. Responsive Tabellen/Formulare und Shopsicherheit sind bereits vorhanden; kein Bedarf für ein zweites CSS-System. |

### Responsive Filemanager und MediaManager

Beide Bäume sind **9.14.0** laut `config/config.php:8` und enthalten weitgehend identische Assets. Die PHP-Dateien besitzen DEWAWI-Sicherheitsanpassungen. Ein Update durch vollständiges Überschreiben würde diese Schutzmaßnahmen gefährden. [Upstream ist seit November 2024 archiviert](https://github.com/trippo/ResponsiveFilemanager).

Die folgenden Loads stehen in beiden `dialog.php` ab Zeile 342. Das sind getrennte Manager-Dokumente; nicht automatisch doppelte Core-Initialisierungen im ERP-Dokument.

| Eingebetteter oder externer Bestandteil | Tatsächlicher Stand | Relevanz |
| --- | --- | --- |
| jQuery CDN | **1.12.4**, SHA256-SRI | Eigener alter Core im Manager. |
| jQuery UI CDN | **1.12.1**, SHA256-SRI | Von lokaler ungenutzter 1.11.4-Kopie unabhängig. Für jQuery-4-Schritt zuerst Widgetkompatibilität auf aktuellem UI prüfen. |
| `js/plugins.js` | Unversioniertes minifiziertes Sammelpaket | Erkennbar Bootstrap-JS, Featherlight, Bootbox, ContextMenu, TouchSwipe und Scroll-Events. Einzelversionen und vollständige Unterpaketprovenienz nicht verlässlich rekonstruierbar; nicht mit erfundenen Versionsnummern inventarisiert. |
| Bootstrap CSS | **2.3.2** im Header von `css/style.css` | Eigenständiger alter Manager-Stil, nicht Bootstrap 4 des Shops. |
| Modernizr | **2.7.1** Custom Build | Feature-Erkennung; nur im Manager geladen. |
| blueimp jQuery File Upload | Lokaler Snapshot ohne Releasekennung; Core, iframe transport, process, image/audio/video, validate und UI | Aktiver Upload-/Vorschaupfad. Zusätzlich Angular-/jQuery-UI-Adapter vorhanden, in `dialog.php` nicht geladen. Alter Dateiname allein reicht nicht zur Behauptung einer bestimmten Upload-CVE. |
| jPlayer | **2.9.2 JS**, **2.7.1 Skin-CSS** bei cdnjs | Unterschiedliche Versionsstände für Player und Skin; ohne SRI. Medienvorschau prüfen. |
| Fabric.js | **1.6.7**, cdnjs | Image-Editor-Abhängigkeit, ohne SRI. |
| FileSaver.js | **1.3.3**, cdnjs | Image-Editor-Abhängigkeit, ohne SRI. |
| TOAST UI Code Snippet / Color Picker | **1.5.0 / 2.2.0**, uicdn.toast.com | Ohne SRI. |
| TOAST UI Image Editor | **`latest`** CSS/JS | Ausgelieferte Version zeitabhängig, nicht gelockt. Wird im HTML auch unabhängig vom booleschen `image_editor` geladen. |
| blueimp JavaScript Templates | `blueimp.github.io/.../tmpl.min.js`, ungepinnt | Versionsstand wird von außen verändert, ohne SRI. |
| blueimp Canvas to Blob | `blueimp.github.io/.../canvas-to-blob.min.js`, ungepinnt | Ebenfalls ohne Version/SRI. |
| blueimp Load Image | **2.18.0**, cdnjs | Ohne SRI. |
| HTML5 Shiv | **3.6.2**, cdnjs, bedingt für IE < 9 | Für aktuelle Zielbrowser entbehrlich; Bestandteil des Manager-Ablöseplans. |

Für diese untergeordneten Pakete wurde kein vollständiger individueller CVE-Abgleich und kein aktueller Browser-/PHP-Supportvertrag nachgewiesen. Das ist eine offene Inventar-/Wartungslücke, keine Behauptung, dass jeder Bestandteil ausnutzbar wäre. Gesamtziel: benötigte Dateiauswahl, Upload, Umbenennen, Löschen und Medienvorschau über die vorhandenen DEWAWI-Kontrollen vereinfachen; optionale Editor-/Player-Funktionen bewusst entscheiden. Zunächst Versions-/Herkunftsnachweise und reproduzierbare lokale Assets herstellen. 5–10 PT für einen begrenzten, separat freizugebenden Managerblock; vollständige Neuentwicklung erst nach Funktionsinventar.

Fonts, Sprachdateien, Editor-Plugins, TCPDF-Barcodes/QR-Codes und Demoassets sind in ihren jeweiligen Distributionsbäumen enthalten. Es wurde keine weitere aktiv geladene Frontend-Frameworkfamilie und kein Root-`package.json` gefunden. Auch eine zweite ausführbare Composer-Installation von Zend, PHPMailer oder TCPDF ist im Root-Lock nicht enthalten.

## Sicherheitsbewertung mit konkreten Aufrufstellen

„Bestätigt“ beschreibt entweder die Zuordnung einer lokalen Bibliotheksversion zu einem veröffentlichten Advisory oder einen nachgewiesenen Code-/Laufzeitbefund. Es bedeutet nicht automatisch einen funktionierenden Angriff über eine öffentliche DEWAWI-Route.

| Befund | Bestätigter Stand und tatsächliche Relevanz | Entscheidung |
| --- | --- | --- |
| **ZF1 Future SQL-Ausdrücke, P1** | [1.27.2](https://github.com/Shardj/zf1-future/releases/tag/release-1.27.2) schließt SQL-Injection in `Zend_Db_Select::order()/group()`, betrifft laut Hersteller alle älteren Versionen. Lokaler Marker 1.23.5 ist betroffen. Die untersuchten Listen verwenden jedoch bereits serverseitige Spaltenlisten: `DEEC_List_Ordering`, `DEEC_List_Query::applyOrdering():663`, Legacy-Get-Models; Shopkategorien validieren `order/sort` in `shops/models/DbTable/Item.php:68`. Kein durchgängiger Request-zu-Injection-Pfad in diesen Aufrufen belegt. | Zeitnah separat aktualisieren. Feste SQL-Funktionsausdrücke bei Bedarf ausdrücklich `Zend_Db_Expr`; die neue Restriktion nicht global über `setStringExpressionsAllowed(true)` abschalten. Mandanten-/Such-/Sortierregressionen erforderlich. |
| **PHPMailer Sicherheitsrelease, P1** | 6.12.0 liegt in den von [7.4.0](https://github.com/PHPMailer/PHPMailer/releases/tag/v7.4.0) korrigierten Bereichen: unter anderem Dateinamen-, MIME-/Priority-/DKIM-Header, SMTPUTF8, STARTTLS und HTML-zu-Text. Der zentrale DEWAWI-Pfad setzt ausdrücklich `isSMTP()` (`Email.php:123`), prüft Anhangnamen und übergibt `Body` selbst; keine Verwendung von `msgHTML/html2text` oder frei gesetztem Priority/DKIM in den untersuchten Aufrufen gefunden. Der Nicht-SMTP-Empfängervektor ist deshalb dort nicht belegt. STARTTLS-/Dateinamenfragen bleiben relevant. | Aktualisierung mit Envelope-, Attachment-, Suppression-, Fehler-/Retrytests. Keine alten 5.x-RCE-Meldungen fälschlich auf 6.12.0 übertragen. |
| **jQuery bekannte XSS-/Prototype-Pollution-Bereiche, P1** | 1.12.4 fällt in [CVE-2020-11022](https://github.com/jquery/jquery/security/advisories/GHSA-gxr4-xjj5-5px2) sowie [CVE-2019-11358](https://nvd.nist.gov/vuln/detail/CVE-2019-11358). `global.js:1297,1801,1856,1989` übernimmt servergerendertes HTML. Herkunft und serverseitiges Escaping sind Teil der Sicherheitsgrenze. Ein fehlender Browser-Patch macht diese Grenze fragiler; ein konkreter Sanitizer-Bypass gegen DEWAWI wurde hier nicht demonstriert. | Gestufte Core-/Pluginmigration und gezielte HTML-/JSON-XSS-Tests; Migrate nicht dauerhaft installieren. |
| **TinyMCE bekannte XSS-Bereiche, P1** | 5.2.1 fällt unter das veröffentlichte [Alert-XSS-Advisory](https://github.com/tinymce/tinymce/security/advisories/GHSA-gg8r-xjwq-4w92). Die vorhandene Toolbar/Sanitizerkonfiguration beweist keinen vollständigen Schutz vor allen Editor-Advisories. Relevanz konkreter Alert-/Paste-/Pluginpfade bleibt im Migrationsblock zu testen. | Unterstütztes Editorpaket und serverseitiges Filtern gemeinsam prüfen. Ein reines Frontend-Update ersetzt keine Servervalidierung. |
| **jQuery UI im Manager, P1** | CDN 1.12.1 liegt vor den [Upstream-Sicherheitskorrekturen](https://github.com/jquery/jquery-ui/security/advisories) zu Datepicker/Position/Checkboxradio. Für einen Anwendungs-Exploit müssen die betroffenen Optionen bzw. Texte aus unzuverlässiger Quelle stammen. Der normale ERP-Datepicker ist ein anderes Plugin. | Manager-Widget-Aufrufe getrennt inventarisieren und auf aktuellen UI-Stand prüfen; keine pauschale behauptete ERP-Datepicker-Lücke. |
| **TCPDF Support und Eingabefläche, P1** | 6.8.0 enthält bereits den Fix für [CVE-2024-56519, betroffen <6.8.0](https://github.com/advisories/GHSA-4p8j-vhjm-6pvw). Diese CVE ist hier nicht offen. [Spätere 6.9.x-Änderungen](https://github.com/tecnickcom/TCPDF/blob/main/CHANGELOG.TXT) betreffen Pfade/Deserialisierung. Lokale HTML-Aufrufe und Bildzugriffe sind vorhanden; `K_TCPDF_CALLS_IN_HTML` ist auf `false` gesetzt (`config/tcpdf_config.php:213`). Remote-Ressourcen und erlaubte Pfade brauchen dennoch eine eigene Prüfung. Kein RCE/SSRF gegen DEWAWI nachgewiesen. | Eingangs-/Ressourcenprüfung und kontrollierter PDF-Enginewechsel. Historische PDFs und gespeicherte Belegwerte nicht neu erzeugen oder umrechnen. |
| **Nicht einheitlicher CSRF-/Methodenschutz, P1** | `DEEC_Controller_Action::editAction():146–188` verarbeitet normale und AJAX-POSTs ohne gemeinsamen CSRF-Check. `pinAction():1066` und `helpers/Pin.php:5` prüfen die Schreibmethode nicht zwingend; Lock/Unlock/Keepalive haben ebenfalls keinen zentralen Tokencheck. Session `SameSite=Lax` ist vorhanden, schützt aber nicht automatisch vor Same-Site-Angriffen oder zustandsändernden Top-Level-GETs. | Separater zentraler CSRF-/Methodenblock, einschließlich nativer Formulare, Ajax, Popup, Keepalive und Fehlervertrag. Nicht über bloßes Hinzufügen eines Headers im Browser „lösen“. Login, Mandantenwechsel, Manager, Shopbestellungen und Updater haben schon eigene Schutzwege. |
| **Externe Managerressourcen, P1** | `FileManager/dialog.php:345–390` und MediaManager laden ungepinnte `latest`-/GitHub-Pages-Skripte ohne SRI in einem authentifizierten Dateikontext. Das ist eine bestätigte Integritäts-/Verfügbarkeitslücke im Lieferweg, kein Nachweis einer kompromittierten Quelle. | Nur benötigte Assets, feste Versionen und lokale/SRI-geprüfte Distribution. Technischen Eigentümer und Lizenznachweise festhalten. |
| **HTML-Injektion und Alt-Views, P2 mit möglicher Eskalation** | `global.js:665` verwendet `.html(value)` für Optionslabels; weitere `.html()`-Aufrufe übernehmen bewusst Server-HTML. Der aktuelle `getElementOptions()` liefert Toolbaroptionen, deshalb dort kein belegter ungefilterter Stammdatenpfad. Alter Admin-Helper `views/helpers/Category.php:31,34,41` gibt Daten unescaped aus, aber die aktuelle Kategorieansicht benutzt `DEEC_List`; ein aktiver Aufrufer des alten Helpers wurde nicht gefunden. | Datenfluss je aktivem Sink prüfen, reine Labels über `.text()` rendern und tote Pfade entfernen. Kein unaufgerufener Helper als bestätigter aktiver Stored-XSS-Endpunkt ausgegeben. |
| **CSP deckt nur Framing ab, P2** | `application/plugins/SecurityHeaders.php:22` setzt `frame-ancestors 'self'`. Es gibt keine allgemeine `script-src`-Einschränkung. Inline-Skripte, generierte `onclick`-Attribute und Editor-/Manager-CDNs verhindern eine sofortige strenge Policy. | Erst Report-Only in isolierter Umgebung, Scriptkonfiguration mit sicherem JSON, Events zentralisieren, dann Nonce-/Hashkonzept; keine sofortige blockierende Policy. |

### Bereits wirksame Schutzmaßnahmen

`.htaccess` sperrt interne PHP-/Konfigurations-/Vendorpfade und routet nur zehn benötigte Manager-URLs über den Front Controller. Managerzugriffe laufen durch Login, frischen Mandantenkontext, serverseitig vorbereiteten Dateikontext, Rechte, CSRF und Pfadprüfung. Dateianhänge und gespeicherte Dokumente sind vom statischen Ausliefern ausgenommen. Die isolierten HTTP-Tests haben diese Schutzwege erneut geprüft.

`Bootstrap::_initAuth()` lädt den Benutzer frisch, validiert den gewählten Mandanten und erhält legitime Elternfreigaben. `DEEC_Model_DbTable_Entity`, Listen-Joins und Dokumentcontroller setzen Objekt-/Mandantenregeln um. Rechte und SaaS-Funktionen müssen getrennt bleiben: beispielsweise prüft der öffentliche Site-Kontext Features, die ERP-ACL hingegen Benutzer-/Modulrechte. Die vorhandene breite Freigabe für angemeldete Module ohne Permission-Spalte (`Acl.php:76–82`) ist eine bekannte Produkt-/Berechtigungsregel, kein neu eingeführtes Entitlementmodell.

Neue Fehlerpfade liefern generische Produktionsmeldungen; Details bleiben intern. `pushMessages` baut Nachrichtentext mit `.text()` auf. `DEEC_Filter::sanitizeHtml()` erlaubt Tags/Attribute kontrolliert, entfernt Eventhandler und prüft URLs; `DEEC_Form` und `DEEC_List` escapen reguläre Textausgaben. Das sind wichtige vorhandene Grenzen, keine allgemeine Garantie für jeden historischen HTML-Datensatz. Bestehende Dokument-/Datei-/Mail-Sicherheitsarbeit wird erhalten.

## PHP und schrittweise Zend Entkopplung

### Tatsächliche Laufzeit und Anforderungen

Geprüft wurden PHP CLI **8.3.6**, Ubuntu-Paket **8.3.6-0ubuntu0.24.04.14**, und isolierte MariaDB **10.11.14**. CLI und Apache-PHP-Paket tragen denselben Paketstand. Der lokale Debian-Changelog belegt Sicherheits-Backports vom 19.11.2026 und aus dem Oktober, darunter die Session-/Bailout-Korrekturen. Deshalb ist die Anzeige „8.3.6“ hier **kein Beweis** für eine ungepatchte Upstream-8.3.6-Installation. Die konkrete Ziel-Web-SAPI, ihr Paketnachweis und ihre Einstellungen müssen bei einer Betriebsfreigabe separat geprüft werden. PHP-Supportfenster und Patchstände sind anhand der [offiziellen Supportmatrix](https://www.php.net/supported-versions.php) und des [Changelogs](https://www.php.net/ChangeLog-8.php) zu behandeln.

Composer und `vendor/composer/platform_check.php` erfordern PHP **ab 8.2 und 64 Bit**. Die Anwendung verwendet zusätzlich moderne Syntax, `str_contains`, `str_starts_with`, Typen und eigene neuere APIs. README „PHP 5.3.3/MySQL 4.1“ und Installer `install/config/config.php:15` mit PHP 5.3 waren keine gültige Kompatibilitätsaussage. Die README ist korrigiert; der veraltete Installercheck bleibt als gesondert zu testender P1-Befund offen. Seine Extensionliste enthält nicht alle Root-Composer- und Workflowanforderungen, insbesondere fehlen eigenständige Prüfungen für PDO MySQL und Teile der XML-/Dateiverarbeitung.

1.106 PHP-/PHTML-Dateien aus `application`, `library/DEEC` und `install` bestanden `php -l` auf PHP 8.3. Das ist keine Prüfung auf PHP 8.4/8.5/8.6. Beispiel eines belegten Laufzeitproblems: `pChart/pChart/pDraw.php:265` benutzt den veralteten vierten GD-Parameter; ein lokales Polygon/PNG-Smoke war erfolgreich, erzeugte aber eine Deprecation. Viele bestehende Regressionen unterdrücken `E_DEPRECATED` ausdrücklich. Zwei zusätzlich instrumentierte Formular-/Berechnungstests lieferten keine neue Deprecation, ersetzen aber keinen vollständigen E_ALL-Lauf aller optionalen Komponenten.

Für den nächsten PHP-Schritt zuerst aktuelle Fork-/Bibliotheksstände und einen vollständigen E_ALL-Lauf auf PHP 8.4, anschließend 8.5/8.6 in isolierten Umgebungen vorsehen. Keine unbelegte Kompatibilitätszusage und kein direktes Umschalten der laufenden SAPI. Datenbanktests beweisen hier MariaDB 10.11; MySQL-8-Kompatibilität und historische MySQL-4.1-Unterstützung wurden nicht nachgewiesen.

### Verbleibende Abhängigkeiten

Eine lexikalische Auswertung des versionierten First-Party-PHP/PHTML unter `application/` und `library/DEEC/` fand unter anderem 662 `Zend_Registry`-, 369 `Zend_Controller`-, 288 `Zend_Form`-, 245 `Zend_Db`-, 172 `Zend_Locale`-, 171 `Zend_View`-, 65 `Zend_Session`- und 40 `Zend_Auth`-Referenzen. Diese Zahlen sind Textvorkommen einschließlich Typen/Kommentaren, keine Laufzeitaufrufe; sie zeigen die Breite der Kopplung.

| Bereich | Ist-Stand und geeigneter nächster Schritt |
| --- | --- |
| Bootstrap, Routing, Plugins | `Bootstrap extends Zend_Application_Bootstrap_Bootstrap`; Site-Router, Medien-/Manager-/Mailrouten und ACL-Plugins verwenden Zend-Requests/Response/Frontcontroller. Zunächst beibehalten; stabile Routen und Sicherheitsreihenfolge sind wichtiger als der Austausch der Basisklasse. |
| Controller und Action Helpers | DEEC-Basiscontroller kapseln bereits viele Abläufe, erweitern aber Zend und benutzen HelperBroker, ViewRenderer, Redirector und JSON. Fachliche Logik in vorhandenen Services wiederverwenden; HTTP-/Zend-Objekte schrittweise aus diesen Fachmethoden heraushalten. |
| Datenbank | `DEEC_Model_DbTable_Entity`/`Position`, `DEEC_List_Query`, fachliche DbTables und `Zend_Db_Select` bleiben zentral. Tenant-Scopes und Transaktionen erhalten; keine parallele ORM-Schicht. Ältere String-Query-Helfer nach fachlichen Gruppen auf bestehende parametrisierte Builder umstellen. |
| `DEEC_Form` | Eigener Renderer und Konfigurationsvertrag, kein einfacher Alias für `Zend_Form`. Trotzdem Registry, Requesttypen, JSON und Options-Helper; daneben viele echte `Zend_Form_Element_*` in älteren Formularen. Zuerst verbleibende fachlich zusammengehörige Formulare nach DEEC übertragen, inklusive Servervalidierung, Defaultauswahl und Auto-Save. |
| `DEEC_Filter` | Eigene Typ-/E-Mail-/HTML-Regeln; HTML baut weiterhin auf `Zend_Filter_StripTags` auf. Kein Anlass für einen ungeprüften Regex-Sanitizerersatz. Serverfilter mit adversarialen Fällen absichern, erst dann Abhängigkeit isoliert austauschen. |
| `DEEC_Display` | Eigener DB-zu-Form-Vertrag, benutzt noch `Zend_Locale_Format` und `Zend_Date`. Intern später Intl/DateTime verwenden, mit vollständiger Roundtrip-Prüfung von Komma/Punkt, Null/Leer, Datum, Zeitzone und Auswahlwerten. |
| `DEEC_Query` | Eigener Legacy-Stringbuilder, neben Action-Helper `Query` und neuerem `DEEC_List_Query`. Kein bereits Zend-freies Gesamt-Datenzugriffssystem. Bereinigung nach tatsächlichen Aufrufern statt neuer vierter Query-Abstraktion; SQL-Konkatenation bleibt Wartungs-/Prüfbedarf, nicht pauschal bestätigte SQLi. |
| `DEEC_PriceRule` | Eigene Preisregeln, verbleibende Category-Helper-/Locale-Kopplung und Datenbankzugriffe. Berechnungsverträge mit vorhandenen Belegtests einfrieren; historische/finale Belege ausnehmen. Nicht durch ein neues Regelwerk ersetzen. |
| `DEEC_Email` | Weitgehend eigener SMTP-/DB-/Suppression-Pfad, direkter PHPMailer-Import; bestehende MySQLi- und PDO-Verbindungen. Sicherheits- und Mandantenvertrag zentral erhalten. Ein Paketupdate benötigt keinen neuen Mailservice und keine Zend_Mail-Einführung. |
| Sessions, Login, Übersetzung | `DEEC_Session` konfiguriert Zend-Session einschließlich Cookiehärtung; `Zend_Auth` bleibt Speicher/Identität. `DEEC_Translate` ist eigener Übersetzer, wird aber über Registry/View-/Pluginanschlüsse integriert. Login-/Mandantenregeln zuletzt austauschen, nicht im Zuge einer kosmetischen Refaktorierung. |

Konkrete Reihenfolge: Sicherheitsupdate im bestehenden Fork; vollständige DEEC-Formmigration je Modul; Locale-/Datumsformatierung unter dem bisherigen API-Vertrag; Query-Duplikate nach Aufrufern reduzieren; erst danach Registry-/HTTP-Kopplung an den vorhandenen Grenzen abbauen. Keine zusätzliche Servicecontainer-/ORM-/Frameworkebene allein zur formalen Entfernung von Zend-Namen.

## JavaScript Architektur und Migrationsweg

### Aktueller Ablauf

`global.js` umfasst 4.612 Zeilen und rund 152 kB unkomprimierten Code. Es verbindet globale Routenvariablen, den `Dewawi`-Zustand, Feldänderungen, Sperren, Positionsbearbeitung, Listen, Auswahlfenster, E-Mail, Validierung und Werkzeugleisten. Neuere fachliche Dateien (`contacts.js`, `contacts-map.js`, `calendar*.js`, `shipping.js`, `shoppayment.js`, `item-technical.js`) sind bereits vorhanden. Das erlaubt eine schrittweise Aufteilung ohne React und ohne Buildpflicht.

Der globale Ajax-Prefilter behandelt 401 und lädt bei abgelaufener Session neu. Er ist kein globaler CSRF-Mechanismus. Der alte globale Ladeoverlay-Code bei `global.js:890` ist auskommentiert; neuere Such-/Button-/Feldaktionen setzen spezifische Lade-/Fehlerzustände und ARIA. Diese neueren Mechanismen beibehalten und auf Altpfade übertragen.

Auto-Save besitzt mehrere ausdrücklich unterschiedliche Verträge: dynamische `data-module/controller/id`-Felder, normale Edit-Formulare, Inlinewerte, Positionen und TinyMCE. Editoränderungen werden um eine Sekunde verzögert; normale Felder speichern über Change. Fehler markieren nicht gespeicherte Werte und erhalten Dirty-State. Suche entprellt 300 ms, bricht ältere Requests ab und ignoriert veraltete Antworten (`global.js:1264–1323`). Ein pauschales „alles sendet bei jedem Tastendruck“ wäre falsch.

Sieben wörtliche `async:false`-Stellen liegen in `global.js:644,991,1009,1019,1233,1684,1903`, zwei weitere in `contacts.js:118,181`, eine in `settings.js:26`. Zusätzlich kann `add()` über `async: !sync` synchron werden. `edit()` und mehrere Folgefunktionen erwarten unmittelbar ein Ergebnis. Daher würde ein bloßes `async:true` Reihenfolge, Fehlerkorrektur, Sperren oder Berechnung brechen. Schrittweise pro Datensatz/Feld eine Queue bzw. Promise-Vertrag einführen, mit fachlich überprüfter Antwortreihenfolge und unverändertem Serververtrag.

Ein Keepalive läuft alle 60 Sekunden auch bei verstecktem Tab; bei offener Inlinebearbeitung werden einzelne Sperraufrufe ausgeführt. Kalenderreminder besitzen einen eigenen Hintergrundpfad. Hier sind Sichtbarkeitsprüfung und gebündelte Requests denkbar, aber die Sperrlebensdauer darf nicht versehentlich auslaufen. Erst messen und Verhalten festlegen.

### Alte APIs und tatsächliche Blocker

| Aufrufstellen | Befund und notwendige Änderung |
| --- | --- |
| `global.js:1133,2563,2576,2807,2820,2963,4309`; `contacts.js:37,358` | `$.trim`, unter jQuery 4 entfernt. Mit klar definiertem String-/Nullvertrag auf native Stringfunktionen umstellen. |
| `global.js:4012,4020` | `$.isArray`, unter jQuery 4 entfernt; `Array.isArray` ist verfügbar. |
| `jquery.cookie.js:52,59` | `$.isFunction`, unter jQuery 4 entfernt; Cookie-Plugin ablösen oder im begrenzten Migrationsblock korrigieren. Browserprobe bestätigt TypeError. |
| `jquery.textchange.min.js:8–10`, `datepicker.min.js:10` | `bind/unbind` und alte Events; Pluginmigration mit dynamischen Elementen und Cleanup prüfen. |
| `global.js:131,845,860,870,4455` und Fokusstellen | Eventkurzformen `blur/hover/click` bzw. Trigger; auf `on/off/trigger` oder native Events umstellen, ohne Trigger und Handlerregistrierung zu verwechseln. |
| Ajax `success/error/complete` | In DEWAWI überwiegend Optionscallbacks oder eigene Callbackobjekte, keine entfernten jqXHR-Kurzmethoden. Suchtreffer allein sind kein Kompatibilitätsfehler. |
| `.editable`/`data-*`, DOM-Austausch | Vorwiegend bestehende Delegation, daneben Direktbindungen bei Initialisierung. Direkte Handler auf `#data`, `.number` und einzelnen Formularen können nach DOM-Ersatz fehlen; je Refreshpfad testen, nicht pauschal doppelte Handler behaupten. |

Die Suche fand im aktiven First-Party-JavaScript keine `live/die/andSelf/size`-Verwendung. Das schließt Alt-APIs in minifizierten Manager-/Demopaketen nicht aus. `plugins.js` greift außerdem auf jQuery-Eventinternas wie `event.dispatch || event.handle` zurück und benötigt einen separaten Test.

Die isolierte Probe lud echte DEWAWI-Dateien mit drei Coreversionen, ohne Migrate und mit blockiertem Geschäfts-AJAX:

| Core | Initialisierung | Cookie-Schreibaufruf | Stringbasierte Create-Antwort | Zahlenformatierung |
| --- | --- | --- | --- | --- |
| 1.12.4 | Keine erfassten JS-Fehler | OK | OK | OK |
| 3.7.1 | Keine erfassten JS-Fehler | OK | OK | OK |
| 4.1.0 | Initialisierung erreicht | TypeError `$.isFunction` | TypeError `$.trim` | OK |

Die Probe ist klein und synthetisch. Sie prüft weder komplettes Auto-Save noch Upload, Editor, jede dynamische Ansicht oder jeden Browser. Die verwendeten offiziellen Coredateien und ihre SHA256 stehen im JSON-Nachweis.

[jQuery unterstützt aktuell 4.x; 3.x erhält nur kritische Fixes](https://jquery.com/support/). Die [Downloadseite](https://jquery.com/download/) nennt 4.1.0. Der [offizielle Upgradeweg](https://jquery.com/upgrade-guide/4.0/) führt von aktuellem 1.x über 3.x zu 4.x; für jQuery 4 ist UI ab 1.13.3 vorgesehen. Für DEWAWI deshalb:

1. Bestehende negative/positive Browserregressionen stabilisieren; Manager, Plain-Popup und öffentliche Site als getrennte Einbindungskontexte führen.
2. Isolierte 3.7.1-Umgebung mit unkomprimiertem Migrate 3.x (aktuell 3.6.0), Warnungen sammeln und beheben; niemals mehrere Migrate-Hauptversionen gleichzeitig.
3. Alle geprüften ERP-Abläufe mit 3.7.1 **ohne** Migrate bestehen lassen. Diese Zwischenstufe kurz halten.
4. Entfernte APIs und Plugins bereinigen, Manager-UI separat aktualisieren/ablösen; danach 4.1.x plus Migrate 4.x nur zur Diagnose.
5. Kompletten Lauf ohne Migrate, Browsermatrix, Performancevergleich und UI-Freigabe abschließen. Keine dauerhafte Migrate-Last oder pauschales Zurückschalten alter HTML-Filter.

Native `input/change`, `Array.isArray`, `URL/URLSearchParams`, `classList`, `textContent`, Eventdelegation und Intl sind sinnvolle begrenzte Ablösepunkte. `fetch` ist nicht automatisch ein Ersatz für bestehende jQuery-Queues/JSON-Fehlerverträge. ES-Module zunächst nur für klar abgegrenzte neue Dateien, da der aktuelle Ladevertrag globale Funktionen voraussetzt. TypeScript könnte später für komplexe JSON-/Berechnungs-/Editorverträge nützen; zuerst bestehende Antwortformen dokumentieren und optional JSDoc verwenden. React würde zusätzliches Routing, Zustands-/Formularmanagement und zweite Renderingverträge einführen; für die aktuellen servergerenderten ERP-Ansichten ist kein entsprechender Nutzen belegt.

## Oberfläche und Geschäftsbereiche

Die zentralen `DEEC_Form`-/`DEEC_List`-Renderer, Toolbar-, Pagination-, Messages- und Dialoghilfen sind die passenden Orte für allgemeine Verbesserungen. Ein lokaler Fix in zahlreichen Views würde die bestehende Vereinheitlichung unterlaufen. `ui.css` besitzt bereits Formraster, mobile Tabellenregeln, sichtbare Fokusstile, Touchgrößen und Zustände für Meldungen und Buttons.

| Bereich | Untersuchte konkrete Struktur | Ergebnis und nächste Verbesserung |
| --- | --- | --- |
| Dashboard | `application/controllers/IndexController.php`, `views/scripts/index/index.phtml` | Mehrere Gruppen mit wiederholter Tabellen-/Aktionsstruktur. Echte MVC-Ausgabe mit synthetischen Daten an vier Breiten und beiden Sprachen geprüft. Wiederholte Darstellung später über vorhandene Tabellen-/Aktionsbausteine vereinheitlichen; fachlich getrennte Gruppen nicht zusammenwerfen. |
| Kontakte | `contacts/controllers/ContactController.php`, `ContactEditViewModel`, `views/scripts/contact/index.phtml`, Listen und `js/contacts*.js` | Gemeinsame Liste, Such-/Auswahl-/Export-/Tagfunktionen, Karte und Lazy-Nachladen sind vorhanden. Kartenprüfung deckt Filter, Paging, XSS-Negativfall, Elternfreigabe und unberechtigte Zugriffe ab. Zentral bessere Navigation und konsistente Initialisierung nach DOM-Austausch wären sinnvoll. |
| Artikel | `items/controllers/ItemController.php:23`, Artikel-/Variantenformulare, Medien, Versand, Technikpanel | Eigene DEEC-Formen und neue Dienste sind bereits nutzbar. Controller lädt pro Lager Bestandsverfügbarkeit plus Lagerdatensatz und pro Optionset weitere Daten; vor Batch-Optimierung Queryzahlen mit synthetischen großen Artikeln erheben. Excel-/CSV-Verträge erhalten. |
| Verkaufsbelege | `sales/views/scripts/quote/*.phtml`, `DEEC_Controller_DocumentAction`, Positions-/E-Mailpartials und `DEEC_Pdf` | Viele zusammenhängende Abläufe, weshalb die synchronen Rückgabeverträge besonders relevant sind. PDF-, Original-/Finalschutz-, Rechen-, Auswahl- und E-Mailtests sind vorhanden. Async-Migration zuerst auf einen klaren Bearbeitungspfad begrenzen; keine gespeicherten Endwerte ändern. |
| Shopbestellungen | `shops/controllers/OrderController.php`, `OrderWorkflow`, `models/Entity/Order.php`, `views/scripts/order/{index,view}.phtml` | Siehe Detailanalyse unten. Moderne Schutz-/Statusregeln beibehalten; keine neue parallele Bestelloberfläche. |
| CMS | `admin/controllers/PageController.php`, `admin/views/scripts/page/edit.phtml`, Site-Block-/Layout-/Themebausteine | Backend und öffentliche Ausgabe getrennt betrachten. Öffentliche Medien, Consent, strukturierte Inhalte und Suche wurden bereits modernisiert. Editorupdate und zentrale Felder verbessern; keine rohe HTML-Durchreichung als Ersatz für Block-/Sanitizerregeln. |
| Administration | `DEEC_Controller_AdminAction`, Admin-Listen/Formen, `admin/shop`, Systemupdates | Konfiguration und technische Updates haben besondere Berechtigungsgrenzen. Responsive Admin-Shop-Seiten über vorhandene Read-Adapter geprüft. Laufende Updater-/Migrationsarbeiten bleiben außerhalb dieses Implementierungsblocks. |

### Konkreter Tastaturbefund im gemeinsamen Hauptmenü

`application/views/helpers/MainMenu.php:370–374` rendert Dropdownauslöser als nicht fokussierbare `<span>`. Das Untermenü bleibt in `ui.css:2219` unsichtbar und wird über Hover/`:focus-within` eingeblendet. Solange weder Auslöser noch verborgene Kinder Fokus erhalten, hilft `focus-within` einer reinen Tastaturnavigation nicht.

Eine zusätzliche Chromium-Probe der tatsächlich erzeugten synthetischen Kontaktseite bestätigte bei 390 und 1280 Pixeln für sechs Menügruppen: `tabIndex=-1`, `focus()` setzt den Fokus nicht, Untermenü bleibt `display:none`. In dieser statischen HTML/CSS-Probe wurden alle Skripte entfernt, um keine Geschäftsaktion auszulösen; das aktive Menü erhält auch im untersuchten JavaScript keinen entsprechenden modernen Toggle-Handler. Der alte `renderMobileDrawer()` wird aktuell nicht aufgerufen und ist deshalb kein vorhandener funktionierender Ersatz.

P2-Folgeaufgabe: gemeinsame semantische Buttons mit `aria-expanded/aria-controls`, Tastatur-/Touch-Toggle, Escape und klarer Fokusführung; Desktop und Mobil gemeinsam testen. Die reine Zugabe von `tabindex` würde nur einen Teil des Bedienvertrags abdecken. Die neue Menüinteraktion wurde nicht im Audit nebenbei eingeführt.

Die betrachteten Kontakt-Screenshots zeigen auf 390 Pixeln außerdem einen hohen Kopfbereich durch Logo, Benutzerdatum und mehrzeilige Navigation. Das ist kein nachgewiesener Seitenüberlauf, aber eine nachvollziehbare Einschränkung des sichtbaren Arbeitsbereichs. Gemeinsames Header-/Navigationslayout ist der Ansatzpunkt. Ein neuer CSS-Frameworkwechsel löst das nicht automatisch.

### Detailanalyse der Route shops/order

Die Listenansicht nutzt `buildListView()` und `DEEC_List_Query`, statt einen parallelen Tabellenmechanismus einzuführen. `Order::listConfig()` legt Suchfelder, erlaubte Sortierungen und Filter fest; `filterStatus()` bindet Werte und kennt „open“ sowie unbekannte historische Zustände. Die Übersicht führt Statuszahlen und den tatsächlichen Datenmandanten auf. „Offen“ umfasst `new/in_progress/transferred` und darf nicht auf „neu“ reduziert werden.

Die Detailansicht rendert gespeicherte Bestellwerte, Positionen, Adressen, Versand/Steuern/Zahlung und eine ausdrücklich zu bestätigende Kontaktwahl. Textwerte werden escaped; Tabellen haben Überschriften, Scrollregion und Beschriftung. Statusänderung und ERP-Übernahme sind explizite POST-Formulare mit `data-autosave="false"`, eigenem CSRF-Token und Ladefeedback. `mutate():72` kontrolliert Token und erlaubte Eingabeschlüssel. `OrderWorkflow` prüft Rechte/Eigentümer, reserviert den Datensatz in einer Transaktion und verhindert doppelte Übernahmen. Das DbTable-Update erlaubt nur definierte Workflowfelder, keine beliebige Snapshot-/Betragsänderung.

Die isolierte Checkout-Suite prüfte diese Route einschließlich Suche/Filter, Token-/Rechteabwehr und responsivem Browserablauf bei 320, 390 und 1280 Pixeln: **296 Order-HTTP-/Browserprüfungen erfolgreich**, zusätzlich Persistenz-/Parallelitätsprüfungen. Diese Prüfungen verwenden synthetische Bestellungen und echte Controller-/Workflowlogik.

Verbesserungspotenzial: sehr lange Bestelldetails über gemeinsame Abschnitte besser navigierbar machen, Status-/Mailnachweise konsistent sichtbar halten und die Suche über `o.snapshot` bei großen Beständen messen. `LIKE` über Snapshotinhalt lässt sich nicht mit einem beliebigen zusätzlichen Index automatisch beschleunigen. Keine Bestellbeträge neu berechnen, keine nicht idempotente Mailwiederholung ergänzen und keine Kontaktvorauswahl heimlich als bestätigte Zuordnung übernehmen. Die bisherige C3-/Go-live-Dokumentation bleibt maßgeblich.

## Performance mit überprüfbaren Grenzen

### Ressourcen

Ein normales authentifiziertes ERP-Layout lädt ohne seitenspezifische Helper **14 lokale JavaScriptdateien und 3 CSS-Dateien**; darin ist ein `de-DE`-Locale und der Kalenderreminder enthalten. Statische Dateigrößen nach der Einzeichenkorrektur: **564.974 Byte roh**, **153.469 Byte mit einzelnem gzip Level 9**. Das ist eine reproduzierbare Transfergrößen-Näherung ohne Header, Bilder, Cachehit, TinyMCE oder weitere Helper, keine gemessene Benutzerladezeit.

| Bestandteil | Roh | Separates gzip | Folgerung |
| --- | ---: | ---: | --- |
| `global.js` | 151.565 B | 34.672 B | Aufteilung nur nach Initialisierungs-/Abhängigkeitsvertrag, nicht allein wegen Zeilenzahl. |
| Leaflet JS + CSS | 162.358 B | 45.956 B | Rund 30 % der hier betrachteten komprimierten Grundlast; nur die Kontaktkarte verwendet `L`. Kontextgebundenes Laden ist der am besten belegte Assetkandidat. |
| Datejs | 33.223 B | 8.736 B | Entfernung nach Datums-/Plugintest könnte einen weiteren Request und globale APIänderungen sparen. |
| `contacts.js` | 14.198 B | 3.646 B | Global geladen, überwiegend kontaktbezogene Delegation. Umfang kleiner; zuerst Routing-/Popupabhängigkeiten prüfen. |
| `ui.css` | 59.628 B | 10.673 B | Bereits zentrale eigene Oberfläche. Kein belegter Nutzen eines zusätzlichen CSS-Frameworks. |

Das aktuelle Apache-Testsetup maß für das vor der Einzeichenkorrektur 151.566 Byte große `global.js` **32.655 Byte Brotli** und für `ui.css` 10.764 Byte gzip. Diese Werte sind wegen Server-/Kompressionseinstellungen nicht mit der obigen Einzeldatei-gzip-Simulation gleichzusetzen.

`.htaccess` unterstützt Brotli/gzip und unterscheidet revalidierte unversionierte Assets von versionierten Assets mit `v=<12 Hexzeichen>` und Immutable-Cache. Das öffentliche Layout berechnet solche Versionen für eigene CSS/JS/Themes. ERP-Layouts haben diese Versionsparameter bisher nicht; sie benötigen Revalidierung, erhalten aber nicht auf jedem Request zwingend einen vollen Transfer. Öffentliches HTML, private Daten und Dokumente dürfen nicht in ein globales Public-Cachekonzept geraten. Die HTTP-Regressionssuite prüfte Cache-/Kompressionsverhalten erneut.

Die mehreren gespeicherten Min-/Quell-/Demoversionen bedeuten Repository-/Wartungslast, nicht automatisch doppelte Browserübertragung. Auf den untersuchten regulären Seiten wurde kein doppelter jQuery-Core-Load im gleichen Dokument nachgewiesen. Manager-Popups besitzen eigene Dokumente und eigene Requests.

### Ajax, DOM und Datenzugriff

Synchrone Bearbeitung kann mindestens die Netz-/Serverwartezeit im Hauptthread blockieren. Dafür sind konkrete Stellen belegt; eine Millisekundenersparnis ohne Umstellungsmessung wird nicht behauptet. Suche hat bereits Debounce, Abort und Revisionsschutz. Ein zweites solches System einzuführen wäre unnötig.

TextChange führt pro gebundenem Feld Timer und mehrere Events; das und die Kombination von Input-/Change-/Editorpfaden verdienen einen Ereigniszähler mit realen Interaktionen. Es wurde kein allgemeines Speicherleck und kein allgemeines doppeltes Speichern bei jedem Tastendruck nachgewiesen. Ein tatsächlicher kleiner Eventfehler wurde dagegen korrigiert: `blur, change` erkannte den normalen Blur nicht.

Der Kontaktkarten-Stresstest lieferte auf der isolierten Testmaschine für **5.248 synthetische Kontakte**, **575 Gruppen**, **74.346 Antwortbytes** insgesamt **0,36 Sekunden einschließlich EXPLAIN**. Das ist ein einzelner Fixturelauf, kein Produktions-SLA und keine Statistik mehrerer Wiederholungen. Der Plan zeigt teilweise vollständige Scans; eine zusätzliche Index-/Batchentscheidung braucht reale synthetische Skalierungsreihen und getrennte Abfragezeiten. Keine SQL-Änderung wurde vorgenommen.

Weitere statisch nachvollziehbare Kandidaten sind `Items_ItemController::buildEditViewModel()` mit Lager-/Variantenabfragen je Eintrag und `DEEC_PriceRule::usePriceRulesOnPositions()` mit Nachladen je Hauptposition. Für diese Pfade wurden keine separaten SQL-Zeitmessungen erhoben. Zuerst Queryzahl und Datenmenge für z. B. 10/100/1.000 Positionen in isolierten Fixtures messen; erst danach bestehende Batch-APIs nutzen oder begrenzt ergänzen. Große Listen müssen serverseitiges Paging behalten; ein ungeprüftes „alle“-Limit oder Browser-Virtualisierung ist keine Standardlösung.

## Priorisierter Modernisierungsplan

Die folgenden Punkte sind konkrete Folgeaufträge. Größere Bibliotheks-, Architektur- und Geschäftslogikänderungen wurden in diesem Audit nicht ausgeführt. Aufwand umfasst Umsetzung und gezielte Regressionen, aber keine betriebliche Freigabe. Gemeinsame Aufwände überschneiden sich; die Zeilen sind nicht blind zu addieren.

| Priorität und Block | Komponente und konkrete Stelle | Technisches und geschäftliches Risiko | Maßnahme, Abhängigkeit und erwarteter Nutzen | Aufwand und erforderliche Abnahme |
| --- | --- | --- | --- | --- |
| **P0 bei bestätigter Zielbetroffenheit** | Ziel-SAPI, Bibliotheks-Angriffspfad, Deploymentregeln | Ein nachgewiesener ausnutzbarer RCE-/Mandantenbypass wäre ein unmittelbarer Betriebsblocker. Ein solcher neuer Pfad wurde hier nicht bestätigt. | Bei einer freigegebenen Zielprüfung zuerst Paket-Backports, tatsächliche Einbindungen und Schutzregeln nachweisen; dann konkrete kritische Lücke separat schließen. Keine hypothetischen Ausfälle als bewiesen behandeln. | Fallabhängig; unerlaubte/mandantenfremde Negativfälle plus erlaubte Altworkflows. Keine Produktionsänderung im Audit. |
| **P1 A Sicherheitsstand Backend** | Zend `Version.php:35`, `Select::order/group`; `DEEC_List_Ordering` | Alter Sicherheitsstand trotz Anwendungs-Allowlist; neue Forkregeln können feste SQL-Funktionen brechen. | Kontrolliertes Update auf aktuellen passenden Forkstand mit Sicherheitsfix ab 1.27.2, lokale Vendoranpassungen vorher vergleichen. Nutzt bestehende Architektur. | **3–6 PT**; SQL-Ausdrücke, Sortierung/Gruppierung, Listen, Suche, Tenant-/Parentfreigaben, Login/Session, Installer/Updater. |
| **P1 B E-Mail Paket** | PHPMailer 6.12.0, `DEEC_Email::sendMessage`/SMTP-Aufbau | Bekannte neue Header-/Transportprobleme; fehlerhaftes Update könnte Empfänger-/Versandsperren umgehen oder Dopplungen verursachen. | Mindestens 7.4.0 kontrolliert integrieren; vorhandenen Envelope-/Suppression-Vertrag erhalten. Unabhängig von A möglich. | **2–4 PT**; SMTP-Fake, alle Empfängerfelder, Anhänge/Sonderzeichen, Kalender, Kampagnen, Marketing-Sperren, unklare Annahme, keine echten Mails. |
| **P1 C Editor** | `views/helpers/TinyMCE.php:17` | Altes XSS-/Browserrisiko und komplexes Speichern von HTML. | Unterstütztes 8.x bzw. geprüfte Alternative, Lizenzentscheidung vor Implementierung; Plugins/Locales/ReadOnly/Savepfad erhalten. | **3–6 PT**; Paste/Code/Links, Serverfilter, erfolglose Saves und Dirty-State, Kontakte/Artikel/CMS/Belege/PDF/Email. |
| **P1 D ERP jQuery und Plugins** | `layout.phtml:50`, `plain.phtml:41`, alte APIstellen oben | 1.x-Schwachstellen; direkter 4.x-Wechsel scheitert bereits im Smoke. | Nach Stabilisierung der vorhandenen roten Tests 3.7.1 + Diagnose, dann ohne Migrate; anschließend Pluginbereinigung und 4.1.x. Keine Slim-Version wegen Ajax/Effects. | **6–12 PT** einschließlich Überschneidungen der Pluginblöcke; Auth, Auto-Save, Inline/Positionen, Suche, dynamische Views, Modals, Sortieren, Upload, Editor, Plain-Selektoren, Browserkonsole. |
| **P1 E Filemanager** | Beide `dialog.php:345–407`, `MediaController::managerAction` | Ungepinntes externes JavaScript und archiviertes großes Paket im authentifizierten Dateikontext. | Funktionsinventar und Herkunft, dann feste minimale Assets/bedarfsweise Loads; später Paketablösung mit erhaltenen Security-Gates. Hängt mit D zusammen. | **5–10 PT**; Gast/readOnly/admin/Parent/Wechsel, CSRF, Traversal/Symlink/Extension, Multipart, Thumbnails, Dateiauswahl, Download/Löschen/Umbenennen. |
| **P1 F Einheitliche Schreibschutzgrenze** | `DEEC_Controller_Action::editAction`, `pin/lock/unlock/keepalive`, `global.js:58` | Fehlender gemeinsamer CSRF-/Methodenvertrag, mögliche zustandsändernde GETs. | Zentrale serverseitige Token-/Methodenprüfung mit passendem Clientvertrag, modulweise einführen. Bestehende Spezialtokens nicht versehentlich außer Kraft setzen. | **4–7 PT**; normale/Ajax-Forms, fremde/fehlende Tokens, Same-Site, Methoden, Sessionwechsel, parallele Tabs, Popup, alte Defaults, Dokumentfinalschutz. |
| **P1 G PDF Sicherheit und Erhalt** | `DEEC_Pdf.php:501,652`, TCPDF-Konfiguration | Ungewartete Engine, ressourcenabhängige Risiken; Austausch kann historische Aussage-/Layoutqualität beschädigen. | Ressourcenpfade/HTMLgrenzen zuerst prüfen; `tc-lib-pdf` bzw. Brücke mit bestehenden Payload-/Archiv-APIs evaluieren. Historische Originale unverändert. | **8–15 PT**; Angebots-/Rechnungs-/Einkaufs-/Prozesslayouts, Fonts/Bilder/Unicode, Steuer/Rundung/Umbruch, Archivhashes, Finalschutz und Mailanhänge. |
| **P1 H Laufzeit und Installer** | `install/config/config.php:15`, `requirements.php`, Composerplattform | Installer akzeptiert scheinbar nicht lauffähige Systeme; neue PHP-Minors nicht verifiziert. | Anforderungen aus tatsächlich benötigten APIs/Extensions korrigieren, CLI/Web-SAPI unterscheiden; isolierte 8.4-/8.5-/8.6-Matrix, zunächst pChart-GD prüfen. Keine Appversionsänderung. | **2–4 PT**; fehlende Extension, 32 Bit, alte PHP-Version, Fresh-Install und historische Upgrades in isolierten DBs, E_ALL, PDF/Import/Manager. |
| **P2 I Speichern ohne UI-Blockade** | `global.js:1209,1662,1894`, `TinyMCE.php:74` | Hauptthreadblockade, fragile direkte Rückgabeverträge. | Nach D/F genau einen Bearbeitungspfad auf datensatzbezogene Queue/Promise umstellen, danach Positionen/Editor. Nicht alle Requests gleichzeitig ändern. | **4–8 PT**; Reihenfolge, schnelles Tippen/Tabben, veraltete Antwort, Fehler/Retry, Sperren, finales Dokument, Dirty-State, Navigation und Sessionablauf. |
| **P2 J Navigation und gemeinsame UI** | `MainMenu.php:370`, `ui.css:2219`, gemeinsame Form-/Listenrenderer | Bestätigte nicht fokussierbare Menügruppen; hoher mobiler Kopfbereich; wechselnde Alt-/Neuzustände. | Semantische zentrale Toggle-/Fokuslogik, kompakter gemeinsamer Header, konsistente Status-/Fehlermeldungen. Kein zweites CSS-System. | **2–4 PT**; Tab/Shift-Tab/Enter/Space/Escape, Touch, 320/390/768/1280, Zoom, lange DE/EN-Texte, ReadOnly, Screenreaderprüfung. |
| **P2 K Ressourcen und Altbestand** | `layout.phtml:32,58–62`, ungenutzte Bibliotheksbäume | Zusätzliche Grundlast, nicht nachverfolgbare Altpakete; unbedachtes Löschen kann versteckte Aufrufer treffen. | Leaflet nur bei Karten; Datejs zunächst testweise entfernen; danach CKEditor/miniCSS/jQuery-UI-/Editable-/Demo-Altbestände nach vollständiger Freigabe entfernen. Assetversionsvertrag zentral ergänzen. | **1–3 PT**; Kontaktkarte, Datum/Filter/Locales, Plain/Popup, CMS/Shop, Root-/Unterpfad, Cacheinvalidation und Requestinventar. |
| **P2 L Datenlast** | `ItemController.php:23`, `PriceRule.php:35`, Order-Snapshotsuche | Potenzielle N+1-/Vollscanlast bei großen Beständen, bisher nur teilweise gemessen. | Synthetische Skalierungsreihe und Queryzähler; Batchmöglichkeiten vorhandener Models nutzen. SQL-Indizes nur nach getrennt freigegebenem Migrationsauftrag. | **2–4 PT Analyse + begrenzter Fix**; 10/100/1.000 fachliche Zeilen, identische Werte, Tenantfälle, SQL-Plan und Render-/DOMzeit. |
| **P2 M Öffentliche Abhängigkeiten und CSP** | `site.phtml:50,179–180`, `SecurityHeaders.php:22` | Bootstrap 4 EOL, parallele Legacy-JS-Kontexte; strenge CSP würde aktuell Funktionen blockieren. | Öffentlichen Bootstrap-5-/jQuery-4-Schritt getrennt vom ERP testen. Anschließend CSP Report-Only und definierte externe Quellen, Inline-Events zentral ablösen. | **4–8 PT öffentliches Frontend**, **2–4 PT CSP**; Navigation/Consent/Search/Cart/Checkout, Modals, Formfehler, Mobil, verschiedene Themes, Trackingzustimmung, keine unerwarteten externen Calls. |
| **P2 N Verlässliche Tests und Inventarpflege** | `tests/security/{notifications,list-ordering}.php`, `tests/ui/notifications.*`, manuelle Vendorbäume | Bestehende rote Tests und unvollständige Releaseprovenienz erschweren jede Freigabe. | Unterliegenden Vertrags-/Fixturefehler klären, Tests nicht nur auf Grün umschreiben. Gültige Vendor-Snapshots und periodische Advisory-Prüfung in bestehende Werkzeuge integrieren. | **1–3 PT**; rote Fälle reproduzieren, Sollverhalten fachlich belegen, Lock-/Vendorabgleich und unveränderte Negativtests. |
| **P3 O Zend Entkopplung** | Form/Display/Query/Controllergrenzen oben | Gleichzeitiger Austausch zentraler Schichten würde Mandanten-/Dokumentregeln gefährden. | Nach A–N fachlich kleine Formblöcke, dann Locale/Query, zuletzt HTTP/Registry/Session. Monolith und öffentliche Interfaces erhalten. TypeScript/ES-Module nur bei konkret belegtem Nutzen. | **Je Modul 2–5 PT**; eigenes Angebot je Abschnitt. Dieselben fachlichen Kontrakttests, keine pauschale Rewrite-Schätzung. |

Sinnvolle testbare Lieferfolge: **N als Testgrundlage**, parallel **A und B**, anschließend **C/D/E** in getrennten Einbindungskontexten und **F** mit eigenen Sicherheitstests. **G/H** als eigene Kompatibilitätsblöcke früh vorbereiten. **I/J/K/L/M** danach nach messbarem Nutzen, **O** fortlaufend innerhalb fachlicher Arbeiten. Für jede Lieferung gilt ein lokaler Review-/Testabschluss; Betriebsfreigaben und Push bleiben getrennt.

### Bewusst beibehalten

Beibehalten werden modularer Monolith, servergerenderte Views, ZF1-Future-Brücke bis zu ihrer schrittweisen Ablösung, DEEC-Form-/Listen-/Filter-/Display-Verträge, serverseitige Berechnung und Dokumentarchive, transaktionale Shop-Workflows, legitime Elternfreigaben, Benutzerrechte getrennt von Features, bestehende Übersetzungskataloge, die zentrale Mail-/Suppression-Strecke und Leaflet 1.9.4. Ebenso bleibt M1/M2G das einzige Migrationssystem. Kein paralleler Updater, keine neue ORM-Schicht und kein pauschaler Wechsel auf React/Laravel/Symfony/Laminas.

## Direkt umgesetzte Verbesserungen

1. **Zahlenformatierung beim Verlassen eines Feldes repariert.** In `js/global.js:900` wurde `blur, change` zu `blur change` korrigiert. jQuery trennt Eventnamen mit Leerzeichen; das Komma gehörte vorher fälschlich zum Eventnamen. `tests/ui/number-formatting.py` lädt die echte globale Datei und echte Plugins und prüft deutsche/englische Formate, zwei normale bzw. vier Positions-Nachkommastellen sowie das Ausbleiben von Geschäftsrequests. Der erste Lauf scheiterte am unveränderten Code; nach der Korrektur bestanden zehn Prüfungen. Lokaler Commit: **`f6a932f6` — `fix numeric field blur formatting`**.
2. **README dem verifizierten Entwicklungsstand angepasst.** Falsche PHP-/DB-Anforderungen und Credits korrigiert, Composer-/SAPI-Prüfung und noch falschen Installercheck ausdrücklich beschrieben. Nicht belegbare Bibliotheksversionen als unbekannt markiert. Keine Versionsnummer der Anwendung geändert.
3. **Audit mit überprüfbaren Anlagen abgelegt.** Dieser Bericht, Asset-Aufrufstellen und maschinenlesbare Versions-/Test-/Messnachweise sind neue lokale Repository-Dokumentation. Der bisherige große Modernisierungsbericht wurde nicht umgeschrieben.

Eigene geänderte Dateien: `js/global.js`, `tests/ui/number-formatting.py`, `README.md`, `docs/architecture-audit-2026-12.md`, `docs/architecture-audit-assets.tsv`, `docs/architecture-audit-evidence.json`. Separater lokaler Dokumentationscommit: **`document architecture audit and modernization plan`**; sein endgültiger Hash steht im Abschlussbericht der Sitzung. Die während des Audits anderweitig entstandene Migration-/Update-Arbeit, inzwischen in `9a4be649`, ist kein Audit-Commit und wurde nicht von diesem Auftrag editiert oder in dessen Commit aufgenommen.

## Tatsächlich ausgeführte Prüfungen

Die folgenden Ergebnisse beziehen sich auf die hier ausgeführten Läufe, nicht nur auf historische Prüfberichte. Rohlogs und experimentelle Skripte liegen unter `/tmp/dewawi-architecture-audit/`; wichtige Ergebnisse sind zusätzlich im versionierten JSON-Nachweis erhalten. Aussagenzahlen enthalten teils von mehreren Runnern wiederverwendete Tests und dürfen nicht zu einer eindeutigen Gesamtabdeckung addiert werden.

| Prüfung und tatsächlicher Aufruf | Ergebnis |
| --- | --- |
| `php -l` über `application/`, `library/DEEC/`, `install/` | **1.106 Dateien ohne Syntaxfehler** auf PHP 8.3.6. Keine Aussage für andere PHP-Minors oder jeden Drittanbieterbaum. |
| Composer `validate --no-check-publish` | **PASS**, Root-Manifest gültig. |
| Composer `check-platform-reqs --lock` | **PASS**, alle gelockten PHP-/64-Bit-/Extensionanforderungen auf CLI erfüllt. |
| Composer `audit --locked --format=json` | **PASS**, keine Advisories/abandoned-Pakete für die sieben Lockpakete. Manuell eingebundene Bibliotheken fehlen in diesem Ergebnis. |
| Packagist Advisory API, zusätzlich für Zend-Fork/TCPDF/PHPMailer | Lesend abgerufen, Versionsbereiche und Upstreamreleases ausgewertet; keine Paketauflösung/-änderung. |
| `php tests/security/permissions.php`, `tenant-access.php`, `client-switch.php`, `bootstrap-auth.php` | **PASS**: 453 / 269 / 53 / 29 Prüfungen. Erwartete `NO_PERMIT`-Logs stammen aus Negativfällen. |
| `php tests/security/form-input-validation.php`, `document-edits.php`, `attachments.php`, `smtp-routing.php`, `quote-email.php`, `user-profile.php`, `profile-save.php` | **PASS**, darunter 20 Eingabe-, 7.422 Belegänderungs-, 273 Anhang-, 15 SMTP-, 364 Quote-Mail-, 126 Benutzer- und 100 Profilsave-Prüfungen. Attachmentrunner führt zusätzlich Quote-Mailtests aus. |
| `python3 tests/security/session-http.py` | **PASS**, 25 Session-/Login-/Cookie-/Logoutfälle auf isoliertem HTTP-Server. |
| `python3 tests/security/configuration-http.py` | **PASS**, 9.422 Apache-Fälle, 4.401 inventarisierte PHP-/Includedateien, Manager-CSRF, Upload-ARIA und Cache-/Kompressionsprüfungen. |
| `python3 tests/security/attachment-http.py` | **PASS**, privater statischer Bypass blockiert, native Multipartuploads, Rechte/Objekt/Tenant, Traversal/Symlink/Cache und öffentliche Medien. |
| `python3 -B tests/admin/update-worker.py --configuration-only` | **PASS**, 22 Entry-Point-/Konfigurations- und 152 Fehlerbehandlungsfälle auf eigener DB/HTTP-Fixture. |
| `python3 tests/security/shop-checkout-db.py` | **PASS**, eigene MariaDB ohne Netzwerk: Cart/Checkout/Bestellungen/Versand/Steuern/Zahlung/Replay/Parallelität. Darin 130 Bestellpersistenz-, 296 Order-HTTP-/Browser- und 154 Checkout-Browserprüfungen; weitere Teilzahlen stehen im JSON-/Rohlog. Kein externer SMTP-Versand. |
| `python3 -B tests/security/email-suppression.py` | **PASS**, 86 synthetische Schutz-/Versandannahmefälle und Chromium bei 320/1024 Pixeln. |
| `python3 -B tests/contacts/map.py` | **PASS**, 45 DB-, 20 HTTP- und 44 Chromium-Prüfungen plus Paging/Count und Stresslauf. Externe Kartenressourcen im Browser blockiert. |
| `php tests/site/cms-structure.php`, `legacy-content.php`, `technical-baseline.php`, `search.php` | **PASS**, 200 / 35 / 132 / 168 Prüfungen. |
| `python3 -B tests/site/frontend-assets-http.py` | **PASS**, 79 Chromium-Prüfungen zu gepinnten CDN-Assets/SRI, Navigation, Komponenten, Ajax und Responsive-Verhalten. |
| `php tests/documents/calculation.php`, `e-invoice.php`, `lifecycle.php`, `pdf.php`, `pdf-totals.php`, `position-read.php` | **PASS**, 742 / 371 / 879 / 208 / 244 / 244 Prüfungen. Berechnung, Archiv-/Finalschutz und Tenantgrenzen in den geprüften Fixtures erhalten. |
| `php tests/items/product-excel-parser.php` | **PASS**, 76 Format-/Mapping-/Formel-/Securityprüfungen mit gelockter PhpSpreadsheet-Version. Kein vollständiger neuer Excel-DB-/HTTP-Akzeptanzlauf. |
| `php tests/ui/buttons.php` | **PASS**, 165 Präsentations-/Übersetzungs-/Rechteprüfungen. |
| `python3 -B tests/ui/button-page-integration.py --dashboard --output /tmp/dewawi-architecture-audit/dashboard` | **PASS**, 812 originale MVC-/HTTP-Seitenprüfungen mit synthetischem Adapter, DE/EN, 320/390/768/1280 und Rollenvarianten. |
| `python3 -B tests/ui/button-page-integration.py --output /tmp/dewawi-architecture-audit/pages` | **PASS**, 852 Prüfungen für Kontakte, Artikel, Auswahlfenster, Tasks, Angebote, Root-/Unterpfad und dynamische Aktionen. |
| `python3 -B tests/ui/button-release-audit.py --standard-areas --output /tmp/dewawi-architecture-audit/standard-areas` | **PASS**, 1.606 Chromiumprüfungen in 72 Profilen für Prozesse, Preisregeln und Admin-Shop. Der Runner verwendet ausdrücklich auch historische Formularfixtures; keine vollständige Freigabe sämtlicher aktueller Formulare. |
| `python3 -B tests/ui/number-formatting.py` | Vor Fix **FAIL** am Blur-Fall; nach Fix **PASS**, zehn Locale-/Präzisions-/Event-/Requestprüfungen. |
| Isolierte jQuery-1.12.4-/3.7.1-/4.1.0-Probe | Kleine echte Core-/Plugin-/Global-Smokes: 1.x und 3.7.1 in diesen Fällen OK; 4.1.0 reproduziert Cookie-/Trim-TypeErrors. Kein Paket im Projekt ersetzt. |
| Zusatzprobe Hauptmenü, CSS-/HTML-Snapshot | Bei 390/1280 sechs nicht fokussierbare Dropdownauslöser bestätigt; Screenshots visuell angesehen. Skripte aus diesem Snapshot entfernt, kein vollständiges Navigation-E2E. |
| pChart Polygon-/PNG-Smoke auf PHP 8.3 | Rendering gelingt; **Deprecation** in `pDraw.php:265` bestätigt. Keine Behauptung einer vollständigen Chartfreigabe. |
| E_DEPRECATED-Instrumentierung für Formularvalidierung/Berechnung | Beide vorhandenen Tests erfolgreich, keine Deprecation aufgezeichnet. Andere Pfade weiterhin offen. |
| Python-Syntaxprüfung neuer Test, JSON-/TSV-/Dokumentlinkprüfung, eigener Diffcheck | Vor Dokumentationscommit geprüft; keine neue PHP-Datei geändert. |

### Bereits vorher fehlgeschlagene Tests und korrigierte Testaufrufe

- `php tests/security/notifications.php` scheiterte **vor der ersten Audit-Codeänderung** in Zeile 101 mit `de_DE: incomplete browser translations`. Der Test erwartet exakt 79 Übersetzungen. Ob eine wirkliche Lücke oder ein überholter Katalogvertrag vorliegt, wurde nicht durch bloßes Ändern der Zahl entschieden.
- `php tests/security/list-ordering.php` scheiterte ebenfalls vorher: fehlende `Application_Model_DbTable_Permission` aus dem neuen Shop-Order-Aufruf in der Fixture (`DEEC/Permission.php:309`). Das ist keine erfolgreiche aktuelle Sorting-Komplettregression. Neuere Order-HTTP-Tests bestanden unabhängig davon.
- `python3 tests/ui/notifications.py` lief nach Freigabe des Browserstarts, scheiterte aber schon vor der Änderung an vier Fällen `Inline correction lost synchronous return/display/unlock ordering`. Der vorhandene Test erwartet bei Positionset-Korrektur einen zusätzlichen Unlock-Aufruf (`notifications.html:815`). Die zugrunde liegende Vertragsabweichung bleibt offen; der neue Zahlenhandler wurde nicht dafür verantwortlich gemacht und der Test nicht passend umgeschrieben.
- Der erste direkte Aufruf von `error-handling-http.py` wurde vom Harness abgebrochen, weil `DEWAWI_CONFIGURATION_SOCKET` fehlte. Über `update-worker.py --configuration-only` lief er anschließend erfolgreich gegen die isolierte Datenbank.
- Direkter Aufruf von `email-suppression.php` ohne isolierte Fixture endete mit Guard-Code 2; `map.php` beendete sich ohne Testumgebung im Bootstrap. Diese Aufrufe gelten **nicht** als ausgeführte erfolgreiche Tests. Beide wurden anschließend über ihre Python-Harnesses vollständig geprüft.
- `standard-area-browser.py` ist nur ein importiertes Hilfsmodul; sein direkter Exit 0 war keine Testausführung. Der tatsächliche Aufruf über `button-release-audit.py --standard-areas` bestand anschließend.
- Die ersten HTTP-/Chromium-/MariaDB-Starts scheiterten an der Socketbeschränkung der Sandbox. Die oben genannten erfolgreichen Läufe erfolgten anschließend außerhalb dieser Beschränkung mit denselben temporären Fixtures. Keine Abschwächung von Anwendungsschutz oder Produktivserveränderung.

### Nicht geprüfte Bereiche

Keine produktive SAPI-/Proxy-/Backup-/Deploymentfreigabe; kein Browserdurchlauf mit Kundenkonten; keine neue Firefox-/WebKit-/Screenreaderprüfung; keine vollständige Penetrationsprüfung aller optionalen Module, historischen HTML-Inhalte oder eingebetteten Vendor-Untermodule. Keine echten eBay-/OpenCart-/FTP-/Geoapify-/Zahlungs-/SMTP-Schreibaufrufe, keine komplette manuelle Manager-Bildeditorprüfung gegen alle CDNs. PHP 8.4/8.5/8.6 und MySQL 8 wurden nicht ausgeführt. Die vollständige Installations-/Migrationssuite wurde im Audit nicht erneut durchgeführt, da keine Schema-/Runneränderung zu diesem Auftrag gehört. Die vorhandenen UI-Tests mit Read-Adaptern beweisen ihre synthetischen Interaktionen, keine allgemeine Fehlerfreiheit sämtlicher Geschäftsprozesse.

## Abschluss und manuelle Folgeschritte

Der einzeilige JavaScriptfix und die Dokumentationskorrekturen ändern weder Datenbankschema noch Anwendungsversion, Routen oder gespeicherte Belegwerte. Für diese Änderungen ist keine SQL-Migration erforderlich. Bestehende Installationen, Produktivdienste und Kundendaten bleiben außerhalb des Auftrags.

Die offenen Sicherheits-/Kompatibilitätsblöcke A–H sollten als einzelne konkrete Implementierungsaufträge freigegeben werden. Zuvor insbesondere die roten Baseline-Tests klären, beim Vendorvergleich lokale Anpassungen erhalten und den tatsächlichen Betriebspaketstand einschließlich Backports festhalten. Bibliotheken mit unbekanntem Snapshot und die dynamischen Manager-CDNs brauchen belastbare Provenienz.

Größere Paketwechsel, Dateimanager-/Editorablösung, neue CSRF-Grenzen, Menüinteraktion, Async-Umbau, Framework-/Buildwechsel, Datenbankindizes und Integrationsreparaturen wurden bewusst nicht nebenbei umgesetzt: Sie betreffen zentrale oder bislang nicht vollständig getestete Verträge. Es wurden keine Tags, Releases, Deployments oder Pushes vorgenommen. **Kein Push durchgeführt.**

## Phase 1 Abschluss am 05.12.2026

Implementierungsbasis: `69526ad0`. ZF1 Future wurde von **1.23.5 auf 1.28.0**, PHPMailer von **6.12.0 auf 7.4.1** aktualisiert. Anwendungsversion **1.1.8**, Anwendungscode einschließlich `DEEC_Email`, Geschäftsprozesse, JavaScript, Composer-Lock und SQL-Schema bleiben unverändert. Die historische Audit-Baseline oben wurde nicht nachträglich grün geschrieben. Quellen, Prüfsummen, Dateimengen, Laufprotokolle und Ergebnisse sind zusätzlich im Feld `phase1` des [Nachweises](architecture-audit-evidence.json) dokumentiert.

### Distribution und Kompatibilität

| Bibliothek | Offizielle Quelle | SHA256 des bezogenen Archivs |
| --- | --- | --- |
| ZF1 Future 1.28.0 | [Release](https://github.com/Shardj/zf1-future/releases/tag/release-1.28.0), [Archiv](https://codeload.github.com/Shardj/zf1-future/tar.gz/refs/tags/release-1.28.0) | `af9649996cb475b3532a3deb12977cd9d1f34c64a6e97ec2b90c0c15a242c38b` |
| PHPMailer 7.4.1 | [Release](https://github.com/PHPMailer/PHPMailer/releases/tag/v7.4.1), [Archiv](https://codeload.github.com/PHPMailer/PHPMailer/tar.gz/refs/tags/v7.4.1) | `f2bf4183e8ad0b6f09ce86918de582dd066c6e02de69be39dfb95646485c6cd8` |

`library/Zend` enthält alle **3.398** Dateien des offiziellen Namespace-Baums sowie die BSD-Lizenz `LICENSE.txt`. Jede Datei wurde bytegenau mit dem entpackten Release verglichen. Die 80 upstreamseitig entfernten Dateien betreffen alte AMF-, Yahoo-, ReCAPTCHA-v1-, GCM-, Cache-/Queue- und ähnliche Komponenten. Klassen-/Pfadverweise und mögliche indirekte Konfigurationen wurden in Anwendung, DEEC, Installer, Sprachen und JavaScript geprüft; kein aktiver Verbraucher wurde gefunden. Der vorhandene `g-recaptcha-response`-Parameterfilter ist kein Aufruf der entfernten v1-Komponente. Keine Archive, Build-/Composer-Dateien des Forks, temporären Dateien oder zusätzlichen Entwicklungswerkzeuge wurden übernommen; `Zend/Test` bleibt Bestandteil des offiziellen Namespace-Baums.

Der alte Zend-Baum hatte gegenüber dem offiziellen 1.23.5-Archiv 46 abweichende Dateien, davon elf mit ausführbaren Unterschieden. Die benötigten Anpassungen für Controller-Kontexte, Route-Defaults, PDO/MySQL, Cookie-SameSite, HTTP-Header, Locale-Math, Session-Reihenfolge und HTTPS-Erkennung sind in 1.28.0 upstream enthalten. Die frühere Session-Interface-Anpassung wird durch die offiziellen kompatiblen SaveHandler-Adapter ersetzt; keine eigene DEEC-Implementierung dieses Interfaces wurde gefunden. Die alte DB2-Limit-Anpassung wurde durch Upstream ersetzt; die Anwendung verwendet MySQL und hat dafür keinen aktiven DB2-Aufrufpfad. Nicht ausführbare PHPDoc-Abweichungen wurden nicht zurückkopiert. Die übernommenen Upstream-Dateien bleiben unverändert, einschließlich vorhandener Upstream-Leerraumabweichungen.

Die strengere SQL-Ausdrucksprüfung bleibt aktiv. Vertrauenswürdige Ausdrücke verwenden weiterhin `Zend_Db_Expr`; `setStringExpressionsAllowed(true)` wurde nicht aktiviert. Der Sortiertest bildet nun den aktuellen Shop-Workflow mit echter Berechtigungsprüfung und gemeinsamem Listenpfad ab. Ein zusätzlicher negativer Berechtigungsfall bleibt verpflichtend.

`library/PHPMailer` enthält unverändert alle sieben offiziellen `src/*.php` und zusätzlich die LGPL-2.1-Lizenz. Die alten sieben Dateien entsprachen bytegenau dem offiziellen 6.12.0-Release. Der manuelle Ladepfad bleibt bestehen, ohne neue Composer-Abhängigkeiten. Relevante 7.x-Änderungen sind statische Sprachmethoden, strengere Header-/Encoding-Prüfung, IDN-/SMTPUTF8- und MIME-Korrekturen sowie STARTTLS-Prüfungen. 7.4.1 korrigiert zusätzlich den Versionsmarker gegenüber 7.4.0. Keine Anwendungssubklasse oder Verwendung der geänderten Sprach-/`msgHTML`-Schnittstellen wurde gefunden; keine DEEC-Adapteränderung war nötig. Zentrale Kontext-/Envelope-Prüfung, Sperrlocks, Mandantenprüfung und Trennung zwischen Marketing und Transaktionen bleiben erhalten.

### Locale-Prüfung

Die tatsächlich ausgelieferten Anwendungssprachen sind **de_DE und en_US**. Für beide wurden Dezimal-/Tausendertrennzeichen, vierstellige Preispräzision, EUR-Format, Datum, Uhrzeit, Roundtrips, Vollformular-/Teilvalidierung und AJAX-Anzeige geprüft. Der Test deaktiviert den Locale-Cache pro Prozess, damit alte CLDR-Daten den Vergleich nicht verdecken. Ein separater Lauf mit dem offiziellen alten Zend-Baum bestätigt die Vergleichswerte.

| Wert | 1.23.5 | 1.28.0 | Auswirkung |
| --- | --- | --- | --- |
| Deutsch, Zahl/EUR | `1.234,5678` / `1.234,56 €` | gleich | keine numerische Änderung |
| Englisch, Zahl/EUR | `1,234.5678` / `€1,234.56` | gleich | keine numerische Änderung |
| Deutsch, kurzes Datum/Uhrzeit | `05.12.26 16:07` | `05.12.26, 16:07` | Darstellungsänderung |
| Englisch, kurze Uhrzeit | `4:07 PM` | `4:07 PM` | U+202F statt normalem Leerzeichen |

Die reale Beleg-Pipeline mit gemischter UI-/Dokumentsprache, Positionsformatierung, Berechnung und TCPDF besteht mit **180 Verkaufs- und 120 Einkaufsprüfungen je PHP-Version**. Sie prüft insbesondere unveränderte Eingangszeilen, historische Belegwerte, Summen, Steuern, Rundungen sowie den erhaltenen UI-/Währungskontext. Ihre ältere Fixture musste den inzwischen vorhandenen Positionset-Helper registrieren; ausschließlich die Abfrage leerer Set-Daten bleibt synthetisch. Weitere 1.204 PDF-Prüfungen decken Positionsets, neun Belegtypen, DE/EN, Preisunterdrückung und Layout ab. Browserprüfung für numerische Blur-/Change-Ereignisse: zehn erfolgreiche Fälle. CSV-/Excel-Prüfungen erfassen unter anderem Dezimalwerte, Vorschau, Wiederholung, Mandanten, Transaktionen und 12.000 Optionszeilen.

**Vorhandene Parsergrenze:** `DEEC_Filter::parseDecimalLocale()` verarbeitet gemischte Punkt-/Kommatrenner unabhängig vom übergebenen Locale nach deutschem Muster. Englisch `1,234.5678` wird dadurch bereits vor Phase 1 als `1.2346` gefiltert. Der DEEC-Code ist bytegleich zur Baseline; das Zend-Update verursacht diesen Fehler nicht. Die neue Locale-Prüfung verwendet für englische Formulare die funktionierende ungruppierte Eingabe `1234.5678` und prüft gruppierte Zahlen getrennt über Zend. Dies ist keine vollständige Freigabe englischer gruppierter Formular-Eingaben. Eine gesonderte Parserkorrektur mit Import-/Auto-Save-Regression und manueller Abnahme bleibt offen; bestehende Regeln wurden hier nicht beiläufig verändert.

### Tests und Baseline-Vergleich

| Prüfung | Ergebnis |
| --- | --- |
| Ursprüngliche gemeinsame Matrix unter PHP 8.3 | 34 Läufe: 31 erfolgreich, drei bekannte Fixturefehler |
| ZF1-Austausch vor Fixturekorrektur | gleiche drei Fehler, keine zusätzliche Abweichung in dieser Matrix |
| Gemeinsame Abschlussmatrix PHP 8.3.6 | **34/34 erfolgreich** |
| Gemeinsame Abschlussmatrix PHP 8.2.36 | abschließend **34/34 erfolgreich**, einschließlich gezielter Nachprüfungen der drei zuerst fehlgeschlagenen Läufe |
| Vollständige Syntaxprüfung | **5.046 PHP-/PHTML-Dateien je Runtime**, einschließlich Root-Einstiegen und installiertem Composer-Vendor; keine Syntaxfehler |
| Zend-Ausdrucksprüfung / Sortierung / Locale | **47 / 810 / 35** erfolgreiche Prüfungen auf beiden Runtimes |
| Benachrichtigungen PHP | **438 + 64 + 24** erfolgreich auf beiden Runtimes |
| Benachrichtigungen Chromium | **2.031** je Breite (1280/390 px), beide PHP-Testumgebungen erfolgreich |
| Echte zentrale Mail-Pipeline mit MariaDB und lokalen SMTP-Diensten | **15 Szenarien je Runtime**, Status-/Envelope-/MIME-/TLS-/Auth-Prüfungen erfolgreich |
| MIME-/Encoding-/STARTTLS-Schutzprüfungen | **26** erfolgreich je Runtime; alter Mailer besteht die neue Schutzprüfung erwartungsgemäß nicht |
| Composer | strikte Validierung und Plattformprüfung auf beiden Runtimes erfolgreich; Lock-Audit: keine gemeldeten Advisories oder aufgegebenen Pakete |

Die 34er-Matrix enthält Login-/Session-HTTP, Autorisierung, Mandanten-/Parent-Child-Freigaben, Formulare, Listen/Sortierung/Suche, CMS, Dateien/Anhänge, Profil, Dokumentbearbeitung/-lebenszyklus/-berechnung/PDF, SMTP-Routing, Werbesperren, Shopbestellungen/Checkout und vollständige ERP-Seiten. Enthalten sind unter anderem 25 Sessionfälle, 9.316 Apache-Konfigurationsfälle und 852 ERP-Seitenprüfungen. Die Werbesperren-Suite besteht mit 86 Fällen und Browserprüfung; sie prüft auch die Synchronisation konkurrierender Versand-/Sperrvorgänge. Die neuen Transporttests verwenden zusätzlich den echten Mailer und die echte zentrale Sperrprüfung: STARTTLS/SMTPS mit gültigen und ungültigen Zertifikaten, Authentifizierung, TO/CC/BCC, IDN/UTF-8, HTML/Text, Reply-To, Anhang-/Bildbytes, Kontextabgleich und negative Versandstatus. Kein Testdienst leitet Nachrichten weiter. Ein Rückvergleich mit 6.12.0 besteht dieselben 15 Transportfälle.

Der erste volle PHP-8.2-Lauf meldete drei Abweichungen: Konfigurations-Unterprozesse ohne PDO, zwei Sperr-Worker ohne geerbte PHP-Konfiguration und einen abgebrochenen Shop-DB-Zugriff. Der ausschließlich unter `/tmp` bereitgestellte PHP-8.2-Runtime exportiert jetzt `PHPRC` auch an direkt über `PHP_BINARY` gestartete Prozesse. Konfigurations- und Sperrfehler sind damit erklärt und behoben; der Shoplauf besteht danach vollständig. Für den anfänglichen Verbindungsabbruch wurde keine eigenständige Codeursache nachgewiesen. Die ebenfalls betroffenen Import-/Positionset-Unterprozesse bestehen mit derselben korrigierten Umgebung. Ursprüngliche Fehlprotokolle bleiben im Nachweis erhalten. PHP-8.2-CLI und dessen eingebauter HTTP-Server wurden tatsächlich ausgeführt; Tests mit festem Apache-PHP-Modul verwenden weiterhin PHP 8.3. Die sechs zuvor mit alten Bibliotheken ausgeführten PHP-8.2-Baseline-Läufe bestanden; eine vollständige alte 34er-Matrix unter 8.2 lag nicht vor.

Die ergänzenden Kontaktprüfungen bestehen mit 26 Import- und 89 Exportfällen je Runtime. Die Exportfixture lud `contacts/common.php` nicht und meldete deshalb zwei vorhandene Übersetzungen als fehlend. Der Fehler wurde auch mit dem alten Zend-Baum reproduziert; korrigiert wurde ausschließlich die Testfixture. Die Attribut-/Produkt-/Excel-Suiten prüfen 105/99/41 Fälle sowie zugehörige Upload-/Browserabläufe; Positionsets zusätzlich 168 MariaDB-Fälle und 522 Unit-Fälle. Die historischen Zwischenfehler dieser ergänzten Fixtures sind von den ursprünglich drei roten Baseline-Tests getrennt dokumentiert.

### Status der drei bekannten Fehler

1. **Sortiertest: behoben.** Veralteter Shop-Adapter ersetzt; echte Workflow-/Listenprüfung einschließlich verbotenem Zugriff, 810 Fälle erfolgreich.
2. **PHP-Benachrichtigungen: behoben.** Tatsächlich 92 statt erwarteter 79 exportierter Übersetzungsschlüssel; beide Kataloge sind vollständig. Fehlende Autoloader-, Helper-, Routen- und Berechtigungsinitialisierung der inzwischen erweiterten Toolbar-Fixture ergänzt. Keine Anwendungsübersetzung und keine Berechtigung wurde abgeschwächt.
3. **Browser-Benachrichtigungen: behoben.** Die Fixture erwartete nach Positionset-Speicherung einen Unlock des Elternbelegs. Der bestehende Geschäftsvertrag schützt Sets über diesen Beleg; ein solcher Unlock ist ausdrücklich ausgeschlossen. Die Prüfung fordert jetzt genau einen synchronen Set-Save, korrekte Anzeige und sauberen Dirty-State. Produktions-JavaScript und Sperrlogik bleiben unverändert.

### Upgrade, Grenzen und lokale Commits

Für eine spätere, vom Benutzer gesteuerte Übernahme sind beide Vendor-Bäume vollständig einschließlich Löschungen und Lizenzdateien zu übertragen; kein bloßes Überkopieren der neueren Dateien über den alten Zend-Baum. Vor Inbetriebnahme den konfigurierten Zend-Locale-/Date-/Currency-Cache erneuern und PHP-OPcache beziehungsweise die zuständigen PHP-Prozesse nach dem üblichen Betriebsverfahren neu laden. Diese Betriebsmaßnahmen wurden hier nicht ausgeführt. Composer-Pakete bleiben auf dem vorhandenen Lock; auf dem Ziel-Web-SAPI Extensions und Plattformanforderungen prüfen. **Keine SQL-Migration und keine Änderung von Anwendungsversion oder Migrationshistorie erforderlich.**

Manuell offen: Abnahme der real eingesetzten DE/EN-Formulare und Beleglayouts, insbesondere englischer gruppierter Zahleneingaben; kundenspezifische SMTP-/TLS-/Authentifizierungskonfiguration, Anhänge, Archiv-/Versandstatus, automatische Benachrichtigungen und Shopbestätigungen in einer freigegebenen Staging-Umgebung prüfen. Es gab keine produktiven Mail-, Integrations- oder Datenbankzugriffe und keine Tests mit Kundendaten. Eine nicht UTF-8-konforme rohe SMTP-Fehlerdiagnose bei abgebrochener TLS-Aushandlung ist sowohl mit 6.12.0 als auch 7.4.1 beobachtet; die Tests bestätigen den negativen Versandstatus, nicht jede nachgelagerte Darstellung solcher Rohdiagnosen.

Die Tests bestätigen die Integration der Bibliotheken im geprüften lokalen Systemstand und die unveränderten Kernverträge. Wegen der bestehenden Parsergrenze, der ausstehenden Betriebsabnahme und der weiterhin offenen übrigen Auditbefunde ist dies **keine uneingeschränkte Produktivfreigabe**. PHP ab 8.4, MySQL 8, externe Provider und die vollständige historische Installations-/Migrationssuite wurden nicht zusätzlich freigegeben; viele vorhandene Regressionen blenden unveränderte Deprecations aus.

Lokale Implementierungs-/Testcommits:

- `1715b1cb` — `update zf1 future to 1.28.0`
- `26615c4e` — `update phpmailer to 7.4.1`
- `2cc4abdb` — `repair notification regression fixtures`
- `f36ce010` — `complete locale document regression fixtures`
- `f96e36d1` — `complete contact csv export fixture`

Dieser Dokumentationsstand wird in einem eigenen lokalen Commit festgehalten. Keine weiteren Modernisierungsphasen begonnen. **Kein Push durchgeführt.**

## Phase 2 Abschluss am 05.12.2026

### Umfang und historische Nachweise

Ausgangspunkt ist Phase 1 bis `853aa8df` mit ZF1 Future 1.28.0, PHPMailer 7.4.1 und jeweils 34/34 erfolgreichen Regressionen auf PHP 8.2.36 und 8.3.6. Diese Versionen, DEWAWI 1.1.8, Composer-Abhängigkeiten und Datenbankschema wurden durch Phase 2 nicht geändert. Die während der Arbeiten unabhängig entstandenen Commits `54012405` und `34fddcc1` betreffen fremde Migrationsarbeiten und gehören nicht zur Phase-2-Implementierung.

Die ursprünglichen 114 Frontend-Einbindungen und drei ergänzten Backend-Marker bleiben vollständig mit SHA256 unter `phase2.asset_baseline_records` in [architecture-audit-evidence.json](architecture-audit-evidence.json) erhalten. [architecture-audit-assets.tsv](architecture-audit-assets.tsv) beschreibt jetzt die tatsächlichen 112 Frontend-Einbindungen plus drei unveränderten Backend-Marker; die Differenz sind zwei entfernte Fabric-Includes. Historische Größen-, Versions- und Testergebnisse außerhalb des neuen `phase2`-Abschnitts wurden nicht überschrieben.

### Abschnitt A: kontrollierte administrative Ressourcen

FileManager und MediaManager verwenden gemeinsam `library/ManagerAssets/`. Von 30 bisherigen CDN-Includes wurden 28 auf lokale Ressourcen umgestellt und zwei redundante Fabric-Includes entfernt. Die bereits lokale ERP-jQuery-Datei wird auch in den Manager-Iframes verwendet. Die Trennung der Iframe-Kontexte bleibt erhalten.

| Ressource | Bisherige Einbindung | Aktuelle Einbindung / Version |
| --- | --- | --- |
| jQuery | code.jquery.com, 1.12.4 | vorhandene `library/jQuery/jquery-1.12.4.min.js`, identische Bytes |
| jQuery UI | code.jquery.com, 1.12.1 | offizielle npm-Distribution 1.12.1; SRI auf deren Distributionsbytes angepasst |
| jPlayer / Blue Monday | cdnjs, JS 2.9.2 / CSS 2.7.1 | dieselben Versionen lokal, einschließlich der drei CSS-Sprites |
| TOAST UI Image Editor | `latest`, JS und CSS | 3.15.3 fest lokal; identisch mit den zum Abrufzeitpunkt ausgelieferten Dateien |
| TOAST Color Picker / Code Snippet | uicdn, 2.2.0 / 1.5.0 | dieselben Versionen lokal |
| Fabric | zusätzlicher cdnjs-Include 1.6.7; Editor enthält 4.6.0 | separater Include entfernt; benötigtes eingebettetes Fabric 4.6.0 bleibt im Editor |
| FileSaver / html5shiv | cdnjs, 1.3.3 / 3.6.2 | dieselben Versionen lokal; bisherige IE-Bedingung erhalten |
| blueimp Templates / Canvas-to-Blob | unversionierte GitHub-Pages-URLs | 3.20.0 / 3.29.0 fest lokal, jeweils identische ausgelieferte Bytes |
| blueimp Load Image | cdnjs, 2.18.0 | 2.18.0 lokal |

Der gemeinsame [Herkunfts- und Prüfsummennachweis](../library/ManagerAssets/sources.json) enthält offizielle npm-/Upstream-URLs, Archiv-SHA256, die SHA256 aller 30 ausgewählten Distributions-, Bild- und Lizenzdateien und zusätzliche Lizenzquellen. Es wurden keine vollständigen Entwicklungs- oder Testbäume übernommen. MIT-Lizenzen sind enthalten, auch für die eingebetteten Fabric-/core-js-Anteile. html5shiv bleibt Codeversion 3.6.2; der im alten Archiv fehlende vollständige MIT/GPL-Lizenztext stammt nachvollziehbar aus dem offiziellen 3.7.3-Tag, genutzt wird die MIT-Option. Dies ist kein Codeupdate auf 3.7.3.

Das TOAST-Logo liegt lokal; `usageStatistics` ist vor dem Laden und beim Erzeugen des Editors deaktiviert. Die bisher automatisch ausgeführte GET-Anfrage an `upload.php` wurde in beiden Manager-Skripten entfernt: Der Endpunkt verlangt bereits POST und die Liste wird im Dialog serverseitig gerendert. Upload, Download und Bildauswahl behalten ihren bisherigen eigenen Sicherheitspfad.

In den untersuchten administrativen Layouts, TinyMCE-Einbindungen und Managerdialogen bleiben keine extern geladenen statischen Bibliotheks-Includes. Die drei versionierten SRI-Includes des öffentlichen Frontends (jQuery 3.7.1, Bootstrap 4.6.2 CSS/Bundle) bleiben bewusst erhalten. Funktionale Kartendaten von OpenStreetMap, Geocoding und externe Shop-/eBay-Dienste sind keine austauschbaren statischen Bibliotheken und wurden nicht abgeschaltet. TinyMCE 5.2.1, Responsive Filemanager 9.14.0 und weitere bisherige lokale Plugins bleiben unverändert.

### Abschnitt B: verbindlicher CSRF-Schutz und Aufrufstellen

`Application_Plugin_Csrf` ist in `Bootstrap::_initPlugins()` verbindlich vor den übrigen `preDispatch`-Plugins registriert. Die ACL-Routenprüfung erfolgt weiterhin zuvor in `routeShutdown`. Die zentrale Prüfung ersetzt keine Berechtigung, SaaS-Freischaltung, Mandantengrenze oder fachliche Validierung.

`DEEC_Session` erzeugt einen zufälligen 256-Bit-Token und bindet ihn an Session-ID, Benutzer-ID und aktiven Mandanten. Er bleibt innerhalb dieses Kontexts für parallele Anfragen und lange geöffnete Formulare stabil. Login, Logout, Session-ID-, Benutzer- oder Mandantenwechsel entwerten alte Token; auch beim Rückwechsel zu einem Mandanten werden alte Tabs nicht wieder gültig.

Der vorhandene Prefilter in `js/global.js` überträgt `X-DEWAWI-CSRF` ausschließlich an dieselbe Origin innerhalb desselben Installationspfads. Formulardaten und Multipart bleiben nutzbar, JSON bleibt unverändert. Generische `_csrf`-Formulardaten werden aus AJAX-Payloads und Filter-/Exportparametern entfernt. `DEEC_Form`, zentrale Layouts und die abschließende HTML-Verarbeitung ergänzen native lokale POST-Formulare; dynamische Formulare erhalten den Token beim Submit. GET-Formulare, externe Ziele und fremde Installationspfade erhalten keinen internen Token. Der Server akzeptiert Header oder POST-Feld, niemals einen Query-Token, und entfernt die Metadaten vor strikten Business-Payload-Prüfungen.

Fehlende oder ungültige Token ergeben vor der Aktion HTTP 403, unerlaubte Methoden HTTP 405. AJAX erhält den übersetzten Fehler über `MESSAGES_CSRF_FAILED`; ungespeicherte Eingaben bleiben bei einem Kontextfehler erhalten. Die bisherige 401-Behandlung und die Ausnahmen für Hintergrundanfragen bleiben im bestehenden Prefilter erhalten. Es gibt keinen optionalen Einführungsmodus.

Der [Aktionskatalog](csrf-actions.tsv) erfasst 113 konkrete Controller mit 1.653 effektiven Aktionsmethoden einschließlich Vererbung, Handler, Quellzeile und Datei-SHA256. Er dokumentiert die zentrale Methodengrenze: 859 Kombinationen verlangen POST, 761 dürfen zunächst als Lese-/Formularroute angesprochen werden, 30 haben eine konkrete unabhängige bzw. öffentliche Kontextregel und drei dienen Fehlerantworten. Der Katalog ist keine Liste garantierter fachlicher Freigaben: Controller können geerbte Aktionen weiter einschränken, und Berechtigungen, SiteContext, Datenzustand und eigene Methodenprüfungen bleiben zusätzlich wirksam. Die READ-Liste wurde mit den tatsächlichen Aktionskörpern abgeglichen; Leseansichten mit POST-Zweig benötigen für diesen Zweig ebenfalls den zentralen Token. Unbekannte neue Aktionsnamen sind für GET standardmäßig gesperrt.

| Aktionsgruppe | Zentraler Schutz / Kompatibilität |
| --- | --- |
| AJAX, Auto-Save, reguläre und dynamische Formulare | Header bzw. native POST-Felder; keine Tokenverbrauchsrotation pro Save |
| Anlegen, Kopieren, Löschen, Sortieren, Status, Pin, E-Mail, Imports und Einstellungen | POST plus Token; vorhandene ACL-, Mandanten-, Zustands- und Validierungsprüfungen bleiben |
| Anlegen aus Toolbars / Kontaktbelegen / Lagerplanung, eBay-Synchronisation, Logout | bisherige GET-Navigation auf native POST-Navigation umgestellt |
| Formularanzeigen `calendar/index`, `contacts/download`, `contacts/downloadset`, `items/ledger`, `items/inventory` mit Aktion `add` | GET bleibt reine Formularanzeige; POST bleibt geschützt |
| Bearbeitungssperren und Keepalive | GET liest nur den Sperrzustand; der vorhandene Access-Helper kennzeichnet Ansichten, die anschließend einen POST-Claim benötigen. Formulare ohne Sperrfunktion erhalten keinen Claim. Nur erfolgreiche Claims erhalten Keepalive/Unlock; fremde Sperren werden nicht übernommen oder gelöst. Fehlende Legacy-POST-Endpunkte für Download/Downloadset ergänzt, bestehende Endpunkte liefern ihr JSON-Ergebnis |
| Administrativer CSV-/SQL-/GoBD-/Listenexport | Erstellung persistenter Exportdateien jetzt POST; reine Datei-/PDF-Downloads bleiben lesend |
| Benutzer, Rechte, Mandantenwechsel, Shopadministration, Beleg- und Positionsaktionen | zentraler Schutz zusätzlich zu bisherigen Serverprüfungen; Shopadministration hat keine Modulausnahme |

Bestehende Zusatzmechanismen bleiben erhalten: `client_csrf` und die erlaubte Mandantenmenge, Kalender-`csrf_token`/Revision/Eigentümerschaft, Dokument-/Korrektur-/XRechnung-Token, technische Dateien mit Vorschauhash, Konfigurations-Token, Importbestätigungen und M2G-Freigaben. Der generische Token ersetzt keinen davon.

Die konkreten Ausnahmen sind:

- `users/user/login`: bisheriger eigener Login-Hash; kein ERP-Token vor Authentifizierung erforderlich.
- `default/feedback/index`: bestehender öffentlicher Bearer-Link mit serverseitiger Capability-Prüfung und ausdrücklicher POST-Bestätigung.
- `campaigns/unsubscribe/index`: bestehender E-Mail-gebundener HMAC-Link und POST-Bestätigung.
- `default/media/manager`: bestehende Authentifizierung, aktiver Benutzer-/Mandantenkontext, Berechtigung, Pfadgrenzen und eigener Manager-Token. `js/filemanager.js` begrenzt die Weitergabe zusätzlich auf das konkrete aktive Managerverzeichnis und dessen fünf zulässige Skripte; dynamische/externe Formularziele und Uploadziele werden geprüft.
- Öffentliche Shop-/CMS-Routen: ausschließlich die konkret in `PUBLIC_ROUTES` genannten Controller-/Aktionspaare und nur mit echtem `DEEC_Site_Context`. Warenkorb, Consent, Checkout, Kontakt und Anfrage behalten ihre vorhandenen öffentlichen Form-/Sessionkontrollen, etwa Warenkorb-CSRF, Checkout-CSRF/Review-/Idempotenz-Token und Inquiry-Token. ERP-`shops/order` bleibt zentral geschützt. Öffentliche Seiten erhalten keine ERP-Token.

Nicht angemeldete Anfragen behalten die vorhandene ACL-/Login-/401-Behandlung. Es wurde kein ganzer Modulbereich für angemeldete ERP-Anfragen ausgenommen. Direkte PHP-Einstiege und externe Integrationspfade behalten ihre bereits geprüften eigenen Zugangstore; es wurde keine neue Session-Ausnahme für einen vermeintlichen API- oder Webhook-Verbraucher eingeführt.

### Abschnitt C: CSP-Voraussetzungen

Die Produktions-Header bleiben unverändert, insbesondere `frame-ancestors 'self'` im ERP. Es wurde keine globale strikte oder Report-Only-CSP aktiviert. Die neue Option `python3 tests/security/manager-assets-http.py --csp-report-only` setzt ausschließlich in einer temporären Loopback-Fixture eine restriktive Report-Only-Policy. Der Report-Endpunkt liegt ebenfalls lokal; es werden nur synthetische Testseiten verwendet und keine Reports an Dritte übertragen.

Beide Manager funktionieren damit im Root und unter `/erp` weiter. Die konkrete Probe ergab insgesamt 92 Reports (46 je Installationspfad) für `script-src`, `script-src-attr`, `script-src-elem`, `style-src-attr`, `style-src-elem`; gemeldete Kategorien waren `inline`, `eval` und `data`. Unter anderem benötigt das vorhandene blueimp-Templatekompilieren dynamische Codeauswertung. Diese Kategorien sind Beobachtungen dieser Chromium-Probe, keine Freigabe beliebiger `data:`-Skripte oder einer globalen `unsafe-eval`-Regel.

Eine ergänzende lexikalische Prüfung von 266 Anwendungs-PHTML-/View-Helper-Dateien fand in 33 Dateien 9 Zeilen mit Inline-Script-Kandidaten, 13 mit Event-Handlern und 77 mit Inline-Styles. Das sind Quellzeilen-Kandidaten einschließlich öffentlicher Views, Kommentare/Markup sind nicht vollständig semantisch aufgelöst. Vendorinterne Templates, dynamisch erzeugte Styles und Scripts kommen hinzu. Die Fundstellen sind im neuen Nachweisabschnitt hinterlegt.

Vor einer späteren verbindlichen CSP sind Inline-Konfigurationen durch Nonces/Hashes abzusichern, Inline-Handler in bestehende jQuery-Events zu überführen, Templateauswertung und TinyMCE-/Manager-Styleerzeugung getrennt zu prüfen sowie Bild-/Canvas-/Blob-/Iframe-Freigaben nach realen Workflows festzulegen. Dynamisches `headScript` und nachgeladene Views benötigen denselben Nonce-Vertrag. Karten-/Geocoding-/Shopressourcen brauchen zweckgebundene, konkrete Freigaben. Öffentliche Site und ERP müssen getrennt geprüft werden. Keine flächendeckende View-Umschreibung wurde begonnen.

### Regression und Grenzen

Die ausführbaren Befehle, Laufzeiten, Ergebnisse und begrenzten Umgebungswiederholungen stehen unter `phase2` im [Testnachweis](architecture-audit-evidence.json). Ausschließlich temporäre Datenbanken, synthetische Datensätze, lokale HTTP-/SMTP-Fixtures und Chromium wurden verwendet.

| Prüfung | Ergebnis |
| --- | --- |
| Bestehende Phase-1-Matrix, PHP 8.2.36 und PHP 8.3.6 | jeweils 34/34 erfolgreich; ursprüngliche drei Fixturefehler bleiben behoben |
| PHP-/PHTML-Syntax einschließlich Bibliotheken und Root-Vendor | je 5.049 Dateien, keine Syntaxfehler unter beiden Versionen |
| `php tests/security/csrf.php` | 298 Prüfungen je PHP-Version: Scope, Token, native Forms, Methodengrenzen, konkrete Ausnahmen und echte Access-/Download-Sperrhandler mit synthetischer Persistenz |
| `python3 tests/security/csrf-http.py` | 134 Prüfungen je PHP-Version, Root und `/erp`: echter ZF-Sessionpfad, echte ACL und Mandantenwechsel-/Logoutaktionen; synthetischer Schreibzähler für übrige Aktionen |
| `python3 tests/security/csrf-browser.py` | je 35 Prüfungen für Formulare ohne Sperrfunktion, erfolgreiche und verweigerte Claims; reale zentrale JS-Integration, JSON/Multipart, native Navigation, 401 und Token-Zielgrenzen |
| `python3 tests/security/manager-assets-http.py` | 62 Integritäts-/Offline-Funktionsgruppen, beide Manager in beiden Pfaden, PHP 8.2 und 8.3; Editor, Templates, Bildauswahl, lokale Netzwerkanfragen und Konsole |
| Manager-/Konfigurations-HTTP unter isoliertem Apache | 9.322 Prüfungen einschließlich Upload, Download, direkten PHP-Grenzen und zusätzlicher Token-Zielgrenzen |
| ERP-Browser und Benachrichtigungen | 852 Seitenprüfungen; je 2.031 UI-/Auto-Save-/Beleg-/Löschprüfungen bei 1280 und 390 Pixeln |
| Export, Kalender und öffentliche Seiten | GoBD DE/EN bei 375/1440 Pixeln; vollständiger Kalenderlauf einschließlich Erinnerungen, Teilnehmern, Rechten und lokalen Mail-Fixtures; 79 öffentliche Frontend- und 39 HTTP-Crawlerprüfungen erfolgreich |

Die drei historischen Testfehler betreffen `list-ordering.php` (weiterhin 810 Prüfungen), `notifications.php` (jetzt 442 + 64 + 24 nach der zusätzlichen CSRF-Meldung) und `tests/ui/notifications.py` (weiterhin 2.031 Prüfungen je Breite). Keiner wurde durch Abschwächung bestehender Negativprüfungen verdeckt.

Bei den isolierten MariaDB-Läufen trat zunächst eine temporäre Tabellenkollision im gemeinsam verwendeten `/tmp` auf. Ein ausschließlich temporärer Testwrapper vergibt jeder Instanz ein eigenes `tmpdir`; kein Anwendungscode oder DB-Test wurde dafür abgeschwächt. Eine zuerst falsch platzierte Wrapperoption wurde korrigiert. Ein späterer paralleler ERP-Browserlauf endete mit einem WebDriver-404; die vollständige Wiederholung ist separat protokolliert. Die vier bekannten Chromium-Hinweise zur alten jQuery-`unload`-Registrierung werden weiterhin ausdrücklich ausgewiesen; sie sind keine neue Laufzeitexception und rechtfertigen in dieser Phase keinen Versionswechsel.

Die Prüfungen ersetzen keine Produktionsfreigabe sämtlicher optionaler Integrationen, Provider oder Kundenszenarien. Die neuen HTTP-Prüfungen integrieren den echten Guard mit vorhandenen Sicherheitskomponenten; der synthetische Schreibzähler ist kein vollständiger End-to-End-Test aller 1.653 Methoden.

### Offene Aufgaben und manuelle Nacharbeiten

- Backend und versionierte JS-Dateien gemeinsam ausrollen; PHP-Opcode-/Proxy-Caches entsprechend dem bestehenden Betrieb erneuern. `global.js`, Manager-`include.js` und `filemanager.js` tragen Inhaltsversionen gegen alte Browser-Caches. Bereits offene Tabs einmal neu laden. Nach einem Mandantenwechsel alte Tabs vor erneutem Speichern neu laden; ungespeicherte Eingaben zuvor sichern.
- Ziel-Web-SAPI/Extensions und Installationspfad prüfen. In einer isolierten Staging-Installation reguläre Bearbeitung, parallele Tabs/Benutzer, Upload/Download, Native-Exporte und tatsächlich konfigurierte externe Integrationen smoke-testen. Eigene ERP-HTTP-Verbraucher müssen POST und den aktuellen Header/POST-Token verwenden. Token nicht in URL-, Proxy- oder Diagnoseprotokolle aufnehmen.
- Beim Verteilen von `ManagerAssets` alle ausgewählten Dateien, CSS-Bilder, Lizenzen und `sources.json` mitliefern; keine neuen CDN-Fallbacks einführen. Die lokale Ablage garantiert keine weitere Upstream-Wartung der alten Komponenten.
- Die getrennten Phase-1-Aufgaben bleiben vor Releasefreigabe offen: englischer gruppierter Dezimalwert `1,234.5678` im bestehenden Parser und mögliche Nicht-UTF-8-Bytes in SMTP-Fehlerdiagnosen. In Phase 2 nicht geändert.
- jQuery-/Editor-/Manager-Modernisierung und verbindliche CSP benötigen separate Aufträge. Es wurden keine weitere Phase, Schema-/SQL-Migration, Anwendungsversionsänderung, Veröffentlichung, Tags oder Deployment begonnen.

Es sind keine manuellen SQL-Schritte für Phase 2 erforderlich. Es wurde kein Push ausgeführt. Die lokalen Implementierungscommits sind im neuen Nachweisabschnitt erfasst; dieser Dokumentationsstand wird als eigener lokaler Commit abgeschlossen.

## Phase 3 Abschluss am 06.12.2026

### Versionsstand und Migrationsweg

Ausgangspunkt war der saubere lokale Stand `f723c242`, einschließlich Phase 2 bis `99129736` und bereits vorhandener fremder Migrationsarbeiten. Der lokale Tracking-Ref `origin/master` stand auf `feb11712`; der Branch war fünf Commits voraus. Diese fremden Arbeiten wurden erhalten. ZF1 Future **1.28.0**, PHPMailer **7.4.1**, Composer-Abhängigkeiten, DEWAWI **1.1.8** und SQL/Schema bleiben unverändert.

| Einbindungskontext | Vorher | Verifizierte Zwischenstufe | Abschließend |
|---|---|---|---|
| ERP-Layout | jQuery 1.12.4 | 3.8.0 ohne Migrate, eigener Commit `1424c6fb` | **4.1.0**, volle lokale Distribution |
| Plain-Layout / Popups | jQuery 1.12.4 | 3.8.0 ohne Migrate | **4.1.0**, volle lokale Distribution |
| FileManager | jQuery 1.12.4 / UI 1.12.1 | 3.8.0 ohne Migrate separat geprüft | **4.1.0 / UI 1.14.2** mit Base-Theme |
| MediaManager | jQuery 1.12.4 / UI 1.12.1 | 3.8.0 ohne Migrate separat geprüft | **4.1.0 / UI 1.14.2** mit Base-Theme |
| Öffentliches CMS / Shop | jQuery 3.7.1 / Bootstrap 4.6.2 | unverändert | **3.7.1 / 4.6.2** |

Unkomprimiertes Migrate **3.6.0** und **4.0.2** diente ausschließlich isolierten Diagnose-Fixtures unter `/tmp/dewawi-phase3`. Nach den Korrekturen meldeten die ausgeführten ERP- und Manager-Szenarien keine Migrate-Warnungen. Die produktiven Layouts und Manager laden **kein Migrate**, pro Dokument genau einen jQuery-Core. Die unabhängigen Iframe-/Popup-Kontexte bleiben erhalten. Die CDN- und npm-Coredateien wurden auf identische Bytes geprüft. Quellen: [jQuery-Upgrade-Guide](https://jquery.com/upgrade-guide/4.0/), [3.8.0-/4.1.0-Veröffentlichung](https://blog.jquery.com/2026/11/17/jquery-4-1-0-and-3-8-0-released-passing-the-torch/), [Migrate-Releases](https://github.com/jquery/jquery-migrate/releases), [UI 1.14.2](https://jqueryui.com/changelog/1.14.2/).

### Änderungen und Kompatibilität

- `js/global.js`, `contacts.js`, `calendar-reminders.js`, `shipping.js` und das Inline-Script in `items/ledger/add.phtml`: geprüfte Trim-/Array-Aufrufe und Event-Kurzformen durch native beziehungsweise unterstützte APIs ersetzt. Numerische Nullwerte, leere Werte, nullable Antworten und bestehende Callback-Verträge bleiben berücksichtigt. Keine globale Wiederherstellung entfernter APIs und kein HTML-Kompatibilitätsmodus.
- **Cookie 1.4.1 ersetzt:** kleine native Hilfen im vorhandenen `Dewawi`-Objekt erhalten Namen, URI-Codierung, Altwerte mit Plus-/Quote-Decodierung, Pfade, Gültigkeitsdauer und Filter-/Toolbarzustände. Authentifizierungs-, Session- und CSRF-Cookies bleiben serverseitig.
- **TextChange ersetzt:** vorhandene delegierte `input`-/`change`-Verarbeitung ergänzt; doppelte Dirty-Handler und Plugin-Timer entfallen. Dynamische Felder, Einfügen, IME, manuelle Formulare, programmatische Werte, Preis-/Kostenfelder und Editor-Speicherung sind geprüft. Ein `input` löst keinen zusätzlichen Auto-Save aus; bestehende fachliche Change-/Save-Auslöser bleiben erhalten.
- **Fengyuan-Datepicker 1.0.9 angepasst:** lesbarer offizieller Quelltext mit gezielten lokalen Änderungen für Funktions-/Zahlenprüfung und gebundene Handler. `show`/`hide`/`destroy` verwenden dieselben Handlerreferenzen. DE/EN, Schaltjahr, manuelle Eingabe, Tastatur, dynamische Initialisierung und numerische Labelargumente wurden verglichen. CSS, Locales und serverseitige Datumsverarbeitung bleiben erhalten. Er ist weiterhin vom UI-Datepicker der Manager getrennt.
- **formatCurrency 1.4.0 unverändert:** Formatierungs-/Parsing-/Vier-Nachkommastellen-Verträge bestehen. Keine Preisberechnung geändert. **Autosize 3.0.9** bleibt als unabhängige DOM-Bibliothek; **Datejs 1.0 Alpha-1** bleibt wegen des globalen Date-Vertrags. **TinyMCE 5.2.1** bleibt; der echte bestehende View-Helper wurde mit Initialisierung, Dirty-State, zusammengefassten Events, einem CSRF-gesicherten Save, unverändertem Inhalt und Schreibschutz ausgeführt.
- **Beide Manager getrennt migriert und committed:** nur Asset-Includes und geprüfte JavaScript-Dateien geändert. Lokale Korrekturen in `plugins.js`, `include.js`, acht blueimp-Dateien und gemeinsamem jPlayer **2.9.2** ersetzen entfernte Prüf-, Event-, Proxy-, jqXHR- und Collection-APIs. Touch-Punch speichert gebundene Handler für sauberes Entfernen; ScrollSpy sortiert native Arrays. ContextMenu, Featherlight, Bootbox, TouchSwipe, jPlayer und TOAST Image Editor sind tatsächlich ausgeführt. Die übrigen Phase-2-Assetversionen bleiben erhalten.
- **Bildauswahl über Fenstergrenzen:** der Wertwechsel wird als natives, bubbelndes `change` im Zielfenster ausgelöst. Damit erreicht er dessen eigene jQuery-Instanz und Auto-Save genau einmal. Der verstärkte Test reproduzierte zuvor einen gesetzten Feldwert ohne Save; jetzt bestehen sowohl Iframe- als auch Opener-/Popup-Übergabe, Callback und Schließen.
- **Prefilter-Vertrag:** jQuery 4 serialisiert Datenobjekte nach den Prefiltern. Deshalb berücksichtigen der bestehende zentrale und der Manager-Prefilter zusätzlich Plain Objects bei der Token-Bereinigung. String-/JSON-/Multipart-Verarbeitung, Headergrenzen, Sondertoken, Session-/Benutzer-/Mandantenbindung und serverseitige Berechtigungen bleiben erhalten. Kein Server-Guard wurde abgeschwächt. `_csrf` und Manager-Token gelangen in den geprüften Fällen weder in GET-URLs noch an fremde Ziele.
- **Cacheversionen:** neue Core-/UI-Pfade, Inhalts-Hashes für angepasste Anwendungs-/Manager-Scripts einschließlich jPlayer, Kontakte, Erinnerungen und Versand. Betroffen sind beide Layouts, beide Managerdialoge und die bestehenden Versand-Script-Includes in Item-/ShippingController. Keine neue Build-Infrastruktur.

Herkunft, MIT-Lizenzen und installierte SHA256 stehen in `library/jQuery/sources.json` und `library/ManagerAssets/sources.json`. Die minifizierten lokalen Managerkorrekturen sind in `library/ManagerAssets/compatibility-patches.json` mit Baseline, exakten Ersetzungen, Vorkommenszahlen und Vorher-/Nachher-Hashes reproduzierbar. Der geänderte jPlayer behält zusätzlich seinen unveränderten Upstream-Hash.

### Bereinigung und Inventar

**42 nicht mehr verwendete Dateien entfernt:** lokale UI-1.11.4-Distribution einschließlich jQuery-1.10.2-Demokopie, Manager-UI 1.12.1, Jeditable, X-editable, formatCurrency-Demos/QUnit/jQuery-1.4.2-Demokopie/Pack-Variante, Cookie, TextChange, alte Datepicker-Minifizierung sowie jQuery 1.12.4 und die nach Abschluss nicht mehr benötigte 3.8.0-Datei. Der lauffähige 3.8.0-Stand bleibt durch seinen eigenen Commit und Quellen-/Testnachweise reproduzierbar. Aktive formatCurrency-Quellen, Locales und Lizenzen bleiben erhalten.

Vor der Entfernung wurden referenzierte Pfade und eindeutige Namen im gesamten getrackten Textbestand sowie tatsächliche Einbindungen/Laufzeitressourcen geprüft. Verweise innerhalb gemeinsam entfernter Distributionen und historische Dokumentation wurden getrennt erfasst. Gleichnamige andere `jquery.js`-Dateien sind keine Verbraucher der entfernten UI-Demokopie. Es bestehen keine aktiven Verbraucher der entfernten Pfade. ERP und beide Manager wurden nach der Bereinigung erneut ausgeführt.

Das bisherige Asset-Inventar ist mit derselben Abgrenzung auf **113 Einträge** aktualisiert: 110 Frontend-Includes und drei erhaltene Backend-Nachweise. Die 115 vorherigen Einträge samt SHA256 bleiben unter `phase3` im Nachweis erhalten; alle älteren Audit-/Phase-1-/Phase-2-Daten bleiben erhalten. Die drei versionierten öffentlichen CDN-Includes bleiben bestehen, administrative Bibliotheksressourcen laden lokal.

### Ausgeführte Prüfungen

| Prüfung | Tatsächliches Ergebnis |
|---|---|
| Ausgangsbaseline PHP 8.3 | **34/34**; Phase-2-Nachweis für PHP 8.2 unverändert erhalten |
| ERP 3.8.0 ohne Migrate | **34/34 auf PHP 8.2.36 und 8.3.6**, vor dem Wechsel separat committed |
| ERP 4.1.0 | **34/34 auf beiden PHP-Versionen**; abschließende Matrix auch nach Altdatei-Bereinigung protokolliert |
| ERP / Plain, DE/EN, Root und `/erp` | **396 Prüfungen je Chromium 158, Firefox 161 und WebKitGTK 2.52.6**, einschließlich echtem TinyMCE; keine JavaScript-Exceptions. Separate Diagnose mit Migrate 4.0.2: **396, keine Warnungen**. 3.8.0 ohne Migrate ebenfalls 396 mit echtem Editor |
| Manager einzeln, beide Migrationsstufen | Jeder Manager separat mit 3.8.0 ± Migrate 3.6.0 und 4.1.0 ± Migrate 4.0.2; Diagnose ohne Warnungen. Root-/Unterverzeichnis, Desktop und Touch geprüft |
| Manager nach Bereinigung | **189** gemeinsame Desktop-/Integritätsprüfungen auf PHP 8.3; **197** gemeinsame Touch-/Integritätsprüfungen auf PHP 8.2, jeweils ohne Migrate |
| Zentrale Sicherheit | Je Runtime **298 PHP- und 134 HTTP-Prüfungen**; Browser **37 je Settings/Edit/Denied**. Sessionablauf, parallele Tabs/Anfragen, realer Mandantenwechsel, Berechtigungen, JSON/Multipart und ausbleibende unerlaubte Writes geprüft |
| Manager-/Apache-Sicherheit | **9.328 HTTP-Fälle**, einschließlich Manager-Token, nativer Formulare und Upload-ARIA; Teil beider vollständiger Matrizen. Echte Einzel-/Mehrfachuploads, Fortschritt, Downloadbytes, Bildbearbeitung, Ordnernavigation, Dateioperationen und Popup-Auto-Save zusätzlich geprüft |
| Anwendung und öffentliches Frontend | **2.031 Benachrichtigungsprüfungen je Desktop/Mobil**, **1.564 Filterprüfungen**, zehn Zahlenfeldprüfungen; Belegberechnung, Notizen, Positionsets, GoBD-UI, PDF, SMTP/Anhänge, Kontaktimport/-export und vollständige Kalender-/Reminder-/Einladungs-/Zeitzonenabläufe erfolgreich |
| Öffentliche Site / Checkout | **79** Frontend-Prüfungen; vollständige Checkout-HTTP-/Browser-, Versand-, Steuer-, Zahlungs-, Replay-/Fehler- und DE/EN-Mobilprüfungen in beiden 34er-Matrizen erfolgreich. Öffentliche Bibliotheksbytes unverändert |
| CSV / Excel / technische Artikel | **105** Attribut-, **99** Produkt-CSV- und **41** Excel-Prüfungen einschließlich Last-/Rollback-/Mandantenfällen sowie echter Multipart-/Browserabläufe erfolgreich. Auch die korrekte isolierte Hauptsuite `tests/items/technical-data.py` mit technischen CSV-Verträgen und Artikel-/Anfrage-UI besteht |
| PHP-Syntax | Alle **17 geänderten PHP/PHTML-Dateien** auf beiden Runtimes fehlerfrei; Node nicht installiert, JavaScript in echten Browsern geparst und ausgeführt |

Der laufende Manager-Browsertest nutzt echte lokale Manager-Dateien, Bildverarbeitung und temporäre Upload-/Downloadverzeichnisse. Der Parent-Auto-Save wird mit dem echten `global.js` und einem protokollierenden synthetischen AJAX-Transport geprüft; Persistenz-/Guard-Verträge prüfen die separaten realen Controller-/HTTP-Suiten. Es wurden keine produktiven Datenbanken, Kunden-, SMTP- oder externen Fachdienste verwendet.

Die drei früher bekannten Fehler bleiben behoben: Sortierung, PHP-Benachrichtigungen und Browser-Benachrichtigungen bestehen in beiden vollständigen Matrizen. Die Phase-2-Matrix bleibt damit bei **34/34 je Runtime**; zusätzliche neue Prüfungen ersetzen keine alten Assertions.

### Zwischenfehler, Grenzen und offene Aufgaben

- Die alte Manager-PNG-Fixture hatte einen ungültigen CRC, den der Browser tolerierte und PHP-GD ablehnte. Sie wurde durch ein gültiges synthetisches PNG ersetzt; die Produktionsvalidierung bleibt erhalten.
- Kalender-Browserfixtures warteten bislang nur auf Iframe-`load`. Sie warten jetzt zusätzlich auf die asynchronen jQuery-Ready-Callbacks. Die synthetische Reminder-Uhr und ihre Script-URL-Erkennung berücksichtigen diese Reihenfolge und Cachequeries. Fachliche Assertions bleiben erhalten; der vollständige Kalenderlauf besteht danach.
- Die isolierte PHP-8.2-Konfiguration hatte `output_buffering=0`, die lokale PHP-8.3-HTTP-Konfiguration 4096. Ohne Pufferung gab der unveränderte Managercontroller nach bereits gesendetem Upload-JSON beim späteren Header-Versand einen Fehler aus. Die Managerfixture setzt nun auf beiden Runtimes explizit **4096**; der vollständige PHP-8.2-Upload-/Touch-Lauf besteht damit. Der bestehende Header-/Streamingvertrag ohne Ausgabepufferung bleibt eine separat zu prüfende Backend-Grenze.
- **Zusätzlicher vorbestehender Testfehler:** `php tests/security/contact-import-write.php` scheitert an `ContactImportWriteConnection::prepare()` im veralteten In-Memory-Mock nach dem bestehenden Geocoding-Lock. Mit dem Test aus `f723c242` und unveränderten PHP-Abhängigkeiten identisch reproduziert. Kein JavaScript-Migrationsfehler; Mock separat an den vorhandenen Geocoding-Vertrag anpassen. Der reguläre Kontaktimport-/Exporttest und die CSV-/Excel-Hauptsuiten bestehen.
- Der direkte Start von `tests/items/technical-csv.php` war ein falscher Aufruf eines eingebundenen Helpers. Die anschließend korrekt gestartete Hauptsuite `python3 tests/items/technical-data.py` besteht einschließlich dieses Helpers. Ursprüngliche Fehlprotokolle sind getrennt erhalten.
- Der bekannte englische gruppierte Dezimalwert **`1,234.5678`** im bestehenden `DEEC_Filter`-Parser bleibt Folgeaufgabe vor Releasefreigabe; formatCurrency und fachliche Preisberechnung wurden nicht ersetzt. Die ebenfalls bekannte Möglichkeit von Nicht-UTF-8-Bytes in SMTP-Fehlerdiagnosen bleibt offen.
- TinyMCE 5.2.1, Datejs 1.0 Alpha-1, Autosize 3.0.9, formatCurrency 1.4.0, der lokal angepasste Datepicker und die gebündelten Managerkomponenten bleiben Legacy-Bestand mit eigenem Wartungsbedarf. Die Funktionstests sind kein vollständiger Sicherheits-/Browser-Supportnachweis sämtlicher optionaler Plug-in-Funktionen. Die vollständigen Managerworkflows wurden in Chromium geprüft; Firefox und WebKit decken ERP/Plain und den echten TinyMCE-Helper ab.

### Lokale Commits und manuelle Nacharbeiten

Die Implementierungs- und Bereinigungscommits sind im maschinenlesbaren Abschnitt `phase3.commits` mit exakten Hashes und Messages erfasst. Die Dokumentationsaktualisierung folgt als eigener lokaler Commit; dessen Hash wird im Abschlussbericht genannt. Es wurden keine bestehenden Commits geändert. Der lokale Tracking-Ref wurde während der Arbeiten unabhängig auf den Ausgangscommit `f723c242` aktualisiert; sein Reflog vermerkt am 06.12.2026 um 00:38:31 CET „update by push“. Die hier ausgeführten Git-Aktionen enthalten keinen Push oder Fetch. Nach dem abschließenden Dokumentationscommit liegen acht Auftragscommits über diesem aktuellen Tracking-Stand.

Für eine spätere, separat vom Betreiber ausgeführte Übernahme: Backend, Layouts, lokale Assets, Themebilder und angepasste Scripts atomar bereitstellen; Caches erneuern und sämtliche ERP-Tabs, Plain-/Manager-Popups und Iframes neu öffnen. Auf dem Ziel-Web-SAPI Erweiterungen, Uploadlimits, Schreibrechte und die vorhandene Ausgabepufferung prüfen. Staging-Prüfung von DE/EN, Root-/Unterverzeichnis, echten Mandantenrollen, Datei-/Medienauswahl und den konkreten Browsern des Betriebs durchführen. Alte IE-/Altbrowserunterstützung wird durch die aktuellen jQuery-/UI-Versionen nicht zugesichert.

**Keine SQL-Migration und keine manuelle Datenkorrektur für Phase 3.** Bestehende M1/M2G-Historie und freigegebene Anwendungsversion bleiben unverändert. Die genannten Parser-, SMTP- und Testmock-Aufgaben benötigen getrennte Nacharbeit; eine verbindliche globale CSP bleibt separat. Keine nächste Modernisierungsphase begonnen. **Kein Push, Tag, Deployment oder produktiver Eingriff.**

## Phase 4A Abschluss am 06.12.2026

Ausgangsstand war der saubere lokale Commit `eaa8bd221497c2a71088639c4b54771c292b20aa`; `origin/master` zeigte auf `f723c2426cd7641237bae35bdb0b4e0c9e4eae7b`. Fremde lokale Änderungen lagen nicht vor. Diese Phase ist eine lokale Implementierung mit isolierten Regressionen, keine Produktivfreigabe. Anwendung **1.1.8**, SQL-Schema, historische Upgrade-Datei und M1/M2G bleiben unverändert. Sämtliche früheren Auditabschnitte und Evidence-Schlüssel bleiben erhalten; neue Nachweise stehen in `phase4a` der [Evidence-Datei](architecture-audit-evidence.json).

### Fehlerursachen, Verträge und betroffene Dateien

- **Dezimalzahlen:** Der alte Parser ignorierte bei gleichzeitigem Punkt und Komma das Locale und entfernte zusätzlich beliebige Zeichen. `1,234.5678` mit `en_US` ergab dadurch `1.2346`. `DEEC_Filter` prüft nun erst die vollständige lokale Grammatik: DE `1.234,5678` und EN `1,234.5678` ergeben beide **1234.5678**. Gruppierung muss aus Dreiergruppen bestehen; unterstützte Leerzeichen sind ASCII, NBSP und schmales NBSP. Ungültige Mischformen werden abgewiesen. Vorhandene Präzision, Rundung und Nullbehandlung bleiben erhalten.
- **Aufrufstellen:** PHP-Zahlen und native HTML-Zahlenfelder sind kanonisch; Strings ohne Locale oder mit `locale => false` sind ungruppierte Punktdezimalzahlen. Das Filtermodul übernimmt keine UI-Sprache. Lokalisierte Textfelder erhalten in `DEEC_Form` ihr ausdrückliches beziehungsweise registriertes Formular-Locale. `DEEC_Display` erhält kanonische Werte für native Zahlenfelder auch bei AJAX. Ein explizites Locale entscheidet mehrdeutige Strings: DE `1.234` = 1234, EN/kanonisch = 1.234. Vollständige Formulare und Teil-Saves verwenden dasselbe Schema. Der [Dezimalvertrag mit Verbraucherübersicht](decimal-input-contract.md) unterscheidet Form-/Auto-Save-/Beleg-/Positionspfade von CSV, Excel, technischen Daten, API-/Integrationswerten und öffentlichen Formularen. Bestehende Importparser und der zusätzliche Positionsparser in `Zend_Locale_Format` wurden nicht ersetzt.
- **Historische Daten:** Die reine Quellcodeanalyse grenzt eine mögliche frühere Betroffenheit auf tatsächliche Schreibvorgänge mit lokalisierten englischen Strings und beiden Trennzeichen im fehlerhaften Filter ein. Gemeinsame Formularschreiber können Artikel-/Preisregel-, Lager-/Buchungs- und Prozessbeträge betreffen. Daraus folgen weder eine Aussage zu konkreten Datensätzen noch eine pauschale Betroffenheit aller Belegpositionen. Keine Kundendaten gesucht, keine Beträge umgerechnet und keine historischen Belege neu berechnet.
- **SMTP:** PHPMailer konnte rohe, ungültige Diagnosebytes bis in JSON und Historienpersistenz weiterreichen. `DEEC_Email` normalisiert Transport- und Ausnahmefehler zentral: gültiges UTF-8 bleibt erhalten, ungültige Sequenzen werden deterministisch durch U+FFFD ersetzt. Bekannte SMTP-Zugangsdaten einschließlich Base64-/SASL-PLAIN-Darstellung werden vor Rückgabe/Logging redigiert. Debugausgaben gehen über denselben normalisierten Logger; ausgehender Nachrichteninhalt wird verborgen. PHPMailer-Distribution, Versandstatus, Werbesperren, Kontextprüfungen und Wiederholungsverhalten bleiben unverändert. Kein Retry wurde hinzugefügt.
- **Kontaktimport:** Der In-Memory-Mock in `tests/security/contact-import-write.php` kannte den vorhandenen mandantengebundenen Geocoding-Lock und Adresszugriff nicht. Er bildet jetzt die konkreten SQL-/Transaktionsverträge ab und verweigert weiterhin unbekannte Abfragen. Zusätzliche Tests prüfen fremde Kontakt-/Adressmandanten, Geocoding-Invalidierung und vollständigen Rollback bei simuliertem Schreibfehler. Kein nachgewiesener Import-Anwendungsfehler und keine Lockerung der Freigaben. Die zusätzliche Geocoding-CLI-Fixture lädt jetzt ihr zuvor undefiniertes Strukturschema.
- **Ausgabepufferung:** `MediaController` übergab den bereits gestarteten Stream an die Legacy-Manager, behielt jedoch die gesendeten Header im ZF-Response. ZF versuchte sie nach Upload-JSON/Download erneut zu senden. Nach dem ersten Versand werden jetzt ausschließlich diese Header-Warteschlangen geleert. Ohne globale Konfigurationsänderung funktionieren Uploads und große Downloads mit **`output_buffering=0` und 4096**. Die lokale Dialogpufferung zur Script-Injektion bleibt unverändert. Weitere Streaming-Aufrufer wurden gelesen; die E-Mail-Anhangsroute beendet ihren Stream bereits mit `exit`.

Produktivcode betrifft `library/DEEC/{Filter,Form,Display,Email}.php`, `application/controllers/MediaController.php`, beide administrativen Layouts, `js/contacts-map.js` und `js/settings.js`. Regressionen betreffen numerische Form-/Display-/Save-Service-Grenzen, SMTP, Kontaktimport/Geocoding, Manager, Karten, Kalender, Shopfixture und Browser. Alle hinzugefügten, geänderten und entfernten Pfade stehen mit Git-Status im Evidence-Abschnitt `phase4a.changed_files`; die vollständige Entfernungsliste ist separat versioniert.

### Bereinigung und bewusst beibehaltene Komponenten

**797 Dateien mit insgesamt 6.313.823 Bytes** wurden entfernt. Die [vollständige Dateiliste](phase4a-removed-files.tsv) enthält für jede Datei Ausgangspfad, Bytezahl und SHA256; alle Einträge wurden gegen `eaa8bd22` verifiziert.

| Entfernter Bestand | Dateien | Ausgangsversion / Grund |
| --- | ---: | --- |
| `library/CKEditor/` | 350 | CKEditor 4.4.3; keine aktiven lokalen Verbraucher |
| `library/elFinder/` | 65 | Gebündelter 2.x-Nightly-Snapshot; einzige verbliebene Integration war der ungenutzte Settings-Zweig |
| `library/miniCSS/` | 1 | Unbenutzte CSS-Datei; genaue Releaseversion nicht belegt |
| `library/Datejs/` | 2 | 1.0 Alpha-1; keine tatsächlich verwendeten Datejs-APIs, native Datumsregressionen erfolgreich |
| `js/trash.js` | 1 | Nicht eingebunden; aktuelle zentrale Löscharchitektur bleibt erhalten |
| `library/pChart/examples/` und Demoindex | 229 | Beispiele einschließlich ihrer Daten/Bilder; Laufzeitbibliothek bleibt |
| `library/Tcpdf/examples/` ohne `images/` | 144 | Nicht benötigte Beispiele; Runtime-Bildfallback bleibt |
| TinyMCE-jQuery-Adapter | 1 | Keine Einbindung; aktiver TinyMCE-Kern bleibt |
| Angular-/jQuery-UI-FileUpload-Adapter beider Manager | 4 | Keine Einbindung; tatsächlich verwendete Uploadmodule bleiben |

`js/settings.js` behält den von drei Views genutzten Settings-CRUD. Nur veraltete Kontakt-/elFinder-Implementierungen wurden entfernt; sie überschrieben im Plain-Layout Funktionen des aktuellen `contacts.js`. Die echte Scriptreihenfolge wird jetzt zusätzlich geprüft. Die zentrale Lösch-/CSRF-Architektur wurde nicht geändert. Benötigte Lizenzen aktiver Komponenten bleiben erhalten.

**Keine Bibliotheksversion wurde in Phase 4A aktualisiert.** Vorher/nachher identisch bleiben ZF1 Future 1.28.0, PHPMailer 7.4.1, ERP-/Plain-/Manager-jQuery 4.1.0 ohne Migrate, Manager-jQuery-UI 1.14.2, Leaflet 1.9.4, TinyMCE 5.2.1, TCPDF 6.8.0, formatCurrency 1.4.0, lokal angepasster Datepicker 1.0.9, Autosize 3.0.9 und die aktive Managerdistribution 9.14.0. Öffentliches jQuery 3.7.1 und Bootstrap 4.6.2 bleiben unverändert. pChart bleibt der vorhandene PHP-7-Fork ohne sicher belegte Releaseversion.

Beibehalten wurden TCPDF-Laufzeit, Fonts und das vollständige `examples/images` als tatsächlicher Autokonfigurations-/PDF-Verbraucher, pChart-Laufzeit/Fonts, aktive Manager-/Editor-Schnittstellen und Zend/Test als Teil der gepinnten ZF-Distribution. **Die optionale HTML-Bearbeitung in beiden Managern lädt weiterhin CKEditor 5 classic 12.1.0 extern.** Dieser bedingte Zweig ist unabhängig von der entfernten lokalen CKEditor-4-Distribution und nun ausdrücklich im Asset-Inventar erfasst. Die Initialressourcen der geprüften Managerworkflows sind lokal; dies ist kein Nachweis vollständiger Offline-Fähigkeit jeder optionalen Editorfunktion.

Versionierter PHP-/JS-/View-/Installer-/Test-/Konfigurations- und SQL-Bestand wurde auf Verbraucher geprüft. Frei konfigurierbare historische HTML-Inhalte können zusätzliche Betreiberreferenzen enthalten; ohne Zugriff auf Kundendaten ist deren Abwesenheit nicht beweisbar. Keine produktive Datenbank wurde dafür abgefragt. Die alten Inventare bleiben historische Snapshots; das aktuelle Asset-Inventar enthält **114 Einträge** einschließlich dynamischer Leaflet- und bedingter CKEditor-5-Pfade. Die bisherigen 113 Einträge sind im neuen Evidence-Abschnitt zusätzlich vollständig gesichert.

### Leaflet und gemessene Ressourcen

Leaflet **1.9.4 bleibt bytegleich**. Das vorhandene Kartenmodul lädt CSS und Script einmal pro Seite, sobald eine Karte vorliegt, und wartet vor der Initialisierung auf beide. Das funktioniert auch bei erstmals dynamisch eingefügten Karten und im Plain-Kontext. Fehler lösen keine automatische Observer-Endlosschleife aus; ein ausdrücklicher erneuter Initialisierungsversuch lädt erneut. Layout-/Plain-Einbindungen von Kartenmodul und geändertem Settings-Script haben Inhalts-Hashes für die Cacheversionierung. Es gibt keine neue Assetplattform.

Gemessen wurde mit deaktiviertem Browsercache in derselben lokalen Kontaktfixture bei 1280/390 Pixel: die Vorhermessung unter `/erp`, die beiden Nachhermessungen zusätzlich im Root-Pfad mit identischen Ergebnissen. Die Werte zählen geladene JS-/CSS-Ressourcen und deren `encodedBodySize`; keine komprimierte Produktionsbandbreitenprognose. Kartenkacheln werden lokal simuliert. Die neue Kartenprobe fügt dem Leaflet-Testresponse zusätzlich 259 Bytes Messinstrumentierung hinzu.

| Kontext | Phase 3: Requests / Bytes | Nur Leaflet bedarfsabhängig | Phase 4A einschließlich Datejs-Entfernung |
| --- | ---: | ---: | ---: |
| Kontaktliste ohne Karte | 16 / 582.814 | 14 / 421.891 | **13 / 388.668** |
| Kontaktkarte | 16 / 582.814 | 16 / 584.508 | **15 / 551.285** |

Die Liste spart **3 Requests und 194.146 Bytes (33,3 %)**. Der Loader vergrößert das Kartenmodul um 1.435 Bytes; die beiden globalen Leaflet-Dateien umfassen zusammen 162.358 Bytes, die aktive Datejs-Datei 33.223 Bytes. Die Kartenseite lädt Leaflet weiterhin; dynamische Neuladevorgänge duplizieren die Ressourcen nicht.

### Tatsächlich ausgeführte Abschlussprüfungen

| Prüfung | Ergebnis / Vergleich zu Phase 3 |
| --- | --- |
| Vollständige bestehende Matrix, PHP 8.2.36 und 8.3.6 | **34/34 je Runtime**, einschließlich Session, Mandanten/ACL, Dokumenthistorie, Checkout, Werbesperren, UI und Apache-Grenzen |
| Chromium 158, Firefox 161, WebKitGTK 2.52.6 | **420 je Browser** statt 396; alle alten Assertions plus 24 native Date-Prüfungen. Je acht ERP-/Plain-, DE-/EN-, Root-/Unterpfad-Kontexte; echter TinyMCE-Helper, keine Konsolenfehler |
| Numerische Regression | **356 je Runtime**; Locale-/kanonische Strings, native Zahlen, vier Stellen, ungültige Eingaben, komplette/partielle Formulare, Save-Service, Anzeige/Bearbeitung, Ablehnung ohne Persistenz |
| Kalkulation / PDFs | 742 bestehende Rechenprüfungen je Matrix; zusätzlich 41 DB- und 28 Browserprüfungen, echte DE-/EN-PDF-Ausgabe sowie **1.204 reale TCPDF-Positionssetprüfungen** erfolgreich |
| SMTP / Historie | **19 isolierte Transportfälle je Runtime**, einschließlich ungültiger RCPT-/DATA-Diagnosen, unverändertem gültigem UTF-8, Redigierung, striktem JSON, tatsächlicher DB-Historie und echter UI-Fehlerdarstellung; zusätzlich 31 Status- und 233 Historienprüfungen erfolgreich |
| Kontaktimport / Geocoding | **22 Schreibprüfungen statt 17**, 26 Import- und 89 Exportprüfungen jeweils auf beiden Runtimes; 45 Karten-DB-, 87 Geocoding- und 12 Browser-/Auto-Save-Prüfungen erfolgreich |
| CSV / Excel | 105 Attribut-, 99 Produkt-CSV- und 41 Excel-Prüfungen, Last/12.000 Optionen, Rollback/Mandanten und echte Upload-/Mapping-/Bestätigungs-/Browserprüfungen erfolgreich |
| Technische Artikel / Anfragen | Vollständige `tests/items/technical-data.py` erfolgreich: Dezimal-/JSON-/CSV-Verträge, echte frische und historische Upgrade-Testschemata, Revisions-/Mandanten-/Rechte-/Historien-/Parallelitätsprüfungen sowie Artikel-/Anfrage-Browserabläufe bei 390/1280 px |
| CSRF | **298 Komponenten- und 134 HTTP-Prüfungen je Runtime** unverändert grün; zusätzlich je 37 Browserprüfungen in drei Sperr-/Editierkontexten |
| Manager / Pufferung | **197 Desktop- / 205 Touchprüfungen** statt 189/197; beide Manager, Root und `/erp`, echte PNG-Uploads und 65-KB-PDF-Downloads. PHP 8.3 mit Pufferung 0 und 4096, PHP 8.2 Touch mit 0 erfolgreich |
| PHP-/Apache-Dateigrenzen | **8.650 Prüfungen / 4.015 PHP-/Includedateien** je Matrix nach Entfernung; vor Bereinigung in dieser Phase 9.330 / 4.355. Die Differenz entsteht durch 340 entfernte PHP-Dateien in zwei Pfadkontexten, keine Negativprüfung gelockert |
| Karten / Kalender | Je Basispfad **54 Chromium-Assertions** plus asynchrone Lazy-/Fehler-/Retry-/Plain-/Paging-Prüfungen; 20 Karten-HTTP-Checks; Last mit 5.248 Kontakten und 575 Gruppen. Vollständiger Kalender-/Reminder-/Einladungs-/Zeitzonenlauf einschließlich lokaler SMTP-Fixtures erfolgreich |
| Archiv | Vollständige Archivintegritäts-/Revisions-/Korrektur-/Wartungsschutzregression erfolgreich; zusätzlich **266 Vollständigkeitsprüfungen** für acht Belegarten, Tenant/ACL, unveränderte Daten/Dateien und lesendes CLI |
| UI / Öffentlichkeit | Je **2.031 Benachrichtigungs-/Auto-Save-/Löschprüfungen** bei 1280/390 px sowohl regulär als auch zusätzlich in Plain-Scriptreihenfolge; 852 ERP-Seiten-, 79 öffentliche Frontend- und 10 Zahlenformatierungsprüfungen erfolgreich |
| Syntax / Herkunft | **17 geänderte PHP-/PHTML-Dateien je Runtime**, fünf Python-AST-Prüfungen fehlerfrei; 35 Herkunftsdatei-Hashes geprüft und sieben minifizierte Kompatibilitätspatch-Schritte bytegenau reproduziert. JavaScript in drei echten Browsern ausgeführt |

Die **drei historischen Testfehler bleiben behoben**: `list-ordering.php` besteht 810 Prüfungen, `notifications.php` 442 + 64 + 24, und die Browser-Benachrichtigungen 2.031 je Breite. Die drei zusätzlichen technischen Restfehler aus Phase 3 – englischer Zahlenparser, SMTP-Diagnosebytes und Kontaktimportmock – sind ebenfalls behoben. Neue Prüfungen ersetzen oder lockern keine alten fachlichen Assertions.

### Zwischenfehler, verbleibende Risiken und Nacharbeiten

Die ursprünglichen Fehlprotokolle bleiben im Evidence-Abschnitt von erfolgreichen Wiederholungen getrennt. Neben dem bekannten Importmock zeigten die erweiterten Läufe zwei weitere alte Fixturefehler: ein undefiniertes Strukturschema im Geocoding-CLI-Test sowie ein Archiv-CLI-Test am echten Repository-Pfad statt in einer isolierten Installation. Beide wurden ausschließlich in den Tests korrigiert; der Archivtest verwendet jetzt das bestehende Muster mit temporärer Installation und eigener gültiger Konfiguration. Wartungsgates bleiben unverändert. Die Archivvollständigkeit besteht danach 266 Prüfungen. Neue Kartenproben wurden hinsichtlich jQuery-4-URLkodierung, Zeilenende vor Testinstrumentierung und cookieabhängigen Filtern berichtigt; fachliche Prüfungen bleiben erhalten.

Alle DB-/SMTP-/HTTP-/Browserdienste waren lokale isolierte Testdienste mit synthetischen Daten. PHP 8.2 und zusätzliche Browserdriver wurden geprüft nach `/tmp` extrahiert; System-/Produktionskonfigurationen wurden nicht geändert. PHP-SAPI, benötigte Erweiterungen, Uploadlimits, Dateirechte, TLS und SMTP-Konfiguration bleiben normale Betriebsanforderungen. Für die geprüften Managerpfade besteht keine Anforderung an eine globale Ausgabepufferung von 4096 mehr.

TinyMCE, TCPDF, formatCurrency, Datepicker, Autosize, pChart und Managerbestand bleiben Legacy-Wartungsaufgaben; der bedingte externe CKEditor-5-Zweig benötigt eine separat beauftragte Entscheidung. Kein Hauptversionswechsel, kein neuer Editor, keine globale strikte CSP und keine allgemeine UI-Neugestaltung wurden vorgenommen. Die Funktionsregression ist keine Freigabe sämtlicher optionalen Plugins oder alter Browser. Die kompletten Managerworkflows wurden in Chromium geprüft; Firefox/WebKit decken ERP/Plain und TinyMCE ab.

Für eine spätere Betreiberübernahme Backend, Layouts und Assets atomar bereitstellen, entfernte Dateien auch auf dem Ziel entfernen, Caches erneuern und alle ERP-Tabs, Plain-/Managerfenster und Iframes neu öffnen. In Staging DE/EN, Root-/Unterpfad, reale Rollen/Freigaben, Import, Auto-Save, Beleg-/Mail-/Manager- und Kartenabläufe prüfen. Eigene gespeicherte Ressourcenreferenzen auf entfernte Pfade kontrollieren. Integrationen müssen den dokumentierten kanonischen Zahlenvertrag einhalten; zuvor tolerierte fehlerhafte Eingaben werden nun zurückgewiesen. Eine konkrete historische Betragsabweichung erfordert getrennte, ausdrücklich beauftragte lesende Untersuchung vor jeder Korrektur.

**Keine SQL-Migration, keine manuelle Datenkorrektur und keine Änderung der Anwendungsversion erforderlich.** Kein produktiver Dienst und keine produktiven Kundendaten wurden verändert. Die acht Implementierungscommits sind mit exakten Hashes und Messages in `phase4a.commits` erfasst; der Dokumentationscommit folgt separat und wird im Abschlussbericht genannt. Keine bestehenden Commits wurden geändert. **Kein Push, Fetch, Merge, Tag oder Deployment ausgeführt. Keine weitere Modernisierungsphase begonnen.**

## Phase 4B Abschluss am 06.12.2026

Ausgangsstand war der saubere lokale Commit `b826c130a256dd4c6f04ddf234dae5fdc91204f8`, einschließlich der abgeschlossenen Phase 4A (`773578a6`). `origin/master` zeigte auf `f723c2426cd7641237bae35bdb0b4e0c9e4eae7b`. Anwendung **1.1.8**, SQL-Schema, M1/M2G, veröffentlichte Upgrade-Dateien und historische Inhalte bleiben unverändert. Neue maschinenlesbare Nachweise stehen ausschließlich im zusätzlichen Schlüssel `phase4b`; frühere Evidence-Schlüssel bleiben erhalten.

Während der Implementierung erschienen fremde, uncommittete Tagsystem-Änderungen im gemeinsamen Workspace. Sie wurden weder verworfen noch in Editorcommits aufgenommen. In `js/global.js` wurde ausschließlich der eigene E-Mail-Bestätigungshunk gestaged. Die Abschlussregression verwendet einen separaten lokalen Worktree von **`52a62167`**, ergänzt um die dokumentierten eigenen Browserfixture-Korrekturen. Dessen Composer-Abhängigkeiten stammen unverändert aus der vorhandenen lokalen Installation; Kundendaten und produktive Konfigurationen wurden nicht kopiert. Der aktuelle gemeinsame Workspace ist deshalb von diesem getesteten Editorstand zu unterscheiden.

Die parallele Tagsystem-Implementierung wurde anschließend unabhängig als `5baa04a0` (`share internal tag assignment and selection`) committed. Dieser fremde Commit gehört nicht zu Phase 4B; die Editorregression behauptet keine gemeinsame Freigabe dieses zusätzlichen Stands.

### Version, Herkunft und Lizenz

**TinyMCE 5.2.1 → 8.11.1 Community**, veröffentlicht am 03.12.2026, aus der offiziellen npm-Distribution. Die ausgewählten Laufzeitdateien sind bytegleich mit dem Original; npm-SHA512 und SHA256, der exakte Quelltag-Commit `5bc197e230d8d626ef1f1ae559bf82a10e758e67`, Archive und Sprachdatei sind in [TinyMCE/sources.json](../library/TinyMCE/sources.json) nachgewiesen. Gebündelt ist DOMPurify **3.5.0**. Deutsch stammt bytegleich aus dem offiziellen Community-Sprachpaket, Englisch aus dem Kern. Keine TinyMCE-Vendorpatches, Premium-Plugins, Cloudschlüssel, kommerziellen Dienste oder zusätzliche Anwendungslaufzeit-Abhängigkeiten.

Die [offizielle Versionshistorie](https://www.tiny.cloud/docs/tinymce/latest/changelog/), [Supportregelung](https://www.tiny.cloud/docs/tinymce/latest/support/), [Migrationsanleitung](https://www.tiny.cloud/docs/tinymce/latest/migration-from-5x-to-8x/) und [GPL-Konfiguration](https://www.tiny.cloud/docs/tinymce/latest/license-key/) wurden vor der Integration geprüft. Die aktuelle 8.x-Reihe ist die geeignete Community-Basis; Premium-Support-Enddaten sind keine Zusage kostenloser Community-Wartung bis zu diesem Datum. Weitere 8.x-Sicherheitsupdates müssen beobachtet werden.

TinyMCE **GPL-2.0-or-later** lässt für die Kombination mit DEWAWI **GPL-3.0-or-later** die Wahl von GPLv3 zu; konfiguriert ist `license_key: 'gpl'`. Für DOMPurify wird die angebotene GPLv3-kompatible Apache-2.0-Option verwendet. Hinweise und Lizenztexte bleiben lokal erhalten. Die [lokale Lizenz-/Quellcodeseite](../library/TinyMCE/source.html), im Editorstatus verlinkt, stellt vollständigen TinyMCE-Quellcode einschließlich Monorepo-Modulen, Buildskripten und Lockdatei, DOMPurify-Quellcode, deutsche Übersetzung und die eigene Integration bereit. Gemeinsames JavaScript wird unminifiziert direkt verlinkt. Das deterministische Integrationsarchiv wird mit `python3 tools/editor-sources.py` erzeugt und mit `--check` auf Übereinstimmung geprüft. Die unveränderte Distribution wurde nicht aus den Quellen neu gebaut; ein eigener byteidentischer Build wird nicht behauptet.

Kommerzieller SaaS-Betrieb ist mit der gewählten GPL-Ausgabe vereinbar; die Auslieferung des Browser-JavaScripts vermittelt Kopien und verlangt passende Quellen und Hinweise. Reiner serverseitiger Netzwerkbetrieb erzeugt keine zusätzliche AGPL-artige Pflicht. Weitergegebene DEWAWI-Kopien behalten ihre GPL-Pflichten. Betreiber müssen die passenden lokal erreichbaren Quellen, Hinweise und Integrationsdateien gemeinsam mit den Assets ausliefern und dürfen keine widersprechenden Beschränkungen hinzufügen. Es wurde keine kommerzielle Lizenz gekauft.

### Konfiguration, Speicher- und HTML-Vertrag

Der vorhandene View-Helper bleibt die zentrale Konfiguration. Das kleine unminifizierte `js/editor.js` übernimmt den bisherigen Editor-Speichervertrag und lädt TinyMCE erst bei einem wirklichen `textarea.editor`, einmal je Fenster. `silver`, DOM-Modell, Standardicons und `oxide`/`default`-CSS werden lokal geladen. Die bisherigen Plugins **lists/link/code** und Toolbarfunktionen bleiben erhalten; **`styleselect` wird `styles`**. Menubar bleibt aus, Höhe 450, Deutsch/Englisch und Root-/Unterpfad werden berücksichtigt. Promotion ist deaktiviert; vorhandene Attribution und GPL-Quellcodezugang bleiben sichtbar. Kern, Sprachdatei, Modul und abhängige Editorressourcen erhalten Cacheversionen.

- Initialisierung vergleicht normalisierten Editorinhalt, erhält aber die ursprünglichen Textarea-Bytes. Öffnen, Anzeige und unangetastete native Formularübermittlung schreiben keine normalisierten Bestandswerte zurück. Erst tatsächliches Bearbeiten darf den vorhandenen HTML-Inhalt normalisieren.
- Jede Instanz besitzt einen eigenen 1.000-ms-Timer. Eingabe, Formatierung, Paste, Quelltext, Undo/Redo synchronisieren das bestehende Feld und verwenden weiter das zentrale synchrone `edit()` mit dessen CSRF-/Fehlervertrag. Nur ausdrückliches positives `ok`/`saved` bestätigt den gesendeten Snapshot. Fehlende, mehrdeutige, abgelehnte oder fehlerhafte Antworten bleiben ungespeichert.
- Felder und Formulare mit `data-autosave="false"` bleiben explizit; TinyMCE-Submit-/Unload-Hooks sind deaktiviert, damit sie keine unbestätigten Änderungen als gespeichert markieren. Native Übermittlung enthält weiterhin den Feldinhalt und das vorhandene CSRF-Feld. Andere erfolgreiche Auto-Saves dürfen ihre offenen Änderungen nicht löschen.
- Der bestehende E-Mail-Sender bestätigt nur bei positiver Serverantwort den tatsächlich gesendeten Body. Ein Fehler, ein inzwischen neuerer Body oder ein anderes offenes Formular bleibt dirty. Versandentscheidung, Sperren, Historie, Anhänge und Retry-Verhalten wurden nicht umgebaut.
- Readonly/disabled, Beleg-/Positionssperren und entfernte Elemente können nicht auto-speichern. Dynamische Felder werden einmal initialisiert; Entfernung verwirft Timer und Editorinstanz. Die notwendige Firefox-Anpassung für entfernte Iframes nutzt öffentliche Editor-Events, keinen Vendorpatch.

Der [HTML-Vertrag mit Verbrauchern](editor-html-contract.md) unterscheidet Artikel-/CMS-/Shop-HTML-Schemas, Belegtexte, E-Mail-Body und autorisierte Rohdateibearbeitung. Kontakt-/Kampagnenseiten werden nicht pauschal in zusätzliche HTML-Felder umgewandelt. Clientseitige Element-, Attribut-, CSS- und URL-Zulassungen bleiben unverändert; DOMPurify bleibt aktiv. Serverseitige Filterung, Textarea-Escaping, Berechtigungen, Mandanten-/Medienfreigaben und öffentliche Ausgaberegeln bleiben maßgeblich. Es gibt keine neue allgemeine HTML-Sanitizer-Schicht und keine automatische Neuberechnung oder Umschreibung historischer Inhalte/PDFs.

Die tatsächlichen Klassenzuweisungen betreffen insbesondere die drei Artikel-Shopbeschreibungslängen, neun Verkaufs-/Einkaufs-/Prozess-Belegarten mit Header/Footer, Aufgaben-Header/Footer mit eigenem HTML-Schema, E-Mail-Body, CMS-Seiten/Kategorien/Tags, Shop-Kontakt/Footer, Shopkategorien sowie fünf Blockdefinitionen in `DEEC_Site_Block`. Die vollständigen Fundstellen und Helperaufrufe stehen im Evidence-Inventar; gewöhnliche Beschreibungs-/Notizfelder bleiben bei ihrem bisherigen Format.

### Datei- und Medienmanager

Der bisher bei aktivierter Textbearbeitung nachgeladene **CKEditor 5 Classic 12.1.0 vom externen CDN entfällt vollständig aus beiden aktiven Managerpfaden**. Beide Manager nutzen denselben lokalen Helper und dieselbe TinyMCE-8-Distribution in ihrem eigenen Fenster/Iframe. Autorisierte `.html`-Fragmente erhalten Rich-Text-Bearbeitung; vollständige Dokumente mit Doctype/HTML/Head/Body behalten den Quelltexteditor, damit ihre Dokumentstruktur erhalten bleibt. Andere bisher erlaubte Textformate und Konfigurations-/Erweiterungsgrenzen bleiben unverändert. Es wurde keine zusätzliche Dateitypbearbeitung freigeschaltet.

Beim Einlesen entfällt das alte, datenverändernde `stripslashes`; die Textarea-Ausgabe wird korrekt escaped. Der gemeinsame vorhandene Manageradapter übernimmt die ausdrückliche Speicherung. Doppelte Requests werden verhindert; nur die vorhandene übersetzte Erfolgsantwort bestätigt das Schreiben. HTTP-Fehler und HTTP-200-Schreibfehler lassen Inhalt und Modal offen. Eine verspätete Bestätigung löscht keinen neueren Text. Fehlermeldungen erscheinen im vorhandenen Modal; Erfolg öffnet erst nach dessen Cleanup. Die kleine Fokuskorrektur betrifft ausschließlich die TinyMCE-Zusatzdialoge des offenen Managereditors und funktioniert auch mit WebKits jQuery-Fokusereignissen. Frühere jQuery-Kompatibilitätspatches bleiben erhalten; **neun** Schritte einschließlich der zwei neuen Delegierungen sind mit ihren jeweiligen Baselines/Hashes bytegenau reproduziert. Der Managerblock ist separat lokal committed (`7f811ffc`).

Wesentliche Dateien: `application/views/helpers/TinyMCE.php`, `js/editor.js`, der kleine Bestätigungshunk in `js/global.js`, `application/controllers/MediaController.php`, `js/filemanager.js`, beide `ajax_calls.php`/minifizierten `include.js`, DE-/EN-Managerübersetzungen, `library/ManagerAssets/compatibility-patches.json`, `library/TinyMCE/`, Quellarchivtool, HTML-Vertrag und Regressionstests. **58 alte TinyMCE-Dateien mit 1.254.870 Bytes** entfallen; die [vollständige Entfernungsliste mit Ausgangs-SHA256](phase4b-removed-files.tsv) ist gegen `b826c130` geprüft. Zehn alte Pfade werden durch aktuelle Dateien ersetzt. Das Assetinventar enthält **117** Einträge statt 114 und bezieht sich auf den Editorstand, ohne fremde Tagsystem-Assets. Vollständige Änderungslisten stehen im Evidence-Abschnitt.

### Ressourcen und CSP

Gemessen mit deaktiviertem Cache, einer echten Editorinstanz, gleichem Layout und lokalem HTTP: Summe editorbezogener JS-/CSS-`encodedBodySize` einschließlich beider Iframe-Stylesheets und des neuen Integrationsmoduls. Andere Seitenassets, Bilder, Quellenarchive und HTTP-Header sind nicht enthalten; die Werte sind keine komprimierte Produktionsbandbreitenprognose. Root-/Unterpfad und ERP/Plain ergeben dieselben Editorwerte.

| Sprache | TinyMCE 5: Requests / Bytes | TinyMCE 8 einschließlich Modul: Requests / Bytes |
| --- | ---: | ---: |
| Deutsch | 9 / 1.000.300 | **12 / 1.485.247** |
| Englisch | 8 / 984.468 | **11 / 1.468.637** |

Der aktive Editor wird damit größer: DE **+484.947 Bytes**, EN **+484.169 Bytes**, jeweils drei zusätzliche Ressourcen. Das neue DOM-Modell und die separate Iconbibliothek gehören zur 8er-Architektur. Seiten ohne Editorfeld laden keinen TinyMCE-Kern; bei bereits eingebundenem Helper bleibt nur das **5.759-Byte-Modul**. Die angebotenen GPL-Quellarchive werden beim Öffnen des Editors nicht geladen. Für den früheren bedingten CKEditor-CDNpfad wird mangels gleichwertiger Vorhermessung keine quantitative Einsparung behauptet.

Tatsächlich nötig sind lokale JS-/CSS-Ressourcen, die Inline-Helperkonfiguration, die bestehende jQuery-Scriptausführung, gleiche Herkunft für den `about:blank`-Editoriframe sowie dynamische Inline-Stile. Bilder verwenden die vorhandenen, schemaabhängigen Ressourcenregeln. Data-Paste und automatischer Upload bleiben deaktiviert; keine neue Blob-/Cloud-Freigabe ist für die geprüften Abläufe erforderlich. Eine spätere Nonce/CSP-Umsetzung muss auch die Inline-Konfiguration und jQuery-Scriptausführung berücksichtigen. Es wurde **keine globale CSP aktiviert**, kein pauschales `unsafe-eval`, kein Wildcard-CDN und keine neue Browserfreigabe hinzugefügt. Die offiziellen [TinyMCE-Sicherheitshinweise](https://www.tiny.cloud/docs/tinymce/latest/security/) ersetzen keine Prüfung der gesamten bestehenden Anwendung.

### Tatsächlich ausgeführte Abschlussprüfungen

Die vollständigen Befehle, Laufzeiten, Ausgaben/Prüfsummen, Zwischenfehler und erfolgreichen Wiederholungen stehen im zusätzlichen Evidence-Abschnitt. Tests laufen ausschließlich mit lokalen temporären HTTP-/DB-/SMTP-Diensten und synthetischen Daten.

| Prüfung | Ergebnis / Vergleich zur Phase-4A-Baseline |
| --- | --- |
| Gemeinsame Matrix PHP 8.2.36 / 8.3.6 | **34/34 je Runtime** nach Behebung der dokumentierten Testumgebungsprobleme; fachliche Assertions bleiben erhalten |
| Bestehende Chromium-/Firefox-/WebKit-Basis | **420 je Browser**; explizites Warten auf den jetzt bedarfsabhängig geladenen Editor verhindert das frühere zeitabhängige Überspringen von Assertions |
| Neue echte TinyMCE-Regression | **528 je Browser**, acht Kontexte aus Root/`/erp`, ERP/Plain und DE/EN; reale Tastatureingabe, Toolbar, Source/Paste, Dirty-/Fehler-/CSRF-Vertrag, native Formulare, mehrere/dynamische/entfernte/gesperrte Instanzen und E-Mail-Snapshots |
| Neue echte Manager-HTML-Regression | **180 je Browser**; beide Manager, Root/Unterpfad, DE/EN, echte lokale Dateischreibvorgänge, Source-Dialogfokus, unberührte Bytes, Schreib-/CSRF-/Rechte-/Mandantenfehler, verzögerte Bestätigung und Quellcodedownloads |
| Manager-Desktop / Touch | **197 / 205**, unverändert gegenüber Phase 4A, einschließlich Upload, Auswahl und Downloads |
| HTML und TCPDF | **78 HTML-/Full-/Partial-/Display-/Filterprüfungen je Runtime**; zusätzlich **104** Prüfungen realer TinyMCE-Ausgabe durch Formularfilter/Persistenz und echten TCPDF-Header/Footer je Runtime; **1.204** bestehende reale TCPDF-Positionssetprüfungen |
| CSRF | **298 Komponenten- und 134 HTTP-Prüfungen je Runtime**, zusätzlich je 37 Browserprüfungen in drei Kontexten |
| Apache-Dateigrenzen | **8.654 Prüfungen / 4.017 PHP-/Includedateien je Runtime**, gegenüber 8.650 / 4.015 in Phase 4A: zwei zusätzliche PHP-Regressionstests werden in beiden Basispfaden geprüft |
| Zahlen / SMTP | **356 Zahlenparserprüfungen und 19 isolierte SMTP-Fälle je Runtime**, unverändert erfolgreich |
| Archiv / Öffentlichkeit / weitere UI | **266** Archivvollständigkeitsprüfungen und vollständige Integritäts-/Revisions-/Korrekturschutzregression; 79 öffentliche Frontendprüfungen; je **2.031** Benachrichtigungsprüfungen bei 1280/390 px regulär und Plain; Geocoding-, Kontaktimport- und Zahlenformatierungsproben erfolgreich |
| Syntax / Herkunft / Quellen | Geänderte PHP-Dateien auf beiden Runtimes, Python-AST, **14** Vendor-/Sprachdateihashes, npm-SHA512, lokale Quellarchive, Integrationsarchiv und **neun** Managerpatch-Schritte erfolgreich geprüft |

Die drei historischen Testfehler (`list-ordering.php`, PHP- und Browser-Benachrichtigungen) sowie die in Phase 4A behobenen Parser-, SMTP- und Importmock-Probleme bleiben behoben. Die Browser-Pasteprüfung verwendet den tatsächlichen TinyMCE-Pastebefehl mit formatiertem Inhalt; plattformspezifische OS-Zwischenablageberechtigungen sowie Word-/Excel-Clipboardvarianten sind damit nicht vollständig abgedeckt. Die zusätzliche PDF-Kette verwendet tatsächliches Browser-HTML, den echten Save-Service mit isolierter In-Memory-Persistenz und den tatsächlichen Renderer; nur die bekannte Fixture-Bild-URL wird für TCPDF auf eine lokale Testdatei abgebildet. Produktionsdaten und archivierte Kundendokumente wurden nicht gelesen oder verändert.

### Zwischenfehler, Grenzen und manuelle Nacharbeiten

Der separate Worktree enthielt zunächst keine installierten, unversionierten Composer-Abhängigkeiten; der Excel-Parserlauf konnte daher den Autoloader nicht laden. Die unveränderten vorhandenen Abhängigkeiten wurden für diesen Teststand verlinkt und die betroffenen Läufe erfolgreich wiederholt. Bei hoher paralleler Browserlast liefen zwei alte Chromium-Dump-DOM-Proben in ihren unveränderten 30-Sekunden-Timeout; die sequenzielle Wiederholung besteht. Eine neue Tastaturprobe prüfte den Dirty-State zunächst erst nach dem WebDriver-Roundtrip und konnte dadurch eine bereits erfolgte Bestätigung sehen; sie erfasst diesen Zustand jetzt direkt beim tatsächlichen Input vor dem Debounce. Die alte Basisfixture wartete nur bedingt auf bereits vorhandenes `tinymce`; sie wartet jetzt ausdrücklich auch auf den konfigurierten Lazy-Loader. Keine fachliche Assertion wurde entfernt. Frühere Manager-/Iframe-/Fokus- und Fixture-Zwischenfehler sind getrennt von den abschließenden erfolgreichen Läufen erhalten.

TinyMCE kann bei wirklicher Bearbeitung HTML nach seinen aktuellen Sicherheitsregeln normalisieren; das ist keine Bestandsmigration. Deutsche Community-Übersetzungen können für neuere Dialogtexte englische Fallbacks enthalten. Vollständige HTML-Dokumente bleiben ausdrücklich Quelltextbearbeitung. Alte Browser und sämtliche optionalen Managerplugins sind nicht pauschal freigegeben. TCPDF, formatCurrency, Datepicker, Autosize, pChart und der übrige Managerbestand bleiben ihre bisherigen Wartungsaufgaben. Die isolierte Regression ist keine Produktivfreigabe und deckt keine produktiven individuellen Inhalte oder alle Betriebssystem-Clipboardvarianten ab.

Für eine spätere Betreiberübernahme: Backend/Helper, Integrationsscripts, Managerpatches, TinyMCE-Laufzeit, passende Quellarchive und Lizenztexte atomar ausliefern; die entfernten Dateien auch auf dem Ziel entfernen. Caches erneuern und ERP-/Plain-/Managerfenster neu öffnen. Prüfen, dass die lokale Lizenz-/Quellcodeseite und Archive unter Root und Unterpfad erreichbar bleiben. In Staging reale Rollen/Mandanten, typische DE-/EN-Bestandsinhalte, Beleg-/Mail-/Managerabläufe, Browser-Zwischenablage und etwaige individuelle CSP prüfen. Die vorhandenen technischen Betriebsanforderungen an PHP-Erweiterungen, Dateirechte, Upload/SMTP/TLS bleiben bestehen.

**Keine SQL-Migration, keine manuelle Inhalts-/Datenkorrektur und keine Versionsänderung erforderlich.** Die drei Implementierungscommits und ihre exakten Messages stehen in `phase4b.commits`; der abschließende Nachweiscommit wird im Abschlussbericht genannt. Die fremde Tagsystem-Arbeit bleibt außerhalb dieses Auftrags und seiner Validierung. **Kein Push, Fetch, Merge, Tag, Deployment oder produktiver Eingriff. Keine weitere Modernisierungsphase begonnen.**

## Phase 4C Kompatibilitätsprüfung am 06.12.2026

**Ergebnis: keine Laufzeitmigration.** TCPDF **6.8.0** bleibt aktiv. Die geprüfte offizielle Kompatibilitätsfassade **7.0.29** über **tc-lib-pdf 8.90.1** erfüllt die bestehenden Dokumentenverträge noch nicht. Der Auftrag erlaubt für diesen Fall ausdrücklich einen belegten Abbruch der Integration mit begrenzter Folgeempfehlung. Deshalb wurden weder Root-Composerdateien, produktiver Renderer, TCPDF-Konfiguration, Schriftbestand noch Archivlogik geändert oder alte Bibliotheksdateien entfernt. Es gibt keine automatische Fallbackumschaltung und keine dauerhafte zweite PDF-Laufzeitarchitektur.

Ausgangspunkt war `33903c24`, mit fremden uncommitteten Tagsystem-/Verwaltungsarbeiten im gemeinsamen Workspace. Die Gesamtregression läuft im separaten Worktree am eindeutigen Commit **`774a0d13`**, der den vollständigen bereits committeten Anwendungsstand und die neuen synthetischen PDF-Prüfwerkzeuge enthält. Spätere fremde Arbeiten bleiben ausgeschlossen und unverändert. Alle früheren Evidence-Schlüssel bleiben erhalten; der neue Abschnitt heißt `phase4c`.

Die veröffentlichte Anwendung ist **1.1.8 vom 20.11.2026**. Diese Arbeiten gehören zur Entwicklung **1.1.9**; der Versionsmarker bleibt bis zur gesonderten Freigabe 1.1.8. SQL-Schema, M1/M2G, historische Upgrade-Dateien und Kunden-/Archivdaten sind nicht Gegenstand einer Änderung.

### Architekturentscheidung und tatsächlich gemessene Blocker

Die [technische PDF-Dokumentation](pdf-engine-compatibility.md) beschreibt Erzeugung, Ausgaben, Original-/Cachepfade, atomare Veröffentlichung, Rekonstruktion, Ansichts-/Korrekturbelege, Anhänge, direkte Artikel-/Katalogverbraucher, Fonts und Ressourcen. Die drei Hauptverbraucher verwenden **49 Methodenschreibweisen** einschließlich Groß-/Kleinschreibungsvarianten; alle erscheinen im offiziellen TCPDF-7-Mapping. Das allein genügt nicht als Kompatibilitätsnachweis.

- Die Fassade bereinigt bei `Output(..., 'F')` den Stagingnamen `.pdf-staging-123` zu `_pdf-staging-123`. Die verlangte Datei bleibt leer. Die vorhandene Vollständigkeitsprüfung verweigert korrekt die Veröffentlichung; diese Schutzprüfung wurde nicht gelockert.
- Die isolierte Drei-Spalten-`MultiCell`-Probe am Seitenende erzeugt **vier statt zwei Seiten**, mit anderem Seiten-/Cursorzustand. Der Effekt ist auf PHP 8.2 und 8.3 reproduziert und betrifft den Vertrag der Positionsspalten neben langen Beschreibungen.
- Im nur temporären Versuch wurden exakte String-/Stagingausgabe, kanonische Bold-Familien und eine kleine Zeilenanfangsprüfung erprobt. Danach bleiben im vollständigen Vergleich **sechs fehlgeschlagene Prüfungen**: zwei fehlende `K-600`-Artikelnummern und neue leere Seitenkörper in vier Varianten. Englische ungruppierte Angebote wachsen **9 → 11 Seiten**; ohne diese begrenzten Anpassungen waren es **16**. Dies sind keine akzeptierten Layoutkorrekturen.
- Die unveränderte Positionsset-Suite erreicht nach dem Versuch ihre letzte alte Layoutassertion und scheitert an den Koordinaten. Die bisherigen Inhalte/Seitenzeilen bleiben in diesem kleinen Fixture vorhanden, aber Zellhöhen driften, zum Beispiel **45,969 → 45,731 mm**. Die alte Assertion und Referenzdatei bleiben unverändert.

Damit wird TCPDF 7 als zunächst risikoärmster Zwischenweg geprüft, derzeit aber nicht aktiviert. Die direkte native Engine erzeugt unter beiden PHP-Versionen ein gültiges PDF mit dem vorhandenen FreeSans-Programm; zehn von elf exemplarisch geprüften alten API-Operationen sind jedoch keine direkten nativen Methoden. Ein zuverlässiger nativer Port erfordert einen ausdrücklichen Umbau der Text-/Tabellen-/Seitenführung und der direkten Artikelansichten. Ein eigener allgemeiner Kompatibilitätsnachbau oder eine ungeprüfte Portierung wird nicht ausgeliefert.

### Referenzbestand, Beträge und visuelle Ergebnisse

**30 synthetische Dokumente / 172 Referenzseiten** umfassen neun Belegarten, DE/EN, EUR/USD/CHF, zwei Mandanten/Briefköpfe/Logos, ein- und mehrseitige Layouts, lange Beschreibungen, HTML, technische Daten, Optionen, Bilder, Gruppen, Preisunterdrückung, 8,5-%-/Festbetragsrabatte, gemischte Steuersätze und Kopievermerke. Referenzwerte, Quellen-/Font-/PDFhashes, erwartete Seitengrößen und weitere Messwerte sind in [pdf-engine-baseline.json](../tests/documents/fixtures/pdf-engine-baseline.json) eingefroren. Die bestehenden Visualfixtures behalten ihren normalen Modus; `engine-review` ergänzt den gezielten Bestand.

Die alte Engine liefert auf PHP 8.2.36 und 8.3.6 **1.188 erfolgreiche Vergleichsprüfungen**; sämtliche **172 gerasterten Seitenbilder sind pixelgleich**. Der begrenzte neue Versuch umfasst **178 Seiten** und scheitert an sechs Prüfungen. Neue PDF-Bytes müssen nicht gleich sein. Geprüft wurden unter anderem Poppler-Text/Fonts/Bilder/BBox, A4-Geometrie, unveränderte Originalbytes der Testartefakte, Ghostscript-Parsing und alle gerenderten Seiten bei 72 dpi. Bilddifferenzen werden gemessen und ausgewählte Problemseiten tatsächlich visuell geprüft; es gibt keinen pauschalen Pixel-Schwellenwert als Freigabe.

Die kompletten Berechnungs-/Payloadmanifeste und alle extrahierten Geldbeträge einschließlich ihrer Vorkommenszahlen bleiben gleich. Neue Enginefehler sind keine Preisneuberechnung. Gemischte Steuergruppen werden wie bisher einzeln dargestellt; ein nur im Datenmodell vorhandener aggregierter Steuerbetrag wird nicht fälschlich als zusätzliche gedruckte Zeile verlangt. Redundante alte Bold-Deskriptoren werden beim Fontvergleich als dieselbe Originalschrift bewertet; Rohlisten bleiben erhalten. Zwei schon in der alten No-Price-Baseline sparse/leere Seiten werden gesondert erfasst und nicht dem neuen Renderer angelastet.

### Abhängigkeiten, Schriften und Sicherheitsgrenzen

Die isolierte Composerprüfung ergänzt **15 Pakete**, ohne eine der sieben bisherigen Anwendungspaketversionen zu verändern. Exakte Kandidaten-Manifeste/Locks sind ausschließlich unter `tests/documents/fixtures/` versioniert. Die [technische Dokumentation](pdf-engine-compatibility.md#dependencies-licensing-and-fonts) und Evidence enthalten alle Paketversionen, Herkunft, Lizenzen, PHP-Anforderungen und Platform-Checks. Composer **2.11.3** wurde aus offizieller Quelle mit SHA256 verifiziert. Installationsscripts und Plugins waren deaktiviert. Der gelockte Kandidatenaudit meldet keine Advisories; dies hebt die ausdrückliche Upstream-Abkündigung von TCPDF nicht auf. 7.x erhält nur Sicherheits-/kritische Kompatibilitätswartung, 6.x keine Sicherheitswartung.

LGPL-3.0-or-later der neuen Bibliotheken ist mit DEWAWI GPLv3 vereinbar. Die vorhandenen FreeSans-/DejaVuSans-TTF-Programme wurden aus den bisherigen acht `.z`-Dateien unverändert extrahiert und mit dem offiziellen Importer in das neue Fontmodell konvertiert. Vier Helvetica-Corevarianten stammen aus dem verifizierten offiziellen Core-Font-Mirror. Originalprogramme/Hashes und bestehende Fontlizenzen bleiben maßgeblich; keine ungeeignete Standardschrift wurde als Ersatz aktiviert. Die Quellen-/Font-Erzeugung ist ein ausdrücklicher lokaler Buildschritt, kein impliziter Composer-Scriptlauf und kein Download beim PDF-Rendern. Vollständige Betriebsprovisionierung aller optionalen Fonts bleibt Teil einer später tatsächlich akzeptierten Integration.

Die neue File-Helper-Standardeinstellung erlaubt keine externen Hosts. Die Fassade erweitert lokale Zugriffe jedoch unter anderem um CWD/Scriptverzeichnis und `/tmp`; das ist keine mandantengebundene Medienrichtlinie. Vor Aktivierung sind eng geprüfte Ressourcenpfade für berechtigte Medien, ausgewählte Logos, Fonts/Fallbacks und temporäre Dateien erforderlich. Weder diese Richtlinie noch HTML-/CSRF-/Mandantengates wurden durch die fehlgeschlagene Probe geändert. Der aktuelle Altbestand behält seine bisherigen Risiken.

### Abschlussregression und Grenzen

Die Gesamtmatrix wurde auf `774a0d13` mit beiden CLI-Runtimes vollständig ausgeführt. Nach erfolgreicher sequenzieller Wiederholung der alten Chromium-Timeouts bestehen **32/34 Basistestläufe je Runtime**, nicht 34/34. Die beiden Tag-Fehler sind **am unveränderten Ausgangsstand `33903c24` reproduziert**: `tenant-access.php` scheitert am neuen internen Tag-Ausschlussprädikat im Mock, `tenant-access-http.py` am HTTP-500 des Tag-Löschfixtures. Kein PDF-Laufzeitcode wurde geändert, und die fremden Mocks/Tag-Routen wurden nicht angepasst. Phase 4B hatte ihren Komponentenstand vor diesen Tag-Commits isoliert geprüft; die Ergebnisse dürfen nicht gleichgesetzt werden.

Die ausgeführten Befehle, Runtime-/SAPI-Grenzen, Ausgaben, fehlgeschlagenen Kandidaten-/Umgebungsläufe und erfolgreichen Wiederholungen stehen im Evidence-Abschnitt. Die vorhandenen Apachefixtures laden fest das lokale **PHP-8.3-Modul**, auch wenn der umgebende CLI-Matrixlauf PHP 8.2 nutzt. CLI und dynamische PHP-Builtin-Testserver wurden mit der jeweiligen 8.2-/8.3-Runtime geprüft; ein Apache-8.2-Test wird nicht behauptet.

Die bestehenden PHP-8.2-Testwerkzeuge hatten zusätzlich Diagnosen auf STDOUT ausgegeben, die Worker-JSON und HTTP-Header beeinflussen können. Die betroffenen Archivläufe werden mit unveränderten Assertions und einer ausschließlich temporären Testkonfiguration `display_errors=stderr` wiederholt; sämtliche Diagnosen bleiben protokolliert. Dies ist keine Änderung einer Produktiv- oder Systemkonfiguration. Maßgeblich sind die einzelnen finalen Ergebnisse im Evidence-Abschnitt, nicht eine pauschale Aussage, jede Zusatzsuite sei schon im ersten Lauf grün gewesen.

Die genaue Diagnose der Wiederherstellungsprobe am Ausgangscode ergibt **HTTP 200 mit eingeblendeter Fatal-Fehlerausgabe, aber unverändert 9 Archivdatensätze vor/nach dem simulierten Insertfehler**. `display_errors=stderr` behebt die Worker-Ausgabe, reicht für diesen Builtin-HTTP-Fatalfall jedoch nicht. Die abschließende private Konfiguration **`display_errors=0, log_errors=1`** entspricht der vorhandenen Produktionsvorgabe; damit bestehen beide PHP-8.2-Archivzusatzsuiten mit unveränderten Assertions. Fehler bleiben in den Protokollen sichtbar. Keine System-/Produktionskonfiguration wurde geändert.

| Abschließende Prüfung | Tatsächliches Ergebnis |
| --- | --- |
| Gemeinsame Matrix | **32/34 je CLI-PHP-Version**; zwei am Ausgangscommit reproduzierte Tag-Fehler bleiben separat offen |
| Bestehende Positionsset-/TCPDF-Regression | **1.204 je PHP-Version**, einschließlich unveränderter alter Layoutassertion |
| Reproduzierbarer Legacybestand | **1.188** erfolgreiche Cross-Runtime-Prüfungen, **30 PDFs / 172 pixelgleiche Seiten** |
| Neuer Kandidat | Staging-/Drei-Spalten-Abweichung auf beiden Runtimes; **sechs** verbleibende Inhalts-/Leerstellenfehler nach dem begrenzten Versuch; nicht freigegeben |
| Archiv | **266 Vollständigkeitsprüfungen je Runtime**; Integrität, Revisions-/Korrektur-/Anhangsschutz, Review/Rekonstruktion und responsive Browserpanels erfolgreich; PHP 8.2 nach dokumentierter Diagnosekanal-/HTTP-Konfigurationsnormalisierung |
| Berechnung / Zahlen / Mail | **742** bestehende Rechenprüfungen in jeder Matrix, **356** Zahlenparserprüfungen und **19** isolierte SMTP-Fälle je Runtime |
| CSRF | **298 Komponenten- und 134 Builtin-HTTP-Prüfungen je Runtime** |
| HTML / Editor / PDF | **78 HTML- und 104 Editor-bis-PDF-Prüfungen je Runtime**, frischer echter Chromium-Editorlauf **528**; keine Konsolenfehler |
| Sprache / UI | Reale DE-/EN-PDF-Sprachprüfung, aktuelle Dokumenten-/Archivpanels sowie **2.031 Benachrichtigungsprüfungen je Breite/Runtime** nach sequenzieller Wiederholung der Last-Timeouts |
| Apache / Syntax | **8.656 Fälle / 4.018 PHP-/Includedateien** im vorhandenen Apache-8.3-Harness; der zusätzliche CLI-Probe-PHP-Test erklärt +2 Fälle/+1 Datei. Zwei geänderte/neue PHP-Tools je Runtime und Python-AST fehlerfrei |

### Ergebnis und begrenzter Folgeauftrag

Der erste lokale Auftragscommit ist **`774a0d13 establish pdf rendering baseline`**. Ein eigener Abschlusscommit dokumentiert die nicht freigegebene Migration, finale Prüfstände und den reproduzierbaren abgelehnten Versuch. Geändert wurden nur Test-/Referenz-/Dokumentationsdateien. **Keine Laufzeitdatei oder alte Engine wurde entfernt.** Bereits archivierte Originale bleiben unverändert; veröffentlichungs-, Vollständigkeits-, Korrektur-, Rekonstruktions- und Anhangsschutz wurden nicht abgeschwächt.

Der nächste begrenzte PDF-Auftrag sollte zunächst den belegten Seiten-/Cursorvertrag mit den Minimalproben und dem 30-PDF-Bestand zuverlässig lösen, wahlweise durch verifizierte Upstreamkorrektur oder einen ausdrücklich geplanten nativen Tabellenrenderer-Pilot. Vor jeder späteren Übernahme müssen exakte Stagingausgabe, Font-Build/Bereitstellung, Mandanten-Ressourcenpolicy, sämtliche direkten Verbraucher und die vollständige Archiv-/Gesamtregression bestehen. Die unabhängigen Tag-Testreparaturen gehören zu ihrem eigenen Auftrag. Es besteht **kein neuer produktiver Installations-, SQL-, Font-Deployment- oder Datenkonvertierungsschritt** aus dieser Prüfung.

**Kein Push, Merge, Tag, Deployment oder produktiver Datenzugriff. Keine weitere Modernisierungsphase begonnen.**

## Phase 4C.2 – Native PDF-Migration am 06.12.2026

Der native Integrationsauftrag ist abgeschlossen. **tc-lib-pdf 8.90.1** ersetzt **TCPDF 6.8.0** in sämtlichen vorhandenen Standardverbrauchern; die abgelehnte **TCPDF-7.0.29-Fassade** wird nicht eingebunden. Die bisherigen Phase-4C-Vergleiche bleiben historische Nachweise. Veröffentlichte Version und Versionsmarker bleiben **1.1.8**, die Entwicklungslinie ist **1.1.9**. Es gibt keine SQL-/Datenmigration und keinen automatischen Rückfall auf die alte Engine.

`DEEC_Pdf` behält fachliche Payloads, Berechnungen, Berechtigungen, Archivierung, Rekonstruktion, Ansichts-/Diagnose-/Korrekturbelege und E-Mail-Verträge. Die technischen Renderingfunktionen liegen in `DEEC_Pdf_Renderer` und dem eng begrenzten `DEEC_Pdf_ItemRenderer`. Explizite Zeilen-/Seitenplanung erhält lange Beschreibungen, Artikelnummern, Positionsets, wiederholte Tabellenköpfe, Optionen, technische Merkmale, Produktbilder und Inhaltsverzeichnisse. Gespeicherte Beträge werden nicht neu berechnet. Große Folgeseitenlogos werden in den Kopfbereich eingepasst; Logo-Verlinkungen bleiben erhalten. Zusätzliche Regressionen decken zulässige NULL-Felder ohne Datenumschreibung, identische SKU-/Titel-/Beschreibungstexte ohne Inhaltsverlust und 31 lange HTML-Kopfvarianten ohne doppelte Tabellenköpfe ab.

Die Engine liefert vollständige PDF-Bytes. DEWAWI schreibt den tatsächlichen Stagingpfad einschließlich kurzer Schreibvorgänge vollständig und prüft Fehler beim Schreiben/Flush. Vorhandene Vollständigkeits-, Sync-, Hash-, Cleanup- und konkurrierende Veröffentlichungsprüfungen bleiben erhalten. Historische Kundenoriginale und bereits archivierte Anhangsbytes werden nicht konvertiert oder neu erzeugt.

| Abschlussprüfung auf `22d0dbe9` | Ergebnis |
| --- | --- |
| Gemeinsame Matrix, PHP 8.3.6 / 8.2.36 | **34/34 Testläufe je Runtime**, einschließlich der abgeschlossenen parallelen Update-Änderungen aus `524af249` |
| PDF-Referenz | **1.188 Prüfungen je Runtime**, 30 alte PDFs / 172 Seiten; 30 native PDFs / 181 Seiten; alle sechs früheren Vergleichsfehler behoben |
| Native Cross-Runtime-Ausgabe | **181 pixelgleiche Seiten**, gleiche Texte, Fonts und Seitenzahlen zwischen PHP 8.2 und 8.3 |
| Positions-/PDF-Verträge | **1.204 je Runtime**; alte Koordinatenfixture und Assertions bleiben erhalten |
| Archiv / Zahlen / Transport | **266 / 356 / 19 je Runtime**; zusätzliche Integritäts-, Review-, Rekonstruktions-, Korrektur- und Original-/Anhangstests erfolgreich |
| HTML / Editor | **78 HTML- und 104 Editor-bis-PDF-Prüfungen je Runtime**; frischer echter Chromium-Editorlauf **528**, Manager-Editorlauf **180** |
| Native Ausgabe / Ressourcen / Verbraucher | **39** Bild-/Ressourcen-/Font-/Schreibprüfungen, **26** HTTP-Ausgabeprüfungen und **7.158** unabhängige Artikel-/Katalogprüfungen je Runtime |
| Syntax / Fonts / Abhängigkeiten | **33 PHP-/Includedateien je Runtime**, vier Python-ASTs; offline erzeugte Fonts einschließlich Manifest und Notices bytegleich; Plattformprüfungen und Advisory-Audit erfolgreich |

Die zusätzlichen neun nativen Seiten gegenüber der Legacy-Referenz entstehen durch gemessene Umbrüche, wiederholte Tabellenköpfe und zusammengehaltene Blöcke. Die Vergleichsmanifeste, Artikelnummern sowie Geldbeträge und ihre Vorkommenszahlen stimmen überein. Kompakt-/Titel-, lange Tabellen-, preislose, Summen-, Font-, Artikel- und gedrehte Katalogseiten wurden visuell geprüft. Eine historische Layoutidentität neu erzeugter Dateien wird nicht behauptet.

Composer ergänzt genau **14** gesperrte native Pakete; die sieben bisherigen Versionen bleiben unverändert. Quellen, Referenzen, deklarierte LGPL-Lizenzen und installierte Baumprüfsummen stehen im Evidence-Abschnitt. Die beabsichtigte exakte Engine-Version verursacht ausschließlich die dokumentierte Warnung bei strenger Composer-Validierung; normale Validierung und Plattformprüfungen bestehen. Acht unveränderte FreeSans-/DejaVuSans-TTF-Programme sowie 14 Core-Fonts werden mit Originalquellen, Prüfsummen und Notices versioniert. Der offizielle Importer erzeugt sie offline; HTTP-Anfragen laden oder erzeugen keine Fonts. Externe Ressourcenhosts sind leer; lokale Medien-/Upload-/Logo-/Markupzugriffe bleiben auf den ausgewählten Kontext begrenzt.

Die beiden bekannten Tag-Fehler waren veraltete SQL-Prädikat-/Transaktionsfixtures. `0d25316c` korrigiert ausschließlich drei Testdateien, erweitert Negativprüfungen und ändert keine Tag-Berechtigung. Die **279 CLI-Prüfungen je Runtime** und **168 HTTP-Prüfungen** bestehen in der Abschlussmatrix; die zusätzliche vollständige Tagregression bestand bereits auf dem separaten Fixturecommit.

Ein zusätzlich ausgeführter älterer Übersetzungs-SMTP-Test (`tests/translations/acceptance-mail.py`) bleibt unabhängig davon rot: Der Fixture fehlt der inzwischen erforderliche E-Mail-Suppression-Kontext; es werden null Nachrichten angenommen. Derselbe Fehler ist mit unveränderten Legacy-Test-, Transport- und Schutzquellen reproduziert. Die geforderten aktuellen 19 Transportfälle und Dokument-/Korrektur-Anhangstests bestehen. Diese Fixturepflege bleibt als separate Aufgabe offen; die Versand-/Schutzlogik wurde nicht verändert.

Die Apachefixtures verwenden ausdrücklich das vorhandene PHP-8.3-Modul, auch beim umgebenden CLI-8.2-Lauf. CLI und dynamische Builtin-HTTP-Server verwenden die jeweils ausgewählte Runtime. Ein Apache-8.2-Test wird nicht behauptet. Die PHP-8.2-Testkonfiguration bleibt ausschließlich temporär (`display_errors=0`, `log_errors=1`); System- und Produktionskonfigurationen bleiben unverändert.

Die Prüfung begann isoliert auf `df04aa3e`; abschließend wurde der Gesamtstand `22d0dbe9` in einem eigenen Worktree geprüft. Die lokalen Implementierungscommits sind `0d25316c` (`update tenant authorization fixtures`), `b90b1046` (`integrate native pdf engine`) und `8285676c` (`preserve pdf logo links`) sowie `22d0dbe9` (`fix native pdf edge cases`). Historische Evidence-Werte bleiben unverändert; der neue Abschnitt `phase4c2` enthält Befehle, tatsächliche Ergebnisse, Prüfsummen, Runtimegrenzen und die unabhängige Fixture-Lücke.

Manuell erforderlich ist bei einem separat freigegebenen Rollout die gemeinsame Bereitstellung von Composer-Lock/Abhängigkeiten, Renderer, Views, Fonts und Notices mit deaktivierten Scripts/Plugins, die tatsächliche Entfernung alter TCPDF-Dateien und die Erneuerung von PHP-Workern/OPcache gemäß vorhandenem Deploymentverfahren. Externe PHP-PDF-Templates mit TCPDF-Aufrufen benötigen vorab eine native Anpassung und Stagingprüfung; solche Kundentemplates liegen im Repository nicht vor. Beliebig große kundenspezifische Kopf-/Fußinhalte und weitere Fonts sind durch den synthetischen Korpus nicht zertifiziert. Details stehen in `docs/pdf-engine-compatibility.md` und `tools/pdf/README.md`.

**Kein Push, Merge, Tag, Release oder Deployment. Keine produktiven Datenbanken oder Kundenoriginale wurden verändert. Keine weitere Modernisierungsphase begonnen.**
