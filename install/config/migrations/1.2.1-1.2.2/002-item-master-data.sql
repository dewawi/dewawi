-- Product master data independent of manufacturers and suppliers: `brand` holds the public brands of a tenant,
-- `item.brandid` assigns one (optional, never derived from the manufacturer), `item.seriesid` a product series kept as
-- a `category` of type 'series'. `item.lifecycle` is the product status (active, in_development, phasing_out,
-- discontinued, archived) and `item.discontinuedate` its planned or actual end date; `itemlifecyclelog` records every
-- status change. All existing items start as 'active' without brand, series or date, so public visibility, documents
-- and stock stay unchanged; 'active' is a technical default, not a confirmation that a product is still made.
CREATE TABLE `brand` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `name` varchar(255) NOT NULL,
  `clientid` int(11) NOT NULL,
  `created` datetime DEFAULT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  `locked` int(11) NOT NULL DEFAULT 0,
  `lockedtime` datetime DEFAULT NULL,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `client_name` (`clientid`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `itemlifecyclelog` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `itemid` int(11) NOT NULL,
  `previous` varchar(20) NOT NULL,
  `lifecycle` varchar(20) NOT NULL,
  `source` varchar(10) NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `client_item` (`clientid`, `itemid`, `id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `item` ADD `lifecycle` varchar(20) NOT NULL DEFAULT 'active', ADD `discontinuedate` date DEFAULT NULL,
  ADD `brandid` int(11) DEFAULT NULL, ADD `seriesid` int(11) DEFAULT NULL;
