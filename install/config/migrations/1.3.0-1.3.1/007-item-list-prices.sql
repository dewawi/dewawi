-- Manufacturer price lists of a tenant and the list prices taken from them. `pricelist` records one imported list
-- (title, manufacturer, version, price date, currency, price unit, file name and SHA-256 of the file, never the file
-- itself); `state` is active or withdrawn, and a withdrawn list keeps its rows. `itemprice` holds one price of an
-- item of the same tenant (`type` listprice) as stated in the list, net, in its own currency and price unit and
-- never converted, with an optional period; an item has one price of a type per list. Both reference items and
-- lists of the same tenant with ON DELETE RESTRICT: prices are withdrawn, not deleted. Two new tables; no data
-- changes.
CREATE TABLE `pricelist` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `manufacturerid` int(11) DEFAULT NULL,
  `contactid` int(11) DEFAULT NULL,
  `version` varchar(64) DEFAULT NULL,
  `pricedate` date NOT NULL,
  `currency` char(3) NOT NULL,
  `priceunit` int(11) NOT NULL DEFAULT 1,
  `filename` varchar(255) DEFAULT NULL,
  `sha256` char(64) NOT NULL,
  `state` varchar(20) NOT NULL DEFAULT 'active',
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  KEY `client_sha256` (`clientid`, `sha256`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE `itemprice` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `itemid` int(11) NOT NULL,
  `type` varchar(20) NOT NULL,
  `amount` decimal(12,4) NOT NULL,
  `currency` char(3) NOT NULL,
  `priceunit` int(11) NOT NULL DEFAULT 1,
  `validfrom` date DEFAULT NULL,
  `validuntil` date DEFAULT NULL,
  `pricelistid` int(11) DEFAULT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `client_item_type` (`clientid`, `itemid`, `type`, `validfrom`),
  UNIQUE KEY `client_pricelist_item_type` (`clientid`, `pricelistid`, `itemid`, `type`),
  CONSTRAINT `itemprice_item` FOREIGN KEY (`clientid`, `itemid`) REFERENCES `item` (`clientid`, `id`) ON DELETE RESTRICT,
  CONSTRAINT `itemprice_pricelist` FOREIGN KEY (`clientid`, `pricelistid`) REFERENCES `pricelist` (`clientid`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
