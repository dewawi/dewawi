-- One private store of documents per tenant ("Unterlagen", a function of the tenant for every module, without mailbox
-- or AI), the same stock as the company knowledge of 031. `mailknowledgefolder` holds the tenant's folders (a tree by
-- `parentid`); `mailknowledgeplace` puts a document in one or more folders without copying it. A folder, a document and
-- a version each may decide four things, or leave them open (NULL): who may read it (`readers`: managers or staff, the
-- users with the permission to read documents), whether it may back customer answers (`answers`, on a version
-- `audience`), whether excerpts may go to the external AI (`external`) and whether the whole file may be sent (`send`).
-- Only what one level allows and no level forbids is allowed; folders pass their decisions on to everything inside
-- them. `mailknowledge` gets the document's details (manufacturer, model, item number, kind) and the fields that were
-- filled in automatically and need a look (`unclear`); `mailknowledgelog` also records changes of a document or folder.
-- Existing documents keep exactly the readers they had (every user with access to email): they are set to `email`, a
-- value that is only kept, never set anew. Existing versions keep their release and AI permission; new ones decide
-- nothing of their own. Nothing is released or placed in a folder by this update.
CREATE TABLE `mailknowledgefolder` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `parentid` int(11) DEFAULT NULL,
  `name` varchar(120) NOT NULL,
  `readers` varchar(16) CHARACTER SET ascii DEFAULT NULL,
  `answers` tinyint(1) DEFAULT NULL,
  `external` tinyint(1) DEFAULT NULL,
  `send` tinyint(1) DEFAULT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  `modified` datetime NOT NULL,
  `modifiedby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `client_parent_name` (`clientid`, `parentid`, `name`),
  KEY `parent` (`parentid`),
  CONSTRAINT `mailknowledgefolder_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `mailknowledgefolder_parent` FOREIGN KEY (`parentid`) REFERENCES `mailknowledgefolder` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailknowledgeplace` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `knowledgeid` int(11) NOT NULL,
  `folderid` int(11) NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `knowledge_folder` (`knowledgeid`, `folderid`),
  KEY `client_folder` (`clientid`, `folderid`),
  KEY `folder` (`folderid`),
  CONSTRAINT `mailknowledgeplace_knowledge` FOREIGN KEY (`knowledgeid`) REFERENCES `mailknowledge` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `mailknowledgeplace_folder` FOREIGN KEY (`folderid`) REFERENCES `mailknowledgefolder` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `mailknowledge`
  ADD COLUMN `readers` varchar(16) CHARACTER SET ascii DEFAULT NULL AFTER `title`,
  ADD COLUMN `answers` tinyint(1) DEFAULT NULL AFTER `readers`,
  ADD COLUMN `external` tinyint(1) DEFAULT NULL AFTER `answers`,
  ADD COLUMN `send` tinyint(1) DEFAULT NULL AFTER `external`,
  ADD COLUMN `manufacturer` varchar(100) NOT NULL DEFAULT '' AFTER `send`,
  ADD COLUMN `model` varchar(100) NOT NULL DEFAULT '' AFTER `manufacturer`,
  ADD COLUMN `itemnumber` varchar(100) NOT NULL DEFAULT '' AFTER `model`,
  ADD COLUMN `doctype` varchar(16) CHARACTER SET ascii NOT NULL DEFAULT '' AFTER `itemnumber`,
  ADD COLUMN `unclear` varchar(100) CHARACTER SET ascii NOT NULL DEFAULT '' AFTER `doctype`;

ALTER TABLE `mailknowledgefile`
  MODIFY COLUMN `audience` varchar(16) CHARACTER SET ascii DEFAULT NULL,
  MODIFY COLUMN `external` tinyint(1) DEFAULT NULL,
  ADD COLUMN `send` tinyint(1) DEFAULT NULL AFTER `external`;

ALTER TABLE `mailknowledgelog`
  MODIFY COLUMN `fileid` int(11) DEFAULT NULL,
  ADD COLUMN `knowledgeid` int(11) DEFAULT NULL AFTER `fileid`,
  ADD COLUMN `folderid` int(11) DEFAULT NULL AFTER `knowledgeid`,
  ADD KEY `client_knowledge` (`clientid`, `knowledgeid`, `id`),
  ADD KEY `client_folder` (`clientid`, `folderid`, `id`);

UPDATE `mailknowledge` SET `readers` = 'email';
