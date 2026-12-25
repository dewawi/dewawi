-- Facts of a public download: its kind (`doctype`, one of the fixed document kinds), its language (`language`, such as
-- de_DE), its revision as plain text and the dates it is valid from and until; NULL means not stated. Columns at the
-- end of the table without index; no data changes.
ALTER TABLE `media` ADD COLUMN `doctype` varchar(32) DEFAULT NULL, ADD COLUMN `language` varchar(16) DEFAULT NULL, ADD COLUMN `revision` varchar(64) DEFAULT NULL, ADD COLUMN `validfrom` date DEFAULT NULL, ADD COLUMN `validuntil` date DEFAULT NULL;
