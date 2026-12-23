-- Files of an email as people count them: `mailmessage.filecount` is the number of its stored parts without the images
-- its HTML text embeds itself (an image part whose Content-ID the text names as cid:, such as logos and signature
-- pictures). NULL means not yet determined: new messages get the number at import, and the mail worker counts existing
-- ones from their stored parts and text in short steps after `mailworker.filecursor`, the last message ID it reached.
-- Until then the count of all parts applies, as before. Columns without position or index; no data changes.
ALTER TABLE `mailmessage` ADD COLUMN `filecount` smallint(5) unsigned DEFAULT NULL;
ALTER TABLE `mailworker` ADD COLUMN `filecursor` int(11) DEFAULT NULL;
