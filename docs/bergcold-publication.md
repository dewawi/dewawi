# BERGCOLD-Auswahl: Konfiguration, technische Bindungen und Kompatibilität

Current normal administration uses the generic [product selection platform](product-selection.md)
and database revisions from migration 006. Neither external publication/catalog directories
nor BERGCOLD environment variables are required for new configurations. The file contracts
and server-directory instructions below describe **legacy installations and controlled
source takeover only**; they are not prerequisites for regular database-backed selection.
Existing manifests remain authoritative until explicitly imported; see the linked takeover
procedure. Original technical archives and their security/backup requirements are unchanged.


## Umfang und Freigabegrenze

Die bestehende Anfrage-Methode `bergcold` kann ausdrücklich veröffentlichte Maschinen und Stufen einer einzelnen Website vergleichen. Ohne Publikationskonfiguration bleibt die bisherige manuelle Anfrage verfügbar. Im Entwicklungsauftrag wurde kein Live-Formular aktiviert oder geändert; die Verwaltung ändert Formularbindungen ausschließlich beim ausdrücklichen Speichern einer aktivierten Konfiguration. Es gibt keine Migration, keinen Import, keine technische Freigabe und keine Versionsänderung.

`Shops_Service_BergcoldPublication` prüft einen ausschließlich serverseitigen Publikationsvertrag. `Shops_Service_Bergcold` projiziert daraus erlaubte öffentliche Ergebnisse und speichert eine bewusste Auswahl. `TechnicalDataset::withPublishedBergcold()` verwendet denselben Berechnungspfad wie der private Einstieg `evaluateBergcold()`, einschließlich D3, Einsatzgrenzen, Kennlinienbedingungen und Verdichtersummen. `BergcoldSelection` stellt gemeinsame Ergebnisbildung und Sortierung bereit. Es wird kein Benutzer angemeldet oder imitiert. Die privaten Lese-, Import-, Freigabe- und Dateiendpunkte behalten ihre Rechteprüfungen und verweigern Gäste/Site-Kontexte.

Die einzige erlaubte Publikationsnutzung ist `preliminary_compressor_estimate`. Sie erlaubt ausdrücklich nur die Darstellung mathematischer Verdichterbeiträge, auch aus `draft`-Revisionen mit fehlenden Nachweisen, mit entsprechendem Warnhinweis. Sie erteilt weder Maschinen- noch Betriebsfreigaben. `draft` bleibt `draft`, `eligible` bleibt `false`. Zurückgezogene Kennlinien, bekannte Grenzüberschreitungen, widersprüchliche Bedingungen und unvollständige Berechnungen erzeugen keine Kandidaten. Fehlende Einsatzgrenzen sperren die öffentliche Berechnung; intern bleiben sie als fehlende Nachweise sichtbar. Die zentralen Annäherungen bleiben Wasser 5 K und Luft 15 K.

## Shop-Zuordnung und Artikel-Freigabe

`Items_Service_ShopAssignment` pflegt `item.shopenabled` als internes Kompatibilitätsfeld für Artikelformular/Autosave und CSV-Import. Es gibt keinen zusätzlichen Freigabeschalter im Artikelformular:

- Explizites Setzen oder Bestätigen von Shop/Kategorie aktiviert `shopenabled=1`, wenn Shop und Shop-Kategorie zum Artikelmandanten gehören und die Kategorie dem Shop zugeordnet ist. Auch unveränderte, ausdrücklich übermittelte IDs bestätigen die Zuordnung.
- `shopid=0` entfernt die Kategorie und setzt `shopenabled=0`. Bei ausdrücklich übermittelter CSV-Shop-ID `0` werden mitgeführte Shop-Kategoriepfade und Kategorie-IDs ohne Auflösung oder Referenzprüfung ignoriert; der Pfad kann für eine spätere Zuordnung in der unveränderten CSV verbleiben. Ein Shop ohne Kategorie bleibt als Entwurf erhalten, ebenfalls mit `shopenabled=0`. Ein Shopwechsel ohne Kategorie verwirft die bisherige Kategorie.
- Fehlende CSV-Spalten bleiben unverändert. Preis-/Beschreibungimporte und entsprechende Autosaves bestätigen keine Shop-Zuordnung und veröffentlichen keine bestehenden versteckten Artikel. Eine leere übermittelte Kategorie löscht dagegen die Kategorie. `shopcategory` als Kategoriepfad folgt derselben Regel wie `shopcatid`.
- Die bisher direkt importierbare CSV-Spalte `shopenabled` ist nur noch eine Konsistenzprüfung: Bei übermittelter Zuordnung muss sie deren normalisiertem Ergebnis entsprechen; ohne Zuordnung muss sie dem gespeicherten Zustand entsprechen (neuer Artikel: `0`). Erlaubt sind `0` und `1`. Widersprüche brechen den gesamten Import vor Schreibzugriffen mit Zeilennummer ab. Zum Freigeben Shop/Kategorie bestätigen; zum Sperren Kategorie oder Shop entfernen. Alte CSV-Dateien mit einem unabhängigen Freigabewert müssen entsprechend angepasst werden.

Bestehende gültig zugeordnete Artikel mit `shopenabled=0` bleiben beim Lesen und beim Deployment unverändert. Das Formular zeigt diesen Zustand mit der Aktion „Shop-Zuordnung bestätigen“ an. Diese Aktion übermittelt die vorhandene Zuordnung über den bestehenden Autosave; die vollständige Formularübermittlung wird ebenfalls als Bestätigung normalisiert. Shop/Kategorie und andere vererbte Stammdaten folgen weiterhin der bestehenden Variantenvererbung. Eine Bestätigung des Hauptartikels veröffentlicht jedoch keine bereits gesperrte Variante; deren `shopenabled=0` bleibt erhalten. Entfernen der Zuordnung sperrt weiterhin auch Varianten. Neue Varianten übernehmen wie bisher den Zustand ihres Hauptartikels; es wird nicht pauschal angenommen, dass alle Varianten reine Bestandsartikel sind. CSV-Importe bearbeiten nur die ausdrücklich enthaltenen Artikel und können auch eine Variante ausdrücklich bestätigen.

Eine Shop-Zuordnung beschreibt die Beziehung zu Shop und Kategorie. Für öffentliche aktuelle Produkte ist zusätzlich `shopenabled=1` zwingend: Kategorielisten/-zähler, Pagination, Produktdetails, ID-/SKU-Lookups, Suche, Anfragevorschläge/-zubehör, Warenkorb/Checkout, Produktfeed und öffentliche Slug-Auflösung einschließlich Sitemap und historischer Redirect-Ziele. Zugeordnete, gesperrte Bestandsvarianten sind ein gültiger Zustand; zugeordnete und freigegebene Artikelzahlen müssen nicht übereinstimmen. Die Shopbereitschaft zeigt beide Zahlen und prüft öffentliche Produktinhalte nur für freigegebene Artikel. Eine gesperrte Variante verdeckt keinen freigegebenen Hauptartikel. Eine ausdrücklich freigegebene Variante bleibt ein eigenständiger Artikel; die konfigurierte Variantenauswahl und Angebotserstellung verlangen weiterhin einen verfügbaren Hauptartikel.

Kategorieaktivierung, Mandanten-/Shopbindung, Site-Funktionen, Rechte und separate BERGCOLD-Publikationsverträge bleiben zusätzlich erforderlich. Eine Artikel-Freigabe veröffentlicht keinen technischen Katalog und ändert keine Kennlinienberechnung. ERP, Bestand, interne Artikelsuche, gespeicherte Dokumentpositionen, historische Bestellungen/Anfragen und private technische Revisionen bleiben von der öffentlichen Sichtbarkeit unabhängig. Historische Shop-Angebote lesen ihre Artikeldaten ausdrücklich ohne öffentlichen Freigabefilter; bestehende archivierte PDF-Dateien werden nicht neu erzeugt.

Die öffentlichen dynamischen Shopantworten senden `Cache-Control: private, no-store`. Suchergebnisse werden neu aus der Datenbank gelesen; lediglich Suchhilfsdaten und Slugpfade werden innerhalb eines Requests gespeichert. Auch ein bereits vorgeladener Slugpfad prüft vor öffentlicher Auflösung erneut den Artikel. Slug-/Redirect-Datensätze werden bei einer Sperrung nicht gelöscht oder umgeschrieben.

Mediendateien im mandantengebundenen öffentlichen `media/`-Verzeichnis bleiben gemäß dem bestehenden Dateivertrag öffentliche Assets, auch wenn sie mehrfach in CMS, Kategorien, Produkten oder historischen Dokumenten verwendet werden. Eine Artikelsperre entfernt Produktmetadaten und Produktlinks, widerruft aber keine dort veröffentlichten Dateibytes oder bereits ausgelieferten Inhalte. `hasPublicDownload()` prüft Freigabe und Mandanten-/Shopbindung anhand der tatsächlichen `media`-Downloadreferenzen; die frühere Abfrage der im aktuellen Schema nicht vorhandenen Spalte `item.downloads` entfällt. Private Artikel-/Technikdateien unter `files/` behalten ihre unabhängige Berechtigung. Es werden keine geteilten Dateien gelöscht. Das aktuelle CMS besitzt Kategorie-/Text-/Bildblöcke, aber keinen dynamischen Produktblock; manuell gepflegte Texte und Links werden nicht automatisch umgeschrieben. Separate Autocomplete-/Empfehlungsendpunkte sind nicht vorhanden; Anfragevorschläge und BERGCOLD-Ranglisten verwenden ihre bestehenden öffentlichen Prüfungen. Öffentliche Optionslisten und Varianten-/Anfrageauswahl lassen verknüpfte Zubehörartikel nur bei Freigabe und aktiver, eigener Shopkategorie zu; freie Optionen ohne Artikelreferenz bleiben verfügbar. Gespeicherte Angebotsoptionen werden weiterhin aus der Anfragehistorie gelesen.

Keine Migration und kein automatischer Backfill. Vorhandene versteckte Artikel müssen einzeln bewusst bestätigt oder in einer separat genehmigten Datenabstimmung behandelt werden. Slug-Werte und die bestehenden Redirect-Regeln bleiben erhalten.

Prüfung der Normalisierung: `php tests/items/shop-assignment.php`, `python3 tests/items/attribute-import-db.py product-import-db.php` und `python3 tests/ui/shop-assignment.py`. Die Datenbankfälle verwenden ausschließlich synthetische Daten am temporären Socket; die Browserfälle prüfen die echten ERP-Skripte mit einem protokollierenden HTTP-Testserver. BERGCOLD-Verwaltung und gespeicherte Anfragen werden zusätzlich über `python3 tests/items/technical-data.py --envelope-revisions-only` geprüft; Warenkorb und historische Bestellungen über `python3 tests/security/shop-checkout-db.py`. Suche, Slugs und Redirects behalten ihre bestehenden Regressionstests.

Bekannte bestehende Prüfgrenze: Der vollständige Nicht-AJAX-Artikelspeicherpfad versucht mit dem aktuellen Schema, das berechnete Feld `quantity` in `item` zu schreiben, obwohl diese Spalte dort nicht existiert. Dieser unabhängige Fehler ist hier nicht geändert. Vollständige Formularvalidierung und Zuordnungsnormalisierung sind geprüft, die Persistenz der Zuordnung über den normalen Autosave einschließlich der Bestätigungsaktion. Ein CSV-Modell mit explizit abweichendem `setClientId()` wird bei der Normalisierung korrekt gebunden; der bestehende Slug-Schreiber benötigt weiterhin den passenden Registry-Mandanten. Der normale ERP-/CSV-Kontext bleibt unverändert.

## Maschinenauswahl in der Website-Verwaltung

Die Verwaltung trennt den Kandidatenbrowser (25 Treffer pro Seite) von der verbindlichen Auswahl. SKU-/Bezeichnungssuche und Shopkategorie-Filter verändern ausschließlich die Anzeige. „Filter anwenden / Auswahl behalten“ übermittelt auch außerhalb der Trefferseite ausgewählte Artikel sowie die übrigen Einstellungen. Bereits gewählte Artikel stehen separat mit Status und können ausdrücklich entfernt werden. Fehlende, gelöschte, gesperrte oder inzwischen anders zugeordnete Artikel bleiben in dieser Auswahl sichtbar; fremde Mandantendaten werden nicht aufgelöst.

Der bestehende Attributresolver erkennt Kandidaten anhand nicht gelöschter, mandantengebundener `itematr`-Zeilen mit den kanonischen Titeln `Auslegungsverfahren`, `Verdichtermodell`, `Verdichteranzahl` oder `Kältekreisläufe`. Ein Kältemittelwert allein macht einen Artikel nicht zur Maschine. Falsche Werte, fehlende Gruppen/Opt-ins und unvollständige technische Voraussetzungen werden erst bei der strengen Prüfung zurückgewiesen und verstecken erkennbare Kandidaten nicht. Ohne eines dieser Merkmale ist eine bisher nicht ausgewählte Maschine nicht automatisch erkennbar; ihre Maschinenattribute müssen fachlich ergänzt werden. Hersteller, SKU-Präfixe und Produktions-IDs spielen keine Rolle.

Nur die angezeigten und bis zu 100 ausdrücklich gewählten verfügbaren Kandidaten werden in begrenzten Batches mit `BergcoldAttributes::preparePublication()` geprüft. Die Prüfung verlangt weiterhin private technische Berechtigungen und denselben Artikelmandanten; ohne diese Rechte bleibt der technische Status ungeprüft. Der bestehende Resolver liefert Diagnosen zu Attributen, Verdichterreferenz, aktiver Revision, Archiv-/Datensatzbindung, Kältemittel und belegten Einsatzgrenzen. Technische Bereitschaft ist keine Quellenrechtebestätigung oder endgültige Maschinenfreigabe.

„Kandidaten dieser Seite auswählen“ betrifft ausschließlich die sichtbare Seite. Markierte ganze Kategorien umfassen dagegen alle erkennbaren, öffentlich zulässigen Maschinenkandidaten der jeweiligen Kategorie unabhängig von Suche und Pagination. Die Auflösung erfolgt erneut serverseitig mit Mandanten-, Website-, Freigabe- und aktiven Kategorieprüfungen. Explizite IDs werden direkt geprüft, niemals gegen eine begrenzte Anzeigeliste. Bei mehr als 100 Maschinen erfolgt ein ausdrücklicher Fehler, bevor technische Archive ausgewertet oder Publikationsdateien geschrieben werden; eine Teilveröffentlichung ist ausgeschlossen. `preparePublication($skus)` beschränkt die bestehende technische Ermittlung vor deren Ressourcenlimit auf die gewählten Maschinen. Der unbeschränkte private Vergleich behält sein bisheriges Discovery-Limit.

Bestehende Formulare, ausgewählte Artikel, Eingabebereiche und Ausgabefelder werden aus der vorhandenen Konfiguration geladen. Filtern speichert nichts und behält auch geleerte optionale Felder. Die einzige primäre Aktion ist „Konfiguration speichern“. Die technische Vorbereitung und erneute Prüfung erfolgen intern; eine separate Vorschau oder Quellenrechtebestätigung ist im normalen Ablauf nicht erforderlich. Es gibt keine automatische Ergänzung neu erkannter Artikel, keinen Backfill und keine Produktionsänderung.

Regressionen: `tests/items/publication-selection-db.php` wird vom bestehenden isolierten Envelope-/Verwaltungslauf ausgeführt. Die synthetischen Fälle umfassen über 1.001 Shopartikel, 45 Maschinen in drei Kategorien, explizite späte IDs, unvollständige Kandidaten, Überlimit, Mandanten-/Websitescope und ungültig gewordene gespeicherte Auswahlen. `tests/ui/bergcold-admin.py` prüft Suche, Filter, Pagination, Seitenauswahl, vollständige Kategorieauswahl und Diagnose bei 390 und 1280 Pixeln.

## Vertrauenswürdige Dateien und Formularreferenz

Beide Verzeichnisse müssen reale absolute Pfade außerhalb des Repositorys **und aller Webroots** sein. Keine Symlink-Pfade oder Symlink-Dateien. Der Betreiber stellt diese geschützten Verzeichnisse einmalig bereit. Öffentliche Requests benötigen nur Lesezugriff; die authentifizierte Website-Verwaltung benötigt zum Speichern Schreibzugriff. Kein Upload- oder öffentlicher Konfigurationsendpunkt darf dort schreiben. Der Vertrag ist eine bewusst bereitgestellte Betreiberfreigabe, keine automatisch verifizierte rechtliche Erklärung.

| Umgebungsvariable | Datei |
| --- | --- |
| `DEWAWI_BERGCOLD_CATALOG_DIR` | `<ownerid>-<sha256(catalog_key)>-r<catalog_revision>.json` |
| `DEWAWI_BERGCOLD_PUBLICATION_DIR` | `<ownerid>-<siteid>-<sha256(publication_key)>.json` |

Der Zuordnungskatalog folgt unverändert [bergcold-sizing.md](bergcold-sizing.md). Sein Hash ist `hash('sha256', Items_Service_TechnicalJson::encode((new Items_Service_Bergcold())->catalog($catalog)))`. Er bindet den vollständigen Katalog mit seinen belegten Maschinen-/Verdichteridentitäten, Instanzen, Bedingungen, Stufen und exakten technischen Payload-Hashes/Revisionen. Der Hash ist nicht der Hash einer beliebig formatierten Quelldatei. Dateibasierte Kennlinien benötigen zusätzlich ihre bestehenden unveränderlichen Artikelarchive und die registrierte technische Revision. Bei Altverträgen (Version 1) bleibt die exakte Katalogrevision maßgeblich. Attributpublikationen der Versionen 2 und 3 binden zusätzlich die ausdrücklich aktive Artikelrevision; es gibt keine Auswahl der neuesten Revision.

Ein später ausdrücklich eingerichtetes Anfrageformular ergänzt den in [bergcold-inquiry.md](bergcold-inquiry.md) beschriebenen `_settings.selection`-Vertrag um:

```json
"publication_key": "reviewed:website:publication"
```

`catalog_key`, `catalog_revision` und `catalog_sha256` bleiben erforderlich und müssen mit der Publikation übereinstimmen. Anforderungsfelder, folgendes leeres optionales Hidden-Auswahlfeld und Kontakt-/Datenschutzschritte behalten ihre bisherigen Verträge. `automatic_quote` muss `false` sein. Keine Änderung an `FORM_CALC`-Attributen oder anderen Auswahlmethoden ist erforderlich. Die interne Allowlist `DEWAWI_SELECTION_INTERNAL_CLIENTS` gewährt keine öffentliche Freigabe und wird für den öffentlichen Adapter nicht verwendet.

## Bestehende befristete Publikationsverträge (Version 1/2)

Geschlossenes JSON-Objekt: Unbekannte oder doppelte Felder, doppelte Maschinen-/Stufenpaare und widersprüchliche Revisionen werden abgewiesen. Integer sind positive Ganzzahlen. Datumswerte müssen exakt UTC `YYYY-MM-DDTHH:MM:SSZ` entsprechen. Das folgende Beispiel enthält ausschließlich Platzhalter und ist **keine verwendbare Produktivfreigabe**:

```json
{
  "format": "dewawi-bergcold-publication",
  "format_version": 2,
  "publication_key": "reviewed:website:publication",
  "revision": 1,
  "ownerid": "<actual-tenant-id>",
  "siteid": "<actual-site-id>",
  "status": "published",
  "usage": "preliminary_compressor_estimate",
  "valid_from": "<UTC-start>",
  "expires_at": "<UTC-expiry>",
  "catalog": {
    "catalog_key": "<verified-catalog-key>",
    "revision": 1,
    "sha256": "<normalized-catalog-sha256>"
  },
  "rights": {
    "reference": "<reviewable-publication-rights-document>",
    "verified_by": "<responsible-reviewer>",
    "verified_at": "<UTC-verification-time>",
    "source_sha256s": ["<catalog-source-sha256>", "<each-technical-source-sha256>"]
  },
  "input_ranges": {
    "water_outlet_degC": {"min": "-10", "max": "25"},
    "ambient_degC": {"min": "-20", "max": "45"},
    "required_cooling_kW": {"min": "<allowed-min>", "max": "<allowed-max>"}
  },
  "machines": [{
    "sku": "<exact-machine-sku>",
    "manufacturersku": "<exact-machine-manufacturer-code>",
    "stage_key": "<verified-catalog-stage>",
    "itemid": "<actual-permitted-public-article-id>",
    "output_fields": ["model", "cooling_capacity", "deviation", "compressor_count", "stages", "power_input", "compressor_cop", "description", "circuit_count", "price"]
  }]
}
```

Die ID ist eine explizite, installationsabhängige Datenbindung im geprüften Vertrag, keine Codekonstante. SKU, Herstellerartikelnummer, Stage und Artikel-ID müssen übereinstimmen. Der aktive Artikel muss derselben Website und demselben Mandanten gehören, `shopenabled=1` besitzen und in einer aktiven öffentlichen Shop-Kategorie stehen. Auch die Website und ihr Mandant müssen aktiv/nicht gelöscht sein; `catalog` und `inquiry` müssen im Site-Kontext sowie im tatsächlichen Shop-Datensatz aktiviert sein. Zwei Websites desselben Mandanten verwenden getrennte Publikationsdateien und Maschinenlisten.

Bei Altverträgen werden `rights.reference`, `verified_by` und `verified_at` als vorhandene Betreiberangaben gelesen; ihre technische Validierung beweist keine unabhängige rechtliche Prüfung. Verifikation in der Zukunft wird abgewiesen. `source_sha256s` muss die Katalogquelle und **jede** `source`/`sources`-Quelle der verwendeten technischen Revisionen abdecken, einschließlich der Originalquelle eines Artikelarchivs. Es müssen Rechte zur Berechnung und öffentlichen Anzeige abgeleiteter Ergebnisse für diesen Verwendungszweck nachgewiesen sein. Ein technischer `approved`-Status ersetzt diese Rechte nicht. Ein ausdrücklich mit `import_context.production_import_allowed=false` gekennzeichneter Datensatz kann nicht öffentlich verwendet werden.

Die Publikationsrevision bezeichnet diesen Vertrag, keine zweite technische Revisionshistorie. Der SHA-256 des gesamten gelesenen Vertrags bindet die Auswahl zusätzlich an Status, Ausgabeumfang, Datenrechte und Gültigkeit. Eine Änderung erfordert eine neue Auswahl. Keine passende Datei, fehlende Belege, abgelaufene oder `revoked`-Freigaben liefern keine veröffentlichte Auswahl.

## Attribut-Snapshots und Kompatibilität mit Version 2

`Items_Service_BergcoldAttributes::preparePublication()` verwendet denselben Resolver wie die interne Auslegung, unter bestehenden Attributimport-/Techniklocks und privaten Artikel-/D3-Rechten. Der Download schreibt keine Datei auf dem Server, ändert keine Attribute, Shops oder Formulare und erteilt keine Publikationsrechte. Der Artikel, an dem der technische Dialog geöffnet wird, begrenzt den Export auf dessen berechtigten Item-Owner; die bisherigen Parent-Child-Regeln gelten.

Die private Exportdatei enthält `format="dewawi-bergcold-attribute-catalog"`, `format_version=1`, den vollständig **generierten** `catalog`, kanonische `snapshots`, interne `rejected`-Diagnosen und `required_source_sha256s`. Letztere sind eine Prüfliste benötigter Quellenbelege, keine rechtliche Freigabe. Die Diagnosen nennen unter anderem fehlende aktive Revisionen, Attribute, Einsatzgrenzen, Rücknahmen und ausdrücklich untersagte öffentliche Nutzung. Draft-Kennlinien werden dadurch weder freigegeben noch zu garantierten Maschinenleistungen. Der Betreiber muss Ablehnungen der vorgesehenen Artikel vor Freischaltung klären.

Die Exportdatei kommt unter dem bisherigen Katalogdateinamen in das geschützte Verzeichnis. Formular und Manifest referenzieren Schlüssel, Revision und normalisierten Hash des eingebetteten `catalog`; dessen Quellenhash bindet die vollständige kanonische Snapshotmenge. Keine manuelle Kompressorkonfiguration ist erforderlich. Das **separate** Version-2-Manifest enthält weiterhin die ausdrücklich für genau diese Website erlaubten Artikel/Stages, Ausgabefelder, Laufzeit, Eingabegrenzen und geprüften Quellenrechte. Der Export enthält ausdrücklich kein solches Manifest. Version-1-Verträge bleiben zur Kompatibilität lesbar; historische Attributpublikationen verwenden Version 2; die normale Verwaltung erzeugt jetzt Version 3 mit denselben technischen Snapshots. Bestehende Websites werden nicht automatisch umgestellt.

Dieser Abschnitt beschreibt Datei-Publikationen (Version 1/2/3) und per Altübernahme importierte Revisionen. Regulär über die Produktauslegung gespeicherte Datenbankkonfigurationen verwenden stattdessen die aktuellen Daten der ausgewählten Maschinen mit Ausschluss pro Maschine; siehe [product-selection.md](product-selection.md#current-article-data-and-per-machine-availability). Im öffentlichen Request werden nur die ausdrücklich publizierten Artikel berücksichtigt. Sichtbarkeit und Owner werden vor ihren Snapshotreads geprüft. Aktuelle aktive Attribut-/Gruppenzeilen und Maschinenidentität müssen exakt zum Snapshot passen; daraus wird die Zuordnung mit demselben Resolverbaustein rekonstruiert. Die Verdichter-SKU, Archive und aktive Revisionsreferenz werden erneut geprüft. Attribute oder aktive Revision geändert: **neue Berechnung gesperrt**, intern genauer Blocker, öffentliche manuelle Anfrage weiterhin möglich. Eine bewusste Speicherung der aktivierten Konfiguration aktualisiert Snapshots, Manifestrevision und Formularreferenz nach erneuter technischer Prüfung. Ein CSV-Reimport erzeugt neue Attributzeilen und benötigt deshalb ebenfalls einen neuen Snapshot.

Die Prüfung und Speicherung verwenden den bestehenden Transaktions-/Mandantenlock und gesperrte Datenbankreads. Aktive Revisionsreferenzen werden vor und nach dem Consumer geprüft; es gibt keine private Gastleseberechtigung. Der historische, ausschließlich intern lesbare Anfragenachweis enthält zusätzlich den damaligen Attributsnapshot und die öffentliche Rankingpolicy/Mengenbindung. Spätere Änderungen schreiben ihn nicht um; Replay bleibt unverändert möglich. Öffentliche Antworten enthalten diese Daten nie. Interne Blocker erscheinen im privaten Export bzw. im bestehenden Serverfehlerprotokoll, nicht in der öffentlichen Antwort.

## Öffentliche Ausgabe

Erforderliche `output_fields` sind `model`, `cooling_capacity`, `deviation`, `compressor_count`, `stages`, `power_input`, `compressor_cop`. Optional und einzeln freizugeben sind:

- `description`: nur öffentlicher Kurztext `shopdescriptionshort`, ohne HTML, maximal 512 Zeichen; keine private Artikelbeschreibung.
- `circuit_count`: nur aus der belegten Katalogangabe, sonst `null`. Stufen werden ausschließlich aus den tatsächlich angezeigten Empfehlungen zusammengestellt.
- `price`: nur positiver aktueller Artikelgrundpreis mit aktiver Währung desselben Eigentümers. Fehlende Daten bleiben `null` mit Hinweis. Ohne diese Erlaubnis erscheinen keine Preis-/Währungsfelder. Optionen, Rabatte und Sonderpreise werden nicht erfunden.

Der Name stammt aus `shoptitle`, ersatzweise aus dem bereits öffentlichen Artikeltitel. Die öffentliche Antwort enthält ausschließlich diesen Artikeltext/SKU, Stufe, Summen, Abweichungen, zulässige Zusatzfelder, feste Warnungscodes und eine opake Auswahl-Prüfsumme. Keine Verdichteridentitäten, Koeffizienten, Dateipfade, Quellenunterlagen, technischen Payloads oder internen Freigabenachweise gelangen zum Browser. Alle Texte werden beim Rendern maskiert. Der Server bewertet alle ausdrücklich veröffentlichten, sichtbaren und berechenbaren Kandidaten. Nur frostsichere Betriebspunkte (siehe [Frostschutz des Betriebspunkts](sizing-fluid-conditions.md#frostschutz-des-betriebspunkts)) und Verdichterleistungen mindestens in Höhe des Bedarfs werden empfohlen: aufsteigend nach Leistungsreserve, bei Gleichstand nach SKU und Stufe. Höchstens die ersten drei werden ausgegeben und sind auswählbar; keine Familienquote und kein Auffüllen mit unterdimensionierten Kandidaten. Null, ein oder zwei passende Kandidaten bleiben entsprechend wenige. Ohne Empfehlung bleibt die manuelle Anfrage verfügbar. Der private Vergleich zeigt weiterhin alle berechenbaren Alternativen. Teillast und knappe Reserve werden als Hinweis genannt (siehe [Einstufung der Leistungsreserve](sizing-hydraulics.md#einstufung-der-leistungsreserve)). Die öffentliche Policy heißt `bergcold_adequate_top3_v2` (bis zur Frostschutzprüfung `bergcold_adequate_top3_v1`; gespeicherte Nachweise behalten ihre Policy).

## Ressourcen und Speicherung

| Grenze | Wert |
| --- | --- |
| Publikationsdatei / Katalogdatei | 1 MiB / 2 MiB |
| Maschinen-/Stufenpaare / sichtbare Empfehlungen | höchstens 100 / 3 |
| Verdichterinstanzen pro öffentlichem Vergleich / unterschiedliche Kennlinien | 512 / 128 |
| Einsatzpolygon | höchstens 128 Eckpunkte vor der D3-Polygonprüfung |
| Technischer DB-Payload / Archiv-JSON | jeweils 256 KiB |
| Einzelne technische Datei / alle unterschiedlichen gelesenen Archivdateien | 2 MiB / 16 MiB |
| Serialisierte öffentliche Vergleichsdaten vor HTML-Darstellung | 128 KiB; Überschreitung sperrt den Vergleich, keine stille Kürzung |
| Historischer Nachweis / vollständige gespeicherte Anfrage | 64 KiB / 65.535 Bytes der vorhandenen TEXT-Spalte |
| Berechnungsrate | 30 je Website/IP pro Minute, zusätzlich 120 je Website pro Minute |
| Bestehende abschließende Anfragebegrenzung | unverändert 5 je Website/IP pro Stunde |

Die **Vorschlagswerte** für neue Veröffentlichungen sind Medium-/Wasseraustritt −10 bis +25 °C und Außenluft −20 bis +45 °C. Der Betreiber kann sie pro Website ändern; sie sind keine universellen Produktspezifikationen. Alle Manifestversionen validieren endliche, geordnete Min-/Max-Werte, Temperaturen oberhalb des absoluten Nullpunkts und positive Leistungsgrenzen. Die alten zusätzlichen globalen Temperatur-/Bedarfsobergrenzen wurden entfernt. Bestehende gültige Version-1-Verträge bleiben kompatibel. Das öffentliche Formular übernimmt die drei Eingabebereiche von Version 2 und 3 aus dem Vertrag; dieselben Grenzen werden serverseitig geprüft. Bei der ersten Vorbereitung werden vorhandene Leistungsfeld-Grenzen als Vorschlag übernommen. Ohne bewusstes aktiviertes Speichern wird kein bestehender Bereich verändert.

Diese Eingabegrenzen sind **keine Einsatzgrenzen einer realen Maschine**. Für jeden Kandidaten werden `Te = Wasseraustritt − 5 K` und `Tc = Außenluft + 15 K` im vorhandenen D3-Pfad sowie gegen dessen genaue Polygonrevision geprüft. Es gibt kein Begrenzen von Tc auf einen erfundenen Mindestwert. Bei −20 °C Außenluft ergibt sich Tc = −5 °C, ohne belegte Regelung keine automatische Empfehlung; der Kunde kann die manuelle Anfrage absenden. Gültige Kundeneingaben werden hierfür von einem unbrauchbaren Verdichterpunkt unterschieden. Nicht endliche oder nicht ausreichend exakt darstellbare Eingaben bleiben gesperrt. Frostschutz und endgültige Anlagenprüfung bleiben eigenständige fachliche Aufgaben.

Mit den konservativen Herstellerpolygonen gilt: **A** (100 kW, Wasser 10 °C, Außenluft 35 °C → Te/Tc 5/50) liegt innerhalb aller 26 ausgewählten Grenzen; die Leistung/Top-3 hängt von den unveränderten jeweiligen Polynomen ab. **B** (Wasser −10 °C, Außenluft 45 °C → −15/60) liegt außerhalb aller sechs Gruppen und ergibt keine Empfehlung. **C** (Wasser 25 °C, Außenluft 35 °C → 20/50) lässt passende DCJ/DSH-Modelle zu, HRH/HLH/HLJ nicht. **D** (Außenluft −20 °C → Tc −5 °C) ergibt keine Empfehlung, die manuelle Anfrage bleibt verfügbar. Polygonränder werden im bestehenden Geometriepfad geprüft, keine zusätzlichen Diagramm-/Rechenverfahren.

Der vorhandene technische Mandantenlock wird ohne Wartezeit angefordert. Zwischen Arbeitsschritten wird ein Laufzeitbudget von 5 Sekunden geprüft; es ist kein Ersatz für die betrieblichen PHP-/DB-/HTTP-Zeitlimits einzelner blockierender I/O-Operationen. Bestehende DB-/Webserver-Grenzen müssen für den öffentlichen Betrieb passend eingerichtet sein. Fehlende oder erschöpfte Berechnungsressourcen erlauben weiterhin die normale Anfrage ohne Modellauswahl.

Beim Absenden werden alle Eingaben, Katalog-/Publikationsbindungen, Artikel, Zustände, Quellen, Revisionen, Hashes und kaufmännischen Angaben erneut gebildet. Client-Ergebnisse, Preise und technische IDs sind nicht maßgeblich. Auswahlprüfsummen binden die Policy, die gesamte aktuelle Top-3-Menge, exakte Eingaben, Publikationsidentität und technische Nachweise. Auch eine unverändert berechenbare Maschine benötigt nach einer Änderung der Empfehlungsmenge eine neue Auswahl. Prüfung und `saveOnce()` laufen unter einem gemeinsamen SQL-Transaktions-/Mandantenlock; aktuelle Shop-, Artikel-, Kategorie-, Kennlinien-, Währungs- und Formulardaten werden gesperrt gelesen. Die Publikationsdatei bleibt bis zum Commit gemeinsam gesperrt und wird erneut auf unveränderten Hash und Gültigkeit geprüft.

Die Anfrage speichert `_selection.bergcold_public`: ursprüngliche Eingaben, Berechnungsversionen, feste Annäherungen/Te/Tc, Maschinen-/Stufen-/Verdichterbelege, exakte technische Payload-Hashes/Revisionen und Quellenhashes, Summen, Grenzen/Prüfstatus, Publikationsidentität/Hash einschließlich damaliger Rechtebelege, Gültigkeit, Eingabegrenzen und erlaubter Ausgabefelder sowie Formular-/Mandanten-/Website-/Tokenbindung und Integritätshash. Keine Koeffizienten und keine internen `approval_sha256`-Nachweise werden eingebettet. Der Nachweis ist nur im bestehenden berechtigten internen Anfragebereich sichtbar und wird öffentlich auch beim Replay aus der Sitzung entfernt. Bestehende Anfragen werden nicht nachträglich geändert. Replay desselben Tokens liefert den vorhandenen Datensatz auch nach einem Widerruf; neue Auswahlen werden abgewiesen. Historische Werte bleiben ohne erneute Berechnung lesbar. Es entsteht kein automatisches Angebot, keine Finalisierung und keine Angebots-E-Mail.

## Konfigurieren, aktivieren und deaktivieren

Unter **Administration → Websites → gewünschte Website → BERGCOLD-Auswahl konfigurieren** gilt derselbe Ablauf wie für eine normale Funktion:

1. Anfrageformular wählen und gegebenenfalls dessen gespeicherte Einstellungen laden.
2. Maschinen über Suche, Kategorie, Seite oder ausdrücklich markierte ganze Kategorien auswählen; Eingabebereiche und öffentliche Zusatzfelder einstellen.
3. „Öffentliche BERGCOLD-Auswahl aktivieren“ setzen oder entfernen und **Konfiguration speichern** wählen.

Es gibt keine verpflichtende Vorschau, manuelle Vertragsreferenz, Laufzeit oder wiederkehrende Verlängerung. Ein kurzer Hinweis nennt die Verantwortung für rechtmäßige Quelldatennutzung; er verlangt keine zusätzliche Bestätigung. Das Speichern dokumentiert die authentifizierte Konfigurationsentscheidung, keine Herstellerfreigabe oder unabhängige Lizenzprüfung. Technische Diagnosen bleiben verfügbar; Details sind eingeklappt.

Beim aktivierten Speichern werden vollständige Auswahl (maximal 100), Eingabegrenzen, Ausgabefelder, Mandant/Website, aktive Kategorie und Artikelfreigabe sowie Attribute, Verdichterzuordnung, aktive Revisionen, Archivintegrität und belegte Einsatzgrenzen geprüft. Quellen mit ausdrücklich untersagter öffentlicher Nutzung bleiben gesperrt. Der vorhandene interne Vorschau-/Bindungspfad wird innerhalb desselben Speichervorgangs erneut unter Sperren geprüft. Erst danach werden die bestehenden unveränderlichen Katalogdateien, die Manifestdatei und die Formularbindungen persistiert. Fehler erzeugen keine Teilaktivierung; eingegebene Auswahl und Einstellungen bleiben im Formular stehen. Fehlgeschlagene Datenbankpersistenz setzt Formular und Manifest auf den bisherigen Stand zurück.

Eine Hash-Bindung an die geladene Konfiguration verhindert das Überschreiben zwischenzeitlicher Änderungen. Bestehende Mandanten-/Website-, Admin-, private Technik- und CSRF-Prüfungen bleiben erhalten. Aktivierung und Aktualisierung benötigen die bisherigen technischen Import-/Leserechte. Deaktivierung verlangt das bestehende Adminrecht, jedoch keine weiterhin gültigen Kennlinien. Named Locks, die technische Revisionssperre beim Aktivieren, exklusive Manifest-Dateisperren und der transaktionale Formularvergleich bleiben bestehen.

Beim deaktivierten Speichern bleibt die vollständige gewählte Konfiguration im selben Manifest erhalten, auch wenn ein Artikel inzwischen gesperrt oder technisch ungültig ist. Es wird kein technischer Snapshot erfunden. `status="revoked"` stoppt neue öffentliche Berechnungen; manuelle Anfragen bleiben möglich. Alte technische Bindungen werden aufbewahrt, aber nicht mehr zur neuen Auswahl freigegeben. Erneutes Aktivieren und Speichern validiert die gespeicherte Auswahl vollständig neu. Historische Anfragen und Nachweise bleiben unverändert; Replay verwendet den gespeicherten Vorgang.

## Unbefristete Aktivierung im bestehenden Manifest (Version 3, nur Altinstallationen)

Neue bewusste Speichervorgänge verwenden das bestehende Dateiformat `dewawi-bergcold-publication` mit **Manifestversion 3**. Das ist keine Änderung der Anwendungsversion und benötigt keine SQL-Migration oder parallele Konfigurationsablage.

- `validity: {"mode":"indefinite"}` bezeichnet ausdrücklich unbefristete Aktivierung. Es gibt kein künstliches Ablaufdatum. `valid_from` bleibt der tatsächliche UTC-Zeitpunkt. Die Auswahl bleibt bis zur bewussten Deaktivierung aktiviert.
- `operator_decision` enthält `kind="operator_configuration"`, tatsächlichen Benutzer und UTC-Speicherzeitpunkt. Diese Daten sind keine Drittanbieter-Rechtebestätigung.
- `provenance.source_sha256s` bindet sämtliche benötigten aktuellen Quellenhashes. Exakte Katalog-, Attribut-, Archiv- und Revisionsreferenzen bleiben vorhanden und werden öffentlich weiterhin geprüft.
- Vorhandene `rights`-Objekte aus älteren Verträgen werden unverändert in `rights_records` übernommen und bei späteren Speichervorgängen erhalten. Neue Konfigurationen erzeugen weder Vertragsreferenzen noch `verified_by`/`verified_at`-Lizenzbehauptungen. Historische Rechteaufzeichnungen werden nicht automatisch auf neue Quellen erweitert.
- `configuration` bewahrt die gewählten Artikel-IDs, Ausgabefelder und Eingabebereiche auch im deaktivierten Zustand. Ein zunächst deaktiviertes Formular benötigt noch keinen technischen Katalog. Bereits vorhandene technische Bindungen werden nicht gelöscht.

Versionen 1 und 2 bleiben mit ihren bisherigen Pflichtfeldern, Rechtebelegen, Ablauf- und Widerrufsregeln lesbar. Ein Deployment oder lesender Aufruf verändert diese Dateien nicht und verlängert keine Befristung. Die Verwaltung zeigt vorhandene Ablaufdaten sekundär an; abgelaufene Verträge bleiben aus. Nur bewusstes Speichern mit gesetzter Aktivierung erzeugt eine neue unbefristete Konfiguration. Die älteren niedrigstufigen Vorschau-/Publikationsdienste bleiben für bestehende befristete Verträge kompatibel; sie sind kein verpflichtender Bedienablauf mehr.

Unbefristet bedeutet nicht technisch uneingeschränkt gültig. Bei dateibasierten Altkonfigurationen werden geänderte Attribute, Artikelzuordnungen oder aktive Verdichterrevisionen weiterhin gegen die gespeicherten Snapshots geprüft und können neue Berechnungen sperren; die Verwaltung meldet dort „Konfiguration prüfen/technische Bindungen aktualisieren“. Datenbankkonfigurationen prüfen jede Maschine bei jeder Berechnung gegen die aktuellen Daten und schließen nur betroffene Maschinen mit Grund aus; ein erneutes Speichern ist dafür nicht nötig. `draft` bleibt `draft`, `eligible` bleibt `false`, und Formeln, Kennlinien, Einsatzgrenzen, D3-Annahmen und Rangfolgen werden nicht verändert.

Für diese dateibasierten Altkonfigurationen bleiben die privaten Speicherverzeichnisse und vorhandenen Umgebungsvariablen erforderlich; neue datenbankbasierte Konfigurationen (Migration 006, [product-selection.md](product-selection.md)) benötigen sie nicht. Sie werden weiterhin ausschließlich durch den autorisierten technischen/administrativen Weg beschrieben. Keine Produktionskonfiguration wird automatisch aktiviert, deaktiviert oder umgestellt.

### Speicherfehler und administrative Diagnose

Dieser Abschnitt gilt nur für Altinstallationen, deren Konfiguration noch im Dateimanifest liegt. Dort ersetzt die vereinfachte Oberfläche die geschützte Dateiablage nicht. `DEWAWI_BERGCOLD_PUBLICATION_DIR` muss dem PHP-Webprozess zum Lesen und Speichern der Konfiguration zur Verfügung stehen, auch bei deaktivierter Auswahl. `DEWAWI_BERGCOLD_CATALOG_DIR` wird zusätzlich beim aktivierten Speichern und für öffentliche Berechnungen benötigt. Eine nur in einer Shell gesetzte Variable genügt nicht. Alle beteiligten Webprozesse müssen dieselben beständigen Ablagen verwenden.

Die bestehenden Pfadprüfungen gelten unverändert: reale absolute Verzeichnisse außerhalb des Repositorys und aller Webroots, keine Symlink-Pfade oder Symlink-Dateien. Das Speichern benötigt passende Verzeichnis- und Dateirechte für den tatsächlichen PHP-Webbenutzer. Fehlende Variablen, ungültige Pfade oder unzureichende Rechte müssen administrativ geprüft werden; die Anwendung legt keine Ersatzablage an und erweitert keine Berechtigungen. Ein Deployment allein richtet diese Ablagen nicht ein und aktiviert keine Auswahl.

Die Verwaltung meldet Speicherfehler ausdrücklich. Eine nicht lesbare oder beschädigte gespeicherte Konfiguration wird nicht als leere neue Konfiguration dargestellt. Fehlgeschlagene Speicheraufrufe behalten die übermittelten Maschinen, Bereiche und Ausgabefelder. Erst nach erfolgreichem Speichern und erneutem Laden wird die Erfolgsmeldung angezeigt. Im Serverprotokoll nennt die Verwaltung bei ungültiger Verzeichniskonfiguration den Namen der betroffenen Umgebungsvariablen; private Pfade werden nicht in der Oberfläche ausgegeben.

Bei einem fehlgeschlagenen Produktionsaufruf zuerst Methode und Status des Speichervorgangs prüfen: Ein normaler Klick sendet einen POST mit `operation=save`, allen gewählten IDs und CSRF-Schutz an die Verwaltungsaktion. `HTTP 409` zusammen mit dem bisherigen Protokolltext `BERGCOLD administration: Publication unavailable` kann durch die zentrale Verzeichnisprüfung entstehen. Dann die beiden Variablen im tatsächlichen PHP-Webkontext sowie die Rechte der geschützten Ablage prüfen. Produktive Verzeichnisse oder Berechtigungen werden durch diese Korrektur nicht geändert. Nach administrativer Behebung kann der Betreiber die Konfiguration bewusst erneut speichern; eine deaktivierte Speicherung bleibt deaktiviert.

## Lokale Nachweise und offene Daten

`python3 tests/items/technical-data.py --bergcold-public-only` prüft synthetische Publikationen, zwei Websites desselben Mandanten, fremde Mandanten, unveröffentlichte Artikel, exakte Revisionen/Hashes, Rechtebelege, Archivintegrität, Manipulationen, ausreichende Top-3-Empfehlungen und 0/1/2/3 Treffer, Preise, Speicherung/Replay und Widerruf. Der echte Inquiry-Controller sowie `shops.js` werden über lokales HTTP und Chromium bei 390/1280 px geprüft. `python3 tests/items/technical-data.py --bergcold-attributes-only` prüft zusätzlich generierte Version-2-Snapshots mit 45 Maschinen/129 Instanzen, den 100-kW-Fall, Quellenrechte, veraltete Attribute/aktive Revisionen, unveränderte Historie und den privaten HTTP-Export. `python3 tests/items/technical-data.py` ergänzt die bestehenden privaten technischen/Anfrage-/Artikeldatei-Regressionsprüfungen. `python3 tests/security/shop-inquiry-quote.py` deckt FORM_CALC, Katalog, Varianten, Angebote und PDF ab.

Mit realen Produktivdaten wurde nichts geprüft. Für produktive Nutzung müssen die tatsächlichen Attribute, aktiven Archive, dokumentierten Einsatzgrenzen, Quellenrechte und der konkrete Website-Publikationsvertrag geprüft und separat bereitgestellt werden. Die produktiv genannten 45 Modelle und 129 Verdichter wurden hier ausschließlich synthetisch nachgebildet; ein realer Datenabgleich fand nicht statt. Es gab keinen Produktivzugriff, keine Migration, keine Live-Formularänderung, keinen Push und kein Deployment.

Der vereinfachte Ablauf wird zusätzlich durch `tests/items/publication-configuration-db.php` im bestehenden isolierten Envelope-Lauf geprüft: 45 Maschinen, mehr als 30 Tage unbefristete Gültigkeit, befristete Altverträge, unveränderte Rechteaufzeichnungen, Fehler-Rollback, gleichzeitige Änderungen, technische Aktualisierung, Deaktivierung/Reaktivierung und unverändertes historisches Replay. Die Verwaltungs-HTTP-/Chromium-Fälle prüfen bei 390 und 1280 Pixeln die einzige Speicheraktion, fehlende Rechte-/Ablauffelder, Entwurfserhalt bei Fehlern und die öffentliche manuelle Rückfallebene.

`tests/ui/bergcold-admin.py` verwendet das reguläre ERP-Layout mit `global.js`, den gemeinsamen Bibliotheken und tatsächlichen Buttonklicks. Die synthetischen Fälle prüfen R454B-Suche, 25+20 Maschinen über zwei Seiten, deaktiviertes Speichern aller 45 IDs, tatsächliche Manifestdaten und Prüfsumme, vollständiges Neuladen, Verlassen/Wiederöffnen, drei vollständige Kategorien, Bereiche/Ausgabefelder, Aktivierungswechsel sowie konkurrierende, ungültige und durch Dateirechte verhinderte Speicheraufrufe. Fehlende Speichervariablen, unlesbare Dateien und ungültiges JSON sind eigene Fehlerfälle; dabei wird keine Produktivkonfiguration verwendet.
