# Feldreferenz Produktdaten

Erzeugt aus den Felddefinitionen des Codes (`php tools/product-data-reference.php`); nicht von Hand bearbeiten.
Format `dewawi-product-data`, Version 1. Maschinenlesbar: [field-reference.json](field-reference.json).

Vorlagen: [templates/](templates/) (leer) und [templates/examples/](templates/examples/) (synthetische Beispiele).

Welche Version was unterstützt und was in Entwicklung ist: [Stand der Unterstützung](README.md#stand-der-unterstützung). Die Spalte „Leere Zelle“ beschreibt das heutige Verhalten.

Regeln: UTF-8; CSV mit `;` oder `,`; Dezimalzahlen mit Punkt oder Komma, höchstens 4 Nachkommastellen, ohne Tausendertrennzeichen; Datum `JJJJ-MM-TT`; Ja/Nein als `1`/`0`. Nur die Spalten der Datei werden geändert. Ein unveränderter Wiederimport schreibt nichts.
Eine leere Zelle ändert einen bestehenden Artikel nicht, außer das Leeren des Felds ist in der Vorschau gewählt (siehe Spalte „Leere Zelle“); neue Artikel erhalten Standardwerte.

Nie importiert: `id`, `clientid`, `parentid`, `created`, `createdby`, `modified`, `modifiedby`, `locked`, `lockedtime`, `deleted`, `producerid`, `techgroupid` (Spalte `id` nur als Prüfspalte).

## Artikel (`items`)

Schlüssel `sku`; vorhandene Datensätze werden aktualisiert, unbekannte angelegt, fehlende nie gelöscht.

| Feld | Bezeichnung | Typ | Pflicht | Werte / Referenz | Leere Zelle | Export | Beispiel | Hinweis |
|---|---|---|---|---|---|---|---|---|
| `id` | Artikel-ID (nur Prüfung) | integer |  |  | keine Prüfung | DB-Export |  | Prüfspalte: muss zur Artikelnummer desselben Mandanten gehören (sonst id_mismatch); wählt nie den Datensatz und wird nie geschrieben. |
| `catid` | Kategorie | integer |  | → category.id | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Interne Artikelkategorie des Mandanten; 0 = keine. Alternativ Spalte category mit Pfad „Ober > Unter“. Der Export füllt diese Spalte neben category nur dort, wo der Pfad nicht eindeutig ist. |
| `shopcatid` | Shop-Kategorie | integer |  | → category.id | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Shopkategorie derselben Website. Ein Wechsel ändert die Shop-Adresse; die alte wird weitergeleitet. Der Export füllt diese Spalte neben shopcategory nur dort, wo der Pfad nicht eindeutig ist. |
| `ebaycatid` | eBay-Kategorie (ID) | integer |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Ohne Nutzung in DEWAWI. |
| `amazoncatid` | Amazon-Kategorie (ID) | integer |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Ohne Nutzung in DEWAWI. |
| `shopid` | Shop | integer |  | → shop.id | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Website des Mandanten; 0 = keine. Ohne Website werden Shopkategorie-Spalten ignoriert. |
| `sku` | Art.-Nr. | text (255) | ja |  | Fehler | DB-Export | DEMO-1000 | Schlüssel. Kein Leerzeichen am Rand, eindeutig im Mandanten. Eine andere Nummer ist ein anderer Artikel; Nummern werden nicht umbenannt. |
| `gtin` | GTIN/EAN | text (255) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 2000000000015 |  |
| `title` | Artikelbezeichnung | text (255) | neue Artikel |  | behält (neu: Fehler) | DB-Export | Kaltwassersatz DEMO #Kälteleistung# | Im Import geschützt. Pflicht für neue Artikel. Platzhalter #Attributtitel# und #sku# werden beim Import aufgelöst; der Export liefert den gespeicherten Text, und eine Datei des Produktdatenexports übernimmt ihn wörtlich. |
| `subtitle` | Untertitel | text (255) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | Luftgekühlt, Außenaufstellung |  |
| `shoptitle` | Shoptitel | text (255) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Ohne Nutzung in DEWAWI. |
| `ebaytitle` | eBay-Titel | text (255) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Ohne Nutzung in DEWAWI. |
| `amazontitle` | Amazon-Titel | text (255) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Ohne Nutzung in DEWAWI. |
| `shopenabled` | Im Shop freigegeben | boolean |  | `0`, `1` | behält (neu: Standard) | DB-Export | 0 | Nur zusammen mit einer gültigen Shopzuordnung. Öffentlich sind nur aktive und auslaufende Artikel. |
| `albiseligible` | Für ALBIS Leasing geeignet | boolean |  | `0`, `1` | behält (neu: Standard) | DB-Export | 0 |  |
| `ebayenabled` | eBay aktiviert | boolean |  | `0`, `1` | behält (neu: Standard) | DB-Export |  | Ohne Nutzung in DEWAWI. |
| `amazonenabled` | Amazon aktiviert | boolean |  | `0`, `1` | behält (neu: Standard) | DB-Export |  | Ohne Nutzung in DEWAWI. |
| `type` | Artikeltyp | text (255) |  | `stockItem`, `deliveryItem`, `service` | behält, außer Leeren gewählt (neu: Standard) | DB-Export | stockItem | Leer, stockItem, deliveryItem oder service. |
| `video` | Video | text (255) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Ohne Nutzung in DEWAWI. |
| `description` | Beschreibung | text |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | Kompakter Kaltwassersatz für Prozess- und Klimakälte. |  |
| `shopdescription` | Shop-Beschreibung | text |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  |  |
| `shopdescriptionshort` | Kurze Shop-Beschreibung | text |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  |  |
| `shopdescriptionmini` | Mini Shop-Beschreibung | text |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  |  |
| `ebaydescription` | eBay-Beschreibung | text |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Ohne Nutzung in DEWAWI. |
| `amazondescription` | Amazon-Beschreibung | text |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Ohne Nutzung in DEWAWI. |
| `info` | Interne Informationen | text |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | Interne Erprobung |  |
| `notes` | Notizen | text |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  |  |
| `minquantity` | Min. Bestand | decimal (4 Stellen) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 1 |  |
| `orderquantity` | Min. Bestellmenge | decimal (4 Stellen) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 1 |  |
| `inventory` | Bestandsführung aktivieren | integer |  |  | behält (neu: Standard) | DB-Export | 1 | 1 = Bestand wird geführt. |
| `quantityreminder` | Bestand melden | integer |  |  | behält (neu: Standard) | DB-Export | 0 |  |
| `warehouseid` | Lager | integer |  | → warehouse.id | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  |  |
| `deliverytime` | Lieferzeit | integer |  | → deliverytime.title | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | ID oder Bezeichnung einer Lieferzeit des Mandanten. |
| `deliverytimeoos` | Lieferzeit nicht auf Lager | integer |  | → deliverytime.title | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Lieferzeit bei fehlendem Bestand: ID oder Bezeichnung. |
| `cost` | Einkaufspreis | decimal (4 Stellen) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 8400,00 |  |
| `price` | Verkaufspreis | decimal (4 Stellen) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 12500,00 |  |
| `specialprice` | Sonderpreis | decimal (4 Stellen) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 169,90 |  |
| `margin` | Marge | decimal (4 Stellen) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  |  |
| `currency` | Währung | text (255) |  | → currency.code | behält (neu: Standard) | DB-Export | EUR | Im Import geschützt. Währungscode des Mandanten, z. B. EUR. |
| `taxid` | Umsatzsteuer | integer |  | → taxrate.id | behält (neu: Standard) | DB-Export |  | Im Import geschützt. Steuersatz des Mandanten. Neue Artikel ohne Angabe erhalten den ersten Steuersatz. Alternativ Spalte tax mit dem Prozentsatz. Der Export füllt diese Spalte neben tax nur dort, wo der Prozentsatz nicht eindeutig ist. |
| `uomid` | Mengeneinheit | integer |  | → uom.id | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Einheit des Mandanten. Der Export füllt diese Spalte neben uom nur dort, wo die Bezeichnung nicht eindeutig ist. |
| `manufacturerid` | Hersteller | integer |  | → manufacturer.id | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Hersteller des Mandanten. 0 entfernt die Zuordnung. Der Export füllt diese Spalte neben manufacturer nur dort, wo der Name nicht eindeutig ist. |
| `manufacturersku` | Herst.-Artnum | text (255) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | MH-CW-10 |  |
| `manufacturergtin` | Hersteller GTIN | text (255) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  |  |
| `ctn` | Zolltarifnummer | text (255) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 84186900 |  |
| `origincountry` | Ursprungsland | text (255) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | DE |  |
| `originregion` | Ursprungsregion | text (255) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  |  |
| `length` | Länge/cm | decimal (4 Stellen) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 1800 |  |
| `width` | Breite/cm | decimal (4 Stellen) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 900 |  |
| `height` | Höhe/cm | decimal (4 Stellen) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 1500 |  |
| `weight` | Gewicht/Kg | decimal (4 Stellen) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 420 |  |
| `packlength` | Verpackung Länge/cm | decimal (4 Stellen) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 1900 |  |
| `packwidth` | Verpackung Breite/cm | decimal (4 Stellen) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 1000 |  |
| `packheight` | Verpackung Höhe/cm | decimal (4 Stellen) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 1650 |  |
| `packweight` | Verpackung Gewicht/kg | decimal (4 Stellen) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 460 |  |
| `pinned` | Angeheftet | boolean |  | `0`, `1` | behält (neu: Standard) | DB-Export | 0 |  |
| `lifecycle` | Produktstatus | text (20) |  | `in_development`, `active`, `phasing_out`, `discontinued`, `archived` | behält (neu: Standard) | DB-Export | active | Im Import geschützt. Produktstatus. Leer bei neuem Artikel = active; leer bei bestehendem Artikel = Fehler. Jede Änderung wird im Statusprotokoll vermerkt (Quelle Import). |
| `discontinuedate` | Auslaufdatum | date |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export | 2026-06-30 | Geplantes oder tatsächliches Auslaufdatum; unabhängig vom Status. |
| `brandid` | Marke | integer |  | → brand.id | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Marke des Mandanten (Administration › Stammdaten › Marken), getrennt vom Hersteller. 0 entfernt die Zuordnung. Der Export füllt diese Spalte neben brand nur dort, wo der Name nicht eindeutig ist. |
| `seriesid` | Baureihe | integer |  | → category.id | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Kategorie vom Typ Baureihe des Mandanten. 0 entfernt die Zuordnung. Der Export füllt diese Spalte neben series nur dort, wo der Name nicht eindeutig ist. |
| `archivepublic` | Archivseite im Shop veröffentlichen | boolean |  | `0`, `1` | behält (neu: Standard) | DB-Export |  | 1 = ein ausgelaufener oder archivierter Artikel mit Shopfreigabe zeigt seine Archivseite (ohne Preis und Warenkorb). Die Vorschau nennt jede Änderung der Sichtbarkeit. |
| `generation` | Generation | text (64) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Generation oder Modellstand als freier Text, höchstens 64 Zeichen, etwa G2; leer = unbekannt. Ändert weder Artikelnummer noch Baureihe. |
| `metatitle` | Meta-Titel | text (255) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Titel der Produktseite in Suchmaschinen und im Browser-Tab. Leer = Shop-Titel, sonst Bezeichnung. |
| `metadescription` | Meta-Beschreibung | text (255) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Text für Suchergebnisse, die ersten 160 Zeichen werden verwendet. Leer = Anfang der Shop-Beschreibung. |
| `specialpricefrom` | Sonderpreis ab | date |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Erster Tag, an dem der Sonderpreis gilt. Leer: ohne Beginn. |
| `specialpriceuntil` | Sonderpreis bis | date |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | Letzter Tag, an dem der Sonderpreis gilt; nicht vor specialpricefrom. Leer: ohne Ende. Außerhalb des Zeitraums gilt der Verkaufspreis. |
| `purchaseenabled` | Einkauf freigegeben | boolean |  | `0`, `1` | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | 0 = für neue Einkaufspositionen gesperrt; leer = erlaubt. Bestehende Belege bleiben unverändert; unabhängig von Status, Bestand und Shopfreigabe. |
| `salesenabled` | Verkauf freigegeben | boolean |  | `0`, `1` | behält, außer Leeren gewählt (neu: Standard) | DB-Export |  | 0 = für neue Verkaufspositionen und den Warenkorb gesperrt; leer = erlaubt. Bestehende Belege bleiben unverändert; unabhängig von Status, Bestand und Shopfreigabe. |
| `manufacturer` | Hersteller (Name) | text |  | → manufacturer.name | behält, außer Leeren gewählt (neu: Standard) | – | Musterhersteller GmbH | Name eines Herstellers des Mandanten. Darf neben manufacturerid stehen; dann muss die ID zu einem Hersteller dieses Namens gehören und entscheidet, wenn es mehrere gibt. 0 neben einem Namen wird abgelehnt; bleibt der Name leer, gilt die ID allein. |
| `tax` | Steuersatz (Prozent) | decimal |  | → taxrate.rate | behält (neu: Standard) | – | 19 | Im Import geschützt. Prozentsatz eines Steuersatzes des Mandanten. Darf neben taxid stehen; dann muss die ID zu einem Steuersatz dieses Prozentsatzes gehören und entscheidet, wenn es mehrere gibt. 0 neben einem Prozentsatz wird abgelehnt; bleibt der Prozentsatz leer, gilt die ID allein. |
| `uom` | Einheit (Bezeichnung) | text |  | → uom.title | behält, außer Leeren gewählt (neu: Standard) | – | Stk. | Bezeichnung einer Einheit des Mandanten. Darf neben uomid stehen; dann muss die ID zu einer Einheit dieser Bezeichnung gehören und entscheidet, wenn es mehrere gibt. 0 neben einer Bezeichnung wird abgelehnt; bleibt die Bezeichnung leer, gilt die ID allein. |
| `brand` | Marke (Name) | text |  | → brand.name | behält, außer Leeren gewählt (neu: Standard) | – |  | Name einer Marke des Mandanten; nie aus dem Hersteller abgeleitet. Darf neben brandid stehen; dann muss die ID zu einer Marke dieses Namens gehören und entscheidet, wenn es mehrere gibt. 0 neben einem Namen wird abgelehnt; bleibt der Name leer, gilt die ID allein. |
| `series` | Baureihe (Name) | text |  | → category.title | behält, außer Leeren gewählt (neu: Standard) | – |  | Name einer aktiven Baureihe des Mandanten. Darf neben seriesid stehen; dann muss die ID zu einer Baureihe dieses Namens gehören und entscheidet, wenn es mehrere gibt. 0 neben einem Namen wird abgelehnt; bleibt der Name leer, gilt die ID allein. |
| `category` | Kategorie (Pfad) | text |  | → category.title (Pfad) | behält, außer Leeren gewählt (neu: Standard) | – | Kältetechnik > Kaltwassersätze | Pfad interner Kategorien mit „ > “ als Trenner. Darf neben catid stehen; dann muss die ID zu einer Kategorie dieses Pfads gehören und entscheidet, wenn es mehrere gibt. 0 neben einem Pfad wird abgelehnt; bleibt der Pfad leer, gilt die ID allein. |
| `shopcategory` | Shopkategorie (Pfad) | text |  | → category.title (Pfad) | behält, außer Leeren gewählt (neu: Standard) | – |  | Pfad der Shopkategorien der Website. Darf neben shopcatid stehen; dann muss die ID zu einer Shopkategorie dieses Pfads gehören und entscheidet, wenn es mehrere gibt. 0 neben einem Pfad wird abgelehnt; bleibt der Pfad leer, gilt die ID allein. |
| `technicalgroup` | Technische Produktgruppe (Titel) | text |  | → category.title (Pfad) | behält, außer Leeren gewählt (neu: Standard) | – |  | Titel einer technischen Produktgruppe des Mandanten (Einstellungen › Stammdaten › Technische Produktgruppen); bestimmt die Merkmalsvorlage des Artikels. Leer = unverändert, entfernen über die Leeren-Auswahl der Vorschau. Die ID ist keine Importspalte. |
| `dewawidiscount` | Rabatt auf den Preis in Prozent (nur beim Import) | decimal |  |  | ohne Wirkung | – |  | Wird beim Import auf price angewendet und nicht gespeichert; nur zusammen mit price. |
| `ebayuserid` | eBay-Konto (Benutzername) | text |  |  | ohne Wirkung | – |  | Benutzername eines eBay-Kontos des Mandanten; 0 = ohne Konto. Leer = keine Änderung am eBay-Angebot. |
| `ebaycategory1` | eBay-Kategorie 1 | text |  |  | leert | – |  | Nur zusammen mit ebayuserid; schreibt das eBay-Angebot des Artikels. |
| `ebaycategory2` | eBay-Kategorie 2 | text |  |  | leert | – |  | Nur zusammen mit ebayuserid; schreibt das eBay-Angebot des Artikels. |
| `ebaystorecategory1` | eBay-Shopkategorie 1 | text |  |  | leert | – |  | Nur zusammen mit ebayuserid; schreibt das eBay-Angebot des Artikels. |
| `ebaystorecategory2` | eBay-Shopkategorie 2 | text |  |  | leert | – |  | Nur zusammen mit ebayuserid; schreibt das eBay-Angebot des Artikels. |
| `variantof` | Variante von (Artikelnummer, nur Prüfung) | text |  | → item.sku | ohne Wirkung | – |  | Prüfspalte: Artikelnummer des Elternartikels einer Variante. Weicht sie vom gespeicherten Elternartikel ab, ist sie unbekannt oder ist der Artikel neu, nennt die Vorschau einen Hinweis; der Import legt nie Varianten an, verschiebt oder löst sie. Leer: keine Angabe. |
| `slug` | Shop-Adresse (nur Export) | text |  |  | ohne Wirkung | – |  | Nur Export: aktuelle Adresse des Artikels auf seiner Website, leer ohne Website. Der Import liest die Spalte ohne Wirkung; die Adresse ändert sich über Website, Shop-Kategorie und Artikelnummer. |
| `shippingclass` | Versandklasse (nur Export) | text |  |  | ohne Wirkung | – |  | Nur Export: Titel der Versandklasse des Artikels auf seiner Website, leer ohne Zuordnung. Der Import liest die Spalte ohne Wirkung; die Versandklasse wird in den Versandeinstellungen des Shops zugeordnet. |
| `producer` | Produktionspartner (nur Export) | text |  |  | ohne Wirkung | – |  | Nur Export, nur im Profil Vollständig und nur mit dem Recht, Kontakte anzusehen: Kontaktnummer und Name des Produktionspartners wie auf der Artikelseite, leer ohne Partner. Der Import liest die Spalte ohne Wirkung; der Partner wird auf der Artikelseite zugeordnet. |
| `modelnames` | Modellnamen | text |  |  | behält (neu: Standard) | – |  | Modellnamen und Baugrößen, unter denen Herstellerunterlagen den Artikel nennen (Aliase vom Typ „Modellbezeichnung“ unter „Frühere und weitere Nummern“), mehrere durch Semikolon getrennt, z. B. „12; MX 12“. Namen werden nur ergänzt: vorhandene bleiben, auch wenn die Zelle sie nicht nennt; leer: keine Änderung. Entfernen nur auf der Artikelseite. Hat ein anderer Artikel desselben Herstellers und derselben Baureihe den Namen schon oder bekommt ihn in der Datei, wird er zurückgehalten und die Vorschau nennt ihn. |
| `image{n}url` | Bild n: Datei | text (255) |  |  | kein Eintrag (bei Ersetzen und alle leer: Liste leer) | DB-Export (media) |  | Bilddatei relativ zum Bildordner des Mandanten; muss vorhanden sein. Die Bildliste wird ergänzt: aufgeführte Dateien werden hinzugefügt oder behalten ihren Eintrag samt Beschreibung und Ziel, nicht aufgeführte bleiben; leere Zellen löschen nichts. Mit *Ersetzen* in der Vorschau gilt genau die gelieferte Liste, nicht aufgeführte Bilder werden ausgeblendet. Dateien werden nie gelöscht. |
| `image{n}title` | Bild n: Titel (Alt-Text) | text (255) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export (media) |  | Nur zusammen mit der Datei-Spalte desselben n. |
| `image{n}ordering` | Bild n: Reihenfolge | integer |  |  | Standard (Position) | DB-Export (media) |  | Ganzzahl ≥ 0; leer = Position in der Datei. Nur zusammen mit der Datei-Spalte desselben n. |
| `media{n}url` | Download n: Datei | text (255) |  |  | kein Eintrag (bei Ersetzen und alle leer: Liste leer) | DB-Export (media) |  | Download-Datei relativ zum Download-Ordner des Mandanten; ergänzt die Download-Liste wie bei Bildern, *Ersetzen* in der Vorschau. Die Shop-Artikelseite öffentlicher Artikel zeigt die Downloads mit ihrem Titel; Dateien im Medienordner sind öffentlich abrufbar. |
| `media{n}title` | Download n: Titel | text (255) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export (media) |  | Nur zusammen mit der Datei-Spalte desselben n. |
| `media{n}ordering` | Download n: Reihenfolge | integer |  |  | Standard (Position) | DB-Export (media) |  | Ganzzahl ≥ 0; leer = Position in der Datei. Nur zusammen mit der Datei-Spalte desselben n. |
| `media{n}doctype` | Download n: Dokumentart | text (32) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export (media) |  | Art des Downloads als Code: `datasheet`, `manual`, `certificate`, `conformity`, `energylabel`, `spareparts`, `pricelist`, `drawing` oder `other`. Leer behält den gespeicherten Wert, außer die Spalte wird in der Vorschau zum Leeren gewählt. Nur zusammen mit der Datei-Spalte desselben n; nur für Downloads, nie für Bilder. |
| `media{n}language` | Download n: Sprache | text (16) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export (media) |  | Sprachcode einer Sprache des Mandanten (wie bei der Website, z. B. de_DE); leer = für alle Sprachen. Leer behält den gespeicherten Wert, außer die Spalte wird in der Vorschau zum Leeren gewählt. Nur zusammen mit der Datei-Spalte desselben n; nur für Downloads. |
| `media{n}revision` | Download n: Revision | text (64) |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export (media) |  | Revision oder Ausgabe der Unterlage, höchstens 64 Zeichen. Leer behält den gespeicherten Wert, außer die Spalte wird in der Vorschau zum Leeren gewählt. Nur zusammen mit der Datei-Spalte desselben n; nur für Downloads. |
| `media{n}validfrom` | Download n: gültig ab | date |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export (media) |  | Beginn der Gültigkeit als Datum JJJJ-MM-TT (der Import nimmt auch TT.MM.JJJJ). Leer behält den gespeicherten Wert, außer die Spalte wird in der Vorschau zum Leeren gewählt. Nur zusammen mit der Datei-Spalte desselben n; nur für Downloads. |
| `media{n}validuntil` | Download n: gültig bis | date |  |  | behält, außer Leeren gewählt (neu: Standard) | DB-Export (media) |  | Ende der Gültigkeit als Datum JJJJ-MM-TT (der Import nimmt auch TT.MM.JJJJ); ein Ende vor dem Beginn wird abgelehnt. Leer behält den gespeicherten Wert, außer die Spalte wird in der Vorschau zum Leeren gewählt. Nur zusammen mit der Datei-Spalte desselben n; nur für Downloads. |
| `listprice` | Listenpreis des Herstellers (nur Export) | decimal (4 Stellen) |  |  | ohne Wirkung | DB-Export |  | Nur Export, in den Profilen Vollständig und Preise und nur mit dem Recht, Einkaufspreise zu sehen: Nettopreis aus der jüngsten gültigen Herstellerpreisliste, je Preiseinheit; leer ohne Liste. Der Import liest die Spalte nicht; Listenpreise ändert nur die Seite Herstellerpreisliste. |
| `listpricecurrency` | Währung des Listenpreises (nur Export) | text (3) |  | → currency.code | ohne Wirkung | DB-Export |  | Nur Export: Währung der Herstellerpreisliste. |
| `listpriceunit` | Preiseinheit des Listenpreises (nur Export) | integer |  | `1`, `10`, `100` | ohne Wirkung | DB-Export |  | Nur Export: Menge, für die der Listenpreis gilt (1, 10 oder 100). |
| `listpricedate` | Preisstand des Listenpreises (nur Export) | date |  |  | ohne Wirkung | DB-Export |  | Nur Export: Preisstand der Herstellerpreisliste, ab dem der Listenpreis gilt. |

## Attribute (`attributes`)

Schlüssel `sku`; jeder genannte Artikel erhält die aufgeführten Einträge, ergänzt oder aktualisiert nach ihrem Schlüssel; nicht aufgeführte Einträge bleiben, Spalten, die das Blatt nicht enthält, behalten die gespeicherten Werte. Ist in der Vorschau „Ersetzen“ gewählt, erhält er genau die aufgeführte Liste; nicht aufgeführte Einträge werden historisiert.

| Feld | Bezeichnung | Typ | Pflicht | Werte / Referenz | Leere Zelle | Export | Beispiel | Hinweis |
|---|---|---|---|---|---|---|---|---|
| `sku` | Artikelnummer des Artikels | text (255) | ja |  | Fehler | DB-Export | DEMO-1000 | Artikelnummer eines bestehenden oder in derselben Datei neu angelegten Artikels. Die Datei ergänzt die Attributliste jedes genannten Artikels; nicht gelieferte Attribute bleiben. Mit *Ersetzen* in der Vorschau gilt genau die gelieferte Liste, nicht gelieferte Attribute werden historisiert. |
| `set` | Attributgruppe | text |  |  | leert | – | Leistung | Gruppenname; gleiche Namen bilden eine Gruppe. |
| `title` | Attributname | text (255) | ja |  | Fehler | DB-Export | Kälteleistung | Name des Attributs. Die Auslegung liest die Titel Verdichtermodell, Verdichteranzahl, Kältekreisläufe und Kältemittel wörtlich. |
| `value` | Wert (Rohwert) | text (255) |  |  | leert | DB-Export | 10,2 |  |
| `image` | Bild | text (255) |  |  | leert | DB-Export |  |  |
| `description` | Angezeigter Wert | text |  |  | leert | DB-Export | 10,2 kW |  |
| `price` | Preis | decimal (4 Stellen) |  |  | leert | DB-Export |  |  |
| `taxrate` | Steuersatz | decimal (4 Stellen) |  |  | leert | DB-Export |  |  |
| `priceruleamount` | Betrag | decimal (4 Stellen) |  |  | leert | DB-Export |  |  |
| `priceruleaction` | Preisregeln anwenden | text (255) |  | `bypercent`, `byfixed`, `topercent`, `tofixed` | leert | DB-Export |  | Leer, 0 oder eine der zulässigen Preisregeln. |
| `quantity` | Menge | decimal (4 Stellen) |  |  | leert | DB-Export |  |  |
| `total` | Gesamt | decimal (4 Stellen) |  |  | leert | DB-Export |  |  |
| `currency` | Währung | text (255) |  | → currency.code | leert | DB-Export |  |  |
| `uom` | ME | text (255) |  |  | leert | DB-Export | kW |  |
| `manufacturer` | Hersteller (Name) | text |  |  | leert | – |  | Name eines Herstellers des Mandanten. Darf neben manufacturerid stehen; dann muss die ID zu einem Hersteller dieses Namens gehören und entscheidet, wenn es mehrere gibt. 0 neben einem Namen wird abgelehnt; bleibt der Name leer, gilt die ID allein. |
| `manufacturerid` | Hersteller | integer |  |  | leert | DB-Export |  | Hersteller des Mandanten. Der KI-Export nennt ihn in manufacturer und füllt diese Spalte daneben nur dort, wo der Name nicht eindeutig ist. |
| `manufacturersku` | Herst.-Artnum | text (255) |  |  | leert | DB-Export |  |  |
| `attrkey` | Schlüssel des Attributs | text (64) |  |  | behält (neu: Standard) | DB-Export |  | Gleiche Eigenschaft über alle Artikel des Mandanten, z. B. kaeltemittel; Kleinbuchstaben, Ziffern und Unterstriche. Mit Schlüssel wird die Zeile über Artikelnummer, attrkey und instancekey wiedererkannt, auch bei geänderter Bezeichnung; ohne Treffer übernimmt sie das einzige gespeicherte Attribut gleicher Gruppe und Bezeichnung ohne Schlüssel. Leer = unverändert; ein Schlüssel wird nie geleert oder durch Ergänzen geändert, nur mit *Ersetzen*. Zeilen ohne Schlüssel übernehmen den Schlüssel ihres gespeicherten Attributs, weitere Werte die nächste freie Unterscheidung ab 2. |
| `instancekey` | Unterscheidung mehrerer Werte | text (64) |  |  | behält (neu: Standard) | DB-Export |  | Unterscheidet mehrere Werte desselben Schlüssels an einem Artikel, z. B. 2; nur zusammen mit attrkey. Leer = unverändert. |
| `datatype` | Datentyp | text (16) |  | `text`, `number`, `boolean`, `enum` | behält (neu: Standard) | DB-Export |  | text, number, boolean oder enum; leer = unverändert, bei einem neuen Attribut Text. number: Zahl ohne Einheit und Tausendertrennzeichen, gespeichert mit Punkt; boolean: 1 oder 0; enum: Code eines Auswahlwerts, nur wo die Merkmalsvorlage der technischen Produktgruppe des Artikels den Schlüssel als Auswahl festlegt. |
| `unitcode` | Einheit der Zahl | text (32) |  | `count`, `ratio`, `percent`, `W`, `kW`, `kWh`, `degC`, `K`, `Pa`, `kPa`, `bar`, `m3_h`, `l_s`, `l_min`, `kg_h`, `kg_s`, `kg`, `g`, `mm`, `m`, `m2`, `l`, `m3`, `V`, `A`, `Hz`, `rpm`, `dBA` | behält (neu: Standard) | DB-Export |  | Code der Einheit, in der eine Zahl gespeichert ist, z. B. kW, degC oder m3_h (Liste der Werte); uom bleibt der angezeigte Text. Leer = unverändert, eine Einheit wird durch den Import nie geleert. Wird ein Attribut zur Zahl (neu oder datatype number), ist die Einheit Pflicht; eine schon gespeicherte Zahl ohne Einheit bleibt mit einem Hinweis erhalten. |
| `condition` | Bezugsbedingung | text |  |  | behält (neu: Standard) | – |  | Schlüssel@Revision der Bezugsbedingung, unter der der Wert gilt, z. B. en12900_r404a@1; nur für Attribute mit Schlüssel (attrkey). Eine unbekannte oder gelöschte Bezugsbedingung wird abgelehnt, nie angelegt. Leer = unverändert, auch für die neue Zeile eines geänderten Werts; hat der Artikel für Schlüssel und Instanz mehrere Werte (etwa mehrere Betriebspunkte) oder nennt die Datei für sie eine Bezugsbedingung, wird die leere Zelle als mehrdeutig abgelehnt; in einer Datei des Profils KI gilt sie dagegen dem gespeicherten Wert ohne Bezugsbedingung und wird nur abgelehnt, wenn der Artikel für Schlüssel und Instanz nur Werte unter Bezugsbedingungen hat. |
| `sourcedataset` | Quelle (technischer Datensatz) | text |  |  | behält (neu: Standard) | – |  | Schlüssel@Revision des freigegebenen technischen Datensatzes, aus dem der Wert stammt, z. B. bitzer_4fes@2; nur für Attribute mit Schlüssel und nur ein Datensatz, der an den Artikel gebunden ist (technisches Profil oder Datei des Artikels). Nur mit dem Recht, technische Daten zu sehen. Leer = unverändert. Der Import setzt nie den Prüfstatus und keine Dokumentquelle. |
| `visibility` | Sichtbarkeit | text |  | `public`, `documents`, `internal` | behält (neu: Standard) | DB-Export |  | public, documents oder internal; leer = unverändert, bei einem neuen Attribut die bisherige Regel des Kanals. Die KI-Ausgabe enthält diese Spalte nicht. |
| `setvisibility` | Sichtbarkeit der Gruppe | text |  | `public`, `documents`, `internal` | behält (neu: Standard) | – |  | Sichtbarkeit der Gruppe der Zeile: public, documents oder internal. Alle Zeilen einer Gruppe geben dieselbe an oder lassen sie leer; leer = unverändert. Nur mit Gruppe (set). |
| `dewawidiscount` | Rabatt auf den Preis in Prozent (nur beim Import) | decimal |  |  | ohne Wirkung | – |  |  |
| `origin` | Herkunft des Werts (nur Export) | text (16) |  | `manual`, `import`, `ai`, `document`, `dataset` | ohne Wirkung | DB-Export |  | Nur Export, nur im Profil Vollständig: wie der Wert erfasst wurde (manual, import, ai, document, dataset); leer für ältere Werte. Der Import liest die Spalte nicht. |
| `reviewstate` | Prüfstand des Werts (nur Export) | text |  | `checked`, `changed`, `unchecked` | ohne Wirkung | – |  | Nur Export, nur im Profil Vollständig: checked (geprüft), changed (seit der Prüfung geändert), unchecked (aus Import, KI, Unterlage oder Datensatz, noch nicht geprüft) oder leer. Geprüft wird nur auf der Artikelseite, nie durch einen Import. |
| `reviewed` | Zuletzt geprüft (nur Export) | text |  |  | ohne Wirkung | DB-Export |  | Nur Export, nur im Profil Vollständig: Zeitpunkt der letzten Prüfung (JJJJ-MM-TT hh:mm), ohne die prüfende Person; leer ohne Prüfung. |
| `conditiontext` | Bezugsbedingung (Text) | text |  |  | ohne Wirkung | – |  | Nur Export, nur im Profil KI: der Text der Bezugsbedingung, wie ihn die Website zeigt (Titel, in Klammern die Grundlage); leer ohne Bezugsbedingung. Nur zum Lesen: Der Import liest die Spalte nicht, Änderungen darin werden nicht übernommen; welche Bezugsbedingung gilt, bestimmt `condition`. |

## Optionen (`options`)

Schlüssel `parentsku`; jeder genannte Artikel erhält die aufgeführten Einträge, ergänzt oder aktualisiert nach ihrem Schlüssel; nicht aufgeführte Einträge bleiben, Spalten, die das Blatt nicht enthält, behalten die gespeicherten Werte. Ist in der Vorschau „Ersetzen“ gewählt, erhält er genau die aufgeführte Liste; nicht aufgeführte Einträge werden historisiert.

| Feld | Bezeichnung | Typ | Pflicht | Werte / Referenz | Leere Zelle | Export | Beispiel | Hinweis |
|---|---|---|---|---|---|---|---|---|
| `parentsku` | Artikelnummer des Artikels | text | ja |  | Fehler | – | DEMO-1000 | Artikelnummer des Artikels. Die Datei ergänzt die Optionsliste jedes genannten Artikels; nicht gelieferte Optionen bleiben, eindeutig wiedererkannte behalten ihre ID. Mit *Ersetzen* in der Vorschau gilt genau die gelieferte Liste. |
| `sku` | Optionsnummer | text (255) |  |  | leert | DB-Export | DEMO-OPT-P1 |  |
| `set` | Optionsgruppe | text |  |  | leert | – | Hydraulik |  |
| `title` | Optionsbezeichnung | text (255) | ja |  | Fehler | DB-Export | Pumpe integriert |  |
| `image` | Bild | text (255) |  |  | leert | DB-Export |  |  |
| `description` | Beschreibung | text |  |  | leert | DB-Export |  |  |
| `price` | Preis | decimal (4 Stellen) |  |  | leert | DB-Export | 850,00 | Leer = im Preis enthalten, -1 = auf Anfrage, -2 = nicht verfügbar, sonst Aufpreis. |
| `taxrate` | Steuersatz | decimal (4 Stellen) |  |  | leert | DB-Export |  |  |
| `priceruleamount` | Betrag | decimal (4 Stellen) |  |  | leert | DB-Export |  |  |
| `priceruleaction` | Preisregeln anwenden | text (255) |  | `bypercent`, `byfixed`, `topercent`, `tofixed` | leert | DB-Export |  |  |
| `quantity` | Menge | decimal (4 Stellen) |  |  | leert | DB-Export |  |  |
| `total` | Gesamt | decimal (4 Stellen) |  |  | leert | DB-Export |  |  |
| `currency` | Währung | text (255) |  | → currency.code | leert | DB-Export |  |  |
| `uom` | ME | text (255) |  |  | leert | DB-Export |  |  |
| `manufacturer` | Hersteller (Name) | text |  |  | leert | – |  | Name eines Herstellers des Mandanten. Darf neben manufacturerid stehen; dann muss die ID zu einem Hersteller dieses Namens gehören und entscheidet, wenn es mehrere gibt. 0 neben einem Namen wird abgelehnt; bleibt der Name leer, gilt die ID allein. |
| `manufacturerid` | Hersteller | integer |  |  | leert | DB-Export |  | Hersteller des Mandanten. Der KI-Export nennt ihn in manufacturer und füllt diese Spalte daneben nur dort, wo der Name nicht eindeutig ist. |
| `manufacturersku` | Herst.-Artnum | text (255) |  |  | leert | DB-Export |  |  |
| `deliverymode` | Lieferart | text (16) |  | `factory`, `accessory`, `service` | leert | DB-Export | factory | factory, accessory, service oder leer. |
| `configgroup` | Auswahlgruppe (nur eine Option je Gruppe) | text (255) |  |  | leert | DB-Export | Pumpe |  |
| `recommended` | Empfohlen | boolean |  | `0`, `1` | leert | DB-Export | 1 |  |
| `technicalref` | Technische Referenz | text (255) |  |  | leert | DB-Export | hydraulic_pump | Technische Wirkung, getrennt durch „;“, z. B. hydraulic_pump, winter, refrigerant:R290; nur bekannte Arten. |
| `includes` | Enthält (Optionsnummern) | text (1000) |  |  | leert | DB-Export |  | Optionsnummern derselben Optionsliste, getrennt durch „;“. Ein Paket enthält keine Pakete. |
| `excludes` | Schließt aus (Optionsnummern) | text (1000) |  |  | leert | DB-Export |  | Optionsnummern derselben Optionsliste, getrennt durch „;“. |
| `requires` | Erfordert (Optionsnummern) | text (1000) |  |  | leert | DB-Export | DEMO-OPT-P1\|DEMO-OPT-P2 | Optionsnummern derselben Optionsliste, getrennt durch „;“; Alternativen innerhalb eines Eintrags mit „\|“, z. B. „A\|B; C“. |
| `dewawidiscount` | Rabatt auf den Preis in Prozent (nur beim Import) | decimal |  |  | ohne Wirkung | – |  |  |

## Beziehungen (`relations`)

Schlüssel `sku, relatedsku, type`; jeder genannte Artikel erhält die aufgeführten Beziehungen, erkannt an Artikel, Bezugsartikel und Typ; die Reihenfolge der Zeilen je Artikel und Typ ist ihre Reihenfolge. Eine fehlende Spalte und eine leere Notiz behalten den gespeicherten Wert, ein leeres Datum bedeutet unbegrenzt. Der Import bestätigt nie: Neue Beziehungen und solche mit geändertem Zeitraum sind unbestätigt. Nicht aufgeführte Beziehungen bleiben; ist in der Vorschau „Ersetzen“ gewählt, werden sie entfernt.

| Feld | Bezeichnung | Typ | Pflicht | Werte / Referenz | Leere Zelle | Export | Beispiel | Hinweis |
|---|---|---|---|---|---|---|---|---|
| `sku` | Artikelnummer | text | ja | → item.sku | Fehler | – | DEMO-1001 | Artikelnummer des Artikels, zu dem die Beziehung gehört; ein Artikel des Mandanten oder ein neuer Artikel derselben Datei. |
| `type` | Beziehungstyp | text (20) | ja | `successor`, `replacement`, `alternative`, `accessory`, `sparepart`, `compatible`, `similar` | Fehler | DB-Export | successor | successor: Nachfolger, replacement: Ersatz, alternative, accessory: Zubehör, sparepart: Ersatzteil, compatible: kompatibel, similar: ähnlich. Groß-/Kleinschreibung egal. Nachfolger, Ersatz und kompatibel gelten erst nach Bestätigung auf der Artikelseite. |
| `relatedsku` | Bezugsartikel | text | ja | → item.sku | Fehler | – | DEMO-1000 | Artikelnummer des Bezugsartikels im selben Mandanten; nie der Artikel selbst. Ein Nachfolger ist keine Variante des Artikels und schließt keinen Kreis. |
| `validfrom` | Gültig ab | date |  |  | leert | DB-Export | 2027-07-01 | Auch TT.MM.JJJJ. Leer: ohne Beginn. Ein geänderter Zeitraum hebt eine Bestätigung auf. |
| `validuntil` | Gültig bis | date |  |  | leert | DB-Export |  | Auch TT.MM.JJJJ. Leer: ohne Ende. Nicht vor validfrom. |
| `note` | Notiz | text (255) |  |  | behält (neu: Standard) | DB-Export | Nachfolger ab Modelljahr 2027 | Interne Notiz, höchstens 255 Zeichen; eine leere Zelle behält die gespeicherte Notiz. |
| `approved` | Bestätigt | boolean |  | `0`, `1` | ohne Wirkung | DB-Export |  | Nur Export: 1, wenn bestätigt. Der Import bestätigt nie; eine abweichende Angabe nennt die Vorschau. |

## Unterlagen (`documents`)

Schlüssel `sku, document`; jeder genannte Artikel verwendet die aufgeführten Unterlagen der Bibliothek, erkannt an ihrer Nummer, in der angegebenen oder der neuesten Version. Nur mit `public` 1 wird eine Unterlage als Download des Artikels veröffentlicht; ein Download wird nie entfernt. Der Import legt nie Unterlagen, Versionen oder Dateien an, ändert oder löscht sie; Titel, Art, Sprache und Gültigkeit stammen aus der Bibliothek, eine abweichende Zelle ist nur ein Hinweis. Nicht aufgeführte Unterlagen bleiben; ist in der Vorschau „Ersetzen“ gewählt, werden sie vom Artikel genommen.

| Feld | Bezeichnung | Typ | Pflicht | Werte / Referenz | Leere Zelle | Export | Beispiel | Hinweis |
|---|---|---|---|---|---|---|---|---|
| `sku` | Artikelnummer | text | ja | → item.sku | Fehler | – | DEMO-1000 | Artikelnummer des Artikels, der die Unterlage verwendet; ein Artikel des Mandanten oder ein neuer Artikel derselben Datei. |
| `document` | Unterlage (Nummer) | integer | ja | → librarydocument.id | Fehler | – |  | Nummer der Unterlage in der Bibliothek, wie sie der Export nennt (in den Beispielen leer, weil sie je Mandant vergeben wird). Nur Unterlagen, die Sie lesen können; der Import legt nie eine Unterlage an. |
| `version` | Version | text |  | → libraryversion.label | neueste Version | – | 3 | Bezeichnung der Version aus der Bibliothek; leer: immer die neueste Version, auch künftige. |
| `public` | Als Download veröffentlichen | boolean |  | `0`, `1` | behält (neu: Standard) | – | 1 | 1, ja oder yes veröffentlicht die Version als Download des Artikels (mit der Berechtigung, sie zu senden); 0, nein oder no veröffentlicht nichts und entfernt keinen Download; leer: unverändert. |
| `ordering` | Position des Downloads | integer |  |  | behält (neu: Standard) | – | 1 | Position des neuen Downloads; nur mit public 1 wirksam. |
| `title` | Titel | text |  |  | ohne Wirkung | – | Datenblatt Kaltwassersatz DEMO | Aus der Bibliothek, nur zum Lesen; eine abweichende Zelle ist ein Hinweis. |
| `doctype` | Art | text |  |  | ohne Wirkung | – | datasheet | Aus der Bibliothek, nur zum Lesen; eine abweichende Zelle ist ein Hinweis. |
| `language` | Sprache | text |  |  | ohne Wirkung | – | de | Sprache der Version aus der Bibliothek, nur zum Lesen. |
| `validfrom` | Gültig ab | date |  |  | ohne Wirkung | – |  | Gültigkeit der Version aus der Bibliothek, nur zum Lesen. |
| `validuntil` | Gültig bis | date |  |  | ohne Wirkung | – |  | Gültigkeit der Version aus der Bibliothek, nur zum Lesen. |

## Lieferanten (`suppliers`)

Schlüssel `sku, supplier`; jeder genannte Artikel erhält die aufgeführten Lieferanten, erkannt an der Kontaktnummer. Nur mit den Rechten, Einkaufspreise zu bearbeiten und Kontakte zu sehen; sonst wird das Blatt abgelehnt. Eine unbekannte, gelöschte, fremde oder mehrdeutige Kontaktnummer ist ein Fehler; der Import legt nie Kontakte an. Je Artikel höchstens ein üblicher Lieferant, der die Markierung von den anderen übernimmt. Nicht aufgeführte Lieferanten bleiben; ist in der Vorschau „Ersetzen“ gewählt, werden sie vom Artikel genommen, außer Lieferanten mit nicht lesbarem Kontakt: Diese bleiben und werden gezählt.

| Feld | Bezeichnung | Typ | Pflicht | Werte / Referenz | Leere Zelle | Export | Beispiel | Hinweis |
|---|---|---|---|---|---|---|---|---|
| `sku` | Artikelnummer | text | ja | → item.sku | Fehler | – | DEMO-1000 | Artikelnummer des Artikels; ein Artikel des Mandanten oder ein neuer Artikel derselben Datei. |
| `supplier` | Lieferant (Kontaktnummer) | text | ja | → contact.contactid | Fehler | – | 20001 | Kontaktnummer des Lieferanten, wie sie die Kontakte und der Export nennen (in den Beispielen synthetisch, weil sie je Mandant vergeben wird). Nur ein nicht gelöschter Kontakt, den der Mandant als Lieferant verwenden kann; der Import legt keine Kontakte an. |
| `suppliername` | Name des Lieferanten | text |  |  | ohne Wirkung | – |  | Name des Kontakts aus dem Export, nur zum Lesen. |
| `suppliersku` | Artikelnummer des Lieferanten | text (255) |  |  | leert | DB-Export | K-4711 |  |
| `isdefault` | Üblicher Lieferant | boolean |  | `0`, `1` | leert | DB-Export | 1 | 1, ja oder yes macht den Lieferanten zum üblichen Lieferanten des Artikels; die anderen Lieferanten verlieren die Markierung. 0, nein, no oder leer: kein üblicher Lieferant. |
| `cost` | Einkaufspreis | decimal (4 Stellen) |  |  | leert | DB-Export | 812.50 | Einkaufspreis beim Lieferanten; braucht eine Währung. |
| `currency` | Währung | text (3) |  | → currency.code | leert | DB-Export | EUR |  |
| `minorderqty` | Mindestbestellmenge | decimal (4 Stellen) |  |  | leert | DB-Export | 1 |  |
| `deliverydays` | Lieferzeit (Tage) | integer |  |  | leert | DB-Export | 10 |  |
| `validfrom` | Gültig ab | date |  |  | leert | DB-Export | 2027-01-01 |  |
| `validuntil` | Gültig bis | date |  |  | leert | DB-Export |  |  |
| `notes` | Notiz | text |  |  | leert | DB-Export | Nur auf Anfrage |  |

## Konditionen (`terms`)

Schlüssel `supplier, manufacturer, brand, category, type, validfrom`; jeder genannte Lieferant erhält die aufgeführten Konditionen, erkannt an Lieferant, Bereich, Art und Beginn. Nur mit den Rechten, Einkaufspreise zu bearbeiten und Kontakte zu sehen; sonst wird das Blatt abgelehnt. Der Lieferant muss Lieferant eines Artikels des Mandanten sein; Kontaktnummer und Name des Bereichs müssen eindeutig passen, sonst ist die Zeile ein Fehler. Eine fehlende Spalte behält den gespeicherten Wert. Konditionen ändern keinen Einkaufspreis. Nicht aufgeführte Konditionen bleiben; ist in der Vorschau „Ersetzen“ gewählt, werden sie entfernt (historisch erhalten), außer Konditionen mit gelöschtem oder fremdem Hersteller, Marke oder Kategorie, die kein Export nennt.

| Feld | Bezeichnung | Typ | Pflicht | Werte / Referenz | Leere Zelle | Export | Beispiel | Hinweis |
|---|---|---|---|---|---|---|---|---|
| `supplier` | Lieferant (Kontaktnummer) | text | ja | → contact.contactid | Fehler | – | 20001 | Kontaktnummer eines Kontakts, der bei mindestens einem Artikel des Mandanten Lieferant ist. Der Import legt keine Kontakte an. |
| `suppliername` | Lieferant (Name, nur Export) | text |  |  | ohne Wirkung | – |  |  |
| `manufacturer` | Hersteller | text |  | → manufacturer.name | nicht dieser Bereich (alle leer: alle Artikel des Lieferanten) | – |  | Höchstens eine der Spalten manufacturer, brand und category; alle leer: alle Artikel des Lieferanten. Name wie in den Stammdaten, eindeutig im Mandanten. |
| `brand` | Marke | text |  | → brand.name | nicht dieser Bereich (alle leer: alle Artikel des Lieferanten) | – |  |  |
| `category` | Kategorie | text |  | → category.title (Pfad) | nicht dieser Bereich (alle leer: alle Artikel des Lieferanten) | – | Kälte > Verflüssiger | Pfad der Artikelkategorie wie im Blatt Artikel, z. B. „Kälte > Verflüssiger“. |
| `type` | Art | text (20) | ja | `discount`, `net` | Fehler | DB-Export | discount | discount: Rabatt in Prozent auf den Herstellerlistenpreis; net: Nettopreis in einer Währung. |
| `value` | Wert | decimal (4 Stellen) | ja |  | Fehler | DB-Export | 5 | Rabatt über 0 bis 100 (Prozent) oder Nettopreis ab 0. |
| `currency` | Währung | text (3) |  | → currency.code | leert | DB-Export | EUR | Nur für net; bei discount ohne Wirkung. |
| `validfrom` | Gültig ab | date |  |  | leert | DB-Export | 2027-01-01 | Gehört zum Schlüssel der Kondition: Eine Zeile mit anderem Beginn ist eine weitere Kondition. |
| `validuntil` | Gültig bis | date |  |  | leert | DB-Export | 2027-12-31 |  |
| `notes` | Notiz | text |  |  | leert | DB-Export | Rahmenvertrag |  |

## Exportprofile

Spalten je Profil und Blatt in der Reihenfolge der Vorlage; Medienspalten als Muster. Kein Profil enthält den Importrabatt `dewawidiscount` oder die eBay-Angebotsspalten (`ebayuserid`, `ebaycategory1`, `ebaycategory2`, `ebaystorecategory1`, `ebaystorecategory2`): Ihr Import legt das Angebot ohne Richtlinien und Veröffentlichungsstand neu an. Attribute, Optionen, Bilder und Downloads ergänzt der Wiederimport standardmäßig; Spalten, die ein Profil nicht enthält, bleiben dabei unverändert. Die Profile *Allgemein* (`general`) und *Technisch* (`technical`) enthalten auch Merkmalswerte an internen Betriebspunkten (Werte unter einer Bezugsbedingung), *Technisch* zusätzlich mit deren Schlüssel in `condition`; sie sind für die Arbeit im eigenen Unternehmen gedacht, nicht für Leser außerhalb. Für die Weitergabe an Dritte ist das Profil *KI* (`ai`) bestimmt: Es enthält Werte unter einer Bezugsbedingung nur, wenn diese veröffentlicht ist, mit `Schlüssel@Revision` in `condition` und dem öffentlichen Text in `conditiontext`. Die Profile Vollständig und Preise enthalten mit dem Recht für Einkaufspreise den aktuellen Listenpreis des Herstellers (`listprice`, `listpricecurrency`, `listpriceunit`, `listpricedate`, aus der jüngsten gültigen Herstellerpreisliste, leer ohne eine); der Import liest diese Spalten nicht, Listenpreise ändert nur eine Herstellerpreisliste.

| Profil | Blatt | Spalten |
|---|---|---|
| Vollständig (verlustfreier Wiederimport, IDs statt Namen) (`full`) | `items` | `id`, `catid`, `shopcatid`, `ebaycatid`, `amazoncatid`, `shopid`, `sku`, `gtin`, `title`, `subtitle`, `shoptitle`, `ebaytitle`, `amazontitle`, `shopenabled`, `albiseligible`, `ebayenabled`, `amazonenabled`, `type`, `video`, `description`, `shopdescription`, `shopdescriptionshort`, `shopdescriptionmini`, `ebaydescription`, `amazondescription`, `info`, `notes`, `minquantity`, `orderquantity`, `inventory`, `quantityreminder`, `warehouseid`, `deliverytime`, `deliverytimeoos`, `cost`, `price`, `specialprice`, `margin`, `currency`, `taxid`, `uomid`, `manufacturerid`, `manufacturersku`, `manufacturergtin`, `ctn`, `origincountry`, `originregion`, `length`, `width`, `height`, `weight`, `packlength`, `packwidth`, `packheight`, `packweight`, `pinned`, `lifecycle`, `discontinuedate`, `brandid`, `seriesid`, `archivepublic`, `generation`, `metatitle`, `metadescription`, `specialpricefrom`, `specialpriceuntil`, `purchaseenabled`, `salesenabled`, `technicalgroup`, `variantof`, `slug`, `shippingclass`, `producer`, `modelnames`, `image{n}url`, `image{n}title`, `image{n}ordering`, `media{n}url`, `media{n}title`, `media{n}ordering`, `media{n}doctype`, `media{n}language`, `media{n}revision`, `media{n}validfrom`, `media{n}validuntil`, `listprice`, `listpricecurrency`, `listpriceunit`, `listpricedate` |
| Vollständig (verlustfreier Wiederimport, IDs statt Namen) (`full`) | `attributes` | `sku`, `set`, `title`, `value`, `image`, `description`, `price`, `taxrate`, `priceruleamount`, `priceruleaction`, `quantity`, `total`, `currency`, `uom`, `manufacturerid`, `manufacturersku`, `attrkey`, `instancekey`, `datatype`, `unitcode`, `condition`, `sourcedataset`, `visibility`, `setvisibility`, `origin`, `reviewstate`, `reviewed` |
| Vollständig (verlustfreier Wiederimport, IDs statt Namen) (`full`) | `options` | `parentsku`, `sku`, `set`, `title`, `image`, `description`, `price`, `taxrate`, `priceruleamount`, `priceruleaction`, `quantity`, `total`, `currency`, `uom`, `manufacturerid`, `manufacturersku`, `deliverymode`, `configgroup`, `recommended`, `technicalref`, `includes`, `excludes`, `requires` |
| Vollständig (verlustfreier Wiederimport, IDs statt Namen) (`full`) | `relations` | `sku`, `type`, `relatedsku`, `validfrom`, `validuntil`, `note`, `approved` |
| Vollständig (verlustfreier Wiederimport, IDs statt Namen) (`full`) | `documents` | `sku`, `document`, `version`, `public`, `ordering`, `title`, `doctype`, `language`, `validfrom`, `validuntil` |
| Vollständig (verlustfreier Wiederimport, IDs statt Namen) (`full`) | `suppliers` | `sku`, `supplier`, `suppliername`, `suppliersku`, `isdefault`, `cost`, `currency`, `minorderqty`, `deliverydays`, `validfrom`, `validuntil`, `notes` |
| Vollständig (verlustfreier Wiederimport, IDs statt Namen) (`full`) | `terms` | `supplier`, `suppliername`, `manufacturer`, `brand`, `category`, `type`, `value`, `currency`, `validfrom`, `validuntil`, `notes` |
| Externe Bearbeitung und KI (Namen statt IDs, ohne Einkaufsdaten, interne Notizen, Preiskonditionen und interne Arbeitsfelder) (`ai`) | `items` | `id`, `sku`, `gtin`, `title`, `subtitle`, `shoptitle`, `ebaytitle`, `amazontitle`, `shopenabled`, `albiseligible`, `ebayenabled`, `amazonenabled`, `type`, `video`, `description`, `shopdescription`, `shopdescriptionshort`, `shopdescriptionmini`, `ebaydescription`, `amazondescription`, `minquantity`, `orderquantity`, `deliverytime`, `deliverytimeoos`, `price`, `specialprice`, `currency`, `manufacturersku`, `manufacturergtin`, `ctn`, `origincountry`, `originregion`, `length`, `width`, `height`, `weight`, `packlength`, `packwidth`, `packheight`, `packweight`, `lifecycle`, `discontinuedate`, `specialpricefrom`, `specialpriceuntil`, `manufacturer`, `tax`, `uom`, `brand`, `series`, `category`, `shopcategory`, `variantof`, `slug`, `image{n}url`, `image{n}title`, `image{n}ordering`, `media{n}url`, `media{n}title`, `media{n}ordering`, `media{n}doctype`, `media{n}language`, `media{n}revision`, `media{n}validfrom`, `media{n}validuntil` |
| Externe Bearbeitung und KI (Namen statt IDs, ohne Einkaufsdaten, interne Notizen, Preiskonditionen und interne Arbeitsfelder) (`ai`) | `attributes` | `sku`, `set`, `title`, `value`, `image`, `description`, `price`, `taxrate`, `quantity`, `total`, `currency`, `uom`, `manufacturer`, `manufacturersku`, `attrkey`, `instancekey`, `datatype`, `unitcode`, `condition`, `conditiontext` |
| Externe Bearbeitung und KI (Namen statt IDs, ohne Einkaufsdaten, interne Notizen, Preiskonditionen und interne Arbeitsfelder) (`ai`) | `options` | `parentsku`, `sku`, `set`, `title`, `image`, `description`, `price`, `taxrate`, `quantity`, `total`, `currency`, `uom`, `manufacturer`, `manufacturersku`, `deliverymode`, `configgroup`, `recommended`, `technicalref`, `includes`, `excludes`, `requires` |
| Externe Bearbeitung und KI (Namen statt IDs, ohne Einkaufsdaten, interne Notizen, Preiskonditionen und interne Arbeitsfelder) (`ai`) | `relations` | `sku`, `type`, `relatedsku`, `validfrom`, `validuntil` |
| Allgemein (Spalten der Vorlagen) (`general`) | `items` | `sku`, `gtin`, `title`, `subtitle`, `type`, `description`, `cost`, `price`, `currency`, `manufacturersku`, `ctn`, `origincountry`, `length`, `width`, `height`, `weight`, `lifecycle`, `discontinuedate`, `brandid`, `seriesid`, `manufacturer`, `tax`, `uom`, `category`, `variantof`, `modelnames` |
| Allgemein (Spalten der Vorlagen) (`general`) | `attributes` | `sku`, `set`, `title`, `value`, `description`, `uom` |
| Allgemein (Spalten der Vorlagen) (`general`) | `options` | `parentsku`, `sku`, `set`, `title`, `description`, `price`, `deliverymode`, `configgroup`, `recommended`, `technicalref`, `includes`, `excludes`, `requires` |
| Allgemein (Spalten der Vorlagen) (`general`) | `relations` | `sku`, `type`, `relatedsku`, `validfrom`, `validuntil`, `note` |
| Technisch (Attribute ohne Preise) (`technical`) | `items` | `sku`, `manufacturerid`, `manufacturersku`, `manufacturergtin`, `ctn`, `origincountry`, `originregion`, `length`, `width`, `height`, `weight`, `packlength`, `packwidth`, `packheight`, `packweight`, `modelnames` |
| Technisch (Attribute ohne Preise) (`technical`) | `attributes` | `sku`, `set`, `title`, `value`, `image`, `description`, `uom`, `manufacturerid`, `manufacturersku`, `attrkey`, `instancekey`, `datatype`, `unitcode`, `condition` |
| Preise (`prices`) | `items` | `sku`, `cost`, `price`, `specialprice`, `margin`, `currency`, `taxid`, `specialpricefrom`, `specialpriceuntil`, `listprice`, `listpricecurrency`, `listpriceunit`, `listpricedate` |
| Preise (`prices`) | `attributes` | `sku`, `set`, `title`, `price`, `taxrate`, `priceruleamount`, `priceruleaction`, `currency` |
| Preise (`prices`) | `options` | `parentsku`, `sku`, `set`, `title`, `price`, `taxrate`, `priceruleamount`, `priceruleaction`, `currency` |
| Texte (`text`) | `items` | `sku`, `title`, `subtitle`, `shoptitle`, `description`, `shopdescription`, `shopdescriptionshort`, `metatitle`, `metadescription` |
| Status (`status`) | `items` | `sku`, `lifecycle`, `discontinuedate` |

Übersetzte Websitetexte stehen auf dem Blatt `items` direkt hinter ihrem Feld, je Sprache der Websites des Mandanten, die von seiner Stammsprache abweicht, eine Spalte `<feld>:<sprache>` (etwa `shoptitle:en_US`), auch wenn sie leer ist. Sie enthält den Text für alle Websites dieser Sprache; nur für eine Website gepflegte Texte exportiert keine Datei. Profil `full`: `shoptitle`, `shopdescriptionshort`, `shopdescription`, `metatitle`, `metadescription`; Profil `text`: `shoptitle`, `shopdescriptionshort`, `shopdescription`, `metatitle`, `metadescription`; Profil `ai`: `shoptitle`, `shopdescriptionshort`, `shopdescription`; die übrigen Profile enthalten keine Übersetzungen.

## Herstellerpreisliste (`pricelist`)

Eigene Seite (Artikel › Import › Herstellerpreisliste), nicht Teil des Produktdatenimports. Tabellenblatt mit der Spalte `listprice`, etwa „Preisliste“; Formate csv, xlsx, xls. Nur mit den Rechten, Einkaufspreise und Artikel zu bearbeiten. Eine Zeile wird über die Artikelnummer gefunden, sonst über die Herstellernummer des gewählten Herstellers; Zeilen ohne Artikel, mit mehreren Artikeln, einem anderen Hersteller, abweichender GTIN oder widersprüchlichen Nummern nennt die Vorschau und übernimmt sie nie. Eine anders geschriebene Nummer (Leerzeichen statt Bindestrich, Kleinbuchstaben, ohne führende Nullen, mit Fußnotensternen oder dem „.0“ einer Tabellenkalkulation) findet ihren Artikel, wenn genau ein Artikel des Herstellers passt; die Vorschau nennt beide Schreibweisen und bei Zeilen ohne Artikel als Hinweis einen Artikel mit ähnlicher Nummer oder einen, dessen Lieferantennummer es ist, ohne ihn zuzuordnen. Die Vorschau zeigt neue und geänderte Preise und Entsorgungsbeiträge, Abweichungen über 10 %, Preise 0 und Artikel in anderer Währung. Nennt die Liste einen Artikel mehrfach, zählen Zeilen mit gleichen Preisen einmal; bei verschiedenen Preisen wird keine der Zeilen übernommen. Leerzeichen um eine Nummer werden entfernt und in der Vorschau genannt. Übernommen werden nur Listenpreise und Entsorgungsbeiträge mit ihrer Liste als Herkunft: nie Einkaufs- oder Verkaufspreis, Status oder neue Artikel; die Datei wird nicht gespeichert. Die jüngste Liste eines Herstellers lässt sich zurückziehen; ihre Preise bleiben als Verlauf, und die vorigen gelten wieder.

Angaben auf der Seite:

| Feld | Bezeichnung | Typ | Pflicht | Werte / Referenz | Hinweis |
|---|---|---|---|---|---|
| `title` | Bezeichnung der Liste | text (255) | ja |  | Höchstens 255 Zeichen, etwa „Preisliste 2027“. |
| `manufacturerid` | Hersteller | integer | ja | → manufacturer.id | Hersteller des Mandanten; die Herstellernummern der Datei gelten für ihn. |
| `version` | Version | text (64) |  |  | Höchstens 64 Zeichen; leer: ohne Version. |
| `pricedate` | Preisstand | date | ja |  | Tag, ab dem die Preise gelten. |
| `currency` | Währung | text (3) | ja | → currency.code | Währung des Mandanten; gilt für alle Preise der Liste. |
| `priceunit` | Preiseinheit (Preis je Menge) | integer | ja | `1`, `10`, `100` | Menge, für die ein Preis gilt. |
| `basis` | Preise der Liste | text | ja | `net` | Nur Nettopreise: eine Bruttoliste wird abgelehnt, nie umgerechnet. |

Spalten der Datei:

| Feld | Bezeichnung | Typ | Pflicht | Referenz | Leere Zelle | Beispiel | Hinweis |
|---|---|---|---|---|---|---|---|
| `sku` | Artikelnummer | text |  | → item.sku | Zuordnung über die andere Schlüsselspalte (beide leer: Fehler) | DEMO-1000 | Eigene Artikelnummer; hat Vorrang vor der Herstellernummer. |
| `manufacturersku` | Herstellernummer | text |  | → item.manufacturersku | Zuordnung über die andere Schlüsselspalte (beide leer: Fehler) | MH-CW-10 | Herstellernummer eines Artikels des gewählten Herstellers, auch eine frühere Herstellernummer des Artikels. |
| `gtin` | GTIN (nur Prüfung) | text |  | → item.gtin | keine Prüfung | 2000000000015 | Wird nur verglichen: Eine abweichende GTIN des Artikels (führende Nullen zählen nicht) ist ein Widerspruch, der Preis wird nicht übernommen. |
| `listprice` | Listenpreis (netto) | decimal (4 Stellen) | ja |  | kein Listenpreis (nie 0) | 9150,00 | Nettopreis je Preiseinheit, in der Währung der Liste; nicht negativ. 0 wird übernommen und in der Vorschau markiert. Eine Spalte, deren Name die Fassung der Liste trägt (etwa „Listenpreis 2027“), zählt als Listenpreis. |
| `levy` | Entsorgungsbeitrag (RAEE/WEEE) | decimal (4 Stellen) |  |  | kein Beitrag angegeben |  | Entsorgungsbeitrag je Preiseinheit, in der Währung der Liste; nicht negativ. Wird getrennt vom Listenpreis gespeichert und nie hinzugerechnet; dass der Listenpreis ihn enthält oder nicht, wird nie angenommen, die Vorschau nennt es als offen. Leer und 0: kein Beitrag. |
| `currency` | Währung (nur Prüfung) | text |  | → currency.code | Währung der Liste |  | Wird nur verglichen: Eine andere Währung als die der Liste ist ein Widerspruch, die Zeile wird nicht übernommen. |
| `title` | Bezeichnung (nur zur Orientierung) | text |  |  | ohne Wirkung | Kaltwassersatz 10 kW | Wird nicht gelesen. |

## Nicht im Produktdatenaustausch

Diese Daten der Artikel gehören bewusst zu keinem Blatt und keinem Exportprofil; sie werden an der genannten Stelle gepflegt.

| Struktur | Inhalt | Gepflegt | Export | Hinweis |
|---|---|---|---|---|
| `itemalias` | Frühere und weitere Nummern | Artikel › Beziehungen | DB-Export | Frühere Artikelnummern, Herstellernummern, GTINs und Modellbezeichnungen mit Zeitraum und Herkunft. Artikelliste und Artikelauswahl finden den Artikel über die genaue Nummer, die Herstellerpreisliste über frühere Herstellernummern; der Produktdatenimport gleicht nie darüber ab und nummeriert nicht um. |
| `pricelist` | Herstellerpreislisten | Artikel › Import › Herstellerpreisliste (Abschnitt pricelist) | DB-Export | Kopf jeder übernommenen Liste: Hersteller, Version, Preisstand, Währung, Preiseinheit, Dateiname und Prüfsumme. |
| `itemprice` | Listenpreise und ihr Verlauf | Artikel › Import › Herstellerpreisliste; Anzeige im Reiter Preise | DB-Export | Der aktuelle Listenpreis steht als Exportspalte im Blatt items (export_only); frühere Preise nur im Datenbankexport. |
| `item.producerid` | Produktionspartner | Artikel › Details › Hersteller | DB-Export | Kontakt des Kontaktmandanten. Das Profil Vollständig nennt ihn in der Spalte producer (nur Export, mit dem Recht, Kontakte anzusehen); der Import ändert ihn nie. |
| `pricerule` | Preisregeln (Kundengruppen-, Staffel- und Rabattpreise) | Artikel › Preisregeln | DB-Export | Regelbasiert, nicht je Artikel; nie im Produktdatenexport. |
| `itemlifecyclelog` | Statushistorie | entsteht bei jeder Statusänderung (Artikelseite, Import, Sammelbearbeitung) | DB-Export | Nur lesbar; der Import schreibt nur den neuen Status, nie die Historie. |
| `productimportlog` | Importprotokoll | entsteht bei jedem gespeicherten Produktdatenimport | – | Hält nur Prüfsumme, Format, Bereiche, Modi und Zahlen, nie Zellwerte. |

## Merkmalsvorlagen (`templates`, nur lesbar)

Nur im Export Vollständig als Excel-Arbeitsmappe oder CSV-Archiv, als letztes Blatt (ZIP: `templates.csv`, im Manifest unter `readonly`), und nur, wenn eine technische Gruppe der exportierten Artikel eine Vorlage mit Merkmalen hat; nie in JSON Lines. Eine Zeile je Merkmal einer Vorlage, in der Reihenfolge der Vorlagen und ihrer Merkmale. Jeder Import überspringt das Blatt mit einem Hinweis; gepflegt wird eine Vorlage am Artikel unter Eigenschaften › „Vorlage bearbeiten“.

| Feld | Bezeichnung | Typ | Werte / Referenz | Hinweis |
|---|---|---|---|---|
| `technicalgroup` | Technische Produktgruppe | text | → category.title (Pfad) | Pfad der Gruppe, Ebenen getrennt durch „ > “, nie ihre ID; Gruppen ohne eindeutigen Pfad fehlen mit ihrer Vorlage. |
| `settitle` | Merkmalsgruppe | text (255) |  | Titel der Merkmalsgruppe, keine ID. |
| `title` | Bezeichnung | text (255) |  |  |
| `attrkey` | Merkmalsschlüssel | text (64) |  |  |
| `datatype` | Datentyp | text (16) | `text`, `number`, `boolean`, `enum` |  |
| `unitcode` | Einheit | text (32) | `count`, `ratio`, `percent`, `W`, `kW`, `kWh`, `degC`, `K`, `Pa`, `kPa`, `bar`, `m3_h`, `l_s`, `l_min`, `kg_h`, `kg_s`, `kg`, `g`, `mm`, `m`, `m2`, `l`, `m3`, `V`, `A`, `Hz`, `rpm`, `dBA` | Code des Einheitenkatalogs; leer ohne Einheit. |
| `choices` | Auswahlwerte | text |  | JSON-Objekt Code → Bezeichnung, nur beim Datentyp `enum`, sonst leer. |
| `visibility` | Sichtbarkeit | text | `public`, `documents`, `internal` |  |
| `multivalue` | Mehrere Werte | boolean | `0`, `1` |  |
| `filterable` | Filterbar | boolean | `0`, `1` |  |
| `comparable` | Vergleichbar | boolean | `0`, `1` |  |
| `conditionkind` | Bezugsbedingung | text (40) | `rating_point_air_water`, `rating_point_water_water`, `seasonal_efficiency`, `part_load_point`, `integrated_part_load`, `sound_power`, `sound_pressure`, `electrical_supply` | Art der Bezugsbedingung der Werte; leer ohne. |
| `conditionkey` | Schlüssel der Bezugsbedingung | text (64) |  | Schlüssel der Bezugsbedingung, an die die Zeile gebunden ist, ohne Revision (wie `condition` im Blatt *Attribute* vor dem `@`). Leer: Die Zeile gilt für jeden Wert ihres Merkmalsschlüssels, auch für einen Wert unter einer Bezugsbedingung. Mit Schlüssel zählt nur ein Wert unter dieser Bezugsbedingung, gleich in welcher Revision. |

## Lücken (`gaps`, nur lesbar)

Nur im Export *KI*: in Arbeitsmappe und CSV-Archiv nach den Datenblättern (ZIP: `gaps.csv`, im Manifest unter `readonly`), in JSON Lines je Artikel unter `gaps`; nur, wenn die Vorlage einer technischen Gruppe der exportierten Artikel öffentliche Merkmale hat. Eine Zeile je öffentlichem Merkmal der Vorlage der technischen Gruppe eines Artikels, für dessen Schlüssel der Artikel keinen Wert hat, in der Reihenfolge der Artikel und der Vorlage. Interne Merkmale und die Namen von Gruppen und Vorlagen stehen nicht darin. Vorlagenzeilen mit Bezugsbedingung (`conditionkey`) erscheinen vorerst nicht im Blatt; ein Wert unter einer Bezugsbedingung schließt auch die Lücke einer Zeile ohne Bedingung. Jeder Import überspringt das Blatt mit einem Hinweis; ein fehlender Wert wird im Blatt *Attribute* mit Artikelnummer und `attrkey` ergänzt.

| Feld | Bezeichnung | Typ | Werte / Referenz | Hinweis |
|---|---|---|---|---|
| `sku` | Artikelnummer | text (255) | → item.sku | Artikelnummer des Artikels, dem der Wert fehlt. |
| `attrkey` | Merkmalsschlüssel | text (64) |  | Schlüssel des fehlenden Merkmals, wie in der Spalte `attrkey` des Blatts *Attribute*. |
| `settitle` | Merkmalsgruppe | text (255) |  | Titel der Merkmalsgruppe, keine ID. |
| `title` | Bezeichnung | text (255) |  |  |
| `datatype` | Datentyp | text (16) | `text`, `number`, `boolean`, `enum` |  |
| `unitcode` | Einheit | text (32) | `count`, `ratio`, `percent`, `W`, `kW`, `kWh`, `degC`, `K`, `Pa`, `kPa`, `bar`, `m3_h`, `l_s`, `l_min`, `kg_h`, `kg_s`, `kg`, `g`, `mm`, `m`, `m2`, `l`, `m3`, `V`, `A`, `Hz`, `rpm`, `dBA` | Code des Einheitenkatalogs; leer ohne Einheit. |
| `choices` | Auswahlwerte | text |  | Codes der erlaubten Werte als JSON-Liste, ohne Bezeichnungen; nur beim Datentyp `enum`, sonst leer. |

## Hinweise (`hints`, nur lesbar)

Nur im Export *KI*, immer in Arbeitsmappe und CSV-Archiv nach den Datenblättern (ZIP: `hints.csv`, im Manifest unter `readonly`); nie in JSON Lines. Zuerst die Regeln zum Bearbeiten der Datei (ohne Blatt und Spalte), dann eine Zeile je Spalte jedes Datenblatts in der Reihenfolge der Datei, mit Bezeichnung und Hinweis in der Sprache des Benutzers (deutsch oder englisch); Spalten wie `image1url` oder `shoptitle:en_US` erhalten den Hinweis ihres Musters. Jeder Import überspringt das Blatt mit einem Hinweis.

| Feld | Bezeichnung | Typ | Werte / Referenz | Hinweis |
|---|---|---|---|---|
| `sheet` | Blatt | text |  | Titel des Blatts (Arbeitsmappe) oder Name der CSV-Datei; leer bei einer Regel. |
| `column` | Spalte | text |  | Name der Spalte wie in der Kopfzeile; leer bei einer Regel. |
| `label` | Bezeichnung | text |  |  |
| `note` | Hinweis | text |  | Erklärung der Spalte; leer, wenn es keine gibt. |
