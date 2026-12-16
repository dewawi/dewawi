# Produktauslegung: Preise, Optionen und Angebotsprozess

Dieses Dokument beschreibt, wie Preise und Ausstattungsoptionen der ausgelegten Maschinen mit den vorhandenen DEWAWI-Strukturen gepflegt und angeboten werden. Es gilt herstellerneutral für jede Auslegungsmethode, deren Ergebnis ein Artikel ist (z. B. die [Kaltwassersatz-Auslegung](bergcold-inquiry.md)).

## Grundpreise

### Vorhandene Preisstrukturen

| Struktur | Verwendung im Angebot |
| --- | --- |
| `item.price` mit `item.currency` | Grundpreis. Eine Artikelposition übernimmt ihn beim regulären Hinzufügen (`DEEC_Controller_PositionAction`) und beim Angebotsentwurf aus einer Auslegung unverändert. Die Positionswährung ist die Artikelwährung, ersatzweise die Dokumentwährung. |
| `item.specialprice` | Shop-Sonderpreis. In regulären Angeboten wird er nicht übernommen; ein Angebotsentwurf aus einer öffentlichen Auslegung übernimmt den dort angezeigten Preis (siehe unten). |
| `item.taxid` → `taxrate` | Steuersatz der Position; die Steuerbeträge berechnet der vorhandene `Calculate`-Helper. |
| Preisregeln (`DEEC_PriceRule`, `pricerule`, Positions-Preisregeln, `pricerulemaster`) | Kunden-, Kategorie-, Hersteller- und Artikeltyp-Rabatte werden wie bei jedem anderen Angebot an der Position angewendet. Es gibt keine separate Preisberechnung für Auslegungen. |
| `itemopt.price` | Optionspreis, siehe [Ausstattungsoptionen](#ausstattungsoptionen). |

### Öffentliche Preise der Produktauslegung

Die Preisanzeige wird in der Auslegungskonfiguration über das Ausgabefeld „Preis“ ein- oder ausgeschaltet. Bei eingeschalteter Anzeige gilt für jede empfohlene Maschine (`Shops_Service_InquirySelection::publicPrice`, herstellerneutral):

| Artikeldaten | Anzeige |
| --- | --- |
| `price` positiv, aktive Währung des Artikeleigentümers, `specialprice` positiv und kleiner als `price` | hervorgehobener Angebotspreis (Sonderpreis), kleiner durchgestrichener Listenpreis, Preisvorteil in Prozent |
| `price` positiv, Währung aktiv, kein gültiger Sonderpreis (leer, 0, negativ, gleich oder höher als `price`) | Listenpreis |
| `price` leer, 0 oder negativ, Währung leer, ungültig oder nicht beim Artikeleigentümer aktiv | „Preis auf Anfrage“ |

- Der Preisvorteil ergibt sich ausschließlich aus den gepflegten Preisen: `(price − specialprice) / price`, auf 0,1 % **abgerundet**, damit er nie höher ausgewiesen wird als tatsächlich. Ein fester Rabattsatz ist nirgends hinterlegt. Bei der Excel-Pflege mit `specialprice = 90 % von price` ergibt sich so z. B. 10 %.
- Alle Preise sind unverbindliche Nettopreise; unter den Ergebnissen steht der Hinweis auf Umsatzsteuer, zusätzliche Ausstattung und gegebenenfalls Versand. Einstandspreise (`cost`), Margen, Preisregeln und Kundenkonditionen werden öffentlich nie verwendet oder angezeigt.
- Listenpreis, Sonderpreis, Vorteil und Währung gehören zur Modellwahl. Ändert sich einer dieser Werte nach der Auswahl, lehnt die serverseitige Prüfung die alte Wahl ab und zeigt die aktuellen Empfehlungen; alle übrigen Formularangaben bleiben erhalten.
- Der gespeicherte Auslegungsnachweis enthält unter `commercial.public_price` genau den angezeigten Preis (`list_price`, `special_price`, `price`, `currency`, `discount_percent`; `null` für „Preis auf Anfrage“). Fehlt der Schlüssel, war die Preisanzeige ausgeschaltet. Anfrageübersicht, Eingangsbestätigung und interne Benachrichtigung zeigen nur einen so dokumentierten Preis („Angezeigter Preis (netto)“).

### Angebotsentwurf aus einer öffentlichen Auslegung

- Ist ein Preis dokumentiert, wird er als Positionspreis übernommen (bei gültigem Sonderpreis also der Sonderpreis) und in den internen Notizen festgehalten. Es werden keine weiteren Preisregeln oder Rabatte angelegt; der Sonderpreis wird so nicht unbeabsichtigt mit anderen Rabatten kombiniert. Mitarbeiter können die Position wie jede andere bearbeiten.
- Weicht der aktuelle öffentliche Preis des Artikels vom dokumentierten ab, steht der aktuelle Preis zusätzlich in den Notizen und der Entwurf meldet „Preis prüfen“ (`price_changed`). Der dokumentierte Preis bleibt Ausgangspunkt; nichts wird still umgerechnet.
- Ohne dokumentierten Preis (Anzeige ausgeschaltet, „Preis auf Anfrage“ oder ältere Anfragen) gilt unverändert der Grundpreis des Artikels wie bei jeder Artikelposition. Interne Auslegungen und reguläre Angebote sind nicht betroffen; bestehende Anfragen und Angebote werden nicht verändert.
- **Gewählte Ausstattung:** Jede gewählte Option wird wie bei „Option hinzufügen“ als Unterposition der Maschine angelegt (Artikelnummer, Bezeichnung, Beschreibung und Einheit der Option, Steuersatz und Währung der Maschine, Menge 1). Bepreiste Optionen erhalten den dokumentierten Preis, Optionen auf Anfrage den Preis 0; die Abschlussprüfung verlangt dann einen Preis. Serienausstattung und Bestandteile eines gewählten Pakets werden nicht als Position angelegt; das PDF führt übernommene Optionen nicht mehr unter „Optionale Ausstattung“. Weicht der aktuelle Optionspreis ab, bleibt der dokumentierte Preis Ausgangspunkt und die Notizen nennen beide Preise (`price_changed`). Nicht mehr verfügbare Optionen bleiben als offene Position ohne Preis und werden notiert (`equipment_unavailable`). Gruppen, deren Auswahl der Kunde dem Anbieter überlassen hat, stehen in den Notizen; nach dem Erstellen erscheint „Ausstattung prüfen“ (`equipment_review`). Die Ausstattungsübersicht der Anfrage steht ebenfalls in den Notizen, nicht in der technischen Positionsbeschreibung.
- **Ältere Anfragen nach einer Katalogänderung:** Jede dokumentierte Wahl wird bei der Übernahme mit dem heutigen Angebot des Artikels verglichen (gepflegte Optionen des Artikelmandanten und die aktuellen Regeln des Formulars). Zuerst zählt dieselbe Identität (Gruppe und Code). Hat eine Option nur die Gruppe gewechselt, wird sie fortgeführt, wenn ihr Code beim selben Artikel eindeutig ist und sie an keinen anderen Artikel gebunden ist. Titelähnlichkeit oder eine wiederverwendete Zeilen-ID genügen nie. Unverändert übernommen wird nur bei gleicher Einheit, gleicher technischer Zuordnung, gleichem Paketinhalt und heutiger Verfügbarkeit; der dokumentierte Preis bleibt Ausgangspunkt. Hat die Option heute einen anderen Titel, trägt die Position Titel und Text von heute; der damals gewählte Titel mit Preis steht in den internen Notizen. Eine damals auf Anfrage geführte Leistung bleibt bei 0, ein heute gepflegter Preis steht nur als Vorschlag in den Notizen. Weicht etwas ab (Inhalt, Einheit, technische Zuordnung, mehrdeutiger Code, nicht mehr verfügbar), entsteht eine offene Unterposition ohne Preis mit dem Code des Wunsches. Ihre Beschreibung nennt nur den angefragten Inhalt. Die internen Notizen nennen getrennt „Angefragt: …“ mit damaligem Titel, Preis und Inhalt und „Heute: …“ mit dem heutigen Stand sowie den Grund. Damalige Titel, Preise und Abweichungen sind interne Vertriebsinformationen und stehen nie in einem Positionstext, der auch ohne Preise (`pdfshowprices = 0`) gedruckt wird. Die Abschlussprüfung blockiert, bis ein Preis bewusst eingetragen oder die Position ersetzt oder entfernt wird. Das gilt auch, wenn der Artikel gar keine Optionen mehr hat; freie Texte und bewusst kostenlose Positionen anderer Artikel bleiben unberührt. Gespeicherte Anfragen und vorhandene Angebote werden nicht verändert; eine wiederholte Übernahme öffnet den bestehenden Entwurf.

### Fehlender Preis gegenüber einer bewusst kostenlosen Position

- **Fehlender Preis:** Die Position stellt den Artikel selbst dar (gleiche Artikel-ID und Artikelnummer), hat den Einzelpreis 0, und der Artikel hat keinen positiven Grundpreis (`NULL` oder 0). Die Abschlussprüfung (`DEEC_Document_FinalizeValidator`) nennt diese Position einzeln mit „Für den Artikel ist kein Preis gepflegt“.
- **Option ohne gültigen Preis:** Eine übernommene Option mit Preis 0, deren gepflegter Optionspreis „auf Anfrage“ (-1), leer oder negativ ist, gilt ebenfalls als fehlender Preis. Eine ausdrücklich mit 0 gepflegte Option (Serienausstattung) bleibt kostenlos möglich.
- **Bewusst kostenlose Position:** Der Artikel hat einen Grundpreis, aber an der Position wurde 0 eingetragen. Freie Positionen ohne Artikel verhalten sich genauso. Es bleibt beim bisherigen gesammelten Hinweis „Einzelpreis 0“; der Abschluss ist möglich.
- **Angebot aus einer Auslegung:** Ist das Angebot mit einer Anfrage/Auslegung verknüpft (`shopinquirydata.quoteid`), wird ein fehlender Preis zum Fehler „Für den ausgelegten Artikel ist kein Preis gepflegt“. Das Angebot lässt sich erst nach Eintrag eines Preises abschließen und damit als PDF erzeugen oder versenden. Ein ausgelegter Hauptartikel wird so nie versehentlich kostenlos angeboten.
- Reguläre Angebote ohne Auslegung werden durch einen fehlenden Artikelpreis nicht blockiert; sie erhalten nur den positionsbezogenen Hinweis. Einkaufsdokumente werden nicht geprüft, weil der Artikelgrundpreis ein Verkaufspreis ist.
- Der Angebotsentwurf aus der Auslegung schreibt bei fehlendem Preis zusätzlich eine interne Notiz und zeigt nach dem Erstellen „Preis prüfen“.

### Grundpreise der Maschinen pflegen oder importieren

Es werden keine Preise erzeugt oder geschätzt. Für die Grundpreise der Maschinen (z. B. 45 Modelle) gibt es drei vorhandene Wege:

1. **Einzeln im Artikel** (Artikel → Preis, Währung, Steuersatz). Bei wenigen Änderungen ist das am einfachsten.
2. **Excel-Import mit Vorschau (empfohlen für viele Artikel):** Artikel → Import → Excel. Nach dem Hochladen zeigt die Vorschau, wie viele Artikel neu angelegt und wie viele aktualisiert werden. Erst danach wird bestätigt. Die Bestätigung ist an genau diese Datei und den geprüften Datenstand gebunden. Bei einer reinen Preisaktualisierung muss die Vorschau „0 neue Artikel“ zeigen; sonst ist eine Artikelnummer falsch.
3. **CSV-Import** (Artikel → Import, Trennzeichen Komma oder Semikolon). Er wird vollständig in einer Transaktion ausgeführt; bei einem Fehler wird nichts gespeichert und ein Fehlerbericht angezeigt. Ein Vorschauschritt fehlt: Eine unbekannte Artikelnummer legt einen neuen Artikel an. Deshalb sollte die Artikelnummernliste vorher über den Artikelexport erzeugt werden.

**Eindeutige Identität:** `sku` (Artikelnummer), eindeutig je Mandant. Nur die in der Datei enthaltenen Spalten werden geändert; Titel, Beschreibungen, Attribute, Bilder und Auslegungsdaten bleiben unverändert.

**Spalten für einen reinen Preisimport:**

| Spalte | Pflicht | Inhalt |
| --- | --- | --- |
| `sku` | ja | vorhandene Artikelnummer der Maschine |
| `price` | ja | Netto-Grundpreis mit Punkt als Dezimaltrennzeichen, höchstens 4 Nachkommastellen, z. B. `12345.50` |
| `currency` | empfohlen | aktive Währung des Mandanten als Code, z. B. `EUR` |
| `taxid` oder `tax` | optional | ID oder Satz eines vorhandenen Steuersatzes, z. B. `tax` = `19` |
| `cost` | optional | Einstandspreis für die Margenberechnung |
| `dewawidiscount` | optional | prozentualer Abschlag auf `price` beim Import (0–100) |

Aufbau (Semikolon; Artikelnummern und Preise sind Platzhalter, keine Vorschlagswerte):

```csv
sku;price;currency;tax
<Artikelnummer 1>;<Nettopreis>;EUR;19
<Artikelnummer 2>;<Nettopreis>;EUR;19
```

Ein leerer Preis ist kein Nullpreis: Die Maschine bleibt „Preis auf Anfrage“, und ihr Angebot ist bis zur Preispflege gesperrt. Ein bewusst kostenloser Artikel ist bei Maschinen nicht vorgesehen.

## Ausstattungsoptionen

### Vorhandene Struktur

Optionen sind je Maschine als Optionsgruppen (`itemoptset`, z. B. „Hydraulik“, „Schallschutz“, „Ventilatoren“, „Kommunikation“, „Frostschutz“) und Optionen (`itemopt`: Artikelnummer, Bezeichnung, Beschreibung, Preis) gepflegt. Diese Struktur gilt für alle Dokumente. Der Preis einer Option legt ihren Zustand fest:

| `itemopt.price` | Zustand | Angebot (PDF) | Positionsbearbeitung |
| --- | --- | --- | --- |
| leer oder 0 | im Lieferumfang enthalten | „Eigenschaften und bereits inkludierte Ausstattung“ | „bereits enthalten“, nicht hinzufügbar |
| > 0 | optional, bepreist | „Optionale Ausstattung“ mit Preis | Preis, hinzufügbar |
| -1 | optional, Preis auf Anfrage bzw. noch auszulegen | „auf Anfrage“ | „auf Anfrage“, hinzufügbar mit Preis 0, der vor dem Abschluss gepflegt werden muss |
| -2 | nicht verfügbar / nicht kompatibel | „nicht verfügbar“ | „nicht verfügbar“, nicht hinzufügbar |
| als Unterposition übernommen | vom Kunden gewünscht | erscheint als Position mit Preis in Summen und Steuer; die gleiche Option verschwindet aus der optionalen Liste | „Als Position übernommen“ |

- Nicht übernommene Optionen sind keine Dokumentpositionen. Sie gehen nicht in Zwischensumme, Steuer, Gesamtsumme oder Auftragsübernahme ein; der PDF-Renderer listet sie nur getrennt unter der Hauptposition (`tests/documents/position-sets-pdf.php` prüft Summen, Reihenfolge, Ausschluss übernommener Optionen und die Zustände).
- Eine gewünschte Option wird in der Positionsbearbeitung über „Option hinzufügen“ als Unterposition der Maschine übernommen. Damit gelten Preisregeln, Steuer, Summen, PDF und Auftragsübernahme wie für jede andere Position. Bereits erzeugte Dokumente werden nicht neu berechnet.
- Eine übernommene Option „auf Anfrage“ erhält Preis 0 statt des internen Kennwerts -1. Die Abschlussprüfung meldet sie wie einen fehlenden Artikelpreis; bei einem Angebot aus einer Auslegung blockiert sie den Abschluss, bis ein Preis eingetragen ist. Eine nicht verfügbare Option (-2) kann nicht übernommen werden.
- Die Darstellung im Angebot ist über die vorhandene Einstellung „Optionen anzeigen“ (`pdfshowoptions`) steuerbar; für Angebote ist sie standardmäßig aktiv.
- Die interne Auslegungsansicht zeigt beim gewählten Modell, ob für den Artikel Optionen gepflegt sind. Fehlt die Zuordnung, wird das intern als Hinweis angezeigt, nicht öffentlich.

### Öffentliche Ausstattungswahl

Nach der Modellwahl kann die öffentliche Produktauslegung die gepflegten Optionsgruppen des gewählten Artikels zeigen (Konfiguration und Prüfungen in [product-selection.md](product-selection.md#public-equipment-choice)). Öffentlich gilt nur ein ausdrücklich gepflegter Preis 0 als Serienausstattung; ein leerer Preis wird als „auf Anfrage“ gezeigt, damit fehlende Preise nicht als kostenlos erscheinen. Optionen auf Anfrage sind wählbar und blockieren das Absenden nicht. Die laufende Summe ist der angezeigte Maschinenpreis zuzüglich der gepflegten Optionspreise, ohne zusätzlichen Rabatt auf Optionen; bei offenen Positionen heißt sie „Zwischensumme netto – weitere Ausstattung auf Anfrage“.

Beispiel für ein Formular mit Schritten Anforderungen, Modell, Ausstattung und Kontakt:

```json
"equipment": {"step": "ausstattung", "field": "ausstattung",
  "hints": [{"field": "pumpe", "values": ["ja"], "groups": ["Hydraulik"]}]}
```

Alternativen (`one_of`) und Pakete (`includes`) werden nur eingetragen, wenn sie vom Hersteller belegt sind; ohne Regel gelten Kombinationen als technisch zu prüfen.

### Noch nicht abgebildete Zustände

„Erforderlich“ (Pflichtoption, die abhängig von den Betriebsbedingungen in die Maschine aufgenommen werden muss, z. B. Frostschutz bei Glykolbetrieb) hat keine Datenstruktur; die öffentliche Ausstattungswahl hebt passende Gruppen nur hervor. Kompatibilitätsregeln zwischen Optionen können nur als ausdrückliche Alternativen oder Pakete im Formular gepflegt werden. Bis dahin entscheiden Mitarbeiter darüber bei der Angebotsprüfung. Eine spätere Umsetzung braucht je Option eine geprüfte Bedingung (Medium, Temperaturbereich, Förderhöhe) und eine Ausschlussgruppe. Sie darf nur mit Herstellerangaben gepflegt werden und gehört zur Auslegungsmethode, nicht in die allgemeine Optionsliste.

### Optionen für viele Maschinen pflegen

Die vorhandenen Importwege für Optionen sind:

- **Excel-Import mit Vorschau** (Arbeitsblatt für Optionen zusammen mit oder ohne Artikelblatt). Die Vorschau zeigt neue, aktualisierte und entfernte Optionen und Optionsgruppen. Erst danach wird bestätigt.
- **CSV-Import für Optionen:** Pflichtspalten `parentsku` (Artikelnummer der Maschine) und `title`. Optional sind `set` (Gruppenname), `sku`, `description`, `price` (Zustände wie oben), `currency`, `uom`, `taxrate`, `manufacturerid` und `manufacturersku`.
- **Identität:** Maschine über `parentsku`, Option innerhalb der Maschine über Gruppe und `sku` (ohne `sku` über Gruppe und Titel).
- **Ersetzen je Maschine:** Für jede Maschine in der Datei gilt deren Optionsliste vollständig. Nicht mehr enthaltene Optionen dieser Maschine werden entfernt, andere Maschinen bleiben unverändert.
- **Gemeinsame Optionen einer Baureihe:** Die gleiche Optionszeile wird je Maschine der Reihe wiederholt. Platzhalter `#sku#` und `#<Attributtitel>#` sind im Import möglich. Ein künstlicher Zubehörartikel ist nicht nötig.
- **Preise:** Optionen ohne bekannten Preis werden mit `-1` (auf Anfrage) importiert, nicht mit 0, weil 0 „im Lieferumfang enthalten“ bedeutet.

## Angebotsprozess: Vorbereitung und Versand

### Stufen

| Stufe | Auslöser | Ergebnis |
| --- | --- | --- |
| 1. Anfrage | Kunde (Website) oder Mitarbeiter („Neue Auslegung“) | gespeicherte Anfrage; bei Website-Anfragen Eingangsbestätigung und interne Benachrichtigung mit Zustellstatus je Empfänger |
| 2. Auslegung gespeichert | Kunde wählt öffentlich ein Modell oder Mitarbeiter speichert eine Auswahl im internen Vergleich | unveränderlicher Nachweis (Bedingungen, Modell, Rechenverfahren, Revisionen); immer `eligible=false` |
| 3. Angebotsentwurf | Mitarbeiter klickt „Angebot erstellen“ | Entwurf ohne Nummer mit Kunde, Betreff, Maschinenposition zum Grundpreis und internen Hinweisen; höchstens ein Entwurf je Anfrage |
| 4. Prüfung | Mitarbeiter | Preis, Optionen als Unterpositionen, Mengen, Texte und Steuer prüfen; die Abschlussprüfung sperrt fehlende Preise von Artikel und übernommenen Optionen |
| 5. Abschluss und Versand | Mitarbeiter | Nummer und PDF-Original über den regulären Abschluss; Versand über den vorhandenen E-Mail-Workflow des Belegs |

Automatisch geschehen nur die Stufen 1 und 2: Speichern, vorläufige Berechnung, Eingangsbestätigung und interne Benachrichtigung. Angebote der Produktauslegung werden nie ohne Mitarbeiteraktion erstellt, abgeschlossen oder versendet.

### Schutz gegen automatische Freigabe

- Die Kälteauslegung lehnt `automatic_quote=true` in der Formularkonfiguration ab. Ihre Ergebnisse haben immer `eligible=false`, öffentlich wie intern; die interne Auslegung setzt `automatic_quote=false`.
- Angebote aus einer Auslegung können ohne positiven Preis des Artikels bzw. einer übernommenen Option nicht abgeschlossen werden.
- Wasser-Glykol rechnet nur mit einem zugeordneten Korrekturprofil; andere Medien erzeugen keine berechnete Auswahl (siehe [Glykol und erweiterte Bedingungen](sizing-fluid-conditions.md)).
- Der ältere Weg `form_calc` mit ausdrücklich gesetztem `automatic_quote=true` und geprüften Formularwerten erstellt, schließt ab und versendet ein Angebot weiterhin ohne Mitarbeiter. Er wird nur bei vollständiger Freigabe aller Angaben genutzt. Ein Grundpreis von 0 oder ein fehlender Preis führt jetzt ebenfalls zur manuellen Prüfung statt zu einem kostenlosen Angebot. Dieser Weg verwendet nicht die Abschlussprüfung der Belegbearbeitung, sondern eigene Prüfungen (Preis, Währung, Steuer, Einheit, Optionen, Kontakt).

### Voraussetzungen für einen unbeaufsichtigten Versand (nicht aktiviert)

Ein automatischer Versand von Angeboten aus der Produktauslegung ist nicht eingebaut und darf erst nach einer eigenen Freigabe umgesetzt werden. Voraussetzungen:

1. Technisch freigegebene Maschinenleistung je Modell und Verfahren (`eligible=true` nur mit geprüften Gesamtmaschinendaten, Einsatzgrenzen und Kältemittel), nicht die vorläufige 5-K-/15-K-Annäherung.
2. Gepflegte, geprüfte Grundpreise und Optionspreise sowie Regeln für Pflicht- und unverträgliche Optionen. Kein Artikel oder keine nötige Option darf „auf Anfrage“ sein.
3. Freigegebene Glykol- und Gerätekorrekturdaten oder die Beschränkung auf Wasser; alle weiteren Bedingungen (Förderhöhe, Schall, Puffer) innerhalb belegter Grenzen.
4. Dieselbe Abschlussprüfung wie in der Belegbearbeitung (Preis, Kontakt, Steuer, Pflichtangaben) sowie die vorhandenen Länder- und Steuerprüfungen.
5. Bestätigte Empfängeradresse und eindeutige Kundenzuordnung, damit Angebote nicht an fremde oder falsch eingegebene Adressen gehen.
6. Freigegebene Angebotsvorlage mit Gültigkeit, Vorbehalten und Rechtstexten.
7. Ausdrücklicher Schalter je Mandant und Formular (standardmäßig aus), Protokoll, Wiederholungs- und Duplikatschutz (vorhandenes Token und `saveOnce`), Begrenzung der Anfragen und überwachter Zustellstatus.
8. Eine Möglichkeit, den Versand sofort zu stoppen, ohne Anfragen zu verlieren.

Solange diese Punkte nicht erfüllt sind, bleibt der Versand ein manueller Schritt.
