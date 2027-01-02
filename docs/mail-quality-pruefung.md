# Echte KI-Prüfung der E-Mail-Sortierung – Anleitung

Diese Anleitung führt Schritt für Schritt durch die kostenpflichtige Prüfung mit der echten KI. Sie läuft **nur in Ihrer
abgeschotteten Testinstallation** und **nur mit künstlichen Nachrichten**. DEWAWI legt dafür einen eigenen künstlichen
Mandanten an. Ihre echten Mandanten, Postfächer und Daten bleiben unberührt. Es wird nichts versendet und kein Postfach
abgerufen.

Insgesamt sind **höchstens 120 KI-Aufrufe** freigegeben, Wiederholungen eingeschlossen. Die Anleitung bleibt darunter.

## Was geprüft wird und wie viele Aufrufe es kostet

| Teil | Nachrichten | Aufrufe | Wann |
|---|---|---|---|
| Runde 1, Kalibrierung | 30 | 30 | jetzt, vor den Korrekturen |
| Runde 1, Rückhalt (zurückgehalten) | 20 | 20 | zusammen mit der Kalibrierung |
| Runde 2, dieselben 50 Nachrichten | 50 | 50 | nur nach einer Änderung der KI-Anweisungen, frühestens am nächsten Tag |
| Wiederholung ohne KI | 50 | 0 | nach Korrekturen, so oft KO es braucht |
| Reserve | – | bis 20 | nur wenn eine Runde unvollständig blieb |
| **Summe** | | **höchstens 120** | |

- **Kalibrierung:** Von diesen 30 Nachrichten sieht die Entwicklung jedes Ergebnis einzeln und sucht daran die Ursachen
  von Fehlern.
- **Rückhalt:** Von diesen 20 Nachrichten enthalten die Ergebnisdateien bis zur letzten Runde nur Summen, keine
  Einzelergebnisse. So wird nichts auf sie zugeschnitten, und die letzte Auswertung zeigt ehrlich, ob die Korrekturen auch
  bei unbekannten Nachrichten helfen.
- **Tageslimit:** Eine Runde braucht 50 Aufrufe. Das ist genau das voreingestellte Tageslimit von 50. Sie müssen es also
  **nicht erhöhen**: Runde 1 an einem Tag, Runde 2 an einem späteren Tag. Das Limit gilt je UTC-Tag und beginnt um 00:00
  UTC neu (im Winter 01:00 Uhr deutscher Zeit).

**Was die Auswertung bewertet.** Jede Nachricht wird gegen ihre vorab festgelegte richtige Einordnung verglichen, getrennt
nach Stufen: die Antwort der KI, wie sie ankam; was DEWAWI davon nach seiner Prüfung speichert (Kategorie, Dringlichkeit,
Antwortbedarf, Art der Antwort, Frist, Eignung für eine vorbereitete Antwort); der Tag, den DEWAWI aus einer Frist liest;
und was der Posteingang zeigt (Gruppe, *Zuerst bearbeiten*, Dringlichkeit, Frist, Aufräumgruppe, Platz). So ist zu sehen,
ob ein Fehler von der KI kommt oder von DEWAWI. Bei den 30 Nachrichten der Kalibrierung werden außerdem Zusammenfassung
und nächster Schritt an festen Merkmalen gemessen, die vor dem ersten Aufruf festgelegt wurden. Bei allen Nachrichten
wird gezählt, ob die KI eine Zahl oder einen Tag nennt, der in der Nachricht nicht steht. Schwere Fehler (zum Beispiel
eine übersehene Anfrage oder Frist, Geschäftspost als Werbung, eine falsche Aussage) werden gesondert ausgewiesen. Eine
einzige Gesamtquote gibt es nicht.

## Vorbereitung (einmalig)

Sie brauchen eine Konsole (SSH) auf dem Server der Testinstallation und den Browser. Alle Befehle werden im
Installationsordner von DEWAWI ausgeführt (dem Ordner, in dem `index.php` liegt).

1. Spielen Sie in die Testinstallation den integrierten Stand ein, der Ihnen mit dieser Anleitung für die Prüfung
   bereitgestellt wurde (Commit und Prüfsumme stehen in der Mitteilung dazu). Er muss Commit `3dc08245` oder einen
   späteren enthalten: Erst ab dort misst die Auswertung auch die Frist, die der Posteingang anzeigt, und bewertet
   Zusammenfassung und nächsten Schritt. Die Auswertung in Schritt 7 nennt den Stand als „Stand: Version / Prüfsumme“.
   Stimmt die Prüfsumme nicht mit der mitgeteilten überein, senden Sie die Ausgabe an KO, bevor Sie weitermachen. Für
   diesen Stand ist **kein Datenbank-Update** nötig. Die Befehle schreiben nur in den Ordner `logs` der Installation.
   Bei Apache sperrt die mitgelieferte `.htaccess` ihn für den Browser. Läuft die Testinstallation mit einem anderen
   Webserver, muss dort der Ordner `logs` ebenso gesperrt sein.
2. Legen Sie den künstlichen Mandanten mit seinen Nachrichten an:

   ```
   php tests/mail/quality/real.php --mode=prepare --round=1
   ```

   Die Ausgabe nennt die **Bezugszeit aller Runden**, den **Anmeldenamen** `ki-pruefung` und ein **einmaliges Passwort**
   für diesen künstlichen Mandanten.
   Notieren Sie es. Es wird nicht noch einmal angezeigt. Gibt es den Mandanten schon, bricht der Befehl ab und ändert
   nichts.
3. Melden Sie sich im Browser ab und mit `ki-pruefung` und diesem Passwort wieder an.
4. Öffnen Sie **Einstellungen › Unternehmen und Benutzer › Künstliche Intelligenz**. Tragen Sie dort denselben
   API-Schlüssel ein, den Sie in der Testinstallation schon verwenden, schalten Sie die KI-Prüfung ein und speichern Sie.
   Lassen Sie das **Tageslimit bei 50** und **„Antworten automatisch vorbereiten“ ausgeschaltet** (so ist es
   voreingestellt): Vorbereitete Antworten kämen zu den Aufrufen hinzu, ohne dass die Prüfung sie mitzählt.
   „Verbindung testen“ ist nicht nötig. Der Schlüssel wird verschlüsselt gespeichert und nie angezeigt. Er gehört nur
   diesem künstlichen Mandanten.

## Runde 1 (vor den Korrekturen)

5. Zeigen Sie an, was geprüft würde. Dieser Befehl kostet nichts:

   ```
   php tests/mail/quality/real.php --mode=plan --round=1
   ```

   Die Ausgabe sieht so aus:

   ```
   Runde 1: 50 Nachrichten (30 Kalibrierung, 20 Rückhalt), davon ungeprüft: 50
   Zugang aktiv: ja
   Tageslimit: 50, heute verbraucht: 0, frei heute: 50
   Geplante KI-Aufrufe: 50
   KI-Aufrufe bisher (alle Runden): 0
   ```

   **Weiter nur, wenn dort „Zugang aktiv: ja“ steht, „frei heute“ mindestens so groß ist wie „Geplante KI-Aufrufe“ und
   „bisher“ plus „geplant“ höchstens 120 ergibt.** Sonst nichts starten und KO die Ausgabe schicken.
6. Starten Sie die Prüfung. **Nur dieser Befehl ruft die KI auf:**

   ```
   php tests/mail/quality/real.php --mode=check --round=1
   ```

   Der Befehl zeigt zuerst dieselben Zeilen wie Schritt 5 und prüft dann jede noch nie geprüfte Nachricht genau einmal
   über den normalen Weg von DEWAWI, mit Tageslimit, Pausen und Betreiberstopp wie im Alltag. Die Ausgabe zählt, wie viele
   Nachrichten fertig, fehlgeschlagen, unklar oder offen sind. Sie zeigt nie Inhalte und nie den Schlüssel. Der Befehl hört
   von selbst auf, wenn das Tageslimit erreicht ist oder der Anbieter einen vorübergehenden Fehler meldet, und sagt dann,
   warum („Angehalten: …“). Beispiel:

   ```
   Runde 1: geprüft 50 von 50 (fertig 49, fehlgeschlagen 0, unklar 1, offen 0)
   KI-Aufrufe dieser Runde: 50, Eingabe-Tokens: 61234, Ausgabe-Tokens: 9876
   ```

   Steht am Ende der ersten Zeile „nicht an die KI gegeben: …“, hat DEWAWI diese Nachrichten wie im Alltag gar nicht erst
   gesendet, weil es sie nicht lesen kann. Sie kosten nichts.

   Jede Antwort der KI speichert der Befehl zusätzlich unverändert in `logs/mail-quality-rohantworten.jsonl`. Diese Datei
   bleibt bei Ihnen. Sie wird für die Auswertung und die kostenlose Wiederholung gebraucht, nicht an KO geschickt und
   enthält keinen Schlüssel.
7. Werten Sie aus. Dieser Befehl kostet nichts und liest nur:

   ```
   php tests/mail/quality/real.php --mode=evaluate --round=1
   ```

   Er schreibt die Datei `logs/mail-quality-runde-1.json` (der Ordner `logs` ist vom Web aus gesperrt) und nennt Aufrufe
   und Tokens der Runde. Beispiel:

   ```
   Ergebnis: logs/mail-quality-runde-1.json
   Runde 1: 50 Nachrichten, KI-Aufrufe 50, Eingabe-Tokens 61234, Ausgabe-Tokens 9876
   Bezugszeit: 2027-01-02T09:15:00+00:00, Stand: 1.3.3 / 3f0c9a1b2d4e5f60
   ```
8. Geben Sie die Datei an KO zurück: Laden Sie sie in der KO-Sitzung hoch oder fügen Sie ihren Inhalt dort ein. Sie
   enthält nur die künstlichen Nachrichten und ihre Bewertungen je Stufe, die Zahl der Aufrufe, die Tokens, die
   Bezugszeit und den Stand des Programms. Sie enthält weder den Schlüssel noch andere Daten der Installation. Vom
   Rückhalt enthält sie nur Summen.

## Aufrufe und Tokens selbst ansehen

- Angemeldet als `ki-pruefung`: **Einstellungen › Unternehmen und Benutzer › Künstliche Intelligenz** zeigt die
  Aufrufe, Fehlschläge, Eingabe-Tokens und Ausgabe-Tokens von heute und des Monats.
- Die Ausgabe von `--mode=plan` nennt die Aufrufe von heute und aller Runden, `--mode=evaluate` die Aufrufe und Tokens der
  Runde, jeweils nur für den künstlichen Mandanten.
- Die Kosten rechnet Anthropic über Ihr Konto ab. Dort sehen Sie die Tokens ebenfalls.

## Nach den Korrekturen: kostenlose Wiederholung, nur wenn nötig Runde 2

KO sagt Ihnen, wann der korrigierte Stand in der Testinstallation ist und welcher der beiden Wege nötig ist.

**Kostenlose Wiederholung (ohne KI).** Betreffen die Korrekturen nur, was DEWAWI selbst aus einer KI-Antwort macht
(Fristen, Reihenfolge, Anzeige), braucht es keine neuen KI-Aufrufe. Die gespeicherten Antworten der Runde 1 laufen dann
durch den neuen Stand:

9. ```
   php tests/mail/quality/real.php --mode=replay --round=1
   ```

   Der Befehl ruft die KI nicht auf, kostet nichts und lässt die Ergebnisse der Runde 1 unverändert. Er legt die Nachrichten
   in einem eigenen Postfach neu an und schreibt `logs/mail-quality-runde-1-wiederholung-1.json` (bei jeder weiteren
   Wiederholung die nächste Nummer). Beispiel:

   ```
   Ergebnis: logs/mail-quality-runde-1-wiederholung-1.json
   Runde 1 (Wiederholung 1 ohne KI): 50 Nachrichten, KI-Aufrufe 0, Eingabe-Tokens 0, Ausgabe-Tokens 0
   Bezugszeit: 2027-01-02T09:15:00+00:00, Stand: 1.3.3 / 3f0c9a1b2d4e5f60
   ```

   Geben Sie die Datei wie in Schritt 8 an KO zurück.

**Runde 2 (mit KI).** Nur nötig, wenn KO die Anweisungen an die KI oder das, was die KI von einer Nachricht erhält,
geändert hat. Sonst genügt die Wiederholung.

10. Legen Sie dieselben 50 Nachrichten neu an, in einem neuen Postfach desselben künstlichen Mandanten. Der gespeicherte
    Schlüssel bleibt, nichts muss neu eingetragen werden:

    ```
    php tests/mail/quality/real.php --mode=prepare --round=2
    ```

11. Dann wie in Runde 1, frühestens am nächsten UTC-Tag (wegen des Tageslimits):

    ```
    php tests/mail/quality/real.php --mode=plan --round=2
    php tests/mail/quality/real.php --mode=check --round=2
    php tests/mail/quality/real.php --mode=evaluate --round=2
    ```

12. Geben Sie `logs/mail-quality-runde-2.json` wie in Schritt 8 an KO zurück. Erst wenn KO Ihnen sagt, dass dies die
    letzte Runde ist, werten Sie zusätzlich mit `--final` aus:

    ```
    php tests/mail/quality/real.php --mode=evaluate --round=2 --final
    ```

    Nur diese Datei enthält auch die Einzelergebnisse des Rückhalts.

**Bezugszeit.** Alle Runden und Wiederholungen beziehen sich auf denselben Zeitpunkt: den der Vorbereitung von Runde 1
(Schritt 2 zeigt ihn als „Bezugszeit aller Runden“). Die Nachrichten tragen in jeder Runde dieselben Daten, und Fristen,
Überfälligkeit und Dringlichkeit werden auf diesen Zeitpunkt bezogen. Dass Runde 2 an einem späteren Tag läuft, ändert
also kein Ergebnis. Nur die Prüfung selbst: Ihre Anmeldung als `ki-pruefung` im Browser zeigt immer den heutigen Tag.

## Reserve (nur bei Bedarf)

Die Reserve ist nur für den Fall gedacht, dass eine Runde nicht vollständig geprüft wurde, zum Beispiel weil das
Tageslimit erreicht war oder der Anbieter kurz nicht erreichbar war. `--mode=plan` zeigt dann, wie viele Nachrichten noch
ungeprüft sind. Ein erneutes `--mode=check`, am besten am nächsten Tag, prüft nur diese. Bitte nutzen Sie die Reserve nur
nach Rücksprache mit KO und achten Sie auf „KI-Aufrufe bisher“.

- Nach einem vorübergehenden Fehler des Anbieters pausiert DEWAWI die KI-Prüfung des Mandanten wie im Alltag für einige
  Minuten („Angehalten: Dienst pausiert oder ausgelastet“). Warten Sie eine Viertelstunde und starten Sie `--mode=check`
  dann noch einmal.
- Eine Nachricht, bei der der Anbieter einen vorübergehenden Fehler meldete, wiederholt nur der Zeitplan von DEWAWI
  (falls er in der Testinstallation eingerichtet ist), wie im Alltag innerhalb des Tageslimits und höchstens dreimal.
  Diese Wiederholungen zählen in „KI-Aufrufe bisher“ mit.
- Nachrichten, deren Prüfung unklar endete, wiederholt DEWAWI nie von selbst, weil sie vielleicht schon berechnet wurden.
  Sie bleiben in der Auswertung als „unklar“ stehen.

## Danach aufräumen

Nichts wird automatisch gelöscht. Wenn KO die Prüfung abgeschlossen hat:

13. Angemeldet als `ki-pruefung`: In **Einstellungen › Unternehmen und Benutzer › Künstliche Intelligenz** den
    Schlüssel entfernen und die KI-Prüfung ausschalten.
14. Angemeldet mit Ihrem Betreiberkonto: Unter **Einstellungen › Unternehmen und Benutzer › Mandanten** den Mandanten
    „Qualität KI-Prüfung (künstlich)“ löschen.
    Lehnt DEWAWI das ab, weil er noch Benutzer und Postfächer hat, lassen Sie ihn ungenutzt liegen, deaktivieren aber
    unter **Einstellungen › Unternehmen und Benutzer › Benutzer** den Benutzer `ki-pruefung` (oder ändern Sie sein
    Passwort). Ohne Schlüssel und mit ausgeschalteter KI bewirkt der Mandant nichts und berührt keinen anderen.
15. Löschen Sie die Dateien `logs/mail-quality-*` (die Ergebnisdateien und die Datei der Rohantworten), sobald KO die
    Ergebnisse hat.

## Was nie passiert

- Es wird kein echter Mandant, kein echtes Postfach und keine echte Nachricht gelesen oder geprüft.
- Kein Befehl liest oder zeigt den Schlüssel. Er wird nur auf dem normalen Weg von DEWAWI zum Prüfen verwendet.
- Kein Befehl erhöht das Tageslimit oder umgeht es. Die Wiederholung ruft die KI überhaupt nicht auf.
- Es wird nichts versendet, kein Postfach abgerufen und nichts automatisch gelöscht. Wiederholt wird nur, was DEWAWI auch im
  Alltag wiederholt (siehe Reserve).
