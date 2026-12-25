-- Suppliers of an item and supplier terms of a tenant (the owner of the items). `itemsupplier` names a supplier (a contact
-- of the owner's contact client, checked by the application) for an item of the same tenant, with its order number,
-- an optional purchase price (net, in its currency, per unit of the item), minimum order quantity, delivery days, period
-- and note; `isdefault` marks the usual supplier, at most one per item (kept by the application). item.cost stays the
-- own purchase price and is never written from here. `supplierterms` holds a condition of a supplier, optionally
-- limited to a manufacturer, brand or category of the tenant: `type` discount (`value` a percentage 0-100 off the
-- manufacturer list price) or net (`value` an amount in `currency`), with an optional period. Removed rows keep
-- `deleted` = 1. Two new tables; no data changes.
CREATE TABLE `itemsupplier` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `itemid` int(11) NOT NULL,
  `contactid` int(11) NOT NULL,
  `suppliersku` varchar(255) DEFAULT NULL,
  `isdefault` tinyint(1) NOT NULL DEFAULT 0,
  `cost` decimal(12,4) DEFAULT NULL,
  `currency` char(3) DEFAULT NULL,
  `minorderqty` decimal(12,4) DEFAULT NULL,
  `deliverydays` int(11) DEFAULT NULL,
  `validfrom` date DEFAULT NULL,
  `validuntil` date DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  KEY `client_item` (`clientid`, `itemid`),
  KEY `client_contact` (`clientid`, `contactid`),
  CONSTRAINT `itemsupplier_item` FOREIGN KEY (`clientid`, `itemid`) REFERENCES `item` (`clientid`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE `supplierterms` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `contactid` int(11) NOT NULL,
  `manufacturerid` int(11) DEFAULT NULL,
  `brandid` int(11) DEFAULT NULL,
  `catid` int(11) DEFAULT NULL,
  `type` varchar(20) NOT NULL,
  `value` decimal(12,4) NOT NULL,
  `currency` char(3) DEFAULT NULL,
  `validfrom` date DEFAULT NULL,
  `validuntil` date DEFAULT NULL,
  `notes` text DEFAULT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  KEY `client_contact` (`clientid`, `contactid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
