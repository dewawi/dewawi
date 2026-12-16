-- Own AI access of a tenant (off by default): its administrator stores the tenant's own Anthropic key, encrypted with the
-- installation key (configs/mail-credentials.key, purpose 'anthropic'), enables it and sets a daily limit. Once a row
-- exists only this access applies to the tenant, also after the key was removed. `revision` changes with every change,
-- so stale forms and work of an older access are recognized. `mailaiaccesslog` records who changed what and when,
-- without key or mail data. No rows are created: existing installations keep their state.
CREATE TABLE `mailaiaccess` (
  `clientid` int(11) NOT NULL,
  `enabled` tinyint(1) NOT NULL DEFAULT 0,
  `dailylimit` smallint(5) unsigned NOT NULL DEFAULT 50,
  `credential` varchar(1024) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `revision` int(10) unsigned NOT NULL DEFAULT 1,
  `testresult` varchar(16) CHARACTER SET ascii DEFAULT NULL,
  `tested` datetime DEFAULT NULL,
  `created` datetime NOT NULL,
  `modified` datetime NOT NULL,
  `modifiedby` int(11) NOT NULL,
  PRIMARY KEY (`clientid`),
  CONSTRAINT `mailaiaccess_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailaiaccesslog` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `action` varchar(24) CHARACTER SET ascii NOT NULL,
  `actor` int(11) NOT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `client_created` (`clientid`, `created`),
  CONSTRAINT `mailaiaccesslog_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
