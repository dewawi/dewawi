-- Confirmed assignments of stored email messages to contacts and ERP objects. A link belongs to the message of the mail
-- tenant (`clientid`, `mailmessageid`) and names a fixed target type with the tenant that owned the target data when it
-- was linked (`targetclientid`) and the internal ID of the target (never a contact or document number). Links grant no
-- access: reading still needs the message and the target. Suggestions are not stored; old messages get no links.
-- `mailmessagelinklog` records who linked, corrected and removed which target, without texts or addresses.
-- `mailbox_inreplyto` finds replies to a message for the conversation view without reading the message stock.
CREATE TABLE `mailmessagelink` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `mailmessageid` int(11) NOT NULL,
  `targettype` varchar(16) CHARACTER SET ascii NOT NULL,
  `targetclientid` int(11) NOT NULL,
  `targetid` int(11) NOT NULL,
  `created` datetime NOT NULL,
  `createdby` int(11) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `message_target` (`clientid`, `mailmessageid`, `targettype`, `targetclientid`, `targetid`),
  KEY `target_message` (`targetclientid`, `targettype`, `targetid`, `clientid`, `mailmessageid`),
  CONSTRAINT `mailmessagelink_message` FOREIGN KEY (`clientid`, `mailmessageid`) REFERENCES `mailmessage` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
CREATE TABLE `mailmessagelinklog` (
  `id` int(11) NOT NULL AUTO_INCREMENT,
  `clientid` int(11) NOT NULL,
  `mailmessageid` int(11) NOT NULL,
  `action` varchar(16) CHARACTER SET ascii NOT NULL,
  `targettype` varchar(16) CHARACTER SET ascii NOT NULL,
  `targetclientid` int(11) NOT NULL,
  `targetid` int(11) NOT NULL,
  `actor` int(11) NOT NULL,
  `created` datetime NOT NULL,
  PRIMARY KEY (`id`),
  KEY `message_created` (`clientid`, `mailmessageid`, `created`),
  CONSTRAINT `mailmessagelinklog_message` FOREIGN KEY (`clientid`, `mailmessageid`) REFERENCES `mailmessage` (`clientid`, `id`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
ALTER TABLE `mailmessage`
  ADD KEY `mailbox_inreplyto` (`clientid`, `mailboxid`, `inreplyto`);
