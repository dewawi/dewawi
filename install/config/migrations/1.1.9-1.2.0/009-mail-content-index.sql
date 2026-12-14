-- Inbound email retrieval: every new server copy is compared with the stored messages of its mailbox by content
-- (SHA-256 and size) to link a message moved between folders or imported before. Without an index that comparison
-- reads the whole mailmessage table for each copy. The index serves it per tenant and mailbox. No data is changed.
ALTER TABLE `mailmessage`
  ADD KEY `mailbox_content` (`clientid`, `mailboxid`, `rawsha256`);
