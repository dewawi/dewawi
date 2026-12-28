-- Public reference conditions (PIM-132 E-5): a value at an operating point appears on public channels (website, shop
-- search, filters, comparison, inquiry, marketplaces, the AI export) only when the revision of its condition is marked
-- public, `itematrcondition.published` = 1. Default 0: every existing condition, every new one and every new revision
-- stays internal until someone marks it public; internal data, history and sources stay as they are. Column at the end
-- of the table without index; no data changes.
ALTER TABLE `itematrcondition` ADD COLUMN `published` tinyint(1) NOT NULL DEFAULT 0;
