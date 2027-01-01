# Produktdaten: Import und Export

Stand 27.12.2026, Version 1.3.2. Beschreibt die vorhandenen Wege; keine produktiven Importe. Alle
Beispielwerte sind synthetisch.

| Datei | Inhalt |
|---|---|
| [field-reference.md](field-reference.md), [field-reference.json](field-reference.json) | Feldreferenz für Menschen und Programme (erzeugt) |
| [templates/](templates/) | leere CSV-Vorlagen und Excel-Vorlage (erzeugt) |
| [templates/examples/](templates/examples/) | dieselben Vorlagen mit synthetischen Beispielen (erzeugt) |
| [templates/proposal/](templates/proposal/) | **nicht unterstützte** Vorschläge zur Lückenliste |
| `field-notes.json`, `examples.json` | Eingaben des Generators: Hinweise (deutsch und englisch), Vorlagenspalten, Beispiele (von Hand gepflegt) |
| `application/modules/items/data/field-hints.php` | Bezeichnung und Hinweis jeder Spalte der Importblätter, deutsch und englisch, für die Hinweise des Produktdatenexports (erzeugt) |

Erzeugt werden Referenz, Vorlagen und Exporthinweise mit `php tools/product-data-reference.php` aus
`install/config/structure.sql`, den Importkonstanten der Artikelmodelle und -dienste, den Artikelformularen und den
Sprachkatalogen; der Generator braucht keine Datenbank. Jeder Hinweis braucht seinen deutschen und englischen Text,
sonst bricht der Generator ab. `tests/items/product-data-reference.php` prüft, dass die eingecheckten Dateien einer neuen
Erzeugung entsprechen.

## Stand der Unterstützung

Stand 27.12.2026. Für die Arbeit an Produktdaten außerhalb von DEWAWI gilt, was die installierte Version kann.
Beschrieben ist 1.3.2: [Unterstützt seit 1.3.0](#1-unterstützt-seit-130), [Neu in 1.3.1](#2-neu-in-131) und
[Neu in 1.3.2](#3-neu-in-132); was 1.2.2 noch anders machte, steht am Ende des ersten Teils.

### 1. Unterstützt seit 1.3.0

- **Importwege:**
  - CSV für Artikel, Attribute und Optionen sowie der Excel-Gesamtimport (Blätter Artikel, Attribute, Optionen)
    laufen über Hochladen, Vorschau und Bestätigung. Gespeichert wird in einer Transaktion.
  - Dazu kommt die CSV-ZIP des Produktdatenexports (siehe [Wieder einlesen](#wieder-einlesen)).
  - Unbekannte Spalten nennt die Vorschau als Hinweis.
- **Felder:** alle Felder der [Feldreferenz](field-reference.md), die als unterstützt geführt sind. Dazu gehören:
  - Marke und Baureihe, per Name (`brand`, `series`) oder per ID (`brandid`, `seriesid`);
  - Hersteller, Steuer, Einheit, Lieferzeit, interne Kategorie und Shopkategorie auch als Name bzw. Pfad, den Hersteller
    auch in Attributen und Optionen (`manufacturer`);
  - Status (`lifecycle`: `in_development`, `active`, `phasing_out`, `discontinued`, `archived`) und Auslaufdatum
    (`discontinuedate`).
- **Leere Zellen:**
  - Eine leere Zelle ändert einen vorhandenen Artikel nicht, in CSV und Excel. Welche Felder leere Zellen leeren
    sollen, wird in der Vorschau je Feld gewählt; Artikelnummer, Titel, Steuer, Status und Währung werden nie geleert.
  - Neue Artikel erhalten für leere Zellen ihre Standardwerte, etwa den Status `active`; sie brauchen einen Titel.
  - Nicht gelieferte Spalten bleiben immer unverändert.
- **Listen:** Attribute, Optionen, Bilder und Downloads eines genannten Artikels werden standardmäßig ergänzt.
  - Einträge der Datei werden hinzugefügt oder aktualisiert, nicht aufgeführte bleiben.
  - Wiedererkannt werden:
    - Attribute mit Schlüssel an `attrkey` und `instancekey`, auch unter geänderter Bezeichnung; ohne Treffer übernimmt
      die Zeile das einzige gespeicherte Attribut gleicher Gruppe und Bezeichnung ohne Schlüssel und setzt dessen
      Schlüssel. Attribute ohne Schlüssel an `set` und `title`; sie übernehmen den Schlüssel ihres gespeicherten
      Attributs, weitere Werte die nächste freie Unterscheidung ab 2. Mehrdeutige Zuordnungen, doppelte Schlüssel und
      ein geänderter Schlüssel beim Ergänzen werden abgelehnt;
    - Berechnungsformeln (`FORM_CALC`) an `title`;
    - Optionen an `set` und `sku` (ohne `sku` an `set` und `title`);
    - Bilder und Downloads an der Datei (`image{n}url` bzw. `media{n}url`).
  - Spalten, die das Blatt nicht enthält, behalten die gespeicherten Werte des wiedererkannten Eintrags.
  - Ein geänderter Attributwert wird als neue Zeile an der Stelle der bisherigen angelegt; die bisherige bleibt
    historisch erhalten.
  - Neue Bilder und Downloads ohne Reihenfolge kommen ans Ende.
  - Ein leerer Titel lässt den gespeicherten stehen, außer *leeren* wurde für die Spalte gewählt. Eine leere
    Bildspalte löscht nichts.
  - Die Vorschau nennt die erhaltenen Einträge und bietet je Liste *Ersetzen* an. Dann erhält jeder genannte Artikel
    genau die gelieferte Liste (ohne die Spalten, die das Blatt nicht enthält). Nicht aufgeführte Einträge werden
    historisiert bzw. ausgeblendet; Dateien bleiben erhalten.
  - Hat ein vorhandener Artikel des Blatts „Artikel“ auf dem Blatt „Attribute“ oder „Optionen“ keine Zeile, bleibt
    seine Liste unverändert. Nur *Ersetzen, auch leere Listen*, in der Vorschau gewählt, leert sie; die Vorschau nennt
    Anzahl und Artikelnummern. Eine Zelle oder ein Sonderwert leert keine Liste. Interne Auswahlmerkmale bleiben wie
    beim *Ersetzen* erhalten, wenn die Datei keine nennt.
  - Artikel, die in der Datei fehlen, bleiben unverändert und werden nie gelöscht.
- **Dateien:**
  - Bild- und Downloaddateien müssen vorher im Medienordner des Mandanten liegen. Der Import prüft sie und lädt nie
    selbst Dateien.
  - Bilder müssen nach ihrem Inhalt Bilddateien sein; Downloads dürfen jeden Dateityp haben.
  - Dieselbe Datei darf je Artikel und Liste nur einmal vorkommen. Titel oder Reihenfolge ohne Datei sind ein Fehler.
- **Shop und Feed:** Artikel-Downloads erscheinen auf der Shop-Artikelseite; der Produktfeed enthält nur Bilder, und
  Artikel ganz ohne Bild fehlen darin.
- **Export:**
  - Der Produktdatenexport liefert die Vorlagenspalten in sieben Profilen, aus der Importseite oder aus der
    Artikelliste (siehe [Export](#export)): als Excel-Arbeitsmappe, als CSV-ZIP mit `manifest.json` oder als JSON Lines.
  - Dazu kommen der Datenbankexport (alle Spalten, mit IDs) und die Exportlisten „Artikel“ und „Lager“ mit festen
    Spalten.
- **Nur in DEWAWI, nicht über Import oder Export:**
  - Artikelbeziehungen (Nachfolger, Ersatz, Alternative, Zubehör, Ersatzteil) auf der Artikelseite;
  - in 1.3.0 die Archivseite ausgelaufener Artikel (`archivepublic`), nur über die Sammelbearbeitung (für 1.3.1 siehe
    unten);
  - Lagerbestand, Tags und Statushistorie;
  - in 1.3.0 die Unterlagen der Dokumentenverwaltung (Datenblätter als Artikel-Downloads gehen über `media{n}url`; für
    1.3.1 siehe unten);
  - Kundengruppen- und Staffelpreise.

**Anders in 1.2.2:**

- Die CSV-Importe schrieben sofort, ohne Vorschau. Leere CSV-Zellen und Spaltennamen in anderer Groß-/Kleinschreibung
  wurden anders behandelt (Upgrade-Hinweise in [CHANGELOG.md](../../CHANGELOG.md)).
- Marke und Baureihe waren nur per ID möglich.
- Einen Export im Format der Vorlagen gab es nicht, und die Exportliste „Artikel“ scheiterte, sobald Artikel vorhanden
  waren.
- Artikel-Downloads erschienen nicht auf der Shop-Artikelseite.

Feldreferenz und Vorlagen entsprechen 1.3.2; neu gegenüber 1.3.0 sind die unter [Neu in 1.3.1](#2-neu-in-131)
und [Neu in 1.3.2](#3-neu-in-132) genannten Spalten und Blätter.

### 2. Neu in 1.3.1

- Archivseite (`archivepublic`) im Profil *Vollständig* und im Import; die Vorschau nennt in der Gruppe *Sichtbarkeit*
  jeden Artikel, der öffentlich wird, nur noch die Archivseite zeigt oder nicht mehr öffentlich ist, und die
  Shop-Adresse eines Artikels, der die Website verlässt: Sie meldet danach „nicht gefunden“, bei ausgelaufenen und
  archivierten Artikeln „dauerhaft entfernt“ (HTTP 410).
- Abweichungsmarke: Preise (`price`, `cost`, `specialprice`), die sich um mehr als 10 % ändern oder 0 werden, stehen
  in der Vorschau zuerst als *Auffällige Preisänderungen*; jede Preisänderung nennt ihre Abweichung in Prozent.
- Prüfhinweise in der Artikelliste (Datenqualität, Stufe 1), siehe unten.
- Blatt *Beziehungen* im Import, siehe unten, und im Export.
- Blatt *Unterlagen* (nur im Profil *Vollständig*, nie im Profil für externe Bearbeitung und KI): ordnet Unterlagen der
  Dokumentenverwaltung per Nummer und Version zu und veröffentlicht sie mit `public` 1 als Download. Die Vorschau
  nennt jede Unterlage, die dadurch öffentlich wird. Der Import legt nie Unterlagen oder Dateien an und löscht keine
  Downloads; Titel, Art, Sprache und Gültigkeit kommen aus der Bibliothek.
- Blatt *Lieferanten* im Import und im Export (nur *Vollständig*), siehe unten: Lieferanten der Artikel per Kontaktnummer (`sku`, `supplier`) mit Artikelnummer des
  Lieferanten, Einkaufspreis und Währung, Mindestmenge, Lieferzeit, Gültigkeit, Notiz und üblichem Lieferanten. Nur mit
  den Rechten, Einkaufspreise zu bearbeiten und Kontakte zu sehen, sonst wird das Blatt abgelehnt. Unbekannte,
  gelöschte, fremde oder mehrdeutige Kontaktnummern sind Fehler; der Import legt keine Kontakte an. Je Artikel
  höchstens ein üblicher Lieferant; *Ersetzen* lässt Lieferanten mit nicht mehr lesbarem Kontakt stehen und zählt sie.
  Das Protokoll hält nur Zahlen.
- Blatt *Konditionen* im Import und im Export (nur *Vollständig*), siehe unten: die Lieferantenkonditionen des Reiters
  *Lieferanten* per Kontaktnummer (`supplier`), für alle Artikel des Lieferanten oder je Hersteller, Marke oder
  Kategorie (`manufacturer`, `brand`, `category` mit Namen bzw. Kategoriepfad, höchstens eine Spalte), mit Art
  (`discount` Rabatt auf den Listenpreis, `net` Nettopreis), Wert, Währung, Gültigkeit und Notiz. Dieselben Rechte wie
  das Blatt *Lieferanten*; der Kontakt muss bei einem Artikel Lieferant sein. Eine Kondition ist erkannt an Lieferant,
  Bereich, Art und Beginn; *Ersetzen* entfernt die nicht aufgeführten Konditionen der genannten Lieferanten (historisch
  erhalten), außer Konditionen mit gelöschtem oder fremdem Hersteller, Marke oder Kategorie, die kein Export nennt.
  Konditionen ändern keinen Einkaufspreis, keine Lieferanten der Artikel und keine Belege.
- Importprotokoll, siehe unten.
- Herstellerpreislisten (Artikel › Import › *Herstellerpreisliste*): übernimmt die Nettopreise einer Herstellerliste
  als Listenpreise mit Liste, Version und Preisstand; nie in `price` oder `cost`. Der Reiter *Preise* des Artikels
  zeigt den aktuellen Listenpreis und die früheren, die Profile *Vollständig* und *Preise* exportieren ihn (nur mit
  dem Recht *Einkaufspreise*).
- Zeitraum des Sonderpreises (`specialpricefrom`, `specialpriceuntil`) im Import und Export.
- Meta-Titel und Meta-Beschreibung des Artikels (`metatitle`, `metadescription`) im Import.
- Technische Merkmale im Blatt *Attribute*: Schlüssel und Unterscheidung mehrerer Werte (`attrkey`, `instancekey`),
  Datentyp und Einheit aus dem festen Einheitenkatalog (`datatype`, `unitcode`), Sichtbarkeit des Merkmals und seiner
  Gruppe (`visibility`, `setvisibility`), Bezugsbedingung und Quelldatensatz als vorhandene Schlüssel mit Revision
  (`condition`, `sourcedataset`). Herkunft und Prüfstand (`origin`, `reviewstate`, `reviewed`) stehen nur im Export;
  der Import markiert keinen Wert als geprüft.
- Technische Produktgruppe (`technicalgroup`) als Pfad einer vorhandenen Gruppe (bei einer Gruppe ohne Obergruppe ihr
  Titel), nie als ID, und im Profil *Vollständig* das nur lesbare Blatt *Merkmalsvorlagen* (siehe [Export](#export));
  Vorlagen werden in DEWAWI gepflegt.
- Übersetzte Websitetexte als Spalten `<feld>:<sprache>` auf dem Blatt *Artikel* (L13), siehe [Export](#export).
- Aktueller Listenpreis des Herstellers in den Profilen *Vollständig* und *Preise* (`listprice`, `listpricecurrency`,
  `listpriceunit`, `listpricedate`, nur lesbar, nur mit dem Recht *Einkaufspreise*).

### 3. Neu in 1.3.2

- Export für einen Hersteller, allein oder beschränkt auf eine Kategorie; Varianten kommen mit ihrem Artikel (siehe
  [Export](#export)).
- Im Profil *KI* die nur lesbaren Blätter *Lücken* (öffentliche Merkmale der Merkmalsvorlage ohne Wert) und *Hinweise*
  (Bearbeitungsregeln und jede Spalte mit Bezeichnung und Hinweis, deutsch oder englisch nach der Sprache des
  Benutzers); kein Import liest sie. Ein fehlendes Merkmal wird als neue Zeile im Blatt *Attribute* der Excel-Datei
  eingetragen, mit Datentyp und Einheitencode aus *Lücken*; das CSV-Archiv nimmt nur die exportierten Zeilen zurück
  und wird mit neuen Zeilen abgelehnt (siehe [Export](#export)).
- Eine zurückgespielte Datei des Profils *KI* (Arbeitsmappe oder ZIP, erkannt am Manifest) speichert neue oder
  geänderte Merkmalswerte als „KI, ungeprüft“; unveränderte Werte behalten Herkunft und Prüfung, und die Vorschau sagt
  das. Die Herkunft „KI“ gibt keine Rechte; geprüft werden die Werte wie bisher am Artikel.
- Neue Artikel mit leeren Zahlenzellen (etwa `shopenabled`, `deliverytime`) erhalten ihre Standardwerte, statt
  abgewiesen zu werden, in einer Arbeitsmappe wie im CSV-Import; vorhandene Artikel behalten bei leeren Zellen einer
  Arbeitsmappe ihre Werte, im CSV-Import wird eine leere Zahlenzelle eines vorhandenen Artikels weiterhin abgewiesen.
- Bei der Größengrenze einer Excel-Datei zählen nur Zellen mit Inhalt; Mappen, deren Spaltenformat bis zur letzten
  Spalte reicht, werden nicht mehr als zu groß abgewiesen. Das gilt für Produktmappen und Herstellerpreislisten; die
  Grenze selbst bleibt gleich.
- Herstellerpreislisten: übliche Spaltennamen wie *Bestellnummer*, *Art.-Nr.*, *EAN* oder *Listenpreis* werden ohne
  Umbenennen gelesen, Netto- oder Rabattspalten (*Nettopreis*, *Net price*, *Sconto*) nie als Listenpreis; die
  Vorschau nennt, welche Spalte wofür gelesen wurde. Sie zählt Zeilen mit mehreren passenden Artikeln oder einem
  Widerspruch als *ungeklärt* und Zeilen ohne Artikel getrennt; übernommen wird aus ihnen nichts. *Neue Fassung* füllt
  Titel, Hersteller, Währung und Preiseinheit der nächsten Liste vor; die Fassung trägt man selbst ein, der
  Preisstand steht wie bei jeder neuen Liste zunächst auf dem heutigen Tag.
- Neue Arten von Bezugsbedingungen (Teillastpunkt nach EN 14825, IPLV nach AHRI 551/591) und bei Luft/Wasser-Punkten
  optional Feuchtkugeltemperatur und Wärmeträger mit Glykolanteil; angelegt werden sie auf der Seite der
  Bezugsbedingungen, im Austausch stehen sie wie jede Bezugsbedingung als Schlüssel mit Revision in `condition`.

Noch offen (nicht zugesagt):

- Angaben der Downloads (Art, Sprache, Revision, Gültigkeit) im Austausch; heute nur im Reiter *Downloads*;
- Medien als eigene Liste (E);
- Hinweise der Importvorschau auf Lücken und Abweichungen gegenüber der Merkmalsvorlage; heute zeigt sie nur die
  Artikelseite;
- weitere Prüfhinweise: fehlende oder beschädigte Bilddateien, Merkmale ohne Einheit (nach dem Einheitenkatalog),
  technische Freigabe und Unterlagen (E);
- Weitere neue Felder wie Staffeln oder Varianten (L14), nur nach einer Schemaentscheidung; übersetzte Websitetexte siehe
  L13.

### Prüfhinweise in der Artikelliste

Der Filter *Prüfung* der Artikelliste zeigt Artikel, deren gespeicherte Daten fehlen oder sich widersprechen. Hinweise
sind nur Hinweise: Sie ändern, veröffentlichen oder sperren nichts, und ein Hinweis verschwindet, sobald die Daten
stimmen. Korrigiert wird wie bisher in der Artikelmaske, mit der Sammelbearbeitung oder über Export und Import.

- **Bedienung:** *Alle Hinweise* oder eine einzelne Regel wählen; der Filter lässt sich mit Suche, Kategorie, Status,
  Marke, Hersteller, Baureihe und Schlagwörtern kombinieren. Über der Liste stehen die Hinweise der übrigen Auswahl je
  Regel mit ihrer Anzahl; ein Klick setzt den Filter. Jede Zeile nennt ihren ersten Grund, weitere als „+N“.
- **Gleiche Treffer:** Sammelbearbeitung, Produktexport und CSV-Export der Liste arbeiten auf denselben Artikeln.
- **Rechte:** Die Liste zeigt nur, was der Benutzer ohnehin sieht. Die Regel *Verkaufspreis unter Einkaufspreis* gibt es
  nur mit dem Recht *Einkaufspreise* (Ansicht); Beträge nennt der Grund nur mit dem Recht, Artikel zu bearbeiten.
- **Unbekannt ist nicht 0:** Geprüft wird auf leere Werte. Nur das Gewicht eines physischen Artikels darf nicht 0 sein.

| Schwere | Regel | Gilt für |
|---|---|---|
| hoch | GTIN oder Herstellerartikelnummer (desselben Herstellers) an mehreren nicht archivierten Artikeln; Varianten einer Familie ausgenommen | Lager- und Streckenartikel |
| hoch | Öffentlich ohne Preis, und die Website hat kein Anfrageformular | öffentliche Artikel |
| hoch | Kein Steuersatz | alle |
| hoch | Öffentlich ohne erreichbare Shop-Kategorie (keine Website, Kategorie fehlt oder ist inaktiv) | öffentliche Artikel |
| hoch | Öffentlich ohne Bild | öffentliche Artikel |
| mittel | Herstellerartikelnummer ohne Hersteller | Lager- und Streckenartikel |
| mittel | GTIN oder Hersteller-GTIN ungültig: nicht 8, 12, 13 oder 14 Ziffern oder falsche Prüfziffer (wie die Prüfung beim Speichern und im Feed) | nicht archivierte Artikel |
| mittel | Keine Kategorie | alle |
| mittel | Auslaufdatum überschritten, Status noch *Aktiv* | alle |
| mittel | Gewicht fehlt oder ist 0 | Lagerartikel; Streckenartikel nur öffentlich |
| mittel | Maße unvollständig (eines gesetzt oder öffentlich, aber nicht alle drei) | wie Gewicht |
| mittel | Versandgewicht oder -maß kleiner als das des Produkts | Lager- und Streckenartikel |
| mittel | Verkaufspreis unter Einkaufspreis | alle |
| mittel | Öffentlich ohne Beschreibung (alle Beschreibungstexte ohne Inhalt) | öffentliche Artikel |
| mittel | Dieselbe Bild- oder Download-Datei mehrfach am Artikel | alle |
| mittel | Derselbe Merkmalswert zweimal unter derselben Bezeichnung und Gruppe (mehrere verschiedene Werte sind richtig) | alle |
| niedrig | *Auslaufend* ohne Auslaufdatum | alle |
| niedrig | Mengeneinheit fehlt | alle |
| niedrig | Sonderpreis nicht unter dem Preis | alle |
| niedrig | Öffentlich ohne Kurzbeschreibung | öffentliche Artikel |
| niedrig | Bild ohne eigenen Titel (der Alternativtext ist dann der Artikeltitel) | alle |
| niedrig | Download ohne Titel (der Link zeigt dann den Dateinamen) | alle |

Öffentlich heißt: im Shop freigegeben, Status *Aktiv* oder *Auslaufend* und einer Website zugeordnet. Dienstleistungen
haben keine Gewichts-, Maß- und Herstellerprüfung. Die Zählung ist eine Abfrage für alle Regeln; bei etwa 13.000
Artikeln dauert sie unter 0,1 s.

### Beziehungen im Import

Das Blatt *Beziehungen* (Excel-Blattname `Beziehungen` oder `relations`, in der ZIP-Datei `relations.csv`) legt
Beziehungen zwischen Artikeln desselben Mandanten an oder ändert sie, wie die Artikelseite unter *Beziehungen*:

- **Spalten:** `sku` (Artikel), `type` (`successor`, `replacement`, `alternative`, `accessory`, `sparepart`,
  `compatible`, `similar`), `relatedsku` (Bezugsartikel), `validfrom` und `validuntil` (`JJJJ-MM-TT` oder `TT.MM.JJJJ`,
  leer: unbegrenzt) und `note` (höchstens 255 Zeichen). Eine Beziehung ist erkannt an Artikel, Bezugsartikel und Typ.
  Beide Artikel müssen im Mandanten bestehen oder in derselben Datei neu angelegt werden.
- **Reihenfolge:** Die Zeilenfolge je Artikel und Typ ist die Reihenfolge auf Artikel- und Produktseite.
- **Fehlende Werte:** Eine fehlende Spalte und eine leere Notiz behalten den gespeicherten Wert.
- **Bestätigung:** Der Import bestätigt nie. Neue Beziehungen und solche mit geändertem Zeitraum sind unbestätigt;
  Nachfolger, Ersatz und *kompatibel* gelten erst, wenn jemand sie auf der Artikelseite bestätigt. Eine geänderte Notiz
  oder Reihenfolge behält die Bestätigung. Die Spalte `approved` des Exports liest der Import nicht; weicht sie ab,
  nennt die Vorschau die Zeilen.
- **Ergänzen oder ersetzen:** Wie bei Attributen ergänzt der Import. Mit *Ersetzen* entfernt er die nicht aufgeführten
  Beziehungen jedes Artikels, der auf dem Blatt steht; die Vorschau zählt sie vorher, bestätigte eigens.
- **Abgelehnt** wird die ganze Datei bei einer unbekannten Art, einer Beziehung eines Artikels zu sich selbst, einer
  unbekannten oder mehrdeutigen Artikelnummer, einem ungültigen Datum oder Zeitraum, einer zu langen Notiz, einer
  doppelten Zeile und einem Nachfolger, der eine Variante des Artikels ist oder einen Kreis schließt; die Vorschau nennt
  Zeile und Grund.

### Importprotokoll

Jeder bestätigte Import, der etwas ändert, hinterlässt einen Eintrag; Vorschauen, abgebrochene, fehlgeschlagene und
unveränderte Importe hinterlassen keinen. Der Eintrag entsteht in derselben Transaktion wie der Import.

- **Inhalt:** Zeitpunkt, Benutzer, SHA-256 und Format der hochgeladenen Datei, die importierten Bereiche, die gewählten
  Listenmodi, die Anzahlen der Vorschau und die Artikel der Datei. Werte, Dateiname und Meldungen speichert er nicht.
- **Anzeige:** Die Importseiten (Excel und CSV) zeigen unter *Letzte Importe* die zehn neuesten Einträge des Mandanten,
  dem die Artikel gehören, mit den ändernden Anzahlen und der Zahl der Artikel. Sichtbar ist das nur mit dem Recht zum
  Import; Namen nennt die Liste nur für Benutzer des eigenen Mandanten, sonst *Benutzer eines anderen Mandanten*.
  Öffentlich und im Export für externe Bearbeitung und KI erscheint das Protokoll nie.
- **Aufbewahrung:** unbegrenzt, Bereinigung folgt; die Frist entscheidet der Betreiber. Einträge werden nur angefügt,
  nie über die Oberfläche geändert oder gelöscht.

### Empfehlung für die externe Katalogarbeit

- **Stabil:** die Spalten der Vorlagen `items.csv`, `attributes.csv`, `options.csv` und `product-data.xlsx` sowie
  alle unterstützten Felder der Feldreferenz. Name und Bedeutung bleiben gleich.
- **Bevorzugt Excel:** eine Datei mit den drei Blättern; die Vorschau zeigt jede Änderung vor dem Speichern.
- **Leere Zellen:** lassen gespeicherte Werte stehen; nicht gepflegte Spalten dürfen leer bleiben oder fehlen.
- **Listen:** Attribute, Optionen, Bilder und Downloads ergänzt der Import. Wer eine Liste bereinigen will, liefert sie
  vollständig und wählt in der Vorschau *Ersetzen*.
- **Marke und Baureihe:** per Name (`brand`, `series`) oder per ID aus DEWAWI (`brandid`, `seriesid`). Baureihen
  findet der Name nur unter den aktiven; die Marke wird nie aus dem Hersteller abgeleitet.
- **Name und ID nebeneinander:** Hersteller, Marke, Baureihe, Steuersatz, Einheit, Kategorie und Shop-Kategorie dürfen
  mit Name (bzw. Pfad) und ID zugleich stehen. Die ID muss zu einem Eintrag dieses Namens gehören und wählt ihn, wenn
  mehrere so heißen; sonst wird die Zeile abgelehnt (`reference_conflict`). Ohne ID wird ein mehrdeutiger Name
  abgelehnt, nie geraten. Die Exporte schreiben die ID nur in Zeilen, deren Name nicht eindeutig ist.
- **Stammdaten vorher anlegen:** Hersteller, Marken, Baureihen, Kategorien, Einheiten und Steuersätze legt der Import
  nie an.
- **Bilder:** Dateien vorher in den Bildordner hochladen. `image{n}url` gibt den Pfad relativ zum Bildordner an, die
  Reihenfolge `image{n}ordering`. `image{n}title` dient als Alt-Text, ohne Titel der Artikelname.
- **Downloads:** Dateien vorher in den Downloadordner hochladen. `media{n}url` gibt den Pfad relativ dazu an,
  `media{n}title` den Linktext (ohne Titel der Dateiname), `media{n}ordering` die Reihenfolge.
- **Status:** nur die fünf Codes. Auslaufende Artikel bekommen `phasing_out` und ein `discontinuedate`. Jede echte
  Statusänderung erscheint in der Statushistorie. Der Status allein macht nichts öffentlich: Shop und Website zeigen
  nur `active` und `phasing_out`, und das nur zusammen mit der Shopfreigabe.
- **Nie über den Import:** Bestände, Kundengruppenpreise sowie Inhalte und Dateien der Dokumentenverwaltung (das Blatt
  *Unterlagen* ordnet nur vorhandene Unterlagen zu).
- **Herstellerpreislisten:** nicht in `price` oder `cost` importieren. `price` ist der eigene Verkaufspreis und `cost`
  der eigene Einkaufspreis. Listenpreise mit Preisstand übernimmt die Seite *Herstellerpreisliste* (Artikel › Import);
  der Artikelimport liest die Spalten `listprice…` nie. Zeilen, die eine Liste offen lässt (ohne passenden Artikel,
  mehrere passende Artikel oder ein Widerspruch), gibt die Vorschau mit *Offene Zeilen herunterladen (CSV)* in den
  Spalten des Artikelimports aus, mit `pricelistline` (Zeile der Liste) und `pricelistreason` (Grund). Für Zeilen ohne
  Artikel die eigene Artikelnummer in `sku` eintragen und die Datei im Artikelimport (CSV) einlesen, dann die Liste
  erneut lesen (Zeilen ohne Artikelnummer lässt der Import mit einem Hinweis aus, die Datei muss nicht gekürzt werden); mehrdeutige und widersprüchliche Zeilen an den genannten Artikeln klären, nicht neu anlegen. Der
  Artikelimport liest `listprice…`, `pricelistline` und `pricelistreason` ohne Wirkung. Eigene Preise pflegt
  das Profil „Preise“; die Vorschau zeigt jede Preisänderung in einer eigenen Gruppe, auffällige (über 10 % oder 0)
  zuerst.
- **Beispiele:** [templates/examples/](templates/examples/) zeigt synthetische Werte. Echte Herstellerdaten,
  Einkaufspreise und Mengen gehören nicht in dieses Verzeichnis.

## 1. Bestandsaufnahme (E2)

### 1.1 Vorhandene Wege

| Weg | Ort in der Oberfläche | Umfang | Format |
|---|---|---|---|
| CSV-Import Artikel | Artikel › Import | Spalten der Tabelle `item` (außer Technik- und Auditfeldern) plus Aliase `id` (nur Prüfung), `manufacturer`, `tax`, `uom`, `category`, `shopcategory`, `technicalgroup`, `dewawidiscount`, eBay-Spalten, `image…`/`media…`-Spalten | UTF-8 (BOM erlaubt), Trennzeichen `,` oder `;`, Feldbegrenzer `"` oder `'`, Kopfzeile Pflicht `sku` |
| CSV-Import Attribute | Artikel › Import › Attribute | `Itematr::IMPORT_FIELDS` + `set` (Gruppe) + `dewawidiscount`; Schlüssel `sku` = Artikelnummer | wie oben; ergänzt die Attributliste jedes genannten Artikels, *Ersetzen* in der Vorschau wählbar |
| CSV-Import Optionen | Artikel › Import › Optionen | `Itemopt::IMPORT_FIELDS` + `OptionRules::FIELDS` + `parentsku`, `set`, `dewawidiscount` | wie oben; ergänzt die Optionsliste jedes genannten Artikels, *Ersetzen* in der Vorschau wählbar |
| Excel-Gesamtimport | Artikel › Import › Excel | dieselben drei Bereiche als Blätter einer XLS/XLSX-Datei, eine Transaktion, Vorschau mit Bestätigung | Blätter frei benennbar, Spalten unabhängig von Groß-/Kleinschreibung |

Die drei CSV-Importe laufen wie der Excel-Import über Hochladen, Vorschau und Bestätigung; eine CSV-Datei ist das einzige Blatt ihres Bereichs. Spaltennamen gelten wie bei Excel unabhängig von Groß-/Kleinschreibung.
| Datenbankexport | Einstellungen › Export (CSV/SQL) | alle Spalten der freigegebenen Tabellen (u. a. `item`, `itematr`, `itematrset`, `itemopt`, `itemoptset`, `media`, `brand`, `itemlifecyclelog`, `category`, `manufacturer`, `slug`, `tag`, `tagentity`, `pricerule`) | CSV UTF-8 mit BOM, `;`, RFC 4180, Formelschutz; SQL als INSERT-Zeilen |
| Exportlisten „Artikel“ und „Lager“ | Einstellungen › Export (Listen) | feste Spalten (Artikel: `id … weight`, Lagerbestand, Kategorietitel, Tags) | CSV UTF-8 mit BOM, `;`, RFC 4180, Formelschutz |
| Technische Datensätze | Produktauslegung | JSON je Datensatz (`TechnicalDataset::importJson`), eigener Vertrag | JSON; nicht Teil des Artikelimports und nicht im Datenbankexport |

### 1.2 Einstufung je Information

Einstufung: **vollständig** = Import und Export vorhanden, verlustfreier Rundlauf grundsätzlich möglich;
**teilweise** = beides vorhanden, aber mit Lücken oder nur über Umwege (z. B. Rohexport mit IDs, die der Import
anders erwartet); **nur Export**; **nur Import**; **nicht implementiert**; **ungeeignet** = vorhanden, aber für einen
maschinenlesbaren Rundlauf nicht verwendbar.

„DB-Export“ meint den Datenbankexport (Rohzeilen, IDs); „Liste“ die Exportliste „Artikel“.

#### Stammdaten

| Information | Speicherort | Import | Export | Einstufung | Bemerkung |
|---|---|---|---|---|---|
| ID | `item.id` | nur Prüfspalte `id` (muss zur SKU gehören, wählt nie den Datensatz) | DB-Export, Liste | teilweise | Zuordnung immer über `sku` |
| Artikelnummer | `item.sku` | Schlüssel; Änderung einer SKU nicht möglich (neue SKU = neuer Artikel) | DB-Export, Liste | vollständig | Leerzeichen am Rand abgelehnt (`sku_space`), mehrdeutige SKUs abgelehnt |
| Herstellernummer | `item.manufacturersku` | ja | DB-Export, Liste | vollständig | |
| GTIN, Hersteller-GTIN | `item.gtin`, `item.manufacturergtin` | ja (Text, keine Prüfziffer) | DB-Export, Liste | vollständig | Prüfziffer nicht validiert |
| Hersteller | `item.manufacturerid` | `manufacturerid` oder Alias `manufacturer` (Name) | DB-Export (ID) | teilweise | Export nur als ID |
| Marke | `item.brandid` (Tabelle `brand`, getrennt vom Hersteller) | `brandid` (ID, Mandant geprüft); `0` entfernt die Zuordnung, eine leere Zelle nur mit Auswahl in der Vorschau | DB-Export (ID) | ja | `brand` per Name, auch neben `brandid`; Marke nie aus dem Hersteller abgeleitet |
| Baureihe | `item.seriesid` → `category` Typ `series` | `seriesid` (ID, Typ `series` geprüft); `0` entfernt die Zuordnung, eine leere Zelle nur mit Auswahl in der Vorschau | DB-Export (ID) | ja | `series` per Name, nur aktive Baureihen, auch neben `seriesid` |
| Modell | – | – | – | nicht implementiert | kein eigenes Feld; heute meist in `title`/`subtitle` oder Attributen |
| Bezeichnung, Untertitel | `item.title`, `item.subtitle` | ja; Platzhalter `#Attribut#` werden aufgelöst | DB-Export; Liste nur `title` | vollständig | Platzhalter-Auflösung ist einseitig (Export liefert aufgelösten Text) |
| Art | `item.type` | ja (`stockItem`, `deliveryItem`, `service`, leer) | DB-Export | vollständig | |
| Einheit | `item.uomid` | `uomid` oder Alias `uom` (Titel) | DB-Export (ID) | teilweise | |
| Herkunft | `item.origincountry`, `item.originregion` | ja (Freitext) | DB-Export | vollständig | kein Länderkatalog |
| Zolltarif | `item.ctn` | ja | DB-Export | vollständig | |
| Gewicht, Maße, Verpackung | `length … weight`, `pack…` | ja (Dezimal, 4 Stellen) | DB-Export; Liste ohne Verpackung | vollständig | Einheit nicht gespeichert (Konvention) |
| Lieferzeit | `item.deliverytime`, `deliverytimeoos` | ID oder Titel | DB-Export (ID) | teilweise | |
| Mindest-/Bestellmenge | `minquantity`, `orderquantity` | ja | DB-Export | vollständig | |

#### Lebenszyklus

| Information | Speicherort | Import | Export | Einstufung | Bemerkung |
|---|---|---|---|---|---|
| Status | `item.lifecycle` | ja, nur die fünf Codes; leer = unverändert bei Bestand, `active` bei Neuanlage | DB-Export (Liste „Artikel“ nicht) | vollständig | ändert nie Preise, technische Daten oder Shopfreigabe; öffentlich nur zusammen mit `shopenabled` |
| Auslaufdatum | `item.discontinuedate` | ja, `YYYY-MM-DD` (real gültig); leer = unverändert, Leeren mit Auswahl in der Vorschau | DB-Export | vollständig | keine Kopplung an den Status (auch bei `active` zulässig) |
| Statushistorie | `itemlifecyclelog` | wird geschrieben (Quelle `import`), nur bei echter Änderung; nicht importierbar | DB-Export | nur Export | bewusst nicht importierbar |
| Nachfolger, Ersatz, Alternative, Zubehör, Ersatzteil | `itemrelation` (seit 1.3.0, Artikelseite) | – | – | nur in DEWAWI | Nachfolger und Ersatz gelten erst nach Bestätigung durch eine Person; Blatt für Import und Export geplant (L2) |
| Historische Nummern | `itemalias` (frühere Artikelnummer, Herstellernummer, GTIN, Modellbezeichnung; Reiter *Beziehungen*) | nur Modellnamen: Spalte `modelnames` des Artikelblatts, mehrere durch `;` getrennt; ergänzt nur, entfernt nie; ein Name, den ein anderer Artikel desselben Herstellers und derselben Baureihe hat oder in der Datei bekommt, wird mit Hinweis zurückgehalten. Übrige Nummern nur auf der Artikelseite; die Herstellerpreisliste gleicht über frühere Herstellernummern ab | `modelnames` in *Vollständig*, *Allgemein* und *Technisch*; DB-Export | teilweise | Artikelliste und Artikelauswahl finden den Artikel über die genaue Nummer. Der Produktdatenimport gleicht nie über diese Nummern ab und nummeriert nicht um: ein SKU-Wechsel ergibt weiter einen neuen Artikel |

#### Preise

| Information | Speicherort | Import | Export | Einstufung | Bemerkung |
|---|---|---|---|---|---|
| Verkaufspreis | `item.price` | ja; leere Zelle behält, Leeren nur mit Auswahl in der Vorschau | DB-Export, Liste | vollständig | |
| Einkaufspreis | `item.cost` | ja; wie Preis | DB-Export | vollständig | |
| Sonderpreis | `item.specialprice` | ja | DB-Export | vollständig | Zeitraum siehe *Gültigkeit* |
| Marge | `item.margin` | ja | DB-Export | vollständig | |
| Listenpreis (Hersteller) | `pricelist`, `itemprice` (Liste, Version, Preisstand) | nur über die Seite *Herstellerpreisliste*, nie über `price` oder `cost` | Spalten `listprice`, `listpricecurrency`, `listpriceunit`, `listpricedate` (nur lesbar) in *Vollständig* und *Preise*, nur mit dem Recht *Einkaufspreise*; DB-Export | vollständig | aktueller Preis aus der jüngsten gültigen Liste; frühere Preise bleiben als Verlauf. Nie in Shop, Feed oder *KI* |
| Kalkulierter Preis | – | `dewawidiscount` rechnet beim Import auf `price` um | – | nur Import (Umrechnung) | nicht gespeichert; Rundlauf verliert die Herkunft |
| Währung | `item.currency` | ja (Mandantenkatalog) | DB-Export, Liste | vollständig | |
| Steuer | `item.taxid` | `taxid` oder Alias `tax` (Satz); leer behält | DB-Export, Liste (ID) | vollständig | |
| Rabattgruppen, Kundengruppen-, Staffelpreise | `pricerule` (regelbasiert) | – | DB-Export | nur Export | keine artikelbezogenen Staffeln |
| Gültigkeit | `item.specialpricefrom`, `item.specialpriceuntil`; Preisregeln: `pricerule.datefrom/dateto` | ja (Sonderpreis); leere Zelle behält, Leeren nur mit Auswahl in der Vorschau | DB-Export | vollständig | Erster und letzter Tag des Sonderpreises, einschließlich; leer: ohne Beginn bzw. Ende; das Ende nicht vor dem Beginn. Außerhalb des Zeitraums gilt der Verkaufspreis |
| Lieferant je Artikel | `itemsupplier` (Reiter *Lieferanten*) | Blatt *Lieferanten* (Abschnitt 2) | DB-Export; Blatt *Lieferanten* (nur *Vollständig*) | vollständig | `item.cost` bleibt der eigene Einkaufspreis |
| Lieferantenkonditionen | `supplierterms` (Reiter *Lieferanten*: Rabatt auf den Listenpreis oder Nettopreis, je Lieferant, Hersteller, Marke oder Kategorie) | Blatt *Konditionen* (Abschnitt 2) | DB-Export; Blatt *Konditionen* (nur *Vollständig*) | vollständig | nur mit den Rechten *Einkaufspreise* und Kontakte; nie in Shop, Feed oder KI-Export |
| Produktionspartner | `item.producerid` → Kontakt des Kontaktmandanten | – (Artikelseite) | Spalte `producer` (nur lesbar, Nummer und Name) in *Vollständig*, nur mit dem Recht, Kontakte anzusehen; DB-Export (ID) | nur Export | nie in *KI*, *Allgemein* oder *Preise* |

#### Kategorien und Shop

| Information | Speicherort | Import | Export | Einstufung | Bemerkung |
|---|---|---|---|---|---|
| Interne Kategorie | `item.catid` | ID oder Pfad `category` („A > B“) | DB-Export (ID), Liste (Titel) | vollständig | genau eine Kategorie |
| Shop, Shopkategorie | `item.shopid`, `item.shopcatid` | ID/Titel bzw. Pfad `shopcategory`; prüft Shopzugehörigkeit | DB-Export | vollständig | |
| Technische Produktgruppe | `item.techgroupid` → Kategorie der Art *technisch* | ab 1.3.1: nur als Pfad `technicalgroup` (Ebenen getrennt durch „ > “), Gruppe des Mandanten, nicht gelöscht; leer = unverändert, entfernen über *Leeren* | Spalte `technicalgroup` in *Vollständig*, DB-Export (ID) | vollständig | bestimmt die Merkmalsvorlage; Merkmalsvorlagen selbst nur lesbar (Blatt *Merkmalsvorlagen*) |
| Mehrfachzuordnung | – (nur Tags) | – | – | nicht implementiert | |
| Tags | `tag`, `tagentity` | – | DB-Export, Liste (Titel) | nur Export | |
| Shopfreigabe | `item.shopenabled` | ja, nur mit gültiger Zuordnung | DB-Export | vollständig | öffentliche Sichtbarkeit zusätzlich nur aktiv/auslaufend |
| Archivseite | `item.archivepublic` | ab 1.3.1: ja, `0`/`1` | Profil *Vollständig*, DB-Export | vollständig | nur ausgelaufene/archivierte Artikel mit Shopfreigabe; Vorschau nennt jede Änderung der Sichtbarkeit |
| Slug | `slug` (je Website, Elternteil = Shopkategorie) | beim ersten Shopbezug aus der SKU angelegt, vorhandener bleibt; nicht setzbar | Spalte `slug` (nur lesbar) in *Vollständig* und *KI*, DB-Export (roh) | teilweise | Weiterleitungen (`slugredirect`) nicht exportiert |
| Versandklasse | `shopitemshipping` → `shopshippingclass.title` | – (Artikelreiter *Versand*) | Spalte `shippingclass` (nur lesbar) in *Vollständig*, DB-Export | nur Export | Pakete je Einheit und getrennter Versand nicht exportiert |
| Marktplätze (eBay) | `ebaylisting` | eBay-Spalten (`ebayuserid`, `ebaycategory1/2`, `ebaystorecategory1/2`) | DB-Export | teilweise | |
| Feed | abgeleitet: `sku`, `title`, `description`, Link, erstes Bild, `price` | – | Feed `/products-<lang>.xml` (nur mit Bild und Shopkategorie) | nur Export | kein Datenaustauschformat |

#### Texte und SEO

| Information | Speicherort | Import | Export | Einstufung | Bemerkung |
|---|---|---|---|---|---|
| Beschreibung, Info, Notizen | `description`, `info`, `notes` | ja | DB-Export; Liste nur `description` | vollständig | |
| Shoptexte (lang/kurz/mini) | `shopdescription`, `shopdescriptionshort`, `shopdescriptionmini` | ja | DB-Export | vollständig | |
| Shoptitel | `shoptitle` | ja | DB-Export | vollständig, aber ohne Nutzung | öffentlich nicht verwendet (H1, Titel, JSON-LD nutzen `title`) |
| Marktplatztexte | `ebaytitle`, `ebaydescription`, `amazontitle`, `amazondescription` | ja | DB-Export | vollständig, aber ohne Nutzung | werden nicht genutzt; in der Feldreferenz als „nicht unterstützt“ geführt, bis entschieden |
| Meta-Titel, Meta-Beschreibung (Artikel) | `item.metatitle`, `item.metadescription` (Reiter *Shop*) | ja; leere Zelle behält, Leeren nur mit Auswahl in der Vorschau | Profile *Vollständig* und *Text*, DB-Export | vollständig | leer: Seitentitel aus Shop-Titel bzw. Bezeichnung, Beschreibung aus der Shop-Beschreibung |
| Strukturierte Daten (JSON-LD Product) | abgeleitet: name, description, sku, image, offers | – | Artikelseite | nur Export | ohne Marke und GTIN |
| Seitenspezifische Texte | – | – | – | nicht implementiert | |
| Mehrsprachigkeit (Websitetexte) | `itemtext` je Sprache, `shopid` 0 = alle Websites der Sprache | ja, Spalten `<feld>:<sprache>` der Sprachen der eigenen Websites; leere Zelle behält, Leeren nur mit Auswahl in der Vorschau; Spalten anderer Sprachen sind unbekannt | Profile *Vollständig* und *Text* (fünf Texte), *KI* (Shoptitel und Shopbeschreibungen) als Spalten `<feld>:<sprache>`; DB-Export | teilweise | nur für eine Website gepflegte Texte nur in der Artikelmaske; Merkmale, Kategorien und CMS-Seiten nicht übersetzt |

#### Technik, Attribute, Optionen

| Information | Speicherort | Import | Export | Einstufung | Bemerkung |
|---|---|---|---|---|---|
| Attribute (Bezeichnung, Wert, Einheit, Beschreibung, Sortierung) | `itematr` | CSV/Excel, Gruppe über `set`; ergänzt die Liste je Artikel (*Ersetzen* wählbar), IDs bleiben bei Übereinstimmung | DB-Export (mit `itemid`, `atrsetid`) | teilweise | Export liefert IDs statt `sku`/`set`; Wert und Einheit sind Text. Die Auslegung liest die Titel `Verdichtermodell`, `Verdichteranzahl`, `Kältekreisläufe`, `Kältemittel` exakt: nicht umbenennen oder übersetzen |
| Attributgruppen | `itematrset` | über `set` (Titel) | DB-Export | teilweise | |
| Schlüssel, Mehrfachwerte, Datentyp, Sichtbarkeit | `itematr.attrkey`, `instancekey`, `datatype`, `visibility`; `itematrset.visibility` | Spalten `attrkey`, `instancekey`, `datatype`, `visibility`, `setvisibility`; leer = unverändert | DB-Export; Profil *Vollständig* alle, *KI* und *Technisch* ohne Sichtbarkeit | teilweise | Werte mit Datentyp `number` mit Punkt, `boolean` 1/0; Filter und Vergleich folgen (PD-02) |
| Einheit von Zahlen | `itematr.unitcode` | Spalte `unitcode` mit dem Code des Einheitenkatalogs (`kW`, `degC`, `m3_h` …); leer = unverändert; macht eine Zeile ein Attribut zur Zahl, ist die Einheit Pflicht, eine schon gespeicherte Zahl ohne Einheit bleibt mit Hinweis | DB-Export; Profil *Vollständig* | teilweise | `uom` bleibt der angezeigte Text; Umrechnung nur innerhalb einer Größe (PD-02 P2) |
| Bezugsbedingung und Quelle eines Werts | `itematr.conditionid`, `sourcedatasetid` | Spalten `condition` und `sourcedataset` als `Schlüssel@Revision` (`a35_w7@1`), nie als ID; nur vorhandene Bezugsbedingungen und an den Artikel gebundene, freigegebene Datensätze, nur bei Merkmalen mit Schlüssel, Quellen nur mit dem Recht für technische Daten; leer = unverändert, auch für die neue Zeile eines geänderten Werts; mehrdeutig und abgelehnt, wenn der Artikel für Schlüssel und Instanz mehrere Werte hat oder die Datei für sie eine Bezugsbedingung nennt (in einer Datei des Profils *KI* gilt die leere Zelle dem Wert ohne Bezugsbedingung, abgelehnt nur, wenn der Artikel für Schlüssel und Instanz nur Werte unter Bezugsbedingungen hat); `conditiontext` liest der Import nicht | DB-Export (IDs); Profil *Vollständig* beide als `Schlüssel@Revision` (`sourcedataset` nur mit dem Recht für technische Daten), *Technisch* nur `condition`, *KI* `condition` und den öffentlichen Text in `conditiontext`, nur bei veröffentlichter Bezugsbedingung (Werte unter einer Bezugsbedingung, die nicht veröffentlicht ist, fehlen im Export *KI*; das Zurückspielen lässt sie unverändert) | teilweise | Prüfstatus und Dokumentquelle (`origin`, `reviewstate`, `reviewed`) setzt der Import nie; diese Spalten liest er ohne Wirkung (PD-02 P3, PE-7a) |
| Technische Datensätze (Verdichter-Polynome, Referenzpunkte, Komponenten, Maschinenkonfiguration, Fluid- und Hydraulikdaten) | `technicaldataset`, `itemtechnicalprofile` | JSON-Archiv und CSV-Vorlagen 01–08 (`configs/technical-import-columns.json`); immer als Entwurf mit Quelle und sha256, Freigabe getrennt | – | nur Import (eigener Vertrag) | revisioniert, feste Einheitenlisten; nicht im DB-Export (Beitrag PRO) |
| Prüf- und Betriebsbedingungen generischer Attribute, Kennwerte nach Norm (COP/SCOP, Schall) | `itematrcondition` (je Mandant, mit Revisionen), am Wert `itematr.conditionid` | nur die Zuordnung am Wert über die Spalte `condition` (siehe oben); Bedingungen selbst nur in der Oberfläche | Spalte `condition` am Wert; DB-Export | teilweise | Kennwerte nach Norm sind Merkmale mit Bezugsbedingung; eine verwendete Revision bleibt unverändert (PD-02 P3) |
| Optionen, Zubehör, Optionsgruppen | `itemopt`, `itemoptset` | CSV/Excel mit `parentsku`, `set`; Regeln `deliverymode … requires` | DB-Export | teilweise | wie Attribute |
| Optionspreise | `itemopt.price` | ja; Preiszustände inklusive/auf Anfrage/nicht verfügbar | DB-Export | teilweise | |
| Varianten | `item.parentid`, `itemvariantopt` | – (Prüfspalte `variantof`: Hinweis bei Abweichung) | `variantof` (Artikelnummer des Elternartikels) in *Vollständig*, *Allgemein* und *KI*; `parentid` im DB-Export, `itemvariantopt` nicht | teilweise | Varianten nur auf der Artikelseite anlegen oder lösen |
| Kompatibilität, Ersatzteile, Empfehlungen | nur `itemopt.recommended`/Regeln | Regeln ja | DB-Export | teilweise | keine Artikelbeziehungen |

#### Medien

Beitrag DAT, Stand 26.12. (aus dem Code und den gezielten Tests).

| Information | Speicherort | Import | Export | Einstufung | Bemerkung |
|---|---|---|---|---|---|
| Bilder mit Reihenfolge und Titel | `media` Typ `image` (`url` relativ zum Bildordner des Mandanten) | `image{n}url/title/ordering`; Datei muss schon vorhanden sein; danach gilt genau die gelieferte Liste: weiter aufgeführte Dateien behalten ihren Eintrag samt Beschreibung und Ziel (nur Titel und Reihenfolge werden übernommen), nicht mehr aufgeführte werden ausgeblendet (`deleted=1`), Dateien bleiben | Spalten `image{n}…` in *Vollständig* und *KI*; DB-Export | teilweise | Beschreibung und Ziel nicht importierbar; sind alle `imageurl`-Zellen einer Zeile leer, wird die Bildliste geleert |
| Alt-Text | – (Shop nutzt `media.title`, ersatzweise Artikeltitel) | über Bildtitel | wie oben | teilweise | kein eigenes Feld, nicht mehrsprachig |
| Downloads | `media` Typ `download` mit Dokumentart, Sprache, Revision und Gültigkeit (`doctype`, `language`, `revision`, `validfrom`, `validuntil`, 002) | `media{n}url/title/ordering`; Art, Sprache, Revision und Gültigkeit nur im Reiter *Downloads* | Spalten `media{n}…` in *Vollständig* und *KI*; DB-Export | teilweise | gepflegt im Reiter *Downloads* des Artikels, der Kategorie und der Baureihe. Die Shop-Artikelseite zeigt die eigenen Downloads, dann die der aktiven Baureihe und der Kategorie, mit Art und Revision am Titel, jede Datei einmal, nur in der Sprache der Website oder ohne Sprache und nur im Gültigkeitszeitraum; die Seite gibt es nur für öffentliche Artikel. Der Produkt-Feed führt nur Bilder. Ältere Medien vom Typ `file` werden nicht verlinkt |
| Unterlagen (Datenblatt, Anleitung, Zertifikat, Konformitätserklärung, Energieetikett, Zeichnung, Ersatzteilliste, Preisliste) | `libraryuse` → `librarydocument` (`doctype`) → `libraryversion` | Blatt `documents` (Nummer, Version, `public`, `ordering`) | Blatt `documents` in *Vollständig* | vollständig | gepflegter Weg für Dokumente; versioniert, mit Gültigkeit und Sprache. Der Import ordnet nur vorhandene Unterlagen zu und veröffentlicht sie mit `public` 1 als Download; er legt nie Unterlagen oder Dateien an |
| Öffentlich/privat | Medienordner `media/…/<Mandant>/images|downloads` ist öffentlich; Unterlagen (`files/library/…`) sind privat | – | – | Regel | ein Import oder Export darf eine Unterlage nie als öffentliche URL führen oder in den Medienordner bringen; Mandant kommt immer aus der Sitzung (`docs/public-media.md`) |
| Dateien selbst | Dateisystem bzw. Unterlagen-Inhalt | nur Prüfung von Pfad, Typ, Dubletten | – | nicht implementiert | Grundsatz: Import legt nie Dateien an oder löscht sie |

### 1.3 Verhalten des Imports (Stand 1.3.1, E4)

| E4 | Stand |
|---|---|
| 1 Bestand eindeutig erkennen | über `sku` im Mandanten; mehrdeutige SKUs, Leerzeichen am Rand und doppelte SKUs in der Datei werden abgelehnt |
| 2 Nummern/IDs nicht ändern | `id` wird nie geschrieben, `sku` nicht umbenannt |
| 3 Nicht gelieferte Felder | bleiben unverändert (nur Spalten der Datei werden geschrieben) |
| 4 Leer vs. bewusst löschen | leere Zellen behalten den Wert; Leeren je Feld in der Vorschau wählbar, nie für Artikelnummer, Titel, Steuer, Status und Währung. Kein Lösch-Marker |
| 5 Fehlende Artikel | werden nie gelöscht oder archiviert |
| 6 Dubletten, falsche Referenzen | erkannt, mit Grund gemeldet |
| 7 Statusänderungen | protokolliert (`itemlifecyclelog`, Quelle `import`) |
| 8 Referenzen im Mandanten | ja (Kategorien, Shop, Hersteller, Marke, Baureihe, Steuer, Einheit, Lager, Lieferzeit, Währung, Medienpfad) |
| 9 Vorschau | CSV und Excel: neue und geänderte Artikel, Feldänderungen mit Namen, geleerte/behaltene Werte, Optionen und Attribute, erhaltene Einträge je Artikel und Berechnungsformeln mit Namen, ähnliche Attributnamen und unbekannte Spalten als Hinweis |
| 10 Fehler mit Grund | ja, je Zeile/Zelle, übersetzt |
| 11 Vorschau ändert nichts | ja, auch keine Probe-Schreibvorgänge |
| 12 Abbruch ohne Teiländerungen | eine Transaktion je Import |
| 13 Änderungen zwischen Vorschau und Durchführung | Prüfsumme über Datei, Auswahl und gesperrten Zustand; abweichend = Ablehnung |
| 14 Parallele Importe/Bearbeitung | Mandantensperre für Importe, Zeilensperren im Zustand; manuelle Bearbeitung ändert den Zustand und erzwingt neue Vorschau |
| 15 Geschützte Felder | nie geleert: Artikelnummer, Titel, Steuer, Status, Währung; Status nur gültige Codes |

Bekannte Grenzen: Ein bewusstes Leeren einer ganzen Liste ist nicht vorgesehen (Vorschlag
`import_action=clear` offen). Den Formelschutz (vorangestelltes `'`) nimmt der Import nur in der CSV-ZIP des Produktdatenexports zurück; die
Arbeitsmappe braucht ihn nicht, in einzelnen CSV-Dateien und im Datenbankexport bleibt er stehen.

### 1.4 Zuarbeit der Fachsitzungen

| Sitzung | Bereich | Stand |
|---|---|---|
| EXP | Exportwege, Format, Formelschutz, Lücken für verlustfreien Rundlauf | eingegangen 23.12., eingearbeitet |
| ART | Status, Historie, Marke, Baureihe, Hersteller; Beziehungen und historische Nummern (geplant) | eingegangen 23.12., eingearbeitet |
| DAT | Medien, Alt-Texte, Dokumentarten, Dateigrundsätze | eingegangen 23.12., eingearbeitet |
| PRO | Technik: Attribute, technische Datensätze, Grenzen | eingegangen 23.12., eingearbeitet |
| SHOP | Shopzuordnung, Slugs, SEO-Felder, mehrsprachige Texte, Feed, Marktplätze | eingegangen 23.12., eingearbeitet |

## 2. Vorlagen und Feldreferenz (E5, E6)

Die Feldreferenz führt je Blatt jedes importierbare Feld mit Bezeichnung (de/en), Typ, Pflicht, zulässigen Werten oder
Referenz, Verhalten einer leeren Zelle (CSV und Excel getrennt), Export, Beispiel und Hinweis. Nie importiert werden die
Felder unter `excluded` (Mandant, Audit, Sperre, Löschung); `id` ist nur Prüfspalte. Felder ohne Nutzung in DEWAWI
(eBay-/Amazon-Texte, `shoptitle`, `video`) stehen als `supported: false` in der Referenz, aber in keiner Vorlage.
Reine Exportspalten ohne gespeicherte Spalte des Blatts (der aktuelle Listenpreis) stehen getrennt unter `export_only`.
Der Abschnitt `pricelist` beschreibt die Datei der Herstellerpreisliste mit den Angaben der Seite, `outside` die Daten
der Artikel, die bewusst nicht ausgetauscht werden, mit dem Ort ihrer Pflege, `read_only` die nur lesbaren Blätter
*Merkmalsvorlagen* des vollständigen Exports sowie *Lücken* und *Hinweise* des Exports *KI*.

Vorlagen (CSV mit `;`, UTF-8; Excel mit den Blättern Artikel, Attribute, Optionen, Beziehungen und Hilfe):

| Vorlage | Spalten | Zweck |
|---|---|---|
| `items.csv` | häufige Stammdaten, Status, Marke/Baureihe (ID), Hersteller, Steuer, Einheit und Kategorie als Name bzw. Pfad | Artikel anlegen und pflegen |
| `attributes.csv` | `sku`, `set`, `title`, `value`, `description`, `uom` | Attributliste je Artikel |
| `options.csv` | `parentsku`, `sku`, `set`, `title`, `description`, `price`, Regeln | Optionsliste je Artikel |
| `relations.csv` | `sku`, `type`, `relatedsku`, Zeitraum, Notiz | Beziehungen je Artikel |
| `documents.csv` | `sku`, `document`, `version`, `public`, `ordering` | Unterlagen der Bibliothek zuordnen (Nummern je Mandant, daher nicht in der Excel-Vorlage) |
| `suppliers.csv` | `sku`, `supplier` (Kontaktnummer), Bestellnummer, Einkaufspreis, Mindestmenge, Lieferzeit, Gültigkeit | Lieferanten je Artikel (Kontaktnummern je Mandant, daher nicht in der Excel-Vorlage) |
| `terms.csv` | `supplier` (Kontaktnummer), `manufacturer`, `brand`, `category`, `type`, `value`, Währung, Gültigkeit, Notiz | Lieferantenkonditionen (Kontaktnummern je Mandant, daher nicht in der Excel-Vorlage) |
| `status.csv`, `status-date.csv` | `sku`, `lifecycle` (und `discontinuedate`) | nur Statuspflege, ändert nichts anderes |
| `product-data.xlsx` | Artikel, Attribute, Optionen, Beziehungen wie oben; Blatt Hilfe mit allen Feldern | Gesamtimport in einem Schritt mit Vorschau |
| `pricelist.csv`, `pricelist.xlsx` | `sku`, `manufacturersku`, `gtin`, `listprice`, `title` | Herstellerpreisliste (eigene Seite, nicht der Produktdatenimport) |

Weitere Felder der Referenz dürfen ergänzt werden. Eine leere Zelle lässt den gespeicherten Wert stehen, außer das
Leeren des Felds ist in der Vorschau gewählt.

Ablauf:

1. Stammdaten vorher anlegen: Hersteller, Kategorien, Einheiten, Steuersätze, Marken, Baureihen. Der Import löst Namen
   und Pfade nur auf und legt nie Stammdaten an.
2. Excel: eine Datei mit allen Blättern hochladen, Vorschau prüfen, bestätigen. Platzhalter wie `#Kälteleistung#` im
   Titel werden aus dem Attributblatt derselben Datei aufgelöst.
3. CSV: Artikel, dann Attribute, dann Optionen, jede Datei mit eigener Vorschau und Bestätigung. Titel mit
   Platzhaltern werden erst aufgelöst, wenn die Attribute gespeichert sind; dafür die Artikeldatei danach noch einmal
   importieren (L12).
4. Statuswechsel mit `status.csv` oder `status-date.csv`: jede echte Änderung wird einmal protokolliert.
5. Eine unveränderte Datei erneut zu importieren schreibt nichts.

## 3. Rundlaufergebnisse (E7)

Gelaufen am 23.12.2026 auf der Entwicklungslinie nach 1.2.2, isoliert über den gemeinsamen Testläufer:
`python3 tests/items/attribute-import-db.py product-roundtrip-db.php` (eigene MariaDB, eigene Mandanten 21 und 22).
Der Rundlauf importiert die Beispieldateien unverändert. Fälle, die schon bestehende Suiten abdecken, sind dort
nachgewiesen und hier nur verwiesen.

| Fall | Ergebnis | Nachweis |
|---|---|---|
| Neuanlage aus den Beispielen (CSV) | 4 Artikel, 7 Attribute, 6 Optionen; Hersteller, Kategoriepfade, Einheit, Steuer per Name aufgelöst | `product-roundtrip-db.php` |
| Excel-Vorlage in einem Schritt | Vorschau ändert nichts; nach Bestätigung dieselben Werte wie der CSV-Weg | `product-roundtrip-db.php` |
| Unveränderter Wiederimport (alle Beispieldateien, Excel) | 0 Schreibvorgänge, Tabellen unverändert, keine neue Statushistorie | `product-roundtrip-db.php` |
| Leere Vorlagen (nur Kopfzeile) | abgelehnt als leere Datei, nichts geschrieben | `product-roundtrip-db.php` |
| Feldänderung, Optionspreis | nur die geänderten Werte; Options-IDs bleiben | `product-roundtrip-db.php` |
| Statuswechsel mit Auslaufdatum | genau ein Historieneintrag (Quelle `import`); Wiederholung schreibt nichts | `product-roundtrip-db.php`, `product-import-db.php` |
| Marke/Baureihe | Statusvorlage und leere `brandid`/`seriesid`-Zellen lassen sie unverändert; Leeren mit Auswahl in der Vorschau entfernt die Zuordnung | `product-roundtrip-db.php` |
| Medien und Beziehungen erhalten | Medien ohne Medienspalten unverändert; Zubehör als Option bleibt; Artikelbeziehungen bleiben ohne Blatt *Beziehungen* unverändert | `product-roundtrip-db.php`, `product-import-db.php`, `product-excel-db.php` | `product-roundtrip-db.php`, `product-import-db.php` |
| Datenbankexport `item` → Import | die CSV des Datenbankexports (BOM, Formelschutz, alle Spalten) importiert als unverändert | `product-roundtrip-db.php` |
| Export eines fremden Mandanten | Prüfspalte `id` lehnt die ganze Datei ab | `product-roundtrip-db.php` |
| Mandantenfremde Referenzen | fremde Marke, Kategorie, Hersteller abgelehnt; nichts gespeichert | `product-roundtrip-db.php`, `product-import-db.php`, `item-master-data-db.php` |
| Fehler und Dubletten | je Zeile/Zelle mit Grund; doppelte und mehrdeutige SKUs abgelehnt | `import-validation-db.php`, `product-import-db.php` |
| Große Dateien | 12 000 Optionen: Erstimport 1,2 s, Wiederimport 0,7 s ohne Schreibvorgang, < 20 Lesezugriffe | `product-import-db.php` |
| Dezimalwerte, Sonderzeichen | Komma/Punkt, 4 Stellen; Umlaute, `°`, Anführungszeichen und `;` im Text bleiben erhalten | `product-roundtrip-db.php`, `attribute-import-db.php` |
| Abbruch und Wiederholung | eingespeiste Datenbankfehler rollen alles zurück; danach gelingt die Wiederholung | `product-import-db.php`, `product-excel-db.php` |
| Mehrsprachigkeit (Websitetexte) | Spalten `<feld>:<sprache>`: geänderte, neue, behaltene und gewählt geleerte Texte, fremde Sprache unbekannt, Text nur einer Website unberührt, zu langer Text lehnt ab, unverändert ohne Schreibvorgang | `product-export-db.php` |

Nicht verlustfrei: Der Datenbankexport von Attributen und Optionen liefert `parentid`/`atrsetid` statt Artikelnummer und
Gruppe und ist so nicht wieder importierbar; dafür gibt es den Produktdatenexport (L3, behoben). Texte, die mit `=`, `+`, `-` oder `@` beginnen, kommen aus dem
Datenbankexport mit vorangestelltem `'` zurück (L5).

## 4. Herstellerpaket (E8)

Offen: Das zu prüfende Herstellerpaket liegt noch nicht vor. Die Prüfung erfolgt nur in einer isolierten Arbeitskopie
gegen Feldreferenz und Vorlagen; berichtet werden nur zusammengefasste Ergebnisse ohne Preise oder vertrauliche Inhalte.

## 5. Lückenliste

Aufwand in Personentagen (PT) inklusive Tests, grob. Die folgenden Lücken sind offen. L10 (Exportliste „Artikel“: Formelschutz, RFC 4180 und Bestandsspalte), L16 (Medienmetadaten beim Ersetzen der Liste), L17 (Artikel-Downloads im Shop) sowie mit PD-01 Paket A L7 (CSV ohne Vorschau), L11 (Zählung des Attributimports) und L18 (unbekannte CSV-Spalten) sowie mit Paket C L1 (Marke und Baureihe per Name) und mit Paket D L3 (Export im Vorlagenformat) und L5 (Formelschutz-Umkehr und CSV ohne Escape-Zeichen) sind in 1.3.0 behoben und entfallen. L8 (Leeren einer ganzen Attribut- oder Optionsliste) ist für 1.3.1 behoben: *Ersetzen, auch leere Listen* in der Vorschau (Abschnitt 2).

| Nr | Lücke | Wirkung | Aufwand | Priorität | Abhängigkeit | Vorschlag |
|---|---|---|---|---|---|---|
| L2 | Artikelbeziehungen (Nachfolger, Ersatz, Alternative, Zubehör, Ersatzteil, kompatibel, ähnlich) | ausgelaufene Artikel ohne Verweis auf Nachfolger | 2–3 PT | hoch | ART (`itemrelation` seit 1.3.0, ohne Schema) | Import und Export umgesetzt: Blatt *Beziehungen* ([Vorlage](templates/relations.csv)), ergänzen oder je Artikel ersetzen, nie bestätigen. Automatische Vorschläge „ähnlich“ werden nie gespeichert |
| L4 | Medien nur als nummerierte Spalten; eine leere `imageurl`-Zelle leert die Bildliste | Datenverlust bei unvollständigen Dateien | 2 PT | mittel | DAT, Entscheidung (Koordination) | eigene Liste `media` ([Vorschlag](templates/proposal/media.csv)); leere Zelle ohne Wirkung, Leeren nur ausdrücklich |
| L6 | Unterlagen (Datenblatt, Anleitung …) nicht zuordenbar | Dokumente nur von Hand je Artikel | 2–3 PT | mittel | DAT | Liste `documents` ([Vorschlag](templates/proposal/documents.csv)) ordnet vorhandene Unterlagen zu; nie öffentliche URLs, Dateien nie aus dem Import |
| L9 | Vorschau zeigt Slug- und Weiterleitungsänderungen nicht | Shop-Adresse ändert sich unerwartet | 1 PT | niedrig | SHOP | Änderung der Shopkategorie in der Vorschau mit alter und neuer Adresse |
| L12 | Platzhalter im CSV-Ablauf erst nach dem Attributimport | zweiter Artikelimport nötig | 0,5 PT | niedrig | – | dokumentiert (Abschnitt 2); optional Hinweis im Ergebnis |
| L13 | Mehrsprachigkeit | Websitetexte je Sprache (`itemtext`, 012) im Austausch; Texte nur einer Website, Merkmale und Kategorien nicht | teilweise | mittel | W-02 | Merkmale/Kategorien nach Entscheidung D |
| L14 | Neue Felder: Staffeln, Modell, historische Nummern, Varianten (Listenpreis, Zeitraum des Sonderpreises, Meta-Titel/-Beschreibung sowie Datentyp, Einheit und Bezugsbedingung der Attribute sind für 1.3.1 umgesetzt, Abschnitt 2) | nicht abbildbar | je 1–5 PT | offen | Schema (nicht freigegeben) | einzeln entscheiden |
| L15 | GTIN-Prüfziffer nicht geprüft | Tippfehler unbemerkt | 0,5 PT | niedrig | – | Prüfziffer als Hinweis, nicht als Fehler |
| L19 | Bestand und Tags nicht über den Stammdatenimport | – | – | Regel | ART (Z-01) | bleibt so: Bestand ändert sich nur über Lagerbuchungen, nie über den Artikelimport; Tags über die Artikelpflege |

## Export

Die Excel-Importseite exportiert alle Artikel, eine Kategorie samt Unterkategorien oder die Artikel eines Herstellers
(mit einer Kategorie: nur die des Herstellers darin), Varianten als eigene Zeilen nach ihrem Artikel, in einem der
Profile von `Items_Service_ProductProfiles`:

- als Excel-Arbeitsmappe mit den Blättern der Vorlage (`Artikel`, `Attribute`, `Optionen`, `Beziehungen`), reinen Textzellen und der
  Kennung in der Dokumenteigenschaft `dewawi-product-data`,
- als CSV-Dateien mit `manifest.json`, deren führender Apostroph umkehrbar ist (`DEEC_List::restoreFormula()`), oder
- als JSON Lines (`.jsonl`, UTF-8 ohne BOM) nur zum Weitergeben: je Artikel eine Zeile mit den Spalten des Artikelblatts
  und den Einträgen der übrigen Blätter des Profils unter `attributes`, `options` und `relations`. Die Werte stehen wie gespeichert
  darin, als Text, `null` für leere Felder und ohne Formelschutz; es gelten die Grenzen der CSV-Dateien. Der Import liest
  JSON Lines nicht.

Im Profil *Vollständig* enthalten Arbeitsmappe und CSV-Archiv zuletzt das nur lesbare Blatt *Merkmalsvorlagen*
(`templates.csv`, im Manifest unter `readonly`) mit den Vorlagen der technischen Produktgruppen der exportierten Artikel;
jeder Import überspringt es mit einem Hinweis ([Feldreferenz](field-reference.md#merkmalsvorlagen-templates-nur-lesbar)).

Im Profil *KI* nennt das nur lesbare Blatt *Lücken* (`gaps.csv`, in JSON Lines je Artikel unter `gaps`) je Artikel die
öffentlichen Merkmale der Vorlage seiner technischen Produktgruppe, für die er noch keinen Wert hat, mit Datentyp,
Einheit und den erlaubten Codes einer Auswahl; interne Merkmale und die Namen von Gruppen und Vorlagen stehen nicht
darin. Ein fehlendes Merkmal wird als neue Zeile im Blatt *Attribute* der Excel-Datei eingetragen, mit Datentyp und
Einheitencode aus *Lücken*; das CSV-Archiv nimmt nur die exportierten Zeilen zurück und wird mit neuen Zeilen
abgelehnt. Das Blatt selbst liest kein Import ([Feldreferenz](field-reference.md#lücken-gaps-nur-lesbar)).
Das ebenfalls nur lesbare Blatt *Hinweise* (`hints.csv`, nicht in JSON Lines) erklärt zuerst das Bearbeiten der
Datei und dann jede Spalte der Datenblätter mit Bezeichnung und Hinweis in der Sprache des Benutzers
([Feldreferenz](field-reference.md#hinweise-hints-nur-lesbar)).

Die Artikelliste exportiert mit *Exportieren* die ausgewählten Artikel oder alle Treffer ihres Filters
(`Items_Service_ItemSelection`), jeweils mit ihren Varianten, in denselben Profilen und Formaten. Eine Auswahl über
den Zeilen, die der Import liest, wird ganz abgelehnt, nicht gekürzt.

Exportieren darf, wer Artikel ansehen darf; die Datei enthält nur, was die Artikelseite zeigt: Einkaufspreis und Marge
nur mit dem Recht *Einkaufspreise* (Ansicht). Ändern lassen sie sich im Import nur mit dessen Recht *Bearbeiten*; ohne
dieses lehnt die Vorschau jede Zeile ab, die einen Einkaufspreis ändert, und ein unveränderter Wert bleibt erlaubt. Interne Merkmale stehen
nur im vollständigen Export. Das Profil *KI* ist für Leser außerhalb von DEWAWI gedacht: Hersteller, Marke, Baureihe,
Kategorie, Shop-Kategorie, Steuersatz und Einheit stehen darin mit Namen statt IDs, wie im Profil *Allgemein*, ebenso
der Hersteller in Attributen und Optionen; nur wo ein Name nicht eindeutig ist, steht die ID in der Spalte daneben. Es
enthält keine Einkaufsdaten, Notizen, Preiskonditionen und internen Arbeitsfelder (Lagerführung, Meldebestand, Lager,
Shop, Marktplatzkategorien, Anheften) und Merkmalswerte unter einer Bezugsbedingung nur, wenn diese veröffentlicht ist,
mit `condition` als `Schlüssel@Revision` und dem öffentlichen Text in `conditiontext`; die übrigen fehlen, und das
Zurückspielen lässt sie unverändert. Das Profil *Technik* führt im Blatt `Attribute` keine Preise und
Preiskonditionen. Die Profile *Allgemein* und *Technik* (auf der Exportseite „Maße, Gewichte und Merkmale“) enthalten
auch Merkmalswerte an internen Betriebspunkten (Werte unter einer Bezugsbedingung), *Technik* mit deren Schlüssel; sie
sind nicht für Leser außerhalb des Unternehmens gedacht, dafür dient das Profil *KI*.

Das Blatt *Beziehungen* steht in den Profilen *Vollständig*, *Allgemein* und *KI*, je Artikel nach Art und in der
Reihenfolge der Artikelseite; Beziehungen zu gelöschten Artikeln fehlen, abgelaufene sind enthalten. *Allgemein*
lässt die Spalte `approved` weg. *KI* lässt Notiz und Bestätigung weg und dazu unbestätigte Nachfolger, Ersatz und
*kompatibel*, damit nichts als geprüft gelesen wird, was niemand bestätigt hat. Der unveränderte Wiederimport ändert an
den Beziehungen nichts, auch nicht ihre Bestätigung.

Das Blatt *Lieferanten* steht nur im Profil *Vollständig* und nur für Benutzer mit den Rechten, Einkaufspreise und
Kontakte anzusehen; fehlt eines, fehlt das ganze Blatt. Es nennt je Artikel seine Lieferanten wie der Reiter
*Lieferanten*, den üblichen zuerst, mit Kontaktnummer (`supplier`), dem nur lesbaren Namen (`suppliername`) und den
Werten des Reiters. Lieferanten mit gelöschtem oder fremdem Kontakt fehlen; *Ersetzen* lässt sie im Import stehen. Der
unveränderte Wiederimport ändert an den Lieferanten nichts.

Das Blatt *Konditionen* steht unter denselben Bedingungen im Profil *Vollständig*. Es nennt alle Konditionen der
Lieferanten der exportierten Artikel, jede einmal: zuerst die, die für einen exportierten Artikel gelten (Lieferant des
Artikels, Bereich alle Artikel oder Hersteller, Marke bzw. Kategorie des Artikels), danach die übrigen dieser
Lieferanten. So entfernt *Ersetzen* beim Wiederimport eines Teilexports nichts, was die Datei nicht gezeigt hat. JSON
Lines nennen eine Kondition bei jedem Artikel, für den sie gilt. Hersteller und Marke stehen mit Namen, die Kategorie mit
ihrem Pfad. Ist ein Name im Mandanten nicht eindeutig, lehnt der Wiederimport die Zeile ab, statt die Kondition auf alle
Artikel auszuweiten. Konditionen mit gelöschtem oder fremdem Kontakt oder mit gelöschtem oder fremdem Hersteller, Marke
bzw. Kategorie fehlen; der Import behält sie.

Fehlende Spalten lässt der Wiederimport unverändert. Liest man eine Datei eines anderen Profils mit
*Ersetzen* der Attribute wieder ein, behält der Import die gespeicherten internen Merkmale jedes Artikels der Datei und
nennt sie in der Vorschau
([interne Merkmale](../bergcold-attributes.md)). Eine Datei, die der Import nicht wieder einlesen könnte (Zeilen,
Zellen, Spalten, Größe), wird nicht erstellt; ein Wert über 32.767 Zeichen, den Excel kürzen würde, verhindert die
Arbeitsmappe mit Artikel und Spalte in der Meldung (CSV hat diese Grenze nicht).

Die Arbeitsmappe schreibt `Items_Service_ProductWorkbook` zeilenweise statt PhpSpreadsheet, das für die 400.000 Zellen
des Imports rund 330 MB statt der üblichen 128 MB bräuchte (AGENTS.md: keine parallele Implementierung ohne
nachgewiesenen Bedarf); gelesen wird sie weiter mit PhpSpreadsheet.

Das Artikelblatt nennt zusätzlich nur lesbar den Elternartikel einer Variante (`variantof`), die Adresse des Artikels
auf seiner Website (`slug`, nicht in *Allgemein*), seine Versandklasse (`shippingclass`, nur *Vollständig*) und
seinen Produktionspartner (`producer`, nur *Vollständig* und nur mit dem Recht, Kontakte anzusehen). Der Import
ändert daran nichts.

Grenzen: Die Variantenzuordnung ist keine Importspalte, in einem anderen Mandanten wird eine Variante ein eigener
Artikel. eBay-Angebote werden nicht exportiert.

### Wieder einlesen

Arbeitsmappe und ZIP-Datei liest dieselbe Importseite wieder ein, mit Vorschau und Bestätigung wie jede andere Datei
(JSON Lines nicht):

- Die **Arbeitsmappe** darf bearbeitet werden.
- Die **ZIP-Datei** ist für den unveränderten Rundlauf da (Sicherung, Übertragung, Wiederherstellen eines Stands). Der
  Import liest sie nur, wenn Einträge, Spalten und Zeilenzahl genau ihrer `manifest.json` entsprechen; sonst lehnt er
  die ganze Datei mit dem Grund ab (etwa „Unerwarteter oder doppelter Eintrag (__MACOSX/…)“ oder „Die Zeilenzahl stimmt
  nicht mit dem Export überein (items.csv)“) und liest nichts davon. Zum Bearbeiten die Arbeitsmappe verwenden oder
  einzelne CSV-Dateien über den CSV-Import ihres Bereichs einlesen; dort bleibt ein führender Apostroph stehen.
- Grenzen der ZIP-Datei: genau die Einträge des Exports (`items.csv`, `attributes.csv`, `options.csv`, soweit
  exportiert, und `manifest.json`), unverschlüsselt, gespeichert oder mit Deflate komprimiert, je CSV-Datei höchstens
  die Grenze des CSV-Imports, das Manifest höchstens 64 KiB, Kompressionsverhältnis höchstens 200. Entpackt wird nichts;
  die Einträge werden nur im Speicher gelesen (`Items_Service_ProductArchive`).
- In Dateien des Produktdatenexports (Kennung in der Dokumenteigenschaft bzw. im Manifest) ersetzt der Import keine
  `#Platzhalter#`: Die Texte sind gespeicherte Texte und werden wörtlich übernommen; die Vorschau sagt das in einer
  Zeile. Die Kennung gewährt sonst nichts: Listenmodus, Leeren und alle Prüfungen gelten wie bei jeder Datei, und eine
  nicht lesbare Kennung macht die Arbeitsmappe zu einer gewöhnlichen.

### Speicherbedarf

Gemessen je Anfrage in einem frischen PHP-Prozess mit synthetischen Daten (Stand 25.12.2026); die Spitze gilt für
Vorschau und Speichern gleichermaßen:

| Datei | Spitze | Dauer je Anfrage |
|---|---|---|
| Katalog in MAXA-Größe (535 Artikel mit Attributen und Optionen), Arbeitsmappe, Wiederimport | 169 MB | – |
| derselbe Katalog als ZIP-Datei | 128 MB | – |
| 500 Artikel einer Kategorie in einem Mandanten mit 10.000 Artikeln, Arbeitsmappe, Wiederimport | 163 MB | 9,5 s Vorschau, 11,8 s Speichern |
| dieselbe Kategorie als ZIP-Datei | 124 MB | 7,1 s Vorschau, 9,3 s Speichern |
| dieselbe Kategorie, Erstimport | 142 MB | 4,6 s Vorschau, 7,9 s Speichern |

- **Anforderung:** PHP-`memory_limit` von 256 MB für Dateien in MAXA-Größe (rund 87 MB Reserve), 512 MB für Mandanten
  mit 10.000 Artikeln, deren Dateien je Kategorie eingelesen werden. Die ZIP-Datei braucht weniger als die
  Arbeitsmappe.
- **Zu wenig Speicher:** Beim Lesen bricht der Import 32 MB vor der Grenze ab und meldet, dass die Arbeitsmappe Größe,
  Komplexität oder verfügbare Ressourcen überschreitet. Reicht der Speicher später nicht, endet die Anfrage mit einem
  Fehler. In beiden Fällen wird nichts gespeichert, weil Vorschau und Speichern in einer Transaktion laufen, die ohne
  Abschluss zurückgerollt wird. Abhilfe: das Limit erhöhen oder die Datei teilen.
- Große Bestände in Teilen bearbeiten, etwa je Kategorie: Ein Export ohne Auswahl, der die Grenzen des Imports
  überschreiten würde, wird abgelehnt.
