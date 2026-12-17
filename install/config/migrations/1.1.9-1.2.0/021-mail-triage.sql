-- Inbox triage ("Was ist offen?", "Aufräumen"): `mailmessage.bulkkind` records header features of mass mail found when a
-- message is stored: 'list' (List-Id or Precedence bulk, list or junk), 'unsub' (only List-Unsubscribe), 'auto'
-- (Auto-Submitted or an auto-reply header), 'spam' (X-Spam-Flag or X-Spam-Status yes) or '' (none); NULL until the mail
-- worker has read the stored original of a message imported before. `bulkkey` is the SHA-256 of a List-Id, so mailings of
-- one list form one group. `mark` is a correction by a member: 'important' keeps a message among the open matters and out
-- of tidy-up suggestions, 'done' ends an open matter of a personal mailbox (shared mailboxes keep their work state);
-- `markby` and `marked` record who set it and when. `mailreview` holds per user and mailbox the newest message of the
-- last completed review, for "since my last review". No rows are created and no data changes; existing messages are
-- classified later by the mail worker.
ALTER TABLE `mailmessage`
  ADD COLUMN `bulkkind` varchar(8) CHARACTER SET ascii DEFAULT NULL AFTER `searchtext`,
  ADD COLUMN `bulkkey` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `bulkkind`,
  ADD COLUMN `mark` varchar(16) CHARACTER SET ascii DEFAULT NULL AFTER `bulkkey`,
  ADD COLUMN `markby` int(11) DEFAULT NULL AFTER `mark`,
  ADD COLUMN `marked` datetime DEFAULT NULL AFTER `markby`,
  ADD KEY `bulk_pending` (`bulkkind`);

CREATE TABLE `mailreview` (
  `clientid` int(11) NOT NULL,
  `userid` int(11) NOT NULL,
  `mailboxid` int(11) NOT NULL,
  `lastid` int(11) NOT NULL,
  `reviewed` datetime NOT NULL,
  PRIMARY KEY (`clientid`, `userid`, `mailboxid`),
  CONSTRAINT `mailreview_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
