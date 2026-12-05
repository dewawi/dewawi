-- MANUAL REVIEW PLAN, not an M1 migration, not an executable production update.
-- Never import the whole file, use --force, or remove a failure by blindly retrying.
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Review baseline diagnostics and approve each individual correction first';

-- Execute individual steps only after the matching checks in sql-baseline-1.1.8.md.
-- No table/data/history deletion, no data backfill and no signature narrowing.
-- BEGIN reviewed DDL
SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION';
-- archive absent; xarchive empty, exactly the frozen archive structure; no dependencies/triggers.
RENAME TABLE `xarchive` TO `archive`;
-- No full equivalent index under ANY name; otherwise review a rename instead of creating a duplicate.
ALTER TABLE `config` ADD INDEX `sesfeedbacktopicarn` (`sesfeedbacktopicarn`);
-- Existing type/nullability already match; only defaults differ. Existing zero values stay unchanged.
ALTER TABLE `item` ALTER COLUMN `shopid` DROP DEFAULT;
ALTER TABLE `slug` ALTER COLUMN `entityid` DROP DEFAULT;
-- All rows non-NULL, canonical integers in range; business template lookup also checked.
ALTER TABLE `shopinquiryform` MODIFY COLUMN `quotetemplateid` int(11) NOT NULL;
-- Column proven absent. NULL means no reconstructed historical person assignment.
ALTER TABLE `task` ADD COLUMN `contactpersonid` int(11) DEFAULT NULL;
-- END reviewed DDL

-- KEEP internet.contactid(parentid), phone.contactid(parentid), warehouse.active(activated).
-- KEEP user.emailsignature LONGTEXT with every other frozen attribute unchanged.
-- No SQL statement records a baseline or migration completion here.
