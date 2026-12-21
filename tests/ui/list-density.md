# UI5 – Tabellen, Listen und Informationsdichte

Stand: 14.12.2026, Basis `21ac6034`. Fortsetzung von UI2 (Tokens), UI3 (SVG-Buttons) und UI4.
Zentrale Änderung in `DEEC_List`, `css/ui.css`, Pagination-Helper und `global.js`; keine neue
Tabellenarchitektur, keine Bibliothek, keine Datenbankänderung.

## Ausgangsprobleme und Ursachen

- `.dw-table` verwendete `table-layout: fixed` mit festen Breiten (Notizen 300/min. 250 px,
  Pin 75 px, Aktionen 85 px, ID/Datum 50 px) und 10/12 px Zellpadding. Die verbleibenden
  Textspalten wurden gleichmäßig verteilt und brachen mit `overflow-wrap: anywhere` zeichenweise
  um: Angebote bei 768 px bis 1.773 px Zeilenhöhe, 0 sichtbare Datensätze; Kopfzeilen mit
  Einzelbuchstaben-Stapeln.
- Die 85-px-Aktionsspalte stapelte drei bis vier Buttons auf zwei bis vier Zeilen.
- `.dw-table-wrap { overflow: hidden }` (nur mobil `auto`) schnitt ab 768 px rechte Spalten samt
  Aktionen ab (768 px: 105 unerreichbare Buttons je Belegliste, 125 bei Vorgängen).
- Notizen ohne Begrenzung, leere Notizen als volle gelbe Fläche; Notizen und Statusbadges nur per
  Maus bearbeitbar.
- Pagination „Angezeigt: 25 1–25 Gesamt: 25“: drei Zahlen und zwei Beschriftungen für eine Aussage.
- Mengen in Lagerlisten waren Text (linksbündig), Beträge rechtsbündig – uneinheitliche Zahlenspalten.

Alle Ursachen lagen zentral (CSS und Renderer); keine Liste brauchte eine Sonderlösung. Die
B11-Sonderregeln für Kontakte/Aufgaben mobil sind dadurch überflüssig und entfernt.

## Regeln für Listentabellen (für neue Listen verbindlich)

Gilt für jede Tabelle aus `list/list.phtml` (`.dw-table-wrap[data-list-id]`). Andere Tabellen
(Dashboard, Downloads, E-Mails, Positionen) behalten ihre Regeln.

1. **Spaltentyp statt Pixelbreite.** `DEEC_List::getCellClass()` ergänzt jede Zelle (TH/TD/TFOOT)
   um `dw-col--<type>` (`editable_note` → `dw-col--editable-note`). Die semantische Klasse aus der
   Spaltendefinition (`dw-col-title`, `dw-col-id`, …) bleibt unverändert und zuerst.
   Spaltendefinitionen brauchen keine Breiten; der Typ bestimmt das Verhalten:

   | Typ / Klasse | Verhalten |
   | --- | --- |
   | Auswahl, `pin`, `actions` | so schmal wie die Controls, nie umbrechen; Aktionen einzeilig |
   | `date`, `currency`, `state_badge`, `dw-col-id` | Wert einzeilig |
   | `currency`, `number` | rechtsbündig, tabellarische Ziffern, Kopf rechtsbündig |
   | `text`, `link`, `contact`, `address`, `callback` | teilen sich die Restbreite nach Inhaltslänge, Umbruch zwischen Wörtern |
   | `dw-col-title`, `contact`, `address`, `dw-col-email`, `dw-col-url` | ab 1024 px dürfen lange Namen/Token auch im Wort umbrechen, damit die Tabelle in die Breite passt; Titel/Kontakt min. 4,5 rem |
   | `editable_note` | 9 rem (min. 6,5 rem), höchstens drei Zeilen; voller Text im Editor |
   | `dw-col-notes-wide` (Vorgänge) | Notizen als laufende Arbeitsnotiz: ab 1024 px nur aus freiem Platz bis 30 rem (`clamp(13rem, 100vw - 69rem, 30rem)`: 1280 px ≈ 13 rem, 1440 px ≈ 21 rem, ab ≈ 1590 px 30 rem), darunter 13 rem (min. 11 rem); höchstens acht Zeilen; Editor mind. 22 Zeilen (auf niedrigen Fenstern 70 % der Fensterhöhe), weiter vergrößerbar |
   | `dw-col-monitoring` (UI6) | unter 1024 px min. 12 rem; ab 1024 px 14 % nur aus freiem Platz, die Tabelle passt weiter (siehe `quote-monitoring.md`) |

2. **Mengen sind `number`.** Neue Mengen-/Zahlenspalten verwenden `'type' => 'number'`
   (Ausgabe identisch zu `text`, nur Ausrichtung). Beträge bleiben `currency`.
3. **Kein Abschneiden.** Passt eine Tabelle nicht, scrollt sie horizontal in ihrer Karte
   (`.dw-table-wrap`: `overflow-x: auto`); die Seite selbst scrollt nie horizontal. Unter 1024 px
   bleiben Wörter ganz, die Tabelle scrollt stattdessen. Tastaturfokus auf ein verdecktes Control
   scrollt es in den sichtbaren Bereich.
4. **Kompakte Zellen, keine feste Zeilenhöhe.** 6 px Padding (Randspalten 12 px), Inhalt oben
   ausgerichtet, Schriftgröße unverändert. Zeilenhöhe ergibt sich aus dem Inhalt.
5. **Kopfzeilen** brechen nur zwischen Wörtern um (kein `anywhere` in TH), unten ausgerichtet;
   Sortierung bleibt in der Toolbar (`order`/`sort`), Kopfzellen bleiben Text.
6. **Inline-Werte** (`editable_note`, editierbares `state_badge`) sind `tabindex="0"`,
   `role="button"`; Enter/Leertaste öffnet denselben Editor wie der Klick
   (`global.js`, delegiert auf `#content`, auch nach AJAX). Speichern, Sperren und Auto-Save
   unverändert.
7. **Pagination** zeigt eine Zusammenfassung über die Tabelle: „1–25 von 148“ / „1–25 of 148“,
   „1 von 1“, „Keine Datensätze“, Seite außerhalb des Bereichs „0 von 148“ (Schlüssel
   `PAGINATION_RANGE`, `PAGINATION_SINGLE`, `PAGINATION_NONE`, Zahlen lokalisiert). Werte stammen
   unverändert aus `assignPagination()`; Seitengröße, Seitenauswahl, IDs und Events unverändert.
   Die alten Schlüssel bleiben im Katalog (Übersetzungsvertrag).
8. **Keine Modulregeln.** Neue Listen-CSS nur über Typ- oder semantische Klassen im zentralen
   Block in `css/ui.css`; keine `.module.action`-Sonderfälle.

## Messung vorher/nachher

`tests/ui/list-density.py` rendert 16 echte Listen (Kontakte, Artikel, fünf Belegarten, Vorgänge,
Aufgaben, Preisregeln, Lagerbestand, Lagerbewegungen, Admin-Shops, Admin-Länder, Kontakt- und
Artikelauswahl) über das schreibgeschützte Fixture mit realistisch langen synthetischen Daten
(`fixture_data=dense`, 25 Zeilen: lange Firmen-/Projektnamen, Adressen, E-Mails, mehrzeilige
Notizen, alle Belegstatus), DE/EN, 320/390/768/1280/1440 px. Vorher = unveränderter HEAD
`21ac6034`, identische Daten, Viewports und Messskripte.

Median-Zeilenhöhe in px (vollständig sichtbare Datensätze ab Tabellenkopf), DE:

| Liste | 390 | 768 | 1280 | 1440 |
| --- | --- | --- | --- | --- |
| Kontakte | 209 → **107** (3 → **7**) | 586 → **107** (1 → **9**) | 191 → **126** (5 → **7**) | 153 → **88** (6 → **10**) |
| Artikel | 304 → **70** (0 → **8**) | 115 → **70** (3 → **10**) | 91 → **51** (5 → **15**) | 91 → **45** (7 → **17**) |
| Angebote | 1773 → **145** (0 → **5**) | 1773 → **145** (0 → **7**) | 492 → **239** (2 → **4**) | 266 → **145** (3 → **5**) |
| Aufträge/Rechnungen/Anfragen/Bestellungen | 1773 → **145** (0 → **5**) | 1773 → **145** (0 → **7**) | 341 → **164** (2 → **5**) | 209 → **107** (4 → **8**) |
| Vorgänge | 1773 → **145** (0 → **5**) | 1773 → **145** (0 → **7**) | 473 → **145** (2 → **6**) | 172 → **88** (6 → **9**) |
| Aufgaben | 115 → **57** (5 → **8**) | 134 → **45** (3 → **11**) | 91 → **45** (8 → **20**) | 91 → **45** (9 → **20**) |
| Preisregeln | 341 → **57** (0 → **8**) | 115 → **51** (3 → **10**) | 91 → **51** (7 → **17**) | 91 → **51** (8 → **18**) |
| Lagerbestand | 718 → **126** (0 → **7**) | 228 → **126** (3 → **9**) | 96 → **88** (6 → **12**) | 96 → **51** (8 → **16**) |
| Lagerbewegungen | 1510 → **145** (0 → **5**) | 360 → **145** (2 → **6**) | 153 → **88** (5 → **10**) | 153 → **88** (6 → **11**) |
| Admin Shops | 1208 → **70** (0 → **8**) | 341 → **70** (3 → **10**) | 172 → **126** (4 → **8**) | 153 → **88** (5 → **12**) |
| Admin Länder | 209 → **57** (3 → **14**) | 57 → **49** (17 → **20**) | 57 → **49** (16 → **19**) | 57 → **49** (16 → **19**) |
| Kontaktauswahl | 1076 → **107** (0 → **7**) | 417 → **107** (2 → **9**) | 115 → **70** (8 → **13**) | 96 → **70** (9 → **13**) |
| Artikelauswahl | 304 → **70** (0 → **8**) | 96 → **70** (3 → **10**) | 53 → **45** (10 → **20**) | 53 → **45** (12 → **20**) |

Summe sichtbarer Datensätze aller 16 Listen: 390 px 11 → 110, 768 px 40 → 146, 1280 px 86 → 171,
1440 px 111 → 202. Über alle 160 Kombinationen: unerreichbare Buttons 1.300 → 0, Wortbrüche in
Kopfzeilen 2.879 → 0, Wortbrüche in Zellen 56.480 → 95 (nur lange Namen/Token in Titel-,
Kontakt-, Adress-, E-Mail-, URL-Spalten ab 1024 px), mehrzeilige Aktionen 118 → 0, Seitenüberlauf
0 → 0. Tabellenkopf Angebote 1280 px 96 → 38 px. Aktionsspalte 109 px (zwei bis vier Zeilen) →
158–162 px (eine Zeile). Leere Notiz 46 → 23 px; lange Notizen höchstens drei Zeilen (58 px).
Die langen Testdaten sind bewusst extrem; gewöhnliche Zeilen liegen bei 45–51 px (Desktop).
Ab 1280 px passen alle 16 Listen ohne horizontales Scrollen; darunter scrollen breite Listen in
ihrer Karte.

Screenshots (DSF 2): `/home/ai-dev/dewawi-ui5-screenshots/{before,after}` (DE 390/768/1280,
EN 1280, Kopfbereich), `table-view/` (390/768 auf die Tabelle gescrollt), `compare/`
(nebeneinander). Messwerte: `ui5-report.json`, `ui5-summary.json` je Ordner.

## Tests

- `php tests/ui/list-density.php`: Typklassen aller 53 Listenmodelle (semantische Klassen
  unverändert), `number` rendert identisch zu `text`, Tastaturattribute und Editorvertrag der
  Inline-Werte, Pagination-Zusammenfassung DE/EN (leer, eine, Bereich, letzte Seite, 12.345,
  außerhalb) samt unveränderter Steuerelemente.
- `python3 -B tests/ui/list-density.py`: Layoutregeln über alle 160 Kombinationen (kein
  Seitenüberlauf, nichts abgeschnitten, Controls erreichbar, Aktionen einzeilig, keine Wortbrüche
  im Kopf und außerhalb der Token-Spalten, ab 1280 px kein horizontales Scrollen, einfache Listen
  ≤ 56 px), Paginationstexte, AJAX-Seitenwechsel, Notiz per Tab/Enter mit vollem Text und Fokus
  (1280/390), Fokus scrollt verdeckte Aktionen in die Ansicht, breite Vorgangsnotizen (Breite je
  Bildschirm, acht Zeilen mit Umbrüchen, Editor ≥ 20 Zeilen mit vollem Text, vergrößerbar; Angebote
  behalten drei Zeilen). `--measure-only` misst ohne Assertions.
- Bewusst angepasste Präsentationsverträge: `list-buttons.py --mobile` (Auto-Layout und
  einzeilige Aktionen statt B11-Zweispaltigkeit), `standard-area-browser.py` (die mobile
  44-px-Touchgröße darf die Aktionsspalte einer scrollenden Tabelle verbreitern; Seitenbreite,
  übrige Tabellenbreite und Überlaufmodus weiterhin streng).

## Grenzen und offene Punkte

- `html lang` wird als `de_DE`/`en_US` ausgegeben (kein gültiger BCP-47-Tag); `hyphens: auto`
  wirkt deshalb nicht. Korrektur gehört zur App-Shell (UI7).
- Positionstabellen und Dashboard-Tabellen nutzen nicht `list/list.phtml` und behalten ihre
  Regeln; sie profitieren nur vom Scrollen statt Abschneiden in `.dw-table-wrap`. Strukturelle
  Verdichtung der Positionen gehört zu UI9.
- Die mobile Darstellung bleibt eine scrollende Tabelle (keine Kartenansicht); Spaltenkopf und
  Wert bleiben für Tastatur und Screenreader in der Tabellenstruktur verknüpft.
- Legacy-Löschbuttons der Admin-Listen (UI3-Ausnahme) unverändert.
- Der Listenfooter zeigt Datensatzzahl und Summen am Tabellenende; er wiederholt die Pagination
  nicht und bleibt unverändert. Die Indexübernahme-Frage bleibt UI8.
