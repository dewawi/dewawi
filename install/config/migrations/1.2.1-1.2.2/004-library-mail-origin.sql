-- Origin of a filed email attachment: `mailmessageid` names the message a version of a record's own file was taken
-- from (the mail module files an attachment through RecordDocuments::upload). NULL for every other version, so all
-- existing rows stay as they are. No foreign key: the version stays when the message is deleted later; the reference
-- is only shown to users who may read that message. No data changes.
ALTER TABLE `libraryversion` ADD COLUMN `mailmessageid` int(11) DEFAULT NULL;
