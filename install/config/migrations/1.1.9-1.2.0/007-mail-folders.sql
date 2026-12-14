-- Inbound email folder structure: every folder the server lists is recorded with its exact server name, path
-- separator (`pathdelimiter`), standard role (`role`, `specialuse` when the server declared it), selectability and
-- subscription. `syncenabled` is NULL for the automatic default (personal: INBOX, sent, archive and subscribed
-- regular folders; shared: INBOX only), 1 when the owner requested or an administrator released the folder, 0 when
-- it was switched off. `syncrequested`, `syncstatus`, `nextattempt` and `failures` schedule each folder separately;
-- `serverremoved` marks a folder the server no longer has. `mailbox.foldersync` is the last complete folder list
-- and `folderpending` the messages of further folders still to be imported. Existing INBOX rows keep their progress
-- and get the inbox role; no message, read state or pending read state change is altered.
ALTER TABLE `mailfolder`
  ADD COLUMN `pathdelimiter` varchar(1) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `name`,
  ADD COLUMN `role` varchar(16) CHARACTER SET ascii DEFAULT NULL AFTER `pathdelimiter`,
  ADD COLUMN `specialuse` tinyint(1) NOT NULL DEFAULT 0 AFTER `role`,
  ADD COLUMN `selectable` tinyint(1) NOT NULL DEFAULT 1 AFTER `specialuse`,
  ADD COLUMN `subscribed` tinyint(1) NOT NULL DEFAULT 1 AFTER `selectable`,
  ADD COLUMN `syncenabled` tinyint(1) DEFAULT NULL AFTER `subscribed`,
  ADD COLUMN `syncrequested` datetime DEFAULT NULL AFTER `syncenabled`,
  ADD COLUMN `syncstatus` varchar(32) CHARACTER SET ascii DEFAULT NULL AFTER `syncrequested`,
  ADD COLUMN `nextattempt` datetime DEFAULT NULL AFTER `syncstatus`,
  ADD COLUMN `failures` smallint(5) unsigned NOT NULL DEFAULT 0 AFTER `nextattempt`,
  ADD COLUMN `serverremoved` datetime DEFAULT NULL AFTER `flagsync`;
ALTER TABLE `mailbox`
  ADD COLUMN `foldersync` datetime DEFAULT NULL AFTER `lastsuccess`,
  ADD COLUMN `folderpending` int(10) unsigned NOT NULL DEFAULT 0 AFTER `foldersync`;
UPDATE `mailfolder` SET `role` = 'inbox' WHERE `name` = 'INBOX';
