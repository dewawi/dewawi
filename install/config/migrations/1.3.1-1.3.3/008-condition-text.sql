-- Wording of reference conditions in further languages (VM-93): `itematrconditiontext` holds, for one revision of a
-- reference condition and one language (code as `shop.language`), its title and basis. An empty field is not
-- translated, so the output uses the main-language wording of `itematrcondition`. A translation changes only the
-- wording, never the kind, parameters, point, key or revision, and it is public exactly when its revision is. The
-- foreign key restricts. The table starts empty, so no data changes and every output stays as it was.
CREATE TABLE `itematrconditiontext` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `conditionid` int(11) NOT NULL,
  `language` varchar(16) NOT NULL,
  `title` varchar(255) DEFAULT NULL,
  `basis` varchar(255) DEFAULT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  `modified` datetime DEFAULT NULL,
  `modifiedby` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_condition_language` (`clientid`, `conditionid`, `language`),
  CONSTRAINT `itematrconditiontext_condition` FOREIGN KEY (`clientid`, `conditionid`) REFERENCES `itematrcondition` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
