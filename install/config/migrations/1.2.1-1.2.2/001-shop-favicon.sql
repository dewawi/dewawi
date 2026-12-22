-- Icon of a website: a public picture of the tenant's media shown in browser tabs and bookmarks. Empty for every existing
-- website, which keeps showing the browser's default icon; no data changes.
ALTER TABLE `shop` ADD `favicon` varchar(255) DEFAULT NULL;
