-- MANUAL REVIEW PLAN: never import as an update, including with --force.
-- Every candidate below is commented out. Approve, copy and uncomment ONE step only.
-- Read sql-baseline-1.1.8.md and run its before/after checks for EACH step.
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Manual review required; copy one approved step only';

-- BEGIN STEP session
-- SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION';
-- END STEP session

-- archive must be absent as table AND view. Preserve xarchive and all its dependencies.
-- Definition from tag 1.1.8; no IF NOT EXISTS: a repeat/collision must fail visibly.
-- BEGIN STEP archive
-- CREATE TABLE `archive` (
--   `id` int(11) NOT NULL AUTO_INCREMENT,
--   `year` int(11) NOT NULL,
--   `month` varchar(255) NOT NULL,
--   `data` text NOT NULL,
--   `clientid` int(11) NOT NULL,
--   PRIMARY KEY (id)
-- ) ENGINE=InnoDB DEFAULT CHARSET=utf8 COLLATE=utf8_general_ci;
-- END STEP archive

-- Only if no fully equivalent index exists under ANY name; otherwise review a rename.
-- BEGIN STEP config
-- ALTER TABLE `config` ADD INDEX `sesfeedbacktopicarn` (`sesfeedbacktopicarn`);
-- END STEP config

-- Review all writers first; ship the Item model default with this plan.
-- Existing type/nullability must match. Existing zero values stay unchanged.
-- BEGIN STEP item
-- ALTER TABLE `item` ALTER COLUMN `shopid` DROP DEFAULT;
-- END STEP item

-- BEGIN STEP slug
-- ALTER TABLE `slug` ALTER COLUMN `entityid` DROP DEFAULT;
-- END STEP slug

-- All rows non-NULL, canonical integers in range; tenant/template lookup checked.
-- BEGIN STEP quote
-- ALTER TABLE `shopinquiryform` MODIFY COLUMN `quotetemplateid` int(11) NOT NULL;
-- END STEP quote

-- Column proven absent. NULL does not reconstruct a historical person assignment.
-- BEGIN STEP task
-- ALTER TABLE `task` ADD COLUMN `contactpersonid` int(11) DEFAULT NULL;
-- END STEP task

-- KEEP xarchive, internet.contactid(parentid), phone.contactid(parentid), warehouse.active(activated).
-- KEEP user.emailsignature LONGTEXT with every other frozen attribute unchanged.
-- No baseline/history writes, automatic retry, rollback or implicit approval.
