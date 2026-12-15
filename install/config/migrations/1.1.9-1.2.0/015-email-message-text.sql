-- Sent email messages keep their complete addresses and subject: `emailmessage.recipient`, `cc`, `bcc` and `subject`
-- become text columns instead of 255 characters, and the stored texts (`sender`, `recipient`, `cc`, `bcc`, `replyto`,
-- `subject`, `body`) use utf8mb4 with the named collation utf8mb4_general_ci (never the server's default), so a reply
-- quoting a message with characters outside the Basic Multilingual Plane is stored exactly as it is sent instead of
-- being refused. Existing values are kept unchanged (utf8 is a subset of utf8mb4). The table is rebuilt once; the
-- runtime grows with the number of stored messages.
ALTER TABLE `emailmessage`
  MODIFY `sender` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  MODIFY `recipient` text CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  MODIFY `cc` text CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  MODIFY `bcc` text CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  MODIFY `replyto` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  MODIFY `subject` text CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL,
  MODIFY `body` longtext CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci DEFAULT NULL;
