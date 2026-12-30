-- Titles of attributes and attribute groups in further languages (VM-187): `itematrtitletext` holds, per tenant, one
-- title per language (code as `shop.language`) for an attribute key (`kind` 'attribute', `name` = `itematr.attrkey`) or
-- for a group title (`kind` 'group', `name` = the trimmed main-language group title, compared exactly). A translation
-- changes only the shown title; lookups by title, keys and facets keep the main-language wording. Without a row the
-- output uses the main-language title. There is no foreign key, as the name is a key or a wording, not a row: a title
-- stays when no item uses its key or group title any more, and applies again when one does. The table starts empty, so
-- no data changes and every output stays as it was.
CREATE TABLE `itematrtitletext` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `kind` enum('attribute','group') NOT NULL,
  `name` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `language` varchar(16) NOT NULL,
  `title` varchar(255) NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_kind_name_language` (`clientid`, `kind`, `name`, `language`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
