-- The progress of a check of existing messages keeps what it did for a message that is checked again later on its own.
-- `mailai.bulkstate` is the state the message had in its check of existing messages (done, failed, manual, discarded)
-- when a later request took it over; NULL while the message is still the check's own. Existing items get none: their
-- history is not known, nothing is derived for them.
ALTER TABLE `mailai`
  ADD COLUMN `bulkstate` varchar(16) CHARACTER SET ascii DEFAULT NULL AFTER `bulkid`;
