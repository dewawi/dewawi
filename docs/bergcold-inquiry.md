# BERGCOLD-Modellvergleich und Anfrageintegration

## Tatsächlich unterstützter Umfang

Die Auswahlmethode `bergcold` ist opt-in pro bestehendem Anfrageformular. Sie erfasst Wasseraustritt, Umgebung und benötigte Kälteleistung in kW und speichert eine normale Anfrage zur manuellen Prüfung. Bestehende CSRF-, Anfrage-Token-, Ratenlimit-, Replay-, Kontakt- und Navigationsverfahren bleiben aktiv. `form_calc`, Katalog und Variantenkonfiguration behalten ihre bisherigen Pfade.

Der im Auftrag ausdrücklich erlaubte **interne Auswahlpfad** ist implementiert. Ohne explizite Website-Publikation erhalten anonyme Kunden keine Modellberechnungen. Die nachfolgend implementierte, standardmäßig gesperrte öffentliche Auswahl ist in [bergcold-publication.md](bergcold-publication.md) dokumentiert. Ein berechtigter Mitarbeiter öffnet die Anfrage und folgt „BERGCOLD-Modelle vergleichen“. Der vorhandene private Endpunkt `/contacts/inquiry/select/id/<id>?bergcold=1` zeigt alle vollständig berechenbaren, explizit zugeordneten Maschinen und Stufen. Eine bewusste POST-Auswahl speichert den Nachweis in derselben Anfrage.

`Items_Service_BergcoldSelection` verwendet den gemeinsamen Berechnungspfad von `evaluateBergcold()` und die vorhandene D3-/Summenberechnung. ARN, SRS, TGS oder weitere explizit zugeordnete Artikel werden anhand ihrer echten Artikelnummern aufgelöst; es gibt weder einen Serienfilter noch feste Produktiv-IDs. Neue interne Vergleiche erzeugen aus den [aktuellen Artikelattributen](bergcold-attributes.md) ausschließlich die erste Vollaststufe `full`; bestehende historische Stufennachweise bleiben erhalten. Die Anzahl aktiver Verdichter folgt den belegten physischen Instanzen, die Kreiszahl wird nur mit ausdrücklichem Quellenbeleg übernommen. Jede Stufe bleibt hinsichtlich einer technischen Betriebsfreigabe ungeprüft. Es werden keine Bestückungen oder Stufen aus Artikelbezeichnungen abgeleitet.

Die Darstellung enthält Artikelnummer und Namen, Verdichter-Kälteleistung, vorzeichenbehaftete Abweichung in kW und Prozent, Verdichter-/Kreiszahl, Stufe, Verdichterleistungsaufnahme und COP. Te/Tc und die festen Annäherungen 5/15 K bleiben nachvollziehbar. Alle mathematisch vollständigen Alternativen ober- und unterhalb des Bedarfs bleiben sichtbar. Die Rangfolge ist: kleinster absoluter Leistungsabstand, bei Gleichstand zuerst oberhalb/am Bedarf, dann binäre Artikelnummer und Stufenkennung. Es gibt kein Toleranzband und keine Begrenzung auf zwei Vorschläge. Unberechenbare Zuordnungen werden mit Diagnose aufgeführt; sie verhindern keine unabhängigen gültigen Alternativen. Ein mehrdeutiger Katalog wird insgesamt abgewiesen.

Der Grundpreis wird nur aus dem aktuellen berechtigten Artikelbestand übernommen, wenn er positiv ist und eine aktive Währung desselben Artikeleigentümers besitzt. Sonderpreise, Rabattregeln und Optionen werden nicht angenommen. Fehlende Preise bleiben `null`; es gibt keinen Nullpreis-Platzhalter. Auch ein angezeigter Artikelgrundpreis ist kaufmännisch ungeprüft und kein freigegebenes Angebot.

## Öffentliche Berechnung bleibt ohne Publikation gesperrt

Private technische Rechte, ein technischer Entwurfs-/Freigabestatus und `shopenabled` allein erlauben keine öffentliche Verwertung. Der separate, eng begrenzte Site-Adapter und sein mandanten-/websitegebundener Publikationsvertrag sind in [bergcold-publication.md](bergcold-publication.md) beschrieben. Es gibt keine automatische Veröffentlichung oder technische Freigabe.

Ohne diese explizite gültige Konfiguration liefert die öffentliche Methode weiterhin `bergcold_publication_required`, `eligible=false`, keine Kandidaten und keine Preise. Eingeschleuste Kandidatenkennungen werden abgewiesen; die normale manuelle Anfrage bleibt möglich. Private Revisions-/Quellennachweise werden auch beim Replay aus öffentlichen Sitzungsdaten entfernt. Mit gültiger Publikation bleiben Ergebnisse ausdrücklich vorläufige Verdichterbeiträge und führen zu keinem automatischen Angebot.

## Konfiguration ohne Änderung bestehender Formulare

Es wurde kein bestehendes oder produktives Formular umkonfiguriert. Ein später ausdrücklich eingerichtetes Formular verwendet drei erforderliche, bedingungslose `number`-Felder ohne numerischen Ausgabefilter (`format`): Wasseraustritt und Umgebung mit `unit: "°C"`, Bedarf mit `unit: "kW"`. Die Anforderungsfelder stehen spätestens im konfigurierten `step`; ein folgender Schritt enthält das leere optionale Hidden-Feld `item_field`. Dieses Feld bleibt ohne explizite gültige Publikation leer; andernfalls übernimmt es ausschließlich die serverseitig geprüfte Kandidatenkennung.

Beispiel für `_settings.selection` mit frei gewählten Feldnamen; Katalogreferenzen sind durch den Datenverantwortlichen zu ersetzen:

```json
{
  "method": "bergcold",
  "automatic_quote": false,
  "step": "requirements",
  "item_field": "bergcold_choice",
  "water_field": "water",
  "ambient_field": "ambient",
  "capacity_field": "load",
  "catalog_key": "reviewed:catalog:key",
  "catalog_revision": 1,
  "catalog_sha256": "<sha256-of-normalized-reviewed-catalog>"
}
```

`automatic_quote=true` wird für diese Methode abgewiesen. Die üblichen nachfolgenden Kontakt- und Datenschutzfelder werden weiter durch das dynamische Formular geprüft. Dezimalkommas werden wie in vorhandenen Formularen angenommen. Nicht endliche, ungültige oder zu genaue Temperaturwerte, `Te >= Tc`, Werte am/unter dem absoluten Nullpunkt und nicht positive Bedarfe werden abgewiesen. Die Annäherungsrechnung bleibt im vorhandenen BERGCOLD-Dienst zentral; der Vergleich implementiert keine zweite mathematische Engine.

## Interne Attributquelle und Rechte

Neue interne Vergleiche lesen keinen manuell gepflegten Katalog mehr. `Items_Service_BergcoldAttributes` bildet das vorhandene Katalogobjekt aus `itematr`, eindeutiger Verdichter-SKU und ausdrücklich aktivem Kennlinienarchiv mit ausgewählten Bedingungen. Der genaue Feld-, Quellen- und Revisionsvertrag ist in [bergcold-attributes.md](bergcold-attributes.md) beschrieben. Die öffentliche Auswahl verwendet die Datenbankkonfiguration aus Migration 006 ([product-selection.md](product-selection.md)); `DEWAWI_BERGCOLD_CATALOG_DIR` und dateibasierte Formular-Katalogreferenzen betreffen nur Altinstallationen und die kontrollierte Quellenübernahme. Historische Nachweise benötigen diese Dateien nicht.

Es gelten die bestehende interne Allowlist `DEWAWI_SELECTION_INTERNAL_CLIENTS` und die bestehenden privaten Prüfungsrechte: aktiver authentifizierter Benutzer, autorisierte Mandanten-/Eltern-Kind-Kontexte, `contacts/contact/view`, `items/item/view`, `items/technicaldataset/view` und `review`. Berechnung mathematischer Referenzen benötigt zusätzlich die unveränderten D3-Rechte `items/technicaldataset/import` und `items/item/edit`. Speichern erfordert `contacts/contact/edit` und `items/technicaldataset/review`. Bereits gespeicherte historische Nachweise können ohne erneute Berechnung mit den Leserechten des internen Prüfungsbereichs geöffnet werden. Site-Kontexte bleiben für diese privaten Diensteinstiege gesperrt. Die Allowlist ist keine neue SaaS-Berechtigung.

## Nachweis und Unveränderlichkeit

Die Anfrage wird weiter in `shopinquirydata` gespeichert. Der interne Auswahlvorgang ergänzt einmalig `_selection.bergcold`; bestehende Kundeneingaben und Kontakt-/Belegverknüpfungen werden nicht ersetzt. Es gibt keine Migration, zweite Revisionshistorie oder neuen technischen Import.

Der Nachweis enthält ursprüngliche und normalisierte Eingaben, feste Annäherungen, Te/Tc, Anfrage-/Formular-/Website-/Mandantenbindung, Hash der damaligen Formularkonfiguration, Katalogidentität, Maschinenidentität, Stufenbeleg, jeden Verdichter mit exakter technischer Revision und Payload-Hash, Kennliniensatz, Bedingungen, Temperaturbezug, elektrische Angaben, Grenzdiagnosen, mathematische Einzel-/Summenwerte und Berechnungsversionen. Technischer und kaufmännischer Prüfstand bleiben ausdrücklich offen. Eine vorhandene R410A→R454B-Planungszuordnung aus D3 wird mitgeführt und angezeigt; sie erteilt keine reale Maschinenfreigabe. Koeffizienten oder komplette private Datensätze werden nicht eingebettet.

Ein Kandidatennachweis ist auf 64 KiB begrenzt; der gespeicherte Umschlag einschließlich Originaleingaben/Metadaten besitzt eine zusätzliche Integritätsprüfung und eine feste Größenbegrenzung. Zusätzlich darf die vollständige Anfrage einschließlich aller ursprünglichen Kundendaten höchstens 65.535 Bytes für die bestehende `TEXT`-Spalte beanspruchen. Reicht dieser Platz nicht, bleibt die Anfrage unverändert und die Speicherung wird mit ausdrücklichem Prüfhinweis abgewiesen; es gibt keine Kürzung oder Schemaerweiterung. Die Browserauswahl sendet nur eine Kandidaten-Prüfsumme und CSRF-Token. Vor Speicherung wird die Auswahl vollständig neu gebildet. Die abschließende Attributauflösung, Berechnung und Speicherung laufen unter den bestehenden CSV-/technischen Mandantensperren und derselben Transaktion. Artikel-/Revisions-/Freigabezustände, aktueller Preis, Anfrage und aktuelle Formularkonfiguration werden erneut geprüft. Bereits verknüpfte Angebote und abgeschlossene Anfragen werden nicht verändert.

Wiederholung derselben gespeicherten Auswahl ist idempotent, auch wenn ihre damaligen Kennlinien später zurückgezogen werden. Eine andere Auswahl überschreibt den gespeicherten Nachweis nicht. Die Kandidaten-Prüfsumme ist zusätzlich an Anfrage-ID und Formularhash gebunden und kann nicht für eine andere Anfrage wiederverwendet werden. Geänderte Kennlinien, Preise oder Bedingungen vor der ersten Speicherung erzeugen einen Konflikt. Nach Speicherung werden historische Werte bei Wiederöffnung nicht neu gerechnet; der aktuelle technische Freigabestand wird dabei ausdrücklich nicht behauptet. Manipulierte oder auf eine andere Anfrage übertragene Nachweise werden abgewiesen.

`eligible` bleibt öffentlich und intern immer `false`. Der vorhandene manuelle Kontakt-/Angebotsworkflow bleibt verfügbar. Ein Angebot entsteht ausschließlich als Entwurf durch die ausdrückliche Mitarbeiteraktion „Angebot erstellen“ (siehe unten); es wird nichts automatisch erzeugt, versendet oder veröffentlicht.

## Anfragezusammenfassung, Benachrichtigung und interne Anzeige

Die öffentliche Auswahl wird beim Absenden unverändert serverseitig neu berechnet und mit `_selection.bergcold_public` (Nachweis, Publikationsrevision, Prüfsumme) sowie `_selection.selected` (Artikel-ID, SKU, Bezeichnung) in `shopinquirydata` gespeichert. Der Produktivbefund vom 12.12.2026 (Nachricht 110082) war daher kein Persistenzfehler: Benachrichtigungen wurden aus den rohen Formularwerten erzeugt. Dadurch erschienen die opake Auswahlprüfsumme, Listenindizes (`0`) statt Optionsbezeichnungen, das interne Feld `purpose`, ein fester Betreff und bei fehlendem Feld `name` die Anrede „Hallo ,“.

`Shops_Service_InquirySummary` bildet nun aus der gespeicherten Anfrage und der Formularkonfiguration eine lesbare Zusammenfassung: Anfragenummer und Zeitpunkt, technische Anforderungen mit konfigurierten Bezeichnungen und Einheiten, das gewählte Modell mit SKU, Betriebspunkt, geschätzter Kälteleistung, Leistungsreserve, Verdichteraufnahme, COP, Verdichter- und Kreiszahl sowie Kontaktdaten. Werte stammen ausschließlich aus dem gespeicherten, per Prüfsumme und Mandanten-/Website-/Formular-/Tokenbindung verifizierten Nachweis; ein manipulierter Nachweis wird nicht als Ergebnis angezeigt. Versteckte Felder, Tokens, Prüfsummen, Kennlinienbezüge und `purpose` erscheinen nicht. Kundenbestätigung und interne Benachrichtigung verwenden die bestehende Vorlage und `#USER_DETAILS#`; der Betreff lautet z. B. „Kaltwassersatz-Anfrage – Modell – 20 kW“ und kann in der Vorlage über `#MESSAGES_SUBJECT#` eingebettet werden. Ohne Namen lautet die Anrede neutral „Guten Tag,“. Anfragen ohne Modellauswahl und andere dynamische Formulare werden ebenfalls mit Optionsbezeichnungen dargestellt; ihr Vorlagenbetreff bleibt unverändert.

Im internen Anfragebereich zeigt die Anfrage zusätzlich „Ausgewähltes Modell“ und „Berechnungsgrundlage“ (Verfahren und Version, Te/Tc, Auslegungskonfiguration mit Revision, Herkunft der Auswahl, vorläufiger Status, Hinweise zu unvollständigen Nachweisen oder Kältemittel-Planungszuordnungen). Historische Anfragen werden dafür nicht verändert. Zur Kontrolle bestehender Produktivanfragen genügt eine lesende Prüfung, ob `data` den Schlüssel `_selection.bergcold_public` enthält.

## Ergebnisdarstellung für Kunden

Die Ergebnisseite zeigt zuerst die eingegebenen Anforderungen mit konfigurierten Bezeichnungen und Einheiten sowie „Anforderungen ändern“. Darunter steht ein einziger zentraler Hinweis: „Die Produktauswahl basiert auf Ihren angegebenen Betriebsbedingungen. Die endgültige Gerätekonfiguration und technische Bestätigung erfolgen im Rahmen der Angebotserstellung.“ Jede Modellkarte enthält Produktbild und Produktlink (sofern der Artikel im Shop veröffentlicht ist), Bezeichnung, Artikelnummer, berechnete Kälteleistung (zwei Nachkommastellen), Leistungsreserve in Prozent und kW, Verdichterleistungsaufnahme, Verdichter-COP, Verdichter- und – nur mit Quellenbeleg – Kreiszahl. Eine von der Vollast abweichende Stufe wird nur als „Abweichend von Volllast“ benannt. Ein Preis erscheint nur, wenn die bestehende Publikationsregel ihn freigibt; fehlt er, lautet die Angabe „Preis auf Anfrage“ – nie 0.

Nicht öffentlich angezeigt werden: feste 5-K-/15-K-Annäherungen, Verdampfungs-/Verflüssigungsrechnung, Nachweis-, Revisions- und Diagnoseangaben, Freigabe- und Datenqualitätshinweise (unvollständige Nachweise, Kältemittel-Planungszuordnung) sowie wiederholte Warnungen. Öffentlich bleibt nur der kundenrelevante Hinweis, dass eine berechnete Leistung unter dem Bedarf liegt. Ohne berechenbare Empfehlung erscheint „Für diese Betriebsbedingungen können wir online keine passende Empfehlung berechnen …“ mit der manuellen Anfrage. Alle technischen Hinweise bleiben in der internen Anfrageansicht, der internen Benachrichtigung und im Angebotsentwurf erhalten; Integritäts- und Sicherheitsprüfungen sind unverändert.

Die Anfrage-E-Mail enthält eine lesbare Textversion (eine Zeile je Wert, Abschnitte durch Leerzeilen getrennt). Der Betreff nennt Produktart, Modellkennung (Artikelnummer) und Bedarf, z. B. „Kaltwassersatz-Anfrage – ARN2400R454B – 20 kW“, ohne den Produkttitel zu wiederholen. Öffentliche Website-Anfragen verwenden die in der Mandantenkonfiguration hinterlegte Zeitzone des Website-Inhabers; zuvor galt dort die Server-Standardzeitzone, weil die Konfiguration nur für angemeldete Benutzer geladen wurde. Bereits gespeicherte Zeitpunkte werden nicht umgerechnet.

Die gewählte Karte wird markiert; über der Absendeschaltfläche steht eine Kurzfassung (Artikelnummer, Bezeichnung, Kälteleistung, Reserve). Bild- und Linkdaten dienen ausschließlich der Anzeige; die Auswahl bleibt an die serverseitig geprüfte Kandidatenprüfsumme gebunden. Werden die Anforderungen geändert, verwirft der Server nur die Modellauswahl (`item_field`, SKU, Titel); Kontaktdaten bleiben erhalten und müssen nicht erneut eingegeben werden.

## Angebotsentwurf aus der Anfrage

Die vorhandene Aktion „Angebot erstellen“ (`Contacts_Service_InquiryWorkflow::createQuoteDraft`) übernimmt eine verifizierte Modellauswahl als normalen Angebotsentwurf:

- Artikel über die gespeicherte Artikel-ID; die aktuelle Artikelnummer muss mit dem Nachweis übereinstimmen. Ist der Artikel umbenannt, gelöscht oder der Nachweis nicht verifizierbar, entsteht der Entwurf ohne Position mit internem Hinweis; es gibt keinen Rückfall auf eine frei eingegebene Artikelnummer.
- Positionsbeschreibung = Artikelbeschreibung plus „Auslegungsdaten (vorläufige Berechnung, technische Bestätigung vorbehalten)“ mit Anforderungen, Betriebspunkt, Kälteleistung, Reserve, Leistungsaufnahme, COP, Verdichter-/Kreiszahl. Diese Werte stammen aus dem gespeicherten Nachweis und werden bei späteren Artikel- oder Kennlinienänderungen nicht neu gerechnet.
- Betreff aus der Anfragezusammenfassung, z. B. „Kaltwassersatz-Anfrage – Modell – 100 kW“; interne Notizen enthalten Anfragenummer, Verfahren/Version, Te/Tc, Auslegungskonfiguration mit Revision, Herkunft und Status.
- Preis und Währung werden wie beim regulären Hinzufügen einer Artikelposition aus dem Artikelgrundpreis übernommen (kein Sonderpreis). Fehlt ein positiver Grundpreis, bleibt die Position mit Preis 0 sichtbar markiert: interne Notiz und Hinweis „Preis prüfen“ nach der Erstellung. Die Abschlussprüfung blockiert ein solches Angebot, bis ein Preis eingetragen ist; es wird nie als kostenloses Angebot erzeugt oder versendet (siehe [Preise, Optionen und Angebotsprozess](sizing-commercial-data.md)). Versand bleibt ein manueller Schritt.
- Wiederholtes Ausführen liefert den vorhandenen Entwurf (keine Dubletten). Die Anfrage selbst wird nur um die Angebotsverknüpfung ergänzt.

## Priorisierter Ausbauplan

Stand nach dieser Umsetzung, in Reihenfolge der Priorität:

1. **Erledigt – Anfrageprozess (A):** lesbare Zusammenfassung in Kunden-/Mitarbeiter-E-Mails und interner Anfrageansicht, aussagekräftiger Betreff, neutrale Anrede.
2. **Erledigt – Ergebnisdarstellung (B):** siehe oben.
3. **Erledigt – Angebotsentwurf (D):** siehe oben.
4. **Erledigt – internes Auslegungswerkzeug (C):** Mitarbeiter vergleichen für jede Anfrage über „BERGCOLD-Modelle vergleichen“ alle berechenbaren Modelle mit demselben Rechenkern. Ohne vorherige Kundenanfrage legt „Neue Auslegung“ in der Anfrageliste (`/contacts/inquiry/add`) eine interne Auslegung an: Medium (andere Medien als Wasser werden manuell ausgelegt), Mediumaustrittstemperatur, maximale Außenlufttemperatur, Kältebedarf, optional Projekt/Referenz, interne Notiz und Kunde. Sie wird als Datensatz in `shopinquirydata` (Formular und Shop 0, Quelle `internal`, Mandant des Benutzers) gespeichert, öffnet direkt den vorhandenen Vergleich und nutzt dieselbe Auswahl, Speicherung, Kundenzuordnung und Angebotserstellung wie eine Kundenanfrage; es gibt kein zweites Speichermodell. Voraussetzungen sind das Anlegerecht für Anfragen, die bestehende interne Allowlist und die Speicherrechte des Vergleichs; ungültige Eingaben oder fremde Kunden werden ohne Datensatz abgewiesen. In Liste und Detail erscheint sie als „Interne Auslegung“ ohne Website-, Herkunfts- und Tokenangaben.
5. **Teilweise erledigt – Preise und Optionen (E):** Grundpreis aus dem Artikel, Abschlusssperre bei fehlendem Preis und Optionszustände (enthalten, mit Preis, auf Anfrage, nicht verfügbar) sind umgesetzt, siehe [Preise, Optionen und Angebotsprozess](sizing-commercial-data.md). Es fehlen die gepflegten Preise und Optionen der Maschinen sowie Pflicht- und Kompatibilitätsregeln. Ein fehlender Preis wird nie als 0 € angeboten.
6. **Offen – technische Datenqualität (F):** HRH029U4 ist in den Standarddatensätzen als R410A dokumentiert und nur über die bestehende R410A→R454B-Planungszuordnung verwendet; die Kennlinien sind für R454B nicht validiert (siehe [danfoss-operating-envelopes.md](danfoss-operating-envelopes.md)). Die 5-K/15-K-Annäherung bleibt eine vorläufige Methode und wird in Ergebnis, E-Mail und Angebot so bezeichnet. Benötigt werden Herstellerdaten der realen Maschinen (Gesamtmaschinenleistung, Kreisaufbau, Einsatzgrenzen je Kältemittel).
7. **Vorbereitet, nicht aktiviert – gestufter Angebotsprozess (G):** Stufen „Anfrage → Auslegung gespeichert → Angebotsentwurf → manuell geprüft und versendet“. Ein automatischer Versand setzt voraus: technisch freigegebene Maschinenleistung (`eligible=true`), veröffentlichter Preis inkl. Pflichtoptionen, freigegebene Angebotsvorlage und ein ausdrücklicher Mandantenschalter. Keine dieser Voraussetzungen ist derzeit erfüllt; `automatic_quote=true` bleibt für diese Methode gesperrt.
8. **Sperre umgesetzt, Korrektur offen – Glykol und erweiterte Bedingungen:** Ein anderes Medium als Wasser oder Glykolangaben verhindern öffentlich und intern Wasserleistungen als Empfehlung. Datenstruktur, benötigte Herstellerdaten und spätere Parameter sind in [sizing-fluid-conditions.md](sizing-fluid-conditions.md) beschrieben.

## Lokale Prüfung und verbleibende Aufgaben

Die Tests verwenden ausschließlich synthetische Artikel, Bestückungen, Kataloge und Kennlinien in den vorhandenen temporären MariaDB-Läufen:

- `python3 tests/items/technical-data.py --bergcold-selection-only`: Vergleich mit 1/2/4/8 Verdichtern, gemischte Kennlinien und COP aus Summen, interne Attributauswahl mit vier Vollastalternativen inklusive Unterdeckungen sowie sechs manuelle Katalogobjekte als Regression des niedrigen Berechnungsvertrags, Stufen/Kreisbelege, fehlende Preise, Mappingfehler, Mandanten-/Rechtegrenzen, veraltete/manipulierte Auswahl, unveränderliche Speicherung/Replay, interne Auslegung ohne Anfrage (Validierung, Kundenbereich, Rechte, Angebotsentwurf) sowie HTTP und Chromium bei 390/1280 px.
- `python3 tests/items/technical-data.py`: bestehende technische, private Prüfungs-, Artikeldatei-/Danfoss-, HTTP- und Browserregressionen einschließlich der neuen Integration.
- `python3 tests/security/shop-inquiry-quote.py`: vorhandene FORM_CALC-, Katalog-, Varianten-, Angebots-, PDF-, Transaktions-, CSRF-, Replay- und Formularnavigationstests sowie die neue öffentliche Anforderungserfassung.
- `php tests/security/inquiry-summary.php`: Zusammenfassung, E-Mail-Betreff/-Anrede/-Inhalt, manipulierte Nachweise, Anfrage ohne Modell, andere Formulare, Englisch und interne Anzeige; die HTTP-Strecke prüft zusätzlich die Übergabe der gespeicherten Anfrage an die Benachrichtigung.
- `tests/items/inquiry-quote-db.php` (Teil von `technical-data.py --envelope-revisions-only`): Angebotsentwurf aus einer öffentlichen 45-Maschinen-Auswahl mit Preis, ohne Preis, nach Artikeländerung, mit umbenanntem Artikel und mit manipuliertem Nachweis sowie Wiederholung ohne Dublette.
- Die vorhandenen CLI-Prüfungen `compressor-polynomial.php`, `machine-stage.php`, `inquiry-selection.php` und `shop-inquiry-calculation.php` ergänzen die Regressionen.

Produktive Artikeldateien, die Datenbank `cloud`, reale Zuordnungen und reale Maschinenleistungen wurden nicht verwendet oder geprüft. Vor produktiver interner Verwendung sind die tatsächlichen aktiven Maschinenattribute, eindeutigen Verdichter-SKUs und ausdrücklich aktiven Kennlinienarchive mit ausgewählten Bedingungen fachlich abzugleichen; ein manuelles internes Katalogverzeichnis ist nicht mehr erforderlich. Die öffentliche Auswahl bleibt ohne den separat bereitgestellten, geprüften [Publikationsvertrag](bergcold-publication.md) gesperrt. Es wurden weder Produktivdaten importiert noch Live-Formulare verändert.

Die spätere kommerzielle CSV-Integration muss tatsächliche Preise, enthaltene Ausstattung, kostenpflichtige Optionen, Kompatibilitäten und Optionsgruppen liefern. Die spätere Angebotsdarstellung muss enthaltene Ausstattung, ausgewählte bepreiste Optionen und kompatible optionale Alternativen unterscheiden. Beides bleibt eine Folgeaufgabe; diese Implementierung erfindet dafür keine Werte oder Nullpreise.

Kein Push, kein Deployment und keine Produktivänderung.
