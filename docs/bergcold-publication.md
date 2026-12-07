# Öffentlicher BERGCOLD-Vergleich: lokale Implementierung und spätere Freischaltung

## Umfang und Freigabegrenze

Die bestehende Anfrage-Methode `bergcold` kann ausdrücklich veröffentlichte Maschinen und Stufen einer einzelnen Website vergleichen. Ohne Publikationskonfiguration bleibt die bisherige manuelle Anfrage verfügbar. Es wurde kein bestehendes Formular aktiviert oder geändert. Es gibt keine Migration, keinen Import, keine technische Freigabe und keine Versionsänderung.

`Shops_Service_BergcoldPublication` prüft einen ausschließlich serverseitigen Publikationsvertrag. `Shops_Service_Bergcold` projiziert daraus erlaubte öffentliche Ergebnisse und speichert eine bewusste Auswahl. `TechnicalDataset::withPublishedBergcold()` verwendet denselben Berechnungspfad wie der private Einstieg `evaluateBergcold()`, einschließlich D3, Einsatzgrenzen, Kennlinienbedingungen und Verdichtersummen. `BergcoldSelection` stellt gemeinsame Ergebnisbildung und Sortierung bereit. Es wird kein Benutzer angemeldet oder imitiert. Die privaten Lese-, Import-, Freigabe- und Dateiendpunkte behalten ihre Rechteprüfungen und verweigern Gäste/Site-Kontexte.

Die einzige erlaubte Publikationsnutzung ist `preliminary_compressor_estimate`. Sie erlaubt ausdrücklich nur die Darstellung mathematischer Verdichterbeiträge, auch aus `draft`-Revisionen mit fehlenden Nachweisen, mit entsprechendem Warnhinweis. Sie erteilt weder Maschinen- noch Betriebsfreigaben. `draft` bleibt `draft`, `eligible` bleibt `false`. Zurückgezogene Kennlinien, bekannte Grenzüberschreitungen, widersprüchliche Bedingungen und unvollständige Berechnungen erzeugen keine Kandidaten. Fehlende Einsatzgrenzen werden als fehlende technische Nachweise angezeigt. Die zentralen Annäherungen bleiben Wasser 5 K und Luft 15 K.

## Vertrauenswürdige Dateien und Formularreferenz

Beide Verzeichnisse müssen reale absolute Pfade außerhalb des Repositorys **und aller Webroots** sein. Keine Symlink-Pfade oder Symlink-Dateien. Die Anwendung legt diese Verzeichnisse oder Publikationsdateien nicht an. Der Betreiber muss Schreibrechte auf den berechtigten Freigabeverantwortlichen beschränken; der PHP-Prozess benötigt nur Leserechte. Kein Upload- oder öffentlicher Konfigurationsendpunkt darf dort schreiben. Der Vertrag ist eine bewusst bereitgestellte Betreiberfreigabe, keine automatisch verifizierte rechtliche Erklärung.

| Umgebungsvariable | Datei |
| --- | --- |
| `DEWAWI_BERGCOLD_CATALOG_DIR` | `<ownerid>-<sha256(catalog_key)>-r<catalog_revision>.json` |
| `DEWAWI_BERGCOLD_PUBLICATION_DIR` | `<ownerid>-<siteid>-<sha256(publication_key)>.json` |

Der Zuordnungskatalog folgt unverändert [bergcold-sizing.md](bergcold-sizing.md). Sein Hash ist `hash('sha256', Items_Service_TechnicalJson::encode((new Items_Service_Bergcold())->catalog($catalog)))`. Er bindet den vollständigen Katalog mit seinen belegten Maschinen-/Verdichteridentitäten, Instanzen, Bedingungen, Stufen und exakten technischen Payload-Hashes/Revisionen. Der Hash ist nicht der Hash einer beliebig formatierten Quelldatei. Dateibasierte Kennlinien benötigen zusätzlich ihre bestehenden unveränderlichen Artikelarchive und die registrierte technische Revision; `active.json` wird nicht als automatische Revisionsauswahl verwendet.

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
  "format_version": 1,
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
    "water_outlet_degC": {"min": "<allowed-min>", "max": "<allowed-max>"},
    "ambient_degC": {"min": "<allowed-min>", "max": "<allowed-max>"},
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

## Öffentliche Ausgabe

Erforderliche `output_fields` sind `model`, `cooling_capacity`, `deviation`, `compressor_count`, `stages`, `power_input`, `compressor_cop`. Optional und einzeln freizugeben sind:

- `description`: nur öffentlicher Kurztext `shopdescriptionshort`, ohne HTML, maximal 512 Zeichen; keine private Artikelbeschreibung.
- `circuit_count`: nur aus der belegten Katalogangabe, sonst `null`. Stufen werden ausschließlich aus veröffentlichten und tatsächlich berechenbaren Katalogeinträgen zusammengestellt.
- `price`: nur positiver aktueller Artikelgrundpreis mit aktiver Währung desselben Eigentümers. Fehlende Daten bleiben `null` mit Hinweis. Ohne diese Erlaubnis erscheinen keine Preis-/Währungsfelder. Optionen, Rabatte und Sonderpreise werden nicht erfunden.

Der Name stammt aus `shoptitle`, ersatzweise aus dem bereits öffentlichen Artikeltitel. Die öffentliche Antwort enthält ausschließlich diesen Artikeltext/SKU, Stufe, Summen, Abweichungen, zulässige Zusatzfelder, feste Warnungscodes und eine opake Auswahl-Prüfsumme. Keine Verdichteridentitäten, Koeffizienten, Dateipfade, Quellenunterlagen, technischen Payloads oder internen Freigabenachweise gelangen zum Browser. Alle Texte werden beim Rendern maskiert. Der Vergleich zeigt alle gültigen veröffentlichten Kandidaten ober- und unterhalb des Bedarfs. Die bestehende deterministische Sortierung nach absoluter Abweichung, dann oberhalb/am Bedarf, SKU und Stufe bleibt bestehen.

## Ressourcen und Speicherung

| Grenze | Wert |
| --- | --- |
| Publikationsdatei / Katalogdatei | 1 MiB / 2 MiB |
| Maschinen-/Stufenpaare | höchstens 100 |
| Verdichterinstanzen pro öffentlichem Vergleich / unterschiedliche Kennlinien | 512 / 128 |
| Einsatzpolygon | höchstens 128 Eckpunkte vor der D3-Polygonprüfung |
| Technischer DB-Payload / Archiv-JSON | jeweils 256 KiB |
| Einzelne technische Datei / alle unterschiedlichen gelesenen Archivdateien | 2 MiB / 16 MiB |
| Serialisierte öffentliche Vergleichsdaten vor HTML-Darstellung | 128 KiB; Überschreitung sperrt den Vergleich, keine stille Kürzung |
| Historischer Nachweis / vollständige gespeicherte Anfrage | 64 KiB / 65.535 Bytes der vorhandenen TEXT-Spalte |
| Berechnungsrate | 30 je Website/IP pro Minute, zusätzlich 120 je Website pro Minute |
| Bestehende abschließende Anfragebegrenzung | unverändert 5 je Website/IP pro Stunde |

Temperaturen müssen innerhalb der expliziten Publikationsbereiche liegen, deren äußere Grenzen jeweils −100 bis 200 °C sind. Der positive Bedarf ist auf einen Teilbereich von 0,001 bis 100.000 kW zu beschränken. Diese Eingabegrenzen sind **keine Einsatzgrenzen einer realen Maschine**; Te/Tc und die vorhandenen D3-Grenzen werden zusätzlich geprüft. Ungültige, nicht endliche oder nicht ausreichend exakt darstellbare Werte bleiben gesperrt.

Der vorhandene technische Mandantenlock wird ohne Wartezeit angefordert. Zwischen Arbeitsschritten wird ein Laufzeitbudget von 5 Sekunden geprüft; es ist kein Ersatz für die betrieblichen PHP-/DB-/HTTP-Zeitlimits einzelner blockierender I/O-Operationen. Bestehende DB-/Webserver-Grenzen müssen für den öffentlichen Betrieb passend eingerichtet sein. Fehlende oder erschöpfte Berechnungsressourcen erlauben weiterhin die normale Anfrage ohne Modellauswahl.

Beim Absenden werden alle Eingaben, Katalog-/Publikationsbindungen, Artikel, Zustände, Quellen, Revisionen, Hashes und kaufmännischen Angaben erneut gebildet. Client-Ergebnisse, Preise und technische IDs sind nicht maßgeblich. Prüfung und `saveOnce()` laufen unter einem gemeinsamen SQL-Transaktions-/Mandantenlock; aktuelle Shop-, Artikel-, Kategorie-, Kennlinien-, Währungs- und Formulardaten werden gesperrt gelesen. Die Publikationsdatei bleibt bis zum Commit gemeinsam gesperrt und wird erneut auf unveränderten Hash und Gültigkeit geprüft.

Die Anfrage speichert `_selection.bergcold_public`: ursprüngliche Eingaben, Berechnungsversionen, feste Annäherungen/Te/Tc, Maschinen-/Stufen-/Verdichterbelege, exakte technische Payload-Hashes/Revisionen und Quellenhashes, Summen, Grenzen/Prüfstatus, Publikationsidentität/Hash einschließlich damaliger Rechtebelege, Gültigkeit, Eingabegrenzen und erlaubter Ausgabefelder sowie Formular-/Mandanten-/Website-/Tokenbindung und Integritätshash. Keine Koeffizienten und keine internen `approval_sha256`-Nachweise werden eingebettet. Der Nachweis ist nur im bestehenden berechtigten internen Anfragebereich sichtbar und wird öffentlich auch beim Replay aus der Sitzung entfernt. Bestehende Anfragen werden nicht nachträglich geändert. Replay desselben Tokens liefert den vorhandenen Datensatz auch nach einem Widerruf; neue Auswahlen werden abgewiesen. Historische Werte bleiben ohne erneute Berechnung lesbar. Es entsteht kein automatisches Angebot, keine Finalisierung und keine Angebots-E-Mail.

## Spätere Aktivierung und Widerruf durch den Betreiber

1. Reale Maschinen-/Verdichterartikel und unveränderliche technische Revisionen einschließlich vorhandener Artikelarchive separat bereitstellen und prüfen. Die bekannten produktiven Stückzahlen/Beispiel-IDs sind kein Nachweis einer lokalen Datenbasis.
2. Tatsächliche Bestückungen je Maschinenstufe, Kreisbelege, Kennliniensätze/Betriebsbedingungen, exakte Revisionen/Hashes und Quellenbelege in einem überprüften Zuordnungskatalog liefern. Keine Bestückung aus Modellnamen ableiten.
3. Quellen-/Veröffentlichungsrechte für sämtliche verwendeten Quellen und die ausdrücklich vorläufige öffentliche Nutzung dokumentieren und durch einen Verantwortlichen verifizieren. Publikationsbereich, Eingabegrenzen, zulässige Artikel/Texte/Preise, Website und Ablaufdatum bewusst festlegen.
4. Private, geschützte Verzeichnisse und Umgebungsvariablen einrichten; geprüften Katalog und passendes Manifest bereitstellen. Öffentliche Artikel-/Kategoriezuordnung und tatsächliche Website-Funktionen prüfen. Für ein neu eingerichtetes Formular die serverseitigen Referenzen setzen. Dies ist eine spätere separate Aktivierung; diese Aufgabe hat nichts live aktiviert.
5. Auf einer isolierten Umgebung mit den freigegebenen Daten den Vergleich, fehlende Nachweise, Auswahl/Absenden/Replay, Widerruf und Mobil-/Desktopdarstellung prüfen. Keine freigegebene Gesamtmaschinenleistung aus dem Ergebnis ableiten.
6. Für Änderung oder Widerruf die **bestehende Datei** mit exklusivem `flock(LOCK_EX)` öffnen/sperren, danach in-place vollständig schreiben/trunkieren und flushen. Erst dann die Sperre lösen. Nicht vor der Sperre trunkieren; nicht per Rename/Unlink austauschen. Bereits laufende gemeinsame Leser schließen ihre Transaktion ab, bevor der exklusive Widerruf abgeschlossen wird; neue Leser scheitern während der exklusiven Sperre. Nach abgeschlossenem Widerruf sind keine neuen Auswahlen aus diesem Vertrag möglich. `status="revoked"` und eine erhöhte Vertragsrevision bewahren die nachvollziehbare Entscheidung. Ein Wiederfreischalten benötigt erneut geprüfte Belege und eine neue Revision.

## Lokale Nachweise und offene Daten

`python3 tests/items/technical-data.py --bergcold-public-only` prüft synthetische Publikationen, zwei Websites desselben Mandanten, fremde Mandanten, unveröffentlichte Artikel, exakte Revisionen/Hashes, Rechtebelege, Archivintegrität, Manipulationen, alle Alternativen, Preise, Speicherung/Replay und Widerruf. Der echte Inquiry-Controller sowie `shops.js` werden über lokales HTTP und Chromium bei 390/1280 px geprüft. `python3 tests/items/technical-data.py` ergänzt die bestehenden privaten technischen/Anfrage-/Artikeldatei-Regressionsprüfungen. `python3 tests/security/shop-inquiry-quote.py` deckt FORM_CALC, Katalog, Varianten, Angebote und PDF ab.

Mit realen Produktivdaten wurde nichts geprüft. Für produktive Nutzung fehlen weiterhin die tatsächlichen Zuordnungen, lokal bereitgestellten Artikel-/Archiv-/Kennliniendaten, freigegebenen Quellenrechte und der konkrete Website-Publikationsvertrag. Es gab keinen Produktivzugriff, keine Migration, keine Live-Formularänderung, keinen Push und kein Deployment.
