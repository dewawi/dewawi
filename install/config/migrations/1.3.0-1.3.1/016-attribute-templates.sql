-- Attribute templates per technical product group (PD-02 P4): a technical product group is a category of type
-- `technical` of the tenant; `item.techgroupid` assigns at most one to an item (NULL = none). The database keeps both the
-- group and the template within the tenant of the category (UNIQUE `client_id` on category as target of the foreign
-- keys). `itematrtemplate` holds one template per group; `itematrtemplateline` lists the attributes the group expects,
-- with key, group title, title, data type, allowed values of a choice, unit, default level of new values (internal by
-- default), whether several values are expected, whether the shop may filter and compare by it, and the kind of reference
-- condition it requires. A template only pre-fills and lists gaps; it never writes or changes a value. Removed rows keep
-- `deleted` = 1 and still hold their unique keys, so the application revives a removed template or line instead of
-- adding it again. A group removed or retyped later stays in `item.techgroupid` and counts as no group. The tables start
-- empty and every item keeps no group, so no data changes.
ALTER TABLE `category` ADD UNIQUE KEY `client_id` (`clientid`, `id`);
ALTER TABLE `item` ADD COLUMN `techgroupid` int(11) DEFAULT NULL, ADD KEY `client_techgroup` (`clientid`, `techgroupid`), ADD CONSTRAINT `item_techgroup` FOREIGN KEY (`clientid`, `techgroupid`) REFERENCES `category` (`clientid`, `id`) ON DELETE RESTRICT;
CREATE TABLE `itematrtemplate` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `categoryid` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `ordering` int(11) NOT NULL DEFAULT 0,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  UNIQUE KEY `client_category` (`clientid`, `categoryid`),
  CONSTRAINT `itematrtemplate_category` FOREIGN KEY (`clientid`, `categoryid`) REFERENCES `category` (`clientid`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE `itematrtemplateline` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `templateid` int(11) NOT NULL,
  `attrkey` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `settitle` varchar(255) NOT NULL,
  `title` varchar(255) NOT NULL,
  `datatype` varchar(16) CHARACTER SET ascii NOT NULL,
  `allowed_json` mediumtext DEFAULT NULL,
  `unitcode` varchar(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `visibility` enum('public','documents','internal') NOT NULL DEFAULT 'internal',
  `multivalue` tinyint(1) NOT NULL DEFAULT 0,
  `filterable` tinyint(1) NOT NULL DEFAULT 0,
  `comparable` tinyint(1) NOT NULL DEFAULT 0,
  `conditionkind` varchar(40) CHARACTER SET ascii DEFAULT NULL,
  `ordering` int(11) NOT NULL DEFAULT 0,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_template_key` (`clientid`, `templateid`, `attrkey`),
  CONSTRAINT `itematrtemplateline_template` FOREIGN KEY (`clientid`, `templateid`) REFERENCES `itematrtemplate` (`clientid`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
