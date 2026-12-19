-- Documents of the tenant's store (032) attached to a draft: the attachment names the version it was taken from and
-- the revision of its decisions the author saw (knowledgerevision); the file stays in the central store and is never
-- copied into the draft (path stays NULL). Removing the attachment never touches the version; sending checks the
-- version, its rights and content again. The update changes no data.
ALTER TABLE `maildraftfile`
  ADD COLUMN `knowledgefileid` int(11) DEFAULT NULL AFTER `mailattachmentid`,
  ADD COLUMN `knowledgerevision` int(11) DEFAULT NULL AFTER `knowledgefileid`,
  ADD KEY `knowledgefile` (`knowledgefileid`),
  ADD CONSTRAINT `maildraftfile_knowledgefile` FOREIGN KEY (`knowledgefileid`) REFERENCES `mailknowledgefile` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT;
