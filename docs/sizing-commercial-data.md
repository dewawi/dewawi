# Produktauslegung: Preise, Optionen und Angebotsprozess

Dieses Dokument beschreibt, wie Preise und Ausstattungsoptionen der ausgelegten Maschinen mit den vorhandenen DEWAWI-Strukturen gepflegt und angeboten werden. Es gilt herstellerneutral für jede Auslegungsmethode, deren Ergebnis ein Artikel ist (z. B. die [Kaltwassersatz-Auslegung](bergcold-inquiry.md)).

## Grundpreise

### Vorhandene Preisstrukturen

| Struktur | Verwendung im Angebot |
| --- | --- |
| `item.price` mit `item.currency` | Grundpreis. Eine Artikelposition übernimmt ihn beim regulären Hinzufügen (`DEEC_Controller_PositionAction`) und beim Angebotsentwurf aus einer Auslegung unverändert. Die Positionswährung ist die Artikelwährung, ersatzweise die Dokumentwährung. |
| `item.specialprice` | Shop-Sonderpreis. Er wird in Angeboten nicht übernommen. |
| `item.taxid` → `taxrate` | Steuersatz der Position; die Steuerbeträge berechnet der vorhandene `Calculate`-Helper. |
| Preisregeln (`DEEC_PriceRule`, `pricerule`, Positions-Preisregeln, `pricerulemaster`) | Kunden-, Kategorie-, Hersteller- und Artikeltyp-Rabatte werden wie bei jedem anderen Angebot an der Position angewendet. Es gibt keine separate Preisberechnung für Auslegungen. |
| `itemopt.price` | Optionspreis, siehe [Ausstattungsoptionen](#ausstattungsoptionen). |

Die öffentliche Auslegung zeigt einen Grundpreis nur, wenn `item.price` positiv ist und eine aktive Währung desselben Artikeleigentümers besitzt. Andernfalls erscheint „Preis auf Anfrage“.

### Fehlender Preis gegenüber einer bewusst kostenlosen Position

- **Fehlender Preis:** Die Position stellt den Artikel selbst dar (gleiche Artikel-ID und Artikelnummer), hat den Einzelpreis 0, und der Artikel hat keinen positiven Grundpreis (`NULL` oder 0). Die Abschlussprüfung (`DEEC_Document_FinalizeValidator`) nennt diese Position einzeln mit „Für den Artikel ist kein Preis gepflegt“.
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
