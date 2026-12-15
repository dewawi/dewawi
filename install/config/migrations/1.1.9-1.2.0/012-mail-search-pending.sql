-- Search text backfill of the mail worker: the index `mailmessage.search_pending` on the first character of
-- `searchtext` lets each worker start find the messages still without search text (NULL) directly, instead of reading
-- the whole message table every minute although the index is long complete. An empty search text marks a message
-- without visible text and is not selected again. It changes no data.
ALTER TABLE `mailmessage`
  ADD KEY `search_pending` (`searchtext`(1));
