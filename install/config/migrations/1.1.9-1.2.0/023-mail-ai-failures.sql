-- Reasons of failed AI checks, for finding their cause without any content. `mailai.detail` holds the fixed reason
-- of an unusable answer of the last attempt (for example max_tokens, model or fields); `mailaifailure` counts failed
-- calls per tenant, UTC day, error and reason ('' without one). Neither holds message text, sender, model output or
-- a key. No rows are created and existing items keep NULL.
ALTER TABLE `mailai`
  ADD COLUMN `detail` varchar(16) CHARACTER SET ascii DEFAULT NULL AFTER `error`;

CREATE TABLE `mailaifailure` (
  `clientid` int(11) NOT NULL,
  `day` date NOT NULL,
  `error` varchar(16) CHARACTER SET ascii NOT NULL,
  `detail` varchar(16) CHARACTER SET ascii NOT NULL DEFAULT '',
  `count` int(10) unsigned NOT NULL DEFAULT 0,
  PRIMARY KEY (`clientid`, `day`, `error`, `detail`),
  CONSTRAINT `mailaifailure_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
