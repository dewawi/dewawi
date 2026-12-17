-- Moving messages on the mail server (archive, junk, trash, back to the INBOX). `mailboxuser.canmove` is the explicit
-- permission of a member of a shared mailbox to move its messages on the server; it starts withdrawn for every existing
-- member (readers, editors and administrators alike), owners of personal mailboxes decide themselves. `mailmove` records
-- each request of a user: the mailbox, the source and target folder, whether it waits (queued) or ended (done), and for a
-- move back the request it reverses. `mailmoveitem` holds its fixed list of messages with the server location they had
-- (UIDVALIDITY and UID), their outcome (pending, sent, moved, remaining, unclear), the reason and the new location. No
-- rows are created and no data changes.
ALTER TABLE `mailboxuser`
  ADD COLUMN `canmove` tinyint(1) NOT NULL DEFAULT 0 AFTER `cansend`;

CREATE TABLE `mailmove` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `mailboxid` int(11) NOT NULL,
  `userid` int(11) NOT NULL,
  `token` char(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `folder` varchar(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `target` varchar(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `targetrole` varchar(8) CHARACTER SET ascii NOT NULL,
  `restoreof` int(11) DEFAULT NULL,
  `state` varchar(8) CHARACTER SET ascii NOT NULL,
  `total` int(11) NOT NULL DEFAULT 0,
  `created` datetime NOT NULL,
  `finished` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_user_token` (`clientid`, `userid`, `token`),
  KEY `client_mailbox_state` (`clientid`, `mailboxid`, `state`),
  CONSTRAINT `mailmove_mailbox` FOREIGN KEY (`clientid`, `mailboxid`) REFERENCES `mailbox` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailmoveitem` (
  `moveid` int(11) NOT NULL,
  `clientid` int(11) NOT NULL,
  `mailmessageid` int(11) NOT NULL,
  `uidvalidity` int(10) unsigned NOT NULL,
  `uid` int(10) unsigned NOT NULL,
  `state` varchar(10) CHARACTER SET ascii NOT NULL,
  `reason` varchar(16) CHARACTER SET ascii DEFAULT NULL,
  `targetvalidity` int(10) unsigned DEFAULT NULL,
  `targetuid` int(10) unsigned DEFAULT NULL,
  PRIMARY KEY (`moveid`, `mailmessageid`),
  KEY `client_message` (`clientid`, `mailmessageid`),
  CONSTRAINT `mailmoveitem_move` FOREIGN KEY (`moveid`) REFERENCES `mailmove` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `mailmoveitem_message` FOREIGN KEY (`clientid`, `mailmessageid`) REFERENCES `mailmessage` (`clientid`, `id`) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
