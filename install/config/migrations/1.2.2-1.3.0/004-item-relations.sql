-- Relations between items of one tenant: `type` is successor, replacement, alternative, accessory or sparepart, read
-- from `itemid` to `relateditemid` (a successor follows on its item). Successor and replacement apply only once
-- confirmed (`approved`, by `approvedby` at `approvedtime`); `validfrom` and `validuntil` limit a relation to a
-- period. Removed relations keep their row with `deleted` = 1. A new table; no data changes.
CREATE TABLE `itemrelation` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `itemid` int(11) NOT NULL,
  `relateditemid` int(11) NOT NULL,
  `type` varchar(20) NOT NULL,
  `approved` tinyint(1) NOT NULL DEFAULT 0,
  `approvedby` int(11) DEFAULT NULL,
  `approvedtime` datetime DEFAULT NULL,
  `validfrom` date DEFAULT NULL,
  `validuntil` date DEFAULT NULL,
  `note` varchar(255) NOT NULL DEFAULT '',
  `ordering` int(11) NOT NULL DEFAULT 0,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_item_related_type` (`clientid`, `itemid`, `relateditemid`, `type`),
  KEY `client_related` (`clientid`, `relateditemid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
