ALTER TABLE `contactperson` ADD `firstname` varchar(255) DEFAULT NULL AFTER `name2`;
ALTER TABLE `contactperson` ADD `lastname` varchar(255) DEFAULT NULL AFTER `firstname`;
ALTER TABLE `contactperson` ADD `position` varchar(255) DEFAULT NULL AFTER `lastname`;

UPDATE `contactperson`
SET
  `firstname` = CASE
    WHEN TRIM(COALESCE(`name1`, '')) != '' AND TRIM(COALESCE(`name2`, '')) != '' THEN TRIM(`name1`)
    ELSE NULL
  END,
  `lastname` = CASE
    WHEN TRIM(COALESCE(`name2`, '')) != '' THEN TRIM(`name2`)
    WHEN TRIM(COALESCE(`name1`, '')) != '' THEN TRIM(`name1`)
    ELSE NULL
  END
WHERE TRIM(COALESCE(`firstname`, '')) = ''
  AND TRIM(COALESCE(`lastname`, '')) = '';

CREATE TABLE IF NOT EXISTS `contactrole` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `parentid` int(11) NOT NULL,
  `role` varchar(32) NOT NULL,
  `clientid` int(11) NOT NULL,
  `created` datetime DEFAULT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `clientid_parentid_role` (`clientid`, `parentid`, `role`),
  KEY `parentid_clientid_deleted` (`parentid`, `clientid`, `deleted`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

INSERT IGNORE INTO `contactrole` (`parentid`, `role`, `clientid`, `created`, `createdby`, `modified`, `modifiedby`, `deleted`)
SELECT
  `id`,
  LOWER(TRIM(`type`)),
  `clientid`,
  COALESCE(`created`, NOW()),
  `createdby`,
  `modified`,
  `modifiedby`,
  0
FROM `contact`
WHERE LOWER(TRIM(COALESCE(`type`, ''))) IN ('customer', 'supplier', 'prospect', 'partner');

UPDATE `shopinquirydata` AS duplicate
JOIN `shopinquirydata` AS original
  ON original.`clientid` = duplicate.`clientid`
  AND original.`shopid` = duplicate.`shopid`
  AND original.`token` = duplicate.`token`
  AND original.`id` < duplicate.`id`
SET duplicate.`token` = SHA2(CONCAT(duplicate.`token`, ':', duplicate.`id`), 256);

ALTER TABLE `shopinquiryform`
  ADD INDEX `clientid_shopid_deleted_id` (`clientid`, `shopid`, `deleted`, `id`);

ALTER TABLE `shopinquirydata`
  ADD `status` varchar(32) NOT NULL DEFAULT 'new',
  ADD `contactid` int(11) DEFAULT NULL,
  ADD `quoteid` int(11) DEFAULT NULL,
  ADD UNIQUE INDEX `clientid_shopid_token` (`clientid`, `shopid`, `token`(64)),
  ADD INDEX `clientid_shopid_formid_deleted` (`clientid`, `shopid`, `formid`, `deleted`),
  ADD INDEX `clientid_status_shopid_formid_deleted` (`clientid`, `status`, `shopid`, `formid`, `deleted`),
  ADD INDEX `clientid_contactid_deleted` (`clientid`, `contactid`, `deleted`),
  ADD INDEX `clientid_quoteid_deleted` (`clientid`, `quoteid`, `deleted`);

ALTER TABLE `shoporder` ADD `token` char(64) DEFAULT NULL AFTER `orderid`;
UPDATE `shoporder` SET `token` = SHA2(CONCAT('legacy:', `clientid`, ':', `shopid`, ':', `id`), 256) WHERE `token` IS NULL;
ALTER TABLE `shoporder`
  ADD UNIQUE INDEX `clientid_shopid_token` (`clientid`, `shopid`(64), `token`);

-- Preserve publication for existing shops; newly created shops remain noindex until approved.
ALTER TABLE `shop` ADD `indexable` tinyint(1) NOT NULL DEFAULT 1 AFTER `activated`;
ALTER TABLE `shop` ALTER COLUMN `indexable` SET DEFAULT 0;

-- Preserve an existing active default, otherwise use the first active UOM by ordering and ID.
UPDATE `uom` AS u
LEFT JOIN (
  SELECT candidate.`clientid`, candidate.`id`
  FROM `uom` AS candidate
  LEFT JOIN `uom` AS preferred
    ON preferred.`clientid` = candidate.`clientid`
    AND preferred.`deleted` = 0
    AND (
      (preferred.`default` = 1) > (candidate.`default` = 1)
      OR ((preferred.`default` = 1) = (candidate.`default` = 1) AND (
        preferred.`ordering` < candidate.`ordering`
        OR (preferred.`ordering` = candidate.`ordering` AND preferred.`id` < candidate.`id`)
      ))
    )
  WHERE candidate.`deleted` = 0 AND preferred.`id` IS NULL
) AS chosen ON chosen.`clientid` = u.`clientid`
SET u.`default` = IF(u.`id` = chosen.`id`, 1, 0);

CREATE TABLE IF NOT EXISTS `stockplanning` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `type` varchar(20) NOT NULL,
  `itemid` int(11) NOT NULL DEFAULT 0,
  `warehouseid` int(11) NOT NULL DEFAULT 0,
  `quantity` decimal(12,4) NOT NULL DEFAULT 0,
  `fulfilled` decimal(12,4) NOT NULL DEFAULT 0,
  `planningdate` date DEFAULT NULL,
  `dateconfirmed` tinyint(1) NOT NULL DEFAULT 0,
  `status` varchar(20) NOT NULL DEFAULT 'draft',
  `allowoverbooking` tinyint(1) NOT NULL DEFAULT 0,
  `contactid` int(11) DEFAULT NULL,
  `referencemodule` varchar(50) DEFAULT NULL,
  `referencetype` varchar(50) DEFAULT NULL,
  `referenceid` int(11) DEFAULT NULL,
  `referencepositionid` int(11) DEFAULT NULL,
  `linkedplanningid` int(11) DEFAULT NULL,
  `externalnumber` varchar(255) DEFAULT NULL,
  `comment` text DEFAULT NULL,
  `clientid` int(11) NOT NULL,
  `created` datetime DEFAULT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  `locked` int(11) NOT NULL DEFAULT 0,
  `lockedtime` datetime DEFAULT NULL,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `client_item_warehouse_status_date` (`clientid`, `itemid`, `warehouseid`, `status`, `planningdate`),
  KEY `client_type_status` (`clientid`, `type`, `status`),
  KEY `client_reference` (`clientid`, `referencemodule`, `referencetype`, `referenceid`, `referencepositionid`),
  KEY `client_contact` (`clientid`, `contactid`),
  KEY `client_linkedplanning` (`clientid`, `linkedplanningid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

UPDATE `itemstock`
SET
  `reserved` = COALESCE((
    SELECT SUM(sp.`quantity` - sp.`fulfilled`)
    FROM `stockplanning` AS sp
    WHERE sp.`itemid` = `itemstock`.`itemid`
      AND sp.`warehouseid` = `itemstock`.`warehouseid`
      AND sp.`clientid` = `itemstock`.`clientid`
      AND sp.`type` = 'reservation'
      AND sp.`status` = 'planned'
      AND sp.`deleted` = 0
  ), 0),
  `incoming` = COALESCE((
    SELECT SUM(sp.`quantity` - sp.`fulfilled`)
    FROM `stockplanning` AS sp
    WHERE sp.`itemid` = `itemstock`.`itemid`
      AND sp.`warehouseid` = `itemstock`.`warehouseid`
      AND sp.`clientid` = `itemstock`.`clientid`
      AND sp.`type` = 'incoming'
      AND sp.`status` = 'planned'
      AND sp.`deleted` = 0
  ), 0);

CREATE TABLE IF NOT EXISTS `slugredirect` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `shopid` int(11) NOT NULL,
  `path` varchar(2048) NOT NULL,
  `pathhash` char(64) NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'redirect',
  `module` varchar(255) NOT NULL DEFAULT 'shops',
  `controller` varchar(255) NOT NULL,
  `entityid` int(11) NOT NULL,
  `clientid` int(11) NOT NULL,
  `created` datetime DEFAULT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `clientid_shopid_pathhash` (`clientid`, `shopid`, `pathhash`),
  KEY `clientid_shopid_target` (`clientid`, `shopid`, `module`, `controller`, `entityid`, `deleted`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

SET @dewawi_slugredirect_status_exists = (
  SELECT COUNT(*)
  FROM `information_schema`.`COLUMNS`
  WHERE `TABLE_SCHEMA` = DATABASE()
    AND `TABLE_NAME` = 'slugredirect'
    AND `COLUMN_NAME` = 'status'
);
SET @dewawi_slugredirect_status_sql = IF(
  @dewawi_slugredirect_status_exists = 0,
  'ALTER TABLE `slugredirect` ADD `status` varchar(16) NOT NULL DEFAULT ''redirect'' AFTER `pathhash`',
  'SELECT 1'
);
PREPARE dewawi_slugredirect_status_statement FROM @dewawi_slugredirect_status_sql;
EXECUTE dewawi_slugredirect_status_statement;
DEALLOCATE PREPARE dewawi_slugredirect_status_statement;
CREATE TABLE IF NOT EXISTS `documentarchive` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `documentid` int(11) NOT NULL,
  `filename` varchar(255) NOT NULL,
  `format` varchar(16) NOT NULL,
  `path` varchar(512) NOT NULL,
  `filesize` bigint(20) unsigned NOT NULL,
  `sha256` char(64) NOT NULL,
  `module` varchar(64) NOT NULL,
  `controller` varchar(64) NOT NULL,
  `version` int(11) NOT NULL DEFAULT 1,
  `correctionarchiveid` int(11) DEFAULT NULL,
  `parameters` longtext DEFAULT NULL,
  `clientid` int(11) NOT NULL,
  `archived` datetime NOT NULL,
  `archivedby` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `document_format_version` (`clientid`,`module`,`controller`,`documentid`,`format`,`version`),
  UNIQUE KEY `archive_path` (`path`),
  KEY `correctionarchiveid` (`correctionarchiveid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `emailmessageattachment` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `emailmessageid` int(11) NOT NULL,
  `documentarchiveid` int(11) DEFAULT NULL,
  `emailattachmentid` int(11) DEFAULT NULL,
  `filename` varchar(255) NOT NULL,
  `filetype` varchar(255) NOT NULL,
  `filesize` bigint(20) unsigned NOT NULL,
  `sha256` char(64) NOT NULL,
  `path` varchar(512) NOT NULL,
  `ordering` int(11) NOT NULL DEFAULT 0,
  `clientid` int(11) NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `message_ordering` (`clientid`,`emailmessageid`,`ordering`),
  UNIQUE KEY `message_attachment_path` (`path`),
  KEY `documentarchiveid` (`documentarchiveid`),
  KEY `emailattachmentid` (`emailattachmentid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Immutable technical revisions; no manufacturer data is seeded by this migration.
CREATE TABLE IF NOT EXISTS `technicaldataset` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `dataset_key` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `revision` int(11) NOT NULL,
  `dataset_type` varchar(40) CHARACTER SET ascii NOT NULL,
  `schema_version` int(11) NOT NULL,
  `supersedesid` int(11) DEFAULT NULL,
  `manufacturer_name` varchar(255) DEFAULT NULL,
  `manufacturer_revision` varchar(128) DEFAULT NULL,
  `data_owner` varchar(255) DEFAULT NULL,
  `source_json` mediumtext NOT NULL,
  `payload_json` mediumtext NOT NULL,
  `payload_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'draft',
  `approval_json` mediumtext DEFAULT NULL,
  `approved` datetime DEFAULT NULL,
  `approvedby` int(11) DEFAULT NULL,
  `withdrawn` datetime DEFAULT NULL,
  `withdrawnby` int(11) DEFAULT NULL,
  `withdrawal_reason` text DEFAULT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_dataset_revision` (`clientid`, `dataset_key`, `revision`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  KEY `client_type_status` (`clientid`, `dataset_type`, `status`),
  KEY `client_supersedes` (`clientid`, `supersedesid`),
  CONSTRAINT `technicaldataset_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `technicaldataset_previous` FOREIGN KEY (`clientid`, `supersedesid`) REFERENCES `technicaldataset` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

CREATE TABLE IF NOT EXISTS `itemtechnicalprofile` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `profile_key` varchar(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `revision` int(11) NOT NULL,
  `supersedesid` int(11) DEFAULT NULL,
  `itemid` int(11) NOT NULL,
  `datasetid` int(11) NOT NULL,
  `role` varchar(40) CHARACTER SET ascii NOT NULL,
  `binding_json` mediumtext NOT NULL,
  `binding_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'draft',
  `approval_json` mediumtext DEFAULT NULL,
  `approved` datetime DEFAULT NULL,
  `approvedby` int(11) DEFAULT NULL,
  `withdrawn` datetime DEFAULT NULL,
  `withdrawnby` int(11) DEFAULT NULL,
  `withdrawal_reason` text DEFAULT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_profile_revision` (`clientid`, `profile_key`, `revision`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  KEY `client_item_role_status` (`clientid`, `itemid`, `role`, `status`),
  KEY `client_dataset` (`clientid`, `datasetid`),
  KEY `client_supersedes` (`clientid`, `supersedesid`),
  CONSTRAINT `itemtechnicalprofile_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `itemtechnicalprofile_item` FOREIGN KEY (`itemid`) REFERENCES `item` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `itemtechnicalprofile_dataset` FOREIGN KEY (`clientid`, `datasetid`) REFERENCES `technicaldataset` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `itemtechnicalprofile_previous` FOREIGN KEY (`clientid`, `supersedesid`) REFERENCES `itemtechnicalprofile` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- Internal immutable inquiry reviews; this table grants no machine or commercial release.
CREATE TABLE IF NOT EXISTS `inquirytechnicalreview` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `inquiryid` int(11) NOT NULL,
  `itemsclientid` int(11) NOT NULL,
  `itemid` int(11) NOT NULL,
  `datasetid` int(11) NOT NULL,
  `dataset_revision` int(11) NOT NULL,
  `dataset_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `previousid` int(11) DEFAULT NULL,
  `version` int(11) NOT NULL,
  `request_key` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `status` varchar(32) NOT NULL,
  `mathematical_status` varchar(32) NOT NULL,
  `payload_json` mediumtext NOT NULL,
  `payload_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `record_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_inquiry_id` (`clientid`, `inquiryid`, `id`),
  UNIQUE KEY `client_inquiry_version` (`clientid`, `inquiryid`, `version`),
  UNIQUE KEY `client_actor_request` (`clientid`, `createdby`, `request_key`),
  KEY `client_previous` (`clientid`, `inquiryid`, `previousid`),
  KEY `items_revision` (`itemsclientid`, `datasetid`, `dataset_revision`),
  KEY `itemid` (`itemid`),
  KEY `inquiryid` (`inquiryid`),
  CONSTRAINT `inquirytechnicalreview_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `inquirytechnicalreview_inquiry` FOREIGN KEY (`inquiryid`) REFERENCES `shopinquirydata` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `inquirytechnicalreview_item` FOREIGN KEY (`itemid`) REFERENCES `item` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `inquirytechnicalreview_dataset` FOREIGN KEY (`itemsclientid`, `datasetid`) REFERENCES `technicaldataset` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `inquirytechnicalreview_previous` FOREIGN KEY (`clientid`, `inquiryid`, `previousid`) REFERENCES `inquirytechnicalreview` (`clientid`, `inquiryid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- K1 team calendar: retain legacy wall times; new events also store UTC instants.
ALTER TABLE `calendarevent`
  ADD `ownerid` int(11) NOT NULL DEFAULT 0 AFTER `description`,
  ADD `allday` tinyint(1) NOT NULL DEFAULT 0 AFTER `ownerid`,
  ADD `location` varchar(255) DEFAULT NULL AFTER `allday`,
  ADD `visibility` varchar(16) NOT NULL DEFAULT 'private' AFTER `location`,
  ADD `timezone` varchar(64) DEFAULT NULL AFTER `visibility`,
  ADD `startutc` datetime DEFAULT NULL AFTER `timezone`,
  ADD `endutc` datetime DEFAULT NULL AFTER `startutc`,
  ADD INDEX `clientid_deleted_startutc` (`clientid`, `deleted`, `startutc`),
  ADD INDEX `clientid_ownerid_deleted` (`clientid`, `ownerid`, `deleted`);

UPDATE `calendarevent` SET `ownerid` = `createdby` WHERE `ownerid` = 0 AND `createdby` > 0;

-- K2 calendar reminders: one persistent reminder state per appointment, all due times in UTC.
ALTER TABLE `calendarevent`
  ADD `reminderminutes` smallint unsigned DEFAULT NULL AFTER `endutc`,
  ADD `reminderdue` datetime DEFAULT NULL AFTER `reminderminutes`,
  ADD `reminderdone` datetime DEFAULT NULL AFTER `reminderdue`,
  ADD `reminderrevision` int unsigned NOT NULL DEFAULT 0 AFTER `reminderdone`,
  ADD INDEX `client_owner_reminder_due` (`clientid`, `ownerid`, `deleted`, `reminderdone`, `reminderdue`);

-- K3 participants and explicit calendar email delivery using the existing email history.
ALTER TABLE `calendarevent`
  ADD `icaluid` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `reminderrevision`,
  ADD `icalsequence` int unsigned NOT NULL DEFAULT 0 AFTER `icaluid`,
  ADD `organizeremail` varchar(254) DEFAULT NULL AFTER `icalsequence`,
  ADD `cancelled` tinyint(1) NOT NULL DEFAULT 0 AFTER `organizeremail`,
  ADD UNIQUE KEY `icaluid` (`icaluid`);

UPDATE `calendarevent` SET `icaluid` = CONCAT(UUID(), '@dewawi') WHERE `icaluid` IS NULL;

CREATE TABLE IF NOT EXISTS `calendarparticipant` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `eventid` int(11) NOT NULL,
  `userid` int(11) DEFAULT NULL,
  `name` varchar(255) NOT NULL,
  `email` varchar(254) CHARACTER SET ascii COLLATE ascii_general_ci DEFAULT NULL,
  `contactemailid` int(11) DEFAULT NULL,
  `status` varchar(16) NOT NULL DEFAULT 'invited',
  `removed` tinyint(1) NOT NULL DEFAULT 0,
  `generation` int unsigned NOT NULL DEFAULT 1,
  `clientid` int(11) NOT NULL,
  `created` datetime NOT NULL,
  `modified` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_event_user` (`clientid`, `eventid`, `userid`),
  UNIQUE KEY `client_event_email` (`clientid`, `eventid`, `email`),
  KEY `client_user_invitation` (`clientid`, `userid`, `removed`, `eventid`),
  CONSTRAINT `calendarparticipant_event` FOREIGN KEY (`eventid`) REFERENCES `calendarevent` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

ALTER TABLE `emailmessage`
  ADD `calendareventid` int(11) DEFAULT NULL AFTER `attachment`,
  ADD `calendarparticipantid` int(11) DEFAULT NULL AFTER `calendareventid`,
  ADD `calendargeneration` int unsigned DEFAULT NULL AFTER `calendarparticipantid`,
  ADD `calendarsequence` int unsigned DEFAULT NULL AFTER `calendargeneration`,
  ADD `calendarmethod` varchar(8) DEFAULT NULL AFTER `calendarsequence`,
  ADD UNIQUE KEY `calendar_delivery` (`clientid`, `calendareventid`, `calendarparticipantid`, `calendargeneration`, `calendarsequence`, `calendarmethod`);
-- Explicit commercial revision links; original business rows and archive versions are retained.
CREATE TABLE IF NOT EXISTS `documentrevision` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `controller` varchar(32) NOT NULL,
  `rootdocumentid` int(11) NOT NULL,
  `sourcedocumentid` int(11) NOT NULL,
  `documentid` int(11) NOT NULL,
  `sequence` int(11) NOT NULL,
  `reason` text NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  `request_key` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_document` (`clientid`,`controller`,`documentid`),
  UNIQUE KEY `client_revision` (`clientid`,`controller`,`rootdocumentid`,`sequence`),
  UNIQUE KEY `client_request` (`clientid`,`createdby`,`request_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;
-- Editorial corrections are separate immutable documents, never original archive versions.
CREATE TABLE IF NOT EXISTS `invoicecorrection` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `invoiceid` int(11) NOT NULL,
  `sequence` int(11) NOT NULL,
  `previousid` int(11) DEFAULT NULL,
  `reason` text NOT NULL,
  `snapshot_json` mediumtext NOT NULL,
  `snapshot_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `changes_json` mediumtext NOT NULL,
  `revision` int(11) NOT NULL DEFAULT 1,
  `status` varchar(16) NOT NULL DEFAULT 'draft',
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) DEFAULT NULL,
  `approved` datetime DEFAULT NULL,
  `approvedby` int(11) DEFAULT NULL,
  `format_scope` varchar(32) NOT NULL DEFAULT 'unresolved',
  `approval_json` text DEFAULT NULL,
  `format_reason` text DEFAULT NULL,
  `consent` tinyint(1) NOT NULL DEFAULT 0,
  `path` varchar(512) DEFAULT NULL,
  `filesize` bigint(20) unsigned DEFAULT NULL,
  `sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `record_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `request_key` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_invoice_id` (`clientid`,`invoiceid`,`id`),
  UNIQUE KEY `client_invoice_sequence` (`clientid`,`invoiceid`,`sequence`),
  UNIQUE KEY `client_request` (`clientid`,`createdby`,`request_key`),
  CONSTRAINT `invoicecorrection_invoice` FOREIGN KEY (`invoiceid`) REFERENCES `invoice` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `invoicecorrection_previous` FOREIGN KEY (`clientid`,`invoiceid`,`previousid`) REFERENCES `invoicecorrection` (`clientid`,`invoiceid`,`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

ALTER TABLE `emailmessageattachment`
  ADD `invoicecorrectionid` int(11) DEFAULT NULL AFTER `emailattachmentid`,
  ADD KEY `invoicecorrectionid` (`invoicecorrectionid`);

-- ALBIS credentials and token encryption keys are supplied only by the server environment.
ALTER TABLE `shop`
  ADD `albisenabled` tinyint(1) NOT NULL DEFAULT 0,
  ADD `albisenvironment` varchar(4) NOT NULL DEFAULT 'test',
  ADD `albisthreshold` decimal(12,2) NOT NULL DEFAULT 5000.00,
  ADD `albisproductgroup` int(11) NOT NULL DEFAULT 23,
  ADD `albiscontracttype` int(11) NOT NULL DEFAULT 1,
  ADD `albispaymentmode` int(11) NOT NULL DEFAULT 2,
  ADD `albisfeenet` decimal(12,2) DEFAULT NULL;

ALTER TABLE `item`
  ADD `albiseligible` tinyint(1) NOT NULL DEFAULT 0;

-- Preserve historical orders without inventing unavailable checkout snapshots.
-- If this upgrade already ran, inspect the schema and apply only the new shoporder/shoporderpos/history additions below.
ALTER TABLE `shoporder`
  ADD `snapshot` mediumtext DEFAULT NULL,
  ADD `customername` varchar(255) DEFAULT NULL,
  ADD `email` varchar(254) DEFAULT NULL,
  ADD `currency` varchar(3) DEFAULT NULL,
  ADD `taxes` decimal(12,4) DEFAULT NULL,
  ADD `grosstotal` decimal(12,4) DEFAULT NULL,
  ADD `status` varchar(16) DEFAULT NULL,
  ADD `salesorderid` int(11) DEFAULT NULL,
  ADD `salesclientid` int(11) DEFAULT NULL,
  ADD UNIQUE KEY `salesclientid_salesorderid` (`salesclientid`, `salesorderid`),
  ADD KEY `clientid_status_shopid_deleted` (`clientid`, `status`, `shopid`(64), `deleted`);

ALTER TABLE `shoporderpos`
  ADD `shoporderid` int(11) DEFAULT NULL,
  ADD `snapshot` mediumtext DEFAULT NULL,
  ADD KEY `clientid_shoporderid` (`clientid`, `shoporderid`);

CREATE TABLE IF NOT EXISTS `shoporderhistory` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `shoporderid` int(11) NOT NULL,
  `shopid` varchar(255) NOT NULL,
  `clientid` int(11) NOT NULL,
  `oldstatus` varchar(16) DEFAULT NULL,
  `newstatus` varchar(16) NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `createdbyname` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `clientid_shoporderid` (`clientid`, `shoporderid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

-- BEGIN durable email suppression (apply this complete block with marketing workers stopped).
-- MariaDB 10.0.5+ / MySQL 8+ REGEXP_REPLACE is required. Never rerun preceding legacy ALTERs blindly.
CREATE TABLE IF NOT EXISTS `email_suppression` (
  `clientid` int(11) NOT NULL,
  `email` varchar(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `reason` varchar(32) NOT NULL,
  `suppressedat` datetime NOT NULL,
  `suppressedby` int(11) NOT NULL DEFAULT 0,
  `releasedat` datetime DEFAULT NULL,
  `releasedby` int(11) DEFAULT NULL,
  `releasereason` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`clientid`, `email`),
  KEY `clientid_active` (`clientid`, `active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `email_suppression_event` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `email` varchar(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `action` varchar(16) NOT NULL,
  `reason` varchar(255) NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `clientid_email` (`clientid`, `email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS `email_suppression_state` (
  `id` tinyint(1) NOT NULL,
  `version` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

DELETE FROM `email_suppression_state` WHERE `id` = 1;
SET @email_purpose_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'emailmessage' AND column_name = 'purpose') = 0,
  'ALTER TABLE emailmessage ADD purpose varchar(16) DEFAULT NULL AFTER campaignid',
  'SELECT 1'
);
PREPARE email_purpose_statement FROM @email_purpose_ddl;
EXECUTE email_purpose_statement;
DEALLOCATE PREPARE email_purpose_statement;
SET @email_sender_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'emailmessage' AND column_name = 'senderclientid') = 0,
  'ALTER TABLE emailmessage ADD senderclientid int(11) DEFAULT NULL AFTER purpose',
  'SELECT 1'
);
PREPARE email_sender_statement FROM @email_sender_ddl;
EXECUTE email_sender_statement;
DEALLOCATE PREPARE email_sender_statement;

-- Deleted rows still carry suppression evidence. Existing durable releases must never be overwritten.
INSERT INTO `email_suppression` (`clientid`, `email`, `active`, `reason`, `suppressedat`, `suppressedby`)
SELECT `clientid`, LOWER(REGEXP_REPLACE(`email`, '^[[:space:]]+|[[:space:]]+$', '')), 1,
  COALESCE(MAX(NULLIF(`suppressionreason`, '')), 'manual'), COALESCE(MIN(`suppresseddate`), NOW()), 0
FROM `email`
WHERE `suppressed` = 1 AND `email` IS NOT NULL
  AND REGEXP_REPLACE(`email`, '^[[:space:]]+|[[:space:]]+$', '') <> ''
GROUP BY `clientid`, LOWER(REGEXP_REPLACE(`email`, '^[[:space:]]+|[[:space:]]+$', ''))
ON DUPLICATE KEY UPDATE `email` = VALUES(`email`);

INSERT INTO `email_suppression_event` (`clientid`, `email`, `action`, `reason`, `created`, `createdby`)
SELECT s.`clientid`, s.`email`, 'migrate', s.`reason`, s.`suppressedat`, 0
FROM `email_suppression` s
WHERE NOT EXISTS (
  SELECT 1 FROM `email_suppression_event` e WHERE e.`clientid` = s.`clientid` AND e.`email` = s.`email`
);

UPDATE `email` e
JOIN `email_suppression` s ON s.`clientid` = e.`clientid`
  AND s.`email` = LOWER(REGEXP_REPLACE(e.`email`, '^[[:space:]]+|[[:space:]]+$', ''))
SET e.`suppressed` = s.`active`, e.`suppressionreason` = IF(s.`active` = 1, s.`reason`, NULL),
  e.`suppresseddate` = IF(s.`active` = 1, s.`suppressedat`, NULL);

-- This marker is written only after the complete backfill and compatibility synchronization succeed.
INSERT INTO `email_suppression_state` (`id`, `version`)
SELECT 1, 1 WHERE NOT EXISTS (
  SELECT 1 FROM `email_suppression` WHERE `active` = 1 AND OCTET_LENGTH(`email`) <> CHAR_LENGTH(`email`)
) AND NOT EXISTS (
  SELECT 1 FROM `email` e
  WHERE e.`suppressed` = 1 AND e.`email` IS NOT NULL
    AND REGEXP_REPLACE(e.`email`, '^[[:space:]]+|[[:space:]]+$', '') <> ''
    AND NOT EXISTS (
      SELECT 1 FROM `email_suppression` s WHERE s.`clientid` = e.`clientid`
        AND s.`email` = LOWER(REGEXP_REPLACE(e.`email`, '^[[:space:]]+|[[:space:]]+$', ''))
    )
) AND NOT EXISTS (
  SELECT 1 FROM `email_suppression` s WHERE NOT EXISTS (
    SELECT 1 FROM `email_suppression_event` e WHERE e.`clientid` = s.`clientid` AND e.`email` = s.`email`
  )
);
SELECT IF(EXISTS (SELECT 1 FROM `email_suppression_state` WHERE `id` = 1),
  'complete', 'BLOCKED: incomplete backfill, missing audit records or unsupported legacy address normalization') AS email_suppression_migration;
-- END durable email suppression

-- BEGIN automatic contact geocoding (no historical coordinate changes)
SET @geocoding_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'address' AND column_name = 'geoversion') = 0,
  'ALTER TABLE address ADD `geoversion` char(32) DEFAULT NULL', 'SELECT 1'
);
PREPARE geocoding_statement FROM @geocoding_ddl;
EXECUTE geocoding_statement;
DEALLOCATE PREPARE geocoding_statement;
SET @geocoding_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'address' AND column_name = 'geostatus') = 0,
  'ALTER TABLE address ADD `geostatus` varchar(16) DEFAULT NULL', 'SELECT 1'
);
PREPARE geocoding_statement FROM @geocoding_ddl;
EXECUTE geocoding_statement;
DEALLOCATE PREPARE geocoding_statement;
SET @geocoding_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'address' AND column_name = 'geoattempts') = 0,
  'ALTER TABLE address ADD `geoattempts` tinyint unsigned NOT NULL DEFAULT 0', 'SELECT 1'
);
PREPARE geocoding_statement FROM @geocoding_ddl;
EXECUTE geocoding_statement;
DEALLOCATE PREPARE geocoding_statement;
SET @geocoding_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'address' AND column_name = 'geonext') = 0,
  'ALTER TABLE address ADD `geonext` bigint unsigned NOT NULL DEFAULT 0', 'SELECT 1'
);
PREPARE geocoding_statement FROM @geocoding_ddl;
EXECUTE geocoding_statement;
DEALLOCATE PREPARE geocoding_statement;
SET @geocoding_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'address' AND column_name = 'geoaccuracy') = 0,
  'ALTER TABLE address ADD `geoaccuracy` varchar(16) DEFAULT NULL', 'SELECT 1'
);
PREPARE geocoding_statement FROM @geocoding_ddl;
EXECUTE geocoding_statement;
DEALLOCATE PREPARE geocoding_statement;
SET @geocoding_ddl = IF(
  (SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'address' AND index_name = 'geocoding_due') = 0,
  'ALTER TABLE address ADD KEY `geocoding_due` (`clientid`, `geostatus`, `geonext`)', 'SELECT 1'
);
PREPARE geocoding_statement FROM @geocoding_ddl;
EXECUTE geocoding_statement;
DEALLOCATE PREPARE geocoding_statement;
CREATE TABLE IF NOT EXISTS `contact_geocoding_quota` (
  `id` tinyint NOT NULL,
  `keyhash` char(64) NOT NULL,
  `day` date DEFAULT NULL,
  `credits` int unsigned NOT NULL DEFAULT 0,
  `next_at` bigint unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
-- END automatic contact geocoding
