-- Shared processing of inbound email in shared mailboxes. `mailmessage.workstate` is the common state of a message (NULL:
-- none, as for every message stored before; open, progress, done), `workuserid` the employee responsible, `workby` and
-- `workchanged` the last change and `workrevision` its counter, with which an outdated view cannot overwrite a newer
-- change. `mailboxuser.canwork` allows a member to change it; existing memberships keep reading only.
-- `mailfolder.arrivaluid` and `arrivalsince` mark from where (UID) and since when copies of a folder count as new
-- arrivals: only those become open requests. Folders already retrieved completely get their current boundary, so
-- neither stored messages nor the next import become requests and messages arriving after the update do.
ALTER TABLE `mailmessage`
  ADD COLUMN `workstate` varchar(16) CHARACTER SET ascii DEFAULT NULL AFTER `serverremoved`,
  ADD COLUMN `workuserid` int(11) DEFAULT NULL AFTER `workstate`,
  ADD COLUMN `workby` int(11) DEFAULT NULL AFTER `workuserid`,
  ADD COLUMN `workchanged` datetime DEFAULT NULL AFTER `workby`,
  ADD COLUMN `workrevision` int(10) unsigned NOT NULL DEFAULT 0 AFTER `workchanged`,
  ADD KEY `mailbox_work` (`clientid`, `mailboxid`, `workstate`, `workuserid`);
ALTER TABLE `mailboxuser`
  ADD COLUMN `canwork` tinyint(1) NOT NULL DEFAULT 0 AFTER `userid`;
ALTER TABLE `mailfolder`
  ADD COLUMN `arrivaluid` int(10) unsigned DEFAULT NULL AFTER `uidnext`,
  ADD COLUMN `arrivalsince` datetime DEFAULT NULL AFTER `arrivaluid`;
UPDATE `mailfolder` SET `arrivaluid` = `uidnext`, `arrivalsince` = `lastsync`
  WHERE `uidnext` IS NOT NULL AND `fullsync` IS NOT NULL AND `pendingcount` = 0 AND `serverremoved` IS NULL;
