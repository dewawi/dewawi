-- Reply suggestions ("Antwort vorschlagen"). `mailguideline` holds the versions of a tenant's guidelines for suggested
-- replies (its administrator writes them; the newest version applies, an empty text withdraws them). `mailsuggest` holds
-- per message and user the one suggestion that user requested: its tone, the guideline version it was written with, its
-- state and, once done, the suggested text and what the user must still fill in; it is removed with its message. A
-- suggestion is only written into a draft by the user. No rows are created; no data changes.
CREATE TABLE `mailguideline` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `version` int(10) unsigned NOT NULL,
  `text` text NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_version` (`clientid`, `version`),
  CONSTRAINT `mailguideline_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailsuggest` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `mailboxid` int(11) NOT NULL,
  `mailmessageid` int(11) NOT NULL,
  `userid` int(11) NOT NULL,
  `rawsha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `tone` varchar(16) CHARACTER SET ascii NOT NULL,
  `guideline` int(10) unsigned NOT NULL DEFAULT 0,
  `state` varchar(16) CHARACTER SET ascii NOT NULL,
  `generation` int(10) unsigned NOT NULL DEFAULT 1,
  `error` varchar(16) CHARACTER SET ascii DEFAULT NULL,
  `detail` varchar(16) CHARACTER SET ascii DEFAULT NULL,
  `text` text DEFAULT NULL,
  `missing` varchar(400) DEFAULT NULL,
  `draftid` int(11) DEFAULT NULL,
  `model` varchar(64) CHARACTER SET ascii DEFAULT NULL,
  `inputtokens` int(10) unsigned DEFAULT NULL,
  `outputtokens` int(10) unsigned DEFAULT NULL,
  `requested` datetime NOT NULL,
  `started` datetime DEFAULT NULL,
  `finished` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `message_user` (`clientid`, `mailmessageid`, `userid`),
  KEY `due` (`state`, `clientid`, `requested`),
  CONSTRAINT `mailsuggest_message` FOREIGN KEY (`clientid`, `mailmessageid`) REFERENCES `mailmessage` (`clientid`, `id`) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
