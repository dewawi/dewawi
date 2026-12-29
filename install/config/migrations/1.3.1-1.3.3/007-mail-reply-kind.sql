-- Kind of response the AI read for a message: `mailai.replykind` is a sorted comma list of schriftlich (a written
-- reply), rueckruf (a call back), handlung (another action asked for) and intern (internal work only), empty when none
-- is needed; NULL for results of an earlier instruction version, which stay as they are. Column at the table end without
-- index; no data changes, nothing is checked again.
ALTER TABLE `mailai` ADD COLUMN `replykind` varchar(48) CHARACTER SET ascii DEFAULT NULL;
