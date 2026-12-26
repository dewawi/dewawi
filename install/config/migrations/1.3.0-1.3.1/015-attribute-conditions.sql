-- Reference conditions of technical attribute values (PD-02 P3): `itematrcondition` holds a versioned condition of a
-- tenant (the owner of the items), such as a rating point, a seasonal efficiency climate, a sound measurement or an
-- electrical supply. `kind` is a kind registered in the application and `parameters_json` holds its typed parameters.
-- A revision used by a value never changes; a change becomes a new revision with `supersedesid`. `itematr.conditionid`
-- names the condition of a value and `itematr.sourcedatasetid` the approved technical data set it was taken from, both
-- of the same tenant. `origin` says how a value was entered; `sourceclientid`, `sourceversionid` and `sourcepage` name the
-- library document version (of the owner of the library, which may be another client of the item's owner) and page it
-- was taken from, and `reviewed`, `reviewedby` and `reviewhash` record its last check (PE-7a): a value counts as checked
-- only while `reviewhash` matches its current state. The table starts empty and all new values are NULL, so no data changes.
CREATE TABLE `itematrcondition` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `conditionkey` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `revision` int(11) NOT NULL,
  `supersedesid` int(11) DEFAULT NULL,
  `kind` varchar(40) CHARACTER SET ascii NOT NULL,
  `title` varchar(255) NOT NULL,
  `basis` varchar(255) DEFAULT NULL,
  `parameters_json` mediumtext NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  `deleted` tinyint(1) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  UNIQUE KEY `client_condition_revision` (`clientid`, `conditionkey`, `revision`),
  KEY `client_kind` (`clientid`, `kind`),
  KEY `client_supersedes` (`clientid`, `supersedesid`),
  CONSTRAINT `itematrcondition_previous` FOREIGN KEY (`clientid`, `supersedesid`) REFERENCES `itematrcondition` (`clientid`, `id`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE `itematr` ADD COLUMN `conditionid` int(11) DEFAULT NULL, ADD COLUMN `sourcedatasetid` int(11) DEFAULT NULL, ADD COLUMN `origin` varchar(16) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL, ADD COLUMN `sourceclientid` int(11) DEFAULT NULL, ADD COLUMN `sourceversionid` int(11) DEFAULT NULL, ADD COLUMN `sourcepage` smallint(5) unsigned DEFAULT NULL, ADD COLUMN `reviewed` datetime DEFAULT NULL, ADD COLUMN `reviewedby` int(11) DEFAULT NULL, ADD COLUMN `reviewhash` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL, ADD KEY `client_condition` (`clientid`, `conditionid`), ADD KEY `client_sourcedataset` (`clientid`, `sourcedatasetid`), ADD KEY `source_version` (`sourceclientid`, `sourceversionid`), ADD CONSTRAINT `itematr_condition` FOREIGN KEY (`clientid`, `conditionid`) REFERENCES `itematrcondition` (`clientid`, `id`) ON DELETE RESTRICT, ADD CONSTRAINT `itematr_sourcedataset` FOREIGN KEY (`clientid`, `sourcedatasetid`) REFERENCES `technicaldataset` (`clientid`, `id`) ON DELETE RESTRICT, ADD CONSTRAINT `itematr_sourceversion` FOREIGN KEY (`sourceclientid`, `sourceversionid`) REFERENCES `libraryversion` (`clientid`, `id`) ON DELETE RESTRICT;
