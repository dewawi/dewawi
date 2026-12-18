-- Attachments and company knowledge for reply suggestions. `mailattachmenttext` holds the text a user's explicit check
-- read locally from an attachment (page by page, with its status); it is removed with the attachment. `mailknowledge`
-- groups the versions (`mailknowledgefile`) of a document of the tenant's own knowledge: each version with its release
-- (internal or for customer answers), the separate permission for external AI processing, validity, withdrawal and a
-- revision counted up with every such change; `mailknowledgepassage` holds its text page by page with the item numbers
-- found, `mailknowledgelog` who changed what. `mailaisource` holds a tenant's release of checked attachment text for
-- suggestions (off without a row). `mailsuggest.sources` names the sources a suggestion was requested and written with,
-- `mailsuggest.rights` the newest change of the user's rights on the mailbox at the request, `maildraft.suggestsources`
-- the released sources of the suggestions put into a draft, so it asks for a review when one is withdrawn.
-- New documents stay internal and nothing is released by this update; no rows are created and no data changes.
CREATE TABLE `mailattachmenttext` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `mailattachmentid` int(11) NOT NULL,
  `sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `status` varchar(16) CHARACTER SET ascii NOT NULL,
  `pages` smallint(5) unsigned NOT NULL DEFAULT 0,
  `missing` varchar(255) CHARACTER SET ascii DEFAULT NULL,
  `more` tinyint(1) NOT NULL DEFAULT 0,
  `text` mediumtext DEFAULT NULL,
  `checked` datetime NOT NULL,
  `checkedby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `attachment` (`mailattachmentid`),
  KEY `client` (`clientid`),
  CONSTRAINT `mailattachmenttext_attachment` FOREIGN KEY (`mailattachmentid`) REFERENCES `mailattachment` (`id`) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailknowledge` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `title` varchar(200) NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `client_title` (`clientid`, `title`),
  CONSTRAINT `mailknowledge_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailknowledgefile` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `knowledgeid` int(11) NOT NULL,
  `label` varchar(40) NOT NULL DEFAULT '',
  `language` char(2) CHARACTER SET ascii DEFAULT NULL,
  `validfrom` date DEFAULT NULL,
  `validuntil` date DEFAULT NULL,
  `filename` varchar(255) NOT NULL,
  `contenttype` varchar(129) CHARACTER SET ascii NOT NULL,
  `size` int(10) unsigned NOT NULL,
  `sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `status` varchar(16) CHARACTER SET ascii NOT NULL,
  `pages` smallint(5) unsigned NOT NULL DEFAULT 0,
  `missing` varchar(255) CHARACTER SET ascii DEFAULT NULL,
  `more` tinyint(1) NOT NULL DEFAULT 0,
  `audience` varchar(16) CHARACTER SET ascii NOT NULL DEFAULT 'internal',
  `external` tinyint(1) NOT NULL DEFAULT 0,
  `withdrawn` datetime DEFAULT NULL,
  `revision` int(10) unsigned NOT NULL DEFAULT 1,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  `modified` datetime NOT NULL,
  `modifiedby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_sha256` (`clientid`, `sha256`),
  KEY `knowledge` (`knowledgeid`),
  CONSTRAINT `mailknowledgefile_knowledge` FOREIGN KEY (`knowledgeid`) REFERENCES `mailknowledge` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailknowledgepassage` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `fileid` int(11) NOT NULL,
  `page` smallint(5) unsigned NOT NULL,
  `section` varchar(200) NOT NULL DEFAULT '',
  `text` text NOT NULL,
  `terms` varchar(1000) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `file_page` (`fileid`, `page`),
  KEY `client` (`clientid`),
  CONSTRAINT `mailknowledgepassage_file` FOREIGN KEY (`fileid`) REFERENCES `mailknowledgefile` (`id`) ON DELETE CASCADE ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailknowledgelog` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `fileid` int(11) NOT NULL,
  `action` varchar(24) CHARACTER SET ascii NOT NULL,
  `actor` int(11) NOT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `file` (`clientid`, `fileid`, `id`),
  CONSTRAINT `mailknowledgelog_file` FOREIGN KEY (`fileid`) REFERENCES `mailknowledgefile` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailaisource` (
  `clientid` int(11) NOT NULL,
  `attachments` tinyint(1) NOT NULL DEFAULT 0,
  `revision` int(10) unsigned NOT NULL DEFAULT 0,
  `modified` datetime NOT NULL,
  `modifiedby` int(11) NOT NULL,
  PRIMARY KEY (`clientid`),
  CONSTRAINT `mailaisource_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `mailsuggest`
  ADD COLUMN `sources` text DEFAULT NULL AFTER `basis`,
  ADD COLUMN `rights` int(11) DEFAULT NULL AFTER `sources`;

ALTER TABLE `maildraft`
  ADD COLUMN `suggestsources` text DEFAULT NULL AFTER `targets`;
