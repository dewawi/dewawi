-- Generation and former designations of an item: `item.generation` holds the generation as entered text, NULL when
-- unknown. `itemalias` keeps former or other numbers and names of an item of the same tenant (`type` sku,
-- manufacturersku, gtin or model) with an optional period and source, for search and import matching only; nothing
-- is renumbered or merged. Removed aliases keep their row with `deleted` = 1. Column without position or index and
-- a new table; no data changes.
ALTER TABLE `item` ADD COLUMN `generation` varchar(64) DEFAULT NULL;
CREATE TABLE `itemalias` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `itemid` int(11) NOT NULL,
  `type` varchar(20) NOT NULL,
  `value` varchar(255) NOT NULL,
  `validfrom` date DEFAULT NULL,
  `validuntil` date DEFAULT NULL,
  `source` varchar(255) DEFAULT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `client_item` (`clientid`, `itemid`),
  KEY `client_type_value` (`clientid`, `type`, `value`),
  CONSTRAINT `itemalias_item` FOREIGN KEY (`clientid`, `itemid`) REFERENCES `item` (`clientid`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
