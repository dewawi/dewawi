# DEWAWI – Technischer Modernisierungsbericht

Stand: 1. November 2026

## 1. Zweck und Geltungsbereich

Dieser Bericht bewertet die 70 Anforderungen zur technischen Modernisierung der öffentlichen DEWAWI-Websites und dokumentiert die bereits umgesetzte technische Basis. Die Bewertung bezieht sich auf das gesamte mandantenfähige DEWAWI-System und enthält bewusst keine installationsspezifischen Domains, Zugangsdaten oder Serverwerte.

Geprüft wurden der PHP-/Zend-Framework-1-Code, öffentliche Shop- und CMS-Templates, Konfigurationen, Installations- und Migrationsdateien, vorhandene Sicherheitsmechanismen sowie automatisierte Tests. Nicht geprüft oder verändert wurden produktive Server, DNS, Zertifikate, externe Tracking-Konten, Webmaster-Werkzeuge, reale Kundendaten und produktive Datenbanken.

## 2. Ergebnisübersicht

- Die HTML-Ausgabe wurde auf HTML5 umgestellt und veraltete Content-Type-Metaelemente wurden entfernt.
- Die Suchmaschinenfreigabe wird mandantenbezogen über `shop.indexable` gesteuert. Neue Shops sind standardmäßig nicht indexierbar.
- Entwicklungs- und Staging-Umgebungen bleiben unabhängig von der Shop-Einstellung nicht indexierbar.
- Nicht indexierbare Websites erhalten Robots-Meta und `X-Robots-Tag`; Canonical-Ausgabe und öffentlich konfiguriertes Analytics-Markup werden unterdrückt.
- Optionales, über `shop.analytics` gepflegtes Statistik-Markup wird in indexierbarer Produktion erst nach einer versionierten, website- und mandantenbezogenen Einwilligung serverseitig ausgegeben. Development und Staging laden es unabhängig von der Entscheidung nicht.
- Erfolgreich gespeicherte Kontaktanfragen, finale technische Anfragen und committete Bestellungen können nach derselben Freigabe einmalig als minimierte Conversion-Ereignisse an eine tatsächlich konfigurierte `gtag`- oder Google-Tag-Manager-`dataLayer`-Schnittstelle übergeben werden.
- Widerrufene Einwilligungen verwerfen offene Conversionmarker sofort; Consent-Schreibzugriffe benötigen einen gleichursprünglichen Browsernachweis. Eigenständige Tag-Schreibwege wenden dieselben HTML-Filter wie reguläre Formularspeicherungen an.
- Neue und ausdrücklich geänderte öffentliche Slugs werden zentral normalisiert und vor dem Speichern auf Pfadkonflikte sowie reservierte Systemrouten geprüft.
- Interne DEWAWI-Seiten erhalten grundlegende Sicherheits- und Noindex-Header.
- Eine eigene Staging-Konfiguration wurde vorbereitet; Staging darf nicht stillschweigend die Produktionsdatenbank verwenden.
- Automatische historische Pfade werden mandanten- und websitebezogen gespeichert und per HTTP 301 auf die jeweils aktuelle öffentliche Entitäts-URL weitergeleitet.
- Administratoren können fachlich bekannte historische Pfade im jeweiligen Shop manuell oder per validierter CSV-Vorschau aktuellen öffentlichen Entitäten zuordnen.
- Öffentliche unbekannte oder nicht mehr verfügbare Inhalte liefern eine hilfreiche 404-Seite im jeweiligen Website-Layout. Nur ausdrücklich im Shop als dauerhaft entfernt markierte Pfade liefern HTTP 410.
- `robots.txt`, Sitemap und Canonicals verwenden dieselbe validierte, mandantenbezogene Shop-URL; nicht indexierbare Websites bleiben zum Erkennen von `noindex` crawlbar und bewerben keine Sitemap.
- Öffentliche Hosts werden exakt gegen die normalisierte `shop.url` aufgelöst. `www` und Non-`www`, nichtstandardisierte Ports, ungültige Host-Header sowie mehrdeutig konfigurierte Shops werden nicht mehr stillschweigend zusammengeführt; Proxy-Header bleiben für die Shopauswahl unbeachtet.
- SEO-Titel, Descriptions und Open-Graph-Daten werden für öffentliche Seiten zentral erzeugt; Breadcrumbs verwenden für HTML und JSON-LD dieselbe aktuelle Pfadhierarchie.
- Ein explizit zu startender HTTP-Crawler prüft reale öffentliche Antworten, interne Links, Redirects, SEO-Metadaten, strukturierte Daten, Sitemap, Robots und interne Ressourcen ohne Formulare abzusenden.
- Öffentliche verwaltete Bilder verwenden tatsächliche Abmessungen, vorhandene feste Medienvarianten, kontextabhängiges Lazy Loading und eine explizite Priorisierung kritischer Hero- und Produktbilder.
- Pro Seite wird nur der erste tatsächlich sichtbare CMS-Medienblock beziehungsweise das initiale Slider- oder Produktbild hoch priorisiert; nachgelagerte Bilder decodieren asynchron.
- Lokale öffentliche CSS-/JavaScript-Assets verwenden in der Websiteausgabe inhaltsbasierte Versionsparameter und können dadurch langfristig unveränderlich gecacht werden. Unversionierte statische Dateien werden revalidiert; Textantworten werden bei verfügbaren Apache-Modulen mit Brotli beziehungsweise gzip komprimiert.
- Dynamische Antworten bleiben standardmäßig `private, no-store`; geschützte Dateien behalten dieselbe Policy. Ausschließlich tatsächlich öffentliche Medien erhalten eine kurze öffentliche Cachefreigabe mit Validatoren.
- Ein rein lesender CLI-Verfügbarkeitscheck prüft ausdrücklich konfigurierte HTTP-/HTTPS-Endpunkte, DNS, TCP, TLS-Zertifikate, Statuscodes, Redirects, Antwortdauer und Zertifikatsrestlaufzeit mit Text-/JSON-Ausgabe und eindeutigen Exit-Codes.
- TLS, die fachliche Alt-URL-Inventur und -Abnahme, moderne Bildformate, weitere Asset-Modernisierung und mehrere Relaunch-Prüfungen benötigen weitere Umsetzungsphasen oder Infrastrukturzugriff.
- Der wiederherstellungsrelevante Daten-, Datei-, Konfigurations- und Codestand ist inventarisiert; ein installationsneutraler Sicherungs-, Integritäts-, isolierter Restore- und Rollbackablauf wird durch eine temporäre MariaDB-/Dateisystemprobe geprüft.

## 3. Status- und Prioritätsdefinitionen

| Kennzeichnung | Bedeutung |
|---|---|
| Umgesetzt | Die Anforderung ist für den derzeit vorhandenen Funktionsumfang im Repository umgesetzt. |
| Umgesetzt, aber reale Prüfung offen | Die Implementierung und isolierte Regression sind abgeschlossen; die technische oder fachliche Freigabe auf der konkreten Zielinstallation fehlt noch. |
| Teilweise | Eine geeignete Grundlage existiert, die Anforderung ist aber noch nicht durchgängig abgeschlossen. |
| Offen | Im Repository wurde keine ausreichende Umsetzung gefunden. |
| Betreiber-/Infrastrukturaufgabe | Umsetzung oder Verifikation benötigt Server-, Deployment- oder externen Systemzugriff und ist kein weiterer allgemeiner Codepunkt. |
| Geplante Modernisierung | Die bestehende Funktion bleibt kompatibel, soll aber in einer getrennten späteren Phase modernisiert werden. |
| Derzeit nicht anwendbar | Die genannte Funktion existiert noch nicht; die Anforderung wird bei ihrer Einführung verbindlich. |

Prioritäten: P0 = Sicherheits-/Relaunch-Blocker, P1 = nächste Umsetzungsphase, P2 = geplante Qualitätsverbesserung, P3 = spätere Optimierung.

## 4. Bewertung aller 70 Anforderungen

| Nr. | Status | Priorität | Befund und nächste Maßnahme |
|---:|---|---|---|
| 1 | Umgesetzt, aber reale Prüfung offen | P0 | Eine installationsneutrale VHost-/Proxy-Strategie und ein isolierter HTTP-/HTTPS-Test sind dokumentiert. Zertifikate, DNS und produktive VHosts bleiben je Installation einzurichten: GET/HEAD per 301, schreibende Methoden methodenerhaltend per 308, ACME ausgenommen. Anschließend Mixed Content prüfen und HSTS erst nach Stabilisierung aktivieren. |
| 2 | Umgesetzt | P0 | `shop.indexable` steuert die Freigabe pro Shop. Development und Staging bleiben immer ausgeschlossen. Neue Shops starten mit `indexable = 0`; die Migration lässt bestehende Shops aus Kompatibilitätsgründen zunächst freigegeben. Noindex ist kein Zugriffsschutz; bei Bedarf zusätzlich Authentifizierung einsetzen. |
| 3 | Umgesetzt | P0 | Nicht indexierbare Websites geben keine Canonical-URL aus. Kanonische Basis, Open Graph, Sitemap und Robots verwenden ausschließlich die streng normalisierte `shop.url`; Request- und Forwarded-Header sind keine URL-Quelle. Vor Livegang muss dort die endgültige HTTPS-Adresse einschließlich eines möglichen Basispfads stehen. |
| 4 | Umgesetzt | P1 | Bootstrap, Anwendungslayouts, Login, Fehlerausgabe und Installer verwenden HTML5. Fremde Demo-/Vendor-Dateien wurden nicht verändert. |
| 5 | Umgesetzt | P1 | Veraltete Content-Type-Metaelemente wurden aus den anwendungseigenen Dokumenten entfernt; `<meta charset="UTF-8">` bleibt erhalten. |
| 6 | Umgesetzt | P0 vor Relaunch | Neue und ausdrücklich geänderte öffentliche Slugs werden zentral nach `ae/oe/ue/ss` normalisiert. Vollständige verschachtelte Pfade werden je Mandant und Website auf Kollisionen und reservierte Systemrouten geprüft. Bestehende Slugs bleiben ohne ausdrückliche URL-Änderung unverändert; es gab keine Massenmigration. |
| 7 | Umgesetzt | P1 | Die Startseite endet mit `/`, aktuelle öffentliche Inhalts-Slugs enden ohne Slash. Nur die exakt zusätzliche Slash-Variante eines tatsächlich aufgelösten aktuellen Slugs wird für GET/HEAD direkt per 301 normalisiert; POST, Dateien, System-/Formularrouten, historische Varianten, doppelte Slashes und mehrdeutige Kodierungen bleiben davon ausgenommen. Root- und Unterverzeichnisbetrieb sind isoliert geprüft. |
| 8 | Umgesetzt, aber reale Prüfung offen | P0 vor Relaunch | Die Anwendung löst ausschließlich den exakt konfigurierten Host und zulässige Ports aus `shop.url` auf; `www` wird nicht mehr pauschal entfernt und mehrdeutige Authorities scheitern geschlossen. Alternative Hosts müssen nach DNS-/Zertifikatsprüfung in einem eigenen VHost oder am vertrauenswürdigen Proxy direkt auf die Hauptdomain weiterleiten. |
| 9 | Umgesetzt, aber reale Prüfung offen | P0 vor Relaunch | Ausdrückliche Änderungen öffentlicher Pfade erzeugen automatisch mandanten- und websitebezogene 301-Weiterleitungen. Administratoren können bekannte relative Altpfade außerdem manuell oder per geprüfter CSV-Vorschau aktuellen öffentlichen Entitäten zuordnen. Die reale Alt-URL-Liste bleibt fachlich zu erstellen und abzunehmen. |
| 10 | Teilweise | P0 vor Relaunch | Historische Doppelungen können gezielt im jeweiligen Shop deaktiviert oder einer aktuellen öffentlichen Entität zugeordnet werden. Die vollständige Inventur realer Alt-URLs, ihre fachliche Zuordnung und die Bereinigung von Navigation und Inhalten bleiben Relaunch-Aufgaben. |
| 11 | Umgesetzt | P1 | Vorhandene individuelle Metatitel und -Descriptions werden für Startseite, CMS-Seiten und Kategorien verwendet. Produkte und Tags nutzen sinnvolle Bestandsdaten als Fallback. Eine zentrale Ausgabe verhindert doppelte Elemente und doppelte Websitenamen; leere Werte werden ausgelassen. |
| 12 | Teilweise | P1 | Öffentliche Templates definieren eine Haupt-H1; bei mehreren Hero-Blöcken wird nur der erste als H1 ausgegeben. Vorhandene H1 in Legacy-HTML werden erkannt und nicht durch eine zusätzliche Template-H1 ergänzt. Mehrere bereits gespeicherte H1 innerhalb eines einzelnen Legacy-Inhalts werden bewusst nicht automatisch umgeschrieben und bleiben redaktionell zu prüfen. |
| 13 | Umgesetzt | P1 | Mega- und Kategorie-Untermenüs verwenden native Buttons mit eindeutigen `aria-controls`, synchronem `aria-expanded` und tatsächlich verborgenen Panels. Tab, Shift+Tab, Enter, Leertaste und Escape einschließlich Fokusrückgabe sind mit echten WebDriver-Eingaben geprüft; Touch und Desktop-Hover bleiben erhalten. |
| 14 | Teilweise | P1 | Die vorhandene Bootstrap-Collapse-Navigation schließt per Escape mit Fokus auf den Menübutton. Verschachtelte Kategorien und Mega-Menüs sind bei 320, 375, 500 und 768 Pixeln ohne horizontalen Überlauf geprüft. Eine Abnahme mit realen Mandantenmenüs auf physischen Touchgeräten bleibt erforderlich. |
| 15 | Teilweise | P2 | Suche und Ergebnisformular besitzen Label, GET-Parameter und eine sinnvolle Ergebnisroute. Falls das Design nur ein Icon zeigt, eine zugängliche, fokussierte und per Escape schließbare Suchoberfläche ergänzen. |
| 16 | Umgesetzt | P1 | Suchparameter sind begrenzt, Datenbankabfragen parametrisiert, Ausgaben escaped und Ergebnislisten auf `noindex, follow` gesetzt. Regressionstests beibehalten. |
| 17 | Teilweise | P0 vor Relaunch | Leere CMS-Ziele werden teilweise ausgelassen; Legacy-Steuerelemente und Fallback-Navigation enthalten noch `href="#"`. Der neue HTTP-Crawler erkennt defekte interne Links und Ressourcen; verbleibende Bedienelemente sind zu bereinigen und der Crawl muss mit der freigegebenen Staging-URL ausgeführt werden. |
| 18 | Teilweise | P1 | Keine versionierte Referenz auf das bekannte Platzhalterbild gefunden. Reale Mandantenmedien wurden nicht geprüft; Alt-Texte und Bildmetadaten sind nicht überall vollständig. Medienbestand vor Livegang auditieren. |
| 19 | Umgesetzt | P1 | Ein gemeinsamer Renderer verwendet ausschließlich tatsächlich vorhandene, seitenverhältnisgleiche 300-/500-/800-/1000-Pixel-Varianten der bestehenden Medienverwaltung und ergänzt kontextbezogene `srcset`-/`sizes`-Angaben. Fehlen Varianten, bleibt das unveränderte Original ohne erfundene Quellen erhalten. |
| 20 | Offen | P2 | Die lokale GD-Installation kann WebP, aber kein AVIF erzeugen. Der vorhandene MediaManager besitzt keinen vollständigen Konvertierungs-, Umbenennungs-, Lösch- und Fallback-Lebenszyklus für abgeleitete Formate; ohne reale Medienmessung wurde deshalb keine unvollständige Pipeline ergänzt. Vorhandene WebP-Dateien können weiterhin sicher ausgeliefert werden. |
| 21 | Umgesetzt | P1 | Für sicher auflösbare Rasterbilder werden die tatsächlichen Originalmaße als `width` und `height` ausgegeben. Der Produktbildbereich reserviert zusätzlich adaptiv ein 4:3-Verhältnis statt einer starren 400-Pixel-Höhe; modale Bilder bleiben auf 80 Prozent der Viewporthöhe und maximal 800 Pixel begrenzt. |
| 22 | Umgesetzt | P1 | Inhalts-, Karten-, Kategorie-, Listen- und Galeriebilder laden lazy. Der sichtbare CMS-Hero, die erste Startseiten-Slide und das initiale Produktbild sind explizit ausgenommen. |
| 23 | Teilweise | P1 | Nur der erste CMS-Hero bzw. Bild/Text-Block, die erste Startseiten-Slide oder das initiale Produktbild verwendet `fetchpriority="high"` ohne Lazy Loading. Spätere Hero-/Galeriebilder bleiben lazy; reine Text-LCP-Seiten erzeugen keinen unnötigen Bild-Preload. Die tatsächliche LCP-Wirkung bleibt mit finalen Staging-Inhalten zu messen. |
| 24 | Geplante Modernisierung | P1 Sicherheit | Das öffentliche Frontend verwendet den vollständigen jQuery-Build 3.7.1 und Bootstrap 4.6.2. AJAX, Navigation, Collapse, Tabs, Carousel und Modal sind im Chromium-Test abgedeckt. Bootstrap 4 ist seit 2023 EOL; die dokumentierte Bootstrap-5-Migration bleibt offen. Die älteren internen ERP-Abhängigkeiten wurden bewusst nicht verändert. |
| 25 | Umgesetzt | P1 Sicherheit | Alle drei externen öffentlichen Bibliotheksdateien besitzen feste Versions-URLs, kryptografisch gegen die ausgelieferten Dateien geprüfte SHA-384-SRI-Werte und `crossorigin="anonymous"`. Das lokale Shop-CSS und -JavaScript bleiben First Party. |
| 26 | Umgesetzt | P2 | Die drei abhängigen Scripts stehen in korrekter Reihenfolge am Dokumentende und werden vom Browser als nicht render-blockierend gemessen. `defer` wurde nicht ergänzt, weil es dort keinen belegten Rendergewinn bringt und kundenspezifisches nachfolgendes Analytics-Markup beziehungsweise vorhandene Inline-Scripts umordnen könnte. |
| 27 | Umgesetzt, aber reale Prüfung offen | P2 | Zwei nachweislich doppelte generische Header-Regeln wurden entfernt. Lokale Anwendungsassets sind inhaltsversioniert; Cache- und Kompressionsregeln sind isoliert geprüft. Eine breitflächige CSS-Bereinigung oder neue Build-/Minifizierungsarchitektur erfolgt erst nach Messung realer Theme- und Nutzungsdaten. Die Ziel-Proxykette bleibt zu prüfen. |
| 28 | Teilweise | P1 | Eine reproduzierbare lokale Chromium-Fixture vergleicht unoptimierte und responsive Bildausgabe, Ressourcenauswahl, Prioritäten und CLS. Mangels freigegebener Staging-URL und realer Medien sind keine belastbaren Feldwerte vorhanden; LCP und INP müssen weiterhin mit finalen Inhalten und realen Interaktionen gemessen werden. |
| 29 | Teilweise | P1 | `navbar-expand-xl` funktioniert in Chromium bei 320, 375, 500, 768 und 1365 Pixeln einschließlich Collapse, verschachtelter Untermenüs und Mega-Menü. Die endgültige Entscheidung bleibt mit realen mandantenbezogenen Menüpunkten und Textlängen auf Staging zu prüfen. |
| 30 | Teilweise | P1 | Footerlinks sind von einer beschrifteten nativen Navigation umgeben; bei konfiguriertem Analytics bleibt dort zusätzlich eine funktionierende Schaltfläche für die Cookie-Einstellungen erreichbar. Die tatsächliche Erreichbarkeit von Impressum, Datenschutz und AGB hängt weiterhin vom je Website gepflegten Menü ab. |
| 31 | Umgesetzt | P1 fachliche Prüfung | Die schlanke Einwilligungsoberfläche bietet gleich erreichbares Zustimmen und Ablehnen, speichert beide Entscheidungen website- und mandantenbezogen und lässt sie im Footer erneut öffnen und ändern. Die konkrete Beschriftung und Datenschutzerklärung müssen je Betreiber fachlich geprüft werden. |
| 32 | Umgesetzt | P1 fachliche Prüfung | Das tatsächlich vorhandene öffentliche Statistik-Markup aus `shop.analytics` wird nur mit gültiger Zustimmung, in Production und auf einer indexierbaren Website serverseitig ausgegeben. Development, Staging, Erstbesuch, Ablehnung und Widerruf laden es nicht. Weitere künftig eingeführte Dienste müssen ausdrücklich inventarisiert und klassifiziert werden. |
| 33 | Umgesetzt | P0 | Öffentliche Kontakt-, Checkout- und technische Anfragewege besitzen serverseitige Validierung, CSRF-, Honeypot-, Größen-, Replay- und website-/mandantenbezogenen Rate-Limit-Schutz sowie sichere Fehlerbehandlung. Neue öffentliche Schreibwege müssen dieselbe Basis verwenden; reale Staging-Konfigurationen und Mailziele bleiben Ende-zu-Ende zu prüfen. |
| 34 | Derzeit nicht anwendbar | P0 bei Einführung | Ein öffentlicher Partnerzugang wurde nicht gefunden. Partnerauthentifizierung getrennt von ERP-Benutzern entwerfen und vorhandene sichere Session-Komponenten wiederverwenden. |
| 35 | Derzeit nicht anwendbar | P1 bei Einführung | Kein öffentlicher Partnerkonto-Lebenszyklus vorhanden. Bei Einführung einmalige, ablaufende Reset-/Verifikationstokens und nicht verratende Antworten implementieren. |
| 36 | Teilweise | P0 | Vorhandene geschützte Dateien werden über authentifizierte, mandanten- und berechtigungsgeprüfte Controller ausgeliefert. Dieses Muster für jeden zukünftigen Partnerdownload wiederverwenden und negativ testen. |
| 37 | Teilweise | P0 | Direkter Zugriff auf vorhandene geschützte Dateien wird verhindert; ein partnerspezifischer Speicher existiert nicht. Partnerdokumente außerhalb statischer Auslieferung halten und nur nach serverseitiger Autorisierung senden. |
| 38 | Teilweise | P2 | Kontaktanfragen speichern bereits einen Quellpfad. Für eine spätere Registrierung ein validiertes First-Party-Quellfeld wiederverwenden; keine beliebigen externen URLs übernehmen. |
| 39 | Offen | P0 bei Einführung | Kein Partner-Marketing-Consent-Datensatz vorhanden. Registrierung und freiwillige Marketingeinwilligung getrennt mit Textversion, Zeitpunkt und Quelle speichern. |
| 40 | Umgesetzt | P1 | `Organization` wird aus vorhandenen Website-Daten erzeugt; `BreadcrumbList` basiert auf aktuellen öffentlichen Pfaden. Produkt-JSON-LD erscheint nur auf Produktdetails. Leere Felder sowie Offers ohne gültige URL, positiven realen Preis und Währung werden ausgelassen; Verfügbarkeit und Bewertungen werden nicht erfunden. |
| 41 | Umgesetzt | P1 | Visuelle Breadcrumbs und `BreadcrumbList` verwenden dieselbe Hierarchie für Kategorien, Unterkategorien, Produkte und tatsächlich verschachtelte CMS-Seiten. Fehlt ein aktueller öffentlicher Pfad, wird kein partielles JSON-LD ausgegeben. |
| 42 | Umgesetzt | P0 vor Relaunch | Die Sitemap verwendet ausschließlich die validierte kanonische Shop-URL und aktuell öffentliche, mandanten- und websitebezogene Entitätspfade. Duplikate, deaktivierte Features, gelöschte Ziele, Suche und historische Redirects bleiben ausgeschlossen. Nicht indexierbare oder falsch konfigurierte Websites liefern HTTP 404. |
| 43 | Umgesetzt | P1 | `robots.txt` wird pro Website dynamisch ausgeliefert. Alle öffentlichen Seiten bleiben crawlbar, damit Suchmaschinen vorhandenes `noindex` lesen können. Nur indexierbare Websites verweisen bei gültiger kanonischer URL auf die Sitemap. Robots bleibt ausdrücklich kein Zugriffsschutz. |
| 44 | Umgesetzt | P1 | Fehlende öffentliche Routen und Entitäten liefern eine responsive, übersetzte 404-Seite im Website-Layout mit Navigation, Startseitenlink und Suche. Status 404, JSON-Fehler und bodyloses HEAD bleiben erhalten; interne oder keinem Shop zuordenbare Fehler verwenden weiterhin die generische Behandlung. |
| 45 | Umgesetzt, aber reale Prüfung offen | P0 | 403/404/500 bleiben explizit getrennt. Historische Zuordnungen liefern unverändert 301; ausdrücklich als dauerhaft entfernt markierte Pfade liefern 410; alles andere bleibt 404. Welche realen Alt-URLs fachlich 301 beziehungsweise 410 erhalten, ist vor dem Relaunch abzunehmen. |
| 46 | Umgesetzt, aber reale Prüfung offen | P1 | Inhaltsversionierte lokale CSS-/JavaScript-Dateien erhalten ein Jahr `public, immutable`; unversionierte statische Ressourcen werden mit ETag/Last-Modified revalidiert. Dynamische und private Antworten bleiben `private, no-store`, öffentliche Anwendungsmedien erhalten eine Stunde plus Validatoren. Die Regeln sind für Root- und Unterverzeichnisinstallationen isoliert geprüft; die tatsächlich eingesetzte Proxy-/Serverkonfiguration bleibt beim Deployment zu verifizieren. |
| 47 | Umgesetzt, aber reale Prüfung offen | P1 | Apache komprimiert HTML, CSS, JavaScript, JSON und XML bei vorhandenen Modulen mit Brotli beziehungsweise gzip und setzt `Vary: Accept-Encoding`. Binärformate bleiben unkomprimiert; fehlendes Brotli fällt auf gzip zurück und fehlende optionale Module beeinträchtigen die Auslieferung nicht. An einem Reverse Proxy darf Kompression nur an einer kontrollierten Schicht aktiv sein. |
| 48 | Betreiber-/Infrastrukturaufgabe | P1 | HTTP/2-/HTTP/3-Unterstützung ist eine Server-/Proxy-Eigenschaft. HTTP/2 nach TLS prüfen; HTTP/3 nur bei unterstützter Infrastruktur und messbarem Nutzen aktivieren. |
| 49 | Teilweise | P0/P1 | Global werden `X-Content-Type-Options`, `Referrer-Policy` und eine konservative `Permissions-Policy` gesetzt. Interne Seiten erhalten zusätzlich SAMEORIGIN und CSP `frame-ancestors 'self'`. Der isolierte TLS-Test verifiziert die globalen Header. Eine öffentliche CSP-/Frame-Regel bleibt bis zum Audit realer Analytics-, Zahlungs-, Medien- und Embeddingquellen bewusst offen. |
| 50 | Betreiber-/Infrastrukturaufgabe | P1 nach TLS | HSTS ist bewusst weder in PHP noch global gesetzt und wird negativ getestet. Erst nach vollständiger HTTPS-/Subdomain-Prüfung mit kurzer Laufzeit beginnen; `includeSubDomains` und Preload bleiben bis zu einem separaten Subdomain-Audit ausgeschlossen. |
| 51 | Umgesetzt | P1 | Der zentrale View-Helper erzeugt `og:type`, Titel, Description, URL, optionales Bild, Websitename und Locale. Absolute URLs stammen ausschließlich aus der validierten Shop-Konfiguration; Bilder sind auf öffentliche Medienverzeichnisse des aktiven Shops beschränkt. |
| 52 | Teilweise | P2 | Ein klassisches Favicon existiert, moderne Icon-Größen und mandantenfähige Konfiguration fehlen. Icons je Website ermöglichen; Manifest nur bei tatsächlich gewünschtem App-Verhalten ergänzen. |
| 53 | Teilweise | P2 | Sprachfelder und Übersetzungen existieren, aber kein vollständiges öffentliches Locale-Routing und kein `hreflang`. URL-Eigentümerschaft pro Sprache zuerst entwerfen, anschließend gegenseitige Self-/Hreflang-Links ausgeben. |
| 54 | Umgesetzt | P2 | Es existiert kein Mechanismus für automatisch generierte Maschinenübersetzungs-URLs. Zukünftige Sprachen über redaktionelle Inhalte und stabile Locale-Pfade abbilden. |
| 55 | Teilweise | P1 | Landmarks, Sprunglink, Formularlabels, sichtbare Fokuszustände, Navigation, Dialogfokus, Fehlermeldungen, Zielgrößen, Kontrast und Reduced Motion besitzen automatisierte Regressionen. Ein vollständiger manueller WCAG-2.2-AA-Audit mit Screenreader, realen Geräten, Themes und finalen Inhalten bleibt offen. |
| 56 | Teilweise | P1 | Verwaltete Produkt-, Kategorie-, Karten-, Logo- und Slide-Bilder verwenden vorhandene Titel bzw. fachliche Namen als Alt-Text; dekorative Hero-Bilder behalten `alt=""`. Legacy-WYSIWYG-Inhalte und reale Medienbestände bleiben redaktionell zu auditieren. |
| 57 | Teilweise | P2 | Zeichen-Icons besitzen teilweise Screenreader-Text, bleiben aber typografische Symbole. Durch wiederverwendbare SVG-Icons ersetzen und zugängliche Beschriftungen erhalten. |
| 58 | Teilweise | P1 | Strukturierte CMS-Blöcke existieren, gleichzeitig bleiben Legacy-WYSIWYG-Felder. Neue Inhalte nur über typisierte Komponenten pflegen und Bestandsinhalte schrittweise migrieren. |
| 59 | Umgesetzt | P1 | `DEEC_Site_Block` und Partials bilden wiederverwendbare Hero-, CTA-, Text-, Bild/Text-, Karten-, Kontakt- und Kategorieblöcke ab. Nur bei konkretem Wiederverwendungsbedarf erweitern. |
| 60 | Teilweise | P1 | Wichtige Blöcke besitzen getrennte Felder und Allowlists; generische HTML-/WYSIWYG-Felder bestehen weiterhin. Feldlimits und Medienauswahl ausbauen und Inhalte inkrementell migrieren. |
| 61 | Teilweise | P0 vor Relaunch | Ein begrenzter CLI-Crawler prüft reale HTTP-Antworten für Links, Status, Redirects, Titel, Descriptions, H1, Canonicals, Open Graph, JSON-LD, Sitemap, Robots und Ressourcen und kann Text oder JSON ausgeben. Vor dem Relaunch bleibt der ausdrücklich freizugebende Lauf gegen die echte Staging-Website samt fachlicher Auswertung offen. |
| 62 | Umgesetzt | P0 vor Relaunch | Redirects speichern keine weiteren Pfadziele, sondern die öffentliche Entität. Dadurch werden auch nach mehrfachen URL-Änderungen alle historischen Pfade direkt auf den aktuellen kanonischen Pfad aufgelöst; aktuelle URLs haben Vorrang und Schleifen werden verworfen. |
| 63 | Betreiber-/Infrastrukturaufgabe | P1 nach Relaunch | Search-Console-/Webmaster-Zustand liegt außerhalb des Repositories. Eigentum prüfen, Produktionssitemap einreichen und Indexierung sowie 404 nach dem Relaunch beobachten. |
| 64 | Teilweise | P0 vor Relaunch | Analytics und die Ereignisse `contact_submitted`, `technical_inquiry_submitted` und `order_submitted` sind consent-, umgebungs- und indexierungsabhängig. Der Bestellwert wird nicht als Zahlungserfolg bezeichnet. Bestehende externe Konten, Ziele und alte Conversion-Aktionen müssen vor dem Relaunch weiterhin inventarisiert und einzeln validiert werden. |
| 65 | Derzeit nicht anwendbar | P1 bei Einführung | Kein öffentlicher Partnerzugang vorhanden. Datenschutzgerechte Events für Start, Erfolg, Login, autorisierten Download und Anfrage definieren, ohne sensible Daten zu übertragen. |
| 66 | Teilweise | P0 | Production, Staging und Development sind als Anwendungsprofile vorhanden. Staging benötigt eine explizite, von Production abweichende Datenbankkonfiguration. Getrennte Hosts, Secrets, Mailziele und Deployments bleiben operative Aufgaben. |
| 67 | Umgesetzt | P1 Betrieb | Development und Staging behalten bewusst den konfigurierten SMTP-Versand, damit echte E-Mail-Funktionstests vollständig möglich bleiben. Es gibt keine pauschale Sperre, keinen erzwungenen Test-Sink und keine Empfänger-Allowlist; Testverantwortliche müssen Empfänger und Testabläufe deshalb operativ kontrollieren. |
| 68 | Umgesetzt, aber reale Prüfung offen | P0 vor Relaunch | Sicherungsumfang, konkrete Befehle, Integritätsprüfung, isolierte Wiederherstellung und zustandsabhängiger Rollback sind dokumentiert und mit 38 automatisierten Prüfungen bestätigt. Betreiber müssen verschlüsselte getrennte Speicherung, Aufbewahrung, RPO/RTO, externe Serverkonfiguration und eine vollständige Probe mit freigegebenen Staging-Daten verbindlich festlegen. |
| 69 | Umgesetzt, aber reale Prüfung offen | P1 vor Relaunch | Ein schlanker externer CLI-Check erkennt DNS-/TCP-/TLS-/HTTP-Ausfälle, Zertifikatsablauf, Statusabweichungen, Redirectfehler und langsame Antworten für ausschließlich lokal konfigurierte Ziele. 28 isolierte Prüfungen bestätigen Text, JSON und feste Exit-Codes; Betreiber müssen Ausführung außerhalb des überwachten Servers, Scheduler, Eskalation, Entstörung und Wiederherstellungsmeldungen konfigurieren. |
| 70 | Geplante Modernisierung | P1 Entscheidung | Das öffentliche Frontend ist auf die letzten vorgesehenen 3.x-/4.x-Stände jQuery 3.7.1 und Bootstrap 4.6.2 aktualisiert. Bootstrap 4 bleibt EOL. Bootstrap 5 erfordert die gezielte Migration von `data-toggle`/`data-target`/`data-slide`, jQuery-Pluginaufrufen, Utility-Klassen und Komponentenmarkup; das interne ERP bleibt davon getrennt. |

Gesamtstand der 70 Anforderungen: **27 umgesetzt**, **9 umgesetzt, aber mit offener realer oder fachlicher Prüfung**, **24 teilweise umgesetzt**, **2 offen**, **3 derzeit nicht anwendbar**, **3 reine Betreiber-/Infrastrukturaufgaben** und **2 geplante Modernisierungen**. Diese Zählung entspricht den 70 Tabellenzeilen und bewertet ausschließlich den Repository-Stand; die Produktionsfreigabe richtet sich weiterhin ausschließlich nach Abschnitt 7.

## 5. Bereits implementierte Änderungen

### 5.1 HTML5-Grundlage

- Zend-View-Doctype von XHTML Strict auf HTML5 umgestellt.
- Anwendungslayouts, Login, Fehlerseite und Installer auf `<!doctype html>` und ein einfaches `lang`-Attribut umgestellt.
- Redundante Content-Type-Metaelemente entfernt und UTF-8-Charset explizit gesetzt.
- Interne Layouts, Login, Fehlerausgabe und Installer mit Robots-Noindex versehen.

### 5.2 Mandantenbezogene Indexierungssteuerung

- Neue Datenbankspalte `shop.indexable` angelegt.
- Neue Shops und Neuinstallationen verwenden standardmäßig `0`.
- Bestehende Shops erhalten bei der Migration zunächst `1`, damit veröffentlichte Websites nicht unbeabsichtigt deindexiert werden; danach wird der Spaltenstandard auf `0` gesetzt.
- Einstellung im Shop-Formular unter „Suchmaschinen-Indexierung“ verfügbar.
- Die effektive Freigabe entsteht aus `APPLICATION_ENV === production` und `shop.indexable = 1`.
- Fehlt die Spalte in einer noch nicht migrierten Installation, bleibt das bisherige Produktionsverhalten aus Kompatibilitätsgründen erhalten.

### 5.3 Verhalten nicht indexierbarer Websites

- Robots-Meta: `noindex, nofollow`.
- HTTP-Header: `X-Robots-Tag: noindex, nofollow`.
- Keine Canonical-Ausgabe.
- Keine Sitemap-Ausgabe; der Sitemap-Endpunkt antwortet mit HTTP 404.
- Kein öffentlich im Shop konfiguriertes Analytics-Markup.
- Die Regel enthält keine fest eingetragenen Hosts und ist für alle Mandanten wiederverwendbar.

### 5.4 Sicherheitsheader

- Global: `X-Content-Type-Options: nosniff`.
- Global: `Referrer-Policy: strict-origin-when-cross-origin`.
- Global: `Permissions-Policy: camera=(), microphone=(), geolocation=()`.
- Intern: `X-Frame-Options: SAMEORIGIN`.
- Intern: `Content-Security-Policy: frame-ancestors 'self'`.
- Intern: `X-Robots-Tag: noindex, nofollow`.

Eine umfassende Script-/Style-CSP ist noch nicht aktiviert, weil Inline-Code, externe Assets und dynamisches Analytics zuerst inventarisiert werden müssen. Öffentliche Frame-Regeln bleiben offen, bis erlaubte Einbettungsszenarien je Mandant geklärt sind.

### 5.5 Staging-Trennung

- Eigenes `staging`-Anwendungsprofil ergänzt.
- Staging benötigt eine explizite Datenbanksektion.
- Eine mit Production identische Staging-Datenbankkonfiguration beendet den Start mit einem Fehler.
- Der bisherige Development-Fallback auf eine vorhandene Production-Sektion bleibt aus Rückwärtskompatibilität erhalten.

### 5.6 Einheitliche Slug-Erzeugung

- `DEEC_Filter::slug()` transliteriert deutsche Umlaute und `ß` verbindlich zu `ae`, `oe`, `ue` und `ss`, vereinheitlicht Trennzeichen und entfernt unerwünschte Sonderzeichen.
- Die zentralen Slug-Speicherwege normalisieren neue oder ausdrücklich geänderte Werte und verwenden bei leerem Ergebnis weiterhin die Entitäts-ID als deterministischen Fallback.
- Seiten, Kategorien, Tags, Menüpunkte, Artikel und Artikelimporte verwenden den zentralen Speicherweg; die separate Artikel-Normalisierung wurde entfernt.
- Kollisionen werden anhand des vollständigen öffentlichen Pfads innerhalb derselben Website erkannt. Verschachtelte Seiten, Kategorien und Tags sowie Artikel unter Shopkategorien werden berücksichtigt.
- Die Prüfung ist mandanten- und websitebezogen. Gleiche Pfade in unterschiedlichen Websites bleiben zulässig; fremde Website-IDs werden abgewiesen.
- Reservierte Such-, Sitemap-, Kontakt-, Anfrage-, Warenkorb-, Checkout-, Feed- und Produkt-Routen können nicht als neue öffentliche Pfade gespeichert werden.
- Bestehende Slug-Werte werden bei Titel-, Preis- oder anderen sachfremden Änderungen nicht normalisiert oder ersetzt. Es wurden keine vorhandenen Slug-Datensätze migriert.

### 5.7 Automatische öffentliche Weiterleitungen

- `slugredirect` speichert ausschließlich relative historische Pfade, deren SHA-256-Prüfwert und die zugehörige öffentliche Entität. Mandant und Website sind Bestandteil der eindeutigen Zuordnung; Domains werden nicht gespeichert.
- Bei einer ausdrücklichen Slug- oder Elternänderung werden der bisherige und der neue vollständige Pfad vor dem Schreiben berechnet. Das gilt auch für verschachtelte Seiten, Kategorien, Tags und Produkte unter einer verschobenen Kategorie.
- Slug-Änderung und Redirect-Speicherung laufen in derselben bestehenden Formular-, Tag- oder Artikelimport-Transaktion. Ein Pfadkonflikt bricht die gesamte Änderung mit einer übersetzbaren Meldung ab.
- Der öffentliche Resolver prüft zuerst aktuelle Slugs. Nur ein nicht mehr aktueller GET-/HEAD-Pfad kann anschließend eine 301-Antwort erhalten. POST und andere schreibende Requests werden nicht umgeleitet.
- Das Ziel wird bei jedem Abruf aus der aktuellen kanonischen URL der gespeicherten Entität gebildet. Mehrfache Änderungen erzeugen deshalb keine Redirect-Ketten. Gelöschte, deaktivierte, mandantenfremde oder durch ein deaktiviertes Website-Feature nicht öffentliche Ziele werden nicht weitergeleitet.
- Reservierte Systemrouten, Dateipfade und statische Ressourcen sind ausgeschlossen. Unbekannte Pfade bleiben echte 404-Antworten; es gibt keinen Startseiten-Fallback.
- Canonicals und Sitemap verwenden weiterhin ausschließlich die bestehende Slug-Tabelle. Historische Pfade erscheinen dort nicht.
- Bekannte historische URLs aus der Zeit vor dieser Funktion werden nicht automatisch erraten. Sie können im Shop-Tab „Historische URLs“ einzeln oder per geprüfter CSV-Vorschau einer aktuellen öffentlichen Entität zugeordnet werden.

### 5.7a Manuelle Verwaltung historischer URLs

- Die Shop-Administration zeigt alte relative Pfade, ihren aus der aktuellen Entität berechneten Zielpfad und den Aktivstatus. Administratoren können sichere Altpfade anlegen und bestehende Einträge deaktivieren; freie externe Ziel-URLs und direkt übermittelte Entitäts-IDs werden nicht akzeptiert.
- Als Ziele stehen nur aktuell öffentliche CMS-Seiten, Kategorien, Produkte, Tags und vorhandene öffentliche Anfrageformulare desselben Mandanten und Shops zur Auswahl. Gelöschte, deaktivierte, fremde oder mehrdeutige Ziele werden abgewiesen.
- Quelle und Ziel bleiben unverändert relative Pfade. Reservierte Systemrouten, geschützte Datei- und Modulpfade, statische Dateinamen, Traversalsegmente, aktuelle öffentliche URLs, Schleifen und widersprüchliche bestehende Redirects werden zentral abgewiesen.
- Der CSV-Import erwartet UTF-8 mit exakt `old_path,target_path`, maximal 256 KiB und 500 Datenzeilen. Die serverseitige Vorschau kennzeichnet neue, zu reaktivierende, identische, doppelte und fehlerhafte Zeilen. Die Bestätigung ist zeitlich begrenzt sowie an CSRF-Token, Mandant und Shop gebunden.
- Vor dem Schreiben wird die gesamte Vorschau erneut validiert. Bei einem Fehler wird die Transaktion vollständig zurückgerollt; identische Zuordnungen und identische doppelte CSV-Zeilen werden übersprungen.
- Die öffentliche Auflösung bleibt entitätsbezogen: GET und HEAD liefern direkt 301 auf den aktuellen Pfad, POST wird nicht umgeleitet, aktuelle Slugs haben Vorrang und historische Pfade gelangen weder in Canonicals noch in die Sitemap.
- Unterstützt werden Pfade, die der vorhandene relative Router sicher verarbeiten kann. Domains, Querystrings, Fragmente, Dateipfade und andere Ursprünge werden nicht gespeichert. Reale historische Kunden-URLs wurden nicht importiert.
- Bestehende Slugs, Redirectziele, Produktzuordnungen, Canonicals und Sitemap-Pfade bleiben unverändert. Das zusätzliche Redirect-Statusfeld verwendet für vorhandene Zeilen den kompatiblen Standardwert `redirect`.

### 5.7b Öffentliche 404- und 410-Antworten

- Unbekannte, gelöschte oder nicht mehr öffentliche CMS-, Kategorie-, Produkt-, Tag- und Anfrageziele bleiben HTTP 404. Bei gültigem Websitekontext erscheint das vorhandene Layout mit Logo, Navigation, verständlichem Hinweis, Startseitenlink und zugänglicher Suche; interne ERP- und unbekannte Hostfehler bleiben generisch.
- HTTP 410 entsteht ausschließlich durch einen aktiven, ausdrücklich als `gone` gespeicherten historischen Pfad. Dafür ist kein künstliches Ziel erforderlich. Aktuelle öffentliche Slugs, reservierte Systemrouten, Datei- und Traversalpfade sowie widersprüchliche 301-Einträge blockieren die Speicherung.
- Der Router prüft aktuelle Slugs vor historischen Einträgen. Danach werden aktive 301- und 410-Zuordnungen desselben Mandanten und Shops nur für GET und HEAD verarbeitet. HEAD bleibt bodylos; schreibende Requests werden weder umgeleitet noch als 410 behandelt.
- 404 und 410 senden den tatsächlichen Status, `noindex, follow`, keine Canonical-URL und keine Produktstrukturdaten. Weder historische noch entfernte Pfade gelangen in die Sitemap. Die vorhandene Robots- und Nichtindexierungssteuerung bleibt vorrangig.
- Das Feld `slugredirect.status` wird ausschließlich in `structure.sql` und `update-1.1.7-1.1.8.sql` geführt. `redirect` ist der Standard für alle vorhandenen Einträge; die Migration ergänzt das Feld idempotent auch bei einer bereits teilweise angelegten Tabelle.

### 5.8 Dynamische Robots- und Sitemap-Ausgabe

- `/robots.txt` ist eine dynamische, mandantenbezogene Route. GET und HEAD sind öffentlich; schreibende Requests oder andere Actions bleiben gesperrt.
- Indexierbare Websites liefern `Allow: /` und bei gültiger `shop.url` einen absoluten Sitemap-Verweis. Nicht indexierbare Websites bleiben mit `Allow: /` crawlbar, damit ihr Robots-Meta und der `X-Robots-Tag` erkannt werden; eine Sitemap wird dort nicht beworben.
- Sitemap, Robots-Verweis und HTML-Canonicals verwenden gemeinsam die validierte Shop-Basis-URL. Anfrage-Host, Zugangsdaten, Query und Fragment werden nicht als kanonische Basis übernommen.
- Die Sitemap liefert ausschließlich aktuelle öffentliche Slug-Ziele des aktiven Mandanten und Shops. Deaktivierte oder gelöschte Entitäten, nicht freigeschaltete Features, doppelte URLs, Suchseiten und historische Redirects werden ausgeschlossen.
- Die Sitemap selbst erhält `X-Robots-Tag: noindex, follow`. Nicht indexierbare Websites oder Websites ohne gültige kanonische Basisadresse erhalten am Sitemap-Endpunkt HTTP 404.
- `robots.txt` und `sitemap.xml` sind reservierte Systemrouten. Die Ausgabe ist ausschließlich lesend und verändert keine Inhalte oder Datenbankdaten.

### 5.9 SEO-Metadaten und strukturierte Daten

- Ein zentraler öffentlicher View-Helper bereinigt und escaped Titel sowie Descriptions, verwendet vorhandene SEO-Felder und verhindert einen doppelt angehängten Websitenamen.
- Open Graph verwendet ausschließlich die validierte kanonische Shop-Basis-URL und aktuelle Slug-Pfade. Optionale Bilder werden nur aus den öffentlichen Verzeichnissen für Header-, Kategorie- und Produktmedien übernommen; externe, geschützte oder traversierende Pfade werden verworfen.
- Das öffentliche Layout gibt minimales `Organization`-JSON-LD aus vorhandenen Werten für Name, Website-URL und optionales Logo aus. Nicht vorhandene Kontakt-, Adress- oder Social-Daten werden nicht ergänzt.
- Visuelle Breadcrumbs und `BreadcrumbList` werden aus derselben Datenliste erzeugt. Kategorien, Produkte und vorhandene verschachtelte CMS-Seiten verwenden ausschließlich aktuelle öffentliche Slugs des aktiven Shops und Mandanten.
- Produkt-JSON-LD wurde aus Kategorieergebnislisten entfernt. Auf Produktdetails werden nur tatsächlich vorhandene Werte ausgegeben; ein Offer erfordert eine aktuelle öffentliche URL, einen positiven realen Preis und eine gültige Währung. Bewertungen und Verfügbarkeit werden nicht angenommen.
- Öffentliche CMS-Templates erkennen vorhandene H1 in Legacy-Inhalten. Der erste geeignete Hero kann die Haupt-H1 liefern; weitere Hero-Blöcke werden als H2 ausgegeben. Gespeicherte Inhalte werden nicht verändert.
- Die Änderung benötigt keine neuen Felder, Tabellen oder SQL-Migrationen. Bestehende Slugs, Redirects, Canonicals und Sitemap-Pfade bleiben unverändert.

### 5.10 Automatisierte HTTP-Website-Prüfung

- `tests/site/crawl.py` startet ausschließlich mit einer ausdrücklich angegebenen `--url`. Der Crawler bleibt auf Schema, Host, Port und gegebenenfalls Unterpfad dieser Website begrenzt; externe Domains werden nicht verfolgt.
- Seiten werden per GET gelesen, interne Bilder, CSS, JavaScript und Downloads grundsätzlich per HEAD geprüft. Falls ein Server HEAD mit 405 oder 501 ablehnt, wird nur ein stark begrenzter GET-Abruf verwendet. Formulare und schreibende Requests werden nicht ausgeführt.
- Seitenzahl, Crawltiefe, Query-Varianten, Ressourcenanzahl, Redirects, Antwortgröße und Request-Timeout sind begrenzt. Trackingparameter werden für die Deduplizierung entfernt.
- Die Prüfung umfasst HTTP-Fehler, Soft-404, Redirect-Ketten und -Schleifen, ungültige oder externe Redirectziele, Titel, Descriptions, H1, Canonicals, Noindex, Open Graph, JSON-LD und aktuelle Breadcrumb-Pfade.
- Robots und XML-Sitemaps einschließlich Sitemap-Indizes werden geprüft. Doppelte, fremde, parametrisierte, suchbezogene, weiterleitende, nicht kanonische oder Noindex-URLs werden gemeldet.
- Interne Bilder und Assets werden auf Erreichbarkeit, Bild-Alt-Attribute und Mixed Content geprüft. Externe Ressourcen werden nur als Referenz analysiert und nicht heruntergeladen.
- Der Terminalbericht nennt jede URL und einen konkreten Befund. `--format=json` liefert dieselben Ergebnisse strukturiert. Mit `--paths` kann eine redaktionell geprüfte Liste zusätzlicher historischer Pfade einbezogen werden.
- Beispiel: `python3 tests/site/crawl.py --url <website-url> --indexable=yes --max-pages=500`. Für maschinelle Weiterverarbeitung zusätzlich `--format=json` verwenden.
- Soft-404 und möglicherweise informative Bilder mit leerem Alt-Text bleiben heuristische Hinweise. Historische URLs können nur geprüft werden, wenn sie verlinkt, in der Sitemap enthalten oder ausdrücklich über `--paths` übergeben werden.
- Der Crawler verändert keine Anwendungs- oder Kundendaten. Es wurden keine installationsspezifischen Ergebnisse eingecheckt und keine Datenbankänderungen benötigt.

### 5.10a Legacy-HTML und redaktionelle Inhaltsprüfung

- Inventarisiert wurden die freien HTML-Felder von Seiten (`content`, `header`, `footer`), Kategorien (`description`, Kurz-/Mini-Beschreibung, `header`, `footer`), Tags (dieselben Inhaltsvarianten), Shops (`contact`, `footer`) und Produkten (drei Shop-Beschreibungen) sowie die HTML-Textfelder der strukturierten Seitenblöcke. Hero-, Bild/Text- und Kartenbilder bleiben davon getrennte strukturierte Medienfelder und laufen weiterhin über `SiteImage`.
- `DEEC_Filter` entfernt unabhängig von der feldbezogenen Allowlist Script-/Event-Attribute, unsichere URL-Schemata, leere Linkziele, direkte Links auf geschützte Systempfade und aktive CSS-Konstrukte. Erlaubte Inline-Styles werden auf die bestehende kleine redaktionelle Eigenschaftsmenge begrenzt. Neu gespeicherte WYSIWYG-Bilder müssen aus einem relativen verwalteten `media`-Pfad stammen; Alt-Text und Abmessungen bleiben redaktionelle Angaben und werden nicht erfunden.
- Die Seiten-, Kategorie-, Shop-, Tag- und Produktformulare verwenden dieselbe zentrale Filterung im normalen Speichern und im AJAX-Auto-Save. Die eigenständigen Tag-Wege verwenden weiterhin `getFilteredValuesPartial()`. TinyMCE bietet keine Event-Handler, veralteten Bildattribute oder abweichenden aktiven Styles mehr an; die serverseitige Prüfung bleibt unabhängig davon maßgeblich.
- Leere gespeicherte H1 werden ausschließlich bei der Ausgabe entfernt, damit sie eine sinnvolle Template- oder Hero-H1 nicht unterdrücken. Eine oder mehrere inhaltlich gefüllte Legacy-H1 bleiben unverändert; mehrere H1 werden nicht automatisch in H2 umgewandelt, sondern mit URL als redaktioneller Crawl-Befund gemeldet. Gespeicherte Kundendaten werden dabei nicht geändert.
- Der Crawler meldet zusätzlich fehlende, leere und unsichere Linkziele, nicht vorhandene Fragmentziele, interne Links über Redirects oder auf 410, externe Links und Ressourcen, fehlende beziehungsweise heuristisch leere Alt-Texte, aktive HTML-Attribute und Drittanbieter-Einbettungen. Externe Ziele werden inventarisiert, aber nicht abgerufen. Dadurch bleibt die Prüfung mandantenneutral und rein lesend.
- Inline-Ereignisse der öffentlichen Produkt-, Kategorie- und Anfrageoberfläche wurden durch delegierte Handler in `shops.js` ersetzt. Strukturierte Bilder akzeptieren kein `onclick` mehr. Das auskommentierte YouTube-Beispiel im Kategorie-Template lädt weiterhin nichts; die aktive Videoerzeugung für externe OpenCart-Exporte bleibt außerhalb der DEWAWI-Consent-Ausgabe und benötigt eine eigene Betreiberentscheidung.
- Technische Filterung gilt für neue oder ausdrücklich bearbeitete Inhalte und ersetzt keine redaktionelle Bestandskorrektur. Reale Altinhalte wurden weder gelesen noch massenhaft verändert. Vor Livegang bleiben mehrere H1, historische Links, Alt-Texte, externe Quellen und anbieterspezifische Consent-Anforderungen mit dem ausdrücklich freigegebenen Staging-Crawl fachlich zu bearbeiten.

### 5.11 Responsive öffentliche Bilder

- Der gemeinsame `SiteImage`-Helper löst ausschließlich Medien auf, die durch die bestehende mandantenbezogene Publikationsprüfung des aktiven Shops freigegeben sind. Externe URLs, Traversal, fehlende Dateien, geschützte Speicherbereiche und fremde Mandanten werden nicht ausgegeben.
- Die bereits aktive MediaManager-Verarbeitung erzeugt bei Uploads seitenverhältnisgetreue Varianten mit 300, 500, 800 und 1000 Pixeln. Der Renderer referenziert nur wirklich vorhandene Varianten mit passendem Seitenverhältnis und erzeugt beim Seitenabruf keine Dateien.
- Tatsächliche Originalmaße werden pro Request zwischengespeichert und als `width`/`height` ausgegeben. Vorhandene Originaldateien und gespeicherte Medienpfade bleiben unverändert; Bestandsbilder ohne Varianten funktionieren weiterhin mit dem Original.
- CMS-Hero, erste Startseiten-Slide und initiales Produktbild werden nicht lazy geladen und mit hoher Fetch-Priorität versehen. Nachgelagerte CMS-, Karten-, Kategorie-, Listen-, Galerie- und Anfragebilder verwenden `loading="lazy"`.
- Aussagekräftige vorhandene Alt-Texte werden übernommen, leere Medientitel fallen bei Produkten und Kategorien auf deren fachlichen Titel zurück. Das dekorative CMS-Hero-Bild verwendet weiterhin `alt=""`; alle Attribute werden escaped.
- Die zentrale Ausgabe ist in CMS-Hero, Bild/Text- und Kartenblöcken, Kategorien, Produktlisten und -details, Galerien, Anfragekarten, Startseiten-Slides sowie dem Shop-Logo eingebunden. Bestehende Klassen, Bootstrap-Carousels, Modal-IDs und JavaScript-Ereignisse bleiben erhalten.
- Es wurden keine Datenbankfelder, SQL-Migrationen oder Laufzeit-Konvertierungen ergänzt. WebP-/AVIF-Derivate und endgültige Core-Web-Vitals-Messungen bleiben getrennte Folgethemen.

### 5.12 Ladeverhalten und Core-Web-Vitals-Laborprüfung

- `RenderPageBlocks` kennzeichnet ausschließlich den ersten tatsächlich ausgegebenen Hero- oder Bild/Text-Block als möglichen LCP-Medienblock. Weitere CMS-Hero-Bilder bleiben lazy und erhalten keine hohe Fetch-Priorität. Slider und Produktdetail behalten jeweils genau ein priorisiertes initiales Bild.
- Nachgelagerte Bilder verwenden zusätzlich `decoding="async"`. Kritische Bilder behalten normales Decoding, werden nicht lazy geladen und erhalten keine pauschalen Preloads; dadurch entstehen keine durch unpassende Preload-Quellen verursachten Doppeldownloads.
- Der Produktbildbereich reserviert responsiv ein 4:3-Verhältnis. Die bisher starre 400-Pixel-Höhe entfällt auf modernen Browsern, sodass Mobilgeräte weniger leere Fläche rendern, ohne Bilder abzuschneiden. Modale Galerieflächen verwenden 80 Viewport-Prozent bis maximal 800 Pixel.
- Die Shop-Scripts bleiben in ihrer bestehenden Reihenfolge am Ende des Dokuments. Ein pauschales `defer` wäre wegen Bootstrap/jQuery, nachfolgendem kundenspezifischem Analytics-Markup und nicht vollständig inventarisierten Inline-Abhängigkeiten nicht ausreichend abgesichert. Bootstrap- und jQuery-Modernisierung bleibt Phase 3.3.
- Der Website-Crawler prüft nun positive Bilddimensionen, vollständige `srcset`-/`sizes`-Paare, widersprüchliches `loading="lazy"` plus `fetchpriority="high"` sowie mehrere hoch priorisierte Bilder. Diese Prüfung kann später unverändert gegen eine ausdrücklich freigegebene Staging-Website laufen.

Die lokale Medienablage enthält in diesem Stand keine realen Websitebilder oder Varianten, sondern nur die Verzeichnisplatzhalterdatei. Deshalb wurde keine scheinpräzise Bestandskompressionsrate angegeben. Die lokale GD-Erweiterung meldet JPEG-, PNG- und WebP-Unterstützung, aber keine AVIF-Unterstützung. Der ältere MediaManager kann WebP-Derivate nicht konsistent über Erzeugung, Auswahl, Umbenennung, Kopieren und Löschen verwalten. Eine isolierte Konvertierungsfunktion hätte verwaiste Dateien oder kollidierende Namen riskiert und wurde bewusst nicht eingebaut. Vorhandene Originale und WebP-Dateien bleiben unverändert und sicher auslieferbar.

`tests/site/performance-http.py` verwendet ausschließlich den vorhandenen Chromium, Python-Standardbibliothek, lokale synthetische Bilder und das reale `shop.css`. Der mobile Headless-Viewport beträgt technisch 500 Pixel. Im Vergleich der repräsentativen unoptimierten mit der responsiven Ausgabe ergaben sich:

| Laborwert | Unoptimiert mobil | Optimiert mobil | Optimiert Desktop |
|---|---:|---:|---:|
| ausgewähltes Hero-Bild | 1200 px | 500 px | 1200 px |
| gemessene Bildbytes | 3.512.926 | 1.503.417 | 3.512.926 |
| hoch priorisierte Bilder | 2 | 1 | 1 |
| CLS | 0 | 0 | 0 |

Die mobile Bildübertragung sank in dieser synthetischen Fixture um 2.009.509 Bytes beziehungsweise rund 57,2 Prozent. Das ist ein Laborvergleich der Ressourcenauswahl und keine Prognose für konkrete Kundenbilder. Chromium stellt im verwendeten Headless-Dump LCP-Einträge nicht zuverlässig für alle Läufe bereit; deshalb wird kein LCP-Zeitwert behauptet. Der Headless-Modus lud außerdem das weit entfernte Lazy-Bild innerhalb des Messfensters, sodass daraus keine reale Lazy-Loading-Ersparnis abgeleitet wird. INP ist ohne repräsentative reale Benutzerinteraktion nicht messbar. Feldwerte für LCP, CLS und INP bleiben nach Einbau finaler Inhalte auf einer freigegebenen Staging-Website zu erheben.

### 5.13 Öffentliche Frontend-Abhängigkeiten

- Das öffentliche Site-Layout lädt den vollständigen jQuery-Build 3.7.1 mit AJAX-Unterstützung und Bootstrap 4.6.2 CSS sowie Bundle einschließlich Popper. jQuery Migrate, der Slim-Build und zusätzliche Bibliothekskopien werden nicht geladen. Das interne ERP behält seine vorhandenen Legacy-Abhängigkeiten.
- Die versionsgenauen Dateien wurden direkt von `code.jquery.com` beziehungsweise `cdn.jsdelivr.net` geladen. Ihre SHA-384-Werte wurden lokal aus den ausgelieferten Bytes berechnet; alle drei externen Tags verwenden diese SRI-Werte und `crossorigin="anonymous"`.
- Eine lokale Kopie würde dieselben drei Dateien zusätzlich im Repository pflegen, ohne Requests oder Bytes zu reduzieren. Deshalb bleiben die geprüften CDNs bestehen. Ausfallsicherheit und Datenschutz sind gegen den Vorteil der zentralen, unveränderlichen Dateien abzuwägen; ein späteres Self-Hosting muss Cache-Header, Updates und Integritätsprüfung gemeinsam regeln.
- Die Reihenfolge jQuery, Bootstrap-Bundle und `shops.js` bleibt am Dokumentende erhalten. Chromium klassifiziert diese drei Ressourcen dort als nicht render-blockierend. `defer` wurde nicht ergänzt, da nachfolgende kundenspezifische Analytics- und vorhandene Inline-Scripts ohne vollständige Entkopplung ihre Ausführungsreihenfolge ändern könnten.
- In `shop.css` wurden nur die beiden generischen `header`-/`header.home`-Regeln entfernt, die von den identischen spezifischen `.dw-site-header`-Regeln vollständig abgedeckt waren. Themes, Klassen, Breakpoints und Komponentenlayouts bleiben unverändert.

Die reproduzierbare lokale Chromium-Fixture `tests/site/frontend-assets-http.py` lädt die echten, hashverifizierten Bibliotheksdateien über einen lokalen HTTP-Server. Sie prüft Start- und CMS-Seite, Desktop- und Mobilnavigation, Mega-Menü samt Escape, Suche, Produktliste, Collapse, Tabs, Modal, Carousel, Warenkorb-AJAX, Anfrageformular und Checkout. Es traten keine Konsolen-, JavaScript- oder Ressourcenfehler auf. Die Assetmessung umfasst ausschließlich die initialen öffentlichen CSS-/JS-Dateien ohne Bilder und optionale Theme-Datei:

Ein separater JavaScript-Parser ist in der lokalen Umgebung nicht installiert. `shops.js` wurde deshalb nicht nur statisch gelesen, sondern mit beiden aktualisierten Bibliotheken in Chromium vollständig geparst und in den genannten Interaktionen ausgeführt.

| Laborwert | Vorher: jQuery 3.5.1 / Bootstrap 4.5.2 | Nachher: jQuery 3.7.1 / Bootstrap 4.6.2 |
|---|---:|---:|
| initiale CSS-/JS-Requests | 5 | 5 |
| render-blockierende Ressourcen | 2 CSS | 2 CSS |
| nicht render-blockierende Scripts am Dokumentende | 3 | 3 |
| rohe Assetbytes | 357.342 | 359.713 |
| lokal gzip-komprimierte Assetbytes | 82.974 | 83.193 |

Die Aktualisierung erhöht diese Laborgröße damit um 2.371 rohe beziehungsweise 219 gzip-komprimierte Bytes. Sie wird als Kompatibilitäts- und Sicherheitswartung eingeordnet, nicht als gemessene Byte-Einsparung. Reale CDN-Header, TLS-Verbindungen, Cachetreffer, optionale Theme-Dateien und kundenspezifisches Analytics sind in diesen Bytewerten nicht enthalten. LCP, CLS und INP wurden in dieser Abhängigkeits-Fixture nicht ermittelt.

Bootstrap 4.6.2 ist die letzte 4.x-Version und seit Januar 2023 EOL. Eine spätere Bootstrap-5-Migration muss mindestens alle `data-toggle`, `data-target`, `data-slide`, `data-ride` und `data-parent` Attribute auf die neue Datenattributsyntax umstellen, direkte jQuery-Aufrufe wie `.collapse()`, `.tab()`, `.modal()` und `.carousel()` ersetzen, `ml-*`-/`mr-*`-Utilities sowie Input-Groups und Navbars prüfen und sämtliche öffentlichen Komponenten erneut im Browser testen. Diese Migration darf nicht mit den älteren internen ERP-Bibliotheken gekoppelt werden.

### 5.14 Responsive Navigation und Accessibility

- Das Site-Layout besitzt genau einen fokussierbaren `main`-Landmark, einen bei Tastaturfokus sichtbaren Sprunglink sowie beschriftete Haupt- und Footer-Navigationen. Das vorhandene Sprachattribut, Breadcrumb-Markup und die H1-Regeln bleiben unverändert.
- Mega-Menüs erhalten eindeutige Panel-IDs, native Schaltflächen, `aria-controls` und synchrones `aria-expanded`. Geschlossene Panels verwenden `hidden` und sind damit weder sichtbar noch unbeabsichtigt per Tab erreichbar. Escape schließt das aktive Panel und stellt den Fokus auf dessen Auslöser zurück; beim Verlassen des Menüs werden offene Panels geschlossen.
- Der Kategorie-Fallback verwendet kein `href="#"` mehr. Echte Kategorieziele bleiben Links; ein separater Button steuert jeweils das verschachtelte Untermenü. Dieselbe bestehende Bootstrap-Collapse-Navigation bedient Mobilgeräte, schließt per Escape und gibt den Fokus an den Hauptmenübutton zurück.
- Öffentliche Links, Buttons und Formfelder erhalten einen kontrastreichen `:focus-visible`-Indikator. Die Bootstrap-Navbarfarbe wurde von halbtransparentem Grau auf `#343a40` angehoben. Carousel-Symbole besitzen eine dunkle Hinterlegung; dunkle Bereiche verwenden einen gelben Fokusindikator.
- Das Produktbild ist ein echter Modal-Auslöser statt eines klickbaren Bildes. Der Dialog besitzt eine sichtbare Überschrift als zugänglichen Namen und eine beschriftete Schließen-Schaltfläche. Bootstrap 4 übernimmt Fokusbindung, Escape und Rückkehr zum Auslöser; diese Pfade sind mit echten Tastatureingaben geprüft.
- Der Startseiten-Slider besitzt semantische Buttons für Indikatoren und Richtungssteuerung sowie eine Pause-/Abspielen-Schaltfläche. Bei `prefers-reduced-motion: reduce` pausiert er automatisch und CSS-Animationen beziehungsweise Übergänge werden auf ein Minimum reduziert.
- Formularfehler erhalten im öffentlichen Frontend `aria-invalid`, eine eindeutige `aria-describedby`-Verknüpfung und `role="alert"`. Nach dynamischem AJAX-Austausch wird das erste fehlerhafte Feld beziehungsweise der neue Formularbereich fokussiert. Alle geprüften öffentlichen Aktionsbuttons besitzen einen ausdrücklichen `type`.
- Dynamische Warenkorbdaten werden mit jQuery-Textknoten und nicht mehr durch HTML-Template-Literale aufgebaut. Manipulierte Titel und Artikelnummern bleiben sichtbarer Text und können keine Bilder, Scripts oder Ereignishandler erzeugen. Der Warenkorb ordnet sich auf schmalen Viewports vertikal an.

`tests/site/accessibility-http.py` verwendet den bereits vorhandenen ChromeDriver und keine zusätzliche Bibliothek. Echte WebDriver-Eingaben prüfen Tab, Shift+Tab, Enter, Leertaste und Escape, Fokusreihenfolge und -rückgabe, Modal-Fokusbindung, native Formularvalidierung, dynamische Fehler, sichere Warenkorbausgabe sowie `aria-controls` und eindeutige IDs. Die exakten CSS-Viewports 320, 375, 500, 768 und 1365 Pixel sind ohne horizontalen Überlauf geprüft; 320 CSS-Pixel decken zugleich den maßgeblichen Reflow bei 400 Prozent eines 1280-Pixel-Layouts ab. Zentrale Textkontraste erreichen automatisiert mindestens 4,5:1, der Fokusindikator mindestens 3:1 und sichtbare Menü-/Carousel-Schalter mindestens 24 mal 24 CSS-Pixel.

Die initiale CSS-/JS-Requestzahl bleibt trotz der Accessibility-Erweiterungen bei fünf. Der lokale Laborstand umfasst nun 368.900 rohe beziehungsweise 85.115 gzip-komprimierte Assetbytes; gegenüber Phase 3.3 sind das 9.187 rohe und 1.922 gzip-komprimierte Bytes mehr. Das ist der dokumentierte Preis der Navigation-, Formular-, Fokus- und Sicherheitslogik, keine behauptete Performanceverbesserung. LCP, CLS und INP wurden für diese Phase nicht neu bewertet.

Die automatisierten Prüfungen belegen keinen vollständigen WCAG-2.2-AA-Status. Offen bleiben insbesondere manuelle Screenreader-Tests, Sprach- und Verständlichkeitsprüfung, vollständige Kontrastmessung aller realen Theme-/CMS-Kombinationen, physische Touchgeräte, High-Contrast-/Forced-Colors-Modi sowie die Prüfung finaler Inhalte und realer Menütiefen auf Staging. Ein zusätzliches Accessibility-Paket war lokal nicht installiert und wurde nicht nachinstalliert.

### 5.15 Frontend-Abschlussprüfung Phase 3

Die Phasen 3.1 bis 3.4 wurden auf dem dokumentierten Stand gemeinsam und ausschließlich mit lokalen, isolierten Fixtures erneut geprüft. Es wurden keine produktiven Websites gecrawlt, keine Testbestellungen versendet und keine externen Formulare oder Datenbanken beschrieben. Die vorhandenen Testprogramme wurden erweitert; ein zweiter Testapparat oder zusätzliche Abhängigkeiten waren nicht erforderlich.

- Die reale Chromium-Fixture deckt nun neben Navigation, Collapse, Tabs, Modal, Slider, Suche, Checkout und Anfrageformular auch Warenkorb-Hinzufügen, Mengenänderung, Entfernen und Leeren ab. Manipulierte Titel und Artikelnummern bleiben dabei Text. Produktempfehlungs-Auswahl, Optionsdarstellung, Theme-Fallback, Logoabmessungen und Breadcrumbs werden ebenfalls geprüft.
- Die ChromeDriver-Prüfung öffnet die mobile Navigation bei 320, 375, 500 und 768 CSS-Pixeln und kontrolliert die sichtbare Header-Suche sowie den Warenkorb auf Überlauf. Bei allen vier mobilen Breiten und bei 1365 Pixeln passen Logo, Breadcrumbs, Produktkarte und Footer in den Viewport. Die vorhandenen echten Tastatureingaben, Modal-Fokusbindung, ARIA-Zustände, Formularfehler, Reduced Motion, Kontrast und Zielgrößen bleiben Bestandteil derselben Regression.
- Die Shop-, Kontakt-, Medien-, Datei-, ACL-, CSRF- und Mandantenprüfungen wurden gemeinsam mit SEO, Slugs, Redirects, Robots und Sitemap erneut ausgeführt. Die HTTP-Sicherheitsfixtures blieben vollständig lokal und bestätigten insbesondere geschützte Dateien, veröffentlichte Medien, Unterverzeichnisinstallationen, Sessionverhalten und Fehlerantworten.
- Ein veraltetes statisches Testmuster erkannte die inzwischen strengere Unterdrückung von Flash-Meldungen bei Shop- und AJAX-Mailversand nicht. Die Regression prüft jetzt die tatsächlich verwendete kombinierte Guard-Bedingung. Zusätzlich wurde die zwischenzeitlich wieder verschärfte Erfolgsmeldung von „versendet“ auf die nachweisbare Aussage „zum Versand übergeben“ zurückgestellt.
- Weitere funktionale Fehler in den durch Phase 3 geänderten Layout-, Bild-, Asset-, Navigations- oder Accessibility-Pfaden wurden nicht reproduziert. Es erfolgten deshalb keine vorsorglichen Umbauten an Anwendungslogik, Themes oder Routing.

Die aktuelle Assetmessung umfasst weiterhin fünf initiale CSS-/JavaScript-Requests, zwei render-blockierende Stylesheets und drei nicht render-blockierende Scripts am Dokumentende. Nach den delegierten Handlern für die öffentlichen Shop-Interaktionen ergeben sich 374.925 rohe und 86.545 lokal gzip-komprimierte Bytes. Die responsive Bildfixture bestätigt weiterhin 1.503.417 statt 3.512.926 übertragene Bildbytes im synthetischen Mobilvergleich, genau ein hoch priorisiertes Bild und CLS 0. Chromium lieferte weiterhin keinen in allen Läufen belastbaren LCP-Eintrag; INP ist ohne repräsentative reale Benutzerinteraktion nicht bewertet.

Der lokale Abschluss ist keine Produktionsfreigabe. Im Repository befindet sich derzeit keine versionsverwaltete Datei unter `css/themes/`; geprüft sind daher das gemeinsame Stylesheet und der sichere Default-Fallback, nicht unbekannte produktive Themes. Vor einem Rollout bleiben reale Mandantenmenüs, finale Inhalte und Medien, Screenreader, Forced Colors, physische Touchgeräte, CDN-Verfügbarkeit sowie reale LCP-/INP-Feldwerte auf einer ausdrücklich freigegebenen Staging-Umgebung manuell zu prüfen. Bootstrap 5, WebP/AVIF und Self-Hosting bleiben getrennte Entscheidungen.

### 5.16 Consent Management und Tracking-Steuerung

Die öffentliche Analytics-Inventur ergab einen zentralen Ausgabepfad: frei konfigurierbares Statistik-Markup aus `shop.analytics` am Ende von `site.phtml`. Das interne `Application_Plugin_Analytics` dient dem angemeldeten DEWAWI-Backend und bleibt davon getrennt. Konkrete weitere Google-Tag-Manager-, Meta-, LinkedIn-, Matomo- oder vergleichbare öffentliche Tracking-Integrationen wurden im Repository nicht gefunden.

- Die Consent-Oberfläche erscheint nur, wenn für die aktive Website Analytics konfiguriert ist. Auf dem Erstbesuch ist keine Zustimmung vorausgewählt; Ablehnen und Zustimmen stehen als gleichwertig erreichbare Schaltflächen bereit. Ein dauerhaft sichtbarer Footer-Auslöser öffnet die Einstellungen später erneut, der Fokus wechselt zum Panel und nach dem Schließen zurück zum Auslöser. Deutsche und englische Texte sind vorhanden.
- Der Zustand lautet `accepted`, `declined` oder bei fehlendem, veraltetem beziehungsweise ungültigem Wert `unknown`. Ein technisch notwendiges First-Party-Cookie bindet Version, Mandanten-ID und Website-ID. Der Name ist ebenfalls mandanten- und websitebezogen. Das Cookie gilt 180 Tage, ist `HttpOnly`, verwendet `SameSite=Lax`, den Anwendungspfad und auf HTTPS-Websites `Secure`.
- Änderungen erfolgen über eine gleichursprüngliche POST-Anfrage und führen kontrolliert auf einen validierten lokalen Pfad zurück. Es wird kein fremder Return-Host akzeptiert und kein beliebiges Analytics-HTML clientseitig nachgeladen.
- `DEEC_Site_Context::canLoadAnalytics()` gibt `shop.analytics` ausschließlich bei gültigem `accepted`, aktiver Analytics-Konfiguration, indexierbarer Website und `APPLICATION_ENV=production` frei. Dadurch existiert das optionale Markup bei Erstbesuch, Ablehnung, Widerruf, Development und Staging nicht im HTML und kann vom Browser weder angefordert noch ausgeführt werden.
- Warenkorb, Suche, Kontakt-/Anfrageabläufe, Checkout und technisch notwendige Sessions sind nicht an die Analytics-Entscheidung gekoppelt. Es wurde keine externe Consent-Plattform und keine Datenbanktabelle ergänzt.

Die CMS-/Template-Inventur fand zusätzlich ein auskommentiertes YouTube-Iframe im Kategorie-Template und eine aktive YouTube-Generierung im älteren Exportpfad zu externen OpenCart-Shops (inzwischen mit der OpenCart-Anbindung entfernt). Diese Medien sind keine `shop.analytics`-Integration und wurden nicht stillschweigend als technisch notwendig klassifiziert. Sie benötigen vor produktiver Nutzung im jeweiligen Zielsystem eine eigene fachliche Datenschutzentscheidung, beispielsweise Entfernung, datenschutzgerechte Einbettung oder eine getrennte Click-to-load-Freigabe. Neue über die geprüften Admin-Formulare gespeicherte HTML-Felder erlauben durch den zentralen Filter keine `script`-, `iframe`-, externen Bild- oder aktiven CSS-Quellen; vorhandene produktive Legacy-Datensätze konnten ohne Zugriff auf Kundendaten jedoch nicht abschließend inventarisiert oder verändert werden. Auch die weiterhin für das Frontend benötigten jQuery-/Bootstrap-CDNs werden unabhängig vom Analytics-Consent geladen und bleiben hinsichtlich Self-Hosting und Datenschutz betrieblich zu bewerten.

Die lokalen Chromium- und ChromeDriver-Fixtures prüfen Erstbesuch, Zustimmung, Ablehnung, erneutes Öffnen, Fokusführung, Widerruf, Reload, mobile Zielgrößen, Cookieattribute, manipulierte und websitefremde Werte, Shop-/Mandantentrennung sowie die harte Development-/Staging-Sperre. `tracking.js` wird vor Zustimmung und nach Ablehnung nachweislich weder angefordert noch ausgeführt; nach Zustimmung erscheint genau eine Anfrage. Diese technische Prüfung ist keine pauschale DSGVO-Bestätigung. Datenschutzerklärung, Rechtsgrundlage, konkrete Anbieter, Aufbewahrung, internationale Übermittlung und verwendete Analytics-Konfiguration sind je Betreiber fachlich und rechtlich zu prüfen.

### 5.17 Consent-gesteuertes Conversion-Tracking

- `contact_submitted` entsteht ausschließlich nach der erstmaligen Speicherung einer Kontaktanfrage, `technical_inquiry_submitted` ausschließlich nach der erstmaligen Speicherung des finalen Anfrageschritts und `order_submitted` ausschließlich nach dem Commit von Bestellung und Positionen. Validierungs-, Honeypot-, Rate-Limit-, Rollback-, Replay- und Zwischenschrittpfade markieren keine Conversion. Ein späterer E-Mail-Fehler ändert den bereits erfolgreichen Geschäftsvorgang nicht.
- Ein Eventmarker wird nur in einer indexierbaren Production-Website mit gültiger Einwilligung und erkannter Analytics-Schnittstelle kurzzeitig in der bestehenden Session abgelegt. Vor der Ausgabe werden Consent, Umgebung, Mandant, Website und Schnittstelle erneut geprüft. Ablehnung, Widerruf, fehlende Einwilligung und nichtproduktive Umgebungen verwerfen offene Marker; bei späterer Zustimmung findet kein Nachversand statt.
- Unterstützt werden direkt eingebundenes Google-`gtag.js` über `gtag('event', ...)` und Google Tag Manager über einen konfigurierten `dataLayer`. Wird beides erkannt, hat die direkte `gtag`-Schnittstelle Vorrang, damit kein Event doppelt übergeben wird. Freie oder andere Analytics-Snippets ohne eindeutig erkannte Schnittstelle erhalten kein Event und werden nicht verändert.
- Kontakt und technische Anfrage übertragen nur den festen Ereignisnamen und die numerische Website-ID. Eine Bestellung darf zusätzlich den serverseitig bestätigten Gesamtwert und den dreistelligen Währungscode übertragen. Namen, Adressen, E-Mail-Adressen, Telefonnummern, Texte, Artikelangaben und Formular-, CSRF-, Inquiry- oder Checkout-Tokens werden nicht unterstützt. Der serverseitige Marker dient nur der lokalen Einmaligkeitsprüfung und wird nicht an Analytics übergeben.
- Sessionmarker werden nach spätestens zehn Minuten und beim ersten Ausgabeversuch entfernt; die Warteschlange ist auf zehn Einträge begrenzt und an Mandant und Website gebunden. Sichere JSON-Ausgabe, ein bereits konsumiertes DOM-Element und die Markerprüfung im Frontend verhindern erneute Ausführung bei Reload, Zurücknavigation und doppelter Verarbeitung. Die fachliche Idempotenz der Phase 4.2 verhindert zusätzliche Marker bei Replay oder paralleler Doppelübertragung.
- Serverseitig gerenderte Erfolgsseiten und die AJAX-Erfolgsantwort der technischen Anfrage verwenden denselben Dispatcher. Erfolgsantworten sind mit `private, no-store` gekennzeichnet. Die lokale Übergabe an `gtag` oder `dataLayer` belegt ausdrücklich nicht den Empfang oder die Verarbeitung bei einem externen Anbieter.
- Es wurden keine Tracking-Plattform, keine externe JavaScript-Abhängigkeit, kein paralleles Consent-Cookie, keine Eventtabelle und keine SQL-Änderung ergänzt. Die Betreiberkonfiguration, Analytics-Ziele, Conversion-Definitionen und Datenschutzerklärung müssen vor dem produktiven Einsatz fachlich geprüft werden.

### 5.18 Abschlussprüfung Consent, Formulare und Conversion

- Consent, öffentliche Formulare und Conversionmarker wurden gemeinsam gegen fehlende, abgelehnte, widerrufene, manipulierte sowie shop-/mandantenfremde Zustände geprüft. Development und Staging bleiben von optionalem Analytics und Conversion-Dispatch ausgeschlossen; Warenkorb, Suche, Formulare und notwendige Sessions funktionieren unabhängig davon.
- Der Widerruf löschte einen offenen Conversionmarker zuvor erst beim nächsten Shop-Seitenrendering. Bei einem nicht abgeschlossenen Redirect hätte der Marker in der Session verbleiben können. `ConsentController` verwirft ihn nun unmittelbar bei `declined`; eine spätere Zustimmung kann ihn nicht wiederherstellen.
- Consent-POSTs ohne `Origin`, `Referer` oder zulässiges Fetch-Metadata-Signal wurden zuvor als gleichursprünglich behandelt. Sie werden nun abgewiesen. Gleichursprüngliche Browseranfragen, sichere Cookieattribute, lokale Rückkehrpfade und shop-/mandantenbezogene Cookiewerte bleiben erhalten.
- Die eigenständigen Add-/AJAX-Speicherwege des Admin-`TagController` umgingen die im Formular definierten Filter. Neue oder bearbeitete öffentliche Tag-Inhalte werden nun über `Admin_Form_Tag` validiert und gefiltert; unbekannte Felder werden abgewiesen. Slug-Speicherung und bestehende Transaktionen bleiben unverändert. Es wurden keine vorhandenen Kundendaten automatisch umgeschrieben.
- Die Inhaltsinventur bestätigt `shop.analytics` als einzigen absichtlich frei ausführbaren öffentlichen Analytics-Ausgabepfad; er bleibt vollständig consent-gesteuert. Strukturierte Seitenblöcke erlauben keine Script-/Iframe-Tags und referenzieren verwaltete Bilder über die bestehende Medienprüfung.
- Freie Shop-, Seiten-, Kategorie-, Tag- und Produkt-WYSIWYG-Felder entfernen bei neuen Speicherungen Script, Iframe, aktive Style-Konstrukte und externe Bildquellen. Externe normale Hyperlinks bleiben zulässig. Bereits vorhandene Legacy-Datensätze können Markup aus älteren Filterständen enthalten; diese Ressourcen sind nicht automatisch als Analytics erkennbar und müssen vor Livegang anhand echter Staging-Inhalte inventarisiert, entfernt, selbst gehostet oder über eine fachlich definierte Freigabelösung behandelt werden.
- Das im Kategorie-Template gefundene feste YouTube-Markup liegt innerhalb eines HTML-Kommentars und wird vom Browser nicht geladen. `DEEC_Shop` kann dagegen beim Export in ein externes OpenCart-System aus dem Artikelfeld `video` ein YouTube-Iframe erzeugen; Datenschutz und Consent des Zielshops liegen außerhalb der öffentlichen DEWAWI-Consent-Ausgabe und sind separat zu prüfen. Nachtrag: Die OpenCart-Anbindung mit `DEEC_Shop` wurde nach 1.2.2 entfernt; dieser Exportpfad besteht nicht mehr.
- jQuery und Bootstrap werden weiterhin als technisch erforderliche Frontend-Abhängigkeiten mit SRI von externen CDNs geladen. Sie sind nicht Teil von `shop.analytics`; Self-Hosting und die datenschutzrechtliche Betreiberbewertung bleiben vor dem Livegang offen.

### 5.19 HTTPS, kanonische Hosts und Infrastrukturgrenze

- `DEEC_Site_Resolver` vergleicht den Request-Host jetzt exakt mit der normalisierten Authority aus `shop.url`. `www` und Non-`www` sind unterschiedliche Hosts. Nichtstandardisierte Ports werden nur akzeptiert, wenn sie ausdrücklich in `shop.url` stehen; die Standardports 80 und 443 bleiben für den vorgeschalteten HTTP-/HTTPS-Wechsel erreichbar.
- Ungültige Authorities mit Benutzerinformationen, Pfaden, Steuerzeichen, mehreren Ports oder ungültigen Portbereichen werden verworfen. Bei gemeinsam genutzter Authority wird der längste segmentgenau passende Basispfad aus `shop.url` gewählt. Gleich spezifische beziehungsweise doppelte Host-/Basispfad-Zuordnungen werden nicht aufgelöst. Damit kann weder Tabellenreihenfolge noch ein manipulierter Host-Header versehentlich einen anderen Shop oder Mandanten aktivieren.
- `shop.url` wird auf HTTP(S), gültigen Host, Port, sicheren Basispfad und das Fehlen von Zugangsdaten, Query sowie Fragment geprüft. Canonical, Open Graph, Breadcrumb-/Organization-Daten, Robots und Sitemap bleiben dadurch auf derselben vertrauenswürdigen Konfiguration. Unterverzeichnisinstallationen behalten ihren konfigurierten Basispfad.
- Consent-Fallbacks über `Origin` oder `Referer` vergleichen nun Scheme, Host und Port mit dem kanonischen Ursprung aus `shop.url`, nicht mit dem veränderbaren Request-Host. Browser-Fetch-Metadata bleibt die bevorzugte Prüfung.
- `Forwarded` und `X-Forwarded-*` werden von Resolver und Canonical-Erzeugung nicht ausgewertet. Bei TLS-Terminierung vor Apache muss die HTTPS- und Host-Normalisierung am vertrauenswürdigen Edge erfolgen; der Backend-Port darf ausschließlich vom Proxy erreichbar sein und der Proxy muss eingehende Forwarded-Header entfernen und kontrolliert neu setzen.
- Eine globale HTTPS-Regel in `.htaccess` wurde bewusst nicht ergänzt. PHP beziehungsweise `.htaccess` kann ohne installationsbezogene Vertrauensgrenze nicht sicher unterscheiden, ob TLS direkt oder an einem Reverse Proxy terminiert wurde. Eine globale Regel könnte Redirect-Schleifen erzeugen, ACME blockieren oder POST-Daten durch einen ungeeigneten Statuscode verlieren.

Installationsneutrales VHost-Muster für eine direkt terminierende Apache-Installation; Platzhalter sind vor Aktivierung zu ersetzen und mit `apachectl -t` zu prüfen:

```apache
Define DEWAWI_CANONICAL_HOST canonical.example.invalid
Define DEWAWI_DOCUMENT_ROOT /absolute/path/to/dewawi

<VirtualHost *:80>
    ServerName ${DEWAWI_CANONICAL_HOST}
    # Add only DNS- and certificate-verified alternatives.
    # ServerAlias verified-alternate.example.invalid
    DocumentRoot ${DEWAWI_DOCUMENT_ROOT}

    RewriteEngine On
    RewriteRule ^/?\.well-known/acme-challenge/ - [END]
    RewriteCond %{REQUEST_METHOD} =GET [OR]
    RewriteCond %{REQUEST_METHOD} =HEAD
    RewriteRule ^ https://${DEWAWI_CANONICAL_HOST}%{REQUEST_URI} [R=301,END,NE]
    RewriteRule ^ https://${DEWAWI_CANONICAL_HOST}%{REQUEST_URI} [R=308,END,NE]
</VirtualHost>

<VirtualHost *:443>
    ServerName ${DEWAWI_CANONICAL_HOST}
    DocumentRoot ${DEWAWI_DOCUMENT_ROOT}
    SSLEngine On
    SSLCertificateFile /absolute/path/to/fullchain.pem
    SSLCertificateKeyFile /absolute/path/to/private-key.pem
    Protocols h2 http/1.1

    <Directory "${DEWAWI_DOCUMENT_ROOT}">
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

Alternative HTTPS-Hosts benötigen bereits für ihre Weiterleitung ein Zertifikat, das den aufgerufenen Host abdeckt. Sie gehören in einen getrennten TLS-VHost, der GET/HEAD mit 301 und sonstige Methoden mit 308 unmittelbar auf `<canonical-host>` weiterleitet. Ein zuerst geladener Default-VHost muss unbekannte Hosts ablehnen, statt sie an den ersten Shop-VHost durchzureichen. Bei Reverse Proxies gelten dieselben Regeln am Edge: kanonischen Host und HTTPS in einem Schritt normalisieren, `Host` kontrolliert weiterreichen, Backendzugriff netzseitig beschränken und keine frei angelieferten Proxy-Header als Vertrauenssignal verwenden.

Vor der produktiven Aktivierung je öffentlicher Website:

1. Vollständiges Backup von Anwendung, Datenbank, Medien und aktiver Serverkonfiguration erstellen sowie Rollback testen.
2. A-/AAAA-/CNAME-Ziele der kanonischen und ausdrücklich vorgesehenen alternativen Hosts prüfen. Nicht konfigurierte Hosts dürfen den VHost nicht erreichen.
3. `shop.url` exakt auf die endgültige `https://`-Adresse einschließlich gewünschtem `www`-/Non-`www`, optionalem Port und Unterverzeichnispfad setzen. Doppelte aktive Kombinationen aus Authority und Basispfad über alle Mandanten ausschließen.
4. Zertifikat, SAN-Namen, vollständige Kette, Ablauf und automatische Erneuerung prüfen; bei Let's Encrypt zusätzlich `certbot renew --dry-run` oder das Äquivalent des eingesetzten Clients ausführen.
5. Apache-/Proxy-Konfiguration syntaktisch prüfen, VHost-Reihenfolge kontrollieren und sicherstellen, dass ACME ohne Redirect erreichbar bleibt. GET/HEAD müssen genau einmal mit 301 auf HTTPS und den kanonischen Host führen; POST muss mit 308 methodenerhaltend weitergeleitet oder bereits am Edge ausschließlich über HTTPS angenommen werden.
6. Canonical, Open Graph, Robots, Sitemap, historische Slug-301, Medien, Downloads, Consent, Kontakt, Anfrage und Checkout auf der freigegebenen Staging-Installation testen. Alternative und unbekannte Hosts sowie manipulierte Forwarded-Header negativ prüfen.
7. `X-Content-Type-Options`, `Referrer-Policy` und `Permissions-Policy` kontrollieren. Eine öffentliche CSP zunächst anhand realer Ressourcen als `Content-Security-Policy-Report-Only` entwickeln; Frame-, Analytics-, Zahlungs- und Medienanforderungen vor Erzwingung fachlich abnehmen.
8. Mixed Content und interne HTTP-Links mit dem vorhandenen Crawler und Browserkonsole prüfen, beispielsweise `python3 tests/site/crawl.py --url https://<canonical-host>/ --indexable auto --format json`.
9. HTTP/2 mit dem tatsächlich eingesetzten Client/Monitoring prüfen. HTTP/3 ist nur bei unterstütztem Edge und eigener Betriebsfreigabe einzuführen.
10. HSTS erst nach stabiler ausschließlicher HTTPS-Erreichbarkeit zunächst mit kurzer Laufzeit wie `max-age=300` aktivieren und überwachen. Schrittweise erhöhen; `includeSubDomains` und Preload erst nach vollständigem Subdomain-Audit.

Geeignete Prüfkommandos sind unter anderem `apachectl -t`, `apachectl -S`, `openssl s_client -connect <canonical-host>:443 -servername <canonical-host> -verify_return_error`, `curl -I http://<canonical-host>/`, `curl -I https://<canonical-host>/`, `curl --http2 -I https://<canonical-host>/` sowie kontrollierte `curl --resolve`-Aufrufe vor einer DNS-Umschaltung. Diese Liveprüfungen wurden im Rahmen dieser Repository-Phase nicht ausgeführt.

### 5.20 Backup, Wiederherstellung und Rollback

Der Sicherungsumfang folgt den tatsächlichen Schreibpfaden der Anwendung:

| Bestandteil | Behandlung | Begründung |
|---|---|---|
| MariaDB-Datenbank | Vollständig sichern | Enthält alle Mandanten-, Shop-, Beleg-, Berechtigungs-, Slug- und Redirectdaten sowie den tatsächlich migrierten Schemazustand. |
| Versionierter Anwendungscode | Exakten Git-Commit als Releasearchiv sichern | Ermöglicht eine vom veränderbaren Arbeitsverzeichnis unabhängige Wiederherstellung desselben Codestands. |
| `files/` | Vollständig außer `files/import/` sichern | Enthält unter anderem ausgestellte Belege, geschützte Anhänge, Artikeldateien, Downloads, Bilder und Exporte. `files/import/` ist ausschließlich temporäres Import-Staging und darf erst nach Schreibsperre ausgeschlossen werden. |
| `media/` | Vollständig sichern | Enthält öffentliche, nach Mandant getrennte Website- und Shopmedien. |
| `templates/` | Sichern | Kann installationsbezogene Druck- und Anwendungsvorlagen enthalten. |
| `configs/database.ini` und vorhandenes `configs/magento.ini` | Verschlüsselt sichern | Diese ignorierten lokalen Dateien werden nicht durch Git wiederhergestellt und können Zugangsdaten enthalten. |
| Vorhandenes `configs/mail-credentials.key` und `configs/mail.ini` | Verschlüsselt sichern, zusammen mit Datenbank und `files/mail/` (Originale, Entwurfsanhänge und gesendete Nachrichten) | Der Schlüssel entschlüsselt die in der Datenbank gespeicherten IMAP-Passwörter des Posteingangs und ab 1.2.0 die SMTP-Passwörter von Benutzern, Mandanten, Shops und eigenen Absenderkonten gemeinsamer Postfächer; ohne ihn müssen sie neu eingegeben werden. Sicherungen aus der Zeit vor der SMTP-Umstellung (`application/cli/smtp-credentials.php`, siehe `docs/mail-inbox.md`) enthalten SMTP-Passwörter im Klartext und bleiben entsprechend zu schützen; eine daraus wiederhergestellte Datenbank wird in einer Update-Wartung erneut umgestellt, bevor der Normalbetrieb freigegeben wird. Bei Schlüsselverlust nie einen neuen Schlüssel neben vorhandenen Chiffraten anlegen, sondern den gesicherten wiederherstellen. Er ist weder in Git noch im Quellcodearchiv eines Releases enthalten. `mail.ini` enthält optionale Betreiberfreigaben für Mailserver. |
| `cache/`, `session/` | Nicht sichern | Enthalten regenerierbare Vorschaubilder, Cache-, Rate-Limit- und Sitzungsdaten, aber keine maßgebliche Wiederherstellungsquelle. Nach einem Restore müssen Sitzungen bewusst neu beginnen. Sitzungen von Versionen vor 1.2.0 können SMTP-Passwörter enthalten; die SMTP-Umstellung beim ersten Upgrade bereinigt sie. |
| `logs/` | Nicht als Anwendungsbackup behandeln | Operative Logs benötigen eine eigene, zugriffs- und aufbewahrungsgeregelte Archivierung, sind aber nicht zum Wiederanlauf erforderlich. |
| VHost-/Proxy-, TLS-, Dienst-, Cron-, Queue-, Firewall- und Secret-Store-Konfiguration außerhalb des Repositorys | Getrennt sichern und inventarisieren | Diese Werte sind installationsabhängig und dürfen nicht in dieses Repository oder das öffentliche Dokumentverzeichnis kopiert werden. |

Eine Sicherung muss außerhalb von Repository und Document Root liegen. Das Zielverzeichnis erhält Modus `0700`, jede Sicherungsdatei `0600`; der Transfer und die Speicherung auf einem getrennten Medium müssen verschlüsselt sein. Mindestens eine Kopie muss von Anwendung und Datenbankserver getrennt und gegen Änderung oder Löschung geschützt sein. Aufbewahrungsfristen, Rotation, RPO, RTO, Schlüsselverwaltung, Zugriffsprotokollierung und Löschung sind Betreiberentscheidungen und vor dem Livegang schriftlich festzulegen. Eine bloß lokal angeschlossene Kopie ist kein ausreichender Schutz gegen Serververlust oder Kompromittierung.

#### Konsistente Sicherung

Vor Beginn müssen Wartungsmodus oder vorgeschaltete Zugriffssperre aktiv sein, schreibende HTTP-Anfragen beendet und Hintergrundjobs, Imports, Exporte sowie Queues angehalten sein. Erst nach dem finalen Checksum-Manifest darf die Schreibsperre aufgehoben werden. Dadurch gehören Datenbankreferenzen und Dateien zu demselben Zeitpunkt. `--single-transaction` erzeugt für InnoDB eine konsistente Datenbanksicht; nichttransaktionale Tabellen und gleichzeitig laufende DDL sind deshalb zusätzlich durch die Schreibsperre auszuschließen.

Passwörter dürfen weder als Kommandozeilenargument noch in Shell-History oder Logs erscheinen. `DB_CNF` verweist auf eine außerhalb des Webroots durch Secret-Provisionierung angelegte Datei mit Modus `0600`:

```ini
[client]
user = <backup-user>
password = <secret-from-approved-secret-store>
host = <database-host>
```

Bei lokaler Socketverbindung wird `host` durch `socket = <database-socket>` ersetzt. Der Backup-Benutzer benötigt nur die für vollständigen Dump einschließlich Trigger, Routinen und Events erforderlichen Leserechte. Die Platzhalter im folgenden Bash-Ablauf sind bewusst installationsneutral:

```bash
set -euo pipefail
umask 077

export APP_ROOT="<absolute-application-root>"
export BACKUP_ROOT="<absolute-backup-root-outside-document-root>"
export DB_CNF="<absolute-root-only-client-file>"
export DB_NAME="<database-name>"

BACKUP_ID="$(date -u +%Y%m%dT%H%M%SZ)"
STAGE="$BACKUP_ROOT/$BACKUP_ID.partial"
FINAL="$BACKUP_ROOT/$BACKUP_ID"
test ! -e "$STAGE" && test ! -e "$FINAL"
mkdir -m 0700 -p "$BACKUP_ROOT"
mkdir -m 0700 "$STAGE"
test -f "$APP_ROOT/configs/database.ini"
test "$(stat -c %a "$DB_CNF")" = 600

SOURCE_COMMIT="$(git -C "$APP_ROOT" rev-parse --verify HEAD)"
test -z "$(git -C "$APP_ROOT" status --porcelain --untracked-files=all)"
git -C "$APP_ROOT" archive --format=tar --output="$STAGE/application.tar.partial" "$SOURCE_COMMIT"
test -s "$STAGE/application.tar.partial"
mv "$STAGE/application.tar.partial" "$STAGE/application.tar"

test ! -L "$APP_ROOT/configs/database.ini"
OPTIONAL_CONFIGS=(configs/magento.ini configs/mail-credentials.key configs/mail.ini)
for path in "${OPTIONAL_CONFIGS[@]}"; do
    test ! -L "$APP_ROOT/$path"
done
if find "$APP_ROOT/files" "$APP_ROOT/media" "$APP_ROOT/templates" -type l -print -quit | grep -q .; then
    echo "Persistent paths contain a symbolic link; backup aborted" >&2
    exit 1
fi

FILE_PATHS=(files media templates configs/database.ini)
for path in "${OPTIONAL_CONFIGS[@]}"; do
    if test -e "$APP_ROOT/$path"; then
        FILE_PATHS+=("$path")
    fi
done
tar --create --numeric-owner --file="$STAGE/files.tar.partial" \
    --directory="$APP_ROOT" --exclude='files/import' --exclude='files/import/**' \
    -- "${FILE_PATHS[@]}"
test -s "$STAGE/files.tar.partial"
mv "$STAGE/files.tar.partial" "$STAGE/files.tar"

(
    cd "$APP_ROOT"
    {
        find files media templates -type f ! -path 'files/import/*' -print0
        printf '%s\0' configs/database.ini
        for path in "${OPTIONAL_CONFIGS[@]}"; do
            test ! -e "$path" || printf '%s\0' "$path"
        done
    } | sort -z | xargs -0 sha256sum
) > "$STAGE/files.sha256.partial"
test -s "$STAGE/files.sha256.partial"
mv "$STAGE/files.sha256.partial" "$STAGE/files.sha256"

if ! mariadb-dump --defaults-extra-file="$DB_CNF" \
    --single-transaction --quick --routines --events --triggers --hex-blob \
    --default-character-set=utf8mb4 --databases "$DB_NAME" \
    > "$STAGE/database.sql.partial"; then
    echo "Database dump failed; partial backup retained for diagnosis" >&2
    exit 1
fi
test -s "$STAGE/database.sql.partial"
mv "$STAGE/database.sql.partial" "$STAGE/database.sql"

{
    printf 'backup_id=%s\n' "$BACKUP_ID"
    printf 'source_commit=%s\n' "$SOURCE_COMMIT"
    printf 'application_version=1.1.7\n'
    printf 'next_migration=1.1.8\n'
    mariadb --defaults-extra-file="$DB_CNF" --batch --skip-column-names \
        -e 'SELECT CONCAT("database_version=", VERSION())'
    (
        cd "$APP_ROOT"
        sha256sum install/config/structure.sql install/config/update-1.1.7-1.1.8.sql
    )
} > "$STAGE/metadata.txt.partial"
mv "$STAGE/metadata.txt.partial" "$STAGE/metadata.txt"

(
    cd "$STAGE"
    sha256sum application.tar files.tar files.sha256 database.sql metadata.txt \
        > SHA256SUMS.partial
    mv SHA256SUMS.partial SHA256SUMS
    chmod 0600 application.tar files.tar files.sha256 database.sql metadata.txt SHA256SUMS
    sha256sum --check SHA256SUMS
)
mv "$STAGE" "$FINAL"
```

Der Metadatensatz muss zusätzlich das betriebliche Wartungsfenster, Sicherungsziel, verantwortliche Person und den tatsächlich geprüften Schemazustand nennen. Da DEWAWI keine universelle Migrationstabelle besitzt, sind vor einer Migration insbesondere die erwarteten Tabellen, Spalten und Indizes aus `information_schema` zu protokollieren. Vor `1.1.7` nach `1.1.8` gehören dazu mindestens `slugredirect` sowie `shoporder.token` und `clientid_shopid_token`. Der Dump selbst bleibt die maßgebliche vollständige Schemaaufnahme. Ein fehlgeschlagener Lauf behält den Suffix `.partial` und darf weder als gültige Sicherung rotiert noch ausgelagert werden.

#### Isolierte Wiederherstellungsprobe

Eine Wiederherstellung erfolgt zunächst ausschließlich auf einem getrennten Host oder in einem abgeschotteten Testnetz mit leerer MariaDB-Instanz und leerem Restore-Verzeichnis. Ausgehende E-Mails, Tracking, Webhooks, Cronjobs (einschließlich des E-Mail-Abrufs `application/cli/mail-sync.php`, der sonst u. a. noch ausstehende Lesestatusänderungen persönlicher Postfächer auf den Mailserver schriebe), Queues und externe Integrationen bleiben deaktiviert. Das ursprüngliche `database.ini` wird nur als verschlüsseltes Sicherungsobjekt behandelt; vor dem ersten Anwendungsstart muss eine Testkonfiguration auf die isolierte Datenbank und kontrollierte Testdienste zeigen. Niemals mit den wiederhergestellten Produktionszugängen eine Testanwendung starten.

Beispiel für die vorbereitenden Schritte; `RESTORE_CNF` darf ausschließlich die leere isolierte MariaDB erreichen:

```bash
set -euo pipefail
umask 077
export BACKUP_SET="<absolute-verified-backup-set>"
export RESTORE_ROOT="<absolute-empty-release-directory>"
export RESTORE_DATA="<absolute-empty-data-staging-directory>"
export RESTORE_CNF="<absolute-isolated-restore-client-file>"

test "$(stat -c %a "$RESTORE_CNF")" = 600
(cd "$BACKUP_SET" && sha256sum --check SHA256SUMS)
mkdir -m 0700 "$RESTORE_ROOT" "$RESTORE_DATA"
tar --extract --file="$BACKUP_SET/application.tar" --directory="$RESTORE_ROOT" \
    --same-permissions --no-same-owner
tar --extract --file="$BACKUP_SET/files.tar" --directory="$RESTORE_DATA" \
    --same-permissions --no-same-owner --keep-old-files
(cd "$RESTORE_DATA" && sha256sum --check "$BACKUP_SET/files.sha256")
test ! -e "$RESTORE_ROOT/configs/database.ini"
install -m 0600 "$RESTORE_DATA/configs/database.ini" "$RESTORE_ROOT/configs/database.ini"
# Before starting PHP, replace production endpoints with isolated test endpoints.
mariadb --defaults-extra-file="$RESTORE_CNF" < "$BACKUP_SET/database.sql"
```

Danach werden Schema und Daten geprüft. Erst bei erfolgreichem Datenbankvergleich dürfen `files/`, `media/`, `templates/` und gegebenenfalls die separat geprüfte optionale Konfiguration aus `RESTORE_DATA` in den neuen Release übernommen werden. Vorher muss eine vollständige Kollisionsprüfung belegen, dass das Ziel außer den versionierten `.gitkeep`-Platzhaltern keine Dateien enthält. Die Übernahme muss vorhandene Ziele ablehnen; sie darf nicht mit einer überschreibenden Kopieroption erfolgen.

Reihenfolge und Mindestprüfungen:

1. Sicherung in ein Verzeichnis mit Modus `0700` übertragen, Besitz und Berechtigung prüfen und im Sicherungsverzeichnis `sha256sum --check SHA256SUMS` ausführen. Bei einem Fehler sofort abbrechen.
2. `source_commit` aus `metadata.txt` mit dem freigegebenen Release abgleichen. `application.tar` in ein leeres Release-Verzeichnis mit `tar --extract --same-permissions --no-same-owner` entpacken. Der Commit muss im vertrauenswürdigen Repository weiterhin als Commitobjekt vorhanden sein.
3. `files.tar` zunächst in ein separates leeres Daten-Restore-Verzeichnis entpacken. GNU tar erhält `--same-permissions --no-same-owner --keep-old-files`; vorhandene Dateien, absolute Pfade, `..`, symbolische Links, Hardlinks und Gerätedateien sind vor dem Entpacken als Fehler zu behandeln. Danach aus diesem Verzeichnis `sha256sum --check <backup>/files.sha256` ausführen.
4. Nur die wiederhergestellten Konfigurationen auf Modus `0600` und kontrollierte Testziele prüfen und in den neuen Release übernehmen. Produktionsziele müssen vor dem ersten PHP-Prozess durch isolierte Testziele ersetzt sein.
5. Eine ausschließlich für die leere isolierte MariaDB gültige Clientdatei mit Modus `0600` verwenden und `mariadb --defaults-extra-file=<restore-client-file> < database.sql` ausführen. Der im Dump enthaltene Datenbankname darf auf keinem produktiven Server verwendet werden.
6. Tabellenanzahl, Engines, Zeichensätze, Constraints, Trigger, Routinen, Events, relevante `information_schema`-Merkmale und die erwartete Migrationsebene mit `metadata.txt` vergleichen. Mandantenanzahl und je Mandant ausgewählte Zeilenzahlen beziehungsweise fachliche Kontrollsummen prüfen; keine Rohdaten in Prüfprotokolle schreiben.
7. Erst danach `files/`, `media/` und `templates/` ohne Überschreiben in den neuen Release übernehmen. Dateianzahl, Prüfsummen und Berechtigungen erneut prüfen. Stichproben für ausgestellte Belege, geschützte Anhänge, Artikeldateien, Downloads, Exporte, Vorlagen und öffentliche Medien aus mindestens zwei Mandanten durchführen. Private Dateien müssen unter `files/`, öffentliche Medien unter `media/` und alle Tenantpfade unverändert bleiben.
8. Die Anwendung erst danach mit blockiertem externem Netz und Testkonfiguration starten. Login, Berechtigungen, Mandantenwechsel, Beleganzeige, geschützte Downloads, öffentliche Medien, Canonicals, Sitemap und Redirects prüfen. Schreibtests dürfen ausschließlich in dieser wiederhergestellten Kopie stattfinden.
9. Dauer, Ergebnis, erkannte Abweichungen und tatsächlich erreichbares RPO/RTO protokollieren. Erst eine vollständig erfolgreiche Probe erlaubt die Sicherung als wiederherstellbar zu kennzeichnen; ein erfolgreicher `mariadb-dump` allein genügt nicht.

`python3 -B tests/install/backup-restore.py` automatisiert diesen Kern lokal ohne bestehende Daten zu verwenden. Die Prüfung erzeugt und liest ein Releasearchiv des protokollierten Git-Commits, startet eine temporäre MariaDB, sichert und rekonstruiert InnoDB-Daten einschließlich Trigger, Routine und Event, erkennt einen abweichenden Schemazustand, verifiziert Mandantentrennung und Fehlerverhalten und entfernt die Instanz anschließend. Eine synthetische Dateihierarchie prüft Ausschlüsse, Symlink-Abbruch, Prüfsummen, Modi, unveränderte private und öffentliche Pfade sowie den Abbruch vor einem Überschreiben vorhandener Medien.

Ein vollständiges Systembackup enthält alle Mandanten, weil gemeinsame Stammdaten, Berechtigungen und Beziehungen nicht sicher durch rohe SQL- oder Tar-Filter getrennt werden können. Ein Restore nur eines Mandanten ist daher kein Standard-Rollback. Er benötigt einen eigens fachlich freigegebenen, referenzbewussten Export-/Importweg und negative Cross-Tenant-Tests; bis dahin wird nur das vollständige Backup in einer isolierten Umgebung wiederhergestellt.

#### Rollback-Entscheidung

| Änderung seit Sicherung | Zulässige Rücknahme | Auswirkung |
|---|---|---|
| Nur Code, keine Schema- oder Datenänderung | Auf den zuvor freigegebenen Release-Commit umschalten; Datenbank und persistente Dateien unangetastet lassen. | Kurzer Release-Rollback möglich, sofern der alte Code mit dem unveränderten Schema kompatibel ist. |
| Persistente Dateien ohne Datenbankbezug | Betroffene Dateien nach Schreibsperre aus dem passenden Snapshot wiederherstellen; nie pauschal bestehende Medien überschreiben. | Nach dem Backup entstandene Dateiversionen gehen für den gezielt ersetzten Umfang verloren. |
| Daten und Dateien mit gemeinsamen Referenzen | Zusammengehörige Datenbank- und Dateisicherung vollständig auf eine isoliert geprüfte Zeitmarke zurücksetzen. | Alle nach dieser Zeitmarke entstandenen Schreibvorgänge gehen verloren; RPO und Fachfreigabe sind zwingend. |
| Begonnene oder abgeschlossene Migration | Kein automatisches Down-SQL und kein reiner Code-Rollback. Code, Datenbank und persistente Dateien aus der unmittelbar vor der Migration erstellten, gemeinsam geprüften Sicherung vollständig wiederherstellen. | Geplantes Wartungsfenster und bewusster Datenverlust seit dem Snapshot; alternativ Vorwärtskorrektur nach eigener Freigabe. |
| Infrastruktur-/TLS-Änderung ohne Anwendungsdatenänderung | Vorherige geprüfte VHost-/Proxy-/Dienstkonfiguration aus deren getrenntem Backup aktivieren und Syntax sowie Erreichbarkeit neu prüfen. | Anwendungssnapshot bleibt unverändert; DNS- und Zertifikatszustand müssen weiterhin passen. |

Für die laufende Migration von `1.1.7` nach `1.1.8` ist unmittelbar vor dem ersten SQL-Schritt eine vollständige gemeinsame Sicherung Pflicht. Ein teilweise migriertes Schema wird nicht durch erneutes blindes Ausführen oder eine erfundene Down-Migration zurückgesetzt. Entweder wird nach Zustandsprüfung und separater Freigabe vorwärts vervollständigt, oder die gesamte Vor-Migrationsdatenbank zusammen mit passendem Code und Dateistand wiederhergestellt. Die in Abschnitt 6 beschriebene zustandsabhängige Nacharbeit ist ausschließlich ein kontrollierter Vorwärtsweg.

### 5.21 HTTP-Caching und Kompression

Die Auslieferung ist nach der bestehenden Vertrauensgrenze klassifiziert. Die Regeln für `files/`, `media/` und `cache/` stehen weiterhin vor dem vorhandenen statischen Dateibypass und führen diese Anfragen durch die Anwendung. Es wurde weder eine zweite Medienroute noch ein öffentlicher HTML-Seitencache eingeführt.

| Ressourcentyp | Cache- und Validatorstrategie | Kompression |
|---|---|---|
| Vorhandene statische CSS-, JavaScript-, Font-, Icon- und Bilddateien mit 12-stelligem Inhalts-Hash `v` | `public, max-age=31536000, immutable`; ETag, Last-Modified und typabhängiges Expires. Der Hash wird aus den realen Dateibytes gebildet und ändert die URL bei jedem Inhaltswechsel. | CSS, JavaScript und SVG werden bei Clientunterstützung komprimiert; Fonts und Rasterbilder nicht. |
| Dieselben statischen Dateitypen ohne gültigen Versionsparameter | `public, max-age=0, must-revalidate` und bereits abgelaufenes Expires; ETag/Last-Modified ermöglichen 304 statt erneuter Übertragung. | Textbasierte Dateien werden komprimiert. |
| Tatsächlich veröffentlichte Medien aus der bestehenden Anwendungsauslieferung | `public, max-age=3600` mit ETag, Last-Modified und Expires; `If-None-Match` beziehungsweise `If-Modified-Since` erzeugt 304. Die bisherige Shop-, Pfad- und Mandantenauflösung entscheidet weiterhin vor diesen Headern über die Veröffentlichung. | Bilder, PDF und andere binäre Downloads werden nicht zusätzlich komprimiert. |
| Öffentliche dynamische Website-, CMS-, Produkt-, Kategorie-, Such-, Sitemap- und Robots-Antworten | Standardmäßig `private, no-store`; eine ausdrücklich vorher gesetzte fachliche Route-Policy wird nicht überschrieben. Dadurch werden Shopkontext, Consent, Warenkorb, Conversionmarker und Sessiondaten nicht in gemeinsamen Browser-/Proxy-Caches vermischt. | HTML, JSON und XML können über Inhaltsaushandlung komprimiert werden. |
| Interne ERP-, Login-, Checkout-, Formular-, Consent-, Conversion-, personalisierte AJAX- und geschützte Dateiantworten | `private, no-store`; private Dateien erhalten bewusst keine öffentlichen Validatoren. | Text kann transportseitig komprimiert werden; bereits komprimierte Downloads nicht. |

Das öffentliche Site-Layout hängt an die drei lokalen Anwendungsassets `shop.css`, eine optionale Theme-CSS und `shops.js` automatisch die ersten zwölf Hexzeichen ihres SHA-256-Inhaltshashes an. Dateipfade, Bibliotheksreihenfolge und externe SRI-geschützte CDN-URLs bleiben unverändert. Dadurch gibt es nach einem Deployment keine veraltete Langzeitkopie unter derselben Asset-URL und keine neue Build-Pipeline.

Die `.htaccess`-Regeln verwenden ausschließlich optionale `<IfModule>`-Blöcke. `mod_headers` setzt die statische Cache-Policy, `mod_expires` ergänzt nur gemeinsam mit `mod_headers` typbezogenes Expires, `mod_filter` mit `mod_deflate` stellt gzip bereit und `mod_brotli` ergänzt Brotli. Apache setzt bei komprimierten Antworten `Vary: Accept-Encoding`; GET, HEAD, unveränderte Clients und Content-Length wurden real geprüft. Fehlt Brotli, wird gzip verwendet. Fehlen `mod_headers` oder alle optionalen Header-/Expires-/Kompressionsmodule, werden statische Dateien ohne riskante Langzeitfrist weiterhin ausgeliefert. `mod_rewrite` bleibt unabhängig davon eine bestehende Pflichtvoraussetzung der Anwendung.

Die isolierte Apache-Fixture hat für identische Laborinhalte folgende übertragenen Bodygrößen gemessen. Dies sind keine Produktions- oder Core-Web-Vitals-Werte:

| Fixture | Unkomprimiert | Komprimiert | Verfahren |
|---|---:|---:|---|
| HTML | 10.822 Bytes | 115 Bytes | gzip |
| CSS (`ui.css`) | 46.443 Bytes | 8.391 Bytes | gzip |
| JavaScript (`global.js`) | 144.684 Bytes | 31.131 Bytes | Brotli |
| JSON | 10.814 Bytes | 106 Bytes | gzip |
| XML | 10.840 Bytes | 129 Bytes | gzip |

Die stark repetitiven HTML-/JSON-/XML-Fixtures dienen bewusst nur dem deterministischen Funktions- und Bytevergleich. Zusätzlich wurden Rohantworten ohne `Accept-Encoding`, Brotli-Priorität, gzip-Fallback ohne Brotli, keine Kompression von PNG, Validatoren, zweiter Abruf mit 304, Cache-Control, Expires, Vary, Content-Length, Root- und Unterverzeichnisinstallation getestet.

Der in `Bootstrap` registrierte Zend-Dateicache besitzt weiterhin 24 Stunden Lebensdauer. Im Anwendungscode wurde kein Verbraucher dieses registrierten Caches gefunden; die vorhandenen Zugriffe in Zend-Bibliothekscode rechtfertigen keine Änderung. Direkter HTTP-Zugriff auf `cache/` bleibt durch die Anwendungsroute gesperrt. Deshalb wurden weder Lebensdauer noch Schlüssel oder Invalidierung ohne nachgewiesenen Fehler geändert.

Für bestehende Installationen sind vor Aktivierung die verfügbaren Apache-Module und zulässigen Overrides zu prüfen. Wenn ein Reverse Proxy oder CDN komprimiert, muss genau eine kontrollierte Schicht die Inhaltskodierung übernehmen; am Edge sind `Vary: Accept-Encoding`, unveränderte Cache-Control-/Validatorheader sowie keine Kompression von Binärdownloads zu verifizieren. Proxy-Caches dürfen dynamische oder private Antworten nicht entgegen `private, no-store` speichern. Änderungen der VHost-/Proxykonfiguration gehören in deren getrenntes Backup und benötigen Syntax-, Root-/Unterverzeichnis-, HTTP-/HTTPS-, GET-/HEAD-, 304- und Mandantentests. HTTP/2/HTTP/3 und reale Core Web Vitals bleiben Eigenschaften der Zielinfrastruktur und finalen Inhalte.

### 5.22 Verfügbarkeit und Störungserkennung

`tests/site/monitor.py` ergänzt den vorhandenen vollständigen Website-Crawler um einen bewusst kleinen Endpoint-Check. Der Monitor analysiert keine Seitenstruktur und folgt keinen Links. Er liest ausschließlich eine ausdrücklich angegebene lokale JSON-Konfiguration, akzeptiert nur GET und HEAD und führt weder Login, Formularübertragung, Consent-Änderung, Warenkorbzugriff, Bestellung, E-Mail noch Datenbankabfrage aus. Es existiert keine öffentliche Monitoring- oder Diagnose-Route.

Je konfiguriertem Ziel werden DNS-Auflösung, TCP-Verbindung, bei HTTPS die Zertifikatskette und Hostnamensbindung sowie anschließend der erwartete HTTP-Status geprüft. Die Ausgabe enthält Prüfzeitpunkt, Gesamtdauer, DNS-/TCP-/TLS-/HTTP-Dauer, tatsächlichen Status, End-URL, Redirectschritte und bei HTTPS Ablaufdatum sowie verbleibende Tage. DNS-, TCP- und HTTP-Timeouts sind begrenzt. Redirects werden nur auf ausdrückliche Konfiguration verfolgt; Schleifen, fehlende oder ungültige Ziele, HTTPS-Downgrades und Wechsel aus der konfigurierten Menge von Scheme, Host und Port sind kritisch. Ein bewusst erwarteter 404, beispielsweise für die Sitemap einer nicht indexierbaren Website, ist dagegen erfolgreich.

Zertifikate werden immer mit dem System-Truststore oder einem ausdrücklich über `--ca-file` angegebenen Betreiber-Truststore validiert. Es gibt keine Option zum Abschalten der Ketten- oder Hostnamenprüfung. Die Standardschwellen liegen bei 30, 14 und 7 Tagen. Der jeweils nächste erreichte Schwellenwert erzeugt `WARNING`; abgelaufene Zertifikate, falsche Hostnamen und sonstige Validierungsfehler sind `CRITICAL`.

Beispiel einer ausschließlich lokal zu pflegenden Konfiguration mit Platzhalteradressen:

```json
{
  "timeout": 10,
  "max_redirects": 10,
  "certificate_warning_days": [30, 14, 7],
  "targets": [
    {
      "name": "Canonical homepage",
      "url": "https://www.example.invalid/",
      "expected_status": 200,
      "response_warning_ms": 2000
    },
    {
      "name": "HTTP to HTTPS redirect",
      "url": "http://www.example.invalid/",
      "expected_status": 301,
      "expected_location": "https://www.example.invalid/"
    },
    {
      "name": "Non-indexable sitemap",
      "url": "https://staging.example.invalid/sitemap.xml",
      "expected_status": 404
    }
  ]
}
```

Typischer manueller oder durch einen externen Scheduler gestarteter Aufruf:

```bash
python3 tests/site/monitor.py --config /path/to/monitor.json --format text
python3 tests/site/monitor.py --config /path/to/monitor.json --format json
```

Ein optionaler privater CA-Bestand darf für interne PKI oder isolierte Tests mit `--ca-file /path/to/trusted-ca.pem` angegeben werden. Die Konfiguration sollte auch ohne Zugangsdaten restriktiv lesbar sein und darf keine Tokens oder Passwörter enthalten. Benutzerinformationen in URLs sind verboten; Werte möglicher sensibler Queryparameter werden in Berichten ersetzt. Es werden keine Proxyvariablen aus der Prozessumgebung übernommen, damit der Test die direkte externe Erreichbarkeit misst.

`expected_status` akzeptiert einen Status oder eine Liste ausdrücklich zulässiger Statuswerte. Standardmethode ist GET; HEAD kann je Ziel gewählt werden, andere Methoden werden bereits bei der Konfigurationsprüfung abgelehnt. Ein einzelner Redirect wird mit deaktiviertem `follow_redirects` und exaktem `expected_location` geprüft. Soll eine kontrollierte Kette bis zur kanonischen Seite geprüft werden, sind `follow_redirects: true` und `expected_final_url` gemeinsam zu setzen; nur die Ursprungs- und ausdrücklich erwarteten Origins sind dann zulässig.

| Zustand | Exit-Code | Bedeutung |
|---|---:|---|
| `OK` | 0 | Alle Ziele liefern den ausdrücklich erwarteten Zustand. Dazu kann ein konfigurierter 301, 308 oder 404 gehören. |
| `WARNING` | 1 | Das Ziel ist funktionsfähig, aber ein Zertifikat erreicht eine Warnschwelle oder die konfigurierte Antwortzeit wird überschritten. |
| `CRITICAL` | 2 | DNS, TCP, TLS oder HTTP ist ausgefallen, HTTP 5xx beziehungsweise ein anderer Status weicht ab oder ein Redirect ist unsicher beziehungsweise fehlerhaft. |
| `UNKNOWN` | 3 | Die lokale Konfiguration oder Initialisierung ist ungültig; es wird kein Ziel ungeprüft angenommen. |

Die JSON-Ausgabe ist für Cron, systemd oder ein unabhängiges Monitoring-System bestimmt, installiert aber selbst keinen Scheduler und versendet keine Benachrichtigung. Empfohlene betriebliche Startwerte sind eine Minute für kanonische Startseite und HTTP-zu-HTTPS-Redirect, fünf Minuten für repräsentative CMS-, Kategorie-, Produkt-, Such-, Robots- und Sitemap-Endpunkte, täglich für den vollständigen Crawler sowie mindestens täglich für Zertifikate. Ein externer Alarmdienst sollte gewöhnlich zwei oder drei aufeinanderfolgende Verfügbarkeitsfehler bestätigen, akute TLS-Validierungsfehler und nahen Zertifikatsablauf jedoch unmittelbar eskalieren. Zustandsübergänge statt jeder Wiederholung melden, Alarme pro Ziel deduplizieren, nach zwei erfolgreichen Prüfungen eine Wiederherstellung melden und eine verantwortliche Primär- sowie Vertretungsrolle mit Eskalationsweg festlegen. Der Monitor muss auf einem unabhängigen System laufen, weil ein Job auf dem ausgefallenen DEWAWI-Server dessen Totalausfall nicht melden kann.

Der externe Check ersetzt keine lesenden Betreiberprüfungen innerhalb der Infrastruktur. Apache-Zugriffs- und Fehlerprotokolle sowie PHP-Fehlerprotokolle sollten zentral mit restriktivem Zugriff gesammelt und auf 5xx-Rate, wiederholte Exceptions und Prozessabbrüche ausgewertet werden, ohne personenbezogene Requestdaten in Alarmtexte zu kopieren. Freier Speicher und Inodes benötigen beispielsweise Warn-/Kritisch-Schwellen bei 80/90 Prozent, die lokale Datenbankverbindung einen geschützten technischen Ping ohne öffentliche Diagnose-URL. Backupjobs müssen nach jedem Lauf Fertigstellungsmarker, Alter, Prüfsummen und eine regelmäßig isoliert bestätigte Wiederherstellung melden. Fehlgeschlagene Mailzustellungen dürfen nur über privilegierte, mandantengetrennte Aggregationen von Versandstatus ausgewertet werden; Empfänger, Betreff und Inhalt gehören nicht in Monitoringmeldungen. Für Datenbank-, Log-, Backup-, Speicher- und Mailprüfungen bleiben konkrete Zugangsmethode, Aufbewahrung, Intervall und Alarmverantwortung Betreiberkonfiguration.

`tests/site/monitor-http.py` prüft den Monitor ausschließlich lokal mit temporären HTTP-/HTTPS-Servern, eigener Test-CA sowie gültigen, bald ablaufenden, abgelaufenen und hostnamefalschen Zertifikaten. Abgedeckt sind 200, 301, 308, erwarteter und unerwarteter 404, 500, DNS-/Verbindungs-/HTTP-Timeout, unerreichbares Ziel, Redirectschleife, externer Redirect, Root-/Unterverzeichnispfad, indexierbare und nicht indexierbare Sitemap, Text/JSON, alle Exit-Codes, Query-Redaktion und der ausschließliche Einsatz von GET/HEAD. Dies belegt die lokale Funktion, nicht den Betrieb eines externen Produktionsmonitorings.

### 5.23 Infrastruktur-Abschlussprüfung und Release Readiness

Phase 5.5 führt die Ergebnisse aus HTTPS und kanonischen Hosts, Backup und Wiederherstellung, HTTP-Caching und Kompression sowie Monitoring zusammen. Die vollständigen isolierten Infrastruktur-, Shop-, SEO-, Sicherheits-, Mandanten-, Browser- und Accessibility-Regressionen wurden erneut ausgeführt. Der zuvor datumsabhängige Lagerplanungstest verwendet jetzt einen relativen Folgetag und bleibt dadurch unabhängig vom Ausführungsdatum fachlich reproduzierbar. Der Installations-/Migrationstest vergleicht zusätzlich Typ, Nullbarkeit und die genaue Reihenfolge samt Präfixlänge des Checkout-Token-Indexes zwischen Neuinstallation und Upgrade und bestätigt den Erhalt vorhandener Bestellungen.

Die technische Repository-Basis ist damit geprüft. Eine Produktionsfreigabe folgt daraus ausdrücklich nicht: DNS, Zertifikate, konkrete VHosts und Proxyregeln, reale Shopkonfigurationen und Inhalte, eine Wiederherstellungsprobe mit freigegebenem vollständigem Snapshot sowie unabhängige Monitoring- und Alarmwege wurden mangels freigegebener Zielinstallation nicht geprüft. Diese Nachweise sind in der folgenden Matrix blockierend gekennzeichnet.

## 6. Datenbank- und Deployment-Hinweise

`structure.sql` und die weiterhin aktuelle Migration `update-1.1.7-1.1.8.sql` enthalten die benötigten Definitionen und Nacharbeiten für `slugredirect`, `shop.indexable`, `contactrole`, `contactperson`, `shopinquirydata`, `shoporder.token`, `stockplanning`, UOM und abgeleitete Bestandswerte. Für `shoporder.token` stimmen `char(64)`, Nullbarkeit und der eindeutige Index `clientid_shopid_token (clientid, shopid(64), token)` zwischen Neuinstallation und Migration überein. Die isolierte Migration erhält alle Bestellungen und ergänzt ausschließlich fehlende Legacy-Token deterministisch. Es wurde keine weitere SQL-Datei oder Versionsnummer angelegt und keine reale Bestandsdatenbank gelesen oder verändert.

### 6.1 Lesende Prüfung teilweise migrierter Installationen

Installationen, auf denen eine frühere Fassung der laufenden 1.1.8-Anweisungen bereits manuell ausgeführt wurde, müssen unter Schreibsperre zuerst lesend geprüft werden. Die folgenden Abfragen enthalten keine installationsspezifischen Werte und verändern keine Daten:

```sql
SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, ORDINAL_POSITION
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'shoporder'
  AND COLUMN_NAME IN ('orderid', 'token')
ORDER BY ORDINAL_POSITION;

SELECT NON_UNIQUE, SEQ_IN_INDEX, COLUMN_NAME, SUB_PART
FROM information_schema.STATISTICS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'shoporder'
  AND INDEX_NAME = 'clientid_shopid_token'
ORDER BY SEQ_IN_INDEX;

SELECT COUNT(*) AS token_null_count
FROM shoporder
WHERE token IS NULL;

SELECT clientid, shopid, token, COUNT(*) AS duplicate_count
FROM shoporder
WHERE token IS NOT NULL
GROUP BY clientid, shopid, token
HAVING COUNT(*) > 1;

SELECT COLUMN_TYPE, IS_NULLABLE, COLUMN_DEFAULT, ORDINAL_POSITION
FROM information_schema.COLUMNS
WHERE TABLE_SCHEMA = DATABASE()
  AND TABLE_NAME = 'slugredirect'
  AND COLUMN_NAME = 'status';
```

Der Sollzustand ist genau eine direkt auf `orderid` folgende nullable Spalte `token` vom Typ `char(64)` mit Standard `NULL` sowie ein eindeutiger Index mit `NON_UNIQUE = 0` und den Positionen `clientid`, `shopid` mit `SUB_PART = 64`, `token`. Die Duplikatabfrage muss leer sein und vor der Funktionsfreigabe darf kein `token IS NULL` verbleiben. `slugredirect.status` muss genau einmal als `varchar(16) NOT NULL DEFAULT 'redirect'` vorhanden sein. Eine fehlende `slugredirect`-Tabelle, eine abweichende vorhandene Spalte oder ein abweichender gleichnamiger Index ist ein NO-GO und benötigt nach Backup eine gesondert freigegebene Korrektur; bestehende Objekte dürfen nicht blind gelöscht oder umgebaut werden.

### 6.2 Zustandsabhängige Nacharbeit

Nur wenn der jeweils geprüfte Teil fehlt, sind nach vollständigem Backup genau die offiziellen Anweisungen aus `update-1.1.7-1.1.8.sql` anzuwenden:

| Gelesener Zustand | Zulässige Nacharbeit innerhalb der laufenden Migration |
|---|---|
| 1. `shoporder.token` fehlt | Zuerst ausschließlich die offizielle `ADD token`-Anweisung ausführen, danach die NULL-Nachbelegung und Duplikatprüfung; den Unique-Index erst als letzten Schritt ergänzen. |
| 2. `shoporder.token` ist korrekt, `clientid_shopid_token` fehlt | NULL- und Duplikatprüfung ausführen, gegebenenfalls NULL-Werte offiziell nachbelegen und nur bei leerem Prüfergebnis den offiziellen Unique-Index anlegen. |
| 3. Korrekte Spalte vorhanden, aber `token IS NULL` kommt vor | Ausschließlich die deterministische offizielle `UPDATE ... WHERE token IS NULL`-Anweisung ausführen, danach NULL- und Duplikatprüfung wiederholen; vorhandene Nicht-NULL-Token nicht verändern. |
| 4. `slugredirect` ist vorhanden, aber `status` fehlt | Ausschließlich den idempotenten Block `@dewawi_slugredirect_status_exists` bis `DEALLOCATE PREPARE` aus der offiziellen Migration ausführen. Danach Typ, Nullbarkeit, Standard `redirect` und vorhandene Zeilen prüfen. |
| 5. Spalten, Tokenwerte und Indizes entsprechen vollständig dem Soll | Keine dieser Anweisungen erneut ausführen; nur Ergebnis protokollieren und die Staging-Regression fortsetzen. |

```sql
ALTER TABLE `shoporder` ADD `token` char(64) DEFAULT NULL AFTER `orderid`;
UPDATE `shoporder` SET `token` = SHA2(CONCAT('legacy:', `clientid`, ':', `shopid`, ':', `id`), 256) WHERE `token` IS NULL;
ALTER TABLE `shoporder`
  ADD UNIQUE INDEX `clientid_shopid_token` (`clientid`, `shopid`(64), `token`);
```

Reihenfolge: fehlende Spalte anlegen, ausschließlich `NULL`-Token nachbelegen, Null- und Duplikatprüfung wiederholen und erst danach den fehlenden Index anlegen. Bestehende Nicht-NULL-Token, Bestellnummern, Positionen und sonstige Bestelldaten bleiben unverändert. Ist die Spalte bereits korrekt vorhanden, entfällt das erste `ALTER`; sind keine NULL-Werte vorhanden, entfällt das `UPDATE`; ist der korrekte Index vorhanden, entfällt das zweite `ALTER`. Die `slugredirect.status`-Nachrüstung ist innerhalb der laufenden Migration idempotent, die übrigen `ALTER TABLE`-Anweisungen der 1.1.8-Migration sind es nicht generell. Deshalb darf die gesamte laufende Migration niemals ungeprüft erneut ausgeführt werden. Anschließend sind Checkout-Replay, Parallelität, 301/410-Auflösung und Mandanten-/Shopisolation auf einer freigegebenen Staging-Kopie zu prüfen.

### 6.3 Installationsneutrale Deployment-Reihenfolge

1. Releaseumfang, Verantwortliche, Wartungsfenster, Kommunikations- und Abbruchkriterien festlegen; Zielkonfiguration und aktuelle Version ausschließlich lesend inventarisieren.
2. Gemeinsam konsistente Sicherung von Datenbank, Code, Medien, geschützten Dateien, Konfiguration, Vorlagen sowie Git- und Migrationsstand erstellen; Prüfsummen und restriktive Berechtigungen bestätigen.
3. Die Sicherung isoliert wiederherstellen und Datenbankobjekte, Dateien, Mandantentrennung und Anwendungsstart prüfen. Ohne erfolgreiche Probe bleibt der Stand NO-GO.
4. Schreibzugriffe kontrolliert sperren und erst dann die 1.1.7-/1.1.8-Schemaprüfung aus Abschnitt 6.1 ausführen. Nur nachgewiesen fehlende Schritte aus Abschnitt 6.2 anwenden.
5. Den geprüften Code als zusammengehöriges Release bereitstellen; `slugredirect` und Checkout-Token müssen vor ihrer ersten Nutzung vorhanden sein. Keine gemischten alten und neuen Dateien ausliefern.
6. PHP-Opcode-/Prozesscache gemäß der konkret eingesetzten Laufzeit neu laden. Inhaltsversionierte Assets benötigen keinen pauschalen Browsercache-Purge; Edge-/Proxycaches nur gezielt invalidieren und niemals private Antworten zwischenspeichern.
7. VHost-/Proxy-Syntax, TLS-Kette, kanonischen Host, 301/308, ACME, Default-VHost, HTTP/2, Sicherheitsheader, Cache, Kompression, Validatoren und fehlende Doppelkompression auf der Zielkette prüfen.
8. Startseite, CMS, Navigation, Suche, Kategorien, Produkt, Galerie, Warenkorb, Checkout, Kontakt, technische Anfrage, Medien und Downloads zuerst auf freigegebenem Staging testen. E-Mail-Empfänger und Testdaten operativ kontrollieren.
9. Robots, Sitemap, Canonicals, Open Graph, strukturierte Daten, Alt-URL-Liste, Mixed Content, WYSIWYG-Ressourcen und interne Links mit dem Crawler prüfen; Indexierung erst nach fachlicher Freigabe aktivieren.
10. Unabhängigen Monitor mit freigegebenen Zielen aktivieren, Alarm- und Wiederherstellungsweg prüfen und Backup-, 5xx-, Speicher-, Datenbank- und Mailstatus ergänzen.
11. Releaseverantwortliche bestätigen alle Kriterien der Matrix. Erst eine ausdrückliche Betreiberentscheidung darf den Livegang freigeben.
12. Bei Abbruch vor Datenänderungen das vorherige Code-/Konfigurationsrelease atomar reaktivieren. Nach Schema- oder Datenänderungen keinen ungeprüften Down-Migrationsversuch durchführen: abhängig vom dokumentierten Zustand vorwärts korrigieren oder das gemeinsam konsistente, zuvor getestete Backup vollständig wiederherstellen.

Wichtig: `noindex` verhindert Suchmaschinenindexierung, aber weder Zugriff noch Datenabfluss. Nicht öffentliche Umgebungen sollten zusätzlich durch Authentifizierung, Netzwerkregeln oder einen vorgeschalteten Zugriffsschutz abgesichert werden.

### 6.4 Kanonische URL- und SEO-Konsistenz

- Die Startseite endet kanonisch mit `/`; aktuelle öffentliche CMS-, Kategorie-, Produkt-, Tag- und Anfragepfade enden ohne Slash. Host, optionaler Port und Basispfad stammen weiterhin ausschließlich aus der validierten `shop.url`. Bestehende Slug-Werte und Zuordnungen werden nicht verändert.
- Der bestehende Router erkennt nur die exakte zusätzliche Slash-Variante eines tatsächlich im aktiven Mandanten und Shop aufgelösten aktuellen Slugs. GET und HEAD erhalten direkt HTTP 301 auf den kanonischen relativen Pfad; POST und andere schreibende Methoden werden nicht allgemein umgeleitet. Bei einer Unterverzeichnisinstallation wird ausschließlich der fehlende Slash der Startseite ergänzt. Doppelte Slashes, abweichende Großschreibung, kodierte Alternativpfade, Slash-Kodierungen und Punktsegmente werden nicht auf andere Inhalte normalisiert.
- Historische Pfade werden nur in ihrer ausdrücklich gespeicherten Schreibweise ausgewertet. Aktuelle Slugs haben Vorrang, historische Ziele werden unmittelbar aus der aktuellen öffentlichen Entität gebildet, `gone` bleibt HTTP 410 und unbekannte, deaktivierte oder nicht exakt konfigurierte Varianten bleiben HTTP 404. Externe und mandantenfremde Ziele sowie Redirect-Ketten entstehen dadurch nicht.
- Slash-Weiterleitungen verwerfen Queryparameter grundsätzlich. Nur für Kategorien werden die bereits fachlich unterstützten, validierten Nichtstandardwerte für Sortierung sowie eine gültige Seite größer eins übernommen; unbekannte, arrayförmige, voreingestellte oder potenziell sensible Parameter werden entfernt. Damit bleibt eine gültige Pagination erhalten, ohne beliebige Querystrings in `Location` zu spiegeln.
- Canonical und `og:url` verwenden unverändert dieselbe validierte Basis und den aktuellen Slug; paginierte Kategorien behalten ihre normalisierte Seitennummer. Fehlerseiten enthalten weder Canonical noch Produkt-Markup. Sitemap und Robots bleiben auf aktuelle indexierbare URLs des aktiven Shops begrenzt und enthalten keine historischen Quellen, Fehlerpfade, Querystrings oder Slash-Dubletten.
- Die vorhandenen Link-Helper erzeugen aktuelle Slug-Pfade direkt ohne abschließenden Slash; Homepage-, Navigation-, Breadcrumb-, Produkt-, Such-, Footer- und Fehlerlinks wurden zusammen mit dem lokalen Crawler erneut geprüft. Nicht eindeutig zuordenbare Legacy-Inhalte werden nicht automatisch umgeschrieben.
- Automatisiert geprüft wurden Root- und Unterverzeichnisbetrieb, Startseite, aktuelle Seite, verschachtelte Kategorie, Produkt, Tag, Anfrage, Pagination, erlaubte und verworfene Queryparameter, GET/HEAD/POST, historische 301, explizite 410, unbekannte Pfade, Kodierungsvarianten, Mandanten-/Shopgrenzen, Canonical, Open Graph, Breadcrumbs, Sitemap, Robots, Noindex, Consent, Warenkorb, Checkout, Dateien und Medien. Es erfolgte keine Datenbank- oder SQL-Änderung.
- Offen bleibt der freizugebende vollständige Crawl der realen Staging-Websites mit echten Menüs, Inhalten, Medien, Formularen, vollständiger historischer URL-Liste sowie der Prüfung der vorgelagerten HTTPS-/Host-Weiterleitungen. Bis zu dieser fachlichen Abnahme ist dies keine SEO- oder Produktionsfreigabe.

## 7. Verbindliche GO-/NO-GO-Matrix

Die Bewertung gilt für einen konkreten Produktionsrelease. `GO` bedeutet nicht nur vorhandenen Code, sondern einen vollständigen Nachweis auf der Zielumgebung. `NICHT GEPRÜFT` ist wie `NO-GO` releaseblockierend. Diese Matrix erteilt keine Releasefreigabe.

| Prüfthema | Technischer Status | Nachweis/Test | Noch erforderliche Betreiberaktion | Verantwortliche Rolle | Freigabekriterium | Bewertung |
|---|---|---|---|---|---|---|
| Datenbank-Migration 1.1.7 → 1.1.8 | SQL und isolierte Migration vollständig geprüft | Installations-/Migrationstest einschließlich exakter Checkout-Spalte/-Indexdefinition und Datenerhalt bestanden | Zielschema lesend prüfen, Backup bestätigen, nur fehlende Schritte anwenden und Ergebnis protokollieren | Datenbank- und Releaseverantwortung | Sollschema vollständig, keine NULL-/Duplikat-Token, Staging-Checkout grün | NO-GO |
| Backup und Restore | Verfahren und 38 isolierte Prüfungen vorhanden | Synthetische Code-/Datei-/MariaDB-Wiederherstellung bestanden | Verschlüsselte getrennte Ablage, RPO/RTO/Rotation festlegen und vollständigen freigegebenen Staging-Snapshot wiederherstellen | Betrieb und Datenbankadministration | Aktuelle vollständige Sicherung mit Prüfsummen und erfolgreichem Restore-Protokoll | NO-GO |
| DNS und HTTPS | VHost-/Proxy-Strategie und 35 isolierte Fälle geprüft | Lokale HTTP-/HTTPS-, TLS-, ACME- und Redirect-Fixture bestanden | Reales DNS, Zertifikatskette, Renewal und externe Erreichbarkeit prüfen | DNS-/TLS-Betrieb | Alle freigegebenen Hosts mit gültiger Kette, Renewal und ohne Mixed Content erreichbar | NICHT GEPRÜFT |
| Kanonische Domains | Strikte Host-/Port-/Basispfadlogik implementiert | Canonical-, Sitemap-, Open-Graph- und Tenantregressionen bestanden | `shop.url`, Haupt-/Alternativhost und alle aktiven Shops fachlich prüfen | Anwendungsbetrieb und SEO-Verantwortung | Genau eine kanonische Authority je Website; Alternativen leiten direkt und tenanttreu weiter | NO-GO |
| Apache und Reverse Proxy | Installationsneutrale Regeln isoliert geprüft | Root-/Unterverzeichnis-, GET/HEAD-, 301/308- und Headerfälle bestanden | Reale Module, Overrides, Trustgrenze, Default-VHost und Proxyheader prüfen | Plattformbetrieb | Zielkette entspricht den Regeln, unbekannte Hosts scheitern geschlossen, keine Schleife | NICHT GEPRÜFT |
| Caching und Kompression | Inhaltsversionierung, No-Store, Validatoren, gzip/Brotli implementiert | 8.558 Apache-Fälle und Bytevergleich bestanden | Reale Edgekette auf 304, `Vary`, Content-Length, private Caches und Doppelkompression prüfen | Plattformbetrieb | Versionierte Assets invalidieren sicher; private/dynamische Antworten werden nirgends öffentlich gecacht | NO-GO |
| Monitoring und Alarmierung | Lesender Monitor mit 28 isolierten Prüfungen vorhanden | DNS/TCP/TLS/HTTP, Zeit, Redirects, Text/JSON und Exit-Codes bestanden | Unabhängigen Scheduler, Zielkonfiguration, Zustands-/Recoveryalarm, Eskalation und Vertretung einrichten | Monitoring-/Bereitschaftsverantwortung | Externer Probealarm und Recovery bestätigt; Zertifikat, 5xx, Backup und Ressourcen überwacht | NO-GO |
| Shop-Funktionen | Repository-Regressionssuite grün | CMS, Suche, Medien, Warenkorb, Checkout, Kontakt und Anfrage lokal bestanden | Mit realen Staging-Daten, Themes, Zahl-/Mailkonfigurationen kontrolliert Ende-zu-Ende prüfen | QA und Shop-Fachverantwortung | Abnahmeprotokoll aller kritischen Journeys ohne produktive Testübertragung | NO-GO |
| Consent und Analytics | Consent- und Conversionsteuerung implementiert | 41 Serverfälle sowie Chromium-/Formularregressionen bestanden | Reale Dienste, Snippets, Datenschutzerklärung, Ziele und Anbieterempfang fachlich prüfen | Datenschutz- und Marketingverantwortung | Kein Dienst vor Einwilligung; Ablehnung/Widerruf wirksam; freigegebene Events korrekt empfangen | NO-GO |
| Sicherheit und Mandantenisolierung | Umfangreiche negative Regressionen grün | Berechtigungs-, Tenant-, Datei-, Session-, Host-, CSRF-, Injection-, Cache- und Checkouttests bestanden | Zielkonfiguration, Secrets, Berechtigungsrollen, Logs und externe CDN-/Embeddingquellen abnehmen | Sicherheits- und Anwendungsverantwortung | Keine offene kritische Abweichung; dokumentierte Konfigurations- und Rollenprüfung | NO-GO |
| SEO und Redirects | Technische Ausgabe, Inhaltsprüfung, automatische Historie und sichere aktuelle Slash-Normalisierung implementiert | 39 Crawler-, 50 Metadaten-, 37 Robots/Sitemap-, 151 URL-/Such-, 71 Slug- und 35 Legacy-HTML-Fälle bestanden | Vollständige Alt-URL-Liste fachlich zuordnen; reale Website crawlen und Inhaltsbefunde schließen | SEO- und Contentverantwortung | Keine defekten internen Links, Ketten, falschen Canonicals oder ungeklärten wichtigen Alt-/WYSIWYG-Inhalte | NO-GO |
| Reale Staging-Inhalte | Kein freigegebenes Ziel vorhanden | Ausschließlich synthetische lokale Inhalte geprüft | Medien, WYSIWYG, Einbettungen, Menüs, Rechtstexte, Formulare und Mixed Content real prüfen | Content-, Datenschutz- und QA-Verantwortung | Vollständiger archivierter Crawl und fachliche Inhaltsabnahme ohne P0/P1-Befund | NICHT GEPRÜFT |
| Manuelle Accessibility-Prüfung | Automatisierte Basis grün | 98 Chromium-Fälle; kein vollständiger WCAG-Nachweis | Screenreader, Tastatur, Zoom, Forced Colors, Touch, reale Themes/Inhalte manuell prüfen | Accessibility- und QA-Verantwortung | Dokumentierte manuelle Abnahme der vereinbarten WCAG-2.2-AA-Stichprobe | NICHT GEPRÜFT |
| Deployment und Rollback | Reihenfolge und zustandsabhängiger Rollback dokumentiert | Synthetische Restore- und technische Regressionen bestanden | Wartungsfenster, Rollen, Stop-/Rollbackkriterien und vollständige Generalprobe bestätigen | Releaseleitung und Betrieb | Abgezeichnetes Runbook, getesteter Snapshot, erreichbare Verantwortliche und erfolgreiche Generalprobe | NO-GO |

Gesamtbewertung: **NO-GO für einen Produktionsrelease**, bis alle NO-GO- und NICHT-GEPRÜFT-Punkte mit installationsbezogenen Nachweisen geschlossen und durch den Betreiber ausdrücklich freigegeben wurden. Der Repository-Stand selbst ist kein Ersatz für diese Entscheidung.

Konkret releaseblockierend bleiben der gelesene Datenbankzustand bestehender beziehungsweise teilweise aktualisierter Installationen, die zustandsabhängige Nachmigration, ein vollständiger Restore eines freigegebenen Staging-Snapshots, reale DNS-/TLS-/VHost-/Proxy- und Cache-/Kompressionsnachweise, ein unabhängiger Monitoring-Scheduler samt Probealarm, die vollständige historische URL-Liste, der reale Staging-Crawl, Legacy-Inhalte und Drittanbieter-Einbettungen, die fachliche Analytics-/Consent-Abnahme, ein manueller Accessibility-/Screenreader-Test sowie die Deployment-/Rollback-Generalprobe. HSTS und eine öffentliche CSP bleiben bis zu den dafür dokumentierten Betreiber- und Quellenprüfungen deaktiviert.

## 8. Durchgeführte Prüfungen

| Prüfung | Ergebnis |
|---|---|
| PHP-/PHTML-Syntax | 4.014 Dateien bestanden |
| Python-Syntax | 22 Dateien bestanden |
| JavaScript-Ausführung | Chromium-Frontend-, Conversion-, Navigation-, Formular- und Accessibility-Prüfungen bestanden; ein eigenständiges Node.js-Binary ist in der Testumgebung nicht installiert |
| Consent-gesteuerte Conversionmarker, sofortiger Widerruf, Datenminimierung, Einmaligkeit, Schnittstellen- und Shopisolation | 41 Prüfungen bestanden |
| Reale lokale HTTP-Crawler-, SEO-, Redirect-, Sitemap-, Ressourcen-, Legacy-HTML-, Bildperformance- und Begrenzungsfälle | 39 Prüfungen bestanden |
| SEO-Metadaten, Open Graph, Breadcrumbs, strukturierte Daten und Überschriften | 50 Prüfungen bestanden |
| Legacy-HTML-Filter, normale/AJAX-Speicherwege, H1, Links, Bilder, Styles und Einbettungen | 35 Prüfungen bestanden |
| Technische HTML5-/Indexierungs-/Header-/Consent-Baseline einschließlich dynamischer No-Store-Policy sowie strikter Host-, Port-, Basispfad- und Origin-Prüfung | 132 Prüfungen bestanden |
| Robots, Sitemap, normalisierte kanonische Basis-URL, Routing und Isolation | 37 Prüfungen bestanden |
| Isolierte Apache-HTTP-/HTTPS-, Canonical-Host-, Methoden-, ACME-, Proxy-Header- und TLS-Header-Prüfung | 35 Prüfungen bestanden; temporäres selbstsigniertes Zertifikat, keine externe Verbindung |
| Slug-Normalisierung, Tag-HTML-Speicherwege, Hierarchie, Kollisionen, Redirect-Erzeugung und Kompatibilität | 71 Prüfungen bestanden |
| Site-CMS-Struktur, öffentliche Fehlerdarstellung, inhaltsversionierte Assets, Accessibility, SRI, Bildpriorisierung und responsive Medienflächen | 197 Prüfungen bestanden |
| Dateizugriff, öffentliche Medienvalidatoren/304, private No-Store-Policy, Medienvarianten, LCP-Attribute und Mandantenisolation | 395 Prüfungen bestanden |
| Isolierte Chromium-Bildprioritäts-, Doppeldownload-, CLS- und Übertragungsmessung | 4 Prüfungen bestanden; LCP-/INP-Grenzen ausdrücklich dokumentiert |
| Reale jQuery-/Bootstrap-Dateien in Chromium: öffentliche Komponenten, Navigation, Shop-Abläufe, AJAX, Conversion-Dispatcher, Suche und Checkout | 79 Prüfungen bei 500 und 1365 Pixeln bestanden; keine Browser-/Ressourcenfehler |
| ChromeDriver-Tastatur, Fokus, ARIA, Consent, Tracking-Requests, Formulare, Warenkorb, Header-Komponenten, Kontrast und Reflow | 98 Prüfungen bei 320, 375, 500, 768 und 1365 Pixeln bestanden |
| Öffentliche Suche, kanonische URL-Varianten, Querybehandlung, interne Ergebnislinks, 301-/410-Auflösung und Statusverhalten | 151 Prüfungen bestanden |
| Öffentliche HTML-/JSON-/HEAD-Fehlerantworten, Canonical- und Noindex-Verhalten | 10 Prüfungen bestanden |
| Manuelle historische Redirects und 410-Pfade, CSV-Vorschau/-Import, Konflikte, CSRF, Isolation, Root-/Unterpfade und Transaktionsrollback | 61 Prüfungen bestanden |
| Manuelle Shopzuordnung und Varianten | 26 Prüfungen bestanden |
| Browsermeldungen, Übersetzungen und Benachrichtigungen | Je 1.979 Browserprüfungen bei 390 und 1.280 Pixeln bestanden |
| Sicherheitskonfiguration und Umgebungswahl | 22 Prüfungen bestanden |
| SMTP-Routing ohne nichtproduktive Versandsperre | 15 Prüfungen bestanden |
| Shop-Anfragen | 58 Prüfungen bestanden |
| Kontaktanfragen | 45 Prüfungen bestanden |
| Öffentliche Shop-Mailinhalte, Persistenzreihenfolge und Versandstatus | 66 Prüfungen bestanden |
| Isolierte Checkout-Transaktion, Rollback, Replay, Parallelität und Isolation | 17 Prüfungen bestanden |
| Kontaktpersonen | 66 Prüfungen bestanden |
| Kontaktrollen | 32 Prüfungen bestanden |
| Berechtigungen | 414 Prüfungen bestanden |
| Adminzugriff einschließlich historischer Redirect-Aktionen | 68 Prüfungen bestanden |
| Mandantenzugriff | 268 Prüfungen bestanden |
| Mandantenwechsel | 53 Prüfungen bestanden |
| HTTP-Sessions | 25 Prüfungen bestanden |
| HTTP-Konfiguration einschließlich Cache-Control, Expires, ETag/Last-Modified, 304, GET/HEAD, gzip, Brotli, Vary, Content-Length, Root-/Unterverzeichnis und fehlenden optionalen Modulen | 8.558 Prüfungen bestanden; gemessene Laborwerte in Abschnitt 5.21 |
| Isoliertes Verfügbarkeitsmonitoring für DNS, TCP, TLS, HTTP, Redirects, Antwortdauer, Zertifikatsfristen, Text/JSON, Exit-Codes und ausschließlich lesende Methoden | 28 Prüfungen bestanden; temporäre lokale Test-CA und keine externen Ziele |
| HTTP-Fehlerbehandlung | 140 Prüfungen bestanden |
| Isolierter MariaDB-Installations-/Migrationstest | Bestanden; einschließlich 66 UOM-Prüfungen |
| Isolierte Code-/Datei-/MariaDB-Sicherung und Wiederherstellung | 38 Prüfungen bestanden; einschließlich Releasearchiv, Schemaabweichung, Trigger, Routine, Event, Integrität, Berechtigungen, Überschreibschutz und Mandantentrennung |
| Lagerplanungs-Regressionsprüfung | Bestanden; die Fixture verwendet einen relativen Folgetag und ist nicht mehr vom Ausführungsdatum abhängig |
| `git diff --check` | Bestanden |

Der Phase-6.5-Gesamtlauf führte alle 10 eigenständigen Site-PHP-Runner, 33 eigenständigen Security-PHP-Runner, 14 weiteren Modul-PHP-Runner sowie 20 vorgesehene lokale Python-Wrapper für HTTP, Chromium, MariaDB, Installation, Backup und Restore erfolgreich aus. Die beiden CLI-Anwendungen `crawl.py` und `monitor.py` wurden nicht gegen reale Ziele gestartet, sondern vollständig über ihre lokalen HTTP-/TLS-Fixtures geprüft. Im List-Footer-Wrapper blieb ausschließlich der ausdrücklich optionale Pfad `/items/inventory` ausgelassen, weil dessen temporäres Fixture keine `inventory`-Tabelle enthält; die vorhandenen Lager-, Bewegungs-, Planungs-, Schema- und Listenprüfungen bestanden. Ein eigenständiges Node.js-Binary ist weiterhin nicht installiert; das tatsächlich ausgelieferte JavaScript wurde durch die vorhandenen Chromium-Runner ausgeführt.

Alle aufgeführten HTTP-, TLS-, Browser- und Datenbankprüfungen liefen ausschließlich gegen temporäre lokale Fixtures. Sie enthalten keine produktiven Zieladressen, Käufe, Formularübertragungen oder Datenbankzugriffe.

## 9. Kompatibilitätsrisiken und offene Punkte

- Bestehende Shops werden bei der Schema-Migration absichtlich nicht automatisch auf Noindex gestellt. Die gewünschte Einstellung muss je Installation geprüft werden.
- Wird der Redirect-Code vor der ergänzten Datenbankmigration bereitgestellt, schlagen Redirect- und 410-Prüfungen wegen der fehlenden Tabelle beziehungsweise Statusspalte fehl. Migration und Deployment müssen deshalb koordiniert werden. Bei einer teilweise ausgeführten Migration ist vor dem Codewechsel lesend zu prüfen, ob `slugredirect.status` vorhanden ist; fehlt es, muss die idempotente Nacharbeit aus `update-1.1.7-1.1.8.sql` ausgeführt und anschließend der Standardwert `redirect` verifiziert werden.
- Das Hinzufügen von Headern kann kundenspezifische Einbettungen beeinflussen; die Frame-Beschränkung gilt derzeit nur für interne Seiten.
- Das freie Feld `shop.analytics` kann beliebiges Betreiber-Markup enthalten. Die technische Freigabe verhindert seine Ausgabe vor Einwilligung, ersetzt aber weder die Anbieterinventur noch eine fachliche Prüfung des gespeicherten Codes und der Datenschutzerklärung.
- Bestehende produktive Legacy-WYSIWYG-Datensätze wurden nicht gelesen. Bereits gespeicherte externe Scripts oder Iframes könnten außerhalb von `shop.analytics` liegen; der reale Bestand muss vor Livegang kontrolliert werden. Die identifizierten YouTube-Einbettungen benötigen eine getrennte Datenschutzentscheidung.
- Die Consent-Entscheidung ist eine Benutzerpräferenz und keine Sicherheitsberechtigung. Exakt passende Cookiewerte sind bewusst nicht kryptografisch signiert; veraltete, fehlerhafte sowie mandanten- oder websitefremde Werte werden abgelehnt.
- Conversion-Ereignisse werden nur für erkannte direkte `gtag.js`- oder Google-Tag-Manager-`dataLayer`-Konfigurationen erzeugt. Andere freie Analytics-Snippets benötigen eine getrennte, konkret getestete Schnittstelle. Lokale Dispatch-Tests sind kein Nachweis für den Empfang beim Anbieter.
- Neue oder bearbeitete freie HTML-Felder lassen keine externen Bildquellen oder aktiven CSS-URLs mehr zu. Ungeprüfte gespeicherte Legacy-Datensätze können solche Drittanbieterressourcen außerhalb von `shop.analytics` weiterhin enthalten. Eine automatische Bestandsumschreibung wäre fachlich unsicher; der reale Inhalt muss vor Livegang auf Staging inventarisiert werden.
- TLS, Host-Redirects, HSTS und Protokollversionen sind nicht allein durch den PHP-Code abgeschlossen. Cache- und Kompressionsregeln sind im Repository implementiert, benötigen aber weiterhin die dokumentierten Apache-Module beziehungsweise eine gleichwertige kontrollierte Edge-Konfiguration und eine Prüfung auf der Zielinfrastruktur.
- Der Monitoring-CLI-Check ist nur ein Werkzeug. Ohne getrennten Ausführungsort, Scheduler, persistente externe Zustandsauswertung und festgelegte Alarmverantwortung erkennt beziehungsweise meldet er keinen realen Produktionsausfall. DNS- und Netzsicht müssen zur gewünschten Nutzerperspektive passen; interne Ausführung allein belegt keine externe Erreichbarkeit.
- Die strengere Hostauflösung behandelt `www` und Non-`www` nicht mehr als automatische Aliasse. Jede bisher nur implizit erreichbare Variante benötigt vor dem Deployment einen ausdrücklich geprüften Redirect-VHost beziehungsweise eine Edge-Regel. Doppelt konfigurierte aktive Host-/Basispfad-Kombinationen werden absichtlich nicht aufgelöst, bis die Daten bereinigt sind; unterschiedliche segmentgenaue Basispfade bleiben möglich.
- Ein expliziter nichtstandardisierter Port in `shop.url` muss auch im Request-Host vorhanden sein. Standardports 80/443 bleiben ohne explizite Angabe zulässig, damit die vorgeschaltete HTTPS-Normalisierung greifen kann. Reverse-Proxies müssen den externen kanonischen Host erhalten; die Anwendung vertraut keinem Forwarded-Header.
- Bestehende Slugs und URLs wurden bewusst nicht migriert oder aus Titeln neu erzeugt. Redirects entstehen erst bei einer ausdrücklichen Slug- oder Elternänderung innerhalb derselben Website; ein Websitewechsel erzeugt keine domainübergreifende Weiterleitung.
- Vorhandene historische URLs werden nicht automatisch erraten oder aus Kundendaten importiert. Vor dem Relaunch muss eine fachlich geprüfte Liste über den neuen Shop-Tab manuell beziehungsweise per CSV zugeordnet und anschließend mit dem Crawler kontrolliert werden.
- Eine ungültige oder fehlende `shop.url` unterdrückt Canonical und Sitemap-Verweis; der Sitemap-Endpunkt liefert dann bewusst 404. Die Produktionsadresse muss vor Indexierungsfreigabe geprüft werden.
- Open-Graph-URL, Breadcrumb-JSON-LD und Organization-Markup werden bei fehlender oder ungültiger `shop.url` ebenfalls ausgelassen. Externe Bild-URLs und Medien außerhalb der ausdrücklich öffentlichen Bildverzeichnisse werden nicht übernommen.
- Legacy-WYSIWYG-Inhalte können bereits mehrere eigene H1 enthalten. Die Templates fügen in diesem Fall keine weitere H1 hinzu und entfernen nur bedeutungslose leere H1 bei der Ausgabe; gefüllte Überschriften und gespeicherte Kundendaten bleiben unverändert. Mehrfachbefunde bleiben im Relaunch-Crawl redaktionell zu bereinigen.
- Bereits vorhandene Medien ohne die vom MediaManager erzeugten Varianten bleiben als Original erreichbar und erhalten weiterhin reale Maße und Ladeattribute, aber kein künstliches `srcset`. Ein kontrollierter Bestands-Backfill wurde nicht durchgeführt.
- SVG-Dateien und Formate ohne zuverlässig lesbare Rastermaße werden sicher ausgegeben, jedoch ohne erfundene `width`-/`height`-Werte. Moderne WebP-/AVIF-Konvertierung und reale LCP-/CLS-Messungen bleiben offen.
- Die lokale Chromium-Fixture bewertet Ressourcenauswahl und synthetisches CLS, ersetzt aber weder Lighthouse auf der finalen Website noch reale Chrome-UX-Felddaten. Ihr Headless-Dump liefert LCP nicht zuverlässig in allen Läufen und lädt Lazy-Bilder innerhalb des Messfensters; diese Grenzen sind Teil des Reports.
- Bootstrap 4.6.2 ist trotz des Updates EOL und erhält keine regulären Sicherheitskorrekturen. Die getestete 4.x-Aktualisierung reduziert das aktuelle Kompatibilitätsrisiko, ersetzt aber nicht die separat geplante Bootstrap-5-Migration.
- Die drei öffentlichen Bibliotheksdateien bleiben von zwei externen CDN-Ursprüngen abhängig. SRI verhindert die Ausführung abweichender Bytes, bietet jedoch keinen Verfügbarkeits-Fallback. Ein ungeprüfter lokaler Fallback wurde bewusst nicht ergänzt.
- Kundenspezifisches Analytics kann weiterhin Inline-Abhängigkeiten besitzen. Es wird nach Einwilligung serverseitig am Dokumentende ausgegeben; eine spätere Entkopplung muss alle tatsächlich konfigurierten Analytics-Ausgaben gemeinsam prüfen.
- Die automatisierten Accessibility-Fixtures verwenden repräsentatives, aber synthetisches Markup. Reale Mandantenmenüs, WYSIWYG-Inhalte, Theme-Dateien, Sprachen und Formularkonfigurationen können zusätzliche Probleme enthalten und müssen auf Staging manuell geprüft werden.
- Der technische Tastatur-, Fokus-, Reflow- und Kontrastnachweis ist kein vollständiges WCAG-2.2-AA-Audit. Insbesondere Screenreader, Forced Colors, Vergrößerungssoftware, kognitive Verständlichkeit und physische Touchgeräte benötigen eine fachliche manuelle Abnahme.
- Eine spätere WebP-/AVIF-Pipeline muss Erzeugung, Original-Fallback, Umbenennung, Kopieren, Löschen, Backups und kontrollierten Bestands-Backfill gemeinsam lösen. Einzelne Konvertierungsdateien ohne diesen Lebenszyklus dürfen nicht ergänzt werden.
- Die lokale Recovery-Fixture verwendet ausschließlich synthetische Daten und belegt die technischen Kernschritte, nicht Kapazität, Dauer oder Vollständigkeit einer konkreten Installation. Externe Serverkonfiguration, Verschlüsselungs- und Aufbewahrungssystem, Schlüsselzugriff sowie erreichbares RPO/RTO benötigen eine dokumentierte Betreiberprobe mit freigegebenem Staging-Snapshot.
- Der Standardablauf stellt das vollständige mandantenfähige System wieder her. Ein isolierter Einzelmandanten-Restore ist wegen gemeinsamer Beziehungen nicht durch ungeprüftes Filtern von SQL oder Dateipfaden zulässig.
- Der Crawler erzeugt keine Aussage über unbekannte historische URLs. Eine vollständige fachliche Alt-URL-Liste muss vor dem Relaunch über `--paths` zusätzlich geprüft werden. Heuristische Soft-404- und Alt-Text-Hinweise benötigen eine manuelle Bewertung.
- Es erfolgten kein Push, kein Deployment und keine produktive Datenbankänderung.

## 10. Empfohlene nächste Prioritäten

### P0 – Releaseblocker auf einer freigegebenen Zielinstallation

- Die GO-/NO-GO-Matrix in Abschnitt 7 installationsbezogen abarbeiten: Schema lesen, vollständiges Backup wiederherstellen, DNS/TLS/Proxy prüfen, unabhängiges Monitoring samt Alarmweg aktivieren und das Runbook vollständig proben.
- Den vorhandenen Crawler mit realen Staging-Inhalten und vollständiger fachlich zugeordneter Alt-URL-Liste ausführen; Canonicals, Redirects, Mixed Content, WYSIWYG-Drittquellen, Rechtstexte und wichtige Journeys abnehmen.
- Consent, Analytics und die drei Conversion-Ereignisse mit den tatsächlich freigegebenen Diensten, Konten und Datenschutzhinweisen validieren. Entwicklungs- und Staging-Mailtests mit kontrollierten Empfängern durchführen, ohne den Versand pauschal abzuschalten.

### P1 – Noch zu entwickelnde oder fachlich abzuschließende Funktionen

- Die fachlich zugeordnete Liste bekannter historischer URLs über die Verwaltung importieren, ausdrücklich dauerhaft entfernte Pfade gezielt als 410 kennzeichnen und beide Gruppen mit dem Crawler abnehmen.
- Legacy-Inhalte mit mehreren H1, Platzhalter-/Leerzielen, fehlenden Alt-Texten und externen Einbettungen redaktionell bereinigen.
- Vor Einführung eines Partnerzugangs Authentifizierung, Registrierung, Verifikation, Reset, Brute-Force-Schutz, serverseitig autorisierte Dokumente und getrennte Marketingeinwilligung entwerfen.
- Die manuelle WCAG-2.2-AA-Stichprobe mit Screenreader, Zoom, Forced Colors, physischen Touchgeräten, realen Themes, Menüs und Inhalten durchführen.

### P2 – Geplante Modernisierung und Optimierung

- Bootstrap 5 als getrennte öffentliche Migration planen; interne ERP-Abhängigkeiten nicht gleichzeitig umstellen.
- WebP-/AVIF-Lebenszyklus einschließlich Fallback, Kopieren, Löschen, Backup und kontrolliertem Bestands-Backfill entwickeln, wenn reale Messungen den Aufwand rechtfertigen.
- CSS-/JavaScript-Nutzung und Core Web Vitals mit finalen Inhalten messen; erst danach Altregeln, CDN-/Self-Hosting-Entscheidung, Minifizierung und weitere Performancearbeit priorisieren.
- Vollständiges öffentliches Locale-Routing und `hreflang` erst mit redaktionell gepflegten Sprachfassungen ergänzen.

### Später getrennt zu planende Modernisierungen

- Bootstrap 5 und die schrittweise Ablösung weiterer jQuery-Altlasten ohne gleichzeitige riskante Umstellung des internen ERP.
- Ein vollständiger WebP-/AVIF-Medienlebenszyklus mit Original-Fallback, Umbenennung, Kopieren, Löschen, Backup und kontrolliertem Bestands-Backfill.
- Mehrsprachige öffentliche URL-Eigentümerschaft mit redaktionellen Sprachfassungen, Locale-Routing und korrektem `hreflang`.
- Weitere typisierte CMS-Komponenten und eine schrittweise Verringerung freier Legacy-WYSIWYG-Inhalte.
- Vertiefte Accessibility-Verbesserungen nach manueller Prüfung realer Inhalte, Themes, Geräte und assistiver Technik.
- Mandantenfähige Favicons, App-Icons und ein konsistentes zugängliches SVG-Icon-System.
- Ein möglicher Partnerzugang erst nach eigenständigem Sicherheits-, Berechtigungs-, Dokument-, Account- und Marketing-Consent-Konzept.

Diese Punkte sind nicht Bestandteil des technischen Abschlusses von Phase 6.5 und werden nicht als umgesetzt gewertet.

## 11. Lokale Commits

Die Modernisierungsschritte werden in fachlich getrennten lokalen Commits geführt. Dateien mit mehreren Themen wurden bei den früheren Phasen hunkgenau zugeordnet; die folgenden Phasen bauen jeweils auf dem dokumentierten Vorgängerstand auf.

### Commit 1: `modernize html document structure`

Inhalt:

- HTML5-Doctype und Charset-Ausgabe.
- Entfernung alter Content-Type-Metaelemente.
- HTML5-Anpassungen für interne Layouts, Login, Fehlerseite und Installer.

Dateien:

- `application/Bootstrap.php` – Doctype-Hunk.
- `configs/application.ini` – Doctype-Hunk.
- `application/layouts/scripts/layout.phtml`
- `application/layouts/scripts/plain.phtml`
- `application/layouts/scripts/site.phtml` – Entfernung des alten Content-Type-Metaelements.
- `application/modules/users/views/scripts/user/login.phtml`
- `application/views/scripts/error/error.phtml`
- `install/templates/header.php`

### Commit 2: `improve application security baseline`

Inhalt:

- Explizites Staging-Profil.
- Pflicht für eine eigene Staging-Datenbanksektion.
- Schutz gegen identische Production-/Staging-Datenbankkonfiguration.
- Zentrale grundlegende Security-Header.
- Internes Robots-Noindex und Frame-Schutz.
- Analytics-Unterdrückung außerhalb Production.
- Erweiterte Konfigurationstests.

Dateien:

- `application/Bootstrap.php` – Registrierung des Security-Header-Plugins.
- `application/layouts/scripts/layout.phtml`
- `application/layouts/scripts/plain.phtml`
- `application/modules/users/views/scripts/user/login.phtml`
- `application/plugins/Analytics.php`
- `application/plugins/SecurityHeaders.php`
- `application/views/scripts/error/error.phtml`
- `configs/application.ini` – Staging-Hunk.
- `index.php`
- `install/templates/header.php`
- `tests/security/configuration.php`

### Commit 3: `manage site indexing per shop`

Inhalt:

- Datenbankfeld und Admin-Einstellung für `shop.indexable`.
- Umgebungsabhängige effektive Indexierbarkeit.
- Robots-Meta/Header, Canonical-, Sitemap- und Analytics-Steuerung.
- Installations-/Migrations- und Baseline-Tests.

Dateien:

- `application/Bootstrap.php` – Übergabe der Laufzeitumgebung an den Site-Resolver.
- `application/layouts/scripts/site.phtml`
- `application/modules/admin/forms/Shop.php`
- `application/modules/shops/controllers/Action.php`
- `application/modules/shops/controllers/SitemapController.php`
- `application/plugins/SecurityHeaders.php` – öffentliche Indexierungssteuerung.
- `install/config/structure.sql`
- `install/config/update-1.1.7-1.1.8.sql`
- `languages/de_DE/admin/admin.php`
- `languages/en_US/admin/admin.php`
- `library/DEEC/Site/Context.php`
- `library/DEEC/Site/Resolver.php`
- `tests/install/import-db.php`
- `tests/site/technical-baseline.php`

### Commit 4: `document technical modernization status`

Inhalt:

- Vollständige Bewertung aller 70 Anforderungen.
- Testergebnisse, Risiken, Deployment-Reihenfolge und Folgephasen.
- Keine installationsspezifischen Domains oder Zugangsdaten.

Datei:

- `TECHNICAL_MODERNIZATION.md`

### Commit 5: `standardize public site slugs`

Inhalt:

- Zentrale Slug-Normalisierung mit verbindlicher deutscher Transliteration.
- Mandanten- und websitebezogene Prüfung vollständiger Pfade, Kollisionen und reservierter Routen.
- Transaktionale Formular-, Tag- und Artikelimport-Speicherwege mit übersetzbaren Fehlermeldungen.
- Kompatibilitätsschutz für bestehende Slugs, Zuordnungen, Canonicals und Sitemap-Pfade.
- Automatisierte Slug- und Benachrichtigungsregressionen.

### Commit 6: `add automatic site redirects`

Inhalt:

- Mandanten- und websitebezogene Speicherung historischer öffentlicher Pfade.
- Automatische Redirect-Erzeugung für ausdrückliche Slug-, Eltern- und Kategoriepfadänderungen einschließlich abhängiger Seiten und Produkte.
- Direkte Auflösung auf die aktuelle öffentliche Entitäts-URL ohne Redirect-Ketten.
- HTTP 301 für GET/HEAD mit Vorrang aktueller URLs sowie Schutz vor Schleifen, Systemrouten, statischen Pfaden und nicht öffentlichen Zielen.
- Schemaergänzung in Neuinstallation und weiterhin aktueller Migration `update-1.1.7-1.1.8.sql` sowie automatisierte Routing-, ACL-, Kollisions- und MariaDB-Migrationstests.

### Commit 7: `improve site robots and sitemap`

Inhalt:

- Dynamische, indexierungsabhängige `robots.txt` pro öffentlicher Website.
- Kanonische Sitemap-Ausgabe ohne Host-Header-Fallback, historische Redirects oder nicht öffentliche Entitäten.
- Gemeinsame validierte Basis-URL für Canonicals, Robots-Sitemap-Verweis und XML-Sitemap.
- Lesebeschränkung auf GET/HEAD, reservierte SEO-Routen und mandanten-/websitebezogene ACL-Prüfung.
- Automatisierte Robots-, Sitemap-, Routing-, Feature-, Shop-, Mandanten- und SQL-Schema-Regressionen.

### Commit 8: `fix site robots noindex handling`

Inhalt:

- Nicht indexierbare Websites bleiben crawlbar, damit Robots-Meta und `X-Robots-Tag` ausgewertet werden können.
- Keine Sitemap-Werbung und weiterhin HTTP 404 am Sitemap-Endpunkt nicht indexierbarer Websites.
- Aktualisierte Robots-, Sitemap- und Baseline-Regressionen.

### Commit 9: `improve site seo metadata and structured data`

Inhalt:

- Zentrale, escaped SEO-Titel, Descriptions und Open-Graph-Ausgabe mit validierten Shop- und Medien-URLs.
- Gemeinsame visuelle und strukturierte Breadcrumb-Hierarchie einschließlich verschachtelter CMS-Seiten.
- Minimales Organization-Markup und fachlich begrenztes Product-Markup ohne erfundene Angaben.
- Eindeutige Template-H1 mit Hero-Abstufung und Kompatibilitätsbehandlung für vorhandene Legacy-H1.
- Automatisierte SEO-, Mandanten-, URL-, JSON-LD- und Überschriftenregressionen ohne Datenbankänderung.

### Commit 10: `add site seo crawl checks`

Inhalt:

- Explizit zu startender und auf eine freigegebene Website begrenzter HTTP-Crawler ohne externe Abhängigkeiten.
- Prüfungen für Statuscodes, Redirects, Soft-404, interne Links, Canonicals, SEO-Metadaten, Open Graph, JSON-LD, Breadcrumbs, Robots, Sitemap und interne Ressourcen.
- Begrenzungen für Requests, Seiten, Tiefe, Query-Varianten, Ressourcen, Redirects und Antwortgrößen sowie optionale historische Pfadlisten.
- Lesbarer Terminalbericht und strukturierter JSON-Bericht mit URL und konkreter Beschreibung je Befund.
- Isolierte reale HTTP-Fixtures für Erfolgs-, Fehler-, Noindex-, Mandanten-, Timeout- und Begrenzungsfälle.

### Commit 11: `optimize responsive site images`

Inhalt:

- Gemeinsame sichere Ausgabe verwalteter öffentlicher Bilder mit tatsächlichen Abmessungen und escaped Attributen.
- Wiederverwendung vorhandener 300-/500-/800-/1000-Pixel-Varianten für `srcset` und kontextbezogene `sizes` ohne Laufzeit-Generierung.
- Lazy Loading für nachgelagerte Bilder sowie Priorisierung von CMS-Hero, erster Startseiten-Slide und initialem Produktbild.
- Einbindung in CMS-Blöcke, Kategorien, Produkte, Galerien, Anfragekarten, Slides und Shop-Logo.
- Automatisierte Medien-, Varianten-, Template-, Pfad- und Mandantenregressionen ohne Datenbankänderung.

### Commit 12: `improve site loading performance`

Inhalt:

- Begrenzung hoher Bildpriorität auf den ersten sichtbaren CMS-Medienblock beziehungsweise das initiale Slider- oder Produktbild.
- Asynchrones Decoding nachgelagerter Bilder und adaptive, layoutstabile Produkt- und Modalbildflächen.
- Erweiterung des Website-Crawlers um Bilddimensionen, responsive Größen und widersprüchliche oder mehrfache LCP-Priorisierung.
- Reproduzierbare lokale Chromium-Fixture für Ressourcenauswahl, übertragene Bildbytes und CLS mit ausdrücklich dokumentierten LCP-/INP-Grenzen.
- Dokumentierte Entscheidung gegen eine unvollständige WebP-/AVIF-Pipeline ohne sicheren Medienlebenszyklus und reale Bestandsmessung.

### Commit 13: `update site frontend dependencies`

Inhalt:

- Aktualisierung ausschließlich des öffentlichen Frontends auf den vollständigen jQuery-Build 3.7.1 und Bootstrap 4.6.2 einschließlich Bundle.
- Versionsgenaue CDN-URLs mit lokal verifizierten SHA-384-SRI-Werten und anonymem CORS ohne Migrate, Slim-Build oder doppelte Bibliotheken.
- Beibehaltung der getesteten Abhängigkeitsreihenfolge am Dokumentende und dokumentierte Entscheidung gegen eine riskante pauschale `defer`-Umstellung.
- Entfernung zweier vollständig redundanter generischer Header-Regeln ohne Änderung der spezifischen Shop- oder Theme-Selektoren.
- Reproduzierbare Chromium-Regression für öffentliche Komponenten, AJAX, Navigation, Suche, Checkout, Breakpoints, Browserfehler und Assetmessung.

### Commit 14: `improve site navigation accessibility`

Inhalt:

- Semantische, per Tastatur und Touch steuerbare Mega- und Kategorie-Untermenüs mit eindeutigen ARIA-Beziehungen, verborgenem Fokusinhalt und Escape-Fokusrückgabe.
- Zentraler Hauptinhalt, Sprunglink, beschriftete Haupt-/Footer-Landmarks, sichtbare kontrastreiche Fokuszustände und gezielte Reflow-Anpassungen.
- Benannter Produktbilddialog mit nativem Auslöser sowie pausierbarer Slider und automatische Reduced-Motion-Behandlung.
- Verknüpfte und angekündigte Formularfehler, explizite Button-Typen und sichere textbasierte Warenkorb-DOM-Ausgabe.
- Reale ChromeDriver-Regressionsprüfung für Tastatureingaben, Fokus, ARIA, Modal, Formulare, Warenkorb, Kontrast und Viewports von 320 bis 1365 Pixeln.

### Commit 15: `complete site frontend regression review`

Inhalt:

- Gemeinsame Abschlussprüfung der responsiven Medien-, Performance-, Abhängigkeits-, Navigations- und Accessibility-Änderungen aus Phase 3.
- Erweiterte reale Chromium-Regression für Warenkorb-Hinzufügen, Mengenänderung, Entfernen, Leeren, Produktempfehlungen, Optionen, Theme-Fallback, Logo und Breadcrumbs.
- Erweiterte ChromeDriver-Reflow-Prüfung der geöffneten mobilen Navigation einschließlich Header-Suche und Warenkorb bei allen festgelegten Viewports.
- Korrektur der veralteten Shop-Mail-Testbedingung und Wiederherstellung einer fachlich belastbaren Meldung für die SMTP-Annahme.
- Dokumentierte unveränderte Asset-/Bildlaborwerte sowie klare Abgrenzung unbekannter Themes, manueller WCAG-Prüfungen und realer Core Web Vitals.

### Commit 16: `add site tracking consent controls`

Inhalt:

- Zugängliche deutsch-/englischsprachige Einwilligungsoberfläche mit gleichwertigem Zustimmen und Ablehnen, erneutem Öffnen, Fokusführung und kontrolliertem Reload.
- Versioniertes First-Party-Cookie mit Mandanten-/Websitebindung, Anwendungspfad, `HttpOnly`, `SameSite=Lax` und HTTPS-abhängigem `Secure`.
- Serverseitige Freigabe von `shop.analytics` ausschließlich nach gültiger Zustimmung in indexierbarer Production; harte Sperre für Erstbesuch, Ablehnung, Widerruf, Development und Staging.
- Reservierte Consent-Route, sichere lokale Rückkehr und unveränderte consentfreie Shop-, Such-, Anfrage-, Checkout- und Sessionfunktionen.
- Statische und reale Chromium-Regression für Cookiezustände, Isolation, Manipulation, Tracking-Requests, Accessibility und mobile Darstellung ohne Datenbankänderung.
- Dokumentierte Inventur von Analytics, Legacy-CMS-Inhalten, YouTube-Einbettungen und verbleibenden fachlichen Datenschutzprüfungen sowie korrigierte SMTP-Vorgabe für Development und Staging.

### Commit 17: `harden public shop submissions`

Inhalt:

- Serverseitig geprüfter, nicht fokussierbarer Kontakt-Honeypot mit CSRF-, Sitzungs-Token-, Längen- und einmaliger Speicherprüfung ohne technische Felder in gespeicherten oder versendeten Inhalten.
- Strikte Schrittfolge, sitzungsgebundene Kennung und abschließende Neuvalidierung aller Werte für technische Mehrschrittanfragen; wiederholte Endübertragungen erzeugen weder Datensatz noch Angebot oder E-Mail doppelt.
- Transaktionale Speicherung von Bestellung und Positionen mit gesperrter Nummernvergabe, shop-/mandantenbezogenem Idempotenz-Token, Warenkorb-/Preisprüfung und E-Mail-Versand ausschließlich nach erfolgreichem Commit.
- Moderate, website- und mandantenbezogene Begrenzung finaler Kontakt-, Anfrage- und Checkout-Übertragungen anhand der direkten Gegenstellenadresse mit HTTP 429 und `Retry-After`.
- Die Begrenzung verwendet atomare Dateisperren und begrenzte, gehashte Einträge im lokalen Cache. Sie koordiniert parallele PHP-Prozesse auf demselben Dateisystem, aber keine getrennten Webknoten ohne gemeinsam genutzten Cache; für einen späteren Mehrknotenbetrieb ist ein zentraler atomarer Speicher erforderlich.
- Deutsch-/englischsprachige Fehlermeldungen, Schutz vor Mehrfachklicks sowie automatisierte Formular-, Größen-, Isolation-, Ablauf-, Parallelitäts-, Transaktions-, Rollback-, Replay- und E-Mail-Reihenfolgeregressionen.
- Checkout-Token in Neuinstallation und ausschließlich in der bestehenden Migration `update-1.1.7-1.1.8.sql`; keine weitere Versionsdatei.

### Commit 18: `add consent aware shop conversion tracking`

Inhalt:

- Einmalige Conversionmarker für erstmalig gespeicherte Kontakte und technische Anfragen sowie vollständig committete Bestellungen.
- Zweifache Prüfung von Production, Indexierbarkeit, websitegebundener Einwilligung und konkret erkannter `gtag`-/`dataLayer`-Schnittstelle ohne späteren Nachversand.
- Minimierte Eventparameter, sichere JSON-Ausgabe, Shop-/Mandantentrennung und gemeinsame Verarbeitung serverseitiger sowie AJAX-basierter Erfolgsantworten.
- Statische, Session-, MariaDB-, Chromium-, Consent-, Formular-, SEO-, Sicherheits- und Mandantenregressionen ohne neue Datenbankänderung oder externe Tracking-Anfrage.

### Commit 19: `complete site consent and submission review`

Inhalt:

- Sofortiges Verwerfen offener Conversionmarker bei Widerruf und strengere gleichursprüngliche Prüfung von Consent-POSTs.
- Wiederherstellung der vorhandenen Formularvalidierung und HTML-Filter in den eigenständigen Tag-Add-/AJAX-Speicherwegen.
- Gemeinsame Consent-, Conversion-, Formular-, Checkout-, Browser-, HTTP-, SEO-, CMS-, E-Mail-, Mandanten- und MariaDB-Abschlussregression.
- Präzisierte Inventur freier HTML-, externer Ressourcen- und OpenCart-Video-Pfade sowie zustandsabhängige Checkout-Token-Nachmigration ohne Änderung bestehender Daten.

### Commit 20: `improve site https and canonical host handling`

Inhalt:

- Strikte, validierte Host-/Portauflösung aus `shop.url` ohne automatische `www`-Gleichsetzung, Host-Header-Fallback oder willkürliche Auswahl mehrdeutiger Shops.
- Gemeinsame Normalisierung der kanonischen Basisadresse für Canonical, Open Graph, Robots, Sitemap und Consent-Origin einschließlich Unterverzeichnissen und expliziten Ports.
- Reproduzierbare isolierte Apache-HTTP-/HTTPS-Regression für 301/308, kanonische und alternative Hosts, unbekannte Hosts, ACME, Pfaderhalt, Proxy-Header und Sicherheitsheader.
- Konkrete installationsneutrale VHost-/Proxy-, TLS-, DNS-, Renewal-, Mixed-Content-, HTTP/2-, Backup- und gestufte HSTS-Prüfanleitung ohne Änderung produktiver Infrastruktur.

### Commit 21: `document and test backup recovery procedures`

Inhalt:

- Aus den realen Schreibpfaden abgeleitete Inventur von Datenbank, Code, privaten Dateien, öffentlichen Medien, lokalen Vorlagen und installationsbezogenen Konfigurationen einschließlich begründeter Laufzeit-Ausschlüsse.
- Konkreter installationsneutraler Ablauf für Schreibsperre, transaktionalen MariaDB-Dump, Release- und Dateiarchiv, Prüfsummen, restriktive Berechtigungen, getrennte verschlüsselte Ablage und atomare Fertigstellung.
- Isolierte Wiederherstellungsreihenfolge mit Integritäts-, Schema-, Migrations-, Objekt-, Berechtigungs-, Datei-, Mandanten- und Anwendungsprüfungen ohne Verbindung zu produktiven Diensten.
- Zustandsabhängige Rollback-Matrix für Code, Dateien, gemeinsam referenzierte Daten, Migrationen und Infrastruktur ohne automatische Down-Migration.
- Automatisierte temporäre MariaDB-/Dateisystemprobe für Erfolg, fehlerhafte und unvollständige Sicherungen, Symlinks, Prüfsummen, Überschreibschutz, Trigger, Routinen, Events und Tenantpfade ohne produktive Daten oder Schemaänderung.

### Commit 22: `optimize site http caching and compression`

Inhalt:

- Inhaltsbasierte Versionsparameter für lokale öffentliche CSS-/JavaScript-Dateien mit langfristigem unveränderlichem Browser-Caching und revalidierbarer Policy für unversionierte statische Ressourcen.
- Optionale Apache-Kompression für HTML, CSS, JavaScript, JSON und XML mit Brotli-Präferenz, gzip-Fallback, `Vary: Accept-Encoding` und unveränderter Auslieferung bereits komprimierter Binärformate.
- Dynamische Antworten standardmäßig `private, no-store`; private Downloads bleiben unverändert geschützt und ausschließlich bisher veröffentlichte Medien erhalten kurze öffentliche Cachefreigabe, Validatoren und 304-Unterstützung.
- Isolierte Root-/Unterverzeichnis-, Modul-Fallback-, GET-/HEAD-/304-, Content-Length-, Mandanten-, Medien-, Chromium- und Bytevergleichsregressionen ohne Datenbankänderung.

### Commit 23: `add site availability monitoring checks`

Inhalt:

- Rein lesender, ausschließlich lokal konfigurierbarer CLI-Check für DNS, TCP, validiertes TLS, Zertifikatsrestlaufzeit, HTTP-Status, Antwortdauer, Redirects und kanonische Endziele ohne öffentliche Diagnose-Route oder Datenbankzugriff.
- Sichere erwartete 200-/301-/308-/404-Zustände, Erkennung von 5xx, Timeout, Verbindungsfehler, Redirectschleife, unerwartetem Originwechsel, HTTPS-Downgrade sowie abgelaufenem oder hostnamefalschem Zertifikat.
- Maschinenlesbare JSON- und kompakte Textausgabe mit `OK`, `WARNING`, `CRITICAL`, `UNKNOWN`, festen Exit-Codes, Zeitstempeln, Dauern und redigierten sensitiven Querywerten.
- Isolierte HTTP-/HTTPS-Regression mit temporärer Test-CA und Dokumentation für unabhängige Ausführung, Alarmdämpfung, Wiederherstellungsmeldung, Betreiberzuständigkeit sowie ergänzendes Log-, Speicher-, Datenbank-, Backup- und Mailmonitoring.

### Commit 24: `complete site infrastructure readiness review`

Inhalt:

- Gemeinsame Abschlussprüfung der Infrastrukturphasen 5.1 bis 5.5 mit verbindlicher, rollen- und nachweisbezogener GO-/NO-GO-Matrix ohne vorweggenommene Betreiberfreigabe.
- Zustandsabhängige lesende Checkout-Token-Schemaprüfung sowie sichere Reihenfolge für ausschließlich fehlende DDL-/DML-Schritte bei teilweise ausgeführter 1.1.8-Migration.
- Installationsneutrales Deployment- und Rollback-Runbook für Vorbereitung, Backup/Restore, Migration, Code, Cache, Infrastruktur, Funktionen, Crawler, Monitoring und Freigabe.
- Exakter Neuinstallations-/Migrationsvergleich der Checkout-Token-Spalte und des Tenant-/Shop-Unique-Indexes sowie Nachweis, dass vorhandene Bestellungen erhalten bleiben.
- Datumstabile Lagerplanungs-Fixture und erneute vollständige Infrastruktur-, Shop-, SEO-, Sicherheits-, Mandanten-, MariaDB-, Chromium-, Accessibility- und Syntaxregression.

### Commit 25: `add manual legacy site redirects`

Inhalt:

- Kleine Shop-Administration für historische relative Pfade mit aktuellem öffentlichem Ziel, Status, Anlage und Deaktivierung.
- UTF-8-CSV-Import mit festem `old_path,target_path`-Format, begrenzter Vorschau, Zeilenstatus und atomarer Bestätigung.
- Zentrale Quellen-, Ziel-, Kollisions-, Systemrouten-, Datei-, Mandanten-, Shop-, CSRF- und Berechtigungsprüfung ohne freie externe Ziele oder manipulierbare Entitäts-IDs.
- Korrekte öffentliche 301-Ziele für Root- und Unterverzeichnisinstallationen bei unverändertem Vorrang aktueller URLs sowie unveränderten Canonicals und Sitemap-Pfaden.
- Automatisierte Verwaltungs-, Import-, Rollback-, ACL-, Routing-, SEO- und Isolationsregressionen ohne Schema- oder Kundendatenänderung.

### Commit 26: `improve public 404 and 410 handling`

Inhalt:

- Übersetzte, responsive und zugängliche öffentliche 404-/410-Darstellung im bestehenden Website-Layout bei unveränderten internen Fehlerseiten.
- Expliziter `gone`-Status in der vorhandenen historischen URL-Verwaltung ohne künstliches Ziel; bestehende Einträge bleiben durch den Standard `redirect` HTTP 301.
- Aktuelle-Slug-, Systemrouten-, Datei-, Mandanten-, Shop-, CSRF- und Methodenschutz sowie echte Statuscodes für GET, bodyloses HEAD und JSON.
- Keine Canonicals, Produktstrukturdaten oder Sitemap-Aufnahme für Fehlerpfade; bestehende Robots-/Noindex-Regeln bleiben wirksam.
- Idempotente Schemaergänzung ausschließlich in Neuinstallation und `update-1.1.7-1.1.8.sql`, einschließlich teilweiser Migrationen.

### Commit 27: `improve legacy site content validation`

Inhalt:

- Einheitliche serverseitige WYSIWYG-Filter für normale und automatische Speicherwege einschließlich sicherer Links, Styles, Attribute und ausschließlich verwalteter Inhaltsbilder.
- Ausgabehilfe für bedeutungslose leere Legacy-H1 ohne automatische Änderung sinnvoller oder mehrfacher redaktioneller Überschriften.
- Erweiterter lesender Website-Crawler für leere und historische Links, Fragmente, Alt-Texte, externe Ressourcen, unsichere Attribute und Drittanbieter-Einbettungen.
- TinyMCE-Abgleich und Ersatz öffentlicher Inline-Ereignisse durch delegierte Handler bei unveränderten gespeicherten Kundendaten.
- Automatisierte HTML-, SEO-, Crawler-, Speicherweg-, Medien- und Einbettungsregressionen ohne Datenbankänderung.

### Commit 28: `complete site url and seo consistency review`

Inhalt:

- Verbindliche Startseiten- und Inhalts-Slash-Strategie für Root- und Unterverzeichnisinstallationen ohne Änderung bestehender Slugs.
- HTTP 301 ausschließlich für exakt validierte GET-/HEAD-Varianten aktueller öffentlicher Inhalte; keine Normalisierung von Schreibzugriffen, historischen Varianten, doppelten Slashes oder mehrdeutigen Kodierungen.
- Begrenzte fachliche Übernahme von Kategoriepagination und -sortierung ohne Spiegelung unbekannter oder sensibler Queryparameter.
- Gemeinsame Regression von aktuellen URLs, historischer 301/410/404-Reihenfolge, Mandantenisolation, Canonical, Open Graph, Breadcrumbs, Sitemap, Robots, internen Links und öffentlichen Sicherheitswegen ohne SQL-Änderung.

### Commit 29: `complete site modernization final review`

Inhalt:

- Abschließender Abgleich aller 70 Anforderungen mit korrigierter, tabellengenauer Gesamtzählung und unveränderter Abgrenzung zwischen Repository-Abschluss und Produktionsfreigabe.
- Vollständige lokale Gesamtregression der Site-, Security-, Installations-, MariaDB-, HTTP-, Chromium-, Accessibility-, Backup-/Restore- und übrigen Modul-Runner ohne externe oder produktive Zielsysteme.
- Präzise zustandsabhängige Nacharbeitsübersicht für teilweise migrierte 1.1.8-Installationen einschließlich Checkout-Token, Unique-Index und `slugredirect.status`.
- Aktualisierte Release-NO-GO-Matrix, spätere Modernisierungen und kompakte Übergabedaten für einen folgenden Entwicklungs-Chat.

### Commit 30: `fix oversized shop category images`

Inhalt:

- Getrennte, responsive Medienflächen für Kategorie-Karten und Kategorie-Detailansicht ohne Eingriff in Produktgalerien, Hero-Bilder oder Slider.
- Erhalt der zentralen Bildausgabe, responsiven Quellen, Lazy-Loading- und Priorisierungsregeln.
- Ergänzte CSS-, Struktur- und Chromium-Regressionen für breite und hochformatige Kategoriebilder.

### Commit 31: `fix shop cookie consent actions`

Inhalt:

- Websitebezogene Consent-Action und sichere Rückkehr auf Root- und Unterverzeichnisinstallationen.
- Unveränderte Same-Origin-, Cookie-, Consent-Gating- und Mandantenschutzregeln für Zustimmung, Ablehnung und spätere Änderung.
- Ergänzte Server-, Routing- und echte Chromium-Regressionen für beide Consent-Entscheidungen.

### Commit 32: `avoid empty shop category image areas`

Inhalt:

- Kategorie-Medienflächen werden nur ausgegeben, wenn tatsächlich ein verwendbares öffentliches Bild vorhanden ist.
- Textkarten ohne Bild erhalten keinen künstlichen Leerraum; vorhandene Medienmechanismen bleiben unverändert.

### Commit 33: `harden shop consent return paths`

Inhalt:

- Rückkehrpfade bleiben auf die aktive Website und deren Basispfad begrenzt.
- Doppelte Separatoren, Punktsegmente, kodierte Pfadtrenner, Doppel-Kodierung und Response-Splitting werden abgewiesen.

### Commit 34: `hide invalid shop category media overlays`

Inhalt:

- Nicht verwendbare Kategorie-Medien erzeugen weder leere Overlays noch leere interaktive Ziele.
- Karten- und Detaildarstellung bleiben getrennt und auf gültige Bildausgaben begrenzt.

### Commit 35: `reject ambiguous site base paths`

Inhalt:

- Kanonische Basispfade und eingehende Resolverpfade weisen mehrdeutige Separatoren, Backslashes, Leerraum, fehlerhafte Prozentkodierung und Doppel-Kodierung vor der Websiteauswahl ab.
- Korrekt UTF-8-kodierte Pfade bleiben erlaubt; negative Routing- und Mandantenregressionen wurden ergänzt.

### Commit 36: `preserve encoded consent base paths`

Inhalt:

- Consent-Rückkehrpfade werden gegen den dekodierten kanonischen Basispfad verglichen, während Redirect und Fallback die gültige kodierte URL-Form behalten.
- Zustimmung, Ablehnung und der POST-Endpunkt bleiben auch unter UTF-8-kodierten Installationspfaden korrekt begrenzt.

### Commit 37: `update site modernization review results`

Inhalt:

- Aktualisierte Prüfzähler nach den gezielten Bild-, Consent-, Routing- und Sicherheitsregressionen.
- Dauerhaft prüfbare Git-Übergabe ohne schnell veraltende Aussage über den aktuellen Remote- oder Branchabstand.

Wegen der Schemaänderungen in Commit 3, Commit 6 und Commit 26 darf der Gesamtstand nicht ohne abgestimmte Deployment-Migration ausgerollt werden.

## 12. Abschlussstatus und Übergabe für den nächsten Chat

### Projektstand

- DEWAWI bleibt ein modularer, mandantenfähiger PHP-Monolith auf Zend Framework 1 und MariaDB/MySQL. Die Ablösung des Frameworks erfolgt schrittweise über vorhandene `DEEC_*`-Komponenten; ein Full Rewrite oder ein zweites Routing-/CMS-System wurde nicht eingeführt.
- Das öffentliche Shop-/CMS-System verwendet serverseitig gerenderte Zend-Views, mandanten- und websitebezogene Modelle sowie weiterhin jQuery, AJAX und Auto-Save. Das interne ERP und seine älteren Abhängigkeiten wurden von der öffentlichen Frontend-Modernisierung bewusst getrennt.
- Zentrale öffentliche Komponenten sind insbesondere `DEEC_Site_Context`, `DEEC_Site_Resolver`, `DEEC_Site_Router`, die Slug-/Redirectmodelle, gemeinsame SEO-/Breadcrumb-/Bild-Helper, Consent-/Conversionsteuerung, abgesicherte Submissionpfade sowie die explizit gestarteten Crawler- und Monitoring-CLIs.

### Abgeschlossene Arbeiten

- Phasen 1 und 2 modernisierten HTML5, Sicherheits-/Noindex-Basis, Staging-Trennung, Slugs, automatische und manuelle historische Redirects, 404/410, Robots, Sitemap, Canonical, Open Graph, Breadcrumbs, strukturierte Daten und lokale SEO-Crawls.
- Phase 3 ergänzte responsive Bilder, kontrollierte LCP-Priorisierung, inhaltsversionierte Assets, aktualisierte SRI-geschützte öffentliche Abhängigkeiten, responsive Navigation und automatisierte Accessibility-/Chromium-Regressionsprüfungen.
- Phase 4 implementierte websitegebundenes Consent Management, abgesicherte öffentliche Kontakt-/Anfrage-/Checkout-Wege, Transaktionen, Replay-/Rate-Limit-/CSRF-Schutz und consentabhängige minimierte Conversion-Ereignisse.
- Phasen 5 und 6 dokumentierten und prüften kanonische Hosts/HTTPS-Grenzen, Cache/Kompression, Backup/Restore/Rollback, Monitoring, historische URL-Verwaltung, Legacy-HTML sowie die abschließende kanonische URL- und SEO-Konsistenz.
- Sicherheitsentscheidungen bleiben konservativ: strikte Shop-/Mandanten-/Hostgrenzen, keine freien externen Redirectziele, keine produktiven Testzugriffe, private No-Store-Antworten, keine vorzeitige HSTS-/öffentliche CSP-Aktivierung und keine automatische Umschreibung bestehender Slugs oder Kundeninhalte.
- Der Phase-6.5-Gesamtlauf bestätigte alle vorgesehenen lokalen Runner; die genauen Ergebnisse und die eine optionale Fixture-Auslassung stehen in Abschnitt 8.

### Git und Datenbank

- Geprüfter Ausgangs-HEAD für Phase 6.5 war `927724ed4839d287431becc6a19cec67d9fae92d` (`complete site url and seo consistency review`); der Abschlusscommit ist `7a553e6d` (`complete site modernization final review`). Die anschließend geprüften Bugfixes sind in Commit 30 bis 36 dokumentiert. Den jeweils aktuellen lokalen HEAD, Remote-Stand und Branchabstand verbindlich mit `git rev-parse HEAD`, `git rev-parse origin/master` und `git status --short --branch` ermitteln; diese beweglichen Werte werden nicht als dauerhafter Dokumentationsstatus festgeschrieben.
- Der veröffentlichte Produktstand bleibt 1.1.7; die nächste und einzige laufende Migration ist `install/config/update-1.1.7-1.1.8.sql`. Es existiert keine 1.1.9-Migration.
- Neuinstallation und vollständiges Upgrade auf 1.1.8 wurden auf einer temporären MariaDB erfolgreich geprüft. Enthalten sind unter anderem `shop.indexable`, Kontakt-/Rollen-, Anfrage-, Lagerplanungs-, `slugredirect`- einschließlich `status`- sowie `shoporder.token`-/Unique-Index-Änderungen.
- Teilweise manuell aktualisierte Installationen dürfen nicht die gesamte Migration erneut ausführen. Vor jeder Nacharbeit sind ausschließlich lesend die fünf Zustände aus Abschnitt 6.2 festzustellen und nur die dort bezeichneten offiziellen Schritte nach vollständigem Backup anzuwenden.

### Offene Freigaben und technische Restarbeiten

- Der Repository-Entwicklungsstand der Website-Modernisierung ist abgeschlossen, die Produktionsbewertung bleibt jedoch **NO-GO**. Verbindlich offen sind alle installationsbezogenen Kriterien aus Abschnitt 7: Schema-/Teilmigrationsnachweis, realer Restore, DNS/TLS/VHost/Proxy, Cache/Kompression, externer Monitor und Alarmweg, Alt-URL-Liste, Staging-Crawl, Legacy-/Drittinhalte, Analytics/Consent, manueller Accessibility-Test sowie Deployment-/Rollback-Generalprobe.
- Reale Development-/Staging-Mailtests bleiben mit kontrollierten Empfängern möglich; eine pauschale SMTP-Sperre wurde weder eingeführt noch empfohlen.
- Die priorisierte weitere Arbeit steht in Abschnitt 10. Bootstrap 5/jQuery-Ablösung, moderner Medienlebenszyklus, Mehrsprachigkeitsrouting, weitere CMS-/Accessibility-Arbeit, moderne mandantenfähige Icons und ein möglicher Partnerzugang bleiben ausdrücklich spätere eigenständige Vorhaben.

Die technische Basis für HTML5, mandantenbezogene Indexierungssteuerung, dynamische Robots-/Sitemap-Ausgabe, zentrale SEO-/Open-Graph-Metadaten, Breadcrumb- und Organization-Strukturdaten, einen begrenzten realen HTTP-/SEO-Crawler, sichere responsive Bildausgabe mit kontrollierter LCP-Priorisierung, inhaltsversionierte Assets, Cache/Kompression, Monitoring, aktualisierte öffentliche Frontend-Abhängigkeiten, zugängliche Navigation, Consent/Conversion, abgesicherte öffentliche Übertragungen, strikte Host-/Portauflösung, einheitliche Slugs, aktuelle URL-Normalisierung, historische 301/410-Verwaltung sowie Backup/Restore/Rollback ist im Repository vorbereitet und getestet. Phase 6.5 schließt diese Entwicklungsserie technisch ab, erteilt aber ausdrücklich keine Produktionsfreigabe.

## C5A – Shop-Go-live-Prüfung (2026-11-22)

Die bestehende Shopbearbeitung enthält eine lesende, mandantenbezogene Go-live-Prüfung mit technischen Blockern und ausdrücklich manuellen Abnahmen. C1–C4B werden weiterverwendet. Fehlende C4A.2-Tabellen/Spalten werden vor Versanddatenzugriffen erkannt; unbekannte Legacy-Fracht wird nicht als vollständig konfigurierter verbindlicher Bestellshop freigegeben. Gelöschte Shops werden nicht mehr öffentlich über ihren Host aufgelöst. Veraltete Warenkorb-Fixture-/CMS-Testannahmen wurden ausschließlich in Tests korrigiert.

Ergebnisse, Prüfbefehle, bekannte Grenzen und wiederverwendbare Abnahmevorlage: [C5A-Prüfbericht](tests/shops/shop-go-live.md). Die Prüfung mit synthetischen Daten ersetzt keine reale Shopfreigabe, insbesondere nicht für Renocold. Anwendungsversion unverändert 1.1.8; keine SQL-/Updateränderung, keine produktive Migration, kein Deployment und kein Push.
