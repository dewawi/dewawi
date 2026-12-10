# Öffentlicher BERGCOLD-Vergleich: lokale Implementierung und spätere Freischaltung

## Umfang und Freigabegrenze

Die bestehende Anfrage-Methode `bergcold` kann ausdrücklich veröffentlichte Maschinen und Stufen einer einzelnen Website vergleichen. Ohne Publikationskonfiguration bleibt die bisherige manuelle Anfrage verfügbar. Es wurde kein bestehendes Formular aktiviert oder geändert. Es gibt keine Migration, keinen Import, keine technische Freigabe und keine Versionsänderung.

`Shops_Service_BergcoldPublication` prüft einen ausschließlich serverseitigen Publikationsvertrag. `Shops_Service_Bergcold` projiziert daraus erlaubte öffentliche Ergebnisse und speichert eine bewusste Auswahl. `TechnicalDataset::withPublishedBergcold()` verwendet denselben Berechnungspfad wie der private Einstieg `evaluateBergcold()`, einschließlich D3, Einsatzgrenzen, Kennlinienbedingungen und Verdichtersummen. `BergcoldSelection` stellt gemeinsame Ergebnisbildung und Sortierung bereit. Es wird kein Benutzer angemeldet oder imitiert. Die privaten Lese-, Import-, Freigabe- und Dateiendpunkte behalten ihre Rechteprüfungen und verweigern Gäste/Site-Kontexte.

Die einzige erlaubte Publikationsnutzung ist `preliminary_compressor_estimate`. Sie erlaubt ausdrücklich nur die Darstellung mathematischer Verdichterbeiträge, auch aus `draft`-Revisionen mit fehlenden Nachweisen, mit entsprechendem Warnhinweis. Sie erteilt weder Maschinen- noch Betriebsfreigaben. `draft` bleibt `draft`, `eligible` bleibt `false`. Zurückgezogene Kennlinien, bekannte Grenzüberschreitungen, widersprüchliche Bedingungen und unvollständige Berechnungen erzeugen keine Kandidaten. Fehlende Einsatzgrenzen sperren die öffentliche Berechnung; intern bleiben sie als fehlende Nachweise sichtbar. Die zentralen Annäherungen bleiben Wasser 5 K und Luft 15 K.

## Vertrauenswürdige Dateien und Formularreferenz

Beide Verzeichnisse müssen reale absolute Pfade außerhalb des Repositorys **und aller Webroots** sein. Keine Symlink-Pfade oder Symlink-Dateien. Die Anwendung legt diese Verzeichnisse oder Publikationsdateien nicht an. Der Betreiber muss Schreibrechte auf den berechtigten Freigabeverantwortlichen beschränken; der PHP-Prozess benötigt nur Leserechte. Kein Upload- oder öffentlicher Konfigurationsendpunkt darf dort schreiben. Der Vertrag ist eine bewusst bereitgestellte Betreiberfreigabe, keine automatisch verifizierte rechtliche Erklärung.

| Umgebungsvariable | Datei |
| --- | --- |
| `DEWAWI_BERGCOLD_CATALOG_DIR` | `<ownerid>-<sha256(catalog_key)>-r<catalog_revision>.json` |
| `DEWAWI_BERGCOLD_PUBLICATION_DIR` | `<ownerid>-<siteid>-<sha256(publication_key)>.json` |

Der Zuordnungskatalog folgt unverändert [bergcold-sizing.md](bergcold-sizing.md). Sein Hash ist `hash('sha256', Items_Service_TechnicalJson::encode((new Items_Service_Bergcold())->catalog($catalog)))`. Er bindet den vollständigen Katalog mit seinen belegten Maschinen-/Verdichteridentitäten, Instanzen, Bedingungen, Stufen und exakten technischen Payload-Hashes/Revisionen. Der Hash ist nicht der Hash einer beliebig formatierten Quelldatei. Dateibasierte Kennlinien benötigen zusätzlich ihre bestehenden unveränderlichen Artikelarchive und die registrierte technische Revision. Bei Altverträgen (Version 1) bleibt die exakte Katalogrevision maßgeblich. Neue Attributpublikationen verwenden Version 2 und binden zusätzlich die ausdrücklich aktive Artikelrevision; es gibt keine Auswahl der neuesten Revision.

Ein später ausdrücklich eingerichtetes Anfrageformular ergänzt den in [bergcold-inquiry.md](bergcold-inquiry.md) beschriebenen `_settings.selection`-Vertrag um:

```json
"publication_key": "reviewed:website:publication"
```

`catalog_key`, `catalog_revision` und `catalog_sha256` bleiben erforderlich und müssen mit der Publikation übereinstimmen. Anforderungsfelder, folgendes leeres optionales Hidden-Auswahlfeld und Kontakt-/Datenschutzschritte behalten ihre bisherigen Verträge. `automatic_quote` muss `false` sein. Keine Änderung an `FORM_CALC`-Attributen oder anderen Auswahlmethoden ist erforderlich. Die interne Allowlist `DEWAWI_SELECTION_INTERNAL_CLIENTS` gewährt keine öffentliche Freigabe und wird für den öffentlichen Adapter nicht verwendet.

## Exakter Publikationsvertrag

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

`rights.reference`, `verified_by` und `verified_at` dokumentieren die tatsächlich erfolgte Prüfung. Verifikation in der Zukunft wird abgewiesen. `source_sha256s` muss die Katalogquelle und **jede** `source`/`sources`-Quelle der verwendeten technischen Revisionen abdecken, einschließlich der Originalquelle eines Artikelarchivs. Es müssen Rechte zur Berechnung und öffentlichen Anzeige abgeleiteter Ergebnisse für diesen Verwendungszweck nachgewiesen sein. Ein technischer `approved`-Status ersetzt diese Rechte nicht. Ein ausdrücklich mit `import_context.production_import_allowed=false` gekennzeichneter Datensatz kann nicht öffentlich verwendet werden.

Die Publikationsrevision bezeichnet diesen Vertrag, keine zweite technische Revisionshistorie. Der SHA-256 des gesamten gelesenen Vertrags bindet die Auswahl zusätzlich an Status, Ausgabeumfang, Datenrechte und Gültigkeit. Eine Änderung erfordert eine neue Auswahl. Keine passende Datei, fehlende Belege, abgelaufene oder `revoked`-Freigaben liefern keine veröffentlichte Auswahl.

## Vorbereitung aus Attributen (neue Verträge: Version 2)

`Items_Service_BergcoldAttributes::preparePublication()` verwendet denselben Resolver wie die interne Auslegung, unter bestehenden Attributimport-/Techniklocks und privaten Artikel-/D3-Rechten. Der Download schreibt keine Datei auf dem Server, ändert keine Attribute, Shops oder Formulare und erteilt keine Publikationsrechte. Der Artikel, an dem der technische Dialog geöffnet wird, begrenzt den Export auf dessen berechtigten Item-Owner; die bisherigen Parent-Child-Regeln gelten.

Die private Exportdatei enthält `format="dewawi-bergcold-attribute-catalog"`, `format_version=1`, den vollständig **generierten** `catalog`, kanonische `snapshots`, interne `rejected`-Diagnosen und `required_source_sha256s`. Letztere sind eine Prüfliste benötigter Quellenbelege, keine rechtliche Freigabe. Die Diagnosen nennen unter anderem fehlende aktive Revisionen, Attribute, Einsatzgrenzen, Rücknahmen und ausdrücklich untersagte öffentliche Nutzung. Draft-Kennlinien werden dadurch weder freigegeben noch zu garantierten Maschinenleistungen. Der Betreiber muss Ablehnungen der vorgesehenen Artikel vor Freischaltung klären.

Die Exportdatei kommt unter dem bisherigen Katalogdateinamen in das geschützte Verzeichnis. Formular und Manifest referenzieren Schlüssel, Revision und normalisierten Hash des eingebetteten `catalog`; dessen Quellenhash bindet die vollständige kanonische Snapshotmenge. Keine manuelle Kompressorkonfiguration ist erforderlich. Das **separate** Version-2-Manifest enthält weiterhin die ausdrücklich für genau diese Website erlaubten Artikel/Stages, Ausgabefelder, Laufzeit, Eingabegrenzen und geprüften Quellenrechte. Der Export enthält ausdrücklich kein solches Manifest. Version-1-Verträge bleiben zur Kompatibilität lesbar; neue Attributpublikationen benötigen Version 2. Bestehende Websites werden nicht automatisch umgestellt.

Im öffentlichen Request werden nur die ausdrücklich publizierten Artikel berücksichtigt. Sichtbarkeit und Owner werden vor ihren Snapshotreads geprüft. Aktuelle aktive Attribut-/Gruppenzeilen und Maschinenidentität müssen exakt zum Snapshot passen; daraus wird die Zuordnung mit demselben Resolverbaustein rekonstruiert. Die Verdichter-SKU, Archive und aktive Revisionsreferenz werden erneut geprüft. Attribute oder aktive Revision geändert: **neue Berechnung gesperrt**, intern genauer Blocker, öffentliche manuelle Anfrage weiterhin möglich. Nach erneutem Export sind Quellenrechte, Manifestrevision und Formularreferenz bewusst neu zu prüfen. Ein CSV-Reimport erzeugt neue Attributzeilen und benötigt deshalb ebenfalls einen neuen Snapshot.

Die Prüfung und Speicherung verwenden den bestehenden Transaktions-/Mandantenlock und gesperrte Datenbankreads. Aktive Revisionsreferenzen werden vor und nach dem Consumer geprüft; es gibt keine private Gastleseberechtigung. Der historische, ausschließlich intern lesbare Anfragenachweis enthält zusätzlich den damaligen Attributsnapshot und die öffentliche Rankingpolicy/Mengenbindung. Spätere Änderungen schreiben ihn nicht um; Replay bleibt unverändert möglich. Öffentliche Antworten enthalten diese Daten nie. Interne Blocker erscheinen im privaten Export bzw. im bestehenden Serverfehlerprotokoll, nicht in der öffentlichen Antwort.

## Öffentliche Ausgabe

Erforderliche `output_fields` sind `model`, `cooling_capacity`, `deviation`, `compressor_count`, `stages`, `power_input`, `compressor_cop`. Optional und einzeln freizugeben sind:

- `description`: nur öffentlicher Kurztext `shopdescriptionshort`, ohne HTML, maximal 512 Zeichen; keine private Artikelbeschreibung.
- `circuit_count`: nur aus der belegten Katalogangabe, sonst `null`. Stufen werden ausschließlich aus den tatsächlich angezeigten Empfehlungen zusammengestellt.
- `price`: nur positiver aktueller Artikelgrundpreis mit aktiver Währung desselben Eigentümers. Fehlende Daten bleiben `null` mit Hinweis. Ohne diese Erlaubnis erscheinen keine Preis-/Währungsfelder. Optionen, Rabatte und Sonderpreise werden nicht erfunden.

Der Name stammt aus `shoptitle`, ersatzweise aus dem bereits öffentlichen Artikeltitel. Die öffentliche Antwort enthält ausschließlich diesen Artikeltext/SKU, Stufe, Summen, Abweichungen, zulässige Zusatzfelder, feste Warnungscodes und eine opake Auswahl-Prüfsumme. Keine Verdichteridentitäten, Koeffizienten, Dateipfade, Quellenunterlagen, technischen Payloads oder internen Freigabenachweise gelangen zum Browser. Alle Texte werden beim Rendern maskiert. Der Server bewertet alle ausdrücklich veröffentlichten, sichtbaren und berechenbaren Kandidaten. Nur Verdichterleistungen mindestens in Höhe des Bedarfs werden empfohlen: aufsteigend nach Leistungsreserve, bei Gleichstand nach SKU und Stufe. Höchstens die ersten drei werden ausgegeben und sind auswählbar; keine Familienquote und kein Auffüllen mit unterdimensionierten Kandidaten. Null, ein oder zwei passende Kandidaten bleiben entsprechend wenige. Ohne Empfehlung bleibt die manuelle Anfrage verfügbar. Der private Vergleich zeigt weiterhin alle berechenbaren Alternativen. Die öffentliche Policy heißt `bergcold_adequate_top3_v1`.

## Ressourcen und Speicherung

| Grenze | Wert |
| --- | --- |
| Publikationsdatei / Katalogdatei | 1 MiB / 2 MiB |
| Maschinen-/Stufenpaare / sichtbare Empfehlungen | höchstens 100 / 3 |
| Verdichterinstanzen pro öffentlichem Vergleich / unterschiedliche Kennlinien | 512 / 128 |
| Einsatzpolygon | höchstens 128 Eckpunkte vor der D3-Polygonprüfung |
| Technischer DB-Payload / Archiv-JSON | jeweils 256 KiB |
| Einzelne technische Datei / alle unterschiedlichen gelesenen Archivdateien | 2 MiB / 16 MiB |
| Ergänzender Hersteller-PDF-Beleg | 8 MiB pro Beleg, innerhalb desselben gemeinsamen 16-MiB-Budgets |
| Serialisierte öffentliche Vergleichsdaten vor HTML-Darstellung | 128 KiB; Überschreitung sperrt den Vergleich, keine stille Kürzung |
| Historischer Nachweis / vollständige gespeicherte Anfrage | 64 KiB / 65.535 Bytes der vorhandenen TEXT-Spalte |
| Berechnungsrate | 30 je Website/IP pro Minute, zusätzlich 120 je Website pro Minute |
| Bestehende abschließende Anfragebegrenzung | unverändert 5 je Website/IP pro Stunde |

Für neue Version-2-Verträge gelten die Kundeneingaben **Medium-/Wasseraustritt −10 bis +25 °C** und **Außenluft −20 bis +45 °C**. Ein Vertrag darf enger sein, diese Grenzen aber nicht überschreiten. Der bestehende Leistungsbereich des jeweiligen Vertrags/Formulars bleibt erhalten; der technische äußere Bedarfsbereich bleibt 0,001 bis 100.000 kW. Das öffentliche Formular übernimmt die geprüften Version-2-Temperaturbereiche bei Darstellung und Validierung; die Leistungsfelder werden dabei nicht verändert. Version-1-Verträge behalten ihre bisherigen Vertragsgrenzen (äußerer Temperaturrahmen −100 bis 200 °C). Bestehende Version-2-Manifeste mit weiteren Temperaturbereichen sind vor Verwendung anzupassen; sie werden ausdrücklich abgewiesen, nicht still umgeschrieben.

Diese Eingabegrenzen sind **keine Einsatzgrenzen einer realen Maschine**. Für jeden Kandidaten werden `Te = Wasseraustritt − 5 K` und `Tc = Außenluft + 15 K` im vorhandenen D3-Pfad sowie gegen dessen genaue Polygonrevision geprüft. Es gibt kein Begrenzen von Tc auf einen erfundenen Mindestwert. Bei −20 °C Außenluft ergibt sich Tc = −5 °C, ohne belegte Regelung keine automatische Empfehlung; der Kunde kann die manuelle Anfrage absenden. Gültige Kundeneingaben werden hierfür von einem unbrauchbaren Verdichterpunkt unterschieden. Nicht endliche oder nicht ausreichend exakt darstellbare Eingaben bleiben gesperrt. Frostschutz und endgültige Anlagenprüfung bleiben eigenständige fachliche Aufgaben.

Mit den konservativen Herstellerpolygonen gilt: **A** (100 kW, Wasser 10 °C, Außenluft 35 °C → Te/Tc 5/50) liegt innerhalb aller 26 ausgewählten Grenzen; die Leistung/Top-3 hängt von den unveränderten jeweiligen Polynomen ab. **B** (Wasser −10 °C, Außenluft 45 °C → −15/60) liegt außerhalb aller sechs Gruppen und ergibt keine Empfehlung. **C** (Wasser 25 °C, Außenluft 35 °C → 20/50) lässt passende DCJ/DSH-Modelle zu, HRH/HLH/HLJ nicht. **D** (Außenluft −20 °C → Tc −5 °C) ergibt keine Empfehlung, die manuelle Anfrage bleibt verfügbar. Polygonränder werden im bestehenden Geometriepfad geprüft, keine zusätzlichen Diagramm-/Rechenverfahren.

Der vorhandene technische Mandantenlock wird ohne Wartezeit angefordert. Zwischen Arbeitsschritten wird ein Laufzeitbudget von 5 Sekunden geprüft; es ist kein Ersatz für die betrieblichen PHP-/DB-/HTTP-Zeitlimits einzelner blockierender I/O-Operationen. Bestehende DB-/Webserver-Grenzen müssen für den öffentlichen Betrieb passend eingerichtet sein. Fehlende oder erschöpfte Berechnungsressourcen erlauben weiterhin die normale Anfrage ohne Modellauswahl.

Beim Absenden werden alle Eingaben, Katalog-/Publikationsbindungen, Artikel, Zustände, Quellen, Revisionen, Hashes und kaufmännischen Angaben erneut gebildet. Client-Ergebnisse, Preise und technische IDs sind nicht maßgeblich. Auswahlprüfsummen binden die Policy, die gesamte aktuelle Top-3-Menge, exakte Eingaben, Publikationsidentität und technische Nachweise. Auch eine unverändert berechenbare Maschine benötigt nach einer Änderung der Empfehlungsmenge eine neue Auswahl. Prüfung und `saveOnce()` laufen unter einem gemeinsamen SQL-Transaktions-/Mandantenlock; aktuelle Shop-, Artikel-, Kategorie-, Kennlinien-, Währungs- und Formulardaten werden gesperrt gelesen. Die Publikationsdatei bleibt bis zum Commit gemeinsam gesperrt und wird erneut auf unveränderten Hash und Gültigkeit geprüft.

Die Anfrage speichert `_selection.bergcold_public`: ursprüngliche Eingaben, Berechnungsversionen, feste Annäherungen/Te/Tc, Maschinen-/Stufen-/Verdichterbelege, exakte technische Payload-Hashes/Revisionen und Quellenhashes, Summen, Grenzen/Prüfstatus, Publikationsidentität/Hash einschließlich damaliger Rechtebelege, Gültigkeit, Eingabegrenzen und erlaubter Ausgabefelder sowie Formular-/Mandanten-/Website-/Tokenbindung und Integritätshash. Keine Koeffizienten und keine internen `approval_sha256`-Nachweise werden eingebettet. Der Nachweis ist nur im bestehenden berechtigten internen Anfragebereich sichtbar und wird öffentlich auch beim Replay aus der Sitzung entfernt. Bestehende Anfragen werden nicht nachträglich geändert. Replay desselben Tokens liefert den vorhandenen Datensatz auch nach einem Widerruf; neue Auswahlen werden abgewiesen. Historische Werte bleiben ohne erneute Berechnung lesbar. Es entsteht kein automatisches Angebot, keine Finalisierung und keine Angebots-E-Mail.

## Spätere Aktivierung und Widerruf durch den Betreiber

Für die fehlenden Betriebsgrenzen zuerst den [gemeinsamen Revisionsablauf](danfoss-operating-envelopes.md#eine-stapelvorschau-erstellung-und-getrennte-aktivierung) ausführen: **eine Vorschau → eine bestätigte Erstellung → eine separat bestätigte Aktivierung**. Dieser Ablauf ersetzt 26 manuelle Uploads. Anschließend ist der kürzeste Website-Ablauf: **neuen Attributsnapshot herunterladen → Quellenrechte einschließlich beider PDF-Hashes nachweisen → separates Website-Manifest Version 2 und Formularreferenz aktualisieren → berechtigte Website-Aktivierung separat durchführen**. Die Stapelaktion erzeugt weder Manifest noch Veröffentlichung. Bei geänderten aktiven Revisionen darf der alte Snapshot nicht weiterverwendet werden.

1. Reale Maschinen-/Verdichterartikel und unveränderliche technische Revisionen einschließlich vorhandener Artikelarchive separat bereitstellen und prüfen. Die bekannten produktiven Stückzahlen/Beispiel-IDs sind kein Nachweis einer lokalen Datenbasis.
2. Bestehende Maschinenattribute pflegen und intern prüfen: exaktes Opt-in in Maschinenaufbau, vier Verdichterattribute, eindeutige Verdichter-SKU und aktive, intakte Revision mit Ausgewählten Bedingungen. Über **Technische Artikeldaten → Publikationssnapshot vorbereiten → Privaten Snapshot herunterladen** einen neuen, authentifizierten und CSRF-geschützten Export erzeugen. Keine Bestückung von Hand in JSON nachpflegen oder aus Modellnamen ableiten.
3. Quellen-/Veröffentlichungsrechte für sämtliche verwendeten Quellen und die ausdrücklich vorläufige öffentliche Nutzung dokumentieren und durch einen Verantwortlichen verifizieren. Publikationsbereich, Eingabegrenzen, zulässige Artikel/Texte/Preise, Website und Ablaufdatum bewusst festlegen.
4. Private, geschützte Verzeichnisse und Umgebungsvariablen einrichten; den unveränderten generierten Snapshot und das separat geprüfte Version-2-Manifest bereitstellen. Öffentliche Artikel-/Kategoriezuordnung und tatsächliche Website-Funktionen prüfen. Für ein neu eingerichtetes Formular die serverseitigen Referenzen setzen. Dies ist eine spätere separate Aktivierung; diese Aufgabe hat nichts live aktiviert.
5. Auf einer isolierten Umgebung mit den freigegebenen Daten den Vergleich, fehlende Nachweise, Auswahl/Absenden/Replay, Widerruf und Mobil-/Desktopdarstellung prüfen. Keine freigegebene Gesamtmaschinenleistung aus dem Ergebnis ableiten.
6. Für Änderung oder Widerruf die **bestehende Datei** mit exklusivem `flock(LOCK_EX)` öffnen/sperren, danach in-place vollständig schreiben/trunkieren und flushen. Erst dann die Sperre lösen. Nicht vor der Sperre trunkieren; nicht per Rename/Unlink austauschen. Bereits laufende gemeinsame Leser schließen ihre Transaktion ab, bevor der exklusive Widerruf abgeschlossen wird; neue Leser scheitern während der exklusiven Sperre. Nach abgeschlossenem Widerruf sind keine neuen Auswahlen aus diesem Vertrag möglich. `status="revoked"` und eine erhöhte Vertragsrevision bewahren die nachvollziehbare Entscheidung. Ein Wiederfreischalten benötigt erneut geprüfte Belege und eine neue Revision.

## Lokale Nachweise und offene Daten

`python3 tests/items/technical-data.py --bergcold-public-only` prüft synthetische Publikationen, zwei Websites desselben Mandanten, fremde Mandanten, unveröffentlichte Artikel, exakte Revisionen/Hashes, Rechtebelege, Archivintegrität, Manipulationen, ausreichende Top-3-Empfehlungen und 0/1/2/3 Treffer, Preise, Speicherung/Replay und Widerruf. Der echte Inquiry-Controller sowie `shops.js` werden über lokales HTTP und Chromium bei 390/1280 px geprüft. `python3 tests/items/technical-data.py --bergcold-attributes-only` prüft zusätzlich generierte Version-2-Snapshots mit 45 Maschinen/129 Instanzen, den 100-kW-Fall, Quellenrechte, veraltete Attribute/aktive Revisionen, unveränderte Historie und den privaten HTTP-Export. `python3 tests/items/technical-data.py` ergänzt die bestehenden privaten technischen/Anfrage-/Artikeldatei-Regressionsprüfungen. `python3 tests/security/shop-inquiry-quote.py` deckt FORM_CALC, Katalog, Varianten, Angebote und PDF ab.

Mit realen Produktivdaten wurde nichts geprüft. Für produktive Nutzung müssen die tatsächlichen Attribute, aktiven Archive, dokumentierten Einsatzgrenzen, Quellenrechte und der konkrete Website-Publikationsvertrag geprüft und separat bereitgestellt werden. Die produktiv genannten 45 Modelle und 129 Verdichter wurden hier ausschließlich synthetisch nachgebildet; ein realer Datenabgleich fand nicht statt. Es gab keinen Produktivzugriff, keine Migration, keine Live-Formularänderung, keinen Push und kein Deployment.
