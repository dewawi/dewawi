ALTER TABLE `shop` ADD COLUMN `paymentconfigured` tinyint(1) NOT NULL DEFAULT 0;

CREATE TABLE `shoppaymentmethod` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `shopid` int(11) NOT NULL,
  `kind` varchar(32) NOT NULL,
  `title` varchar(255) DEFAULT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 0,
  `audience` varchar(16) NOT NULL DEFAULT 'guest',
  `deliveryallowed` tinyint(1) NOT NULL DEFAULT 1,
  `pickupallowed` tinyint(1) NOT NULL DEFAULT 0,
  `instructions` text DEFAULT NULL,
  `payee` varchar(255) DEFAULT NULL,
  `iban` varchar(34) DEFAULT NULL,
  `paymentreference` varchar(255) DEFAULT NULL,
  `due_days` int(11) DEFAULT NULL,
  `paymentmethodid` int(11) DEFAULT NULL,
  `erpclientid` int(11) NOT NULL,
  `ordering` int(11) NOT NULL DEFAULT 0,
  `created` datetime DEFAULT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `clientid_shopid_active` (`clientid`,`shopid`,`active`,`deleted`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE `shoppaymentcredit` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `shopid` int(11) NOT NULL,
  `contactclientid` int(11) NOT NULL,
  `contactid` int(11) NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 0,
  `due_days` int(11) DEFAULT NULL,
  `created` datetime DEFAULT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `shop_contact` (`clientid`,`shopid`,`contactclientid`,`contactid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
