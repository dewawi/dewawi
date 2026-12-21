# UI4 – Verwaltungsübersicht und Verwaltungsnavigation

Stand: 13.12.2026, Basis `21f6e22d`. Fortsetzung von UI2 (Tokens, Typografie) und UI3
(SVG-Katalog); kein neues Rechte-, Menü- oder Frontendsystem, keine Datenbankänderung.

## Ausgangslage

- Übersicht (`admin/index/index.phtml`) und Seitenleiste (`AdminMenu`) waren zwei
  unabhängig gepflegte Linklisten mit unterschiedlichem Umfang: Lager, Währungen,
  Zahlungs-/Versandarten, Lieferzeiten, Versandkonfiguration, Shop-Tags, Kontakt- und
  Shopkategorien sowie interne Tags fehlten in der Übersicht. „Benutzerrechte“ fehlte
  in der Seitenleiste.
- „Benutzerrechte“ (`admin/permission/index`) war ein toter Link: `PermissionController`
  hat keine Liste (`buildIndexView` fehlt). Rechte werden je Benutzer in
  `user/edit` gepflegt.
- Drei Einträge hießen gleich („Kategorien“), die Übersicht hatte kein eigenes Layout
  (`dw-dashboard-card` ohne Stil), einen doppelten Einleitungstext und zeigte daneben
  dieselben Links noch einmal in der Seitenleiste.

## Gemeinsame Definition

`Admin_Service_Navigation` (`application/modules/admin/services/Navigation.php`)
enthält je Funktion: technische ID, Übersetzungsschlüssel, Ziel (Admin-Controller,
Aktion `index`, feste Parameter), Gruppe, optionale Zusatzbedingung, optionale
Kurzbeschreibung, Reihenfolge (Definitionsreihenfolge). Gruppen tragen Label, Symbol
aus `images/icons/dewawi.svg` und die Kennzeichnung `scope => installation`.

`Zend_View_Helper_AdminMenu` rendert daraus die Übersicht (`AdminMenu('overview')`)
und die Seitenleiste (`AdminMenu()`, mit `aria-current="page"` für die aktuelle
Funktion). Unterseiten ohne eigenen Eintrag markieren ihre Elternfunktion
(`menuitem` → Menüs, `pageblock` → Seiten, `shoppayment` → Shops).

## Gruppen

| Gruppe | Funktionen |
| --- | --- |
| Unternehmen und Benutzer | Konfiguration, Mandanten, Benutzer (Konten und Berechtigungen) |
| Stammdaten | Artikelkategorien, Artikel-Tags¹, Kontaktkategorien, Kontakt-Tags¹, Hersteller, Maßeinheiten, Länder |
| Finanzen und Zahlung | Währungen, Steuersätze, Zahlungsarten |
| Versand und Lager | Lager, Versandarten, Lieferzeiten, Versandkonfiguration (Versandregeln je Shop) |
| Websites und Inhalte | Websites, Seiten, Menüs, Shopkategorien, Shop-Tags, Slides |
| Belegvorlagen | Vorlagen, Fußzeilen |
| Medien und Export | Medien, Export |
| System – installationsweit | Updates³, Dateiablage², Info², Module² |

¹ nur für den Mandanten, dem der Tag-Katalog gehört (`Application_Model_DbTable_Tag::canManage`).
² nur für den Systembetreiber (`DEEC_SystemOperator::allowed`).
³ für den Systembetreiber, vor Migration 1.2.0/038 für jeden aktiven Administrator (`DEEC_SystemOperator::updatesAllowed`).

Bewusst ohne eigenen Eintrag: `index` (Übersicht selbst), `permission` (keine Liste,
Pflege in der Benutzerbearbeitung), `slug` (interner Endpunkt ohne Layout).
`tests/ui/admin-navigation.php` schlägt fehl, sobald ein Admin-Controller hinzukommt,
ohne hier eingeordnet zu werden.

## Rechte

Die Sichtbarkeit spiegelt ausschließlich bestehende Server-Gates; sie ersetzt keines:
Admin-Modul nur mit `user['admin']` (ACL), Systemfunktionen zusätzlich nur für den
Systembetreiber (ACL, Updates wie ³), interne Tags nur für den Eigentümer-Mandanten (Controller).
Direkte URLs ohne Recht antworten weiterhin mit „Forbidden“. Die Übersicht ist eine
reine Linkliste ohne Formulare, Schaltflächen oder Schreibzugriffe.

Festgestellte, unverändert gelassene Rechteverträge (nicht ausgeweitet):

- `Info` zeigt `phpinfo()` jedem Administrator jedes Mandanten.
- `Module` ist installationsweit (Mandantenfilter in `getModules` auskommentiert) und
  für jeden Administrator bearbeitbar.
- `DEEC_SystemOperator` gilt derzeit für jeden aktiven Administrator (M2C).
- Der Kopfzeilenlink „Einstellungen“ wird auch Nicht-Administratoren angezeigt (UI7).

## Darstellung

Responsives Raster (`minmax(min(100%, 240px), 1fr)`), Gruppen nur durch Trennlinie
(keine verschachtelten Karten), Gruppensymbole 20 px, Links mit sichtbarem Fokus,
Touch-Ziele ≥ 44 px unter 768 px bzw. bei grober Zeigereingabe. Unter 1200 px steht der
Seiteninhalt vor dem Admin-Menü (bisher nur auf der Update-Seite), damit Listen nicht
unter rund 30 Menülinks beginnen.

## Tests

| Befehl | Prüft |
| --- | --- |
| `php tests/ui/admin-navigation.php` | Vollständigkeit, erreichbare Listen, Übersetzungen DE/EN, Symbole, Rechte-Matrix, aktive Funktion, gleiche Links in Übersicht und Seitenleiste |
| `python3 -B tests/ui/admin-navigation.py` | Chromium über die schreibgeschützte Fixture: 320–1440 px, DE/EN, Überlauf, Kontrast, Fokus, Touch-Ziele, Reihenfolge, Forbidden ohne Recht, Screenshots |
| `python3 -B tests/admin/updates.py` | Update-Eintrag nur für berechtigte Konten, nun in der Systemgruppe der Übersicht |
