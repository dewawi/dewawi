-- Drafts of CMS pages: changes to a page and its blocks are prepared apart from the published rows and published at once.
-- `pagedraft` holds the drafted page fields and the hash of the published state the draft started from; `pagedraftblock`
-- mirrors `pageblock` for the block editor (parentid refers to pagedraftblock.id, liveid to the published block or 0).
-- The public website never reads these tables. Publishing and discarding remove the draft physically. No data changes.
CREATE TABLE IF NOT EXISTS `pagedraft` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `pageid` int(11) NOT NULL,
  `data` mediumtext NOT NULL,
  `basehash` char(64) NOT NULL,
  `clientid` int(11) NOT NULL,
  `created` datetime DEFAULT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `pageid` (`pageid`),
  KEY `clientid` (`clientid`),
  CONSTRAINT `pagedraft_page` FOREIGN KEY (`pageid`) REFERENCES `page` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `pagedraft_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `pagedraftblock` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `draftid` int(11) NOT NULL,
  `liveid` int(11) NOT NULL DEFAULT 0,
  `parentid` int(11) NOT NULL DEFAULT 0,
  `pageid` int(11) NOT NULL,
  `type` varchar(255) NOT NULL,
  `data` text DEFAULT NULL,
  `ordering` int(11) NOT NULL DEFAULT 0,
  `clientid` int(11) NOT NULL,
  `created` datetime DEFAULT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  `locked` int(11) NOT NULL DEFAULT 0,
  `lockedtime` datetime DEFAULT NULL,
  `activated` tinyint(1) NOT NULL DEFAULT 0,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `draftid` (`draftid`),
  KEY `liveid` (`liveid`),
  KEY `parentid` (`parentid`),
  KEY `pageid` (`pageid`),
  KEY `clientid` (`clientid`),
  CONSTRAINT `pagedraftblock_draft` FOREIGN KEY (`draftid`) REFERENCES `pagedraft` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
