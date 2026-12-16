-- Check of existing messages of a shared INBOX with AI hints, started deliberately by an editor of the mailbox.
-- `mailaibulk` records each such check: who started it, how many messages it took over and whether it is active,
-- stopped or done. Its messages are work items in `mailai` (state 'queued', origin 'bulk') linked by `bulkid`; the
-- worker sends them only when the tenant's daily limit leaves room, after new arrivals and requested checks. No rows are
-- created: nothing is checked until an editor starts it.
CREATE TABLE `mailaibulk` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `mailboxid` int(11) NOT NULL,
  `requestedby` int(11) NOT NULL,
  `state` varchar(8) CHARACTER SET ascii NOT NULL,
  `total` int(10) unsigned NOT NULL DEFAULT 0,
  `created` datetime NOT NULL,
  `finished` datetime DEFAULT NULL,
  `finishedby` int(11) DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `mailbox_state` (`clientid`, `mailboxid`, `state`),
  CONSTRAINT `mailaibulk_mailbox` FOREIGN KEY (`clientid`, `mailboxid`) REFERENCES `mailbox` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE `mailai`
  ADD COLUMN `bulkid` int(11) DEFAULT NULL AFTER `requestedby`,
  ADD KEY `bulk_state` (`bulkid`, `state`),
  ADD CONSTRAINT `mailai_bulk` FOREIGN KEY (`bulkid`) REFERENCES `mailaibulk` (`id`) ON DELETE SET NULL ON UPDATE RESTRICT;
