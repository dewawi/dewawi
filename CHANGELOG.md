# Changelog

## Unreleased

### Verbesserungen

- E-Mail › Startseite des Posteingangs: *Auf einen Blick* steht über den Bedienelementen und beantwortet über alle
  sichtbaren Postfächer zehn Fragen mit Zahl und Link: *Heute erledigen*, *Dringend*, *Nächste Frist* (mit Tag),
  *Antworten*, *Zurückrufen*, *Intern erledigen*, *Wir warten*, *Nur Information*, *Gefahrlos aufräumen* und *Erledigt*.
  Auf dem Desktop stehen darunter die ersten Nachrichten, jede mit einem Klick geöffnet. Noch nicht mit KI geprüfte Arbeit
  wird gesondert genannt („… noch nicht mit KI geprüft – bitte prüfen“). Der Titel führt zu allen offenen Aufgaben,
  *Rückmeldung prüfen* und *Zu prüfen* stehen als eigener Link bei *Antworten* und *Dringend*, sobald es welche gibt. Die
  Zahlen entsprechen den Reitern darunter.
  Ohne KI-Aufruf und ohne Datenbank-Update. [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- E-Mail › Sortierung in gemeinsamen Postfächern: Eine Nachricht, die nur durch ihren Eingang offen ist und bei der die
  KI nichts zu tun erkannt hat (keine Antwort, keine Handlung, normale Dringlichkeit, nicht unklar, keine Antwort in einem
  Verlauf), zählt als Information statt als Aufgabe; die Liste nennt sie mit *KI: nichts zu tun*. Jede Entscheidung einer
  Person (übernommen, wieder geöffnet, Frist, *Wichtig*) hält sie unter *Bearbeiten*. Wirkt ab dem nächsten Seitenaufruf,
  ohne KI-Aufruf und ohne Datenbank-Update. [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- E-Mail › *Handlungsbedarf* in *Was ist offen?* und *Zuerst bearbeiten*: Vorn stehen der nächste Schritt (was Personen
  entschieden haben, *Status prüfen*, warum zu prüfen ist, oder der nächste Schritt der KI wie *Techniker schicken*) und
  seine Frist, danach gedämpft das Warum. Was die KI gelesen hat, ist an Ort und Stelle mit *KI* gekennzeichnet. Die
  KI-Zusammenfassung neben dem Betreff nimmt eine Zeile ein und öffnet sich per Klick oder Tastatur ganz. Sortierung,
  Zahlen und KI-Prüfung bleiben unverändert, ohne Datenbank-Update. [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- E-Mail, intern: Werkzeug und Anleitung für die bezahlte Echtprüfung der Mail-Sortierung in einer Testinstallation
  ([docs/mail-quality-pruefung.md](docs/mail-quality-pruefung.md)); die Fristen im Posteingang lesen die Zeit über
  `Mail_Service_Deadline::now()`, ohne Verhaltensänderung. <!-- intern -->
- E-Mail › Sortierung in *Was ist offen?*: Eine Nachricht ohne KI-Prüfung, deren Betreff oder Text einen Ausfall oder
  Stillstand mit eigenen Worten meldet (*ist ausgefallen*, *steht still*, *has failed*, *arızalandı*), steht unter
  *Bearbeiten* und *Zu prüfen* vorn, mit *Ohne KI-Prüfung: Hinweis auf Ausfall im Text – bitte prüfen*. Sie wird dabei nicht
  dringend und nicht in *Zuerst bearbeiten* aufgenommen, die Zahlen bleiben gleich. Massenmail, eigene Nachrichten und
  Texte wie *behoben* oder *nicht dringend* bleiben außen vor. Am selben Fälligkeitstag steht eine von der KI als dringend
  eingestufte Nachricht vor den anderen, auch in *Zuerst bearbeiten*. Ohne Datenbank-Update.
  [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- E-Mail › Sortierung in *Was ist offen?*: Ein ungelesener Sicherheitshinweis zu einem Konto (neue Anmeldung,
  Anmeldeversuch, Sicherheitswarnung, gesperrter oder geänderter Zugang) steht unter *Zu prüfen*, mit *Sicherheitshinweis
  zum Konto – direkt im Konto prüfen, nicht über Links der Nachricht, ob Sie es waren*, auch nach einer KI-Prüfung ohne
  Handlungsbedarf und wenn er nicht die neueste Nachricht seiner Reihe ist. Angeforderte Anmeldecodes und -links sowie
  Spamverdacht bleiben wie bisher. Wirkt sofort, ohne neue KI-Prüfung und ohne Datenbank-Update.
  [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- E-Mail › Antworten aus *Was ist offen?*: Wer eine dort geöffnete Nachricht beantwortet oder weiterleitet, findet auf
  der Seite des Versands nach der Annahme durch den Mailserver *Nächste offene: <Betreff>* und kommt mit einem Klick zur
  nächsten offenen Nachricht der Liste, ohne Umweg über die Liste; am Ende steht *Keine weitere offene Nachricht*, dazu
  *Zurück zur Liste*. Die beantwortete Nachricht kommt dabei nie wieder. Bei einem abgelehnten, teilweise abgelehnten
  oder unklaren Versand steht das Problem vorn, ohne Weiter; eine vorbereitete Antwort führt wie bisher zur *Nächsten
  vorbereiteten Antwort*. Versendet und gespeichert wird genau dasselbe wie bisher. Ohne Datenbank-Update.
  [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- E-Mail › Weiter aus *Zuerst bearbeiten*: Eine Nachricht, die auf der Startseite des Posteingangs unter *Zuerst
  bearbeiten* geöffnet wird, nennt jetzt wie in *Was ist offen?* die nächste: *Nächste offene: <Betreff>* führt in der
  Reihenfolge der Startseite weiter, auch über die fünf gezeigten hinaus, aber nur durch Fälliges, Dringendes und zu
  Beantwortendes; danach stehen *Keine weitere dringende Nachricht* und der Weg zu *Was ist offen?*. *Zurück zur Liste*
  und *Erledigt* führen zur Startseite zurück; Entscheidungen oben auf der Seite und eine dort begonnene Antwort behalten
  den Platz. Ohne Datenbank-Update. [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- E-Mail › Weiter ohne Entscheidung: Nach dem dringenden Teil führt *Nächste ohne Entscheidung: <Betreff>* nur durch
  die offenen Nachrichten, über die noch niemand entschieden hat, in der Reihenfolge von *Was ist offen?*; gerade
  entschiedene werden übersprungen. Als entschieden gilt eine Nachricht, wenn jemand die Anfrage übernommen oder wieder
  geöffnet hat (auch Kollegen), eine Frist bestätigt oder *Keine Frist* gewählt, eine Wiedervorlage oder einen Bedarf
  gesetzt hat; eine Markierung, eine Zuordnung, ein KI-Termin allein oder das Lesen zählen nicht. Der Weg beginnt über der
  Liste *Was ist offen?* und am Ende von *Zuerst bearbeiten*, auch nach dem Senden. Am Ende steht *Keine offene Nachricht
  ohne Entscheidung mehr*. Die Liste selbst bleibt unverändert. Ohne Datenbank-Update.
  [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- E-Mail › Posteingang: Ist im persönlichen Postfach nichts offen, in den Team-Postfächern aber schon, nennen Startansicht
  und *Was ist offen?* die Anzahl mit dem Weg dorthin („In Ihren Team-Postfächern: 3 offen. *Alle Posteingänge ›*“). Die
  Anzahl ist dieselbe wie unter *Alle Posteingänge › Was ist offen?*; die Standardauswahl bleibt das persönliche Postfach.
  [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- E-Mail › Nachricht: Eine Nachricht, die unter *Was ist offen?* steht, bietet oben auf ihrer Seite dieselben
  Entscheidungen wie ihre Zeile dort, mit derselben hervorgehobenen Handlung und denselben Namen (etwa *Wiedervorlage
  morgen*, *Frist bestätigen*, *Übernehmen* und *Nächste Handlung*). Danach bleibt die Seite offen und meldet, wo die
  Nachricht jetzt steht, mit *Rückgängig*; *Nächste offene* führt weiter wie zuvor. Unter *Vorgang* tragen dieselben
  Handlungen jetzt dieselben Namen; die private Erinnerung *Nur für mich* behält *Morgen*, *Nächste Woche* und
  *Entfernen*.
  [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- E-Mail › Nachricht: *Zurück zur Liste* führt an die Zeile der Nachricht statt an den Anfang der Liste. Unter *Vorgang*
  heißt die Schaltfläche für „Was zu tun ist“ jetzt *Speichern*; *Übernehmen* steht auf der Seite nur noch für das
  Übernehmen einer Team-Anfrage.
- E-Mail › Posteingang › *Was ist offen?*: Eine daraus geöffnete Nachricht nennt neben *Zurück zur Liste* die nächste
  offene Nachricht der Liste (*Nächste offene: <Betreff>*) und führt mit einem Klick dorthin, ohne Umweg über die Liste;
  am Ende steht *Keine weitere offene Nachricht*. Maßgeblich ist die Stelle, an der die Nachricht geöffnet wurde, auch
  wenn eine Entscheidung sie in der Liste verschiebt. Nach einer Entscheidung oder *Erledigt* bietet die Meldung *Weiter
  zur nächsten* an. Nichts springt von selbst weiter, und gelesen wird nur, was geöffnet wird.
  [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- E-Mail › Posteingang › *Was ist offen?* und *Zuerst bearbeiten*: Die nächste Handlung lässt sich direkt in der Zeile
  festlegen, ohne die Nachricht zu öffnen. Neben *Erledigt* steht die zum Grund passende Handlung (*Wiedervorlage
  morgen* bei einer Abholung ohne Nachricht, *Frist bestätigen* bei einem Tag der KI, *Übernehmen* bei einer offenen
  Team-Anfrage, *Vorschlag öffnen* bei einer vorbereiteten Antwort), unter *Nächste Handlung* die übrigen (Wiedervorlage,
  warten auf Kunde, Lieferant oder intern, Antwort nötig, intern bearbeiten, keine Frist). Danach bleibt die Liste an
  derselben Stelle; ein Hinweis nennt, wo die Nachricht jetzt steht, mit *Rückgängig*. Eine Wiedervorlage nach heute
  gilt auch bei einem verstrichenen Tag, den nur die KI gelesen hat, als Entscheidung: Die Nachricht steht bis dahin
  unter *Wir warten* und ist an ihrem Tag wieder fällig. Ohne KI-Aufruf, ohne Versand und ohne Datenbank-Update.
  [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- Artikel › Import, Herstellerpreisliste und Herstellerunterlagen: Absätze in den Karten dieser Seiten stehen im
  selben Abstand wie die übrigen Teile der Karte statt mit doppeltem Abstand; der Hinweis vor *Preisliste übernehmen*
  und die Erklärungen einer Formatregel rücken so zusammen. Ohne Datenbank-Update.
- Artikel › Import: Die Importseiten (Excel-Gesamtimport, die CSV-Importe je Bereich, Herstellerpreisliste und
  Herstellerunterlagen) stehen als Reiter über der Seite statt als Linkzeile; der gezeigte ist hervorgehoben und bleibt
  auf dem Smartphone in der seitlich verschiebbaren Reiterzeile sichtbar. Die Herstellerpreisliste führt jetzt auch
  zu den Herstellerunterlagen. Ohne Datenbank-Update.
- E-Mail auf dem Smartphone: Die Schaltflächen oben auf den Mail-Seiten (etwa *Meine Entwürfe* im Editor) und unter dem
  Ergebnis eines Versands sind so hoch wie die übrigen Bedienelemente des Posteingangs und lassen sich leichter tippen.
- E-Mail › Posteingang auf dem Smartphone: Der Bearbeitungsstand einer Nachricht eines Teampostfachs (*Offen*, *In
  Arbeit*) steht rechts neben *Erledigt* statt in einer eigenen Zeile; jede solche Nachricht braucht so eine Zeile weniger.
- E-Mail › Posteingang am Desktop: Absender, Bearbeitung und Eingangsdatum sind schmaler; Betreff und Handlungsbedarf
  erhalten den Platz. Bei 1280 px ist *Was ist offen?* so etwa ein Viertel kürzer.
- E-Mail › Posteingang: In den Listen steht bei Nachrichten von heute nur die Uhrzeit, bei solchen aus diesem Jahr Tag
  und Monat, sonst das Datum; Datum und Uhrzeit stehen vollständig im Tooltip. So bleibt auf dem Smartphone mehr Platz
  für den Absender. Der Platzhalter der Suche ist kürzer und wird auf dem Smartphone nicht mehr abgeschnitten.
- E-Mail › Posteingang › Aufräumen: Bietet ein Postfach nur *Behalten* und kein Verschieben an, nennt die Übersicht
  den Grund: Das Postfach ist mit keinem Mailserver verbunden, das Recht zum Verschieben fehlt (die Administration
  vergibt es unter *Postfächer verwalten*), oder es gibt keinen Archiv-, Spam- oder Papierkorbordner.
- Artikel › Artikel: Die Artikelliste nennt in der neuen Spalte *Hersteller* den Hersteller und darunter gedämpft
  Marke und Baureihe (die Marke nur, wenn sie anders heißt als der Hersteller); unter der Artikelnummer steht die
  Herstellernummer. Die Währung steht in der Preisspalte, die eigene Spalte *Währung* entfällt in der Liste; der
  CSV-Export behält seine Spalten. Ohne Datenbank-Update.
- Artikel › Artikel und Artikelauswahl: Auf dem Telefon (unter 768 px) zeigt die Artikelliste jeden Artikel als Block
  statt als Tabelle, die seitlich gescrollt werden musste: oben die Bezeichnung, darunter Artikelnummer, ID und Preis,
  dann Hersteller, Kategorie und Tags, unten Anheften und die Aktionen in fingergerechter Größe. *Alle auswählen*
  bleibt über der Liste. Ohne Datenbank-Update.
- Listen: Auf dem Telefon stehen Suchfeld, Leeren-Knopf und Kategorieauswahl in einer Zeile unter den Aktionen statt
  in zwei; die Liste beginnt damit bei Kontakten, Artikeln, Preisregeln, Lager und in der Auswahl rund 44 px höher.
  Suchfeld und Auswahl sind so hoch wie der Leeren-Knopf. Ohne Datenbank-Update.
- Artikel › Herstellerunterlagen: Geräte, die eine Tabelle mit Modellen als Spalten nur mit Baugröße oder Modellname
  nennt, werden jetzt auch unter einer Formatregel ohne Serie als neue Artikel vorgeschlagen: mit leerem Feld für die
  Artikelnummer, die Sie eintragen; erst dann lässt sich die Zeile wählen. Bezeichnung und Modellname kommen aus der
  Unterlage, eine Nummer wird nie erfunden; eine vergebene, doppelte oder fehlende Nummer legt nichts an und markiert
  die Zeile. Ohne Datenbank-Update. [Details](docs/documents.md#finding-the-items-of-a-document)
- Artikel › Herstellerunterlagen: Steht über den Baugrößen eines Datenblatts oder Katalogs eine Beschriftung, etwa der
  Name der Baureihe, lässt sich diese Zeile in der Formatregel jetzt ebenfalls als *Modellnamen/Baugrößen* lesen. Neue
  Geräte erhalten dann mit Baureihe auf Wunsch eine Artikelnummer aus Baureihe und Baugröße, ohne Baureihe ein Feld zum
  Eintragen, und die Baugröße als Modellname, statt die blanke Baugröße als Artikel- und Herstellernummer. Ohne
  Datenbank-Update.
- E-Mail › Vorbereitete Antworten abarbeiten: Der Filter *Antwort vorbereitet* (Schnellfilter neben den übrigen
  KI-Filtern und unter *Weitere Filter*) zeigt die Nachrichten, für die eine Antwort für Sie vorbereitet und noch nicht
  übernommen ist. Nach dem Übernehmen einer solchen Antwort führen der Editor und nach dem Senden die Seite der
  gesendeten Nachricht mit *Nächste vorbereitete Antwort* direkt zur nächsten (früheste Fristen zuerst, dann die
  ältesten). Ohne KI-Aufruf und ohne Datenbank-Update. [Details](docs/mail-inbox.md#antwort-vorschlagen)
- E-Mail › Antworten vorbereiten: Ältere Nachrichten, die noch eine schriftliche Antwort brauchen (etwa nach einer
  Abwesenheit), lassen sich jetzt gesammelt vorbereiten. *Was ist offen?* führt zu *Antworten für diese Ansicht
  vorbereiten*: Die Seite nennt, für welche offenen Nachrichten der gewählten Filter, für die Sie zuständig sind, eine
  Antwort vorbereitet würde (früheste Fristen zuerst, dann die ältesten), und warum die übrigen nicht. Erst ein Klick
  fordert sie an, höchstens 50 auf einmal und nur im heutigen Anteil des Tageslimits; was bis Tagesende nicht
  geschrieben ist, verfällt, und nichts wird später wiederholt. Beide Schalter der Antwortvorbereitung müssen
  eingeschaltet sein. Nichts wird gesendet oder in einen Entwurf übernommen. Ohne Datenbank-Update.
  [Details](docs/mail-inbox.md#antwort-vorschlagen)
- Artikel › Import: In der Vorschau stehen die Wahl, wie Listen der Datei übernommen werden (Ergänzen, Ersetzen,
  Leeren), und das Leeren einzelner Felder als schlichte Abschnitte unter einer Trennlinie statt in grauen Rahmen; die
  Hinweise sind besser lesbar, die Auswahl ist auf dem Telefon leichter anzutippen, und unter den Knöpfen ist Abstand.
  Ohne Datenbank-Update.
- Artikel › Import › Herstellerpreisliste: Die Vorschau gibt die Zeilen, die eine Liste offen lässt (ohne passenden
  Artikel, mehrere passende Artikel oder ein Widerspruch), als CSV-Datei in den Spalten des Artikelimports aus, mit Zeile
  und Grund. Für Zeilen ohne Artikel die eigene Artikelnummer eintragen und die Datei im Artikelimport (CSV) einlesen;
  beim erneuten Lesen der Liste erhalten die neuen Artikel ihren Listenpreis. Das Herunterladen ändert nichts, eine
  überholte Vorschau wird abgelehnt. Ohne Datenbank-Update.
  [Details](docs/product-data/README.md#empfehlung-für-die-externe-katalogarbeit)
- Artikel › Import und Produktdaten exportieren: Der Export „Für externe KI“ nennt den Hersteller auch in Attributen
  und Optionen mit Namen statt Nummer; Attribut- und Options-Importe nehmen den Namen in der Spalte `manufacturer` an.
  Ist er nicht eindeutig, steht die ID daneben, wie auf dem Artikelblatt.
- Artikel › Import › Produktdaten exportieren: Der Hinweis über dem Export nennt nur noch, welcher Inhalt zur
  Weitergabe gedacht ist; die Erklärungen zu Formaten und Varianten stehen zugeklappt unter „Mehr zu den Formaten“.
- Artikel › Herstellerunterlagen: Nennt eine Ersatzteil- oder Zubehörliste das Gerät nur im Beschreibungstext (etwa
  *Dichtung für Baugröße 32*), gibt die Formatregel dieser Spalte die Bedeutung *Beschreibung, die das Gerät nennt*,
  wahlweise mit der Baureihe der Baugrößen. Das Teil wird dem Gerät nur zugeordnet, wenn der Text genau einen Artikel
  des Herstellers eindeutig nennt; mehrere Geräte, Bereiche wie *0121–0161* und unbekannte Namen bleiben mit Grund
  zurückgestellt, und es wird nur ergänzt. Maßangaben wie *25 mm*, *DN 25*, *3/4"* oder *2,5 mm²* gelten nie als
  Modellname, ohne Baureihe auch reine Zahlen wie *25* nicht. Ohne Datenbank-Update.
  [Details](docs/documents.md#limits-of-the-take-over)
- Installation: Der Installationsassistent lässt sich auf dem Telefon bedienen. Jeder Schritt steht in einer Spalte in
  lesbarer Schrift, Eingabefelder und Knöpfe sind groß genug zum Antippen; am Computer bleibt alles wie bisher. Ohne
  Datenbank-Update.
- Artikel › Herstellerunterlagen: Der Fortschrittstext beim Hochladen in Teilen (*wird gesendet (50 %)*) steht in den
  Sprachdateien als gewöhnliches Format mit `%s` und `%%`, das die Übersetzungsprüfung lesen und jede Formatierung
  ohne Fehler einsetzen kann; die Anzeige bleibt gleich. <!-- intern -->
- E-Mail › KI-Auswertung: Die Tabellen der Auswertung heben Gruppen und Zwischensummen hervor, rücken Unterzeilen ein und
  zeigen die Zahlen rechtsbündig in einer schmalen Spalte; auf breiten Bildschirmen bleibt die Tabelle schmal, auf dem
  Telefon werden lange Begriffe getrennt statt mitten im Wort umbrochen. Die Seite *Künstliche Intelligenz* zeigt alle
  Zeiten im Datumsformat und in der Zeitzone der Person; beim Tageslimit nennt sie den Tageswechsel um 00:00 UTC mit der
  Uhrzeit bei der Person.
- E-Mail › KI-Auswertung: Die Zeile *Neue Hinweise nach Anlass* und die offenen Prüfungen im KI-Status des Postfachs
  lesen sich bei jeder Anzahl richtig (etwa „1 aus vorhandenen Nachrichten“, englisch „1 on arrival“), und unter der
  Tabelle steht auf der Postfachseite derselbe Abstand wie unter *Künstliche Intelligenz*.
- Administration › Mandanten: Ein neuer Mandant erhält seine Standardvorlage und sein Hauptlager in der Sprache dessen,
  der ihn anlegt (z. B. „Template“ und „Main warehouse“ auf Englisch), wie schon den Platzhalternamen; die Sprache des
  Mandanten bleibt Deutsch, bestehende Mandanten bleiben unverändert. Ohne Datenbank-Update.
- E-Mail › Posteingang: KI-Hinweis und Zusammenfassung stehen in einer Zeile unter einem einzigen „KI ·“
  („KI · Angebotsanfrage: …“), höchstens zweizeilig in jeder Breite und vollständig beim Aufklappen der Zeile; die
  Hinweise beginnen bündig unter der Vorschau. Ohne Datenbank-Update.
- Artikel › Herstellerunterlagen › Zubehör und Ersatzteile: Eine Formatregel kann die Geräte einer Liste ohne eigene
  Spalte aus den nummerierten Abschnittsüberschriften über den Teilen lesen (*Überschrift nennt die Geräte*,
  ohne Auswahl aus), etwa „1.1.1 Lüfter (Mod. 0140-0147-0260)“. Zugeordnet wird nur, was eindeutig vorhandene
  Geräte des Herstellers nennt; Vorschau und Notiz nennen die Überschrift, Zeilen ohne solche Überschrift oder mit
  unklarer bleiben mit Grund zurückgestellt, übernommen wird erst nach Bestätigung. Ohne Datenbank-Update.
  [Details](docs/documents.md#limits-of-the-take-over)
- Artikel › Herstellerunterlagen › Zubehör und Ersatzteile: Eine Formatregel mit der Spalte *Passend für* kann zwei
  weitere Schreibweisen lesen, jede einzeln einzuschalten und ohne Haken aus: *0140-0147* als die Geräte 0140 und 0147
  (nur wenn jedes Stück eindeutig ein vorhandenes Gerät nennt, nie als Bereich) und eine leere Zelle als alle Geräte, die
  die Liste nennt (nur wenn alle Angaben der Liste eindeutig sind und die Unterlage ganz gelesen ist; diese Bedeutung
  nimmt die Regel an und nennt auf Wunsch den Beleg in der Unterlage). Die Vorschau und die Notiz der Beziehung nennen,
  wie das Gerät gelesen wurde; Zweifelsfälle bleiben mit Grund zurückgestellt, übernommen wird erst nach Bestätigung.
  Bestehende Regeln lesen wie bisher. Ohne Datenbank-Update.
  [Details](docs/documents.md#limits-of-the-take-over)
- Artikel › Import › Herstellerunterlagen: Der Tabellenleser nennt zu jeder Zeile einer Ersatzteilliste die
  Abschnittsüberschrift darüber (etwa „3.2 Verdichter“), auch über einen Seitenwechsel hinweg; Grundlage dafür, dass
  eine Regel die Zuordnung einer Zeile aus ihrem Abschnitt ableiten kann. <!-- intern -->

### Fehlerbehebungen

- E-Mail › Auswahl einer ganzen Seite: Der Haken über einer Liste wählt nur deren Nachrichten aus (*Zuerst bearbeiten*,
  *Zum Aufräumen* und *Weitere Nachrichten* je für sich) und nennt genau so viele, wie er auswählt. Nachrichten *Zu prüfen*
  nennt er gesondert („1 zu prüfen: einzeln ankreuzen“); sie gehen wie bisher nur einzeln angekreuzt mit.
- E-Mail › Startseite des Posteingangs beim Blättern: Die Nachrichten unter *Zuerst bearbeiten* stehen auf keiner Seite der
  Liste darunter noch einmal; bisher kehrten die älteren unter ihnen auf einer späteren Seite zurück. *Weitere Nachrichten*
  und die Seitenzahl zählen die Liste ohne sie, die Gesamtzahl des Posteingangs bleibt. Ohne Datenbank-Update.
- Artikel › Herstellerunterlagen › Zubehör und Ersatzteile: Steht in einer Liste mit *Jedes Gerät eine Spalte* mitten in
  der Tabelle eine zweite Kopfzeile, etwa für eine weitere Baureihe mit anderen Baugrößen, werden diese Zeile und alle
  Zeilen darunter mit Grund zurückgestellt; bisher konnten ihre Teile den Geräten der ersten Kopfzeile zugeordnet werden.
  [Details](docs/documents.md#limits-of-the-take-over)
- Artikel › Übernahme aus Unterlagen: Neue Artikel aus einer Artikelregel nennen eine Zeile mit Teilenummer, aber ohne
  Bezeichnung, mit unklarer Zelle oder nicht lesbarer Angabe unter „ohne Vorschlag“ mit ihrem Grund; bisher fiel sie
  ohne Hinweis weg. Angelegt wird eine solche Zeile weiterhin nicht.
- Artikel › Import › Herstellerunterlagen: Zeilen einer Ersatzteilliste, deren Bezeichnung mittig über zwei Zeilen
  steht oder deren Angaben leicht versetzt in der Höhe stehen, werden als eine Zeile gelesen statt in mehrere Teile
  zerlegt; eine Tabelle, in der nur die Kopfzeile und eine einzelne Zeile eine Spalte mehr haben, wird mit den Spalten
  der übrigen Zeilen gelesen, statt ihre Seite als nicht gelesen zu melden.
- Artikel › Import › Herstellerunterlagen: Tabellen, deren Spaltenköpfe unter einer Abschnittsüberschrift (etwa
  „3.2 Verdichter“) oder über mehrere, leicht versetzte Zeilen stehen oder deren letzte Kopfzeile neben den Bezeichnungen
  die Baugrößen nennt, werden mit ihren Spaltenköpfen gelesen; bisher blieben sie ohne Köpfe, und keine Regel konnte
  ihre Spalten zuordnen.
- Artikel › Import › Herstellerunterlagen: Eine Seite, auf der sich die Spalten einer Tabelle nicht erkennen ließen, gilt
  nicht mehr als gelesen; die Unterlage heißt dann *teilweise gelesen* statt *gelesen*, zählt die Seite nicht mit („11 von
  12“) und nennt sie mit dem Grund. Bereits gelesene Unterlagen behalten ihren bisherigen Stand.
- E-Mail › Start: In sehr großen Postfächern (etwa 120.000 Nachrichten) baut sich die Startansicht wieder so schnell
  auf wie in 1.3.3; die Prüfung, ob eine spätere Antwort mit eigenem Termin den früheren ersetzt, brauchte seit den
  neuen Ansichten nach 1.3.3 dort mehrere Minuten. <!-- intern -->
- E-Mail › KI-Prüfung: Ist das Tageskontingent ausgeschöpft, nennt die Zeile zu den KI-Prüfungen (Posteingang und
  Postfach) auch zwischen Mitternacht und 1 Uhr (im Sommer 2 Uhr) den richtigen Zeitpunkt, ab dem es weitergeht; bisher
  stand dort in dieser Stunde ein Tag zu spät.
- E-Mail › Posteingang: Woher eine Frist stammt (etwa „morgen“ in der Mail vom 28.12.) und der Hinweis, das Datum zu
  prüfen, stehen wieder in der Zeile der Frist; was folgt, etwa *Antwort erbeten*, beginnt keine eigene Zeile mehr.
- E-Mail › Postfach: Ist der Abruf eines gemeinsamen Postfachs ausgeschaltet, zeigt ein nicht freigegebener Ordner
  wieder „nicht freigegeben“ statt „Abruf des Postfachs ausgeschaltet“; nur freigegebene Ordner nennen den
  ausgeschalteten Abruf.
- E-Mail › Posteingang › *Zuerst bearbeiten*: Was laut KI heute fällig ist, steht jetzt vor dringenden Nachrichten ohne
  Tag; ein Wort wie *dringend* oder *sofort* allein nennt keinen Tag. Anmeldelinks und Bestätigungscodes, deren
  Gültigkeit heute oder früher endet, erscheinen nicht mehr als fällige Aufgabe, ihr Hinweis zu Konto oder Sicherheit
  bleibt zu prüfen, auch in einem Team-Postfach, bis jemand ihn übernimmt. Nennt eine spätere Nachricht derselben Unterhaltung (Antwort-Kopfzeile, nicht derselbe Betreff) einen
  neuen Tag, etwa eine verschobene Abholung, gilt dieser. Ist der Tag einer Handlung ohne geschuldete Antwort vorbei
  (etwa eine Abholung), zeigt sie *Status prüfen* statt des alten nächsten Schritts. Gilt auch für vorhandene Nachrichten, ohne neuen KI-Aufruf und ohne Datenbank-Update.
  [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- Artikel › Artikellisten › PDF: Die Spalte der Artikelnummer heißt im deutschen PDF jetzt *Art.-Nr.* wie in den
  Belegen, statt fest *SKU*; im englischen bleibt *SKU*. Ohne Datenbank-Update.
- Artikel › Artikellisten › PDF: Der Hinweis auf dem Deckblatt, der Verweis auf die AGB und „Auf Anfrage“ bei Artikeln
  ohne Preis stehen im englischen PDF jetzt auf Englisch statt fest auf Deutsch. Ohne Datenbank-Update.
- Listen mit Beträgen (etwa Artikel, Belege, Shop-Bestellungen): Eine Zeile ohne Währung und spätere Beträge derselben
  Seite zeigten die Währung der Zeile davor; jede Zeile zeigt jetzt ihre eigene Währung. Ohne Datenbank-Update.
- Artikel › Herstellerunterlagen: Fußnotensterne hinter einem Modellnamen oder einer Nummer der Unterlage (etwa
  „T **“) gehen nicht mehr in Bezeichnung, Modellname oder Artikelnummer neuer Artikel ein; eine Zelle nur aus Sternen
  schlägt keinen Artikel vor. Ohne Datenbank-Update.
- Artikel › Artikellisten › PDF: In der Matrix der Ausstattungsoptionen stehen *auf Anfrage* und *STD* im englischen
  PDF jetzt auf Englisch (*on request*, *std.*) statt fest auf Deutsch. Ohne Datenbank-Update.
- Artikel › Herstellerunterlagen › Zubehör und Ersatzteile: Nennt eine Zelle *Passend für* mehrere Geräte in einer
  Angabe, als Liste oder Bereich (etwa *0140-0147*), nennt das zurückgehaltene Teil jetzt diesen Grund statt „Zu diesem
  Gerät gibt es keinen Artikel“; zugeordnet wird es wie bisher keinem der Geräte. Ohne Datenbank-Update.
  [Details](docs/documents.md#limits-of-the-take-over)

## 1.3.3 – 31.12.2026

Release der gemeinsamen Entwicklungslinie (Tag `1.3.3`): Fehlerbehebungen, Sicherheitskorrekturen und
Verbesserungen seit 1.3.2, vor allem die Verarbeitung von Herstellerunterlagen mit geprüfter Übernahme in Artikel,
Ersatzteile und Zubehör, öffentliche Bezugsbedingungen erst nach Freigabe, Wortlaut von Bedingungen und Merkmalstiteln
in weiteren Sprachen sowie der Posteingang als Arbeitsplatz mit Fristen, Art der Rückmeldung, Zustellberichten und
Antwortvorschlägen. Neun SQL-Migrationen `1.3.1-1.3.3/001`–`009` legen neue Tabellen, leere oder vorbelegte Spalten
und einen Index an; bestehende Daten ändern sie nicht. Veröffentlicht als Quellcodearchiv des Tags; nach dem Entpacken
`composer install --no-dev`. Upgrade Schritt für Schritt: [docs/upgrade-1.3.3.md](docs/upgrade-1.3.3.md);
Release-Notizen: [docs/release-1.3.3.md](docs/release-1.3.3.md).

### Verbesserungen

- E-Mail › KI-Auswertung: Die Seite *Künstliche Intelligenz* zeigt Administratoren mit *KI-Auswertung anzeigen* je
  gemeinsamem Postfach, für die persönlichen Postfächer zusammen und für das ganze Unternehmen die KI-Hinweise (ältere
  und aktuelle Prüfungen, offene, nach Auslöser und nach Art der nötigen Rückmeldung), die fehlgeschlagenen Prüfungen
  nach Ursache und die erwarteten Antwortvorschläge: vorbereitet nach Stand oder mit dem Grund, warum keiner vorbereitet
  wurde. Fehlgeschlagene Aufrufe ohne gespeicherte Ursache (vor dem 17.12.2026) stehen in einer eigenen Zeile. Auf der
  Seite eines Postfachs sehen seine Mitglieder dieselben Hinweise und ihre eigenen Vorschläge. Gezählt wird nur auf
  Anfrage, mit Uhrzeit des Stands; bei vielen Nachrichten dauert das einige Sekunden, die Seiten selbst laden so schnell
  wie bisher. Dauert das Zählen länger, als der Server für eine Seite zulässt (höchstens 25 Sekunden), bricht es ab: Die
  Seite zeigt dann keine Teilzahlen, sondern bittet, es später erneut zu versuchen. Nur lesend, ohne KI-Aufruf und ohne
  Datenbank-Update.
- E-Mail › Antworten vorbereiten: Wurde eine Antwort nicht automatisch vorbereitet, weil die KI-Prüfung oder Übernahme
  länger als einen Tag zurückliegt oder vor dem Einschalten der Antwortvorbereitung war, nennt der Hinweis jetzt auch,
  dass ein Vorschlag jederzeit unten mit „Vorschlag schreiben“ angefordert werden kann. Ohne Datenbank-Update.
- E-Mail › Aufräumen: Die Filter der Aufräumansicht hängen ihre Werte zitiert an, statt sie in zusammengesetzte Ausdrücke
  einzusetzen, wie schon der Rangfilter der offenen Ansicht; das Ergebnis bleibt gleich. <!-- intern -->
- E-Mail › Posteingang: Jede Zeile nennt jetzt die gespeicherte KI-Zusammenfassung, eine Frist, was entschieden ist,
  den Antwortstand und den nächsten Schritt, nicht mehr nur die ersten fünf Anliegen; auf dem Telefon ist die
  Zusammenfassung auf zwei Zeilen gekürzt. Nachrichten, die von Hand zu prüfen sind (etwa nur ein Anhang oder kein
  eigener Text), bieten „Original öffnen“ an, und der Anhangszähler führt zu den Anhängen der Nachricht. Wirkt die
  Zusammenfassung wie Zugangsdaten, wird sie nicht angezeigt. Ohne Datenbank-Update.
- Website › Produktfeed und Kategorielisten: Bilder und Freigabe der Artikel werden gebündelt gelesen statt einzeln je
  Artikel. Ein Produktfeed mit rund 500 Artikeln braucht 43 statt 2.710 Datenbankabfragen und entsteht in etwa 0,1 statt
  0,4 Sekunden; sein Inhalt bleibt unverändert.
- Website und eBay › Merkmale: Produktseite, Kategorielisten, Filter und Produktvergleich, Produktfeed und
  strukturierte Daten zeigen die Titel von Merkmalen und Merkmalgruppen in der Sprache der Website, die
  eBay-Artikeldatei in der Sprache des eBay-Kontos; ohne Übersetzung bleibt der Titel der Hauptsprache. Die Suche einer
  Website findet einen Artikel auch über die übersetzten Titel. Filterlinks, Vorlagen und Zuordnungen nach Titel bleiben
  unverändert.
- E-Mail › Posteingang: Die Vorschau einer Zeile wird nur noch dort auf Zugangsdaten und Codes geprüft, woher sie stammt,
  mit reichlich Abstand darüber hinaus. Lange Nachrichten voller solcher Wörter bremsen die Liste nicht mehr (200 solche
  Zeilen etwa 0,3 statt 3 Sekunden). Steht ein Code erst weit hinter der Vorschau, bleibt die Vorschau sichtbar und zeigt
  ihn nicht; vor einer KI-Prüfung wird weiterhin der ganze Text geprüft. Ohne Datenbank-Update.
- E-Mail › Posteingang: Unter der Liste wählen Sie bei *Anzeigen*, wie viele Nachrichten eine Seite zeigt: 50, 100 oder
  200. Die Wahl gilt auf diesem Gerät für den Posteingang, *Was ist offen?* und *Aufräumen* und beginnt die Liste wieder
  auf der ersten Seite; ohne eigene Wahl bleiben es 50. *Mit KI prüfen* prüft weiterhin höchstens 55 Nachrichten auf
  einmal: Sind mehr angehakt, sagt das die Auswahlleiste vor dem Absenden, und es wird nichts geprüft statt einer
  gekürzten Auswahl. Ohne Datenbank-Update.
- E-Mail › Was ist offen?: Die erste Zahl nennt die tatsächlich offenen Aufgaben (fällig, dringend, Antwort nötig,
  Bearbeiten); Warten, Rückmeldung prüfen und Zu prüfen zählen getrennt, die Startansicht nennt zusätzlich Aufräumen,
  Information und Erledigt. Eine Geschäftskategorie allein (etwa Bestellung) erzeugt bei neueren KI-Ergebnissen ohne
  erkannten Antwort- oder Handlungsbedarf keine Aufgabe mehr, sondern steht unter *Zu prüfen*; Fristen, Wiedervorlagen,
  Entscheidungen, Zuständigkeiten, Dringendes, Rückruf, Handlung und *Wichtig* bleiben Aufgaben. Ältere Ergebnisse
  bleiben unverändert, nichts wird neu geprüft. Eine Bestellung oder ein Auftrag, den wir bearbeiten müssen, gilt für
  neue Prüfungen als Handlung, auch ohne ausdrückliche Bitte.
- E-Mail › Was ist offen?: Eine Unterhaltung steht in einer Zeile: Eine frühere Nachricht, die nur auf eine Antwort
  wartet, steht bei der späteren Nachricht der anderen Seite, die darauf antwortet, und wird dort mit Link genannt;
  ist die spätere erledigt, steht die frühere wieder für sich. Nichts wird erledigt oder verschoben.
- Website, eBay und Shop-Angebote › Bezugsbedingungen: Produktseite, Kategorielisten, Filter und Produktvergleich,
  Produktfeed und strukturierte Daten zeigen Bezeichnung und Norm einer Bezugsbedingung in der Sprache der Website, die
  eBay-Artikeldatei in der Sprache des eBay-Kontos und ein Angebot aus einer Shop-Anfrage in dessen Sprache; ohne
  Übersetzung bleibt der Text der Hauptsprache. Filterlinks bleiben in jeder Sprache gültig.
- Artikel › Merkmale: Die Titel von Merkmalen und Merkmalsgruppen lassen sich in den weiteren Sprachen von Websites und
  Belegen übersetzen, einmal je Schlüssel oder Gruppentitel für alle Artikel des Mandanten; ein Merkmal ohne Schlüssel
  behält seinen Titel. Kundenbelege und Bestellungen drucken die Titel in der Sprache des Belegs; ausgestellte Belege
  behalten ihren Text, das Datenblatt bleibt in der Hauptsprache, und der Datenexport enthält die Übersetzungen.
- Artikel › Herstellerunterlagen: Nach einer Übernahme führt *Produktprüfungen der übernommenen Artikel* zur
  Artikelliste mit genau den Artikeln, die diese Übernahme geändert oder angelegt hat, und ihren offenen Prüfhinweisen;
  der Filter steht als *Import* über der Liste und lässt sich zurücksetzen. Jeder übernommene Bereich steht mit seinen
  Artikeln auch unter *Letzte Importe* der Importseite, gekennzeichnet als *Herstellerunterlagen*. Ohne Datenbank-Update.
- Website › Produktfeed und Produktseite: Technische Merkmale, die die Produktseite zeigt, stehen jetzt auch im
  Produktfeed (Google Merchant Center, Produktdetails) und in den strukturierten Daten der Produktseite (schema.org).
  Übertragen werden nur Werte, die für den Produktfeed öffentlich sind, bei freigegebener Bezugsbedingung und ohne
  Widerspruch; Werte aus Import, KI, Unterlagen oder Datensätzen erst nach ihrer Prüfung. Jeder Betriebspunkt steht mit
  seiner Bedingung und Einheit für sich; Schlüssel, Herkunft und Quellen bleiben intern.
- Artikel › Bezugsbedingungen: Bezeichnung und Norm einer Bezugsbedingung lassen sich in den weiteren Sprachen von
  Websites und Belegen übersetzen, auch wenn die Bedingung schon verwendet wird oder öffentlich ist; eine Übersetzung
  ändert nur den Wortlaut, nie die Messbedingungen. Kundenbelege und Bestellungen drucken sie in der Sprache des Belegs,
  ohne Übersetzung im Text der Hauptsprache; ausgestellte Belege behalten ihren Text, das Datenblatt bleibt in der
  Hauptsprache. Eine neue Revision übernimmt die Übersetzungen, und der Datenexport enthält sie.
- E-Mail: Der Filter des Arbeitsrangs heißt jetzt *Dringende Vorgänge*, der KI-Schnellfilter *Als dringend
  eingestuft*; bisher hießen beide *Dringend*. Der Grund in der Zeile bleibt *Dringend*.
- Verwaltung › Benutzer › Benutzerrechte: Auf dem Smartphone erscheint jeder Bereich als Block mit seinen Rechten in zwei
  Spalten und deren Namen neben den Kästchen, statt dass die Tabellen seitlich scrollen; Bildschirmleser nennen zu jedem
  Kästchen Bereich und Recht.
- Artikel › Import: Die Tabellen der Importvorschau und der Übernahme von Herstellerunterlagen richten ihre Spalten nach
  dem Inhalt: Zeilennummern und Mengen bleiben schmal, Gründe und Hinweise erhalten die übrige Breite und brechen auf dem
  Smartphone zwischen den Wörtern statt mitten im Wort um.
- Die alte Inventurseite unter Artikel (nur über die Adresse erreichbar, ohne Tabelle seit 1.1.3) ist mit ihren Ansichten,
  Modellen und Texten entfernt; die Inventur läuft über das Lagerbuch. Gespeicherte Daten bleiben unverändert. <!-- intern -->
- Die alten Aktionen zum Bearbeiten, Anlegen und Kopieren von Artikeln unter den Attributen und Optionen (nur über die
  Adresse erreichbar; das Bearbeiten brach ab) sind entfernt und antworten als nicht vorhanden. Artikel werden in der
  Artikelliste angelegt und kopiert, Attribute und Optionen im Artikel und über den Import gepflegt. Gespeicherte Daten
  bleiben unverändert. <!-- intern -->
- E-Mail › Was ist offen?: Beantworten Sie die Nachfrage eines Kunden zu einer früheren Nachricht, gilt auch die frühere
  als beantwortet, wie in der Unterhaltung auf der Nachrichtenseite; sie steht nicht mehr unter *Antwort nötig*,
  *Rückmeldung prüfen* oder *Unbeantwortet*. Ihre eigene Frist, Handlung, Dringlichkeit und Entscheidung bleiben sichtbar,
  und nichts wird dadurch erledigt. Ohne KI und ohne Datenbank-Update. [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- Artikel › Herstellerunterlagen: Ersatzteil- und Zubehörlisten mehrerer Geräte werden je Teil zugeordnet. Die
  Formatregel nennt eine Spalte *Passend für* mit einem oder mehreren Geräten je Teil, oder jedes Gerät steht als eigene
  Spalte mit Kreuz oder Menge. Die Vorschau zeigt jedes Teil mit seinem Gerät; ein Gerät, das keinem oder mehreren
  Artikeln des Herstellers entspricht, und unklare Zellen werden zurückgestellt. Wie bisher werden nur fehlende
  Beziehungen ergänzt. [Details](docs/documents.md#limits-of-the-take-over)
- Verkauf, Einkauf und Vorgänge › Positionen: Die Positionsliste eines Entwurfs liest die Artikel ihrer Positionen für
  die Hinweise zu Sperre, Produktstatus, Sonderpreis und Lieferantenpreis jetzt mit einer Abfrage statt mit einer je
  Position; lange Positionslisten laden dadurch schneller.
- Artikel › Shop und Übersetzungen: Die Editoren der kurzen Shop-Beschreibung und der Mini-Beschreibung sind niedriger
  als der der langen Beschreibung und zeigen etwa neun Zeilen; so passen die Texte besser auf eine Bildschirmseite.
- E-Mail › Was ist offen? und Aufräumen: Automatische Benachrichtigungen und Listenmails aus der Firma eines bekannten
  Kontakts gehen nicht mehr ungeprüft mit *Alle*, sondern stehen mit ihrem Grund unter *Zu prüfen*; eine persönliche
  Nachricht von dort, die seit einem Arbeitstag ohne Antwort ist, erscheint unter *Rückmeldung prüfen*. Zur Firma gehört
  ein Absender, wenn seine Domain die einer gespeicherten Adresse des Kontakts und zugleich die seiner Website ist;
  Freemail-Domains, die eigene Firma und das eigene Postfach zählen nie, und die Firma wird nur Benutzern genannt, die
  Kontakte sehen dürfen. Antworten in einer Unterhaltung, deren Nachricht einem Datensatz zugeordnet ist oder einen
  Vorgang hat, werden nicht mehr zum Aufräumen vorgeschlagen und vor dem Verschieben erneut geprüft. Gilt auch für
  vorhandene Nachrichten, ohne KI und ohne Datenbank-Update. [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- Artikel › Herstellerunterlagen: Ersatzteil- und Zubehörlisten tragen ihre Teile beim Gerät ein. Eine Formatregel
  *Zubehör und Ersatzteile* nennt die Spalte der Teilenummern, wahlweise Menge und Empfehlung; das Gerät wird einmal je
  Datei gewählt und nur vorgeschlagen, wenn der Dateiname genau einen Artikel des Herstellers nennt. Die Vorschau zeigt
  neue und schon eingetragene Teile sowie zurückgestellte Zeilen; übernommen werden nur neue Beziehungen, sie gelten
  sofort, und Menge, Empfehlung und Fundstelle stehen in ihrer Notiz. Nichts wird geändert oder entfernt, Preise werden
  nicht gelesen. [Details](docs/documents.md#limits-of-the-take-over)
- E-Mail › Posteingang: Die Startansicht liest die Nachrichten des Postfachs nur noch einmal statt in sechs
  Durchgängen, und die Freigabe der KI-Hinweise wird je Abfrage einmal statt für jede Nachricht geprüft. Bei 100 000
  Nachrichten öffnet sie sich so etwa vier- bis sechsmal schneller; Inhalt, Reihenfolge und Zahlen bleiben gleich.
  Ohne Datenbank-Update. [Details](docs/mail-inbox.md#scale-measurements-vm-159)
- Artikel › Import und Produktdaten exportieren: Ist ein Hersteller-, Marken- oder Baureihenname, ein Steuersatz, eine
  Einheit oder ein Kategoriepfad nicht eindeutig, behält der Export die Namensspalte und schreibt nur in diesen Zeilen
  die ID daneben. Der Import nimmt Name und ID zusammen an: die ID wählt unter gleichnamigen Einträgen, passt sie nicht
  zum Namen, wird die Zeile abgelehnt. Ohne ID bleibt ein mehrdeutiger Name ein Fehler. Siehe
  [Produktdaten](docs/product-data/README.md).
- Artikel › Import › Produktdaten exportieren und Artikelliste › Exportieren: Der Hinweis sagt, dass zur Weitergabe
  außerhalb des Unternehmens nur der Inhalt „Für externe KI“ gedacht ist; die anderen Inhalte können interne Angaben
  enthalten, etwa Werte an internen Betriebspunkten.
- E-Mail › Posteingang auf dem Smartphone: Suche und *Suchen* stehen in einer Zeile, die Häkchen der Suche und die
  KI-Schnellfilter erscheinen mit *Weitere Filter* oder solange einer gesetzt ist, und die Ansichten stehen in einer
  seitlich verschiebbaren Zeile mit der gewählten Ansicht im Blick. Die erste Nachricht beginnt so schon im ersten
  Bildschirm. [Details](docs/mail-inbox.md#read-state-search-and-filters)
- Artikel › Import › Produktdaten exportieren: Der KI-Export nennt bei Merkmalswerten unter einer veröffentlichten
  Bezugsbedingung diese als `Schlüssel@Revision` und mit dem Text, den die Website zeigt (Spalte `conditiontext`, nur
  zum Lesen). Werte ohne Bezugsbedingung erscheinen auch neben einem internen Betriebspunkt, und das Zurückspielen ordnet
  sie dem gespeicherten Wert ohne Bezugsbedingung zu. Die Profile *Allgemein* und *Technik* enthalten weiter auch Werte
  an internen Betriebspunkten und sind nicht für Leser außerhalb des Unternehmens gedacht
  ([Produktdaten](docs/product-data/README.md)).
- E-Mail: Zustellberichte von Mailsystemen werden je Empfänger ausgewertet (fehlgeschlagen, teilweise fehlgeschlagen,
  verzögert). Nennt ein Bericht eine aus dem Postfach gesendete Nachricht, steht er ungelesen unter *Zu prüfen* und
  geht beim Aufräumen nicht mit *Alle*; Berichte ohne diesen Bezug werden nur gekennzeichnet. Die Nachricht zeigt
  die betroffenen Empfänger und verlinkt die betroffene Nachricht, die ihrerseits auf den Bericht hinweist. Der
  Versandstatus, die Zuordnung und der Vorgang bleiben unverändert; erkannt wird nur am Inhalt des Berichts, nie am
  Anhangstyp, Absender oder Betreff. Gilt für neu abgerufene Berichte.
  [Details](docs/mail-inbox.md#message-page)
- E-Mail › Was ist offen?: Bittet eine Nachricht nur um einen Rückruf, ist *Zurückrufen* mit der Telefonnummer die
  Hauptaktion der Zeile, sofern die Nummer beim zugeordneten Kontakt oder beim Kontakt des Absenders gespeichert ist und
  man Kontakte sehen darf; sonst erscheint kein Anruf-Link, und aus dem Text wird keine Nummer übernommen. Die Art der
  Rückmeldung steht in dieser Zeile nur noch einmal, im Grund. [Details](docs/mail-inbox.md#ai-hints-e41)
- E-Mail › KI-Hinweise: Die KI nennt bei neuen Prüfungen, welche Rückmeldung nötig ist, auch mehrere zugleich:
  schriftlich antworten, Rückruf, eine andere Handlung (etwa eine Antwort über ein Portal) oder interne Arbeit. Liste
  und Nachricht zeigen das statt nur „Rückmeldung nötig“; unter *Was ist offen?* steht ein erbetener Rückruf als
  *Rückruf erbeten* ohne hervorgehobenes *Antworten*, eine Handlung oder interne Arbeit als zu bearbeiten, auch nachdem
  eine Antwort gesendet wurde. Ein technischer Ablauf eines Downloads ist keine Frist mehr. **Geändertes Verhalten:**
  Antworten ohne Anfrage werden nur noch vorbereitet, wenn eine schriftliche Antwort nötig ist; ältere KI-Ergebnisse
  ohne diese Angabe bereiten wie bisher vor und werden nicht automatisch neu geprüft. Antwortvorschläge nennen
  ein Ergebnis, das erst noch zu prüfen ist, nie als feststehend und fragen bei widersprüchlichen Angaben nach.
  Antwortvorschläge auf Anfrage bleiben für jede Nachricht möglich; nichts wird automatisch gesendet. Datenbank-Update
  007. [Details](docs/mail-inbox.md#ai-hints-e41)
- E-Mail: Fristen, Antwort- und Weiterleitungszeilen, Grußformeln und Anreden werden neben Deutsch und Englisch auch auf
  Türkisch erkannt (etwa *cumaya kadar*, *yarın*, *Saygılarımla*, *Kimden:*), mit den Endungen, die das Türkische
  anhängt, und keinen anderen: *pazarlama* nennt keinen Sonntag; unklare Angaben ergeben weiterhin keinen Tag. Weitere Sprachen lassen sich an einer Stelle ergänzen. Gilt für neu geprüfte Nachrichten sofort.
  [Details](docs/mail-inbox.md#vorgang-und-wiedervorlage)
- E-Mail: Der neue Wartungsbefehl `application/cli/mail-maintenance.php --task=deadlines --client=<id>` liest die Tage
  gespeicherter KI-Fristen je Mandant ohne KI-Aufruf neu aus ihren Worten; ohne `--apply` zählt er nur, mit `--apply`
  liest er neu, ändert, was beim Schreiben noch zu ändern ist, und listet jede Änderung ohne Inhalte. Von Personen
  bestätigte oder entfernte Fristen bleiben unverändert, auch wenn das während des Laufs geschieht; solche Fälle meldet
  er, statt sie zu überschreiben. Der Befehl ist wiederholbar und läuft nie während eines Updates.
  [Details](docs/mail-inbox.md#vorgang-und-wiedervorlage) <!-- betrieb -->
- E-Mail › Was ist offen?: Bestätigte Fristen und Wiedervorlagen stehen vor Fristen, die nur die KI genannt hat. Unter
  *Zuerst bearbeiten* folgen auf sie die dringenden Nachrichten und erst danach die reinen KI-Fristen, sodass ältere
  KI-Fristen aktuelle Vorgänge nicht mehr verdrängen. Hat eine Person *Wir warten*, *Wir müssen antworten* oder *Interne
  Bearbeitung* festgelegt, macht eine unbestätigte KI-Frist die Nachricht nicht mehr fällig; die Frist bleibt als Hinweis
  sichtbar, bis jemand sie bestätigt. Nichts wird ausgeblendet oder erledigt. Gilt sofort für vorhandene Nachrichten,
  ohne neue KI-Prüfung.
- Artikel › Import: Die Vorschau einer Mappe oder eines ZIP-Archivs listet jeden geänderten Merkmalswert mit Blatt,
  Zeile, Artikel, Merkmal, Bezugsbedingung, bisherigem und neuem Wert samt Einheit. Sie markiert Werte, die geprüft
  waren, aus einer Unterlage stammen oder von Hand eingetragen wurden; die Datei bleibt maßgeblich, der bisherige Wert
  bleibt im Verlauf.
- E-Mail › Aufräumen: Keine Nachricht steht mehr zugleich unter *Was ist offen?* und unter *Aufräumen*. Eine ungelesene
  Benachrichtigung oder Listennachricht, die zu prüfen ist (etwa die neueste einer neuen Reihe oder eine mit
  Geschäftshinweis), steht nur unter *Was ist offen?* und kommt erst nach dem Lesen unter *Aufräumen › Zu prüfen*;
  Gruppen, Zahlen und das Verschieben aller schließen sie bis dahin aus.
- E-Mail › KI-Hinweise: Die Prüfung auf Zugangsdaten nennt neben ihrem unveränderten Ergebnis die Art des Fundes
  (Zugangsdaten, Passwort, Code, Anmeldewert oder Grenze), nie den Wert; Grundlage für die Auswertung der vor der
  verschärften Prüfung übertragenen Nachrichten. <!-- intern -->
- E-Mail › Aufräumen: Eine Nachricht, deren KI-Prüfung zwischen dem Klick und dem Verschieben fertig wird und sie als
  dringend, geschäftlich, mit Rückmeldung oder mit einer Frist außerhalb von Werbung einstuft, bleibt im Posteingang
  (*geschützt*); das gilt auch für Gruppen, alle Seiten, alle Posteingänge und zwischen den Befehlen einer großen Liste.
- E-Mail › Aufräumen: Automatische Benachrichtigungen und Listen-Nachrichten gehen nicht mehr allein wegen ihrer
  Kopfzeilen mit *Alle* oder ihrer ganzen Gruppe. Spricht etwas Gespeichertes für einen geschäftlichen Inhalt, bleiben
  sie einzeln *zu prüfen* und nennen den Grund: eine Antwort auf eine eigene Nachricht, ein schon beantworteter
  Absender, eine Reihe mit früherem Vorgang oder das KI-Ergebnis *Sonstiges* („KI: keine Werbung“). Ohne KI-Ergebnis
  gehen sie nur mit *Alle*, wenn ihre Reihe zur Routine gehört (schon mehrfach gelesen), sonst sind sie „noch nicht mit
  KI geprüft“. Eine solche Reihe lässt sich in ihrer Gruppenansicht mit *Diese N zum Aufräumen freigeben* gemeinsam
  aufräumen: Das gilt genau für die angezeigten Nachrichten, neue der Reihe bleiben zu prüfen, und Nachrichten mit
  Dateien, Frist oder geschäftlichem Bezug bleiben geschützt. Ungelesen stehen sie in *Was ist offen?* unter *Zu
  prüfen*. Das gilt sofort auch für vorhandene Nachrichten, ohne neue KI-Prüfung. Details in
  [docs/mail-inbox.md](docs/mail-inbox.md).
- E-Mail › Was ist offen?: Werbung, zu der die KI weder eine Rückmeldung noch Dringlichkeit sieht, steht nicht mehr
  zusätzlich unter *Was ist offen?*, auch nicht mit einer Aktionsfrist oder einem unklaren Hinweis; sie wird nur unter
  *Aufräumen › Zu prüfen* geprüft. Behalten, als wichtig markiert, übernommen, zugeordnet oder mit einem Vorgang bleibt
  sie offen. Eine Antwort auf eine eigene Nachricht gilt nie allein nach der KI-Einstufung als Werbung: Bezieht sie sich
  technisch auf eine Nachricht des Postfachs (In-Reply-To oder References, nie nach Betreff oder Absender), steht sie
  ungelesen unter *Zu prüfen* und geht beim Aufräumen nicht mit *Alle*; Spamverdacht bleibt davon ausgenommen. Gilt
  sofort für vorhandene Nachrichten, ohne neue KI-Prüfung.
- E-Mail › KI-Hinweise: Die KI ordnet neue Nachrichten nach ihrem Anliegen ein, nicht nach Absender oder Versandweg.
  Werbung über Plattformen, Verbände oder Partner gilt als Werbung. Eine Nachricht zu einem konkreten Vorgang ist keine
  Werbung, auch wenn sie automatisch kommt oder Werbung enthält: Anfragen und Nachrichten von Personen über eine
  Plattform, Buchungen, Dateiübertragungen (bereitliegende Dateien mit Ablaufdatum als Frist, fehlgeschlagene eigene
  Übertragungen mit Rückmeldung) sowie Konto-, Rechnungs- und Sicherheitsmeldungen. Solche Nachrichten bleiben damit
  über die bestehenden Sperren im Posteingang. Als Frist gilt nur, was wir selbst bis zu einer Zeit tun müssen;
  Zusagen des Absenders, Preisgültigkeiten und Werbedruck („nur bis Sonntag“) sind keine Frist. Vorhandene
  KI-Ergebnisse und bestätigte Fristen bleiben unverändert; es wird nichts automatisch neu geprüft.
- E-Mail › Liste: *KI · manuell prüfen* nennt kurz den Grund (Zugangsdaten vermutet, Inhalt nur im Anhang, kein
  eigener Text, Text nicht lesbar). Die Vorschau zeigt bei vermuteten Zugangsdaten oder Codes keinen Text, sondern
  „Vorschau ausgeblendet“ (dieselbe Prüfung wie vor der KI; die Nachricht selbst bleibt unverändert). Als Klartext
  gesendeter HTML-Quelltext erscheint in der Vorschau als lesbarer Text, CSS-Regeln am Textanfang entfallen; gewöhnlicher
  Klartext bleibt, wie er ist.
- Große Herstellerunterlagen: Grundlage für das Lesen umfangreicher Kataloge und Preislisten im Hintergrund, in Teilen
  von fünf Seiten, mit Prüfung der Rechte und der Prüfsumme vor jedem Lesen; noch ohne Oberfläche
  ([Beschreibung](docs/documents.md#large-manufacturer-documents)). <!-- intern -->
- Große Herstellerunterlagen lassen sich mit `application/cli/source-import.php` aus einem festen Ordner der
  Installation in die Dokumente übernehmen und einem Lesevorgang der Artikel zuordnen; der Befehl zeigt auch, wie weit
  jede Datei gelesen ist ([Beschreibung](docs/documents.md#large-manufacturer-documents)). <!-- betrieb -->
- Artikel › Import › Herstellerunterlagen: Mehrere PDF-Kataloge, Preislisten und Datenblätter eines Herstellers lassen
  sich im Browser auf einmal hochladen, auch große Dateien bis zur Grenze des Hintergrundlesers; ein Teil, den eine
  unterbrochene Verbindung verliert, wird erneut gesendet. Die Dateien kommen privat in die Dokumente des Unternehmens
  und in den offenen Lesevorgang des Herstellers, und die Seite zeigt je Datei, wie weit sie gelesen ist. Wer die Seite
  verlässt, solange noch gesendet wird, wird vorher gefragt. Hochladen
  dürfen Personen, die Artikel bearbeiten und die Dokumente des Unternehmens verwalten; der Dokumentenspeicher muss als
  geschützt bestätigt sein ([Beschreibung](docs/documents.md#large-manufacturer-documents)).
- Artikel › Import › Herstellerunterlagen: Eine gelesene Unterlage öffnet aus der Dateiliste ihre Übernahme. Je Bereich
  wird eine geprüfte Formatregel des Herstellers gewählt (eine einzige ist vorgewählt, ungeprüfte lassen sich dort
  freigeben); die Seite zeigt neue Artikel für Zeilen ohne Artikel, technische Merkmalswerte, Listenpreise und
  Artikelfelder mit Änderungen, Konflikten und zurückgehaltenen Zeilen. Eine Bestätigung übernimmt alle gewählten
  Bereiche; jeder wird dabei erneut gelesen und nur übernommen, wenn er der gezeigten Vorschau entspricht. Einkaufs-
  und Verkaufspreise ändern sich nicht; der Link zur Excel-Preisliste des Herstellers bleibt auf der Seite.
  Formatregeln entstehen auf derselben Seite aus den gelesenen Spalten: Je Spaltenkopf mit Beispielwerten wird die
  Bedeutung gewählt (Artikelfeld, Preis oder technisches Merkmal mit Einheit und Bezugsbedingung, bei Modellen in
  Spalten je Zeile), dazu Zahlenformat, Währung und Preiseinheit; gespeichert ist die Regel geprüft und gewählt, eine
  Änderung wird ihre nächste Revision. Ein neuer Hersteller braucht so keine vorbereiteten Regeln mehr. Bei langen
  Unterlagen zeigt die Liste bis zu 60 Einträge; weitere findet eine Suche, ohne dass gewählte Bedeutungen verloren gehen.
- Artikel › Import › Preisliste: Italienische Herstellerlisten werden ohne Umbenennen gelesen, etwa *Codice
  articolo*, *Descrizione* und *Listino*, auch wenn die Preisspalte die Version der Liste trägt („Listino 2027“). Ein
  Entsorgungsbeitrag wie RAEE oder WEEE wird als eigener Preis neben dem Listenpreis übernommen und in Vorschau und
  Artikel gezeigt, nie hinzugerechnet; ob der Listenpreis ihn schon enthält, sagt die Datei nicht, und die Vorschau
  nennt das. Eine Spalte *Währung* wird gegen die Liste geprüft, Leerzeichen um eine Nummer werden entfernt und genannt.
  Nennt eine Liste einen Artikel mehrfach, zählen gleiche Zeilen einmal; bei verschiedenen Preisen werden nur diese
  Zeilen zurückgehalten, statt wie bisher die ganze Liste abzuweisen.
- Artikel › Import › Preisliste: Gehören Nummern aus Zeilen ohne Artikel zu Artikeln eines anderen Herstellers, nennt
  die Vorschau diesen Hersteller, damit sich die Wahl des Herstellers prüfen lässt; zugeordnet oder übernommen wird
  dadurch nichts.
- Artikel › Import › Preisliste und Herstellerunterlagen: Eine Nummer, die anders geschrieben ist als am Artikel, etwa
  mit Leerzeichen statt Bindestrich, in Kleinbuchstaben, ohne führende Nullen, mit Fußnotensternen am Ende oder mit dem
  „.0“ einer Tabellenkalkulation, findet ihren Artikel, wenn genau ein Artikel des Herstellers passt; passen mehrere,
  wird die Zeile als mehrdeutig zurückgehalten. Die Vorschau der
  Preisliste nennt beide Schreibweisen und bei Zeilen ohne Artikel als Hinweis einen Artikel mit ähnlicher Nummer (etwa
  mit Zusatz) oder einen Artikel, dessen Lieferantennummer es ist; zugeordnet wird dadurch nichts.
- Artikel › Merkmale: Ändert jemand auf der Artikelseite Wert, Anzeigetext oder Einheit eines Merkmals, gilt der Wert
  als *Von Hand erfasst*; eine Unterlage oder ein Datensatz, aus dem er stammte, bleibt als „abgeleitet von“ sichtbar.
  Das gilt auch für einen Wert, der über die Vorlage der technischen Gruppe neu eingetragen wird. So ist eine
  Handkorrektur eines Herstellerwerts erkennbar, auch später beim Import.
- Artikel › Merkmale: Ein Merkmal hat je Betriebspunkt einen eigenen Wert, etwa die Heizleistung bei A7/W35 und bei
  A2/W35, ohne Instanznummern. Eine Merkmalsvorlage führt dafür eine Zeile je Merkmal und Bezugsbedingung; Lücken und
  die Übernahme aus der Vorlage gelten je Betriebspunkt, und eine entfernte Bezugsbedingung bleibt an ihrer Zeile
  sichtbar, nimmt aber keine neuen Werte mehr an. Der Import ordnet Werte über die Spalte `condition` dem Betriebspunkt
  zu und ändert nur diesen; ohne Bezugsbedingung bei mehreren Betriebspunkten oder mit einer anderen Revision derselben
  Bezugsbedingung lehnt er die Zeile mit Grund ab. Bestehende Werte bleiben unverändert.
- Artikel › Bezugsbedingungen: Ein Wert an einem Betriebspunkt erscheint auf der Website, in Shop-Suche, Filtern und
  Vergleich, in Anfragen, auf Marktplätzen und im KI-Export nur, wenn die Revision seiner Bezugsbedingung öffentlich
  ist. Jede Bezugsbedingung und jede neue Revision ist zunächst intern; auf der Seite der Bezugsbedingungen wird sie je
  Revision öffentlich oder wieder intern gestellt, mit sofortiger Wirkung, und vor dem Umstellen auf eine interne
  Revision weist die Vorschau darauf hin. Auf der Artikelseite nennt ein Hinweis unter dem Wert die noch interne
  Bezugsbedingung, mit Bearbeitungsrecht mit einem Link zur Freigabe. Interne Seiten, Kundendokumente und die
  Produktdaten-Exporte *Vollständig*, *Allgemein*, *Maße, Gewichte und Merkmale* und *Preise* enthalten die Werte
  unverändert; Daten, Verlauf und Quellen bleiben, wie sie sind.
- Artikel › Import: Beim Zurückspielen einer Datei für externe KI liest der Import die Freigabe der Bezugsbedingungen
  der gespeicherten Werte und der Dateizeilen, und eine Zeile ohne Betriebspunkt gehört zum gespeicherten Wert ohne
  Betriebspunkt desselben Merkmals. Damit kann der KI-Export freigegebene Betriebspunkte neben diesem Wert aufnehmen;
  bis dahin ändert sich nichts. <!-- intern -->
- Artikel › Merkmale: Die Anzeigetexte „W/W“ und „kW/kW“, wie sie Hersteller bei COP und EER schreiben, gelten als
  Einheit *Verhältnis*; der Einheitenvorschlag bietet sie für solche Zahlen zur Bestätigung an.
- Herstellerunterlagen: Grundlage, um technische Werte aus Tabellen mit Merkmal, Einheit, Betriebspunkt und Fundstelle
  zu lesen, nur über genaue Vorlagentitel, Katalogeinheiten und Titel von Bezugsbedingungen oder eine geprüfte
  Formatregel; Unklares wird mit Grund zurückgehalten, nichts geraten; noch ohne Übernahme und Oberfläche. <!-- intern -->
- Herstellerunterlagen: Formatregeln kennen den Bereich *Merkmale*: je Merkmal die Spaltenköpfe, den Schlüssel, eine
  Katalogeinheit und eine Bezugsbedingung, dazu Modelle als Spalten; jedes Merkmal an einem Betriebspunkt höchstens
  einmal. Gespeichert und geprüft werden sie wie die übrigen Regeln; noch ohne Oberfläche. <!-- intern -->
- Artikel › Import › Preisliste: Nennt eine andere Datei derselben Fassung (gleicher Hersteller, gleiche Version und
  gleicher Preisstand, etwa Tabelle und PDF einer Liste) für einen Artikel einen anderen Preis, wird diese Zeile nicht
  übernommen und als Widerspruch mit der anderen Liste gezeigt; der Rest der Liste bleibt übernehmbar. Finden die
  meisten Zeilen keinen Artikel des gewählten Herstellers, bittet die Vorschau, den Hersteller zu prüfen.
- Artikel › Herstellerunterlagen: Listenpreise lassen sich aus den Tabellen gelesener Unterlagen übernehmen. Eine
  geprüfte Formatregel je Hersteller wählt Tabellen und Spalten; Zeilen mit unklaren Zellen oder ohne eindeutigen Betrag
  werden mit Grund zurückgestellt. Vorschau und Übernahme laufen über den Preislistenimport, mit Seite und Zeile jeder
  Angabe; Einkaufs-, Lieferanten- und Verkaufspreise bleiben unberührt. Grundlage für die Oberfläche des Quellenwegs.
  <!-- intern -->
- Artikel › Import: Downloads nehmen Art, Sprache, Revision und Gültigkeit über die Spalten `media{n}doctype`,
  `media{n}language`, `media{n}revision`, `media{n}validfrom` und `media{n}validuntil` an, geprüft wie im Reiter
  *Downloads* (Daten auch als TT.MM.JJJJ). Eine leere Zelle behält die gespeicherte Angabe, außer ihr Leeren ist in der
  Vorschau gewählt; ein Fehler nennt Spalte und Grund.
- Artikel › Import › Produktdaten exportieren: Die Exporte *Vollständig* und *KI* geben zu jedem Download Art, Sprache,
  Revision und Gültigkeit in den Spalten `media{n}doctype` bis `media{n}validuntil` aus, direkt nach der Reihenfolge des
  Downloads. Eine zurückgespielte Datei übernimmt sie, unverändert ohne Schreibzugriff; die Feldreferenz beschreibt sie.
- Artikel › Import › Produktdaten exportieren: Das Blatt „Merkmalsvorlagen“ des Exports *Vollständig* nennt den
  Schlüssel der Bezugsbedingung einer Vorlagenzeile (`conditionkey`). Im KI-Export bleiben Vorlagenzeilen mit
  Bezugsbedingung vorerst aus „Lücken“ heraus; ein Wert unter einer Bezugsbedingung schließt die Lücke einer Zeile ohne.
- Artikel › Liste: Der Filter *Prüfung* findet auch Artikel, denen laut Merkmalsvorlage ihrer technischen Gruppe ein
  Merkmal oder bei einem Wert die Einheit fehlt, Merkmalswerte aus Import, KI oder Unterlage, die noch niemand geprüft
  hat, und widersprüchliche Werte eines Merkmals am selben Betriebspunkt (zwei Revisionen einer Bezugsbedingung oder
  gleiche Bedingungen unter zwei Namen). Der Grund in der Zeile führt in den Reiter *Eigenschaften* des Artikels; mit
  gewähltem Filter steht dessen Grund zuerst. Geändert wird dabei nichts.
- Artikel › Herstellerunterlagen: Auch Artikelfelder lassen sich aus Tabellen gelesener Unterlagen übernehmen
  (Bezeichnung, Beschreibung, GTIN, Zolltarifnummer, Ursprungsland, Maße und Gewichte in der Einheit der Formatregel),
  nur bei vorhandenen Artikeln des Herstellers und nach Vorschau und Bestätigung; Preise, Status, Kategorien und
  Shop-Angaben ändern sich nicht. Jeder übernommene Wert wird festgehalten: Wurde ein Feld seither von Hand geändert,
  bleibt die Korrektur bei unverändertem Herstellerwert, und ein neuer Herstellerwert wird als Konflikt zurückgehalten.
  Zeilen ohne vorhandenen Artikel stehen mit ihren gelesenen Werten für Vorschläge neuer Artikel bereit.
  Grundlage für die Oberfläche des Quellenwegs. <!-- intern -->
- Artikel › Herstellerunterlagen: Technische Merkmalswerte lassen sich aus Tabellen gelesener Unterlagen übernehmen,
  zeilenweise je Artikel- oder Herstellernummer oder mit Modellen als Spalten, nur bei vorhandenen Artikeln des
  Herstellers und nach Vorschau und Bestätigung. Zahlen werden in die Einheit der Merkmalsvorlage umgerechnet und als
  ungeprüfte Werte mit Unterlage und Seite gespeichert; andere Merkmale und Betriebspunkte bleiben. Ein Wert, der einem
  geprüften, einem von Hand eingetragenen oder einem Wert aus einer anderen Unterlage widerspricht, wird als Konflikt
  zurückgehalten. Formatregeln für Merkmale können das Zahlenformat der Unterlage nennen. Grundlage für die Oberfläche
  des Quellenwegs. <!-- intern -->
- Website und Shop: Ein Wert an einer freigegebenen Bezugsbedingung erscheint auf Produkt- und Archivseite und in der
  Kategorieliste mit dem Wortlaut der Bedingung unter dem Wert (Titel, Grundlage in Klammern, etwa „1 m, Freifeld
  (EN ISO 3744)“). Filter und Produktvergleich führen solche Werte als eigene Zeile je Wortlaut; Werte an verschiedenen
  Betriebspunkten werden nie gemeinsam gefiltert oder verglichen, und ein Wortlaut für mehrere Punkte bleibt „nicht
  vergleichbar“. Werte an nicht freigegebenen Bedingungen fehlen auch in Suche, Anfragen, Angeboten aus Anfragen und
  auf eBay, und eine Merkmalsgruppe ohne sichtbaren Wert entfällt.
- Website und Shop: Produkt- und Kategorieseiten, Filter und Vergleich lesen die Merkmale eines Artikels über einen
  eigenen Index statt über die ganze Merkmalstabelle; bei 2 Millionen Merkmalszeilen sinkt die Ladezeit einer
  Kategorieseite von 12–42 s auf etwa 10 ms. Datenbank-Update 006.
- Kundendokumente: Belege aus Verkauf und Einkauf, Angebote aus Shop-Anfragen und das Artikeldatenblatt drucken einen
  Merkmalwert an einer Bezugsbedingung erst, wenn die Bedingung freigegeben ist, und dann mit ihrem Wortlaut hinter
  dem Wert (etwa „Schallleistung: 48 dB(A) (1 m, Freifeld (EN ISO 3744))“). Werte an internen oder nicht mehr
  freigegebenen Bedingungen werden nicht gedruckt; Werte ohne Bedingung und die Sichtbarkeit von Merkmalen und Gruppen
  bleiben wie bisher. Bereits ausgestellte Belege, ihre Nachdrucke und Mailanhänge bleiben unverändert. Bei einem noch
  nicht ausgestellten Beleg nennt die Position, wie viele Werte deshalb nicht gedruckt werden, mit einem Link zur
  Freigabe der Bezugsbedingungen.
- Artikel › Herstellerunterlagen: Zeilen ohne vorhandenen Artikel werden als neue Artikel vorgeschlagen. Nach Wahl von
  Kategorie und Steuersatz legt die Bestätigung die gewählten Zeilen beim Hersteller der Regel an, im Status
  *In Entwicklung* und nicht im Shop; die übernommenen Werte bleiben mit Datei und Seite belegt. Zurückgehalten werden
  Zeilen ohne Artikelnummer oder Bezeichnung, mit bereits vergebener Artikelnummer, Altnummer oder GTIN und doppelte
  Nummern mit abweichenden Angaben. Die Herstellernummer dient nur auf ausdrückliche Wahl als Artikelnummer. Wahlweise
  erhalten die neuen Artikel eine technische Produktgruppe; ihre Datenblattwerte lassen sich dann im selben Ablauf übernehmen.
- Artikel › Herstellerunterlagen: Kataloge, deren Modellzeile nur die Modellnummern ohne Beschriftung trägt, lassen sich
  übernehmen. Im Regeleditor wird dafür die Modellzeile „ohne Beschriftung“ gewählt und angegeben, ob die Nummern Artikel-
  oder Herstellernummern sind; Merkmalszeilen werden wie bisher an ihrer Beschriftung erkannt, auch mit der Einheit in
  einer eigenen Spalte.
- Artikel › Herstellerunterlagen: Nennt eine Unterlage denselben Merkmalswert eines Artikels zweimal, in einer Tabelle
  oder in zwei Tabellen, etwa im italienischen und im englischen Block eines Datenblatts, wird er einmal übernommen und
  die zweite Fundstelle in der Vorschau genannt. Widersprechen sich die Angaben, wird der Wert an allen Stellen
  zurückgehalten.
- Artikel › Herstellerunterlagen: Kataloge, die Modelle nur mit ihrer Baugröße oder ihrem Modellnamen nennen, finden
  ihre Artikel über den Modellnamen, der beim Artikel als Alias hinterlegt ist. Die Formatregel kann die Baureihe nennen;
  dann zählen nur Artikel dieser Baureihe. Ein Modellname mehrerer Artikel wird als mehrdeutig zurückgehalten. Artikel-
  und Herstellernummern haben Vorrang; Preislisten und neue Artikel nutzen weiterhin nur die Nummern.
- Produktdaten-Import: Modellnamen und Baugrößen, unter denen Herstellerunterlagen die Artikel nennen, lassen sich
  in der Spalte `modelnames` des Artikelblatts für viele Artikel auf einmal pflegen, mehrere durch Semikolon getrennt.
  Namen werden nur ergänzt; die Vorschau zeigt je Artikel die bisherigen und neuen Namen. Hat ein anderer Artikel
  desselben Herstellers und derselben Baureihe den Namen schon oder bekommt ihn in derselben Datei, wird er
  zurückgehalten und in der Vorschau genannt. Die Exporte *Vollständig*, *Allgemein* und *Technisch* enthalten die Spalte.
  [Details](docs/product-data/README.md)
- Artikel › Herstellerunterlagen: Eine Formatregel für Merkmale kennt bis zu fünf Zeilen der Modellnummern, etwa für
  Datenblätter mit den Modellen in Zeile 1 und Kataloge mit den Modellen in Zeile 3 desselben Herstellers. Jede Tabelle
  wird mit der Zeile gelesen, die zu ihr passt; passen zwei Zeilen und nennen andere Modelle, wird die Tabelle
  zurückgehalten und die Vorschau nennt beide Zeilen. Wer die Regel aus einer Unterlage neu speichert, behält die anderen
  Zeilen; der Regeleditor zeigt sie und bietet je Zeile *Entfernen* an.
  [Details](docs/documents.md#finding-the-items-of-a-document)
- Artikel › Herstellerunterlagen: Für eine Modellzeile ohne Beschriftung lässt sich im Regeleditor neben Artikel- und
  Herstellernummern auch *Modellnamen/Baugrößen* wählen. Solche Zeilen finden ihre Artikel nur über den Modellnamen des
  Artikels, nie über eine gleichlautende Artikel- oder Herstellernummer.
  [Details](docs/documents.md#finding-the-items-of-a-document)
- E-Mail: Große Postfächer brauchen einen InnoDB-Pufferspeicher der Datenbank, der ihre Tabellen fasst; die Messwerte
  zur Orientierung (100.000 Nachrichten: Startansicht etwa 30 s mit 32 MB, etwa 5 s mit 256 MB) stehen in der
  Beschreibung. DEWAWI ändert keine Servereinstellung. [Details](docs/mail-inbox.md#scale-measurements-vm-159) <!-- betrieb -->
- Administration › Updates: Ist eine Migration begonnen oder fehlgeschlagen, nennt die Übersicht oben den Grund der
  Sperre und den zu prüfenden Schritt mit seinem genauen Zustand; die übrigen Schritte heißen „Prüfung erforderlich –
  Historie insgesamt blockiert“ statt „Unbekannt“. Die technischen Details zeigen zu jeder Migration ihren Titel statt
  „Keine geprüfte Beschreibung“. <!-- betrieb -->
- Verwaltung › Slides: Ein Linkziel, das der Shop nicht als Link ausgeben kann (etwa eine Skript- oder Datenadresse),
  wird schon beim Speichern abgelehnt; das Feld nennt die erlaubten Formen (https://, http://, mailto:, tel: und Seiten
  der Website wie /kontakt), und das bisherige Ziel bleibt. Bisher erschien das Bild im Shop dann still ohne Link.
- Administration › Benutzer › Benutzerrechte: Module und Bereiche heißen wie in der Navigation, etwa „Artikel“,
  „Lagerbewegungen“ oder „Preisregeln“, statt mit internen Namen wie ITEMS oder pricerule; in Deutsch und Englisch.
- Artikel › Herstellerunterlagen: Modelle aus Tabellen mit Modellen als Spalten, zu denen noch kein Artikel besteht,
  werden ebenfalls als neue Artikel vorgeschlagen: mit ihrer Artikelnummer oder auf Wahl mit der Herstellernummer, mit
  ihrer Stelle in der Unterlage, benannt nach Serie und Nummer und der Serie der Formatregel zugeordnet. Geräte, die
  nur mit Baugröße oder Modellname genannt sind, erhalten auf Wahl eine Artikelnummer aus Serie und Modellname; der
  Modellname bleibt als Modellname am Artikel. Jede vorgeschlagene Artikelnummer lässt sich vor dem Anlegen ändern;
  vergebene oder doppelte Nummern werden markiert, nie automatisch ergänzt.
  [Details](docs/documents.md#finding-the-items-of-a-document)

- E-Mail › Antwortvorschläge: Wird zu einer Nachricht, die eine Antwort braucht, keine Antwort automatisch
  vorbereitet, nennt die Nachricht jetzt den Grund in klaren Worten, etwa ausgeschaltet, noch nicht geprüft, von
  niemandem übernommen oder älter als ein Tag. Fehlt ein Absender, mit dem Sie antworten dürfen, steht das an der Stelle
  des Vorschlags. Andere Personen und ihre Rechte werden dabei nicht genannt.

### Fehlerbehebungen

- E-Mail › Antworten und Weiterleiten: Wer eine Antwort, Weiterleitung oder neue E-Mail direkt über ihre Adresse öffnete,
  ohne einen nutzbaren Absender zu haben, las „Sie haben keinen Zugriff auf den Posteingang“. Die Seite nennt jetzt je
  Absender den Grund mit dem nächsten Schritt, etwa das fehlende Senderecht für das Postfach. Wer schreiben darf, bleibt
  unverändert. Ohne Datenbank-Update.
- E-Mail › Entwürfe: Bei einem gespeicherten Entwurf ohne nutzbaren Absender standen die Gründe nebeneinander in einer
  Zeile und ohne das betroffene Postfach. Die Meldung nennt jetzt wie beim direkten Öffnen zuerst die Ursache und darunter
  je Absender das Postfach mit seinem Grund. Ohne Datenbank-Update.
- E-Mail › Was ist offen?: Echte Fristen bleiben dringend, auch wenn sie abgelaufen sind. Eine überschrittene Frist
  eines Kunden, eine Zahlungsfrist oder ein zugesagter Termin bleibt fällig, ebenso ein Rückruf „innerhalb von
  24 Stunden“ (fällig ab dem Tag, an dem die Zeit ablief). Ein Tag, der beim Eingang schon vorbei war („fällig seit
  15.12.“, eine Erinnerung), zählt jetzt als Frist, wenn er höchstens 92 Tage zurückliegt. Abgelaufene Codes, Links und
  Angebote, die nichts von Ihnen verlangen, stehen nur unter *Zu prüfen*; Werbung wird nie fällig. Von Personen
  bestätigte Fristen und Entscheidungen wie *Wir warten* gelten unverändert. Bestehende KI-Hinweise erfasst die
  Neuberechnung der Fristen (`mail-maintenance.php --task=deadlines`, zuerst ohne `--apply` zählen). Ohne
  Datenbank-Update. [Details](docs/mail-inbox.md#vorgang-und-wiedervorlage)
- E-Mail › Ordner: Hat ein Postfach mehr als 1.000 Ordner, fehlten Gesendet, Papierkorb, Entwürfe oder Spam, wenn sie
  alphabetisch hinter den ersten 1.000 lagen. Ordner mit einer solchen Aufgabe werden jetzt immer übernommen, die übrigen
  wie bisher nach Namen bis zur Grenze. Ohne Datenbank-Update.
- E-Mail › Was ist offen?: Eine KI-Frist, die nur eine Zeitspanne in Minuten oder Stunden nennt (etwa „Link 10 Minuten
  gültig“), macht eine Nachricht nach Ablauf nicht mehr dringend oder fällig. Sie steht dann unter *Zu prüfen*, bei
  Hinweisen zu Anmeldung oder Sicherheit mit dem Hinweis, den Zugang zu prüfen, und ihr KI-Hinweis ist dort nicht mehr
  als dringend markiert; nichts wird verschoben oder erledigt.
- Artikel › Excel-Gesamtimport (Prüfbericht) und Kontakte › Anfragen › Technischer Kandidatenvergleich: Die erste
  Spalte mit der Zeilenüberschrift hatte keinen Innenabstand und keine Trennlinie. Sie steht jetzt bündig mit den
  anderen Spalten.
- E-Mail › Aufräumen: Ein Hinweis zu Konto oder Sicherheit (neue Anmeldung, Passwort, Bestätigungscode, verdächtiger
  Zugriff) wird nicht mehr mit *Alle* verschoben, auch wenn er über eine Mailingliste kam oder die KI ihn als Werbung
  einstufte; er bleibt in seiner Gruppe und ist einzeln zu prüfen. Gewöhnliche Werbung lässt sich weiter
  gesammelt aufräumen. Ohne KI und ohne Datenbank-Update. [Details](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)
- Lager › Inventur: Die Brotkrumen der Inventurseite enden jetzt mit „Inventur“ statt mit „Neu“.
- Lager › Lagerbuch: Lässt sich eine Buchung beim Löschen aus der Liste nicht zurücknehmen, weil der Bestand im Lager
  sonst unter null fiele, nennt die Meldung jetzt diesen Grund und die Korrekturbuchung als Weg, statt nur „kann nicht
  gelöscht werden“.
- eBay-Artikeldatei: Jede Zeile hat so viele Spalten wie die Kopfzeile, auch wenn die letzten leer sind; bisher
  endete sie nach der letzten belegten Spalte. Ein Artikel überträgt höchstens die 99 Merkmale, für die die Datei
  Spalten hat, Marke und Herstellernummer zuerst; die übrigen nennt das eBay-Protokoll mit Artikelnummer und Namen,
  statt sie über die Kopfzeile hinaus zu schreiben.
- E-Mail › Liste: Zeilen ohne Rangfolge erzeugten im Serverprotokoll bei jedem Aufruf eine PHP-Warnung zur fehlenden
  Bearbeitungsentscheidung; die Anzeige war richtig. Ein Testablauf scheitert jetzt an jeder PHP-Warnung seiner Seiten. <!-- intern -->
- Lager › Lagerbuch: Eine Umlagerung in ein nicht vorhandenes oder fremdes Ziellager führte zur allgemeinen
  Fehlerseite. Jetzt bittet das Formular wie bei fehlendem Ziellager um die Auswahl; die Eingaben bleiben erhalten, und
  gebucht wird nichts.
- Verwaltung › Mandanten › Neu: Ein neuer Mandant wird wieder angelegt; bisher brach das Anlegen bei den Textbausteinen
  und beim Lager ab, ohne etwas zu speichern. Er erhält die Standard-Textbausteine der Installation, unabhängig davon,
  aus welchem Mandanten er angelegt wird, und übernimmt keine Texte eines anderen Mandanten.
- Artikel › Bearbeiten: Eine geänderte Artikelkategorie ließ sich nicht speichern, die Änderung endete mit einem
  Speicherfehler. Sie wird jetzt übernommen; Kategorien anderer Mandanten, anderer Art oder nicht vorhandene bleiben
  abgelehnt.
- Rechnungen › Rechnungsberichtigung: Die Übergangsregelungen nach § 27 Abs. 38 UStG gelten nach dem Leistungsdatum der
  Rechnung und bis zu ihrer Frist für Freigabe und elektronischen Versand. Umsätze 2025 und 2026 sind bis 30.06.2027
  berichtigbar (BMF-Schreiben vom 03.12.2026); für Umsätze 2027 gibt es neu die Grundlage „Vorjahresumsatz bis
  800.000 Euro“, die ein Administrator je Berichtigung für das Kalenderjahr vor der Leistung bestätigt. Ohne
  Leistungsdatum gilt das Rechnungsdatum nur nach Bestätigung. Eine nicht mehr geltende Regel wird nicht angeboten, und
  nach ihrer Frist wird eine so freigegebene Berichtigung nicht mehr versendet; das PDF bleibt nur als Archivkopie
  abrufbar. EDI gibt keine PDF-Berichtigung frei.
  [Details](tests/documents/document-changes.md#transitions-of--27-abs-38-ustg)
- Artikel › Herstellerunterlagen: Eine Formatregel mit einer Spalte je Modell findet ihre Tabelle jetzt auch, wenn die
  Einheit oder der Bezugspunkt einer Zeile in einer eigenen Spalte steht („Kühlleistung | kW | Werte“). Bisher galt die
  Tabelle nach dem Speichern der Regel als nicht gefunden und es wurde kein Wert übernommen, etwa bei Datenblättern und
  Leistungstabellen. <!-- intern -->
- Artikel › Herstellerunterlagen: Steht über einer Tabelle eine Maßskizze, deren Beschriftungen in mehr Zellen stehen als
  die Zeilen der Tabelle, bestimmen jetzt die Tabellenzeilen die Spalten. Bisher bekamen Werte zwischen den
  Beschriftungen keine Spalte und wurden als unklar zurückgehalten, etwa jede zweite Modellspalte einer Baureihenseite.
  Bereits gelesene Unterlagen behalten ihr Ergebnis; neu gelesene erhalten die richtigen Spalten. <!-- intern -->
- Artikel › Herstellerunterlagen: In Tabellen mit Abschnitten wie „Heizen“ oder „Zubehör“ wurde der erste Abschnitt
  unter den Spaltenköpfen als Teil der Köpfe gelesen („Modell Heizen“), und die zweite Zeile einer Beschreibung über zwei
  Zeilen wurde eine eigene Zeile ohne Artikelnummer. Jetzt bleibt der erste Abschnitt eine Zeile, und die zweite Zeile
  gehört zu ihrer Beschreibung. Mittig über mehrere Zeilen gesetzte Texte, Fußnoten und Überschriften bleiben
  eigene Zeilen. Bereits gelesene Unterlagen behalten ihr Ergebnis; neu gelesene erhalten die richtigen Zeilen. <!-- intern -->
- E-Mail › Posteingang: Die Startansicht, *Was ist offen?* und *Aufräumen* bleiben schneller, wenn neben einem großen
  Postfach viele kleine geführt werden oder ein großes Postfach vollständig von der KI geprüft wurde. Die Datenbank
  schätzte die Nachrichten je Postfach zu niedrig und verglich dann jede Nachricht mit allen KI-Ergebnissen und
  Festlegungen; außerdem wurde jede geprüfte Nachricht bewertet, auch wenn ihr Ergebnis nichts verlangte. Was angezeigt
  wird, Zahlen und Reihenfolge bleiben unverändert. Ohne Datenbank-Update.
  [Details](docs/mail-inbox.md#scale-measurements-vm-159)
- E-Mail › Posteingang und Postfächer: Ist der Abruf eines Postfachs ausgeschaltet, kündigen seine Ordner keinen
  automatischen Abruf mehr an („Der Abruf folgt automatisch“), sondern sagen, dass das Postfach zurzeit nicht vom
  Mailserver abgerufen wird.
- eBay: Angebote nennen bei einem Merkmalwert an einer freigegebenen Bezugsbedingung deren Wortlaut, in den
  Artikelmerkmalen und in der Merkmaltabelle der Beschreibung, etwa „Schalldruck (In 1 m (EN ISO 3744))“. Werte gleichen
  Titels an verschiedenen Bedingungen erscheinen so getrennt; ein Merkmalname kommt in den Artikelmerkmalen nur einmal
  vor, längere Namen als 65 Zeichen stehen nur in der Tabelle.
- Website › Anfrage mit Katalogauswahl: Artikel mit mehreren Werten eines Merkmals an verschiedenen Bezugsbedingungen,
  etwa der Heizleistung an mehreren Betriebspunkten, fielen als mehrdeutig aus den Vorschlägen. Ein Katalogfilter kann
  jetzt die Bezugsbedingung über ihren Schlüssel nennen (`condition`) und vergleicht dann genau den dort freigegebenen
  Wert; ohne Angabe bleibt es beim bisherigen sicheren Verhalten.
  [Details](tests/security/inquiry-configuration.md#catalog-suggestions) <!-- betrieb -->
- Listen: Der Zeitraumfilter „Letzter Monat“ zeigte am Monatsende den laufenden Monat, etwa am 31.12. den Dezember
  statt des Novembers (ebenso am 29.–31.03., 31.05., 31.07. und 31.10.). Er nennt jetzt immer den Vormonat; die
  Umsatzgrafik der Startseite zeigt am Monatsende wieder die vollen zwölf Monate.
- E-Mail › KI-Hinweise: Eine Frist ohne Jahr, deren Tag vor dem Eingangstag liegt, gilt als Tag im Folgejahr, wenn
  er höchstens 92 Tage nach der Nachricht liegt: „bis 5. Januar“ am 29. Dezember ergibt den 5. Januar des neuen
  Jahres statt keines Tages. Weiter zurückliegende Tage ergeben wie bisher keinen Tag. Gilt für neue Prüfungen;
  bestehende Hinweise erfasst die Neuberechnung der Fristen (`mail-maintenance.php --task=deadlines`).
  [Details](docs/mail-inbox.md#vorgang-und-wiedervorlage)
- Administration › Datenbankexport: Laufen mehrere Installationen auf demselben Datenbankserver, beendet sich die
  Hintergrundverarbeitung des Datenbankexports (`application/cli/database-export.php --mode=run`) nicht mehr ohne
  Arbeit, nur weil eine andere Installation gerade exportiert; sie wartet nur noch auf einen Lauf derselben Datenbank
  ([Datenbankexport](docs/export-database.md)). <!-- betrieb -->
- Artikel › Herstellerunterlagen: Listenpreise im deutschen oder italienischen Format wie „1.250,00“ werden aus
  gelesenen Unterlagen übernommen, wenn die Formatregel des Herstellers Dezimal- und Tausenderzeichen nennt und der
  Betrag genau dazu passt (Dreiergruppen, Nachkommastellen). Mehrdeutige Beträge wie „1.250“ ohne Nachkommastellen,
  unpassende Formen und Tausenderzeichen ohne Zahlenformat in der Regel werden mit Grund zurückgestellt; der normale
  CSV-Import bleibt unverändert. <!-- intern -->
- Artikel › Herstellerunterlagen: Maße und Gewichte aus gelesenen Unterlagen wie „1.250“ wurden als 1,25 gelesen und
  nach der Bestätigung so gespeichert. Solche mehrdeutigen Werte werden jetzt mit Grund zurückgestellt; Tausenderzeichen
  gelten wie bei den Listenpreisen nur mit dem Zahlenformat der Formatregel. Nennt die Regel ein Leerzeichen oder einen
  Apostroph, werden auch ganze Zahlen wie „1 245“ in Dreiergruppen gelesen. <!-- intern -->
- Artikel › Import › Produktdaten exportieren: Ein unveränderter KI-Export mit Merkmalswerten an Betriebspunkten wurde
  beim Zurückspielen ganz abgewiesen. Der KI-Export lässt Werte unter einer nicht veröffentlichten Bezugsbedingung aus;
  das Zurückspielen lässt sie unverändert.
- Artikel › Import: Eine Datei für externe KI entfernt beim Ersetzen oder Leeren der Merkmalslisten die Werte nicht,
  die sie auslässt. Nennt eine Zeile einen solchen Wert, etwa nachgetragen oder ohne Bezugsbedingung, lehnt der Import
  die Datei mit Grund an dieser Zeile ab, statt den Wert am Betriebspunkt zu überschreiben.
- Artikel › Import: Beim Ersetzen der Merkmalslisten bekamen alle Merkmale und Merkmalsgruppen der Datei neue
  Positionen, auch bei unveränderter Reihenfolge; ein unveränderter Import schrieb so jeden Wert neu. Sie behalten jetzt
  ihre Position, solange die Reihenfolge der Datei es zulässt, und die Vorschau nennt die verschobenen.
- Artikel › Import: Unveränderte Zahlen mit drei Nachkommastellen wie „3.111“ wurden beim Zurückspielen eigener
  Exporte als mehrdeutig abgewiesen und mit ihnen die ganze Datei. Ein unveränderter Wert bleibt jetzt, wie er
  gespeichert ist; neue oder geänderte Werte wie „1.250“ werden weiter mit Grund abgewiesen.
- Artikel › Merkmale: Eine gespeicherte Bezugsbedingung einer Art, die DEWAWI nicht kennt (etwa aus einer direkten
  Datenübernahme), brach die Artikelseite und die Seite der Bezugsbedingungen mit einem Fehler ab. Sie erscheint jetzt
  mit ihrer Bezeichnung als „Unbekannte Art“; geändert wird nichts.
- E-Mail: In der Nachrichtenliste neben der Ordnerspalte war der Betreff bei 1280 px Breite auf einen Buchstaben je
  Zeile zusammengedrückt, sobald die Spalten *Handlungsbedarf* und *Bearbeitung* erscheinen. Betreff und
  Handlungsbedarf teilen sich jetzt den freien Platz.
- E-Mail › Antworten automatisch vorbereiten: Hat eine Person für eine Nachricht *Intern zu erledigen* oder *Wir
  warten* festgelegt, bereitet die KI keine Antwort mehr ohne Anfrage vor, auch wenn ihre Prüfung eine Antwort für
  nötig hielt. Das gilt vor der Auswahl, zwischen Einreihen und Anfrage und während der Anfrage (ein dann ankommender
  Text wird verworfen, ohne weitere Anfrage); ein schon geschriebener Vorschlag und ein von Hand angeforderter bleiben.
- Lager › Lagerbuch: Lagerbuchungen aus der Zeit vor der Bestandsführung (vor 1.1.5) haben den Bestand nie verändert. Sie
  lassen sich deshalb nicht mehr löschen und nicht in Artikel, Lager, Art oder Menge ändern, weil das den heutigen Bestand
  still um eine nie gebuchte Menge verfälscht hätte. Die Meldung, auch beim Löschen aus der Liste, verweist auf die
  Korrekturbuchung mit Kommentar; Kommentar und Datum bleiben änderbar, Altdaten bleiben unverändert.
- Artikel › Merkmale: Wer eine Einheit, Bedingung, Quelle oder Sichtbarkeit wählt oder eine Lücke der Vorlage füllt,
  wird beim Verlassen der Seite nicht mehr nach ungespeicherten Änderungen gefragt; diese Felder lösen keine zweite,
  abgelehnte Speicherung mehr aus.
- Artikel › Herstellerunterlagen: Erhalten nicht alle neu angelegten Artikel die gewählte technische Produktgruppe, wird
  die ganze Übernahme zurückgenommen statt teilweise gespeichert. <!-- intern -->

### Sicherheit

- Belege: In 1.3.1 und 1.3.2 erschien eine Merkmalgruppe der Stufe *intern* ohne Merkmale mit Titel und Beschreibung
  in Belegen aus Verkauf, Einkauf und Vorgängen, in Angeboten aus Shop-Anfragen und im Artikeldatenblatt. Sie
  erscheint dort jetzt nicht mehr; leere Gruppen ohne Stufe oder der Stufen *öffentlich* und *Belege* bleiben wie
  bisher. Bereits ausgestellte Belege behalten ihr archiviertes Original.
- Artikel › Import: In 1.3.1 und 1.3.2 konnte ein Merkmalsimport im Modus *Ersetzen* oder *Leeren* mit mehreren
  Artikeln bei späteren Artikeln der Datei die gespeicherten Angaben der Merkmale verlieren, für die die Datei keine
  Spalte hatte (Sichtbarkeitsstufe, Schlüssel, Instanz, Datentyp, Einheit, Bezugsbedingung). Interne Werte konnten so
  auf der Website, in der Suche, auf Marktplätzen, in Anfragen und im KI-Export erscheinen; eine KI-Datei wurde bei
  diesen Artikeln für ausgelassene Werte nicht abgewiesen. Jeder Artikel behält jetzt seine gespeicherten Angaben.
  Bereits so geschriebene Werte korrigiert das Update nicht.
- Artikel › Import: Betroffene Artikel lassen sich ohne Änderung finden: Die Tabelle `productimportlog` nennt Zeit,
  Konto und Listenmodi jedes ändernden Imports der Produktdatendatei, `productimportitem` dessen Artikel (die
  Importseite zeigt nur die letzten zehn Einträge mit Zählern und Artikelzahl). An diesen Artikeln steht der bisherige
  Wert mit allen Angaben als gelöschter Verlauf (`itematr.deleted = 1`) neben dem neu geschriebenen ohne sie. Eine
  Abfrage nur zum Lesen listet solche Kandidaten je Mandant ([Prüfabfrage](docs/product-data/import-check-vm124.md)).
  <!-- betrieb -->
- E-Mail › KI: Betreiber können für ein Unternehmen auswerten, welche Übertragungen an den KI-Anbieter vor 1.3.2
  Einmalcodes oder Kennwörter enthielten, die die heutige Erkennung findet. Das Werkzeug
  `tools/mail-secret-candidates.php` liest nur, mit einem reinen Lesekonto der Datenbank, und schreibt einen neuen
  privaten Bericht ohne Werte, Betreffe, Namen oder Dateinamen; er nennt Nachricht, Postfach, Tag, Weg und ob die
  Übertragung sicher, möglich oder nicht erfolgt ist ([E-Mail-Dokumentation](docs/mail-inbox.md)). <!-- betrieb -->
- Artikel › Frühere und weitere Nummern: Beim Entfernen einer Nummer schränkt DEWAWI auch das Schreiben selbst auf den
  eigenen Mandanten ein, nicht nur das vorherige Lesen.

### Datenbank und Migrationen

Neun Migrationen im Übergang `1.3.1-1.3.3` (Katalog: [install/config/migrations/README.md](install/config/migrations/README.md));
`structure.sql` enthält für Neuinstallationen denselben Endstand.

| Migration | Inhalt | Datenänderung |
| --- | --- | --- |
| 001 | neue Tabellen `sourceformat` (geprüfte Formatregeln je Hersteller, eine Zeile je Revision), `sourcejob` (Verarbeitungsvorgänge für Herstellerunterlagen), `sourcejobfile` (die gelesenen Versionen der Unterlagen eines Vorgangs mit Prüfsumme, Seitenzahl und Stand) und `sourcejobblock` (das Leseergebnis je Seitenbereich einer Datei, damit große Kataloge in Teilen gelesen und nach einer Unterbrechung fortgesetzt werden) | keine; die Tabellen sind leer |
| 002 | Bezugsbedingung als Teil der Kennung eines Merkmalswerts (`itematr.activekey`) und einer Vorlagenzeile (`itematrtemplateline.conditionkey`, UNIQUE `client_template_key_condition`): ein Merkmal hat je Betriebspunkt einen eigenen Wert, etwa die Heizleistung bei A7/W35 und bei A2/W35 | keine; bestehende Werte, Instanzen, Verlauf, Quellen und Prüfungen bleiben unverändert, kein Wert wird einem Betriebspunkt zugeordnet |
| 003 | neue Spalten `mailmessage.deliveryreport` (Ergebnis eines Zustellberichts für seine Empfänger) und `mailmessage.deliveryfor` (die betroffene Nachricht) mit Index | keine; vorhandene Nachrichten bleiben ohne Angabe |
| 004 | neue Tabelle `sourcejobvalue` (Nachweis je aus einer Herstellerunterlage übernommenem Artikelfeld: Wert, Vorgang, Datei, Seite, Zeitpunkt und bestätigendes Konto; damit erkennt die Übernahme spätere Handkorrekturen) | keine; die Tabelle ist leer |
| 005 | Kennzeichen „öffentlich“ je Revision einer Bezugsbedingung (`itematrcondition.published`, Vorgabe 0 = intern): ein Wert an einem Betriebspunkt erscheint öffentlich nur, wenn seine Bezugsbedingung freigegeben ist | keine; alle bestehenden Bezugsbedingungen bleiben intern, nichts wird automatisch veröffentlicht |
| 006 | Index `client_parent` (Mandant, Artikel, gelöscht) in `itematr`: Produkt- und Kategorieseiten, Filter und Vergleich lesen die Merkmale eines Artikels, ohne die ganze Tabelle zu durchsuchen | keine |
| 007 | neue Spalte `mailai.replykind`: welche Rückmeldung die KI für eine Nachricht gelesen hat (schriftlich, Rückruf, Handlung, intern) | keine; frühere KI-Ergebnisse bleiben ohne Angabe und werden nicht neu geprüft |
| 008 | neue Tabelle `itematrconditiontext` (Titel und Grundlage einer Bezugsbedingung in weiteren Sprachen, je Revision und Sprache) | keine; die Tabelle ist leer, alle Bezugsbedingungen behalten ihren Wortlaut |
| 009 | neue Tabelle `itematrtitletext` (Titel eines Merkmalsschlüssels oder einer Merkmalsgruppe in weiteren Sprachen, je Mandant und Sprache) | keine; die Tabelle ist leer, alle Merkmale und Gruppen behalten ihren Titel |

- Upgrade 001: Der Schritt legt nur vier leere Tabellen an und läuft in der Regel über die Update-Seite, ohne
  Tabellenumbau.
- Upgrade 002: **Terminal** nach einer Datenbanksicherung. Der Schritt baut die Artikelmerkmale (`itematr`) neu, etwa
  1 Sekunde je 100 000 Merkmalszeilen; so lange warten Änderungen an Merkmalen, Lesen nicht. Während des Updates
  greift nichts anderes auf die Datenbank zu (keine Sicherung, keine Berichte, keine SQL-Clients); die Wartung hält nur
  die Anfragen der Anwendung an. Hält eine lange Transaktion die Artikelmerkmale offen, wartet 002 bis zu 120 Sekunden,
  so lange warten auch Lesezugriffe auf Merkmale; danach wird 002 als fehlgeschlagen vermerkt, und das Update hält an.
  Nach einem Abbruch klärt nur der [Abgleich](docs/sql-migration-reconciliation.md) den Stand; nichts wird automatisch
  wiederholt ([docs/upgrade-1.3.3.md](docs/upgrade-1.3.3.md)).
- Upgrade 003: **Terminal** nach einer Datenbanksicherung. Wegen des Volltextindex baut MariaDB die Tabelle
  `mailmessage` um, auf einem Testserver etwa 20–25 s je GB Nachrichten; E-Mail-Abruf und -Synchronisation warten
  während des Umbaus, Lesen geht weiter.
- Upgrade 004: Der Schritt legt nur eine leere Tabelle an und läuft in der Regel über die Update-Seite, ohne
  Tabellenumbau.
- Upgrade 005: Der Schritt ergänzt nur eine Spalte mit Vorgabewert, ohne Tabellenumbau und ohne Datenänderung. Danach
  erscheinen Werte an Betriebspunkten nicht mehr öffentlich, bis ihre Bezugsbedingung auf der Seite der
  Bezugsbedingungen freigegeben ist.
- Upgrade 006: **Terminal** nach einer Datenbanksicherung. Der Schritt legt nur einen Index auf den Artikelmerkmalen
  (`itematr`) an, gemessen 1,6–4,7 s bei 2 Millionen Merkmalszeilen; Lesen und Schreiben warten dabei nicht.
- Upgrade 007: Der Schritt ergänzt nur eine leere Spalte am Ende von `mailai`, ohne Tabellenumbau und ohne
  Datenänderung.
- Upgrade 008: Der Schritt legt nur eine leere Tabelle an und läuft in der Regel über die Update-Seite, ohne
  Tabellenumbau.
- Upgrade 009: Der Schritt legt nur eine leere Tabelle an und läuft in der Regel über die Update-Seite, ohne
  Tabellenumbau.

### Upgrade-Hinweise

- Vor dem Upgrade Datenbank und Dateien sichern. Programmdateien aus dem Quellcodearchiv ersetzen, eigene `configs/`,
  `files/` und `media/` behalten und `composer install --no-dev` ausführen; danach das Datenbank-Update mit den
  Schritten `1.3.1-1.3.3/001`–`009` über den Terminalbefehl, weil `002`, `003` und `006` Tabellen umbauen oder
  indizieren ([docs/upgrade-1.3.3.md](docs/upgrade-1.3.3.md)). Von 1.3.2 und 1.3.1 laufen dieselben Schritte; von
  1.3.0 und älter zuerst die Schritte nach [docs/upgrade-1.3.1.md](docs/upgrade-1.3.1.md).
- Eine Neuinstallation registriert die Snapshot-Referenz `tools/migrations/snapshots/1.3.3.json` und findet kein
  ausstehendes Update. <!-- betrieb -->

### Bekannte Einschränkungen

- Artikel › Herstellerunterlagen: Geräte, die eine Tabelle mit Modellen als Spalten nur mit Baugröße oder Modellname
  nennt, erhalten nur bei einer Formatregel mit Serie eine vorgeschlagene Artikelnummer; sonst werden sie von Hand
  angelegt.
  [Details](docs/documents.md#limits-of-the-take-over)
- Artikel › Herstellerunterlagen: Nennt eine Ersatzteil- oder Zubehörliste die passenden Baugrößen oder Geräte nur im
  Beschreibungstext, nicht in einer eigenen Spalte, werden die Teile weiterer Geräte von Hand oder mit dem Blatt
  *Beziehungen* des Produktimports eingetragen; Preise für Ersatzteile kommen weiter aus Preislisten.
  [Details](docs/documents.md#limits-of-the-take-over)

## 1.3.2 – 28.12.2026

Sicherheitsrelease der gemeinsamen Entwicklungslinie (Tag `1.3.2`): Die E-Mail-KI erkennt Einmalcodes und Kennwörter
auch im Fließtext und schickt solche Nachrichten nicht mehr an den KI-Anbieter. Dazu die seit 1.3.1 fertigen
Fehlerbehebungen und Verbesserungen, vor allem für Herstellerpreislisten, den Produktdaten-Austausch und
Bezugsbedingungen. Keine SQL-Migration; die Datenbank einer 1.3.1-Installation bleibt unverändert. Veröffentlicht als
Quellcodearchiv des Tags; nach dem Entpacken `composer install --no-dev`. Upgrade:
[docs/upgrade-1.3.2.md](docs/upgrade-1.3.2.md); Release-Notizen: [docs/release-1.3.2.md](docs/release-1.3.2.md).

### Neue Funktionen

- Artikel: Die Sammelbearbeitung der Artikelliste setzt oder entfernt auch die *Technische Produktgruppe*, mit Vorschau
  und denselben Schutzregeln wie die übrigen Felder; angeboten werden nur aktive technische Gruppen des Mandanten, jede
  Variante behält ihre eigene Gruppe. Der neue Listenfilter *Technische Produktgruppe* findet die Artikel einer Gruppe
  oder alle Artikel ohne Gruppe, etwa um Geräte gesammelt einer Vorlage zuzuordnen.
- Artikel › Merkmale: Nennt der Anzeigetext einer Zahl ohne Einheit genau eine Einheit des Katalogs, etwa „kW“
  oder „m³/h“, schlägt das Merkmal diese Einheit zum Übernehmen vor. Die neue Seite *Einheiten aus Anzeigetexten*
  fasst alle Zahlen ohne Einheit nach ihrem Anzeigetext zusammen und übernimmt die Einheit für alle Werte eines Textes
  auf einen Klick, in Schritten von 500. Ältere Werte ohne Datentyp, die eindeutig eine Zahl sind, werden dabei zur
  Zahl mit dieser Einheit („12,5“ wird zu 12.5). Nichts wird selbsttätig gesetzt oder umgerechnet; mehrdeutige Texte
  wie „K“ oder „KW“ bekommen keinen Vorschlag, Artikel in Bearbeitung werden übersprungen.
- Artikel › Bezugsbedingungen: Neue Arten für Werte aus Herstellerdatenblättern: *Teillastpunkt* nach EN 14825 (Klima,
  Anwendungstemperatur und Außentemperatur Tj oder Bivalenztemperatur bzw. Einsatzgrenze) und *Integrierte Teillast
  (IPLV)* nach AHRI 551/591. Ein Leistungspunkt Luft/Wasser kann zusätzlich die Feuchtkugeltemperatur der Außenluft
  („A7(6)/W35“) und den Wärmeträger mit Glykolanteil nennen. Vorhandene Bezugsbedingungen bleiben unverändert; fehlt
  eine Angabe im Datenblatt, bleibt sie leer.

### Verbesserungen

- Einstellungen › Websites › E-Mails: Der Name einer E-Mail führt direkt zur Bearbeitung ihres Textes; die Spalte
  *Aktion* mit der Schaltfläche *Bearbeiten* entfällt. Der Link ist auf dem Smartphone mindestens 44 px hoch.
- Artikel › Import › Produktdaten exportieren: Der Export lässt sich auf einen Hersteller beschränken, allein oder
  zusammen mit einer Kategorie; Varianten kommen mit ihrem Artikel. Ein entfernter oder unbekannter Hersteller wird
  mit Hinweis abgelehnt.
- Artikel › Import › Produktdaten exportieren: Der KI-Export enthält das Blatt „Lücken“ mit den öffentlichen Merkmalen
  der Merkmalsvorlage, für die ein Artikel noch keinen Wert hat, mit Datentyp, Einheit und den Codes der erlaubten
  Werte. Das Blatt dient nur zur Information; beim Import wird es nicht gelesen.
- Artikel › Import › Produktdaten exportieren: Der KI-Export als Excel-Datei oder CSV-Archiv enthält das Blatt
  „Hinweise“ mit den Bearbeitungsregeln und zu jeder Spalte ihrer Bezeichnung und ihrem Hinweis, in der Sprache des
  Benutzers. Auch dieses Blatt wird beim Import nicht gelesen.
- Artikel › Bezugsbedingungen: Eine Bezugsbedingung mit demselben Titel und derselben Grundlage wie eine vorhandene,
  aber anderen Messbedingungen wird abgelehnt; eine neue Revision mit geänderten Messbedingungen braucht daher einen
  anderen Titel oder eine andere Grundlage. So steht eine Beschriftung immer für genau einen Betriebspunkt. Haben zwei
  Bedingungen unter verschiedenen Schlüsseln dieselben Messbedingungen, nennt die Seite die andere mit Bezeichnung
  und Revision als Hinweis.
- Technische Merkmale: Die öffentliche Sicht einer Bezugsbedingung enthält einen undurchsichtigen Vergleichswert ihrer
  Messbedingungen und einen festen Anzeigetext aus Titel und Grundlage, damit Shop und Exporte Werte nur bei gleichen
  Messbedingungen vergleichen; die Parameter selbst bleiben intern. <!-- intern -->
- Downloads: Die Prüfung von Art, Sprache, Revision und Gültigkeit eines Downloads liegt in einer gemeinsamen Funktion,
  die der Reiter *Downloads* und künftig der Produktdatenimport nutzen; das Verhalten des Reiters bleibt gleich. <!-- intern -->
- Artikel › Import › Preisliste: Die Vorschau zählt geänderte, unveränderte und erstmals bepreiste Artikel getrennt
  von den Zeilen, die die Liste offenlässt: *ungeklärt* (mehrere passende Artikel oder ein Widerspruch) und *ohne
  Artikel*. Zu einer Zeile mit mehreren passenden Artikeln verlinkt sie die Artikel und sagt, wie sich die Zeile
  eindeutig machen lässt; übernommen wird aus diesen Zeilen weiterhin nichts.
- Artikel › Import › Preisliste: *Neue Fassung* bei der jüngsten Liste eines Herstellers füllt Titel, Hersteller,
  Währung und Preiseinheit für die nächste Liste vor; die Version trägt der Benutzer ein, der Preisstand steht wie bei
  jeder neuen Liste zunächst auf dem heutigen Tag.
- Artikel › Import › Preisliste: Übliche Spaltennamen von Herstellerlisten werden ohne Umbenennen gelesen, etwa
  *Bestellnummer*, *Artikelnummer* oder *Art.-Nr.* als Herstellernummer, *EAN* als GTIN, *Listenpreis* oder *Preis*
  als Listenpreis und *Bezeichnung*; die Vorschau nennt, welche Spalte wofür gelesen wurde. Die eigene Artikelnummer
  behält ihren technischen Namen `sku`, und zwei Spalten für dasselbe Feld werden wie bisher abgewiesen. Spalten wie
  *Nettopreis* oder *Sconto* bleiben ungelesen, weil sie in Händlerlisten oft rabattierte Einkaufspreise sind.
- Listen auf dem Smartphone: Die Aktionen der Werkzeugleiste stehen in einer Zeile, die sich wie die Reiter seitlich
  verschieben lässt; Suche und Liste folgen direkt darunter statt erst nach mehreren Zeilen Schaltflächen.
  Artikelnummern wie „CHK-1“ brechen in Listen nicht mehr um.
- Artikel: Die Felder des Lieferantenformulars haben auch auf dem Smartphone Abstand zueinander, und
  „Standardlieferant“ ist ein Kästchen mit der Beschriftung daneben. Die Auswahl der Umsatzsteuer zeigt den Satz
  lesbar, etwa „MwSt. (19 %)“, statt „19.0000“.
- Filter der Listen: Die Filterfelder sind breiter, sodass gewählte Werte wie „Ohne technische Produktgruppe“ oder
  ein Land nicht mehr abgeschnitten werden. Kurze Tabellen in Importberichten passen auf dem Smartphone ohne seitliches
  Verschieben.
- Artikel: Ein Link auf die Eigenschaften eines Artikels, etwa aus einem Importergebnis, öffnet diesen Reiter direkt
  beim ersten noch ungeprüften Wert.
- Artikel: Lange Bezeichnungen im Filter *Prüfung* der Artikelliste sind kürzer und werden gewählt nicht mehr
  abgeschnitten, etwa *GTIN/Hersteller-Nr. doppelt* oder *Shop-Kategorie nicht erreichbar*; die Hinweise am Artikel
  nennen dieselben Bezeichnungen.
- Veröffentlichung: Releases erscheinen nur noch als Quellcodearchiv ihres Tags, ohne Installationspaket und ohne
  angehängte Dateien; nach dem Entpacken installiert `composer install --no-dev` die Laufzeitbibliotheken aus
  `composer.lock`. Die Release-Prüfung auf GitHub prüft das Quellcodearchiv des Tags (`tools/release/check-source.py`)
  und installiert daraus; sie baut kein Paket mehr. Server, die `.htaccess` nicht lesen, brauchen gleichwertige Regeln
  für die ganze `.htaccess`. <!-- betrieb -->
- Artikel › Import: Merkmalswerte, die eine zurückgespielte KI-Exportdatei neu bringt oder ändert, werden als „KI,
  ungeprüft“ gespeichert statt als Import; unveränderte Werte behalten Herkunft und Prüfung. Die Vorschau sagt das. Die
  Herkunft „KI“ zählt nur als ungeprüft und gibt keine Rechte.

### Fehlerbehebungen

- Artikel › Import › Produktdaten exportieren: Das Blatt „Hinweise“ des KI-Exports nennt für fehlende Merkmale die
  Excel-Datei, sagt, dass Datentyp und Einheitencode aus „Lücken“ übernommen werden, und dass das CSV-Archiv nur die
  exportierten Zeilen zurücknimmt. Bisher verwies der Hinweis auch auf das CSV-Archiv, das neue Zeilen ablehnt.
- Artikel › Import: Ein neuer Artikel mit leeren Zahlenzellen, etwa *shopenabled* oder *deliverytime* in einer
  zurückgespielten KI- oder Gesamtmappe, wird nicht mehr abgewiesen, sondern erhält die Standardwerte, wie die
  Produktdaten-Dokumentation es beschreibt. Vorhandene Artikel bleiben bei leeren Zellen unverändert.
- Artikel › Import: Excel-Dateien, deren Spaltenformat wie bei Excel üblich bis zur letzten Spalte reicht, werden nicht
  mehr als zu groß abgewiesen. Zur Größengrenze zählen nur noch Zellen mit Inhalt, nicht mehr leere, nur formatierte
  Zellen; die Grenze selbst bleibt gleich. Das gilt für Produktmappen, Artikelimporte und Herstellerpreislisten.

### Sicherheit

- E-Mail › KI: Einmalcodes und Kennwörter werden auch im Fließtext erkannt, etwa „Ihr Bestätigungscode lautet …“,
  „Use … to sign in“, eine PIN ohne Doppelpunkt oder ein WLAN-Passwort, auf Deutsch, Englisch und Türkisch. Eine
  solche Nachricht geht weder zur Einstufung noch für einen Antwortvorschlag an den KI-Anbieter, verbraucht kein
  Kontingent und bleibt zur Prüfung von Hand; ebenso bleiben Anlagen, Firmenunterlagen, frühere Nachrichten und
  Vorschläge mit einem solchen Wert hier. Bestell-, Rechnungs-, Auftrags- und Sendungsnummern sowie Gutscheincodes
  bleiben nutzbar ([E-Mail-Dokumentation](docs/mail-inbox.md)).
- Betroffen sind die Versionen 1.2.0 bis 1.3.1, wenn die E-Mail-KI für ein Postfach eingeschaltet war: Einmalcodes und
  Kennwörter, die nicht in den wenigen bisher erkannten Schreibweisen standen, konnten mit Betreff und Text zur
  Einstufung und mit Anlagen, Firmenunterlagen und Verlauf zu Antwortvorschlägen an den KI-Anbieter gehen, den der
  Mandant selbst eingerichtet hat. Andere Mandanten oder Benutzer erhielten dadurch keinen Zugriff. Wer noch nicht
  aktualisiert, schaltet die E-Mail-KI bis dahin aus: als Betreiber mit `enabled = 0` im Abschnitt `[ai]` von
  `configs/mail.ini`, als Administrator eines Unternehmens unter *Künstliche Intelligenz* (*KI-Hinweise für dieses
  Unternehmen einschalten* abwählen) oder mit KI-Modus *Aus* je Postfach. Kennwörter und Wiederherstellungscodes, die
  per E-Mail einschließlich Anlagen in ein Postfach mit eingeschalteter E-Mail-KI kamen oder in den Firmenunterlagen
  der E-Mail-KI stehen und noch gelten, etwa für Portale oder WLAN, sollten geändert beziehungsweise neu erzeugt
  werden; Einmalcodes verfallen in der Regel von selbst.
- Grenzen der Erkennung: Sie erkennt Einmalcodes und Kennwörter an deutschen, englischen und türkischen Wörtern wie
  Kennwort, Code, PIN oder TAN in ihrer Nähe, dazu Schlüssel und Token in bekannten Formen. Nicht erkannt werden und
  können weiter an den KI-Anbieter gehen: Werte ohne ein solches Wort in der Nähe, Wörter für Kennwort oder Code in
  anderen Sprachen, Codes ohne Ziffer (außer der Form ABCD-EFGH-IJKL), Werte unter vier Zeichen und Kennwörter ohne
  Ziffer, die nicht direkt nach „lautet“, „ist“, „:“ oder „=“ stehen. Bankleitzahlen („Bank code“),
  Bestell-, Rechnungs-, Auftrags- und Sendungsnummern sowie Gutscheincodes gelten bewusst nicht als Zugangsdaten. Wer
  in einem Postfach solche Nachrichten erwartet, lässt die E-Mail-KI dort aus. Eine zurückgehaltene Nachricht bleibt
  zur Prüfung von Hand im Posteingang.

### Datenbank und Migrationen

- Keine neue Migration. Installationen von 1.3.1 finden kein ausstehendes Datenbank-Update und gehen nicht in Wartung.
  Eine Neuinstallation registriert die Snapshot-Referenz `tools/migrations/snapshots/1.3.2.json`; sie deckt dieselben
  Migrationen bis `1.3.0-1.3.1/016` und dieselben Quellen wie `1.3.1.json` ab. Unter mehreren passenden Referenzen
  registriert der Installer die höchste Version. <!-- betrieb -->

### Upgrade-Hinweise

- Programmdateien aus dem Quellcodearchiv ersetzen, eigene `configs/`, `files/` und `media/` behalten und
  `composer install --no-dev` ausführen; ein Datenbank-Update ist nicht nötig
  ([docs/upgrade-1.3.2.md](docs/upgrade-1.3.2.md)).
  Von 1.3.0 und älter zuerst die Schritte nach [docs/upgrade-1.3.1.md](docs/upgrade-1.3.1.md).

### Bekannte Einschränkungen

- Artikel › Import › Preisliste: Nennt eine Liste dieselbe Herstellernummer zweimal, wird die ganze Liste mit Grund
  abgewiesen, wie in 1.3.1.
- Produktdaten: Fehlende Merkmale lassen sich nur über die Excel-Datei des KI-Exports ergänzen; das CSV-Archiv nimmt
  nur die exportierten Zeilen zurück und lehnt neue Zeilen ab.

## 1.3.1 – 26.12.2026

Release der gemeinsamen Entwicklungslinie (Tag `1.3.1`): Fehlerbehebungen, Sicherheitskorrekturen,
Verbesserungen und neue Funktionen seit 1.3.0, vor allem die integrierte Produktdatenverwaltung: Austausch von
Produktdaten, technische Merkmale mit Einheiten, Bezugsbedingungen und Vorlagen, Preise und Einkauf sowie
Produkttexte in weiteren Sprachen. Sechzehn SQL-Migrationen `1.3.0-1.3.1/001`–`016` legen neue Tabellen und
leere oder vorbelegte Spalten an; bestehende Daten ändern sie nicht. Erstmals mit Installationspaket
(`dewawi-1.3.1-<Commit>.zip`, ohne Composer installierbar), dazu das Quellcodearchiv des Tags und das
konsolidierte Update `update-1.3.0-1.3.1.sql`; die Quellen tragen die Versionsangabe 1.3.1 und die
Snapshot-Referenz. Upgrade Schritt für Schritt: [docs/upgrade-1.3.1.md](docs/upgrade-1.3.1.md);
Release-Notizen: [docs/release-1.3.1.md](docs/release-1.3.1.md).

### Neue Funktionen

- Artikel und Shop: Produkttexte in weiteren Sprachen. Der neue Reiter *Übersetzungen* nimmt Shop-Titel,
  Kurzbeschreibung, Beschreibung, Meta-Titel und Meta-Beschreibung für jede Sprache auf, in der eine Website des
  Mandanten läuft und die von der Stammsprache abweicht, bei Bedarf abweichend für eine einzelne Website. Produkt- und
  Archivseite, Kategorielisten, Suche, die Produktvorschläge der Anfrageformulare, Produkt-Feed und strukturierte Daten
  zeigen dann die Texte in der Sprache der Website; leere Felder zeigen weiter den Text aus dem Artikel. Bilder ohne
  eigene Bildbeschreibung tragen den Produktnamen in der Sprache der Website als Alternativtext, auch in der Suche.
- Shop: Ein auslaufender Artikel nennt auf seiner Produktseite unter dem Hinweis *Auslaufmodell* seine bestätigten
  Nachfolger, die auf derselben Website verkauft werden, mit Link. Preis und Warenkorb bleiben unverändert.
- Artikel › Technik: *Ähnliche Artikel* schlägt rechenbare Artikel aller Hersteller vor, deren Kälteleistung am
  Normpunkt der des Artikels am nächsten kommt, mit Abweichung und abweichenden Merkmalen. Bestehende Beziehungen sind
  ausgenommen. Ein Vorschlag ist keine bestätigte Kompatibilität oder Austauschbarkeit; gespeichert wird nichts
  ([docs/product-selection.md](docs/product-selection.md)).
- Unterlagen: Die neuen Arten *Konformitätserklärung* und *Energieetikett* ordnen diese Nachweise eigens ein; der
  Dateiname schlägt sie wie die übrigen Arten vor. Bereits abgelegte Unterlagen behalten ihre Art
  ([docs/documents.md](docs/documents.md)).
- Artikel: Der neue Reiter *Downloads* nimmt öffentliche Unterlagen wie Datenblätter oder Anleitungen auf, die die
  Produktseite im Shop zum Herunterladen anbietet; ihr Titel öffnet die Datei. Vertrauliche Unterlagen bleiben unter
  *Dateien* und werden nicht öffentlich.
- Downloads von Artikeln und Shop-Kategorien nennen Dokumentart, Sprache, Revision und Gültigkeit. Der Shop zeigt Art und
  Revision neben dem Titel und verlinkt nur Downloads in der Sprache der Website oder ohne Sprache, die heute gültig sind;
  ein abgelaufener Download bleibt intern erhalten und unter seiner Adresse erreichbar. Ohne Angaben bleibt alles wie
  bisher.
- Baureihen: Downloads im Reiter *Downloads* einer Baureihe erscheinen im Shop auf der Produkt- und Archivseite jedes
  Artikels dieser Baureihe, nach seinen eigenen Downloads und vor denen der Kategorie. Eine inaktive Baureihe zeigt
  keine Downloads.
- Artikelliste: Der Filter *Prüfung* zeigt Artikel mit fehlenden oder widersprüchlichen Daten, etwa ohne Gewicht,
  Kategorie oder Steuersatz, mit doppelter oder ungültiger GTIN, Verkaufspreis unter Einkaufspreis oder öffentlich
  ohne Beschreibung. Über der Liste stehen die Hinweise je Regel mit ihrer Anzahl, jede Zeile nennt ihren Grund.
  Hinweise ändern und sperren nichts; Sammelbearbeitung und Export arbeiten auf denselben Treffern
  ([docs/product-data/README.md](docs/product-data/README.md)).
- Produktdaten-Import: Das neue Blatt *Beziehungen* legt Nachfolger, Ersatz, Alternativen, Zubehör, Ersatzteile sowie
  kompatible und ähnliche Artikel an oder ändert Zeitraum, Notiz und Reihenfolge. Der Import bestätigt nie: Neue
  Beziehungen und solche mit geändertem Zeitraum sind unbestätigt. Mit *Ersetzen* entfernt er nicht aufgeführte
  Beziehungen der Artikel des Blatts; die Vorschau zählt alles vorher
  ([docs/product-data/README.md](docs/product-data/README.md#beziehungen-im-import)).
- Produktdaten-Export: Das Blatt *Beziehungen* steht in den Profilen *Vollständig*, *Allgemein* und *KI*, in
  JSON Lines unter `relations`. Beziehungen zu gelöschten Artikeln fehlen. *KI* lässt Notiz und Bestätigung weg und
  dazu unbestätigte Nachfolger, Ersatz und kompatible Artikel. Unverändert wieder eingelesen ändert die Datei keine
  Beziehung und keine Bestätigung ([docs/product-data/README.md](docs/product-data/README.md#export)).
- Produktdaten: Das neue Blatt *Unterlagen* ordnet Artikeln vorhandene Unterlagen der Dokumentenverwaltung zu, per
  Nummer und wahlweise fester Version, und veröffentlicht sie mit `public` 1 als Download. Die Vorschau nennt jede
  Unterlage, die dadurch öffentlich wird; der Import legt nie Unterlagen oder Dateien an und entfernt keine Downloads.
  Der Export führt das Blatt nur im Profil *Vollständig*, nie im Profil *KI*
  ([docs/product-data/field-reference.md](docs/product-data/field-reference.md)).
- Produktdaten: Das neue Blatt *Lieferanten* pflegt die Lieferanten der Artikel per Kontaktnummer: Artikelnummer des
  Lieferanten, Einkaufspreis, Mindestmenge, Lieferzeit, Gültigkeit und den üblichen Lieferanten. Nur mit den Rechten,
  Einkaufspreise zu bearbeiten und Kontakte zu sehen; eine unbekannte, gelöschte oder mehrdeutige Kontaktnummer ist ein
  Fehler, der Import legt keine Kontakte an. *Ersetzen* lässt Lieferanten mit nicht mehr lesbarem Kontakt stehen und
  zählt sie ([docs/product-data/field-reference.md](docs/product-data/field-reference.md)).
- Produktdaten: Das neue Blatt *Konditionen* importiert und exportiert die Lieferantenkonditionen (Rabatt auf den
  Listenpreis oder Nettopreis) je Lieferant, Hersteller, Marke oder Kategorie mit Gültigkeit. Nur mit den Rechten,
  Einkaufspreise zu bearbeiten und Kontakte zu sehen, und nur im Profil *Vollständig*; Konditionen ändern keine
  Einkaufspreise. Siehe [docs/product-data/README.md](docs/product-data/README.md).
- Produktdaten-Export: Das Profil *Vollständig* enthält das Blatt *Lieferanten* mit den Lieferanten jedes Artikels,
  dem üblichen zuerst, mit Kontaktnummer und Namen. Es erscheint nur für Benutzer mit den Rechten, Einkaufspreise und
  Kontakte anzusehen, nie in anderen Profilen oder im KI-Export; unverändert wieder eingelesen ändert die Datei nichts
  ([docs/product-data/README.md](docs/product-data/README.md#export)).
- Produktdaten: Das Blatt *Attribute* tauscht Schlüssel, Unterscheidung mehrerer Werte, Datentyp und Sichtbarkeit der
  Merkmale sowie die Sichtbarkeit ihrer Gruppe aus (`attrkey`, `instancekey`, `datatype`, `visibility`,
  `setvisibility`). Ein Merkmal mit Schlüssel wird auch unter geänderter Bezeichnung wiedererkannt, ein bisher
  schlüsselloses erhält den Schlüssel an Ort und Stelle; leere Zellen ändern nichts. Mehrdeutige Zuordnungen, doppelte
  Schlüssel und Werte, die nicht zum Datentyp passen, lehnt die Vorschau mit Grund ab. Der KI-Export enthält Schlüssel
  und Datentyp, aber keine Sichtbarkeit ([docs/product-data/README.md](docs/product-data/README.md)).
- Produktdaten: Das Artikelblatt kennt die Prüfspalte `variantof` (Artikelnummer des Elternartikels einer Variante)
  sowie die reinen Exportspalten `slug` (Shop-Adresse) und `shippingclass` (Versandklasse). Der Import ändert damit
  nichts: Weicht `variantof` vom gespeicherten Elternartikel ab, nennt die Vorschau die Zeilen; Varianten werden
  weiter nur auf der Artikelseite angelegt oder gelöst ([docs/product-data/field-reference.md](docs/product-data/field-reference.md)).
- Produktdaten-Export: Das Artikelblatt enthält die Artikelnummer des Elternartikels einer Variante (`variantof`), die
  Adresse des Artikels auf seiner Website (`slug`) und seine Versandklasse (`shippingclass`). *Allgemein* nennt nur den
  Elternartikel, *KI* auch die Adresse, die Versandklasse steht nur in *Vollständig*. Unverändert wieder eingelesen
  ändert die Datei nichts ([docs/product-data/README.md](docs/product-data/README.md#export)).
- Produktdaten-Import: Die Importseiten zeigen unter *Letzte Importe*, wann wer welche Bereiche mit welchen Änderungen
  eingelesen hat. Protokolliert wird jeder bestätigte Import, der etwas ändert, mit Prüfsumme und Format der Datei und
  den betroffenen Artikeln, aber ohne Werte und Dateinamen; Einträge bleiben vorerst unbegrenzt erhalten
  ([docs/product-data/README.md](docs/product-data/README.md#importprotokoll)).
- Produktdaten-Export: Das Profil *Vollständig* nennt den Produktionspartner eines Artikels mit Kontaktnummer und
  Namen (`producer`), nur für Benutzer mit dem Recht, Kontakte anzusehen. Andere Profile und der KI-Export enthalten
  ihn nicht; der Import liest die Spalte ohne Wirkung ([docs/product-data/README.md](docs/product-data/README.md#export)).
- Produktdaten-Import: Für Attribute und Optionen bietet die Vorschau *Ersetzen, auch leere Listen* an. Damit leert
  der Import die Liste jedes vorhandenen Artikels der Datei, der auf dem Blatt keine Zeile hat; die Vorschau nennt
  Anzahl und Artikelnummern vorher. Ohne diese Wahl bleiben solche Listen wie bisher unverändert
  ([docs/product-data/README.md](docs/product-data/README.md)).
- Artikel › Beziehungen: neue Arten *Kompatibel* und *Ähnlich*. Eine Kompatibilität gilt wie Nachfolger und Ersatz
  erst nach Bestätigung und ist die einzige Beziehung, die etwas über die technische Eignung aussagt; ähnliche
  Artikel gelten sofort, aber nie als technisch gleichwertig.
- Artikel: Die Artikelseite weist auf zweifelhafte Codes hin – eine GTIN mit falscher Länge oder Prüfziffer, ein
  Herkunftsland, das kein zweistelliger ISO-Code ist, und eine Zolltarifnummer, die nicht 8, 10 oder 11 Ziffern hat.
  Gespeichert wird der Wert trotzdem unverändert; der Hinweis nennt nur, was zu prüfen ist.
- Shop: Die Produktseite zeigt unter *Alternativen* und *Zubehör* die so verknüpften Artikel, die heute gelten und auf
  derselben Website verkauft werden, mit Link und in der gepflegten Reihenfolge.
- Artikel: *Frühere und weitere Nummern* im Reiter Beziehungen nimmt frühere Artikelnummern, Herstellernummern, GTINs
  und Modellbezeichnungen mit Zeitraum und Herkunft auf. Artikelliste, Artikelauswahl, Sammelbearbeitung und Export
  finden den Artikel über die genaue Nummer; die Auswahl nennt sie, etwa *frühere Nummer AB-77/1*. Belege und die
  aktuelle Artikelnummer bleiben unverändert. Neues Feld *Generation* (Details › Hersteller), auch im Import.
- Artikel: Der Sonderpreis kann einen Zeitraum haben (*Sonderpreis ab* und *Sonderpreis bis* im Reiter Preise, auch
  im Import und Export). Er gilt vom ersten bis zum letzten Tag einschließlich; davor und danach gilt der Verkaufspreis,
  ein Sonderpreis ohne Datum gilt wie bisher. Die Prüfhinweise melden einen Zeitraum, der vor seinem Beginn endet, und
  zählen einen abgelaufenen Sonderpreis nicht mehr als Preis. Auf eBay wechselt der Preis erst beim nächsten Abgleich
  der Angebote.
- Shop: Produktseite, Produktliste, Warenkorb, Kasse, Versandberechnung, Anfrage und Produkt-Feed verwenden einen
  Sonderpreis nur innerhalb seines Zeitraums, gezählt nach dem Datum in der Zeitzone der Website; sonst gilt der
  Listenpreis, auch in den strukturierten Daten für Suchmaschinen. Ein Sonderpreis, der keine Zahl oder negativ ist,
  wird nie angezeigt; der Artikel ist bis zur Korrektur nicht bestellbar.
- Benutzerrechte: *Einkaufspreise (EK und Marge)* ist ein eigenes Recht mit Ansicht und Bearbeiten. Ohne Ansicht
  fehlen Einkaufspreis und Marge auf der Artikelseite, in den Artikeldaten der Auswahl und im Produktdaten-Export,
  Einkaufspreis und Lagerwert in der Bestandsliste (auch Summe und Sortierung) und der Prüfhinweis *Verkaufspreis
  unter Einkaufspreis*; ohne Bearbeiten sind sie schreibgeschützt, und weder Speichern
  noch Import ändern sie. Bestehende Benutzer behalten, was sie bisher sehen, bis das Recht erstmals gesetzt wird;
  neue Benutzer erhalten es nicht. Die Preise in Einkaufsbelegen regelt weiter das Recht für Einkaufsbelege.
- Artikel › Shop: Shop-Titel, Meta-Titel und Meta-Beschreibung sind im Reiter *Shop* pflegbar. Meta-Titel
  und Meta-Beschreibung bestimmen Seitentitel und Beschreibung der Produktseite in Suchmaschinen; ohne
  Eingabe bleibt es bei Shop-Titel bzw. Bezeichnung und Shop-Beschreibung. Überschrift, strukturierte Daten
  und Produkt-Feed behalten Name und Beschreibung des Produkts. Längere Texte als 255 Zeichen werden
  abgelehnt.
- Artikel: Unter Details › *Einkauf und Verkauf* lässt sich ein Artikel für den Einkauf oder den Verkauf ausdrücklich
  sperren, unabhängig von Status, Bestand und Shopfreigabe; die Artikelauswahl nennt die Sperre, etwa *Verkauf
  gesperrt*. Ein gesperrter Artikel wird nicht als neue Position aufgenommen, mit einer Meldung, die den Grund nennt:
  im Verkauf in Verkaufsbelegen, Vorgängen und Angebotsentwürfen aus Anfragen (der Entwurf entsteht ohne ihn und
  nennt ihn), im Einkauf in Anfragen an Lieferanten und Bestellungen. Das gilt auch für eine Option, deren
  verknüpfter Artikel gesperrt ist. Kopien und Umwandlungen behalten die Position
  und weisen im Entwurf auf die Sperre hin. Gutschriften sind ausgenommen, denn sie nehmen Verkauftes zurück: Sie
  nehmen gesperrte Artikel auf und weisen im Entwurf darauf hin. Ein Auftrag, eine Rechnung oder ein Einkaufsbeleg aus
  einer Gutschrift übernimmt die in seiner Richtung gesperrten Artikel samt ihren Optionen nicht und nennt sie in der
  Meldung und in seinen Notizen. Vorhandene Artikel bleiben erlaubt, bestehende Belege unverändert. Auch im Import und
  Export.
- Shop: Ein für den Verkauf gesperrter Artikel bleibt mit Preis und Anfrage sichtbar, kann aber nicht in den
  Warenkorb gelegt werden; eine schon im Warenkorb liegende Position wird mit Hinweis entfernt, und die Kasse lehnt sie
  ab. Aus einer Shop-Anfrage entsteht für ihn kein automatisches Angebot, die Anfrage geht zur Prüfung (*sales_blocked*);
  gesperrtes Zubehör wird in der Anfrage nicht angeboten. Eine vor der Sperre aufgegebene Bestellung wird vollständig
  übernommen, die Bestellansicht nennt die Sperre an der Position.
- Shop: Kategorieseiten bieten Filter nach technischen Merkmalen (Bereich von–bis, Ja/Nein, Auswahl) und einen
  Vergleich von bis zu vier Produkten nebeneinander. Berücksichtigt werden nur öffentlich sichtbare Merkmale, die in
  der Vorlage der technischen Produktgruppe als filterbar oder vergleichbar markiert sind. Werte mit einer
  Bezugsbedingung (etwa Schalldruck in 1 m) werden noch nicht gefiltert oder verglichen, sondern als *nicht
  vergleichbar* gezeigt. Ohne markierte Merkmale bleibt die Kategorieseite unverändert.
- Shop: Produkt-Feed und strukturierte Daten der Produktseite nennen bei lagergeführten Artikeln die Verfügbarkeit:
  *auf Lager*, *nachbestellt* mit dem Datum eines bestätigten Zugangs oder *nicht auf Lager*; ein für den Verkauf
  gesperrter Artikel gilt als nicht auf Lager und bleibt im Feed. Mengen, Lager und Lieferanten werden nie genannt;
  ohne Lagerführung oder ohne Preis entfällt die Angabe.
- Websites: Im Reiter *Produkte* einer Website lässt sich der Zustand ihrer Produkte für den Produkt-Feed wählen
  (neu, generalüberholt oder gebraucht); der Feed und die strukturierten Daten der Produktseite für Suchmaschinen
  nennen ihn dann bei jedem Produkt. Ohne Auswahl bleiben beide wie bisher ohne Zustand.
- Artikel › Import: Die neue Seite *Herstellerpreisliste* übernimmt die Nettopreise einer Herstellerliste (CSV oder
  Excel) als Listenpreise der Artikel, mit Liste, Version und Preisstand als Herkunft. Zugeordnet wird über die
  Herstellernummer beim gewählten Hersteller, auch über frühere Nummern, oder über die Artikelnummer; die GTIN wird nur
  gegengeprüft. Die Vorschau nennt neue und geänderte Preise, Abweichungen über 10 %, Preise 0, andere Währungen,
  Zeilen ohne Artikel und Widersprüche, die nie übernommen werden. Einkaufs- und Verkaufspreis, Status und neue
  Artikel entstehen dabei nicht, Bruttolisten werden abgelehnt, die Datei wird nicht gespeichert. Die jüngste Liste
  eines Herstellers lässt sich zurückziehen; ihre Preise bleiben als Verlauf. Nur mit dem Recht *Einkaufspreise*
  (Bearbeiten).
- Artikel: Der Reiter *Preise* zeigt den aktuellen Listenpreis des Herstellers mit seiner Liste und die früheren
  Listenpreise. Die Exportprofile *Vollständig* und *Preise* enthalten ihn in den Spalten `listprice`,
  `listpricecurrency`, `listpriceunit` und `listpricedate`; der Import liest diese Spalten nicht. Beides nur mit dem
  Recht *Einkaufspreise* (Ansehen); Shop, Feed, öffentliche Seiten und der KI-Export enthalten keine Listenpreise. Der
  Datenbank-Export umfasst die Preislisten und Listenpreise.
- Artikel: Unter Details › Hersteller lässt sich ein *Produktionspartner* aus den Kontakten wählen, etwa das Werk, das
  den Artikel fertigt. Er ist nur intern sichtbar: Shop, Feeds und der KI-Export enthalten ihn nicht, und der Import
  ändert ihn nicht. Nur der vollständige Produktdaten-Export nennt ihn, für Benutzer mit dem Recht, Kontakte anzusehen.
- Artikel: Der neue Reiter *Lieferanten* zeigt, bei wem ein Artikel eingekauft wird: Lieferant aus den Kontakten,
  dessen Bestellnummer, Einkaufspreis mit Währung, Mindestbestellmenge, Lieferzeit, Gültigkeit und Notiz; ein Lieferant
  lässt sich als Standardlieferant markieren. Die Angaben sind intern: sichtbar nur mit dem Recht auf Einkaufspreise,
  änderbar mit dessen Bearbeitungsrecht und dem Recht, Kontakte anzusehen; Shop, Produktfeed, Produktdatenexport und
  KI-Export enthalten sie nicht. Der eigene Einkaufspreis unter *Preise* bleibt unverändert. Der Datenbankexport der
  Verwaltung enthält die Lieferanten und Lieferantenkonditionen.
- Artikel › Eigenschaften: Die Merkmale stehen nach Gruppen. Der eingeklappte Bereich *Vergleich und Sichtbarkeit*
  zeigt je Merkmal, ob es auf der Website, in der Shop-Suche, in Anfragen, Kundenbelegen, bei eBay und im KI-Export
  erscheint und warum. Dort lassen sich Sichtbarkeit, Datentyp und der Schlüssel für Vergleiche festlegen, die
  Sichtbarkeit einer Gruppe in ihrer Kopfzeile; jede Auswahl wird sofort gespeichert. Ohne gesetzte Sichtbarkeit
  bleibt alles wie bisher.
- Artikel › Lieferanten: Unter den Lieferanten lassen sich ihre Konditionen pflegen, als Rabatt auf den Listenpreis
  oder als Nettopreis, für alle Artikel des Lieferanten oder für Hersteller, Marke oder Kategorie des Artikels und mit
  Gültigkeit. Sie sind nur mit dem Recht auf Einkaufspreise sichtbar, erscheinen nie im Shop oder im KI-Export und
  belegen Einkaufsbelege nicht automatisch vor.
- Artikel › Sammelbearbeitung: Der Standardlieferant lässt sich für die Auswahl oder alle Treffer auf einmal setzen,
  über die Kontaktsuche. Artikel, bei denen der Kontakt noch nicht Lieferant ist, erhalten ihn ohne Preis und
  Bestellnummer; vorhandene Lieferanten, Preise und Konditionen bleiben unverändert. Die Vorschau nennt die Zahl der
  neuen Lieferanteneinträge. Dafür sind das Recht zum Bearbeiten der Einkaufspreise und das Recht zum Ansehen von
  Kontakten nötig.
- Artikel › Liste: Neuer Filter „Bestand“ zeigt nur Artikel mit Lagerbestand. Zusammen mit dem Produktstatus listet er
  zum Beispiel die Restbestände auslaufender oder abgekündigter Artikel; die Sammelbearbeitung „alle Treffer“ folgt
  dem Filter. Die Auswahl „Unter Mindestbestand“ listet Artikel, deren Bestand unter dem eingetragenen Mindestbestand
  liegt, auch ohne „Bestand melden“; Export und Sammelbearbeitung der Treffer folgen auch ihr.
- Posteingang › Antworten automatisch vorbereiten: Ist es für das Unternehmen (Einstellungen › Künstliche
  Intelligenz) und im Postfach eingeschaltet, beides standardmäßig aus, schreibt die KI den Antwortvorschlag ohne
  Klick: gleich nachdem die KI-Prüfung eine nötige Antwort erkannt hat oder die Nachricht übernommen oder zugewiesen
  wurde, und nur für die zuständige Person (wer sie übernommen hat oder wem sie zugewiesen ist; im persönlichen
  Postfach der Inhaber). Liste und Nachricht zeigen *Antwort wird vorbereitet* und *Antwortvorschlag bereit*; der
  Vorschlag ist beim Öffnen da und lässt sich bearbeiten und überarbeiten. Gesendet, erledigt oder in einen Entwurf
  übernommen wird nichts; jeder Vorschlag zählt ins Tageslimit, höchstens einer je Nachricht und Stand
  ([docs/mail-inbox.md](docs/mail-inbox.md)).
- Artikel › Eigenschaften: Zahlen bekommen ihre Einheit aus dem Einheitenkatalog, gruppiert nach Größe (zum
  Beispiel Strom, Leistung, Temperatur). Der Wert zeigt die gewählte Einheit gleich mit; eine Zahl ohne Einheit
  erhält den Hinweis, dass sie sich so nicht vergleichen lässt. Bei Textmerkmalen bleibt die Einheit ausgeblendet.
- Produktdaten-Import: Die Spalte `unitcode` des Blatts *Attribute* liest die Einheit einer Zahl als Code des
  Einheitenkatalogs ein (etwa `kW`, `degC`, `m3_h`); eine leere Zelle behält die gespeicherte Einheit. Wird ein
  Attribut zur Zahl, ist die Einheit Pflicht; eine schon gespeicherte Zahl ohne Einheit bleibt mit einem Hinweis
  erhalten. Das Profil *Vollständig* exportiert die Spalte ([docs/product-data/README.md](docs/product-data/README.md)).
- Produktdaten-Import: Die Spalten `condition` und `sourcedataset` des Blatts *Attribute* lesen Bezugsbedingung und
  Quelle eines Werts als `Schlüssel@Revision` ein, etwa `a35_w7@1`. Erlaubt sind nur vorhandene Bezugsbedingungen und
  freigegebene technische Datensätze des Artikels, nur für Merkmale mit Schlüssel und Quellen nur mit dem Recht für
  technische Daten. Eine leere Zelle behält beide, auch für einen geänderten Wert. Ein Import markiert Werte nie als
  geprüft ([docs/product-data/README.md](docs/product-data/README.md)).
- Artikel › Eigenschaften: Ein Merkmal mit Schlüssel kann eine Bezugsbedingung (zum Beispiel Kühlen A35/W7 nach
  EN 14511) und eine technische Quelle angeben; Quellen sind nur mit dem Recht für technische Daten wählbar. Die neue
  Seite *Bezugsbedingungen* legt Bedingungen an, ändert unbenutzte und führt benutzte als neue Revision weiter; die
  Werte wechseln erst nach einer Vorschau, wie viele Werte in welchen Artikeln betroffen sind.
- Artikel › Eigenschaften: Jedes Merkmal zeigt seine Herkunft (von Hand, Import, KI-Vorschlag, Unterlage, technischer
  Datensatz) und ob es geprüft ist. Übernommene Werte ohne Prüfung tragen „Ungeprüft“, geänderte Werte nach einer
  Prüfung „Seit Prüfung geändert“. „Als geprüft markieren“ speichert die Prüfung sofort mit Datum und Benutzer;
  „Prüfung zurücknehmen“ steht gleich daneben.
- Artikel: Das neue Feld *Technische Produktgruppe* in der Übersicht legt fest, welche Merkmalsvorlage für den Artikel
  gilt. Die Gruppen werden unter *Einstellungen › Stammdaten › Technische Produktgruppen* gepflegt; sie sind flach,
  nie öffentlich und ändern weder Produktstatus noch Veröffentlichung. Eine Gruppe, der noch Artikel zugeordnet sind,
  lässt sich nicht löschen; eine nicht mehr angebotene Gruppe bleibt am Artikel als inaktiv sichtbar.
- Artikel › Eigenschaften: Hat der Artikel eine technische Produktgruppe, zeigt der eingeklappte Bereich *Laut
  Vorlage* die erwarteten Merkmale, die noch fehlen; ein eingetragener Wert wird sofort als Merkmal mit Schlüssel,
  Datentyp, Einheit und Sichtbarkeit der Vorlage übernommen. Abweichungen erscheinen nur als Hinweis. Die neue Seite
  *Vorlage* pflegt je Produktgruppe die erwarteten Merkmale mit Datentyp, Einheit, Auswahlwerten, Sichtbarkeit neuer
  Werte und Bezugsbedingung; eine Änderung der Vorlage ändert keinen Artikel.
- Produktdaten-Import: Die Spalte `technicalgroup` des Blatts *Artikel* ordnet Artikel über den Titel ihrer
  technischen Produktgruppe zu, auch viele Artikel auf einmal. Es zählen nur vorhandene technische Gruppen des
  Mandanten, nie eine ID. Eine leere Zelle behält die Gruppe; entfernt wird sie über
  *Leeren* in der Vorschau. Auswahlwerte im Blatt *Attribute* richten sich nach der Vorlage der Gruppe aus derselben
  Datei, auch bei neuen Artikeln. Ein Blatt *Merkmalsvorlagen* des Exports wird nur genannt, nie importiert
  ([docs/product-data/README.md](docs/product-data/README.md)).

### Verbesserungen

- Produktdaten-Export: Das Profil *Vollständig* nennt die technische Produktgruppe eines Artikels mit ihrem Titel
  (`technicalgroup`, nie die ID; leer, wenn die Gruppe entfernt oder nicht eindeutig ist). Arbeitsmappe
  und CSV-Archiv enthalten zum Nachschlagen das Blatt *Merkmalsvorlagen* mit den Vorlagen der Produktgruppen der
  exportierten Artikel, Auswahlwerte als gespeicherte Codes mit Bezeichnung; der Import liest es nie. Andere Profile
  enthalten beides nicht ([docs/product-data/field-reference.md](docs/product-data/field-reference.md)).
- Produktdaten-Export: Das Blatt *Attribute* nennt die Bezugsbedingung (`condition`, Profile *Vollständig* und
  *Technisch*) und den Quelldatensatz eines Werts (`sourcedataset`, nur *Vollständig* und nur mit dem Recht, technische
  Datensätze zu sehen) als Schlüssel@Revision; *Vollständig* zeigt zum Lesen auch Herkunft und Prüfstand des Werts
  (`origin`, `reviewstate`, `reviewed`). Das Profil *KI* enthält keine dieser Spalten
  ([docs/product-data/field-reference.md](docs/product-data/field-reference.md)).
- Posteingang › Aufräumen: Werbung mit einer genannten, nicht bestätigten Frist steht auch dann unter *Aufräumen*,
  wenn die KI-Prüfung Rückmeldung oder Dringlichkeit offengelassen hat: abgewählt als Zweifelsfall mit dem konkreten
  Grund (*Zu prüfen: Frist genannt – Aktionsende? · Dringlichkeit unklar*) und nur einzeln angekreuzt zu verschieben.
  Bestätigte Fristen, erbetene Antworten und Dringendes bleiben geschützt. Gilt auch für schon geprüfte Nachrichten,
  ohne neue KI-Prüfung ([docs/mail-inbox.md](docs/mail-inbox.md)).
- Produktdaten-Export: Die Profile *Technisch* und *KI* enthalten auch die Einheit einer Zahl (`unitcode`), wie alle
  Attribute dieser Profile nur für öffentliche Merkmale ([docs/product-data/field-reference.md](docs/product-data/field-reference.md)).
- Einkauf: Wird ein Artikel neu in eine Anfrage an einen Lieferanten oder eine Bestellung aufgenommen, gilt der am
  Belegdatum gültige Preis dieses Lieferanten aus dem Reiter *Lieferanten* in der Belegwährung (ohne Umrechnung), bei
  mehreren der mit der höchsten erreichten Mindestmenge. Preise und Mindestmengen gelten je Einheit des Artikels. Die
  Bestellnummer des Lieferanten steht als *Ihre Art.-Nr.* in der Positionsbeschreibung. Passt kein Preis eindeutig, gilt
  wie bisher der allgemeine Einkaufspreis; wer Einkaufspreise sehen darf, liest unter dem Preis, welcher gilt und warum.
  Kopien, Umwandlungen, Importe, manuelle Preise und bestehende Belege bleiben unverändert; Lieferantenkonditionen
  wirken weiterhin nicht.
- Produktdaten-Export: Übersetzte Websitetexte stehen je Websitesprache als Spalte `<feld>:<sprache>` (etwa
  `shoptitle:en_US`) direkt hinter ihrem Feld; die Profile *Vollständig* und *Text* enthalten alle fünf Texte, das Profil
  *KI* Shop-Titel und Shopbeschreibungen ohne Metatexte ([docs/product-data/field-reference.md](docs/product-data/field-reference.md)).
- Produktdaten-Import: Die Spalten `<feld>:<sprache>` der Websitesprachen werden wieder eingelesen. Eine gefüllte Zelle
  setzt den übersetzten Text, eine leere behält ihn, außer ihre Spalte wird in der Vorschau zum Leeren gewählt; die
  Vorschau zählt neue, geänderte und unveränderte Übersetzungen. Texte nur einer Website bleiben unberührt
  ([docs/product-data/README.md](docs/product-data/README.md)).
- Produktdaten-Export: Das Profil *Text* enthält auch Meta-Titel und Meta-Beschreibung der Artikelseite
  (`metatitle`, `metadescription`); unverändert wieder eingelesen ändert die Datei nichts
  ([docs/product-data/field-reference.md](docs/product-data/field-reference.md)).
- Artikelliste: Die Prüfhinweise nennen auch öffentliche Artikel ohne Bild, Bilder ohne eigenen Titel, Downloads ohne
  Titel, mehrfach zugeordnete Dateien und doppelte Merkmalswerte ([docs/product-data/README.md](docs/product-data/README.md)).
- Posteingang › Aufräumen: Werbung, die nur die KI-Prüfung erkannt hat, steht in der Gruppe ihres Absenders.
  Zweifelsfälle bleiben abgewählt mit Grund in ihrer Gruppe (*Zu prüfen: Dokument angehängt*, *Frist genannt –
  Aktionsende?* …) und gehen nur einzeln angekreuzt mit, nie mit *Alle auswählen* oder der ganzen Gruppe; *Zu prüfen*
  zeigt nur sie. *Behalten* wirkt ohne Neuladen mit *Rückgängig*; eine geänderte Liste behält die abgewählten
  Nachrichten.
- Posteingang › KI-Hinweise: Jede Posteingangsliste und die Postfachseite zeigen in einer Zeile den Stand der
  KI-Prüfung: geprüft, offen, übersprungen, fehlgeschlagen und selbst zu prüfen, die letzte Prüfung und warum offene
  Prüfungen warten (Hintergrundprüfung läuft nicht, Pause, Tageslimit oder sein Anteil für ausgewählte und bestehende
  Nachrichten). Prüfungen, die nach 24 Stunden verfallen würden, werden vorher genannt. Nur Zahlen, nur für die
  eigenen Postfächer ([docs/mail-inbox.md](docs/mail-inbox.md)).
- KI-Hintergrundprüfung: Jeder Lauf von `application/cli/mail-ai.php --mode=run` vermerkt Start und Ende (eine
  Datenzeile in `mailworker`, keine Schemaänderung). Die Seite *Künstliche Intelligenz* zeigt, ob die
  Hintergrundprüfung läuft und wie viele Aufrufe je Lauf erlaubt sind. <!-- betrieb -->
- Posteingang › Antwort vorschlagen: Angaben, die in der Unterhaltung schon genannt wurden (etwa Seriennummer, Typ,
  Modell oder Artikelnummer, nur aus Nachrichten desselben Postfachs), gehen als bekannte Angaben mit; die KI fragt
  nicht erneut danach. Wurde eine Angabe mit verschiedenen Werten genannt, wählt die KI keinen davon, sondern fragt
  gezielt, welcher gilt. Die Angaben stehen aufklappbar beim Vorschlag.
- Posteingang › Antwort vorschlagen: Bereitet eine Kollegin oder ein Kollege schon eine Antwort auf dieselbe Nachricht
  vor oder hat schon einen Vorschlag, nennt der Abschnitt das mit Namen (*… bereitet gerade eine Antwort vor*). Einen
  eigenen Vorschlag gibt es dann nur nach *Trotzdem eigenen anfordern*; so wird nichts doppelt angefragt.
- KI-Hintergrundprüfung: `application/cli/mail-ai.php --mode=run` schreibt automatisch vorbereitete Antworten nach den
  angeforderten Vorschlägen und den Prüfungen neuer Nachrichten, vor den Prüfungen bestehender Nachrichten, im selben
  Tageslimit und in denselben Aufrufen je Lauf; die Laufausgabe zählt sie unter `prepared`. <!-- betrieb -->
- Datenbank-Export (SQL): Berechnete (erzeugte) Spalten stehen nicht mehr in den `INSERT`-Anweisungen. Die Datenbank
  berechnet sie beim Einspielen selbst; eine Datei mit Werten für sie ließe sich nicht einspielen. Der CSV-Export
  enthält sie weiter ([docs/export-database.md](docs/export-database.md)). <!-- betrieb -->
- Produktdaten-Export: Das Profil *KI* nennt Hersteller, Marke, Baureihe, Kategorie, Shop-Kategorie, Steuersatz und
  Einheit mit Namen statt interner IDs. Es lässt die internen Arbeitsfelder weg (Lagerführung, Meldebestand, Lager,
  Shop, Marktplatzkategorien, Anheften); Einkaufsdaten, Notizen und Preiskonditionen fehlen wie bisher. Das Profil
  *Technik* enthält im Blatt Attribute keine Preise und Preiskonditionen mehr. Unverändert wieder eingelesen ändern
  beide Dateien nichts ([docs/product-data/README.md](docs/product-data/README.md#export)).
- Belege (Positionen): DEWAWI rechnet Preise nicht um. Ein Artikel oder eine Option mit Preis in einer anderen Währung
  als der Beleg wird deshalb nicht mehr aufgenommen; die Meldung nennt beide Währungen. Eine Position, die bereits in
  einer anderen Währung steht, zeigt unter dem Preis einen Hinweis, etwa *Preis in USD, Beleg in EUR: wird nicht
  umgerechnet*. Gilt für Verkaufs-, Einkaufs- und Vorgangsbelege; bestehende Positionen bleiben unverändert.
- Belege (Positionen): Anfragen an Lieferanten und Bestellungen übernehmen den Einkaufspreis des Artikels statt des
  Verkaufspreises, auch beim Erstellen aus einem Angebot oder Auftrag, dann ohne dessen Preisregeln. Ohne
  Einkaufspreis bleibt der Preis 0, und die Position bittet unter dem Preis, ihn einzutragen. Umgekehrt übernimmt ein
  Verkaufsbeleg aus einer Bestellung den Verkaufspreis von Artikel oder Option; fehlt er, weist die Position darauf
  hin. Bestehende Belege bleiben unverändert.
- Einkauf: Eine Anfrage an Lieferanten oder Bestellung lässt sich nicht festschreiben, solange eine Position eines
  Artikels ohne Einkaufspreis zum Preis 0 steht; die Meldung nennt die Position. Bewusst kostenlose Positionen bleiben
  möglich: mit Einkaufspreis 0 am Artikel, mit Preis 0 an einem Artikel mit Einkaufspreis, ohne Artikel oder als
  Option. Wurde am Artikel früher 0 als Einkaufspreis eingegeben, speicherte DEWAWI ihn als *kein Einkaufspreis*;
  tragen Sie die 0 dann neu ein. Festgeschriebene Belege bleiben unverändert.
- Verkauf: Hat der Kunde eines Verkaufsbelegs unter *Zahlung* eine Preisregel, auch als gemeinsamer Kontakt eines
  übergeordneten Mandanten, erhält jeder Artikel, den Sie als Hauptposition neu aufnehmen, diese Regel einmal als
  Positions-Preisregel *Kundenrabatt*. Der Listenpreis bleibt Preis der Position, der Rabatt steht sichtbar daneben und
  lässt sich ändern oder löschen. Optionen folgen nur über die Einstellung der Hauptposition. Einkaufsbelege, Kopien, Umwandlungen und aus dem Shop übernommene Bestellungen
  erhalten keine zusätzliche Regel. Ein späterer Kundenwechsel rechnet nichts um; bestehende Belege bleiben unverändert.
- Kontakte: Der Betrag der Preisregel wird als Zahl zwischen 0 und 99.999.999,99 geprüft; Text oder negative Werte
  lehnt das Formular ab. Ein Rabatt über 100 % oder ein fester Rabatt ab dem Listenpreis wird nicht in Belege
  übernommen.
- Verkauf: Gilt für einen Artikel am Datum des Verkaufsbelegs (ohne Datum heute) ein Sonderpreis, übernimmt der Beleg
  ihn beim Aufnehmen des Artikels als Hauptposition, wenn er günstiger ist als der Listenpreis mit der Preisregel des
  Kunden; sonst gilt der Listenpreis mit *Kundenrabatt*. Beides wird nie kombiniert, bei Gleichstand gilt der
  Kundenrabatt. Im Entwurf steht unter dem Preis *Sonderpreis, Listenpreis …*; der Preis bleibt änderbar.
  Einkaufsbelege, Kopien, Umwandlungen, Shop-Übernahmen und bestehende Belege bleiben unverändert.
- Anfragen: Ein Angebotsentwurf aus einer Anfrage ohne dokumentierten öffentlichen Preis beginnt wie ein von Hand
  aufgenommener Artikel: mit dem heute gültigen, günstigeren Sonderpreis oder mit dem Listenpreis und dem
  *Kundenrabatt* des Kunden. Ein in der öffentlichen Auswahl dokumentierter Preis bleibt wie bisher der Startpreis;
  bereits erstellte Angebote bleiben unverändert.
- Verkauf, Einkauf und Vorgänge: Einkaufspreis, Rohertrag und Marge je Position sehen nur Benutzer, die Einkaufspreise
  sehen dürfen; ohne eigenen Eintrag entscheidet wie bisher das Artikelrecht. Der Positionspreis in Einkaufsbelegen
  bleibt der Belegpreis und sichtbar, und ein neu aufgenommener Artikel übernimmt dort weiter seinen Einkaufspreis
  oder den gültigen Preis des Lieferanten, denn wer Einkaufsbelege bearbeitet, sieht die Einkaufspreise ohnehin.
- Produktdaten-Import: Die Vorschau zeigt in der Gruppe *Sichtbarkeit in Shop und Website* jeden Artikel, der durch
  den Import öffentlich wird, nur noch seine Archivseite zeigt oder nicht mehr öffentlich ist, mit altem und neuem
  Zustand. Die Freigabe der Archivseite (`archivepublic`) ist jetzt im Export-Profil *Vollständig* enthalten und
  importierbar ([docs/product-data/README.md](docs/product-data/README.md)).
- Produktdaten-Import: Das erneute Einlesen vorhandener Artikel mit Attributen und Optionen ist deutlich schneller.
  Bei 535 Artikeln mit 6.806 Attributen und 14.634 Optionen braucht die Vorschau 1,2 statt 9,8 Sekunden und der
  Import 1,5 statt 15,6 Sekunden; bei mehr Artikeln wächst der Abstand.
- Produktdaten-Export: Excel-Dateien speichern wiederholte Texte nur einmal. Beim Wiedereinlesen braucht der Import
  dadurch rund ein Drittel weniger Arbeitsspeicher; Inhalt und Ergebnis des Imports bleiben gleich. Ist eine Auswahl
  für eine wieder einlesbare Excel-Datei zu groß, nennt die Meldung kleinere Auswahl, kleineren Inhalt oder CSV-ZIP
  als Ausweg.
- Produktdaten-Import: Vorschau und Import großer Kataloge mit Attributen und Optionen brauchen deutlich weniger
  Arbeitsspeicher: Gespeicherte Werte werden in Gruppen von Artikeln gelesen, und die gelesene Excel-Datei gibt ihren
  Speicher vor der Vorschau frei. Das erneute Einlesen einer eigenen Excel-Datei mit 535 Artikeln, 6.806 Attributen
  und 14.634 Optionen braucht je Anfrage höchstens rund 170 MB statt mehr als 256 MB, als CSV-ZIP 128 MB; Ergebnis
  und Dauer bleiben gleich.
- Shop: Nimmt man einen Artikel mit Status *Ausgelaufen* oder *Archiviert* von der Website (Shop oder Shop-Kategorie
  entfernt), melden seine Adresse und seine Weiterleitungen künftig *dauerhaft entfernt* (HTTP 410) statt *nicht
  gefunden*. Kommt der Artikel wieder auf die Website, leiten sie erneut auf ihn weiter. Aktive Artikel verhalten
  sich wie bisher.
- Produktdaten-Import: Die Vorschau nennt bei jeder Preisänderung (Verkaufs-, Einkaufs- und Sonderpreis) die
  Abweichung in Prozent. Preise, die sich um mehr als 10 % ändern oder 0 werden, stehen zuerst in der geöffneten
  Gruppe *Auffällige Preisänderungen*, damit eine falsche Preisliste, Währung oder Preiseinheit vor dem Speichern
  auffällt.
- Produktdaten-Import: Nimmt ein Import einen Artikel von der Website (Shop oder Shop-Kategorie leer), nennt die
  Vorschau in der Gruppe *Sichtbarkeit* seine Shop-Adresse und was sie danach meldet: „nicht gefunden“ oder, bei
  ausgelaufenen und archivierten Artikeln, „dauerhaft entfernt“.
- Bedienung: Dialoge wie Mehrfachbearbeitung, Produktdaten-Export oder Import nutzen auf Telefonen und Tablets die
  ganze Bildschirmbreite und halten Abstand zum Rand, statt dass ihr Inhalt am Rand klebt. Dialoge, die eine eigene
  Seite zeigen (etwa die Artikelauswahl), behalten den ganzen Bildschirm.
- Artikelbeziehungen lassen sich im Code ändern (Zeitraum, Notiz, Reihenfolge) und innerhalb der Transaktion eines
  Imports schreiben; ein geänderter Zeitraum hebt eine Bestätigung auf. Eine Importvorschau prüft geplante Beziehungen
  ohne Schreiben, auch auf Kreise in der Nachfolgerkette. Grundlage für den Import von Beziehungen. <!-- intern -->
- Lager: Eine gemeinsame Lesefunktion liefert für Produkt-Feed und Produktseite nur den groben Verfügbarkeitsstatus
  (vorrätig, ab dem Datum eines bestätigten Zugangs, nicht vorrätig) nach derselben Regel wie die Lagerplanung, nie
  Mengen; Artikel ohne Lagerführung erhalten keinen Status, für den Verkauf gesperrte gelten als nicht vorrätig. <!-- intern -->
- Bedienung: Reiter, etwa auf Artikel-, Kontakt- und Vorgangsseiten, stehen auf Telefonen in einer Zeile, die sich
  seitwärts wischen lässt; ein Schatten am Rand zeigt weitere Reiter an. Jeder Reiter ist mindestens 44 px hoch, und
  ein mit der Tastatur gewählter Reiter rückt samt Fokusrahmen ganz ins Bild.
- Shop: Produkt-Feed und strukturierte Produktdaten nennen die GTIN (eigene, sonst die des Herstellers), wenn ihre
  Prüfziffer stimmt, und die Herstellerartikelnummer als MPN. Fehlt ein Wert oder ist er ungültig, bleibt er weg.
- Artikel- und Kontaktliste: *Übernehmen* erscheint nur noch in der Auswahl, die aus einem Beleg geöffnet wird,
  und nicht mehr in der Liste selbst, wo es nichts zu übernehmen gab.
- Artikel › Übersicht: Die Tags stehen nach den Stammdaten (nach *Baureihe*) statt als erstes Feld, wie bei
  Kontakten.
- Artikelliste: Die Schaltfläche des Produktdaten-Exports heißt *Produktdaten exportieren* und unterscheidet sich
  damit vom Listenexport *Exportieren*.
- Artikel › Mehrfachbearbeitung: *Vorschau anzeigen* ist die hervorgehobene Hauptaktion. Zeigt die Vorschau
  Änderungen, wird *Änderungen übernehmen* hervorgehoben und eine neue Vorschau zur Nebenaktion.
- Shop: Der öffentliche Name eines Artikels ist sein Shop-Titel, sonst seine Bezeichnung: in Überschrift und
  Seitentitel der Produkt- und Archivseite, in der Brotkrumennavigation, in Produktlisten, im Produkt-Feed,
  in den Hinweisen auf Nachfolger, Alternativen und Zubehör und in den Produktvorschlägen der Anfrageformulare.
  Interne Masken und Belege zeigen weiter die Bezeichnung.
- Technische Merkmale: Website, Shop-Suche, Anfrage, Kundenbelege, Datenblatt, eBay und die Teilprofile des
  Produktdaten-Exports entscheiden über die Sichtbarkeit eines Merkmals an einer Stelle. Solange an Merkmal und
  Gruppe keine Sichtbarkeit gesetzt ist, zeigt jede Ausgabe dieselben Merkmale wie bisher. <!-- intern -->
- Kälteauslegung der Website: Verdichter- und Kältekreisanzahl aus Artikelmerkmalen stehen in der Auswahl und in
  der Anfragezusammenfassung für den Kunden nur, solange ihr Merkmal auf der Website sichtbar ist. Berechnung,
  Reihenfolge und gespeicherter Nachweis bleiben unverändert; interne Ansichten zeigen beide Werte. Die
  Zusammenfassung einer früheren Anfrage richtet sich nach der aktuellen Sichtbarkeit; ihre gespeicherten Daten
  ändern sich nicht. <!-- intern -->
- Artikel › Import: Die Vorschau weist wie die Artikelseite auf eine zweifelhafte GTIN, ein unbekanntes Herkunftsland
  (kein ISO-Ländercode) oder eine ungewöhnliche Zolltarifnummer hin, mit den betroffenen Zeilen und Werten. Übernommen
  werden die Werte trotzdem wie angegeben.
- Artikel › Beziehungen: Die Beziehungsart *Zubehör* heißt jetzt *Empfohlenes Zubehör*. Preis und Konfiguration von
  Zubehör bleiben bei den Optionen des Artikels; in Import und Export bleibt der Wert `accessory`.
- Artikel haben auf der Übersicht ein Feld „Interne Bemerkungen“ für Hinweise des Teams. Es erscheint nicht im Shop,
  in Produktfeeds, auf Belegen oder im KI-Export.
- Technische Merkmale: Der Server speichert Schlüssel, Datentyp und Sichtbarkeit eines Merkmals und die Sichtbarkeit
  einer Gruppe mit Bearbeitungsrecht und Sperre des Artikels; ein vergebener Schlüssel bleibt fest, eine Zahl wird
  erst bei eindeutiger Schreibweise übernommen, und je Ausgabe ist ablesbar, ob und warum ein Merkmal erscheint.
  Die Oberfläche beschreibt der Eintrag *Artikel > Eigenschaften* zu Gruppen und Sichtbarkeit. <!-- intern -->
- Artikel › Sammelbearbeitung: Einkaufs- und Verkaufsfreigabe lassen sich für die Auswahl oder alle Treffer auf einmal
  erlauben oder sperren, mit Vorschau wie die übrigen Felder. Varianten behalten ihre eigene Freigabe.
- Technische Auslegung: Verdichtermodell, Verdichteranzahl, Kältekreisläufe, Kältemittel und das Auslegungsverfahren
  werden an ihrem Merkmalsschlüssel erkannt, ohne Schlüssel weiter an ihrer Bezeichnung. Ein umbenanntes Merkmal mit
  Schlüssel wird weiter ausgelegt, und das Auslegungsverfahren bleibt intern, auch beim Ersetzen durch ein
  Produktdatenblatt ohne dieses Merkmal. Gespeicherte Auslegungen und veröffentlichte Nachweise bleiben unverändert.
- Shop-Anfragen: Katalogfilter einer Anfrage können ein Merkmal über seinen Schlüssel nennen und finden es dann auch
  nach einer Umbenennung; ohne Schlüssel gilt weiter die genaue Bezeichnung. Auch die Verdichter- und Kältekreisanzahl
  der Kälteauslegung im Shop richtet sich nach der Sichtbarkeit des Merkmals mit diesem Schlüssel.
- Artikel › Beziehungen: Bei Ersatzteilen steht der aktuelle Lagerbestand des Ersatzteils direkt in der Zeile, damit
  die Verfügbarkeit ohne Wechsel zum Ersatzteil erkennbar ist.
- Belege › Artikelauswahl: Hat ein Artikel einen bestätigten Nachfolger oder Ersatz, nennt die Auswahl dessen
  Artikelnummer als Hinweis. Der gewählte Artikel wird weiterhin unverändert übernommen.
- Belege › Positionen: Eine Position in einem bearbeitbaren Beleg nennt einen Produktstatus des Artikels außer „Aktiv“
  als Hinweis, etwa nach dem Kopieren oder Umwandeln eines Belegs („Der Artikel läuft aus.“). Die Position bleibt
  unverändert; bei einem ausgelaufenen oder archivierten Artikel bittet der Hinweis um Prüfung.
- Technische Merkmale: Ein Zahlenmerkmal kann seine Einheit aus einem festen Einheitenkatalog tragen (zum Beispiel
  kW, °C oder m³/h). Umgerechnet wird nur innerhalb derselben Größe; °C und K sowie Schallpegel nie. Die bisherige
  Einheit als Anzeigetext bleibt unverändert. Die Oberfläche beschreibt der Eintrag *Artikel > Eigenschaften* zum Einheitenkatalog. <!-- intern -->
- Artikel › Lieferanten: Lieferantenzeilen und Konditionen lassen sich mit *Bearbeiten* direkt ändern, statt sie zu
  entfernen und neu anzulegen. Es gelten dieselben Prüfungen und Rechte wie beim Hinzufügen; die Änderung einer Kondition
  wirkt auf alle Artikel, für die sie gilt.
- Technische Merkmale: Ein Wert kann seine Bezugsbedingung nennen (zum Beispiel Leistungspunkt A35/W7, Klima der
  saisonalen Effizienz, Schallmessung oder elektrischer Anschluss) und den freigegebenen technischen Datensatz, aus dem
  er stammt. Bezugsbedingungen werden je Mandant mit Revisionen gepflegt; eine verwendete Revision bleibt unverändert.
  Die Oberfläche beschreiben die Einträge *Artikel > Eigenschaften* zur Bezugsbedingung und die Seite *Bezugsbedingungen*. <!-- intern -->
- Technische Merkmale: Jeder Wert kennt seine Herkunft (manuell, Import, KI, Unterlage, Datensatz) und seinen
  Prüfstand. Als geprüft markiert ihn nur eine Person mit Bearbeitungsrecht; die Prüfung gilt nur, solange der Wert
  unverändert ist, und zeigt danach „geändert seit Prüfung“. Importe und Kopien prüfen nie, ein Import macht aus einem
  KI-Wert keinen anderen; eine Unterlage als Quelle muss am Artikel verwendet und lesbar sein. <!-- intern -->
- Technische Merkmale: Eine technische Produktgruppe kann eine Merkmalsvorlage tragen, die festlegt, welche Merkmale
  ihre Artikel haben sollen (Schlüssel, Datentyp, Einheit, Auswahlwerte, Sichtbarkeit, Filter und Vergleich im Shop,
  verlangte Bezugsbedingung). Der Artikel zeigt fehlende und abweichende Merkmale und legt einen Wert aus der Vorlage
  erst mit einem eingetragenen Wert an; die Vorlage ändert keinen gespeicherten Wert. Die Oberfläche beschreiben die Einträge zur *Technischen Produktgruppe* und zur Seite *Vorlage*.
  <!-- intern -->

### Fehlerbehebungen

- Shop-Anfragen: Die Gerätevorschläge eines Anfrageformulars beschreiben ein Produkt mit seiner Website-Kurzbeschreibung,
  sonst mit der ausführlichen Website-Beschreibung und erst danach mit der Artikelbeschreibung, wie die Produktseite;
  bisher zeigten sie immer die Artikelbeschreibung.
- Posteingang: Eine Sammelverschiebung (etwa *Alle auswählen* beim Aufräumen, auch über alle Posteingänge oder in
  Teilen) lässt Nachrichten an ihrem Ort, die seit dem Klick jemand übernommen, zugeordnet oder mit einer Frist oder
  Wiedervorlage versehen hat. Das Ergebnis nennt sie mit ihrer Zahl; bisher wurden sie mitverschoben.
- Artikel: Ein Einkaufspreis 0 bleibt beim Speichern 0 und erscheint als *0,00*; bisher speicherte das Formular ihn
  wie ein leeres Feld als *kein Einkaufspreis*. Ein leeres Feld bedeutet weiterhin kein Einkaufspreis. Gespeicherte
  Artikel bleiben unverändert.
- Bilder an Artikeln, Shop-Kategorien und Slides lassen sich wieder hochladen, benennen und löschen. Seit 1.2.0
  lehnte DEWAWI diese Änderungen mit einer leeren Seite ab (HTTP 405); gespeicherte Dateien werden unverändert nur
  berechtigt ausgeliefert. Nach dem Hochladen bleibt die Artikelseite geöffnet, statt auf eine Verwaltungsseite zu
  wechseln.
- Die Galerie meldet das Ergebnis des Hochladens jetzt in der Sprache des Benutzers statt auf Englisch: Ein Erfolg
  erscheint grün, eine abgelehnte Datei wird mit ihrem Namen genannt. Der Reiter *Downloads* weist darauf hin, dass
  seine Dateien öffentlich abrufbar sind.
- Artikel: Das Löschen eines Downloads entfernt die Datei nicht mehr, solange ein älterer Dateieintrag des Artikels
  sie noch verwendet.
- Die Pfeile in der Galerie von Artikeln, Shop-Kategorien und Slides ordnen Bilder und Downloads wieder um; vorher
  lehnte DEWAWI das Verschieben ab. Nur wer den Datensatz bearbeiten darf, kann die Reihenfolge ändern.
- Geteilte Artikel: Ein Untermandant kann Bilder und Downloads eines Artikels, den sein Hauptmandant mit ihm teilt,
  hochladen, benennen, sortieren und löschen. Bisher landeten seine Uploads bei ihm selbst und fehlten in der Galerie.
  Die Dateien gehören jetzt dem Hauptmandanten; beide sehen sie, und sie werden wie dessen andere Medien auf seiner
  Webseite öffentlich.
- Shop-Kategorien: Neue Downloads landen im selben Ordner wie die Downloads der Artikel, aus dem der Shop sie
  veröffentlicht; ein gleichnamiger Download eines Artikels wird dabei nicht ersetzt. Ältere Kategorie-Downloads im
  bisherigen Ordner lassen sich in der Verwaltung wieder öffnen, und ein neuer Download erhält nie den Namen einer
  solchen Datei. Beim Löschen bleibt eine Datei erhalten, solange ein Artikel oder eine Kategorie sie noch verwendet.
- Datenbank-Update: Ein Schritt, der einer Tabelle mit einer virtuellen Spalte (etwa `itematr` seit Migration 006)
  Spalten hinzufügt, wird jetzt dem Terminal zugewiesen. Die Update-Seite bot ihn bisher an, obwohl MariaDB ihn dort
  ablehnt und der Schritt danach als fehlgeschlagen stehen bliebe. <!-- intern -->
- Release-Prüfung auf GitHub: Der Workflow baut und prüft nach dem Tag-Push die Releasedateien nur mit Leserechten
  und hält sie als Artefakte bereit; er legt keine Releases mehr an. Das Release legt der Maintainer von Hand an und
  veröffentlicht es, nachdem die Prüfsummen des Laufs mit den vorbereiteten übereinstimmen. Zuständigkeiten und
  Ablauf stehen in [tools/release/README.md](tools/release/README.md). <!-- intern -->

### Sicherheit

- Shop: Ein Slider-Bild verlinkt nur noch auf relative Ziele und Adressen mit http, https, mailto oder tel. Ein
  anderes gespeichertes Ziel, etwa `javascript:`, zeigt das Bild ohne Link; das gilt auch für vorhandene Slides.

### Datenbank und Migrationen

Sechzehn Migrationen im Übergang `1.3.0-1.3.1` (Katalog: [install/config/migrations/README.md](install/config/migrations/README.md));
`structure.sql` enthält für Neuinstallationen denselben Endstand.

| Migration | Inhalt | Datenänderung |
| --- | --- | --- |
| 001 | `item.generation` (Generation eines Artikels als Text) und neue Tabelle `itemalias` (frühere oder weitere Artikel- und Herstellernummern, GTIN und Modellnamen eines Artikels für Suche und Import, mit Gültigkeit und Quelle) | keine; die Spalte ist leer, die Tabelle ist leer |
| 002 | `media.doctype`, `language`, `revision`, `validfrom` und `validuntil` (Dokumentart, Sprache, Revision und Gültigkeit eines Downloads) | keine; die Felder sind leer, vorhandene Downloads bleiben gelistet |
| 003 | `item.metatitle` und `item.metadescription` (Meta-Titel und Meta-Beschreibung der Produktseite für Suchmaschinen) | keine; beide Spalten leer, die Website leitet Titel und Beschreibung weiter wie bisher ab |
| 004 | `item.specialpricefrom` und `item.specialpriceuntil` (Zeitraum des Sonderpreises, beide Tage einschließlich) | keine; beide Spalten sind leer, jeder Sonderpreis gilt weiter ohne Zeitraum |
| 005 | `item.purchaseenabled` und `item.salesenabled` (Einkaufs- und Verkaufsfreigabe eines Artikels; 0 = gesperrt) | keine; die Felder sind leer, kein Artikel wird gesperrt |
| 006 | `itematr.attrkey`, `instancekey`, `datatype`, `visibility` und die erzeugte Spalte `activekey` mit eindeutigem Schlüssel je Mandant; `itematrset.visibility` (Schlüssel, Datentyp und Sichtbarkeit technischer Merkmale) | keine; alle neuen Werte sind leer, Website, Belege und Exporte zeigen dieselben Merkmale wie vorher |
| 007 | neue Tabellen `pricelist` (importierte Herstellerpreislisten mit Hersteller, Version, Preisdatum, Währung, Preiseinheit, Dateiname und Prüfsumme) und `itemprice` (Listenpreise der Artikel aus diesen Listen, mit Herkunft) | keine; beide Tabellen sind leer |
| 008 | `item.producerid` (Produktionspartner eines Artikels, ein Kontakt des Mandanten; nur intern) | keine; die Spalte ist leer |
| 009 | neue Tabellen `itemsupplier` (Lieferanten je Artikel mit Bestellnummer, Einkaufspreis, Mindestmenge, Lieferzeit und Gültigkeit) und `supplierterms` (Lieferantenkonditionen: Rabatt auf den Herstellerlistenpreis oder Nettopreis, optional je Hersteller, Marke oder Kategorie) | keine; beide Tabellen sind leer, der eigene Einkaufspreis bleibt unverändert |
| 010 | neue Tabellen `productimportlog` und `productimportitem` (Protokoll bestätigter Produktdatenimporte: Zeitpunkt, Benutzer, Prüfsumme und Format der Datei, Bereiche, Anzahlen und betroffene Artikel, ohne Werte und Dateinamen) | keine; beide Tabellen sind leer |
| 011 | `shop.feedcondition` (Zustand, den eine Website im Produkt-Feed für alle Produkte angibt: neu, generalüberholt oder gebraucht) | keine; die Spalte ist leer, der Feed nennt weiter keinen Zustand |
| 012 | neue Tabelle `itemtext` (Produkttexte eines Artikels in einer weiteren Sprache: Shop-Titel, Kurzbeschreibung, Beschreibung, Meta-Titel und Meta-Beschreibung, für alle Websites dieser Sprache oder eine Website) | keine; die Tabelle ist leer, jede Website zeigt weiter die Texte aus dem Artikel |
| 013 | `mailsuggest.origin` (warum ein Antwortvorschlag ohne Anforderung geschrieben wurde), `mailaiaccess.autosuggest` und `mailbox.autosuggest` (Schalter *Antworten automatisch vorbereiten* für Unternehmen und Postfach) | keine; beide Schalter sind aus, vorhandene Vorschläge gelten als angefordert |
| 014 | `itematr.unitcode` (Einheit eines Zahlenmerkmals als Code aus dem Einheitenkatalog, zum Beispiel `kW` oder `degC`) | keine; die Spalte ist leer, die Einheit bleibt der bisherige Anzeigetext |
| 015 | `itematrcondition` (Bezugsbedingungen technischer Merkmale mit Revisionen) und in `itematr` Bezugsbedingung, Quelldatensatz, Herkunft, Quelldokument mit Seite und letzte Prüfung eines Werts | keine; die Tabelle ist leer, die neuen Spalten sind leer |
| 016 | `itematrtemplate` und `itematrtemplateline` (Merkmalsvorlagen je technischer Produktgruppe), `item.techgroupid` (technische Produktgruppe eines Artikels) und ein eindeutiger Schlüssel (Mandant, Kategorie) in `category` | keine; die Tabellen sind leer, kein Artikel hat eine Gruppe |

- Upgrade 001: Der Schritt legt nur eine Spalte ohne Position und Index und die leere Tabelle `itemalias` an und
  läuft in der Regel über die Update-Seite, ohne Tabellenumbau.
- Upgrade 002: Der Schritt hängt nur fünf Spalten ohne Index an `media` an und läuft in der Regel über die
  Update-Seite.
- Upgrade 003: Der Schritt legt nur zwei Spalten ohne Position und Index an und läuft in der Regel über die
  Update-Seite, ohne Tabellenumbau.
- Upgrade 004: Der Schritt legt nur zwei Spalten ohne Position und Index an und läuft in der Regel über die
  Update-Seite, ohne Tabellenumbau.
- Upgrade 005: Der Schritt hängt nur zwei Spalten ohne Index an `item` an und läuft in der Regel über die
  Update-Seite.
- Upgrade 006: Wegen der erzeugten Spalte, des eindeutigen Schlüssels und der Auswahlwerte zeigt die Update-Seite den
  Terminalbefehl; vorher eine Datenbanksicherung anlegen. Die Dauer wächst mit der Zahl gespeicherter Merkmale (etwa
  1 s je 100 000 Merkmalszeilen auf einem Testserver). Der Schritt bricht mit Fehler 1062 ab und bleibt als
  fehlgeschlagen stehen, falls zwei aktive Merkmale eines Artikels denselben Schlüssel trügen; da es vor diesem
  Schritt keine Schlüssel gibt, kann das beim Upgrade nicht eintreten.
- Upgrade 007: Der Schritt legt nur die zwei leeren Tabellen `pricelist` und `itemprice` an und läuft in der
  Regel über die Update-Seite, ohne Tabellenumbau.
- Upgrade 008: Der Schritt hängt nur eine Spalte ohne Index an `item` an und läuft in der Regel über die
  Update-Seite.
- Upgrade 009: Der Schritt legt nur die zwei leeren Tabellen `itemsupplier` und `supplierterms` an und läuft in
  der Regel über die Update-Seite, ohne Tabellenumbau.
- Upgrade 010: Der Schritt legt nur die zwei leeren Tabellen `productimportlog` und `productimportitem` an und
  läuft in der Regel über die Update-Seite, ohne Tabellenumbau.
- Upgrade 011: Der Schritt hängt nur eine Spalte ohne Index an `shop` an und läuft in der Regel über die
  Update-Seite.
- Upgrade 012: Der Schritt legt nur die leere Tabelle `itemtext` an und läuft in der Regel über die Update-Seite,
  ohne Tabellenumbau.
- Upgrade 013: Der Schritt hängt drei Spalten ohne Index an `mailsuggest`, `mailaiaccess` und `mailbox` an und läuft
  in der Regel über die Update-Seite. Danach ist *Antworten automatisch vorbereiten* überall aus.
- Upgrade 014: Der Schritt hängt eine Spalte ohne Index an `itematr` an. Wegen der erzeugten Spalte aus 006
  baut die Datenbank die Tabelle dabei neu auf; die Update-Seite zeigt deshalb den Terminalbefehl, vorher eine
  Datenbanksicherung anlegen. Die Dauer wächst mit der Zahl gespeicherter Merkmale (etwa 5 s je Million
  Merkmalszeilen auf einem Testserver); Lesezugriffe laufen weiter, Schreibzugriffe auf Merkmale warten so lange.
- Upgrade 015: Der Schritt legt eine leere Tabelle an und hängt neun Spalten mit Indizes und Fremdschlüsseln an
  `itematr` an. Wie bei 014 baut die Datenbank die Tabelle dabei neu auf; die Update-Seite zeigt den Terminalbefehl,
  vorher eine Datenbanksicherung anlegen. Die Dauer wächst mit der Zahl gespeicherter Merkmale (etwa 10 s je Million
  Merkmalswerte auf einem Testserver); Lesezugriffe laufen weiter, Schreibzugriffe auf Merkmale warten so lange.
- Upgrade 016: Der Schritt legt zwei leere Tabellen an, ergänzt `category` um einen eindeutigen Schlüssel und hängt
  eine Spalte mit Index und Fremdschlüssel an `item` an. Die Datenbank baut beide Tabellen dabei neu auf; die
  Update-Seite zeigt den Terminalbefehl, vorher eine Datenbanksicherung anlegen. Die Dauer wächst mit der Zahl der
  Artikel (etwa 15 s je Million Artikel auf einem Testserver); Lesezugriffe laufen weiter, Schreibzugriffe auf Artikel
  und Kategorien warten so lange.

### Upgrade-Hinweise

- Vor dem Update `docs/upgrade-1.3.1.md` lesen. Eine Sicherung ist Pflicht. Die Schritte 006, 014, 015 und 016
  laufen im Terminal, weil sie die Tabellen `itematr`, `item` und `category` umbauen. Sie brauchen freien
  Speicherplatz in der Größe dieser Tabellen; die Update-Seite zeigt den Befehl. Die übrigen Schritte laufen in der
  Regel über die Update-Seite.
- Benutzerrechte: *Einkaufspreise (EK und Marge)* ist ein eigenes Recht. Bestehende Benutzer behalten ihre bisherige
  Ansicht, bis das Recht erstmals gesetzt wird; neue Benutzer erhalten es nicht. Nach dem Update das Recht für die
  Benutzer setzen, die Einkaufspreise sehen oder bearbeiten sollen.
- Posteingang: Die automatische Vorbereitung von Antworten ist für jedes Unternehmen und Postfach aus, bis sie
  eingeschaltet wird; eine Antwort wird nie automatisch gesendet.
- Produktdaten-Import: Herstellerpreislisten über die Seite *Herstellerpreisliste* einlesen, nicht über `price` oder
  `cost` im Artikelblatt.
- Datenbank-Export (SQL): Berechnete Spalten stehen nicht mehr in den `INSERT`-Anweisungen; ältere Exporte bleiben
  einspielbar. <!-- betrieb -->

### Bekannte Einschränkungen

- Es gelten die Einschränkungen von 1.3.0 und früher (siehe unten), soweit oben nicht behoben.
- Shop-Filter und Produktvergleich: Werte mit einer Bezugsbedingung (etwa Schalldruck in 1 m) werden noch nicht
  gefiltert oder verglichen, sondern als *nicht vergleichbar* gezeigt; Vorlagenzeilen, die eine Bedingung verlangen,
  fehlen dort. Bezugsbedingungen sind noch nicht öffentlich (nur Artikel- und Produktdaten-Export, nicht Website,
  Shop, Feeds, JSON-LD); das ist für eine spätere Version vorgesehen.
- Shop-Kategorieseiten mit Filtervorlage laden bei sehr vielen öffentlichen Artikeln (etwa 10.000) langsamer als
  ohne Vorlage.
- Shop-Filter und Produktvergleich erscheinen nur, wo die Vorlage der technischen Gruppe Merkmale als filterbar oder
  vergleichbar markiert. Ohne Vorlage oder ohne markierte Merkmale bleibt die Kategorieseite unverändert.
- Mehrsprachige Shops: Es gibt noch keine hreflang-Angaben, die Merkmalsbezeichnungen in Filter und Vergleich kommen
  einsprachig aus der Vorlage, und Artikel lassen sich nicht je Sprache aus dem Feed ausschließen.
- Technische Produktgruppe: Sie wird am einzelnen Artikel und im Produktdaten-Import (über die Pfadspalte, nie über
  die ID) gesetzt; in der Sammelbearbeitung gibt es sie noch nicht.
- Merkmale, Einheiten und Vorlagen:
  - Migration 016 legt keine Vorlage an und ordnet keine technische Produktgruppe zu; jeder Mandant richtet Gruppen
    und Vorlagen selbst ein (Oberfläche oder Import).
  - Vorhandene Zahlenmerkmale erhalten aus ihrem alten Anzeigetext keine Einheit; bis eine Einheit gesetzt ist,
    gelten sie als nicht vergleichbar und zeigen einen Hinweis.
  - Der Einheitenkatalog ist fest: keine eigenen Einheiten; °C/K und Schallpegel werden nie umgerechnet.
  - Eine verwendete Bezugsbedingung lässt sich nicht ändern, nur als neue Revision weiterführen. Die Werte behalten
    die alte Revision, bis man sie nach einer Vorschau umstellt; das geht für höchstens 500 Werte auf einmal,
    darüber nur über den Produktdaten-Import (Spalte `condition`).
  - Eine geänderte Merkmalsvorlage ändert keine bestehenden Artikel; fehlende Merkmale zeigt der Artikel nur an,
    übernommen werden sie erst mit einer Eingabe.
  - Importierte und kopierte Werte sowie KI-Vorschläge gelten nie als geprüft; ändert sich bei einem geprüften Wert
    später der Wert, die Einheit, die Bezugsbedingung oder die Quelle, zeigt DEWAWI ihn als „Seit Prüfung geändert“.
- Artikel und Lager:
  - „Unter Mindestbestand“ ist nur ein Listenfilter; es gibt keine Benachrichtigung und keinen Bestellvorschlag.
  - Serien- und Chargennummern werden noch nicht unterstützt.
  - Lieferantenkonditionen (Rabatt oder Nettopreis) werden gespeichert, importiert und exportiert, in
    Einkaufsbelegen aber nicht automatisch angewendet.
  - Ein bestätigter Nachfolger oder Ersatz erscheint als Hinweis in der Artikelauswahl; DEWAWI tauscht den gewählten
    Artikel nicht automatisch aus.
  - Technische Produktgruppen haben keine Hierarchie; die Vorlage erreicht man über den Reiter Eigenschaften des
    Artikels.
  - Modellvarianten werden noch nicht getrennt geführt.
- Merkmalsvorlagen: Arbeitslisten zur Datenqualität und ein Prüffilter „fehlt laut Vorlage“ in der Artikelliste sind
  für eine spätere Version vorgesehen.
- Produktdatenaustausch (Import/Export):
  - Downloads im Austausch nur mit Datei, Titel und Reihenfolge; Art, Sprache, Revision und Gültigkeit werden im
    Reiter Downloads gepflegt; im Austausch sind sie für eine spätere Version vorgesehen.
  - Die Importvorschau weist noch nicht auf Abweichungen von der Merkmalsvorlage hin; in 1.3.1 zeigt das nur die
    Artikelseite.
  - Merkmalsvorlagen sind im Austausch nur lesbar; gepflegt werden sie in DEWAWI.
  - Technische Gruppen ordnet der Import nur zu, wenn sie schon vorhanden sind (über ihren Pfad); er legt keine an.
    Eine leere Zelle behält die bisherige Gruppe.
  - Bezugsbedingungen und Quelldatensätze nur als vorhandene Schlüssel mit Revision; der Import legt keine an.
  - Auswahlwerte stehen als Code, nicht als Anzeigetext.
  - Nicht im Austausch: Staffelpreise, Varianten als eigene Felder, historische Nummern und Medien als eigene Liste.
  - Sehr große Produktdatenmappen lassen sich nicht in einem Schritt einlesen: Bei 256 MB PHP-Speicher braucht eine
    Excel-Mappe mit rund 180 000 Zellen (gemessen: 535 Artikel mit 6806 Merkmalen) beim Einlesen rund 180 MB,
    deutlich größere Mappen erreichen die Speichergrenze. DEWAWI meldet dann, dass die Arbeitsmappe die zulässige
    Größe überschreitet, und ändert keine Daten. Dann hilft das CSV-ZIP, das weniger Speicher braucht, oder Export
    und Import in Teilen über die Auswahl oder einen Filter der Artikelliste, etwa je Kategorie.
- Bilder und Downloads:
  - Bilder haben kein eigenes Feld für den Alternativtext. Der Shop nutzt den Bildtitel oder, wenn er fehlt, den
    Artikeltitel, und zwar nicht mehrsprachig.
  - Bildbeschreibung und Linkziel sind nicht importierbar. Sind in einer Zeile alle Zellen für Bild-URLs leer, leert
    der Import die Bildliste des Artikels.
  - Der Import legt nie Dateien oder Bibliotheksdokumente an und löscht keine. Er verknüpft nur vorhandene Dokumente
    über Nummer und Version; als öffentlicher Download erscheinen sie nur, wenn „Als Download veröffentlichen“
    gesetzt ist.
  - Ohne Angabe einer Version nehmen der Reiter Unterlagen und der Import die höchste lesbare, nicht zurückgezogene
    Version, unabhängig von ihrer Gültigkeit; eine veraltete Version wird nur als Hinweis gezeigt.
  - Medien des älteren Typs „Datei“ werden nicht öffentlich verlinkt. Der Produkt-Feed enthält nur Bilder.
- Produktdaten-Export:
  - Das Technik-Profil nennt Bezugsbedingungen als Schlüssel@Revision ohne Klartext; das KI-Profil enthält keine
    Bezugsbedingung. Auswahlmerkmale erscheinen in KI und Technik nur als gespeicherter Code ohne
    Website-Bezeichnung; öffentliche Bedingungstexte und Bezeichnungen sind für eine spätere Version vorgesehen.
  - JSON Lines enthalten keine Merkmalsvorlagen; die technische Produktgruppe steht dort je Artikel.
  - Ist der Name eines Herstellers, einer Kategorie oder einer anderen Referenz mehrdeutig, schreibt der Export für
    alle Artikel die gespeicherte ID statt des Namens, auch im KI-Profil.
  - Eine entfernte, umtypisierte oder nicht eindeutig benannte technische Produktgruppe erscheint leer, ihre Vorlage
    fehlt.
  - Übersetzte Websitetexte erscheinen nur für Sprachen mit Website; Texte, die nur für eine einzelne Website
    gelten, werden nicht exportiert.
  - Ohne die jeweiligen Rechte fehlen Lieferanten, Konditionen, Einkaufsdaten, Produktionspartner und
    Quelldatensätze vollständig, ohne Hinweis in der Datei.
- Preise und Einkauf:
  - Lieferantenpreise gelten je Einheit des Artikels; hat die Position eine andere Einheit, gilt der allgemeine
    Einkaufspreis mit Hinweis. Eine eigene Einheit je Lieferantenzeile gibt es nicht.
  - Der Lieferantenpreis wird nur beim Neuaufnehmen eines Artikels in eine Anfrage an Lieferanten oder Bestellung
    eingesetzt; Kopien, Umwandlungen, Importe und spätere Änderungen von Menge, Datum oder Lieferant ändern den
    Preis nicht.
  - Bei mehreren Preisen eines Lieferanten zählt die beim Aufnehmen (Menge 1) erreichte Mindestmenge; eine spätere
    Mengenänderung wechselt die Staffel nicht.
  - Preise werden nie zwischen Währungen umgerechnet; ein Lieferantenpreis in einer anderen Währung als der Beleg
    bleibt ungenutzt.
  - Gutschriften: Die Rechnung erhält kein Kennzeichen „gutgeschrieben“, es gibt keine Restmengen je Rechnung, und
    Gutschriften buchen keinen Lagerbestand.
  - Lieferantenpreise und Lieferantenkonditionen gelten nur im eigenen Mandanten; ein übergeordneter Mandant vererbt
    sie nicht.
- E-Mail:
  - „Alle (alle Seiten)“ unter Aufräumen verschiebt auch Listen- und Benachrichtigungsmails mit Geschäftsbezug, die
    die KI als Sonstiges ohne nötige Antwort und ohne Frist eingeordnet hat. Sie stehen auch nicht unter „Was ist
    offen?“. „Rückgängig machen“ holt sie zurück. Das ist wie in 1.3.0; eine Abhilfe ist für eine spätere Version
    vorgesehen.
  - „Alle (alle Seiten)“ wählt auch Nachrichten auf Seiten, die nicht geöffnet sind; Zweifelsfälle bleiben immer
    draußen.
  - Werbung mit einer KI-Frist oder einem unklaren Feld erscheint zugleich unter Aufräumen > Zu prüfen und unter
    „Was ist offen?“.
  - Ein KI-Ergebnis „dringend“ oder „Antwort nötig“, das erst zwischen Klick und Ausführung eines Verschiebens
    entsteht, hält die Nachricht nicht zurück.
  - Automatisch geprüft werden nur neue Nachrichten im Posteingang von Postfächern mit automatischer KI-Prüfung.
    Beim ersten Abruf, ältere und hineinverschobene Nachrichten werden nur nach Kopfzeilen eingeordnet.
  - Für Meldungen von Plattformen und Dateiübertragungsdiensten hat die KI-Anweisung noch keine eigene Regel; ihre
    Einordnung kann schwanken.
  - Automatisch vorbereitete Antworten gibt es nur für die zuständige Person; nicht übernommene Nachrichten
    gemeinsamer Postfächer bekommen keinen Vorschlag ohne Klick.
- Auf dem Smartphone nimmt die Werkzeugleiste der Artikelliste mehrere Zeilen ein, bevor die Liste beginnt.
- Release-Prüfung auf GitHub: Der Workflow baut und prüft nur und legt keine Releases an; das Release legt der
  Maintainer von Hand an. <!-- intern -->

## 1.3.0 – 25.12.2026

Release der gemeinsamen Entwicklungslinie (Tag `1.3.0`): Fehlerbehebungen, Sicherheitskorrekturen,
Verbesserungen und neue Funktionen seit 1.2.2, darunter der E-Mail-Posteingang, Artikelbeziehungen, das Lagerbuch
mit Umlagerung und Inventur sowie Produktdaten-Import und -Export. Vier SQL-Migrationen `1.2.2-1.3.0/001`–`004`
legen nur eine neue Tabelle und leere Spalten an. Veröffentlicht als Quellcodearchiv des Tags mit dem konsolidierten
Update `update-1.2.2-1.3.0.sql`; die Quellen tragen die Versionsangabe 1.3.0 und die Snapshot-Referenz. Upgrade
Schritt für Schritt: [docs/upgrade-1.3.0.md](docs/upgrade-1.3.0.md); Release-Notizen:
[docs/release-1.3.0.md](docs/release-1.3.0.md).

### Neue Funktionen

- Artikel › Technik: *Vergleich mit Nachfolgern und Alternativen* rechnet den Artikel und seine Nachfolger,
  Ersatz- und Alternativartikel nach denselben Regeln wie die Auslegung, am Normpunkt oder an einem angegebenen
  Betriebspunkt. Die Tabelle zeigt je Artikel Beziehung, Status, Ergebnis, Kälteleistung, Abweichung und abweichende
  Merkmale; nicht bestätigte Beziehungen und Artikel, die nicht mehr im Sortiment sind, sind gekennzeichnet. Gespeichert
  wird nichts, und das Ergebnis ist keine Herstellerfreigabe ([docs/product-selection.md](docs/product-selection.md)).
- Produktdaten (Artikelimport): Eine Feldreferenz für Menschen und Programme beschreibt jedes importierbare Feld
  mit Bezeichnung, Typ, Pflicht, zulässigen Werten und dem Verhalten leerer Zellen in CSV und Excel. Dazu kommen
  CSV- und Excel-Vorlagen mit synthetischen Beispielen, Vorlagen nur für den Produktstatus und eine Lückenliste mit
  Vorschlägen. Referenz und Vorlagen werden aus den Felddefinitionen des Codes erzeugt
  ([docs/product-data/README.md](docs/product-data/README.md)).
- Shop-Artikelseite: Neben der Artikelnummer stehen jetzt Marke und Baureihe des Artikels. Auslaufende Artikel
  sind sachlich als *Auslaufmodell* gekennzeichnet, mit dem geplanten Verkaufsende, solange es gepflegt ist und noch
  bevorsteht. Strukturierte Produktdaten und Produkt-Feed nennen die Marke; der Hersteller gilt dort nie als Marke.
  Angezeigt werden nur Marken des eigenen Mandanten und aktive Baureihen.
- Shop: Archivseiten für nicht mehr lieferbare Produkte. Ein ausgelaufener oder archivierter Artikel, der seiner
  Website zugeordnet bleibt, behält mit *Archivseite im Shop veröffentlichen* (Artikel › Shop) seine Adresse als Seite
  mit Beschreibung, Merkmalen, Downloads, Kontaktmöglichkeit und dem gepflegten Verkaufsende, ohne Preis, Warenkorb
  und Produktauswahl, auch unter einer deaktivierten Kategorie. Archivseiten erscheinen nicht in Kategorielisten,
  Suche, Sitemap oder Produkt-Feed. Ohne Freigabe meldet die Adresse eines ausgelaufenen Artikels jetzt *dauerhaft
  entfernt* (410) statt *nicht gefunden*; ausgeblendete Artikel bleiben *nicht gefunden*. Jede Variante entscheidet mit
  ihrem eigenen Status. Die Freigabe ist standardmäßig aus und wird nicht importiert oder exportiert. Bestätigte
  Nachfolger, die auf derselben Website verkauft werden, sind auf der Archivseite und der Seite *dauerhaft entfernt*
  verlinkt. Ohne Archivseite leitet die alte Adresse dauerhaft (301) weiter, wenn es genau einen bestätigten Nachfolger
  gibt und er dort verkauft wird.
- Produktdaten-Export: Die Excel-Importseite exportiert alle Artikel oder eine Kategorie samt Unterkategorien als
  Excel-Datei mit den Blättern der Vorlage oder als CSV-Dateien im ZIP. Zur Wahl stehen die Inhalte Vollständig, KI
  (ohne Einkaufspreise, Margen, Notizen, Preisregeln und interne Merkmale), Allgemein, Technik, Preise, Texte und
  Status. Varianten folgen ihrem Artikel als eigene Zeile. Eine exportierte Excel-Datei lässt sich unverändert wieder
  einlesen; Hersteller, Steuersatz, Einheit und Kategorie stehen als Namen darin. Eine Auswahl über den Importgrenzen
  oder ein Wert, den Excel kürzen würde, wird mit Hinweis abgelehnt. Zum Weitergeben an andere Programme gibt es
  zusätzlich JSON Lines: je Artikel eine Zeile mit Merkmalen und Optionen, die Werte wie gespeichert; diese Datei liest
  der Import nicht ein. Die ZIP-Datei mit den CSV-Dateien liest dieselbe Seite unverändert wieder ein; eine veränderte
  ZIP-Datei wird mit dem Grund abgelehnt, bearbeitet wird die Excel-Datei. In der Artikelliste exportiert *Exportieren*
  die ausgewählten Artikel oder alle Treffer des Filters samt Varianten. In Dateien des Produktdatenexports bleiben
  `#Platzhalter#` als gespeicherter Text stehen ([docs/product-data/README.md](docs/product-data/README.md#wieder-einlesen)).
- Artikelliste: *Sammelbearbeitung* ändert Produktstatus, Auslaufdatum, Archivseite, Marke und Baureihe für die
  ausgewählten Artikel oder alle Treffer des Filters, bis zu 500 auf einmal. Die Vorschau zeigt jede Änderung mit
  altem und neuem Wert, dazu die übersprungenen Artikel (gerade in Bearbeitung, Varianten bei Marke und Baureihe);
  gespeichert wird nur die gezeigte Vorschau. Hat sich ein Artikel seither geändert, wird nichts gespeichert.
  Varianten übernehmen Marke und Baureihe vom Hauptartikel; Statuswechsel erscheinen im Statusprotokoll.
- Vorgänge, Belege und Aufgaben: Der Abschnitt *Offene E-Mails im Vorgang* nennt die anderen Belege des Vorgangs mit
  offenen E-Mails, jeweils mit ihrer Anzahl und der Dringlichkeit der dringendsten. Belege und Aufgaben nennen dort auch
  ihren Vorgang. Gezählt wird nur, was der Benutzer lesen darf; Betreff und Absender stehen nur beim jeweiligen
  Datensatz ([Vorgänge](docs/processes.md#open-emails-in-the-case)).
- Artikel › *Beziehungen*: Jeder Artikel nennt seine Nachfolger, seinen Ersatz, Alternativen, Zubehör und
  Ersatzteile, ausgewählt über die Artikelsuche, wahlweise mit Gültigkeit und Hinweis. Nachfolger und Ersatz gelten
  erst, wenn ein Benutzer mit Bearbeitungsrecht sie bestätigt hat; ein Kreis in der Nachfolgerkette, eine Beziehung
  zu sich selbst oder zur eigenen Variante als Nachfolger wird mit Hinweis abgelehnt. Der Artikel des Nachfolgers
  zeigt, auf welchen Artikel er folgt. Eine Beziehung sagt nichts über technische Kompatibilität aus. Der
  Mandanten-Datenexport enthält die Beziehungen.
- Lagerbewegungen, Grund *Umlagerung*: Eine Umlagerung bucht die Menge je Position aus einem Lager aus und in ein
  gewähltes Ziellager desselben Mandanten ein; die beiden Buchungen verweisen als *Gegenbuchung* aufeinander. Artikel,
  Lager, Menge, Art und Grund bleiben danach fest; Datum und Kommentar lassen sich ändern, das Datum gilt für beide
  Buchungen. Eine Umlagerung wird immer als Ganzes gelöscht und lässt sich nicht kopieren. Fehlt das Ziellager oder
  gleicht es dem Lager, bleibt das Formular mit den Eingaben und einem Hinweis stehen.
- Lager und Lagerbewegungen, *Inventur*: Für ein Lager und einen Stichtag zeigt die Zählliste je Artikel mit
  Bestandsführung den Sollbestand, eingrenzbar nach Kategorie und Suchbegriff, zum Drucken, als CSV oder zum direkten
  Eintragen der gezählten Mengen. Vor dem Buchen zeigt DEWAWI die Differenzen; gebucht werden sie mit dem Grund
  *Inventur* zum Stichtag und dem Recht „Lagerbuch bearbeiten“. Hat sich der Sollbestand seit der Prüfung geändert,
  bucht DEWAWI nichts und bittet um eine neue Prüfung; frühere Inventurbuchungen desselben Tages werden genannt.

### Verbesserungen

- E-Mail-Posteingang: Die Gruppe *Rückmeldung prüfen* macht die Startansicht nicht mehr spürbar langsamer; bei vielen
  beantworteten Nachrichten bekannter Kontakte lädt sie etwa 0,7 s schneller. <!-- intern -->
- Lagerbewegungen: Der Bestand eines Lagers fällt durch Buchen, Ändern, Kopieren, Löschen, Umlagern oder das
  Ausliefern einer Reservierung nicht mehr unter 0; die Meldung nennt Artikel, Lager, verfügbaren Bestand und
  Fehlmenge. Unter 0 buchen darf nur eine Korrektur mit Kommentar, und nur wer das Recht „Lagerbuch bearbeiten“ hat;
  dieses Recht wirkt damit erstmals und gehört wie bisher zu den Standardrechten neuer Benutzer. Eine Reservierung,
  die überbuchen darf, liefert ebenfalls nur aus, was am Lager ist; die Meldung nennt dann den Weg über einen Zugang
  oder eine Korrektur mit Kommentar. Bereits negative Bestände bleiben stehen und lassen sich durch Zugänge ausgleichen.
- E-Mail: In der Nachrichtenliste auf dem Smartphone stehen Absender und Uhrzeit in einer Zeile, die Absenderadresse gekürzt
  daneben; jede Nachricht braucht dadurch weniger Platz. Seitlich verschiebbare Filterleisten zeigen am Rand einen
  Schatten, solange dort weitere Filter folgen.
- E-Mail: Auf dem Smartphone stehen *Antworten*, *Allen antworten* und *Weiterleiten* einer geöffneten Nachricht in einer
  Leiste am unteren Bildschirmrand und bleiben beim Lesen erreichbar; beim Tippen in ein Textfeld rückt die Leiste an den
  Seitenanfang zurück.
- Artikelimport: Der Bereich *Produktdaten exportieren* hat kompakte Abstände unter der Überschrift, und *Exportieren*
  steht mit Abstand unter den Auswahlfeldern statt direkt daran.
- Belege: Die Artikelauswahl der Positionen kennzeichnet Artikel, die nicht aktiv sind, mit ihrem Produktstatus
  (*Auslaufend*, *Ausgelaufen*, *Archiviert*, *In Entwicklung*) und nennt das Auslaufdatum, wenn es gepflegt ist. Der
  Hinweis blockiert nichts: Der Artikel lässt sich wie bisher übernehmen, bestehende Belege bleiben unverändert.
- Artikelimport: Zählungen in Vorschau und Prüfbericht stehen als „Preis- und Steueränderungen: 2“ statt mit „(en)“.
  Bricht die Prüfung einer CSV-Datei an der Kopfzeile ab, sagt der Bericht das einmal direkt unter der Meldung, statt
  einen zusätzlichen Fehler „Satz 0“ aufzuführen.
- Artikelimport: In der Vorschau ist *Import bestätigen* die eine hervorgehobene Aktion; eine andere Datei lässt sich
  darunter über *Andere Datei hochladen* einlesen, geänderte Auswahlen prüft *Vorschau aktualisieren*. Die Artikel
  stehen kompakt als neu, geändert und unverändert, geänderte Felder mit ihrer Bezeichnung. Ein abgelehnter Import nennt
  die Fehler direkt unter der Meldung, und der Link zu den erhaltenen Einträgen öffnet deren Liste.
- Technischer Produktvergleich: Jeder Eintrag nennt Status, Marke und Serie des Artikels; ausgelaufene und archivierte
  Artikel werden als *nicht mehr im Sortiment* gekennzeichnet, aber weiter verglichen und nicht zurückgestuft
  ([docs/product-selection.md](docs/product-selection.md)). <!-- intern -->
- Kontaktimport: In der Vorschau ist *Import bestätigen* die eine hervorgehobene Aktion; eine andere Datei lässt sich
  darunter über *Andere Datei hochladen* einlesen, das bei einer Vorschau mit Fehlern gleich geöffnet ist.
- Shops › Versand und Freischaltprüfung: Die deutschen Steuerhinweise sprechen von *Fällen mit Nullsteuersatz* statt
  von *0-%-Fällen*; die Übersetzungsprüfung las das Prozentzeichen als Platzhalter. <!-- intern -->
- E-Mail-Posteingang: *Was ist offen?* hat die Gruppe *Rückmeldung prüfen*. Sie zeigt Nachrichten bekannter
  Kontakte ohne KI-Ergebnis, auf die nach einem Arbeitstag (8 Stunden, Mo–Fr 8–16 Uhr) noch keine Antwort bekannt
  ist, unabhängig vom Alter, bis sie beantwortet, erledigt oder verschoben sind; gesendet, benachrichtigt oder
  verlangt wird dabei nichts. Neue Filter *Unbeantwortet* und *Ohne Zuordnung*,
  Abschnitte nach Eingangstag (*Heute*, *Gestern*, …) und je Zeile der Hinweis *n weitere in dieser Unterhaltung*
  mit dem Weg zur Unterhaltung ([E-Mail-Posteingang](docs/mail-inbox.md#read-state-search-and-filters)).
- E-Mail-Posteingang: Unter dem Titel der Liste steht, wie aktuell sie ist („Zuletzt abgerufen vor 3 Min.“), bei
  *Alle Posteingänge* der älteste Stand der eigenen Postfächer. Liegt der letzte Abruf länger als
  15 Minuten zurück (weitere Ordner: drei Abrufintervalle), nennt ein Hinweis das Postfach; wer es verwaltet,
  findet dort den Weg zu den Details ([E-Mail-Posteingang](docs/mail-inbox.md#retrieval-state-of-a-list)).
- E-Mail-Posteingang: *Was ist offen?* und die ersten Vorgänge der Startansicht haben eine eigene Spalte
  *Handlungsbedarf* mit dem Grund und der Aktion *Erledigt*; zuerst steht, was Menschen festgelegt haben, danach
  nach *KI ·* das Ergebnis der KI. Auf dem Smartphone brechen die Ansichten um, statt am Rand abgeschnitten zu
  werden ([E-Mail-Posteingang](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)).
- E-Mail-Posteingang: Die Liste aktualisiert sich von selbst, solange der Tab sichtbar ist und in den letzten
  5 Minuten benutzt wurde: Sie fragt jede Minute nach, ob sich ihre Nachrichten geändert haben. Eine unbenutzte
  Liste zeigt die Änderung sofort, sonst bietet ein Hinweis *Aktualisieren* an; Häkchen und Eingaben bleiben, der
  Lesestatus ändert sich dabei nie ([E-Mail-Posteingang](docs/mail-inbox.md#automatic-update-of-a-list)).
- E-Mail-Posteingang: *Aufklappen* zeigt eine Nachricht direkt in der Liste: Absender und Empfänger, den Text
  (bei reinen HTML-Nachrichten den Textteil mit *Formatiert ansehen*), die Anhänge zum Öffnen, die letzten
  Nachrichten der Unterhaltung und, falls vorhanden, den Hinweis *Vorschlag vorhanden*. Das Aufklappen markiert
  die Nachricht als gelesen; die Liste bleibt dabei stehen ([E-Mail-Posteingang](docs/mail-inbox.md#unfolding-a-message-in-the-list)).
- E-Mail-Posteingang: „Alle Nachrichten dieser Liste auswählen (alle Seiten)“ behält beim Blättern die
  ausgewählten Nachrichten und die abgewählten Ausnahmen jeder Seite; die Leiste nennt die Zahl der Ausnahmen,
  *Auswahl aufheben* beendet die Auswahl. Werbung, die nur die KI-Prüfung erkennt, steht unter
  *Werbung einzeln prüfen* und wird nie mit einer Gruppe oder gesammelt verschoben
  ([E-Mail-Posteingang](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)).
- E-Mail-Posteingang: *Alle n behalten* nimmt eine ganze Gruppe der Aufräumansicht mit einem Klick aus den
  Vorschlägen, genau mit den Nachrichten, die die Seite gezählt hat; *Rückgängig machen* hebt es wieder auf. Hat
  sich die Gruppe inzwischen geändert, wird nichts behalten ([E-Mail-Posteingang](docs/mail-inbox.md#was-ist-offen-und-aufräumen-e42)).
- E-Mail-Posteingang: In *Alle Posteingänge* lassen sich angehakte oder alle Nachrichten der Liste gemeinsam
  archivieren, als Spam markieren oder in den Papierkorb verschieben, über alle Postfächer mit Berechtigung zum
  Verschieben; Nachrichten anderer Postfächer bleiben und werden genannt. *Rückgängig machen* holt alle zurück
  ([E-Mail-Posteingang](docs/mail-inbox.md#archivieren-spam-und-papierkorb-e43)).
- E-Mail-Posteingang: Eine aufgeklappte Nachricht lässt sich direkt in der Liste beantworten: *Senden und
  erledigen*, *Senden und warten bis* (Wiedervorlage nach drei Werktagen, änderbar) oder *Nur senden*. Empfänger,
  Absender und Betreff sind die der normalen Antwort; neue Empfänger werden genannt. Würde die Folgeaktion
  abgelehnt, wird nichts gesendet ([E-Mail-Posteingang](docs/mail-inbox.md#answering-in-the-list)).
- E-Mail-Posteingang: Nachrichten, die nie an die KI gesendet wurden (zum Beispiel wegen Zugangsdaten oder Text nur
  im Anhang), haben im Filter *KI-Prüfung* einen eigenen Zustand *Manuell prüfen*. Die Prüfung vorhandener Nachrichten
  zählt sie getrennt statt als geprüft und führt direkt zu ihnen ([E-Mail-Posteingang](docs/mail-inbox.md#ai-hints-e41)).
- E-Mail-Posteingang: Neue Filter unter *Weitere Filter*: *Absender*, *Empfänger*, *Zugeordnet zu* (Kunde,
  Ansprechpartner, Vorgang oder Beleg nach Nummer, Name oder Titel), *Mit Wiedervorlage*, *Als wichtig markiert*
  und *Zuständig*. Jeder aktive Filter steht als Chip unter dem Formular und lässt sich mit einem Klick entfernen
  ([E-Mail-Posteingang](docs/mail-inbox.md#read-state-search-and-filters)).
- Artikelliste: Ein neuer Filter *Hersteller* schränkt die Liste wie Marke, Baureihe und Status ein. Die Auswahl
  „ausgewählte Artikel“ bzw. „alle Treffer des Filters“ wird für Sammelbearbeitung und Produktdatenexport auf dem
  Server mit derselben Filterlogik neu ermittelt, einschließlich Unterkategorien, nur im eigenen Mandanten.
- Artikelimport (CSV): Die CSV-Importe für Artikel, Attribute und Optionen laufen wie der Excel-Import über
  Hochladen, Vorschau und Bestätigung; gespeichert wird erst die bestätigte, unveränderte Vorschau in einer
  Transaktion. Die Vorschau zählt neue, geänderte und unveränderte Artikel, Attribute und Optionen und meldet
  Spalten, die der Import nicht kennt; Spaltennamen gelten unabhängig von Groß-/Kleinschreibung. Der Attributimport
  meldet unveränderte Zeilen nicht mehr als angelegt ([docs/product-data/README.md](docs/product-data/README.md)).
- Produktdaten: Die Exportprofile (vollständig, KI, allgemein, Technik, Preise, Texte, Status) sind feste, geprüfte
  Spaltenlisten je Blatt; die Feldreferenz nennt sie. Kein Profil enthält den Importrabatt oder die eBay-Angebotsspalten,
  das KI-Profil keine Einkaufsdaten, internen Notizen oder Preisregeln. <!-- intern -->
- Artikelimport (CSV und Excel): Leere Zellen ändern bestehende Artikel nicht mehr. Welche Felder sie leeren sollen,
  wird in der Vorschau je Feld gewählt; Zuordnungen wie Shop oder Kategorie bleiben sonst bestehen. Attribute,
  Optionen, Bilder und Downloads werden standardmäßig ergänzt: Einträge der Datei werden hinzugefügt oder
  aktualisiert, nicht aufgeführte bleiben, und Spalten, die die Datei nicht enthält, bleiben unverändert. Die
  Vorschau nennt je Artikel die erhaltenen Einträge und die erhaltenen Berechnungsformeln mit Namen und bietet je
  Liste *Ersetzen* an. Nach einer geänderten Auswahl lässt sich erst die neue Vorschau bestätigen
  ([docs/product-data/README.md](docs/product-data/README.md)).
- Artikelimport (CSV und Excel): Marke und Baureihe lassen sich auch über ihren Namen zuordnen (Spalten `brand` und
  `series`); Baureihen werden dabei nur unter den aktiven gefunden, die Marke nie aus dem Hersteller abgeleitet.
  Name und ID dürfen gemeinsam in einer Datei stehen, etwa in einem Export; bezeichnen sie verschiedene Einträge,
  lehnt die Vorschau die Zeile mit beiden Werten ab ([docs/product-data/README.md](docs/product-data/README.md)).
- Zusammenhang auf Vorgangs-, Beleg- und Aufgabenseiten, Abschnitt *Lager*: Je Artikel und Lager stehen jetzt
  Bestand, reservierte und freie Menge, der Bedarf des Vorgangs, bestätigte und geplante Zuläufe sowie bereits
  erhaltene Teilmengen, mit denselben Werten wie im Reiter *Bestand & Verfügbarkeit* des Artikels. Fehlmenge und
  Termin für ausreichenden Bestand rechnen nur mit bestätigten Zugängen und sind so gekennzeichnet. Aufträge und
  Bestellungen des Vorgangs ohne Lagerplanung werden genannt. Gebucht oder reserviert wird dabei nichts.
- E-Mail-Posteingang: Logos, Signaturbilder und andere Bilder, die der Text einer Nachricht selbst einbindet, zählen
  nicht mehr als Anhang. Büroklammer, Filter *Mit Anhängen*, Aufräumvorschläge und die Anhangszahl der Nachricht
  berücksichtigen nur echte Dateien; die Bilder bleiben auf der Nachrichtenseite unter *Bilder im Text* abrufbar.
  Bestehende Nachrichten zählt der E-Mail-Abruf nach dem Update schrittweise nach. Siehe
  [E-Mail-Posteingang](docs/mail-inbox.md#attachments-and-embedded-images).
- E-Mail-Posteingang: *Aufräumen* nennt zu jedem Vorschlag den Grund, und Nachrichten, die nach Massenmail aussehen,
  aber nicht vorgeschlagen werden, sagen warum (etwa Anhang, Zuordnung oder eine Frist laut KI). Einzelne Nachrichten
  lassen sich mit *Zum Aufräumen* selbst einordnen und mit *Aufräumen aufheben* zurücknehmen; Bearbeitung,
  Zuordnungen und Vorgänge gehen vor, verschoben wird nichts automatisch. Benachrichtigungen und Listenmails bekannter
  Kontakte erscheinen vor einer KI-Prüfung unter *Zu prüfen* statt beim Aufräumen
  ([docs/mail-inbox.md](docs/mail-inbox.md)).
- E-Mail-Posteingang: Nach dem Verschieben einzelner Zeilen stimmen auch die Gesamtzahl der Liste und die
  Ungelesen-Zähler der Ordner. Auf schmalen Bildschirmen sind Aufräumzeilen kompakter und die Seitenauswahl steht
  direkt über ihrer Liste; Absenderadressen brechen nicht mehr mitten im Wort um.
- Artikel, Reiter *Buchungsverlauf* und *Bestand & Verfügbarkeit*: Die Reiter zeigen Lagernamen statt Nummern,
  übersetzte Zugangs- und Abgangsarten und Buchungsgründe, Daten als TT.MM.JJJJ und Mengen ohne überflüssige
  Nachkommastellen. Reservierungen und Zuläufe nennen die Nummer ihres Kundenauftrags bzw. ihrer Bestellung, sofern
  der Benutzer diese Belege sehen darf. Auf dem Telefon bleiben Zahlen und Wörter ganz; breite Tabellen scrollen in
  ihrer Karte.
- Administration *Baureihen*: Die Liste trägt die Überschrift „Baureihen“ und zeigt die für Baureihen
  bedeutungslosen Spalten Adresse, Hauptkategorie und Shop nicht mehr.
- Bedienung auf dem Smartphone: Kopf und Hauptmenü sind auf schmalen Bildschirmen (bis 767 px) kompakt. Logo,
  Benutzername, *Einstellungen* und *Ausloggen* stehen in einer Zeile, das Datum entfällt dort. Das Hauptmenü
  öffnet sich über die Schaltfläche *Menü* mit dem aktuellen Bereich als Liste großer Einträge; Gruppen klappen in
  der Liste auf, Escape oder ein Tippen daneben schließt es. Der Seiteninhalt beginnt dadurch rund 200 px weiter
  oben. Tablet- und Desktopansicht bleiben unverändert.
- Die nicht mehr nutzbare OpenCart-Anbindung ist entfernt, mit den nur über die Adresse erreichbaren Seiten Shops >
  Protokoll und Shops > Konten. Gespeicherte Daten bleiben unverändert; eine vorhandene Datei `logs/opencart.log`
  wird nicht mehr angezeigt und kann gelöscht werden. eBay-Export und DEWAWI-Shop sind nicht betroffen. <!-- betrieb -->
- eBay > Protokoll: Die alten, nur über die Adresse erreichbaren Such-, Anlege-, Bearbeitungs- und Kopierfunktionen
  der Protokollseite sind entfernt; sie waren nicht nutzbar. Die Protokollanzeige bleibt unverändert. <!-- betrieb -->
- Geprüfte Commits: `tools/dev/commit-reviewed.sh` führt den Commit-Lock mechanisch aus (Patch-SHA-256, leerer
  Index, Baumvergleich, Schreibfenster aus `fenster.json`, Vergleich und Tausch auf `master`), damit eine
  Berechtigungsregel genau diesen Aufruf statt `git commit` erlauben kann. Einrichtung durch den Benutzer und Grenzen
  in [tools/dev/README.md](tools/dev/README.md). <!-- intern -->

### Fehlerbehebungen

- Lagerbewegungen: Ein im Kalender gewähltes Buchungsdatum führt nicht mehr zu einem Serverfehler, sondern wird als
  dieser Tag gebucht, auch beim Ändern einer Buchung. Ein unlesbares Datum lehnt das Formular mit einem Hinweis ab, statt
  die Buchung mit dem aktuellen Zeitpunkt anzulegen.
- Zusammenhang auf Vorgangs-, Beleg- und Aufgabenseiten: Auf dem Smartphone ragen die Abschnitte nicht mehr
  rechts über den Rahmen des Blocks hinaus; jeder Abschnitt nutzt die verfügbare Breite.
- Belege: Die Artikelauswahl der Positionen nennt den Bestand in der Sprache des Benutzers; in der englischen
  Oberfläche stand bisher „Bestand:“.
- Artikelauswahl in Belegen, Lagerbuchungen und Artikelbeziehungen: Ein Untermandant, der die Artikel seines
  Hauptmandanten nutzt, findet diese Artikel in der Suche wieder, wie in der Artikelliste. Artikel anderer Mandanten
  bleiben ausgeschlossen.
- Artikelimport (CSV): Ein Text mit einem Backslash direkt vor einem Anführungszeichen, etwa `C:\"Daten\"`, wird beim
  Einlesen einer von DEWAWI geschriebenen CSV-Datei nicht mehr verfälscht. CSV-Dateien anderer Programme, die
  Anführungszeichen mit einem Backslash statt durch Verdoppeln maskieren (nicht RFC 4180), lehnt die Vorschau an
  solchen Stellen als fehlerhaft ab; solche Dateien mit verdoppelten Anführungszeichen speichern.
- Kontaktimport: Die Vorschautabelle bricht auf dem Smartphone Namen und Spaltenköpfe nicht mehr Buchstabe für
  Buchstabe um; ganze Wörter bleiben stehen, und eine breite Tabelle lässt sich in ihrer Karte seitlich verschieben.
- E-Mail-Posteingang: Auf dem Smartphone stand in der Vorschau einer Zeile vor der letzten Zeile mit *Mehr* eine
  Leerzeile; die Vorschau läuft jetzt ohne Lücke durch, *Mehr* bleibt gleich groß antippbar.
- Kontaktansicht: Die Seitenspalte bietet nur noch Belege an, die der Benutzer anlegen darf; bisher endete der Klick auf
  andere in einer Zugriffsverweigerung.
- E-Mail-Posteingang: Nachrichten, die ein anderes E-Mail-Programm wie Thunderbird beim Verschieben in ein anderes
  Postfach oder beim Löschen nur zum Löschen markiert und noch nicht endgültig entfernt hat, erscheinen nicht mehr in
  Listen, Zählern, Suche, offenen Vorgängen und automatischen KI-Prüfungen; bisher tauchten sie dort weiter auf. Sie
  bleiben mit dem Hinweis *Zum Löschen markiert* direkt erreichbar und unter „Auf dem Server gelöschte Nachrichten
  einbeziehen“ sichtbar, werden nicht verschoben und kehren mit Zuordnungen und Bearbeitungsstand zurück, sobald die
  Markierung entfernt wird. DEWAWI liest die Markierung nur
  ([E-Mail-Posteingang](docs/mail-inbox.md#synchronization-rules)).
- Tastaturbedienung: In Listen, deren Tabelle seitlich scrollt, bleibt die mit der Tabulatortaste erreichte
  Schaltfläche samt Fokusrahmen ganz sichtbar statt am Kartenrand abgeschnitten. Der Link *Lizenz und Quellcode* im
  Editor zeigt beim Fokussieren einen Fokusrahmen.
- E-Mail-Posteingang: Werbung, deren KI-Zusammenfassung oder nächster Schritt zu lang war, und Nachrichten, deren
  Rückmeldung, Frist oder Wiedervorlage wieder entfernt wurde, werden wieder zum Aufräumen vorgeschlagen; bisher blieben
  sie dauerhaft unter *Weitere Nachrichten*. Ein Bedarf, eine bestätigte Frist, eine Wiedervorlage und eine von der KI
  ausgelassene Frist halten eine Nachricht weiter fest; der Verlauf bleibt erhalten.
- E-Mail-Posteingang: *Weiter* und *Zurück* setzen die Liste an der zuletzt gezeigten Nachricht fort. Treffen
  währenddessen neue Nachrichten ein oder werden Nachrichten verschoben oder aufgeräumt, erscheint keine Zeile doppelt und
  keine wird übersprungen. Siehe [E-Mail-Posteingang](docs/mail-inbox.md).
- Artikel: Das Feld *Bestand* im Reiter *Details* zeigt wieder den physischen Lagerbestand des Artikels als
  Summe über alle Lager seines Mandanten, in der Bearbeitung und in der Leseansicht; seit 1.1.6 blieb es leer. Das
  Feld ist nur lesbar, der Bestand ändert sich weiter nur über Lagerbewegungen.
- Artikelformular: Eine zugeordnete, inzwischen deaktivierte Kategorie oder Baureihe erscheint mit dem Zusatz
  „inaktiv“ statt als „- keine -“. Für neue Zuordnungen wird sie weiter nicht angeboten.
- Varianten: Ein im Browser geöffneter Bearbeitungslink einer Variante führt zur Artikelseite, statt eine technische
  Antwort anzuzeigen.
- Artikelimport (CSV und Excel): Bilder und Downloads, die beim Ersetzen der Liste weiter aufgeführt sind,
  behalten ihren Eintrag samt Beschreibung und Ziel; aktualisiert werden nur Titel und Reihenfolge. Nicht mehr
  aufgeführte Einträge werden wie bisher ausgeblendet, die Dateien bleiben erhalten. Die Excel-Vorschau zählt nur
  noch die tatsächlich entfallenden Zuordnungen.
- Listenexport „Artikel“ (*Einstellungen › Export*): Der Export brach seit 1.1.6 mit einem Anwendungsfehler ab,
  sobald Artikel vorhanden waren. Die Spalte `quantity` enthält jetzt wie das Feld *Bestand* den physischen
  Lagerbestand des Artikels als Summe über alle Lager seines Mandanten; Varianten zeigen ihren eigenen Bestand,
  ohne Bestand steht `0`. Bestand und Tags dieser Datei übernimmt der Artikelimport nicht; Bestände ändern sich
  nur über Lagerbewegungen.
- Shop-Artikelseite: Die eigenen Downloads eines Artikels, etwa Datenblätter aus dem Artikelimport, erscheinen jetzt
  im Abschnitt *Downloads* vor denen seiner Kategorie; bisher wurden sie nicht angezeigt. Jede Datei erscheint einmal
  und nur, wenn sie tatsächlich abrufbar ist; ohne Titel steht der Dateiname. Der Produkt-Feed gibt Downloads nicht
  mehr als Bildlinks aus, und Artikel ganz ohne Bild fehlen dort wie vorgesehen.
- Demodaten (`install/config/demo.sql`): Die Beispielkontakte verwenden für E-Mail-Adressen und Webseiten jetzt
  `example.com`. Bisher standen dort echte fremde Domains, so dass eine Demo-Installation Nachrichten an fremde
  Postfächer hätte senden können. Bereits eingerichtete Installationen bleiben unverändert. <!-- betrieb -->
- Datenbank-Updates: Der Migrationskatalog lehnt jetzt auch `IF [NOT] EXISTS` in `CREATE INDEX` und `DROP` sowie
  Fremdschlüssel ab, die `ALTER TABLE` ohne Constraint-Namen hinzufügt; solche Formen könnten ein vorhandenes Objekt
  unbemerkt überspringen; ein mit `CONSTRAINT` benannter Fremdschlüssel wird vor dem Start wie bisher auf seinen
  Namen geprüft. Keine veröffentlichte Migration nutzt diese Formen. <!-- intern -->
- Datenbank-Updates: Der Migrationskatalog nimmt nur noch die Schreibweisen an, die die Prüfung vor dem Start lesen
  kann: unqualifizierte Tabellennamen, `CREATE TABLE` mit Spaltenliste, `CREATE INDEX name ON tabelle (...)`, in
  `ALTER TABLE` kein Schlüsselwort direkt an einem Namen in Backticks, in DDL nur Namen aus ASCII-Buchstaben, Ziffern
  und Unterstrich, Kommentare dort nur vor der Anweisung und keine Steuerzeichen außer Tab und Zeilenumbruch (CR nur
  vor LF). Andere Formen hätten Spalten, Tabellen oder Indizes an dieser Prüfung vorbeigeführt. Alle veröffentlichten
  Migrationen erfüllen die Regel. <!-- intern -->
- Datenbank-Updates im Browser: Der Start prüfte jeden früheren Update-Auftrag mit einem neu eingelesenen
  Migrationskatalog. Nach vielen Aufträgen konnte er auf einem ausgelasteten Server deshalb an der PHP-Laufzeit
  scheitern, und die Update-Seite verlangte dann irreführend einen betreuten Terminallauf. Die Prüfungen bleiben
  vollständig, lesen den Katalog aber nur noch einmal je Anfrage. Reicht die Laufzeit trotzdem nicht, nennt die Seite
  diesen Grund; es wurde nichts ausgeführt, und die Freigabe bleibt für einen neuen Start oder den Terminalbefehl
  gültig. <!-- betrieb -->
- Datenbank-Updates im Browser: Die Update-Seite bietet den Browserweg nur noch an, wenn PHP eine Anfrage mindestens
  30 Sekunden (`max_execution_time`) oder unbegrenzt laufen lässt. Mit 25 bis 29 Sekunden bot sie ihn bisher an,
  obwohl der Start 25 Sekunden Restlaufzeit braucht und deshalb scheitern konnte (mit 25 Sekunden immer); jetzt
  zeigt sie gleich den Terminalbefehl und nennt den Grund. <!-- betrieb -->
- Website-Suche: Merkmale und Optionen aus Gruppen ohne Titel finden den Artikel nicht mehr und erscheinen nicht
  mehr im Trefferauszug. Die Produktseite blendet sie schon immer aus; Suche und Seite zeigen jetzt dieselben Angaben.
- Produkt-Feed: Die Beschreibung eines Artikels im Feed ist jetzt derselbe Text wie auf der Produktseite
  (Kurzbeschreibung, sonst Shop-Beschreibung, sonst Beschreibung), ohne HTML und nach höchstens 5.000 Zeichen nach
  einem ganzen Wort gekürzt. Bisher stand dort immer die allgemeine Beschreibung, auch wenn der Shop einen eigenen
  Text hatte. Meta-Beschreibungen der Website enden ebenfalls nach einem ganzen Wort statt mitten darin, und Absätze
  oder Zeilenumbrüche trennen die Wörter.
- Kategorieseiten der Website liefern keinen auskommentierten, fest eingebauten Video-Rahmen mehr im Quelltext aus. <!-- intern -->
- Website: Das interne Merkmal *Auslegungsverfahren*, mit dem ein Artikel für die technische Auslegung freigeschaltet
  wird, erscheint nicht mehr auf Produkt- und Kategorieseiten und wird von der Suche weder gefunden noch im Auszug
  gezeigt. Die Auslegung, Belege und die Artikelbearbeitung bleiben unverändert. Übergangslösung, bis Merkmale eine
  eigene öffentliche Sichtbarkeit erhalten.
- eBay-Export: Das interne Merkmal *Auslegungsverfahren* der technischen Auslegung erscheint nicht mehr in
  eBay-Angeboten, ebenso wenig Merkmale aus gelöschten Gruppen oder eines anderen Mandanten. Merkmale ohne Gruppe
  werden weiter übertragen.
- eBay-Export: Umlaute und andere Sonderzeichen aus den Artikeldaten erreichen eBay-Angebote unverändert, auch wenn der
  Datenbankserver einen anderen Standard-Zeichensatz als UTF-8 verwendet. <!-- betrieb -->
- eBay-Export: Ein Angebot für einen Artikel ohne Hersteller zeigt nicht mehr die Herstellerbeschreibung des zuvor
  exportierten Artikels.
- eBay-Export: Marke und Steuersatz eines Angebots stammen nur noch vom eigenen Artikel. Bisher übernahm ein Artikel
  ohne Hersteller die Marke und ein Artikel ohne gültigen Steuersatz die Steuer des zuvor exportierten Artikels, was den
  Angebotspreis verfälschen konnte. Artikel ohne gültigen Steuersatz werden nicht mehr übertragen und im eBay-Protokoll
  genannt; Steuersatz am Artikel hinterlegen, dann folgen sie beim nächsten Export. Für Artikel, die ein
  übergeordneter Mandant teilt, gelten dessen Steuersätze und Hersteller.
- eBay-Export: Der Export bricht für Mandanten mit aktiver Preisregel nicht mehr ab. Preisregeln für eine Kategorie
  mit Unterkategorien gelten für alle Kategorien darunter, auch in tieferen Ebenen; eine versehentlich im Kreis
  gespeicherte Kategoriestruktur hält den Export nicht an.
- eBay-Export: Artikeltexte mit einem Backslash vor einem Anführungszeichen, etwa die Bezeichnung `Kabel 3/4\"`,
  erreichen eBay unverändert. Bisher wurde das Anführungszeichen in der Artikeldatei nicht verdoppelt; das konnte den
  Angebotstext verfälschen oder die folgenden Spalten verschieben.
- Kampagnen: Kampagnen über den automatischen Versand blieben auf Datenbankservern mit Standardeinstellung
  (Strict-Mode) ohne Hinweis stehen; seit 1.1.7. Ihre Nachrichten werden jetzt wieder gespeichert und verschickt;
  bereits gespeicherte Nachrichten bleiben unverändert.
- Preisregeln mit Unterkategorien gelten in Artikel- und Preislisten wieder, und zwar für alle Unterkategorien in
  allen Zweigen und Ebenen; eine inaktive Kategorie beendet den Weg nach unten, eine im Kreis gespeicherte
  Kategoriestruktur wird sicher abgefangen. Die angezeigten Preise dieser Listen können sich dadurch ändern.
  Bestehende Belege und gespeicherte Positionspreise werden nicht neu berechnet.
- Kategorien (Artikel, Kontakte, Baureihen, Shop): Eine Kategorie lässt sich nicht mehr unter sich selbst oder einer
  ihrer Unterkategorien speichern, auch nicht unter einer Kategorie eines anderen Mandanten, einer anderen Art oder
  eines anderen Shops; das Speichern wird mit einem Hinweis abgelehnt und nichts geändert. Eine schon im Kreis
  gespeicherte Kategorie lässt sich wieder öffnen und neu einordnen.
- Shop: Artikel ohne gültigen Steuersatz zeigen keinen Nettopreis mehr als Preis inklusive MwSt. Sie bleiben sichtbar
  und werden auf Anfrage angeboten: Produktseite, Kategorieliste und Suche zeigen „Auf Anfrage“, Suchmaschinen erhalten
  kein Preisangebot, der Produktfeed lässt sie aus, Warenkorb und Bestellung nehmen sie nicht an. Ein ausdrücklich
  gepflegter Steuersatz von 0 % bleibt gültig. Die PHP-Warnung auf der Produktseite entfällt.

### Sicherheit

- Listenexporte „Artikel“ und „Lager“ (*Einstellungen › Export*): Texte, die eine Tabellenkalkulation als Formel
  ausführen würde, erhalten wie im Kontaktexport und im CSV-Export ein vorangestelltes Apostroph; Zahlen bleiben
  unverändert. Die Dateien beginnen mit einer UTF-8-Kennung (BOM) und folgen RFC 4180, so dass Excel und übliche
  CSV-Leser dieselben Werte lesen. Spalten und Reihenfolge bleiben gleich. Version 1.2.2 deckte diese beiden Listen
  noch nicht ab. Wird eine solche Datei wieder importiert, bleibt das Apostroph Teil des Werts.
- Laufzeitbibliothek phpseclib: Aktualisierung von 3.0.59 auf 3.0.60. Sie behebt am 21.12.2026 veröffentlichte
  Schwachstellen, darunter Fehler im SSH-Verbindungsaufbau, die ein bösartiger Server oder ein Angreifer im
  Netzwerkpfad noch vor der Prüfung des Serverschlüssels ausnutzen könnte. DEWAWI verwendet phpseclib nur für den
  SFTP-Upload an eBay. Installationen aus dem Quellarchiv führen nach dem Update `composer install --no-dev` erneut
  aus. <!-- betrieb -->
- eBay-Export: HTML in Artikelbezeichnung, Artikelnummer sowie in Bezeichnungen und Werten von Merkmalen erscheint in
  eBay-Angeboten künftig als Text, wie schon auf der Website. Die Platzhalter der Angebotsvorlage werden in einem
  Durchgang ersetzt, so dass ein Text, der einen Platzhalter nennt, unverändert bleibt; Bildadressen können das
  Bild-Element nicht mehr verlassen.
- eBay-Export: Beschreibungstexte gelangen nur noch bereinigt in eBay-Angebote. Skripte, eingebettete Rahmen,
  Formulare, Ereignis-Attribute und `javascript:`-Links werden entfernt. Beschreibung und Shop-Texte folgen dabei den
  Regeln der Website; eBay- und Herstellerbeschreibung behalten zusätzlich Tabellen und Bilder mit `https`-Adresse.
  Bilder über `http`, `data:` oder relative Pfade außerhalb der Medienverwaltung entfallen.
- Alte OpenCart-Zugangsdaten: Installationen, die mit einer Version vor 1.1.1 eingerichtet wurden, können noch die
  Tabelle `shopaccount` mit Zugangsdaten externer OpenCart-Shops (Host, Benutzer, Datenbankpasswort, Zugangsschlüssel)
  enthalten; kein Update hat sie entfernt. DEWAWI liest sie nicht mehr, der Datenbankexport enthält sie nicht. Betreiber
  löschen die Tabelle, wenn sie nicht mehr gebraucht wird, und ändern noch gültige Zugänge im Zielshop. <!-- betrieb -->
- eBay › Protokoll: Jeder Mandant sieht nur noch sein eigenes eBay-Protokoll. Bisher schrieben alle Mandanten einer
  Installation in dieselbe Datei `logs/ebay.log`, so dass Administratoren eines Mandanten Artikelnummern,
  Fehlermeldungen und Upload-Ergebnisse anderer Mandanten lesen konnten. Neue Einträge stehen je Mandant in
  `logs/ebay-<Nummer>.log`; die bisherige gemeinsame Datei wird nicht mehr angezeigt. Betreiber löschen
  `logs/ebay.log`, wenn sie nicht mehr gebraucht wird.
- Kalender-Erinnerungen: Eine geöffnete, aber unbenutzte Seite hält die Anmeldung nicht mehr aktiv, so dass die
  automatische Abmeldung nach Inaktivität wieder greift. Bisher konnten Scrollen, Fokuswechsel oder die Rückkehr ins
  Netz die Abfrage neuer Erinnerungen und damit die Sitzung dauerhaft fortsetzen. Nur Klicken, Tippen, Tastatur und
  Mausrad zählen als Aktivität; Scrollen, Fokuswechsel, Rückkehr ins Netz und das erneute Anzeigen der Seite prüfen
  nur noch sofort, ohne die Leerlaufgrenze von fünf Minuten zu verlängern.
- Website: Strukturierte Daten für Suchmaschinen (Produkt, Breadcrumb, Organisation) bleiben auch bei Namen mit
  Zeichen wie `<!--`, `</script>` oder `&` gültig. Bisher konnte ein solcher Produktname den Rest der Seite für den
  Browser verschlucken. Ungültige Zeichenfolgen werden ersetzt, statt die Daten zu verwerfen. Skripte wurden
  dabei nicht ausgeführt.

### Datenbank und Migrationen

Vier Migrationen im Übergang `1.2.2-1.3.0` (Katalog: [install/config/migrations/README.md](install/config/migrations/README.md));
`structure.sql` enthält für Neuinstallationen denselben Endstand.

| Migration | Inhalt | Datenänderung |
| --- | --- | --- |
| 001 | `mailmessage.filecount` (Zahl der Anhänge ohne eingebettete Bilder) und `mailworker.filecursor` (Fortschritt der Nachzählung) | keine; beide Spalten leer, der E-Mail-Abruf zählt bestehende Nachrichten nach |
| 002 | `mailmessage.serverdeleted` (von einem anderen Programm auf dem Server zum Löschen markiert) und `mailfolder.deletedsync` (letzte vollständige Prüfung des Ordners) | keine; beide Spalten leer, der erste Abruf nach dem Update prüft jeden Ordner vollständig |
| 003 | `item.archivepublic` (Archivseite eines nicht mehr lieferbaren Produkts freigegeben) | keine; für alle bestehenden Artikel 0, das Update veröffentlicht keine Archivseite |
| 004 | Neue Tabelle `itemrelation` (Beziehungen zwischen Artikeln: Nachfolger, Ersatz, Alternative, Zubehör, Ersatzteil, mit Bestätigung und Gültigkeit) | keine; die Tabelle ist leer |

- Upgrade 001: Der Schritt legt nur Spalten ohne Position und Index an. Wegen des Volltextindex der Nachrichten
  baut MariaDB die Tabelle `mailmessage` dabei um; die Update-Seite zeigt dafür den Terminalbefehl, und die Dauer
  wächst mit der Zahl gespeicherter Nachrichten (etwa 0,2 s je 1 000 Nachrichten auf einem Testserver, abhängig
  von Platte und Last).
- Upgrade 002: Wie 001 legt der Schritt nur Spalten ohne Position und Index an, baut `mailmessage` dabei um und
  läuft über den Terminalbefehl der Update-Seite (Dauer ähnlich wie bei 001). Die Löschmarkierung auf dem
  Mailserver liest DEWAWI nur; es setzt oder entfernt sie nie und löscht keine Nachricht endgültig.
- Upgrade 003: Der Schritt legt nur eine Spalte ohne Position und Index an und läuft in der Regel über die
  Update-Seite, ohne Tabellenumbau.
- Upgrade 004: Der Schritt legt nur die leere Tabelle `itemrelation` an und läuft in der Regel über die Update-Seite.

### Upgrade-Hinweise

- Artikelimport (CSV): Das Hochladen einer CSV-Datei speichert nicht mehr sofort, sondern zeigt die Vorschau; erst
  *Import bestätigen* speichert. Wie im Excel-Import ändern leere Zellen gespeicherte Werte nicht (einzelne Felder
  lassen sich in der Vorschau ausdrücklich leeren), und eine neue Artikelnummer braucht einen Titel. *Nur bestehende Artikel aktualisieren* steht jetzt in der Vorschau.
- Artikelimport (CSV): Spaltennamen gelten jetzt wie im Excel-Import unabhängig von Groß-/Kleinschreibung. Eine
  Spalte wie `Price`, die bisher übergangen wurde, wird deshalb eingelesen; Spalten, die der Import nicht kennt,
  nennt die Vorschau vor der Bestätigung.
- Artikelimport (CSV): Dateien, die Anführungszeichen mit einem Backslash statt durch Verdoppeln maskieren (nicht
  RFC 4180), lehnt die Vorschau an diesen Stellen ab; solche Dateien mit verdoppelten Anführungszeichen speichern.
- Artikelimport (CSV und Excel): Dateien, die bisher Attribute, Optionen, Bilder, Downloads oder Berechnungsformeln
  durch Weglassen entfernten oder Werte durch leere Zellen leerten, tun das nur noch nach ausdrücklicher Wahl in der
  Vorschau (*Ersetzen* je Liste, *leeren* je Feld). Eine Attributdatei ohne die BERGCOLD-Markierungszeile hebt das
  Opt-in einer Maschine deshalb nicht mehr auf, auch nicht mit *Ersetzen*, solange die Datei keine solche Zeile nennt,
  etwa ein Export mit einem Teilprofil ([docs/bergcold-attributes.md](docs/bergcold-attributes.md)).
- Skripte, die das CSV-Importformular mit Anmeldung nachbilden, sind keine unterstützte Schnittstelle: Ein solcher
  Aufruf erzeugt nur noch eine Vorschau und speichert nichts. <!-- betrieb -->

### Bekannte Einschränkungen

- Es gelten die Einschränkungen von 1.2.2 und früher (siehe unten), soweit oben nicht behoben.
- E-Mail-Posteingang auf dem Smartphone: Bei 390 px Breite beginnt die erste Nachricht erst nach Kopf, Ansichten,
  Filtern und Suche, etwa auf Höhe einer Bildschirmlänge.
- E-Mail-Ordner: Hat ein Postfach mehr als 1.000 Ordner, werden die Ordner nach Nummer 1.000 nicht abgerufen und
  nicht als Verschiebeziel angeboten; dabei wird nichts fälschlich entfernt.
- Lagerbuch: Ein unbekanntes Ziellager bei einer Umlagerung und das Löschen einer Buchung, für die der Bestand
  nicht reicht, zeigen nur eine allgemeine Meldung statt des Grundes; gebucht oder gelöscht wird dabei nichts.
- Lagerbuch: Lagerbuchungen aus Versionen vor 1.1.5 sind nie in den angezeigten Bestand eingegangen. Ihre
  Rücknahme zieht eine nie gebuchte Menge ab und wird abgelehnt, wenn der Bestand dadurch unter null fiele.
  Abhilfe: eine kommentierte Bestandskorrektur.
- Inventur: Die Brotkrume der Inventurseite zeigt „Neu“.
- eBay-Artikeldatei: Die Zeilen enden nach der letzten belegten Spalte und sind daher kürzer als die Kopfzeile;
  die Werte stehen in den richtigen Spalten, ob eBay solche Zeilen annimmt, ist nicht bestätigt.

## 1.2.2 – 23.12.2026

Release der gemeinsamen Entwicklungslinie (Tag `1.2.2`): Fehlerbehebungen, Sicherheitskorrekturen,
Verbesserungen und neue Funktionen seit 1.2.1, mit vier SQL-Migrationen `1.2.1-1.2.2/001`–`004`, die nur neue
Tabellen und leere Spalten anlegen. Veröffentlicht als Quellcodearchiv des Tags; seine Quellen tragen die
Versionsangabe 1.2.2 und die Snapshot-Referenz. Upgrade Schritt für Schritt:
[docs/upgrade-1.2.2.md](docs/upgrade-1.2.2.md); Release-Notizen: [docs/release-1.2.2.md](docs/release-1.2.2.md).

### Neue Funktionen

- Vorgänge: Der Reiter *Übersicht* zeigt oben den **Zusammenhang** des Vorgangs: die Belege des
  Geschäftsvorgangs (Anfragen, Angebote, Aufträge, Bestellungen, Lieferscheine, Rechnungen, Gutschriften,
  Mahnungen) mit ihrem eigenen Status, offene Aufgaben zu diesen Belegen mit Fälligkeit und Verantwortlichem
  sowie die letzten Nachrichten. Er wird aus den tatsächlich eingetragenen Belegnummern abgeleitet, mit
  Leserecht und Mandant je Belegart; Teillieferungen und Mehrfachbelege erscheinen einzeln, nicht vorhandene
  oder mehrfach vergebene Nummern werden benannt statt geraten. Nichts wird verändert, ein Vorgang ohne Belege
  bleibt unverändert nutzbar. Siehe [Vorgänge](docs/processes.md).
- Vorgänge: Der Zusammenhang zeigt auch die **Lagerplanung** des Geschäftsvorgangs: Reservierungen für dessen
  Aufträge und Zuläufe aus dessen Bestellungen mit Artikel, Lager, Menge, Termin und Status. Bei offenen
  Reservierungen steht, ob der Bestand zum Termin reicht, sonst Fehlmenge und erster Termin mit ausreichendem
  Bestand, so wie die Lagerplanung sie berechnet. Nur mit Leserecht für die Lagerplanung, bei Kindmandanten aus
  dem Lager des übergeordneten Mandanten; nichts wird verändert. Siehe
  [Vorgänge](docs/processes.md#stock-block-d).
- Vorgänge: Der Zusammenhang zeigt die **offenen E-Mails** des Vorgangs so, wie der offene Posteingang sie
  einordnet (fällig, dringend, Antwort nötig, Bearbeiten, Wir warten, Zu prüfen), mit Frist oder Wiedervorlage,
  Wartegrund, Bearbeiter, Absender und Postfach. Nur Nachrichten aus Postfächern, in denen man Mitglied ist;
  nichts wird verändert. Siehe [Vorgänge](docs/processes.md#open-emails).
- Vorgänge und Belege: **Lieferfortschritt** der Aufträge neben dem manuellen Lieferstatus, im Zusammenhang
  und im Reiter *Lieferanschrift* des Vorgangs: je Artikel bestellte, gelieferte, offene, zurückgelieferte und
  mehrgelieferte Mengen aus den ausgestellten Lieferscheinen, auch bei Teil- und Mehrfachlieferungen. Ist eine
  Zuordnung nicht eindeutig (Position ohne Artikel, abweichende Einheit, fremder Artikel, Lieferschein ohne
  Auftragsbezug), steht nur „nicht eindeutig“ mit Grund statt Zahlen. Der manuelle Lieferstatus und die Belege
  bleiben unverändert. Siehe [Vorgänge](docs/processes.md#delivery-progress-block-e).
- Aufgaben: optional einem **Vorgang zugeordnet** (neues Feld *Vorgang*, Migration `1.2.1-1.2.2/003`). Der
  Vorgang bietet „Aufgabe zum Vorgang erstellen“ mit übernommenem Kunden und Belegnummern; die Aufgabe verlinkt
  ihren Vorgang, der Vorgang zeigt seine zugeordneten Aufgaben. Nur Vorgänge des eigenen Mandanten mit
  Leserecht; bestehende Aufgaben bleiben ohne Zuordnung unverändert. Siehe
  [Vorgänge](docs/processes.md#tasks-of-a-process-block-c).
- Vorgangsliste: neue Spalte **Nächster Schritt** mit der zuerst fälligen offenen Aufgabe des Vorgangs
  (überfällig und heute fällig markiert) und der Zahl weiterer offener Aufgaben. Siehe
  [Vorgänge](docs/processes.md#process-list-next-step-block-b).
- Belege und Aufgaben: Der Zusammenhang zeigt die **offenen E-Mails**, die dem Beleg oder der Aufgabe
  zugeordnet sind, wie bei Vorgängen (nur aus Postfächern, in denen man Mitglied ist; keine zusätzlichen
  KI-Aufrufe). Siehe [Vorgänge](docs/processes.md#open-emails).
- Produktauslegung: **technischer Vergleich mit einem Referenzartikel** als Grundlage für Nachfolger,
  Alternativen und ähnliche Produkte der Artikelverwaltung. Bis zu 25 eigene Maschinen werden mit denselben
  Regeln wie die interne Auslegung (Kennlinien, Einsatzgrenzen, Frostschutz, Glykol) als *geeignet*, *zu klein*,
  *außerhalb der Einsatzgrenzen*, *Frostgefahr* oder *nicht bewertbar* eingestuft, mit Leistungsabweichung und
  abweichenden Merkmalen. Ohne Betriebspunkt dient der Normpunkt (Wasser 7 °C, Luft 35 °C) nur der Rangfolge;
  nichts wird gespeichert, keine Herstellerfreigabe ersetzt. Siehe
  [Produktauswahl](docs/product-selection.md#technical-comparison-with-a-reference-product).
- Artikelimport (CSV und Excel), gezielte Stammdatenpflege: Mit **„Nur bestehende Artikel aktualisieren“**
  legen Tippfehler in Artikelnummern keine neuen Artikel mehr an, die Zeilen werden als Fehler gemeldet. Ein
  Excel-Artikelblatt ohne Titelspalte legt nie Artikel an und eignet sich für Teilaktualisierungen einzelner
  Felder. Eine Spalte `id` dient als Kontrolle: Gehört die ID nicht zum Artikel der Artikelnummer, wird die
  Datei abgelehnt (bisher wurde die Spalte ignoriert). Die Excel-Vorschau zeigt zusätzlich alle übrigen
  geänderten Felder mit bisherigem und neuem Wert. Siehe
  [Importprüfung](tests/items/product-excel-import-review.md#nachtrag-2026-12-21-gezielte-stammdatenaktualisierung-122).
- Kontakte, Übersicht „Aktuell“: **offene Aufträge mit Bearbeitungsstand** (Lieferschein ausgestellt oder in
  Bearbeitung, Rechnung in Bearbeitung, Liefertermin), **Lieferungen und Rechnungen der letzten 90 Tage** mit
  letzter Mahnung sowie der gespeicherte Liefer- und Zahlungsstatus offener Vorgänge. Belege werden nur über
  eindeutige Belegnummern verknüpft, Zahlungen nicht abgeleitet; ohne Recht für Rechnungen, Lieferscheine oder
  Mahnungen lässt die Übersicht keine Rückschlüsse auf diese zu. Siehe [Kundenübersicht](docs/customer-overview.md).
- Kontakte und Kampagnen: Die Ansichtsseite hat jetzt den Reiter *Dateien* mit den Unterlagen des Datensatzes
  und bei Kontakten den ausgestellten Belegen, mit denselben Rechten wie die Bearbeitungsseite. So erreichen
  Benutzer mit reinem Leserecht und abgeschlossene oder stornierte Kampagnen, die sich nur dort öffnen, ihre
  Unterlagen; der bisherige Dateimanager erscheint dort nicht. Siehe
  [Unterlagen](docs/documents.md#documents-of-a-record).
- Belege und Aufgaben: Angebote, Aufträge, Lieferscheine, Rechnungen, Gutschriften, Mahnungen, Anfragen,
  Bestellungen und Aufgaben zeigen oben den **Zusammenhang** wie Vorgänge: Link zum Kontakt, die Belege des
  Geschäftsvorgangs mit eigenem Status, offene Aufgaben dazu und die Lagerplanung, je mit Leserecht und Mandant
  des Bereichs. Der Beleg selbst ist markiert statt verlinkt, mehrfach vergebene Nummern werden benannt statt
  zugeordnet; nichts wird verändert. Siehe [Kundenübersicht](docs/customer-overview.md).
- Kontakte, Übersicht „Aktuell“: die **neuesten Unterlagen** des Kontakts (höchstens drei, mit Dateityp und
  Datum) öffnen sich direkt; gibt es mehr, führt ein Link in den Reiter *Dateien*. Angezeigt werden nur
  Unterlagen, die der Benutzer lesen darf; nicht lesbare und zurückgezogene erscheinen weder in der Liste noch in
  der Anzahl. Siehe [Kundenübersicht](docs/customer-overview.md).
- Kontakte, Übersicht „Aktuell“: **offene E-Mails** des Kontakts (auch zu seinen Ansprechpartnern und Belegen)
  direkt nach den Aufgaben, so gereiht wie in der Ansicht *Offen* des Posteingangs: fällig, dringend, Antwort
  nötig, zu bearbeiten, wir warten, zu prüfen; mit Frist, Wiedervorlage, worauf gewartet wird und wer bearbeitet.
  Nur gespeicherte Ergebnisse, keine neue KI-Anfrage; nur Nachrichten aus Postfächern, die der Benutzer lesen
  darf, private Erinnerungen nur für ihren Ersteller, erledigte nie. Siehe [Kundenübersicht](docs/customer-overview.md).
- Websites: Ein Inhaltsblock lässt sich samt seinen Unterblöcken auf eine andere Seite derselben Website kopieren
  und öffnet sich dort zum Bearbeiten. Auf einer veröffentlichten Seite landet die Kopie im Entwurf und wird erst mit
  „Änderungen veröffentlichen“ sichtbar. Siehe [Website-Prüfung](docs/website-platform-review.md#improved-122).
- Websites: **Standardtexte und Reiter *E-Mails*** für Bestellbestätigung, Kontaktformular und Anfragebestätigung
  (Deutsch und Englisch, in der Sprache der Website). Ohne eigenen Text sendet die Website den Standardtext; die
  Go-live-Prüfung verlangt keine Vorlagen mehr. Im Reiter lassen sich eigene Texte mandantenweit bearbeiten (mit
  Hinweis, dass sie für alle Websites gelten), mit Beispieldaten in der Vorschau ansehen und mit Rückgängig zum
  Standardtext zurücksetzen. Ein ungültiger eigener Text (leerer Betreff oder Text) wird nie still ersetzt: Die
  E-Mail wird nicht gesendet, der Grund steht im Reiter, in der Go-live-Prüfung und im Fehlerprotokoll.
  Steht `#ORDER_ITEMS#` oder `#USER_DETAILS#` als eigener Absatz (so speichert der Editor), wird der Absatz durch die
  vollständige Tabelle ersetzt; ältere Vorlagen mit `#ORDER_ITEMS#` in der eigenen Tabelle erhalten wie bisher nur die
  Zeilen. Als gelöscht markierte Vorlagen werden nicht mehr verwendet. Keine Migration. Siehe
  [Website-E-Mails](docs/site-email-templates.md).
- Websites: eigenes **Website-Symbol (Favicon)** je Website, im Reiter *Design* aus der Medienverwaltung gewählt
  (PNG, GIF, WebP oder JPEG; kein SVG). Es erscheint im Browser-Tab, solange das Bild veröffentlicht ist; ohne Angabe
  bleibt es wie bisher beim Standard des Browsers. Migration `1.2.1-1.2.2/001-shop-favicon`. Siehe
  [Themes](docs/site-themes.md#website-favicon).
- Unterlagen: Aus einer E-Mail übernommene Anhänge behalten den Bezug zur Nachricht (Migration
  `1.2.1-1.2.2/004`). Wer die Nachricht lesen darf, sieht in den Unterlagen des Datensatzes „Aus E-Mail vom …“ mit
  Link zur Nachricht; ohne Postfachrecht steht dort nur „Aus einer E-Mail übernommen“, ohne Betreff, Absender oder
  Inhalt. Wird die Nachricht später entfernt, bleibt das Dokument erhalten; Dateien ohne Herkunft bleiben
  unverändert. Siehe [Unterlagen](docs/documents.md#documents-of-a-record).
- Artikel: **Produktstatus** (in Entwicklung, aktiv, auslaufend, ausgelaufen, archiviert) mit optionalem
  Auslaufdatum; jede Statusänderung wird mit Zeitpunkt, Benutzer und Herkunft (Bearbeitung oder Import)
  protokolliert. Dazu **Marke** (eigene Markenliste je Mandant unter Administration →
  Stammdaten, unabhängig vom Hersteller) und **Baureihe** (Kategorie-Typ „Baureihe“). Die Artikelliste filtert
  nach Status, Marke und Baureihe und blendet archivierte Artikel aus, eine Suche findet sie weiterhin; in der
  Artikelauswahl der Belege steht das aktuelle Sortiment vorn. Der Status wird nicht vererbt und ändert sich nie
  von selbst; Marke und Baureihe folgen bei Varianten dem Hauptartikel. Der CSV- und Excel-Import nimmt
  `lifecycle`, `discontinuedate`, `brandid` und `seriesid` mit Prüfung auf Mandant und Typ an; die Excel-Vorschau
  zeigt Status, Marke und Baureihe mit Namen. Bestehende Artikel starten
  als „aktiv“ (Migration `1.2.1-1.2.2/002`); das ist ein technischer Startwert, keine Bestätigung der
  Lieferbarkeit: Auslaufende und archivierte Produkte bitte nach dem Update einstufen.
- Websites und Shops zeigen nur Artikel mit dem Status aktiv oder auslaufend, weiterhin nur mit Shop-Freigabe;
  ausgelaufene, archivierte und in Entwicklung befindliche Artikel sind auf Produktseiten, in Suche, Sitemap,
  Warenkorb, Anfragen und Leasing nicht öffentlich. Technische Berechnungsdaten (Verdichter, Kennlinien,
  Maschinen) bleiben vom Produktstatus unabhängig.

### Verbesserungen

- E-Mail: *Was ist offen?* schließt automatisch versandte Nachrichten und Listennachrichten ohne KI-Prüfung nicht
  mehr pauschal aus; Absender, Kopfzeilen oder ein fehlender Anhang beweisen nicht, dass nichts zu tun ist. Eine
  ungelesene Benachrichtigung oder Listennachricht ohne Ergebnis steht unter *Zu prüfen* („Automatisch versandt –
  kurz prüfen, ob etwas zu tun ist“, mit *Ganze Reihe anzeigen*), je Serie nur die neueste. Eine Serie, von der man
  in den letzten 30 Tagen mindestens drei Nachrichten gelesen hat, ohne dass daraus etwas folgte, gilt als Routine
  und bleibt draußen; wurde eine Nachricht der Serie wichtig, zugeordnet oder bearbeitet, ist sie wieder zu prüfen.
  Keine zusätzlichen KI-Aufrufe, nichts wird verschoben oder gelöscht. Siehe
  [E-Mail-Posteingang](docs/mail-inbox.md).
- E-Mail, *Zum Aufräumen*: Werbung, Newsletter, automatische Benachrichtigungen und Spam-Verdacht stehen einzeln
  zum Aufräumen bereit, auch eine einzelne Werbe-E-Mail eines Absenders (bisher erst ab zwei Nachrichten). Die
  Startansicht zeigt die zehn neuesten direkt als Zeilen mit Grund, Auswahl, Öffnen und einer Aufräumaktion; jede
  Nachricht erscheint dort nur einmal, *Weitere Nachrichten* lässt sie auf allen Seiten weg. Suche und Filter
  finden weiterhin alle Nachrichten. Neu ist *Behalten*: ein Klick nimmt eine falsch eingeordnete Nachricht aus
  dem Aufräumen, ohne sie dringlich zu machen; das gilt auch nach einer erneuten KI-Prüfung und lässt sich mit
  *Behalten aufheben* zurücknehmen (statt *Doch wichtig*). Gruppen nach Absender oder Liste bleiben in der
  Aufräumansicht für große Mengen. Nichts wird automatisch verschoben; eine zwischenzeitlich behaltene Nachricht
  verschiebt eine ältere Auswahl nicht. Siehe [E-Mail-Posteingang](docs/mail-inbox.md).
- E-Mail, KI-Prüfung: Verworfene Prüfungen nennen ihren Grund. Entfällt eine Prüfung, weil sie nicht mehr zulässig
  oder nötig ist (etwa Nachricht inzwischen auf dem Server gelöscht, verschoben oder erledigt, Postfach, Recht oder
  KI-Zugang geändert, Prüfung vorhandener Nachrichten gestoppt), zeigt die Nachricht den Grund und den möglichen
  nächsten Schritt; die Seite *Künstliche Intelligenz* listet die verworfenen Prüfungen der letzten 30 Tage nach
  Grund, getrennt von technischen Fehlern. Nichts wird automatisch wiederholt; vor 1.2.2 verworfene Prüfungen
  bleiben ohne Grund. Siehe [Verworfene Prüfungen](docs/mail-inbox.md#dropped-checks).
- E-Mail, KI-Antwortvorschlag und KI-Prüfung sofort: Fragen mehrere Mitarbeitende eines Unternehmens gleichzeitig,
  wartet eine Anfrage bis zu 30 statt 10 Sekunden auf einen freien Platz (3 gleichzeitige Aufrufe je Unternehmen).
  Bei realistischen 6 Sekunden Antwortzeit des KI-Anbieters erscheinen so alle Vorschläge von 8 gleichzeitig
  fragenden Benutzern direkt auf der Seite, statt teilweise erst nach dem nächsten Hintergrundlauf. Empfohlen ist
  jetzt, `mail-ai.php` jede Minute statt alle 5 Minuten auszuführen: Neue Nachrichten und an den Hintergrund
  übergebene Anfragen werden binnen etwa einer Minute bearbeitet, Sammelprüfungen in einem Bruchteil der Zeit;
  Tageslimit und Kosten ändern sich nicht. Siehe [Betrieb der KI-Hinweise](docs/mail-inbox.md#operation-of-the-ai-hints).
- Website-Verwaltung verständlicher: Der Bereich heißt durchgehend „Websites“, die Liste zeigt Name, Adresse,
  Betriebsart und Online-Status statt Logo, Fußzeile, Absender, Zeitzone und Sprachcode. Blocktypen tragen
  verständliche Namen („Titelbereich“, „Hinweis mit Schaltfläche“, „Bild mit Text“, „Kacheln“ …) mit kurzer
  Beschreibung, die Go-live-Prüfung nennt Probleme und nächste Schritte ohne Kennungen und Fachbegriffe.
  Kategorie- und Menüformulare zeigen keine wirkungslosen Felder „Sprache“ und „Mandant“ mehr.
- Seiten: Neue Blöcke sind sofort aktiv und erscheinen gleich in der Vorschau; öffentlich werden sie wie bisher
  erst mit der Seite bzw. mit „Änderungen veröffentlichen“. Eine Seite ohne Blöcke und Inhalt zeigt ihre
  veröffentlichten Unterseiten als Kacheln statt nur ihres Titels, der Reiter *Blöcke* weist darauf hin.
- Seiten: Das bisher ungenutzte Seitenbild heißt „Vorschaubild“, wird aus den Website-Medien gewählt und beim
  Teilen der Seite angezeigt (`og:image`); angenommen und ausgegeben werden nur veröffentlichte Bilder des
  eigenen Mandanten. Siehe [Website-Prüfung](docs/website-platform-review.md#improved-122).
- Produktseite: Bildunterschriften erscheinen nur noch, wenn sie mehr sagen als der Produktname daneben; ein
  Bildtitel, der nur den Produktnamen wiederholt, wird nicht mehr unter dem Bild angezeigt.
- Website-Suche: Produkttreffer zeigen das erste Produktbild und den Preis wie die Kategorieliste (Listen- oder
  Sonderpreis, Preis mit Steuer, „Preis auf Anfrage“); Seiten, Kategorien und Schlagwörter bleiben reine Texttreffer.
- Websites auf breiten Bildschirmen: Kategorie-, Schlagwort-, Such- und Produktseiten nutzen ab 1700 px Bildschirmbreite
  1560 statt 1320 px, Kopf- und Fußzeile auf derselben Kante; Textseiten bleiben schmaler. Kategoriekacheln bekommen
  eine fünfte Spalte, die Produktliste zeigt Preise rechtsbündig und die Anfragespalte nur bei aktiven Anfragen.
  Siehe [Website-Prüfung](docs/website-platform-review.md#improved-122).
- Kälteauslegung auf der Website: Kann keine Maschine empfohlen werden, nennt der Hinweis jetzt den Grund –
  Kältebedarf größer als die online auslegbaren Maschinen oder Wasseraustritts- und Umgebungstemperatur
  außerhalb der Einsatzgrenzen – statt eines allgemeinen Texts. Frost- und Glykolhinweise haben Vorrang;
  Empfehlungen, Reihenfolge und gespeicherte Nachweise bleiben unverändert. Siehe
  [Produktauswahl](docs/product-selection.md#technically-suitable-recommendation).
- Interne Kälteauslegung (technische Daten am Artikel und Kundenanfrage): Nicht berechenbare Maschinen nennen
  jetzt verständlich den Hauptgrund – Frostgefahr, Einsatzgrenzen des Verdichters, keine verwendbare
  Glykolkorrektur oder unvollständige technische Daten – statt interner Prüfcodes; die konkreten Prüfgründe
  bleiben aufklappbar, die allgemeinen Annahmen der Methode werden nicht je Maschine wiederholt. Berechnung,
  Nachweise und gespeicherte Auslegungen bleiben unverändert. Siehe
  [Produktauswahl](docs/product-selection.md#main-limit-of-rejected-machines).
- Interne Kälteauslegung: Berechenbare Maschinen zeigen verständliche Prüfhinweise statt interner Codes –
  technische Daten noch nicht geprüft und freigegeben, Kennlinienbedingungen oder einzelne Kenngrößen
  unvollständig. Gilt ein Hinweis für alle gezeigten Maschinen, steht er einmal darüber statt auf jeder Karte;
  der Nachweis nennt die konkreten Gründe ohne die allgemeinen Annahmen der Methode. Berechnung und gespeicherte
  Nachweise bleiben unverändert. Siehe [Produktauswahl](docs/product-selection.md#main-limit-of-rejected-machines).
- Detailseiten ohne Aktionen (z. B. Aufgaben, Vorgänge, Artikel, Preisregeln, Kampagnen, Benutzer und
  Einstellungen) zeigen keine leere Aktionsspalte mehr; das Formular nutzt die volle Breite. Seiten mit Aktionen
  behalten die Spalte wie bisher.
- Listen: Eine Aktion, die eine Auswahl braucht (z. B. Kopieren, Löschen, Bearbeiten), meldet ohne markierten
  Eintrag „Bitte markieren Sie zuerst einen Eintrag in der Liste.“ bzw. bei mehreren markierten Einträgen für eine
  Einzelaktion „Bitte markieren Sie für diese Aktion genau einen Eintrag.“ statt wirkungslos zu bleiben.
- Statistiken: Die Seiten heißen wie im Menü „Umsatz“, „Kunden“ und „Angebote“ statt einheitlich „Statistiken“.
- Formulare: Pflichtfelder sind mit einem Stern hinter der Beschriftung gekennzeichnet.
- Rechte: Wer nur Leserecht hat und eine Bearbeitungsseite öffnet, sieht den Datensatz jetzt mit dem neutralen Hinweis „Sie haben hier nur Lesezugriff.“ statt der roten Meldung „Zugriff verweigert!“. Speichern, Anlegen, Skriptaufrufe und Seiten ohne Leserecht bleiben verweigert und werden wie bisher gemeldet und protokolliert.
- Formulare: Download-Vorlagen und -Sets, der Kontaktimport, die CSV-Importe für Artikel, Merkmale und Optionen, das Hochladen beim Excel-Import sowie Artikellisten verwenden die gemeinsame Feldgestaltung. Sie passen auf Mobilgeräte, und Fehlermeldungen stehen direkt am Feld.
- Datenexport: Die Exportseite heißt „Export“ statt „Module“ und gliedert sich in die Karten Datenbank, Steuerdaten (GoBD) und Listen mit einheitlichen Schaltflächen und beschrifteten Feldern; Seitenumschaltung und Dateiliste stehen gemeinsam unter „Erstellte Exportdateien“.
- Kontaktimport: Fehler, Erfolg und ignorierte Spalten erscheinen als farbige Hinweise; Fehler werden von
  Screenreadern sofort angesagt.
- Kontakte: Der Reiter *Dateien* lädt die ausgestellten Belege erst beim Öffnen und seitenweise (25 je Seite,
  neueste zuerst), mit denselben Lese- und Mandantenrechten wie bisher; auf schmalen Bildschirmen erscheint jeder
  Beleg als beschriftete Karte. Ein Kontakt mit 3.000 Belegen öffnet sich dadurch in rund 0,4 statt 5,7 Sekunden
  (synthetische Messung). Siehe [Unterlagen](docs/documents.md#documents-of-a-record).
- Excel-Import: Ob leere Zellen gespeicherte Preise oder Einkaufspreise leeren, wird je Feld getrennt gewählt;
  der Steuersatz wird weiterhin nie geleert.
- Kontakte: Der Reiter *Verlauf* lädt die Belege des Kontakts erst beim Öffnen, im zuletzt gewählten Abschnitt;
  die Kontaktmaske wartet so auch bei umfangreichen Kundenhistorien nicht mehr darauf (3.000 Belege: Verlauf in
  rund 0,3 s beim Öffnen). Während des Ladens und bei einem Fehler zeigt der Reiter einen Hinweis; „Alle anzeigen“
  der Übersicht „Aktuell“ führt direkt in den passenden Abschnitt.
- Updates: Den Betreiber der Installation nach Migration 038 bestimmt der Serverbetreiber jetzt mit einem Befehl statt
  mit einer Datenbankanweisung: `php tools/designate-operator.php` zeigt Betreiber und mögliche Konten,
  `--user=<Nummer>` bestimmt nach Bestätigung genau dieses aktive Administratorkonto eines bestehenden Mandanten. Andere
  Konten, ein laufendes oder unklares Update und Aufrufe über das Web werden ohne Änderung abgewiesen; die
  Datenbankanweisung bleibt für Installationen ohne Terminal. Siehe
  [Betreiber der Installation](docs/operators.md#assignment).
- Update-Seite übersichtlicher: Lange Pläne (etwa die 46 Schritte beim ersten Update einer älteren Installation)
  zeigen ihre Schritte eingeklappt mit Anzahl; Hinweise, Freigabe und Schaltfläche bleiben im Blick. Ein einzelnes
  Update heißt „Update vorbereiten“. Nach einem fehlgeschlagenen oder unterbrochenen Schritt nennt die Seite die
  nächsten Schritte des technischen Betreibers (Wartung beibehalten, tatsächlichen Stand prüfen, Sicherung
  wiederherstellen oder geprüften Wiederherstellungsplan umsetzen, neu laden) und listet nur die betroffenen Schritte
  statt aller als Folge blockierten. Prüfungen, Freigaben und Sicherungshinweise bleiben unverändert.
- CSV- und SQL-Export (*Einstellungen › Export*): Mit der optionalen **Hintergrundverarbeitung**
  (`application/cli/database-export.php`, einmal je Installation minütlich per Cron als Benutzer des Webservers)
  laufen größere Exporte auch bei geschlossener Exportseite weiter; die Seite weist dann darauf hin. Ein Export
  läuft nur weiter, solange die Person, die ihn gestartet hat, die Firma noch verwaltet; sonst wird er beendet und
  auf der Exportseite gemeldet. Abgebrochene Exporte geben ihren Speicherplatz frei, auch ohne dass jemand die
  Exportseite öffnet; veröffentlichte Archive und laufende Exporte bleiben unberührt. Ohne Cron-Eintrag bleibt
  alles wie bisher. Einrichtung: [docs/export-database.md](docs/export-database.md).
- CSV- und SQL-Export (*Einstellungen › Export*): Die mit 1.2.2 eingeführten Marken (`brand`) und der Verlauf des
  Artikelstatus (`itemlifecyclelog`) werden mitexportiert, auch einzeln wählbar, nur aus der eigenen Firma.
- CSV-Export (*Einstellungen › Export*): Die Dateien beginnen mit einer UTF-8-Kennung (BOM), damit Excel Umlaute
  und Spalten direkt richtig öffnet. Programme, die die Datei selbst lesen, sehen diese Kennung vor dem ersten
  Spaltennamen; siehe [CSV-Format](docs/export-database.md).
- Websites: Kategorien ohne öffentliches Produkt in ihrem Zweig und ohne eigenen Text oder eigenes Bild erscheinen
  nicht mehr im automatischen Kategorienmenü und in den Kategoriekacheln. Übergeordnete Kategorien mit sichtbaren
  Unterkategorien bleiben; Kategorieseiten, ihre Adressen, die Sitemap und von Hand gepflegte Menüpunkte bleiben
  unverändert. Siehe [Website-Prüfung](docs/website-platform-review.md#improved-122).
- Aufgaben und Kampagnen, Reiter *Dateien*: **Irrtümlich hinzugefügte Unterlagen** lassen sich wieder entfernen,
  von dem Benutzer, der sie hinzugefügt hat, und von Administratoren des Mandanten, dem der Datensatz gehört;
  die Schaltfläche erscheint nur bei diesen Unterlagen. Eigene Dateien werden zurückgezogen und bleiben
  gespeichert, Unterlagen aus der Dokumentenverwaltung bleiben dort unverändert, das Entfernen wird protokolliert;
  nichts wird physisch gelöscht. Aufgaben selbst bleiben unlöschbar. Abgeschlossene oder stornierte Kampagnen
  nehmen weiterhin Unterlagen auf, ihr Status bleibt unverändert. Siehe
  [Unterlagen](docs/documents.md#documents-of-a-record).

### Fehlerbehebungen

- Aufgaben: Die zweite Namenszeile von Kunde und Lieferanschrift hat eine Beschriftung („Name 2“), in der
  Bearbeitung und der Ansicht, auch für Bildschirmleser.
- Aufgaben: Die Nur-Lese-Ansicht einer Aufgabe brach mit einem Serverfehler ab. Sie zeigt jetzt dieselben Felder
  wie die Bearbeitung, nur lesend, mit Zusammenhang, Unterlagen und Nachrichten; die frühere Positionstabelle, die
  in der Bearbeitung nicht vorkommt, entfällt.
- Interne Kälteauslegung (Artikel und Kundenanfrage): Verdampfungs- und Verflüssigungstemperatur erscheinen als
  gewohnte Zahl („5,0 / 50,0 °C“) statt in der internen Schreibweise „5 / 5e1 °C“, wie bereits in Zusammenfassung
  und PDF. Gespeicherte Werte und Nachweise bleiben unverändert.
- CSV-Export (*Einstellungen › Export*): Werte mit `\"` oder einem `\` am Ende werden nach RFC 4180 geschrieben,
  so dass Excel, LibreOffice und übliche CSV-Leser dieselben Werte lesen; bisher lasen manche Programme solche Werte
  anders. Alle anderen Werte bleiben byteweise gleich. Siehe
  [CSV-Format](docs/export-database.md).
- Website-Verwaltung: Menüpunkte und Kategorien zeigen „Keine Kategorie“, „Keine Website“ und die
  Darstellungsvarianten eines Menüpunkts (Standard, Als Aktion, Hervorgehoben) übersetzt statt als interne
  Textschlüssel.
- Formulare und Navigationspfad: Feldnamen, Auswahlwerte und Abschnittsüberschriften in Aufgaben, Vorgängen,
  Artikeln, Lagerbuchungen, Preisregeln und Gutschriften (z. B. Artikelart, Anschrift, Währung, Termindatum)
  erscheinen übersetzt statt als interne Textschlüssel; ein Test prüft alle Formulartexte in beiden Sprachen.
  Der Navigationspfad über dem Seitentitel benennt Menügruppe und Seite wie das Hauptmenü, verlinkt nur
  vorhandene Seiten und wiederholt keine Bezeichnung. Ein nicht gefundener oder nicht zugänglicher Datensatz
  wird mit verständlichem Hinweis statt mit einem Textschlüssel gemeldet.
- Fehlerseiten: Fehlende Berechtigung und nicht vorhandene Seiten erscheinen beim Aufruf im Browser als
  übersetzte, auch auf dem Smartphone lesbare Seite mit Grund und Link zur Übersicht statt als Text „Forbidden“;
  Skripte und Hintergrundanfragen erhalten unverändert die kurze Antwort. Die verwaiste Inventurseite und die
  Rechteseite ohne eigene Liste melden „Seite nicht gefunden“ statt eines Anwendungsfehlers.
- Hauptmenü: Menügruppen wie *Kontakte*, *Verkauf* oder *Statistiken* lassen sich per Tastatur und durch Tippen
  öffnen; bisher erreichten Tastaturnutzer die Unterpunkte nicht. Untermenüs bleiben im Fenster: Am rechten
  Rand öffnen sie nach links, auf dem Smartphone erscheinen sie in voller Breite unter der Menüleiste.
- Importe, Downloads und Positionsformulare: Beschriftungen, Auswahlwerte und Schaltflächen der älteren Formulare
  (Artikel-, Eigenschafts-, Options- und Kontaktimport, Downloads, Artikellisten) erscheinen wieder übersetzt statt
  als interne Schlüssel.
- Übersicht und Statistiken: Die Übersicht zeigt die Überschrift „Aufgaben“ und in leeren Diagrammen „Keine Daten
  vorhanden“ statt interner Schlüssel. Die Diagramme der Statistikseiten passen sich schmalen Bildschirmen an,
  statt die Seite auf dem Smartphone seitlich zu verbreitern, und haben eine Textalternative.
- Schaltflächen, die als Link umgesetzt sind, erscheinen wie die übrigen Schaltflächen ohne Unterstreichung.
- Bearbeitungssperre: Wird ein Datensatz gerade von jemand anderem bearbeitet, nennt die Meldung den Namen jetzt als normalen Text statt mit sichtbaren HTML-Zeichen („<b>…</b>“).
- Listen: Die Auswahlkästchen sind für Screenreader beschriftet („Alle auswählen“, „Auswählen: <Titel>“).
- E-Mail: Der Versandstatus im E-Mail-Verlauf ist farblich gekennzeichnet (übergeben, in Bearbeitung, fehlgeschlagen, blockiert, eingegangen), lange Hinweise brechen in der Spalte um. Die Knöpfe an Anhängen im E-Mail-Editor haben die übliche kleine Größe.
- Übersicht: Die Karten Kontakte, Artikel und Lagerbewegungen bieten Benutzern mit reinem Leserecht „Anzeigen“ statt „Bearbeiten“ an.
- Artikel: Benutzer mit reinem Leserecht öffnen Artikel, Lagerbewegungen und Preisregeln wieder in einer schreibgeschützten Ansicht statt auf einer Fehlerseite.
- Artikellisten und Varianten: Benutzer mit reinem Leserecht öffnen Artikellisten in einer schreibgeschützten Ansicht und Varianten auf der Ansichtsseite des Artikels statt auf einer Fehlerseite; eine Artikelliste eines fremden Mandanten meldet „nicht gefunden“.
- Startseite: Die Schaltflächen „Bearbeiten“, „Kopieren“ und „PDF“ in den Belegkarten funktionieren wieder; eine Kopie öffnet sich direkt. Benutzer mit reinem Leserecht sehen „Anzeigen“ statt einer Zugriffsfehlermeldung, und der Kontaktlink öffnet den richtigen Kontakt.
- Startseite: Die Tabellen der Übersichtskarten überlappen keine Spaltenüberschriften mehr und trennen Wörter nicht mitten im Wort; zu breite Tabellen lassen sich in ihrer Karte verschieben. Der Hinweis „Überfällig“ ist wieder sichtbar.
- Englische Oberfläche: Rechnungen heißen in Menü- und Kartenüberschriften „Invoices“ statt „Inovices“.
- Importe, Downloads und Artikellisten: Prüfmeldungen der älteren Formulare (leere Pflichtfelder, ungültige
  Auswahl, fehlende, zu große oder unzulässige Dateien) erscheinen in der Sprache des Benutzers mit Dateiname bzw.
  erlaubten Dateitypen statt als englische Standardtexte; eigene Meldungen eines Formulars bleiben unverändert.
- Kontaktimport, Versandkonfiguration und interne Tags zeigen ihren Seitentitel nur noch einmal statt doppelt
  untereinander.
- Statistiken: Das Reporting zeigt den Zeitraum und die Schaltflächen „Analysieren“ und „Excel exportieren“ wieder
  gestaltet in einem Filterbereich; die Datumsfelder stehen nebeneinander statt über die ganze Seitenbreite.
- Websites: Produkt-Feed (`/products-de.xml`) und Produktdaten für Suchmaschinen enthalten nur noch Werte, die
  der Artikel wirklich hat. Die festen Angaben „auf Lager“, Menge 10, Zustand „neu“ und Versandkosten 29 EUR
  entfallen, ebenso der Websitename und der Hersteller als Marke. Ein Preis erscheint nur mit Betrag und
  Währung, mit zwei Nachkommastellen.
- Websites: Die Titelleiste einer Kategorie- oder Tag-Kopfzeile verdeckt nicht mehr Navigation und Brotkrumen,
  wenn die Kopfzeile nur Text oder ein kleines Bild enthält; ohne Bild steht der Titel unter dem Text, und beide
  bleiben in der Inhaltsbreite, statt bis an den Bildschirmrand zu reichen.
- Websites: Die Produktliste einer Kategorie zeigt nicht mehr bei jedem Produkt „Lieferzeit: Auf Lager“, ohne
  dass Bestand oder Lieferzeit bekannt sind.
- Artikelimport (CSV und Excel): Ein erneuter Import unveränderter Artikel und Optionen schreibt nichts mehr.
  Änderungsdatum und -benutzer bleiben erhalten, das Ergebnis zählt diese Einträge als unverändert. Options-IDs
  und -Reihenfolge bleiben wie bisher erhalten.
- Artikel-, Attribut- und Optionsimport (CSV): Das Ergebnis erscheint übersetzt als Übersicht der neuen,
  geänderten und unveränderten Einträge statt als englischer Satz.
- Dateizugriff: Tag- und Vorlagenbilder unter `files/images/` sind für Administratoren wieder abrufbar. Die
  Prüfung fragte zuvor eine seit Langem umbenannte Tabelle ab und brach mit einem Fehler ab, bevor sie die Tag-
  und Vorlagenbilder erreichte; Leserechte und Mandantengrenzen bleiben unverändert.
- Attributimport (CSV und Excel): In der Oberfläche angelegte Attribute ohne gespeicherte Artikelnummer oder
  Artikel-ID wurden beim ersten Reimport historisiert und mit neuer ID neu angelegt. Sie behalten jetzt ihre ID,
  wenn alle übrigen Werte übereinstimmen; Artikelnummer und Artikel-ID werden einmalig nachgetragen.
- Kontakte, Reiter *Verlauf*: Nach dem Löschen oder Kopieren eines Belegs im Verlauf sprang die Ansicht auf den
  ersten Abschnitt (Angebote) zurück, statt im zuletzt gewählten Abschnitt zu bleiben (seit 1.1.5).
- E-Mail, KI-Prüfung und Antwortvorschlag sofort: Ein unerwarteter interner Fehler endet nicht mehr in einer
  Serverfehlerseite oder einer dauerhaft „laufenden“ Prüfung, sondern als fehlgeschlagen mit verständlichem Grund
  (vor dem KI-Aufruf ohne Kosten, danach mit Hinweis auf mögliche Kosten). Abbrüche durch Datenbankfehler oder
  Zeitlimit werden sofort als unklar beendet, die Verarbeitungsplätze freigegeben; nichts wird automatisch
  wiederholt, ein vorhandenes Ergebnis und eine überarbeitete Fassung bleiben. Siehe
  [Sofortverarbeitung](docs/mail-inbox.md).
- E-Mail, KI-Prüfung und Antwortvorschlag: Kamen um den Tageswechsel (UTC) mehrere Anfragen eines Unternehmens
  gleichzeitig, konnten einzelne mit einem Datenbankfehler (Deadlock) statt mit Ergebnis enden, wenn eine andere
  Anfrage den Zähler des neuen Tages angelegt und danach ohne Aufruf beendet hatte. Der Tageszähler wird jetzt
  vorab eigenständig angelegt; es wurde dabei nie etwas gesendet oder gezählt.
- Kontakte, Nachrichten: Tragen mehrere Kontakte eines Mandanten dieselbe Kundennummer, zeigt der Nachrichten-Tab
  eines dieser Kontakte keine E-Mails mehr, die nur Belegen dieser Nummer zugeordnet sind. Bisher konnten dort
  E-Mails zu Belegen eines anderen Kontakts erscheinen. Wie in der Kundenübersicht und der Belegliste nennt eine
  mehrfach vergebene Nummer keinen Kontakt; direkt dem Kontakt oder seinen Ansprechpartnern zugeordnete E-Mails
  bleiben.
- Websites: Schlagwortseiten zeigen die Überschrift „Relevante Produkte und Lösungen“ in der Sprache der Website
  und nur noch, wenn dem Schlagwort Kategorien zugeordnet sind. Bisher stand sie auch auf englischen Websites
  auf Deutsch da.
- Website-Verwaltung: Schlagwörter lassen sich wieder bearbeiten, anlegen und kopieren; bisher endete das Öffnen
  mit einer Fehlermeldung. Das Formular zeigt nur noch, was die Schlagwortseite verwendet (Titel, Adresse, Website,
  Beschreibung, Kopf- und Fußtext), und ein neues Schlagwort erhält die Website, wenn der Mandant nur eine hat. Die
  Formulare für Hersteller und Vorlagen verlieren unbeschriftete Felder ohne Wirkung.
- Datenbank-Updates: Vor jeder Anweisung prüft das Update die Bindung an die Datenbank, ohne dafür jedes Mal den
  gesamten Migrationskatalog und alle Release-Snapshots neu einzulesen. Ein Update über den vollständigen Katalog
  dauerte dadurch mit jedem Release länger; die Prüfung selbst ist unverändert.
- Datenbank-Updates: Eine Spalte, die eine noch nicht ausgeführte Migration mit `ADD` ohne das Wort `COLUMN` anlegt
  und die ohne passenden Eintrag in der Migrationshistorie schon existiert, hält das Update jetzt vor der ersten
  Änderung als unklaren Zustand an. Bisher scheiterte die Migration erst an der doppelten Spalte, nachdem frühere
  Anweisungen bereits ausgeführt sein konnten. Das schützt auch Installationen, die `1.2.0-1.2.1/001` mit bereits
  vorhandenem `mailsuggest.notes` mit dem Code von 1.2.2 aktualisieren.
- Datenbank-Updates: Dasselbe gilt jetzt für schon vorhandene Volltext- und räumliche Indizes, mit `CREATE INDEX`
  angelegte Indizes und Fremdschlüsselnamen. `IF [NOT] EXISTS` und gruppiertes `ADD (...)` in `ALTER TABLE` lehnt der
  Migrationskatalog ab, weil sie ein vorhandenes Objekt stillschweigend überspringen bzw. der Prüfung entziehen würden;
  keine veröffentlichte Migration nutzt diese Formen.
- Kontakte, Downloads: Dateien lassen sich wieder hinzufügen und ersetzen. Seit 1.1.8 wurde jede Datei abgelehnt,
  weil ihre Anzahl doppelt gezählt wurde; Inhalt, Name und Größe werden unverändert geprüft. Eine abgelehnte Datei
  führt zurück zum Formular mit einem Hinweis statt auf eine Fehlerseite.
- Kontakte, Downloads: Die Seite *Neue Datei* hat jetzt die Schaltfläche *Hochladen*. Seit Einführung der Downloads
  (1.0.2) fehlte sie, sodass sich ein neuer Download nur mit der Eingabetaste im Titelfeld absenden ließ.
- Anhänge: Sechs bis zehn Dateien lassen sich wieder auf einmal hochladen, etwa bei Kontakten und Belegen. Seit
  1.1.8 wurde jede Datei doppelt gezählt; ab sechs Dateien wurde nur ein Teil übernommen und der Upload endete mit
  einem Fehler. Inhalt, Name, Größe und die Höchstzahl von zehn Dateien werden unverändert geprüft.
- Kontakte, Downloads: Das Feld *Dateigruppe* bietet wieder die Dateigruppen des Mandanten an (gelöschte nicht), und
  die gespeicherte Gruppe ist ausgewählt; bisher stand dort nur *nicht kategorisiert*. Eine Gruppe eines anderen
  Mandanten wird beim Hinzufügen, beim Speichern des Feldes und beim Ersetzen der Datei abgelehnt.
- E-Mails an Kontakte (Belege, Kampagnen): Die Anrede `[SALUTATION]` zeigt Titel und Nachnamen mit Sonderzeichen
  wie `&` oder `<` jetzt richtig; bisher wurden sie als HTML gelesen und konnten die Darstellung der E-Mail
  zerstören. Die Textfassung der E-Mail bleibt unverändert.
- Administration: Wird eine noch verwendete Kategorie nicht gelöscht, erscheint eine verständliche Meldung statt
  eines internen Textschlüssels.

### Sicherheit

- CSV-Export (*Einstellungen › Export*): Texte, die eine Tabellenkalkulation als Formel ausführen würde (Beginn
  mit `=`, `+`, `-` oder `@`, keine Zahl), erhalten wie in den Listenexporten ein vorangestelltes Apostroph, etwa
  `'+49 30 1234`. Zahlen bleiben unverändert; wer die Werte unverändert braucht, nutzt den SQL-Export.
- Export: Dateien laufender CSV-, SQL- und GoBD-Exporte (Statusdatei, Teilarchiv) werden über `index.php` nie
  ausgeliefert, auch wenn der Webserver Punktpfade nicht wie die `.htaccess` sperrt (z. B. nginx); bisher konnte ein
  Administrator der Firma sie dort abrufen.
- Website-E-Mails (Bestellung, Kontakt, Anfrage): Eingaben der Besucher wie Name, Firma oder Nachricht werden
  nie mehr als Platzhalter (`#ORDER_ITEMS#`, `#USER_DETAILS#` …) oder Textmarken der Vorlage gelesen. Bisher
  konnte ein Besucher damit Bestellpositionen, Kundendaten oder übersetzte Texte in die E-Mail einfügen lassen.
  Die Vorlage wird zuerst übersetzt, dann werden alle Platzhalter in einem Schritt ersetzt.

### Datenbank und Migrationen

Vier Migrationen im Übergang `1.2.1-1.2.2` (Katalog: [install/config/migrations/README.md](install/config/migrations/README.md));
`structure.sql` enthält für Neuinstallationen denselben Endstand.

| Migration | Inhalt | Datenänderung |
| --- | --- | --- |
| 001 | `shop.favicon` (Symbol einer Website für Browser-Tabs und Lesezeichen) | keine; neue Spalte leer |
| 002 | Tabelle `brand`, `item.brandid`, `item.seriesid`, `item.lifecycle`, `item.discontinuedate` und der Statusverlauf `itemlifecyclelog` | keine; bestehende Artikel `active` ohne Marke, Baureihe und Datum |
| 003 | `task.processid` (optionale Zuordnung einer Aufgabe zu einem Vorgang) | keine; neue Spalte leer |
| 004 | `libraryversion.mailmessageid` (Herkunft einer aus einer E-Mail übernommenen Datei) | keine; neue Spalte leer |

Alle Schritte legen nur neue Tabellen oder Spalten ohne Position und Index an; der gesamte Übergang ist auf
MariaDB ab 10.5.29 bzw. 10.11.14 browserfähig, auf anderen unterstützten Versionen zeigt die Update-Seite den
Terminalbefehl.

Neuinstallationen registrieren die Referenz `snapshot/1.2.2`
([tools/migrations/snapshots/1.2.2.json](tools/migrations/snapshots/1.2.2.json)): alle Migrationen bis
`1.2.1-1.2.2/004` gelten als in der Installation enthalten, nicht als ausgeführt. Es gibt kein konsolidiertes
Gesamtupdate; das Update führt die Einzelmigrationen aus.

### Upgrade-Hinweise

Vollständige Anleitung: [docs/upgrade-1.2.2.md](docs/upgrade-1.2.2.md). Das Wichtigste:

- Vorher Datenbank und Dateien sichern (Umfang wie bei 1.2.0).
- Quellcodearchiv des Tags einspielen, danach im Programmverzeichnis `composer install --no-dev` ausführen
  (installiert die Bibliotheken aus dem mitgelieferten `composer.lock`) und das Datenbank-Update direkt
  anschließen.
- Von **1.2.1** (und **1.2.0**): ein Plan über die offenen Schritte, im Browser ab MariaDB 10.5.29 bzw.
  10.11.14, sonst im Terminal. Betreiber und Rechte bleiben; keine erneute Betreiberbestimmung.
- Datenbankkonto: SELECT, INSERT, UPDATE, DELETE, CREATE und ALTER.
- Von **1.1.9**: ein Durchgang über `1.1.9-1.2.0/001`–`038`, `1.2.0-1.2.1/001` und `1.2.1-1.2.2/001`–`004` im
  Terminal, danach Betreiberbestimmung wie in [docs/upgrade-1.2.0.md](docs/upgrade-1.2.0.md).
- Installationen aus dem Quellcodearchiv des Tags `1.2.1` ohne Migrationshistorie werden nicht automatisch
  aktualisiert; die Update-Seite verlangt einen Abgleich
  ([docs/sql-migration-reconciliation.md](docs/sql-migration-reconciliation.md)).
- E-Mail-KI: Cron-Takt von `mail-ai.php` auf eine Minute; PHP-FPM `request_terminate_timeout` 0 oder mindestens
  150 Sekunden (siehe Upgrade-Anleitung).

### Bekannte Einschränkungen

- Es gelten die Einschränkungen von 1.2.1 und 1.2.0 (siehe unten), soweit oben nicht behoben.
- Datenbank-Update im Browser: Ist der Server beim Start stark ausgelastet, kann der Start abgewiesen werden;
  die Freigabe bleibt, der Start kann wiederholt oder mit dem angezeigten Befehl im Terminal ausgeführt werden.
- Eigene Texte der Website-E-Mails (Reiter *E-Mails*) gelten für alle Websites und Sprachen eines Unternehmens;
  Texte je Website oder Sprache sind für eine spätere Version vorgesehen.
- E-Mail-Posteingang: Im Bereich *Aufräumen* unter „Alle Posteingänge“ gibt es keine postfachübergreifende
  Sammelaktion; Nachrichten werden dort einzeln oder je Postfach bearbeitet.
- E-Mail-Posteingang: Die Auswahl, welche Nachricht eine Serie automatischer Benachrichtigungen oder Listen unter
  „Zu prüfen“ vertritt, nutzt noch keinen eigenen Datenbankindex; bei vielen Nachrichten öffnet sich der
  Posteingang dadurch etwas langsamer (rund 20 ms in der Messung).

## 1.2.1 – 21.12.2026

Erstes Release der gemeinsamen Entwicklungslinie (Tag `1.2.1` auf Commit `11fb0f36`): Fehlerbehebungen,
Sicherheitskorrekturen, Verbesserungen und neue Funktionen seit 1.2.0, mit einer SQL-Migration
`1.2.0-1.2.1/001`. Upgrade Schritt für Schritt: [docs/upgrade-1.2.1.md](docs/upgrade-1.2.1.md). Die Quellen des
Tags zeigen noch die Versionsangabe 1.2.0 und enthalten weder Snapshot-Referenz noch Gesamtupdate (siehe
*Bekannte Einschränkungen*).

### Nachtrag 22.12.2026: Release-Dateien

Installationspaket `dewawi-1.2.1.zip` und Gesamtupdate `update-1.2.0-1.2.1.sql` wurden nachträglich aus den
Quellen des Tags `1.2.1` (`11fb0f36`, unverändert) mit der Snapshot-Referenz `tools/migrations/snapshots/1.2.1.json`
und der Versionsangabe **1.2.1** gebaut und geprüft, werden aber nicht veröffentlicht. 1.2.1 erscheint nur als
Quellcodearchiv des Tags; nach dem Einspielen der Quellen `composer install --no-dev` ausführen. Neuinstallationen
besser mit 1.2.0 und anschließendem Update auf den 1.2.1-Code oder mit 1.2.2. Einzelheiten:
[docs/release-1.2.1.md](docs/release-1.2.1.md).

### Neue Funktionen

- Unterlagen eines Datensatzes: **Ordner hochladen** übernimmt einen ganzen Ordner mit Unterordnern;
  mehrere Dateien und Ordner werden wie auf der Seite *Unterlagen* zuerst geprüft und dann in Portionen
  mit Fortschritt und Ergebnis je Datei übertragen. Unveränderte Dateien werden nicht erneut gesendet,
  gleicher Inhalt nur einmal gespeichert, ungültige Pfade abgewiesen; der Ordnerpfad wird Teil des
  Titels. Siehe [Unterlagen eines Datensatzes](docs/documents.md#documents-of-a-record).
- Aufgaben: Bearbeitung und Ansicht zeigen die **Unterlagen** der Aufgabe wie Vorgänge und Belege; Dateien
  und Ordner lassen sich dort hochladen oder aus den Unterlagen hinzufügen. Der bisherige leere Rahmen des
  älteren Dateimanagers in der Ansicht entfällt. Wie Aufgaben selbst lassen sich ihre Unterlagen nicht
  entfernen oder zurückziehen (Aufgaben haben keine eigenen Rechte).
- Reiter *Dateien*: *Ältere Dateien* (älterer Dateimanager) erscheint bei Kontakten, Belegen, Vorgängen und
  Kampagnen nur noch, wenn der Ordner dort Dateien enthält; neue Dateien gehören in die Unterlagen. Bestehende
  Dateien bleiben unverändert erreichbar, Artikel behalten den Dateimanager für Bilder und technische Quellen.
- Kontakte: Kundenübersicht „Aktuell“ im ersten Reiter eines Kontakts: offene und fällige Aufgaben, Angebote mit
  nächstem Schritt aus der Angebotsüberwachung, offene Vorgänge, Belegentwürfe, offene Shop-Anfragen und die
  neuesten lesbaren Nachrichten, je höchstens drei mit Sprung in den vollständigen Reiter. Nur aus bestehenden
  Daten, mit den Rechten und Mandanten jedes Bereichs; auf Mobilgeräten eingeklappt. Der Verlauf zeigt nun
  auch die Aufgaben des Kontakts, die Seitenleiste bietet „Aufgabe erstellen“ und „Vorgang erstellen“.
  Siehe [docs/customer-overview.md](docs/customer-overview.md).
- E-Mail: Antwortvorschläge und die KI-Prüfung einer einzelnen Nachricht starten **sofort** statt im
  nächsten Lauf des KI-Workers (bis zu 5 Minuten). Das Ergebnis erscheint ohne Neuladen; Eingaben, Entwürfe
  und andere Tabs bleiben nutzbar. Dieselbe Verarbeitung wie im Worker mit Tageslimit, Mandantenschlüssel und
  Rechteprüfung vor und nach dem Aufruf; Doppelklick, zweites Fenster oder gleichzeitiger Worker lösen genau
  einen Aufruf aus. Fragen mehrere Benutzer im selben Moment, wartet eine Anfrage bis zu 10 Sekunden auf einen
  freien Platz statt auf den nächsten Lauf. Sind Tageslimit, Störung oder Abschaltung der Grund, bleibt die
  Anfrage mit verständlichem Hinweis in der Warteschlange; Massenprüfungen laufen weiter im Hintergrund. Siehe
  [docs/mail-inbox.md](docs/mail-inbox.md#ai-hints-e41).
- E-Mail: Antwortvorschläge lassen sich gezielt **überarbeiten** statt neu schreiben: *Kürzer*, *Einfacher*,
  *Sachlicher*, *Freundlicher*, *Ausführlicher* mit einem Klick oder eine eigene Änderung (Absatz streichen,
  Angabe ergänzen, andere Sprache). Die Überarbeitung startet sofort, baut auf der letzten gültigen Fassung auf
  und behält frühere Vorgaben (z. B. „Montag um 12:00 Uhr ist in Ordnung“), solange die Änderung sie nicht
  aufhebt; Preise, Termine, Mengen und technische Angaben bleiben, und die bisherige Fassung gilt nie als
  Quelle für Tatsachen. Die bisherige Fassung bleibt sichtbar und nutzbar, auch wenn die Überarbeitung
  scheitert; geänderte Zahlen und Termine werden vor dem Übernehmen genannt, eine unverändert übernommene
  frühere Fassung wird im Entwurf ersetzt, eine bearbeitete bleibt. Jede Überarbeitung zählt als eine
  KI-Anfrage des Tageslimits; *Neu beginnen* schreibt einen neuen Vorschlag. Benötigt die Migration
  `1.2.0-1.2.1/001`. Siehe [docs/mail-inbox.md](docs/mail-inbox.md#antwort-vorschlagen).
- E-Mail: KI-Schnellfilter über der Liste (*Werbung*, *Nicht geprüft*, *Fehlgeschlagen*, *Dringend*,
  *Rückmeldung nötig*) mit einem Klick und ohne Neuladen; wartende, laufende und fehlgeschlagene Prüfungen
  stehen neben dem Betreff, getrennt von Nachrichten, die nur manuell prüfbar sind und nie an die KI gingen.
  Verschieben, Löschen und erneutes Prüfen bleiben Entscheidungen des Benutzers.
  Siehe [docs/mail-inbox.md](docs/mail-inbox.md#read-state-search-and-filters).
- KI-Einstellungen: *Nachrichten ohne Hinweis nach Ursache* trennt fehlgeschlagene Prüfungen von nur manuell
  prüfbaren Nachrichten, nennt den letzten Versuch und kennzeichnet frühere Fehler, die mit der aktuellen
  Prüfung nicht mehr entstehen (Grund vor 1.2.0 nicht erfasst, früher zu lange Teile). Siehe
  [docs/mail-inbox.md](docs/mail-inbox.md#failure-reasons).
- E-Mail: KI-Prüfung bestehender Nachrichten auch über *Alle Posteingänge*, nur in Postfächern, die der
  Benutzer bearbeiten darf: ungeprüfte Nachrichten, fehlgeschlagene Prüfungen erneut oder geprüfte Nachrichten
  noch einmal, je nach KI-Filter der Liste; ein bisheriges Ergebnis bleibt bis zu einem gültigen neuen.
  Fehlschläge werden nach Ursache gruppiert und lassen sich gezielt wiederholen. Zeilen ohne Häkchen nennen den
  Grund, das Häkchen im Spaltenkopf wählt alle auswählbaren Zeilen der Seite. Siehe
  [docs/mail-inbox.md](docs/mail-inbox.md#ticked-messages-and-checking-again).
- E-Mail: Schnellfilter: Die Nachrichtenliste folgt Suche und Filtern ohne Neuladen der Seite; Adresse,
  Eingabe, Fokus und Häkchen bleiben, eine leere Liste bietet „Filter zurücksetzen“. Ohne Parameter öffnet die
  Liste den zuletzt gezeigten Posteingang der Sitzung, sonst das eigene persönliche Postfach – nur solange der
  Benutzer dort Mitglied ist. Siehe [docs/mail-inbox.md](docs/mail-inbox.md#read-state-search-and-filters).
- E-Mail: DEEC-Referenzen „Belegnummer/Kundennummer“ in Betreff oder Text werden gegen das ERP geprüft und
  als Zuordnung vorgeschlagen (Angebot, Auftragsbestätigung, Rechnung des passenden Kunden). Mehrdeutige oder
  widersprüchliche Referenzen werden benannt; nichts wird automatisch zugeordnet, bestätigte Zuordnungen
  bleiben, und eine Zuordnung gibt keine Rechte am Postfach. Siehe
  [docs/mail-inbox.md](docs/mail-inbox.md#assignments-history-and-conversations-e2).
- E-Mail: Anhänge lassen sich bei einem zugeordneten Datensatz (Kontakt, Beleg, Vorgang, Aufgabe u. a.) in
  dessen Unterlagen ablegen, mit dessen Recht zum Hinzufügen; eine gleiche Datei bleibt unverändert, anderer
  Inhalt wird neue Fassung, nicht angenommene Dateinamen oder -arten werden genannt. Siehe
  [docs/mail-inbox.md](docs/mail-inbox.md#anhänge-und-firmenwissen).

### Verbesserungen

- Menüs: Die Position wird gewählt („Hauptnavigation oben“, „Schaltflächen oben rechts“, „Fußzeile“, „Nicht
  angezeigt“) statt frei eingetippt; eine bestehende eigene Position bleibt wählbar. Die Menüliste zeigt
  dieselben Namen.
- Seitenliste: übergeordnete Seite mit Namen und Link („Hauptseite“ für oberste Seiten), Kennzeichnung
  „Unveröffentlichte Änderungen“ bei offenen Entwürfen, Spalte „Website“.
- Seitenformular: Das wirkungslose Feld „Sprache“ entfällt; Meta-Titel und -Beschreibung erklären, was ohne
  Eingabe verwendet wird.
- Produktseite im Katalogbetrieb: Ohne Anfragen führt „Frage zum Produkt stellen“ zur veröffentlichten Seite
  mit Kontaktformular. In der Produktliste führt das Bild zum Produkt statt zur Bilddatei.
- Kategorien: Ohne eigenen Meta-Titel trennt der Seitentitel Kategorie, Untertitel und Oberkategorie lesbar.
- Website-, CMS- und Shop-Plattform: Befunde nach 1.2.0 und vorgeschlagene Folgephase (Favicon je Website,
  Shop-E-Mail-Vorlagen, Sprachversionen u. a.) in
  [docs/website-platform-review.md](docs/website-platform-review.md).
- System-Updates: Enthält ein Update den Schritt, der den Betreiber der Installation nur nach ausdrücklicher
  Bestimmung zulässt (1.2.0/038), weist die Update-Seite vorher darauf hin, dass die Installation danach bis zu dieser
  Bestimmung in Wartung bleibt, und zeigt die Datenbankanweisung aus [docs/operators.md](docs/operators.md).
- Wartung: Besucher von Websites, Shops und Verwaltung sehen während einer Wartung eine kurze Wartungsseite auf
  Deutsch oder Englisch statt des Textes „Maintenance unavailable“ (weiterhin HTTP 503, für jeden Grund gleich);
  Skripte und andere Clients erhalten unverändert den Text. Cron und geschützte Werkzeuge nennen im Terminal
  zusätzlich den Grund in einer Zeile ([tools/updates/HOSTING.md](tools/updates/HOSTING.md#maintenance-response)).
- E-Mail: Nachrichtenansicht „Auf einen Blick“: Das KI-Ergebnis steht mit Vorgang und Frist oben in der
  Seitenspalte (auf schmalen Bildschirmen über dem Text), der Antwortvorschlag darunter; der Originaltext
  bleibt vollständig, nichts wird automatisch gesendet.
- Vorgänge: Die Spalte *Notizen* der Vorgangsübersicht nutzt auf breiten Bildschirmen bis etwa 480 px (sonst den
  Platz, den die übrigen Spalten lassen) und zeigt bis zu acht statt drei Zeilen. Der Editor in der Liste bietet
  etwa 22 Zeilen und bleibt vergrößerbar; das Notizfeld eines Vorgangs zeigt 20 statt 6 Zeilen. Inhalte,
  Speichern und die Notizen anderer Listen bleiben unverändert ([tests/ui/list-density.md](tests/ui/list-density.md)).

### Fehlerbehebungen

- E-Mail: Forderten mehrere Benutzer im selben Moment erstmals einen Antwortvorschlag an (je zu einer
  anderen Nachricht), endeten einzelne Anfragen mit einer Fehlerseite und wurden nicht gespeichert
  (Datenbank-Deadlock). Erstanforderungen warten nicht mehr aufeinander; eine doppelte Anforderung derselben
  Nachricht in zwei Fenstern speichert eine und meldet die andere als bereits angefordert (seit 1.2.0).
- E-Mail: *Mit KI prüfen (n)* in der Startansicht des Posteingangs öffnete bei mehr als 50 angehakten
  Nachrichten eine leere Seite („nicht vorhanden oder nicht freigegeben“) und reihte nichts ein, obwohl die
  Seite mit den ersten offenen Anliegen bis zu 55 Nachrichten zur Auswahl anbietet. Der Server nimmt jetzt
  alle auf einer Seite auswählbaren Nachrichten an (höchstens 55) und prüft jede wie bisher einzeln; nur zum
  Verschieben angehakte Zeilen werden nicht geprüft (seit 1.2.0). Siehe
  [docs/mail-inbox.md](docs/mail-inbox.md#ticked-messages-and-checking-again).
- E-Mail: Der KI-Worker (`mail-ai.php --mode=run`) brach ab, sobald ein Antwortvorschlag wartete
  („Mail AI worker failed“, Exit-Code 1): Das Kommando lud die Klassen für den Zugriff des anfragenden
  Benutzers und für die Firmenunterlagen nicht. Vorschlag und alle KI-Prüfungen blieben in der Warteschlange
  (seit 1.2.0). Der Worker lädt sie jetzt; ein Fehler eines einzelnen Vorschlags beendet nur diesen
  („konnte nicht geschrieben werden“, erneut anforderbar), andere Vorschläge und die Prüfungen laufen weiter.
  Bricht das Kommando ab, nennt es eine feste Kategorie (Datenbank, Anwendung, Laufzeit) und
  was zu prüfen ist, ohne interne Details. Siehe [docs/mail-inbox.md](docs/mail-inbox.md#antwort-vorschlagen).
- E-Mail: „Aktualisieren“ bei einem angeforderten Antwortvorschlag lud die Seite nur beim ersten Klick neu;
  danach sprang der Link nur zur Vorschlagsstelle, und ein inzwischen fertiger Vorschlag blieb unsichtbar. Der
  Link liest die Seite jetzt bei jedem Klick neu (seit 1.2.0).
- Unterlagen eines Datensatzes: Über „Dateien hochladen“ im Reiter *Dateien* gewählte Dateien kamen nicht an
  („Bitte zuerst Dateien auswählen.“); sie werden wieder hochgeladen (seit 1.2.0).
- E-Mail-Zustellmeldungen (Amazon SES/SNS): Bounces und Beschwerden an `/email-delivery` wurden auf die
  Anmeldeseite umgeleitet und nie verarbeitet, die Sperrliste erhielt sie nicht. Der Empfangspunkt nimmt
  Meldungen jetzt ohne Anmeldung an, aber nur per POST und nur mit gültiger Signatur des eingerichteten
  Themas (seit 1.1.7). Auch die Bestätigung des SNS-Abonnements kam bisher nicht an: Nach dem Update in AWS
  prüfen, ob das HTTPS-Abonnement bestätigt ist, und sonst die Bestätigung erneut anfordern oder das
  Abonnement neu anlegen; DEWAWI bestätigt es dann selbst.
- Kontakte und Artikel: Der Reiter *Dateien* samt Unterlagen fehlte, wenn der Ordner der älteren Dateien
  nicht beschreibbar war; die Unterlagen werden nun immer gezeigt, nur der ältere Dateimanager entfällt dann.
- Älterer Dateimanager: Masken ohne Dateimanager (Verwaltung, Tags, Downloads, Preisregeln, Buchungsverlauf,
  Inventar, Artikellisten, Benutzer) stellen seinen Ordner nicht mehr um. Ein in einem anderen Tab geöffneter
  Dateimanager legt Dateien damit nicht mehr im Ordner eines fremden Datensatzes ab, etwa eines Artikels
  mit derselben Nummer wie die geöffnete Inventarbuchung.
- Älterer Dateimanager: Die Ordner von Artikeln und Kontakten öffnet er nur noch aus der Artikel- bzw.
  Kontaktmaske, mit deren Prüfung von Datensatz und Rechten; andere Seiten dieser Bereiche werden
  abgewiesen. Zuvor ließ sich so etwa der Ordner eines gelöschten Artikels öffnen.
- Website-Verwaltung: Die Schaltflächen zum Hinzufügen von Seiten, Menüs, Menüpunkten, Untermenüpunkten und
  Seitenblöcken endeten mit „Diese Anfrage ist mit der verwendeten HTTP-Methode nicht zulässig“; sie legen
  wieder an (seit 1.1.9).
- Seiten: Die Hilfe zu „Veröffentlicht“ beschreibt nun die Entwürfe: Änderungen an veröffentlichten Seiten
  werden erst mit „Änderungen veröffentlichen“ öffentlich.
- Seitenblöcke: Der Entwurfshinweis im Blockeditor bricht auf schmalen Bildschirmen um, statt die
  Schaltfläche „Zur Seite“ zu stauchen.
- Produktliste der Website: Die Aufklappschaltfläche „+“ nennt Screenreadern das Produkt.
- Go-live-Prüfung: Fehlende Shop-E-Mail-Vorlagen werden verständlich benannt (Bestellbestätigung,
  Kontaktformular, Anfragebestätigung), mit dem Hinweis, dass sie noch nicht in der Website-Verwaltung
  gepflegt werden.
- E-Mail: Nach einem Verschieben, bei dem Nachrichten liegen blieben, brach die Nachrichtenliste mit einem
  Fehler ab, wenn der Benutzer mehrere Postfächer hat oder offene Vorgänge zuerst gereiht werden; sie wird
  wieder vollständig angezeigt (seit 1.2.0).
- System-Updates im Browser, im Terminal und im Hosting-Modus verlangen nur noch die Datenbankrechte, die die
  offenen Schritte brauchen (wie der Update-Worker), und nennen fehlende Rechte mit Namen. Bisher wurden pauschal
  auch INDEX und REFERENCES (im Hosting-Modus zudem DELETE) verlangt und Rechte auf Datenbanknamen mit maskiertem
  Unterstrich (`kunde\_dewawi`) nicht erkannt, sodass ein nach [docs/upgrade-1.2.0.md](docs/upgrade-1.2.0.md)
  eingerichtetes Konto abgewiesen wurde. Rechte einer aktiven Standardrolle und an `PUBLIC` zählen mit.
- Manuelle SQL-Migration im Terminal (`tools/migrate.php`): `baseline` und `apply` prüfen vor dem ersten Schritt die
  nötigen Datenbankrechte und nennen fehlende mit Namen. Bisher begann eine Migration auch ohne z. B. ALTER und
  blieb dann als fehlgeschlagen stehen, bis sie von Hand geprüft war.
- Vorgänge: Die Ansicht eines Vorgangs zeigte im Reiter *Dateien* nur den älteren Dateimanager; sie zeigt nun
  wie die Bearbeitung zuerst die Unterlagen des Vorgangs, darunter die älteren Dateien (seit 1.2.0).
- Belege und Vorgänge ohne Kontakt: Im Reiter *Dateien* zeigte der ältere Dateimanager nur eine Fehlermeldung,
  weil der allgemeine Ablageordner für Datensätze gesperrt ist; er entfällt dort nun (seit 1.1.8).
- Kontakte: Auf den Seiten von Shop-Anfragen und Downloads bot die Seitenleiste „Angebot erstellen“ und die
  übrigen Belegaktionen mit der internen Nummer der Anfrage bzw. des Downloads als Kontakt an; ein neuer Beleg
  konnte so einem falschen Kontakt zugeordnet werden. Diese Aktionen erscheinen nur noch beim Kontakt selbst.
- Angebotsüberwachung: „Aufgabe erstellen“ in der Angebotsliste wurde seit 1.1.9 vom CSRF-Schutz abgewiesen
  (Fehler 405); der Link öffnet die vorbefüllte Wiedervorlage wieder.
- Benutzerverwaltung: Löschten sich zwei Betreiber der Installation gleichzeitig gegenseitig, blieb kein
  aktives Betreiberkonto übrig; Updates, Speicher und Mandanten ließen sich dann erst nach einer erneuten
  Bestimmung per SQL wieder verwalten. Das letzte aktive Betreiberkonto lässt sich nun wie beim Deaktivieren
  auch beim Löschen nicht entfernen, auch bei gleichzeitigen Änderungen (seit 1.2.0).
- Shop-Bestellungen: „Neuer Kontakt“ in der Bestellansicht endete mit „Diese Anfrage ist mit der verwendeten
  HTTP-Methode nicht zulässig“; die Schaltfläche öffnet die neue Kontaktmaske wieder in einem neuen Tab
  (seit 1.1.9).

### Sicherheit

- Kampagnen: Benutzer ohne das Recht, Kontakte anzusehen, konnten CC, BCC und „Antworten auf“ einer Kampagne
  auf eigene Adressen setzen und so Kopien aller Kampagnen-E-Mails samt Empfängeradressen oder die Antworten
  der Empfänger erhalten. Diese drei Felder können sie jetzt nur noch lesen, alle übrigen Kampagnenfelder
  bleiben bearbeitbar. Bereits gespeicherte Adressen bleiben unverändert, bis ein berechtigter Benutzer sie
  ändert (bestand bereits vor 1.2.0).
- Website-Verwaltung, Menüpunkte: Anlegen und Speichern nehmen nur noch ein Menü der eigenen Websites, einen
  übergeordneten Punkt desselben Menüs außerhalb des eigenen Zweigs sowie Seiten und Kategorien derselben
  Website an; das Menü eines Punkts bleibt fest. Zuvor ließ sich ein Menüpunkt des eigenen Mandanten mit
  einer manipulierten Anfrage an Menü, Menüpunkt, Seite oder Kategorie eines anderen Mandanten hängen oder
  unter sich selbst einordnen. Fremde Inhalte wurden dabei nicht angezeigt.
- Websites: Websites gelöschter Mandanten werden nicht mehr ausgeliefert, auch nicht als Vorschau; ihre
  Adresse antwortet wie eine unbekannte Adresse, ohne Inhalte. Die Adresse bleibt reserviert, damit kein
  anderer Mandant sie übernimmt, solange der Mandant wiederhergestellt werden kann.

### Datenbank und Migrationen

Eine Migration im Übergang `1.2.0-1.2.1` (Katalog: [install/config/migrations/README.md](install/config/migrations/README.md));
`structure.sql` enthält für Neuinstallationen denselben Endstand.

| Migration | Inhalt | Datenänderung |
| --- | --- | --- |
| 001 | `mailsuggest.notes`, `mailsuggest.previous` (Überarbeitung von Antwortvorschlägen) | keine; neue Spalten leer |

Die Migration ist browserfähig auf MariaDB ab 10.5.29 bzw. 10.11.14; auf anderen unterstützten Versionen
zeigt die Update-Seite den Terminalbefehl.

### Upgrade-Hinweise

Vollständige Anleitung: [docs/upgrade-1.2.1.md](docs/upgrade-1.2.1.md). Das Wichtigste:

- Vorher Datenbank und Dateien sichern (Umfang wie bei 1.2.0).
- Von **1.2.0**: Paket einspielen und das Datenbank-Update direkt anschließen (ein Schritt, Sekunden).
  Betreiber und Rechte bleiben; keine erneute Betreiberbestimmung. Bis zum Update zeigen Nachrichten, zu denen
  Antwortvorschläge angeboten werden, den Hinweis auf das ausstehende Datenbank-Update.
- Datenbankkonto: SELECT, INSERT, UPDATE, DELETE und ALTER, dazu CREATE, solange `dewawi_system_update`
  fehlt. Fehlende Rechte nennt die Update-Seite vor dem Start.
- Installationen mit neueren `master`-Ständen zeigen weiterhin `1.2.0`; maßgeblich ist allein
  `dewawi_schema_migration`.
- Von **1.1.9**: ein Durchgang über `1.1.9-1.2.0/001`–`038` und `1.2.0-1.2.1/001` im Terminal, danach
  Betreiberbestimmung wie in [docs/upgrade-1.2.0.md](docs/upgrade-1.2.0.md).
- Amazon SES/SNS: nach dem Update prüfen, ob das HTTPS-Abonnement von `/email-delivery` bestätigt ist.

### Bekannte Einschränkungen

- Es gelten die Einschränkungen von 1.2.0 (siehe unten), soweit oben nicht behoben.
- Veröffentlichung: Die Quellen des Tags `1.2.1` tragen noch die Versionsangabe 1.2.0; die Update-Seite
  zeigt den Übergang 1.2.0 → 1.2.1 deshalb als unveröffentlicht an, führt ihn aber normal aus. Es gibt
  keine Snapshot-Referenz 1.2.1, kein Installationspaket und kein Gesamtupdate `update-1.2.0-1.2.1.sql`;
  Neuinstallationen aus diesen Quellen erhalten keine Migrationshistorie; spätere Datenbank-Updates sind
  dann blockiert. Das gilt weiterhin, weil 1.2.1 nur als Quellcodearchiv des Tags erscheint (siehe
  *Nachtrag 22.12.2026*).
- Sofort-KI: Bricht eine sofort ausgeführte KI-Prüfung oder ein Antwortvorschlag durch einen unerwarteten
  Programmfehler ab, erhält der Benutzer eine Fehlerseite; der Eintrag bleibt bis zu 10 Minuten als „läuft“
  stehen und wird dann als fehlgeschlagen beendet, ohne automatische Wiederholung und ohne zweiten
  KI-Aufruf. Ein zusätzlicher Fehlerfang ist für eine spätere Version vorgesehen.
- Sofort-KI: Bei der ersten Anfrage eines Tages können in seltenen Fällen (drei oder mehr gleichzeitige
  Anfragen eines Mandanten, von denen die erste abgebrochen wird) einzelne Anfragen mit einer Fehlerseite
  enden; es entsteht kein KI-Aufruf, die Anfrage kann wiederholt werden.
- Kontakte mit sehr vielen ausgestellten Belegen (ab etwa tausend) öffnen sich langsamer, weil die Belegliste
  im Reiter *Dateien* schon beim Öffnen geladen wird (rund 4 Sekunden bei 3.000 Belegen).
- Ein Doppelklick auf eine Anlegen-Schaltfläche (z. B. „Neuer Kontakt“ in der Shop-Bestellung) legt zwei
  Datensätze an.
- Keine Favicon-Verwaltung je Website (zurückgestellt).

## 1.2.0 – 20.12.2026

Minor-Version: kompatible Erweiterungen, versionierte SQL-Migrationen `1.1.9-1.2.0/001`–`038` ab 1.1.9.
Upgrade Schritt für Schritt:
[docs/upgrade-1.2.0.md](docs/upgrade-1.2.0.md); Build, Prüfung und Grenzen:
[docs/release-1.2.0.md](docs/release-1.2.0.md).

### Neue Funktionen

#### E-Mail

- **Posteingang mit IMAP**: Persönliche und gemeinsame Postfächer werden jede Minute aus dem Mailserver
  abgerufen, nur lesend (andere Programme behalten ihren Stand). Einrichtung mit Servervorschlag,
  Verbindungstest, Status, „Jetzt abrufen“, Pausieren. Ordner werden übernommen (Gesendet, Archiv, eigene
  Ordner; Entwürfe, Papierkorb und Spam auf Wunsch), Suche über Betreff, Adressen und Text, Filter und
  persönlicher Lesestatus, der bei persönlichen Postfächern mit dem Mailserver abgeglichen wird.
  Siehe [E-Mail-Posteingang](docs/mail-inbox.md).
- **Gemeinsame Bearbeitung**: Anfragen in gemeinsamen Postfächern sind *Offen*, *In Bearbeitung* (mit
  zuständiger Person) oder *Erledigt*; übernehmen, übergeben und erledigen mit einem Klick, ohne
  Ticketsystem. Neues Mitgliedsrecht *Lesen und gemeinsam bearbeiten*.
- **Zuordnung und Verlauf**: Nachrichten lassen sich Kontakten, Ansprechpartnern, Shop-Anfragen und
  Belegen zuordnen (Vorschlag über Adressen und Belegnummern im Betreff, Bestätigung durch eine Person).
  Kontakte, Belege, Aufgaben und Vorgänge zeigen im Reiter *Nachrichten* einen gemeinsamen Verlauf aus
  gesendeten und zugeordneten Nachrichten; Unterhaltungen werden über Message-ID und References verknüpft.
- **E-Mails schreiben, beantworten, weiterleiten**: Editor mit Absenderwahl (Profilkonto, weitere
  persönliche Absender, Absender gemeinsamer Postfächer mit eigenem Senderecht), Empfängervorschlägen,
  Anhängen, privaten Entwürfen mit automatischem Speichern und höchstens einem Versand je Fassung; optional
  eine Kopie im Ordner *Gesendet*.
- **Archivieren, Spam, Papierkorb**: Verschieben einzelner oder aller Nachrichten einer Liste auf dem
  Mailserver mit Ergebnisübersicht und *Rückgängig machen*; in gemeinsamen Postfächern nur mit dem neuen
  Recht *Verschieben erlauben*.
- **Startansicht und „Was ist offen?“**: Zähler für fällige, dringende und zu beantwortende Vorgänge,
  *Zuerst bearbeiten*, Wiedervorlagen und Fristen mit Verlauf, „Seit meiner letzten Durchsicht“,
  „Aufräumen“ für Newsletter und Benachrichtigungen sowie „Unterhaltung auf einen Blick“.
- **KI-Hinweise und Antwortvorschläge (optional, Anthropic)**: Im Auslieferungszustand aus. Jedes
  Unternehmen hinterlegt seinen eigenen API-Schlüssel und ein Tageslimit; die Administration schaltet
  gemeinsame Postfächer frei, Eigentümer ihre persönlichen. Dann schlägt die KI Kategorie,
  Dringlichkeit, Zusammenfassung, nächsten Schritt und Frist vor und schreibt auf ausdrückliche Anfrage
  Antwortvorschläge nach den Antwortleitlinien des Unternehmens, auf Wunsch mit freigegebenen Unterlagen
  als Quellen. Die KI sendet, verschiebt und ändert nichts; erfundene Adressen, Links, Bank- und
  Preisangaben werden verworfen, Vorschläge sind vor dem Senden zu prüfen. Siehe
  [KI-Hinweise](docs/mail-inbox.md#ai-hints-e41) und [Antwort vorschlagen](docs/mail-inbox.md#antwort-vorschlagen).

#### Unterlagen und Dateien

- **Unterlagen** (`/documents`): zentrale, private Dokumentenbibliothek je Unternehmen mit Ordnern,
  Fassungen, Suche, Gültigkeit und Rückzug. Freigaben werden am Ordner entschieden (*Sehen dürfen*,
  *Für Kundenantworten*, *Auszüge an externe KI*, *Ganze Datei versenden*); ein *Nein* gewinnt. Eigenes
  Recht *DEFAULT › documents* (*Ansehen*/*Bearbeiten*), das niemandem automatisch erteilt wird. Ganze
  Ordner lassen sich in prüfbaren, fortsetzbaren Portionen übernehmen; Dateipakete fassen Unterlagen zu
  benannten Auswahlen zusammen. Das bisherige Firmenwissen der E-Mail wird Teil der Unterlagen und
  behält seine Reichweite. Siehe [Unterlagen](docs/documents.md).
- **Unterlagen an Datensätzen**: Kontakte, Artikel, Verkaufs- und Einkaufsbelege, Vorgänge und Kampagnen
  zeigen im Reiter *Dateien* ihre Unterlagen; *Aus Unterlagen hinzufügen* verwendet Unterlagen ohne sie
  freizugeben, *Dateien hochladen* legt Dateien nur für diesen Datensatz ab. Bisherige Dateien bleiben als
  *Ältere Dateien* erreichbar. Unterlagen lassen sich auch direkt in E-Mails anhängen; vor dem Versand
  werden Recht, Freigabe, Fassung und Inhalt erneut geprüft.
- **Geschützte Dateiablage** `files/library/`: ein gemeinsamer Speicher für alle Module, jeder Inhalt
  einmal je Mandant mit Prüfsumme. Der Betreiber prüft unter *Einstellungen › System › Dateiablage* im
  Browser, ob der Webserver die Ablage verweigert; erst danach werden neue Unterlagen dort gespeichert und
  vorhandene Dateien fortsetzbar übernommen (mit Rückweg, nichts wird gelöscht). Siehe
  [Dateiablage](docs/documents.md#file-storage-fileslibrary).
- **Öffentliche Medien**: Bilder und Dateien für Website-Felder (Blockbilder, Logo, Downloads) werden in
  einem Dialog mit Suche, Ordnern, Hochladen und Vorschau gewählt statt Pfade zu tippen; nur öffentliche
  Dateien des eigenen Mandanten. Eine Unterlage wird nur auf ausdrückliche Bestätigung als Kopie
  veröffentlicht. Siehe [Öffentliche Medien](docs/public-media.md).

#### Website, CMS und Shop

- **Entwürfe und Vorschau**: Änderungen an veröffentlichten Seiten und ihren Blöcken landen in einem
  Entwurf, der mit einem Klick veröffentlicht oder verworfen wird; die Website zeigt bis dahin die
  veröffentlichte Fassung. *Vorschau öffnen* zeigt Entwurf oder unveröffentlichte Seite unter der Adresse
  der Website (`/_preview/…`), auch vor der Aktivierung, eine Stunde nur für den Bearbeiter, nie indexiert.
  Siehe [CMS-Entwürfe](docs/cms-drafts.md).
- **Website-Verwaltung** nach täglichen Aufgaben geordnet, mit Go-Live-Prüfung je eingeschalteter
  Funktion, Brotkrumen zu Website, Seite und Block, Link- und Medienauswahl in Blockfeldern. Kopierte
  Websites bleiben unveröffentlicht und ohne Adresse.
- **Website-Themes**: Themes steuern Farben, Flächen, Formulare, Logohöhe, Inhaltsbreite und einen
  dunklen Modus von Bootstrap 5. Siehe [Website-Themes](docs/site-themes.md).
- **Produkt- und Kategorieseiten** führen in eine freigegebene Produktauswahl, wenn die Website genau eine
  anbietet; Artikel ohne Preis erscheinen als *auf Anfrage* statt für 0 bestellbar.

#### Produktauslegung und Angebote

- **Wasser-Glykol**: Die Kälteauslegung korrigiert das Wasserergebnis mit zentral gepflegten
  Korrekturprofilen je Maschine (Ethylen- und Propylenglykol); ohne passendes Profil wird eine Maschine für
  dieses Medium nicht empfohlen, nie still mit Wasserwerten gerechnet. Siehe
  [Glykol und Betriebsbedingungen](docs/sizing-fluid-conditions.md).
- **Frostschutz und Leistungsreserve**: Empfohlen werden nur Betriebspunkte, deren Austritts- und
  Verdampfungstemperatur über dem Gefrierpunkt liegen; knappe Reserven und Teillast werden gekennzeichnet.
- **Hydraulische Auslegungswerte**: Vor- und Rücklauftemperatur, Spreizung, Volumenströme und
  Pumpendruckstufen als Auslegungsziele aus zentralen Stoffwerten. Siehe
  [Hydraulische Auslegung](docs/sizing-hydraulics.md).
- **Ausstattung**: Optionen tragen Lieferart, Alternativengruppe, Empfehlung, technischen Bezug und Regeln
  (*enthält*, *schließt aus*, *erfordert*); Werkspakete werden als Ganzes angeboten, Folgefragen zu
  gewählten Merkmalen gestellt, Glykollieferungen in Gebinden angefragt. Regeln werden bei Positionsänderung
  und Abschluss des Angebots geprüft; unvollständige Pakete und unklare Wünsche blockieren den Abschluss.
  Vorlage: [docs/option-rules-template.xlsx](docs/option-rules-template.xlsx).
- **Anfrageformulare**: dreistufige Kälteanfrage (Medium, Modell, Ausstattung) als bearbeitbarer Vorschlag
  in der Formularverwaltung; Titel, Einleitung und Felder sind pflegbar, abgelaufene Formulare verlieren
  keine Eingaben.
- **Angebote aus Auslegungen**: interne Auslegung ohne Anfrage; Angebotsentwürfe übernehmen Modell,
  Ausstattung als Unterpositionen, geprüfte Listen- und Sonderpreise. Der Angebotseditor zeigt und ändert die
  Ausstattung je Maschine mit Begründung; Drucke nennen offene Preise und keine Optionspreise ohne Preis.
  Historische Anfragen und gespeicherte Auswahlen werden nie neu berechnet. Siehe
  [Preise, Optionen und Angebotsprozess](docs/sizing-commercial-data.md) und
  [Produktauswahl](docs/product-selection.md).

#### Artikel und Import

- **Optionsdaten im Excel-Import**: Lieferart, Alternativengruppe, Empfehlung, technischer Bezug und Regeln
  werden wie Preis und Einheit importiert; optionale Arbeitsblätter werden vollständig geprüft.
- **Importvorschau**: Vor dem Excel-Import zeigt die Vorschau neue, geänderte und unveränderte Artikel,
  geleerte und beibehaltene Felder, Preis- und Steueränderungen, unbekannte Spalten und Platzhalter sowie
  den Stand der Optionspreise.

#### Betrieb

- **Betreiberrolle**: Der Betreiber der Installation ist von Mandanten-Administratoren getrennt. Updates,
  Dateiablage aller Mandanten, Serverinformationen, Modultabelle sowie Anlegen, Kopieren, Löschen und freie
  Auswahl von Mandanten stehen nur Betreibern zu. Betreiber werden ausdrücklich bestimmt: bei
  Neuinstallationen das vom Installationsprogramm eingerichtete Konto, bei bestehenden Installationen
  legt der Serverbetreiber sie nach dem Update fest. Siehe [Betreiber](docs/operators.md).
- **Datenexport in Schritten**: CSV- und SQL-Exporte großer Datenbestände laufen in kurzen, fortsetzbaren
  Schritten mit Statusanzeige und fortlaufend geschriebener ZIP-Datei (ZIP64). Siehe
  [CSV- und SQL-Export](docs/export-database.md). Exporte lassen sich auch für eine einzelne Tabelle
  erstellen; ein Abbruch kurz vor oder nach der Veröffentlichung kann das fertige Archiv nicht beschädigen
  oder doppelt veröffentlichen.

### Verbesserungen

- Öffentliche Websites verwenden das mitgelieferte Bootstrap 5.3.9 und jQuery 4.1.0 statt Bootstrap 4 und
  jQuery 3 aus einem CDN; Links im Fließtext sind unterstrichen, Standardfarben haben mehr Kontrast
  (Links und Buttons `#0b5ed7`, Fehler `#b02a37`). Das ERP ist unverändert.
- Updateverwaltung: Seite beginnt mit Gesamtstatus und nächster Aktion; Vorbereiten, Prüfen und Freigeben
  aktivieren keine Wartung mehr, erst der gestartete Lauf. Mehr Schritte laufen im Browser (Spalten ohne
  Tabellenkopie, neue leere Tabellen mit Fremdschlüsseln); fehlende Datenbankrechte des Update-Workers
  werden vor der Freigabe genannt. Siehe [M2G](tools/updates/DATABASE.md).
- SMTP-Versand: Die Update-Seite fasst den Stand aller SMTP-Konten zusammen und führt durch die Freigabe
  nach der Umstellung; Passwortfelder zeigen ihren Stand direkt nach dem Speichern.
- Shop: angewandter Steuersatz in der Sprache der Website statt eines festen deutschen Hinweises;
  verständliche Texte bei Zahlung nach Prüfung und noch unbekannten Versandkosten; Warenkorb mit
  Seitentitel und Überschrift; Fehler von Anfrageformularen erscheinen im Formular.
- Bedienung: einheitliche SVG-Schaltflächen und Aktionsleisten, dichtere Tabellen und Listen,
  Brotkrumen im Website-Editor, Hauptmenü auf allen E-Mail-Seiten.
- Datenbank-Updates im Terminal, per Worker und im Hosting-Modus warten auf kurzzeitige Sperren anderer
  Verbindungen (z. B. laufende Sicherung) bis zu 120 Sekunden je Anweisung, im Browser 3 Sekunden. Endet
  die Wartezeit, hat die Anweisung nichts verändert; der Schritt wird mit `lock_wait_timeout` als
  fehlgeschlagen protokolliert und bleibt ohne automatische Wiederholung zur Prüfung gesperrt. Siehe
  [M1](tools/migrations/README.md).
- Posteingang und Verlauf messbar schneller bei großen Postfächern (Indexe statt Tabellenscans).

### Fehlerbehebungen

- Excel-Import: Leere Zellen für Preis, Einkaufspreis und Steuersatz überschreiben die gespeicherten Werte
  bestehender Artikel nicht mehr, fehlende Spalten ändern nichts. Preis und Einkaufspreis werden nur auf
  ausdrückliche Wahl in der Vorschau geleert; der Steuersatz wird nie geleert, 0 gilt als Wert. Spaltennamen
  werden ohne Beachtung der Groß-/Kleinschreibung erkannt; neue Artikel brauchen einen Titel, Artikelnummern
  mit Leerzeichen am Anfang oder Ende werden für neue Artikel abgelehnt. Unveränderte erneute
  Attribut-Importe (CSV/Excel) behalten ihre IDs und schreiben nichts. Der CSV-Import ist unverändert.

- Onlineshop: Der Checkout brach für Besucher ohne Anmeldung mit einem Serverfehler ab (seit 1.1.9).
- Abgelehnte Aufrufe antworten mit 403, 405, 400, 409 bzw. 404 statt als Anwendungsfehler (500), mit
  verständlicher Meldung und einer Protokollzeile ohne Stacktrace.
- Bereiche, deren Datenbank-Update noch aussteht (z. B. Unterlagen, E-Mail, Firmenwissen und
  Medienfreigabe), antworten mit „Dieser Bereich ist erst nach dem ausstehenden Datenbank-Update
  verfügbar.“ (HTTP 503) statt mit einem Anwendungsfehler; Update-Berechtigte erhalten einen Link zur
  Update-Seite. Dabei werden keine Migrationen ausgeführt.
- Datenexport: Große CSV-/SQL-Exporte (z. B. rund 100.000 E-Mail-Nachrichten) brachen an der
  Speichergrenze ab und hinterließen einzelne Tabellendateien ohne ZIP-Datei; der Speicherbedarf hängt
  jetzt nicht mehr von der Datenmenge ab.
- Benutzerverwaltung: vollständiges Speichern, Wechsel des Heimatmandanten und doppelte Benutzernamen.
- Datei- und Medienmanager: Löschen über Papierkorb und Mehrfachauswahl (seit 1.1.8 mit 403 abgewiesen);
  Namen mit `&` oder `'` werden nicht mehr bei jedem Öffnen umbenannt.
- E-Mail: HTML-Nachrichten mit eingebetteten Bildern, Postfächer mit mehr als etwa 9.000 Nachrichten,
  Detailansicht und Anhangsdownload (HTTP 405), lange Empfängerlisten und Emojis in gesendeten Nachrichten.
- Unterlagen: Ordnerimport bei nicht beschreibbarem Speicher zählt und meldet jede Datei korrekt.
- Anmeldung: lange Browserkennungen, ungültige Sitzungscookies und überdeckte Hinweise.

### Sicherheit

- Betreiber und Mandanten-Administratoren getrennt; bisher konnte jeder Administrator jeden Mandanten
  auswählen und die Dateiablage aller Mandanten einsehen. Kein Administrator wird automatisch Betreiber.
- Mandantenhierarchie mit höchstens zwei Ebenen: Mandanten-Administratoren erreichen über einen
  ausgewählten Untermandanten nicht mehr dessen eigene Untermandanten; der Betreiber ordnet Mandanten nur
  bestehenden Hauptmandanten zu (Auswahl nach Name), Schleifen und Zuordnungen zu gelöschten oder fehlenden
  Mandanten lehnt der Server ab. Ältere tiefere Zuordnungen bleiben erhalten, gewähren aber keine
  zusätzlichen Rechte. Siehe [Mandantenhierarchie](docs/operators.md#tenant-hierarchy).
- Anmeldung: serverseitige Begrenzung von Fehlversuchen je Konto und Adresse, gleiche Antwort für unbekannte
  Konten, Login-CSRF-Schutz, sichere Weiterleitung nach der Anmeldung.
- Passwörter: mindestens 15 Zeichen nach NIST SP 800-63B-4 ohne Zusammensetzungsregeln, vollständige Prüfung
  langer Passwörter, Ersatz alter MD5-Hashes, eigenes Administratorpasswort bei der Installation,
  serverseitig bestätigter Wechsel des Standardpassworts „admin“.
- Sitzungen enden auf dem Server (4 h ohne Anfrage, spätestens 12 h; „Eingeloggt bleiben“ 14/30 Tage) und
  nach Passwortänderungen; die Sitzung enthält keine Kontodaten mehr.
- Zugangsdaten: SMTP-, IMAP- und eBay-Zugangsdaten sowie KI-Schlüssel werden nur verschlüsselt mit dem
  Installationsschlüssel gespeichert und an Mandant, Zweck und Server gebunden; Versand nur mit TLS und
  Zertifikatsprüfung; eBay-SFTP nur zu einem bestätigten Serverschlüssel (phpseclib 3.0.59).
- Editor-HTML wird mit einem HTML-Parser und fester Erlaubnisliste bereinigt, gespeicherte Inhalte bei der
  Anzeige erneut abgesichert; Datei- und Ordnernamen erscheinen in Datei- und Medienmanager nur als Text.
- Private Dateibereiche (`files/library`, `files/mail`, `files/documents`, `files/import`) sind in jeder
  Schreibweise gesperrt; angezeigte Dateien behalten ihre Sandbox-Richtlinie.
- Routen nur in kanonischer Schreibweise; Datenexporte enthalten keine Zugangsgeheimnisse; Benutzerkopien
  übernehmen keine Zugangsdaten.
- Website-Adressen: die Adressen der Verwaltung nennt der Betreiber in `configs/site.ini`; Adressänderungen
  werden unter einer Sperre geprüft.
- E-Mail: Postfächer nur im Heimatmandanten des Kontos, Kontowechsel nur mit Nachweis desselben Kontos,
  Werbesperren auch für Einzelkorrespondenz-Grenzfälle, Kampagnenversand nur durch berechtigte
  Verantwortliche.

### Datenbank und Migrationen

38 Migrationen im Übergang `1.1.9-1.2.0` (Katalog und Beschreibungen:
[install/config/migrations/README.md](install/config/migrations/README.md)); `structure.sql` enthält für
Neuinstallationen denselben Endstand. Neuinstallationen registrieren die Referenz `snapshot/1.2.0`
([tools/migrations/snapshots/1.2.0.json](tools/migrations/snapshots/1.2.0.json)): alle Migrationen bis
`1.1.9-1.2.0/038` gelten als in der Installation enthalten, nicht als ausgeführt.

| Migrationen | Inhalt | Datenänderung |
| --- | --- | --- |
| 001–002, 005–007, 009 | IMAP-Abruf, Ordner, Lesestatus, Suchindizes | 007: INBOX erhält die Rolle `inbox` |
| 003–004 | Bindung und Verschlüsselung der SMTP-Passwörter | Umstellung durch das Update in der Wartung |
| 008 | verschlüsselte eBay-Zugangsdaten, bestätigter Serverschlüssel | Umstellung durch das Update in der Wartung |
| 010 | Optionsdaten der Artikel (`itemopt.deliverymode`, `configgroup`, `recommended`, `technicalref`, `includes`, `excludes`, `requires`) | keine |
| 011–014, 016–017 | gemeinsame Bearbeitung, Zuordnungen, E-Mails schreiben | 011: Eingangsgrenze für vollständig abgerufene Ordner |
| 015 | `emailmessage`-Texte als `text` in utf8mb4 (Tabelle wird einmal neu aufgebaut) | Werte unverändert |
| 018–030 | KI-Hinweise, eigener Zugang, Bestandsprüfung, Triage, Verschieben, Wiedervorlage, Antwortvorschläge | 024: vorhandene Ergebnisse übernehmen ihren Zeitpunkt |
| 031–034 | Anhangtexte, Firmenwissen, Unterlagen, Dateipakete, Unterlagen im Entwurf | 032: vorhandenes Firmenwissen behält seine Reichweite |
| 035 | Unterlagen modulneutral (`mailknowledge*` → `library*`), `librarycontent`, `libraryuse` | Umbenennung und Übernahme |
| 036 | `user.operator` (Kopie der Administratorkennung; von der Anwendung nicht gelesen) | Kopie, durch 038 entfernt |
| 037 | `pagedraft`, `pagedraftblock` | keine |
| 038 | ersetzt `user.operator` durch `user.systemoperator` | für jedes Konto 0; Betreiber werden nach dem Update bestimmt |

Optionales konsolidiertes Update `update-1.1.9-1.2.0.sql` (Migrationen 001–038), erzeugt über den
M1-Bundle-Weg und mit SHA-256 veröffentlicht; es wird nur über `tools/migrate.php` angewendet und teilt
die Migrationshistorie der Einzelmigrationen, nie direkt importieren.

### Upgrade-Hinweise

Vollständige Anleitung: [docs/upgrade-1.2.0.md](docs/upgrade-1.2.0.md). Das Wichtigste:

- Vorher sichern: die komplette Datenbank (mit `dewawi_schema_migration` und `dewawi_system_update`),
  `configs/` (u. a. `database.ini`, `mail.ini`, `site.ini`, `update-storage*.json` und
  `mail-credentials.key`), `files/` (ohne `files/import`), `media/` und `templates/`, im Hosting- oder
  Worker-Modus auch das Update-Statusverzeichnis ([Sicherungsumfang](tools/updates/DATABASE.md#backup-scope)).
- Vor dem Start andere Verbindungen mit offenen Transaktionen (Sicherungen, SQL-Konsolen, Auswertungen)
  beenden; hält eine Sperre länger als 120 s an, stoppt der Schritt ohne Änderung und muss geprüft werden.
- Code von Web und Terminal gemeinsam aktualisieren und danach das Datenbank-Update direkt anschließen:
  Bis dahin melden E-Mail, Unterlagen und neue Website-Funktionen, dass ein Datenbank-Update aussteht.
- **Das Upgrade von 1.1.9 auf 1.2.0 braucht das Terminal** (SSH/CLI oder Worker): Ein Plan umfasst immer
  alle offenen Schritte, und mehrere davon (u. a. 001, 002, 024, 032, 034, 035, 036, 038) sind nicht
  browserfähig. Nach der Freigabe den angezeigten Befehl (`tools/update-hosting.php --command=execute`)
  einmal als Benutzer des Webservers ausführen.
- Worker-Updatemodus: Das Datenbankkonto braucht SELECT, INSERT, UPDATE, CREATE, DROP und ALTER auf der
  DEWAWI-Datenbank und global `READ_ONLY ADMIN` (MariaDB 10.5: `SUPER`); DROP ist neu.
- **Betreiber bestimmen**: Nach Migration 038 ist zunächst kein Konto Betreiber; die Wartung bleibt nach
  dem erfolgreichen Update aktiv, bis der Serverbetreiber nach einer Sicherung einmalig die Betreiber unter
  den aktiven Administratoren festlegt:
  `UPDATE user SET systemoperator = 1 WHERE id IN (...) AND admin = 1 AND activated = 1 AND deleted = 0;`
  Die nächste Anfrage beendet die Wartung dann von selbst (siehe [docs/operators.md](docs/operators.md)).
- Mandantenhierarchie: Ältere Zuordnungen über mehr als zwei Ebenen bleiben ohne zusätzliche Rechte
  erhalten; die lesenden Abfragen in [Mandantenhierarchie](docs/operators.md#tenant-hierarchy) finden sie.
- Nach dem Update: SMTP-Konten unter „Freigabe erforderlich“ prüfen, Dateiablage schützen und übernehmen,
  Abruf-Cron jede Minute einplanen, Rechte für Postfächer und Unterlagen vergeben.
- Eigene Website-Themes und Vorlagen auf Bootstrap 5 und jQuery 4 umstellen
  ([Website-Themes](docs/site-themes.md#upgrading-own-themes-and-templates-from-bootstrap-4)); vorhandene
  Weiterleitungen mit der Quelle `_preview` vorher umstellen.
- Hinter einem Reverse Proxy `configs/site.ini` mit den Adressen der Verwaltung anlegen.
- Excel-Import: Wer bisher Preise oder Einkaufspreise durch leere Zellen gelöscht hat, wählt das Leeren jetzt
  ausdrücklich in der Vorschau; leere Steuersatz-Zellen behalten den gespeicherten Wert.

### Bekannte Einschränkungen

- E-Mail: keine Anmeldung per OAuth2 (z. B. Exchange Online), kein POP3/IDLE; kein Ticketsystem; keine
  Vorlagen, Serienbriefe oder zeitversetzter Versand; Nachrichten aus untergeordneten Mandanten werden beim
  Senden blockiert. Weitere Grenzen: [E-Mail-Posteingang](docs/mail-inbox.md).
- KI: nur Anthropic (Claude Haiku 5.5), Tageslimit nach Anzahl statt Kosten, Hinweise nur auf Deutsch;
  Qualität und Kosten sind nur im Betrieb messbar (Tests mit simuliertem Dienst). Rechtsgrundlage,
  Auftragsverarbeitung und Drittlandübermittlung prüft der Betreiber.
- Unterlagen lesen Text nur aus PDF mit Text und Textdateien (optional `pdftotext`); keine Texterkennung.
- Produktauslegung: vorläufige Auslegung auf Planungsdaten. Herstellerkorrekturen für Glykol,
  Mindestaustrittstemperaturen, Pumpenkennlinien, Gesamtmaschinenleistung und Pflichtoptionen je Baureihe
  fehlen noch; Verdichterkennlinien liegen nur in privaten Herstellerarchiven und sind nicht Teil des
  Repositorys. Siehe [offene Herstellerdaten](docs/product-selection.md#open-manufacturer-and-operator-data).
- Websites: keine automatische Domainverifikation, keine Favicon-Verwaltung; die alten Datei- und
  Medienmanager bestehen neben der neuen Medienauswahl weiter.
- Die Anmeldebegrenzung zählt je Installationsverzeichnis; hinter einem Proxy muss der Webserver die
  Client-Adresse setzen. Der Installer ist nicht für schmale Bildschirme ausgelegt.
- Bis nach Migration 038 ein Betreiber bestimmt ist, ist die gesamte Installation in Wartung, auch
  öffentliche Websites, Shops, Cron und `tools/migrate.php` (Antwort „Maintenance unavailable“, 503).
  Installationen ohne M1-Migrationshistorie oder mit von Hand importiertem Schema werden von dieser Sperre
  nicht erfasst; Betreiberrechte bleiben dort trotzdem gesperrt, bis jemand bestimmt ist.
- Große CSV-/SQL-Exporte laufen nur weiter, solange die Exportseite geöffnet ist; nach 24 Stunden ohne
  Fortschritt wird ein Export verworfen. Tabellendateien früherer abgebrochener Exporte werden nicht
  automatisch gelöscht.
- Der SQL-Export ist kein Wiederherstellungsformat; für Sicherungen Datenbanksicherung, `files/`, `media/`
  und `configs/` verwenden.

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
