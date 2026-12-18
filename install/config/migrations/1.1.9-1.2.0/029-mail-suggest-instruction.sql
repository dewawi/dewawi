-- The note a user may give for one suggested reply. `mailsuggest.instruction` holds it (at most 300 characters, checked
-- for credentials before it is stored) with the suggestion it was requested for, so the worker passes it along and the
-- page names it; NULL without a note. Existing suggestions get none; no data changes.
ALTER TABLE `mailsuggest`
  ADD COLUMN `instruction` varchar(300) DEFAULT NULL AFTER `tone`;
