# UI3 – Button-, SVG- und Aktionstoolbar-Konsolidierung

Stand: 13.12.2026, Basis `f21da50e` (Endprüfung auf `0a7aa3ac`). Fortsetzung von B1–B18 und UI2 im bestehenden
System (`DEEC_Form`, Button-Helper, `images/icons/dewawi.svg`, `css/ui.css`); kein
neues oder paralleles Buttonsystem, keine neue Abhängigkeit.

## Ursache der verbliebenen Legacy-Buttons

B1–B18 migrierten Felder einzeln per Kontextgate (`setElementData(..., ['icon' => ...])`).
Ganze Familien (Verkauf, Einkauf, Kampagnen, eBay, Shopverwaltung, Positionen,
Belegformulare) besaßen kein Gate; in migrierten Familien blieben später ergänzte
Felder (z. B. zentral hinzugefügtes `export`, `tags`, `pdf`, Admin-Inline-Aktionen)
und direkt geschriebenes HTML (Finish/Actions-Helper, MultiForm, Pin, Views) alt.
Das PNG-Icon hing bisher an der Aktionsklasse (`add`, `delete`, `up` …).

## Zentrale Lösung

- `DEEC_Form::STANDARD_BUTTON_ACTIONS` ordnet jeder Standard-Aktionsklasse genau ein
  SVG-Symbol und einen übersetzten Namen zu (eine Bedeutung je Klasse; keine Zuordnung
  aus Texten oder Feldnamen). Formulare aktivieren sie mit
  `$this->useStandardButtonIcons([ausnahmen])`; ausgewertet wird beim Rendern, damit
  auch später ergänzte Felder (Export) erfasst sind. Explizite Metadaten haben Vorrang.
- Icon-only-Standardaktionen erhalten übersetzten `aria-label` und Tooltip statt
  technischer Fallbacks (`DELETE`); Löschen behält wie in B17 keinen Tooltip. Attribute, Klassen, `data-*`, Handler, Typ,
  Name/Wert, Ziele, Rechte und Sichtbarkeit bleiben unverändert (Test `ui3-buttons.php`).
- `Zend_View_Helper_Toolbar::usesSvgFilters()` gilt für alle Standard-Icon-Toolbars
  (Filter-Disclosure mit `aria-controls/expanded`, gleicher JS-Handler).
- Pin/Lösen: kompakter SVG-Toggle mit `aria-pressed`, konstantem Namen „Anheften“,
  zustandsbezogenem Tooltip; gedrückt durch Tönung, Rahmen und gefülltes Icon (nicht
  nur Farbe). `pin(id)` und Speicherung unverändert.
- Neue Lucide-Symbole (gepinnter Commit, Hashes in `images/icons/README.md`):
  cancel (ban), pdf (file-text), export (file-down), select (list), up/down (arrow-up/-down),
  tags, pin, map, ungroup, email (mail). Löschen, Stornieren, Entfernen/Leeren und
  Gruppierung aufheben sind getrennte Symbole.

## Migrierte Familien

| Familie | Umfang |
| --- | --- |
| Verkauf (Angebot, Auftrag, Rechnung, Lieferschein, Gutschrift, Mahnung, QuoteToolbar) | Haupt-/Fußtoolbar inkl. Stornieren/Export, Zeilenaktionen inkl. PDF, Pin, Positionen, Auswahl-Poplight der Belegformulare, Finish (Vorschau/Abschließen primär/PDF), Belegerzeugungslinks (textbasiert modern) |
| Einkauf (Anfrage, Bestellung) | wie Verkauf |
| Kampagnen | Toolbar, Zeilen, Positionen, Fehlerliste „Erneut senden“ |
| eBay, Shopverwaltung (Konten/Log) | Toolbar-/Inlineformulare |
| Kontakte, Artikel, Preisregeln, Vorgänge, Aufgaben | restliche Felder (Export, Tags, PDF), Karte (map), Tag-/Exportdialog, MultiForm (E-Mail/Löschen/Hinzufügen), E-Mail erneut senden, Import, Karte-Seite, Varianten |
| Lager/Bewegungen | Filter/Reset/Clear/Export, Bewegungszeilen |
| Admin (alle Controller der Admin-Toolbar/-Inline) | Toolbar inkl. Löschen, Zeilenaktionen (ohne Zeilen-Löschen, s. Ausnahmen) inkl. Speichern/Sortieren, Seiten-/Menü-/Menüpunkt-/Seitenblock-Neu, Zahlungs-/Versand-Neu |
| Statistik | Export |
| Positionen (sales, purchases, processes, items, tasks, campaigns) | Kopf, Zeile, Optionen, Gruppen inkl. Sortierung und „Gruppierung aufheben“ |
| Sonstige Views | XRechnung prüfen/herunterladen, Kontakt-Mailzuordnung (textbasiert modern) |

## Zählung (synthetische Fixture, 24 Seiten, DE)

| | modern | Legacy |
| --- | ---: | ---: |
| vorher (`f21da50e`) | 256 | 332 |
| nachher | 565 | 23 |

Die 23 verbleibenden sind ausschließlich die dokumentierten Ausnahmen (16 Dashboard,
3 Index-Übernehmen, 2 Admin-Zeilen-Löschen `media-delete`, 2 Vorgangs-Zeilen-PDF).
Keine Produktionszahl.

## Restinventar

**Vollständig migriert:** alle oben genannten Familien.

**Bewusst textbasiert:** Belegerzeugungslinks, Karten-/Import-/Exportdialoge,
XRechnung, Varianten, Mailzuordnung (moderne Controls ohne Icon). Einfache
`.dw-btn`-Textbuttons ohne PNG-Klasse in Admin-Updates (Hosting/DB/SMTP),
Artikeltechnik/Bergcold/Umschläge, Seiten-Vorschau, Zahlungseinstellungen: bereits
einheitlicher Basisstil, keine Fehlbedeutung; Umstellung ohne Nutzen für die Aufgabe.

**Begründete technische Ausnahmen:**

| Bereich / Aktion | Datei / Ursache | Grund | Risiko bei Migration | Empfehlung |
| --- | --- | --- | --- | --- |
| Dashboard-Zeilen Bearbeiten/Kopieren/PDF (Aufgaben, Belege) | `application/views/scripts/index/index.phtml`, `Application_Form_Toolbar` ohne `data-action`/Ziel | Buttons ohne Handler (funktionslos); moderne Darstellung würde Funktion vortäuschen | Funktionsänderung nötig | Mit UI4 (Dashboard) Ziele/Handler definieren oder entfernen |
| Admin-Zeilen-„Löschen“ | `admin/forms/ToolbarInline.php` (`data-action=media-delete` plus von der Liste ergänztes `data-action=delete`) | Doppelter Attributvertrag ungeklärt (B10/B17/B18) | falscher Handler/Bestätigung | Vertrag klären, dann Ausnahme entfernen |
| Vorgangs-/Kontakt-Zeilen-„PDF“ | `processes`/`contacts/forms/ToolbarInline.php`; Handler ruft `<modul>/<controller>/download` auf, dort keine `downloadAction` | Ziel fehlt (bestehender Defekt) | moderne Darstellung täuscht Funktion vor | Ziel definieren oder Aktion entfernen (separat) |
| Index-„Übernehmen“ Kontakte/Artikel/Preisregeln | `*/forms/Toolbar.php` (`apply`), Handler nur im Auswahlkontext wirksam | Auswahlvertrag außerhalb Select ungeklärt (B9) | Fehlbedienung | Im Index ausblenden (Funktionsänderung, separat) |
| eBay/Shop-Konten Zeilen-„Kopieren“ | `ebay/views/scripts/{account,listing,order}/index.phtml`, `shops/views/scripts/account/index.phtml` (`Button('copy')` ohne `data-action`) | funktionslos; eBay-Views rendern zudem keine Toolbarbereiche (`$this->toolbar->save` undefiniert) | Funktionsänderung | eBay-/Shop-Views fachlich überarbeiten |
| Admin `settings/{countries,manufacturers,paymentmethods}.phtml` | kein SettingsController | unerreichbar | – | Entfernen nach Bestätigung |
| Mail-Modul-Views | `application/modules/mail/views` | parallel aktiv in anderer Sitzung | Konflikt | Nach deren Abschluss Standardaktionen nachziehen |
| Mobiler Menüschalter | `MainMenu.php` | App-Shell (UI7) | – | UI7 |
| Öffentliche Shop-/CMS-Themes, Installer, File-/MediaManager, PDF/E-Mail-Layout | außerhalb UI3 | Scope | – | eigene Aufgaben |
| `$this->toolbarPositions->addset` in items/tasks/campaigns-Positionsviews | undefinierte Eigenschaft, rendert nichts | bestehender toter Code | – | Bereinigen |

**Noch Legacy-CSS:** PNG-Regeln `.dw-btn.<aktion>` bleiben, da Ausnahmen (Dashboard,
Index-Apply, Admin-Zeilen-Löschen, Vorgangs-PDF, eBay/Shop-Copy, Settings) sie nutzen; kein Nachweis der Nichtnutzung.

## Regeln für neue Buttons

1. Formularbuttons: Standardaktion über Aktionsklasse (`add`, `edit`, `view`, `copy`,
   `delete`, `cancel`, `save`, `apply`, `select`, `filter`, `reset`, `clear`, `pdf`,
   `export`, `tags`, `up`, `down`); Formular ruft `useStandardButtonIcons()` auf.
   Andere Bedeutung derselben Klasse → explizit `icon`/`iconFormat` setzen.
2. Direktes HTML nur über `Button`-Helper `renderButton()` bzw.
   `DEEC_Form::renderButtonHtml()`; keine `<button class="dw-btn …">` von Hand.
3. Icon-only nur für kompakte Zeilen-/Tabellenaktionen; immer übersetzter Name.
   Varianten: `primary` nur für die Hauptaktion, `danger` nur bei Bedarf, sonst `default`.
4. Neue Symbole nur aus dem gepinnten Lucide-Commit mit Hash und Review
   (`images/icons/README.md`), Zuordnung in `BUTTON_SVG_ICONS`.
5. Toggle: `aria-pressed` und nicht nur farbliche Zustandsanzeige.

## Tests

Neue Tests: `tests/ui/ui3-buttons.php` (Metadaten, Vertragsvergleich gegen dieselbe
Instanz ohne Opt-in, Namen DE/EN, Ausnahmen inkl. Admin-`media-delete` und
Vorgangs-PDF, Delete ohne Tooltip, Pin, MultiForm, Galerie) und
`tests/ui/ui3-buttons.py` (Chromium, 25 Seiten + Positionsgalerie,
320/390/768/1280/1440, DE/EN: aufgelöste/sichtbare Icons, Namen,
Abschneiden/Überlauf, Höhen, Pin-Zustand, Fokus, undokumentierte Legacy-Buttons).

Endprüfung auf sauberem Baum (`0a7aa3ac` + ausschließlich UI3-Dateien, fremde
ungesicherte Änderungen nicht enthalten):

| Suite | Ergebnis |
| --- | --- |
| `ui3-buttons.php` / `ui3-buttons.py` | PASS 7.950 / PASS 2.800 (260 Kombinationen) |
| PHP: apply, button-icons, buttons, dashboard, delete-apply, filter, inquiry, list, mobile-list, remaining-toolbars, standard-area, stock, toolbar | alle PASS |
| Browser: apply, button-page-integration, button-release-audit (Standard + `--dashboard`, `--standard-areas`, `--standard-actions`, `--document-icons`), buttons, filter, inquiry-buttons, list, stock, toolbar, design-foundation `--check` | alle PASS |
| `tasks-toolbar.php`, `inquiry-pilot.py`, `notifications.py` | vorbestehend rot, Ausgabe identisch zur Basis |
| bergcold-/inquiry-technical-/catalog-/variants-/envelope-/item-technical-/jquery-migration-/button-inventory.py | benötigen MySQL-Arbeitsverzeichnis, Argumente oder `rg`; in Basis gleich |

Beabsichtigte Umfangsänderungen bestehender Tests (Zählungen aus dem Katalog,
Standard-Icon-Formulare, Exportbutton, Admin-Filter-Popup, Lagerfilter, Pin-Toggle
im Readonly-Zustand) sind jeweils im Test kommentiert.
