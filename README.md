# DEWAWI

## Description

DEWAWI ist ein Open Source Warenwirtschaftssystem mit Fokus auf schnelle und effiziente Unternehmensprozesse.

## License

It is free software; you can redistribute it and/or modify it under the terms of the GNU General Public License v3 or later, see http://www.gnu.org/licenses/gpl.html

## Requirements

  * PHP 8.2 or greater on a 64-bit platform (required by the bundled dependencies). Release 1.2.0 was verified with PHP 8.3.6 (CLI, Apache with mod_php); PHP 8.2 and 8.4+ were not verified for this release.
  * Database: MariaDB 10.5, 10.6, 10.11 or 11.4 with the default character set collations (`utf8mb3_general_ci`/`utf8mb4_general_ci`); release 1.2.0 was verified on exactly these series (10.5.27, 10.6.21, 10.11.14, 11.4.5). MariaDB 11.8 and later use `uca1400_ai_ci` as default collation and are not supported, nor is MySQL; the installer rejects such servers before importing anything. Both MySQLi and PDO MySQL are used.
  * Required PHP extensions: ctype, curl, dom, fileinfo, filter, gd, hash, iconv, intl, json, libxml, mbstring, mysqli, openssl, pcre, pdo_mysql, simplexml, xml, xmlreader, xmlwriter, zip and zlib. The browser installer checks PHP version, 64-bit, these extensions and the bundled runtime libraries before it continues.
  * Releases are published as the source code archive of their tag. After unpacking, install the locked runtime libraries into `vendor/` with `composer install --no-dev --prefer-dist --no-scripts` (Composer 2; check the target PHP SAPI with `composer check-platform-reqs`). A new installation requires an empty database. Servers that do not read `.htaccess` (nginx, Apache with `AllowOverride None`) need equivalent rules for the whole `.htaccess`.
  * DEWAWI is OS / server independent

Fresh installation and upgrades are described in [docs/release-1.3.3.md](docs/release-1.3.3.md) and [docs/upgrade-1.3.3.md](docs/upgrade-1.3.3.md) (from 1.3.2 and 1.3.1), [docs/release-1.3.2.md](docs/release-1.3.2.md) and [docs/upgrade-1.3.2.md](docs/upgrade-1.3.2.md) (from 1.3.1), [docs/release-1.3.1.md](docs/release-1.3.1.md) and [docs/upgrade-1.3.1.md](docs/upgrade-1.3.1.md) (from 1.3.0 and earlier); older notes in [docs/release-1.2.1.md](docs/release-1.2.1.md) and [docs/upgrade-1.2.1.md](docs/upgrade-1.2.1.md) (from 1.2.0), [docs/release-1.2.0.md](docs/release-1.2.0.md) and [docs/upgrade-1.2.0.md](docs/upgrade-1.2.0.md) (from 1.1.9); older upgrades from 1.1.8 in [docs/release-1.1.9.md](docs/release-1.1.9.md). See the [architecture and dependency audit](docs/architecture-audit-2026-12.md) for verified versions, remaining compatibility gaps and the modernization plan.

## Excel-Gesamtimport

Die Artikel-Importnavigation bietet XLS/XLSX mit gemeinsamer Vorschau und Bestätigung für Artikel, Attribute und Optionen; die bisherigen CSV-Importe bleiben verfügbar. Excel benötigt PHP ab 8.2 und die mit `composer install --no-dev --prefer-dist --no-scripts` installierten Abhängigkeiten. Ziel-Web-SAPI, Extensions und Upload-/Speicherlimits vor Einsatz prüfen. Dateivertrag, unterstützte Formeln, Tests und Grenzen: [Excel-Import-Prüfbericht](tests/items/product-excel-import-review.md).

## Contact

http://www.dewawi.com

## Credits

- [tc-lib-pdf (8.90.1)](https://github.com/tecnickcom/tc-lib-pdf)
- [jQuery (4.1.0 ERP, Plain, managers and public site)](https://jquery.com/)
- [TinyMCE Community (8.11.1, locally hosted GPL edition)](https://www.tiny.cloud/)
- [Zend Framework 1 via ZF1 Future (1.28.0)](https://github.com/Shardj/zf1-future/releases/tag/release-1.28.0)
- [RESPONSIVE filemanager (9.14.0)](https://www.responsivefilemanager.com/)
- [PHPMailer (7.4.1)](https://github.com/PHPMailer/PHPMailer/releases/tag/v7.4.1)
- [pChart PHP 7 fork (bundled snapshot, exact release unverified)](https://github.com/bozhinov/pChart2.0-for-PHP7)
- [Leaflet (1.9.4)](https://leafletjs.com)
- [Bootstrap (5.3.9 public site, locally hosted)](https://getbootstrap.com/docs/5.3/)
- [PhpSpreadsheet (5.12.0; see composer.lock for transitive dependencies)](https://github.com/PHPOffice/PhpSpreadsheet)
- [phpseclib (SFTP upload of the eBay module; version in composer.lock)](https://github.com/phpseclib/phpseclib)

These are local version markers and configured CDN versions, not a statement of security support. The audit also inventories legacy plugins, manager dependencies and unused bundled components.

ZF1 Future and PHPMailer are vendored under `library/`; Composer does not update or audit these copies. See the [Phase 1 verification and upgrade notes](docs/architecture-audit-2026-12.md#phase-1-abschluss-am-05122026) for source checksums, compatibility, tests, cache renewal and remaining limitations. Application version 1.1.8 and the database schema are unchanged.

The administrative file managers load their initial static dependencies locally; selected versions, sources, licenses and SHA256 checksums are recorded in [ManagerAssets/sources.json](library/ManagerAssets/sources.json). Authenticated ERP mutations require POST and a session/user/tenant-bound CSRF token through the existing forms and AJAX prefilter. Deploy the backend and versioned JavaScript together and reload old tabs. See the [Phase 2 verification and compatibility notes](docs/architecture-audit-2026-12.md#phase-2-abschluss-am-05122026) and [action inventory](docs/csrf-actions.tsv). No global strict CSP has been enabled.

ERP, Plain/popups and both managers use the full local jQuery 4.1.0 distribution without Migrate, following a separately verified and committed 3.8.0 intermediate stage. Manager jQuery UI is 1.14.2 with its base theme; Cookie/TextChange are replaced by native UI-cookie and input handling. The existing formatCurrency 1.4.0, locally adapted Fengyuan datepicker 1.0.9 and Autosize 3.0.9 remain. Datejs was subsequently removed in Phase 4A after native date, calendar and cross-browser regressions; TinyMCE was updated in Phase 4B below. Public websites have since moved to the same local jQuery 4.1.0 and to a local Bootstrap 5.3.9, whose sources, license and checksums are recorded in [Bootstrap/sources.json](library/Bootstrap/sources.json); they load no CDN assets. Sources and local patch checksums are recorded in [jQuery/sources.json](library/jQuery/sources.json) and [ManagerAssets/compatibility-patches.json](library/ManagerAssets/compatibility-patches.json). See the [Phase 3 verification, remaining issues and rollout notes](docs/architecture-audit-2026-12.md#phase-3-abschluss-am-06122026). Reload all ERP tabs and manager windows after an atomic asset/backend rollout; this phase requires no SQL or application version change.

Phase 4A fixes locale-aware decimal parsing, SMTP diagnostic encoding and the contact-import regression fixture. Localized text fields and canonical machine/native number inputs now have separate [decimal contracts](docs/decimal-input-contract.md). Leaflet 1.9.4 loads once when a contact map is present, including dynamic and Plain contexts. Verified unused editor/file-manager/chart demos and legacy handlers are removed; [all removed files and checksums](docs/phase4a-removed-files.tsv) are recorded. Manager streaming works with `output_buffering=0` and 4096 after correcting header ownership. The [Phase 4A verification and operating notes](docs/architecture-audit-2026-12.md#phase-4a-abschluss-am-06122026) preserve historical evidence and document remaining legacy components, the optional external CKEditor 5 HTML-editor branch, tests and staging checks. Application 1.1.8 and database schema remain unchanged; no data repair or release is performed.

Phase 4B replaces TinyMCE 5.2.1 with local TinyMCE 8.11.1 Community (`license_key: 'gpl'`). Both managers use the same editor for HTML fragments; complete HTML documents keep source editing. Auto-save confirmations, explicit/native forms, readonly/dynamic fields and email body acknowledgements retain their existing server contracts. The [HTML/editor contract](docs/editor-html-contract.md), [local license and corresponding-source page](library/TinyMCE/source.html), [origin/checksum manifest](library/TinyMCE/sources.json) and [Phase 4B verification and deployment notes](docs/architecture-audit-2026-12.md#phase-4b-abschluss-am-06122026) describe compatibility, tests and limitations. Deploy matching runtime, sources, notices and integration files together; renew caches and reopen existing tabs/popups. No schema, stored-content migration, application version change or release is included.

Phase 4C.2 integrates **native tc-lib-pdf 8.90.1** into the existing document and item/catalog flows. The TCPDF 7 facade is unused and TCPDF 6 is removed. DEWAWI owns complete byte writes and atomic original publication; stored originals and business calculations retain their contracts. Fonts are committed and reproducible offline, without HTTP downloads or Composer scripts. See the [native PDF decision, historical comparisons, tests and deployment steps](docs/pdf-engine-compatibility.md), [font build](tools/pdf/README.md) and [audit evidence](docs/architecture-audit-evidence.json). Deploy the locked dependencies, renderer, fonts and notices together; no SQL or application version change is included.

The current release is 1.3.3, published on 2026-12-31 as the source code archive of its tag (run `composer install --no-dev` after unpacking; the database update `1.3.1-1.3.3/001`–`009` runs through the terminal command, see [docs/upgrade-1.3.3.md](docs/upgrade-1.3.3.md)); development continues on one line, and the next release will contain all completed fixes, optimizations, improvements and features. See the [CHANGELOG](CHANGELOG.md).

## Shopbestellungen bearbeiten

Unter `shops/order` zeigen die Filter **Neu** und **Offene Bestellungen** die gespeicherten Bestellungen des freigegebenen Datenmandanten. Offen umfasst `new`, `in_progress` und `transferred`; historische Bestellungen ohne Status bleiben über den Filter „Unbekannt“ erreichbar. Ein deaktivierter öffentlicher Checkout verhindert die interne Bearbeitung vorhandener Bestellungen nicht.

Die Detailansicht zeigt gespeicherte Adressen, Positionen und Beträge. Eine vorläufige Kontaktzuordnung aus dem Checkout ersetzt die ausdrückliche Kontaktwahl bei der ERP-Übernahme nicht. Die Übernahme benötigt Anzeigen, Bearbeiten und Anlegen für Verkaufsaufträge sowie Anzeigen für Kontakte. Dabei gelten weiterhin die getrennten Mandantenfreigaben für Shops, Kontakte, Artikel und Verkaufsaufträge. Der erzeugte Verkaufsauftrag ist zunächst ein regulärer Entwurf. Änderungen am Bearbeitungsstatus der Shopbestellung ändern keine ERP-Dokumente und bestätigen weder Zahlung, Versand, Rechnung noch eine Leasingzusage.

### Versandnachweise und notwendiger Folgeschritt

Neue Checkout-Benachrichtigungen werden in der bestehenden `emailmessage`-Historie mit `module=shops`, `controller=order` und `documentid` gleich der internen Bestell-ID gespeichert. Angezeigt werden nur Datensätze desselben Datenmandanten und derselben Bestellung. Frühere `checkout`-Einträge werden nicht anhand von E-Mail-Adresse, Betreff oder öffentlicher Bestellnummer nachträglich zugeordnet. Fehlende Nachweise bedeuten deshalb nicht, dass keine Nachricht versendet wurde.

„Vom Mailserver angenommen“ belegt die SMTP-Annahme, nicht die Zustellung. Ein begonnenes oder fehlgeschlagenes Protokoll kann auch ein unklares Ergebnis nach einem Verbindungsabbruch bedeuten. Ein Fehler vor der Nachrichtenerstellung, etwa bei der SMTP-Konfiguration oder Vorlage, kann ohne Versanddatensatz bleiben; das Serverprotokoll nennt dafür die interne Bestell-ID. Fehler nach Nachrichtenerstellung sind über die Versandprotokoll-ID nachverfolgbar. Technische Rohmeldungen und Zugangsdaten werden in der Bestellansicht nicht ausgegeben.

Ein Wiederholungsbutton wird nicht angeboten: Für diese Nachrichten gibt es bisher keine atomare Reservierung und keinen eindeutigen Idempotenzschlüssel je Bestellung, Benachrichtigungszweck und Empfänger. Bei einem Fehler muss die berechtigte Administration zuerst Bestell-ID, Datenmandant, Versandprotokoll-ID und gegebenenfalls das Ergebnis beim Mailprovider prüfen. Keine zweite Bestellung und keine unkontrollierte SMTP-Wiederholung auslösen.

Ein späterer sicherer Wiederholungsmechanismus benötigt eine getrennt beauftragte Umsetzung: unveränderliche Empfänger und Nachrichtenkopien eindeutig an Bestellung und Benachrichtigungszweck binden, Versandversuche atomar reservieren, parallele Ausführungen ausschließen und unklare Annahmeergebnisse vor einer Wiederholung auflösen. Bereits angenommene Empfänger dürfen nicht erneut bedient werden. Dafür notwendige SQL-Änderungen müssen die freigegebenen Migrationsregeln einhalten; C3 führt keine Schemaänderung ein.

Die isolierte Regression läuft mit `python3 tests/security/shop-checkout-db.py`; Datenbanken, Sitzungen und Versand-Fixtures werden temporär angelegt. Es werden keine produktiven Datenbanken oder SMTP-Dienste benötigt.

## Versandkostenkern

Der reine Versandkostenkern ist in [shop-shipping-review.md](tests/security/shop-shipping-review.md) beschrieben. Die gespeicherte Konfiguration, Verwaltung unter `admin/shipping`, Artikelzuordnung und M1-Upgrade-Anleitung stehen in [shop-shipping-administration.md](tests/security/shop-shipping-administration.md). Der Checkout verwendet diese Konfiguration über gespeicherte Versand-Snapshots (siehe Abschnitt zu Shop-Bestellungen oben). Reine Tests: `php tests/security/shop-shipping.php`; isolierte Persistenz-/HTTP-/Browsertests: `python3 tests/security/shop-shipping-db.py`.
