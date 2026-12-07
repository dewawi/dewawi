# BERGCOLD-Modellvergleich und Anfrageintegration

## Tatsächlich unterstützter Umfang

Die Auswahlmethode `bergcold` ist opt-in pro bestehendem Anfrageformular. Sie erfasst Wasseraustritt, Umgebung und benötigte Kälteleistung in kW und speichert eine normale Anfrage zur manuellen Prüfung. Bestehende CSRF-, Anfrage-Token-, Ratenlimit-, Replay-, Kontakt- und Navigationsverfahren bleiben aktiv. `form_calc`, Katalog und Variantenkonfiguration behalten ihre bisherigen Pfade.

Der im Auftrag ausdrücklich erlaubte **interne Auswahlpfad** ist implementiert. Anonyme Kunden erhalten keine privaten Modellberechnungen und können derzeit kein berechnetes Modell wählen. Ein berechtigter Mitarbeiter öffnet die Anfrage und folgt „BERGCOLD-Modelle vergleichen“. Der vorhandene private Endpunkt `/contacts/inquiry/select/id/<id>?bergcold=1` zeigt alle vollständig berechenbaren, explizit zugeordneten Maschinen und Stufen. Eine bewusste POST-Auswahl speichert den Nachweis in derselben Anfrage.

`Items_Service_BergcoldSelection` verwendet ausschließlich `evaluateBergcold()` und die vorhandene D3-/Summenberechnung. ARN, SRS, TGS oder weitere explizit zugeordnete Artikel werden anhand ihrer echten Artikelnummern aufgelöst; es gibt weder einen Serienfilter noch feste Produktiv-IDs. Pro Maschinen-/Stufenpaar entsteht ein Kandidat. Die Anzahl aktiver Verdichter folgt den belegten physischen Instanzen, die Kreiszahl wird nur mit ausdrücklichem Quellenbeleg übernommen. Jede Stufe bleibt hinsichtlich einer technischen Betriebsfreigabe ungeprüft. Es werden keine Bestückungen oder Stufen aus Artikelbezeichnungen abgeleitet.

Die Darstellung enthält Artikelnummer und Namen, Verdichter-Kälteleistung, vorzeichenbehaftete Abweichung in kW und Prozent, Verdichter-/Kreiszahl, Stufe, Verdichterleistungsaufnahme und COP. Te/Tc und die festen Annäherungen 5/15 K bleiben nachvollziehbar. Alle mathematisch vollständigen Alternativen ober- und unterhalb des Bedarfs bleiben sichtbar. Die Rangfolge ist: kleinster absoluter Leistungsabstand, bei Gleichstand zuerst oberhalb/am Bedarf, dann binäre Artikelnummer und Stufenkennung. Es gibt kein Toleranzband und keine Begrenzung auf zwei Vorschläge. Unberechenbare Zuordnungen werden mit Diagnose aufgeführt; sie verhindern keine unabhängigen gültigen Alternativen. Ein mehrdeutiger Katalog wird insgesamt abgewiesen.

Der Grundpreis wird nur aus dem aktuellen berechtigten Artikelbestand übernommen, wenn er positiv ist und eine aktive Währung desselben Artikeleigentümers besitzt. Sonderpreise, Rabattregeln und Optionen werden nicht angenommen. Fehlende Preise bleiben `null`; es gibt keinen Nullpreis-Platzhalter. Auch ein angezeigter Artikelgrundpreis ist kaufmännisch ungeprüft und kein freigegebenes Angebot.

## Weshalb die öffentliche Berechnung gesperrt bleibt

Der vorhandene technische Dienst setzt authentifizierte aktive Benutzer, private Artikel-/Technikrechte und für mathematische Referenzen zusätzlich Import-/Artikelbearbeitungsrechte voraus. Er verweigert Site-Kontexte ausdrücklich. Vorhandene Site-Merkmale wie `catalog` und `inquiry` ersetzen weder technische Veröffentlichung noch Nutzungsrechte an Herstellerdaten.

Im Repository besteht kein Vertrag, der eine bestimmte BERGCOLD-Katalogrevision samt Kennlinien, Betriebsgrenzen, Bedingungen und Ausgabeumfang für eine bestimmte Website zur anonymen Berechnung veröffentlicht. Die vorhandenen Danfoss-Dateien können unbekannte Temperaturbezüge, elektrische Ausführung und Einsatzgrenzen enthalten. Entwurfsdaten, eine interne technische Freigabe oder `shopenabled` allein belegen keine Erlaubnis zur öffentlichen Verwertung und keine freigegebene Maschinenleistung. Daher wurde weder ein Administrator imitiert noch ein privater Rechteschutz für Gäste geöffnet.

**Voraussetzung einer späteren öffentlichen Auswahl:** separat freigegebener, mandanten- und websitegebundener Publikationsvertrag für genaue Katalog-/Kennlinienrevisionen und Hashes, belegte Quellen-/Veröffentlichungsrechte, definierte zulässige Betriebszustände und Ausgabegrößen sowie ein gezielt autorisierter Site-Adapter. Auch dessen Rückgabedaten und Laufzeit-/Missbrauchsgrenzen müssen geprüft werden. Das ist eine konkrete offene Freigabeaufgabe; diese Implementierung erzeugt dafür keine vermeintlichen Freigaben oder neue Datenmodelle.

Die öffentliche Methode liefert deshalb `bergcold_publication_required`, `eligible=false`, keine Kandidaten und keine Preise. Ihre Kundendarstellung erklärt die interne fachliche und kaufmännische Prüfung. Eingeschleuste Kandidatenkennungen werden abgewiesen. Artikelnummern aus Kundeneingaben werden bei dieser Methode nicht als verifizierte Modellauswahl gespeichert. Private Revisions-/Quellennachweise werden auch beim Replay einer später intern bearbeiteten Anfrage aus den öffentlichen Sitzungsdaten entfernt.

## Konfiguration ohne Änderung bestehender Formulare

Es wurde kein bestehendes oder produktives Formular umkonfiguriert. Ein später ausdrücklich eingerichtetes Formular verwendet drei erforderliche, bedingungslose `number`-Felder ohne numerischen Ausgabefilter (`format`): Wasseraustritt und Umgebung mit `unit: "°C"`, Bedarf mit `unit: "kW"`. Die Anforderungsfelder stehen spätestens im konfigurierten `step`; ein folgender Schritt enthält das leere optionale Hidden-Feld `item_field`. Dieses Feld bleibt öffentlich leer, bis eine spätere Veröffentlichung separat implementiert ist.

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

## Privater Katalog und Rechte

Der im [Berechnungsvertrag](bergcold-sizing.md) beschriebene Katalog wird vorab fachlich bereitgestellt. Der private Vergleich liest ihn nur aus `DEWAWI_BERGCOLD_CATALOG_DIR`. Das Verzeichnis muss als realer absoluter Pfad außerhalb des Repository-/Webverzeichnisses liegen und darf keine Symlink-Auflösung benötigen. Es wird durch die Anwendung nicht angelegt. Die Datei heißt:

```text
<actual-items-owner>-<sha256(catalog_key)>-r<catalog_revision>.json
```

Die Dateigröße ist auf 2 MiB begrenzt; Symlink-Dateien werden abgewiesen. `catalog_sha256` ist der SHA-256-Wert von `Items_Service_TechnicalJson::encode((new Items_Service_Bergcold())->catalog($catalog))`, nicht der Hash einer beliebig formatierten JSON-Datei. Schlüssel, Revision, Hash und tatsächlicher Artikeleigentümer müssen übereinstimmen. Die Katalogdaten werden niemals aus POST oder aus einem öffentlich übermittelten Dateipfad geladen. Verschiedene Websites desselben Artikeleigentümers können auf denselben geprüften Katalog verweisen; andere Eigentümer bleiben über Datei, Katalog und bestehende DB-Prüfungen getrennt.

Es gelten die bestehende interne Allowlist `DEWAWI_SELECTION_INTERNAL_CLIENTS` und die bestehenden privaten Prüfungsrechte: aktiver authentifizierter Benutzer, autorisierte Mandanten-/Eltern-Kind-Kontexte, `contacts/contact/view`, `items/item/view`, `items/technicaldataset/view` und `review`. Berechnung mathematischer Referenzen benötigt zusätzlich die unveränderten D3-Rechte `items/technicaldataset/import` und `items/item/edit`. Speichern erfordert `contacts/contact/edit` und `items/technicaldataset/review`. Bereits gespeicherte historische Nachweise können ohne erneute Berechnung mit den Leserechten des internen Prüfungsbereichs geöffnet werden. Site-Kontexte bleiben vollständig gesperrt. Die Allowlist ist keine neue SaaS-Berechtigung.

## Nachweis und Unveränderlichkeit

Die Anfrage wird weiter in `shopinquirydata` gespeichert. Der interne Auswahlvorgang ergänzt einmalig `_selection.bergcold`; bestehende Kundeneingaben und Kontakt-/Belegverknüpfungen werden nicht ersetzt. Es gibt keine Migration, zweite Revisionshistorie oder neuen technischen Import.

Der Nachweis enthält ursprüngliche und normalisierte Eingaben, feste Annäherungen, Te/Tc, Anfrage-/Formular-/Website-/Mandantenbindung, Hash der damaligen Formularkonfiguration, Katalogidentität, Maschinenidentität, Stufenbeleg, jeden Verdichter mit exakter technischer Revision und Payload-Hash, Kennliniensatz, Bedingungen, Temperaturbezug, elektrische Angaben, Grenzdiagnosen, mathematische Einzel-/Summenwerte und Berechnungsversionen. Technischer und kaufmännischer Prüfstand bleiben ausdrücklich offen. Eine vorhandene R410A→R454B-Planungszuordnung aus D3 wird mitgeführt und angezeigt; sie erteilt keine reale Maschinenfreigabe. Koeffizienten oder komplette private Datensätze werden nicht eingebettet.

Ein Kandidatennachweis ist auf 64 KiB begrenzt; der gespeicherte Umschlag einschließlich Originaleingaben/Metadaten besitzt eine zusätzliche Integritätsprüfung und eine feste Größenbegrenzung. Zusätzlich darf die vollständige Anfrage einschließlich aller ursprünglichen Kundendaten höchstens 65.535 Bytes für die bestehende `TEXT`-Spalte beanspruchen. Reicht dieser Platz nicht, bleibt die Anfrage unverändert und die Speicherung wird mit ausdrücklichem Prüfhinweis abgewiesen; es gibt keine Kürzung oder Schemaerweiterung. Die Browserauswahl sendet nur eine Kandidaten-Prüfsumme und CSRF-Token. Vor Speicherung wird die Auswahl vollständig neu gebildet. Die abschließende Einzelberechnung und Speicherung laufen unter derselben bestehenden technischen Mandantensperre und Transaktion. Artikel-/Revisions-/Freigabezustände, aktueller Preis, Anfrage und aktuelle Formularkonfiguration werden erneut geprüft. Bereits verknüpfte Angebote und abgeschlossene Anfragen werden nicht verändert.

Wiederholung derselben gespeicherten Auswahl ist idempotent, auch wenn ihre damaligen Kennlinien später zurückgezogen werden. Eine andere Auswahl überschreibt den gespeicherten Nachweis nicht. Die Kandidaten-Prüfsumme ist zusätzlich an Anfrage-ID und Formularhash gebunden und kann nicht für eine andere Anfrage wiederverwendet werden. Geänderte Kennlinien, Preise oder Bedingungen vor der ersten Speicherung erzeugen einen Konflikt. Nach Speicherung werden historische Werte bei Wiederöffnung nicht neu gerechnet; der aktuelle technische Freigabestand wird dabei ausdrücklich nicht behauptet. Manipulierte oder auf eine andere Anfrage übertragene Nachweise werden abgewiesen.

`eligible` bleibt öffentlich und intern immer `false`. Der vorhandene manuelle Kontakt-/Angebotsworkflow bleibt verfügbar. Diese Aufgabe überträgt die ungeprüfte Auswahl nicht automatisch in bepreiste Angebotspositionen und erzeugt oder veröffentlicht kein automatisches Angebot.

## Lokale Prüfung und verbleibende Aufgaben

Die Tests verwenden ausschließlich synthetische Artikel, Bestückungen, Kataloge und Kennlinien in den vorhandenen temporären MariaDB-Läufen:

- `python3 tests/items/technical-data.py --bergcold-selection-only`: Vergleich mit 1/2/4/8 Verdichtern, gemischte Kennlinien und COP aus Summen, sechs Alternativen inklusive Unterdeckungen, Stufen/Kreisbelege, fehlende Preise, Mappingfehler, Mandanten-/Rechtegrenzen, veraltete/manipulierte Auswahl, unveränderliche Speicherung/Replay sowie HTTP und Chromium bei 390/1280 px.
- `python3 tests/items/technical-data.py`: bestehende technische, private Prüfungs-, Artikeldatei-/Danfoss-, HTTP- und Browserregressionen einschließlich der neuen Integration.
- `python3 tests/security/shop-inquiry-quote.py`: vorhandene FORM_CALC-, Katalog-, Varianten-, Angebots-, PDF-, Transaktions-, CSRF-, Replay- und Formularnavigationstests sowie die neue öffentliche Anforderungserfassung.
- Die vorhandenen CLI-Prüfungen `compressor-polynomial.php`, `machine-stage.php`, `inquiry-selection.php` und `shop-inquiry-calculation.php` ergänzen die Regressionen.

Produktive Artikeldateien, die Datenbank `cloud`, reale Zuordnungen und reale Maschinenleistungen wurden nicht verwendet oder geprüft. Vor produktiver interner Verwendung fehlen weiterhin der belegte Zuordnungskatalog, echte Artikel-/Kennlinienidentitäten und Hashes sowie die betriebliche Konfiguration des privaten Katalogverzeichnisses und der autorisierten internen Nutzung. Die öffentliche Auswahl bleibt wegen des oben beschriebenen Publikationsvertrags gesperrt. Es wurden weder Produktivdaten importiert noch Live-Formulare verändert.

Die spätere kommerzielle CSV-Integration muss tatsächliche Preise, enthaltene Ausstattung, kostenpflichtige Optionen, Kompatibilitäten und Optionsgruppen liefern. Die spätere Angebotsdarstellung muss enthaltene Ausstattung, ausgewählte bepreiste Optionen und kompatible optionale Alternativen unterscheiden. Beides bleibt eine Folgeaufgabe; diese Implementierung erfindet dafür keine Werte oder Nullpreise.

Kein Push, kein Deployment und keine Produktivänderung.
