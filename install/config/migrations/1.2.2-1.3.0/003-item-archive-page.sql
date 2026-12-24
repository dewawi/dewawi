-- Archive page of a product that is no longer sold: `item.archivepublic` = 1 keeps the shop address of a discontinued
-- or archived item as a page without price or cart; 0, the default for every existing item, means no archive page.
-- The column alone never makes an item public. Column without position or index; no data changes.
ALTER TABLE `item` ADD COLUMN `archivepublic` tinyint(1) NOT NULL DEFAULT 0;
