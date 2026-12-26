-- Replies prepared without a request: `mailsuggest.origin` says why a suggestion was written without the user asking
-- (review: after the AI check; assign: after taking or assigning the message; NULL: asked for), `mailaiaccess.autosuggest`
-- is the company's switch and `mailbox.autosuggest` the mailbox's; both off for every company and mailbox.
-- Columns at the table ends without index; no data changes.
ALTER TABLE `mailsuggest` ADD COLUMN `origin` varchar(16) CHARACTER SET ascii DEFAULT NULL;
ALTER TABLE `mailaiaccess` ADD COLUMN `autosuggest` tinyint(1) NOT NULL DEFAULT 0;
ALTER TABLE `mailbox` ADD COLUMN `autosuggest` tinyint(1) NOT NULL DEFAULT 0;
