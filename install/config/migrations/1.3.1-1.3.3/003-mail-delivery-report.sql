-- Delivery reports (RFC 3464): `mailmessage.deliveryreport` is the outcome a report names for its recipients, read from
-- the Action fields of its message/delivery-status part only: failed (every recipient failed), partial (some failed, the
-- others not), delayed (none failed, one or more delayed) or other (delivered, relayed or expanded only); NULL when the
-- message is no report or its fields cannot be read safely, never from the part type alone. `deliveryfor` is the
-- Message-ID of the reported message from the report's own header part, NULL when none is certain. Both are a hint only:
-- no send state, resend, assignment or done changes. Columns at the table end and one key; no data changes, earlier
-- reports stay unset.
ALTER TABLE `mailmessage` ADD COLUMN `deliveryreport` varchar(16) CHARACTER SET ascii DEFAULT NULL, ADD COLUMN `deliveryfor` varchar(512) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL, ADD KEY `mailbox_deliveryfor` (`clientid`, `mailboxid`, `deliveryfor`);
