# Lageraktionen im bestehenden Button-System

Stand: 22.11.2026, lokaler Ausgangsstand `cf452d9d`. Die reale Aufrufkette ist
StockController → ToolbarStock (aktuell und historisch) sowie LedgerController →
ToolbarMovements (Index und Search mit Indexkontext). Es existiert kein eigener
MovementsController. Bestehende Button-/Toolbarhelper und DEEC_Form reichen aus.

Nur zwei produktive Dateien ändern sich: zusätzliche Präsentationsmetadaten in
`application/modules/items/forms/ToolbarStock.php` und `ToolbarMovements.php`.
Exakte Klassen-, Modul-, Controller- und Index/Search-Indexprüfungen verhindern
Vererbung in andere Laufzeitkontexte. Keine neue Aktion oder Berechtigung.

| Bestehendes Feld | Bestehender Ablauf | Vorhandenes SVG |
| --- | --- | --- |
| Stock ledger | items/ledger/add | add |
| Stock incoming | items/stockplanning/add/type/incoming | add |
| Stock reservation | items/stockplanning/add/type/reservation | add |
| Stock planning | items/ledger/index | view |
| Movements receipt | items/ledger/add/type/inflow/reason/receipt | add |
| Movements delivery | items/ledger/add/type/outflow/reason/delivery | add |
| Movements correction | items/ledger/add/type/inflow/reason/correction | add |
| Movements incoming / reservation | items/stockplanning/add/type/incoming bzw. reservation | add |
| Movements clear | bestehendes Keyword-Clear, rel=keyword | clear → close |

Die vorhandenen übersetzten Aktionsnamen bleiben sichtbar. Clear übernimmt den
vorhandenen übersetzten CLEAR-Namen und bleibt icon-only. Alle nativen Attribute,
Eventklassen, data-route-module/controller/type/reason, sonstige data-Attribute,
rel, onclick, href und Formularwerte bleiben erhalten. Keine CSS-/JS-/Helper-
Umstellung, keine neue Grafik. Geerbte Filter/Reset beider Leisten, Stock-Clear,
Export, Inline-, Stockplanning-, Buchungs-, Positions-/Set- und Fremdbereiche
bleiben unverändert.

Historische Stockansichten behalten ihre bisherigen Aktionen und entfernen
weiterhin nur die beiden Verfügbarkeitsfilter. Es wird keine zusätzliche
Schreibsperre erfunden oder bestehende aufgehoben. Readonly-Formulare behalten
Disabled; Rollen mit Leserecht behalten exakt ihre bisherigen sichtbaren Aktionen.

## Tatsächlich ausgeführt

| Prüfung | Ergebnis |
| --- | --- |
| `php tests/ui/stock-buttons.php` | 8.956 Metadaten-/Attribut-/Rechte-/Readonly-/History-/Scopeprüfungen bestanden. Negative Unterklassen dienen als bisheriger Metadatenvergleich. |
| `python3 -B tests/ui/stock-buttons.py` | 618 Prüfungen bestanden: originale Stock-/Ledgercontroller, Routing, Views, Layout und reale HTTP-AJAX-Suche mit ausschließlich synthetischem SELECT-Adapter. DE/EN × 320/390/1280, aktuelle/historische Lageransichten, jede Ziel-URL mit Typ/Grund/Artikel-/Lagerparametern, Filter/Reset/Clear, Suchrefresh, unveränderte Auswahl und native Attribute. |
| Derselbe Chromiumlauf | Vergleich gegen die bisherigen Originalformulare aus cf452d9d; unveränderte Aktionsanzahl/Attribute/Texte und keine Layoutverschlechterung. Vorhandene Symbolbank genau einmal, geometrisch aufgelöste und durch Screenshotpixel nachgewiesene Add/View/Close-SVGs, dekorative Icons, verständliche Namen, Touchgrößen und sichtbarer Tastaturfokus. |
| `python3 -B tests/items/stock-movements-db.py` | Bestehende Bewegungs-/Filter-/Sortierungs-/Pagination-/Mandanten-/Routenregression auf separater wegwerfbarer MariaDB bestanden. |
| `php tests/items/stock-summary.php`, `stock-planning.php` | Bestehende Bestands-, Historien-, Bewertungs-, AJAX-, Übersetzungs-, Planungs-, Mengen- und Lagergrenzen bestanden. |
| `php tests/ui/toolbar-buttons.php` | 165 Foundation- und 2.451 Toolbar-/Layout-/SVG-/Rechte-/Readonly-/Ausschlussprüfungen bestanden. |
| `php tests/ui/standard-area-buttons.php` | 8.108 unveränderte B18-Metadaten-/Attribut-/Rechtefälle bestanden. |
| PHP-Lint, Python-AST, Diff-Whitespace | Alle sechs geänderten/neuen PHP-Dateien und der neue Pythonrunner bestanden. |

Die UI-Fixture erlaubt nur die zusätzlichen Stock-/Ledger-Index-/Searchrouten.
Alle Datenbankverbindungen und Geschäftsschreibvorgänge bleiben gesperrt.
Navigationen werden vor dem Laden der Addabläufe aufgezeichnet, nicht ausgeführt;
Suchrequests laufen durch Originalcontroller/Plugin/Renderer auf Memorydaten.
Die bestehende separate Datenbankregression verwendet nur synthetische Daten auf
einem privaten temporären Server. Keine Produktion oder Providerkonfiguration.
Screenshots/Logs liegen lokal unter `/tmp/dewawi-stock-buttons`; eine englische
390-px-Bewegungsansicht wurde zusätzlich visuell angesehen.

## Inventur und Grenzen

`button-inventory.php` erfasst jetzt auch die zwei tatsächlichen Lagergruppen;
`button-inventory.py --remaining --json` erzeugt den aktualisierten
[Quellenanhang](button-remaining-inventory.md). Die [Gesamtinventur](button-system-inventory.md)
enthält den neuen Stand und bewahrt B18 als historischen Vergleich.

76 eindeutige SVG-Klasse/Feld-Schlüssel / 138 Controller/Feld-Zuordnungen / 19
Gruppen, zuvor 66/128/17. Der beauftragte Zuwachs sind zehn Felder. Davon lassen
sich vier Stockaktionen und Movement-Clear direkt fünf literalen Stellen
zuordnen; fünf Bewegungsaktionen entstehen über dieselbe dynamische
addMovementAction-Konfiguration. Insgesamt unverändert 246 literale Formstellen
(237 Button / 9 Submit), jetzt 71 mit mindestens einem erfassten SVG-Kontext und
175 ohne. 1.127 eigene gescannte Quelldateien, 169 lexikalische HTML-Buttonanfänge,
86 Buttonlinks, 23 alte Helperaufrufe und 13 ZF1-Konstruktoren. Keiner dieser Werte
ist eine produktive Buttonzahl oder eine globale Vollständigkeitsquote.

Keine Bestands-/Buchungs-/Reservierungs-/Preisregel-/Rechte-/Transaktionsänderung.
Kein SQL-Nacharbeitsbedarf. Reale Touchgeräte, Safari/Firefox und Screenreader
wurden in diesem begrenzten Block nicht erneut abgenommen; bestehende fremde
Layout-/Breadcrumb-/technische Filterchipnamen sind kein neuer Fixumfang.
Keine zusätzliche fachliche Entscheidung erforderlich. Kein Push, Deployment,
Versionswechsel oder produktiver Datenzugriff.
