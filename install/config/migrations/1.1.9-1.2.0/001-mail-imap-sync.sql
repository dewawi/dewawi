-- Inbound email IMAP sync: setup permission, mailbox connection and sync state, protected credentials,
-- folder progress, skipped sources, additional source identities, per-user read state, search index,
-- mailbox audit log and the installation-wide worker heartbeat. No data is migrated; no secret is stored in plain text.
ALTER TABLE `permission`
  ADD COLUMN `mail` text DEFAULT NULL AFTER `items`;

ALTER TABLE `mailbox`
  ADD COLUMN `type` varchar(16) CHARACTER SET ascii NOT NULL DEFAULT 'shared',
  ADD COLUMN `owneruserid` int(11) DEFAULT NULL,
  ADD COLUMN `imaphost` varchar(253) CHARACTER SET ascii DEFAULT NULL,
  ADD COLUMN `imapport` smallint(5) unsigned DEFAULT NULL,
  ADD COLUMN `imapsecurity` varchar(16) CHARACTER SET ascii DEFAULT NULL,
  ADD COLUMN `imapuser` varchar(255) DEFAULT NULL,
  ADD COLUMN `credentialsource` varchar(16) CHARACTER SET ascii DEFAULT NULL,
  ADD COLUMN `credential` varchar(1024) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  ADD COLUMN `credentialkey` smallint(5) unsigned DEFAULT NULL,
  ADD COLUMN `authfingerprint` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  ADD COLUMN `authorizedby` int(11) DEFAULT NULL,
  ADD COLUMN `authorized` datetime DEFAULT NULL,
  ADD COLUMN `verified` datetime DEFAULT NULL,
  ADD COLUMN `syncenabled` tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN `syncrequested` datetime DEFAULT NULL,
  ADD COLUMN `syncblocked` tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN `syncstatus` varchar(32) CHARACTER SET ascii DEFAULT NULL,
  ADD COLUMN `lastattempt` datetime DEFAULT NULL,
  ADD COLUMN `lastsuccess` datetime DEFAULT NULL,
  ADD COLUMN `nextattempt` datetime DEFAULT NULL,
  ADD COLUMN `failures` smallint(5) unsigned NOT NULL DEFAULT 0,
  ADD COLUMN `modified` datetime DEFAULT NULL,
  ADD COLUMN `modifiedby` int(11) NOT NULL DEFAULT 0,
  ADD KEY `client_owner` (`clientid`, `owneruserid`),
  ADD KEY `sync_due` (`syncenabled`, `deleted`, `nextattempt`);

ALTER TABLE `mailmessage`
  ADD COLUMN `seenatimport` tinyint(1) NOT NULL DEFAULT 0,
  ADD COLUMN `serverremoved` datetime DEFAULT NULL,
  ADD COLUMN `searchtext` mediumtext DEFAULT NULL,
  ADD UNIQUE KEY `mailbox_location` (`clientid`, `mailboxid`, `folder`, `uidvalidity`, `uid`),
  DROP KEY `mailbox_folder_uid`;

ALTER TABLE `mailmessage`
  ADD FULLTEXT KEY `mail_search` (`subject`, `fromname`, `fromaddress`, `recipients`, `cc`, `searchtext`);

CREATE TABLE `mailfolder` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `mailboxid` int(11) NOT NULL,
  `name` varchar(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `uidvalidity` int(10) unsigned DEFAULT NULL,
  `servercount` int(10) unsigned DEFAULT NULL,
  `pendingcount` int(10) unsigned DEFAULT NULL,
  `skippedcount` int(10) unsigned NOT NULL DEFAULT 0,
  `ambiguouscount` int(10) unsigned NOT NULL DEFAULT 0,
  `lastsync` datetime DEFAULT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  UNIQUE KEY `mailbox_name` (`clientid`, `mailboxid`, `name`),
  CONSTRAINT `mailfolder_mailbox` FOREIGN KEY (`clientid`, `mailboxid`) REFERENCES `mailbox` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailskip` (
  `clientid` int(11) NOT NULL,
  `mailfolderid` int(11) NOT NULL,
  `uidvalidity` int(10) unsigned NOT NULL,
  `uid` int(10) unsigned NOT NULL,
  `reason` varchar(32) CHARACTER SET ascii NOT NULL,
  `size` int(10) unsigned DEFAULT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`clientid`, `mailfolderid`, `uidvalidity`, `uid`),
  CONSTRAINT `mailskip_folder` FOREIGN KEY (`clientid`, `mailfolderid`) REFERENCES `mailfolder` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailmessagesource` (
  `clientid` int(11) NOT NULL,
  `mailboxid` int(11) NOT NULL,
  `sourcekey` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `mailmessageid` int(11) NOT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`clientid`, `mailboxid`, `sourcekey`),
  KEY `client_message` (`clientid`, `mailmessageid`),
  CONSTRAINT `mailmessagesource_mailbox` FOREIGN KEY (`clientid`, `mailboxid`) REFERENCES `mailbox` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `mailmessagesource_message` FOREIGN KEY (`clientid`, `mailmessageid`) REFERENCES `mailmessage` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailmessageuser` (
  `clientid` int(11) NOT NULL,
  `mailmessageid` int(11) NOT NULL,
  `userid` int(11) NOT NULL,
  `seen` tinyint(1) NOT NULL,
  `modified` datetime NOT NULL,
  PRIMARY KEY (`clientid`, `mailmessageid`, `userid`),
  KEY `client_user` (`clientid`, `userid`),
  CONSTRAINT `mailmessageuser_message` FOREIGN KEY (`clientid`, `mailmessageid`) REFERENCES `mailmessage` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailboxlog` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `mailboxid` int(11) NOT NULL,
  `action` varchar(32) CHARACTER SET ascii NOT NULL,
  `userid` int(11) DEFAULT NULL,
  `actor` int(11) NOT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `mailbox_created` (`clientid`, `mailboxid`, `created`),
  CONSTRAINT `mailboxlog_mailbox` FOREIGN KEY (`clientid`, `mailboxid`) REFERENCES `mailbox` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailworker` (
  `id` tinyint(3) unsigned NOT NULL,
  `started` datetime NOT NULL,
  `finished` datetime DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
