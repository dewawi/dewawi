-- Product selection identities and immutable configuration/catalog revisions.
-- No existing configuration is imported or activated by this migration.
CREATE TABLE `selectionconfiguration` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `shopid` int(11) NOT NULL,
  `formid` int(11) NOT NULL,
  `configuration_key` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `method` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `product_type` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `visibility` varchar(16) CHARACTER SET ascii NOT NULL,
  `current_revision` int(11) DEFAULT NULL,
  `legacy_publication_key` varchar(128) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_configuration_key` (`clientid`, `configuration_key`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  UNIQUE KEY `client_shop_legacy` (`clientid`, `shopid`, `legacy_publication_key`),
  KEY `client_shop_form_method` (`clientid`, `shopid`, `formid`, `method`),
  KEY `client_current_revision` (`clientid`, `id`, `current_revision`),
  CONSTRAINT `selectionconfiguration_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `selectionconfiguration_shop` FOREIGN KEY (`shopid`) REFERENCES `shop` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `selectionconfiguration_form` FOREIGN KEY (`formid`) REFERENCES `shopinquiryform` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE `selectionrevision` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `configurationid` int(11) NOT NULL,
  `revision` int(11) NOT NULL,
  `method_version` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `enabled` tinyint(1) NOT NULL,
  `valid_from` datetime NOT NULL,
  `expires_at` datetime DEFAULT NULL,
  `payload_json` mediumtext NOT NULL,
  `payload_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_configuration_revision` (`clientid`, `configurationid`, `revision`),
  KEY `client_created` (`clientid`, `created`),
  CONSTRAINT `selectionrevision_configuration` FOREIGN KEY (`clientid`, `configurationid`) REFERENCES `selectionconfiguration` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

ALTER TABLE `selectionconfiguration` ADD CONSTRAINT `selectionconfiguration_revision`
  FOREIGN KEY (`clientid`, `id`, `current_revision`)
  REFERENCES `selectionrevision` (`clientid`, `configurationid`, `revision`) ON DELETE RESTRICT ON UPDATE RESTRICT;
