# Upgrade auf DEWAWI 1.3.2

Diese Anleitung führt eine bestehende Installation von **1.3.1** auf **1.3.2**. 1.3.2 ist ein Sicherheitsrelease ohne
Datenbankschritt. Installationen mit **1.3.0** oder älter folgen zuerst [upgrade-1.3.1.md](upgrade-1.3.1.md) und
spielen dabei gleich die Dateien von 1.3.2 ein. Änderungen im Einzelnen: [CHANGELOG](../CHANGELOG.md).

## 1. Sofortschutz bis zum Update

Wer nicht sofort aktualisiert, schaltet die E-Mail-KI bis dahin aus: als Betreiber mit `enabled = 0` im Abschnitt
`[ai]` von `configs/mail.ini`, als Administrator eines Unternehmens unter *Künstliche Intelligenz* (*KI-Hinweise für
dieses Unternehmen einschalten* abwählen) oder mit KI-Modus *Aus* je Postfach. Kennwörter und Wiederherstellungscodes,
die per E-Mail einschließlich Anlagen in ein Postfach mit eingeschalteter E-Mail-KI kamen oder in den Firmenunterlagen
der E-Mail-KI stehen und noch gelten, etwa für Portale oder WLAN, sollten geändert beziehungsweise neu erzeugt werden;
Einmalcodes verfallen in der Regel von selbst (siehe
[Release-Notizen](release-1.3.2.md#security-correction)).

## 2. Voraussetzungen

Unverändert wie für 1.3.1: PHP 8.2 oder neuer (64 Bit), MariaDB 10.5, 10.6, 10.11 oder 11.4, Composer 2.

## 3. Dateien aktualisieren

1. Sicherung von Datenbank und Dateien anlegen, wie gewohnt.
2. Das Quellcodearchiv des Tags `1.3.2` entpacken und die Programmdateien ersetzen; eigene `configs/`, `files/` und
   `media/` behalten, die `.htaccess` mit hochladen.
3. Im Programmverzeichnis ausführen:

   ```sh
   composer install --no-dev
   ```

## 4. Datenbank

Kein Datenbank-Update. Die Update-Seite zeigt die Datenbank als aktuell; es beginnt keine Wartung. Maßgeblich ist
allein die Migrationshistorie in `dewawi_schema_migration`, nicht das Versionslabel.

## 5. Prüfen

Unten in der Anwendung steht *Version 1.3.2*. Wer die E-Mail-KI für den Übergang ausgeschaltet hatte, schaltet sie
wieder ein.
