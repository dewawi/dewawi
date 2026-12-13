-- Encrypted SMTP passwords: one ciphertext column per stored sending account (user, tenant settings, shop).
-- New passwords are stored only here, bound to owner and endpoint. Existing plaintext passwords stay unchanged
-- until the separately approved conversion (application/cli/smtp-credentials.php); no data is changed here.
ALTER TABLE `user`
  ADD COLUMN `smtpcredential` varchar(1024) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `smtpbinding`;

ALTER TABLE `config`
  ADD COLUMN `smtpcredential` varchar(1024) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `smtpbinding`;

ALTER TABLE `shop`
  ADD COLUMN `smtpcredential` varchar(1024) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `smtppass`;
