-- Reference conditions in the identity of attribute values and template lines (PIM-132 K3, E-6): one property can hold
-- one value per operating point. `itematrtemplateline.conditionkey` names the reference condition a line expects ('' =
-- none), so a template lists a key once per condition; the key of a line is unique per template, attribute key and
-- condition. `itematr.activekey` adds the reference condition (`conditionid`, '' without one) to the identity of an
-- active keyed value, so values of one key at different conditions need no instance key. Every existing line gets ''
-- and every existing identity only gains an empty or its stored condition part: identities unique before stay unique,
-- no value is merged, moved or changed, and no data changes. The template lines first, then the rebuild of itematr.
ALTER TABLE `itematrtemplateline` ADD COLUMN `conditionkey` varchar(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '', DROP KEY `client_template_key`, ADD UNIQUE KEY `client_template_key_condition` (`clientid`, `templateid`, `attrkey`, `conditionkey`);
ALTER TABLE `itematr` MODIFY COLUMN `activekey` varchar(160) CHARACTER SET ascii COLLATE ascii_bin AS (IF(`deleted` = 0 AND `attrkey` IS NOT NULL, CONCAT_WS(':', `parentid`, `attrkey`, COALESCE(`instancekey`, ''), COALESCE(`conditionid`, '')), NULL)) VIRTUAL;
