# Dauerhafte Werbesperren und Bereitstellung

Ursprünglicher Auditstand: 2026-12-03. Implementierung `46252d0c` auf Basis von `f1750706`; keine Veröffentlichung, Versionsänderung oder produktive Migration.

Der gültige Migrationsweg wurde am 05.12.2026 auf den unveränderten M1-Katalog
001–005 bereinigt. Der Abschnitt „Gültiger Migrationsweg seit 05.12.2026“ ersetzt
frühere Betriebsanweisungen und verweist auf die aktuellen Testergebnisse.

Die intern gefundenen Marketingversandwege verwenden eine verbindliche Kontrolle unmittelbar vor der SMTP-Übergabe. Gemeinsame Parent-/Child-Marketingkontexte bleiben bis zur fachlichen Entscheidung gesperrt. Eine vollständige Produktivfreigabe wird wegen dieser offenen Entscheidung und der unten beschriebenen bestehenden Upgradeabweichung nicht empfohlen.

## Datenquelle und vorhandene Sperren

`email_suppression` ist die verbindliche Quelle. Der Primärschlüssel aus `clientid` und kanonischer Adresse verhindert mehrere Einträge derselben Adresse im selben Mandanten. Die Zeile bleibt bei Kontaktlöschung, Adressänderung, Dubletten und Importen erhalten. Sperrgrund, Zeitpunkt und auslösender Benutzer werden gespeichert; bei Entsperrung zusätzlich Zeitpunkt, Benutzer und ausdrückliche Begründung. `email_suppression_event` erhält die einzelnen Änderungen als Auditnachweise. Es werden keine IP-Adressen oder zusätzlichen Kontaktstammdaten gespeichert.

Die bisherigen Felder `email.suppressed`, `email.suppressionreason` und `email.suppresseddate` bleiben als Kompatibilitätsfelder erhalten. Kontakt- und Shopmodelle übernehmen bei neuen oder geänderten Adressen den wirksamen Zustand; gewöhnliche Eingabedaten dürfen diese Felder nicht freigeben. Die Bedienoberfläche liest den adressbezogenen Zustand. Eine neue Adresse hebt die Sperre der bisherigen Adresse nicht auf.

Der Neuinstallationsmarker kann keine noch ungeprüften alten Sperrdatensätze als migriert erklären. Die SQL-Übernahme berücksichtigt auch `email.deleted = 1`, normalisiert Schreibweisen und fasst Dubletten zusammen. Bereits vorhandene dauerhafte Entsperrungen werden nicht überschrieben. Eine Entsperrung benötigt passende Freigabefelder und einen zugehörigen Release-Auditeintrag; ein bloßes `active = 0` reicht nicht.

Historisch endgültig gelöschte oder durch Adressänderung verlorene Adressen lassen sich ohne zusätzliche belastbare Nachweise nicht rekonstruieren. Frühere `suppressed = 0`-Datensätze allein beweisen keine dokumentierte Entsperrung eines abweichenden alten Sperrdatensatzes. Die Übernahme bleibt in solchen Fällen konservativ. Historische Nachrichten und Geschäftsbelege werden nicht umgeschrieben.

## Versandzweck und Mandant

Neue Nachrichten erhalten `purpose` und `senderclientid` aus serverseitig geprüftem Kontext. Der versendende Mandant ist ausdrücklich vom Eigentümer des Nachrichtenprotokolls getrennt; letzterer kann bei Kontaktfreigaben der Elternmandant sein.

- Kampagnenkennung oder Kampagnenmodul bedeutet Marketing. Widersprüchliche Metadaten blockieren den Versand.
- Freie Kontaktnachrichten und nicht eindeutig klassifizierbare historische Kontexte werden als Marketing behandelt.
- Einzelkorrespondenz aus dem Mailmodul (E3, Entscheidung vom 16.12.2026) erhält den Zweck `correspondence`. Er gilt nur mit Modul `mail`/`compose`, ohne Kampagnenkennung und mit dem reservierten Versandversuch des eigenen Entwurfs des Verfassers (`mailsend` im Zustand `reserved`, Entwurf `sending`); sonst blockiert der Versand als widersprüchlicher Kontext. Eine reine Werbesperre (`manual`, `unsubscribe`) blockiert solche Einzelmails **nicht**; der Editor zeigt nur „Für diese Adresse ist Werbung gesperrt.“. Kampagnen an dieselbe Adresse bleiben blockiert, Sperrzeile und Protokoll bleiben unverändert. `bounce`, `complaint`, unbekannte Gründe, eine aktive Zeile ohne Sperrereignis und Prüffehler blockieren auch Korrespondenz (`MESSAGES_EMAIL_BLOCKED_DELIVERY`). Maßgeblich sind alle Sperrereignisse seit der letzten dokumentierten Freigabe, nicht nur der zuletzt gespeicherte Grund; eine spätere Abmeldung schwächt eine Zustell- oder Beschwerdesperre also nicht ab. Kindmandanten bleiben gesperrt. Mailmodul-Nachrichten werden nicht über den Historienversand erneut gesendet.
- Dokumentnachrichten erhalten einen Transaktionszweck nach der vorhandenen Dokument-/Berechtigungsprüfung; Shop- und Kalendernachrichten aus ihren jeweiligen serverseitigen Abläufen.
- Browserfelder für Versandzweck und Absendermandant werden nicht übernommen. Historienversand verwendet gespeicherte Inhalte und erzeugt eine neue Nachricht mit erneut geprüftem Kontext.
- Ohne gespeicherte Nachricht, passenden Protokollmandanten oder Absendermandanten findet keine Übergabe statt. Ein neuer Aufrufer ohne Schutzkontext erhält keinen unsicheren Standardwert.

Vor `postSend()` werden die von PHPMailer nach `preSend()` tatsächlich vorbereiteten TO-/CC-/BCC-Adressen mit dem gespeicherten Envelope verglichen. Bei mindestens einer Werbesperre wird die gesamte Nachricht blockiert. Es werden keine Empfänger still entfernt. Fehlende Tabellen, unvollständige Übernahme, ungeeignete Schlüssel/Spaltentypen, unbekannter Status und Datenbankfehler blockieren Marketing.

Unabhängige Mandanten verwenden getrennte Sperrschlüssel. Die bisherige Architektur legt die fachliche Reichweite gemeinsamer Kontaktbestände nicht eindeutig fest. Deshalb dürfen Kindmandanten und abweichende gemeinsame Marketing-/Protokollkontexte derzeit nicht senden. Dazu wurde eine gesonderte Entscheidung angefordert; eine mandantenübergreifende Freigabepolitik wird nicht angenommen. Geschäftliche Dokumente und Termine behalten ihre berechtigte Parent-/Child-Nutzung.

Reine manuelle Werbesperren und Abmeldungen blockieren die Empfängerauswahl für geschäftliche Dokumente und Termine nicht pauschal. Bestehende Bounce-/Complaint- und unbekannte Zustellbarkeitssperren bleiben bei dieser Auswahl wirksam.

## Normalisierung

Die kanonische Sperradresse verwendet Kleinschreibung und entfernt Rand-Leerraum einschließlich Tabulatoren und relevanter Unicode-Leerraumzeichen. Plus-Zusätze und Punkte im lokalen Adressteil bleiben erhalten. Die PHP-Normalisierung und die notwendige SQL-Übernahme/Listenberechnung werden auf gleiche Ergebnisse geprüft. Die Sperrtabelle wird über ihren zusammengesetzten Primärschlüssel abgefragt; der Testplan weist höchstens eine gelesene Sperrzeile nach. Die Kompatibilitätssynchronisation beim Setzen einer Sperre kann die betreffenden E-Mail-Zeilen des Mandanten durchlaufen, jedoch nicht bei jedem SMTP-Empfänger.

Marketing akzeptiert nur sicher validierbare ASCII-Envelope-Adressen. Nicht-ASCII-Sperradressen in Altbeständen werden erhalten, verhindern aber den Abschlussmarker, bis eine geprüfte Normalisierung vorliegt. Insbesondere darf eine Unicode-/IDN-Altadresse nicht durch eine ungeprüfte alternative Darstellung umgangen werden. Transaktionsnachrichten behalten die vorhandene IDNA-Domainverarbeitung. Nicht rekonstruierbare oder international abweichende Altbestände benötigen eine gesonderte Prüfung; sie werden nicht automatisch freigegeben.

## Parallelität und Wirksamkeit

Versand und Sperr-/Entsperrsetzung benutzen denselben MySQL/MariaDB-Namenslock je Datenbank, Mandant und kanonischer Adresse. Bei mehreren Empfängern werden die Locks deterministisch sortiert erworben. Es gibt keine globale Tabellensperre. Die Wartezeit beträgt höchstens zehn Sekunden je Lock; bei Nichtverfügbarkeit findet kein Marketingversand statt.

Die Sperrsetzung schreibt Sperrzeile, Audit und Kompatibilitätsfelder in einer eigenen PDO-Transaktion. **Die Sperre wird mit dem erfolgreichen Commit wirksam.** Der Lock wird erst danach freigegeben. Bereits laufende fremde Transaktionen werden nicht übernommen oder mitcommittet.

Der Sender hält die Adresslocks von der abschließenden Prüfung bis zum Ende des SMTP-Übergabeversuchs und verwendet einen aktuellen, committed Zustand. Ein Sender mit bereits erworbenem Lock kann zuerst abschließen; die Sperrsetzung wartet dann und meldet vorher keinen Erfolg. Hat die Sperrsetzung zuerst committed, sieht ein wartender Sender die neue Sperre und übergibt nichts. Beide Reihenfolgen sind mit unabhängigen Datenbanksitzungen getestet.

Die Garantie setzt voraus, dass alle beteiligten Prozesse dieselbe schreibende Datenbankinstanz und diese Versandfunktion verwenden. Namenslocks ersetzen keine verteilte Synchronisation über mehrere unabhängige Datenbankserver. Alte und neue Worker dürfen während der Umstellung nicht parallel betrieben werden. Bereits extern angenommene Nachrichten können durch einen späteren lokalen Commit nicht zurückgerufen werden; ein bestätigter SMTP-Erfolg wird nicht wegen eines nachfolgenden Lock-Freigabefehlers als Werbesperre ausgegeben.

## Status und Rückmeldungen

Blockierte Nachrichten erhalten `response = blocked`, `deliverystatus = blocked` und einen übersetzbaren Blockierungsgrund. Sie werden weder als SMTP-Fehler/Bounce noch als erfolgreicher Versand gespeichert. Die automatische Auswahl schließt bereits blockierte Kampagnenempfänger aus. Wiederholungsschaltflächen sind für solche Nachrichten ausgeblendet; direkte manuelle Wiederholungen durchlaufen weiterhin die Sperrkontrolle.

Die bestehende Checkbox wurde durch ausdrückliche Sperr-/Entsperraktionen ersetzt. Eine Entsperrung benötigt eine bestätigte Benutzersitzung, Kontaktbearbeitungsberechtigung, passenden Kontaktmandanten, CSRF-Token und Begründung. Gewöhnliches Auto-Save kann keine Entsperrung auslösen.

SES-Rückmeldungen behalten Topic-/Signaturprüfung und mandantengebundene Nachrichtenauflösung. Die betroffenen Adressen werden mit TO, CC und BCC der zugeordneten Nachricht abgeglichen. Permanente Bounces und Beschwerden sperren nur tatsächlich zugeordnete Empfänger. Ein bereits zugeordneter Provider-Identifier darf nicht widersprüchlich gewechselt werden. Beschwerden ohne Empfängerliste werden nur bei eindeutig einem Kampagnenempfänger zugeordnet.

## Versandwege

| Weg | Ergebnis | Nachweis und Grenze |
| --- | --- | --- |
| Automatischer Kampagnen-/Cron-/Massenversand | BESTANDEN | Zusätzliche Auswahlprüfung und abschließender zentraler Guard; geladener Batch erneut geprüft. |
| Geplante Kampagne / vorbereitete Liste | BESTANDEN | Aktueller Sperrzustand unmittelbar vor SMTP. |
| Gespeicherte Pending-Nachricht | BESTANDEN | Historien-/manueller Versand erneut geschützt; kein eigener Queue-Worker gefunden. |
| Manueller Kampagnen- und Testversand | BESTANDEN | Gemeinsamer Helper mit geprüftem Kampagnenkontext und Guard. |
| Historienversand und Wiederholungen | BESTANDEN | Gespeicherter Kontext, neue Nachricht, erneuter Guard; blockierte Einträge nicht automatisch wiederholt. |
| Kampagnen-TO/CC/BCC | BESTANDEN | Vollständige Nachricht bei einer gesperrten Adresse blockiert. |
| Kontaktimport, Dubletten, Ansprechpartner, Adressänderung und Löschung | BESTANDEN | Sperre unabhängig vom Kontaktdatensatz; CSV-Persistenz und beide E-Mail-Modelle geprüft. |
| Parent-/Child-Marketing | BESTANDEN für sichere Blockierung | Aktivierung bleibt bis zur fachlichen Entscheidung offen. |
| E-Mail schreiben (Mailmodul, Zweck `correspondence`) | BESTANDEN in den ausgeführten Regressionen | Reine Werbesperre: Versand mit Hinweis im Editor; Kampagne davor und danach blockiert; Bounce/Complaint/unklar blockiert in An, CC und BCC; gefälschte Kontexte blockiert (`tests/mail/compose.php`, `tests/mail/compose_flow.py`). |
| Geschäftliche Dokumente, Shopnachrichten und Kalender | BESTANDEN in den ausgeführten Regressionen | Vertrauenswürdiger Transaktionskontext; kein pauschaler Werbesperrfilter. |
| SES-Bounce/Complaint für TO/CC/BCC | BESTANDEN in Simulation | Zuordnung, negative Fremdempfänger und dauerhafte Speicherung geprüft. |
| Eigenständige API-/Newsletter-Dienstleister und weitere Worker | NICHT VERIFIZIERT | Kein zusätzlicher Implementierungspfad im Repository gefunden; externe Betriebsprozesse nicht eingesehen. |
| Bereits extern angenommene Nachrichten / produktives SES | NICHT VERIFIZIERT | Keine Providerkonfiguration geändert und keine produktive Zustellung geprüft. |

## Reproduzierbare Prüfungen

```sh
python3 tests/security/email-suppression.py
python3 tests/security/email-message-status-db.py
python3 tests/calendar/run.py
python3 tests/install/import-db.py
php tests/security/smtp-routing.php
php tests/security/quote-email.php
php tests/security/contact-import.php
php tests/security/contact-import-write.php
php tests/security/email-contactperson-assignment.php
php tests/security/email-history.php
php tests/security/shop-email-recipients.php
php tests/security/shop-email-content.php
php tests/security/attachments.php
```

Die neue Suite führt ausschließlich synthetische Adressen und wegwerfbare MariaDB-Datenbanken unter `/tmp` aus. Der Mailtransport ist ein speichernder Testersatz; die Kalender-Suite verwendet einen lokalen SMTP-Simulator. Produktionskonfigurationen werden nicht geladen. Chromium prüft die reale Sperrbedienung bei tatsächlichen 320- und 1024-Pixel-Viewports, Bestätigungsabbruch, CSRF-Daten, Fehlererholung und die Syntax der vollständigen `global.js`.

Ergebnisse:

- 86 Sperr-/Migrations-/Parallelitäts-/Statusfälle bestanden, einschließlich aller 30 früheren Auditfälle. Bei Verfügbarkeit der neuen Sperrtabelle richtet sich der frühere Datenbankausfalltest auf diese verbindliche Quelle. Der Transaktionskontrollfall verwendet jetzt einen ausdrücklich serverseitig klassifizierten Transaktionskontext.
- Zwei Chromium-Viewportprüfungen bestanden.
- Die sechs angeforderten bestehenden SMTP-/Angebots-/Import-/Zuordnungs-/Historientests: 709 Prüfungen bestanden. Der Zuordnungstest prüft jetzt zusätzlich, dass reine Werbungssperren Transaktionen zulassen und Bounce-Schutz erhalten bleibt.
- Shopempfänger: 57; Shopinhalt: 94; Anhänge: 273 zusätzliche Prüfungen bestanden. Die Anhangsuite führt außerdem die 364 Angebotsprüfungen erneut aus.
- E-Mail-Status mit echtem Schema: 31 Prüfungen bestanden.
- Kalender: 600 Datenbank-/HTTP-/Versandprüfungen sowie Browserabläufe bei 390/1280 Pixeln bestanden.
- PHP-Syntaxprüfungen und `git diff --check` bestanden.

Der vollständige aktuelle Upgrade-/Neuinstallationsvergleich scheitert an **bereits vorher fehlenden** Upgrade-Anweisungen für `shopitemshipping`, `shoppaymentcredit`, `shoppaymentmethod`, `shopshippingclass`, `shopshippingcombination`, `shopshippingtariff`, `shopshippingzone`. Die Testreferenz berücksichtigt deshalb den tatsächlichen aktuellen Entwicklungsstand anstelle eines älteren fest verdrahteten 1.1.8-Schemas. Diese auftragsfremden SQL-Lücken wurden nicht ergänzt. Die vollständige frische Struktur lädt; die neuen Sperrstrukturen stimmen mit ihrer Migration überein. Zusätzlich ist der Upgradepfad der tatsächlichen veröffentlichten 1.1.7-E-Mail-Tabellen separat bestanden.

`tests/security/notifications.php` hat bereits auf der Ausgangsbasis eine veraltete feste Anzahl von 79 Browsertexten erwartet, während der damalige Helper 84 exportiert. Der Fehler wurde mit den unveränderten Ausgangsdateien reproduziert. Dieser Test wurde nicht umgeschrieben; die neuen Texte, Anzeigen und Browserinteraktionen sind durch die neue Suite separat geprüft.

Ausgeführt mit PHP 8.3 und MariaDB 10.11.14. Ein MySQL-Server wurde nicht ausgeführt. Das SQL benötigt `REGEXP_REPLACE` und passende InnoDB-/utf8mb4-Unterstützung; die konkrete Zielversion ist vor Bereitstellung zu prüfen.

## Gültiger Migrationsweg seit 05.12.2026

Die vorstehenden Audit-/Testergebnisse beschreiben den damaligen Entwicklungsstand.
Die dort genannten Gesamtschema-Lücken sind inzwischen durch den vorhandenen
M1-Katalog 001–005 abgedeckt. Für aktuelle Upgrade- und Schema-Gleichheitsprüfungen
ist [SQL-Inventur und Abgleich](../../docs/sql-migration-reconciliation.md) maßgeblich.

`update-1.1.7-1.1.8.sql` entspricht wieder dem Release-Tag `1.1.8` und enthält keinen
nachträglichen E-Mail-Anhang. Die unveränderte `005-email-suppression.sql` ist der
reguläre Migrationsweg. Die Sicherheitsregression hält den ehemaligen Anhang nur
als aus Git geladene temporäre Kompatibilitätsfixture vor, um seine bereits
möglichen Altzustände und das bestehende Versandverhalten weiter zu prüfen.
Diese Fixture ist keine freigegebene Migration und keine Reparaturanleitung.
Der tatsächliche M1-Lauf von 005, seine DML-Invarianten und die Abweisung manueller
Teil-/Vollzustände werden durch `tests/install/migrations.py` geprüft.

1. Vor jedem gesondert freizugebenden Betriebseingriff tatsächliches Schema,
   Historie, Sicherung und Wiederherstellbarkeit prüfen. Version, Tabellen und
   Bereitschaftsmarker allein belegen keine M1-Ausführung oder vollständige Übernahme.
2. Web-Schreibzugriffe, Importe, Cron- und sonstige Versandprozesse kontrolliert
   anhalten; keine gemischten alten/neuen Versandworker betreiben.
3. Bei vollständiger veröffentlichter 1.1.8-Basis ohne vorinstallierte Featureobjekte
   den vorhandenen M1/M2G-Prozess mit Basisprüfung und Freigaben für 001–005 verwenden.
   005 benötigt wegen der Datenübernahme den betreuten technischen Ausführungsweg.
4. Bei manuell teilweise/vollständig importiertem ehemaligen Anhang muss 005 vor
   jeder DDL/DML blockieren. Die dokumentierte Abgleichmatrix und eine eigene
   Betreiberfreigabe sind erforderlich. Keine Wiederholung, Löschung von Sperr- oder
   Auditnachweisen, automatische Fortsetzung oder erfundene Historienregistrierung.
5. Aktive Sperren einschließlich gelöschter Altzeilen je Mandant erhalten. Belegte
   Entsperrungen mit Zeit, Akteur, Grund und passendem Auditereignis sichern.
   Internationale Altadressen und verlorene historische Daten getrennt bewerten;
   keine geratenen Freigaben erteilen. Ein fehlender/inkonsistenter Marker oder
   Auditnachweis erlaubt keinen Marketingversand.
6. Erst nach geprüfter Konsistenz Code/Prozesse vollständig bereitstellen und
   kontrollierte Smoke-Tests mit simuliertem Transport durchführen. Gemeinsames
   Parent-/Child-Marketing bleibt bis zur gesonderten fachlichen Entscheidung gesperrt.

Keine produktive Datenbank, Kampagne oder Versandkonfiguration wurde geändert,
keine produktive E-Mail versendet und kein Deployment oder Push durchgeführt.
