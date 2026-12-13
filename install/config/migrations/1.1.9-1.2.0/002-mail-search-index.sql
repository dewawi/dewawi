-- Inbound email search: the full-text index no longer covers the stored JSON address lists, whose
-- field names would match every message. Recipient and CC names and addresses are part of searchtext,
-- which the mail worker fills for existing messages. No data is changed.
ALTER TABLE `mailmessage`
  DROP KEY `mail_search`,
  ADD FULLTEXT KEY `message_search` (`subject`, `fromname`, `fromaddress`, `searchtext`);
