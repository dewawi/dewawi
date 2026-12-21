# Upgrade auf DEWAWI 1.2.0

Diese Anleitung führt eine bestehende Installation von **1.1.9** auf **1.2.0**. Ältere Installationen folgen
zuerst den veröffentlichten Upgrades bis 1.1.9 (1.1.8 → 1.1.9: [release-1.1.9.md](release-1.1.9.md#upgrade-from-118)).
Änderungen im Einzelnen: [CHANGELOG](../CHANGELOG.md); Build und Prüfergebnisse:
[release-1.2.0.md](release-1.2.0.md).

## 1. Voraussetzungen

- PHP 8.2 oder neuer (64 Bit) mit den Erweiterungen aus [release-1.1.9.md](release-1.1.9.md#system-requirements).
  Optional `pdftotext` (Paket `poppler-utils`) und `prlimit` (`util-linux`), damit Unterlagen und
  PDF-Anhänge gelesen werden können.
- MariaDB 10.5, 10.6, 10.11 oder 11.4 mit den Standardkollationen; MariaDB 11.8+ und MySQL werden nicht
  unterstützt. <!-- geprüfte Versionen nach der Endabnahme eintragen -->
- **Zugang zum Terminal** (SSH oder die Kommando-/Cron-Funktion des Hosters mit PHP-**CLI**): Das Upgrade
  von 1.1.9 auf 1.2.0 lässt sich nicht allein im Browser ausführen (Abschnitt 4).
- Ein Cron-Eintrag pro Minute für den E-Mail-Abruf, falls Postfächer genutzt werden (Abschnitt 6).
- Datenbankkonto mit SELECT, INSERT, UPDATE, CREATE, DROP und ALTER auf der DEWAWI-Datenbank; im
  Datenbank-Updatemodus (Browser/Terminal) zusätzlich DELETE für den Update-Status, im Worker-Updatemodus
  zusätzlich global `READ_ONLY ADMIN` (MariaDB 10.5: `SUPER`). INDEX und REFERENCES sind nicht nötig.
  **DROP ist neu** (Migration 035 benennt Tabellen um). Fehlende Rechte nennt die Update-Seite vor der
  Freigabe mit Namen. Rechte einer aktiven Standardrolle und an `PUBLIC` zählen mit; Rechte nur auf einzelnen
  Tabellen oder über nicht aktive Rollen werden nicht erkannt.

## 2. Vor dem Upgrade

1. **Sicherung** anlegen und prüfen, Datenbank und Dateien vom selben Zeitpunkt:
   - die komplette Datenbank, einschließlich `dewawi_schema_migration` und `dewawi_system_update`;
   - unter `configs/`, soweit vorhanden: `database.ini`, `mail.ini`, `site.ini`, `magento.ini`, `albis.env`,
     `update-storage*.json` und **`configs/mail-credentials.key`** – ohne diesen Schlüssel sind gespeicherte
     SMTP-, IMAP-, eBay- und KI-Zugangsdaten unlesbar;
   - `files/` (einschließlich `files/library/`, `files/mail/`, `files/documents/`, ohne das temporäre
     `files/import/`), `media/` und eigene Website-Themes unter `templates/`;
   - im Hosting- oder Worker-Modus auch das Update-Statusverzeichnis außerhalb der Installation.

   Details: [Sicherungsumfang](../tools/updates/DATABASE.md#backup-scope). Die Anwendung erstellt und prüft
   keine Sicherungen selbst.
2. **Weiterleitungen unter `_preview`** prüfen (nur lesen):
   `SELECT id, shopid, clientid, path FROM slugredirect WHERE deleted = 0 AND (path = '_preview' OR path LIKE '\_preview/%');`
   Ein Treffer wäre nach dem Update nicht mehr erreichbar, weil die Seitenvorschau diesen Pfad belegt; vorher
   auf eine andere Quelle umstellen. Es wird nichts automatisch geändert.
3. **Eigene Website-Themes und Vorlagen** (`css/themes/<name>.css`, eigene Templates) auf Bootstrap 5
   und jQuery 4 prüfen: `data-toggle` → `data-bs-toggle`, `sr-only` → `visually-hidden`, `ml-*`/`mr-*` →
   `ms-*`/`me-*`, `btn-block` → `w-100`, `form-group` → `mb-3`, `jumbotron` entfällt. Vollständige Zuordnung:
   [Website-Themes](site-themes.md#upgrading-own-themes-and-templates-from-bootstrap-4). Die mitgelieferten
   Themes sind umgestellt.
4. **Betreiber der Installation festlegen.** Nach dem Update ist zunächst niemand Betreiber, und die
   Installation bleibt in Wartung, bis der Serverbetreiber mindestens ein Konto bestimmt (Abschnitt 5). Vorher
   klären: welche aktiven Administratorkonten (Benutzer-IDs) künftig Updates, Dateiablage, Mandanten und
   Serverinformationen verwalten, wer den SQL-Befehl ausführt und dass dafür Datenbankzugang bereitsteht.
   Das Konto, das das Update freigibt, sollte darunter sein: Es gibt nach dem Update gegebenenfalls die
   SMTP-Konten frei. Alle anderen Administratoren verwalten danach nur noch ihren Mandanten.
5. **Andere Datenbankverbindungen** mit offenen Transaktionen (laufende Sicherungen, SQL-Konsolen,
   Auswertungen) vor dem Start beenden.
6. Eigene Auswertungen oder Sicherungsskripte, die Tabellen `mailknowledge*` nennen, auf `library*`
   umstellen (Migration 035).

## 3. Dateien aktualisieren

1. Das vollständige Paket hochladen und entpacken; eigene `configs/`-Dateien, `files/` und `media/`
   behalten. `install/` bleibt erhalten (Migrationskatalog unter `install/config/migrations/`). Composer
   wird nicht benötigt, alle Laufzeitbibliotheken (`vendor/`, `library/Bootstrap/`, `library/jQuery/`) sind
   enthalten.
2. Web- und Terminalcode gemeinsam aktualisieren und **das Datenbank-Update unmittelbar anschließen**. Bis dahin
   läuft der neue Code auf dem alten Schema: E-Mail, Unterlagen und neue Website-Funktionen melden, dass ein
   Datenbank-Update aussteht; gespeicherte SMTP-Passwörter werden bis zur Umstellung nicht verwendet.
3. **Private Speicherbereiche schützen.** Der Webserver muss `files/library/`, `files/mail/`,
   `files/documents/` und `files/import/` (auch als Vorschaubild unter `cache/thumbs/files/…`) verweigern und
   unter `files/` keine Skripte ausführen oder Ordner auflisten. Die `.htaccess` des Pakets enthält diese Regeln,
   die neue `.htaccess` muss also mit hochgeladen werden. Server ohne `.htaccess`-Unterstützung (nginx, Apache mit
   `AllowOverride None`) brauchen die gleichwertigen Regeln aus
   [Dateiablage](documents.md#file-storage-fileslibrary) in ihrer Konfiguration. `library/Bootstrap/` und
   `library/jQuery/` müssen dagegen ausgeliefert werden.

## 4. Datenbank-Update

1. *Administration → System → Updates*: Plan vorbereiten. Er umfasst immer alle offenen Schritte
   `1.1.9-1.2.0/001`–`038`. Vorbereiten, Prüfen und Freigeben ändern nichts und starten keine Wartung.
2. Plan freigeben. Weil der Plan Schritte enthält, die nicht im Browser laufen dürfen (Indexe, Fremdschlüssel
   auf bestehende Tabellen, Datenübernahmen, Umbenennungen; u. a. 001, 002, 024, 032, 034, 035, 036, 038), zeigt die
   Seite einen Terminalbefehl.
3. Den angezeigten Befehl (`php tools/update-hosting.php … --command=execute --request=<id>`) **einmal** als
   Benutzer des Webservers ausführen. Erst der gestartete Lauf pausiert die Installation: Er wartet laufende
   Anfragen und Worker begrenzt ab, prüft Plan, Freigabe und Rechte erneut, führt die Migrationen aus und
   meldet nach den Migrationen, dass ein **Betreiber bestimmt werden muss** (Abschnitt 5). Bis dahin bleibt die
   Installation in Wartung.
4. In der Wartung stellt das Update gespeicherte SMTP- und eBay-Zugangsdaten auf die verschlüsselte Form um
   und bereinigt alte Sitzungen. Nach der Bestimmung des Betreibers auf der Update-Seite unter
   „E-Mail-Versand (SMTP)“ die Konten unter „Freigabe erforderlich“ prüfen und gezielt freigeben (oder die
   Einschränkung akzeptieren) und den Normalbetrieb freigeben.

**Wenn etwas schiefgeht**: Endete der Start, bevor er angenommen wurde (System beschäftigt), wurde nichts
ausgeführt; die Freigabe bleibt gültig und derselbe Befehl kann wiederholt werden. Ein angenommener, aber
fehlgeschlagener, unterbrochener oder unklarer Lauf bleibt **in Wartung** und wird nie automatisch
wiederholt; vor jeder Wiederherstellung `dewawi_schema_migration` und die betroffenen Tabellen prüfen
([Abgleich](sql-migration-reconciliation.md)). Sind Tabellen eines Schritts ohne passenden Eintrag bereits
vorhanden, bricht das Update vor der ersten Änderung als unklarer Zustand ab.

**Konsolidierte Datei** (optional, nur Terminal): `update-1.1.9-1.2.0.sql` enthält dieselben Migrationen
001–038 mit ihren Prüfsummen. Nach Prüfung der veröffentlichten SHA-256 wird sie mit
`php tools/migrate.php --config=… --environment=… --command=plan --bundle=update-1.1.9-1.2.0.sql` geprüft
und mit `--command=apply` ausgeführt; eine vom Katalog abweichende Datei wird vor jeder Ausführung
abgelehnt. Sie schreibt dieselbe Migrationshistorie wie die Einzelschritte, bereits ausgeführte Schritte
werden übersprungen. Nie direkt in die Datenbank importieren. Danach gilt ebenfalls Abschnitt 5.

**Sperren anderer Verbindungen**: Jede Anweisung wartet im Terminal und Worker höchstens 120 Sekunden auf
Sperren anderer Verbindungen (im Browser 3 Sekunden). Endet die Wartezeit, hat die Anweisung nachweislich
nichts verändert; der Schritt wird als fehlgeschlagen mit `lock_wait_timeout` protokolliert und bleibt ohne
automatische Wiederholung zur Prüfung gesperrt (siehe [M1](../tools/migrations/README.md)).

## 5. Nach dem Update

- **Betreiber der Installation bestimmen** (Migration 038, sofort nach dem Update): Kein Konto ist zunächst
  Betreiber, kein Administrator wird es automatisch. Bis mindestens ein aktiver Betreiber bestimmt ist, antwortet
  jede Seite, auch öffentliche Websites und Shops, Cron und `tools/migrate.php`, mit Wartung („Maintenance
  unavailable“, HTTP 503), und die Update-Seite öffnet sich nur Betreibern. Wer die Datenbank verwaltet,
  bestimmt nach einer Sicherung einmalig die Betreiber unter den aktiven Administratoren:

  ```sql
  UPDATE user SET systemoperator = 1 WHERE id IN (...) AND admin = 1 AND activated = 1 AND deleted = 0;
  ```

  Die nächste Anfrage beendet die Wartung von selbst, eine Anmeldung ist dafür nicht nötig. Müssen noch
  SMTP-Konten freigegeben werden, auch das Konto des freigebenden Administrators bestimmen. Die Rechte der
  übrigen Administratoren für ihren Mandanten bleiben unverändert. Migration 036 kopierte die
  Administratorkennung in eine Spalte `user.operator`; die Anwendung liest sie nie, 038 entfernt sie wieder.
  Vor 038 ist niemand Betreiber (aktive Administratoren dürfen nur das Update ausführen, wie in 1.1.9), und
  scheitert der Lauf zwischen 036 und 038, bleibt die Installation in Wartung. Siehe [Betreiber](operators.md) und
  [Betreiber nach 038](../tools/updates/DATABASE.md#operator-of-the-installation-after-038).
- **Mandantenhierarchie**: Höchstens zwei Ebenen. Ältere tiefere Zuordnungen oder Zuordnungen zu gelöschten
  Mandanten bleiben erhalten, gewähren aber keine zusätzlichen Rechte; die lesenden Abfragen in
  [Mandantenhierarchie](operators.md#tenant-hierarchy) finden sie, der Betreiber korrigiert sie durch die Wahl
  eines Hauptmandanten.
- **Dateiablage**: Ein Betreiber lässt unter *Einstellungen › System › Dateiablage* den Schutz prüfen. Die Seite
  ruft eine harmlose Probedatei über den Webserver in mehreren Schreibweisen ab und zeigt *geschützt* oder *nicht
  geschützt*. Erst nach bestandener Prüfung werden neue Unterlagen in `files/library/` gespeichert; danach je
  Mandant „In die Ablage übernehmen“ (ohne Browser: `tools/documents-storage.php`). Bis dahin bleibt alles am
  bisherigen Ort, nichts geht verloren. Nach einem Umzug, einer Wiederherstellung in einen anderen Ordner oder einer
  Änderung von Webserver oder Domain die Prüfung wiederholen. `files/library/` gehört in jede Sicherung.
- **Rechte**: Unterlagen (*DEFAULT › documents*: *Ansehen*/*Bearbeiten*), persönliche Postfächer (*E-Mail →
  Postfächer*); in gemeinsamen Postfächern *Bearbeiten erlauben*, *Senden erlauben* und *Verschieben erlauben*
  je Mitglied. Nichts davon wird automatisch vergeben; bestehendes Firmenwissen bleibt für alle mit E-Mail-Zugang lesbar.
- **Website-Adressen**: Ist die Verwaltung unter mehreren Namen, hinter einem Reverse Proxy oder unter einem
  Basispfad erreichbar, `configs/site.sample.ini` nach `configs/site.ini` kopieren und alle Adressen der
  Verwaltung eintragen. Ohne die Datei dürfen nur Betreiber Websites aktivieren oder Adressen aktiver Websites
  ändern, und noch nicht aktive Websites haben keine Vorschau.
- **KI-Hinweise** bleiben aus, bis ein Unternehmen seinen eigenen Zugang einrichtet; Betrieb und Datenschutz:
  [Betrieb der KI-Hinweise](mail-inbox.md#operation-of-the-ai-hints).
- Hinter einem Reverse Proxy muss der Webserver die Client-Adresse setzen (z. B. `mod_remoteip`), sonst zählt
  die Anmeldebegrenzung alle Anmeldungen als eine Adresse. `cache/` muss beschreibbar sein.
- **Excel-Import von Artikeln**: Leere Zellen für Preis, Einkaufspreis und Steuersatz behalten ab 1.2.0 die
  gespeicherten Werte bestehender Artikel, fehlende Spalten ändern nichts. Sollen Preise oder Einkaufspreise
  geleert werden, wird das in der Importvorschau ausdrücklich gewählt; der Steuersatz wird nie geleert.
  Eigene Importvorlagen, die sich auf das frühere Leeren verlassen, entsprechend anpassen. Der CSV-Import ist
  unverändert.

## 6. Cron-Einträge

```
* * * * * php /pfad/zu/dewawi/application/cli/mail-sync.php --mode=run
*/5 * * * * php /pfad/zu/dewawi/application/cli/mail-ai.php --mode=run
```

Den Abruf genau einmal je Installation einplanen; einen vorhandenen Fünf-Minuten-Eintrag ersetzen. Der KI-Lauf
ist nur nötig, wenn KI-Hinweise genutzt werden.

## 7. Bekannte Einschränkungen

Siehe [CHANGELOG](../CHANGELOG.md) (*Bekannte Einschränkungen*) und
[release-1.2.0.md](release-1.2.0.md#known-limitations).
