-- BEGIN durable email suppression (apply this complete block with marketing workers stopped).
-- MariaDB 10.0.5+ / MySQL 8+ REGEXP_REPLACE is required. Never rerun preceding legacy ALTERs blindly.
CREATE TABLE `email_suppression` (
  `clientid` int(11) NOT NULL,
  `email` varchar(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `active` tinyint(1) NOT NULL DEFAULT 1,
  `reason` varchar(32) NOT NULL,
  `suppressedat` datetime NOT NULL,
  `suppressedby` int(11) NOT NULL DEFAULT 0,
  `releasedat` datetime DEFAULT NULL,
  `releasedby` int(11) DEFAULT NULL,
  `releasereason` varchar(255) DEFAULT NULL,
  PRIMARY KEY (`clientid`, `email`),
  KEY `clientid_active` (`clientid`, `active`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `email_suppression_event` (
  `id` bigint(20) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `email` varchar(254) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  `action` varchar(16) NOT NULL,
  `reason` varchar(255) NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `clientid_email` (`clientid`, `email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE `email_suppression_state` (
  `id` tinyint(1) NOT NULL,
  `version` int(11) NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8;

ALTER TABLE `emailmessage` ADD COLUMN `purpose` varchar(16) DEFAULT NULL AFTER `campaignid`;
ALTER TABLE `emailmessage` ADD COLUMN `senderclientid` int(11) DEFAULT NULL AFTER `purpose`;

-- Deleted rows still carry suppression evidence. Existing durable releases must never be overwritten.
INSERT INTO `email_suppression` (`clientid`, `email`, `active`, `reason`, `suppressedat`, `suppressedby`)
SELECT `clientid`, LOWER(REGEXP_REPLACE(`email`, '^[[:space:]]+|[[:space:]]+$', '')), 1,
  COALESCE(MAX(NULLIF(`suppressionreason`, '')), 'manual'), COALESCE(MIN(`suppresseddate`), NOW()), 0
FROM `email`
WHERE `suppressed` = 1 AND `email` IS NOT NULL
  AND REGEXP_REPLACE(`email`, '^[[:space:]]+|[[:space:]]+$', '') <> ''
GROUP BY `clientid`, LOWER(REGEXP_REPLACE(`email`, '^[[:space:]]+|[[:space:]]+$', ''))
ON DUPLICATE KEY UPDATE `email` = VALUES(`email`);

INSERT INTO `email_suppression_event` (`clientid`, `email`, `action`, `reason`, `created`, `createdby`)
SELECT s.`clientid`, s.`email`, 'migrate', s.`reason`, s.`suppressedat`, 0
FROM `email_suppression` s
WHERE NOT EXISTS (
  SELECT 1 FROM `email_suppression_event` e WHERE e.`clientid` = s.`clientid` AND e.`email` = s.`email`
);

UPDATE `email` e
JOIN `email_suppression` s ON s.`clientid` = e.`clientid`
  AND s.`email` = LOWER(REGEXP_REPLACE(e.`email`, '^[[:space:]]+|[[:space:]]+$', ''))
SET e.`suppressed` = s.`active`, e.`suppressionreason` = IF(s.`active` = 1, s.`reason`, NULL),
  e.`suppresseddate` = IF(s.`active` = 1, s.`suppressedat`, NULL);

-- M1 uses strict SQL mode: a NULL version fails instead of recording an incomplete backfill.
-- Write the readiness marker only after normalization, audit and compatibility checks succeed.
INSERT INTO `email_suppression_state` (`id`, `version`)
SELECT 1, IF(NOT EXISTS (
  SELECT 1 FROM `email_suppression` WHERE `active` = 1 AND OCTET_LENGTH(`email`) <> CHAR_LENGTH(`email`)
) AND NOT EXISTS (
  SELECT 1 FROM `email` e
  WHERE e.`suppressed` = 1 AND e.`email` IS NOT NULL
    AND REGEXP_REPLACE(e.`email`, '^[[:space:]]+|[[:space:]]+$', '') <> ''
    AND NOT EXISTS (
      SELECT 1 FROM `email_suppression` s WHERE s.`clientid` = e.`clientid`
        AND s.`email` = LOWER(REGEXP_REPLACE(e.`email`, '^[[:space:]]+|[[:space:]]+$', ''))
    )
) AND NOT EXISTS (
  SELECT 1 FROM `email_suppression` s WHERE NOT EXISTS (
    SELECT 1 FROM `email_suppression_event` e WHERE e.`clientid` = s.`clientid` AND e.`email` = s.`email`
  )
), 1, NULL);
