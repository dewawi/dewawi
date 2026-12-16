# eBay credentials and the SFTP upload server

The eBay module uploads the item file (`files/ebay/<tenant>/product-<eBay user>.zip`) to
the eBay SFTP server of each account (`ebay/index/upload`). Since 1.2.0 the stored
credentials of an account are only kept encrypted. The SFTP password is sent only to a
server that has proved the key an administrator confirmed for it.

## Components

| Part | Responsibility |
| --- | --- |
| `library/DEEC/Ebay/Credentials.php` | Encryption, state, inventory and conversion of the stored eBay secrets; saving the upload server. |
| `library/DEEC/Ebay/Sftp.php` | Server key fingerprint, confirmed key, key retrieval without login, upload with the host key check before the login. |
| `library/DEEC/Mail/Credentials.php` | The single installation key `configs/mail-credentials.key`; eBay uses purpose `ebay` (key derivation id 2). |
| `application/modules/ebay/controllers/AccountController.php` | `view`, POST `server` and POST `hostkey` (administrators only). |
| `application/cli/ebay-credentials.php` | Operator tool: inventory and conversion. |

## Stored values (migration `1.1.9-1.2.0/008-ebay-credentials.sql`)

| Secret | Earlier plaintext column | Encrypted column | Bound to |
| --- | --- | --- | --- |
| SFTP password | `ftptoken` | `ftpcredential` | tenant, account, server, port and login |
| eBay token | `token` | `tokencredential` | tenant and account |
| Certificate ID | `certid` | `certcredential` | tenant, account and application ID (`appid`) |

`ftphostkey` holds the confirmed server key as `<host> <port> <type> SHA256:<fingerprint>`.
The token and certificate ID are not read by the current code; they are encrypted so that
no plaintext copy remains. `devid` and `appid` are identifiers, not secrets.

Encryption uses format v2 of `DEEC_Mail_Credentials::seal()` (XChaCha20-Poly1305) with a
key derived for the purpose `ebay` from the installation key. The binding is part of the
authenticated data: a value cannot be opened for another tenant, account, secret type,
server, port, login or purpose (SMTP, IMAP). Existing SMTP and IMAP ciphertexts and the key
file are unchanged. While any mail or eBay ciphertext exists, a missing key is never
replaced by a new one (`DEEC_Mail_Credentials::stored()`); restore it from the backup.

A stored plaintext value is never used: until it is converted the upload reports
"conversion pending". A ciphertext that does not open (other settings, changed or damaged
value) is reported as "enter the password again"; a missing or unreadable key as "key
missing". No state falls back to the plaintext.

## Setting up the upload server

Administrators open *eBay → Konten*, column *Upload-Server*, link *Einrichten*:

1. Enter server, port (default 22), user name and password, then *Speichern*. The password
   field is write-only; leave it empty to keep the stored password. A changed server, port
   or user name requires the password again, so a password never follows other settings.
2. After saving, DEWAWI connects without credentials and shows the key the server proved
   (type and `SHA256:` fingerprint, as `ssh-keygen -l` shows it). Compare it with the
   fingerprint your provider publishes and choose *Diesem Schlüssel vertrauen*. The
   confirmation applies only to exactly that server and port and only to the key fetched in
   the same session within 15 minutes.
3. The overview (*eBay → Übersicht*) offers *Hochladen* once the server is ready; otherwise
   it shows the state and, for administrators, the setup link.

On every upload the key is checked before the login. An unknown, unconfirmed or changed key
stops the upload before any credential is sent ("Der Upload-Server hat sich mit einem anderen
als dem bestätigten Schlüssel gemeldet"). For a legitimate key change, fetch the key again
on the setup page; the page marks it as differing from the confirmed key and it can be
confirmed again. There is no option to skip the check. Changing server or port removes the
confirmation.

Connections follow the network policy of the mail connections (`DEEC_Mail_NetworkPolicy`):
every address of the server name must be public unless `configs/mail.ini` (`[network] allow`)
permits its network, and the connection uses the checked address.

## SFTP library (phpseclib)

The upload and the key retrieval use phpseclib 3 (`phpseclib/phpseclib`, at least 3.0.59;
the exact version is locked in `composer.lock`). It is a Composer runtime dependency in
`vendor/`, which installation packages contain: the server needs no Composer, SSH access or
operating system package, and a phpseclib of the operating system (`/usr/share/php`) is
not used. `DEEC_Ebay_Sftp` loads `vendor/autoload.php` only for the upload and the key
retrieval; the item file (*Aktualisieren*) does not need it. Source checkouts install it
with `composer install --no-dev --prefer-dist --no-scripts`.

`getServerPublicHostKey()` verifies the server's signature over the key exchange; the
fingerprint is compared before the login, which runs on the same connection. If phpseclib
reconnects during the login, the server must present the same key again, otherwise
phpseclib stops without sending the password. The minimum 3.0.59 excludes the 3.0.x
versions with published security advisories (`composer audit`). A connection waits up to
15 seconds for the server; a server that accepts the connection but never identifies itself
is given up after about 30 seconds. Without `vendor/` (incomplete upload of the package) the setup page,
uploads and key retrieval report that the installation is incomplete.

## Converting values of earlier versions

Values stored in plaintext before 1.2.0 are converted

- automatically inside the update maintenance after the database update (both database
  and shared update mode). Maintenance ends only after every plaintext value awaiting
  conversion is converted: if the conversion cannot run (key missing or unusable, a
  parallel conversion, failed verification), the update page and the terminal report
  it and maintenance stays active until the cause is fixed and the release is repeated.
  Values the conversion keeps by design (`owner`, `inconsistent_kept`, `too_long`) are
  shown as open items that the release accepts explicitly; or
- by the operator:

```
php application/cli/ebay-credentials.php --mode=inventory
php application/cli/ebay-credentials.php --mode=convert --execute=<inventory_sha256>
```

The inventory lists tenant, account, type, state and a fingerprint of the binding, never
a secret. The conversion runs only for exactly the reviewed inventory, under a named lock,
row by row: each value is encrypted for its current binding, opened and compared, and
only then are the ciphertext and the removal of the plaintext written together. An
interrupted run leaves every row converted or unchanged and can be repeated. A plaintext
beside a ciphertext is removed only when the ciphertext holds the same value
(`inconsistent_kept` otherwise); values too long for the column are reported as
`too_long` and stay. Add `--maintenance=<id>` to run inside an active update maintenance.
Ordinary requests, cron jobs and synchronizations never convert.

The first encrypted value of an installation without a key creates
`configs/mail-credentials.key`; include it in the backup.

Converted SFTP passwords remain unused until an administrator confirmed the server key.

## Tests

`python3 tests/security/ebay-credentials-db.py` (isolated MariaDB, simulated SFTP clients;
no network), `python3 tests/security/ebay-sync-db.py` and
`python3 tests/security/ebay-credentials-http.py` (Apache, setup pages and upload, Chromium
when `chromedriver` is available).

With the real phpseclib of `vendor/` against the isolated loopback SFTP server
`tests/security/sftp_server.py` (synthetic credentials; requires the Python package
`cryptography` and `ssh-keygen`): `python3 tests/security/ebay-sftp-integration.py`
(fingerprints, key check before the login, changed and unproved keys, reconnects, network
policy, timeouts; compared with the OpenSSH client when installed) and
`python3 tests/security/ebay-upload-http.py` (Apache: key confirmation, item file and
upload end to end). Run them without network access to other hosts.
