-- Product texts of an item in another language: `itemtext` holds shop title, short description, description and search
-- engine title and description of an item of the same tenant for one language (`language` as `shop.language`, e.g.
-- en_US) and either all websites of that language (`shopid` 0) or one website. A NULL or empty text is not translated,
-- so the website uses the next text: the same language for all websites, then the item itself. The item's own
-- language needs no rows. A removed translation deletes its row; removing the item keeps them. A new table; no data
-- changes.
CREATE TABLE `itemtext` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `itemid` int(11) NOT NULL,
  `language` varchar(16) NOT NULL,
  `shopid` int(11) NOT NULL DEFAULT 0,
  `shoptitle` varchar(255) DEFAULT NULL,
  `shopdescriptionshort` text DEFAULT NULL,
  `shopdescription` text DEFAULT NULL,
  `metatitle` varchar(255) DEFAULT NULL,
  `metadescription` varchar(255) DEFAULT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_item_language_shop` (`clientid`, `itemid`, `language`, `shopid`),
  KEY `client_language_item` (`clientid`, `language`, `itemid`),
  CONSTRAINT `itemtext_item` FOREIGN KEY (`clientid`, `itemid`) REFERENCES `item` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
