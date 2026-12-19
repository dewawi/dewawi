-- The tenant's documents ("Unterlagen", 031-034) become a store of every module under neutral names: library*. The
-- tables keep their rows, ids, columns, rights, locks, languages and dates; only their names and those of their foreign
-- keys change, and maildraftfile.knowledgefileid now refers to libraryversion. `librarycontent` holds each content of a
-- tenant once (SHA-256, size, checked type; files/library/<tenant>/<xx>/<sha256>), filled from the versions; versions
-- refer to it, so the same bytes can back documents with separate rights and histories without being stored twice.
-- `librarydocument.record`/`recordid` mark a file kept with one record only (e.g. 'contacts/contact' 17): not part of
-- the library, read with the record's permission. `libraryuse` names the documents a record uses (a document of the
-- library, or one fixed version of it); a use grants nothing of its own. No data is released, moved or removed.
RENAME TABLE `mailknowledge` TO `librarydocument`, `mailknowledgefile` TO `libraryversion`, `mailknowledgefolder` TO `libraryfolder`,
  `mailknowledgeplace` TO `libraryplace`, `mailknowledgepassage` TO `librarypassage`, `mailknowledgelog` TO `librarylog`,
  `mailknowledgepackage` TO `librarypackage`, `mailknowledgepackageitem` TO `librarypackageitem`;
CREATE TABLE `librarycontent` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `size` int(10) unsigned NOT NULL,
  `contenttype` varchar(129) CHARACTER SET ascii NOT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_sha256` (`clientid`, `sha256`),
  CONSTRAINT `librarycontent_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
INSERT INTO `librarycontent` (`clientid`, `sha256`, `size`, `contenttype`, `created`)
  SELECT `clientid`, `sha256`, MAX(`size`), MIN(`contenttype`), MIN(`created`) FROM `libraryversion` GROUP BY `clientid`, `sha256` ORDER BY MIN(`id`);
ALTER TABLE `librarydocument`
  DROP FOREIGN KEY `mailknowledge_client`,
  ADD COLUMN `record` varchar(40) CHARACTER SET ascii DEFAULT NULL AFTER `unclear`,
  ADD COLUMN `recordid` int(11) DEFAULT NULL AFTER `record`,
  ADD UNIQUE KEY `client_id` (`clientid`, `id`),
  ADD KEY `client_record` (`clientid`, `record`, `recordid`),
  ADD CONSTRAINT `librarydocument_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE `libraryversion`
  DROP FOREIGN KEY `mailknowledgefile_knowledge`,
  DROP KEY `client_sha256`,
  ADD UNIQUE KEY `client_id` (`clientid`, `id`),
  ADD KEY `content` (`clientid`, `sha256`),
  ADD CONSTRAINT `libraryversion_document` FOREIGN KEY (`knowledgeid`) REFERENCES `librarydocument` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  ADD CONSTRAINT `libraryversion_content` FOREIGN KEY (`clientid`, `sha256`) REFERENCES `librarycontent` (`clientid`, `sha256`) ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE `libraryfolder`
  DROP FOREIGN KEY `mailknowledgefolder_client`,
  DROP FOREIGN KEY `mailknowledgefolder_parent`,
  ADD CONSTRAINT `libraryfolder_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  ADD CONSTRAINT `libraryfolder_parent` FOREIGN KEY (`parentid`) REFERENCES `libraryfolder` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE `libraryplace`
  DROP FOREIGN KEY `mailknowledgeplace_knowledge`,
  DROP FOREIGN KEY `mailknowledgeplace_folder`,
  ADD CONSTRAINT `libraryplace_document` FOREIGN KEY (`knowledgeid`) REFERENCES `librarydocument` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  ADD CONSTRAINT `libraryplace_folder` FOREIGN KEY (`folderid`) REFERENCES `libraryfolder` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE `librarypassage`
  DROP FOREIGN KEY `mailknowledgepassage_file`,
  ADD CONSTRAINT `librarypassage_version` FOREIGN KEY (`fileid`) REFERENCES `libraryversion` (`id`) ON DELETE CASCADE ON UPDATE RESTRICT;
ALTER TABLE `librarylog`
  DROP FOREIGN KEY `mailknowledgelog_file`,
  ADD CONSTRAINT `librarylog_version` FOREIGN KEY (`fileid`) REFERENCES `libraryversion` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE `librarypackage`
  DROP FOREIGN KEY `mailknowledgepackage_client`,
  ADD CONSTRAINT `librarypackage_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT;
ALTER TABLE `librarypackageitem`
  DROP FOREIGN KEY `mailknowledgepackageitem_package`,
  DROP FOREIGN KEY `mailknowledgepackageitem_knowledge`,
  ADD CONSTRAINT `librarypackageitem_package` FOREIGN KEY (`clientid`, `packageid`) REFERENCES `librarypackage` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  ADD CONSTRAINT `librarypackageitem_document` FOREIGN KEY (`knowledgeid`) REFERENCES `librarydocument` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT;
CREATE TABLE `libraryuse` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `documentid` int(11) NOT NULL,
  `versionid` int(11) DEFAULT NULL,
  `recordclientid` int(11) NOT NULL,
  `record` varchar(40) CHARACTER SET ascii NOT NULL,
  `recordid` int(11) NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `record_document` (`recordclientid`, `record`, `recordid`, `documentid`),
  KEY `client_document` (`clientid`, `documentid`),
  KEY `client_version` (`clientid`, `versionid`),
  CONSTRAINT `libraryuse_document` FOREIGN KEY (`clientid`, `documentid`) REFERENCES `librarydocument` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `libraryuse_version` FOREIGN KEY (`clientid`, `versionid`) REFERENCES `libraryversion` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `libraryuse_record_client` FOREIGN KEY (`recordclientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
