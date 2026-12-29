# Prüfabfrage: Merkmalsimporte mit verlorenen Angaben (VM-124)

In 1.3.1 und 1.3.2 konnte ein Merkmalsimport im Modus *Ersetzen* oder *Leeren* mit mehreren Artikeln bei späteren
Artikeln der Datei die gespeicherten Angaben der Merkmale verlieren, für die die Datei keine Spalte hatte
(Sichtbarkeitsstufe, Schlüssel, Instanz, Datentyp, Einheit, Bezugsbedingung). Der bisherige Wert steht danach mit allen
Angaben als gelöschter Verlauf (`itematr.deleted = 1`) neben dem neu geschriebenen ohne sie. 1.3.3 behebt den Fehler,
korrigiert bereits geschriebene Werte aber nicht.

Die Abfrage unten listet Kandidaten dafür. Sie liest nur und ändert nichts.

- Nur mit einem reinen Lesekonto der Datenbank ausführen, am besten auf einer Kopie.
- `0` in der ersten Zeile nach `FROM` durch die Mandanten-ID (`client.id`) ersetzen. Jede Verknüpfung ist an diesen
  Mandanten gebunden; Zeilen anderer Mandanten erscheinen nicht.
- Das Ergebnis nennt Kandidaten, keinen Beweis. Spätere Änderungen von Hand können einen Fall verdecken oder einen
  Treffer erzeugen, der keiner ist; Importe ohne Änderung stehen nicht im Protokoll. Die Abfrage sucht neue Werte, die
  bis zu einer Stunde vor dem Protokolleintrag ihres Imports geschrieben wurden.
- Nichts wird repariert. Was mit Treffern geschieht, wird gesondert entschieden.

Je Treffer: Import (`import_id`, `import_time`, `mode`), Artikel (`item_id`, `sku`), der neue und der gelöschte Wert
(`new_id`, `old_id`), der Titel und je Angabe, ob der gelöschte Wert sie hatte und der neue nicht (`lost_*` = 1).
Werte und Beschreibungen werden nicht ausgegeben.

```sql
SELECT l.id AS import_id, l.created AS import_time, JSON_UNQUOTE(JSON_EXTRACT(l.modes, '$.attributes')) AS mode,
  i.id AS item_id, i.sku, n.id AS new_id, o.id AS old_id, n.title,
  (o.visibility IS NOT NULL AND n.visibility IS NULL) AS lost_visibility,
  (o.attrkey IS NOT NULL AND n.attrkey IS NULL) AS lost_attrkey,
  (o.instancekey IS NOT NULL AND n.instancekey IS NULL) AS lost_instancekey,
  (o.datatype IS NOT NULL AND n.datatype IS NULL) AS lost_datatype,
  (o.unitcode IS NOT NULL AND n.unitcode IS NULL) AS lost_unitcode,
  (o.conditionid IS NOT NULL AND n.conditionid IS NULL) AS lost_conditionid
FROM (SELECT 0 AS clientid) p
JOIN productimportlog l ON l.clientid = p.clientid
JOIN productimportitem x ON x.clientid = p.clientid AND x.logid = l.id
JOIN item i ON i.clientid = p.clientid AND i.id = x.itemid
JOIN itematr n ON n.clientid = p.clientid AND n.parentid = x.itemid AND n.deleted = 0
LEFT JOIN itematrset ns ON ns.clientid = p.clientid AND ns.id = n.atrsetid
JOIN itematr o ON o.clientid = p.clientid AND o.parentid = x.itemid AND o.deleted = 1 AND o.id < n.id AND o.title = n.title
LEFT JOIN itematrset os ON os.clientid = p.clientid AND os.id = o.atrsetid
WHERE l.created >= '2026-12-26' AND FIND_IN_SET('attribute', l.areas)
  AND JSON_UNQUOTE(JSON_EXTRACT(l.modes, '$.attributes')) IN ('replace', 'clear')
  AND n.created BETWEEN l.created - INTERVAL 1 HOUR AND l.created
  AND COALESCE(os.title, '') = COALESCE(ns.title, '')
  AND ((o.visibility IS NOT NULL AND n.visibility IS NULL) OR (o.attrkey IS NOT NULL AND n.attrkey IS NULL)
    OR (o.instancekey IS NOT NULL AND n.instancekey IS NULL) OR (o.datatype IS NOT NULL AND n.datatype IS NULL)
    OR (o.unitcode IS NOT NULL AND n.unitcode IS NULL) OR (o.conditionid IS NOT NULL AND n.conditionid IS NULL))
ORDER BY l.id, i.id, n.id, o.id;
```
