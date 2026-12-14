# UI6 – Angebotsüberwachung in der Angebotsliste

Stand: 14.12.2026. Fortsetzung von UI2 (Tokens), UI3 (Buttons) und UI5 (Listentabellen).
Geändert wurde nur die Darstellung der Überwachungsspalte, also `Sales_Model_List_Quotes::renderMonitoringCell()`,
die zugehörigen CSS-Regeln in `css/ui.css`, Übersetzungen und zwei Filterbeschriftungen.
Unverändert sind: Zustandsberechnung und Priorität (`Sales_Service_QuoteMonitoring`), Filter-SQL, Routen,
Linkparameter, Aufgaben- und Rückmeldungsabläufe, Belegerzeugung und Datenbank.

## Ausgangsprobleme

- Jede Teilinformation stand als eigener Block untereinander, darunter mehrere Badges je Zelle.
  Insgesamt waren es 33 Badges in 25 Zeilen, im Median 8 Textzeilen je Zelle, maximal 15.
- Gleiche Aussagen erschienen doppelt, zum Beispiel „Nachfassen überfällig“ (Badge) und „**Nachfassen**“ (Handlung),
  „Wiedervorlage überfällig“ und „Nachfassen“, „Folgebeleg Entwurf“ und „Prüfen“ oder „Versendet: …“ und „Versand vor N Tagen“.
- Kundenrückmeldungen zeigten zuerst das allgemeine „Rückmeldung erhalten“.
  Die konkrete Antwort folgte darunter, in der Formulierung des Kundenformulars.
- Badges brechen nicht um. Das längste Badge, „Nachfassen noch nicht fällig“, legte die Spalte auf 191 px fest.
  Bei 1280 px passte die Angebotsliste deshalb nicht mehr in die Karte und musste horizontal scrollen.
- Im Englischen waren Wiedervorlage-Aufgabe und automatisches Nachfassen nicht unterscheidbar:
  beide hießen „Follow-up overdue“.

## Informationshierarchie der Zelle

1. **Status:** genau ein Badge mit dem wichtigsten aktuellen Zustand, daneben das zugehörige Datum.
   Das Datum ist der Nachfasstermin, die Aufgabenfälligkeit oder bei „Versendet“ das Versanddatum.
2. **Nächster Schritt** (fett), nur wenn er nicht schon im Badge steht.
   Das betrifft Kundenrückmeldungen: Vertriebsschritt prüfen, Kontakt aufnehmen, Ablehnung prüfen, Wiedervorlage prüfen.
3. **Details:** Aufgabe (Titel als Link, Zuständige Person), Grund und Auszug der Kundennachricht oder Folgebelege als Links.
4. **Weitere Fakten** (gedämpft, kleiner):
   - Nachfassen oder Aufgabe, wenn sie nicht der Status sind;
   - die konkrete Rückmeldung;
   - eine weitere offene Anfrage;
   - der Versand.
5. **Links:** Rückmeldung anfordern, Antwort ansehen, Wiedervorlage erstellen. Es gelten dieselben Bedingungen wie bisher.

Badgefarben (UI2-Tokens):

| Farbe | Bedeutung |
| --- | --- |
| Neutral | Entwurf, Storniert, ohne Termin |
| Info | wartet, nicht fällig |
| Warnung | heute fällig oder zu prüfen |
| Rot | überfällig |
| Grün | weitergeführt, Kunde interessiert |

Die Bedeutung steht immer auch im Text. Weitere Informationen erscheinen als Text, ohne zusätzliche Badges.
Der Belegstatus bleibt in seiner eigenen Spalte.

## Zustandsmatrix

Die Zustände und ihre Priorität kommen unverändert aus dem Service. Die Tabelle beschreibt nur die Darstellung.

| Service-Zustand | Fall | Badge (DE) | Farbe | Weiter angezeigt | Links |
| --- | --- | --- | --- | --- | --- |
| `draft` | ohne Angebotsnummer | Entwurf | neutral | – | – |
| `cancelled` | storniert | Storniert | neutral | – | – |
| `not_sent` | kein erfolgreicher Versand | Versand prüfen | Warnung | Nicht über DEWAWI versendet · N Tage offen | Wiedervorlage erstellen* |
| `sent` | Nachfassen noch nicht fällig | Versendet + Versanddatum | Info | Nachfasstermin | Rückmeldung anfordern, Wiedervorlage erstellen |
| `sent` | Nachfassen heute | Heute nachfassen + Nachfasstermin | Warnung | Versanddatum | wie oben |
| `sent` | Nachfassen überfällig | Nachfassen überfällig + Nachfasstermin | rot | Versanddatum | wie oben |
| `feedback_open` | nicht fällig | Rückmeldung offen + Nachfasstermin | Info | Versanddatum | wie oben |
| `feedback_open` | heute/überfällig | Heute nachfassen / Nachfassen überfällig | Warnung/rot | Rückmeldung offen · Versanddatum | wie oben |
| `scheduled` | Aufgabe zukünftig | Wiedervorlage geplant + Fällig | Info | Aufgabe, Zuständig, Versand | Aufgabe |
| `scheduled` | Aufgabe ohne Datum | Wiedervorlage ohne Termin | neutral | Aufgabe, Zuständig, Versand | Aufgabe |
| `scheduled_due` | Aufgabe heute | Wiedervorlage heute + Fällig | Warnung | wie oben | Aufgabe |
| `scheduled_due` | Aufgabe überfällig | Wiedervorlage überfällig + Fällig | rot | wie oben | Aufgabe |
| `feedback_response` | interessiert | Kunde interessiert | grün | **Nächsten Vertriebsschritt prüfen**, Nachricht | Antwort ansehen |
| `feedback_response` | Rückfrage | Rückfrage des Kunden | Warnung | **Kontakt aufnehmen**, Nachricht | Antwort ansehen |
| `feedback_response` | entscheidet noch | Kunde entscheidet noch | Info | Nachricht | Antwort ansehen |
| `feedback_response` | entscheidet noch, Aufgabe fällig | Kunde entscheidet noch | Warnung | **Wiedervorlage prüfen**, Aufgabe mit Fälligkeit | Antwort ansehen, Aufgabe |
| `feedback_response` | abgelehnt | Kunde lehnt ab | Warnung | **Ablehnung prüfen**, Grund, Nachricht | Antwort ansehen |
| `followup_draft` | Folgebeleg ohne Nummer | Folgebeleg prüfen | Warnung | Folgebelege; Nachfassen, Aufgabe und Rückmeldung als Fakten | Folgebeleg; Rückmeldung anfordern/Wiedervorlage bei Nachfasstermin |
| `continued` | Folgebeleg mit Nummer | Weitergeführt | grün | alle Folgebelege; offene Aufgabe („Offene Aufgabe: überfällig“); Rückmeldung | Folgebelege, Aufgabe, Antwort ansehen |

\* nur mit Kontakt oder Nachfasstermin, wie bisher.

Kombinationen:

- Eine weitere offene Anfrage nach einer erhaltenen Antwort erscheint als „Rückmeldung offen“.
- Eine Aufgabe bei einer Rückmeldung erscheint als Fakt mit Fälligkeit.
- Ein Nachfasstermin bei einem Folgebeleg-Entwurf erscheint als Fakt.
- Nachrichten werden serverseitig auf 80 Zeichen gekürzt und höchstens zweizeilig angezeigt.
  Die vollständige Nachricht steht in der Rückmeldungshistorie („Antwort ansehen“).
- Aufgabentitel werden höchstens zweizeilig angezeigt; der vollständige Titel ist in der Aufgabe erreichbar.
- Der Text „Versand vor N Tagen“ entfällt, weil das Versanddatum angezeigt wird.

## Filter

Filtersemantik und SQL sind unverändert. Zwei Beschriftungen beschreiben jetzt, was der Filter tatsächlich liefert:

- `action_required`: bisher „Handlungsbedarf“, jetzt „Offen, nicht weitergeführt“.
  Der Filter liefert alle aktiven, nicht weitergeführten Angebote, auch nicht fällige.
- `follow_up`: bisher „Nachfassen“, jetzt „Versendet“.
  Der Filter liefert genau den Zustand `sent`: versendet, ohne Rückmeldung, Aufgabe oder Folgebeleg.

Die alten Schlüssel bleiben im Katalog.

## Messung vorher/nachher

`tests/ui/quote-monitoring.py` rendert die echte Angebotsliste über das schreibgeschützte Fixture.
Die Daten kommen aus `fixture_data=dense` (UI5) plus `fixture_monitoring=1`:
25 Szenarien in `tests/ui/fixtures/quote-monitoring.php`, Datumsangaben relativ zum Tag.
Gemessen wurde in DE/EN bei 320, 390, 768, 1280 und 1440 px.
„Vorher“ ist der unveränderte HEAD mit identischen Daten und Skripten.

Pfeile zeigen vorher → nachher, DE:

| Breite | Zelle Median (px) | Zelle max. (px) | Zeilen Median | Zeilenhöhe Median (px) | 25 Angebote (px) | sichtbar | Spaltenbreite (px) | Tabelle scrollt |
| --- | --- | --- | --- | --- | --- | --- | --- | --- |
| 320/390 | 156 → **105** | 298 → **228** | 8 → **5** | 169 → **156** | 4462 → **3794** | 4/5 → 4/5 | 191 → 204 | ja → ja |
| 768 | 156 → **105** | 298 → **228** | 8 → **5** | 169 → **156** | 4462 → **3794** | 6 → **7** | 191 → 204 | ja → ja |
| 1280 | 156 → **126** | 298 → 298 | 8 → **6** | 239 → 239 | 5663 → **5501** | 4 → 4 | 191 → 160 | **ja → nein** |
| 1440 | 156 → **120** | 298 → **246** | 8 → **6** | 193 → **174** | 5002 → **4495** | 5 → 5 | 208 → 187 | nein → nein |

Bei EN sinkt der Median der Zellhöhe bei allen Breiten von 142–161 auf 105–122 px.
Die Zeilenhöhe sinkt von 169–220 auf 145–183 px.
Für 25 Angebote braucht die Tabelle 4602 → 3788 px (mobil), 5476 → 4862 px (1280) und 4404 → 3990 px (1440).
Sichtbar sind 5 statt 4 Angebote bei 1280 px und 6 statt 5 bei 1440 px.
Die Zahl der Badges sinkt in beiden Sprachen von 33 auf 25, also auf eins je Zeile.

Bei 1280 px (DE) bestimmen die schmalen Titel- und Kundenspalten die Zeilenhöhe; das ist das UI5-Layout.
Ab 1024 px bekommt die Überwachungsspalte 14 % der Breite, aber nur aus Platz, den die anderen Spalten frei lassen.
Eine Mindestbreite gibt es dort nicht. So passt die Tabelle weiter in die Karte, auch mit den langen Belegnummern
der UI5-Daten. Eine feste Mindestbreite von 9 rem ließ diese Liste bei 1280 px horizontal scrollen (1213 > 1173 px).
Unter 1024 px scrollt die Tabelle ohnehin. Dort hat die Spalte 12 rem Mindestbreite;
die Tabelle wird dadurch 16 px breiter, die Zellen aber ein Drittel niedriger.

Screenshots liegen in `/home/ai-dev/dewawi-ui6-screenshots/`:

- `before/`, `after/`: je Sprache und Breite;
- `*-table.png`: ganze Tabelle bei 390 und 1280 px;
- `compare/`: vorher und nachher nebeneinander.

## Tests

- `php tests/sales/quote-monitoring.php`:
  - Die fachlichen Prüfungen sind unverändert.
  - Fünf Darstellungsprüfungen erwarten statt „Rückmeldung erhalten“ jetzt die konkrete Rückmeldung.
    Das ist strenger als vorher.
  - Neu ist die Darstellungsmatrix: 19 Fälle mit genau einem Status-Badge und dessen Farbe.
    Sie prüft auch, dass Handlungen nicht wiederholt werden, dass alle Links erhalten bleiben und Texte maskiert sind.
- `python3 -B tests/ui/quote-monitoring.py [--baseline before/ui6-summary.json]` prüft im Browser (1712 Prüfungen):
  - Status und Links aller 25 Szenarien in DE/EN bei 5 Breiten;
  - keine Seitenüberläufe, keine unerreichbaren Aktionen;
  - Tastaturreihenfolge und sichtbaren Fokus der Überwachungslinks;
  - Filterbeschriftungen;
  - AJAX-Aktualisierung nach Filter- und Seitenwechsel;
  - mit `--baseline`: Kompaktheit gegenüber dem Ausgangsstand.
