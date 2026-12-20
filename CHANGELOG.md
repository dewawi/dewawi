# Changelog

## Unreleased

Entwicklung für **1.2.0**. Neue Schemaänderungen werden als Migrationsübergang
1.1.9 → 1.2.0 angelegt. Noch nicht veröffentlicht; Angaben beschreiben den
Entwicklungsstand.

### Neue Funktionen

- Öffentliche Medien: Felder für Bilder und Dateien öffentlicher Seiten können als Medienauswahl
  erscheinen (`data-media-picker`): Vorschau, verständlicher Name, *Ändern*, *Entfernen*; ein Dialog mit
  Suche, Ordner- und Typfilter, Seiten für große Bestände, Hochladen (sofort öffentlich, ohne
  Überschreiben) und Mehrfachauswahl, wo ein Feld mehrere Dateien nimmt. Niemand tippt Pfade oder IDs.
  Eine Unterlage wird nur auf ausdrückliche Bestätigung als Kopie veröffentlicht; das Original bleibt
  privat. *Veröffentlichung zurückziehen* ist nur möglich, solange keine Seite die Datei verwendet.
  Bestehende Medienadressen bleiben gültig. Siehe [Öffentliche Medien](docs/public-media.md).
- Unterlagen: geschützte Dateiablage `files/library/<Mandant>/<xx>/<SHA-256>` innerhalb der
  Installation mit einem gemeinsamen Schreib- und Lesepfad für alle Module (`DEEC_Storage`). Unter
  *Einstellungen › System › Dateiablage* prüft der Systembetreiber im Browser, ob der Webserver die
  Ablage verweigert; erst danach werden neue Unterlagen dort gespeichert. Vorhandene Dateien werden
  auf derselben Seite (oder mit `tools/documents-storage.php`) in prüfbaren, fortsetzbaren Schritten
  übernommen, mit Rückweg für eine Rückkehr zu einer älteren Version; nichts wird gelöscht. Siehe
  [Dateiablage](docs/documents.md#file-storage-fileslibrary).
- Unterlagen an Datensätzen: Kontakte, Artikel, Verkaufs- und Einkaufsbelege, Vorgänge und
  Kampagnen zeigen im Reiter *Dateien* ihre Unterlagen in einem Block. Mit *Aus Unterlagen hinzufügen* werden mehrere Unterlagen auf einmal gewählt (Suche,
  Ordner, *Passend zum Datensatz*, Dateipakete), auf Wunsch mit festgehaltener Version; mit
  *Dateien hochladen* entstehen Dateien nur für diesen Datensatz, auch ohne Rechte an den
  Unterlagen, mit Versionen bei gleichem Namen. Eine Verwendung gibt nichts frei; wer welche
  Unterlage sieht, entscheiden weiter die Rechte der Unterlagen. *Entfernen* lässt die Unterlage
  in den Unterlagen, *Zurückziehen* bewahrt eine eigene Datei auf. Die bisherigen Dateien bleiben
  darunter als *Ältere Dateien* erreichbar. Siehe
  [Unterlagen eines Datensatzes](docs/documents.md#documents-of-a-record).
- E-Mail-Posteingang mit IMAP (E1B): persönliche und gemeinsame Postfächer werden
  automatisch aus dem Posteingang (INBOX) des Mailservers abgerufen; Nachrichten werden
  dabei nur gelesen, Thunderbird und andere Programme behalten ihren Stand. Einrichtung mit
  Servervorschlag aus vorhandenen SMTP-Daten und DNS, Verbindungstest, Statusanzeige,
  „Jetzt abrufen“, Pausieren und „Erneut versuchen“. Siehe
  [E-Mail-Posteingang](docs/mail-inbox.md#imap-mailboxes-e1b).
- Persönlicher Lesestatus je Benutzer, Ungelesen-Zähler, Suche über Betreff, Absender,
  Empfänger, CC und Text sowie Filter (Postfach, ungelesen, Anhänge, Zeitraum, auf dem
  Server gelöschte Nachrichten).
- Lesestatus persönlicher Postfächer mit dem Mailserver abgeglichen (E1C.1): Öffnen,
  „Als gelesen/ungelesen markieren“ und „Alle als gelesen markieren“ (nur für die
  angezeigte Liste) wirken sofort in DEWAWI und werden beim nächsten Abruf, in der Regel
  innerhalb einer Minute, auf dem Mailserver übernommen; in Thunderbird, Webmail oder am
  Telefon gelesene oder als ungelesen markierte Nachrichten erscheinen ebenso in DEWAWI,
  auch ohne neue Nachrichten und für ältere Nachrichten. Geschrieben wird nur das
  Gelesen-Kennzeichen (`\Seen`) der betroffenen Nachrichten und erst nach Bestätigung durch
  den Server als übernommen gezählt; Webanfragen verbinden sich nie mit dem Mailserver.
  Gemeinsame Postfächer behalten den individuellen Lesestatus je Mitglied und verändern
  den Server nie. Lehnt ein Server die Änderung ab, gilt sie nur in DEWAWI; Posteingang,
  Nachricht und Postfachdetails zeigen das. Regeln und Grenzen:
  [Lesestatus-Abgleich](docs/mail-inbox.md#read-state-synchronization-e1c1).
- IMAP-Ordner (E1C.2): Die Ordnerstruktur des Kontos wird automatisch übernommen – mit
  Unterordnern, Sonderzeichen und internationalen Namen, ohne Ordner neu anzulegen. Gesendet,
  Archiv und eigene (abonnierte) Ordner persönlicher Postfächer werden automatisch abgerufen,
  Entwürfe, Papierkorb und Spam auf Wunsch mit „Ordner abrufen“. Standardordner werden an den
  Kennzeichnungen des Servers erkannt, unabhängig von der Sprache der Ordnernamen. In
  gemeinsamen Postfächern sehen Mitglieder den Posteingang und die Ordner, die ein
  Administrator in den Postfachdetails freigibt. Der Posteingang zeigt links die Ordner je
  Postfach mit Ungelesen-Zählern (auf dem Telefon einklappbar), Gesendet listet die
  Empfänger, Suche, Filter und „Alle als gelesen markieren“ wirken im geöffneten Ordner, und
  „Zurück zur Liste“ führt in denselben Ordner mit derselben Suche zurück. Der Lesestatus
  persönlicher Postfächer wird auch in diesen Ordnern mit dem Server abgeglichen. Auf dem
  Server verschobene Nachrichten werden nur bei eindeutigem Nachweis zugeordnet, umbenannte
  oder gelöschte Ordner löschen nie Nachrichten in DEWAWI. Der Posteingang wird in jedem
  Abruf zuerst abgerufen und bleibt auch während des Erstabrufs großer Archive aktuell.
  Siehe [Ordner](docs/mail-inbox.md#folders-e1c2).
- Gemeinsame Bearbeitung in gemeinsamen Postfächern (E1C.3): Anfragen sind *Offen*, *In
  Bearbeitung* (mit zuständiger Person) oder *Erledigt*. Neue Nachrichten im Posteingang eines
  gemeinsamen Postfachs werden automatisch offen; mit einem Klick übernehmen, erledigen, wieder
  öffnen, die Zuständigkeit freigeben oder an ein anderes berechtigtes Mitglied übergeben –
  ohne Dialog, Pflichtkommentar oder Fristen. Schnellfilter *Alle*, *Offen*, *Meine
  Bearbeitung* und *Erledigt* mit Zählern, eine Spalte *Bearbeitung* in der Liste und die Zahl
  offener Anfragen in der Ordnernavigation (getrennt von ungelesenen). Der Filter *Ohne
  Bearbeitungsstatus* zeigt Nachrichten gemeinsamer Postfächer ohne Stand, zuletzt abgerufene
  zuerst; so lassen sich auch verspätet abgerufene Nachrichten finden und übernehmen. Zwei
  gleichzeitige Übernahmen führen nie zu zwei Zuständigen; eine veraltete Ansicht überschreibt
  nichts und zeigt den aktuellen Stand. Mitglieder lesen; Anfragen bearbeiten dürfen nur
  Mitglieder mit dem neuen Recht *Lesen und gemeinsam bearbeiten*, das Administratoren je
  Mitglied mit *Bearbeiten erlauben* oder beim Hinzufügen ausdrücklich vergeben; neue
  Mitglieder erhalten standardmäßig nur das Leserecht. Der Bearbeitungsstand bleibt in DEWAWI
  und verändert den Mailserver nicht; persönliche Postfächer bleiben unverändert. Siehe
  [Gemeinsame Bearbeitung](docs/mail-inbox.md#shared-processing-e1c3).
- Rechte und Protokoll: neue Berechtigung *E-Mail → Postfächer* (standardmäßig nicht
  vergeben) für persönliche Postfächer; gemeinsame Postfächer verwalten Administratoren
  im eigenen Mandanten. Administratorrechte allein erlauben weiterhin kein Lesen.
  Mitgliedschaften und Änderungen werden protokolliert.
- E-Mails zuordnen, Kommunikationsverlauf und Unterhaltungen (E2): Eine Nachricht im Posteingang
  lässt sich Kontakten, Ansprechpartnern, Shop-Anfragen, Angebotsanfragen, Bestellungen,
  Angeboten, Auftragsbestätigungen, Rechnungen, Vorgängen und Aufgaben zuordnen, auch mehreren
  zugleich. DEWAWI schlägt vor, ein Mitarbeiter bestätigt: Absender (bei gesendeten Nachrichten
  die externen Empfänger) werden exakt über die E-Mail-Adressen der Kontakte erkannt, CC und
  Antwortadresse nur als Hinweis; Belegnummern im Betreff („Rückfrage zu Angebot 47123“,
  „Invoice No. 900“) führen zum Beleg, „Angebot 47123 und Max Muster zuordnen“ bestätigt Beleg
  und Ansprechpartner mit einem Klick. Mehrdeutige Treffer werden mit Firma und Ort zur Auswahl
  gezeigt, nie automatisch gewählt. Unbekannte Absender werden direkt als Kontakt oder als
  Ansprechpartner eines bestehenden Kontakts angelegt (reguläre Kontaktnummer, Rollen,
  bestehende Werbesperre gilt). Zuordnungen lassen sich korrigieren und einzeln entfernen.
  Kontakte und Belege zeigen im Reiter *Nachrichten* – auch in der Leseansicht und bei
  Aufgaben, Vorgängen und Shop-Anfragen ohne Kunde – einen gemeinsamen Verlauf aus gesendeten
  Nachrichten und zugeordneten Postfachnachrichten mit Suche, Zeitraum und Seiten; ein Kontakt
  zeigt auch die Nachrichten seiner Ansprechpartner und Belege mit dem Objekt dazwischen.
  Postfachnachrichten lassen sich dort suchen und zuordnen. Die Nachricht zeigt ihre
  Unterhaltung. Eine Zuordnung gibt keinen Zugriff: Sichtbar bleibt nur, was Postfach- und
  Modulrechte erlauben; persönliche Nachrichten sieht nur ihr Inhaber. Siehe
  [Zuordnungen](docs/mail-inbox.md#assignments-history-and-conversations-e2).
- E-Mails schreiben, beantworten und weiterleiten (E3): Unter *E-Mail* schreibt, wer senden
  darf, neue Nachrichten, antwortet (auch an alle) und leitet weiter – in einem Editor mit
  sichtbarem Absender, Kopie/Blindkopie bei Bedarf, Empfängervorschlägen aus den sichtbaren
  Kontakten, Anhängen und der Auswahl, in welchem Kontakt- oder Belegverlauf die Nachricht
  erscheint. Antworten übernehmen Empfänger nur aus den Kopfzeilen (Antwortadresse vor
  Absender, bei eigenen gesendeten Nachrichten der Partner), entfernen eigene Adressen und
  Doppelte, setzen Signatur und Präfix je einmal und zitieren das Original bereinigt (keine
  externen Bilder, Platzhalter bleiben Text). Entwürfe sind privat, werden kurz nach jeder
  Änderung gespeichert, lassen sich nach einer neuen Anmeldung fortsetzen oder verwerfen und
  sind gegen späte Antworten und ein zweites Fenster geschützt. Gesendet wird genau die
  sichtbare Fassung und jede Fassung höchstens einmal; das Ergebnis lautet „Vom Mailserver
  angenommen“, „Teilweise angenommen“ (abgelehnte Adressen nur für den Verfasser), „Nicht
  gesendet“ (Entwurf bleibt bearbeitbar) oder „Versand unklar – vor erneutem Senden prüfen“.
  Die Nachricht zeigt, wer sie bereits beantwortet hat; parallele Antworten werden verhindert.
  Absender: das persönliche SMTP-Konto des Profils (Standard), weitere persönliche Absender mit
  eigenem SMTP-Konto – auch ohne IMAP-Postfach (*Weiteren Absender einrichten*) oder als
  Absender eines eigenen IMAP-Postfachs – oder ein von der Administration eingerichteter
  Absender eines gemeinsamen Postfachs (Mandantenkonto oder eigenes Konto, jeweils mit
  Verbindungstest ohne Versand); Senden als gemeinsames Postfach erlaubt die Administration je
  Mitglied ausdrücklich. Antworten aus einem Postfach nutzen dessen Absender; ohne eindeutige
  Zuordnung wählt der Verfasser bewusst, ein gemeinsamer Absender wird nie wegen seiner
  Position in der Liste vorgewählt. Zuordnungen der beantworteten Nachricht werden nur
  vorgeschlagen; zugeordnet wird, was der Verfasser auswählt und zu diesem Zeitpunkt zuordnen
  darf – mit dem reinen Senderecht eines gemeinsamen Postfachs nichts, auch nicht beim späteren
  Import der Kopie. Eine Antwort, die ein Kollege nach dem Öffnen des Editors gesendet hat, wird
  beim Senden gemeldet, auch vor dem ersten Speichern. Wahlweise legt DEWAWI eine Kopie im Ordner
  *Gesendet* des Postfachs ab (Standard aus; nur nötig, wenn der Anbieter gesendete Nachrichten
  nicht selbst dort speichert). Vor dem Schreiben prüft DEWAWI Einstellung, Konto, Ordner und
  Senderecht erneut und sucht die Nachricht im Ordner: Eine nachweislich vorhandene Kopie – auch
  die des Anbieters – wird übernommen statt ein zweites Mal abgelegt; Message-ID, Betreff oder
  Empfänger allein gelten nicht als Nachweis. Eine vom Mailserver abgelehnte Kopie lässt sich in
  der Versandansicht erneut ablegen, ohne die Nachricht erneut zu senden. *Meine Entwürfe* zeigt
  alle eigenen Entwürfe und Versendungen seitenweise; die Versandansicht bietet die tatsächlich
  gesendeten Anlagen aus der geschützten Versandkopie zum Herunterladen an. Bei Verbindungsabbruch
  bleibt der Text im offenen Editor, der Speicherstatus nennt den Abbruch, gespeichert wird nach
  Rückkehr der Verbindung automatisch; ohne gespeicherten Stand wird nichts gesendet, eine
  verlorene Antwort führt weder zu einem zweiten Entwurf noch zu einer doppelten Anlage, und eine
  verspätete Speicherung belebt einen gesendeten oder verworfenen Entwurf nicht wieder. Ist das
  Original eines Entwurfs nicht mehr zugänglich, zeigen Liste und Entwurf nur noch den eigenen Text;
  er lässt sich als neue Nachricht übernehmen. Aus der Nachrichtenhistorie eines Kontakts oder
  Belegs geöffnet, führt auch die Versandansicht einer selbst gesendeten Nachricht zurück in
  denselben Reiter mit Suche, Zeitraum und Seite. Siehe
  [E-Mails schreiben](docs/mail-inbox.md#writing-replying-and-forwarding-e3), Messungen:
  [Schreiben](docs/mail-inbox.md#writing-measurements-e3).
- KI-Hinweise im gemeinsamen Posteingang (E4.1): Für Nachrichten gemeinsamer Postfächer schlägt
  die Claude API (Anthropic) Kategorie, Dringlichkeit, Rückmeldebedarf, eine kurze
  Zusammenfassung, einen nächsten Schritt und eine wörtlich genannte Frist vor. Die Liste zeigt
  daneben einen dezenten Hinweis (z. B. „KI · Service · Dringend · Rückmeldung nötig“), die
  Nachricht den Bereich „KI-Hinweis“ mit „Bitte am Original prüfen“; Filter „KI · Dringend“,
  „KI · Rückmeldung nötig“ und „KI-Kategorie“ lassen sich mit allen anderen Filtern kombinieren.
  Im Auslieferungszustand aus: Jedes Unternehmen richtet seinen eigenen Zugang ein (E4.1a), der
  Betreiber nur den Cron-Eintrag; die Administration wählt je gemeinsamem
  Postfach „Aus“, „Nur auf Anfrage“ oder „Neue Nachrichten automatisch prüfen“ (mit Hinweis zur
  Übermittlung, protokolliert). Mitglieder mit Bearbeitungsrecht lösen einzelne Prüfungen mit
  „Mit KI prüfen“ aus. Die KI antwortet nicht und ändert nichts an Nachrichten, Lesestatus,
  Bearbeitung, Zuordnungen oder dem Mailserver. Übermittelt werden nur Betreff und gekürzter
  eigener Text ohne Adressen, Anhänge, Zitate, Weiterleitungen und Signatur; Grenzen je Lauf und
  Tag, getrennte Fehlerarten, Status ohne Netzwerk. Siehe
  [KI-Hinweise](docs/mail-inbox.md#ai-hints-e41).
- KI für das eigene Unternehmen einrichten (E4.1a): Unter *Einstellungen → Unternehmen und
  Benutzer → Künstliche Intelligenz* hinterlegt die Administration eines Unternehmens den
  API-Schlüssel des eigenen Anthropic-Kontos (verschlüsselt gespeichert, nie wieder angezeigt),
  schaltet die KI-Hinweise ein und legt ein Tageslimit fest (1–5000 Prüfungen, Standard 50).
  Die Seite zeigt Zustand und nächsten Schritt, freigegebene Postfächer, Nutzung heute und im
  Monat (UTC), die verbleibenden Prüfungen und ein Änderungsprotokoll ohne Werte; „Verbindung
  testen“ fragt nur die Modellangaben ab (kein Mailinhalt, keine Kosten für Auswertungen). Der
  eigene Zugang ist der einzige: Der Zugang des Betreibers über `configs/mail.ini` und eine
  Schlüsseldatei aus früheren Entwicklungsständen ist entfernt. Beim ersten Speichern stellt die
  Seite ohne weitere Bestätigung die vorher genannten gemeinsamen Postfächer auf „Aus“ und
  verwirft offene Prüfungen aus der Zeit davor; Abschalten, Limit- und Schlüsseländerungen lassen
  die Postfachmodi unverändert. Zuerst stehen Zustand, Einschalten und Tageslimit; der Schlüssel
  wird nur beim Einrichten eingegeben, danach unter „Schlüssel ersetzen“. Die Postfachseite
  verweist Administratoren ohne nutzbaren Zugang auf die Einrichtung. Siehe
  [eigener Zugang](docs/mail-inbox.md#own-access-per-company-e41a).
- Vorhandene Nachrichten im gemeinsamen Posteingang mit KI prüfen (E4.1b): In der Liste eines
  gemeinsamen Posteingangs startet ein Mitglied mit Bearbeitungsrecht „Ungeprüfte Nachrichten mit
  KI prüfen“ – ohne Filter für alle ungeprüften Nachrichten des Posteingangs, mit Filtern für die
  Treffer über alle Seiten. Vor dem Start stehen Anzahl, Umfang, die heute noch möglichen Prüfungen
  und der Hinweis auf Übermittlung und Kosten. Neue Filter „KI · Noch nicht geprüft“, „KI · Prüfung
  ausstehend“ und „KI · Prüfung fehlgeschlagen“; der Fortschritt (geprüft, ausstehend,
  übersprungen, fehlgeschlagen) nennt den Grund einer Wartezeit; „Restliche Prüfung beenden“
  verwirft nur den Rest. Neue Nachrichten und einzeln angeforderte Prüfungen haben Vorrang; die
  Bestandsprüfung nutzt höchstens vier Fünftel des Tageslimits (abgerundet: bei 50 also 40, bei 1
  keine; automatische Wiederholungen zählen dazu und warten hinter neuen Nachrichten und
  Einzelprüfungen) und setzt an den folgenden Tagen
  fort. Siehe [vorhandene Nachrichten](docs/mail-inbox.md#check-of-existing-messages-e41b).
- KI-Hinweise für das eigene persönliche Postfach: Unter *E-Mail → Postfächer verwalten → (eigenes
  Postfach) → KI-Hinweise* wählt allein der Eigentümer „Aus“ (Standard), „Nur auf Anfrage“ oder
  „Neue Nachrichten automatisch prüfen“; das Einschalten zeigt den Hinweis zur Übermittlung und
  wird als Freigabe des Eigentümers protokolliert. Jedes persönliche Postfach wird einzeln
  freigegeben; ohne diese Freigabe gilt ein gespeicherter Modus als „Aus“. Geprüft werden nur der
  Posteingang auf dem Mailserver und dort nur echte Neueingänge (nicht Erstabruf, alter Bestand,
  verschobene Nachrichten oder eigene Kopien); einzelne Nachrichten mit „Mit KI prüfen“,
  ungeprüfte gesammelt mit „Ungeprüfte Nachrichten mit KI prüfen“. Persönliche und gemeinsame
  Postfächer nutzen den Zugang und das Tageslimit des Unternehmens gemeinsam; die Seite
  *Künstliche Intelligenz* nennt nur die Zahl der freigegebenen persönlichen Postfächer. Siehe
  [persönliche Postfächer](docs/mail-inbox.md#personal-mailboxes).
- Posteingang nach Abwesenheit: Neben *Alle* zeigt der Posteingang (einzeln oder alle) „Was ist
  offen?“ – Dringendes, genannte Fristen (im Wortlaut mit dem Datum der Mail),
  erbetene Antworten und Bearbeitung, Zu-prüfen-Fälle – mit Grund, nächstem Schritt, Postfach und
  Teamstand; eine bekannte gesendete Antwort wird genannt, sonst bleibt sie ausdrücklich offen.
  „Seit meiner letzten Durchsicht“ bewegt sich nur mit „Durchsicht abschließen“. „Aufräumen“ schlägt
  Gruppen von Newslettern und Werbung, automatischen Benachrichtigungen und Spam-Verdacht nach
  Kennzeichen der Nachrichten und gespeicherten KI-Ergebnissen vor (nie allein nach Absender, nie
  mit Anhang, Zuordnung, Bearbeitung oder geschäftlichem Inhalt); „Doch wichtig“ nimmt eine
  Nachricht heraus. Ansichten lösen keine KI-Prüfung aus und verschieben nichts. Siehe
  [Was ist offen? und Aufräumen](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42).
- Vorgang und Wiedervorlage: Auf der Nachrichtenseite legen Bearbeiter (gemeinsames Postfach) bzw.
  der Inhaber (persönliches Postfach) fest, was zu tun ist (antworten, intern bearbeiten, warten auf
  Kunde, Lieferant oder intern), bestätigen, korrigieren oder entfernen die Frist und setzen eine
  Wiedervorlage (morgen, nächste Woche, Datum; Zeitzone des Unternehmens). Eine KI-Frist wird nur
  dann als Tag vorgeschlagen, wenn ihr Wortlaut relativ zum Eingang der Mail genau einen Tag ergibt
  („morgen“, „Freitag“, „18.12.“), sonst bleibt der Wortlaut mit Hinweis zur Bestätigung. „Was ist
  offen?“ ordnet jetzt: überfällig oder heute fällig, dringend oder Frist, Antwort nötig, interne
  Bearbeitung, wir warten, zu prüfen; eine Frist ohne sicheren Tag (vage, widersprüchlich oder von
  der KI ausgelassen) steht unter „zu prüfen“ und wird nie zum Aufräumen angeboten, bis eine Person
  sie bestätigt oder entfernt. Entscheidungen von Personen gehen dem KI-Hinweis vor und werden durch
  eine erneute KI-Prüfung nicht geändert. Antwortet der Kunde, während wir warten, auf die Nachricht
  oder auf unsere Antwort darauf (vollständige Message-ID in In-Reply-To/References, nie Betreff),
  und zwar nach der Entscheidung zu warten (in derselben Sekunde gespeichert zählt sie ebenfalls und
  bleibt sichtbar), erscheint der Vorgang wieder als Antwort nötig; „Neue
  Nachricht im Verlauf“ verlinkt diese Antwort, „Antworten“ antwortet auf sie. Ältere Antworten,
  die Abrufreihenfolge und andere Zweige der Unterhaltung zählen nicht. Team-Wiedervorlage und
  eigene Erinnerung stehen getrennt mit ihrem Tag in der Zeile; die KI-Frist erscheint nur, solange
  die KI-Hinweise des Postfachs freigegeben sind. Mitglieder gemeinsamer Postfächer können eine private Erinnerung „Nur für mich“
  setzen. Ein Verlauf nennt Änderungen an Vorgang und Bearbeitung mit Person und Zeit (ohne Inhalte);
  es werden keine Erinnerungsmails versendet. Antwortbedürftige Zeilen bieten „Antworten“ (Entwurf,
  nichts wird gesendet). Siehe [Vorgang und Wiedervorlage](docs/mail-inbox.md#vorgang-und-wiedervorlage).
- Unterhaltung auf einen Blick: Nachrichten einer Unterhaltung zeigen zusammengeklappt, wer dran
  ist und bis wann; aufgeklappt, was zuerst angefragt wurde, was seitdem kam, unsere Antworten und
  was jetzt gewünscht ist – jeweils mit Link zur Nachricht, aus den gespeicherten KI-Hinweisen der
  einzelnen Nachrichten (keine neue Prüfung, keine Kosten). Verknüpft über Message-ID und
  References, nie über den Betreff; nur sichtbare Nachrichten, KI-Hinweise nur, wo sie für das
  Postfach freigegeben sind. „Beantwortet“ gilt nur, wenn unsere Antwort sich per In-Reply-To,
  References oder als in DEWAWI gesendete Antwort auf die Nachricht (oder eine spätere desselben
  Zweigs) bezieht – nie allein wegen der Zeit; Kopien zählen einmal, unbeantwortete Nachrichten
  anderer Gesprächszweige und nicht sichtbare Vorgänger werden kurz genannt. Siehe
  [Unterhaltung auf einen Blick](docs/mail-inbox.md#unterhaltung-auf-einen-blick).
- Antwort vorschlagen: Auf einer Nachricht des Posteingangs schreibt die KI auf ausdrückliche
  Anfrage (Ton wählbar: sachlich, kurz, ausführlich, förmlich, persönlich) einen Antwortvorschlag
  nach den versionierten Antwortleitlinien des Unternehmens, die Administratoren unter *Künstliche
  Intelligenz* pflegen; der Vorschlag steht unter dem Nachrichtentext. Fehlende Angaben bleiben
  Platzhalter in eckigen Klammern und werden genannt; Vorschläge mit erfundenen Adressen, Links,
  Telefon- oder Bankdaten oder Beträgen werden verworfen (Beträge ganz nach Wert und Währung, auch
  mit Tausenderpunkten, -kommas, Apostrophen oder geschützten und schmalen Leerzeichen: „99 EUR“ ist
  nicht in „199 EUR“ enthalten, „500 EUR“ belegt nie „1 500 EUR“ und umgekehrt); Beträge, die nur in der Kundenmail stehen (z. B. ein Budget),
  zeigt der Vorschlag gesondert als kein freigegebener Preis. Nur die anfragende Person sieht den
  Vorschlag, und nur solange sie ihn anfordern dürfte (Bearbeiten- und Senderecht, Freigabe,
  aktives Konto); wird ein Recht entzogen, endet ein wartender Vorschlag sofort. *In
  Antwortentwurf übernehmen* setzt ihn über den Inhalt des gewählten offenen Antwortentwurfs oder
  in einen neuen und öffnet den Editor; bei mehreren Entwürfen oder einem Entwurf an alle wählt
  man mit Anzeige der Empfänger. Doppelklick, alte Formulare oder ein zweites Fenster erzeugen
  weder einen weiteren Aufruf noch doppelten Text. Der Vorschlag kennt den Verlauf derselben
  Unterhaltung im selben Postfach, wie die Person ihn sieht (eigener Text ohne Zitate, Kontakt- und
  Zahlungsdaten unkenntlich, höchstens sechs Nachrichten; nie private Mails oder fremde Anfragen
  mit gleichem Betreff), und nimmt einen optionalen Hinweis für diese Antwort auf (höchstens 300
  Zeichen, ohne Zugangsdaten; Kontakt- und Zahlungsdaten darin ebenfalls unkenntlich). Ein anderer
  Zweig der Gegenseite (z. B. eine zweite Antwort auf eine frühere Mail mit anderen Mengen) fließt
  nicht ein, unsere eigenen Antworten auf Nachrichten der Unterhaltung schon. Vor der Anforderung
  steht, was an den KI-Anbieter geht (diese Mail, die Zahl weiterer Nachrichten, der Hinweis), am
  fertigen Vorschlag seine Grundlage. Nach geänderten Leitlinien oder einer Änderung des übergebenen
  Verlaufs – verglichen nach Inhalt, nicht nach Uhrzeit, also auch in derselben Sekunde und während
  des Aufrufs – heißt es „Grundlage geändert – neuen Vorschlag anfordern“. Nichts geht verloren, nichts wird gesendet.
  Jeder Vorschlag ist eine Anfrage des Tageslimits und wird vom bestehenden KI-Worker geschrieben
  (ohne Kosten beim Öffnen einer Seite). Vorschläge nutzen zuerst höchstens die Hälfte der Aufrufe
  eines Laufs (aufgerundet), Unternehmen abwechselnd; neue Mails und Einzelprüfungen kommen vor der
  Bestandsprüfung, was der Lauf übrig lässt, geht an weitere Vorschläge. Siehe
  [Antwort vorschlagen](docs/mail-inbox.md#antwort-vorschlagen).
- Anhänge und Firmenwissen für Antwortvorschläge: *Anhang prüfen* liest den Text eines PDF- oder
  Textanhangs lokal auf dem Server (ohne KI, ohne Kosten; nur Anhänge, die die Person herunterladen
  darf) und nennt Scans, geschützte, beschädigte und zu große Dateien; verweist eine Mail auf ihre
  Anlage, weisen Nachricht und Vorschlag auf die fehlende Prüfung hin. Administratoren laden unter
  *Künstliche Intelligenz → Firmenwissen* Kataloge und Datenblätter hoch (Dateien oder ein gewählter
  Ordner, kein Laufwerksscan); Titel, Version und Sprache werden vorbelegt. Je Fassung getrennt:
  Lesen (neue Unterlagen zunächst nur Verwalter, siehe *Unterlagen*; Suche auf der Nachrichtenseite), Freigabe für
  Kundenantworten (neue Dokumente bleiben intern) und Übergabe an die externe KI; dazu Gültigkeit,
  Zurückziehen mit sofortiger Wirkung und Protokoll. Eine neue Fassung ersetzt die alte erst, wenn sie
  freigegeben und gültig ist. Die Übergabe geprüfter Kundenanhänge an die KI ist eine eigene, anfangs
  ausgeschaltete Freigabe. Der Vorschlag nennt vor der Anforderung seine Quellen mit Titel, Version,
  Seite und Ausschnitt und was davon an den KI-Anbieter geht, folgt der neuesten Korrektur der
  Unterhaltung, fragt bei unklarer Variante nach und übernimmt keine Preise aus Dokumenten oder
  Anhängen. Quellen und Rechte werden vor und nach dem Aufruf, bei Anzeige und bei Übernahme erneut
  geprüft; nach Rückzug einer Quelle bleibt ein bearbeiteter Entwurf erhalten, wird aber zur Prüfung
  markiert. Nur das eigene Unternehmen, keine öffentlichen Links. Formate: PDF mit Text und
  Textdateien; DOCX, XLSX und PPTX werden nicht angeboten. Siehe
  [Anhänge und Firmenwissen](docs/mail-inbox.md#anhänge-und-firmenwissen).
- Unterlagen: zentrale, private Ablage je Unternehmen als eigene Funktion im Hauptmenü
  (`/documents`), unabhängig von Postfach und KI und für weitere Module vorgesehen, mit
  Ordnerbaum, Pfad, Suche und je Datei sichtbarer Wirkung (*Kundenantwort*, *KI-Auszug*,
  *Versand*). Lesen und Verwalten sind ein eigenes Recht in der vorhandenen Rechtematrix
  (*DEFAULT* › *documents*: *Ansehen* liest, *Bearbeiten* verwaltet; Administratoren verwalten
  immer); es wird niemandem automatisch erteilt. Freigaben werden einmal am Ordner entschieden (*Sehen dürfen*, *Für
  Kundenantworten*, *Auszüge an externe KI*, *Ganze Datei versenden*, je *Ja*, *Nein* oder *Wie
  darüber*) und gelten für alles darunter; ein *Nein* auf irgendeiner Ebene gewinnt, ein Dokument
  in mehreren Ordnern erhält die strengste Regel. Vor dem Hochladen steht, wer die Dateien sehen
  wird; neue, nicht zugeordnete Unterlagen sieht zunächst nur der Verwalter. Verschieben, Ablegen,
  Herausnehmen, Ordner verschieben und Zuordnen einer Fassung, die Lesern mehr erlauben
  würden, nennen vorher die Anzahl betroffener Dokumente und ändern erst nach Bestätigung; eine
  Einschränkung wirkt sofort. Mehrfachauswahl zum Verschieben, Ablegen, Freigeben und Korrigieren
  der Angaben. Art, Hersteller, Modell und Artikelnummer werden aus Dateiname, Ordner und
  Stammdaten vorbelegt, Unklares bleibt leer und wird als *Angaben prüfen* markiert. Gleiche
  Dateien werden nicht doppelt gespeichert, ein gleichnamiger Upload wird zur nächsten Fassung.
  Die Dokumentseite zeigt Ablageorte, Angaben, die Freigaben der Fassung, den gelesenen Text je
  Seite, alle Fassungen und für Verwalter Verlauf, Zurückziehen und Zuordnen. Bestehendes
  Firmenwissen behält Fassungen, Freigaben und genau seine Reichweite (*bisherige Freigabe: alle
  mit E-Mail-Zugang*, auf der Nachrichtenseite und in Vorschlägen wie bisher), erreicht keine
  neuen Leser ohne E-Mail-Zugang, steht unter *Ohne Ordner* und lässt sich gebündelt ablegen oder
  eingrenzen. Jede
  Änderung einer Freigabe oder Ablage zählt die Revision der betroffenen Fassungen hoch, sodass
  ältere Vorschläge, Entwürfe und Auszüge auch bei sofortiger Neuvergabe abgelehnt oder zur Prüfung
  markiert werden. Leser sehen weder Namen noch Anzahl verborgener Dokumente. Nur das eigene
  Unternehmen. Siehe [Unterlagen](docs/documents.md).
- Unterlagen: ganze Ordner mit Unterordnern übernehmen (nur der gewählte Ordner, Pfade nur als
  Ordner darunter, höchstens 12 Ebenen, nie Speicherort). Vorab nennt die Seite je Datei *Neu*, *Neue
  Fassung*, *Unverändert*, *Unklar* oder *Übersprungen* mit Grund, dann werden die Dateien in
  Portionen unterhalb der PHP-Grenzen mit Fortschritt übertragen; *Anhalten* und *Fortsetzen*, je
  Datei ein Ergebnis, ein Fehler beendet den Import nicht. Erneutes Wählen überspringt Vorhandenes
  (am Inhalt erkannt), Unverändertes wird keine zweite Fassung, lokal Fehlendes wird nicht gelöscht.
  Neben PDF und Text werden PNG, JPEG, DOCX, XLSX, PPTX und ODS geprüft abgelegt (*nur abgelegt*,
  nicht gelesen); Inhalt muss zur Endung passen, Makros, Skripte und ActiveX werden abgewiesen,
  nichts wird entpackt oder ausgeführt. Dateipakete: benannte Auswahl von Unterlagen (z. B. *K40 B ·
  Angebotsunterlagen*) aus der Mehrfachauswahl, mit je Sprache vorgeschlagener gültiger Fassung und
  gekennzeichneten fehlenden, mehrdeutigen oder nicht versendbaren Positionen; Herausnehmen oder
  Auflösen lässt die Unterlagen bestehen, keine Kopie, keine ZIP-Datei. Die Ordnerauswahl der Seite
  *Firmenwissen* führt jetzt in die Unterlagen. Siehe
  [Unterlagen](docs/documents.md#uploading-files-and-whole-folders).
- E-Mail schreiben: *Aus Unterlagen* neben dem Datei-Upload (neue Nachricht, Antwort, Antwort an alle,
  Weiterleitung). Im Editor nach Hersteller, Artikelnummer oder Begriff suchen, durch Ordner gehen oder
  ein Dateipaket öffnen, in der Sprache der Antwort; je Unterlage Dateiname, Fassung, Sprache und
  Größe, nicht Anhängbares mit Grund (*Nicht zum Versand freigegeben*, *Für den E-Mail-Versand nicht
  zugelassen*), Auswahl und Gesamtgröße gegen die Grenzen der Nachricht. Mehrere Unterlagen werden in
  einem Schritt angehängt, alle oder keine, ohne Herunterladen, erneutes Hochladen oder KI; doppelte
  Klicks, Autosave und erneute Übernahme erzeugen keine Dubletten, gleiche Dateinamen erhalten
  Hersteller und Modell. Der Entwurf verweist auf die Fassung und den Stand ihrer Freigabe;
  Entfernen löscht nie das Original. Direkt vor dem Versand (auch beim erneuten Versand aus der
  Historie) wird jede Unterlage erneut geprüft: Leserecht, Versandfreigabe, Gültigkeit, Rückzug,
  E-Mail-Regeln, neuere Fassung, geänderte Freigabe und unveränderter Inhalt. Sonst wird nichts
  gesendet, der Entwurf bleibt vollständig erhalten und die Anlage bietet *Fassung 3 verwenden*,
  *Geprüft, behalten* oder *Entfernen*; nie ein stiller Fassungswechsel. Siehe
  [E-Mail schreiben](docs/mail-inbox.md#writing-replying-and-forwarding-e3).
- Antwort vorschlagen mit Unterlagen: Unter dem Vorschlag stehen die Unterlagen zu den Artikeln der
  Unterhaltung (Artikelnummer, sonst Hersteller und Modell) mit Dateiname, Fassung, Sprache und Größe;
  angefragte Arten (Datenblatt, Bedienungsanleitung, …) sind vorausgewählt, wenn sie versendet werden
  dürfen. Die KI wählt keine Datei und erfährt nichts von gesperrten Unterlagen. *Mit 2 Anlagen
  übernehmen* übernimmt Text und Unterlagen gemeinsam oder gar nicht, *Nur Text übernehmen* lässt
  die Anlagen des Entwurfs unverändert. Wurde eine Freigabe seit dem Anzeigen entzogen oder
  geändert, bleibt der Entwurf unverändert und die aktuelle Auswahl wird angeboten. Ist die Variante
  unklar, ist nichts vorausgewählt und die Seite rät zur Rückfrage. Spricht der Text von Anlagen,
  ohne dass eine gewählt oder angehängt ist, weisen Vorschlag und Editor darauf hin. Siehe
  [Antwort vorschlagen](docs/mail-inbox.md#antwort-vorschlagen).
- Archivieren, Spam und Papierkorb: In der Liste eines Postfachs und auf der Nachrichtenseite
  verschieben *Archivieren*, *In Spam verschieben* und *In den Papierkorb* (in anderen Ordnern
  *In den Posteingang*) die gewählten Nachrichten oder alle Nachrichten der Liste über alle Seiten
  (ohne abgewählte Zeilen und ohne inzwischen eingegangene Nachrichten) mit `UID MOVE` auf dem
  Mailserver. Die Leiste nennt Postfach, Ziel und Anzahl, bei gemeinsamen Postfächern den Hinweis,
  dass es für alle gilt; das Ergebnis nennt verschobene, noch wartende, nicht verschobene (mit
  Grund) und ungeklärte Nachrichten getrennt und bietet *Rückgängig machen*. Nichts wird automatisch
  verschoben oder gelöscht, der Papierkorb nie geleert; Nachrichten behalten Anhänge, Zuordnungen,
  Bearbeitung und KI-Ergebnis und werden weder neu importiert noch neu geprüft. In gemeinsamen
  Postfächern nur mit dem neuen Mitgliedsrecht *Verschieben erlauben*. Siehe
  [Archivieren, Spam und Papierkorb](docs/mail-inbox.md#archivieren-spam-und-papierkorb-e43).
- KI-Hinweise: Fehlgeschlagene Prüfungen nennen ihren technischen Grund. Statt pauschal
  „nicht verwendbar“ unterscheidet DEWAWI z. B. abgeschnittene Antworten (Tokenlimit), ein anderes
  Modell, ein unerwartetes Format und Verstöße gegen die Ergebnisfelder; jeder fehlgeschlagene Aufruf
  wird je Tag und Grund gezählt. `mail-ai.php --mode=status` zeigt die Gründe, die Seite *Künstliche
  Intelligenz* eingeklappt die Fehlgründe von heute und diesem Monat. Gespeichert werden nur feste
  Codes, keine Inhalte. Siehe [Fehlgründe](docs/mail-inbox.md#failure-reasons).
- Bestandsprüfung nach Eingangsdatum: Übernommen und gesendet werden die neuesten Nachrichten nach
  dem Eingangsdatum der Liste (bei gleichem Datum die zuletzt gespeicherte), nicht mehr nach der
  internen Nummer. Ein Erstimport, der alte Post nach neuer speichert, drängt bei mehr als 5.000
  Treffern nicht mehr die neue Post hinaus. Bereits laufende Bestandsprüfungen behalten ihre
  Nachrichten und Ergebnisse und werden ab jetzt ebenfalls nach Datum abgearbeitet; angeforderte
  Prüfungen und Neueingänge bleiben vorn.
- Ausgewählte E-Mails mit KI prüfen und erneut prüfen: In der Liste eines Posteingangs prüft
  *Mit KI prüfen (n)* genau die angehakten Nachrichten (höchstens eine Seite, nie alle Treffer);
  Seite, Filter, Lesestatus und Ordner bleiben unverändert. Dafür genügt *Bearbeiten erlauben*
  (bzw. Eigentümer des persönlichen Postfachs); das Verschieberecht ist weder nötig noch
  ausreichend. Bereits geprüfte Nachrichten lassen sich in der Liste oder mit *Erneut mit KI
  prüfen* auf der Nachricht ausdrücklich erneut prüfen; die Auswahl zählt neue und erneute
  Prüfungen getrennt mit kurzem Kostenhinweis, ohne weitere Bestätigung. Das bisherige Ergebnis
  bleibt in Liste, Filtern und Nachricht gültig, bis die erneute Prüfung erfolgreich ist; ein
  Fehlschlag behält es, eine verspätete Antwort überschreibt nie eine neuere Prüfung.
  Doppelklick, Neuladen und ein zweiter Bearbeiter erzeugen je Nachricht höchstens eine Prüfung;
  ein inzwischen neueres Ergebnis wird nicht wiederholt. Mehrere angehakte Nachrichten nutzen den
  Anteil der Bestandsprüfung am Tageslimit (vier Fünftel) und werden vor ihr, neueste zuerst,
  gesendet; eine einzelne gilt wie eine Einzelprüfung. Siehe
  [ausgewählte Nachrichten](docs/mail-inbox.md#ticked-messages-and-checking-again).
- Entwürfe für Website-Seiten: Änderungen an einer veröffentlichten Seite und ihren Blöcken werden
  automatisch in einem Entwurf gespeichert; die Website zeigt bis zum Veröffentlichen unverändert die
  veröffentlichte Fassung. Der Seiteneditor zeigt *Unveröffentlichte Änderungen* mit *Änderungen
  veröffentlichen* und *Änderungen verwerfen*. Veröffentlicht wird in einem Schritt (Felder, neue,
  geänderte und entfernte Blöcke); wurde die veröffentlichte Seite inzwischen auf anderem Weg geändert,
  wird nichts veröffentlicht und der Entwurf bleibt erhalten. Veröffentlichen aktiviert weder Seite noch
  Website und ändert keine Adressen, Weiterleitungen oder Startseite. Nicht veröffentlichte Seiten
  werden wie bisher direkt bearbeitet. Siehe [CMS-Entwürfe](docs/cms-drafts.md).
- Vorschau von Website-Seiten: *Vorschau öffnen* im Seiteneditor zeigt den Entwurf (oder eine nicht
  veröffentlichte Seite) unter der Adresse der Website, auch bevor die Website aktiv ist, mit einem Klick
  und ohne zweite Anmeldung. Die Vorschau ist als solche gekennzeichnet, gilt eine Stunde nur für den
  Bearbeiter, wird nie zwischengespeichert, indexiert oder von Analysen erfasst und endet mit dem
  Veröffentlichen oder Verwerfen des Entwurfs. Der Seiteneditor nennt Website, ob sie aktiv ist und was
  die Vorschau zeigt; der bisherige Link heißt jetzt *Öffentliche Seite ansehen*. Die Vorschau liegt unter
  `<Website>/_preview/<Seite>`; diesen Pfad kann keine Seitenadresse annehmen, bestehende Seiten bleiben
  unverändert erreichbar (zu Weiterleitungen siehe Upgrade-Hinweise). Für noch nicht aktive Websites muss der Betreiber die Adressen
  der Verwaltung in `configs/site.ini` eintragen. Siehe [CMS-Entwürfe](docs/cms-drafts.md#preview).

### Verbesserungen

- Websites: Öffentliche Seiten verwenden das lokal mitgelieferte Bootstrap 5.3.9 und dasselbe jQuery
  4.1.0 wie das ERP statt Bootstrap 4.6.2 und jQuery 3.7.1 aus einem CDN; Quellen, Lizenz und
  Prüfsummen stehen in `library/Bootstrap/sources.json`. Aussehen, Inhaltsbreite, Navigation,
  Galerie, Karussell, Akkordeons, Reiter, Warenkorb, Kasse und Anfragen bleiben gleich; Links im
  Fließtext sind unterstrichen, damit sie nicht nur an der Farbe erkennbar sind. Das ERP ist unverändert.
- Website-Themes: Ein Theme steuert jetzt auch Flächen, Rahmen, Fokus-, Fehler-, Erfolgs- und Hinweisfarben,
  Logohöhe und Inhaltsbreite sowie Buttons, Eingabefelder und Auswahlkästchen von Bootstrap 5. Ein dunkles
  Theme kennzeichnet sich mit `/* dw-site-mode: dark */`; Bootstrap zeichnet dann auch Pfeile und
  Schließen-Symbole für dunklen Hintergrund. Sichtbare Änderung für Websites ohne eigenes Theme: Links und
  Hauptbuttons `#0d6efd` → `#0b5ed7` (Hover `#0a58ca` → `#0950b8`), Fehler `#dc3545` → `#b02a37`,
  Erfolg `#1e7b34` → `#1b7030`, weil Links in der Brotkrumennavigation und auf grauen Abschnitten nur
  3,8:1 Kontrast erreichten. Themes, die diese Farben selbst setzen, sind nicht betroffen. Siehe
  [Website-Themes](docs/site-themes.md).
- E-Mail: In den Postfachdetails sind Mitglieder, deren Konto deaktiviert, gelöscht oder einem
  anderen Mandanten zugeordnet ist, als „Ohne Zugriff“ gekennzeichnet; für sie wird nur noch
  „Entfernen“ angeboten. Die Schaltflächen der Mitgliederliste brechen auf dem Telefon nicht mehr
  mitten im Wort um.
- E-Mail-Abruf jede Minute (E1B.4): Neue Nachrichten erscheinen in der Regel innerhalb
  einer Minute. Zwischen vollständigen Abgleichen fragt der Abruf nur noch neue
  Nachrichten ab (`UID SEARCH UID n:*`); bei jedem Zweifel (geänderte UIDVALIDITY,
  fehlende oder widersprüchliche Serverangaben, gelöschte oder verschobene Nachrichten,
  unterbrochene Importe, „Jetzt abrufen“) und mindestens stündlich gleicht er wie bisher
  alle Nachrichten ab. Ein Erstimport läuft in kurzen Abschnitten innerhalb eines
  Worker-Laufs weiter, reguläre Abrufe anderer Postfächer und angeforderte Abrufe haben
  Vorrang. Ein während eines Abrufs angeforderter Abruf geht nicht mehr verloren.
  Messungen und Bedingungen: [E-Mail-Posteingang](docs/mail-inbox.md#retrieval-measurements-e1b4).
- Updateverwaltung (U1): Die Seite beginnt mit dem Gesamtstatus, den ausstehenden
  Updates und der nächsten Aktion; abgeschlossene Updates und technische Details sind
  eingeklappt, mobil erscheint der Status vor dem Administrationsmenü. Verständliche
  Updatenamen, Kennzeichnung unveröffentlichter Entwicklungsstände, getrennte Angabe
  von veröffentlichter Version, Entwicklungsstand und Migrationsstand der Datenbank,
  Ausführungsart (Browser/Terminal) des Gesamtplans bereits in der lesenden Ansicht,
  optionale schreibgeschützte SQL-Anzeige mit Prüfsumme, Zeiten in der
  Anwendungszeitzone und ein kurzer Sicherungsumfang. Fehler werden nach Kategorie
  erklärt (u. a. „System beschäftigt“, fehlende Rechte, abgelaufene Freigabe,
  Integritätsproblem); die Terminalausgabe nennt Kategorie und nächsten Schritt bei
  unveränderten Exit-Codes. Freigabe-, Wartungs- und Migrationsschutz bleiben
  unverändert. Siehe [M2G](tools/updates/DATABASE.md).
- Updateverwaltung (U2): Vorbereiten, Prüfen, SQL-Anzeige, Freigabe und das Anzeigen
  des Terminalbefehls aktivieren keine Wartung mehr; Anwendung, Shops, Cronjobs und
  Mailabruf laufen bis zum tatsächlichen Start normal weiter. Erst der gestartete Lauf
  pausiert die Installation: Er wartet laufende Anfragen und Worker begrenzt ab (Browser
  bis 8 Sekunden, Terminal bis 5 Minuten), prüft Plan, Freigabe und Berechtigung erneut
  und beendet die Wartung nach nachgewiesenem Erfolg automatisch. Ist das System dabei
  beschäftigt, wird nichts ausgeführt, die Pause sofort aufgehoben und die Freigabe
  bleibt gültig („Jetzt im Browser starten“ oder derselbe Befehl). Eine Vorbereitung
  gilt 30 Minuten, die Startfrist von 10 Minuten beginnt erst mit der Freigabe; nie
  gestartete Aufträge laufen ab, werden verworfen oder entfallen nach einem anderen
  Lauf, ohne den Betrieb zu blockieren.
  Ein Mandantenwechsel in derselben Sitzung behält den Auftrag. Fehlgeschlagene,
  unterbrochene oder unklare Läufe bleiben wie bisher in Wartung geschützt.
  Upgrade: Web- und Terminalcode gemeinsam aktualisieren und danach Vorbereitung,
  Freigabe und Start direkt anschließen, denn bis zum Start läuft der neue Code auf
  dem bisherigen Schema (für 1.2.0 betrifft das z. B. den SMTP-Versand). Ältere
  Ausführungen lehnen neue Aufträge vor jeder SQL-Anweisung ab; vorhandene Aufträge
  und Wartungen bleiben unverändert. Siehe [M2G](tools/updates/DATABASE.md#lifecycle-and-maintenance-timing).
- Updateverwaltung (U3A): Datenbank-Updates, die einer Tabelle nur Spalten hinzufügen, laufen
  jetzt auch mit mehreren Spalten in einer Anweisung, mit `FIRST`/`AFTER` und mit Zeichensatz
  oder Sortierung im Browser, unabhängig von der Tabellengröße (bisher höchstens 8 MiB). Der
  Browserlauf erzwingt weiterhin `ALGORITHM=INSTANT`: Was die Datenbank nicht sofort ändern kann,
  lehnt sie ohne Änderung ab, statt die Tabelle zu kopieren. Spaltennamen, Positionen, Tabellenart
  und die Servereinstellung `innodb_instant_alter_column_allowed` werden vor der Freigabe und
  erneut vor dem Start geprüft. Muss ein Plan ins Terminal, nennt die Seite den Grund und den
  ersten betroffenen Schritt. Damit laufen zehn weitere Schritte des 1.2.0-Katalogs einzeln im
  Browser. Indexe, Fremdschlüssel, FULLTEXT-Tabellen und Datenübernahmen bleiben im Terminal;
  das vollständige Upgrade von 1.1.9 auf 1.2.0 ebenfalls. Geprüft mit MariaDB 10.11.14 und
  10.5.29. Siehe [M2G](tools/updates/DATABASE.md#supported-database-versions-and-browser-suitability).
- Updateverwaltung (U3B): Datenbank-Updates, die neue, leere Tabellen mit Fremdschlüsseln
  anlegen, laufen jetzt im Browser – mit Verweisen auf bestehende Tabellen, auf Tabellen, die
  früher im selben Plan entstehen, und auf sich selbst, auch mit zusammengesetzten Schlüsseln
  und `ON DELETE`/`ON UPDATE` mit `RESTRICT`, `NO ACTION`, `CASCADE` oder `SET NULL`. Vor der
  Freigabe und erneut vor dem Start werden Constraint-Namen, Tabellenart, Spaltentypen, Indexe
  der verwiesenen Tabelle und die Reihenfolge im Plan geprüft; die Fremdschlüsselprüfung bleibt
  eingeschaltet. Damit sind zehn weitere Schritte des Katalogs einzeln browserfähig
  (1.1.8-1.1.9/007; 1.1.9-1.2.0/014, 018, 019, 022, 023, 027, 028, 031, 033); ein Plan umfasst
  aber alle offenen Schritte, und 032 und 034 brauchen das Terminal. Nachträgliche
  Fremdschlüssel und Indexe auf bestehenden Tabellen, `SET DEFAULT`, unbenannte
  Fremdschlüssel, Datenübernahmen und das vollständige Upgrade von 1.1.9 auf 1.2.0 bleiben im
  Terminal. Geprüft mit MariaDB 10.11.14 und 10.5.29. Siehe
  [M2G](tools/updates/DATABASE.md#supported-database-versions-and-browser-suitability).
- Updateverwaltung (Worker-Modus): Der Update-Worker prüft beim Bereitstellen eines Plans und erneut
  vor der Übernahme eines Auftrags, ob sein Datenbankkonto die Rechte hat, die die offenen Schritte
  brauchen – SELECT, INSERT und UPDATE für die Historie, je nach Schritt CREATE, ALTER, DROP, INDEX
  oder DELETE auf dieser Datenbank und global `READ_ONLY ADMIN` für das Schreiben unter dem
  Schreibschutz. Fehlt ein Recht, nennt die Update-Seite es und bietet keine Freigabe an; ein bereits
  freigegebener Auftrag wird abgelehnt, bevor eine Migration beginnt. Der Worker vergibt keine Rechte
  selbst. Bisher scheiterte ein Konto ohne DROP erst während `1.1.9-1.2.0/035` (`RENAME TABLE`) und
  blieb zur manuellen Prüfung stehen. Geprüft mit MariaDB 10.11.14 und 10.5.29, jeder Schritt des
  Katalogs mit genau seinen Rechten. Siehe [Worker-Betrieb](tools/updates/README.md).
- E-Mail-Versand: Die Update-Seite zeigt unter „E-Mail-Versand (SMTP)“ zuerst den
  Gesamtstand („Versandbereit“, „Freigabe erforderlich“, „Einschränkung akzeptiert“ oder
  blockiert) mit Anzahlen je Kategorie, danach die Freigabe des Normalbetriebs und erst
  darunter die Konten – gruppiert nach Server, Konto und Status statt einzeln, auch bei
  tausenden gleichen Einträgen kompakt. Konten, deren Passwort nur für den Eigentümer
  verschlüsselt ist, gibt der Betreiber dort gezielt frei (Eigentümer, Mandant, Server und
  Benutzername sichtbar, ohne erneute Passworteingabe, auch nachträglich im Normalbetrieb
  und nach einer akzeptierten Einschränkung, im gemeinsamen Update-Modus mit dem
  Update-Passwort). Nicht benötigte SMTP-Einstellungen (z. B. tausendfach übernommene alte
  Standardkonten) lassen sich in der Update-Wartung ebenso gezielt entfernen; Benutzer,
  Mandanten, Shops, Nachrichten und Postfächer bleiben erhalten, bereite Konten werden nie
  angeboten. Im Normalbetrieb zeigt die Update-Seite nur noch offene Folgearbeiten eines
  Updates (Freigaben, blockierende Zustände), keine dauerhafte Kontenverwaltung. Eine zwischenzeitlich geänderte Auswahl wird vollständig
  abgelehnt. Die Terminalbefehle sind nur noch lesende, direkt ausführbare Prüfbefehle.
  „Für betreuten technischen Lauf bestätigen“ heißt jetzt „Update für Terminal
  freigeben“.
- Persönliche SMTP-Einstellungen ohne die wirkungslosen Felder „Auth“ und „Secure“; der
  tatsächliche Versand (Port 465, SSL/TLS) steht unter dem Server. Gespeicherte Werte
  bleiben erhalten.
- Shopverwaltung: SMTP-Server, Konto und Passwort des Shops im Reiter „Einstellungen“
  (leeres Feld behält das Passwort, Entfernen möglich); Kopien übernehmen kein Passwort.
- Nach dem Speichern von Server, Konto oder Passwort leert sich das Passwortfeld und zeigt
  sofort den Status, z. B. „Bitte Passwort erneut eingeben“ nach einem Serverwechsel.
  Fehler erscheinen am Feld: zu lang (725 Byte), Konto unvollständig, Schlüssel nicht
  verfügbar.
- KI-Hinweise: Eine zu lange Zusammenfassung, ein zu langer nächster Schritt oder eine nicht
  wörtlich im Text stehende bzw. zu lange Frist verwirft nicht mehr den ganzen Hinweis; der gültige
  Rest (Kategorie, Dringlichkeit, Antwort) bleibt, der Hinweis nennt den ausgelassenen Teil und führt
  zum Nachrichtentext. Nichts wird gekürzt. Leere Zusammenfassungen werden als `summary_empty`
  gezählt (ältere Zählungen `summary_long` und `length` bleiben lesbar). Das Modell erhält kürzere Zielwerte mit Reserve; `max_tokens`, Modell,
  Wiederholungen und Limits sind unverändert. Nachrichten zur manuellen Prüfung führen zu den
  Anhängen bzw. zum Text. Die Einrichtungsseite trennt Aufrufe und Fehlversuche je UTC-Tag vom
  aktuellen Stand der Nachrichten (mit Hinweis, wartend, fehlgeschlagen, nur manuell prüfbar).
- Posteingang: Der Rückweg führt aus einer Nachricht zur selben Liste zurück, auch bei *Alle
  Posteingänge* und nach Lesestatus, Bearbeitung, Zuordnung oder einem Konflikt – mit Suche,
  Filtern und Seite; ohne Listenkontext zum Ordner der Nachricht.
- Posteingang: Nachrichten ohne Suchtext findet der Abruf über einen Index statt die ganze
  Nachrichtentabelle zu lesen (20.000 Nachrichten: 1 statt 20.001 gelesene Zeilen je Start).
- „Was ist offen?“ bewertet erledigte Anfragen nicht mehr einzeln: In einem Postfach mit 60.400
  Nachrichten, davon 1.500 offen, erscheint die erste Seite in 0,14 statt 0,73 s.
- „Was ist offen?“ bietet *Antworten* auch bei fälligen und dringenden Vorgängen an, die auf
  unsere Antwort warten, nicht nur im Abschnitt „Antwort nötig“.
- Posteingang, Startansicht: Über der Liste stehen die Zahlen *Alle*, *Was ist offen?*, *Fällig*,
  *Dringend*, *Antwort nötig*, *Bearbeiten*, *Wir warten*, *Zu prüfen* und *Aufräumen*; ein Klick
  zeigt genau die gezählten Nachrichten, *Alle* führt zurück. Darunter nennt *Zuerst bearbeiten*
  bis zu fünf fällige, dringende oder zu beantwortende Vorgänge mit Grund und nächstem Schritt,
  gefolgt von der übrigen Liste ohne Doppelungen. Bei Suche, Filter, anderem Ordner oder weiteren
  Seiten entfällt der Abschnitt. Die KI-Filter liegen unter *Weitere Filter*, die Leiste für
  markierte Nachrichten erscheint erst nach dem Ankreuzen. 400 neue auf 20.000 vorhandenen
  Nachrichten: Aufbau in etwa 0,9 s mit 15 Abfragen, unabhängig von der Zeilenzahl.
- „Was ist offen?“: Eine bestätigte Frist an einem späteren Tag zählt nicht mehr als dringend,
  sondern unter *Bearbeiten* und wird an ihrem Tag fällig; *Dringend* nennt nur noch dringende
  KI-Hinweise. Unsichere Daten heißen *Datum prüfen*.
- Posteingang, Zeilen: Unter dem Betreff steht eine Zeile aus dem eigenen Text der Nachricht (ohne
  Zitat, Weiterleitung, Begrüßung, Grußformel und Signatur; „Inhalt im Anhang“ bei reinen
  Anlagen); längerer Text erscheint beim Verweilen oder mit der Tastatur, auf Touch mit *Mehr*, ohne
  die Nachricht zu öffnen oder als gelesen zu markieren. Unter der Eingangszeit jeder Zeile – auch in *Alle
  Posteingänge* – *Antworten*, *Archivieren*, *Spam* und *Papierkorb* mit einem Klick, jeweils nur
  mit dem Recht des Postfachs; die Zeile verschwindet sofort, Seite, Filter, Scrollposition und
  übrige Auswahl bleiben, *Rückgängig machen* gilt genau für diesen Auftrag. Eine inzwischen
  anderswo liegende Nachricht wird nicht verschoben.
- Posteingang, Aufräumen: Die Startansicht zeigt die ersten zwei Gruppen kompakt unter *Zum
  Aufräumen* (Absender, Anzahl und Art, Beispiele, *Beide anzeigen*) mit *2 in Spam* und *2 in den
  Papierkorb*; die Ansicht *Aufräumen* bietet je Gruppe zusätzlich *archivieren*. Ein Klick
  verschiebt genau die gezählten Nachrichten dieser Gruppe in ihrem Postfach – später eingegangene,
  angekreuzte andere Nachrichten und eine echte Anfrage desselben Absenders bleiben –, ein Klick auf
  *Rückgängig machen* holt sie zurück. Ohne Verschieberecht keine Schaltfläche.
- Posteingang, Nachricht: Oben stehen Zurück und die Aktionen (Antworten, Archivieren, Spam,
  Papierkorb), darunter einmal der Betreff mit Fälligkeit (*Heute fällig*, *Überfällig*), eine Zeile
  mit Absender, Postfach und Datum und gleich danach der Originaltext; bei 1280 × 800 beginnt er ohne
  Scrollen. Empfänger und Details, KI-Hinweis und Zuordnung sind darunter aufklappbar; die Zuordnung
  öffnet sich nur bei einem Treffer zum Entscheiden. Antwortvorschlag oder Firmenwissen stehen ab
  1100 px rechts neben dem Text, auf dem Handy nach dem Text und die Aktionen im 2er-Raster vor allen
  Verwaltungsangaben. *Zurück zur Liste* führt an dieselbe Stelle der Liste, die geöffnete Nachricht
  hat den Fokus.
- Antwortvorschläge, Quellen und Preise: Die jüngste Angabe des Absenders entscheidet auch, wenn eine
  ältere Mail geöffnet ist, und auch als bloße Anlage ohne Text; zwei gleichzeitige Varianten gehen
  beide mit, die Antwort fragt nach. Nennt nur eine nicht freigegebene Anlage die Variante, sieht der
  Mitarbeiter die passenden Unterlagen, an die KI geht davon nichts. Beträge des Absenders (Mail,
  Anlage, Katalog) dürfen nie als unser Preis erscheinen, Lieferzeiten nur, wenn wir sie genannt haben;
  Fundstellen unserer Unterlagen bleiben intern. Eine Anforderung gilt nur für den angezeigten Stand
  (zweites Fenster, neue Nachricht, geänderte Freigabe: nichts angefordert, aktueller Stand gezeigt).
  Lange Seiten werden rund um die Artikelnummer ausgewertet, Lücken genannt; abgelaufene oder
  abgelöste Fassungen markieren einen übernommenen Entwurf beim Öffnen; zurückgezogene Auszüge
  erscheinen nicht mehr; *Jetzt lesen* liest eine ohne PDF-Leser abgelegte Datei nach der Einrichtung
  erneut.
- Gesendete Nachrichten speichern Empfänger, Kopie, Blindkopie und Betreff vollständig statt nach
  255 Zeichen abzuschneiden, und Texte mit Zeichen außerhalb der Basisebene (z. B. Emojis in
  zitierten Kundennachrichten) unverändert.

### Sicherheit

- Private Dateibereiche (`files/library`, `files/mail`, `files/documents`, `files/import`) werden
  auch in anderer Schreibweise (Groß-/Kleinschreibung, doppelte Schrägstriche) von der allgemeinen
  Dateiroute und den Dateimanagern verweigert; `.htaccess` sperrt zusätzlich `files/library`.
- Dateien im Browser ansehen: Der allgemeine Sicherheitskopf ersetzte bisher die eigene
  `Content-Security-Policy` einer Seite, sodass die Sandbox für angezeigte Dateien (Kontaktanhänge,
  Belegdateien, Rechnungs-PDF, Unterlagen) im internen Bereich verloren ging. Eine eigene Richtlinie
  bleibt jetzt erhalten und erhält zusätzlich `frame-ancestors 'self'`.
- E-Mail: Postfächer werden nur noch im eigenen Heimatmandanten des Kontos gelesen, eingerichtet
  und beschrieben. Ein Benutzer, der in einen anderen Heimatmandanten verschoben wurde, konnte
  nach einem Mandantenwechsel zurück in den bisherigen Mandanten dessen Postfächer über die dort
  verbliebenen Mitgliedschaften weiter lesen und KI-Prüfungen anfordern; das ist nicht mehr
  möglich.
- KI-Hinweise persönlicher Postfächer: Hinweise, Filter, Fortschritt und Protokoll der KI sieht
  nur der Eigentümer – weder die Administration noch andere Benutzer (auch nicht als hinzugefügte
  Mitglieder), andere Mandanten oder ein umgeschalteter Mandant. Rechte werden bei der Anfrage, vor
  dem Senden und vor dem Übernehmen eines Ergebnisses geprüft. „Aus“, das Entfernen des Postfachs,
  ein anderes Mailkonto sowie Deaktivieren, Löschen oder Verschieben des Eigentümers beenden die
  Freigabe in derselben Transaktion; wartende und laufende Prüfungen verfallen, späte Antworten
  werden verworfen, auch bei sofortiger neuer Freigabe. „Restliche Prüfung beenden“ ist dagegen
  kein Widerruf: ein laufender Aufruf behält sein Ergebnis, Einzelprüfungen und Neueingänge bleiben.
- E-Mail: Mitgliederliste und Verlauf eines Postfachs zeigen von einem Konto, das in einen anderen
  Mandanten verschoben wurde, keine Profildaten aus diesem Mandanten mehr (Name, E-Mail-Adresse),
  sondern „Konto eines anderen Mandanten“ mit „Ohne Zugriff“; es lässt sich weiterhin entfernen.
  Ebenso nennt das Protokoll der KI-Seite keine Namen solcher Konten.
- Benutzerverwaltung: „Kopieren“ legte ein aktives Konto mit dem Passwort, der E-Mail-Adresse
  und dem gespeicherten SMTP-Passwort des Originals an; mit dem Passwort des Originals ließ sich
  die Kopie anmelden. Eine Kopie übernimmt jetzt Profil und Rechte, ist aber wie ein neuer
  Benutzer deaktiviert, hat ein unbekanntes Passwort, keine E-Mail-Adresse und kein SMTP-Passwort
  und erhält einen noch freien Benutzernamen.
- Nur TLS/STARTTLS mit Zertifikatsprüfung, Netzwerkrichtlinie gegen interne Ziele,
  IMAP-Befehls-Allowlist ohne schreibende Befehle. IMAP-Passwörter werden mit dem
  Installationsschlüssel `configs/mail-credentials.key` verschlüsselt; gespeicherte
  SMTP-Passwörter werden nur für denselben Server oder eine vom Betreiber in
  `configs/mail.ini` hinterlegte Zuordnung und nur nach Freigabe wiederverwendet.
- Posteingang: Ein gespeichertes SMTP-Passwort wird nur noch wiederverwendet, solange
  nachweisbar ist, dass es für genau diesen Server, Port, diese Transportart und dieses
  Konto gespeichert wurde. Übereinstimmende Hostnamen allein genügen nicht mehr: Wer
  im Profil oder in den Mandanteneinstellungen den SMTP-Server oder das Konto ändert,
  ohne das Passwort neu einzugeben, kann es damit nicht an einen anderen Server leiten.
  Kontonamen werden exakt verglichen.
- Posteingang: Ein Postfach bleibt an sein E-Mail-Konto gebunden. Ändern sich IMAP-Server
  oder Benutzername (auch beim Wiederherstellen eines entfernten Postfachs), wird die
  Änderung nur übernommen, wenn der Verbindungstest anhand bereits abgerufener Nachrichten
  dasselbe Konto nachweist; sonst wird sie mit einem Hinweis abgelehnt. Bisher konnten
  Nachrichten, Mitglieder und Lesestatus eines Postfachs einem anderen Konto zugeordnet
  und dessen Nachrichten bei gleicher UIDVALIDITY als bekannt übersprungen werden.
  Passwort-, Namens- und Transportänderungen bleiben ohne Einschränkung möglich; während
  eines laufenden Abrufs wird ein Kontowechsel erst danach angenommen.
- Posteingang: Nach einer geänderten UIDVALIDITY wird eine Servernachricht nur noch mit
  einer vorhandenen Nachricht verknüpft, wenn die Zuordnung auf beiden Seiten eindeutig ist –
  auch über mehrere Abrufe und Abrufgrenzen hinweg. Liegen auf dem Server mehrere identische
  Kopien, werden sie getrennt gespeichert; bisher konnte eine von ihnen willkürlich Identität
  und Lesestatus einer früheren Nachricht oder einer importierten .eml-Datei übernehmen.
- SMTP-Passwörter (E1B.2): Passwörter in Benutzerprofil, Mandanteneinstellungen und Shops
  werden nur noch verschlüsselt gespeichert (XChaCha20-Poly1305 mit dem
  Installationsschlüssel, eigener Teilschlüssel je Zweck) und sind an Mandant, Eigentümer,
  Server, Port, Transportart und Konto gebunden. Ein geänderter Server oder ein kopierter
  Wert macht das Passwort unbrauchbar, statt es an einen anderen Server zu senden. Die
  Formulare zeigen das Passwort nie an; ein leeres Feld behält es, „Gespeichertes Passwort
  entfernen“ löscht es. Passwörter sind nicht mehr Teil von Sitzung und Seiten und dürfen
  bis 725 Byte lang sein (bisher 32 Zeichen).
- SMTP-Umstellung im Update (E1B.3): Klartext-Passwörter werden nur noch innerhalb der
  aktiven Update-Wartung umgestellt, exklusiv gegenüber Anfragen und Workern – automatisch
  durch das Update selbst, bevor es die Wartung beendet, ebenso die Bereinigung alter
  Sitzungen (kein manueller Inventar- und Umstellungslauf mehr nötig). Schlägt ein Schritt
  fehl (Schlüssel, Sperre, Prüfung), bleibt die Wartung aktiv und der Schritt wird nicht als
  erledigt gemeldet. Der Normalbetrieb wird erst freigegeben, wenn nichts mehr blockiert; offene Punkte (fehlende Passwörter, ausstehende Freigaben, unvollständige
  Konten) erfordern eine ausdrückliche, protokollierte Bestätigung. Zeilen werden gesperrt
  und nur unverändert umgestellt, ohne dass das alte Passwort in einer SQL-Anweisung
  erscheint. Alte Sitzungen verlieren gespeicherte SMTP-Zugangsdaten, ohne Abmeldung.
- Versand mit SMTP-Anmeldung: Jeder Versand prüft vor der Anmeldung Server, Port und
  Netzwerkrichtlinie (öffentliche Adressen, Ports 465/587/25; interne Relays und weitere
  Ports nur über `configs/mail.ini`), erzwingt TLS mit Zertifikats- und Hostnamenprüfung
  ohne Rückfall auf unverschlüsselte Verbindungen und bricht sonst mit einer
  verständlichen Meldung ab. Versand ohne Anmeldung bleibt unverändert.
- Lesestatus ändert sich nur per POST mit CSRF-Token; das Öffnen einer Nachricht speichert
  nichts.
- Kampagnen: Automatisches Speichern übernimmt nur Formularfelder mit gültigen Werten;
  interne Felder wie Löschung, Abschluss oder letzter Versand setzt nur der Server.
  Verantwortliche müssen aktive Benutzer des Kampagnenmandanten oder seines Haupt- bzw.
  Untermandanten sein (Administratoren für selbst angelegte Kampagnen); der Cronjob prüft
  das vor jedem Versand erneut. Empfänger- und Fehlerlisten erfordern das Ansichtsrecht
  für Kontakte, ohne dieses Recht werden die Reiter nicht angezeigt.
- Kampagnen ohne SMTP-Konto des Mandanten versendet der Cronjob über das persönliche
  E-Mail-Konto der verantwortlichen Person nur noch, wenn diese die Kampagne zuletzt selbst
  gespeichert hat und seitdem keine Anhänge anderer Benutzer hinzukamen. Die Auswahl der
  Verantwortlichen bietet nur noch Benutzer an, die versenden dürfen; ein Hinweis am Feld
  erklärt, wann der Versand auf die verantwortliche Person wartet. Kampagnen über das
  SMTP-Konto des Mandanten sind unverändert.
- Routen: Modul-, Controller- und Aktionsnamen gelten nur in ihrer Schreibweise aus
  Kleinbuchstaben und Ziffern (Bindestrich nur zwischen Wortteilen). Abweichende
  Schreibweisen wie `/ebay/Log` oder `…/DELETE`, die bisher denselben Controller
  erreichten, ohne dass Rechte-, CSRF- und Statusprüfungen griffen, werden vor diesen
  Prüfungen mit „Seite nicht gefunden“ (HTTP 404) beantwortet.
- HTML aus den Editoren (Shopbeschreibungen der Artikel, CMS-Seiten, Kategorien,
  Schlagwörter, Shopangaben, Kopf- und Fußtexte von Aufgaben, Seitenblöcke) bereinigt der
  Server jetzt mit einem HTML-Parser und einer festen Liste erlaubter Elemente, Attribute,
  Stilangaben und Adressen. Verschleierte `javascript:`-Links (z. B. Zeichenreferenzen
  ohne Semikolon), Ausbrüche aus Attributwerten, Ereignisattribute sowie Skript-, Stil-,
  SVG- und MathML-Inhalte werden entfernt. Erlaubte Formatierungen, Links und Bilder aus
  der Medienverwaltung bleiben erhalten.
- Gespeicherte Inhalte werden bei der Anzeige abgesichert, ohne die Datensätze zu ändern:
  Shopseiten (Artikel, Kategorien, Schlagwörter, CMS-Seiten, Kontakt, Fußzeile), Aufgaben
  und Vorgänge zeigen Editor-HTML erneut bereinigt. Artikel- und Positionsbeschreibungen
  behalten Zeilenumbrüche und importierte Formatierungen und werden ebenso bereinigt;
  Merkmale, Optionen, Adressfelder, Kontaktdaten in Belegen sowie eBay-/Shop-Protokolle
  erscheinen als Text. Der E-Mail-Verlauf zeigt Nachrichten mit Formatierung, Tabellen,
  Links und Signaturbildern, aber ohne Skripte, Ereignisattribute und seitenweite Stile;
  gespeicherte und versendete Nachrichten bleiben unverändert.
- Datei- und Medienmanager: Archive mit Datei- oder Ordnernamen, die `"`, `<` oder `>`
  enthalten oder sonst nicht hochgeladen werden dürften, werden in allen Ordnern nicht mehr
  entpackt. Bereits vorhandene Namen werden in der Liste als Text angezeigt.
- Datei- und Medienmanager: Datei- und Ordnernamen erscheinen auch in Dialogen,
  Umbenennungsfeldern, Kontextmenüs, Vorschauen und in den Editor eingefügten Bildern und
  Links nur als Text. Die Liste benennt vorhandene Dateien nicht mehr um; bisher wurden
  Namen mit `&` oder `'` bei jedem Öffnen erneut kodiert (z. B. `&amp;amp;`). Umbenennen,
  Löschen, Herunterladen und Vorschau funktionieren auch für solche Namen; Vorschaubilder
  von Namen mit Apostroph werden wieder geladen.
- Anmeldung: Fehlversuche werden auf dem Server je Konto und Adresse begrenzt, unabhängig
  von Sitzung und Browser und auch bei parallelen Anfragen. Nach 5 Fehlversuchen für ein
  Konto von einer Adresse, 20 für ein Konto insgesamt oder 50 von einer Adresse wartet die
  nächste Anmeldung 30 Sekunden, nach jedem weiteren Fehlversuch doppelt so lange,
  höchstens 15 Minuten (Hinweis mit Wartezeit, HTTP 429). Die Zähler verfallen eine Stunde
  nach dem letzten Fehlversuch. Wer sich an einer Adresse in den letzten 30 Tagen
  erfolgreich angemeldet hat, wird dort nicht durch Fehlversuche anderer ausgesperrt.
  Maßgeblich ist die Verbindungsadresse; `X-Forwarded-For` und ähnliche Kopfzeilen werden
  nicht ausgewertet. Der Zustand liegt ohne Klartext-Namen oder -Adressen in
  `cache/login-rate/` und ist auf 10 000 Einträge begrenzt; ist er voll, weichen zuerst die
  Einträge mit den wenigsten Fehlversuchen, sodass Versuche mit immer neuen Namen oder
  Adressen eine greifende Begrenzung nicht aufheben. Kann der Zustand nicht gespeichert
  werden, prüft DEWAWI kein Passwort: Die Anmeldeseite meldet „Die Anmeldung ist
  vorübergehend nicht möglich“ (HTTP 503), das Fehlerprotokoll nennt die Ursache.
- Anmeldung: Unbekannte, deaktivierte und gelöschte Konten erhalten dieselbe Antwort mit
  derselben Passwortprüfung wie ein falsches Passwort. Bisher antworteten unbekannte Konten
  schneller, behielten als einzige den Anmeldenamen im Formular und zeigten das eingegebene
  Passwort im Feldwert der Seite.
- Anmeldung: Das Anmeldeformular enthält ein an die Sitzung gebundenes Token; von anderen
  Seiten abgeschickte Anmeldungen (Login-CSRF) werden mit „Die Anmeldeseite war zu lange
  geöffnet“ abgewiesen. Nach der Anmeldung wird nur eine angeforderte ERP-Seite in gültiger
  Schreibweise geöffnet, nicht An- oder Abmeldeseiten oder andere Ziele.
- Passwörter: Alte MD5-Hashes gelten nur noch bei genau 32 Hexadezimalzeichen und werden
  zeitkonstant verglichen. Bisher genügte durch den losen Vergleich bei einem Hash der Form
  „0e…“ ein anderes Passwort mit ebensolchem MD5 (z. B. „QNKCDZO“). MD5- und veraltete
  bcrypt-Hashes werden bei der Anmeldung sofort ersetzt, jedoch nie über ein inzwischen
  anderweitig geändertes Passwort; Änderungsdatum und -benutzer bleiben dabei unverändert.
- Passwörter: Neue Passwörter in Profil, Benutzerverwaltung und Installer brauchen nach
  NIST SP 800-63B-4 mindestens 15 Zeichen (höchstens 1024 Byte) und dürfen weder ein Standard-
  oder sehr häufiges Passwort, eine Wiederholung (z. B. „adminadminadmin“), eine Tastatur-,
  Buchstaben- oder Ziffernfolge noch Benutzername, E-Mail-Adresse oder Name sein. Keine
  Zusammensetzungsregeln und kein Ablaufdatum; Leerzeichen, Umlaute und alle Zeichen bleiben
  exakt erhalten (die Benutzerverwaltung entfernte bisher Leerzeichen am Rand). Passwörter
  über 72 Byte werden vollständig geprüft: bcrypt allein wertet nur die ersten 72 Byte aus,
  daher wird eine solche Eingabe vor bcrypt zu einem Schlüsselwert verdichtet. Dieses Format
  ist gekennzeichnet (`$dewawi-sha384$` vor dem bcrypt-Hash) und wird nur so geprüft; der
  verdichtete Wert selbst gilt nicht als Passwort. Ungekennzeichnete Hashes dieses Formats aus
  Entwicklungsständen bleiben gültig und werden bei der nächsten Anmeldung gekennzeichnet.
  Benutzerpasswörter hängen von keinem Installationsschlüssel ab. Die Prüfung des
  aktuellen Passworts im Profil und die Passwortbestätigung von Updates im Hosting-Modus sind
  wie die Anmeldung begrenzt, und gleichzeitige Änderungen
  überschreiben einander nicht. Bestehende Passwörter bleiben gültig.
- Benutzerverwaltung: Die Antwort beim Speichern eines Passworts enthält den Passwort-Hash
  nicht mehr.
- Installation: Der Datenbankschritt des Installers verlangt ein eigenes Passwort für das
  Administratorkonto „admin“ (mit Wiederholung, nach denselben Regeln); das allgemein
  bekannte Passwort „admin“ und der Hinweis darauf auf der Abschlussseite entfallen. Bis zum
  Import hält der Installer nur den Hash in seiner Sitzung. Ohne erfolgreichen Import
  schreibt die Abschlussseite keine Konfiguration und aktiviert keine unvollständige
  Installation.
- Anmeldung mit dem Standardpasswort „admin“ (ältere Installationen oder manuelle Einrichtung
  über `data.sql`): Die Sitzung öffnet nur noch die Passwortänderung und die Abmeldung. Weil
  jeder das Standardpasswort kennt, bestätigt der Betreiber den Wechsel auf dem Server: Die
  Seite zeigt einen Code, der in der Datei `configs/password-change.txt` abgelegt wird; erst
  dann wird das neue Passwort gespeichert und die Datei entfernt. Ohne diesen Nachweis
  könnte jeder, der „admin“ kennt, ein eigenes Passwort setzen und das Konto übernehmen.
  Alternativ vergibt ein anderer Administrator in der Benutzerverwaltung ein neues Passwort.
  Nach dem Wechsel geht es ohne erneute Anmeldung weiter.
- Sitzungen enden auf dem Server, unabhängig von Cookie und Browser: nach 4 Stunden ohne
  Anfrage und spätestens 12 Stunden nach der Anmeldung, mit „Eingeloggt bleiben“ nach 14 Tagen
  ohne Anfrage und spätestens 30 Tage nach der Anmeldung. Bisher blieb eine benutzte Sitzung
  unbegrenzt gültig. Das Cookie läuft mit derselben Frist ab; die Anmeldeseite nennt den Grund
  und öffnet danach wieder die zuletzt angeforderte Seite.
- Nach einer Passwortänderung im Profil oder in der Benutzerverwaltung enden alle anderen
  Sitzungen des Kontos mit ihrer nächsten Anfrage. Die ändernde Sitzung bleibt unter einer neuen
  Sitzungskennung angemeldet; ihre offenen Fenster arbeiten weiter.
- Abmelden löscht alle Sitzungsdaten und vergibt eine neue Sitzungskennung. Unbekannte
  Sitzungskennungen aus Cookies werden nicht übernommen.
- Die Sitzung enthält nur noch Benutzer, gewählten Mandanten und Sprache. Kontodaten und der
  Passwort-Hash liegen nicht mehr in den Sitzungsdateien, nur ein Fingerabdruck des Hashes.
- Fehlgeschlagene und begrenzte Anmeldungen werden im PHP-Fehlerprotokoll mit Benutzer-ID
  (oder „unknown account“) und Adresse vermerkt, ohne Anmeldename, Passwort, Token oder
  Sitzungskennung; eine Begrenzung wird einmal vermerkt, nicht bei jeder abgewiesenen
  Anfrage. Die Anmeldehistorie kürzt IPv6-Adressen jetzt ebenfalls (auf /48).
- Datenexport (Administration → Export, CSV und SQL): Zugangsgeheimnisse verlassen den Server
  nicht mehr. Ausgenommen sind die SMTP-Passwörter des Shops (auch verschlüsselt), das
  Geheimnis, mit dem die Abmeldelinks einer E-Mail-Adresse gebildet werden, sowie die Tokens
  öffentlicher Angebotsrückmeldungen und Bestellungen. Bisher konnte, wer eine Exportdatei
  erhielt, damit Abmeldelinks fälschen oder Rückmeldungen im Namen des Kunden abgeben. Die
  Liste der ausgenommenen Spalten ist zentral; ein Test meldet jede neue Spalte mit
  Passwort-, Token- oder Schlüsselnamen in exportierten Tabellen.
- eBay-Konten: Das Speichern einer Einstellung in der Kontenliste gab bisher den vollständigen
  Datensatz zurück, einschließlich API-Token, SFTP-Zugangsdaten und Anwendungsschlüsseln, und
  übernahm weitere Spalten aus der Anfrage (z. B. Upload-Server oder Token). Jetzt werden nur
  die sichtbaren Einstellungen gespeichert und zurückgegeben (eBay-Nutzer-ID, Sprache,
  Maßsystem, Richtlinien); fremde oder unbekannte Konten antworten mit „nicht verfügbar“.
  Die eBay-Nutzer-ID benennt die Exportdateien und darf daher keine Schräg- oder
  Steuerzeichen enthalten (höchstens 64 Zeichen); vorhandene IDs bleiben unverändert.
  Ebenso für die alten Shop-Konten (Tabelle `shopaccount` aus Installationen vor 1.1.1):
  Zugangsschlüssel und Datenbankpasswort werden nicht mehr an den Browser gesendet.
- Passwörter erscheinen nicht in Stacktraces des Fehlerprotokolls, auch wenn PHP
  Funktionsargumente protokolliert (`zend.exception_ignore_args = Off`). Der Installer
  entfernt die Datenbankzugangsdaten nach dem Schreiben von `configs/database.ini` aus seiner
  PHP-Sitzung.
- eBay-Upload (SFTP): Der Upload sendete das im Klartext gespeicherte Passwort an jeden
  Server, ohne dessen Schlüssel zu prüfen. Jetzt muss ein Administrator den Schlüssel des
  Upload-Servers einmal bestätigen (*eBay → Konten → Upload-Server → Einrichten*: Server,
  Port, Benutzername, Passwort speichern, angezeigten Fingerabdruck mit den Angaben des
  Anbieters vergleichen, „Diesem Schlüssel vertrauen“). Jeder Upload prüft den Schlüssel vor
  der Anmeldung; bei fehlendem, unbestätigtem oder geändertem Schlüssel werden keine
  Zugangsdaten gesendet. Server in privaten Netzen nur nach Freigabe in `configs/mail.ini`.
  Die SFTP-Verbindung nutzt phpseclib 3.0.59 (neue Laufzeitabhängigkeit in `vendor/` des
  Installationspakets; frühere 3.0.x-Versionen haben veröffentlichte Sicherheitshinweise).
  Ein Server, der die Verbindung annimmt und nicht antwortet, hält den Upload nur noch etwa
  30 Sekunden auf.
- eBay-Zugangsdaten (SFTP-Passwort, eBay-Token, Zertifikats-ID) werden nur noch verschlüsselt
  gespeichert, mit dem vorhandenen Installationsschlüssel `configs/mail-credentials.key`
  (eigener Verwendungszweck, gebunden an Mandant, Konto und beim SFTP-Passwort an Server,
  Port und Benutzer). Ein Klartextwert wird nie mehr verwendet. Das Passwort ist nur noch für
  Administratoren und nur schreibend zugänglich; der Upload-Link der Übersicht verlangt
  POST mit CSRF-Token und erscheint erst, wenn der Server bereit ist. Siehe
  [eBay-Zugangsdaten](docs/ebay-credentials.md).
- KI-Hinweise (E4.1): Gesendet wird nur mit dem verschlüsselt gespeicherten eigenen Schlüssel des
  Unternehmens (E4.1a); der Worker liest keinen Schlüssel aus Dateien, Variablen
  (`DEWAWI_MAIL_AI_KEY_FILE`, `ANTHROPIC_*`) oder `configs/mail.ini`; Anfragen
  nur durch den Worker, nie aus Webanfragen, nur an `api.anthropic.com` mit geprüftem Zertifikat,
  ohne Proxy und Weiterleitungen. Nachrichtentext gilt als nicht vertrauenswürdig; Antworten
  werden nur in der festen Form übernommen. Nachrichten mit erkennbaren Zugangsdaten werden nicht
  übermittelt. Ergebnisse sehen nur aktuelle Mitglieder; Prüfungen nur per POST mit CSRF-Token
  durch Mitglieder mit Bearbeitungsrecht. Modus, Mitgliedschaft, Ordner, Nachrichtenstand und
  Zugang des Unternehmens werden vor dem Senden und vor dem Übernehmen eines Ergebnisses erneut
  geprüft; ein Kontowechsel schaltet die KI-Hinweise des Postfachs aus.
- Eigener KI-Zugang (E4.1a): Der Schlüssel eines Unternehmens wird mit dem Installationsschlüssel
  verschlüsselt, an Unternehmen und Zweck gebunden und erscheint weder in Seiten, Ausgaben,
  Protokollen noch Exporten. Einrichtung nur durch aktive Administratoren im eigenen Unternehmen
  (Prüfung in der Datenbank, nicht nach einem Mandantenwechsel), nur per POST mit CSRF-Token und
  Revisionsprüfung gegen veraltete Formulare. Abschalten, Entfernen und Schlüsselwechsel verwerfen
  wartende und laufende Prüfungen; der Worker prüft Zugang und Schlüssel vor dem Senden und vor dem
  Übernehmen erneut. `enabled = 0` und eine unlesbare `configs/mail.ini` halten alle Übertragungen an.
- Bestandsprüfung (E4.1b): Start und Abbruch nur per POST mit CSRF-Token durch Mitglieder mit
  Bearbeitungsrecht (im persönlichen Postfach nur durch den Eigentümer), nur im einzelnen
  Posteingang (keine Unterordner, nicht unter „Alle Posteingänge“). Der Start ist an die angezeigte Auswahl gebunden
  (Prüfsumme über Mandant, Benutzer, Postfach, Filter, Anzahl und die geordneten übernommenen
  Nachrichten); der Server prüft Rechte und Auswahl beim Start erneut und reiht genau diese
  Nachrichten ein. Jede Abweichung, auch eine gleich große andere Auswahl, startet nichts und zeigt
  die aktuelle Auswahl; ein ungültiger Filter wird abgelehnt. Doppelklicks, ein zweiter Bearbeiter
  und gleichzeitige Starts reihen nie mehr als angezeigt und jede Nachricht einmal ein. Der Webaufruf sendet nichts; der Worker prüft Zugang,
  Modus, Ordner, Serverstand, Recht des Startenden und den Abbruch vor dem Senden und vor dem
  Übernehmen erneut. Abschalten, Schlüsselwechsel und Rechteentzug beenden den Rest endgültig.
  Entzug des Bearbeitungsrechts, Entfernen aus dem Postfach sowie Deaktivieren, Löschen oder
  Wechsel des Heimatmandanten in der Benutzerverwaltung beenden die Bestandsprüfungen des
  Betroffenen in derselben Transaktion (auch beim Teilspeichern); ein gleichzeitiger Start wartet
  und wird abgelehnt. Auch eine bereits laufende Prüfung wird verworfen, sodass eine verspätete
  Antwort selbst nach sofortiger Wiedererteilung der Rechte nicht übernommen wird; einzeln
  angeforderte Prüfungen und Prüfungen anderer Bearbeiter bleiben.
- E-Mails schreiben (E3): Senderecht für gemeinsame Postfächer getrennt vom Lese- und
  Bearbeitungsrecht, standardmäßig aus, nur ausdrücklich und protokolliert (Selbstfreigabe
  eines Administrators mit Bestätigung); persönliches Senden nur mit dem Recht „E-Mails
  senden“ und eigenem Profilkonto; eine gemeinsame Adresse im Profil ist ein anzuzeigender
  Konflikt, kein Weg am Senderecht vorbei. Rechte werden unmittelbar vor der Übergabe an den
  Mailserver erneut geprüft; Änderungen nur per POST mit CSRF-Token. SMTP-Passwörter eigener
  Postfachkonten nur verschlüsselt und an Server, Port, Transport und Konto gebunden; eine
  Änderung des Mandantenkontos verlangt eine neue Freigabe. Sperrliste in An, CC und BCC
  unmittelbar vor der Übergabe. Eine neue Nachricht, die vor dem ersten Speichern gesendet wird,
  nennt ihren Schreibvorgang mit einer Kennung je Editor (an Mandant und Verfasser gebunden):
  Wiederholte, parallele oder nach verlorener Antwort erneute Anfragen ergeben einen Entwurf und
  höchstens eine Übergabe; ohne Kennung oder mit abweichendem Inhalt nach dem Versand wird nur
  gespeichert, nicht gesendet. Nach einer Teilannahme steht jede abgelehnte Adresse im neuen
  Entwurf wieder in ihrem Feld (An, CC, BCC); eine BCC-Adresse wird nie sichtbar. Weitere
  persönliche Absender richtet nur ihr Inhaber ein (Recht zur Postfacheinrichtung), nie mit dem
  Mandantenkonto und nie mit der Adresse eines anderen Postfachs; ihr Passwort ist an Postfach
  und Endpunkt gebunden. Ein Fehler des gewählten Absenders (Passwort, Rechte, Entfernung,
  Adresskonflikt mit einem gemeinsamen Postfach) stoppt den Versand; nie wird ein anderer
  Absender verwendet. Einzelkorrespondenz (Zweck `correspondence`, nur mit dem
  reservierten Versuch des eigenen Entwurfs) geht an Adressen mit reiner Werbesperre (manuell,
  Abmeldung) mit dem Hinweis „Für diese Adresse ist Werbung gesperrt.“ im Editor; Kampagnen
  bleiben gesperrt. Zustellfehler, Beschwerden, unklare Gründe und Prüffehler verhindern die
  ganze Nachricht; eine spätere Abmeldung schwächt sie nicht ab. Nachrichten aus dem Mailmodul
  lassen sich nicht über *Kontakte → Nachrichten* erneut senden.
  Keine Kopfzeilen-Injektion, In-Reply-To/References nur aus geprüften Kennungen, BCC und die
  interne Nachrichtenkennung nie in der Nachricht. Entwürfe, Anhänge und gesendete Kopien
  liegen privat unter `files/mail/` und sind nur für den Verfasser abrufbar; Export und
  Kontakt-Nachrichten zeigen keine Inhalte aus dem Mailmodul.
- Website-Adressen: Ob eine Website die Adresse der Verwaltung selbst belegen würde, wurde nur am
  Host-Header der speichernden Anfrage geprüft, den ein Client frei wählt; weitergeleitete Header
  (`X-Forwarded-Host`, `Forwarded`) gelten weiterhin nie als Systemadresse. Die Adressen der Verwaltung
  nennt jetzt der Betreiber in `configs/site.ini` (Vorlage `configs/site.sample.ini`); ohne diese
  Datei aktiviert oder ändert nur der Betreiber der Installation Website-Adressen. Gleichzeitiges
  Aktivieren und Ändern einer Adresse wird unter einer Sperre gegen den aktuellen Stand geprüft;
  zuvor konnten zwei aktive Websites dieselbe Adresse erhalten. Siehe
  [Website-Adressen](docs/site-domain-verification.md).
- Betreiber der Installation und Mandanten-Administratoren getrennt: Updates und
  Datenbankmigrationen, die Dateiablage aller Mandanten, die Serverinformationen, die globale
  Modultabelle, Anlegen, Kopieren und Löschen von Mandanten sowie die Auswahl jedes Mandanten stehen
  nur dem Betreiber zu und werden auf dem Server geprüft. Bisher konnte jeder Administrator jeden
  Mandanten auswählen und verwalten und die Dateiablage aller Mandanten einsehen und kopieren.
  Administratoren eines Mandanten verwalten ihren Mandanten und dessen Untermandanten; einen
  übergeordneten Mandanten, den sie für geteilte Daten auswählen, nutzen sie mit ihren
  Benutzerrechten. Betreiberkonten öffnet, ändert oder löscht nur ein Betreiber, der letzte aktive
  Betreiber kann nicht deaktiviert werden. Die Serverinformationen zeigen keine Umgebungsvariablen und
  Anfrage-Header mehr. Betreiber werden ausdrücklich bestimmt: bei Neuinstallationen das vom
  Installationsprogramm eingerichtete Konto, bei bestehenden Installationen legt der Serverbetreiber sie
  nach dem Update fest; kein Administrator wird automatisch Betreiber. Siehe
  [Betreiber und Mandanten-Administratoren](docs/operators.md).
- Mandantenhierarchie mit höchstens zwei Ebenen: Ein Mandanten-Administrator, der einen Untermandanten
  seines Mandanten auswählt, sieht und ändert in der Mandantenverwaltung nur noch diesen Untermandanten,
  nicht dessen eigene Untermandanten aus älteren, tieferen Zuordnungen, die er nicht verwaltet. Der
  Betreiber ordnet einen Mandanten nur einem bestehenden Hauptmandanten unter, gewählt nach Name statt
  Nummer; ein Mandant mit eigenen Untermandanten bleibt Hauptmandant. Zuordnungen zu sich selbst, zu
  gelöschten oder fehlenden Mandanten und Schleifen lehnt der Server ab. Bestehende tiefere Zuordnungen
  bleiben unverändert und bearbeitbar, gewähren aber keine zusätzlichen Rechte: Benutzer eines
  Untermandanten zweiter Stufe können dessen übergeordneten Mandanten nicht mehr auswählen und damit nicht
  mehr die Daten erreichen, die dieser von seinem eigenen übergeordneten Mandanten teilt. Der Betreiber
  korrigiert solche Zuordnungen durch die Wahl eines Hauptmandanten (siehe
  [Mandantenhierarchie](docs/operators.md#tenant-hierarchy)).
- Grundlage der Vorschau unveröffentlichter Seiten auf der Adresse der Website: ein versiegelter,
  höchstens eine Stunde gültiger Nachweis für genau eine Seite einer Website, der bei jedem Aufruf
  erneut geprüft wird (Aussteller verwaltet den Mandanten weiterhin, Seite und Website bestehen), nie
  in einer Adresse steht und nicht zwischengespeichert oder indexiert wird. Noch nicht aktive Websites
  werden dafür nur unter ihrem Vorschaupfad aufgelöst und nur, wenn `configs/site.ini` die Verwaltung
  nennt. Die Vorschau selbst folgt mit den Entwürfen; siehe
  [CMS-Vorschau](docs/cms-drafts.md#preview).

### Fehlerbehebungen

- Datenexport (Administration → Export, CSV und SQL): Bei großen Datenbeständen brach der Export ab
  (Speichergrenze von PHP überschritten, z. B. bei rund 100.000 E-Mail-Nachrichten), hinterließ einzelne
  Tabellendateien in der Exportliste und erzeugte keine ZIP-Datei. Der Export liest jetzt blockweise, schreibt
  die ZIP-Datei fortlaufend (ZIP64 für Dateien über 4 GB) und arbeitet in kurzen Schritten, die die geöffnete
  Exportseite selbst fortsetzt, mit Statusanzeige; der Speicherbedarf hängt nicht mehr von der Datenmenge ab.
  Jeder Export hat einen eigenen verborgenen Arbeitsbereich, unvollständige Dateien erscheinen nicht mehr in der
  Liste, und erst die geprüfte ZIP-Datei wird ohne Überschreiben veröffentlicht. Formate, Tabellen, Spalten und
  Ausschlüsse bleiben unverändert. Siehe [CSV- und SQL-Export](docs/export-database.md).
- Onlineshop: Das Bestellformular (`/checkout`) brach für Besucher ohne Anmeldung mit einem
  Serverfehler ab, weil die Zahlungs- und Versandeinstellungen Mandant und Benutzer der Verwaltung
  voraussetzten (seit 1.1.9). Der Checkout liest sie jetzt allein aus der Website; die Verwaltung dieser
  Einstellungen bleibt Administratoren vorbehalten.
- Onlineshop: Ohne eingerichtete Zahlungsarten oder Versandkosten nannten Bestellformular, Bestätigung,
  Bestell-E-Mail und Bestellansicht interne Begriffe („Legacy-Zahlungsabwicklung“, „historische Bestellung“).
  Sie sagen jetzt, dass die Zahlung nach Prüfung abgestimmt wird und die Versandkosten noch nicht bekannt sind.
- Unterlagen: Der Ordnerimport meldete bei einem nicht beschreibbaren Speicher jede Datei als
  „nicht gespeichert (Fehler beim Ablegen)“, zählte sie dennoch als „bearbeitet“, legte die Ordner
  trotzdem leer an und bot keinen erneuten Versuch an. Ordner entstehen jetzt nur zusammen mit ihrer
  ersten gespeicherten Datei; ein Fehler aller Dateien (Speicher, Datenbank, Berechtigung,
  Zielordner) hält den Import mit einer verständlichen Meldung und einer Referenz an; die
  Zusammenfassung zählt jede Datei genau einmal („0 gespeichert · 37 fehlgeschlagen · …“);
  „Fehlgeschlagene erneut versuchen“ prüft zuerst, was schon gespeichert ist; „Nur Probleme“ filtert
  die Liste; Ordnerbaum und Liste werden danach ohne Neuladen aktualisiert. Das Fehlerprotokoll nennt
  Referenz, Schritt und Fehlerklasse, aber keine Dateinamen, Pfade oder Inhalte.
- Antwortvorschläge: Ein Betrag mit schmalem oder Ziffern-Leerzeichen („1 500 €“) in einer
  Firmenunterlage ließ den KI-Worker endlos laufen; Beträge werden jetzt in einem Durchgang in jeder
  Schreibweise entfernt, auch zwei direkt aufeinanderfolgende („EUR 1.500,00 EUR 1.500,00“).
- Benutzerverwaltung: Ein Benutzername ließ sich ein zweites Mal vergeben; die Anmeldung fand dann
  nur eines der Konten. Ein Name, den bereits ein anderes Konto trägt (auch in anderer
  Schreibweise), wird jetzt mit einer Meldung abgelehnt, ohne etwas zu ändern – auch wenn zwei
  Administratoren zwei Konten gleichzeitig auf denselben Namen ändern (die zweite Speicherung wartet
  auf die erste und wird dann abgelehnt). Bereits doppelt vorhandene Namen bleiben unverändert
  speicherbar.
- Benutzerverwaltung: Das vollständige Speichern eines Benutzers schlug fehl, weil das Formular ein
  Feld „Sprache“ ohne gespeicherten Wert enthielt. Das Feld entfällt; die Sprache wählt wie bisher
  jeder in der Kopfzeile für seine Sitzung. Das Feld „Heimatmandant“ war leer und unbeschriftet.
  Es bietet jetzt die Mandanten an, die der Administrator verwenden darf, mit dem aktuellen
  vorausgewählt; ungültige oder nicht erlaubte Mandanten werden mit einer Meldung abgelehnt, ohne
  etwas zu ändern. Ein Wechsel wurde zwar gespeichert, die Seite meldete danach aber einen Fehler.
  Jetzt führt er ohne Rückfrage zur Benutzerliste des bisherigen Mandanten zurück, die den neuen
  Mandanten nennt. Der angemeldete Mandant bleibt, und die Bearbeitungssperre wird aufgehoben. Die
  Benutzerrechte gehen mit, damit der neue Mandant sie verwaltet; Postfachmitgliedschaften bleiben
  beim bisherigen Mandanten, geben dort aber keinen Zugriff. Die Bearbeitungsseite zeigt Meldungen wie „Änderungen gespeichert“
  jetzt an. Ein Administrator bleibt angemeldet, wenn er sein eigenes Passwort beim vollständigen
  Speichern ändert.
- E-Mail: Posteingang, Postfächer und E-Mail schreiben zeigten in der Anwendung weder Hauptmenü
  noch Benutzerleiste; sie erscheinen jetzt wie auf allen anderen Seiten.
- E-Mail: Eine HTML-Nachricht mit eingebettetem Bild (`multipart/related; type="text/html"`, wie
  sie PHPMailer und viele Programme senden) wurde als MIME-Rohtext mit Grenzen, Kopfzeilen und
  Base64 angezeigt und zitiert, das Bild fehlte in der Anhangliste. Der Haupttyp wird jetzt
  getrennt von den Parametern gelesen. Bereits importierte Nachrichten dieser Art werden aus dem
  geprüften Original angezeigt, beantwortet und weitergeleitet, ohne gespeicherte Werte zu
  ändern; ohne lesbares Original erscheint die Textalternative. Ihre Anhänge werden über Größe
  und Prüfsumme im Original gefunden und bleiben herunterlad- und weiterleitbar.
- E-Mail schreiben: Konnte die Nachricht vor dem Versand nicht unter `files/mail` gespeichert
  werden (Rechte, Verknüpfung, Speicherplatz), hieß es irreführend „Versandkontext nicht
  prüfbar“. Jetzt erscheint „Die Nachricht konnte vor dem Versand nicht gespeichert werden“;
  wie bisher wird nichts übergeben und der Entwurf bleibt bearbeitbar. Die Ergebnisanzeige ordnet
  Status, Hinweis und „Entwurf bearbeiten“ untereinander an; auf schmalen Bildschirmen brachen
  sie zuvor zeichenweise um.
- Posteingang: Nach „Speichern und verbinden“ in der Postfacheinrichtung warnte der Browser
  unnötig vor dem Verlassen der Seite; zudem wurde jedes geänderte Feld einzeln im
  Hintergrund an eine nicht vorgesehene Adresse gesendet. Das Formular wird jetzt nur über
  die Schaltfläche gespeichert; ungespeicherte Eingaben bleiben beim Verlassen geschützt.
- Update: Konnte die automatische Umstellung der eBay-Zugangsdaten in der Wartung nicht
  laufen (Schlüssel fehlt oder ist unbrauchbar, parallele Umstellung, Prüfung
  fehlgeschlagen), endete die Wartung trotzdem und die Werte blieben unbemerkt im
  Klartext. Die Umstellung ist jetzt Teil der Prüfung vor der Freigabe des Normalbetriebs
  (Datenbank- und gemeinsamer Update-Modus): Die Wartung bleibt aktiv, Update-Seite und
  Terminal nennen die Ursache; bewusst behaltene Werte (Konto ohne Mandant, abweichender
  oder zu langer Wert) erscheinen als offene Punkte, die die Freigabe ausdrücklich akzeptiert.
- SMTP-Passwort vor Migration 004: Speichern im Profil, in den Mandanteneinstellungen oder im
  Shop endete mit einer allgemeinen Fehlermeldung. Jetzt erklärt ein Hinweis, dass das
  Passwort erst nach dem ausstehenden Datenbank-Update gespeichert werden kann; das Feld zum
  Entfernen des Passworts erscheint dort nicht mehr.
- Kampagnenversand über das SMTP-Konto des Mandanten brach mit neuem Code auf dem Schema
  vor Migration 004 mit einem SQL-Fehler ab; das Konto gilt dort jetzt als „nicht
  verfügbar“, ohne das Klartext-Passwort zu verwenden.
- Übersetzungen: Die nicht mehr angezeigten Schlüssel `USERS_SMTP_AUTH`,
  `USERS_SMTP_SECURE` und `ADMIN_SMTP_PASSWORD_INFO` sind wieder im Katalog, wie es die
  Übersetzungsprüfung für ursprüngliche Schlüssel verlangt.
- Posteingang: Postfachpasswörter sind auf 725 Byte begrenzt – so lang, wie die verschlüsselte
  Form in die vorhandene Spalte passt. Längere Eingaben werden vor jedem Serverkontakt mit
  einem verständlichen Hinweis abgelehnt. Bisher wurden Passwörter bis 1024 Byte angenommen
  und an den Server gesendet, obwohl sie verschlüsselt ab 726 Byte nicht mehr in die Spalte
  passten. Keine Schemaänderung.
- Posteingang: Postfächer mit mehr als etwa 9.000 Nachrichten wurden nicht abgerufen. Die
  UID-Liste des Servers ließ sich ab dieser Größe nicht auswerten (Grenze des
  regulären Ausdrucks) und galt als leer; vorhandene Nachrichten wären dadurch als „auf dem
  Server gelöscht“ markiert worden. Die Liste wird jetzt ohne diese Grenze gelesen, eine
  unlesbare oder fehlende Antwort bricht den Abruf als Protokollfehler ab.
- Posteingang: Detailansicht und Anhangsdownload wurden vom CSRF-Schutz als verändernde
  GET-Aufrufe abgewiesen (HTTP 405); sie sind jetzt als lesende Routen freigegeben.
- Kampagnen: Das automatische Speichern meldet Erfolg und Eingabefehler wieder direkt am
  Feld statt „Status unbekannt“.
- Datei- und Medienmanager: Löschen über das Papierkorbsymbol und die Mehrfachauswahl wurde
  seit 1.1.8 mit HTTP 403 abgewiesen, weil die Manager dabei einen leeren Namen senden.
- Anmeldung: Eine Browserkennung mit mehr als 255 Zeichen oder mit Zeichen wie Emoji führte
  nach erfolgreicher Passwortprüfung zu einem Anwendungsfehler; sie wird jetzt gekürzt
  gespeichert.
- Anmeldeseite: Hinweise wie „Anmeldung fehlgeschlagen“ erscheinen im Anmeldefeld und
  überdecken die Eingabefelder nicht mehr.
- Ein ungültiges Sitzungscookie führte zu einer Fehlerseite; es erhält jetzt eine neue Sitzung.
- Posteingang: Das Postfachprotokoll verzeichnete Mitgliedschaftsänderungen auch ohne Wirkung
  (erneutes Hinzufügen, Entfernen eines Nichtmitglieds); jetzt nur wirksame Änderungen, in
  derselben Transaktion.
- Nachrichtenverlauf: Aufgaben, Vorgänge und andere Belege ohne Kunde zeigten keinen Verlauf;
  ein noch nicht gespeicherter Beleg zeigte dagegen Nachrichten anderer Belege desselben Kunden.
  Der Verlauf wird jetzt für jedes gespeicherte Objekt geladen und nie ohne Objektbezug.
- KI-Prüfung: Ein altes Formular konnte nach einem Fehlschlag oder einem Ergebnis derselben
  Sekunde eine weitere kostenpflichtige Prüfung auslösen, weil nur der Zeitpunkt des Ergebnisses
  verglichen wurde. Jede Anforderung (Liste, Nachricht und deren aktualisierter Teil) ist jetzt an
  den angezeigten Stand der Nachricht gebunden (Generation und Verarbeitungsstand) und wird unter
  einer Sperre der Nachricht entschieden: Doppelklick, zweiter Bearbeiter, zweite Verbindung und
  alte Formulare nach Ergebnis, Fehlschlag, Stopp oder inzwischen eingetroffenem Ergebnis lösen
  nichts aus; eine aktualisierte Ansicht kann genau eine neue Prüfung anfordern. Nur zum
  Verschieben oder bereits wartend angehakte Zeilen vergrößern die KI-Auswahl nicht und machen
  aus einer Einzelprüfung keine Sammelprüfung; „Alle Seiten“ gilt nur für das Verschieben.
- KI-Prüfung: Einzeln angeforderte Prüfungen (eine angehakte Nachricht, Nachrichtenseite,
  „Jetzt prüfen“) blieben nach Entfernen aus dem Postfach, Entzug von „Bearbeiten erlauben“,
  Deaktivierung, Löschung oder Wechsel des Heimatunternehmens offen und konnten nach sofortiger
  Rückgabe des Rechts doch gesendet werden. Sie enden jetzt mit den übrigen Prüfungen dieses
  Benutzers in derselben Transaktion; ein spätes Ergebnis wird verworfen, der Aufruf bleibt
  gezählt. Prüfungen anderer Bearbeiter und automatische Prüfungen von Neueingängen bleiben.
- KI-Bestandsprüfung: Eine später einzeln wiederholte Nachricht fiel aus dem Fortschritt heraus
  (aus „2 von 2 geprüft“ wurde „1 von 2“). Der Fortschritt behält jetzt das Ergebnis, das die
  Bestandsprüfung für sie hatte; die Einzelprüfung wird von deren Stopp nicht beendet und belebt
  sie nicht wieder. Früher abgelöste Nachrichten erscheinen als „nicht mehr zuzuordnen“.
- „Durchsicht abschließen“ war auch in einer gesuchten oder gefilterten Liste möglich und hätte
  dort nicht angezeigte Nachrichten als durchgesehen gelten lassen; jetzt nur in der ungefilterten
  Ansicht, die Seite verweist darauf.
- „Was ist offen?“ zählte Nachrichten mit gültigem Ergebnis, deren erneute Prüfung verworfen wurde,
  als ungeprüft; die Zahl entspricht jetzt dem Filter „Ungeprüft“.
- Posteingang: Die gemeinsame Leiste zählte nur zur KI-Prüfung angehakte Zeilen als zu verschieben.
  Sie zeigt die zu verschiebende Anzahl jetzt getrennt vom KI-Zähler; ohne JavaScript wird ein
  Verschieben mit einer nicht verschiebbaren Zeile mit verständlichem Hinweis abgelehnt.
- Verschieben „Alle Seiten“: Die Auswahl war nur über Anzahl, größte Id, Summe und eine
  CRC32-Prüfsumme gebunden; vertauschte Nachrichten wie {12, 15, 19} und {13, 14, 19} blieben
  unbemerkt. Gebunden ist jetzt die vollständige, absteigend geordnete Id-Liste bis zur Grenze;
  jeder Tausch verschiebt nichts.
- Verschieben auf dem Mailserver: Berechtigung, MOVE-Fähigkeit, Ziel, Quelle und Schreibbarkeit
  wurden nur vor dem ersten Befehl geprüft. Vor jedem weiteren Befehl (je 200 Nachrichten) werden
  sie jetzt erneut geprüft, ebenso je Nachricht Ordner, UIDVALIDITY der erneuten Öffnung,
  gespeicherte UID, Serverstatus und eine spätere Wichtig-Markierung; was nicht passt, bleibt mit
  Grund liegen, nichts wird blind wiederholt.
- Verschieben: Drei oder mehr Ordner derselben Rolle boten wieder ein Ziel an; jetzt bietet jede
  Rolle mit mehr als einem Ordner keines an. Endete die Zeit während des Abgleichs, gingen bereits
  gefundene unklare Nachrichten verloren; sie werden jetzt gespeichert und der Rest im nächsten
  Lauf abgeglichen.
- Fehlerseiten: Abgelehnte Aufrufe behalten ihren Status – 403 bei fehlender Berechtigung, 405 bei
  einer unzulässigen Methode, 400 und 409 bei ungültiger Anfrage oder einem Konflikt, 404 für nicht
  vorhandene Seiten – statt als Anwendungsfehler (500) gemeldet zu werden. Benutzer sehen eine
  verständliche Meldung ohne technische Angaben, auch als JSON. Erwartete Ablehnungen werden als eine
  Zeile ohne Stacktrace und ohne Fehlertext protokolliert, echte Fehler weiterhin vollständig.

### SQL/Schema

- Migration `1.1.9-1.2.0/035-document-library.sql`: die Tabellen der Unterlagen heißen
  modulneutral `librarydocument`, `libraryversion`, `libraryfolder`, `libraryplace`,
  `librarypassage`, `librarylog`, `librarypackage`, `librarypackageitem` (vorher `mailknowledge*`);
  IDs, Spalten, Freigaben, Revisionen und Protokoll bleiben, Entwürfe behalten ihre gebundene
  Fassung. Neu: `librarycontent` (jeder Dateiinhalt einmal je Mandant; die Eindeutigkeit liegt jetzt
  am Inhalt statt an der Fassung), `librarydocument.record`/`recordid` (Datei, die nur zu einem
  Datensatz gehört) und `libraryuse` (Unterlagen, die ein Datensatz verwendet). Nur über den
  Terminalweg des Updates. `structure.sql` enthält denselben Endstand.
- Migration `1.1.9-1.2.0/001-mail-imap-sync.sql`: Berechtigungsspalte `permission.mail`,
  Verbindungs-, Abruf- und Zugangsdatenspalten in `mailbox`, Tabellen `mailfolder`,
  `mailskip`, `mailmessagesource`, `mailmessageuser`, `mailboxlog`, `mailworker`.
- Migration `1.1.9-1.2.0/002-mail-search-index.sql`: Volltextindex der Suche ohne die
  gespeicherten JSON-Adresslisten. Keine Datenänderung; `structure.sql` enthält denselben
  Endstand.
- Migration `1.1.9-1.2.0/003-smtp-credential-binding.sql`: Spalten `user.smtpbinding` und
  `config.smtpbinding` (Server und Konto, für die das SMTP-Passwort gespeichert wurde).
  Keine Datenänderung.
- Migration `1.1.9-1.2.0/004-smtp-credential-encryption.sql`: Spalten `user.smtpcredential`,
  `config.smtpcredential` und `shop.smtpcredential` für die verschlüsselten SMTP-Passwörter
  (`smtppass` entfällt damit als Längenbegrenzung). Keine Datenänderung; die Umstellung
  vorhandener Passwörter erfolgt getrennt durch den Betreiber.
- Migration `1.1.9-1.2.0/005-mail-sync-state.sql`: Spalten `mailfolder.uidnext` und
  `mailfolder.fullsync` (Abrufstand für den inkrementellen Abruf). Keine Datenänderung; der
  erste Lauf nach dem Update gleicht vollständig ab.
- Migration `1.1.9-1.2.0/006-mail-read-state.sql`: Spalten `mailmessageuser.serverstate`,
  `serverrevision`, `serverattempts` (noch zu übertragende bzw. abgelehnte
  Lesestatusänderungen persönlicher Postfächer) und `mailfolder.flagmodseq`, `flagsync`
  (letzter Abgleich der Gelesen-Kennzeichen). Keine Datenänderung; vorhandene Lesestatus
  erhalten keine ausstehende Änderung.
- Migration `1.1.9-1.2.0/007-mail-folders.sql`: Spalten in `mailfolder` für Ordnerliste und
  Abruf je Ordner (`pathdelimiter`, `role`, `specialuse`, `selectable`, `subscribed`,
  `syncenabled`, `syncrequested`, `syncstatus`, `nextattempt`, `failures`, `serverremoved`)
  und in `mailbox` (`foldersync`, `folderpending`). Datenänderung: vorhandene INBOX-Zeilen
  erhalten die Rolle `inbox`.
- Migration `1.1.9-1.2.0/008-ebay-credentials.sql`: Spalten `ebayaccount.ftpcredential`,
  `tokencredential`, `certcredential` (verschlüsselte eBay-Zugangsdaten) und `ftphostkey`
  (bestätigter Serverschlüssel). Keine Datenänderung; vorhandene Klartextwerte stellt die
  Updatewartung oder der Betreiber um (`application/cli/ebay-credentials.php`).
- Migration `1.1.9-1.2.0/009-mail-content-index.sql`: Index `mailmessage.mailbox_content`
  (Mandant, Postfach, SHA-256 des Originals). Der Abruf vergleicht jede neue Serverkopie damit
  nur mit den Nachrichten ihres Postfachs statt die ganze Tabelle aller Mandanten zu lesen.
  Keine Datenänderung.
- Migration `1.1.9-1.2.0/011-mail-shared-work.sql` (hängt von 010 ab): Bearbeitungsstand
  `mailmessage.workstate`, `workuserid`, `workby`, `workchanged`, `workrevision` mit Index
  `mailbox_work`, Berechtigung `mailboxuser.canwork` und Eingangsgrenze neuer Anfragen
  `mailfolder.arrivaluid`/`arrivalsince`. Datenänderung: Die Eingangsgrenze wird nur für
  vollständig abgerufene Ordner gesetzt; vorhandene Nachrichten erhalten keinen Stand,
  vorhandene Mitglieder behalten nur das Leserecht.
- Migration `1.1.9-1.2.0/012-mail-search-pending.sql`: Index `mailmessage.search_pending`
  für Nachrichten ohne Suchtext. Keine Datenänderung.
- Migration `1.1.9-1.2.0/013-mail-message-links.sql` (hängt von 012 ab): Tabellen
  `mailmessagelink` (Zuordnung Nachricht → Kontakt oder Beleg, eindeutig je Ziel, Index für
  den Verlauf des Ziels) und `mailmessagelinklog` (Protokoll ohne Texte oder Adressen), Index
  `mailmessage.mailbox_inreplyto` für Unterhaltungen. Keine Datenänderung; vorhandene
  Nachrichten werden nicht nachträglich zugeordnet.
- Migration `1.1.9-1.2.0/014-mail-compose.sql` (hängt von 013 ab): Senderecht
  `mailboxuser.cansend` (Standard 0), Absender gemeinsamer Postfächer (`mailbox.sendmode`,
  `sendaddress`, `sendername`, `sendsignature`, eigenes SMTP-Konto mit verschlüsseltem
  Passwort `smtpcredential`, Freigabe `sendbinding`/`sendauthorized`/`sendauthorizedby`),
  Kopie in *Gesendet* (`mailbox.sentcopy`, Standard 0, `sentfolderid`) sowie die Tabellen
  `maildraft`, `maildraftfile`, `mailsend` (ein Versandversuch je Entwurfsfassung, eindeutig)
  und `mailsendlink`. Keine Datenänderung: vorhandene Mitglieder erhalten kein Senderecht,
  Postfächer keinen Absender, es entstehen keine Aufträge.
- Migration `1.1.9-1.2.0/015-email-message-text.sql` (hängt von 014 ab): `emailmessage.recipient`,
  `cc`, `bcc` und `subject` als `text`, die gespeicherten Texte (`sender`, `recipient`, `cc`,
  `bcc`, `replyto`, `subject`, `body`) in utf8mb4 mit fester Sortierung `utf8mb4_general_ci`
  (unabhängig von der Voreinstellung des Datenbankservers). Werte bleiben unverändert. Die
  Tabelle wird einmal neu aufgebaut (200.000 Nachrichten mit je 2,3 KB Text: 11 s im Test); während dessen
  warten Schreibzugriffe auf gesendete Nachrichten. Die Baseline-Prüfung 1.1.8 akzeptiert genau
  diese Definition (enge Kompatibilitätsregel, siehe `tools/migrations/README.md`).
- Migration `1.1.9-1.2.0/016-mail-draft-token.sql` (hängt von 015 ab): `maildraft.token` mit
  eindeutigem Schlüssel `user_token` (Mandant, Verfasser, Kennung) für den einmaligen Versand neuer
  Nachrichten vor dem ersten Speichern. Vorhandene Entwürfe behalten NULL; keine Datenänderung.
- Migration `1.1.9-1.2.0/017-mail-sent-copy-binding.sql` (hängt von 016 ab):
  `mailsend.copybinding`, das beim Versand geplante Konto einer Kopie in *Gesendet*; ältere
  Aufträge werden nie in ein geändertes Konto geschrieben. Vorhandene Versuche behalten NULL und
  werden nicht mehr abgelegt; keine Datenänderung.
- Migration `1.1.9-1.2.0/018-mail-ai-hints.sql` (hängt von 017 ab): `mailbox.aimode` (für alle
  Postfächer `off`), `mailai` (Auftrag und Ergebnis je Nachricht, mit ihr gelöscht) und
  `mailaiusage` (Aufrufe, Fehler und Token je Mandant und Tag). Keine Datenänderung, keine Aufträge.
- Migration `1.1.9-1.2.0/019-mail-ai-access.sql` (hängt von 018 ab): `mailaiaccess` (eigener
  KI-Zugang je Unternehmen: eingeschaltet, Tageslimit, verschlüsselter Schlüssel, Revision,
  letzter Verbindungstest) und `mailaiaccesslog` (Änderungen ohne Werte). Beide leer; keine
  Datenänderung, bestehende Freigaben bleiben unverändert.
- Migration `1.1.9-1.2.0/020-mail-ai-bulk.sql` (hängt von 019 ab): `mailaibulk` (gestartete
  Prüfungen vorhandener Nachrichten je Postfach: wer, wie viele, aktiv, beendet oder abgeschlossen)
  und `mailai.bulkid` mit Index und Fremdschlüssel. Leer; keine Datenänderung, nichts wird geprüft,
  bevor ein Mitglied startet.
- Migration `1.1.9-1.2.0/021-mail-triage.sql` (hängt von 020 ab): `mailmessage.bulkkind`,
  `bulkkey` (Kennzeichen von Massenmails, Index `bulk_pending`), `mark`, `markby`, `marked`
  (Markierung „wichtig“ oder „erledigt“) und `mailreview` (letzte abgeschlossene Durchsicht je
  Benutzer und Postfach). Keine Datenänderung; vorhandene Nachrichten ergänzt der Minuten-Worker
  schrittweise (höchstens 500 je Start).
- Migration `1.1.9-1.2.0/022-mail-move.sql` (hängt von 021 ab): `mailboxuser.canmove` (Recht zum
  Verschieben in gemeinsamen Postfächern, für alle bestehenden Mitglieder 0), `mailmove`
  (Verschiebeaufträge) und `mailmoveitem` (ihre Nachrichten mit Ausgangsort und Ergebnis). Leer;
  keine Datenänderung.
- Migration `1.1.9-1.2.0/023-mail-ai-failures.sql` (hängt von 022 ab): `mailai.detail` (Grund einer
  unverwendbaren Antwort) und `mailaifailure` (fehlgeschlagene Aufrufe je Mandant, Tag, Fehler und
  Grund). Leer; keine Datenänderung, keine Inhalte.
- Migration `1.1.9-1.2.0/024-mail-ai-repeat.sql` (hängt von 023 ab): `mailai.checked` (Zeitpunkt
  des gültigen KI-Ergebnisses, bleibt bei erneuter Prüfung bis zu deren Erfolg erhalten). Bestehende
  Ergebnisse (`state = 'done'`) übernehmen ihren Abschlusszeitpunkt; sonst keine Datenänderung.
- Migration `1.1.9-1.2.0/025-mail-ai-bulk-state.sql` (hängt von 024 ab): `mailai.bulkstate` (Stand
  einer Nachricht in ihrer Bestandsprüfung, als eine spätere Anforderung sie übernahm). Bestehende
  Einträge bleiben leer; keine Datenänderung.
- Migration `1.1.9-1.2.0/026-mail-ai-omitted.sql` (hängt von 025 ab): `mailai.omitted` (Teile eines
  KI-Hinweises, die nicht sicher übernommen wurden: `summary`, `nextstep`, `deadline`). Bestehende Einträge
  bleiben leer; keine Datenänderung.
- Migration `1.1.9-1.2.0/027-mail-follow-up.sql` (hängt von 026 ab): `mailai.duedate` (Tag einer
  eindeutigen KI-Frist) und die Tabellen `mailfollow` (Vorgang je Nachricht und private
  Erinnerungen) und `mailfollowlog` (Verlauf, nur feste Codes und Tage), beide mit ihrer Nachricht
  gelöscht. Bestehende Einträge bleiben leer; keine Datenänderung.
- Migration `1.1.9-1.2.0/028-mail-reply-suggestion.sql` (hängt von 027 ab): Tabellen
  `mailguideline` (Versionen der Antwortleitlinien je Unternehmen) und `mailsuggest`
  (angefragte Antwortvorschläge je Nachricht und Person, mit ihrer Nachricht gelöscht). Keine
  Datenänderung.
- Migration `1.1.9-1.2.0/029-mail-suggest-instruction.sql` (hängt von 028 ab):
  `mailsuggest.instruction` (optionaler Hinweis der Person für einen Antwortvorschlag). Bestehende
  Vorschläge bleiben ohne Hinweis; keine Datenänderung.
- Migration `1.1.9-1.2.0/030-mail-suggest-basis.sql` (hängt von 029 ab): `mailsuggest.basis`
  (SHA-256 des Verlaufs, aus dem ein Vorschlag geschrieben wurde; Vergleich nach Inhalt). Vorher
  geschriebene Vorschläge bleiben ohne Grundlage und gelten als „Grundlage geändert“ (neu anfordern);
  keine Datenänderung.
- Migration `1.1.9-1.2.0/031-mail-knowledge.sql` (hängt von 030 ab): Tabellen
  `mailattachmenttext` (lokal gelesener Anhangtext, mit dem Anhang gelöscht), `mailknowledge`,
  `mailknowledgefile`, `mailknowledgepassage`, `mailknowledgelog` (Firmenwissen je Unternehmen mit
  Fassungen, Freigaben und Protokoll), `mailaisource` (Freigabe geprüfter Anhänge für die KI) sowie
  die Spalten `mailsuggest.sources`, `mailsuggest.rights` und `maildraft.suggestsources`. Nichts wird
  freigegeben, keine Datenänderung; Vorschläge aus 030 behalten ihre Grundlage.
- Migration `1.1.9-1.2.0/032-mail-documents.sql` (hängt von 031 ab): Tabellen
  `mailknowledgefolder` und `mailknowledgeplace` (Ordner und Ablageorte der Unterlagen), Angaben
  (`manufacturer`, `model`, `itemnumber`, `doctype`, `unclear`) und eigene Freigaben (`readers`,
  `answers`, `external`, `send`) in `mailknowledge`, `mailknowledgefile.audience`/`external`
  dürfen leer sein (wie der Ordner), neu `mailknowledgefile.send` sowie Dokument und Ordner in
  `mailknowledgelog`. Datenänderung: vorhandene Dokumente erhalten `readers = 'email'`, also genau
  ihre bisherige Reichweite (alle mit E-Mail-Zugang); Freigaben, Revisionen und Protokoll bleiben,
  kein Ordner wird angelegt, kein Recht erteilt.
- Migration `1.1.9-1.2.0/033-mail-document-packages.sql` (hängt von 032 ab): leere Tabellen
  `mailknowledgepackage` und `mailknowledgepackageitem` (Dateipakete) mit mandantengebundenen
  Fremdschlüsseln; keine Datenänderung, läuft über den Browserweg der Aktualisierung.
- Migration `1.1.9-1.2.0/034-mail-draft-documents.sql` (hängt von 033 ab): neue Spalten
  `maildraftfile.knowledgefileid` und `knowledgerevision` (Unterlage als Verweis im Entwurf) mit
  Fremdschlüssel auf `mailknowledgefile`; vorhandene Entwurfsanlagen bleiben unverändert, keine
  Datenänderung. Ändert eine bestehende Tabelle, läuft daher über den Terminalweg.
- `1.1.9-1.2.0/036-user-operator.sql`: neue Spalte `user.operator` als Kopie der
  Administratorkennung. Die Anwendung liest sie nicht; Migration 038 entfernt sie wieder.
- `1.1.9-1.2.0/038-user-system-operator.sql` (hängt von 037 ab): entfernt `user.operator` und legt in
  derselben Anweisung `user.systemoperator` (`tinyint(1) NOT NULL DEFAULT 0`, Betreiber der
  Installation) an, für jedes Konto 0. Vor 038 ist niemand Betreiber, aktive Administratoren dürfen
  wie in 1.1.9 das Update ausführen; die von 036 kopierten Kennungen gewähren nie Betreiberrechte.
  Läuft über den Terminalweg des Updates.
- `1.1.9-1.2.0/037-page-drafts.sql` (hängt von 036 ab): neue Tabellen `pagedraft` und
  `pagedraftblock` (Entwurf einer Website-Seite und ihrer Blöcke) mit Fremdschlüsseln
  (`RESTRICT`); keine Datenänderung, läuft über den Browserweg der Aktualisierung. Sind die Tabellen
  ohne Eintrag von 037 bereits ganz oder teilweise vorhanden, bricht die Aktualisierung vor der ersten
  Änderung als unklarer Zustand ab und trägt nichts ein.

### Upgrade-Hinweise

- Die Vorschau von Website-Seiten belegt den Pfad `_preview`. Seitenadressen können ihn nicht annehmen;
  eine früher von Hand angelegte Weiterleitung mit dieser Quelle wäre danach nicht mehr erreichbar. Vor dem
  Update rein lesend prüfen:
  `SELECT id, shopid, clientid, path FROM slugredirect WHERE deleted = 0 AND (path = '_preview' OR path LIKE '\_preview/%');`
  Einen Treffer vor dem Update auf eine andere Quelle umstellen; es wird nichts automatisch geändert.
- Websites mit eigenem Theme (`css/themes/<name>.css`) oder eigenen Vorlagen, die Bootstrap-4-Klassen
  oder -Attribute verwenden (`data-toggle`, `sr-only`, `ml-*`/`mr-*`, `jumbotron`, `btn-block`,
  `form-group`), auf Bootstrap 5 umstellen (`data-bs-*`, `visually-hidden`, `ms-*`/`me-*`, `w-100`,
  `mb-3`). Der Webserver muss `library/Bootstrap/` wie `library/jQuery/` ausliefern; ein CDN wird
  nicht mehr benötigt. Vollständige Zuordnung und Hinweise zu jQuery 4 siehe
  [Website-Themes](docs/site-themes.md#upgrading-own-themes-and-templates-from-bootstrap-4).
- Migration 035 (Unterlagen unter neuen Tabellennamen) läuft über den Terminalweg des Updates; eigene
  Auswertungen oder Sicherungsskripte, die `mailknowledge*` nennen, auf `library*` umstellen.
- Worker-Updatemodus: Das Datenbankkonto des Workers braucht für das Upgrade auf 1.2.0 SELECT, INSERT,
  UPDATE, CREATE, DROP und ALTER auf der DEWAWI-Datenbank (DROP ist neu, weil 035 Tabellen umbenennt)
  sowie global `READ_ONLY ADMIN` (vor MariaDB 10.11 genügt `SUPER`). Fehlende Rechte nennt die
  Update-Seite vor der Freigabe; nach dem Erteilen den Plan erneut freigeben.
- Dateiablage der Unterlagen: nach dem Update unter *Einstellungen › System › Dateiablage* den
  Schutz prüfen (Webserver ohne `.htaccess`-Unterstützung brauchen die Regeln aus
  [Dateiablage](docs/documents.md#file-storage-fileslibrary)), dann je Mandant „In die Ablage
  übernehmen“. Bis dahin bleibt alles am bisherigen Ort. Keine SQL-Migration. Sicherungen enthalten
  `files/library/` mit `files/`.
- Unterlagen vor dem Datenbank-Update: Solange Migration `1.1.9-1.2.0/035-document-library.sql` nicht
  ausgeführt ist, melden die Unterlagen *Die Unterlagen stehen nach dem ausstehenden Datenbank-Update
  zur Verfügung* (HTTP 503) statt eines Fehlers; der Systembetreiber erhält einen Link zu den Updates.
  Die Anfrage selbst migriert nichts.
- Migrationen über Administration → System → Updates (M1/M2G) ausführen.
- Ein Plan mit einer der Migrationen `1.1.9-1.2.0/023`, `024`, `027`, `028`, `031`, `032` oder `034`
  (KI-Hinweise, Wiedervorlage, Antwortvorschläge, Firmenwissen, Unterlagen, Unterlagen im Entwurf) läuft über den Terminalweg: den nach der Freigabe
  angezeigten Befehl (`tools/update-hosting.php … --command=execute --request=<id>`) einmal als
  Benutzer des Webservers ausführen. Wiederholen nur, wenn der Start vor seiner Annahme endete (nichts ausgeführt); ein
  angenommener, aber fehlgeschlagener oder unterbrochener Lauf bleibt in Wartung und wird erst
  geprüft; siehe [Betrieb der KI-Hinweise](docs/mail-inbox.md#operation-of-the-ai-hints).
- Nach 032: Wer *Unterlagen* lesen oder verwalten soll, erhält das Recht unter *Benutzer bearbeiten*
  › *Berechtigungen* › *DEFAULT* › *documents* (*Ansehen* bzw. *Bearbeiten*); Administratoren
  verwalten ohne weiteres Recht. Bestehendes Firmenwissen bleibt ohne dieses Recht für alle mit
  E-Mail-Zugang lesbar; neue Unterlagen erscheinen in Vorschlägen nur für Benutzer mit Leserecht.
- Optional für PDF-Anhänge und Firmenwissen: `pdftotext` (Paket `poppler-utils`) und `prlimit`
  (`util-linux`) auf dem Server; ohne `pdftotext` werden PDFs nicht gelesen, alles andere bleibt
  nutzbar. Pfad oder Abschalten über `[documents]` in `configs/mail.ini`. Die Dateien des
  Firmenwissens liegen unter `files/mail/` und gehören mit der Datenbank in jede Sicherung.
- `files/mail/` und alle Unterordner müssen echte Verzeichnisse (keine Verknüpfungen) sein, in
  die Webserver und Abruf-Worker schreiben dürfen (gleicher Benutzer oder gemeinsame Gruppe);
  sonst wird jeder Versand aus „E-Mail schreiben“ vor der Übergabe angehalten.
- Den Abruf genau einmal je Installation jede Minute einplanen:
  `* * * * * php /pfad/zu/dewawi/application/cli/mail-sync.php --mode=run`. Ein
  vorhandener Fünf-Minuten-Eintrag (`*/5 * * * *`) funktioniert weiter, ruft dann aber nur
  alle fünf Minuten ab; ihn ersetzen, nicht zusätzlich eintragen.
- `configs/mail-credentials.key` entsteht beim ersten gespeicherten Postfachpasswort und
  gehört zusammen mit Datenbank und `files/mail/` in jede Sicherung; bei Dateiupdates
  `configs/` behalten. Optional `configs/mail.ini` nach `configs/mail.sample.ini` anlegen.
- Benutzern, die persönliche Postfächer einrichten sollen, die Berechtigung
  *E-Mail → Postfächer* geben.
- Lesestatus persönlicher Postfächer: Vor dem Update in DEWAWI gesetzte Markierungen werden
  nie auf den Mailserver geschrieben. Beim ersten Abruf nach dem Update übernimmt jedes
  persönliche Postfach den Lesestatus des Servers; nur in DEWAWI als gelesen markierte, auf
  dem Server ungelesene Nachrichten erscheinen danach wieder ungelesen. Aktionen nach dem
  Update werden übertragen, auch vor diesem ersten Abruf. Gemeinsame Postfächer, lokal
  importierte und auf dem Server gelöschte Nachrichten bleiben unverändert; keine
  Neueinrichtung nötig. Nach dem Zurückspielen einer älteren Sicherung schreibt der Abruf
  darin noch ausstehende Änderungen; siehe
  [Sicherung](docs/mail-inbox.md#backup-restore-and-upgrade).
- Ordner (Migrationen 007 und 009): Bestehende Postfächer laufen ohne Neueinrichtung weiter. Der
  nächste Abruf liest die Ordnerliste und ruft Gesendet, Archiv und eigene Ordner
  persönlicher Postfächer nach und nach ab; große Postfächer brauchen dafür mehrere Abrufe,
  der Posteingang bleibt dabei aktuell. Ordner gemeinsamer Postfächer erscheinen erst nach
  Freigabe durch einen Administrator.
- Gemeinsame Bearbeitung (Migration 011): Nach dem Update vorhandene Nachrichten haben keinen
  Bearbeitungsstand, stehen unter *Ohne Bearbeitungsstatus* und lassen sich bei Bedarf
  manuell übernehmen; offen werden nur danach eingehende Nachrichten. Bisherige Mitglieder
  gemeinsamer Postfächer dürfen weiter nur lesen: In den Postfachdetails den Mitgliedern, die
  Anfragen bearbeiten, *Bearbeiten erlauben* geben. Neu hinzugefügte Mitglieder lesen nur,
  solange beim Hinzufügen nicht *Darf Anfragen gemeinsam bearbeiten* gewählt wird.
- Gespeicherte SMTP-Passwörter werden vom neuen Code nicht mehr im Klartext verwendet,
  auch nicht vor Migration 004: Zwischen Code-Update und Migrationen senden betroffene
  Konten nicht mit Anmeldung, neue SMTP-Passwörter lassen sich erst danach speichern.
  Das Update stellt die Passwörter in der Wartung automatisch um und bereinigt alte
  Sitzungen. Danach auf der Update-Seite die Konten unter „Freigabe erforderlich“ prüfen
  und gezielt freigeben (oder die Einschränkung akzeptieren und später freigeben) und den
  Normalbetrieb freigeben. Ablauf:
  [Erstes Upgrade auf 1.2.0](docs/mail-inbox.md#first-upgrade-to-120-with-stored-smtp-passwords).
  Nicht freigegebene Passwörter geben ihre Eigentümer im Profil, in den
  Mandanteneinstellungen bzw. in der Shopverwaltung neu ein.
- Im Worker-Updatemodus ist die Umstellung nicht möglich; vorher auf den
  Datenbank-Updatemodus wechseln.
- Danach den Schlüssel `configs/mail-credentials.key` sichern. Ältere Sicherungen enthalten
  SMTP-Passwörter im Klartext.
- Interne SMTP-Relays mit Anmeldung, private Adressen oder andere Ports als 465/587/25 in
  `configs/mail.ini` freigeben (`allow[]`, `smtpports[]`, ggf. `cafile`).
- Postfächer, die das SMTP-Passwort nutzen, melden bis zur Umstellung bzw. Neueingabe
  „Bitte Zugangsdaten bestätigen“; bis dahin kann das Passwort des Postfachs eingegeben
  werden.
- Kampagnen, deren Verantwortliche nicht mehr versenden dürfen (z. B. deaktivierte
  Benutzer), überspringt der Cronjob mit einem Eintrag in `logs/cron.log`; in der
  Kampagne eine berechtigte verantwortliche Person wählen.
- Kampagnen ohne SMTP-Konto des Mandanten, die zuletzt nicht von der verantwortlichen
  Person selbst gespeichert wurden, versendet der Cronjob erst nach deren Bearbeitung
  (Eintrag „awaits the responsible user's own save“ in `logs/cron.log`). Die verantwortliche
  Person öffnet die Kampagne und speichert eine Änderung, z. B. durch Deaktivieren und
  erneutes Aktivieren. Auch das Anheften durch andere Benutzer gilt als Änderung.
- Eigene Lesezeichen oder Verweise mit Großbuchstaben oder Unterstrichen in
  Modul-, Controller- oder Aktionsnamen (z. B. `/Contacts/contact`) führen jetzt zu
  „Seite nicht gefunden“; die kleingeschriebene Adresse verwenden. Website-, Shop- und
  CMS-Adressen sowie Slugs sind nicht betroffen.
- `cache/` muss wie bisher für den Webserver beschreibbar sein; `cache/login-rate/` entsteht
  automatisch; ohne Schreibrecht sind Anmeldungen nicht möglich. Hinter einem Reverse Proxy
  oder Load Balancer sieht DEWAWI nur dessen Adresse, sodass alle Anmeldungen als eine
  Adresse zählen. Die Client-Adresse muss dann der Webserver für festgelegte
  vertrauenswürdige Proxys setzen (z. B. Apache `mod_remoteip`).
- Vorhandene Passwörter bleiben unverändert gültig, auch kürzere als 15 Zeichen; es wird
  nichts zurückgesetzt. Wer sich noch mit „admin“ als Passwort anmeldet, legt dabei ein
  eigenes Passwort fest; dafür legt der Betreiber den angezeigten Code per FTP/SSH in
  `configs/password-change.txt` ab. Hat ein Betreiber kein nutzbares Administratorkonto
  mehr, setzt er dessen Passwort per Datenbankzugriff auf das Standardpasswort
  (`UPDATE user SET password = MD5('admin') WHERE username = '…'`) und vergibt es so neu;
  andere Konten bleiben unberührt. `data.sql`
  enthält unverändert das Standardkonto; Installationen ohne Installer sind dadurch bis zur
  ersten Anmeldung mit dem bekannten Passwort erreichbar und sollten sofort angemeldet werden.
- Bestehende Sitzungen bleiben beim Update angemeldet; ihre Fristen zählen ab der ersten Anfrage
  danach. Mit „Eingeloggt bleiben“ ist spätestens alle 30 Tage eine neue Anmeldung nötig.
  Sitzungsdateien in `session/`, die 30 Tage nicht genutzt wurden, entfernt PHP jetzt auch
  dort, wo `php.ini` das Aufräumen abschaltet (bei etwa jeder tausendsten Anfrage).
- eBay-Upload: Vorhandene eBay-Zugangsdaten stellt das Update in der Wartung automatisch
  auf die verschlüsselte Form um; sonst `php application/cli/ebay-credentials.php
  --mode=inventory` und `--mode=convert --execute=<inventory_sha256>` ausführen. Danach den
  Schlüssel `configs/mail-credentials.key` sichern. Kann die Umstellung nicht laufen, bleibt
  die Wartung aktiv, bis die Ursache behoben ist. Vor dem nächsten Upload bestätigt ein
  Administrator je Konto den Serverschlüssel. phpseclib liegt in `vendor/` des
  Installationspakets; ein Paket des Betriebssystems, Composer oder SSH-Zugang sind nicht
  nötig. Das Paket vollständig hochladen, sonst meldet der Upload eine unvollständige
  Installation (die Artikeldatei wird weiter erzeugt).
- Zuordnungen (Migration 013): Nach dem Update sind vorhandene Nachrichten keinem Kontakt
  oder Beleg zugeordnet; zuordnen darf, wer die Nachricht bearbeiten darf. Keine weiteren
  Schritte; Sicherungen enthalten die neuen Tabellen `mailmessagelink` und
  `mailmessagelinklog`.
- E-Mails schreiben (Migrationen 014–017): Nach dem Update darf niemand als gemeinsames
  Postfach senden und kein Postfach hat einen Absender. Persönlich schreibt, wer das Recht
  „E-Mails senden“ und ein SMTP-Konto im Profil oder einen weiteren persönlichen Absender hat.
  Für gemeinsame Postfächer richtet die
  Administration in den Postfachdetails den Absender ein (Verbindungstest ohne Versand) und
  erlaubt einzelnen Mitgliedern das Senden; die Kopie in *Gesendet* ist optional. Sicherungen
  enthalten die neuen Tabellen und die privaten Dateien unter `files/mail/` (Entwurfsanhänge,
  gesendete Nachrichten); beides mit `configs/mail-credentials.key` zusammen sichern.
- KI-Hinweise (Migration 018): Nach dem Update sind alle Postfächer auf „Aus“; ohne eigenen Zugang
  eines Unternehmens und ohne Cron-Eintrag wird nichts gesendet. Einrichtung,
  Schlüsselwechsel, Abschalten und das Vorgehen nach einer Wiederherstellung:
  [Betrieb der KI-Hinweise](docs/mail-inbox.md#operation-of-the-ai-hints). Rechtsgrundlage,
  Auftragsverarbeitung, Drittlandübermittlung und Aufbewahrung prüft der Betreiber.
- Eigener KI-Zugang (Migration 019): Die Migration ändert keine Postfachmodi. Es genügt ein
  Cron-Eintrag für `application/cli/mail-ai.php` (ohne Schlüssel oder Variable dafür) und die
  Einrichtung auf der neuen Seite; das Vorgehen nach einer Wiederherstellung:
  [Betrieb der KI-Hinweise](docs/mail-inbox.md#operation-of-the-ai-hints). Der Schlüssel ist nur
  mit `configs/mail-credentials.key` lesbar; beides zusammen sichern.
- Betreiberzugang der KI-Hinweise entfernt: `DEWAWI_MAIL_AI_KEY_FILE`, `[ai]` `clients[]` und
  `calls_per_day` werden ignoriert; `--mode=status` und `--mode=run` geben `legacy` und
  `legacy_key` nicht mehr aus, `blocked` nennt nur noch Unternehmen. Installationen mit einem
  früheren Entwicklungsstand und diesem Zugang stellen vor dem Einspielen jedes Unternehmen mit
  dem bisherigen Stand auf den eigenen Zugang um, prüfen es und entfernen erst danach die Variable
  aus dem bestehenden Cron-Eintrag; Schlüsseldateien löscht weder die Anwendung noch eine
  Migration. Reihenfolge:
  [Umstellung vom Betreiberzugang](docs/mail-inbox.md#switching-from-the-operator-access-of-earlier-development-versions).
- Bestandsprüfung (Migration 020): Nach dem Update wird nichts geprüft. Erst mit „Nur auf Anfrage“
  und wenigen gefilterten Nachrichten beginnen, Ergebnisse prüfen, dann den Posteingang starten;
  Verbrauch mit `--mode=status` verfolgen. Nach einer Wiederherstellung wie bisher die Modi der
  Postfächer prüfen (Ausschalten verwirft auch eingereihte Bestandsprüfungen).
- Verschieben (Migration 022): Nach dem Update darf in gemeinsamen Postfächern niemand
  verschieben, auch nicht Mitglieder mit *Bearbeiten erlauben* oder Administratoren. In den
  Postfachdetails den Mitgliedern, die aufräumen sollen, *Verschieben erlauben* geben. Persönliche
  Postfächer verschieben ihre Inhaber ohne weitere Einstellung. Der Mailserver muss MOVE (RFC 6851)
  unterstützen; sonst nennt das Ergebnis den Grund und es wird nichts verschoben.
- Website-Adressen hinter einem Reverse Proxy oder unter mehreren Namen der Verwaltung:
  `configs/site.sample.ini` nach `configs/site.ini` kopieren und alle Adressen eintragen, unter denen
  DEWAWI selbst erreichbar ist (Datei in die Sicherung aufnehmen; sie wird nicht ausgeliefert). Ohne
  Datei können nur Betreiber Websites aktivieren oder Adressen aktiver Websites ändern.
- Betreiber der Installation: Nach Migration 038 ist zunächst kein Konto Betreiber, die Wartung bleibt
  nach dem erfolgreichen Update daher aktiv, gleich auf welchem Weg 038 ausgeführt wurde; Terminalbefehl
  und Worker melden, dass ein Betreiber bestimmt werden muss, die Update-Seite öffnet sich bis dahin nur
  bestimmten Betreibern. Der Serverbetreiber bestimmt nach einer Sicherung einmalig
  die Betreiberkonten unter den aktiven Administratoren mit
  `UPDATE user SET systemoperator = 1 WHERE id IN (...) AND admin = 1 AND activated = 1 AND deleted = 0;`
  Die nächste Anfrage beendet die Wartung dann von selbst. Die Rechte der übrigen Administratoren für
  ihren Mandanten bleiben unverändert (siehe [docs/operators.md](docs/operators.md)).
- Mandantenhierarchie: Ältere Zuordnungen über mehr als zwei Ebenen oder zu gelöschten bzw. fehlenden
  Mandanten bleiben erhalten, aber ohne zusätzliche Rechte. Sie lassen sich mit den lesenden Abfragen aus
  [Mandantenhierarchie](docs/operators.md#tenant-hierarchy) finden und vom Betreiber durch die Wahl eines
  Hauptmandanten korrigieren; es wird nichts automatisch verschoben.

### Bekannte Einschränkungen

- Keine Anmeldung per OAuth2 (z. B. Microsoft Exchange Online), kein POP3/IDLE, kein Senden
  aus dem Posteingang. SMTP-Anmeldung nur mit Passwort (kein OAuth2). IMAP IDLE
  ist als spätere Optimierung dokumentiert, aber nicht umgesetzt.
- Treffen in einer Minute mehr als 200 Nachrichten in einem Postfach ein, zeigt es bis
  zum Abschluss „Erstabruf läuft“ und gleicht danach vollständig ab.
- Lesestatus-Abgleich nur für persönliche Postfächer, nur in abgerufenen Ordnern und nur für
  „gelesen“; andere Kennzeichen (beantwortet, markiert) werden nicht abgeglichen. Eine
  Änderung, die in einem anderen Programm kurz vor der Übertragung einer DEWAWI-Aktion
  erfolgt, wird von dieser überschrieben. Server ohne CONDSTORE werden bei jedem Abruf
  verglichen. Das Öffnen zum Schreiben kann bei anderen Programmen die Kennzeichnung
  „neu“ (`\Recent`) entfernen. Abgelehnte Änderungen werden erst nach erneutem Markieren
  wieder versucht; bei geänderter UIDVALIDITY verfällt eine noch ausstehende Änderung.
- Ordner: keine Ordnerverwaltung, kein Verschieben oder Löschen auf dem Server, Entwürfe nur
  lesend. Neue, umbenannte oder (de)abonnierte Ordner erscheinen innerhalb von 15 Minuten
  oder mit „Jetzt abrufen“. Höchstens 1.000 Ordner je Postfach; Ordnernamen mit 8-Bit-Zeichen
  oder über 255 Byte werden nicht angezeigt. Eine auf dem Server verschobene Nachricht ohne
  eindeutigen Nachweis erscheint im neuen Ordner als neue Nachricht.
- Gemeinsame Bearbeitung: kein Ticketsystem (keine Kommentare, Fristen, Prioritäten,
  Benachrichtigungen, Teams oder Antwortfunktionen). Automatisch offen werden nur neue
  Nachrichten im Posteingang gemeinsamer Postfächer; eine Nachricht, deren Eingangszeit auf
  dem Server mehr als eine Stunde vor dem letzten Abruf liegt (verspätete Zustellung, falsche
  Serveruhr), sowie verschobene, kopierte oder nicht eindeutig zuordenbare Nachrichten
  erhalten keinen Stand; sie stehen unter *Ohne Bearbeitungsstatus* und lassen sich manuell
  übernehmen.
- Die ungenutzte Spalte `portal.smtppass` wird von der Umstellung nur gemeldet, nicht
  verändert; die Freigabe verlangt dafür eine Bestätigung. Leeren nur als gesonderter,
  ausdrücklich freigegebener Schritt nach einer Sicherung mit
  `smtp-credentials.php --mode=clear-portal --expect=<Anzahl>` (Vorgehen in
  [docs/mail-inbox.md](docs/mail-inbox.md#sessions-logs-and-the-portal-table)).
- Die Bereitschaftsprüfung bewertet die gespeicherten Einstellungen, nicht die tatsächliche
  Zustellung; nach der Freigabe je wichtigem Konto eine Testnachricht senden.
- Bei falschem Schlüssel und manipulierten Werten lässt sich nicht unterscheiden, was
  vorliegt; beides verlangt die Neueingabe des Passworts.
- Ein Postfach mit abgerufenen Nachrichten kann nicht unter derselben Adresse auf einen
  anderen Anbieter oder ein anderes Konto umgestellt werden.
- Die Anmeldebegrenzung zählt je Installationsverzeichnis; mehrere Webserver ohne
  gemeinsames Verzeichnis zählen getrennt.
- Bereits gespeicherte Passwörter mit mehr als 72 Byte werden wie bisher nur anhand ihrer
  ersten 72 Byte geprüft und nicht automatisch umgestellt, weil die Anmeldung nicht zeigt,
  wie sie danach weiterging; die nächste Passwortänderung speichert sie vollständig. Neue
  Passwörter werden nicht gegen Listen aus Datenlecks geprüft (keine externe Abfrage).
- Argon2id wird nicht verwendet: Es steht nur mit libargon2 oder der Erweiterung sodium zur
  Verfügung, die DEWAWI nicht voraussetzt; eine Sicherung ließe sich dann auf einem Server
  ohne diese Unterstützung nicht mehr anmelden. bcrypt (PHP-Standard) bleibt das Format.
- Der Installer ist weiterhin nicht für schmale Bildschirme ausgelegt.
- Große CSV-/SQL-Exporte laufen nur weiter, solange die Exportseite geöffnet ist (keine Hintergrundverarbeitung);
  geschlossen wird der Export beim nächsten Öffnen fortgesetzt und nach 24 Stunden ohne Fortschritt verworfen.
  Tabellendateien früherer abgebrochener Exporte (`export_<Tabelle>.csv/.sql`) werden nicht mehr angezeigt, aber
  auch nicht automatisch gelöscht (siehe [CSV- und SQL-Export](docs/export-database.md#files-of-earlier-failed-exports)).
- Der SQL-Export ist kein Wiederherstellungsformat: Zeilen der Tabellen `email` und
  `feedback` enthalten ihre Pflichtspalten mit Geheimnissen nicht. Für Sicherung und
  Wiederherstellung Datenbanksicherung, `files/`, `media/` und `configs/` (insbesondere
  `configs/mail-credentials.key`) verwenden.
- Ersetzt eine Anmeldung einen alten Passwort-Hash (MD5 oder geringere bcrypt-Kosten, z. B. nach
  einem PHP-Update), enden die anderen Sitzungen dieses Kontos einmalig.
- Ein Feldwert, dessen automatisches Speichern genau am Sitzungsende abgewiesen wird, muss nach
  der erneuten Anmeldung wie bisher neu eingegeben werden.
- Zuordnungen: keine automatische Zuordnung; Betreffhinweise brauchen ein Typwort vor der Nummer
  („Angebot 47123“). Eine Kopie im IMAP-Ordner *Gesendet* erscheint im Verlauf als eigene
  Postfachnachricht neben dem Versandeintrag, weil keine verlässliche gemeinsame Kennung
  gespeichert ist; ausgenommen ist die durch ihren Inhalt nachgewiesene Kopie einer in DEWAWI
  geschriebenen E-Mail. Fehlgeschlagene Versandversuche ohne Versandzeit stehen im Verlauf vorn und
  fallen aus einem Zeitraumfilter heraus.
- E-Mails schreiben: Jede Nachricht aus einem untergeordneten Mandanten wird blockiert
  (Reichweite der Sperrliste, Rückmeldung an den Verfasser). Das Profilkonto sendet fest über
  Port 465 mit SSL/TLS (Zertifikat geprüft); weitere persönliche Absender nutzen ihren
  eingetragenen Port. Die Kopie in *Gesendet* wird nur nach der Annahme durch den
  Mailserver mit dem nächsten Abruf angelegt; ein Postfach ohne IMAP erhält keine. Speichert der
  Anbieter seine eigene Kopie erst nach einer bestätigten Ablage durch DEWAWI, liegen zwei Kopien
  im Ordner; DEWAWI führt sie nicht zusammen. Eine Anbieterkopie mit verändertem Inhalt, mehrere
  Kopien derselben Nachricht oder ein Server ohne Suche nach der Message-ID lassen die Kopie
  *unklar*; sie wird dann weder abgelegt noch zugeordnet. Die Liste
  der Entwürfe zeigt die 100 zuletzt geänderten. Keine Vorlagen, Serienbriefe, zeitversetzter
  Versand oder KI-Antwortvorschläge.
- KI-Hinweise: nur der Posteingang gemeinsamer und vom Eigentümer freigegebener persönlicher
  Postfächer (keine anderen Ordner, keine importierten Dateien), keine Anhänge, Zusammenfassungen
  nur auf Deutsch. Die Qualität der Vorschläge und die tatsächlichen Kosten sind nur im Betrieb
  messbar; die Tests verwenden einen simulierten Dienst. Bereits übermittelte Inhalte lassen sich
  durch Abschalten nicht zurückholen.
- Eigener KI-Zugang: nur Anthropic mit Claude Haiku 5.5, kein Schlüssel je Postfach, keine
  Kostenanzeige in Euro (Abrechnung im Anthropic-Konto); das Tageslimit begrenzt die Zahl der
  Anfragen, nicht die Kosten. Auf schmalen Bildschirmen zeigt die Nutzungstabelle keine Token.
- Bestandsprüfung: höchstens 5.000 Nachrichten je Start (die neuesten nach Eingangsdatum; der Rest
  lässt sich danach erneut starten); der Anteil am Tageslimit (vier Fünftel, abgerundet) ist fest, bei einem
  Tageslimit von 1 ist keine Bestandsprüfung möglich (eine laufende ruht als pausiert und lässt sich
  beenden); `--mode=status` nennt ihn je Unternehmen als `bulk_per_day`; Fortschritt nur in der Liste
  des Posteingangs, ohne Benachrichtigung bei Abschluss.
- KI-Prüfung ausgewählter Nachrichten: höchstens 50 je Anfrage (eine Seite); bei einem Tageslimit
  von 1 nur einzeln. Ein angehakter Eintrag, der nur geprüft, aber nicht verschoben werden darf,
  wird ohne JavaScript beim Verschieben als geänderte Liste abgewiesen.
- „Was ist offen?“: eine Antwort aus einem anderen Programm oder von einer anderen Adresse ist nicht
  bekannt und wird als ungewiss angezeigt; KI-Fristen werden nur bei eindeutigem Wortlaut als Tag
  vorgeschlagen (Hinweise vor Migration 027 erst nach erneuter Prüfung), Zeiträume und vage Angaben
  nie; ein Kalender aller Fristen fehlt. Wiedervorlagen erscheinen nur in DEWAWI, ohne
  Erinnerungsmail. „Unterhaltung auf einen Blick“ fasst nur gespeicherte Hinweise
  einzelner Nachrichten zusammen (keine KI-Bewertung der ganzen Unterhaltung); eigene Antworten
  werden genannt, nicht inhaltlich zusammengefasst. Antwortvorschläge erscheinen erst nach dem
  nächsten Worker-Lauf (bis zu 5 Minuten, ohne automatische Aktualisierung der Seite); die Prüfung
  auf erfundene Angaben erkennt Adressen, Links, internationale Telefonnummern, IBANs und
  Geldbeträge mit Währungsangabe (nach Wert und Währung, gleich in welcher Schreibweise; Zahlen
  ohne Währung nicht), nicht jede erfundene Zusage oder jedes Datum – der Vorschlag ist vor dem
  Senden zu prüfen. Beträge aus der Kundenmail (z. B. ein Budget) werden gesondert als „Beträge
  prüfen“ angezeigt; ob der Text sie als Preis zusagt, erkennt DEWAWI nicht. Anhänge fließen nur
  nach „Anhang prüfen“ ein, und nur PDF mit Text (höchstens 40 Seiten, 10 MiB) und Textdateien;
  keine Texterkennung für Scans, keine DOCX-, XLSX- oder PPTX-Dateien. Für Vorschläge wird Firmenwissen über
  Artikelnummern und Produktnamen gefunden (je Vorschlag höchstens drei Abschnitte), nicht über
  freie Begriffe; Sprachen Deutsch und Englisch. „Aufräumen“ zeigt höchstens 50 Gruppen mit je mindestens zwei Nachrichten;
  vor der Migration gespeicherte Nachrichten erscheinen dort erst nach ihrer Ergänzung durch den
  Worker. Beide Ansichten lesen jede Nachricht des Posteingangs einmal; ihre Dauer wächst mit der
  Postfachgröße (bei mehr Nachrichten, als der Datenbank-Puffer hält, mehrere Sekunden).
- Verschieben: keine Regeln und kein automatisches Verschieben; Zielordner werden nicht angelegt
  (nur vorhandene Archiv-, Spam- und Papierkorbordner des Kontos, erkannt an ihrer Kennzeichnung oder
  ihrem Namen); ohne MOVE-Unterstützung des Servers kein Verschieben. Höchstens 5.000 Nachrichten je
  Auftrag; ein Auftrag, der nicht innerhalb einer Stunde ausgeführt werden konnte, verfällt (die
  Nachrichten bleiben, wo sie sind). Nicht aus der Liste aller Posteingänge zusammen. In gemeinsamen
  Postfächern sind verschobene Nachrichten nur sichtbar, wenn ihr Zielordner freigegeben ist.

## 1.1.9 – 12.12.2026

Minor-Version: kompatible Erweiterungen, versionierte SQL-Migrationen 001–007 ab 1.1.8.
Geplantes Veröffentlichungsdatum; vor der Veröffentlichung mit dem tatsächlichen Datum
abgleichen. Build, Installation, Upgrade, Prüfergebnisse und Grenzen:
[docs/release-1.1.9.md](docs/release-1.1.9.md).

### Neue Funktionen

- Shop: gespeicherte Versandkonfiguration (`admin/shipping`) mit mandantenbezogenem
  Versandkostenrechner, Versandsteueraufteilung, Zahlungsarten mit abgesichertem
  Rechnungskauf, Go-Live-Prüfungen sowie Checkout mit unveränderlichen Versand- und
  Steuer-Snapshots und Übernahme als ERP-Auftragsentwurf.
- Produktauslegung: generische, datenbankgestützte Auswahlkonfigurationen und
  technische Revisionen (Migration 006) mit Shop-Freigabe, BERGCOLD-Verdichterauslegung,
  Modellvergleich, aus Artikelattributen abgeleiteten Bestückungen, konservativen
  Danfoss-Einsatzgrenzen und öffentlicher Empfehlung mit manueller Anfrage als Rückfallebene.
- Technische Datenpakete aus Artikeldateien; atomarer XLS/XLSX-Artikelimport mit Vorschau.
- Automatische Geocodierung von Kontaktadressen; dauerhafte E-Mail-Werbesperren mit
  Datenübernahme (Migrationen 004/005).
- Interne Tag-Verwaltung je Katalog mit gemeinsamer Zuordnung und Integritätsbereinigung.
- Systemupdates unter Administration → System → Updates: lesende Prüfung, Wartung,
  ausdrückliche Freigabe vollständiger Updatepläne, Ausführung im Browser für geeignete
  Pläne bzw. über einen freigegebenen CLI-Befehl ([M2G](tools/updates/DATABASE.md)),
  kontrollierter M1-Migrationsrunner mit zentraler Historie und Prüfsummen
  ([Migrationen](tools/migrations/README.md)).
- E-Mail-Posteingang, Grundlage (E1A): Liste, Detailansicht und Anhangsdownload für
  lokal importierte Nachrichten, Zugriff nur für zugeordnete Postfachmitglieder
  (Migration 007). Keine IMAP-Anbindung; Einlesen nur über `tools/mail-import.php`.
  Siehe [E-Mail-Posteingang](docs/mail-inbox.md).

### Verbesserungen

- Native PDF-Erzeugung mit tc-lib-pdf 8.90.1 (TCPDF entfernt), korrigierte Seitenumbrüche,
  Fußzeilenabstände sowie Positionsgruppen und Zwischensummen.
- jQuery 4.1.0, aktualisierter TinyMCE-Community-Editor, Zend Framework 1 Future 1.28.0,
  PHPMailer 7.4.1; ungenutzte Altkomponenten entfernt.
- Gebietsschemaabhängige Dezimaleingaben, Fehlerberichte für CSV-Importe,
  verbesserte Shop-Bestellverwaltung und Benachrichtigungsnachweise.
- Neuinstallationen registrieren die enthaltenen Migrationen über eine geprüfte
  Release-Momentaufnahme; die Update-Übersicht zeigt sie als „In der Installation enthalten“.
- Der Installer prüft PHP 8.2, 64-Bit, alle benötigten Erweiterungen und die mitgelieferten
  Laufzeitbibliotheken mit verständlichen Hinweisen und verlangt eine leere Datenbank.
- Der Installer lehnt Datenbankserver mit abweichender Standardkollation (MariaDB 11.8+,
  MySQL) bereits vor dem Import ab, statt erst nach dem Import an der Schemaprüfung zu scheitern.
- Reproduzierbares Installationspaket einschließlich `vendor/` (`tools/release/build-package.py`).

### Fehlerbehebungen

- Öffentliche Produktauslegung: Performance und Parallelität (gemeinsame Zeilensperren,
  begrenzte Abfragen), Shop-Freigabe in allen öffentlichen Produktlesern.
- Dokumenterzeugung und Dokument-E-Mail-Vorbereitung, Dateimanager-Verzeichnisse,
  Statistikdiagramme, Shop-Hilfsfunktionen und Prozessansichten.
- Posteingang: Anhänge, deren Bytes nicht nachweisbar unverändert extrahiert werden
  können, werden nicht mehr zum Download angeboten (HTTP 409, Original bleibt erhalten).

### Sicherheit

- CSRF-Token an Sitzung gebunden, ausschließlich POST für verändernde Aktionen,
  CSP-Vorbereitung und konsolidiertes Laden von Frontend-Ressourcen.
- Vereinheitlichte, transaktionale Löschprüfungen mit Mandanten-, Rechte- und
  Referenzprüfungen; abgesicherte Produkt-CSV-Importe.
- Gemeinsame Tag-Controller beantworten nur noch ihre Tag-Endpunkte; geerbte
  generische Aktionen (Suche, Export, Ansicht u. a.) sind nicht erreichbar.

### SQL/Schema

- Neue Migrationen `install/config/migrations/1.1.8-1.1.9/001`–`007`: Versand, Versandsteuer,
  Zahlung, Kontakt-Geocoding, E-Mail-Sperren, Produktauslegung, Posteingang. `structure.sql`
  enthält denselben Endstand; das veröffentlichte Upgrade 1.1.7 → 1.1.8 ist bytegleich zum
  Tag `1.1.8`, die eingefrorene 1.1.8-Basis unverändert.
- Neuinstallationen erhalten die Historie `baseline/1.1.8`, `snapshot/1.1.9` und 001–007 mit
  `statement_number = 0` (enthalten, nicht ausgeführt). Referenz:
  `tools/migrations/snapshots/1.1.9.json`.
- Optionales konsolidiertes Update `update-1.1.8-1.1.9.sql`, erzeugt über den M1-Bundle-Weg.
  Es gilt nur zusammen mit dem Migrationskatalog über `tools/migrate.php --bundle=…` und darf
  nicht direkt in die Datenbank importiert werden.

### Upgrade-Hinweise

- Von 1.1.8: Datensicherung erstellen, alle Paketdateien hochladen und dabei eigene
  Konfigurationen in `configs/` sowie `files/` und `media/` behalten (`install/` wird für den
  Migrationskatalog benötigt; der Installer sperrt sich bei vorhandener `configs/database.ini`), dann unter
  Administration → System → Updates Basis registrieren und den vollständigen Plan freigeben.
  Der Katalog 001–007 enthält Fremdschlüssel, Indizes und Datenübernahmen und ist daher
  **nicht** im Browser ausführbar: Die Ausführung erfolgt über den angezeigten, freigegebenen
  PHP-CLI-Befehl (SSH oder eine CLI-/Cron-Funktion des Hosters).
- Ältere Versionen zuerst schrittweise bis 1.1.8 aktualisieren.

### Bekannte Einschränkungen

- Kein Upgrade 1.1.8 → 1.1.9 ausschließlich über den Browser; siehe oben.
- Unterstützte Datenbanken: MariaDB 10.5, 10.6, 10.11 und 11.4 mit Standardkollationen;
  Neuinstallation und Upgrade von 1.1.8 wurden auf 10.5.27, 10.6.21, 10.11.14 und 11.4.5
  geprüft. MariaDB 11.8+ (Standardkollation `uca1400_ai_ci`) und MySQL werden nicht
  unterstützt. Bestehende 1.1.8-Installationen, deren Tabellen mit einer abweichenden
  Kollation angelegt wurden, besteht die Basisprüfung nicht; das Update bricht sicher ab und
  erfordert einen gesonderten Abgleich.
- PHP: Mindestversion 8.2 (64-Bit); für dieses Release nur mit PHP 8.3.6 geprüft.
- Posteingang E1A: kein IMAP, Einlesen nur lokal; quoted-printable/7bit/8bit-Anhänge und
  nicht strikt gültiges Base64 werden nicht ausgeliefert.
- Reale technische Freigaben der Produktauslegung erfordern belegte Herstellerdaten und
  Quellenrechte; die Tests verwenden ausschließlich synthetische Daten.
- Zwei historische Übersetzungs-Prüfläufe (`acceptance-mail.py`, `validate.py --stage T6`)
  scheitern weiterhin an veralteten Fixtures bzw. offenen Audit-Funden aus der Zeit vor
  dieser Release-Vorbereitung; Details in [docs/release-1.1.9.md](docs/release-1.1.9.md).

## 1.1.8 – 20.11.2026

### Description

DEWAWI 1.1.8 erweitert die bestehenden ERP-, Kontakt-, Shop- und Dokumentabläufe um
Teamkalender, persistente Anfragen und Bestellungen, Lagerplanung und kontrollierte
Archivierungs- und Prüfwerkzeuge. Die Version enthält außerdem Verbesserungen an
Mandantentrennung, Berechtigungen, Übersetzungen und responsiver Bedienung.

Die Änderungen sind im lokalen Git-Verlauf seit dem Release-Tag `1.1.7` enthalten.
Das Release-Datum ist der 20.11.2026; Push, Tag und Deployment erfolgen separat.

### Neue Funktionen

- Teamkalender mit privaten Terminen, Zeitzonen, ganztägigen Terminen, Erinnerungen,
  internen und externen Teilnehmern sowie ausdrücklich versendeten Einladungen und
  Absagen im iCalendar-Format.
- Zusätzliche Kontaktrollen, getrennte Vor- und Nachnamen für Ansprechpartner,
  Ansprechpartnerauswahl in Einkaufsbelegen, Kontakt-CSV-Import und Exportprofile,
  Tag-Sammelbearbeitung und interaktive Kontaktkarte mit kontrollierten
  Geocoding-Werkzeugen.
- Persistente Shop-Anfragen mit interner Verwaltung, Kontaktzuordnung,
  Angebotsentwürfen und konfigurierbarer Artikel-/Variantenauswahl.
- Persistente Shop-Bestellungen mit gespeicherten Checkout-Snapshots,
  Statushistorie und berechtigungsgeprüfter Übernahme als ERP-Auftragsentwurf.
  Bestehende Bestellungen bleiben intern auch bei deaktiviertem Checkout bearbeitbar.
- Lagerplanung für Reservierungen und erwartete Zugänge sowie verknüpfte
  Bestandsbewegungen und Verfügbarkeitsauswertung.
- XRechnung-UBL-XML-Ausgabe und Vorprüfungen; geschütztes Dokumentarchiv mit
  unveränderlichen Versandkopien, Bestandsaudit und kontrollierten Werkzeugen zur
  Prüfung und Wiederherstellung historischer Dokumente. Fehlende Originale können
  als deutlich gekennzeichnete lesbare Kopien aus gespeicherten Belegdaten angezeigt
  werden. Angebots-/Auftragsrevisionen und redaktionelle Rechnungskorrekturen
  erhalten die ursprünglichen Belege und ihre Werte.
- Versionierte technische Datenpakete und Artikelprofile, interne technische
  Anfrageprüfungen mit gespeicherten Prüfständen und Vergleich von bis zu drei
  ausdrücklich ausgewählten Kandidaten. Referenzrechner decken unter anderem
  Verdichterpolynome sowie thermische und hydraulische Kopplungen ab; die Grenzen
  für reale technische Freigaben sind unten beschrieben.
- Optional aktivierbare ALBIS-Leasinganzeige für freigegebene Shop-Artikel mit
  simuliert getesteter API-Anbindung und Übernahme gewählter Konditionen in eine
  Anfrage. Zugangsdaten und Token-Verschlüsselungsschlüssel kommen aus der
  Serverumgebung; bestehende Shops und Artikel werden nicht automatisch aktiviert.

### Verbesserungen

- Einheitliche Rückmeldungen, Ladezustände und Fehlerbehandlung für AJAX,
  Auto-Save, Uploads, Downloads und Listenaktionen; gemeinsame SVG-Buttons und
  besser bedienbare mobile Listen und Werkzeugleisten.
- Überarbeitetes Laden und vervollständigte deutsche/englische Übersetzungen
  einschließlich Installer, PDF- und E-Mail-Kontexten; strikte Qualitätsprüfungen
  für Kataloge, Platzhalter und sichtbare Texte.
- Shop-Suche und Vorschauen, Produkt-/Kategoriezuordnung, responsive Bilder,
  Seitennavigation, Slugs, Weiterleitungen, SEO-Metadaten, Sitemap und Indexierung.
  Neue Shops bleiben standardmäßig bis zur Freigabe auf `noindex`.
- Einwilligungsabhängiges Tracking, kontrollierte Formulareinsendungen sowie
  dokumentierte Prüfungen für HTTPS, Caching, Verfügbarkeit und Backup/Restore.
- Angebotsnachverfolgung mit Rückmeldungshistorie und Wiedervorlagen; verbesserte
  Listenfußzeilen, Bestandsfilter und Standards für Mengeneinheiten.

### Fehlerbehebungen

- Korrekturen an Positions-Auto-Save, Artikel-/Kategoriefiltern, Produktbildern,
  dynamischen Anfragefeldern, Angebots-PDFs und Kontaktzuordnungen.
- Erhalt bestehender Standardauswahlen für Beleg- und Kampagnenanhänge;
  getrennte SMTP-Wege, Empfänger und protokollierte Versandversuche.
- Korrekturen an paralleler Belegnummernvergabe und Finalisierung,
  Original-PDF-Zugriffen, historischen Vorschauen und lesbaren Belegkopien.
- Installer-Fehler stoppen den Import und verhindern eine Erfolgsmeldung;
  Neuinstallationen enthalten keinen unzulässigen ungekürzten TEXT-Index auf
  `address.street`.

### Sicherheitsverbesserungen

- Serverseitige Mandanten- und Objektprüfungen für Belege, Kontakte, Dateien,
  Konfiguration und Shop-Verwaltung unter Erhalt erlaubter Parent-Child-Freigaben.
- Geschützte Dateiauslieferung, eingeschränkte öffentliche PHP-Einstiegspunkte,
  abgesicherter Filemanager und Prüfungen gegen SSRF bei URL-Uploads.
- Sicherere Produktionsvorgaben und Fehlerantworten, Eingabevalidierung sowie
  Rechte-, HTTP-Methoden- und CSRF-Prüfungen in zustandsändernden Abläufen.
- Schutz finalisierter Belegwerte und Originale; Prüfsummen, getrennte
  Korrektur-/Kopienablagen und explizite Freigaben für historische Nachweise.

### SQL-/Schemaänderungen

Die offizielle Upgrade-Datei bleibt
[`install/config/update-1.1.7-1.1.8.sql`](install/config/update-1.1.7-1.1.8.sql).
Neuinstallationen verwenden [`structure.sql`](install/config/structure.sql) und
[`data.sql`](install/config/data.sql). Es gibt keinen neuen Migrationsrunner.

- Neue Tabellen: `contactrole`, `stockplanning`, `slugredirect`, `documentarchive`,
  `emailmessageattachment`, `technicaldataset`, `itemtechnicalprofile`,
  `inquirytechnicalreview`, `calendarparticipant`, `documentrevision`,
  `invoicecorrection` und `shoporderhistory`.
- Zusätzliche Ansprechpartnerfelder, Anfrageverknüpfungen und -indizes,
  Shop-/Bestelltoken, Checkout-Snapshots und ERP-Bezüge, Kalender- und
  Einladungsfelder, Korrekturanhänge sowie ALBIS-Einstellungen und Artikel-Freigabe.
- Datenübernahmen für Ansprechpartnernamen und Kontaktrollen, eindeutige
  Anfrage-/Bestelltoken, bestehende Shop-Indexierung, Mengeneinheiten-Defaults,
  abgeleitete Planbestände sowie Kalender-Eigentümer und iCalendar-UIDs.
- Der vollständige Upgrade-Abgleich und bekannte Unterschiede werden im
  [lokalen Release-Prüfbericht](tests/install/release-1.1.8.md) festgehalten.

### Erforderliche Upgrade-Schritte

1. Tatsächlichen Versions- und Schemazustand feststellen. Vor dem autorisierten
   Datenbankupdate konsistente Sicherungen von Datenbank, Code, Konfiguration,
   `files`, `media` und `templates` erstellen und die Wiederherstellbarkeit prüfen.
2. Ältere Installationen über die vorhandenen historischen Übergänge in korrekter
   Reihenfolge zunächst auf den geprüften Ausgangszustand 1.1.7 bringen.
3. Schreibzugriffe im Wartungsfenster kontrollieren. Auf einem unveränderten
   1.1.7-Schema die offizielle Upgrade-Datei kontrolliert einmal ausführen.
   **Bei bereits teilweise oder vollständig ausgeführtem Upgrade zuerst Tabellen,
   Spalten, Indizes und Datenübernahmen prüfen und nur nachweislich fehlende Schritte
   aus derselben Datei anwenden.** Nicht idempotente `ALTER`-Anweisungen niemals
   blind wiederholen; bei unklaren Teilzuständen stoppen und den Zustand klären.
   `structure.sql` und den Neuinstaller nicht über eine bestehende Datenbank ausführen.
4. Zusammengehörige PHP-, View-, Sprach- und Assetdateien ausliefern; kundeneigene
   Konfiguration und persistente Dateien erhalten. Lesbarkeit durch den tatsächlichen
   PHP-/FPM-Benutzer einschließlich SVGs und privater Dokumentablagen prüfen.
   Schemaänderungen müssen vor Nutzung der betroffenen Funktionen vorhanden sein.
5. Caches über den bestehenden Betriebsablauf aktualisieren. Mit einem freigegebenen
   Testmandanten Anmeldung, DE/EN, Auto-Save, PDF-/XML-Zugriff, Shop-Anfragen und
   Bestellbearbeitung prüfen. Kalenderrechte für Bestandsbenutzer ausdrücklich
   vergeben; echte SMTP-/TLS- und ALBIS-Zustellung getrennt abnehmen.
6. Historische PDF-Bestände nur über die dokumentierten Audit-/Review-/Freigabewege
   behandeln. Alte Originale, Kopien, Prüfberichte und Kalender-UIDs erhalten;
   fehlende Nachweise nicht durch heutige Stammdaten oder Neuberechnung ersetzen.

### Bekannte Einschränkungen

- Die neue nummerierte Migrationsverwaltung ist für den Übergang 1.1.8 → 1.1.9
  vorgesehen und noch nicht implementiert. Ein Versionslabel beweist keinen
  abgeschlossenen Datenbankstand.
- Historische Bestellungen ohne gespeicherte Checkout-Snapshots erhalten keine
  erfundenen Daten und können nicht ungeprüft in ERP-Aufträge überführt werden.
- Historische PDF-Kopien sind keine Originale oder Versandnachweise. Alte Kopien
  bleiben erhalten und benötigen zusätzlichen Speicher. XRechnung-Ausgabe,
  Archivwerkzeuge und lokale Tests ersetzen keine externe fachliche Abnahme.
- Technische Referenzmodelle und synthetische Tests sind keine reale OEM- oder
  Maschinenfreigabe. Fehlende Herstellerdaten, Rechte, Einsatzgrenzen und unabhängige
  Referenznachweise bleiben Freigabeblocker.
- Historische Kalendertermine behalten ihre früheren lokalen Zeiten; unbekannte
  Zeitzonen, Sommerzeit-Mehrdeutigkeiten und Termine ohne Eigentümer benötigen
  gegebenenfalls eine ausdrückliche administrative Klärung.
- Die lokale Abnahme verwendet PHP 8.3 und MariaDB 10.11 sowie isolierte Browser- und
  Transport-Fixtures. Reale Provider, Produktions-FPM, kundeneigene Erweiterungen,
  MySQL auf einem separaten Server, Safari/WebKit und echte Touch-/Screenreader-
  Umgebungen sind damit nicht abgenommen. Die alten Mindestanforderungen im README
  sind keine Kompatibilitätszusage für diesen geprüften Stand.
- Grenzen früherer UI-Abnahmen bleiben dokumentiert, insbesondere die vollständige
  Firefox-Tastatur-/Modalabnahme und einzelne ausgeschlossene Inline-Aktionskontexte:
  [Integrationsbericht](tests/translations/FINAL-release-integration.md).
