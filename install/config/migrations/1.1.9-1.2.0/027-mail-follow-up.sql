-- Open matters decided by people and follow-ups ("Was ist offen?", "Wiedervorlage"). `mailai.duedate` is the day an AI
-- deadline names, read from its words only when they name one day unambiguously relative to the message (tenant time
-- zone); NULL otherwise, and for every existing result. `mailfollow` holds per message the matter as members of its
-- mailbox decided it (userid 0: `need` reply, internal or waiting, `waitingon` customer, supplier or internal, the
-- `deadline` they confirmed or removed when `deadlineset` is 1, a `followup` day) and the private reminders of single
-- members (userid of that member, only a `followup`); an AI check never changes it. `mailfollowlog` records every change of it and of the processing state of a shared
-- mailbox (who, when, what) as fixed codes. Both are removed with their message. No rows are created; no data changes.
ALTER TABLE `mailai`
  ADD COLUMN `duedate` date DEFAULT NULL AFTER `omitted`;

CREATE TABLE `mailfollow` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `mailboxid` int(11) NOT NULL,
  `mailmessageid` int(11) NOT NULL,
  `userid` int(11) NOT NULL DEFAULT 0,
  `need` varchar(16) CHARACTER SET ascii DEFAULT NULL,
  `waitingon` varchar(16) CHARACTER SET ascii DEFAULT NULL,
  `deadlineset` tinyint(1) NOT NULL DEFAULT 0,
  `deadline` date DEFAULT NULL,
  `followup` date DEFAULT NULL,
  `revision` int(10) unsigned NOT NULL DEFAULT 0,
  `changedby` int(11) NOT NULL,
  `changed` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `message_user` (`clientid`, `mailmessageid`, `userid`),
  KEY `mailbox_followup` (`clientid`, `mailboxid`, `followup`),
  CONSTRAINT `mailfollow_message` FOREIGN KEY (`clientid`, `mailmessageid`) REFERENCES `mailmessage` (`clientid`, `id`) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailfollowlog` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `mailboxid` int(11) NOT NULL,
  `mailmessageid` int(11) NOT NULL,
  `userid` int(11) NOT NULL DEFAULT 0,
  `actor` int(11) NOT NULL,
  `action` varchar(16) CHARACTER SET ascii NOT NULL,
  `value` varchar(32) CHARACTER SET ascii DEFAULT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `message_log` (`clientid`, `mailmessageid`, `id`),
  CONSTRAINT `mailfollowlog_message` FOREIGN KEY (`clientid`, `mailmessageid`) REFERENCES `mailmessage` (`clientid`, `id`) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
