-- Inbound email incremental retrieval: `uidnext` is the UID from which the server can only have added
-- messages since the last complete retrieval (every server copy below it is stored or skipped), `fullsync`
-- the time of the last complete comparison of all server UIDs. Both start empty, so the first run after the
-- update compares completely, as before. No data is changed.
ALTER TABLE `mailfolder`
  ADD COLUMN `uidnext` int(10) unsigned DEFAULT NULL AFTER `uidvalidity`,
  ADD COLUMN `fullsync` datetime DEFAULT NULL AFTER `lastsync`;
