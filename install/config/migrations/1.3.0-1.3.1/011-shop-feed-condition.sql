-- The condition a website states for all its products in the product feed (`g:condition`): `new`, `refurbished` or
-- `used`; NULL states none, as the feed does today. The application accepts only these values. One column at the end
-- of `shop` without index; no data changes.
ALTER TABLE `shop` ADD COLUMN `feedcondition` varchar(16) DEFAULT NULL;
