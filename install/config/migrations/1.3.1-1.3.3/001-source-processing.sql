-- Processing of manufacturer documents: `sourceformat` holds the reviewed format rules of a tenant per manufacturer, one
-- row per revision (`mapping_json` in the fixed schema of the application, never executed). After its insert a revision
-- keeps `kind`, `revision`, `mapping_json` and `mapping_sha256`: only `reviewed`, `reviewedby` and `deleted` change, with
-- `modified` and `modifiedby`; a changed rule is a new revision. `sourcejob` is a processing case of a tenant and
-- `sourcejobfile` names each library version it reads. The version belongs to the library of the case creator's tenant
-- (`sourceclientid`), which may be another client than the case's tenant, and is referenced only through
-- (`sourceclientid`, `versionid`); its document follows from the version. `sha256` is the copy of the version's checksum
-- at capture, `pages` the number of pages of the file, and `claimtoken` and `heartbeat` the claim of the background
-- worker. `sourcejobblock` holds the result of the reader for each part of a file read (pages `firstpage` to
-- `lastpage`), written once when the part is read: `state` is `ok` with `result_json` and `result_sha256`, or the code of
-- why the part could not be read, without a result. A file is read completely only when its parts cover pages 1 to
-- `pages` without gap and each is `ok` with its checksum; a missing part is where reading resumes. All foreign keys
-- restrict; a case, its files and their parts are removed only by an explicit delete path of the application. The
-- tables start empty, so no data changes.
CREATE TABLE `sourceformat` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `manufacturerid` int(11) NOT NULL,
  `name` varchar(128) NOT NULL,
  `kind` varchar(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `revision` int(10) unsigned NOT NULL,
  `mapping_json` mediumtext NOT NULL,
  `mapping_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `reviewed` datetime DEFAULT NULL,
  `reviewedby` int(11) DEFAULT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  `modified` datetime NOT NULL,
  `modifiedby` int(11) NOT NULL,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  UNIQUE KEY `client_manufacturer_name_revision` (`clientid`, `manufacturerid`, `name`, `revision`),
  CONSTRAINT `sourceformat_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE `sourcejob` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `title` varchar(255) NOT NULL,
  `manufacturerid` int(11) DEFAULT NULL,
  `state` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'draft',
  `worker` char(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `heartbeat` datetime DEFAULT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  `modified` datetime NOT NULL,
  `modifiedby` int(11) NOT NULL,
  `closed` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  KEY `client_state` (`clientid`, `state`),
  CONSTRAINT `sourcejob_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE `sourcejobfile` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `jobid` int(11) NOT NULL,
  `sourceclientid` int(11) NOT NULL,
  `versionid` int(11) NOT NULL,
  `formatid` int(11) DEFAULT NULL,
  `previousid` int(11) DEFAULT NULL,
  `sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `kind` varchar(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `pages` int(10) unsigned DEFAULT NULL,
  `state` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'pending',
  `claimtoken` char(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `heartbeat` datetime DEFAULT NULL,
  `error` varchar(40) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  `modified` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  UNIQUE KEY `client_job_id` (`clientid`, `jobid`, `id`),
  UNIQUE KEY `client_job_sha256` (`clientid`, `jobid`, `sha256`),
  KEY `client_state_heartbeat` (`clientid`, `state`, `heartbeat`),
  KEY `source_version` (`sourceclientid`, `versionid`),
  KEY `client_format` (`clientid`, `formatid`),
  KEY `client_previous` (`clientid`, `previousid`),
  CONSTRAINT `sourcejobfile_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `sourcejobfile_job` FOREIGN KEY (`clientid`, `jobid`) REFERENCES `sourcejob` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `sourcejobfile_version` FOREIGN KEY (`sourceclientid`, `versionid`) REFERENCES `libraryversion` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `sourcejobfile_format` FOREIGN KEY (`clientid`, `formatid`) REFERENCES `sourceformat` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `sourcejobfile_previous` FOREIGN KEY (`clientid`, `previousid`) REFERENCES `sourcejobfile` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE `sourcejobblock` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `jobid` int(11) NOT NULL,
  `fileid` int(11) NOT NULL,
  `firstpage` int(10) unsigned NOT NULL,
  `lastpage` int(10) unsigned NOT NULL,
  `state` varchar(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `result_json` mediumtext DEFAULT NULL,
  `result_sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_job_file_first` (`clientid`, `jobid`, `fileid`, `firstpage`),
  CONSTRAINT `sourcejobblock_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `sourcejobblock_job` FOREIGN KEY (`clientid`, `jobid`) REFERENCES `sourcejob` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `sourcejobblock_file` FOREIGN KEY (`clientid`, `jobid`, `fileid`) REFERENCES `sourcejobfile` (`clientid`, `jobid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
