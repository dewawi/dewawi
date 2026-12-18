-- What a reply suggestion was written from. `mailsuggest.basis` holds the SHA-256 of the conversation exactly as it
-- was passed along (the messages and answers on the line of the message, their own texts, how many were left out), so
-- the page and the take compare contents instead of times; NULL until a suggestion is written. Suggestions written
-- before this column have none and count as written on a changed basis (asked anew on request); no data changes.
ALTER TABLE `mailsuggest`
  ADD COLUMN `basis` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `guideline`;
