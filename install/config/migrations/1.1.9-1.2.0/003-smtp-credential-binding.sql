-- Inbound email: records which server, port, transport and account a stored sending password was entered for.
-- The inbox reuses a sending password only while this binding still matches. Existing passwords stay unbound
-- until they are saved again; no data is changed and no password is read or copied.
ALTER TABLE `user`
  ADD COLUMN `smtpbinding` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `smtppass`;

ALTER TABLE `config`
  ADD COLUMN `smtpbinding` char(64) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `smtppass`;
