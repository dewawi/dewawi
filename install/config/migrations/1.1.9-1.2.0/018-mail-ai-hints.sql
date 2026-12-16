-- AI hints in shared inboxes (off by default): `mailbox.aimode` (off, manual, auto) is set per shared mailbox by its
-- tenant's administrator once the operator has enabled the service for the tenant. `mailai` holds one work item and its
-- result per message (unique per tenant, mailbox and message), bound to the stored source by its checksum; it keeps no
-- copy of the text and no raw model response and is removed with its message. `mailaiusage` counts the calls of a
-- tenant per UTC day for the daily limit. Existing mailboxes stay off; no data changes and no work items are created.
ALTER TABLE `mailbox`
  ADD COLUMN `aimode` varchar(8) CHARACTER SET ascii NOT NULL DEFAULT 'off' AFTER `sentfolderid`;

CREATE TABLE `mailai` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `mailboxid` int(11) NOT NULL,
  `mailmessageid` int(11) NOT NULL,
  `rawsha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `origin` varchar(8) CHARACTER SET ascii NOT NULL,
  `requestedby` int(11) DEFAULT NULL,
  `state` varchar(16) CHARACTER SET ascii NOT NULL,
  `generation` int(10) unsigned NOT NULL DEFAULT 1,
  `attempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `nextattempt` datetime DEFAULT NULL,
  `error` varchar(16) CHARACTER SET ascii DEFAULT NULL,
  `category` varchar(16) CHARACTER SET ascii DEFAULT NULL,
  `priority` varchar(8) CHARACTER SET ascii DEFAULT NULL,
  `reply` varchar(8) CHARACTER SET ascii DEFAULT NULL,
  `summary` varchar(300) DEFAULT NULL,
  `nextstep` varchar(160) DEFAULT NULL,
  `deadline` varchar(160) DEFAULT NULL,
  `truncated` tinyint(1) NOT NULL DEFAULT 0,
  `model` varchar(64) CHARACTER SET ascii DEFAULT NULL,
  `version` smallint(5) unsigned DEFAULT NULL,
  `inputtokens` int(10) unsigned DEFAULT NULL,
  `outputtokens` int(10) unsigned DEFAULT NULL,
  `created` datetime NOT NULL,
  `requested` datetime NOT NULL,
  `started` datetime DEFAULT NULL,
  `finished` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `mailbox_message` (`clientid`, `mailboxid`, `mailmessageid`),
  UNIQUE KEY `client_message` (`clientid`, `mailmessageid`),
  KEY `mailbox_result` (`clientid`, `mailboxid`, `state`, `category`),
  KEY `due` (`state`, `clientid`, `nextattempt`),
  KEY `error_finished` (`error`, `finished`),
  CONSTRAINT `mailai_message` FOREIGN KEY (`clientid`, `mailmessageid`) REFERENCES `mailmessage` (`clientid`, `id`) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailaiusage` (
  `clientid` int(11) NOT NULL,
  `day` date NOT NULL,
  `calls` int(10) unsigned NOT NULL DEFAULT 0,
  `failures` int(10) unsigned NOT NULL DEFAULT 0,
  `inputtokens` int(10) unsigned NOT NULL DEFAULT 0,
  `outputtokens` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`clientid`, `day`),
  CONSTRAINT `mailaiusage_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
