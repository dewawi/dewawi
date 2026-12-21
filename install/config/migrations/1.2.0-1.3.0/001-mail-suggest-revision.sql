-- Revising a reply suggestion: `notes` keeps the user's earlier instructions for the suggestion (a JSON list, at most
-- 8 entries of up to 300 characters), so a revision keeps what the user stated before; `previous` keeps the version
-- before the current text (at most 3000 characters), to compare their figures and to replace exactly that version in a
-- draft while it is unchanged there. Both start empty and belong to the user's own row; no data changes.
ALTER TABLE `mailsuggest` ADD `notes` text DEFAULT NULL, ADD `previous` text DEFAULT NULL;
