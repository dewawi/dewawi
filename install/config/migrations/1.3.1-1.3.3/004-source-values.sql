-- Item fields taken over from a manufacturer document: `sourcejobvalue` keeps, for each item field the source path of a
-- processing case writes, the value taken over, the file of the case it came from and its page (empty for spreadsheets).
-- Rows are only appended when a take-over is confirmed and are never changed or removed: the latest row of an item and
-- field is the last value taken over from a source, so a later difference of the stored value is a change by hand. The
-- workbook import and the item page write no rows. All foreign keys restrict. The table starts empty, so no data changes.
CREATE TABLE `sourcejobvalue` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `jobid` int(11) NOT NULL,
  `fileid` int(11) NOT NULL,
  `itemid` int(11) NOT NULL,
  `field` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `value` mediumtext NOT NULL,
  `page` int(10) unsigned DEFAULT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  KEY `client_item_field_id` (`clientid`, `itemid`, `field`, `id`),
  KEY `client_job_file` (`clientid`, `jobid`, `fileid`),
  CONSTRAINT `sourcejobvalue_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `sourcejobvalue_job` FOREIGN KEY (`clientid`, `jobid`) REFERENCES `sourcejob` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `sourcejobvalue_file` FOREIGN KEY (`clientid`, `jobid`, `fileid`) REFERENCES `sourcejobfile` (`clientid`, `jobid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `sourcejobvalue_item` FOREIGN KEY (`clientid`, `itemid`) REFERENCES `item` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
