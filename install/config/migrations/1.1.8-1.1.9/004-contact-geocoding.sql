-- Add queue metadata only; preserve all historical coordinates.
ALTER TABLE `address` ADD COLUMN `geoversion` char(32) DEFAULT NULL;
ALTER TABLE `address` ADD COLUMN `geostatus` varchar(16) DEFAULT NULL;
ALTER TABLE `address` ADD COLUMN `geoattempts` tinyint unsigned NOT NULL DEFAULT 0;
ALTER TABLE `address` ADD COLUMN `geonext` bigint unsigned NOT NULL DEFAULT 0;
ALTER TABLE `address` ADD COLUMN `geoaccuracy` varchar(16) DEFAULT NULL;
ALTER TABLE `address` ADD KEY `geocoding_due` (`clientid`, `geostatus`, `geonext`);

CREATE TABLE `contact_geocoding_quota` (
  `id` tinyint NOT NULL,
  `keyhash` char(64) NOT NULL,
  `day` date DEFAULT NULL,
  `credits` int unsigned NOT NULL DEFAULT 0,
  `next_at` bigint unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
