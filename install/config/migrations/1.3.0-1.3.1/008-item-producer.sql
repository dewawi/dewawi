-- Production partner of an item: `item.producerid` names a contact of the contact client of the item's owner, NULL when
-- none is known. Internal only; the application checks the contact, as contacts of a child client live in its parent.
-- Column without position or index; no data changes.
ALTER TABLE `item` ADD COLUMN `producerid` int(11) DEFAULT NULL;
