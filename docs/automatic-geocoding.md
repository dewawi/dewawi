# Automatische Kontakt-Geocodierung

Die Adressspeicherung merkt neue/geänderte Kontaktadressen lokal vor. Ein begrenzter
CLI-Worker verarbeitet ausschließlich die erste aktive Rechnungsadresse nach
`ordering, id`, genau wie die Karte. HTTP und Auto-Save rufen keinen Provider auf.
Telefonänderungen erzeugen keinen neuen Auftrag. Die Anzeige steht direkt unter
der Adressgruppe und zeigt den Status des ausgewählten Rechnungsempfängers.

Postalische Änderungen löschen `latitude`, `longitude` und `geoupdated` atomar und
erzeugen eine zufällige Revision. Dadurch zeigt die Karte keine alte Position.
Adressauswahlwechsel invalidieren laufende Ergebnisse, auch beim Wechsel zurück.
Die Adressrevision, die unveränderten postalischen Felder, Mandant, Kontakt und
aktive Auswahl werden vor der Übernahme erneut geprüft. Kontakt und Adresse werden
nur während kurzer SQL-Transaktionen gesperrt, niemals während HTTP.

Historische Positionen und Einmalimportjournale werden weder migriert noch erneut
verarbeitet. Unveränderte historische Datensätze behalten NULL in den neuen
Statusfeldern. Eine neue Auswahl einer historischen Adresse ohne Position wird
vorgemerkt. Belegadressen außerhalb `contacts/contact` bleiben unverändert.

## Schema vor der Code-Aktivierung

Anwendungsversion bleibt 1.1.8. Das Schema wird über die reguläre M1-Migration
`install/config/migrations/1.1.8-1.1.9/004-contact-geocoding.sql` nach 001–003
installiert. `registry.json` enthält die feste Reihenfolge und Abhängigkeiten.
`structure.sql` enthält bereits dasselbe Zielschema für Neuinstallationen.
Der nachträglich ergänzte Geocoding-Block wurde aus dem alten Upgradepfad entfernt.

004 ergänzt fünf Felder an `address`, den Index `geocoding_due` sowie die
InnoDB-Tabelle `contact_geocoding_quota`. Sie enthält ausschließlich additive,
vom M1-Parser unterstützte DDL und keine Rückbefüllung oder Koordinatenänderung.
Neue Statusfelder historischer Adressen bleiben NULL; Versuche und Fälligkeit
starten bei 0. Ein vorhandenes Objekt wird vor dem ersten DDL als ungeklärter
Zustand abgewiesen, statt übersprungen oder als Erfolg registriert zu werden.
Ein Abbruch kann bereits DDL hinterlassen; M1 sperrt automatische Wiederholungen.

Unter Administration → System → Updates liest „Updates prüfen“ nur Katalog und
Historie. Erst „Wartung aktivieren und nächsten Schritt vorbereiten“ richtet bei
Bedarf Updatezustand ein und sperrt andere Anwendungszugriffe. Nach Backup-/Restore-
und Schreibpausenbestätigung führt eine eigene Freigabe genau einen geeigneten
Schritt über M1 aus. Für ungeeignete/lange Schritte bleibt der betreute technische
Lauf erforderlich. Basisregistrierung und fachliche Migrationen sind getrennt.

Fehlendes Schema, manuell teilweise/vollständig installierte Objekte, korrekte
M1-Ausführung und Neuinstallationen sind getrennte Zustände. **Weder die alte
Upgrade-Datei noch 004 manuell erneut ausführen und keine Historie erfinden.**
Der verbindliche Istzustands- und Freigabeweg steht in
[SQL-Inventur und Abgleich](sql-migration-reconciliation.md); Bedienung und Grenzen
in [M2G DATABASE.md](../tools/updates/DATABASE.md).

Vor Code-/Worker-Aktivierung muss das Schema vollständig geprüft sein. Bei
fehlenden Adressfeldern zeigt die Statusanzeige den notwendigen Datenbankabgleich;
fehlgeschlagene Adressspeicherungen werden zurückgerollt. Dies ist keine Freigabe,
mit unvollständigem Schema weiterzuarbeiten. Codex ändert nur Wegwerfdatenbanken.

## Private Konfiguration und Freigabe

1. `configs/automatic-geocoding.sample.ini` außerhalb aller öffentlich erreichbaren
   Verzeichnisse ablegen. Verzeichnis 0700, Datei 0600, kanonischer absoluter Pfad
   ohne Symlinks. Der ausführende PHP-Benutzer muss die Datei lesen können.
2. `provider.enabled=false` belassen, bis Vertrags-/Verarbeitungsfreigabe,
   Provider-Credits, Rate und Datenschutzfreigaben geprüft sind. Ein ausschließlich
   für diesen Worker reservierter API-Schlüssel wird empfohlen. Die SQL-Quote gilt
   installationsweit für diesen Worker; Einmalwerkzeuge und andere Anwendungen
   besitzen eigene Zähler und müssen im zugeteilten Budget berücksichtigt werden.
   Keine parallelen Provider-Verbraucher ohne entsprechend getrennte Budgets.
3. `processing_approval`, `terms_approval`, ein zukünftiges
   `approval_valid_until` (Unix-Zeit UTC), `daily_credits` (1–3000) und
   `interval_seconds` (1–3600) ausdrücklich setzen. Ein synchroner Suchaufruf
   reserviert vorab einen Credit; auch fehlgeschlagene/abgebrochene Aufrufe werden
   vorsichtshalber gezählt. Tagesgrenzen sind UTC. Schlüsselwechsel stoppt mit
   generischer Fehlermeldung: Quote nicht blind löschen, sondern Verbrauch und
   freigegebene Schlüsselzuordnung vor einer manuellen Umstellung prüfen.
4. Mandant 100 hat im Muster eine **deaktivierte** Freigabesektion. Andere Mandanten
   sind ohne eigene explizite Sektion gesperrt. Freigaben gelten für den Eigentümer
   der Kontakte; berechtigte Child-Benutzer können die freigegebenen Parent-Kontakte
   nach den bestehenden Modul-/Objektrechten bearbeiten. Benutzerrechte ersetzen
   niemals die externe Datenfreigabe.
5. Für jeden aktuellen Rechnungsadressstand `--mode=review --contact=ID` ausführen,
   die Adresse im ERP prüfen und nur öffentliche, nicht persönliche und nicht
   vertrauliche Adressen mit allen drei Flags sowie einer Prüfungsreferenz
   freigeben. Der ausgegebene Fingerprint bindet Adresse, Eigentümer, Kontakt,
   Erstellungsstand und unveränderte postalische Felder. Neue/geänderte Adressen
   benötigen eine eigene Prüfung; Rollen oder Tags bewirken keine Freigabe.
   Ohne Freigabe gibt es den sichtbaren Status „Standortermittlung nicht freigegeben“
   und keine Anfrage. Die Review-Ausgabe enthält keine postalischen Texte.
6. Dieselbe private Datei im Web-PHP über
   `DEWAWI_AUTOMATIC_GEOCODING_CONFIG=/privat/automatic.ini` verfügbar machen.
   Ohne lesbare, gültige Freigabe zeigt das Formular einen gesperrten Status;
   Adressen können weiterhin gespeichert werden. Der Worker erhält den Pfad
   ausdrücklich als Argument. Konfigurationsänderungen atomar veröffentlichen.

Der Worker sendet nur Straße, PLZ, Ort und Ländercode. Namen, interne IDs und
Freigabereferenzen bleiben lokal. Der Anschluss folgt der [Geoapify-API-Dokumentation](https://apidocs.geoapify.com/docs/geocoding/forward-geocoding). Der fest vorgegebene Endpunkt ist
`https://api-eu.geoapify.com/v1/geocode/search`, API-Key ausschließlich im Header.
Es gibt keine automatische Nominatim-Nutzung und keine Stammdatenkorrekturen.
Die Geoapify-Validierung wird gemeinsam mit dem entfernbaren Einmalwerkzeug genutzt;
der dauerhafte Code ist von diesem Werkzeug unabhängig.

## Kontrollierter CLI-Betrieb

Ein aktiver, für den gewählten Mandanten zugelassener Benutzer benötigt Kontakt-
Leserechte und für die Verarbeitung zusätzlich Bearbeitungsrechte. Ein Child-Kontext
kann nach bestehender Freigabe den Parent-Bestand verwenden. Die Datenbank wird nie
automatisch aus `configs/database.ini` ausgewählt: `--config` und `--environment`
bezeichnen ausdrücklich die freigegebene Datenbank. Der bestehende
Installations-Wartungsschutz bleibt wie bei den anderen CLI-Einstiegen aktiv.

```sh
php application/cli/contact-geocoding-worker.php \
  --client=100 --user=SERVICE_USER_ID \
  --config=/privat/database.ini --environment=production \
  --geocoding-config=/privat/automatic.ini --mode=status

# Aktuellen Adressstand prüfen; keine API und keine SQL-Schreibzugriffe:
php application/cli/contact-geocoding-worker.php \
  --client=100 --user=SERVICE_USER_ID \
  --config=/privat/database.ini --environment=production \
  --geocoding-config=/privat/automatic.ini --mode=review --contact=CONTACT_ID

# Nach ausdrücklicher Freigabe zunächst genau einen lokalen Auftrag verarbeiten:
php application/cli/contact-geocoding-worker.php \
  --client=100 --user=SERVICE_USER_ID \
  --config=/privat/database.ini --environment=production \
  --geocoding-config=/privat/automatic.ini --mode=run --limit=1
```

`status` und `review` benötigen nur SELECT-Rechte. `run` benötigt zusätzlich UPDATE
auf die Geofelder von `address` sowie SELECT/INSERT/UPDATE auf
`contact_geocoding_quota`. Keine DDL-Rechte im Regelbetrieb. Ausgabe: aggregierte
Zähler beziehungsweise freizugebende lokale IDs/Fingerprint, keine Providerantworten
oder Schlüssel. Fehlerausgaben sind absichtlich generisch. Vor Aktivierung mit den
vorgesehenen Service-Rechten und dem tatsächlichen Schema `status` prüfen.

`--limit=1..100` begrenzt lokale Aufträge pro Aufruf (Standard 1), HTTP ist auf
15 Sekunden und 128 KiB begrenzt. Es gibt keinen Warteschlaf im Worker. Aufträge,
die wegen Quote/Backoff warten, bleiben für einen späteren Lauf bestehen. Ein
installationsweiter MariaDB/MySQL-Advisory-Lock verhindert parallele Worker auch
über mehrere Rechner. Bei `busy` arbeitet ein anderer Worker; später wiederholen.

Nach einem Abbruch bleibt der vorab gezählte Versuch mit einer 120-Sekunden-Lease
bestehen. Ein späterer Lauf übernimmt ihn erst nach Ablauf. Maximal fünf Versuche
pro Adressrevision; exponentieller Backoff, `Retry-After` und globale Sperrzeit bei
429/503. 401/403 pausieren außerdem den Provider mindestens eine Stunde.
Nicht eindeutige Ergebnisse bleiben endgültig `no_match`, ausgeschöpfte oder
permanente technische Fehler `unavailable`. Erneute normale Läufe starten diese
nicht neu. Eine tatsächliche Adresskorrektur erzeugt einen neuen Auftrag und
benötigt eine erneute Datenfreigabe. Blockierte Freigaben werden ohne API-Verbrauch
frühestens nach einer Stunde erneut bewertet. `provider.enabled=false` pausiert
externe Verarbeitung; der Worker liest die Freigabe auch vor jeder Übernahme neu.

Nach einem geprüften Einzelaufruf kann der Betreiber denselben begrenzten Befehl
kontrolliert per Cron starten, beispielsweise einmal pro Minute mit `--limit=10`.
Bei zwei Sekunden Mindestabstand erfolgt innerhalb eines kurzen Laufs meist nur
eine echte Anfrage; spätere Kandidaten bleiben bis zum nächsten Lauf vorgemerkt.
Cron wurde durch Codex weder installiert noch aktiviert.

## Genauigkeit und Grenzen

Gebäudepositionen benötigen die bisherigen strengen Komponenten-/Konfidenzprüfungen.
Stadtpositionen benötigen übereinstimmendes Land, Ort und PLZ, hohe Ortskonfidenz,
plausible Boundingbox und räumlich konsistente Kandidaten. Widersprüchliche
Regionsangaben zwischen Kandidaten führen zur Ablehnung. Das Adressschema besitzt
keine eigenen Regionsfelder. Eine fehlende PLZ oder ein nicht konfiguriertes Land
wird vor der externen Anfrage abgefangen; Länder ohne PLZ bleiben bewusst unvollständig.
Die Anzeige bezeichnet Stadt-/historische Positionen als ungefähr. Historische
Koordinaten werden dabei nicht nachträglich fachlich neu bewertet.

Direkte SQL-Schreibzugriffe außerhalb des Adressmodells umgehen dessen Vormerkung
und Invalidierung. Alle untersuchten Kontaktanlage-, Auto-Save-, Import-, Kopier-,
Lösch- und Sortierwege verwenden das Modell. Spätere Integrationen müssen ebenfalls
`Contacts_Model_DbTable_Address` verwenden. Es wird kein historischer Massenlauf
und keine automatische Erteilung von Datenschutzfreigaben eingerichtet.

## Verifikation

```sh
php tests/contacts/contact-add.php
php tests/contacts/contact-deletion.php
python3 tests/contacts/automatic-geocoding.py
python3 tests/contacts/external-geocoding.py
python3 tests/contacts/map.py
```

SQL-Suiten verwenden nur eine temporäre MariaDB unter `/tmp`, ohne Netzwerklistener.
Providerantworten werden simuliert. M1 prüft zusätzlich den echten Katalog,
Schema-Gleichheit, manuelle Teil-/Vollzustände, Abbrüche und verweigerte Wiederholungen. Historische Positionen bleiben unverändert.
