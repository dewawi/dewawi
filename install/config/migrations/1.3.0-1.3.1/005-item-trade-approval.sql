-- Purchase and sales approval of an item: 0 blocks the item for new purchase or sales positions, NULL (not set) and 1
-- allow it. Independent of status, stock and shop release; stored documents keep their positions. Every existing item
-- keeps NULL in both columns, so nothing becomes blocked. Columns without position or index; no data changes.
ALTER TABLE `item` ADD COLUMN `purchaseenabled` tinyint(1) DEFAULT NULL, ADD COLUMN `salesenabled` tinyint(1) DEFAULT NULL;
