-- eBay upload credentials: the SFTP password, the eBay token and the certificate ID are stored only encrypted
-- (DEEC_Mail_Credentials, purpose 'ebay'), bound to tenant and account and, for the SFTP password, to server, port and
-- login. `ftphostkey` records the server key an administrator confirmed for exactly that server and port; an upload
-- sends no credential to a server without it. Existing plaintext values stay unchanged until the conversion
-- (DEEC_Ebay_Credentials, inside the update maintenance or application/cli/ebay-credentials.php); no data is changed here.
ALTER TABLE `ebayaccount`
  ADD COLUMN `ftpcredential` varchar(1024) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `ftpusername`,
  ADD COLUMN `ftphostkey` varchar(512) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `ftpcredential`,
  ADD COLUMN `tokencredential` text CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `token`,
  ADD COLUMN `certcredential` varchar(1024) CHARACTER SET ascii COLLATE ascii_bin DEFAULT NULL AFTER `certid`;
