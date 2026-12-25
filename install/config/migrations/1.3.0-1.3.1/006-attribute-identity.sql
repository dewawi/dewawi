-- Identity, data type and visibility of item attributes (PD-02 P1): `attrkey` names the same technical property across
-- items of a tenant and `instancekey` tells several values of one property apart; `datatype` is text, number or
-- boolean (NULL = text). `visibility` of an attribute and of its group is public, documents or internal; NULL keeps
-- the previous rule of each output channel. `activekey` is the identity of an active keyed value, unique per tenant;
-- rows without key and removed rows stay free. All new values are NULL, so no data changes.
ALTER TABLE `itematr` ADD COLUMN `attrkey` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL, ADD COLUMN `instancekey` varchar(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL, ADD COLUMN `datatype` varchar(16) CHARACTER SET ascii DEFAULT NULL, ADD COLUMN `visibility` enum('public','documents','internal') DEFAULT NULL, ADD COLUMN `activekey` varchar(160) CHARACTER SET ascii COLLATE ascii_bin AS (IF(`deleted` = 0 AND `attrkey` IS NOT NULL, CONCAT_WS(':', `parentid`, `attrkey`, COALESCE(`instancekey`, '')), NULL)) VIRTUAL, ADD UNIQUE KEY `itematr_active_identity` (`clientid`, `activekey`);
ALTER TABLE `itematrset` ADD COLUMN `visibility` enum('public','documents','internal') DEFAULT NULL;
