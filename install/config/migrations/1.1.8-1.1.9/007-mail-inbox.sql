-- Inbound email foundation: mailboxes, explicit member access, received messages and attachment metadata.
-- Message content is untrusted. Original sources are stored privately outside public routes; no data is imported.
CREATE TABLE `mailbox` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `name` varchar(255) NOT NULL,
  `address` varchar(254) NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  UNIQUE KEY `client_address` (`clientid`, `address`),
  CONSTRAINT `mailbox_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailboxuser` (
  `clientid` int(11) NOT NULL,
  `mailboxid` int(11) NOT NULL,
  `userid` int(11) NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`clientid`, `mailboxid`, `userid`),
  KEY `client_user` (`clientid`, `userid`),
  CONSTRAINT `mailboxuser_mailbox` FOREIGN KEY (`clientid`, `mailboxid`) REFERENCES `mailbox` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailmessage` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `mailboxid` int(11) NOT NULL,
  `sourcekey` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `source` varchar(16) CHARACTER SET ascii NOT NULL,
  `folder` varchar(255) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `uidvalidity` int(10) unsigned DEFAULT NULL,
  `uid` int(10) unsigned DEFAULT NULL,
  `messageid` varchar(512) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `inreplyto` varchar(512) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `threadreferences` text CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `fromname` varchar(255) DEFAULT NULL,
  `fromaddress` varchar(254) DEFAULT NULL,
  `replyto` text DEFAULT NULL,
  `recipients` text DEFAULT NULL,
  `cc` text DEFAULT NULL,
  `subject` text DEFAULT NULL,
  `sentutc` datetime DEFAULT NULL,
  `receivedutc` datetime NOT NULL,
  `bodytext` mediumtext DEFAULT NULL,
  `bodyhtml` mediumtext DEFAULT NULL,
  `attachmentcount` smallint(5) unsigned NOT NULL DEFAULT 0,
  `parsestatus` varchar(16) CHARACTER SET ascii NOT NULL,
  `parseissues` varchar(255) CHARACTER SET ascii DEFAULT NULL,
  `rawpath` varchar(512) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `rawsize` int(10) unsigned NOT NULL,
  `rawsha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  UNIQUE KEY `mailbox_source` (`clientid`, `mailboxid`, `sourcekey`),
  KEY `mailbox_received` (`clientid`, `mailboxid`, `receivedutc`, `id`),
  KEY `mailbox_folder_uid` (`clientid`, `mailboxid`, `folder`, `uidvalidity`, `uid`),
  KEY `mailbox_messageid` (`clientid`, `mailboxid`, `messageid`),
  CONSTRAINT `mailmessage_mailbox` FOREIGN KEY (`clientid`, `mailboxid`) REFERENCES `mailbox` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailattachment` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `mailmessageid` int(11) NOT NULL,
  `ordering` smallint(5) unsigned NOT NULL,
  `filename` varchar(255) NOT NULL,
  `contenttype` varchar(129) CHARACTER SET ascii NOT NULL,
  `disposition` varchar(16) CHARACTER SET ascii NOT NULL,
  `contentid` varchar(255) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `size` int(10) unsigned NOT NULL,
  `sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `message_ordering` (`clientid`, `mailmessageid`, `ordering`),
  CONSTRAINT `mailattachment_message` FOREIGN KEY (`clientid`, `mailmessageid`) REFERENCES `mailmessage` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
