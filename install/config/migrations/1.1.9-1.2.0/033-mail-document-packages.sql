-- Packages of documents ("Dateipakete"): named choices of documents of the tenant's store (032), e.g. the data sheet and
-- the installation manual of one model for an offer. A package holds documents, not versions or copies: when it is
-- used, the valid version in the language asked for is proposed. A package grants nothing: every document keeps its own
-- decisions, and taking a document out of a package or dissolving the package leaves the document as it is. The
-- update creates no package and changes no data.
CREATE TABLE `mailknowledgepackage` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `name` varchar(120) NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  `modified` datetime NOT NULL,
  `modifiedby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  KEY `client_name` (`clientid`, `name`),
  CONSTRAINT `mailknowledgepackage_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `mailknowledgepackageitem` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `packageid` int(11) NOT NULL,
  `knowledgeid` int(11) NOT NULL,
  `position` int(11) NOT NULL DEFAULT 0,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `package_knowledge` (`packageid`, `knowledgeid`),
  KEY `client_package` (`clientid`, `packageid`),
  KEY `knowledge` (`knowledgeid`),
  CONSTRAINT `mailknowledgepackageitem_package` FOREIGN KEY (`clientid`, `packageid`) REFERENCES `mailknowledgepackage` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT `mailknowledgepackageitem_knowledge` FOREIGN KEY (`knowledgeid`) REFERENCES `mailknowledge` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
