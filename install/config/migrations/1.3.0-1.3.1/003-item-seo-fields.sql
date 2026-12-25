-- Search engine title and description of a product page: `item.metatitle` and `item.metadescription` hold the texts
-- maintained for the item, NULL when none are, so the website keeps deriving them from the shop title or title and
-- the shop description. Columns without position or index; no data changes.
ALTER TABLE `item` ADD COLUMN `metatitle` varchar(255) DEFAULT NULL, ADD COLUMN `metadescription` varchar(255) DEFAULT NULL;
