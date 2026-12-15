-- Writing, answering and sending email from the mail module (E3). `mailboxuser.cansend` allows a member to send as a
-- shared mailbox; it starts at 0 for every membership, including existing ones, and only an explicit grant sets it.
-- The sender settings of a mailbox name its From address (`sendaddress`, `sendername`), its signature
-- (`sendsignature`) and the SMTP account used:
-- `sendmode` NULL (none), 'client' (the tenant account, approved for its endpoint `sendbinding`) or 'own' (the
-- mailbox's own account, `smtp*`, password only encrypted in `smtpcredential` and bound to tenant, mailbox and endpoint).
-- `sentcopy` (default off) stores a copy of sent messages in the Sent folder on the mail server (`sentfolderid`: a
-- folder chosen explicitly, otherwise the folder the server marks as \Sent).
-- `maildraft` holds the private drafts of each author (never IMAP drafts) with their revision, `maildraftfile` their
-- attachments. `mailsend` is one send attempt of exactly one draft revision (unique), with its state, the private copy
-- of the prepared message and the state of the copy on the mail server; `mailsendlink` the ERP objects a sent message
-- was assigned to. Existing data gets no rights, drafts, attempts or copy jobs.
ALTER TABLE `mailboxuser`
  ADD COLUMN `cansend` tinyint(1) NOT NULL DEFAULT 0 AFTER `canwork`;
ALTER TABLE `mailbox`
  ADD COLUMN `sendmode` varchar(8) CHARACTER SET ascii DEFAULT NULL AFTER `failures`,
  ADD COLUMN `sendaddress` varchar(254) DEFAULT NULL AFTER `sendmode`,
  ADD COLUMN `sendername` varchar(255) DEFAULT NULL AFTER `sendaddress`,
  ADD COLUMN `sendsignature` text DEFAULT NULL AFTER `sendername`,
  ADD COLUMN `smtphost` varchar(255) DEFAULT NULL AFTER `sendsignature`,
  ADD COLUMN `smtpport` smallint(5) unsigned DEFAULT NULL AFTER `smtphost`,
  ADD COLUMN `smtpauth` tinyint(1) NOT NULL DEFAULT 1 AFTER `smtpport`,
  ADD COLUMN `smtpsecure` varchar(8) CHARACTER SET ascii DEFAULT NULL AFTER `smtpauth`,
  ADD COLUMN `smtpuser` varchar(255) DEFAULT NULL AFTER `smtpsecure`,
  ADD COLUMN `smtpcredential` varchar(1024) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `smtpuser`,
  ADD COLUMN `sendbinding` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `smtpcredential`,
  ADD COLUMN `sendauthorizedby` int(11) DEFAULT NULL AFTER `sendbinding`,
  ADD COLUMN `sendauthorized` datetime DEFAULT NULL AFTER `sendauthorizedby`,
  ADD COLUMN `sentcopy` tinyint(1) NOT NULL DEFAULT 0 AFTER `sendauthorized`,
  ADD COLUMN `sentfolderid` int(11) DEFAULT NULL AFTER `sentcopy`;
CREATE TABLE `maildraft` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `userid` int(11) NOT NULL,
  `mailboxid` int(11) DEFAULT NULL,
  `kind` varchar(8) CHARACTER SET ascii NOT NULL,
  `sourceid` int(11) DEFAULT NULL,
  `sourceseen` int(11) NOT NULL DEFAULT 0,
  `recipients` text DEFAULT NULL,
  `cc` text DEFAULT NULL,
  `bcc` text DEFAULT NULL,
  `subject` text DEFAULT NULL,
  `body` mediumtext DEFAULT NULL,
  `targets` varchar(1024) CHARACTER SET ascii DEFAULT NULL,
  `state` varchar(12) CHARACTER SET ascii NOT NULL DEFAULT 'open',
  `revision` int(10) unsigned NOT NULL DEFAULT 1,
  `created` datetime NOT NULL,
  `modified` datetime NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  KEY `user_state` (`clientid`, `userid`, `state`, `modified`),
  CONSTRAINT `maildraft_client` FOREIGN KEY (`clientid`) REFERENCES `client` (`id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE `maildraftfile` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `draftid` int(11) NOT NULL,
  `mailattachmentid` int(11) DEFAULT NULL,
  `filename` varchar(255) NOT NULL,
  `contenttype` varchar(129) CHARACTER SET ascii NOT NULL,
  `size` int(10) unsigned NOT NULL,
  `sha256` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `path` varchar(512) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `draft` (`clientid`, `draftid`),
  CONSTRAINT `maildraftfile_draft` FOREIGN KEY (`clientid`, `draftid`) REFERENCES `maildraft` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE `mailsend` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `userid` int(11) NOT NULL,
  `draftid` int(11) NOT NULL,
  `revision` int(10) unsigned NOT NULL,
  `fingerprint` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `mailboxid` int(11) DEFAULT NULL,
  `kind` varchar(8) CHARACTER SET ascii NOT NULL,
  `sourceid` int(11) DEFAULT NULL,
  `emailmessageid` int(11) DEFAULT NULL,
  `state` varchar(12) CHARACTER SET ascii NOT NULL,
  `error` varchar(64) CHARACTER SET ascii DEFAULT NULL,
  `rejected` text DEFAULT NULL,
  `messageid` varchar(512) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `rawpath` varchar(512) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `rawsize` int(10) unsigned DEFAULT NULL,
  `rawsha256` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `copystate` varchar(8) CHARACTER SET ascii DEFAULT NULL,
  `copymailboxid` int(11) DEFAULT NULL,
  `copyfolder` varchar(255) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL,
  `copyuidvalidity` int(10) unsigned DEFAULT NULL,
  `copyuidnext` int(10) unsigned DEFAULT NULL,
  `copyuid` int(10) unsigned DEFAULT NULL,
  `copyattempts` tinyint(3) unsigned NOT NULL DEFAULT 0,
  `copychanged` datetime DEFAULT NULL,
  `mailmessageid` int(11) DEFAULT NULL,
  `created` datetime NOT NULL,
  `handoff` datetime DEFAULT NULL,
  `finished` datetime DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `client_id` (`clientid`, `id`),
  UNIQUE KEY `draft_revision` (`clientid`, `draftid`, `revision`),
  KEY `user_created` (`clientid`, `userid`, `created`),
  KEY `source_send` (`clientid`, `sourceid`, `id`),
  KEY `copy_due` (`copystate`, `clientid`, `copymailboxid`),
  KEY `copy_location` (`clientid`, `copymailboxid`, `copyfolder`(64), `copyuidvalidity`, `copyuid`),
  CONSTRAINT `mailsend_draft` FOREIGN KEY (`clientid`, `draftid`) REFERENCES `maildraft` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE `mailsendlink` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `mailsendid` int(11) NOT NULL,
  `targettype` varchar(16) CHARACTER SET ascii NOT NULL,
  `targetclientid` int(11) NOT NULL,
  `targetid` int(11) NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `send_target` (`clientid`, `mailsendid`, `targettype`, `targetclientid`, `targetid`),
  KEY `target_send` (`targetclientid`, `targettype`, `targetid`, `clientid`, `mailsendid`),
  CONSTRAINT `mailsendlink_send` FOREIGN KEY (`clientid`, `mailsendid`) REFERENCES `mailsend` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
