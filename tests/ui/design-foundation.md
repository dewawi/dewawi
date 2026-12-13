# UI2 – Visuelle Grundlage: Typografie, Farben, Kontrast, Fokus

Stand: 13.12.2026, Ausgangs-HEAD `a24ac973`. Grundlage: `AGENTS.md`, UI1-Audit, Button-Berichte B1–B18 und [Meldungen/Ladezustände](notifications-review.md). UI2 ändert ausschließlich die zentrale Präsentation in `css/ui.css`; keine PHP-, JavaScript-, Routen-, Rechte-, Auto-Save- oder Aktionsvertragsänderung.

## Verbindliche Design-Regeln

Diese Regeln gelten für alle internen Oberflächen (`layout.phtml`, `plain.phtml`). Öffentliche Shops (`site.phtml`, Bootstrap/Themes), PDF und E-Mail laden `ui.css` nicht und sind nicht betroffen; `ui.css` ist zudem nur `media="screen"`.

| Bereich | Regel |
| --- | --- |
| Schrift | Nur `--dw-font-family`. Native Controls erben die Seitenschrift. Monospace (`--dw-font-family-mono` bzw. Browser-`monospace`) nur für Code, Hashes, SQL, JSON und technische Logs. Keine Webfonts, keine Font-CDNs. |
| Schriftgrößen | Nur aus der Skala: `xs` 12 px (Badges, Beschreibungen, Feldfehler), `sm` 13 px (Tabellen, Buttons, Labels, Userbar, Meldungen), `md` 14 px (Fließtext, Eingabefelder, Navigation), `lg` 16 px (h3/Abschnitte, Summen), `xl` 20 px (h2/Seitentitel), `xxl` 24 px (h1 in Inhaltsseiten). |
| Überschriften | Primärfarbe, Gewicht 600, Zeilenhöhe 1,3. Seitentitel ist das `h2` im Seitenkopf. |
| Farben | Semantische Tokens statt fester Werte. Status immer als Paar `--dw-color-{success,warning,danger,info}` (Fläche) und `…-text` (Text, Badge, Randmarkierung). Status nie nur über Farbe: Badges und Meldungen enthalten immer Text. |
| Kontrast | Text ≥ 4,5:1, großer Text ≥ 3:1, Formularfeldgrenzen (`--dw-color-border-strong`) und Fokus ≥ 3:1. Dekorative Karten-/Tabellenlinien (`--dw-color-border`) bleiben hell. |
| Fokus | Immer `outline: var(--dw-focus-width) solid var(--dw-color-focus)`; Offset `--dw-focus-offset` (Buttons, Links, Tabs, Checkboxen) bzw. `-1px` als 2-px-Ring auf Textfeldern/Selects/Textareas. `outline: none` nur mit gleichwertigem sichtbarem Ersatz. |
| Neue Komponenten | Tokens wiederverwenden; keine neuen festen Farben, Schriftgrößen oder modulspezifischen Ausnahmen, wenn eine zentrale Regel möglich ist. |

## Ausgangsprobleme und Ursachen

- `body` hatte keine `font-family`: Seiten renderten in der Browser-Standardschrift (Chromium/Linux: Liberation Serif = Times New Roman). Alt-Buttons nutzten die native Buttonschrift (Arial/Liberation Sans), SVG-Buttons über `font: inherit` die Serifenschrift – zwei Schriften in derselben Toolbar.
- Ungeordnete Größen (12/13/14/14,4/15/17,55/22,5/30 px), Überschriften mit Browser-Standardgrößen.
- Statusfarben unter AA: weiße Badge-Texte 3,0–3,7:1, Statustexte auf ihren Flächen 2,9–3,4:1.
- Formularfeldgrenzen 1,23–1,32:1.
- Fokus von Alt-Buttons, Textfeldern, Selects und Inline-Editoren nur als 12-%-Schatten (praktisch unsichtbar), SVG-Buttons dagegen mit 2-px-Outline.

## Umgesetzte Änderungen (`css/ui.css`)

- Tokens: `--dw-font-family`, `--dw-font-family-mono`, Zeilenhöhen, Schriftskala `xs`–`xxl`, `--dw-color-surface-hover`, `--dw-color-border-hover`, `--dw-color-border-strong`, `--dw-color-focus`, `--dw-focus-width`, `--dw-focus-offset`; dunklere Status- und Sekundärtextfarben im bestehenden Farbton.
- Basis: Seitenschrift, `font-family: inherit` für `button, input, select, optgroup, textarea` (Größen unverändert), Überschriftenhierarchie, globales `:focus-visible`.
- Komponenten: Eingabefelder mit kräftigerer Grenze und 2-px-Fokusring; Alt-Buttons mit demselben Fokus wie SVG-Buttons; Tabellen, Badges, Notizen, Feldtexte, Autocomplete und Kategoriebaum auf Tokens; Notizen (`pre.editable`) in Seitenschrift statt Monospace; Danger-Buttonrand auf Fehler-Token.
- JSON-Eingabe der technischen Inquiry-Prüfung behält bewusst Monospace.
- Header: Die bisher dreifach modulspezifische Umbruchregel (Shops, Admin, Artikel) gilt ≤ 600 px zentral für alle Module; verhindert den Seitenüberlauf bei 320 px.

Font-Stack: `-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, "Liberation Sans", system-ui, sans-serif`. Benannte Plattformschriften stehen bewusst vor `system-ui`: `system-ui` lieferte unter Linux die breite Desktop-Schrift Noto Sans (zusätzliche Zeilenumbrüche in schmalen Tabellenspalten) und ist unter Windows mit ostasiatischer Systemsprache nicht die lateinische UI-Schrift. Ergebnis: macOS/iOS San Francisco, Windows Segoe UI, Android/ChromeOS Roboto, Linux Arial-metrisch (Liberation Sans).

## Kontrast vorher/nachher

| Kombination | Vorher | Nachher |
| --- | --- | --- |
| Weißer Text auf Badge Erfolg/fertig | `#4f9a65` 3,42 | `#2e7445` 5,68 |
| Erfolgstext auf Erfolgsfläche | 3,19 | 5,29 |
| Weißer Text auf Badge Warnung | `#c48a1c` 3,00 | `#8f5b00` 5,73 |
| Warntext auf Warnfläche | 2,88 | 5,51 |
| Weißer Text auf Badge Fehler/storniert | `#c96a6a` 3,65 | `#b42318` 6,57 |
| Fehlertext auf Fehlerfläche | 3,37 | 6,06 |
| Weißer Text auf Badge Info/erstellt | `#5d8fc7` 3,38 | `#2c68a6` 5,77 |
| Infotext auf Infofläche | 3,14 | 5,36 |
| Sekundärtext auf Seitenhintergrund | `#6b7280` 4,50 | `#5f6b7a` 5,06 |
| Tabellenkopf auf Kopffläche | 4,62 | 5,19 |
| Formularfeldgrenze auf Weiß / Seitenhintergrund | `#d9e1e8` 1,32 / 1,23 | `#848f9b` 3,29 / 3,07 |
| Fokusindikator auf Weiß / Seitenhintergrund | 12-%-Schatten ≈ 1,2 | `#1f4e79` 8,66 / 8,07 |

Geprüft sind die genannten Kriterien (Textkontrast, Kontrast von Formularfeldgrenzen und Fokus, sichtbarer Fokus) an gerenderten Kombinationen. Daraus folgt keine vollständige WCAG-Konformität.

## Prüfwerkzeug

`tests/ui/design-foundation.py` nutzt den bestehenden schreibgeschützten Fixture-Server `button-page-integration.php` und den gemeinsamen Chromium-Treiber. 13 Seiten (Dashboard, Kontakte, Artikel, Angebote, Vorgänge, Aufgaben, Preisregeln, Vorgang bearbeiten/ansehen, Preisregel bearbeiten, Admin-Dashboard, Admin-Shop Liste/Bearbeiten) × 320/390/768/1280/1440 px × DE/EN. Erfasst werden tatsächlich gerenderte Plattformschriften (CDP), berechnete Schriftfamilien/-größen, Überschriften, Textkontraste gegen den effektiven Hintergrund, Formularfeldgrenzen, Fokus nach echten Tab-Eingaben (Indikator, Kontrast, Abschneiden durch Container), Tabellenzeilenhöhen, Seitenüberlauf, abgeschnittene Container und Position von Titel/erster Zeile. Für `/admin` erhielt der Fixture-Server eine gezielte Route; die Rolle `denied` wird weiterhin abgewiesen.

```
python3 -B tests/ui/design-foundation.py --output /tmp/ui-before --save /tmp/ui-before.json
python3 -B tests/ui/design-foundation.py --output /tmp/ui-after --compare /tmp/ui-before.json --check
```

`--check` prüft die Grundlagenkriterien; `--compare` meldet Zeilen-, Titel-, Überlauf- und Clipping-Änderungen gegen einen gespeicherten Lauf zur Abnahme (`CHANGE:`), ohne sie stillschweigend zu tolerieren.

## Ergebnisse und bekannte Grenzen

Abnahmelauf nach UI2 (130 Seiten-/Breiten-/Sprachkombinationen, `--check` PASS): alle gemessenen Texte, Buttons beider Generationen, Felder, Tabellen und Navigation in derselben Sans-Schrift; 0 Textkontrastfehler (vorher 30); alle Tab-Fokuszustände 2-px-Outline mit Kontrast 8,0–8,7, keiner abgeschnitten (vorher 128 reine Schattenzustände); Header-Überlauf bei 320 px beseitigt (vorher 29 px DE / 10 px EN auf 6 Seiten); 69 von 80 Tabellen-Kombinationen mit unveränderter Zeilenhöhe. TinyMCE-Iframes zeichnen ihren Fokus selbst und sind ausgenommen. Bestehende UI-Testsuiten liefern vor und nach UI2 identische Ergebnisse.

Bekannte, nicht in UI2 behobene Punkte:

- Feste Tabellenaufteilung (`table-layout: fixed`, `overflow-wrap: anywhere`, Aktions-/Pinspalten) erzeugt sehr schmale Textspalten. In 11 von 80 gemessenen Tabellen-Kombinationen kommt durch die breitere Sans-Schrift eine Textzeile hinzu (hauptsächlich 768 px). Ursache und Behebung: UI3 (`DEEC_List`).
- Positionstabelle der Vorgangsansicht (`processes/.../process/view.phtml`, Inline-Breiten, kein Scroll-Wrapper) überläuft bei 320/390 px bereits vor UI2 (112/42 px) und nach UI2 etwas stärker.
- Bei 768 px schneiden `.dw-table-wrap` mit `overflow: hidden` Vorgänge, Angebote und Dashboard-Tabellen weiterhin ab (unverändert).
- Das Logo ist weiterhin `h1` und der Seitentitel `h2`; semantische Kopfstruktur folgt mit dem App-Shell-Umbau.
- Hauptmenü-Gruppen bleiben per Tastatur nicht erreichbar (spätere Navigationsphase).
- Login-Seite behält ihre eigene Inline-Gestaltung (Verdana).
