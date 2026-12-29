-- Index of the attributes of an item (VM-62): product pages, category pages, filters and the comparison read the
-- attributes of each item by `parentid`; without an index on it every read scanned the whole table. No data changes.
ALTER TABLE `itematr` ADD KEY `client_parent` (`clientid`, `parentid`, `deleted`);
