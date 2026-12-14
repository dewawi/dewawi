-- Two-way read state of personal IMAP mailboxes. `serverstate` marks a read state a user explicitly changed that the
-- worker still has to write to the server (`pending`) or that the server refused (`rejected`); `serverrevision`
-- counts these changes, so the confirmation of an older one never clears a newer one, and `serverattempts` bounds
-- the retries. `flagmodseq` and `flagsync` record the last complete comparison of the server's read flags.
-- Existing read states get no pending change: nothing stored before this update is ever written to a server.
ALTER TABLE `mailmessageuser`
  ADD COLUMN `serverstate` varchar(16) CHARACTER SET ascii DEFAULT NULL AFTER `seen`,
  ADD COLUMN `serverrevision` int(10) unsigned NOT NULL DEFAULT 0 AFTER `serverstate`,
  ADD COLUMN `serverattempts` tinyint(3) unsigned NOT NULL DEFAULT 0 AFTER `serverrevision`,
  ADD KEY `client_serverstate` (`clientid`, `serverstate`);
ALTER TABLE `mailfolder`
  ADD COLUMN `flagmodseq` bigint(20) unsigned DEFAULT NULL AFTER `fullsync`,
  ADD COLUMN `flagsync` datetime DEFAULT NULL AFTER `flagmodseq`;
