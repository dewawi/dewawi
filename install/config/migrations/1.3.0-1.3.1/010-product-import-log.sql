-- The log of confirmed product imports of a tenant that changed something. `productimportlog` records one import:
-- when and by which account, the SHA-256 and format of the uploaded file (never its name or content), the imported
-- areas, the list modes and the numeric counters of the preview; no values and no messages. `productimportitem`
-- names the items of the file, by id, for the same tenant and entry (composite FK to the log, ON DELETE RESTRICT;
-- no FK to item, which is only soft-deleted). Entries are only added, inside the import transaction, and kept
-- without limit until a retention period is decided. Two new tables; no data changes.
CREATE TABLE `productimportlog` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  `sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `format` varchar(8) CHARACTER SET ascii NOT NULL,
  `areas` varchar(64) CHARACTER SET ascii NOT NULL,
  `modes` varchar(255) CHARACTER SET ascii NOT NULL,
  `counts` text CHARACTER SET ascii NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  KEY `client_created` (`clientid`, `created`),
  CONSTRAINT `productimportlog_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `productimportitem` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `logid` int(11) NOT NULL,
  `itemid` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_log_item` (`clientid`, `logid`, `itemid`),
  KEY `client_item` (`clientid`, `itemid`, `logid`),
  CONSTRAINT `productimportitem_log` FOREIGN KEY (`clientid`, `logid`) REFERENCES `productimportlog` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
