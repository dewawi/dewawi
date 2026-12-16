-- A copy of a sent message is written to the Sent folder only on the basis it was planned on: `mailsend.copybinding`
-- records the account of the target mailbox when sending (tenant, mailbox, type, owner, address, IMAP server, port,
-- security and user), so the mail worker never writes an older copy into a changed account. Existing attempts keep NULL
-- and are not written anymore. It changes no data.
ALTER TABLE `mailsend`
  ADD COLUMN `copybinding` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `copyfolder`;
