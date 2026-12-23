-- Messages another mail program marked for deletion on the server (\Deleted) without removing them yet:
-- `mailmessage.serverdeleted` is the time the mail worker found the mark, NULL when not marked or not known;
-- `mailfolder.deletedsync` is the time of the last complete read-only check of a folder (UID SEARCH DELETED under
-- EXAMINE), NULL meaning unknown, so the first retrieval after the update checks every folder in full. DEWAWI only
-- reads the flag: it never sets or removes it and never expunges. Columns without position or index; no data changes.
ALTER TABLE `mailmessage` ADD COLUMN `serverdeleted` datetime DEFAULT NULL;
ALTER TABLE `mailfolder` ADD COLUMN `deletedsync` datetime DEFAULT NULL;
