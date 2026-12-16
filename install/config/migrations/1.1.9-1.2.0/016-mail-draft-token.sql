-- A message begun in the mail editor is sent at most once even before its first save: every editor names its message
-- with a random key (`maildraft.token`), unique per tenant and author (`user_token`), so repeated or parallel first
-- requests of the same editor find the one draft created instead of creating a second one. Existing drafts keep NULL
-- (they are known by their id). It changes no data.
ALTER TABLE `maildraft`
  ADD COLUMN `token` char(32) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `sourceseen`,
  ADD UNIQUE KEY `user_token` (`clientid`, `userid`, `token`);
