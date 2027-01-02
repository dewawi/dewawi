# Email: inbox (E1A, E1B, E1B.4, E1C.1, E1C.2, E1C.3, E2), writing (E3), AI hints (E4.1, E4.1a, E4.1b) and stored SMTP passwords (E1B.2, E1B.3)

E1A is the foundation of the integrated email workspace: inbound messages are
stored per mailbox and tenant and can be read in DEWAWI (`/mail`). E1B adds
read-only IMAP retrieval of the INBOX, mailbox setup, per-user read state,
search and filters (see [IMAP mailboxes](#imap-mailboxes-e1b)). E1B.2 encrypts the
stored SMTP passwords and checks every authenticated send (see
[SMTP passwords](#smtp-passwords-e1b2)). E1B.4 retrieves every minute and fetches
only new server copies between complete comparisons (see [Worker](#worker) and
[Architecture decisions](#architecture-decisions-e1b4)). E1C.1 keeps the read state of
personal mailboxes in step with the mail server in both directions (see
[Read state synchronization](#read-state-synchronization-e1c1)). E1C.2 takes over the
folder structure of the account and retrieves further folders such as Sent and Archive
(see [Folders](#folders-e1c2)). E1C.3 lets the members of a shared mailbox work on its
requests together: open, in progress (with the employee responsible) and done (see
[Shared processing](#shared-processing-e1c3)). E2 assigns stored messages to contacts and
ERP records, shows them in the communication history of the contact or record and groups
conversations (see [Assignments, history and conversations](#assignments-history-and-conversations-e2)).
E3 writes, replies and forwards with private drafts and sends exactly once through the existing
outgoing path (see [Writing, replying and forwarding](#writing-replying-and-forwarding-e3)). E4.1
shows AI hints for messages of shared mailboxes and of personal mailboxes their owners released: category, urgency, need for a reply, a summary and a
next step, produced by the Claude API, switched off by default (see [AI hints](#ai-hints-e41)). Messages, folders and all other flags on the existing IMAP
servers stay unchanged; the only server changes are the read flag of personal mailboxes and,
when switched on, one copy of a sent message in the Sent folder.

## Components

| Part | Responsibility |
| --- | --- |
| `library/DEEC/Mail/Parser.php` | Bounded RFC 5322/MIME reader. Multipart splitting and header field parsing reuse `Zend_Mime_Decode`; RFC 2047 words use `iconv_mime_decode`, charsets `mbstring`/`iconv`. No new dependency. |
| `library/DEEC/Mail/Access.php` | Selected tenant/user context and the navigation check (`hasMailbox`). |
| `library/DEEC/Mail/Html.php` | DOM allowlist sanitizer and the sandbox document for HTML bodies. |
| `application/modules/mail/services/Import.php` | Stores one source for an explicitly chosen mailbox (idempotent). |
| `application/modules/mail/models/Inbox.php` | All reads; enforces tenant and mailbox membership. |
| `application/modules/mail/controllers/IndexController.php` | `index` (list, search, filters), `message` (detail), `attachment` (download), POST `read`/`unread`/`readall`. |
| `tools/mail-import.php` | Local operator CLI: `mailbox-add`, `grant`, `revoke`, `list`, `import`. |
| `tools/mail-secret-candidates.php`, `application/modules/mail/services/SecretCandidates.php` | Read-only evaluation of the AI transfers before 1.3.2 that held credentials ([Transfers before 1.3.2](#transfers-before-132-candidate-evaluation)). |
| `library/DEEC/Mail/Imap.php` | Minimal IMAP client (E1B, E1C.1, E1C.2): TLS/STARTTLS, `LOGIN`/`AUTHENTICATE PLAIN`, `LIST`/`LSUB "" "*"`, `EXAMINE "<folder>"` (`SELECT` only to write read flags), `UID SEARCH`, `UID FETCH … BODY.PEEK[]`, `UID STORE <uids> ±FLAGS.SILENT (\Seen)`; every command passes an allowlist. |
| `application/modules/mail/services/Folders.php` | Folder list parsing, standard folders, the default choice of retrieved folders, display names and the folder tree (E1C.2). |
| `library/DEEC/Mail/NetworkPolicy.php` | Which servers may be contacted and which may receive a stored sending password (`configs/mail.ini`). |
| `library/DEEC/Mail/Credentials.php` | Encrypts stored IMAP passwords (format v1) and other secrets such as SMTP passwords (format v2) with the installation key `configs/mail-credentials.key`. |
| `library/DEEC/Mail/Smtp.php` | Stored SMTP passwords of users, tenants and shops: encryption bound to the sending endpoint, form state, sending settings. |
| `library/DEEC/Mail/SmtpConversion.php`, `application/cli/smtp-credentials.php` | Inventory, conversion, approval and cleanup of stored SMTP passwords (update page and operator tool). |
| `application/modules/mail/services/{Mailbox,Account,Sync}.php` | Setup and rights, password source and reuse authorization, synchronization. |
| `application/modules/mail/controllers/MailboxController.php` | Mailbox overview, setup, status, retrieval actions, members, audit trail. |
| `application/cli/mail-sync.php` | The installation-wide worker (cron, every minute). |
| `application/modules/mail/services/{Ai,AiWorker}.php`, `library/DEEC/Ai/{Provider,Anthropic}.php` | AI hints (E4.1): settings, the data sent, the result contract, the job queue and the HTTPS client for the Claude API. |
| `application/cli/mail-ai.php` | The AI worker (cron, every minute; sends only for companies with an active own access or the operator's release). |

Outgoing mail (`emailmessage`, `emailmessageattachment`, `emailattachment`,
suppressions, calendar dispatch) is neither read nor changed by this module.

## Data model (migration `1.1.8-1.1.9/007-mail-inbox.sql`)

- `mailbox` (`clientid`, `name`, `address`, unique per tenant) – the account; IMAP
  connection settings follow in E1B.
- `mailboxuser` (`clientid`, `mailboxid`, `userid`) – explicit read access.
- `mailmessage` – one received message: mailbox, source identity, parsed headers
  (`messageid`, `inreplyto`, `threadreferences`, sender, JSON recipient lists,
  subject, `sentutc` from `Date`, `receivedutc` from the topmost `Received`
  header, else `Date`, else import time), text/HTML body (stored unsanitized,
  sanitized on display), `parsestatus` `complete`/`partial` with issue codes, and
  the private original (`rawpath`, `rawsize`, `rawsha256`).
- `mailattachment` – metadata per attachment part (ordering, safe filename,
  declared type, disposition, Content-ID, size, SHA-256). Bytes are not stored a
  second time; downloads extract the part from the verified original.

Tenant consistency is enforced by composite foreign keys `(clientid, mailboxid)`
and `(clientid, mailmessageid)`. Tables use `utf8mb4`; the module uses a
`utf8mb4` connection derived from the configured one, so emoji and other 4-byte
characters survive although the application connection uses `utf8`.

### Identity and duplicates

`UNIQUE (clientid, mailboxid, sourcekey)`:

- file import: `sha256("import\0" + sha256(source bytes))` – re-importing the
  same bytes returns the stored message;
- IMAP (prepared for E1B): `sha256("imap\0" + folder + "\0" + UIDVALIDITY + "\0" + UID)`,
  with `folder`, `uidvalidity`, `uid` also stored and indexed.

The content comparison of new IMAP copies (moves, earlier file imports) uses the index
`mailbox_content` (`clientid`, `mailboxid`, `rawsha256`, migration `1.1.9-1.2.0/009`).

`Message-ID` is stored and indexed for threading only; it is not unique (missing
and duplicated IDs are normal). The same source in two mailboxes is two messages.
Concurrent imports of one source yield one row (unique key + reuse of the winner).

## Security boundaries

- Access needs an authenticated user whose selected tenant owns the mailbox and an
  explicit `mailboxuser` row. Administrator status, module permission defaults and
  parent/child tenant sharing grant nothing. Foreign and missing objects both
  return 404.
- The ACL plugin allows only `mail/index/{index,message,attachment,read,unread,readall}`
  and `mail/mailbox/*`; the open default for modules without permission column does
  not apply. Generic delete and object-context endpoints do not know the module.
  Every state change is a POST with the session CSRF token; `message` and
  `attachment` are the only read routes with non-generic names
  (`Application_Plugin_Csrf::READ_ROUTES`).
- HTML: allowlisted elements/attributes/CSS; scripts, event handlers, forms,
  frames, objects, SVG/MathML, `<style>`, `url()`, remote/`cid:` images and
  non-http(s)/mailto links are removed; links get `target=_blank rel=noopener
  noreferrer nofollow`. The result is shown in an `<iframe sandbox srcdoc>` without
  `allow-scripts`/`allow-same-origin` and with CSP `default-src 'none'; img-src data:`.
  A notice tells the user when content was blocked. Plain text is always escaped.
- Attachments are only downloaded (`application/octet-stream`, `attachment`,
  `nosniff`), after size and SHA-256 verification against stored metadata.
  Only strictly valid base64 parts prove the sent bytes: MIME splitting
  normalizes line endings of `7bit`/`8bit`/`binary`/quoted-printable parts, and
  lenient base64 decoding could hide damage. Such parts are recorded with the
  issue code `attachment_unverified` (the message itself stays `complete`), are
  listed without a download link and with an explanation, and the download
  endpoint refuses them with 409. The original stays unchanged in private
  storage; byte-exact extraction for these encodings is a later block. Names
  are reduced to a safe basename (no paths, control/bidi characters, reserved
  characters; max. 150 characters).
- Originals are stored as `files/mail/<shard>/<mailbox>/<xx>/<sha256>.eml`
  (0640, directories 0770, symlinks rejected, atomic link). `.htaccess` denies
  `files/mail`, and the generic stored-file route refuses it.
  Other web servers must deny `files/mail` equivalently (rules for all private areas:
  [File storage](documents.md#file-storage-fileslibrary)). All private files are written and read
  through `DEEC_Storage`. `files/mail` and everything
  below it must be real directories (a link anywhere below the installation is refused)
  that the web server and the worker may both write (same user or a common group):
  the web server writes draft files and every message as sent there before the transport.
- The main value of `Content-Type` and `Content-Disposition` is read before the first
  semicolon, apart from the parameters: `multipart/related; type="text/html"` (HTML with
  embedded images, as PHPMailer and many clients send it) stays a multipart part. A message
  imported before this correction stored such a part whole as HTML (boundaries, part headers,
  encoded content) and did not list its embedded images. It is shown, quoted and forwarded
  from its verified original (`Mail_Model_Inbox::readable()`), without changing what is
  stored; without a readable original the text alternative is shown. Its attachments are found
  in the original by size and SHA-256, so a regular attachment stored at another position is
  still delivered and forwarded with verified bytes. Its search text and attachment list keep
  the old values; nothing is imported again.
- Limits: 20 MiB source, 256 KiB header, 250 parts, depth 12, 100 attachments,
  100 addresses (at most 64 KiB as stored JSON) per header, 4 MiB per text/HTML body. Larger sources are rejected;
  truncated multipart, invalid dates/charsets and limit hits are stored as
  `partial` and shown with a notice.
- Diagnostics contain exception classes and status codes only, never message
  content, SQL values or credentials. The CLI prints identifiers and codes only.

Known limitation: `Application_Plugin_SecurityHeaders` replaces any per-response
`Content-Security-Policy`, so downloads rely on the headers above rather than a
`sandbox` CSP (this also applies to the existing contact file downloads).

## Local setup and import

After migration 007 has been applied through the normal M1/M2G process:

```sh
export DEWAWI_MAIL_DB_PASSWORD=...   # read from the environment only
C="--socket=/run/mysqld/mysqld.sock --database=dewawi --db-user=dewawi"
php tools/mail-import.php mailbox-add $C --client=1 --actor=1 --name=Vertrieb --address=sales@example.invalid
php tools/mail-import.php grant  $C --client=1 --actor=1 --mailbox=1 --member=2
php tools/mail-import.php import $C --client=1 --actor=1 --mailbox=1 --file=/path/message.eml
```

Only regular `.eml` files (no symlinks, at most 100 per call) are accepted.
Members must be active users whose home tenant is the mailbox tenant. There is no
web upload. Use only synthetic or explicitly authorized messages.

### Trial data without a mail server or paid AI

`tests/mail/demo.php` creates a standalone tenant „Demo (künstlich)" in a test installation, so the inbox can be tried
without paid AI calls and without any real mailbox. The tenant has its own administrator `demo-mail` and a team and a
personal mailbox, and holds 37 synthetic messages. The tool writes the AI hints of instruction version 5 for 29 of them
through the normal check of a message, with a scripted local answer. The messages cover sorting, call backs, written
replies, internal work, deadlines (including one across the year change), tidying up, a delivery report, own replies, a
message people wait on and an unanswered message of a known contact. For the first matters of the start view they add an
obligation of today beside five urgent matters without a day, sign-in notices whose link or code ends at a time (the code is never sent to the AI), a pickup the carrier
moved in a reply, a pickup whose day passed without news (*Status prüfen*) and a request sent through a list. To try it, sign in as `demo-mail` and choose
*Alle Posteingänge* or *Demo Team (künstlich)* under *Ordner*: the inbox may open with the personal mailbox, which
has no AI hints.

```sh
APPLICATION_ENV=<section> php tests/mail/demo.php create --test-installation=<database name>
APPLICATION_ENV=<section> php tests/mail/demo.php status --test-installation=<database name>
APPLICATION_ENV=<section> php tests/mail/demo.php remove --test-installation=<database name>
```

- **Refusals:** the tool refuses with `APPLICATION_ENV` unset or `production`, and unless `--test-installation` names the
  database of that section of `configs/database.ini`. It also refuses when the tenant or a user `demo-mail` already
  exists.
- **Password:** `create` asks for the password of `demo-mail` twice at a hidden prompt. It must meet the password rules
  and is stored only as a hash.
- **Account limits:** `demo-mail` is an administrator of the demo tenant only. It is no system operator, and the demo
  tenant has no parent or child tenants, so the account can switch to no other tenant.
- **AI access:** the demo tenant's AI access holds a marker, not a key. „Jetzt prüfen", the AI worker and the key test
  therefore end with the hint that the key is unavailable and send nothing.
- **No mail server:** the mailboxes have no IMAP or SMTP server and retrieval is off. Tidy-up suggestions, groups,
  doubts and marks can be reviewed in full, but the buttons for moving do not appear. Without a sender the buttons for
  replying and forwarding do not appear either, so no reply can be drafted in the demo tenant. Enter no SMTP or IMAP
  access and no own AI key in the demo tenant: with a key, its checks would become paid calls.
- **Personal mailbox:** its messages show no AI hints, because a personal mailbox gets them only with its own server
  connection and its owner's release.
- **Removal:** `remove` deletes every row of the demo tenant and its mail files. It refuses while the tenant has another
  user, a mailbox with an address outside `demo.invalid`, or a parent or child tenant. Anything else entered in the demo
  tenant by hand, such as contacts or documents, is deleted with it; files uploaded in other areas stay on disk.

The output names identifiers and counts only. `tests/mail/demo_check.php` checks these rules as part of `tests/mail/run.py`.

## IMAP mailboxes (E1B)

### Setup and rights

- **Personal mailbox**: set up by its owner under *E-Mail → Postfächer verwalten*
  in the account's own (home) tenant. Requires the permission *E-Mail → Postfächer*
  (`permission.mail`, actions add/edit); new installations and existing users have
  no grant. The owner is the only member.
- **Shared mailbox**: set up by tenant administrators in their home tenant; members
  are assigned explicitly. Administrators assigning themselves must confirm it
  separately; this is recorded as `member_self_added`.
- Administrators see name, address, owner and status of every mailbox of their
  tenant and may pause personal mailboxes, but administrator status never grants
  reading messages. Mail is used only in the account's own (home) tenant: tenant
  switching grants no reading, setup or administration, and memberships an account
  keeps after a move to another home tenant give no access there.
- Removing a mailbox hides it and stops retrieval; stored messages are kept.
  Setting it up again with the same address restores it. An inactive owner stops
  retrieval of a personal mailbox (`owner_inactive`).
- A mailbox stays bound to its email account. Password, name, port and transport
  changes keep it. A changed IMAP host or account name (also when restoring a
  removed or paused mailbox) is accepted only if the connection test proves the
  same account: same UIDVALIDITY and, for up to five of the newest retrieved
  messages, identical size and SHA-256 at the same UID (fetched read-only with
  `BODY.PEEK[]`) in the INBOX or, when it holds no retrieved message, in another
  retrieved folder. Otherwise the change is refused (`MAIL_SETUP_ACCOUNT_CHANGED`) and
  messages, members and read states stay with the previous account. A mailbox
  without retrieved IMAP messages in any folder (e.g. E1A imports only) may change
  freely; the state and skip marks of all its folders are reset. Account changes wait for the retrieval
  lock (`MAIL_SETUP_BUSY` after 5 s), so a running worker never mixes accounts.
- `mailboxlog` records creation, changes, connection settings, authorizations,
  pause/resume, removal and membership changes with actor and UTC time; it never
  contains passwords or message content. A membership change is logged only when it took
  effect, in the same transaction (adding an existing member again or removing a missing one
  logs nothing).

The form needs only the address and, if necessary, the password. The server is
suggested from the stored SMTP host (`smtp.` → `imap.`, same host), the domain's
`_imaps._tcp` SRV record, then `imap.`/`mail.` + domain, port 993/TLS; each
suggestion is checked with a TLS handshake and `CAPABILITY` only (no login,
about 20 s in total). Saving connection data runs one connection test (login,
`EXAMINE INBOX`, logout; POST with CSRF, at most 5 per user and 10 minutes);
nothing is stored when it fails.

### Providers and authentication

Only TLS (port 993) or STARTTLS (port 143) with password authentication
(`LOGIN`, `AUTHENTICATE PLAIN`) is supported, with certificate and host name
verification. Servers that offer neither, or only after a failed STARTTLS, are
rejected. Providers that allow only OAuth2 (e.g. Microsoft Exchange Online) are
reported as „Dieser Anbieter erlaubt keine Anmeldung mit Passwort; die dafür
nötige Anmeldung (OAuth2) wird noch nicht unterstützt.“ Providers that need an
app password (Gmail, iCloud, many with two-factor authentication) work with that
app password. POP3, IDLE and folders other than `INBOX` are not supported.

### Passwords

- A password entered for the mailbox is encrypted with XChaCha20-Poly1305
  (libsodium) using the installation key `configs/mail-credentials.key`, bound to
  tenant, mailbox and key version, and to the server/user it was entered for: a
  changed server or user name requires entering it again. The form never shows
  it; „Leer lassen, um das gespeicherte Passwort beizubehalten“. Passwords may have
  at most 725 bytes (`DEEC_Mail_Credentials::MAX_PASSWORD`), the longest whose
  ciphertext fits `mailbox.credential`; longer input is refused before any server
  contact (`MAIL_SETUP_PASSWORD_TOO_LONG`).
- The stored SMTP password (user or tenant settings) is reused only while it is
  readable for exactly the current SMTP endpoint: it is stored encrypted and bound
  to owner (user or tenant), SMTP host, port, transport and exact account name
  (see [SMTP passwords](#smtp-passwords-e1b2)). Host names alone prove nothing: an
  SMTP host, port, transport or account changed without entering the password
  again makes it unreadable for the new settings, and it is no longer offered, sent
  or used by the worker. It is reused only for exactly the same host name and
  account name (compared exactly, never case-folded), or for a server pair listed
  in `configs/mail.ini` (`[trust] map[]`), and only after the owner/administrator
  authorized it. Any change of the SMTP host, SMTP user or IMAP endpoint suspends
  retrieval with „Bitte Zugangsdaten bestätigen“ until it is authorized again; a
  changed password of the same account stays authorized. Otherwise the form asks:
  „Für diesen Server bitte das Passwort des Postfachs eingeben.“ SMTP passwords
  that are not yet converted, or converted without approval, are not reused until
  their owner enters them again.
- The key file is created on the first stored password (mode 0600). It is ignored
  by Git, never part of the source code archive of a release and denied over HTTP with the rest of
  `configs/`. **Back it up together with the database** and keep it when updating
  files.
- If the key is missing while encrypted passwords exist, DEWAWI never creates a
  replacement silently (that would make a later restore of the right key fail for
  newly saved passwords). Retrieval stops with „Zugangsdaten bitte neu eingeben“,
  and saving a new password is refused before any connection test with a message
  to contact the operator. The operator restores the key from the backup. Only if
  no backup of the key exists, the operator deliberately discards the unreadable
  ciphertexts, after which a new key is created with the next saved password and
  every affected mailbox asks for its password:

  ```sql
  UPDATE mailbox SET credential = NULL, credentialkey = NULL WHERE credential IS NOT NULL;
  UPDATE user SET smtpcredential = NULL WHERE smtpcredential IS NOT NULL;
  UPDATE config SET smtpcredential = NULL WHERE smtpcredential IS NOT NULL;
  UPDATE shop SET smtpcredential = NULL WHERE smtpcredential IS NOT NULL;
  ```

  Afterwards every affected user and administrator enters the SMTP password again;
  shop passwords are stored again with `smtp-credentials.php --mode=store`.

### SMTP passwords (E1B.2)

SMTP passwords are stored in three places: the personal settings of a user
(`user`), the tenant settings (`config`, the first row of a tenant) and shops
(`shop`, tab *Einstellungen* of the shop administration). From 1.2.0 they are stored only
encrypted in `smtpcredential` (migration `1.1.9-1.2.0/004`); `smtppass` is no
longer written or read for sending.

- **Encryption.** XChaCha20-Poly1305 (libsodium) with a random nonce, format
  `v2:`; the key for SMTP is derived from the installation key for this purpose
  only (`sodium_crypto_kdf`, purpose `smtp`), so an IMAP or later OAuth2/AI secret
  can never be read as an SMTP password and vice versa. The ciphertext is bound
  to source (user, tenant, shop), tenant, owner and the endpoint the sending code
  really uses: canonical host, port, transport and exact account name. Users and
  shops always send over port 465 with TLS; for the tenant the configured port and
  transport count, and a login without TLS is never used (an empty transport with
  login means STARTTLS is required). A copied ciphertext, a changed server, port,
  transport or account, another owner or another tenant make it unreadable: the
  password must then be entered again. Wrong keys and manipulated values are
  indistinguishable and treated the same way. IMAP passwords (format v1) remain
  readable unchanged.
- **Forms.** The password field is always empty; below it the state is shown:
  „Ein Passwort ist verschlüsselt gespeichert. Leer lassen, um es beizubehalten.“,
  „Bitte Passwort erneut eingeben …“ when it does not apply to the current server
  settings, or a hint to inform the operator when the key is unusable. An empty
  field keeps the stored password; „Gespeichertes Passwort entfernen“ (only shown
  when one is stored) removes it. A new password is encrypted for the server
  settings saved at the same time; passwords up to 725 bytes (multibyte allowed)
  are accepted. Passwords, ciphertexts and the binding are never part of the
  session, page, JSON responses, exports or logs.
- **Sending.** Every send (quotes and other documents, contact emails, campaigns,
  calendar, shop notifications) reads the password only for the current endpoint
  and stops with a plain message otherwise („Für den E-Mail-Versand ist kein
  SMTP-Passwort gespeichert …“, „Bitte das SMTP-Passwort in den E-Mail-Einstellungen
  erneut eingeben …“). A login is only attempted over TLS with certificate and
  host-name verification (TLS 1.2 or newer, no downgrade to an unencrypted
  connection) to a server the network policy allows: public addresses and the SMTP
  ports 465, 587 and 25 by default; internal relays and other ports only through
  `configs/mail.ini` (`allow[]`, `smtpports[]`, `cafile`). The resolved address is
  pinned for the connection. Sending without login (internal relays) is unchanged.
  Email suppressions and recipient checks are applied first.
- **Personal settings** show server, account and password only: personal mail
  is always sent with login over port 465 with SSL/TLS (shown below the server
  field). The former „Auth“ and „Secure“ fields had no effect and are no longer
  shown or accepted; stored values stay untouched in the database.
- **Shops.** Administrators with the existing right to edit the shop set server,
  account and password in the tab *Einstellungen* (sending over port 465 with
  SSL/TLS), with the same rules as above; the shop row is read in the tenant
  context of the request. Shop copies never take over the password (the model
  returns only its state), so a copy needs its own. Operators can still store a
  shop password without the interface:

  ```sh
  printf '%s\n' "$PASSWORD" | php application/cli/smtp-credentials.php --mode=store --source=shop --id=3
  ```

- **Autosave.** After a change of server, account or password the password field
  empties and its description shows the state for the saved settings at once (for
  example „Bitte Passwort erneut eingeben …“ after a server change). Errors are
  shown at the field: password too long (725 bytes; umlauts and emoji count
  several bytes), account incomplete (server and account first), key unavailable.

#### Passwords stored before 1.2.0 (conversion during the update)

The old plaintext passwords are never used by the new code, neither before nor
after migration 004: until they are converted, authenticated sending of the
affected accounts stops (before 004 they read as unavailable, and a new password
cannot be stored until the update ran; other settings still save). Web requests,
sign-in, sending and the worker never convert or read them. The conversion is
therefore a step of the update itself: when the update ends its maintenance
(after its own successful execution, or with the release on the update page) it
converts every plaintext password and cleans old sessions before anything else,
inside the maintenance where no request or worker runs. Passwords with a valid
binding of migration 003 stay usable; all others are encrypted for their owner
only and wait for an approval (see below). If a step cannot run (key, lock,
verification), the readiness keeps blocking and maintenance stays; nothing is
reported as done (see the
[first upgrade](#first-upgrade-to-120-with-stored-smtp-passwords)).

The operator tool `application/cli/smtp-credentials.php` is only needed for
reviews, approval files, shop passwords and the `portal` cleanup. It uses
`configs/database.ini`, never prints passwords or ciphertexts (its output names
servers and accounts: keep it confidential) and adds a `hint` to every error:

- `--maintenance=<id>` binds a run to the active update maintenance of this
  installation and database (the id is shown on the update page together with the
  ready-made commands). The tool then holds the update gate exclusively: requests,
  workers and other update steps cannot run meanwhile (`busy` while one still
  runs). Another or no maintenance is refused (`maintenance_mismatch`,
  `maintenance_required`), as is a run during an unsettled migration. Without
  `--maintenance` the tool runs only in normal operation and is blocked by
  maintenance like any request. `convert` always requires `--maintenance`; the
  update page shows the read-only commands with the real id. The
  worker update mode has no maintenance for data steps: the tool refuses with
  `maintenance_unsupported`; switch to the database (or shared) update mode first.
- `--mode=inventory [--resolve]` lists every stored password with source, id,
  tenant, server, port, transport, account, a 16-character `fingerprint` (owner
  and endpoint, never the password), the policy result (`--resolve` also resolves
  names) and its state: `bound` (plaintext with a valid binding of migration 003),
  `review` (plaintext that needs approval), `incomplete` (plaintext without a
  complete login), `inconsistent` (plaintext and ciphertext), `pending` (encrypted
  for its owner, awaiting approval), `ready`, `reauthorize`, `unavailable`.
  `unused_plaintext` counts plaintext in the unused `portal` table.
- `--mode=convert --execute=<inventory_sha256> [--approve-file=PATH]` converts
  exactly the reviewed inventory (a changed one is refused with
  `inventory_changed`). Only approve an endpoint that really belongs to the owner,
  never in bulk; the file lists approved fingerprints, one per line (`#` comments
  allowed). `bound` and approved entries are encrypted for their endpoint and keep
  working; all others are encrypted for their owner only and need re-entry or a
  later approval (`convert` accepts it for `pending` entries). Each row is locked,
  compared with the reviewed values (exactly, letter case included) and changed
  only if it is still unchanged; the old plaintext never appears in an SQL
  statement. A row changed in the meantime is reported as `conflict`, a row with
  plaintext beside a different ciphertext as `inconsistent_kept`: both stay
  unchanged for review. The run is restart-safe: a repeat after an interruption
  converts what is left and never re-encrypts converted rows. A missing or
  unreadable key stops the run (`key_unavailable`); nothing falls back to
  plaintext. The run also removes SMTP secrets from sessions of earlier versions
  (see below) and returns the readiness. The automatic conversion of the update is
  this run without approvals.
- `--mode=clear-portal --expect=<n>` (separately authorized, normal operation, after
  a verified backup): empties the `n` plaintext passwords of the unused `portal`
  table that the readiness reported as `portal:<n>`, in one transaction and only
  if exactly `n` are stored (else `inventory_changed`, nothing changed); rows and
  other columns stay.
- `--mode=readiness [--resolve]` checks whether sending can be released, from the
  stored settings only (no proof of delivery). Every configured account is
  *required* exactly as the sending code uses it (active users, active shops, the
  tenant settings of an existing tenant, used by campaigns) or *unused*
  (deactivated or deleted owners, accounts without a server). States:
  - ready: `ready`, `relay` (sending without login, unchanged);
  - blocking (release refused): `conversion` (plaintext awaiting conversion, also
    of unused accounts), `unavailable` (key), `sessions` (a session still holds a
    password), `verification` (the check failed);
  - attention (release only with explicit acceptance): `approval` (encrypted for
    its owner, awaiting approval), `reauthorize`, `missing` (required account with
    login but without password), `incomplete` (server, account or port missing),
    `policy` (server refused by the network policy), `inconsistent`,
    `portal:<n>`, `sessions:unreadable`;
  - `unused`: never blocks.

  Approvals of migration 003 (users: binding with port 0 and the stored transport
  field) cover the endpoint that is really used, because users always sent over
  port 465 with SSL/TLS; tenant bindings cover host, port, transport and account,
  and sending only adds mandatory TLS for logins. No other historical server
  setting is approved in bulk.

**Release of normal operation.** In the database update mode a completed update
runs the automatic steps and ends maintenance automatically only if the readiness
then has no blocking and no open attention items. Otherwise maintenance stays
active and the update page shows *E-Mail-Versand (SMTP)*: first the overall state
(*Versandbereit*, *Freigabe erforderlich*, *Einschränkung akzeptiert* or blocked),
the counts per category (ready, approval needed, correction or password needed,
unused, blocking) and the button *Prüfung abschließen und Normalbetrieb
freigeben*, which is offered as soon as only the automatic steps (conversion,
sessions) are open. Open attention items require the checkbox that accepts exactly
the shown state (its digest); the release is recorded as `smtp-release:<random>` in
`dewawi_system_update` (operator, time, digest, accepted items). Items accepted once
need no new acceptance; new ones do. Other blocking states (key, a session that
cannot be cleaned) always refuse the release (`smtp_blocked`), also *Ohne
Ausführung beenden*. In the shared update mode *Wartung beenden* applies the same
rules (recorded in `smtp-release.json` of the private update storage). If plaintext
appears again outside an update (an older backup restored), the update page offers
*Wartung für die Umstellung der Zugangsdaten aktivieren* (also for eBay credentials, see
[eBay credentials](ebay-credentials.md#converting-values-of-earlier-versions)). A shown state is a check of the
stored settings, never proof that sending works.

**Approval and cleanup on the update page.** Below the
release the accounts follow, grouped by state, source and complete endpoint
(server, port, transport and account, never by server alone), largest group first;
large stocks show at most 50 groups and 50 owners per group, owners on demand.
Each owner is named with user or tenant and number. *Freigabe erforderlich* lists
the passwords encrypted for their owner only: select single accounts or a whole
group, confirm that the server and account belong to the owner and choose
*Ausgewählte Konten freigeben*; the password is then bound to that endpoint
without being entered again. *Nicht benötigte Einstellungen entfernen* (collapsed)
removes server, account and password of selected accounts that are not ready
(approval, re-entry, missing, incomplete, policy, unused); users, tenants, shops,
messages and mailboxes stay, ready accounts and plaintext awaiting conversion are
never offered. Approval works during maintenance and later in normal operation;
removal only during update maintenance. Outside maintenance the page lists only the
follow-ups of an update (owner-only passwords awaiting approval, blocking states),
not ready or unused accounts: the update page is no permanent SMTP administration.
Both are for installation operators only (CSRF-protected; in the shared update mode
with the update password), under the M1 lock while no migration
or update request is unsettled, and under the credential lock. A selection binds
the exact accounts shown (owner, tenant, endpoint and state): if any of them
changed since the page was shown, the whole selection is refused
(`selection_changed`) and nothing is changed; a row changed during the step is
left alone (`conflict`). An accepted limitation does not prevent a later approval.
The worker update mode shows the same overview read-only; there the operator
approves with `convert --approve-file` inside maintenance, or users enter their
password again.

#### Sessions, logs and the `portal` table

- Sessions (`session/sess_*`) of versions before E1B.2 held the complete user row,
  SMTP password included. Every authenticated request rewrites the identity
  without SMTP secrets; sessions not used since then are cleaned automatically when
  the update releases normal operation (and by `convert`): each secret value is
  replaced by an empty value in place while the file is locked, so nobody is signed
  out. A session file that cannot be cleaned keeps blocking the release, one that
  cannot be read is reported (`sessions:unreadable`); the operator deletes it (only
  that user has to sign in again). There is no other session or identity storage; user rows are not
  cached.
- Logs: the conversion never writes the plaintext into an SQL statement, so it
  cannot reach the general or slow query log. Older MariaDB logs, binary logs and
  backups may still contain plaintext from before the conversion; protect and keep
  them according to your retention rules. The application never changes the
  database log configuration.
- `portal.smtppass`: no code reads, writes or exports the `portal` table (only the
  installation schema and an old update file define it), so it cannot be used for
  sending and there is no endpoint to encrypt it for. Its plaintext is reported
  (`portal:<n>`) and accepted explicitly at the release; it is never changed
  automatically. Operator decision after a verified backup: either keep it
  protected like the backups, or clear it in a separately authorized step with
  `php application/cli/smtp-credentials.php --mode=clear-portal --expect=<n>`
  (`<n>` from the readiness; removes only these unused values, the table stays).

### Network policy (`configs/mail.ini`)

Without the optional file DEWAWI connects only to public addresses on ports 993
and 143 and trusts the system CA store. Loopback, private, link-local, metadata,
multicast and reserved ranges are refused for every resolved address. Operators
may allow internal ranges, extra ports, an extra CA file and SMTP→IMAP trust
mappings; see `configs/mail.sample.ini`. The web interface cannot change it.

### Worker

Schedule exactly one worker per installation, every minute (user of the web
server):

```sh
* * * * * php /path/to/dewawi/application/cli/mail-sync.php --mode=run
```

No entry per user or mailbox and no permanently running service is needed. An
existing 5-minute entry (`*/5 * * * *`) keeps working and then retrieves every
5 minutes; replace it with the line above for one-minute retrieval. Do not keep
both entries.

`--mode=status` (default) prints the state without network access. The worker
uses `configs/database.ini` (`APPLICATION_ENV`, default production), takes a
named database lock (a start while another one runs exits at once with
`"status": "busy"`, so runs never overlap), honors update maintenance and writes a
heartbeat. The retrieval interval and the run time are separate
(`Mail_Service_Sync`):

| Setting | Value | Meaning |
| --- | --- | --- |
| `INTERVAL` | 60 s | A healthy, complete mailbox is due again one minute after its last retrieval. |
| `RUNTIME` | 270 s | One start works at most this long, then the next start continues; no mailbox starts in the last 30 s. |
| `SLICE` / `IMPORT_SLICE` | 120 s / 45 s | Time per mailbox and turn; mailboxes still importing get the shorter slice. |
| `MAX_MESSAGES`, `MAX_BYTES` | 200, 200 MiB | Budget per mailbox and turn; newest messages first. |
| `RETRY` … `MAX_BACKOFF` | 5 min … 6 h | Temporary errors wait 5 minutes, doubled per failure, at most 6 hours. |
| `FULL_CHECK` | 1 h | Complete comparison of all server UIDs at least this often. |

Each start takes the next due mailbox until none is due or the run time is used
up: first retrievals someone requested („Jetzt abrufen“, also after setup and
account changes), then regular retrievals, then mailboxes still in their initial
import, each longest waiting first. An import therefore continues in slices within
the same start, and regular retrievals that become due in between are taken
first: a large import never holds back small mailboxes for more than one slice. A
mailbox locked by an account change is left for the next start. A requested
retrieval made while that mailbox is being retrieved is kept for another turn.

Permanent errors (sign-in, certificate, TLS, OAuth2-only, policy, missing
read-only access) stop retrieval until someone selects „Erneut versuchen“ or
changes the settings. Without a heartbeat for 15 minutes the interface shows that
retrieval is not running: users get plain guidance, administrators a hint, and
only the system operator the command above. A regular long run (at most 270 s) or
an older 5-minute entry never triggers this warning. The worker also fills the
search text of messages stored before E1B.

### Synchronization rules

- Messages are only read: each folder is opened with `EXAMINE`, messages are
  fetched with `BODY.PEEK[]`; no folder, message or other flag is ever changed on
  the server, so Thunderbird and other clients keep their state. The only write is
  the read flag (`\Seen`) of personal mailboxes (see
  [Read state synchronization](#read-state-synchronization-e1c1)).
- Identity: `sha256("imap\0" + folder + "\0" + UIDVALIDITY + "\0" + UID)` per
  mailbox (`mailmessagesource` holds additional identities of one message).
  Message-ID and content hash are never used to merge messages.
- A changed UIDVALIDITY yields new identities. A server copy is linked to an
  existing local message only if the match is unique on both sides: exactly one
  candidate without a current server location has the same SHA-256, size and (for
  IMAP copies) arrival time, and no other server copy of the current UIDVALIDITY
  (already stored, or still pending in this or a later run) has the same content
  (and arrival time). Pending copies of the same size are compared by content
  (`BODY.PEEK[]`; more than 20 count as ambiguous). Otherwise a new message is
  stored and counted as ambiguous; the earlier copies are kept and marked
  `serverremoved` once the whole folder was examined.
- Incremental retrieval: after a complete comparison the folder records
  `uidnext` (every server copy below it is stored or skipped) and `fullsync`. A
  regular run then only asks for UIDs from `uidnext` on (`UID SEARCH UID n:*`) and
  fetches nothing when nothing is new. It is used only while UIDVALIDITY is
  unchanged, the server reports UIDNEXT, no import is unfinished, the server's
  UIDNEXT is not lower than the recorded one, the last complete comparison is at
  most an hour old, no retrieval was requested, and the message count shows that
  no server copy below `uidnext` left (`EXISTS` minus the new UIDs equals the
  recorded count; UIDNEXT alone proves nothing about deletions or moves). Every
  other case uses the complete comparison of all server UIDs, which also marks
  removed copies and links moved ones. A run that stops before recording its state
  or within its budget leaves `uidnext` empty or unchanged, so nothing new can be
  missed; already stored copies are recognised by their location.
- The UID list of `UID SEARCH` is split without a regular expression over the
  whole line; before E1B.4 lists of more than about 9,000 UIDs exceeded the PCRE
  limit and were read as empty. A missing or malformed `SEARCH` response is a
  protocol error and changes nothing locally.
- Messages removed or moved on the server are kept and marked `serverremoved`;
  the list hides them unless „Auf dem Server gelöschte Nachrichten einbeziehen“ is
  selected. Messages over 20 MiB or unreadable are skipped and counted.
- Messages another program marked for deletion (`\Deleted`) without removing
  them yet, as Thunderbird does when it moves a message to another account or
  deletes it with the IMAP model "mark as deleted", count as removed too
  (`mailmessage.serverdeleted`, migration `1.2.2-1.3.0/002`): hidden from lists,
  counters, searches, open matters (contact overview, process context) and
  automatic AI checks, never moved, and shown with removed messages. The direct
  view stays for members of the mailbox, with a note; assignments, history,
  marks and work state are kept, and the message returns as soon as the mark is
  removed on the server. After each folder the worker asks for the marked UIDs
  with a plain `UID SEARCH DELETED` in a folder opened with `EXAMINE` (a folder
  opened with `SELECT` for read state changes is examined again first) and
  records them per tenant, mailbox, folder and UIDVALIDITY; DEWAWI never sets or
  removes the flag and never expunges, closes or unselects a folder
  (`DEEC_Mail_Imap` refuses `STORE … \Deleted`, `EXPUNGE`, `CLOSE` and
  `UNSELECT`). Marks are set, cleared (only for UIDs below the server's UIDNEXT;
  without UIDNEXT nothing is cleared) and the time of the check
  (`mailfolder.deletedsync`) is recorded in one transaction, so a failure
  changes nothing. A refused or malformed search changes nothing either; a
  changed UIDVALIDITY empties `deletedsync` and writes no mark in that run, and
  a folder not checked yet has none, until the next run checks it. A message
  removed on the server later stays marked `serverremoved`, which takes
  precedence. Moving a marked message is refused with „Die Nachricht wurde nicht
  verschoben: Sie ist in einem anderen E-Mail-Programm zum Löschen markiert.“; a
  move requested before the mark arrived leaves it in place with the reason
  "changed".
- The initial read state is the server's `\Seen` flag at import.

### Retrieval state of a list

Below the title, every list shows how current it is: „Gerade abgerufen“ or
„Zuletzt abgerufen vor 3 Min.“ (the exact time as tooltip). It is the older of
the folder's last retrieval (`mailfolder.lastsync`) and its last check for
messages another mail program marked as deleted (`mailfolder.deletedsync`;
before the first check only the retrieval counts). *Alle Posteingänge* shows the
oldest INBOX among the mailboxes the user is a member of; a mailbox of which the
user is no member is never named or counted. Only folders that are retrieved
count: mailboxes with automatic retrieval switched on and not blocked (a blocked
mailbox has its own notice), folders retrieved before, neither off nor removed.

From a fixed limit on (`Mail_Service_Folders::STALE`: 15 minutes for the INBOX,
which is retrieved every minute; three refresh intervals, but at least 15
minutes, for further folders, so 15 minutes for sent and 30 for other folders)
the state is out of date. A warning then starts with the mailbox (and folder) and
how long it has not been retrieved („Team wurde seit 2 Std. nicht abgerufen.“; the
line under the title already says when it last was), says that new messages and
changes from other mail programs may be missing, names the
limit, and offers „Abruf des Postfachs prüfen“ (the mailbox page) to those who
manage the mailbox; others are asked to tell its manager. It is left out when
another notice already explains the state: the worker is not running, or the
selected folder failed. The state is read from the folders already loaded for
the navigation; no query is added and nothing is retrieved or changed.

### Automatic update of a list

A list follows changes on its own while it is visible: every minute the page
asks `mail/index/state` (GET, with the list's place and filter) for the state of
its list, a short digest (`Mail_Model_Inbox::state()`) of what the list shows
this user there: which messages are in it, their own read state, mark, team
work, the matter as people decided it, the user's own reminder and AI results
shown to the user, and the hour (ranks by date and time move). Colleagues' read
states and private reminders, other mailboxes and other tenants never move it;
the answer holds nothing else. When the state differs from the page's, an
unused list is shown anew in place (as the quick filter does); while rows are
ticked, a field or row has the focus, a preview is open or a move is reported,
a notice „Die Liste hat sich inzwischen geändert.“ offers *Aktualisieren*.
Showing the list anew never changes a read state.

It asks only while the tab is visible, online, the session valid and the page
was used (pointer, keys, mouse wheel, touch) within 5 minutes, so the session's
idle limit still applies; after a pause, the next use asks at once. Showing the
tab again, focus or coming back online ask at once but are no use, and neither
is scrolling, which a list shown anew can cause by itself: a list nobody uses
follows its changes for 5 minutes and then stops. A refusal (not
signed in, another user or tenant, a place no longer allowed) or an unknown
answer ends the update for the page; a failure of the server (maintenance) is
retried after twice the time, up to 15 minutes. Rights and place are checked on
each request; only then does the session answer the same list again from its
one remembered state within 20 seconds.

### Unfolding a message in the list

*Aufklappen* after the subject of a row opens the message below its row
without leaving the list; the button folds it again (*Zuklappen*). The page
loads the fragment `mail/index/expand/id/…` (GET, with the list's place and
filter so its links lead back to the same list), which checks the rights like
the message page and changes nothing. It shows sender, recipients and copies,
the text and the files:

- the plain text, escaped, up to 20,000 characters (longer texts end with
  *Ganzen Text in der Nachricht lesen*); for a message with an HTML part the
  link *Formatiert ansehen* leads to the message page, and a message with HTML
  only shows the text of its HTML part, never its markup;
- each attachment opens through the attachment download of the message page;
  one whose bytes cannot be proven identical to the original links to the
  message page instead (*in der Nachricht prüfen*);
- *Vorgeschichte*: the last two earlier messages of the conversation the user
  may see (date, sender, first line) and *Ganzen Verlauf ansehen*;
- *Vorschlag vorhanden* when the user's own reply suggestion for this version
  of the message has a text (`Mail_Service_Suggest::available()`); the text
  stays on the message page, and unfolding never requests a suggestion or an
  AI check.

Unfolding an unread message marks it read through the usual read request
(POST with the CSRF token) and lowers the unread counts of the page; the GET
of the fragment itself never does. While a message is unfolded the list counts
as in use, so a change of the list only shows the notice *Aktualisieren*
([automatic update](#automatic-update-of-a-list)); the own read request is such
a change. If the fragment cannot be loaded, the row shows a notice with a link
to the message page.

### Answering in the list

Below an unfolded message the user can answer it at once, when exactly one
sender may be used for it (shared mailbox: its sender with the send
permission; personal mailbox: its sender). With several usable senders the
row offers *Im Editor öffnen*, which never picks one; an open own reply draft
is offered as *Ihr Antwortentwurf vom … – fortsetzen* and never overwritten.
Readers without the send permission see no reply.

The row names recipient and sender (*An … · Von …*) and has one text field;
recipients, sender, subject and the quoted original are the reply the editor
would prepare (Reply-To before From, no attachments) and cannot be changed
here: *Im Editor öffnen* does that. A recipient who appears nowhere in the
conversation (From, To, Cc) is named in a warning line, with the quote that
goes along. Three actions, without confirmation:

- *Senden und erledigen* marks the message done (personal mailbox) or
  finishes it (shared mailbox, with the edit permission);
- *Senden und warten bis* sets the matter to waiting and the team's
  follow-up to the chosen day, by default three working days (Monday to
  Friday) later. With whom we wait comes from the matter, from the tenant's
  own addresses (internal) or from the roles of the one contact of the
  address (supplier, customer or prospect); when that is not certain the user
  chooses it (*Wir warten auf*), nothing is guessed. A deadline the AI read
  appears as *KI: … übernehmen* and only fills the date;
- *Nur senden* changes nothing else.

Only the actions the user may take are offered. The request
(`mail/index/reply`, POST with the CSRF token) carries the text, the action
and the revisions the row showed; fields for recipients, sender, subject or
files are ignored. It is bound to what the row showed (sender, recipients,
subject, the original and the messages of its conversation): when any of it
changed, or the action would be refused (no permission, a changed state, no
counterpart, an invalid day), nothing is sent and the row says why, with the
text kept. Otherwise the reply is stored as a draft and sent through the one
way of sending (`Mail_Service_Send::send()`), with the same checks as in the
editor (answered meanwhile, a colleague responsible). The follow-up is taken
only when every recipient accepted the message; if it fails then, the reply
stays sent and the message open, with the reason. A repeated request finds
the same draft and attempt and sends nothing again. The row closes with the
notice *Gesendet an … · Versand ansehen*; a message marked done leaves the
list.

### Read state synchronization (E1C.1)

| | Personal mailbox (`type = personal`) | Shared mailbox |
| --- | --- | --- |
| Read state | The owner's, kept in step with the mail server | One per member, as before |
| DEWAWI → server | Explicit actions of the owner: opening an unread message (background read), „Als gelesen markieren“, „Als ungelesen markieren“, „Alle als gelesen markieren“ for the current list | Never; the server is opened read-only (`EXAMINE`) |
| Server → DEWAWI | Read and unread made in Thunderbird, webmail or on the phone, also for older messages | Never; a member's read state changes only by that member |

Only messages with a current server location (folder, UIDVALIDITY, UID, not removed
on the server) in a retrieved folder of the owner's own IMAP mailbox take part. Local imports and
messages removed on the server keep their local read state. Retrieval itself,
filters, counters or other users never change a read state on the server.

**Flow.** A request never connects to the mail server. Marking stores the new read
state and, in the same statement, a pending server change in the same row
(`mailmessageuser.serverstate = 'pending'`; each action increases
`serverrevision`, repeated actions on one message are one row). The list shows the
new state at once. The next worker run of the mailbox (normally within a minute):

1. Opens each folder (the INBOX first) with `SELECT` only if the owner has pending
   changes in it, otherwise with `EXAMINE` as before; a server that answers
   `[READ-ONLY]` refuses them.
2. Writes them oldest first, at most 5,000 per run, in batches of 500:
   `UID STORE <uids> +FLAGS.SILENT (\Seen)` or `-FLAGS.SILENT (\Seen)`, exactly the
   listed UIDs and only `\Seen`; `\Answered`, `\Flagged`, `\Draft`, `\Deleted` and
   all other flags stay. It then reads `UID FETCH <uids> (UID FLAGS)` and completes
   a change only if the server reports the intended flag, and only the revision that
   was written: a newer action on the same message stays pending.
3. Retrieves new messages as before (incremental or complete comparison).
4. Compares the read state: `UID SEARCH UNSEEN` against the owner's unread messages
   of the current UIDVALIDITY and adopts every difference without a pending or
   refused change. No contents are downloaded. This also detects changes when no
   message arrived and UIDNEXT and the count are unchanged. With CONDSTORE an
   unchanged `HIGHESTMODSEQ` (`mailfolder.flagmodseq`) skips the comparison; at
   least once per hour (`flagsync`) it runs anyway. While a folder is still in its
   initial import, the new copies bring the server's read state along and the
   comparison of the stored ones waits until the folder is complete.

**Failures.** Only a reported flag counts as written. A tagged `NO`/`BAD`, a lost
connection before or after `UID STORE`, a missing or contradictory `FLAGS` answer
leave the change pending; connection problems back off as before. After three
runs that wrote but could not confirm (`serverattempts`) the change counts as
refused (`serverstate = 'rejected'`), as at once on a read-only server: the read
state then applies in DEWAWI only, is never retried automatically, and is named in
the inbox banner of the mailbox, on the message and in the mailbox details. Marking
the message again tries once more. Reading is never affected: a server that
refuses writes keeps being retrieved.

**Conflicts.** A pending change is never replaced by the server state; once it is
confirmed, the server state applies again. The newest action in DEWAWI wins; no
order is derived from IMAP timestamps. A change made in another client between the
action in DEWAWI and its write (normally under a minute) is overwritten by it.

**Identity.** A change is written only to the server location it was made for:
same tenant (each run serves one tenant and mailbox), the owner as member, the
mailbox account (credentials are bound to server and account; changing the account
of a mailbox with retrieved messages is refused), the same folder, UIDVALIDITY and
UID, still on the server. Otherwise it is cancelled and nothing is written: the
message was removed or moved on the server, it was linked to a new location
(UIDVALIDITY change, moved back), the owner is no longer a member, or the change
belongs to another user. The local state stays until the next comparison applies
the server's. While the mailbox is paused, needs action, its owner is inactive,
another run holds its lock or update maintenance blocks the worker, changes stay
pending and nothing is written.

**Transition.** Migration `1.1.9-1.2.0/006-mail-read-state.sql` gives existing read
states no pending change: nothing stored before the update is ever written to a
server. At their first run after the update, personal mailboxes adopt the server's
read state for every stored message (for example, messages marked read in DEWAWI
only, but unread on the server, appear unread again). Actions after the update are
written, also when they happen before that first run. Shared mailboxes, local
imports and messages removed on the server keep their read states. No mailbox has
to be set up again.

**Limits.** Only retrieved folders and only `\Seen`. `SELECT` (only with own changes) may
clear the `\Recent` flag other clients see. Servers without CONDSTORE are compared
at every run (one `UID SEARCH UNSEEN`). A change refused three times or by a
read-only server is not retried until the owner marks the message again (for a
read message: unread, then read).

### Folders (E1C.2)

**Folder list.** The worker reads the folder list of the account (`LIST "" "*"` and
`LSUB "" "*"`, both read-only) at the first run, on „Jetzt abrufen“, after an account
change, every 15 minutes (`FOLDER_LIST`) and after a folder could not be opened. Per
folder `mailfolder` stores the exact server name (modified UTF-7 as listed, case kept;
only `INBOX` is normalized), the hierarchy separator (`pathdelimiter`), the role, whether
the server declared it (SPECIAL-USE), `\Noselect` (`selectable`) and the subscription.
Names that cannot be stored or opened exactly (8-bit characters, control characters,
more than 255 bytes) are left out, never shortened. At most 1,000 folders per mailbox
are recorded (`MAX_FOLDERS`); a longer list counts as incomplete. Folder names are
untrusted: they are only sent to the server as quoted strings from this list (never from
a request), bound as SQL parameters and escaped in every view. Displayed is the decoded
name of the last path segment, for the INBOX and folders the server declares as standard
folders the translated name; the full server path is in the tooltip.

**Standard folders.** Roles come from the SPECIAL-USE attributes (`\Sent`, `\Drafts`,
`\Archive`, `\Trash`, `\Junk`, `\All`, `\Flagged`), so they do not depend on the language
of the folder names. Without them a folder at the top level or directly below the INBOX
gets a role by its exact name (common German and English names such as „Gesendet“,
„Sent Items“, „Entwürfe“, „Papierkorb“, „Spam“), only if the server declares no folder
with that role and exactly one folder matches; such folders keep the name the user gave
them. In doubt a folder stays a regular folder with its real name. No folder is created
on the server.

**Retrieved folders.**

| Folder | Personal mailbox | Shared mailbox |
| --- | --- | --- |
| INBOX | always | always |
| Sent, Archive and other subscribed folders | automatically | after an administrator released it |
| Drafts, Trash, Junk, All, Flagged, unsubscribed folders | on request | after an administrator released it |
| Folders without messages of their own (`\Noselect`) | never | never |

The owner of a personal mailbox requests a folder with „Ordner abrufen“ in the folder or
switches folders on and off under *Ordner* in the mailbox details (`mailfolder.syncenabled`;
empty means the automatic choice). Administrators of the tenant release folders of a shared
mailbox for all its members in the mailbox details; releases and withdrawals are logged.
Members see the INBOX and released folders only; a withdrawn folder disappears for them,
its messages stay stored and reappear with their read states when it is released again.
The answer state of a message and the signs 'answer' and 'correspondence' (earlier answers
of the mailbox to this sender) count the mailbox's own messages in all its folders, without
showing them: the folder release limits what members can open, not whether a message counts
as answered.
Drafts are only read, never edited. No configuration is needed for the usual case.

**Scheduling.** Same worker, one connection per mailbox and run. Each run retrieves the
INBOX first, as before, then further folders while time and the run's budget last
(200 messages, 200 MiB, shared by all folders of the run): requested folders, folders with
read state changes to write, then due folders (complete before importing ones, sent before
archive and regular folders, longest waiting first). Complete folders are refreshed every
5 minutes (sent) or 10 minutes (others; `SENT_INTERVAL`, `INTERVAL`); importing folders
continue in the next run. A mailbox with such a backlog counts as importing in the worker
order (after regular retrievals of other mailboxes, shorter slice), so a large archive never
delays the INBOX of its own or of other mailboxes; a new INBOX message arrives with the next
run. A folder the server refuses to open waits 5 minutes, doubled per failure up to 6 hours,
and the folder list is read again; the other folders continue. Any other error ends the run
as before. The INBOX state shown for the mailbox is unaffected by further folders.

**Identity.** A message is identified by its location: folder, UIDVALIDITY and UID. The
same UID in two folders is two messages; identical contents or the same Message-ID in two
folders (a sent copy in the INBOX, a message filed twice) are two messages, never merged;
the original file is stored once. UIDVALIDITY, `uidnext`, counts, pending and skipped copies,
the last complete comparison and the read state comparison are kept per folder, so the
incremental retrieval of E1B.4 works per folder and a new UIDVALIDITY of one folder affects
only that folder.

**Moved, renamed and removed.** A message moved by another client (it leaves one folder and
appears in another) is linked to the existing message, with its read states, only when that
is provable: the earlier location is marked removed, exactly one such candidate has the same
SHA-256, size and arrival time, and no other copy in the target folder could be the same
message. Otherwise both stay separate (the earlier one marked removed). The INBOX is compared
first in every run, so moves out of the INBOX are usually linked in the same run. A folder
missing from a complete list counts as removed only when the server also refuses to open it;
its messages are then marked as no longer on the server. A renamed folder is a removed folder
plus a new one whose messages are linked as moves. Nothing is ever deleted: removed folders
with messages stay visible („nicht mehr auf dem Server“) and readable. A folder that appears
again is compared completely. A refused, malformed, aborted, cut or INBOX-less folder list
changes nothing; neither does a folder the server stops listing but still opens.

**Read state.** The rules of [Read state synchronization](#read-state-synchronization-e1c1)
apply per folder: a change is written only to the folder, UIDVALIDITY and UID it was made for,
`SELECT` only for that folder and only with own changes. A change pending for an earlier
location is cancelled when the message moved or the folder is no longer retrieved; the server
state of the new location then applies. A folder in its initial import compares the read
state of its stored messages once it is complete; until then new copies arrive with the server
state. Shared mailboxes keep the individual read state per member and never change the server.

**Account changes.** The proof of the [account](#setup-and-rights) uses the INBOX or, when it
holds no retrieved message, another retrieved folder: an account whose INBOX is empty but
whose Sent or Archive folder holds retrieved messages can only change its server name if the
new server shows the same messages there. After a permitted change of an account without
retrieved messages the progress of all folders is reset and the folder list is read again.

**IMAP commands.** In addition to E1C.1 the allowlist permits only `LIST "" "*"`,
`LSUB "" "*"` and `EXAMINE`/`SELECT` of one quoted folder name (printable ASCII, `"` and `\`
escaped, at most 255 bytes). `CREATE`, `DELETE`, `RENAME`, `SUBSCRIBE`, `APPEND`, `COPY`,
`MOVE`, `EXPUNGE`, `STATUS` and every other change stay refused.

**Interface.** `/mail` still starts with the INBOX of all mailboxes. The folder panel lists per
mailbox the INBOX, the standard folders, then the other folders alphabetically with collapsible
subfolders, an unread counter per retrieved folder and marks for folders not retrieved, failing
or removed; on phones it is a collapsed panel above the list. Sent and draft folders list the
recipients. Search, filters, paging and „Alle als gelesen markieren“ apply to the open folder.
The message shows its mailbox and folder; „Zurück zur Liste“ returns to the same folder, search,
filters and page. A folder shows its state when it is not current: initial retrieval with
progress, requested, waiting for its first retrieval, temporarily failing (retried
automatically), not retrieved (personal: „Ordner abrufen“), not released (shared) or no longer
on the server.

**Upgrade.** Migration `1.1.9-1.2.0/007-mail-folders.sql` adds the folder columns and marks
existing INBOX rows; `009-mail-content-index.sql` adds the index `mailbox_content` (tenant,
mailbox, `rawsha256`), with which each new server copy is compared with the stored messages of
its mailbox by content (moves, earlier imports) instead of reading the whole `mailmessage` table
of all tenants. Existing mailboxes keep running without new setup: the next run reads the
folder list and starts retrieving the automatic folders over several runs, while the INBOX stays
current.

**Limits.** No folder management, no moving or deleting on the server, no NOTIFY/IDLE. New,
renamed or (un)subscribed folders appear within 15 minutes or on „Jetzt abrufen“. Folder names
with 8-bit characters (not allowed by IMAP4rev1) or longer than 255 bytes and folders beyond the
first 1,000 are not shown. Drafts are read-only. A moved message is linked only when provable;
otherwise it appears again as a new message in its new folder.

### Shared processing (E1C.3)

Staff of a shared mailbox (info, service, sales) see which requests are open, who is
working on which and which are done. This is no ticket system: no comments, deadlines,
priorities, forms, teams or automatic replies, and nothing of it reaches the mail server.

**States.** Each message of a shared mailbox has one common state (`mailmessage.workstate`):
none, *Offen* (`open`), *In Bearbeitung* (`progress`, with the employee responsible
`workuserid`) or *Erledigt* (`done`). `workby` and `workchanged` record who changed it last
and when; `workrevision` counts the changes. The state belongs to the stored message (its
proven server identity, see [Identity and duplicates](#identity-and-duplicates)), not to a
user; the read state stays per user and independent of it. Reading or marking as read never
takes over or finishes a request. Personal mailboxes have no states, filters or actions.

**Actions** (one POST each, no dialog, on the message page):

| Action | Allowed from | Result |
| --- | --- | --- |
| Übernehmen | none, open, in progress by a colleague (explicit takeover) | in progress, responsible: me |
| Erledigen | none, open, own; a colleague's only if that colleague may no longer edit | done (responsible: me) |
| Zuständigkeit freigeben | own; a colleague's only if that colleague may no longer edit | open, nobody responsible |
| Übergeben an … | like *Erledigen*; target: another active member with the edit permission | in progress, responsible: target |
| Wieder öffnen | done | open, nobody responsible |

A request of an active colleague can only be taken over explicitly; finishing, releasing or
handing it over belongs to that colleague. When the employee responsible is deactivated,
deleted, removed from the mailbox or loses the edit permission, the request keeps showing
the name (marked *nicht mehr verfügbar*) and every editor can release, finish, hand over or
take it over.

**Concurrency.** Each action is one `UPDATE` that checks tenant, membership, edit permission,
folder release, the allowed state and the revision the user saw (optimistic locking; no
persistent locks). Of two simultaneous takeovers exactly one succeeds; an action on an
outdated page changes nothing and shows the message with its current state, employee and last
change („Diese Anfrage wurde inzwischen geändert …“). The list shows changes of others at the
next refresh.

**Rights.** Membership (`mailboxuser`) means reading. Working on requests needs the edit
permission per member (`mailboxuser.canwork`), granted or withdrawn by tenant administrators on
the mailbox page (*Bearbeiten erlauben* / *Nur lesen*, logged as `member_work_granted` /
`member_work_revoked`). New members read only: the checkbox *Darf Anfragen gemeinsam
bearbeiten* is unchecked when adding and grants the permission only when ticked (exactly
`canwork=1`); adding an existing member again changes no permission. Existing members keep
reading only after the upgrade. Administrators without membership still read nothing; tenant
switching and parent/child tenant sharing give no mail rights. Every action checks all of this
on the server (`Mail_Model_Inbox::work()`), via the existing ACL and CSRF protection, POST
only; readers see state and employee without actions.

**New requests.** Only messages that arrive in the INBOX of a shared mailbox *after* a complete
retrieval of it become open. Per folder `mailfolder.arrivaluid`/`arrivalsince` hold the
boundary: UIDNEXT and the start time of the last complete retrieval of the current
UIDVALIDITY. A new server copy is open when its UID is at or above that boundary, its server
arrival time (INTERNALDATE) is not more than one hour before the boundary time (tolerated
clock difference) and

- its identity is certain (not an ambiguous copy, see [Folders](#folders-e1c2)),
- its content is not already stored in the mailbox (a copy or a message moved into the INBOX
  from another folder),
- it was not sent from the mailbox address itself.

A retrieval interrupted by the run budget keeps the boundary until it is complete, so its new
arrivals still become open. Everything else gets no state: the initial import (however large
and recent, also over several runs), further folders (Sent, Drafts, archives, released folders), imported files, messages moved in
from elsewhere with an older arrival time and every copy after a UIDVALIDITY change until the
new UIDVALIDITY has been retrieved completely. Messages stored before the upgrade have no state
and can be taken over manually; the migration sets the boundary only for folders whose
retrieval was complete, so only messages arriving after the update become open.

**Moves and removals.** A move proven by the existing rules keeps the stored message and with
it state and employee, also into a released folder. Unclear copies get no state; nothing is
transferred between copies, folders or mailboxes. A request no longer on the server (deleted
or moved by another client without proof) stays as it is; open and own requests remain in the
filters *Offen* and *Meine Bearbeitung* and in their counters, so they can still be finished.
Requests in a folder whose release is withdrawn are hidden with the folder.

**List.** Shared mailboxes (and *Alle Posteingänge* when one of them is shared) show the quick
filters *Alle*, *Offen*, *Meine Bearbeitung*, *Erledigt* and *Ohne Bearbeitungsstatus*, a
column *Bearbeitung* (state and employee) and mark open and own requests. *Ohne
Bearbeitungsstatus* lists messages of shared mailboxes without a state (never personal ones),
without a counter and sorted by storage in DEWAWI, latest retrieved first („zuletzt abgerufene
zuerst“), so a message retrieved late with an old server arrival time is on the first page; the
received date shown and the date filters keep the server arrival time. Readers may use it,
taking over needs the edit permission; the folder navigation shows the open requests before the
unread count. Search, unread filter, date filters, folders and „Alle als gelesen markieren“
work together with the quick filters and act on the same subset; an invalid quick filter in
„als gelesen markieren“ is refused instead of widening it to the whole list. Counters come from
one grouped query per page (index `mailbox_work`); lists add two joins for the employee's name
and availability.

**Limits.** No comments, deadlines, priorities, notifications, teams or departments; no reply
functions. New requests come only from the INBOX. A message the server records with an arrival
time more than one hour before the last retrieval (for example a delayed delivery or a server
with a wrong clock) is not opened automatically; it is found under *Ohne Bearbeitungsstatus*
and can be taken over manually. A message moved back into the INBOX after it had been linked
elsewhere appears as a new message without state (as in E1C.2), the earlier one keeps its
state.

### Assignments, history and conversations (E2)

A stored message can be assigned to contacts and ERP records, so a request in the shared
info mailbox is found later at the customer and at the quote, together with what was sent
from DEWAWI. Nothing is assigned automatically: DEWAWI suggests, an employee confirms.

**Targets.** A fixed list of types (`Mail_Service_Links::TYPES`); no class, table or SQL comes
from input:

| Type | Record | Number shown |
| --- | --- | --- |
| `contact` | contact (customer, supplier, prospect) | contact number |
| `contactperson` | contact person of a contact (opens the contact) | – |
| `inquiry` | shop inquiry (`shopinquirydata`) | ID |
| `quoterequest`, `purchaseorder` | purchases: request for quotation, purchase order | document number |
| `quote`, `salesorder`, `invoice` | sales: quote, sales order, invoice | document number |
| `process` | process (project) | ID |
| `task` | task | ID |

A message may have several targets (for example the quote and the customer's contact
person). Drafts without a number are found by title. A project is assigned through its
process record.

**Data model** (migration `1.1.9-1.2.0/013-mail-message-links.sql`): `mailmessagelink`
(`clientid`, `mailmessageid`, `targettype`, `targetclientid`, `targetid`, `created`,
`createdby`) with one unique active relation per message and target (`message_target`) and
the reverse index `target_message` for the history of a record; `mailmessagelinklog` records
`linked`, `unlinked` and `corrected` with actor and UTC time, without subjects, names or
addresses. `targetclientid` is the tenant that owned the record's module when it was assigned
(for a child tenant with shared contacts the parent). Both tables refer to the message by
`(clientid, mailmessageid)`; the link belongs to the stored message, so a move proven by the
existing rules keeps it, while an unclear copy, a message after a UIDVALIDITY change without
proof or a newly imported source is a different message without links. Deleting an ERP record
is not blocked: its links stay stored but are hidden; restoring the record shows them again.
Messages stored before the update are not assigned retroactively. The migration also adds
`mailmessage.mailbox_inreplyto` for conversations.

**Rights.** A link never grants access. Reading an assignment needs the message (membership,
released folder, personal mailboxes only for their owner – also against administrators) and
the view permission of the target's module in the tenant that currently owns that module's
data; targets the user may not see are hidden and only counted. The permission is the one the
regular pages check (`DEEC_Permission::resolveController()`): shop inquiries need the
*Kontakte* permission of contacts, like the inquiry pages themselves, and the inquiries of a
shop's tenant appear with the contacts of the tenant that owns them; an inquiry entry without
the contact permission grants nothing. Links open the record's edit page with the edit
permission, otherwise its read view; issued documents, which only have a read view, are
linked there directly. Changing needs the edit right
on the message: the owner of a personal mailbox, or in a shared mailbox an active member with
*Lesen und gemeinsam bearbeiten*, while no active colleague with that permission is
responsible for the request (shared processing). Readers see assignments without actions.
Creating a contact needs the regular *Kontakte* add and edit permissions. Administrators
without membership, other tenants and a switched tenant get nothing. Every change is a POST
with the CSRF token (`/mail/index/link`, `/mail/index/contact`), checked again on save. Every
requested target must be visible at that moment, also one that is linked already, so a
repeated request for a hidden target is refused like an unknown one instead of revealing the
link;
opening a message or a history changes nothing, not even the read state. Processing state,
read states and server queues stay untouched.

**Changes.** Each change runs in one transaction that locks the message row, compares the
version of the assignments the user saw (`state`), validates every target and writes link and
log together. Repeating the same click changes nothing (*Keine Änderung*); a change on an
outdated page is refused (*Die Zuordnung wurde inzwischen geändert …*). A right withdrawn
since the page was shown (membership, work right, record permission) refuses the change and
returns to the message with *Sie dürfen die Zuordnung dieser Nachricht nicht ändern.*; the
message stays readable as far as the user still may. *Korrigieren* replaces one target in one
step (`corrected` + `linked`), *Entfernen* removes one; the others stay. At most ten targets
per request.

**Suggestions** (never stored) on the message page for users who may change assignments:

- Contacts: the sender; for a message sent from an own mailbox address its external
  recipients. CC and Reply-To appear only as labelled hints; own mailbox addresses never.
  Matching is exact on active email entries of contacts and contact persons of the tenant
  (case-insensitive), without domain or plus-address merging and never by display name. One
  match offers *Zuordnen*; several matches (the same address at two companies) are listed with
  company, place and contact person to choose from; deleted contacts and entries never match.
- Records from subject hints in German and English, such as „Rückfrage zu Angebot 47123“,
  „Invoice No. 900“, „PO 3301“, „Kundennummer 5001“: only the user's tenant and permitted
  types, deleted records excluded; a number shared by several types or tenants shows only the
  permitted hits, each with its type. A contact number is the visible number, never an
  internal ID.
- DEEC references „document number/customer number“ (for example „Ihr Zeichen 47124/47002“) in
  the subject or the first 20,000 characters of the text, each number of five to eleven digits and
  not part of a date, a longer number or a code; at most three per message. A quote, order
  confirmation or invoice of that number whose customer has that customer number is suggested
  with the tag *aus Referenz 47124/47002* and with its customer. Several such documents (a quote and
  an order of the same number) need the document word of the subject („Angebot 47123/47001“) to
  pick one; otherwise the reference is named as ambiguous and nothing is suggested. When the
  number belongs only to documents of other customers, the reference is named as a contradiction
  and no document of that number is suggested, not even from a subject hint. Unknown numbers stay
  silent. Nothing is assigned automatically, confirmed assignments stay, and an assignment never
  grants rights to a mailbox. Other document kinds (delivery notes, credit notes) are not part of
  the assignment targets yet.
- *Angebot 47123 und Max Muster zuordnen*: a record together with its partner – the matching
  sender when it belongs to the record's contact, otherwise the record's own contact; another
  contact is never swapped in.
- Assignments of earlier messages of the same conversation.
- A suggestion the user removed or corrected is not offered again for that message.

*Suchen und zuordnen* finds records by their exact number or by all words in the partner name
or title, contacts through the existing contact search (number, name, address, place, email
address), per type or across all permitted types, ten per type. Processes, requests for
quotation, purchase orders, quotes, sales orders and invoices are also found by their
reference field (customer order or project code): words match within it, digits match the
document number exactly or a whole number in the reference (`4711` finds `PRJ-4711`, not
`47110`). Each hit names its number and, labelled *Referenz*, its reference; an exact number
comes first, so a number that is one document's number and another's reference shows both
and the user chooses. Search values are posted with the form and appear in no URL; one query
per type, whatever the number of hits; searching stores nothing.

**Unknown addresses.** *Kontakt anlegen* creates a contact (name, roles customer/supplier/
prospect, default prospect) with the address; *Als Ansprechpartner zu bestehendem Kontakt*
searches the contact and adds a contact person. The address is chosen by its place among the
message's addresses (`person=2`), resolved on the server against the addresses of the message
that may be offered now; the address itself is never part of a link, search request or
redirect. *Abbrechen* returns to the message without creating anything. Both use the existing capture path
(`Contacts_Service_ContactCapture`, shared with shop inquiries): regular contact numbering
under the tenant's counter lock, roles, and the email table that applies an existing
advertising suppression of the address. Nothing is created before the form is sent; creation
and link commit together, a failure leaves neither. Only an address of the message is
accepted; an address that meanwhile belongs to a contact is refused
(*Diese Adresse gehört inzwischen zu einem Kontakt …*), so double clicks and parallel
requests create one contact.

**History.** The messages tab of a contact and of every supported record (also in the read
view, for tasks, processes and shop inquiries without a customer; a task shows it below its
form, which has no tabs) shows one merged list,
newest first: messages sent from DEWAWI (`emailmessage`, with their real sending status and
resend) and assigned mailbox messages the user may read now. A contact also shows messages
assigned to its contact persons and to its records, naming the object in between (*über
Angebot 47123*); records count only while the contact number belongs to this one contact of the
tenant (a number several contacts carry names none of them, as in the contact overview). Each row shows direction, counterpart, subject, mailbox, attachments and the
time in the tenant zone; mailbox messages open in the inbox with the way back to the record.
That way back returns to the same tab with the same search, date range and page: the link
carries only a random return key (`back`, 16 hexadecimal characters) that refers to the filter
kept in the user's session (the last 20 per session, bound to the record), so two browser tabs
keep their own state and no search text or date appears in a URL. The returned history is
authorized and loaded again, so a right withdrawn meanwhile shows only what is still visible;
an unknown, foreign or expired key shows the first page.
Search, date range (local days) and pages of 25 apply to the merged set; the order is stable
(time, source, ID); a message assigned several times appears once. Sending attempts without a
sending time (failed or blocked) come first, newest first, as before, and fall outside a date
range. Without mailbox access only the sent messages appear. On a shop inquiry the history
lists the assigned mailbox messages; the inquiry's own notifications to the customer stay in
its existing notification list and are not repeated there. *Nachricht aus dem Postfach
zuordnen* searches the user's changeable messages and assigns them to this record through the
same write path; searching and assigning there never marks the record as changed. One
click on the tab loads the history once; a response that arrives after a newer page, search or
tab is dropped, and a history that cannot be loaded says so in the tab. Documents in draft
(saved quotes and other documents before they are issued) show the history in a messages tab
without the send form, on the edit page and in the read view of users who may only view them;
the read view of a draft prepares no PDF attachment, and reading the history changes neither the
draft nor its PDF. The contact's read
view has the messages tab too, so users who may only view contacts reach the history from a
message without an access notice. The general list *Kontakte → Nachrichten* is unchanged. A copy of a sent
message in an IMAP Sent folder is listed as a mailbox message of its own: DEWAWI stores no
reliable identity linking it to the sending record, so it is not merged.

**Open matters of a record.** `Mail_Service_Links::matters($object, $limit = 3)` gives the record pages
(contact overview, processes, documents) the open mail matters of a record: the assigned messages,
for a contact also those of its contact persons and records as in the history, that the open view of
the inbox ([Was ist offen?](#was-ist-offen-und-aufräumen-e42)) lists for the user, with its rank
(due, urgent, to answer, to do, waiting, to check) and order, and their number; at most 10 rows. It uses
the same rules as the history: only messages the user may read now (membership, INBOX and released
folders, personal mailboxes for their owner), only with the record's view permission and tenant; a
private reminder counts only for the member who set it, done messages never. It reads stored states
only: no AI request, nothing is marked, moved or changed, and a fixed number of bounded queries
(a count and one page). A user without a mailbox gets none; without a signed-in user and tenant
(`DEEC_Mail_Access::context()`) the service refuses, as for the history.

**Open matters of several records.** `Mail_Service_Links::mattersFor($objects)` counts the open matters
of many records at once (the other documents of a case on a process, document or task page): per
record `type:id` the number and the rank of the most pressing one, exactly as `matters()` counts them
and with the same rights. Records without permission, without open matters or unknown are missing. It
checks the records per type and counts them in one grouped read (`Mail_Model_Inbox::assignedFor()`),
for up to `MATTERS_FOR` (50) records per read. `Mail_Model_Inbox::OPEN_TONES` names the badge tone of each
rank for every page outside the inbox.

**Conversations.** *Unterhaltung (n Nachrichten)* on the message page lists the messages
connected through `messageid`, `inreplyto` and `threadreferences` in the user's visible
mailboxes and folders, ordered by receipt (replies retrieved before the original included).
Invisible messages (another member's personal mailbox, unreleased folders) are left out without
hiding the rest; missing, duplicate and cyclic headers end the search, which is bounded to five
rounds and 50 messages.

**Limits.** No automatic assignment and no assignment of old messages during the update; no
merging of IMAP Sent copies with sending records, except the copy of a message written in DEWAWI
proven by its content ([copy in Sent](#writing-replying-and-forwarding-e3)); subject hints need
a type word before the number. Suggestions and searches look up document numbers and a contact's records without
dedicated indexes on the ERP tables (see [measurements](#assignment-measurements-e2)).

### Writing, replying and forwarding (E3)

Users who may send write new messages, reply (to the sender or to all), forward and keep
private drafts. Everything is sent through the existing outgoing path (`DEEC_Email`) and the
suppression list; the inbox only supplies the source messages.

**Where things are anchored.**

| What | Where | Who sees it |
| --- | --- | --- |
| Personal sender | `user.smtphost`, `smtpuser`, `emailsender`, `emailsignature`, encrypted `smtpcredential` (profile, fixed port 465 with SSL; the default sender) | the user |
| Further personal senders | own personal `mailbox` rows with `sendmode = own` (with an IMAP connection, or without one: `imaphost` empty, status *Nur Versand*), same columns as a shared sender | the owner configures and uses them |
| Shared sender | `mailbox.sendmode` (`client`: the tenant account approved for its endpoint in `sendbinding`; `own`: an own account with the encrypted, endpoint-bound `smtpcredential`), `sendaddress`, `sendername`, `sendsignature` | administrators configure, members see the address |
| Send permission | `mailboxuser.cansend` (separate from reading and `canwork`); personally the permission *Send email* (`contacts/email/send`, granted with *add*) | administrators, logged in `mailboxlog` |
| Draft | `maildraft` (author, revision, editor token, state `open`/`sending`/`sent`/`discarded`), `maildraftfile` (uploaded files under `files/mail/<tenant>/draft/<id>/`, forwarded parts by reference) | the author only |
| Send attempt | `mailsend` (one per draft revision, unique; state, refused addresses, Message-ID, the prepared message under `files/mail/<tenant>/send/`), `emailmessage` (the existing sending record, purpose `correspondence`, module `mail`) | the author only; the reply fact (who, when) for all readers of the source |
| Assignments of a sent message | `mailsendlink` (chosen in the editor: the source's assignments are suggestions only, the page the editor was opened from is chosen in advance) | the author in the history of the object |
| Copy in Sent | `mailbox.sentcopy`/`sentfolderid`, `mailsend.copy*` (job and location by UIDVALIDITY and UID), then the imported `mailmessage` of the Sent folder | as every message of that folder |

**Senders and rights.** SMTP account, sender identity and IMAP mailbox are separate: a profile
with an SMTP account and the *Send email* permission writes without any mailbox; *E-Mail* appears in
the navigation for such users. A shared mailbox sends only after an administrator set its sender
in the mailbox details (*Absender*): the tenant account (approved for its current server, port,
transport and login; a change of the tenant account needs a new approval) or an own account.
Every save tests the login without sending (`DEEC_Email::testConnection`, rate-limited) and keeps
TLS verification and the network policy; the password is stored only encrypted, never shown,
and needed again when server, port, transport or login change. An address belonging to another
mailbox is refused. Sending as a shared mailbox is granted per member with *Senden erlauben*
(default off, also for old forms, re-additions and changes of the edit permission; an
administrator granting it to themself confirms it; every grant and withdrawal is logged).
Readers write nothing; an administrator without membership only manages. A shared address
used as `smtpuser` in a profile is shown to the user and the administrator as a conflict and
blocks that personal sender.

**Several personal senders.** The profile's account stays the default sender. A user with the
mailbox setup permission adds further personal senders under *E-Mail → Postfächer → Weiteren
Absender einrichten* (address, name, signature and an own SMTP account; also without any IMAP
mailbox) or gives an own personal IMAP mailbox its own sender in its details (*Absender*; the
tenant account is never offered for personal senders). Each is tested by login before it is
stored, its password is sealed for this mailbox and endpoint, and an address of another mailbox
(Info, Team, another user's mailbox) is refused; a personal sender that still shares an address
with a shared mailbox is blocked (*shared_conflict*). Identities stay distinguishable in drafts
and attempts: `user` (profile, `mailboxid` empty, also for every older draft), `mailbox:<id>` of a
personal sender, `mailbox:<id>` of a shared mailbox. Answers from a personal mailbox use its own
sender, else the profile when the mailbox has the profile's address, else the author chooses
among the personal senders (the editor shows *Absender wählen …*, required; nothing is stored or
sent without a choice); a shared mailbox answers only as itself. A new message preselects the
profile, otherwise the only usable sender, never a shared sender because of its position in the
list. A problem of the chosen sender (password, rights, removal, conflict) stops the send; another
sender is never used in its place. Sending personally still needs *Send email*
(`contacts/contact/send`). Nothing is inherited by switched, parent or child tenants. Rights,
the sender's endpoint and the suppression list are checked again directly before the message
is handed to the SMTP server; an IMAP problem never blocks sending.

**Editor.** One form for new messages, replies, replies to all and forwards (*Antworten*,
*Allen antworten*, *Weiterleiten* on the message page; *Neue E-Mail* and *Meine Entwürfe* in the
inbox header). The sender is always shown (a choice when several are usable), Cc and Bcc open on
demand, recipient suggestions come only from contacts the user may see (POST, at most 10).
Replies take recipients only from the source headers: Reply-To before From; for an own sent
message its recipients; reply to all adds To and Cc without the user's own addresses (every
usable sender address, the profile address and the mailbox addresses) and without duplicates;
a forward starts without recipients. The subject gets exactly one prefix (*AW:*/*WG:*, *Re:*/*Fwd:*),
the sender's signature appears once and is replaced when the sender changes, the quote is
sanitized (no scripts, forms or external images; `{placeholders}` stay text). The sent message
has a text alternative, its own Message-ID and, for answers, In-Reply-To and a bounded
References chain built only from stored, verified IDs; header values are never taken from
input unchecked.

**Drafts.** Private to the author, never stored on the IMAP server. A new message is stored with
the first change, then two seconds after each change (*Entwurf gespeichert*; *Nicht gespeichert*
while typing); untouched messages and messages with only the signature are never stored.
Leaving with unsaved input warns. Each save names the revision it replaces: a late response or
a second window gets *Dieser Entwurf wurde in einem anderen Fenster geändert* and never
overwrites the newer state. A sent or discarded draft never comes back: a save of the editor's
script arriving late (also one naming only the editor's token) is refused with 410 and stores no
copy; only the form itself, sent without scripts, keeps a different state as a new draft.

*Connection loss.* Without a connection the editor keeps everything on the page and says so
(*Keine Verbindung – Änderungen noch nicht gespeichert …*, emphasized); it saves on its own once
the browser is online again or after ten seconds. A save whose answer was lost may be stored or
not: it is sent again unchanged before anything newer, and the server answers a state it holds
already with the revision holding it without writing again (`Mail_Service_Compose::save()`),
so neither a second draft nor a conflict with itself arises. *Senden*, *Speichern*, removing a
file and *Verwerfen* are submitted only once the shown state is stored; offline or after a failed
save nothing is submitted (*Keine Verbindung – nichts gesendet oder geändert …*) and the editor
stays as it is. A chosen file is uploaded in the background with the shown state; the editor stays
open until the server holds it, an interrupted upload is repeated once the connection is back, and
the same file under the same name is attached once even when its answer was lost. *Senden* with a
chosen file that is not attached yet attaches it first and sends nothing. No offline database is
kept: closing the page while offline loses what was not saved (the browser warns).

*Withdrawn original.* When the author may no longer read the original of a reply or forward
(membership ended, folder no longer shared), *Meine Entwürfe* lists the draft as *Original nicht
mehr zugänglich* without its subject and recipients, and opening it shows only the author's own
text – what precedes the signature, or without one what precedes the quote and its header line –
and own uploaded files (`compose/orphan`), never recipients, subject, quote, the original's files
or a link to it. *Als neue Nachricht übernehmen* turns it into a new message with exactly that text
and those files (`compose/adopt`, POST with the shown revision); *Entwurf verwerfen* discards it.
Once the original is readable again, the draft is complete again. Files are checked like
other email attachments (`DEEC_Emailattachment::validUpload`: PDF, images, CSV, ZIP; 10 MB
each, 15 MB and 20 files per message) and attached right after choosing them; a reply carries
no attachments of the original, a forward only its verified parts (byte-exact base64 parts).
Removing or discarding deletes only the draft's own files.

**From documents.** Beside the upload, *Aus Unterlagen* (new message, reply, reply to all and
forward; for users who read documents and have a usable sender) opens a choice in the editor itself:
search by manufacturer, item number or term, go through the folders or open a file package, in the
language of the answer (*DE*/*EN*, preset from the user's language). Each document shows the version
proposed for that language with file name, version, language and size; what cannot be attached says
why (*Nicht zum Versand freigegeben*, *Für den E-Mail-Versand nicht zugelassen*, *Nur auf EN vorhanden*,
*bereits angehängt*). A package proposes its sendable versions; the chosen count and size are shown
against the limits of the message, and a choice above them is not attached (*Zu viel für eine
Nachricht … Bitte weniger auswählen*). *n Unterlagen anhängen* saves the shown draft and attaches the
choice in one step, all or none (`compose/attach`, POST with the shown revision; a version already
attached is not added again, a name taken in the draft gets the manufacturer and model, e.g.
*Datenblatt (Nordkälte N20).pdf*). Nothing is downloaded or uploaded again and nothing passes
through an AI: the draft keeps a reference (`maildraftfile.knowledgefileid`, `knowledgerevision`:
the version and the revision of its decisions the author saw, `path` empty). Removing it from the
draft never touches the document. The list of attachments names each document's origin, version
and language and the total (*2 von 20 Dateien · 10,7 kB von 15 MB*).

Right before the handoff (also for a draft made again from the history, *Neuer Entwurf an die
abgelehnten Adressen*, which keeps the reference) every attached document is checked again
(`Application_Service_Documents::sendable`): readable and released for sending for the author, valid
today, not withdrawn, allowed by the mail rules, not replaced by a newer valid version of the same
language, its decisions unchanged since attaching, and its stored bytes unchanged. Otherwise nothing
is sent and the draft (recipients, Cc/Bcc, sender, text, own files, signature) stays; the document is
marked with the reason and offers the way out: *Fassung 3 verwenden* for a newer version, *Geprüft,
behalten* after a change of its release or filing (`compose/renew`), else *Entfernen*. Another
version is never taken by itself. The sent message, its prepared copy and the copy in Sent hold the
bytes as sent; later changes of the document do not touch them.

**Sending.** *Senden* stores the visible state as the next revision when it differs from the
saved one and sends exactly that revision, at most once: the attempt is reserved atomically
(unique per draft revision), repeated or parallel requests and double clicks return the known
attempt. A new message sent before it was ever saved is named by its editor: each editor page carries
a random token (`maildraft.token`, unique per tenant and author), so the same form sent twice, in
parallel, or again after a lost answer finds the one draft created and its attempt; a later autosave of
the same editor continues that draft and the send stores its own, latest state on top of it. A form
without a valid token (from before the update, or changed) is stored and shown with *Entwurf
gespeichert, aber nicht gesendet*, never sent; a different state under an already sent token becomes
a new, unsent draft. Two messages begun in separate editors with the same content are two messages.
The reservation locks the draft in the same order as every change of it (tenant key, then row), so an
autosave arriving with a send never deadlocks either of them.
Reservation and recording are short transactions; no transaction is open during SMTP or
IMAP. Each address of To, Cc and Bcc is checked against the suppression list right before the
handoff (see *Suppression list* below); a blocking entry in any field blocks the whole message
before any connection. Outcomes:

| State | Meaning | Draft |
| --- | --- | --- |
| blocked | permission, sender or suppression problem: nothing was sent | editable |
| failed | server not reachable, login or TLS refused, connection lost before the content | editable again as a new revision |
| rejected | the server refused the sender, the content or every recipient | editable again as a new revision |
| accepted | *Vom Mailserver angenommen* | closed |
| partial | some recipients refused; only the author sees which; *Neuer Entwurf an die abgelehnten Adressen* opens a new draft for those addresses with the same content and attachments, each address again in its field (To, Cc or Bcc, as in the sent message; an address whose field cannot be told goes back as Bcc, never visible) | closed |
| unclear | the connection ended after the content or the request was interrupted (an attempt older than 15 minutes in `reserved`/`handoff` settles as unclear): *Versand unklar – vor erneutem Senden prüfen*; after checking, *Geprüft: als neuen Entwurf übernehmen* is a deliberate new draft | locked |

Partial results come from the SMTP replies recorded by DEWAWI's own code
(`DEEC_Mail_SmtpEvidence`), never from translated error texts. When the server accepted the
message but a follow-up step failed (sending record, copy job, file cleanup), the attempt stays
accepted and only the missing step runs again with the next status view.

**Suppression list.** A message written here is individual correspondence (purpose
`correspondence`), never advertising. A pure marketing suppression of an address (*manuell
gesperrt* or *abgemeldet*, the objection to advertising under Art. 21 (2) and (3) GDPR and § 7 UWG)
therefore does not stop a reply, a reply to all, a forward or a new single message to it: the
editor shows *Für diese Adresse ist Werbung gesperrt.* next to the address (prefilled or typed,
updated after each change), without a question or a checkbox, and the suppression stays
unchanged. Campaigns and every other sending path stay blocked for that address. A suppression
after a bounce or a complaint, an unclear reason or a state that cannot be checked blocks
correspondence too (*Nicht versendet: Mindestens eine Empfängeradresse ist … gesperrt*); a later
unsubscribe or manual suppression never weakens a bounce or complaint, only a documented release
does. The purpose is not taken from the form: it requires the reserved attempt of the author's own
draft in the mail module; a campaign context or any contradiction blocks. The hint is shown only in
the editor and never becomes part of the message or its headers; addresses travel in the POST body,
never in a URL. Child tenants still cannot send (marketing scope of the suppression list).

**Replies of a team.** The message page shows who answered and when (*Von Ihnen beantwortet* /
*Beantwortet von … am …*, also while a reply is being sent). A second reply is refused while
another one is being sent, and needs an explicit *Trotzdem als weitere Antwort senden* when a reply was
sent after the editor was opened – also when it was sent before the draft's first save (the editor
carries the newest answer it knew, `seen`; a higher value never counts) – nothing is taken over or
finished automatically; a request a colleague is responsible for (E1C.3) is answered by
that colleague or taken over first, which a send-only member cannot do.

**Assignments of a sent message.** The editor offers the assignments of the source message as
suggestions and stores only what the author selects (*Zugeordnet wird nur, was Sie auswählen*); an
answer belongs to its conversation without any assignment. The object the editor was opened from
is chosen in advance. Every target is checked again when sending (view permission, current tenant;
otherwise *Nicht gesendet: Eine gewählte Zuordnung ist nicht mehr verfügbar*). Assignments need a
sender whose copy may carry them (`Mail_Service_Compose::linkable()`): the profile and own personal
mailboxes, a shared mailbox only for an active member with the edit permission. With the send
permission alone the choices are locked with *Mit diesem Absender wird nichts zugeordnet* and a
forged one is refused before any connection (*Nicht gesendet: Mit diesem Absender dürfen Sie
nichts im Verlauf zuordnen*); the text stays a draft and can be sent without the assignment.
When the copy is imported, the worker gives it only the assignments its author may make at that
moment, checked with the author's access like a change in the message view (E2: membership, edit
permission, no other active responsible colleague, the target's view permission and tenant;
`DEEC_Mail_Access::actAs()`). Rights withdrawn between sending and import leave the copy without
them; the accepted send stays unchanged and keeps them for the author's own history.

**Copy in Sent.** Per mailbox, off by default (*Kopie in Gesendet*, mailbox details; owner for
a personal, administrators for a shared mailbox); only needed when the provider does not store
sent messages in the Sent folder itself. Only after acceptance, only the prepared message (same
bytes and Message-ID), only to the one folder the server marks as `\Sent` or one chosen
explicitly, never the INBOX; with several marked folders none is chosen (*missing*, the
mailbox details ask for a choice). When sending, the attempt records the target folder and the
account it is planned for (`mailsend.copybinding`: tenant, mailbox, type, owner, address, IMAP
server, port, security and user). The worker writes it with its next run, 20 per run, and first
checks the basis again: the option still on, the same account, the same target folder, the
author active and still allowed to send from the shared mailbox (or the owner of the personal
one). A changed basis ends the copy as *skipped*: an older job never writes into a changed
account or folder; the message stays sent and recorded in DEWAWI.

Before its own `APPEND` the worker searches the folder for the message (`UID SEARCH HEADER
Message-ID`, at most 10 candidates, messages already stored in DEWAWI compared locally, others
read with `BODY.PEEK`). A candidate is the copy only by its content: the same bytes, or every
header field of the sent message unchanged with the same body and only transport fields added
(Received, Return-Path, Bcc, DKIM/ARC, Authentication-Results, `X-*` and fields of local mail
stores). The Message-ID, subject, recipients or time alone never identify a copy. One proven
copy – for example the provider's own – is taken (*done*) and no `APPEND` follows; several
copies, messages with this Message-ID and other content, more than 10 candidates or a refused
search leave the copy *unclear*: nothing is written or assigned. Without any candidate the
worker writes one `APPEND` (`\Seen`, at most 25 MB), recording UIDVALIDITY and UIDNEXT before.
The location comes from `APPENDUID` with the folder's UIDVALIDITY; without it, or after a lost
answer (*append*), the same complete search decides before anything else, so a copy found
anywhere in the folder is never written twice. When the time budget ends during the search the
state stays and the next run continues. A changed UIDVALIDITY, or a changed basis after an
`APPEND` began, is *unclear*. Refused three times: *failed*; the author may then choose *Kopie
erneut ablegen* on the attempt page, which allows only the copy again (same basis, checked by the
worker) and never sends the message again. The imported copy is matched to the attempt once and
carries its assignments, so it appears once in the history. A provider that stores its copy only
after DEWAWI's confirmed `APPEND` leaves two physical copies in the folder; they are not merged
and the provider's copy gets no assignment. With the option off nothing is written; the
provider's copy is retrieved like any message of the folder and the history lists the send.
A provider copy with its own Bcc field or transport fields keeps them only in the protected
original: Bcc is never parsed, shown, searched, quoted, forwarded or listed for other members.

**Visibility.** A sent message and its attempt are visible only to the author (with Bcc and
refused addresses); a shared sender's attempts only while the author is still a member. Others
see the copy in a released Sent folder like any message there, and only as long as the folder
stays released. `X-DEWAWI-*` headers are never part of a message. The history of a contact or
document lists the author's own sent messages (marked *Aus dem Postfach gesendet*, with the
mailbox) and, once imported, the visible copy instead when it carries the assignment to this object – never both;
a copy without it (taken over without the right, see above) leaves the sent message listed. Opened from a history, the
attempt page leads back like a mailbox message does (*Zurück zu Angebot 41123*, `origin` and the return key `back`
as for messages, checked by `Mail_Service_Links::way()`; the object only as long as the user may open it), to the
same tab, search, date range and page; when the copy has taken its place meanwhile, the page lists it at the same
position. Messages of the mail module
are excluded from *Kontakte → Nachrichten*, resend and the admin export; the sending record
stores no attachment files. *Meine Entwürfe* lists all own open drafts and all own attempts in two
lists with their own pages (100 drafts, 20 attempts per page; each page link keeps the other
list's page). The attempt page lists the files as they were handed over (accepted, partly accepted
or unclear attempts): they are read from the protected stored message (`mailsend.rawpath`, checked
by size and SHA-256), never from a second file storage, and downloaded only by the author
(`compose/file`, GET, never inline); a part whose bytes cannot be proven identical is named only.

**Setup.** 1. Run the update (migrations 014 to 017). 2. Users who send personally need
*Send email* and an SMTP account in their profile or a further personal sender (*E-Mail →
Postfächer → Weiteren Absender einrichten*, needs the mailbox setup permission). 3. For a shared mailbox open *E-Mail →
Postfächer → <mailbox> → Absender*, choose the tenant account or enter an own account and save
(the test logs in without sending). 4. Allow sending for the members who answer for this
mailbox. 5. Optionally switch on *Kopie in Gesendet* after the Sent folder was retrieved once.

**Recovery.** An *unclear* attempt: check the recipient's mailbox or the provider's sent items,
then either leave it or take it over as a new draft from the attempt page. A sender whose
tenant account changed or whose own account is incomplete is shown with that problem; the
administrator saves the sender again. A copy in state *failed* (refused by the server) can be
stored again with *Kopie erneut ablegen*; *unclear*, *skipped* and *missing* copies are never
written automatically – check the Sent folder with another mail program if needed. The message
itself was sent in every case. *Nicht gesendet – Die Nachricht konnte vor dem Versand nicht
gespeichert werden* (`MAIL_SEND_STORAGE`): the message as sent could not be written below
`files/mail` (rights, a link, no space); nothing was handed over and the draft stays editable.
The PHP error log names it as `Mail send <attempt> stopped before transport: storage (<class>)`
next to `Email protection blocked message <id>: transport_preparation (<class>)`. After the
storage is corrected, the author sends the draft again; nothing is resent automatically.

### AI hints (E4.1)

Members of a shared mailbox, and the owner of a personal mailbox who released it, see at a glance which message needs a reply, what is urgent and what
the sender wants. The list shows a quiet tag beside the subject (*KI · Service · Dringend ·
Rückmeldung nötig*); the message shows the area *KI-Hinweis* with a summary, the need for action
(reply and urgency), a next step, a deadline quoted literally from the message and *Bitte am
Original prüfen*. Unclear values are marked as such. The filters *KI · Dringend*, *KI · Rückmeldung
nötig*, *KI-Kategorie* and *KI-Prüfung* (under *Weitere Filter*: *KI · Noch nicht geprüft*, *KI ·
Prüfung ausstehend*, *KI · Prüfung fehlgeschlagen*, *KI · Manuell prüfen (nicht an die KI gesendet)*,
*KI · Geprüft*) combine with all other filters and with *Alle als gelesen markieren*. *Manuell prüfen*
lists the messages never sent to the AI and without a result (credentials, text only in an
attachment, no text of their own, unreadable text): a person checks them; no check of existing
messages takes them again. The AI never answers, writes drafts, books appointments, promises anything or
changes messages, read state, processing state, assignments, folders, attachments or the IMAP
server; summaries stay German in both languages, a language switch requests nothing.

**Who decides what.**

| Step | Who | Where |
| --- | --- | --- |
| Own access of a company (E4.1a) | administrators of that company | *Einstellungen → Unternehmen und Benutzer → Künstliche Intelligenz*: own Anthropic key (stored encrypted), *KI-Hinweise für dieses Unternehmen einschalten*, daily limit; see [own access](#own-access-per-company-e41a) |
| Schedule and installation stop | operator | one cron entry for `application/cli/mail-ai.php`; `enabled = 0` in `[ai]` stops every transfer of the installation |
| Mode of a shared mailbox | mailbox administrators | *E-Mail → Postfächer → (mailbox) → KI-Hinweise*: *Aus* (default), *Nur auf Anfrage*, *Neue Nachrichten automatisch prüfen*; switching on needs the confirmation of the transfer note; every change is logged with actor and time |
| Mode of a personal mailbox | its owner alone (also an administrator for the own mailbox) | *E-Mail → Postfächer verwalten → (own personal mailbox) → KI-Hinweise*, the same three modes; see [personal mailboxes](#personal-mailboxes) |
| Check of one message | members with *Bearbeiten erlauben* (`canwork`); in a personal mailbox its owner | *Mit KI prüfen* / *Erneut versuchen* on the message (POST with the CSRF token; a second click creates nothing); members who only read see *Prüfen können Mitglieder mit Bearbeitungsrecht.* instead of a button |
| Check of ticked messages, checking again | members with *Bearbeiten erlauben* (`canwork`); in a personal mailbox its owner; the move permission is neither needed nor sufficient | *Mit KI prüfen (n)* for the ticked rows of the list of one inbox, *Erneut mit KI prüfen* on the message; see [ticked messages](#ticked-messages-and-checking-again) |
| Check of existing messages (E4.1b) | members with *Bearbeiten erlauben* (`canwork`); in a personal mailbox its owner | *Ungeprüfte Nachrichten mit KI prüfen* in the list of one inbox (all unchecked messages, or those of the current filter over all pages); *Restliche Prüfung beenden*; see [existing messages](#check-of-existing-messages-e41b) |
| Reading results | current members of a shared mailbox; the owner of a personal one | list and message; administrators without membership, other tenants, members added to somebody else's personal mailbox and a switched company see nothing |

Automatic mode queues only new messages that really arrive: in a shared mailbox those the import
itself opens as requests (E1C.3: arrivals in the inbox, not the mailbox's own sent mail), in a
personal mailbox the same arrivals without any processing state. Existing messages are never read
out on their own, only when a member or the owner starts a check of them (E4.1b).

#### Personal mailboxes

The owner of a personal mailbox with a mail account (not a further sender without one) uses the
same modes under *E-Mail → Postfächer verwalten → (own mailbox) → KI-Hinweise*. Each personal
mailbox is released separately and only by its active owner: switching on from *Aus* shows the
transfer note and needs its confirmation, which is logged as the owner's decision
(`mailboxlog`, action `ai_manual` or `ai_auto`, actor = owner). Only that entry gives effect to the
stored mode (`Mail_Service_Ai::released()`): a value set in the database, by an update, a copy, an
administrator or any other way, and a mode whose latest AI entry is not the owner's own choice
count as *Aus* – nothing is queued, shown or sent, and switching on needs the confirmation again.
Single checks and changes between *Nur auf Anfrage* and automatic need no further confirmation; a
release never starts a check of existing messages.

- **Company access.** Personal mailboxes use the company's own access and its daily limit together
  with the shared mailboxes; there is no key per user and no second billing. The setup page counts
  the released personal mailboxes and shows no name, subject or result of them. Without a usable
  access the mailbox page names the reason (*nicht eingeschaltet*, *ausgeschaltet*, installation
  stop) and to contact the administration; a released mode is kept during a pause and can be
  switched off, not changed.
- **Only the owner.** Only the owner sets the mode, requests, starts and stops checks and sees
  hints, AI filters, the transfer log and progress. Administrators (also in the mailbox list and its
  history), other users – also when added to the mailbox as members –, other companies and a
  company switched in the session get nothing; a direct URL or a changed id is refused (404, or 403
  for an administrator of the company).
- **Scope.** Only the direct INBOX on the mail server: no other folder, no imported file, never
  *Alle Posteingänge*. Automatic mode takes only real new arrivals from someone else (complete
  retrieval, unchanged UIDVALIDITY, arrival time, identity and duplicate checks): never the first
  retrieval, a resynchronization after a UIDVALIDITY change, old messages moved in, ambiguous
  copies, the own sent copies or a folder switched on later. The AI never changes read state,
  flags, folders, processing state, assignments, attachments or links and never sends.
- **End of a release.** *Aus*, removing the mailbox (`ai_removed`), another mail account
  (`ai_account`), and deactivating, deleting or moving the owner to another home company
  (`ai_ended`) end the release in the same transaction: the mode becomes *Aus* and all queued,
  waiting and running checks are dropped; a late answer is never taken over, also after an
  immediate new release, and nothing revives. A restored mailbox or account needs a new release.
- **Stop is no revocation.** *Restliche Prüfung beenden* only ends the remaining check of existing
  messages: a call already under way keeps its result while the owner's rights persist; single
  checks and new arrivals stay. A revocation (above) drops everything, including the call under
  way. Switching from automatic to *Nur auf Anfrage* drops only automatic checks; explicitly
  requested ones stay.

**What is sent, to whom.** Only the worker (`application/cli/mail-ai.php`) sends, never a web
request; one HTTPS request per message to `https://api.anthropic.com/v1/messages` (model
`claude-haiku-5-5`, fixed German instruction, structured JSON answer; no proxy, no redirects,
certificate checked, answer limited to 64 KB). Sent are the subject (at most 250 characters) and the
sender's own text of the message (at most 6,000 characters, a cut is marked), taken from the plain
text or the visible text of the HTML part (also `multipart/related`). Left out: sender and recipient
names and addresses, other headers and attachments. Quoted history, forwarded parts and the signature
are left out as far as they are recognized (`Mail_Service_Ai::own()`, for the HTML part also `visible()`):
lines quoted with `>`, quoted blocks (`blockquote`) of the HTML part, the separator `-- `, a German or English header of a quote or
forward (*Am … schrieb …:*, *On … wrote:*, *Von:*/*From:* followed by *Gesendet:*/*Sent:*/*Datum:*/*Date:*,
dashes before *Original Message*, *Ursprüngliche Nachricht*, *Weitergeleitete Nachricht*,
*Forwarded message* or *Original-Nachricht*), and what follows a German or English closing formula
(*Mit freundlichen Grüßen*, *Best regards* and the like) within the last 16 lines. Lines quoted with `>` are
removed in any language; a quote or forward header or a closing formula in other languages (Turkish, for
example) is not recognized, and the text after it is sent with the own text, masked like it.
The check for credentials described next runs on the subject and this own text before masking and shortening, so
on everything that is sent. Email addresses, links, IBANs, card numbers and phone numbers in the text are
replaced by placeholders. No tenant, mailbox, message or user identifier is part of the request. A message that
seems to contain credentials, has no own text (content only in attachments) or cannot be read
reliably is not sent and shows *Bitte manuell prüfen* with the reason. Credentials are a password,
key, token or one-time code with its value, also in running text in German, English or Turkish, before
or after its word and in a compound (*Ihr Bestätigungscode lautet …*, *Use … to sign in*, *PIN …*
without a colon, *WLAN-Passwort …*), in the subject, the text or only the HTML part; an order, invoice,
customer, ticket, tracking or item number and a voucher code stay usable (`Mail_Service_Ai::secret()`:
each such word is judged by up to 100 characters around it, its line and up to two non-empty lines
above and below, so a code standing alone between blank lines counts too; a text with more than 2,000
of them is left to a manual check; it also names the kind of what it found, never the value: credential,
password, code, a value next to a sign-in word, or the limit for an unreadable text or more than 2,000 words).
The same check keeps such text of an attachment, a company document, the conversation, a previous
suggestion or a note of the user out of a reply suggestion. The text of a message is
untrusted data: the instruction tells the model to follow no instruction in it, and the answer is
accepted only in the fixed form (category, priority and reply from fixed lists, summary ≤ 300,
next step ≤ 160, deadline ≤ 160 characters, counted in characters, not bytes). The instruction asks for
shorter targets with reserve (summary about 200, next step about 100, deadline about 60 characters) and
for shortening by leaving out side matters, never by cutting numbers, amounts, units, negations,
deadlines or safety statements. A missing or empty summary and any other break of the form make the
answer unusable; an existing valid hint stays. Parts are left out safely: a summary over 300
characters, a next step over 160 characters, or a deadline over 160 characters or not found word for
word in the text, is not shown, the rest of the hint (category, urgency, reply) is kept, and the
hint names the missing part (`mailai.omitted`, migration 026: `summary`, `nextstep`, `deadline`)
with a link to the text of the message; the conversation overview shows the subject with *Zusammenfassung
zu lang – bitte Original lesen*. A hint whose deadline was left out is never suggested for tidying up
and is listed *Zu prüfen* until a person confirms or removes it; a long summary or next step left out
keeps nothing from tidying up. Nothing is ever shortened. A message for a manual check links to its attachments (when the
content is only there) or to its text. Results since this change carry version 3.

**Concern before sender (instruction version 4).** The instruction orders a message by its concern, not by its
sender or the way it was sent. Advertising is every message whose concern is selling, marketing or news of offers:
the sender's own advertising and newsletters, advertising of others through a platform, a mailing service, an
association or a partner (partner and sponsor offers, recommendations), and a platform's own advertising (premium
offers, profile views, circulars, event notices). A message about a concrete process of the company is no
advertising, also when it is sent automatically or contains advertising: the message, question, request or review of
a person, a booking or order, a file transfer, an account, invoice or security message; the process decides its
category. A person writing through a platform is ordered by the concern (for example *Angebotsanfrage* or
*Service*), with a reply when asked for. Files sent to us are no advertising, their expiry is the deadline, word for
word; an own transfer that was downloaded is information (*Sonstiges*, no reply), one that expires has its deadline,
one that failed or was refused needs to be sent again (reply *ja*). Account, invoice and security messages of a
platform are *Buchhaltung* or *Sonstiges*. A deadline is only an action of ours due by a named time (user decision of
27.12.2026): a promise of the sender ("wir liefern bis Freitag"), the validity of a price or offer and advertising
pressure ("nur bis Sonntag") are none and belong at most in the summary; an action asked for still sets the reply and
the next step, and deadlines confirmed by a person stay. The effect comes only through the existing holds and doubts (a reply, a
deadline outside advertising, a business category hold; *Sonstiges* of a notification or list message is to check;
advertising with a deadline or an unclear field is to check); there is no new category. Results of earlier versions
stay as they are and are never requested again on their own; only a check a person starts gives a new result.
Results since this change carry version 4.

**Kind of response (instruction version 5, user decision of 27.12.2026).** Beside `reply` (ja, nein, unklar) the
AI names the kinds of the response needed, several at once: *schriftlich* (a written reply), *rueckruf* (a call
back asked for), *handlung* (another action of ours, such as downloading files, clarifying a failed transfer, keeping
an appointment, checking an account or answering through a portal or form) and *intern* (internal work only). They
are stored once each, sorted and joined by commas in `mailai.replykind` (migration `1.3.1-1.3.3/007`): empty when none
is needed, NULL for results of earlier versions, which are not checked again. The technical expiry of
a download is no deadline; the next step says to check whether the files are already there. When it is unclear whether or which response is needed,
`reply` is *unklar* and the list holds only the certain kinds. The list and the message page show the kinds (*Rückruf
· schriftlich antworten*); an earlier result still says *Rückmeldung nötig*. A reply is prepared without a request
only for *schriftlich* and, as before, for an earlier result (below); written replies a person asks for stay possible for every message, and nothing is
ever sent automatically. The kinds decide the open rank, its reason and whether *Antworten* is the row's main action
(*Was ist offen?*, ranks 3 and 4); people's decisions and results without kinds rank as before. Since version 6
(VM-193, user decision of 30.12.2026) an order, a commission or a confirmation we have to process is *handlung* also
without an explicit request, so it stays a task; this applies to new checks only, earlier results are neither checked
again nor completed, and everything keyed on the kinds treats a result of version 5 like one of version 6. Holds and doubts still
go by `reply`. A suggestion (version 7) never states a result still to be found out (a check, a measurement,
availability or a release) as certain and names it as missing, and asks which value applies when the mail names two
for the same detail.

**Call back (VM-129, VM-130).** A row of *Was ist offen?* whose AI check read a call back and no written reply, and
whose need people did not decide, offers *Zurückrufen* with the number as its main action, a `tel:` link. The number is
the first stored phone number, else mobile number (never a fax), of the one contact the message is assigned to
(directly or through a contact person), else of the one contact the sender's exact address belongs to; only for users
with the view permission of contacts. Two contacts, no stored number or no permission give no link; nothing is taken
from the message's text. In such a row the reason names the kinds, so the AI tag beside the subject leaves them out;
other lists show them there.

**What is stored.** `mailai` holds one row per message: state, the result fields, the time of
the valid result (`checked`; a message has a result exactly when it is set, also while it is
checked again), the
model, the token counts, an error code and for an unusable answer its reason (`detail`); never the
request, the answer or the key. `mailaiusage` counts calls, failures and tokens per tenant and UTC
day, `mailaifailure` the failed calls of a day by error and reason. Results are removed with their message
(foreign key `ON DELETE CASCADE`), are not part of the data export and are hidden as long as the
mailbox is *Aus*, the company's access is off or the member lost access. Switching to *Aus* discards
waiting work; switching on again sends nothing again; stored hints reappear unchanged. A new IMAP
server or account on the mailbox switches its AI hints off (logged); the previous approval does not
cover the new source.

**Processing.** `mail-ai.php --mode=run` (cron, every minute) takes at most `calls_per_run`
messages (default 5) and stops a company at its daily limit per UTC day (set on the setup page,
default 50; failed calls count); tenants take turns. Every check is reserved atomically with its generation, holds no
database lock during the HTTP call and is checked again before sending and before its result is
stored: mode and the owner's release (personal mailboxes), membership and edit permission of the
requester or ownership (manual checks), processing state (shared) and server removal (automatic
checks), folder (inbox), message version and the company's access. Work
that waits longer than 24 hours expires (shown as failed with the reason). Errors are kept apart:
access refused (401/403) and TLS problems pause the checks of that company for 15 minutes, server errors, network
problems and timeouts for 5 minutes, overload (429) until its `retry-after`; such a check is tried
again after 2 and 10 minutes, at most 3 times. An unusable, refused or invalid answer fails only
that message (see [failure reasons](#failure-reasons)). When the connection breaks after the
request left, nobody knows whether it was processed and billed: the check is marked as failed
(*unclear*) and is never repeated automatically; *Erneut versuchen* names the possible extra cost.
Waiting checks show whether they wait for the daily limit or a pause.

**Immediate processing.** A request made by a person for one message – *Mit KI prüfen*, *Erneut
versuchen* and *Erneut mit KI prüfen* on the message page, *Vorschlag schreiben*, *Neuen Vorschlag
schreiben* and *Vorschlag überarbeiten* – is written to the queue as before and then processed at once in the same web request,
by the same code the worker runs for it (`Mail_Service_AiWorker::now()`, `Mail_Service_Suggest::now()`):
the same reservation (daily limit, access and generation in one short transaction, no lock during the
call), the same tenant key, the same checks before and after the call and the same result. The
session is closed before the call, so the user keeps working in other tabs; the page shows *Vorschlag
wird geschrieben … Sie können weiterarbeiten; er erscheint hier von selbst.* and replaces the section by itself as soon as the result is there (the page polls
its own state every 3 seconds, later every 15; polling never calls the provider and is sent with
`Cache-Control: no-store`). Typed notes, drafts and the focus stay untouched. Exactly one place wins
each request: a second click, a second window, a reload or the worker at the same moment find the
item reserved and start nothing; the worker takes only what was not processed at once. Interactive
calls are limited by named database locks (`GET_LOCK`, the name contains a hash of the database
name): at most 1 per user, 3 per tenant and 6 per installation at the same time, each held only for
the call and released at its end; with all slots in use the request waits up to 30 seconds for a free one
(`SLOT_WAIT`, about three calls of other users; a call usually ends by then, so a few colleagues asking at the same moment
are all answered within seconds; only one request of a user waits, a further one of the same user at that
moment is queued at once) and then stays queued for the worker
(*Gerade laufen viele KI-Anfragen. Der Vorschlag wird in wenigen Minuten im Hintergrund geschrieben
…*). The request may run up to
120 seconds (`set_time_limit` only for it; provider timeout 60 seconds). While a request waits for a slot it
holds no slot, no transaction and no row or table lock (the session is already written; only a named
lock marking the one waiting request of the user), and PHP's `max_execution_time` counts CPU time on
Linux, which waiting hardly uses. **Web server limits:** the whole request takes up to 30 seconds of
waiting plus the call (at most 60 seconds) plus the reading before and after it. PHP-FPM's
`request_terminate_timeout` must be 0 (the default) or at least 150 seconds, as it ends the process
without clean-up (the call then stays *unclear* until the worker's clean-up). A shorter wall-clock limit
of the web server or proxy in front of PHP (e.g. nginx `fastcgi_read_timeout`, Apache `ProxyTimeout`,
often 60 seconds) ends only the browser's wait: the request goes on, and the page reads the state again
by itself (a suggestion says that the answer did not arrive, a check reloads the page) and shows the
result as soon as it is there. A provider error, timeout or
refusal of one immediate call is treated exactly like one of the worker (pause, retry after 2 and 10
minutes for checks, *unclear* never repeated, failed suggestions with *Neuen Vorschlag schreiben*);
the reason is shown in plain words. An unexpected fault of DEWAWI in an immediate request ends that
check or suggestion as failed with a fixed reason, never as a server error page for the page's own
request and never as an endless *wird geprüft*: before the call was reserved as *aborted* (nothing sent
or counted), after it as *internal* (detail *code* or *runtime*; counted with the day's failures, as the
call may have been billed). A fault of the database or a fatal error (the time limit of PHP) after the
reservation ends it at once as *unclear* (suggestions: *interrupted*; a revision keeps the version before)
instead of only after the ten-minute clean-up, and the slots are released. None of these is repeated by
the worker or by itself; the user asks again (a new generation, so a late outcome of the older one changes
nothing), and *Erneut versuchen* names the possible extra cost. An earlier result stays. The log names
only the class and the file and line of the fault. A request whose answer is an error page (the page
without its script) offers *Zurück zur Nachricht*; with the script the page reads its state again. The
message page reads a waiting or running check every 5 seconds for two minutes, then every 15 seconds
until a hanging check has been ended as *unclear*. A daily limit reached, a pause, a missing key or the operator
stop leave the request queued with the reason (e.g. *Das Tageskontingent ist ausgeschöpft; der Vorschlag
folgt nach dem Tageswechsel (UTC) oder verfällt nach 24 Stunden.*). Such a request then reads *Vorschlag (…) ist angefordert.* without
the promise *wird gleich geschrieben*; a pause after a provider error (5 or 15 minutes, or `retry-after`)
holds immediate requests exactly like the worker and ends early when the access is changed. Ticked messages, checks of existing messages and new arrivals stay
with the worker, so a large check never delays a request of a person. Without the worker nothing
changes for them; the cron entry is still needed for them and for queued requests.

**Status without network.** `php application/cli/mail-ai.php --mode=status` prints JSON: `stopped`
(`operator` for `enabled = 0`, `config` for an unreadable `configs/mail.ini`, otherwise `null`),
model and calls per run, the number of checks per state and error, and per tenant (`tenants`) the
access (`own` or `none`), whether it is active, the key (`stored` or `removed`, never the key), the
daily limit (`calls_per_day`) and the share of it for checks of existing messages (`bulk_per_day`), today's
calls, failures and tokens and an active pause. It never reads or decrypts a
key, never connects anywhere and shows no message content; it therefore proves no external
connection. `--mode=run` prints the counters of the run (`calls`, `done`, `failed`, `manual`,
`discarded`, `waiting`, `queued`, `limited`), `stopped` (only for an installation stop) and
`blocked` (companies left out in this run with the reason, e.g. `{"12": "auth"}`); a second run
during a running one ends with `busy`. Development versions before the removal of the operator
access also printed `legacy` and `legacy_key`; both are gone, and `DEWAWI_MAIL_AI_KEY_FILE` as well
as `[ai]` `clients[]` and `calls_per_day` are ignored.

**Heartbeat and AI line.** Each `--mode=run` that gets its turn records its start and end in
`mailworker` row 2 (row 1 is the IMAP worker; a data row, no schema change). The page *Künstliche
Intelligenz* shows whether the background check runs (a start within 15 minutes) and the calls per
run, read only. Members of a mailbox see one line per INBOX list and on the mailbox page
(`Mail_Model_Inbox::aiStatus()`): checked, open, running, skipped (30 days), failed and to check by
hand, the last check and why open checks wait (background check not running, a pause, the daily
limit or its share for selected and existing messages, until the next UTC day); details fold open,
and waiting checks older than 20 hours are named before they expire after 24 hours. Numbers only, for
the mailboxes the user is a member of and sees hints of; a personal mailbox only for its owner.

#### Failure reasons

Every failed call is counted per tenant, UTC day, error and reason (`mailaifailure`); a failed message
keeps the reason of its last answer (`mailai.detail`). Only fixed codes are stored, never message
text, sender, model output or key. An answer the transport cannot use (`invalid`) has one of these
reasons: `status` (unexpected HTTP status), `size` (larger than the response limit), `body` (no JSON), `shape` (not a message, for example an
error object), `model` (another model answered), `max_tokens` (cut off at the token limit, also by
thinking), `stop` (ended otherwise before the end of the turn), `block` (another kind of content
than text and thinking), `blocks` (not exactly one text), `json` (text without JSON), `object` (JSON
that is no object). A readable result that breaks the contract is `invalid` with `fields` (missing or
extra), `type` (no string or not valid text), `value` (category, urgency or reply outside their
values) or `summary_empty`; `summary_long` (over 300 characters, counted until a too long summary was
left out instead) and `length` (summary empty or a text too long, before version 3) stay readable
in the history. Other errors (`timeout`, `network`, `tls`,
`auth`, `ratelimit`, `server`, `request`, `refused`, `unclear`) are counted without a reason. A fault of
DEWAWI after the call is `internal` with `code` (an error of the program) or `runtime` (an exception);
one before the call (`aborted`, same reasons) made no call and is only kept on the message.
`--mode=status` adds `reasons` (failed messages by `error.reason`) and per tenant `failures_today`
(today's failed calls by error and reason, for example `{"invalid.max_tokens": 6, "timeout": 1}`);
the setup page *Künstliche Intelligenz* shows today's and this month's failed calls by reason,
folded below the usage. Calls and failed calls count requests per UTC day; one message may have needed
several. Apart from them the page states the messages as they are now: with a hint, waiting, failed
without a hint (can be checked again) and to be checked manually only; numbers that are zero are left out. The validation is unchanged and the token limit stays at 2,048 tokens
(`Mail_Service_Ai::MAX_TOKENS`, thinking included): frequent `invalid.max_tokens` are the evidence
for raising it, other reasons point elsewhere. Counts before migration 023 have no reasons.

#### Dropped checks

A check that is no longer allowed or needed is dropped (`discarded`) and keeps why in `mailai.error`
(`Mail_Service_AiWorker::SKIPPED`): `access` (the tenant's AI access changed or was switched off,
also by an installation stop), `mailbox` (mailbox removed), `mode` (the mailbox's AI check switched
off, set to requests only for an automatic check, or a personal mailbox no longer released),
`rights` (the requester, or the starter of a check of existing messages, may no longer edit the
mailbox), `stopped` (the check of existing messages was stopped), `deleted` (message deleted),
`changed` (message retrieved anew with other content), `moved` (no longer in the inbox), `removed`
(an automatic check or one of existing messages whose message was deleted on the server) and
`handled` (an automatic check in a shared mailbox whose message is already done). These are not
technical failures: most are dropped before any call; one dropped after a call (its result came too
late) was counted as a call. Checks dropped before 1.2.2 have no reason, and none is inferred.

Nothing dropped is repeated on its own. The message page names the reason; editors can request a
check there (it counts as a call), readers learn who can, and a message outside the inbox is not
checked. The list finds such messages with the quick filter *Nicht geprüft*; messages deleted on
the server only together with *Auf dem Server gelöschte Nachrichten einbeziehen*. The setup page
*Künstliche Intelligenz* lists the checks dropped in the last 30 days by reason, apart from failed
ones, and `--mode=status` adds `skipped` (all dropped checks by reason, `unrecorded` before 1.2.2).
For example, automatic checks of new arrivals that were deleted on the mail server before the cron
reached them show as `removed`: there was nothing to decide any more.

Below these numbers, *Nachrichten ohne Hinweis nach Ursache* lists the messages without a result by
cause with the day of their last attempt, in two groups that are never mixed: *Fehlgeschlagen* (sent
to the AI, the answer unusable or refused: `mailai.error` with `detail`) and *Nur manuell prüfbar*
(never sent, no request used: `attachment`, `empty`, `credentials`, `unreadable`). Causes the
current check no longer gives are marked *früherer Fehler* (`Admin_Service_Ai::EARLIER`): `invalid`
without a reason (recorded before migration 023 of 1.2.0 stored reasons) and `invalid.length` (until
18 December 2026 a too long part refused the whole answer; since 1.2.0 it is left out and the hint
kept). Such messages are old states, not new failures; they stay failed until a member with *Bearbeiten
erlauben* checks them again (list filter *Fehlgeschlagen*, each check one counted request); nothing is
repeated automatically. The section opens by itself while such earlier failures exist. The message list
shows the same difference beside the subject (*KI · Prüfung fehlgeschlagen* or *KI · manuell prüfen,
nicht an die KI gesendet*).

#### Own access per company (E4.1a)

An administrator of a company stores the company's own Anthropic key under *Einstellungen →
Unternehmen und Benutzer → Künstliche Intelligenz*; the costs are billed to that Anthropic account.
The page is offered only to active administrators in their own company (not after switching to
another company); rights are checked in the database on every request. It shows the state with the
one next step first, then the key state (*Gespeichert (verschlüsselt)*, never the key), the last
connection test, the released shared mailboxes and the number of personal mailboxes their owners
released, activation and daily limit (used by both together), the calls of today and
of the current month (UTC) with the calls left today, and a change log without values. The key field
is shown only while no key is stored; afterwards it is folded under *Schlüssel ersetzen*.

- **Key.** Entered in a password field that is never filled again, sent only by POST with the CSRF
  token. It is stored encrypted with the installation key of `DEEC_Mail_Credentials` (purpose
  `anthropic`, bound to the company and the service) in `mailaiaccess.credential`; it never
  appears in the page, logs, exports, the status output or arguments. Without a usable
  installation key (`configs/mail-credentials.key`) nothing is stored. A new key replaces the old one;
  an empty field keeps it. There is no other source of a key: no file, server variable or
  configuration entry is read.
- **Switching on and daily limit.** *KI-Hinweise für dieses Unternehmen einschalten* (preselected for
  the first setup, so key and activation take one save) and the daily limit (1–5000 checks per UTC
  day, default 50; failed calls count). Mailbox administrators then
  release shared mailboxes as before (*E-Mail → Postfächer → (mailbox) → KI-Hinweise*); a mailbox
  page without a usable access points administrators to the setup page.
- **Connection test.** *Verbindung testen* sends one GET request for the model's metadata
  (`/v1/models/claude-haiku-5-5`) with the stored key – no mail content, no analysis, not counted in
  the daily limit; at most once every 30 seconds, not while the operator stopped the installation.
  Results: model reachable, key refused, no permission, model not available, rate limit, server
  or network problem, certificate problem, unusable answer.
- **Changes.** Every saved change raises the revision of the form; a form that is out of date is
  refused. Switching off, removing or replacing the key discards waiting and running checks of the
  company (results that arrive late are dropped; consumption stays counted); changing only the
  daily limit keeps them. *Schlüssel entfernen* needs a confirmation and switches off.
- **First setup.** A company without an entry has no access. The first save takes over nothing
  from before: in the same transaction all shared mailboxes of the company are set to *Aus*
  (logged) and open checks, also of a check of existing messages, are discarded – also while the
  operator stops the installation; results that arrive late are dropped. The page names the
  affected mailboxes and the number of open checks above *Speichern*; no further confirmation is
  needed. Afterwards each mailbox is released again. Switching off, a new limit or any other change
  of an existing entry keeps the mailbox modes. `enabled = 0` in `[ai]` (also an unreadable
  `configs/mail.ini`) stops all companies.
- **Worker.** One run serves all companies; each check, of a shared or a personal mailbox, is sent
  with the key of its company and counted in its daily limit. Pauses
  after errors (key refused, rate limit, server) apply per company; a new key ends the pause of its
  company. Before sending and before taking over a result the worker checks again
  that the access is active and still uses the same key.

#### Check of existing messages (E4.1b)

Messages that were in the inbox before the AI hints were switched on are checked only when a
member with *Bearbeiten erlauben* starts it in the list of **one shared inbox**, or the owner in
the INBOX of the own released personal mailbox, whose hints are on (*Nur auf Anfrage* or
automatic; in *Nur auf Anfrage* this start is the request). Under *Alle Posteingänge* the same
start covers every such inbox the user may edit, and only these: messages of mailboxes the user
may only read are counted apart (*n weitere Nachrichten liegen in Postfächern, die Sie nur lesen
dürfen*) and never queued, mailboxes with hints off are left out. It is not offered in folders
below the inbox (customer folders included) or in other folders; members who only read see the
progress only.

- **Kind.** The AI filter of the list decides what the start takes: without it or with *KI · Noch
  nicht geprüft* the unchecked messages (*Ungeprüfte Nachrichten mit KI prüfen*); with *KI ·
  Prüfung fehlgeschlagen* the failed checks again (*Fehlgeschlagene Prüfungen wiederholen*), except
  those the AI service refused for the message itself (`refused`, `request`): they are named
  (*n Prüfungen hat der KI-Dienst für die Nachricht selbst abgelehnt*) and can be requested again
  one by one on the message; with *KI · Geprüft* the messages with a result (*Geprüfte Nachrichten
  erneut mit KI prüfen*, with the note on further costs). A result stays shown until a valid new
  one replaces it; a failed or dropped repeat keeps it. Pending checks are never taken.

- **Scope.** Without filters: every unchecked message of the inbox, read or unread, with or
  without processing state. With filters (search, unread, dates, processing, AI filters): exactly
  the unchecked messages of the current hits over **all pages**, not only the visible page. The
  label names the scope. Unchecked means: never checked, or a check that was dropped (e.g. by a
  stop or switching off). A start for unchecked messages never queues a result, a waiting or
  running check, *Bitte manuell prüfen* or a failed check again; failed checks and results are
  taken only by the kinds above, through the matching AI filter, or one by one (*Erneut
  versuchen*, ticking, [checking again](#ticked-messages-and-checking-again)).
  Messages no longer on the server are left out; at most 5,000 messages per start: the newest by
  date of receipt, as the list shows them (ties: the latest stored), so an initial import that
  stores old mail after recent mail does not push the recent mail out.
- **Start.** *Ungeprüfte Nachrichten mit KI prüfen* opens the count, the scope, the checks still
  possible today and the note on transfer and costs; *Prüfung starten (n)* queues them (POST with
  the CSRF token). The selection shown is bound to the start: the list carries the newest message
  shown and a digest of tenant, user, place (the mailbox, or all inboxes), filter, the count and the
  ordered messages taken (at most 5,000, also over all inboxes together). The start checks rights
  and selection again while it holds the mailboxes concerned (in a fixed order) and queues exactly
  these messages, one `mailaibulk` row per mailbox; messages arriving later follow the normal rules only. Any
  difference (another count, other messages of the same count, another filter or user) starts
  nothing and the list shows the current selection, opened; a filter that would be ignored or an
  invalid digest is refused. A double click, a second editor or a simultaneous start on another
  connection never queue more than was shown, and every message once. Opening or refreshing the
  list, saving settings, the update and switching on the automatic mode never start it.
- **Processing.** The web request only queues (`mailai.state = 'queued'`, `origin = 'bulk'`, one
  `mailaibulk` row per start); only the worker sends. New arrivals and individually requested
  checks go first. The check of existing messages uses at most four fifths of the company's daily
  limit, rounded down, counted against the same UTC day as all other calls (failures included):
  0 of 1, 1 of 2, 3 of 4, 4 of 6, 8 of 10, 40 of 50. With 3 calls already used of 50 it may make 37
  more, and new arrivals and single checks the remaining 10. Automatic retries of its messages
  (waiting after a temporary error) stay within this share; due retries go before queued messages,
  which are sent by date of receipt, newest first (ties: the latest stored), also for checks
  started before this order: their messages and results stay as they are. With a daily limit of 1 no check of existing messages is possible: no start is
  offered and a start is refused; a check already running after the limit was lowered shows as
  paused, can be stopped and continues once the limit is raised. The rest continues on the next
  UTC days. Queued messages do not expire while they wait; the 24-hour expiry applies from the
  moment one is sent. Tenants still take turns. Before sending and before taking over a result the
  worker checks again: the access, the mailbox mode, the folder (inbox), the message on the server,
  the starting editor's membership and edit permission and that the check was not stopped.
  *Jetzt prüfen* on a queued message or one waiting for a retry checks it next, as a requested
  check outside the share.
- **Progress and stop.** The list shows *geprüft*, *ausstehend*, *übersprungen* (moved, removed or
  stopped) and *fehlgeschlagen*; messages the check did not send to the AI are counted on their own
  (*nicht an die KI gesendet … bitte selbst prüfen*, with a link to *KI · Manuell prüfen*), not as
  checked. It also shows why it waits (today's share used, pause, no share with this
  daily limit). Failures are grouped by what happened, each with what helps: the AI service was
  unavailable or busy for a while (`timeout`, `network`, `tls`, `ratelimit`, `server`, `unclear`,
  `expired`: checking again usually succeeds), its access was refused (`auth`: inform the
  administration), its answer was unusable (`invalid`: checking again is possible) or it refused the
  message (`refused`, `request`: only one by one); *Fehlgeschlagene anzeigen* opens the list with
  *KI · Prüfung fehlgeschlagen*, where they can be started again. Skipped ones are explained in one
  line (stopped, or no longer allowed when their turn came). The reason codes stay in the
  [failure counts](#failure-reasons). Under *Alle Posteingänge* the progress covers the checks of
  all listed mailboxes together, and *Restliche Prüfung beenden* those the user may edit. *Restliche Prüfung
  beenden* drops the remaining queue of the mailbox; results, new arrivals, requested checks and a
  call already under way stay. Switching the mailbox to *Aus*, switching the company's access off,
  a new key, removing the key and the first setup of the company's access end the check as well;
  nothing of it is sent later, also after switching on again.
- **Rights withdrawn.** Removing the starting editor from the mailbox or revoking their *Bearbeiten
  erlauben* ends their checks of that mailbox; deactivating or deleting the account or moving it to
  another home company in the user administration ends their checks in all mailboxes of the old
  company (a mere company switch in the session changes nothing). This happens in the same
  transaction as the change (also for partial saves of the user page), and a start at the same
  time waits for it and is then refused. Unlike a stop, a call already under way loses its result
  as well: queued, waiting and running messages are dropped, so a late answer is never taken over,
  also when the right is given back at once; restored rights revive nothing. The same ends the
  editor's own checks of single messages (ticked alone, from the message page, also *Jetzt prüfen*
  on a queued message). Other editors' checks and automatic checks of arrivals stay. The worker
  still checks the editor's rights before sending and before taking over a result. Dropped messages count as unchecked and can be started again. A message the check
  finished (result, failure, manual check, skipped) and that is later checked again on its own keeps
  that outcome in the progress (`mailai.bulkstate`): a finished check with two results stays *2 von
  2 geprüft*; such a check is neither ended by a stop nor revives the check. Messages no longer
  linked to the check (deleted, or detached by an earlier development version when checked again)
  are shown as *nicht mehr zuzuordnen*; nothing is derived for them. After the end, the list
  shows the final state of the checks ended last (all starts ended by one stop together) for seven
  days.

#### Ticked messages and checking again

In the list of one inbox whose hints are on (a shared inbox for members with *Bearbeiten
erlauben*, the INBOX of the own released personal mailbox for its owner), rows carry a tick that
may be checked; it is the same tick column as for moving, independent of the move permission:
members who may check but not move tick for the AI only, members who may move but not check see no
AI button, readers see no tick. The same ticks are offered under *Alle Posteingänge* for the rows
of inboxes the user may check there (moving stays limited to the list of one mailbox).

- **Why a row has no tick.** Where a page offers ticks, an inbox row without one shows a disabled
  tick and a short reason next to its subject, linked to the tick for screen readers: *KI-Prüfung
  läuft* (waiting or running), *Manuell prüfen*, *Nur lesen* (a mailbox the user may only read) or
  *KI-Hinweise aus*. Above the list the page names these rows with their numbers (*Nicht auswählbar
  auf dieser Seite: 2 mit laufender KI-Prüfung · 3 nur lesbar*); a page without any tick names
  them once (*Keine Nachricht dieser Seite ist für eine KI-Prüfung auswählbar: …*), unless only
  switched-off hints explain it. The reasons are notes only: each request is decided again.
- **The page tick.** The tick in the head of the tick column (on narrow screens a line above the
  list) ticks every row of the page that offers a tick, never rows of other pages and never rows
  without one; it is shown partly ticked while only some are. The bar counts the ticked rows
  against those the page offers (*3 von 9 ausgewählt · 1 nicht auswählbar*). Checking all hits over
  all pages stays the [check of existing messages](#check-of-existing-messages-e41b).

- **Mit KI prüfen (n).** The button counts the ticked rows that may be checked and requests
  exactly these (POST with the CSRF token, at most the rows of one page: 50, on the start view up to
  55 with its first open matters, `Mail_Model_Inbox::PICKABLE`). It never covers all pages:
  *alle Seiten* of moving does not apply to it, and without ticks it is disabled; *Ungeprüfte
  Nachrichten mit KI prüfen* stays the separate action for all hits. When ticked rows already have
  a result, the bar shows new ones and checks again apart (*2 neu · 1 erneut*) with the note that a
  check again is a further charged call; there is no further confirmation. The list comes back with
  its page and filter and the outcome (*Prüfung mit KI angefordert: 2 neu · 1 erneut*, plus those
  already requested and those not requested); read state, processing state, folder and the IMAP
  server stay unchanged. The bar counts the rows to move (*Ausgewählt: n*, only where the list can
  be moved) apart from the rows to check (*Mit KI prüfen (n)*); ticked rows that may only be checked
  are left out of a move. Without JavaScript a move with such a row is refused with a notice (*Es
  wurde nichts verschoben*), as nothing can be assigned safely.
- **Once per message, bound to the state shown.** Every message has one row with a generation.
  Every form that requests a check (the ticks of the list, *Mit KI prüfen*, *Erneut versuchen*,
  *Erneut mit KI prüfen* and *Jetzt prüfen* on the message, also in its refreshed part) carries
  the state it showed for each message (`seen`: generation and processing state of the row, `0`
  without one). The request is taken only while the row is still in exactly that state; it is
  decided under a lock of the message (also while it has no row yet), so two editors on two
  connections, a double click, a reload of the request, an old form after a result (also of the
  same second), after a failure, after a stop or after a result that arrived meanwhile never create
  a further check or call (*bereits vorgemerkt* or *nicht angefordert*). A form without a valid
  state requests nothing. A refreshed page shows the new state and may request exactly one new
  check, also after a failure; until a valid result replaces it, the previous result, its date and
  its AI filters stay. The limited automatic retries of a running check are unaffected.
- **Only the ticks offered for the AI.** Only rows the list offers to check carry their state;
  rows ticked for moving only or whose check already waits are no part of the AI selection, so they
  neither enlarge it nor turn one ticked message into several (one stays a single check). *Alle
  Seiten* applies to moving only: a request for checks with it is refused with a notice, as is one
  in which no ticked row can be checked; nothing is requested then.
- **Daily limit.** One ticked message is a single check like on the message page (first, outside
  the share). Several are checked together within the share for existing messages (four fifths of
  the daily limit, `origin = 'select'` together with `bulk`), before the queue of a check of
  existing messages and newest by date of receipt; they do not expire while they wait. With a
  daily limit of 1 there is no share: several ticked messages are refused with a notice, a single
  one can be checked.
- **Rights.** The request checks for every message the tenant, membership and edit permission (or
  ownership) and the mode; messages without them are not requested, a request with none allowed is
  refused (403, another tenant 404). The worker checks again before sending and before taking over a
  result. Removing a member, revoking *Bearbeiten erlauben*, deactivating, deleting the account and
  moving it to another home company drop that member's selected and single checks in the same
  transaction (rolled back with it, nothing ends); a late answer of a call under way is never taken
  over, the call stays counted in the daily usage, and rights given back, also in the same second,
  revive nothing. Other members' checks and automatic checks of arrivals stay. The move permission
  plays no part.
- **Checking again.** *Erneut mit KI prüfen* on the message (with the cost note) or ticking a
  message with a result requests a new check. Until it succeeds the previous result stays valid
  and visible in the list, the message and the AI filters (the message is not *noch nicht
  geprüft*); the message says that the check again waits or runs. If it fails or the message has
  to be checked manually, the previous result stays with that note; stopped or dropped, it stays
  without one. Only a successful check replaces it (with a new `checked`), and an answer of an
  older generation is never taken over, so a late result never overwrites a newer check.

#### Operation of the AI hints

1. **Update.** Take over the code and run the migrations through the update page as usual
   (`1.1.9-1.2.0/018-mail-ai-hints` adds `mailbox.aimode`, `mailai` and `mailaiusage`,
   `019-mail-ai-access` adds the empty tables `mailaiaccess` and `mailaiaccesslog`,
   `020-mail-ai-bulk` the empty table `mailaibulk` and `mailai.bulkid`, `023-mail-ai-failures`
   the empty table `mailaifailure` and `mailai.detail`, `024-mail-ai-repeat` `mailai.checked`,
   taken over from the finish time of existing results, `025-mail-ai-bulk-state` `mailai.bulkstate`,
   empty for existing items, `026-mail-ai-omitted` `mailai.omitted`, empty for existing items,
   `027-mail-follow-up` `mailai.duedate` and the empty tables `mailfollow` and `mailfollowlog`,
   `028-mail-reply-suggestion` the empty tables `mailguideline` and `mailsuggest`,
   `029-mail-suggest-instruction` `mailsuggest.instruction`, empty for existing suggestions,
   `030-mail-suggest-basis` `mailsuggest.basis`, empty for existing suggestions, which then count as
   written on a changed basis, `031-mail-knowledge` the empty tables of attachment text and company
   knowledge and the columns `mailsuggest.sources`, `mailsuggest.rights` and
   `maildraft.suggestsources`, `032-mail-documents` the empty tables of document folders and places,
   the details and decisions of documents and the reach existing documents had (all staff); back up
   and check the state before). A plan with 023, 024, 027, 028, 031 or 032 runs on the terminal route
   (the foreign keys and new tables of 023, 027, 028, 031 and 032, the data change of 032 and the
   data change of 024 are outside the browser route): after the
   approval it shows the complete command, with `systemUpdates.phpCliPath` set in
   `configs/database.ini`, in the form
   `/usr/bin/php8.3 /path/to/dewawi/tools/update-hosting.php --config=/path/to/dewawi/configs/database.ini --environment=production --command=execute --request=<id>`.
   Run exactly the command shown, once, as the user of the web server. Only a start that ended
   before its acceptance (busy, refused, start window passed; nothing executed) may be repeated with
   the same command within the approval window. Once accepted, a failed, interrupted or unclear run
   keeps the maintenance and is not repeated: inspect schema, history and request records first, and
   a remainder after a clean stop needs its own preparation and approval (see
   [database updates](../tools/updates/DATABASE.md#concurrency-and-interruption)). After a first update every mailbox is *Aus* and nothing is sent:
   without an own access of a company and without the cron entry, no request is ever made. The
   update never calls the API; the web interface calls it for mail content only for a request a
   person made for one message (immediate processing, see above) and for the explicit connection
   test of the setup page. **Updates from the browser:** every web request holds the shared update
   gate, also during an immediate AI call (the provider call at most 60 seconds, the whole request at most
   120 seconds, plus up to 30 seconds waiting for a free slot); an update started from the browser
   waits only 8 seconds for running requests and may therefore end with *busy* while such a call
   runs (start again a moment later), while an update from the terminal waits up to 300 seconds.
2. **Schedule, once per installation.** One cron entry as the user that runs the mail retrieval
   (e.g. the web server user), next to the unchanged entry of `mail-sync.php`:

   ```cron
   * * * * * APPLICATION_ENV=production /usr/bin/php8.2 /path/to/dewawi/application/cli/mail-ai.php --mode=run
   ```

   An existing 5-minute entry (`*/5 * * * *`) keeps working; replace it with the line above (see the
   recommendation below). Do not keep both entries.

   The entry needs no key and no variable for it. Never add a second AI entry: a run that starts while
   another one runs ends with `busy` (database lock), so overlapping starts send nothing twice.
   Check it with `--mode=status` (no network) after the first runs.

   **Capacity and schedule (measured with the stand-in provider, `tests/mail/ai_load.py`).** What a
   person asks for (a suggestion, its revision, a check of one message) never waits for this entry: it
   starts within about 35 ms of the click and is shown about 25 ms after the provider answered (the rest
   is the provider's answer time).
   Eight users of one company asking at the same moment are all answered in the page within about three
   provider times: 3 calls of a company run at a time, the others wait up to 30 seconds for a slot.
   Measured (DEWAWI's own work before and after each call about 20 ms): 8 users with 2 seconds per call,
   last answer after 6.5 seconds; with 6 seconds after 18.4 seconds; with 10 seconds after 30.4 seconds;
   10 users with 6 seconds after 24.6 seconds, none of these left to the worker (with the former 10
   seconds of waiting, 2 of 8 were left to it at 6 seconds and 3 of 8 at 10 seconds). Of 10 users with
   10 seconds per call, 9 were answered in the page and one was left to the worker after 30 seconds. So
   about 3 × 30 / provider seconds requests of one company at the same moment are answered in the page
   (about 15 at 6 seconds, 9 at 10 seconds); further ones, and a third request of the same user
   while the second waits, are left to the worker. A run busy with the queue does not delay them.
   The entry paces the background and picks up what was left to it: with 5 calls per run every 5
   minutes (at most 60 calls an hour) 110 ticked messages together with 3 arrivals per run took 34 runs
   (about 2.8 hours); with 10 calls per run, 14 runs. **Schedule:** run the entry every minute
   (`* * * * *`, the line above): overlapping starts end with `busy`, nothing is sent twice, each call
   still counts against the company's daily limit (so the costs per day do not change, the limit is
   only reached earlier on a busy day), new arrivals are checked and requests left to the worker are
   answered within about a minute, and 110 ticked messages take about half an hour instead of hours.
   Raise `calls_per_run` only where a backlog remains, moderately (e.g. 10) and so that the calls of
   one run (about 5 seconds each, one after the other) end within the interval.
3. **Own access of a company (recommended).** An administrator of the company opens *Einstellungen
   → Unternehmen und Benutzer → Künstliche Intelligenz*, enters the key created in the company's own
   Claude Console (workspace limited key), switches on, sets the daily limit, saves and uses
   *Verbindung testen*. The key is stored encrypted, the costs go to that account; nothing is
   configured on the server. **Key change:** create the new key in the console, enter it on the
   page (waiting checks are discarded, the pause ends), then delete the old key in the console.
   **Loss or leak:** delete the key in the console immediately and *Schlüssel entfernen* on the
   page; store a new one when available. **Switching off:** clear *KI-Hinweise für dieses
   Unternehmen einschalten* and save – waiting checks are discarded, results stay.
4. **Scope.** Each company decides with its own access and the mailbox modes which shared
   mailbox may use the service; each owner of a personal mailbox decides for it alone (an update
   never switches one on); `configs/mail.ini` needs no entry. Only the installation stop and
   the calls per run are set there (sample in `configs/mail.sample.ini`):

   ```ini
   [ai]
   ;enabled = 0
   ;calls_per_run = 5
   ```

   Recipient of the data is Anthropic (Claude API) under the agreement of the account whose key a
   company stores; what is sent, left out, stored and removed is described above. For the affected
   data the company, together with the operator where it processes the data on the company's
   behalf, checks the
   legal basis, the data processing agreement, a possible transfer to third countries and
   retention (see [data processing
   addendum](https://privacy.claude.com/en/articles/7996862-how-do-i-view-and-sign-your-data-processing-addendum-dpa),
   [data residency](https://platform.claude.com/docs/en/manage-claude/data-residency),
   [retention](https://privacy.claude.com/en/articles/7996866-how-long-do-you-store-my-organization-s-data),
   [EDPB on international transfers](https://www.edpb.europa.eu/sme/be-compliant/international-data-transfers_de)).
   DEWAWI records no such confirmation.
5. **Start with real mail.** On the mailbox page (*E-Mail → Postfächer → Info → KI-Hinweise*) an
   administrator selects *Neue Nachrichten automatisch prüfen*, confirms the transfer note and
   saves. From then on new arrivals in the inbox are checked within about 5 minutes. To see a
   result at once, a member with *Bearbeiten erlauben* opens an existing message of the inbox and
   clicks *Mit KI prüfen*. *Nur auf Anfrage* checks only messages chosen this way. Start with
   *Nur auf Anfrage* on one mailbox and a few messages before choosing the automatic mode. Existing
   messages of the inbox are checked only when a member starts it in the list (*Ungeprüfte
   Nachrichten mit KI prüfen*, [existing messages](#check-of-existing-messages-e41b)); first try a
   filtered selection of a few messages and check the results before starting the whole inbox.
6. **Check the first result.** The member sees the hint on the message (the area refreshes itself
   for about two minutes while the check waits) and compares it with the original. The operator
   follows time and consumption with `--mode=status` (calls, failures and tokens of today, states
   and error codes) without seeing content. A waiting, failed or finished check is named on the
   message.
7. **Switch off and restart.** *Aus* on the mailbox page stops new transfers for the mailbox at
   once and discards its waiting and queued checks; stored hints are hidden and remain in the database
   (they are removed with their messages). Content already sent cannot be recalled. To stop the
   whole installation, remove the cron entry or set `enabled = 0`; mail retrieval, sending and all
   other mail functions are not affected. **After restoring a backup** keep the AI cron entry
   disabled, let the mail retrieval catch up (status *Aktuell*), check the modes on the mailbox
   pages (a restored mode may be older than the last decision) and switch each mailbox that should
   not continue to *Aus*: this discards the checks queued in the backup or by the re-imported
   messages. Releases of personal mailboxes are restored with `mailbox.aimode` and `mailboxlog`;
   only their owners can switch them off, so inform them, or keep the AI cron off until they did. Also open the setup page of each company with own access: the restored state and key
   may be older than the last decision (switch off or store the current key). Then enable the cron
   again. Checks waiting longer than 24 hours expire in any case.

#### Operator checklist

- **Two schedules, nothing else.** Mail retrieval every minute
  (`* * * * * php …/application/cli/mail-sync.php --mode=run`) and one AI run every minute
  (`* * * * * php …/application/cli/mail-ai.php --mode=run`), both as the user that owns
  `files/mail/`. Personal and shared mailboxes need no further entry, key or variable.
- **What proves what.** A stored key on the setup page proves only that it is stored encrypted.
  *Verbindung testen* proves that the key and the model answer (metadata only, no mail, not
  counted). Only a processed check proves the whole path: `mail-ai.php --mode=status` shows today's
  `calls` per tenant and `items` by state (`done`), the message shows the hint. The status itself
  contacts nothing and never reads a key.
- **Configuration.** `configs/mail.ini` is optional for the AI hints. A file with the entries of
  earlier versions (`enabled = 1`, `clients[]`, `calls_per_day`), the cleaned sample and a missing
  file have the same effect (no stop, 5 calls per run; the daily limit comes from each company);
  `DEWAWI_MAIL_AI_KEY_FILE` is ignored. `enabled = 0` stops every transfer of the installation
  (status `stopped: "operator"`), a file that exists but cannot be read stops as well
  (`stopped: "config"`).
- **Keys.** The provider key of a company (Anthropic) is stored in the database, encrypted with the
  installation key `configs/mail-credentials.key`; the installation key is no provider key and is
  never sent. If a company stores the same provider key that the operator used before, deleting that
  key in the Claude Console also interrupts the company's access; give each company its own key.
- **Backup and restore.** Back up and restore the database, `files/mail/`, `files/library/`,
  `configs/mail-credentials.key` and `configs/mail.ini` together and keep their owner and modes
  (key file `0600`, created that way; originals `0640` in directories `0770`), all owned by the user
  that runs the web server and both workers. A restore
  brings back the modes, the releases of personal mailboxes and queued checks; follow step 7 above
  before the AI cron runs again. Run isolated restore tests without the AI cron and without real
  mail servers.

#### Switching from the operator access of earlier development versions

Development versions before 1.2.0 also accepted a release by the operator: `[ai]` `enabled = 1` with
`clients[]` and `calls_per_day` in `configs/mail.ini` and a key file named by
`DEWAWI_MAIL_AI_KEY_FILE` in the cron entry. The current version ignores all of it; a company
without its own access sends nothing. Installations that use that release switch in this order:

1. **Before taking over this version**, while the previous version still shows the operator access:
   find every installation, company and schedule that depends on it; check the server state, a
   current backup and that it can be restored, and that `019-mail-ai-access` and
   `020-mail-ai-bulk` are complete in the migration history (both keep the mailbox modes; they are
   not executable over HTTP: plan and approve them on the update page and run the terminal command
   shown there, then verify completion). Stop if anything is unclear.
2. **Per company**, still with the previous version and the unchanged AI cron entry (including the
   key file variable): an administrator stores a fresh key of the company's own Anthropic account
   over HTTPS on the setup page and confirms the switch there (open checks are discarded, the
   shared mailboxes go to *Aus*). During an installation stop (`enabled = 0`) postpone the switch
   rather than lifting the stop for it.
3. **Check.** *Verbindung testen* (model metadata only), set one mailbox to *Nur auf Anfrage*, check
   one suitable message with *Mit KI prüfen*, compare result and usage, then release the wanted
   mode deliberately. Do not start a check of existing messages as part of the switch.
4. **After every company is proven:** remove only `DEWAWI_MAIL_AI_KEY_FILE=…` from the existing AI
   cron entry (no second entry) and only the outdated AI lines (`clients[]`, `calls_per_day`) from
   `configs/mail.ini`; then take over this version. Deactivate the old operator key in the Claude
   Console and verify a successful run without the file. Delete the old key in the console and the
   key file (e.g. `/etc/dewawi/mail-ai.key`) only after a separate decision. Keep and back up
   `configs/mail-credentials.key` and `configs/mail.ini`: the own keys of the companies can only be
   read with the installation key. Neither the application nor a migration deletes key files.

#### Transfers before 1.3.2: candidate evaluation

From 1.2.0 to 1.3.1 the check for credentials (`Mail_Service_Ai::secret()`) recognized one-time
codes and passwords in running text only in a few spellings, so such values could reach the AI
provider of the company (security correction of 1.3.2). `tools/mail-secret-candidates.php` lists,
per company, the stored traces of a transfer whose content today's rule recognizes, so the operator
can tell those concerned to change passwords or regenerate recovery codes. It reads only, asks no AI
and writes nothing but its new report. Only the operator runs it, on the installation itself.

```sh
php tools/mail-secret-candidates.php --config=/secure/read-only.ini --base=/var/www/dewawi \
    --client=1 --operator-user=42 --report=/root/zs11/client-1.jsonl [--mailbox=7] \
    [--since='2026-01-01 00:00:00'] [--limit=1000] [--after-hint=0] [--after-suggestion=0]
```

- **Account.** `--config` names a private (`0600`) database configuration of an account that may only
  read: `SELECT`, `SHOW VIEW` and `USAGE`; a role, proxy, column privilege, write privilege or the
  grant option stops the tool (`grants`). The session and its one transaction are read-only besides.
- **Operator.** `--operator-user` administers the company `--client`: the designated system operator
  any company, an active administrator the own company and its child companies, never the parent.
  One company per run; other companies are never read.
- **Report.** A new file in an existing private directory (`0700`, outside the installation and the
  repository), written `0600`, never overwritten. One JSON line per finding and a closing summary.
  Standard output shows the summary counts only; errors only a fixed code (`arguments`, `paths`,
  `report_exists`, `operator_tenant_or_base`, `mailbox`, `grants`, `report`, `failed`).
- **A finding** names the message (`message`, internal ID), its mailbox (`mailbox`, `mailboxname`),
  the day of receipt, the sender's domain, the kind of the value (`code`, `password`, `credential`,
  `signin`, `limit`), the way (`path`), the scope, the evidence, the minute of the transfer, whether
  the stored message is the one sent (`content`), the trace (`mailai:<id>`, `mailsuggest:<id>`) and
  for a suggestion its requesting user. Never the value, an excerpt, the subject, a name, an
  address, a file name or the title of a document.
- **Ways.** `hint:<origin>` (the message itself), `suggest:message`, `suggest:conversation` (another
  message of its conversation; `suggestion` names the suggested one, `part: sentreply` an answer
  sent without a copy), `suggest:attachment` and `suggest:knowledge` (`source` names the record),
  `suggest:notes` (the user's instructions), `suggest:previous` (an earlier version sent back for a
  revision).
- **Evidence.** `confirmed`: a result or an earlier version came back. `sent`: the provider answered
  with an error. `possible`: the call may have been made: every other trace that was started
  (a fault, an interruption, dropped or expired, or a hint whose last state followed a retry,
  such as one withheld for credentials). Traces never started are not listed.
- **Scope.** `own`: in the text as it is passed along today. `full`: only in the whole visible text
  with quotes and signature, or in the whole stored text of a source, which an earlier version may
  have passed along in part; such findings may overstate.
- **Limits.** Only stored traces count: a hint keeps only its last state, deleted messages and
  removed mailboxes leave none, so a missing finding proves no missing transfer. The conversation of
  a suggestion is rebuilt with today's messages and the requesting user's access; a source by its
  current record (`content: changed` when it differs). The rule recognizes what the security
  correction names, with its limits (see [Release notes 1.3.2](release-1.3.2.md#security-correction));
  some business numbers may be listed wrongly. What the provider kept is no part of it.
- Large companies are read in pages: run again with `--after-hint` and `--after-suggestion` set to
  `next_hint` and `next_suggestion` of the summary while `complete` is false (exit code 3).

### Was ist offen? und Aufräumen (E4.2)

After an absence with hundreds of arrivals the INBOX list offers two further views beside *Alle*,
for one mailbox or *Alle Posteingänge* (each row then names its mailbox). They only read: showing,
filtering and paging request no AI check and change nothing on the mail server.

- **Was ist offen?** ranks the messages that need work; within a rank what people set comes first
  (a confirmed deadline or a follow-up that is due), then the earliest deadline or follow-up, on the
  same day a message the AI rated urgent before the others, then the newest message. Under
  *Bearbeiten* and *Zu prüfen* a message without an AI result whose subject or start of text names a
  failure or standstill in the sender's own words (*ist ausgefallen*, *steht still*, *has failed*,
  *arızalandı*; `Mail_Service_Language::FAILURE`) comes first, with *Ohne KI-Prüfung: Hinweis auf
  Ausfall im Text – bitte prüfen*. The noun alone (a breakdown service, an invoice, an offer, a past
  case) is no such sign, and neither is mass mail by its headers, an own message or a text that says
  it is over or not urgent (*behoben*, *nicht dringend*, *resolved*, *giderildi*; `CLEARED`). The
  sign changes no rank and no count, is never *Dringend* and never among the first matters
  (`Mail_Model_Inbox::outage()`). Its rows, like the first matters of the start view,
  have a column *Handlungsbedarf* (on small screens a line of the card) with why the message is open
  and its actions (*Erledigt*), in two parts. First the next step and its day: what people decided
  (*Antwort nötig*, *Wir warten …*), *Ergebnis unbekannt: Status prüfen* after the AI's day passed,
  why it is to be checked, or the next step the AI named (*Techniker schicken*); beside it the
  deadline (confirmed, or the AI's with its words) or else a follow-up due today or past, and an
  answer that arrived while we wait. Then, muted, why: other follow-ups, a mark, the earlier
  message, why it is to be checked when the step is another, and what else the AI read (a requested
  reply and whether an answer is known, a call back, another action). What the AI read carries
  *KI* where it stands; a row without any of it names its rank. The AI's summary beside the subject
  takes one line and opens in full with a click or the keyboard (Block 8 (b)). The column is built
  from the row data, without a further query, and only for ranked lists:
  1. *Überfällig oder heute fällig* – a deadline or follow-up (the team's, or the user's own
     reminder) on or before today in the tenant time zone; the row says *überfällig* or *heute fällig*.
     A deadline only the AI named counts only while people decided nothing about the matter: once a
     person set *Wir warten …*, *Wir müssen antworten* or *Interne Bearbeitung*, that decision gives the
     rank and the AI's deadline stays a hint in the row with its day, until a person confirms it at
     the message (`Mail_Model_Inbox::peopleDue()`). A follow-up after today is such a decision too
     (*Wiedervorlage morgen* on a pickup whose day passed without news): the message waits (rank 5)
     until its day, and is due again on it.
  2. *Dringend* – an AI hint with urgent priority. A deadline alone is not urgent: a certain day
     after today (confirmed by a person, or named by the AI in words that give exactly one day
     relative to the message, below) is work by its day (rank 4) and becomes due on that day. The row
     then shows the day with the words and the date of the message (*Frist: Fr., 18.12.2026 („morgen“,
     Mail vom 17.12.2026)*). A deadline without a certain day – vague words, two days, an impossible
     date, or a deadline the AI had to leave out because it was not in the text – is not guessed: the
     words stay as they are with *Datum prüfen – an der Nachricht bestätigen*, and the message is listed
     under *Zu prüfen* (*Datum prüfen – die Frist am Original prüfen und bestätigen*) and never suggested
     for tidying up until a person confirms or removes the deadline. "morgen" in an old message is not
     tomorrow, and no date is invented.
     A deadline of the AI that names only a period of minutes or hours after its number and no other
     day or number (*innerhalb von 10 Minuten*, *24h*, *eine Stunde*, in German, English or Turkish,
     `Mail_Service_Language::MINUTES`, `HOURS`) is, as a rule, the validity of a link or code. Whether a
     deadline that ended still binds us follows one rule (`Mail_Model_Inbox::asks()`): the AI result asks
     something of us – a reply, a kind of response (written reply, call back, another action, internal
     work) or, for results before instruction version 5 without kinds, any category but *Sonstiges*,
     *Werbung* and *Unklar*. Then the deadline stays due also after it ended: a customer's day, an invoice
     or a promised day that has passed, and a period such as *innerhalb von 24 Stunden* on the day it
     ended (the time of the message plus the period, in the tenant time zone with its offset at that
     time, so also across a change to or from summer time). The rank, the day and the hint of a row each
     evaluate the rule once (`Mail_Model_Inbox::window()`). Otherwise – and for a period
     in automatic or mass mail or in a notice about an account or its security, also with a reply asked
     for – a period that passed since the message arrived, or a day that passed (the end of an offer or of
     a link's validity), is neither urgent nor due and names no day: the message is listed under *Zu prüfen* (*Frist „…“ abgelaufen (Mail vom …) – prüfen, ob noch etwas zu
     tun ist*; for a notice about an account or its security, as below, *Gültigkeit „…“ abgelaufen (Mail
     vom …) – kam die Anfrage nicht von Ihnen, den Zugang prüfen*), its AI tag there no longer marked
     urgent (the list and the quick filter *Als dringend eingestuft* keep the AI's rating), stays held back
     when tidying up and is neither moved nor done (`Mail_Model_Inbox::expired()`). A mark *Wichtig*, a
     request taken up, a follow-up or a day a person confirmed decide as before.
     A notice about an account or its security whose day is today or has passed (*gültig bis … 10:15*,
     *heute bis 18:30*) is never a task, also when the AI asks for an action: the link or code serves
     only the moment of the sign-in, so its notice stays to check and names no day, in a shared mailbox
     as well: open on its arrival is nobody's action; a person who takes it up has it as work. A later message of
     the same mailbox that provably continues the matter replaces the AI deadline of the earlier one: a
     message from the other side, checked by the AI with a day of its own, whose `In-Reply-To` names the
     earlier message or an answer of ours to it (sent through DEWAWI, or from the mailbox's own
     address). Its day counts (a pickup moved to a new day); the earlier message keeps no day of the AI
     and stays open with what it asks. The same subject, a later message without a day of its own, a
     sent reply alone, a later message deleted or removed on the server, or one in a folder of a shared
     mailbox not released to its members replaces nothing (`Mail_Model_Inbox::superseded()`).
  3. *Antwort nötig* – people decided *Wir müssen antworten*, the AI asks for a reply that is not yet
     known as sent, or the other side answered a matter we wait for (below); *Neue Nachricht im
     Verlauf eingegangen* then links that answer, and *Antworten* answers it, the current mail of the
     customer, not the original question.
     A requested reply shows *Antwort gesendet am …* when an answer is known (sent through DEWAWI, or a
     message of the mailbox from its own address that refers to it); otherwise *keine gesendete Antwort
     bekannt (vielleicht anders beantwortet)* – an answer from another program or address stays
     unknown. An answer to a later message of the same mailbox that replies to it (its `In-Reply-To`),
     such as the customer's follow-up, answers it as well when it was sent after it, as the
     conversation on the message page counts it; the list follows this one step only, a longer chain
     of follow-ups only the message page (`Mail_Model_Inbox::replied()`). This changes only the reply
     state (*Antwort nötig*, *Rückmeldung prüfen*, *Unbeantwortet*): the message's own deadline, action,
     urgency, hint and people's decisions stay listed. One row per conversation (M3 point 2): a message
     listed only for its need of a reply (3, or 6 below) is listed with a later message of the other
     side in the same mailbox and folder that replies to it (`In-Reply-To`, one step), asks a reply by
     its AI result, is no advertising and is not done; that row names it with a link (*Auch die frühere
     Nachricht dieser Unterhaltung ist noch unbeantwortet*, `Mail_Model_Inbox::followed()`, `earlier()`:
     the same rank decides both, so a message is hidden only where a later one names it). Work by the
     kinds of the response, a deadline, a reminder, an unclear result, the mark *Wichtig*, a request of
     a shared mailbox and every decision of people keep it listed on its own, and once the later message
     is done it is listed again. Nothing is completed: it stays in the inbox, in the search and under
     *Unbeantwortet*. A sent answer alone never closes a matter. Where the user may answer, the row's main
     action is *Antworten* (the existing draft, nothing is sent) – also for a due or urgent matter
     (ranks 1 and 2) that waits for our reply by the hint or by people's decision.
     By the kinds of the response (instruction version 5, below) only a written reply asked for keeps
     this; a call back asked for without a written reply is *Rückruf erbeten* (badge *Rückruf*), and
     *Antworten* is not emphasized.
  4. *Bearbeiten* – people decided so (*Interne Bearbeitung*), a request category (Angebotsanfrage,
     Bestellung, Service, Reklamation) of a result before version 5 (a category alone is no task: since
     version 5 a result naming neither a reply nor an action is under *Zu prüfen* below, *Kein Antwort-
     oder Handlungsbedarf erkannt*; VM-193), an open or taken request of a shared mailbox, a message marked
     important, or a certain deadline after today; also another action the AI read (*Handlung offen*, such
     as an answer only possible through a portal), still after a reply was sent, and internal work without
     a written reply (*intern zu erledigen*). Read messages stay: reading is not finishing. An open request
     of a shared mailbox stays here also with an unclear AI result or without one: it waits for the action
     of a member, so it comes before *Zu prüfen* (7).
     A request that is open only because it arrived so (nobody set the state, `workby` empty) is no work
     where the AI read that nothing is to be done: no reply, no kind of response, normal priority, not
     unclear, and the message starts no conversation (no In-Reply-To or References; an answer, also to
     a matter we wait on, stays). It counts as information, not among the tasks or the answers at a
     glance, and the INBOX list below the start view names it *KI: nichts zu tun* (a search list does
     not). Every decision of a person keeps it here: taken up, reopened, released, a confirmed deadline
     or *Wichtig*; so do a reply asked for, an unclear result, a deadline of the AI and a request
     category alone (*Zu prüfen*). The rule applies at the next page load from the stored results;
     nothing is recomputed and no AI is asked (Block 8 (a)).
  5. *Wir warten* – people decided that we wait for the customer, the supplier or an internal answer,
     an answered request, or a follow-up that is not due yet, also on a deadline only the AI named that
     passed.
  6. *Rückmeldung prüfen* – a message from a contact or contact person of the tenant (an active
     entry, exact address) or from the company of one (see *Zu prüfen* below) without an AI result that nobody answered (no answer sent through
     DEWAWI or from the mailbox's own address that refers to it or to a follow-up of it, as under 3) after one working day: 8 hours
     Monday to Friday between 8 and 16 o'clock in the user's time zone, evenings and weekends apart
     (a fixed rule, no setting; `Mail_Model_Inbox::responseSince()`), however old: the INBOX is a
     working list, and a message leaves it when it is done, answered or moved to another folder, never
     because of its age. Automatic notifications,
     mailing lists, suspected spam, done messages and our own are no such message. The row says
     *Seit mehr als einem Arbeitstag ohne Antwort*. Only users who may see contacts get this rank,
     since it tells that the sender is a contact; for others such a message keeps its other rank.
     Nothing is sent, notified or required for this; *Antwort nötig* (rank 3) stays for a reply people
     or the AI found to be needed, and rank 1 for a deadline that passed.
  7. *Zu prüfen* – a deadline without a certain day (rank 2), a failed check, one that needs a person
     (attachment only, unreadable), an unclear AI result, and unread messages without a result. That
     a message was sent automatically or to a list, or has no attachment, never proves that nothing
     is to be done: an unread automatic notification (`Auto-Submitted`, auto-reply headers) or list
     message without a result is listed *Automatisch versandt – kurz prüfen, ob etwas zu tun ist*
     with *Ganze Reihe anzeigen* (its tidy group). From the address of a contact or contact person
     of the tenant (an active entry, exact address) it is listed on its own, never left out as part
     of a series or routine, with *Von einem bekannten Kontakt, automatisch oder über eine Liste
     versandt – kurz prüfen, ob etwas zu tun ist*; users without the permission to see contacts read
     *Noch nicht mit KI geprüft* or *Ungelesen* instead. To keep recurring messages from filling the view,
     a series (the mailing list, else the sender, in its mailbox) is listed once, by its latest unread
     message without attachments; the earlier ones wait in its group, and once it is read the one
     before it stands for the series. A series is routine and stays out when the user read at least
     three of its messages of the last 30 days (in any folder the user sees) and none of the series'
     messages of those days led to something: no mark *Wichtig* or *Behalten*, no request a person took, no matter or
     reminder, no ERP assignment, no AI result naming urgency, a reply or business. One message of
     the series that mattered puts it back under *Zu prüfen*. Suspected spam without attachments
     stays out; with attachments, every message is listed. Routine and earlier messages stay in the
     list, among the unread and in the tidy group of their series; nothing is checked by the AI, moved or deleted for this.
     The series are read once per view, grouped (Mail_Model_Inbox::representatives()).
     An unread notification or list message that replies in an assigned conversation, answers an own
     message, comes from a sender the mailbox answered before or, to users who may see contacts, from
     the company of a known contact (`Mail_Model_Inbox::business()`, below under *Aufräumen › Zu prüfen*) is
     listed on its own as well, also after an AI result *Sonstiges* without reply, urgency or deadline:
     *Antwort in einer Unterhaltung, die einem Datensatz zugeordnet ist oder einen Vorgang hat …*,
     *Antwort auf eine eigene Nachricht …*, *Von einem Absender, dem dieses Postfach schon geantwortet
     hat …* or *Aus der Firma eines bekannten Kontakts, automatisch oder über eine Liste versandt …*; the newest message of a series that was worked on says *Aus einer Reihe, mit der schon
     gearbeitet wurde …*, each ending in *– kurz prüfen, ob etwas zu tun ist*. Unread it is listed here only, not under
     *Aufräumen*; once read it leaves *Was ist offen?* and is to check under *Aufräumen*. An AI result that found no advertising is a
     reason to check before tidying up only, not an open matter.
     An unread notice about a security event of an account (the subject or the first 1,500 characters
     name a new sign-in or sign-in attempt, a security warning, a locked, hacked or changed access or
     password, unauthorized or suspicious access, in German, English or Turkish;
     `Mail_Service_Language::SECURITY`, a part of `ACCOUNT`) is listed here on its own, also as an earlier
     message of its series and after any AI result: *Sicherheitshinweis zum Konto – direkt im Konto
     prüfen, nicht über Links der Nachricht, ob Sie es waren*; only a person knows whether it was ours, and a phishing
     mail that imitates such a notice gets the same reason, so the check is done in the account itself. A code or link the
     user asked for (*Ihr Anmeldecode*, *Anmeldelink*) is no such notice and follows the rules above,
     and suspected spam stays out (`Mail_Model_Inbox::security()`). Once read it leaves *Was ist offen?*
     and stays a doubt under *Aufräumen › Zu prüfen*.
  What people decided at the message (*Vorgang*, below) wins over the AI hint: a later AI check never
  changes it, and the AI's reply note gives way to it.
  Advertising the AI asks nothing for (category Werbung without a reply asked for and not urgent,
  also where it left either unclear) is never open, not even with its deadline or the day the AI
  read: both are a doubt under *Aufräumen › Zu prüfen* only, so the same message is not handled
  twice. It is open again as soon as a person keeps it, marks it *Wichtig*, takes it up in a shared
  mailbox, assigns it to a record or gives it a matter. A reply to an own message is never mere
  advertising by the AI's reading alone: when its In-Reply-To or the first or last of its References
  names a message of the mailbox from its own address or one sent from it through DEWAWI (the same
  technical reference as *Antwort auf eigene Nachricht* below, never its subject or sender), it is
  listed unread under *Zu prüfen* (*Antwort auf eine eigene Nachricht – kurz prüfen, ob etwas zu tun
  ist*, beside *KI · Werbung*) and, once read, is to check under *Aufräumen*, never moved with *Alle*.
  Suspected spam keeps no such protection.
  A delivery report of a mail system (`multipart/report` with a delivery status, RFC 3464) is read
  per recipient from its *Action* fields when it is stored: *Zustellung fehlgeschlagen* (every
  recipient failed), *teilweise fehlgeschlagen* (some failed), *verzögert* (delayed, none failed) or
  *Zustellbericht* (delivered, relayed or expanded). A message that only carries such a part, a
  report with an unknown action or without any recipient block is no report; nothing is guessed from
  the type of an attachment, the sender or the subject. A failed, partial or delayed report that names
  a message sent from its own mailbox (from the mailbox's address or through DEWAWI) is listed unread
  under *Zu prüfen* (*Zustellbericht – prüfen, welche Empfänger betroffen sind*) and is a doubt under
  *Aufräumen*, never moved with *Alle*; one naming another message or none may be forged (backscatter)
  and only carries its badge. A report changes nothing: the send state of the original
  message, its assignment and its matter stay, nothing is sent again and no reply goes to the mail
  system.
  Done requests (shared: the processing state; personal: *Erledigt*) leave the view. Each row shows
  the reason, the AI hint, the next step and in shared mailboxes who works on it. Personal mailboxes
  have no team states; their owner marks a message *Erledigt* (and *Wieder öffnen*); editors of a
  shared mailbox finish requests with their processing state as before. The overview counts the ranks
  and names per mailbox the unread messages not yet checked (the same messages as the filter
  *Ungeprüft* of that view: a message whose repeated check was dropped keeps its result and is not
  counted), with a link to the existing check of existing messages of that INBOX (its scope, daily room and cost note are shown there; nothing starts
  from this view).
- **Deciding in the row.** In *Was ist offen?* and among the first matters of the start view, the column
  *Handlungsbedarf* lets whoever may change the matter (the owner of a personal mailbox, editors of a shared one) decide
  the next action without opening the message. One action fits the reason of the row and stands beside *Erledigt*: a
  reply prepared for the user and ready (*Vorschlag öffnen*, the suggestion at its message; nothing is taken into a
  draft or sent), an action whose day passed without news (*Wiedervorlage morgen*), a day the AI named that no person
  confirmed, today or later (*Frist bestätigen*, that day), a request of a shared mailbox nobody took up (*Übernehmen*). *Nächste
  Handlung* holds the others the matter allows: confirm or drop the deadline, follow up tomorrow or next week or remove
  the follow-up, *Antwort nötig*, *Intern bearbeiten*, wait for the customer, the supplier or colleagues, or back to the
  hints. Each is a form of the matter (`mail/index/follow`, `Mail_Service_Follow`) or of the processing state
  (`mail/index/work`, take) with `return=list`, bound to the revision the row showed like the message page, with the
  same rights and CSRF check; readers see none of it. A day is never guessed: a deadline without a certain day stays to
  be confirmed at the message. The answer returns to the same list – its place, filter and page as the server validates
  them for any way back (`IndexController::context()`), never an address from the request – and opens it where the row
  was: a notice stands before the row that followed it (`nextrow`, `#mail-decided`), or at the top when that row is not
  on the page. It names the message, what was stored and where the message is now (*Jetzt unter „Wir warten“*,
  `Mail_Model_Inbox::rankOf()`, or *Nicht mehr unter „Was ist offen?“*). *Rückgängig* takes the decision back within
  15 minutes: the state before it is kept in the session of the user who decided (never taken from a request) and
  written back only while the matter or request is as the decision left it; a change made since by anyone stays
  (*Nicht rückgängig gemacht*). Undoing a taking up restores the state before exactly, nobody named. An outdated row
  changes nothing and says so in the list. No AI call, nothing sent, nothing changed on the mail server.
- **On to the next open message.** A message opened in *Was ist offen?* names beside *Zurück zur Liste* the open
  message that followed its row in that list (*Nächste offene: <subject>*), or *Keine weitere offene Nachricht* at its
  end. Each link of the view carries the place of its row (`pos`, the row's key in the list's order as
  `Mail_Model_Inbox::messages()` pages by it); the server accepts it only for an open view and in the form that order
  allows, and looks up the next message in the list of the same place and filter as it is now
  (`Mail_Model_Inbox::nextOpen()`: the same scope, rights and ranks, the current message left out; one lookup besides the
  two reads any ranking of the open view makes once per request, the contact permission and the series of notifications,
  so a message page opened there costs at most three queries more, about 0.2 s on 20,400 messages). So a
  decision on the message page that moves it elsewhere in the list does not change which message follows, and a changed
  or forged place leads at most to another message of the user's own list. The notice of a decision there
  (what is to do, deadline, follow-up, handing over or releasing a request), and of *Erledigt* for a request of a shared
  mailbox back in the list, adds
  *Weiter zur nächsten*. Nothing jumps by itself and nothing is marked as read but the message a user opens; the way back
  leads to the list without the place. Messages opened among the first matters of the start view follow their order (*On
  from Zuerst bearbeiten*, below); messages opened elsewhere (the rest of the start view, other lists, an ERP object) name
  no next one.
- **Deciding on the message page.** Above the text, after the processing state, the page of a message that is open in
  *Was ist offen?* offers exactly the decisions of its row there, with the same emphasis and the same names: both come
  from one partial (`index/decisions.phtml`) over the same row (`Mail_Model_Inbox::openRow()`: the row of the open view
  narrowed to the message, as a page of that view reads it, and its prepared reply), whether the page was opened from the
  open view, a search, another list or directly. In a team mailbox they lead the row of the processing actions
  (*Offen*, the decision, *Nächste Handlung*, *Erledigen*), in a personal mailbox they stand alone in that place; the
  outcome of a decision stands directly above them. A reply prepared and ready leads to the suggestion on the same page.
  *Übernehmen* then stands there only, not a second time among the work actions. Each form returns with `return=message`
  to the same page with the list context the server validated (`IndexController::context()`; `return` is only `list` or
  `message`, any other value leads back to the message with the plain notice and without *Rückgängig*). The notice of the
  row stands at the top of the page (`#mail-decided`): what was stored, where the message is now, *Rückgängig* with the
  same rules as in the row, back to the page. *Nächste offene* stays as opened (`pos`), so a decision does not change
  which message follows. Messages no longer open and readers show no decisions there; the matter below the text stays.
  Cost: for whoever may decide the page reads the row, the series of notifications and the contact permission once per
  request (those two are already read when it was opened from the open view) and, for an open message, its prepared
  reply in two reads: measured over HTTP, a direct link to an open message costs six queries more than before, one opened
  from the open view three, one no longer open four, a reader's page none. `tests/mail/start.php` bounds the reads of the
  model (at most four, three after the way on, none for a reader) and `tests/mail/page_decide_http.py` the reads of the
  prepared reply over HTTP (an open message exactly two more than one no longer open); a bound of the six against the page
  before has no base within one run, as the permission read is shared with every page of the open view.
- **On after replying.** *Antworten*, *Allen antworten* and *Weiterleiten* on a message page opened in *Was ist
  offen?* carry its list context with the place of its row (`pos`) to the editor, and every step of the editor
  (saving, files, documents, sending) carries it on, in the address only: it is never stored in the draft, the
  message, the attempt or its record, and it never changes what is sent, to whom or from which sender. Sending and the
  page of the attempt check it again as any way back does (`ComposeController::carried()` with
  `Mail_Model_Inbox::context()`, the check of `IndexController::context()`); a place no longer valid is dropped, and
  without a valid row place nothing is carried on. The page of the attempt offers exactly one way on:
  - an attempt still running, failed, refused, blocked, partly refused or unclear: none; the problem and its next step
    (*Entwurf bearbeiten*, *Neuer Entwurf an die abgelehnten Adressen*, *Geprüft: als neuen Entwurf übernehmen*) come first;
  - a draft made from a prepared reply (M4-3): *Nächste vorbereitete Antwort*, unchanged, also when the message was
    opened in *Was ist offen?*;
  - otherwise, once the server accepted the message: the open message that followed its row there (*Nächste offene:
    <subject>*, `Mail_Model_Inbox::following()` from the row's `pos`, the answered message left out, so it never comes
    back as the next one even while it is still open), or *Keine weitere offene Nachricht* at the end of the list. It
    follows the list as it is now, as on the message page: a sent reply moves a message that needed one to *Wir
    warten*, so after the last message of *Antwort nötig* the way on is the first row of the next group, where
    messages answered before stand, never the one just answered.

  *Zurück zur Liste* leads back to that list whenever the context is valid. Nothing opens by itself; drafts, read
  state, revisions and the guard against a second send are unchanged. Answers begun anywhere else (another view or
  list, the rest of the start view, an ERP object, *Neue E-Mail*) are unchanged; one begun among the first matters of the
  start view follows them (below). Cost: the page of the attempt reads the place
  once (with the user of the model, two queries) and, for an accepted attempt, the next message: its lookup and the
  reads any ranking of the open view makes once per request (the series, the tenant's AI access, the contact
  permission, the user again), which
  the message page shares with its own ranking but the page of an attempt pays alone: at most seven queries more, none
  for an answer begun anywhere else. The page is loaded once per send, not per row, so the limit is fixed at the
  measured seven (`tests/mail/answer_next_http.py`, with against without the context). On 20,400 messages the model reads twice and takes
  as long as the way on of the message page (181 ms against 181 ms in the same exclusive run); `tests/mail/start.php`
  bounds the reads (at most three) and, in the exclusive timing run, the time (at most a fifth above that of the
  message page, never above 250 ms).
- **On from Zuerst bearbeiten.** The links of the first matters of the start view carry their place among them: the open
  view (`view=open`), `first=1` and the row's key in their order (`pos`, `Mail_Model_Inbox::pageKey()` from the row's own
  columns, no further query). The server accepts `first=1` only with an open view and a place in that form
  (`Mail_Model_Inbox::context()`) and drops it otherwise, so it never names a message of its own. Their message then names
  the next one in the order of the start view (openfirst: due by people, due by the AI's day, urgent, an action whose AI
  day passed, a reply), among ranks 1 to 3 only and past the five the start view shows (`nextOpen()` with `first`); work,
  waiting, replies to check and messages to check never come as the next one. After the last one: *Keine weitere dringende
  Nachricht* and *Was ist offen? ›*, the whole open view of the same place; the list that was started stays the bound,
  and nothing changes to another list by itself. *Zurück zur Liste* and every way to the list from such a message (*Erledigt*,
  a move, a mark: `IndexController::back()` leaves out the open view) lead to the start view, at the row where it still
  stands; after *Erledigt* of a team request its notice offers *Weiter zur nächsten* among the first matters. The
  decisions at the top of the page (*Deciding on the message page*) and an answer sent from it (*On after replying*)
  keep the place as they keep any other. Cost: the start view builds the links from the rows it reads; the message page
  reads the next one as after *Was ist offen?* (`tests/mail/first_http.py`: at most three queries more than without the
  place, measured: one).
- **On without a decision.** Once the urgent part is done, the rest of *Was ist offen?* holds the messages just decided
  between those nobody decided about yet. *Nächste ohne Entscheidung: <Betreff> ›* leads through the latter only. A message
  of the open view counts as **decided** (`Mail_Model_Inbox::decided()`, stored state only) when a person
  - took the request of a shared mailbox or reopened it (`bound()['work']`, a colleague as well as the user),
  - confirmed a day of the team matter or chose *Keine Frist* (`mf.deadlineset = 1`, with or without a day),
  - set a follow-up of the team matter or the user's own private one (`mf.followup`, `mp.followup`), or
  - set a need of the team matter (*Antwort nötig*, *Intern bearbeiten*, *Warten auf …*: `mf.need`).

  Nothing else counts: a matter emptied again (its row stays with `deadlineset = 0` and nothing set), an AI day alone, a
  mark (*Wichtig*), an assignment to a contact or process, reading or opening. Other users' private reminders never count;
  they are not even read (`viewJoins()` joins only the team matter and the user's own). Unlike `bound()['matter']`, which
  binds nothing for *Keine Frist*, the choice itself is a decision here; `bound()` is unchanged. The list, its ranks,
  order, numbers and pages stay as they are: whether a message is decided only chooses which one the way names next.

  The way starts in two places. Above the open view, *Nächste ohne Entscheidung: <Betreff> ›* names the first such message
  of the list as shown (its place, search and filter), only when there is one. At the end of the first matters, beside
  *Keine weitere dringende Nachricht* and *Was ist offen? ›*, on the message page and after sending, it names the first
  one of the whole open view, leaving out the message just open. Its link carries `view=open`, `undecided=1` and the
  place of its row (`pos`). The server accepts `undecided=1` only with an open view and a valid place
  (`Mail_Model_Inbox::context()`) and never together with `first=1`, which wins; otherwise it drops it. Its pages then
  name *Nächste ohne Entscheidung:* instead of *Nächste offene:*: the next message after the place in the order of the
  open view, all ranks, without a decision (`nextOpen()` with `undecided`). After the last one: *Keine offene Nachricht
  ohne Entscheidung mehr* and *Was ist offen? ›*. *Zurück zur Liste*, *Erledigt* with *Weiter zur nächsten*, the decisions
  at the top of the page and an answer sent from it keep the way as in *Was ist offen?*. A message just decided counts
  as decided at once, so the next one is the next undecided after its place. Cost: the open view reads the first one
  from the rows of its first page, with one query only when none of them qualifies (and on later pages); the message page
  costs as after *Was ist offen?* and the end of the first matters one query more (`tests/mail/undecided_http.py`: the
  message page at most three queries more, measured: one; the end of the first matters and the open view exactly one).
- **At a glance.** Above the controls of the start view (the unfiltered first page of an INBOX, no search, no later
  page), *Auf einen Blick* answers ten questions over every mailbox the user sees, also when one mailbox is open (the
  title then says so; the rest of the page keeps its place): *Heute erledigen* (rank 1), *Dringend* (2), *Nächste Frist*
  (the earliest later day the AI or a person named for an open message, with the entries of that day and the number of
  later ones), *Antworten* (3 with a written reply or none named), *Zurückrufen* (3 when the AI named a call back and no
  written reply), *Intern erledigen* (4), *Wir warten* (5), *Nur Information* (not open, no tidy-up kind, not done),
  *Gefahrlos aufräumen* (tidy-up candidates without a doubt, `tidyDoubt()`) and *Erledigt*. Each shows its number, a
  link to its list over all inboxes and, on the desktop, its first entries (up to three; one for the last three) linked
  to their messages; on the phone the entries are one tap away in the list. Work the AI has not checked yet is never one
  of the questions: it is named apart as „2 noch nicht mit KI geprüft – bitte prüfen“. The title leads to all open tasks
  („Auf einen Blick · 5 offen“, the number of *Was ist offen?*); rank 6 and 7 are no questions but a second link in the
  nearest cell, only when there is one: *Rückmeldung prüfen* beside *Antworten*, *Zu prüfen* (importance not known yet)
  beside *Dringend*, each with the number and list of its tab over all inboxes. On the phone the start view shows the
  block in place of the tabs, so these three stay one tap away; the other views and the desktop keep the tabs. The
  numbers come from the same scope and ranks as the tabs (`scoped()`, `rank()`): `Mail_Model_Inbox::start()` adds the
  entries to its grouped pass (`answerParts()`, a fixed limit per group) and `glance()` reads their names in one query.
  A reader sees the mailboxes they read, another tenant and a user without a mailbox nothing. No AI call. Cost: no extra
  scan of the messages; `tests/mail/start.php` checks the numbers against the ranks and `tests/mail/answers_flow.py` the
  page over HTTP, German and English.
- **Open in the team mailboxes.** The inbox opens with the personal mailbox. When nothing is open there, its start view
  and its open view (no search, filter, rank or *Seit meiner letzten Durchsicht*) name what is open in the team mailboxes
  of the user and the way there: „In Ihren Team-Postfächern: 3 offen. *Alle Posteingänge ›*“, linked to *Was ist offen?*
  of all inboxes. The number is the one of that tab for the same user (`IndexController::elsewhere()`: one count over the
  same scope, `Mail_Model_Inbox::ranks()` of all inboxes). Without a team mailbox, after leaving it, with something open in
  the personal mailbox or when the team mailboxes hold nothing open there is no hint; the default selection is unchanged.
  Cost: one query in that case only (bounded in `tests/mail/start.php`), none otherwise; `tests/mail/elsewhere_http.py`
  compares the number with the tab, readers and another tenant included.
- **Start view.** The unfiltered first page of an INBOX (one mailbox or *Alle Posteingänge*) shows
  a row of numbers above the list: *Alle*, *Was ist offen?* with the number of the actual open tasks
  (ranks 1 to 4, `Mail_Model_Inbox::tasks()`; waiting and those to check are counted apart, never in
  one total) and, for each rank with messages, *Fällig*, *Dringend*, *Antwort nötig*, *Bearbeiten*,
  *Wir warten*, *Rückmeldung prüfen*, *Zu prüfen*, then *Aufräumen*, *Information* (neither open nor to
  tidy up nor done) and *Erledigt* (`settled()`, counted in the same read as the ranks).
  Each number is the count of exactly the messages its link shows (`view=open&rank=…` narrows *Was
  ist offen?* to one rank; mailbox and filters stay), and *Alle* returns. Below, *Zuerst bearbeiten*
  lists up to five matters of ranks 1 to 3 with a badge
  (*Überfällig*, *Heute fällig*, *Dringend*, *Antwort nötig*), the reason and the next step, and a
  link to the whole view: first what is due by people (a confirmed deadline, a follow-up), then what
  the AI's deadline makes due (an obligation of today or a reply or call back still owed after its
  day comes before urgency without a day; an urgent word alone names no day; on the same day an
  urgent one first), then the urgent ones,
  then an action whose AI day passed while no reply is owed (a pickup, an appointment), then the
  replies, so such past days never push current deadlines, follow-ups and urgent messages out. That
  action shows *Ergebnis unbekannt: Status prüfen* beside *überfällig* instead of the stored next step, as
  the AI cannot know whether it took place (`Mail_Model_Inbox::passed()`); nothing is hidden or done with,
  and *Was ist offen?* keeps every one in its rank; then *Zum Aufräumen* lists the ten latest messages to tidy up one by one
  (below) with their number and *Alle n anzeigen*; then *Weitere Nachrichten* lists the rest in time
  order. The sections appear only on the first page without a search, filter or other folder.
  A message is listed once: *Weitere Nachrichten* leaves out the messages to tidy up on all of its
  pages and when all of it is moved (`Mail_Model_Inbox::rest()`, also applied by the server to a
  move), and the first matters on the page that shows them. A search or any filter lists every
  message again, also those to tidy up. Nothing new is stored: the ranks, rights and marks are
  those of *Was ist offen?*. The search line and the common filters stay visible; the AI filters
  moved under *Weitere Filter*, and the bar for ticked messages appears only once a row is ticked.
  Built in one pass (`Mail_Model_Inbox::start()`): one query ranks each message of the place once and
  counts what is open per rank, what can be tidied up, the state of the list and the first matters;
  the latest messages of the rest and to tidy up come from the newest messages of the place, and the
  rows shown are read by their IDs. Whether the AI hints of a mailbox are shown is checked once per
  query, not per message. No AI call and no mail file is read.
- **Seit meiner letzten Durchsicht** narrows the view to messages that arrived after the user's
  last finished review (per user and mailbox, `mailreview`). Only *Durchsicht abschließen* moves it,
  up to the newest message the page showed: opening, reading, retrieving, colleagues' work and their
  own reviews do not, and messages that arrive meanwhile stay new. A review can only be finished
  in the unfiltered view: with a search or filter the page hides other messages, so it offers the
  unfiltered view instead (*Durchsicht nur ohne Filter abschließbar*) and a forged request stores
  nothing. Older open matters stay counted
  (*Ältere offene Vorgänge ausgeblendet: n*) and one click away.
- **Aufräumen** suggests messages of the INBOX one by one, also a single newsletter of a sender:
  *Newsletter und Werbung* (a mailing list by `List-Id` or `Precedence: bulk/list/junk`, or marked to
  tidy up by hand), *Automatische Benachrichtigung* (`Auto-Submitted`, auto-reply headers) and
  *Spam-Verdacht* (the receiving server's `X-Spam-Flag`/`X-Spam-Status`). A mailing list forms one
  group; otherwise the sender keys the group, but never alone: a declared feature or the stored AI
  result is required, so an unsubscribe link alone is not enough. Never suggested: messages with
  attachments or ERP assignments, marked important or kept, taken or reopened by a person, and messages
  whose AI result names business (Angebotsanfrage, Bestellung, Service, Reklamation, Lieferung,
  Buchhaltung), urgency, a reply or an unclear case, or a deadline it named or left out that no person
  confirmed or removed, messages with an active matter (a need, a day a person confirmed, a follow-up
  of the team or the user's own reminder; a matter emptied again keeps nothing, its history stays), messages whose requested check has no result yet,
  replies in a conversation of the mailbox of which a message is assigned to a record or has such a
  matter (by its In-Reply-To or the first or last of its References; `Mail_Model_Inbox::conversation()`;
  also checked again before each move command), and notifications
  and list messages from the address of a known contact (as above) before an AI check found nothing
  to do; suspected spam stays spam, since spam forges its senders. A delivery delay
  with a deadline sent in the layout of a newsletter therefore stays among the open matters. No message
  is in both views: what *Was ist offen?* lists (`Mail_Model_Inbox::open()`) is never suggested here, also
  not in a group, its count or a move of all; an unread notification to check comes here once read, and
  *Weitere Nachrichten* of the start view keeps such a message. The
  tidy view lists every such message, newest first and in pages, with sender, subject, date,
  mailbox (in *Alle Posteingänge*), its kind and why it is suggested (*Von Hand zum Aufräumen
  markiert*, *Vom Mailserver als Spam gekennzeichnet*, *Als automatisch versandt gekennzeichnet*,
  *Über eine Mailingliste versandt*, *KI-Prüfung: Werbung*), a tick, the subject as the way to open it and two
  actions: *Behalten* and its usual way out (suspected spam to *Spam*, newsletters and advertising
  to the trash, notifications to the archive; one icon, as long as the folder exists). Ticked rows,
  or all of them over all pages, go to the archive, spam or trash together (the move of the list
  below; one mailbox at a time). Nothing is moved or deleted automatically.
- **Werbung einzeln prüfen.** Advertising that only the stored AI result names (category Werbung,
  not held by the rules above, without a list or notification header and not marked by hand) has its
  own area, view `single`, with the chip *Werbung einzeln prüfen* and a link in the tidy overview. It
  is never part of a group, of the latest messages to tidy up on the start view or of a move of many:
  the server offers and accepts no such move for it. Each row names *Nur die KI-Prüfung erkennt
  Werbung; nicht als Liste oder automatisch versandt gekennzeichnet* and has *Behalten* and the trash.
  Every message is in exactly one area (tidy view, this one, or the further messages). Which AI
  advertising goes here is one rule in `Mail_Model_Inbox::single()`; at present all of it.
- **Why not.** A message of *Weitere Nachrichten* and a message page that look like mass mail
  (declared features, the AI category Werbung or only an unsubscribe link) but are not suggested
  name the first reason in the order of the rules: *Nicht zum Aufräumen:* marked „Behalten“ or
  important, with an attachment, in progress, assigned to a record, a matter or follow-up set, a reply
  in an assigned conversation (*Antwort in einer zugeordneten Unterhaltung*), the AI check still running, a known contact not checked yet (*noch nicht mit KI geprüft* without the
  contact permission), business content, urgent, a reply asked for, a deadline named, a deadline
  left out (*Frist unklar*), an unclear AI result, or only an unsubscribe link (`Mail_Model_Inbox::tidyHold()`).
- **Zu prüfen.** A suggested message the server is not sure about stays in its group, unticked and
  with its reason (`Mail_Model_Inbox::tidyDoubt()`): a document or a file of unknown kind attached,
  a notice about an account or its security (*Hinweis zu Konto oder Sicherheit*: the subject or the
  first 1,500 characters of the text name a password, a new sign-in or sign-in attempt, a code or link
  to confirm, two factors, unauthorized or suspicious access, in German, English or Turkish,
  `Mail_Service_Language::ACCOUNT`; a word alone such as *Konto* or *Login*, as a newsletter names it in
  its header, is none), whatever the AI found and also after a release of its series, since lists and
  notification services send such notices too (suspected spam stays spam),
  a deadline of advertising (*Frist genannt – Aktionsende?*), a deadline left out, an unclear AI
  result, and a sign that a notification or list message may be business, since its headers alone
  never justify moving it with others (`Mail_Model_Inbox::business()`): a reply to an own
  message (*Antwort auf eigene Nachricht*: its In-Reply-To or the first or last of its References names
  a message of the mailbox from its own address or one sent from it through DEWAWI), a sender the
  mailbox answered before (*Absender schon beantwortet*: through DEWAWI, or from its own address
  referring to their message), a known contact before a check, a sender from the company of a known
  contact before a check (*Absender aus der Firma eines bekannten Kontakts*: the domain of the sender's
  address is that of a stored address of an active contact or of one of its contact persons and the host
  of the contact's stored website, `www.` and path apart; not a subdomain, not the domain of the
  tenant's own address or website or of the mailbox; so a free-mail domain, which is no contact's
  website, counts for no one; named only to users who may see contacts,
  `Mail_Model_Inbox::companySender()`), a series of which a message led to
  something (*Reihe mit Vorgang*: in any folder the user sees kept or marked *Wichtig*, taken,
  assigned, given a matter or reminder, answered, or checked as business, urgent or asking a reply),
  and an AI result *Sonstiges* without reply, urgency or deadline (*KI: keine Werbung*). Only the
  user's own mailbox counts; advertising the AI found and suspected spam (its senders are forged as a
  rule) have none of these doubts, except that advertising the AI asks nothing for that replies to an
  own message, also a personal message, is to check as *Antwort auf eigene Nachricht* (spam is not). A notification or list message without any sign and without an AI
  result is clear only when its series is routine for the user, as under *Was ist offen?* (at least
  three of its messages of the last 30 days read); otherwise its headers alone decide nothing and it
  is to check, *noch nicht mit KI geprüft* (`Mail_Model_Inbox::routineSeries()`). In the view of such a
  group, *Diese N zum Aufräumen freigeben* releases exactly the messages the group has now that are to
  check for this reason alone (the owner or an editor; mark *release*, logged, bound by number and
  digest like *Alle behalten*, `Mail_Model_Inbox::keepGroup()`): they then go with *Alle* and with their
  group. A later message of the series is to check again; every other doubt and hold applies as before,
  also an AI result that arrives later, and the checks before every command stay
  (`Mail_Service_Move::protected()`). *Rückgängig machen* within 15 minutes takes back only the own
  release; *Alle behalten* takes released messages too. For members who may not see contacts, mail
  of a known contact or its company keeps this protection and is only named *noch nicht mit KI
  geprüft*; that it is protected – and so that its sender is known to the tenant as a contact or its
  company – can show (the release leaves it out), its contact data do not. The series and
  senders are subqueries of the view's own query, read once and looked up by key
  (`Mail_Model_Inbox::ledSeries()`, `answeredSenders()`, `routineSeries()`): no query is added. It never
  goes with *Alle auswählen* or its whole group, only ticked one by one, and the hard holds are checked again under the lock when it is moved.
  Advertising (AI category Werbung) that asks for no reply and is not urgent, also where the AI left
  reply or urgency unclear, is suggested this way with its unconfirmed deadline (1.3.1); the reason
  names what is unclear (*Frist genannt – Aktionsende? · Dringlichkeit unklar*, *Rückmeldung
  unklar*). A deadline a person confirmed, a reply asked for and urgency still keep it out, and so
  does the deadline of a list mail of another category. The rule reads the stored result only, so it
  applies to messages checked before, without a new AI request.
- **Zum Aufräumen** (mark `tidy`) is the opposite decision of a person for one message: offered on
  the message page and on a row of *Weitere Nachrichten* that gives a reason, it suggests the
  message for tidying up (kind by its spam or notification headers, otherwise *Newsletter und
  Werbung*) whatever its headers, attachments and AI result say, and takes it out of *Was ist
  offen?*. Work on it, an ERP assignment and an active matter or follow-up still keep it, and no tidy mark
  is offered then; an own message and one outside the INBOX cannot be marked (the server refuses it
  too). *Aufräumen aufheben* removes the decision; the mark is recorded in the history of
  the message like the others, with the same rights as *Behalten*. Nothing is moved by marking.
- **Behalten** (mark `keep`, `Mail_Model_Inbox::flag()`) takes a misplaced message out of the
  suggestions with one click without making it urgent: it moves to *Weitere Nachrichten* and keeps
  its rank in *Was ist offen?*. A later AI check, retrieval or new result does not change it; the AI
  never sets or removes marks. *Behalten aufheben* lets the message be suggested again when it still
  qualifies. In a shared mailbox the mark applies for every member; the mailbox history records who
  set it. A message kept after a page was shown is not moved by a move of that page: the selection
  of a move of all no longer matches (*changed*), a ticked one is refused, and the move itself
  leaves messages kept or marked important since the request where they are. *Doch wichtig* is no
  longer offered there: it lists a message as work (rank 4), which a kept advertisement is not; a
  matter, reply or reminder is set on the message page. Earlier important marks stay and can be
  removed.
- **Groups.** The tidy view also groups the messages by mailbox, kind and sender or list (a single
  message is a group of its own), largest first, at most 50, folded under *Nach Absender und Liste
  gruppiert* (sender, kind, mailbox, number, unread ones, period, three subjects), each with *n
  archivieren*, *n in Spam* and *n in den Papierkorb*, also in *Alle Posteingänge*. Opening a group
  is never needed to see or handle its messages. Each button exists only where
  the user may move in that mailbox and the target folder exists; a shared mailbox says that the
  move applies for every member. A click is the move of the group's own list (`everything`): one
  mailbox, the group and the filter of the page, its newest message (`upto`) and the digest of the
  ordered ids the page counted (Mail_Model_Inbox::groupMoves(), checked again under the lock of the
  mailbox row). A message of the group arriving later stays; a group that changed otherwise (a
  message kept, moved or read elsewhere out of it) moves nothing and says so. Ticked
  rows of the list are never part of it, and a request of the same sender without a declared feature
  is no part of the group. With scripts the group and its rows on the page (a row moved on its own
  likewise) leave at once and come back with *Rückgängig machen*; the note names the folder and the
  number. Without scripts the move returns to the view it came from. Nothing is deleted for good.
- **Alle n behalten** (`keepgroupAction`, `Mail_Model_Inbox::keepGroup()`) keeps a whole group with
  one click where the user may keep (*Behalten*, also without the move permission): exactly the
  messages of the group without a mark that the page counted, bound like a move by the group, its
  newest message (`upto`) and the digest of the ordered ids (`groupKeeps()`). The membership is read
  again under a lock in the transaction that marks them; each message gets the mark `keep` and its
  history entry. A group that changed meanwhile (a message marked, moved or read out of it) keeps
  nothing and says so; a later arrival stays. The list names the number with *Rückgängig machen*
  (`keepbackAction`, for 15 minutes in the user's session), which removes only the marks the user set
  and may still set. Like a single *Behalten*, a kept message of a series makes the next unread one of
  that series a message to check.
- **Start view.** *Zum Aufräumen* shows the ten latest messages to tidy up as rows of the tidy view
  (kind, *Behalten*, the usual way out) with their own ticks and their own bar: in one mailbox,
  ticked rows or, with *Alle n Nachrichten zum Aufräumen in diesem Postfach auswählen*, all messages
  to tidy up of that mailbox over all pages are moved together (`listview=start` returns to the
  start view); in *Alle Posteingänge* the same over the mailboxes the user may move in, and the tidy
  view offers the groups.
  The section goes once none of its rows is left.
- **Rights.** Members see the views of their mailboxes as they see the list. *Erledigt* in a
  personal mailbox and its marks belong to its owner; *Behalten* in a shared mailbox needs
  *Bearbeiten erlauben*, checked again on every request with the membership read under a lock in the
  same transaction as the change. Marks change nothing on the server and grant nothing.
- **Existing messages.** Header features are recorded at import (`mailmessage.bulkkind`,
  `bulkkey`). Messages stored before migration `021` get them from the minute worker, at most 500
  per start from the head of the stored original (index `bulk_pending`); until then they are no
  candidates for tidying up. An original that cannot be read records none.

### Message page

Order of the page, the same for every mailbox: *Zurück zur Liste* and the actions (*Antworten*,
*Allen antworten*, *Weiterleiten*, *Archivieren*, *In Spam verschieben*, *In den Papierkorb*,
*Als ungelesen markieren*, each only where the user may use it); the subject once as the title with
the deadline state (*Überfällig*, *Heute fällig*, *Dringend*); one line with sender, mailbox (and
folder outside the inbox), date and a link to the attachments; *Empfänger und Details* (folded);
the hint what to do (need and next step of the AI hint) and then the original text. At 1280 × 800 the
text begins without scrolling. *Auf einen Blick*: once an AI check has a result, the result (summary,
category, need for a reply, urgency, next step, deadline, with *Bitte am Original prüfen*) stands
open with the matter (what is to be done, deadline, follow-ups) at the top of a side column from
1100 px, the reply suggestion (or the company knowledge search) below it; narrower, the brief stands
above the text and the suggestion after it. Without an AI result the reply suggestion alone forms the
side column, and the matter stays below the text. The original text is never shortened. Below the
text: conversation, history and the folds *KI-Hinweis* (only while there is no result) and
*Zuordnung*; the summary of each fold names its state (*Rückmeldung nötig*,
*keine Zuordnung*, number of links). *Zuordnung* opens by itself only with a match to decide on (a
known contact, a document or a record of the conversation), after an assignment action or a search;
an unknown sender alone keeps it folded. *KI-Hinweis* opens while a check waits, runs or failed.
Nothing on the page sends a message: a reply suggestion only fills the editor. On phones the actions
form an even grid of buttons at least 44 px high, before all administrative details.

A delivery report shows its result above the text: each recipient with what the report says
(*nicht zugestellt*, *verzögert, wird weiter versucht*, *zugestellt*, *weitergeleitet, ohne
Zustellbestätigung*, *an eine Verteilerliste weitergegeben*) and its status code, and *Betroffene
Nachricht öffnen* when the header part of the report names exactly one message of the same mailbox by
its Message-ID (`mailmessage.deliveryfor`, never by subject); *Nur ein Hinweis: Versandstatus und
Vorgang bleiben unverändert, nichts wird erneut gesendet.* The message it concerns, and every own
reply to it, names the newest reports (*Zustellung fehlgeschlagen – Zustellbericht vom … zu dieser
Nachricht oder einer Antwort darauf.*) with a link to each; this is a hint only. Reports stored
before migration `1.3.1-1.3.3/003` carry no result; it is filled only by a later explicit
maintenance task, never by the update.

*Zurück zur Liste* returns to the same list (place, filters, page) at the same height of the window;
the message opened before has the focus and its longer preview stays closed. The position is kept
for the browser tab only (`sessionStorage`) and only for exactly that list; nothing is stored on the
server.

#### Attachments and embedded images

Logos, signature pictures and other images the HTML text of a message embeds itself (an image part
whose Content-ID the text names as `cid:`) are no attachments: the paperclip of the list, the filter
*Mit Anhängen*, the count on the message page and the rules for tidying up and for what is open count
only the other parts (`mailmessage.filecount`). On the message page these images stay available, folded
after the files under *Bilder im Text (n)*; a message with only such images shows no paperclip. Each
image the text does not name, every part of another type and every part of a shortened text still
counts as a file, so a real attachment is not hidden unless its sender declares it as an image the text
embeds; even then it stays listed with its name and type under *Bilder im Text*. New messages are counted
at import; messages
stored before migration `1.2.2-1.3.0/001` are counted by the mail worker, 500 message IDs per start
after its cursor (`mailworker.filecursor`), from the stored parts and text only (no access to the mail
server, no change of the original); until then the count of all parts applies, as before.

### Vorgang und Wiedervorlage

The message page shows the matter of a message, folded below one line (*Vorgang: Wir warten auf den
Lieferanten · Frist Do., 17.12.2026 überfällig · Wiedervorlage Sa., 19.12.2026*); it opens after a
change. Nothing here sends, moves or closes a message, and no reminder leaves DEWAWI.

- **One name per action.** An action that the decisions at the top of the page offer as well carries the same name
  here: the choices of *Was ist zu tun?*, *Frist bestätigen*, *Keine Frist*, *Wiedervorlage morgen*, *Nächste Woche
  vorlegen*, *Wiedervorlage löschen*. Only actions the top does not offer stay here alone: an own day, *Wieder nach
  KI-Hinweis*, the history. The private reminder is another action and keeps its own names (*Morgen*, *Nächste Woche*,
  *Entfernen*); an editor of a shared mailbox sees both rows, the private one as a separate action under its own heading (*Nur für
  mich*, with the note that nobody else sees it) below *Wiedervorlage*.
  The summary and the state a reader sees keep describing the state (*Wir warten auf den Lieferanten*).
- **Was ist zu tun?** *Nach den Hinweisen* (the default: the AI hint and the processing state rank the
  message), *Antwort nötig* (*Wir müssen antworten*), *Intern bearbeiten* (*Interne Bearbeitung*), *Warten auf Kunden /
  Lieferanten / intern* (*Wir warten auf den Kunden / den Lieferanten / eine interne Rückmeldung*). While we wait, a message of the other side that refers to
  the message by its full Message-ID in `In-Reply-To` or `References`, or to one of our answers to it
  (sent through DEWAWI, or from the mailbox's own address), brings it back as *Antwort nötig* with
  *Neue Nachricht im Verlauf eingegangen* – never by subject, and only when it came after the decision
  to wait (stored in DEWAWI or received then or after it, so an answer fetched late counts; stored in
  the same second as the decision, in whichever order, it counts as well, so it stays visible): an
  answer that was already there before closes nothing, the order in which messages were retrieved does not count, and a message of another branch of the conversation (referring
  only to its start) is no answer. The open view links that answer and offers to reply to it.
- **Frist.** The AI deadline is shown in its words with the date of the message and, when it gives
  exactly one day, as a proposal to confirm (*Vorschlag: Fr., 18.12.2026 – bitte bestätigen*). A
  person confirms or corrects the day (*Frist bestätigen*), removes the deadline (*Keine Frist*) or returns to the AI hint.
  The day of AI words is resolved when the hint is stored (`mailai.duedate`), relative to the day of
  the message in the tenant time zone: *heute*, *morgen*, *übermorgen*, a weekday (the next one after
  the message day), `2026-12-18`, `18.12.2026`, `18.12.`, *18. Dezember*, *December 18th*, in German,
  English and Turkish (*yarın*, *cumaya kadar*, *18 Aralık'a kadar*, with the possessive and case endings
  Turkish attaches and nothing else, so *pazarlama* names no Sunday and *test sonucu* no period;
  `Mail_Service_Language` holds the words of each language, so a language is added there). Ranges and
  vague words (*nicht vor*, *ab*, *nach*, *bis Ende*, *nächste Woche*, *KW*, *zeitnah*, *asap*, *haftaya*,
  *ay sonu*, *-den önce*, *-den itibaren*), more than one day, a day more than 92 days before the
  message or more than a year later give no day. A day at most 92 days before the message had passed
  when it arrived (a reminder, *fällig seit 15.12.2026*, a promised day) and counts. A date without year
  names the nearer of its past and its coming day: the past one when it lies at most 92 days before
  the message (*bis 5.12.* on 10 December), else this year's later day, or the next year's when that is
  at most 92 days after the message (*bis 5. Januar* on 29 December); otherwise it gives none. Hints stored before migration 027 have no day until they are checked again;
  their words stay. The same words of each language end the sender's own text (reply and forward
  lines, *Kimden:*/*Gönderildi:* blocks, closing formulas such as *Saygılarımla*) and leave greetings
  out of the preview.
- **Reading stored deadlines again.** Hints stored before a language was added keep their words
  without a day. An operator reads their days again, per tenant, without any AI call:
  `php application/cli/mail-maintenance.php --task=deadlines --client=<id>` counts what would change
  (`checked`, `changes`, `unchanged`, and `confirmed`: deadlines a person confirmed or removed, which
  stay as they are) at that moment. `--apply` reads again and changes what is still to change when it
  writes; it lists each change with the ids of the hint and the message and the old and new day, never
  words or content. Each write holds only while the hint is as read: a deadline a person confirms or
  removes meanwhile, or a hint the worker checks again, is never overwritten but counted as `kept` and
  listed under `left` by its ids. Keep that output as the record of the run. A second run finds nothing
  else to change; one run at a time; refused during update maintenance. Running it on a productive installation is a
  separate decision of the operator, never part of an update.
- **Wiedervorlage.** *Wiedervorlage morgen*, *Nächste Woche vorlegen* (its Monday) or a day, in the tenant time zone;
  not in the past, at most two years ahead; *Wiedervorlage löschen* (the private reminder *Nur für mich*: *Morgen*,
  *Nächste Woche*, *Entfernen*). A due follow-up lists the message under
  *Überfällig oder heute fällig*. The open view names the team's follow-up of a shared mailbox
  (*Wiedervorlage (Team)*) and the user's private reminder (*Meine Erinnerung*) each with its own
  day, also when both fall on the same one.
- **AI deadline only with shown hints.** The AI's deadline and its proposed day are shown only while
  the mailbox's hints are shown to the user (tenant access active, hints released and not off); a
  deadline a person confirmed stays in any case.
- **Shared mailboxes.** Matter, deadline and follow-up belong to the team and are changed by members
  with *Bearbeiten erlauben*; the processing state shows who took the request and whether an answer
  is known, as before. Every member may also keep a reminder *Nur für mich* that nobody else sees,
  neither in the list nor in the history. In a personal mailbox its owner sets the matter.
- **History.** *Verlauf* lists the last 20 changes of the matter and of the processing state (taken,
  handed over to whom, released, done, reopened) and marks, with who and when; private reminders
  only for their owner. Only fixed codes and days are stored (`mailfollowlog`), no content.
- **Conflicts.** Every form carries the revision of the matter it showed: an old page or a second
  member changes nothing unseen (*Diese Anfrage wurde inzwischen geändert …*), the same change twice
  shows *Keine Änderung*. Rights are checked again on every request; changes need POST with the
  CSRF token.
- **Data.** Migration `1.1.9-1.2.0/027-mail-follow-up.sql` adds `mailai.duedate` and the tables
  `mailfollow` (one row per message for the team, `userid` 0, and one per private reminder) and
  `mailfollowlog`, both removed with their message. Nothing existing is changed.

### Unterhaltung auf einen Blick

A message of a conversation of at least two visible messages shows, below its matter and AI hint, a
folded overview whose summary line says whose turn it is and by when (*Wir sind dran · Frist: Fr.,
18.12.2026 heute fällig*). Opened, it lists:

- *Angefragt* – the first message of the other side, *Seitdem* – their later ones, *Jetzt
  gewünscht* – their newest one with its next step: each with the stored AI summary of that message,
  its date and sender as a link to the message (`#mail-content`), and *beantwortet am …* when an
  answer of ours replies to it: its `In-Reply-To` or `References` name the message or a later one
  of the same branch, or an answer sent through DEWAWI has it (or such a later message) as source.
  Time alone answers nothing: an answer in another branch of the conversation leaves the message
  unanswered. Copies of one message (the same `Message-ID` in several folders) count once.
- *Unsere Antworten* – messages of the mailbox's own address or with a sent copy of DEWAWI, and
  answers sent through DEWAWI whose copy is not stored (with who sent them). Our answers are listed,
  not summarized: outgoing messages are never sent to the AI.
- *Wer ist dran?* – the other side when an answer of ours replies to the newest message of the other
  side; otherwise as people decided at the newest
  message (we wait for the customer, the supplier or an internal answer; reply; internal work),
  *Erledigt* when it is done, *Keine Antwort erbeten* when its hint says so, else us.
- *Bis wann?* – the deadline of the newest message that names one (confirmed by people, or the day
  its AI words give, with the words and the date of that message; words without a certain day with
  *Datum unklar*), and the earliest follow-up of the team. Private reminders never appear.
- Gaps, below the list when there are any: earlier messages of the other side in another branch that
  nothing replies to (*Ohne Antwort in einem anderen Gesprächszweig: …*, each linked) and the number
  of messages answered here that the user cannot see (*Nicht sichtbar: n frühere Nachricht(en) …*,
  from `In-Reply-To` of the visible ones).

The conversation is the one of the existing list (*Unterhaltung (n Nachrichten)*): linked by
`Message-ID`, `In-Reply-To` and `References`, never by subject, at most 50 messages, and only the
messages this user may read; a private mail of a colleague never appears. Hints are used only where
they are shown and released for the message's mailbox (shared mailboxes with hints on, personal
mailboxes released by their owner, a tenant with active access). Nothing is evaluated anew: the
overview reuses the hints of the single messages and requests no check. When the newest message has
no hint, it says so (*noch ohne KI-Hinweis – bitte die Nachricht selbst lesen*) instead of taking an
older one, and the last line counts on how many messages of the other side the overview rests.

### Antwort vorschlagen

On a message of the INBOX whose AI hints are shown and released, an editor of a shared mailbox who
may send from it, or the owner of a personal mailbox with a usable sender, finds *Antwort
vorschlagen* below the message text: a tone (*Sachlich*, *Kurz*, *Ausführlich*, *Förmlich*,
*Persönlich*) and one button, with the note that it counts as one AI request of the daily limit and
is seen only by its user, and a line naming exactly what goes to the provider: this mail, the number
of further messages of its conversation a request passes along now (each up to 1,500 characters,
without quotes) and the note, contact and payment data masked. Readers, members without the send permission, other folders, mailboxes
with hints off and tenants without an active access see nothing of it.

**One rule for every step.** Request, the worker before the call and again before it accepts the
text, the display and the take all ask the same question (`Mail_Service_Suggest::can()`, in the
worker with the user's access through `DEEC_Mail_Access::actAs()`): the account is active in its
own tenant (no tenant switching), a member of the shared mailbox with the edit and the send right or
the owner of the personal one with its contacts send permission, the tenant's access is active, the
mailbox's hints are released and not off, the message is unchanged in the INBOX and a usable sender
exists. A finished suggestion whose user lost any of it is neither shown nor taken (shown again once
the right is back). Withdrawing a right ends the user's queued and running suggestions of the
mailbox in the same transaction (`Mail_Service_Ai::suggestions()`: edit or send right, membership,
deactivation, deletion or move of the account, the end of a personal release, hints off, removal of
the mailbox, the tenant's access off); a right given back at once revives nothing, a call already
under way stays counted and its text is dropped.

- **Request.** A POST with the CSRF token stores the request (`mailsuggest`, one per message and
  user, with the tone, the version of the guidelines in effect and an optional *Hinweis für diese
  Antwort*: at most 300 characters, refused with credentials, used for this suggestion only and
  shown with it; passed along with contact and payment data masked like the mail). The form names the suggestion
  the page showed (its `generation`): a second click while it is queued or being written, an old
  form, the back button or a second window that showed an earlier state start nothing (*Dieser
  Vorschlag wurde inzwischen erneuert oder übernommen*); only *Neuen Vorschlag schreiben* on the
  current page renews it. The suggestion is then written at once (see
  [immediate processing](#ai-hints-e41)); if that is not possible right now (daily limit, pause, all
  slots in use) it stays queued for the worker and the page names the reason. The page shows the
  suggestion by itself as soon as it is there and keeps *Aktualisieren* as a fallback; opening the
  page or polling makes no call.
- **Colleagues.** An editor who may send sees when a colleague has a suggestion for the same message
  on the same basis, queued, being written or written (*Person 3411 bereitet gerade eine Antwort vor*,
  *… hat schon einen Vorschlag*; names only, nothing of its content; former members and other bases do
  not count). A request then needs *Trotzdem eigenen anfordern*, so one message is not asked for twice by
  mistake (`Mail_Service_Suggest::colleagues()`); while the own one waits nobody is named. When a
  colleague took the message, the own request is offered as secondary.
- **Conversation.** The worker passes the mail together with the conversation as the user sees it
  (`Mail_Service_Suggest::conversation()`, read with the user's access): the other visible messages
  of the same mailbox on the mail's own line of the conversation – what it refers to by `In-Reply-To`
  and `References` (also over messages in between), what refers to it, and our own answers to those
  messages; another branch of the other side (a second reply to an earlier mail, e.g. for another
  site with other quantities) adds nothing (never by subject, never a message of another mailbox, so
  no private mail goes into a team answer), the answers sent through DEWAWI from that mailbox without
  a copy, copies once; the newest six, oldest first, each marked
  *wir* or *absender* and whether it came later than the mail, with its own text only (no quotes,
  contact and payment data masked, at most 1,500 characters; a message with credentials or without
  readable text is left out and counted). Since version 3 the instruction asks to answer the mail with
  newer statements replacing older ones (a changed quantity), not to repeat what we sent as new, and
  to leave open what nobody confirmed. The overview and the suggestion rest on the same messages; no
  hint is evaluated anew and nothing is called by viewing.
  Details named anywhere in the conversation (serial number, type, model, item number and the like,
  from messages of the same mailbox only, contact and payment data masked, a value with masked data
  left out) go along as known details (`Mail_Service_Suggest::known()`, newest first, each value with
  its newest mention); the instruction asks not to ask for them again. A detail named with different
  values keeps all of them, marked *mehrere Werte*: the AI chooses none and asks which one applies. The
  page lists them folded below the request (*Bekannte Angaben aus der Unterhaltung*).
- **Writing.** `application/cli/mail-ai.php --mode=run` writes queued suggestions first, but
  within half of the calls per run (rounded up), tenants in turn (the one with the fewest calls of
  the run first, then its oldest request); then the checks (new arrivals and single checks before
  checks of existing messages, tenants in turn); what the checks leave of the run goes to further
  suggestions. So neither many requests nor a large check of existing messages hold back new mail or
  another tenant. Within the tenant's daily limit, with the tenant's own key, the
  usual token limit and the same rules as the checks: only while the access is active with the same
  key, the user may still request it and the message is unchanged (a right withdrawn or a message
  changed during the call drops the text); a tenant whose limit is reached keeps its suggestions
  queued; an error of the access stops that tenant for the run (and its checks), and paused tenants
  wait. A request not written within a day is dropped; a call without an end after ten minutes
  counts as interrupted. While the operator stops the AI, nothing is written. A fault while one
  request is processed (a damaged stored request, a part of the application that cannot be loaded)
  ends that request only, as *aborted* before the call and *internal* after it (detail *code* or
  *runtime*; of the error only its class and place are logged, its message is neither stored nor printed; the run output counts both under
  `suggested.internal`); it is not tried again, the user
  may request anew, and the other requests and the checks go on. A fault of the database still ends
  the run. When the command ends with exit code 1 it prints only a fixed category and what to check:
  *database* (connection, schema migration state), *application* (files of the installed version
  missing or unreadable) or *runtime* (private file access; `--mode=status`).
- **Nothing invented.** The instruction treats the mail as data, asks for placeholders in brackets
  (*[Lieferzeit]*, *[Preis]*) for every fact not in the mail, the conversation, the note or the
  guidelines and for a short list of what is missing. The answer is refused (*invalid.invented*) when
  it contains an email address, a link, an IBAN, an international phone number or an amount of money
  that none of them contains. Amounts are compared by whole value and currency, whatever the notation (*500
  €*, *500,00 €*, *€ 500*, *500 EUR*, *EUR 500,-*, with normal, no-break, narrow or thin spaces,
  thousands grouped by dots, commas, apostrophes or spaces – *1.240,00*, *1,240.00*, *1'240.00*, *1 240,00*
  – and millions): a number is read whole or not at all, so *99 EUR* is not found in *199 EUR*, *500 EUR*
  never backs *1 500 EUR* nor the other way round, an unclear notation gives no amount, and numbers
  without a currency are no amounts. Text, warning and take use the same reading. An
  amount of the mail is the sender's statement (a budget, a target price, another offer), never a
  released price: the instruction asks to name as our price only what the guidelines name, what we
  offered or confirmed ourselves in the conversation or what the note names, otherwise *[Preis]*, and
  never to name purchase prices or supplier conditions; a suggestion that names an amount none of
  these contains shows it apart (*Beträge prüfen: 1.240,00 EUR –
  aus der Nachricht übernommen …, kein freigegebener Preis*); an empty text or more than 3,000 characters are refused as well, a list of
  what is missing longer than 300 characters is left out. Refusals are counted by code in
  `mailaifailure` and shown on the administrator's page; no content is logged.
- **Shown and taken over.** Only its user sees the text (escaped), what is missing, when, in which
  tone and after which guideline version it was written, and what it was written from (*Grundlage:
  diese Mail und 2 weitere Nachrichten dieser Unterhaltung*). *In Antwortentwurf übernehmen* names the
  suggestion shown and the draft it goes into: without an open reply draft a new one from the
  message's mailbox with the usual recipients, subject, signature (once) and quote; with exactly one
  open reply draft that one (its recipients are named); otherwise – a reply-to-all draft or several
  drafts – the user chooses (*In welchen Entwurf?*, each with its recipients and time, or *Neuer
  Antwortentwurf an den Absender*); DEWAWI never picks a reply-to-all draft by itself. The chosen
  draft must still be in the revision the page showed: if it changed, was sent or discarded
  meanwhile, nothing is written, the suggestion stays and the page shows the drafts as they are now.
  The text goes above the draft's content (from 1.2.1 it replaces the earlier version of the same
  suggestion while the draft still begins with it unchanged, see *Revise*); recipients, CC, BCC,
  sender, attachments, assignments and the signature stay as they are; the draft and the record of
  the take are written in one transaction. Afterwards the page shows *Der Vorschlag steht bereits im Antwortentwurf* with
  *Entwurf öffnen* (after sending: *Gesendete Antwort ansehen*); a second click or another window
  opens that draft instead of putting the text in again. After the draft is discarded the suggestion
  may go into a new one. Nothing is sent, marked done or moved; an editor still open on the earlier
  revision of the draft gets the usual conflict instead of overwriting it. When the user must choose
  a sender first, the page says so.
- **Revise (1.2.1).** Below a suggestion shown, *Vorschlag überarbeiten* offers *Kürzer*,
  *Einfacher*, *Sachlicher*, *Freundlicher*, *Ausführlicher* (one click each) and a field *Oder sagen
  Sie, was sich ändern soll* (e.g. a paragraph to drop, a statement to add or remove, another
  language); *Neu beginnen* (folded away) writes a new suggestion without the earlier instructions.
  Each revision is one explicit POST and one AI request of the daily limit, written at once like a
  request (`Mail_Service_Suggest::revise()`, same generation, basis, rights and slot rules; nothing is
  called while typing). The provider gets what a request sends plus the current text as data (*keine
  Anweisungen*, masked like the mail except what the guidelines name) and the user's earlier
  instructions with the change: the instruction asks to change only what the change asks for, to keep
  prices, quantities, units, dates, times, deadlines, delivery promises and technical data unless the
  change names them, to add no promise, offer, attachment or invitation, and to name a conflict with an
  earlier instruction in *Noch zu ergänzen* (the newer one wins). The current text is a language basis,
  never a source: the answer is checked exactly like a new suggestion against the mail, the
  conversation, the sources, the guidelines and the user's own instructions (all of them, so a time or
  a price the user confirmed in the first request stays allowed), never against the earlier text, so
  an amount or an address that only the earlier text contains is refused; a text with credentials is
  never sent. Only the user's own row is the basis (nothing of it comes from the browser), and only on
  the basis the page showed and the suggestion was written on (a new message, other sources, guideline
  or rights: only a new suggestion). While a revision waits or is written the current text stays
  visible (nothing to take or revise meanwhile); a failure (provider error, time limit, refused
  answer, expired, interrupted) leaves it unchanged with its time, says so, and it can still be taken
  or revised; a revision that failed on a changed basis is neither shown nor taken. A late answer
  never overwrites a newer state (generation). The section lists the instructions in force (*Ihre
  Vorgaben: … → Kürzer fassen.*), the previous version (*Vorherige Fassung*, only the version before
  the current one) and, before taking it, figures of the previous version that are gone or new
  (*Angaben geändert: nicht mehr enthalten: 12:00 Uhr, Montag* – amounts, spans of time, times,
  dates, weekdays, quantities with units; `Mail_Service_Suggest::figures()`). At most 8 instructions
  per suggestion; then *übernehmen und im Entwurf weiter bearbeiten oder neu beginnen*. A revised or
  new version taken into the draft that holds the earlier version replaces it there while the draft still
  begins with it exactly as it was put in (*Ersetzt im Antwortentwurf an … die frühere Fassung*;
  `Mail_Service_Compose::replace()`, same revision check as any take; the rest of the draft and its
  attachments stay); an earlier version the user edited stays and the new one goes above it. Nothing
  is taken without the click and nothing is sent. The previous version and the instructions are part
  of the user's own row: another editor of the shared mailbox sees nothing of them.
- **Prepared without a request (1.3.1).** Where an administrator switched on *Antworten automatisch
  vorbereiten* for the company (*Einstellungen > Künstliche Intelligenz*, `Admin_Service_Ai::saveAutosuggest()`)
  and the mailbox switched it on as well (its details, *Antworten automatisch vorbereiten*: the
  administrators of a shared mailbox, only the owner of a personal one, `Mail_Service_Mailbox::reply()`;
  both off by default, on only with an active access and the mailbox's hints released and not off;
  each change a POST with the CSRF token, logged), the worker writes the suggestion without a click
  for the one user clearly responsible: in a shared mailbox the employee who took the message or was
  assigned it and is still an active editor with the send right, in a personal mailbox its owner. A
  message nobody took gets none. It starts right after the AI check read that the message needs a
  written reply (*schriftlich* among the kinds of the response, since instruction version 5; a call
  back, another action or internal work alone prepares none, a person can still ask for one; a
  result of an earlier version without kinds prepares as before) (not for advertising, mass or automatic mail, nor once answered or done, nor where people decided
  internal work or waiting for it: the matter's need, `Mail_Service_Follow`) and after taking or
  assigning it later, never for what was checked or taken before the switches were turned on
  (`Mail_Service_Suggest::candidates()`, from stored fields only; nothing in a web request starts
  it). In the worker run it comes after the suggestions users asked for and the checks of new
  messages, before the checks of existing messages, within the same calls per run and daily limit.
  It is written exactly as that user would request it with the default tone and no note (the same
  conversation, company guidelines, released attachments and company knowledge, details already known
  not asked again, read with that user's rights) and checked the same way; at most once per message
  and version: one dropped or refused is not tried again, none is prepared beside one the user asked
  for, and a new responsible user gets none while another one exists (they see the colleague's hint).
  The list (*Antwort wird vorbereitet*, *Antwortvorschlag bereit*) and the message page (*Antwort wird
  vorbereitet …*, with the reason while the daily limit is reached, the AI is paused or stopped) show
  it to that user only; written, it waits on the message page (*Automatisch nach der KI-Prüfung
  vorbereitet*), editable and revisable like one asked for; nothing is sent, marked done or put into a
  draft by it. Taken or assigned anew before it is written (the processing revision is part of its
  basis), the right to send or edit lost, internal work or waiting decided, either switch turned off
  or the access off: the waiting one ends (*denied*, *basis*, *off*) and a text arriving later is
  dropped; one written before stays with
  its user, also after the message is assigned to someone else. Switching the preparation changes no
  right, so other suggestions stay valid.
- **Why none was prepared (1.3.3).** Where a reply is expected (the AI check asks for one or people
  decided that we reply) and the message page shows no suggestion and none being prepared, it names in
  plain words the first condition of the preparation not met, in the order above
  (`Mail_Service_Suggest::unprepared()`, one query of the page, read from the same stored fields):
  switched off for the company or the mailbox, not checked yet, no reply or no written reply read,
  advertising, internal work or waiting decided, our own address, mass mail, done, answered, nobody or
  somebody else took it, checked or taken more than a day ago or before the switches, a colleague's or
  an earlier version's suggestion, an earlier preparation dropped. It names nobody and shows nothing
  of other users' suggestions or rights; only who may request a suggestion sees it. Where every
  condition is met it shows *Antwort wird vorbereitet …*. Without a sender the user may reply with, the
  page says that in place of the suggestion (`Mail_Service_Suggest::blocked()`), with the sender's
  problem.
- **Preparing replies for older messages.** The automatic preparation only covers messages checked or
  taken within the last day; older business mail that still needs a reply (for example after an absence)
  is prepared on request. *Was ist offen?* of an inbox or of all inboxes with AI hints links editors with
  the send right and owners of personal mailboxes (readers see neither link nor page) to *Antworten
  vorbereiten* (`mail/index/prepare`). Its page shows, read only, how many of the open messages of the
  view's current filters expect a reply (the AI check asks for one where its hints are shown to the user,
  or people decided that we reply; a hidden result is neither offered nor counted) and would be prepared
  now, the overdue and due ones first, then the oldest, and for the others the first reason in plain words
  (`Mail_Service_Suggest::selectReason()`: the same conditions as the automatic preparation, without its
  one-day window, plus *somebody else is responsible* and *requested or prepared already*). Only messages
  the requesting user is responsible for count (in a shared mailbox taken by or assigned to them, in a
  personal mailbox its owner), and both switches and an active access are required. One POST with the CSRF
  token (`Mail_Model_Inbox::prepareStart()`) reads the selection again under the mailbox locks and queues
  it only when it is unchanged (a double click or a change in between queues nothing more, *Die Auswahl
  hat sich geändert*), at most 50 messages (`Mail_Service_Suggest::SELECT_MAX`) and at most what is left
  of today's share of the daily limit for checks of existing messages (`Mail_Service_Ai::bulkDaily()`,
  less today's calls and the suggestions still waiting). The rest is not queued; what the worker has not
  written by the end of the day lapses unwritten (*day*), and nothing is tried again on a later day: each
  message is requested once (`mailsuggest.origin` *select*). The worker writes them like the automatic
  ones (default tone, no note, checked the same way, ended when the user is no longer responsible or
  internal work or waiting is decided) and the message page names how it was requested (*Mit „Antworten
  vorbereiten“ angefordert*); nothing is sent or put into a draft, and nothing is checked again. Each
  message can still be requested by hand on its page.
- **Working through prepared replies.** The filter *Antwort vorbereitet* (`prepared`, a quick filter
  beside the other AI filters and under *Weitere Filter*) lists the messages with a reply prepared for
  this user that is written and not yet taken into a draft, as the list marks them (*Antwortvorschlag
  bereit*): prepared automatically or with *Antworten vorbereiten*, not those asked for on the message
  page, and only in mailboxes whose AI hints are shown. Once such a reply is taken into a draft, the
  editor and, after sending, the page of the sent message lead to *Nächste vorbereitete Antwort*
  (`Mail_Model_Inbox::nextPrepared()`): the next of these messages in all of the user's inboxes, the
  overdue and due first, then the oldest, opened in that filtered list, so a backlog is answered one
  after the other. Read only; nothing is requested, sent or taken by it.
- **Documents to send along.** For users who read documents (*Unterlagen*) the take form lists the
  documents of the items the conversation decided (`Mail_Service_Suggest::proposal()`): the item
  numbers of the newest message naming any, else its product names, the same that choose the
  passages, matched with the details of each document (`Application_Service_Documents::related()`):
  the same item number; without one, the manufacturer and model of a document with that item number,
  or a model named as a product. Each shows title, file name, version, language and size, the version
  proposed for the language of the mail (`Application_Service_DocumentPackages::choose()`) and, when
  it cannot be sent now, why. A document of a kind the message asks for (*Datenblatt*,
  *Bedienungsanleitung*, … – `Application_Service_Documents::kinds()`) that may be sent is checked in
  advance. Nothing of this is decided by the AI or passed to it: a manual blocked for the external AI
  may be checked and sent as a file, its text, title and file name never reach the provider. When only
  a product is named and its documents belong to several item numbers, nothing is checked and the box
  says to ask the sender which variant is meant; while an attachment that may name another variant is
  unchecked, nothing is proposed. *Mit 2 Anlagen übernehmen* (the count follows the choice) puts the
  text and the chosen documents into the draft in one transaction (`Mail_Service_Compose::attachDocuments()`
  inside the take): only versions offered now exactly as the page showed them (version and revision);
  a document revoked, changed (also revoked and given back at once), replaced, no longer valid,
  unreadable or too large together with the draft's files takes nothing, leaves the draft as it was and
  shows the current choice (*Nichts übernommen: …*). *Nur Text übernehmen* keeps the draft's
  attachments. A suggestion that says something is attached (*anbei*, *im Anhang*, *attached*, …) is
  pointed out while no document is chosen, and the editor points it out as long as the author's own
  text says so and the message has no attachment (`Mail_Service_Compose::mentionsAttachment()`, checked
  again after each save). The attached documents are checked again right before sending like those
  attached in the editor.
- **Changed basis.** A suggestion requested under another guideline version than the one in
  effect (a new version, a first one or a withdrawal) is not written (the worker ends it without a
  call, also when the guidelines change during the call), not shown and not taken; the same holds
  for a finished suggestion whose conversation as passed along changed: the worker stores the SHA-256
  of exactly what it passed (`mailsuggest.basis`, 1.2.0/030), reads the conversation again after the
  call and drops the text when it differs, and the page and the take compare it with the conversation
  now – by content, not by time, so a message stored in the very second of the call, a changed or no
  longer visible message and a new sent answer all count. A suggestion written before the basis was
  stored counts as changed. The page says *Grundlage geändert – … Bitte einen neuen Vorschlag anfordern* and offers
  only the request; no call is made without that click.
- **Guidelines.** Administrators write the tenant's *Antwortleitlinien* on *Einstellungen >
  Künstliche Intelligenz* (at most 4,000 characters). Each change is a new version
  (`mailguideline`), saved only on top of the version the form showed; the same text stores
  nothing, an empty text withdraws them. The page lists the versions with date and author; the
  change is logged. The text is sent with each suggestion, so it must not contain confidential data.
- **Switching off.** Switching the access off, removing or replacing the key drops queued
  suggestions like waiting checks. `mail-ai.php --mode=status` counts suggestions by state.
- **Data.** Migration `1.1.9-1.2.0/028-mail-reply-suggestion.sql` adds the tables `mailguideline`
  and `mailsuggest` (removed with its message), `029-mail-suggest-instruction.sql` the column
  `mailsuggest.instruction` (existing suggestions get none), `030-mail-suggest-basis.sql` the column
  `mailsuggest.basis` (existing suggestions get none and are asked anew on request). Nothing existing
  is changed. Migration `1.2.0-1.2.1/001-mail-suggest-revision.sql` adds the nullable columns
  `mailsuggest.notes` (the user's earlier instructions in force, a JSON list of at most 8 entries of
  up to 300 characters) and `mailsuggest.previous` (the version before the current text, at most
  3,000 characters, and which version is in which draft); existing suggestions get none.

### Anhänge und Firmenwissen

Reply suggestions may rest on two further sources: the text of a customer's attachment a user read
with *Anhang prüfen*, and the tenant's own *Firmenwissen* (catalogues, data sheets, conditions) its
administrators upload and release. Both are read locally on the server, without AI and without cost;
nothing goes to the AI provider unless the tenant released it for that, and the page says before the
request what would. AI hints (E4.1) are unchanged: they never use attachments or documents.

**File formats.**

| Format | Status |
|---|---|
| PDF with a text layer | read page by page (`ok`); pages without text are named (`partial`), pages after page 40 are not read and the page says so |
| PDF scan or image only | recognised (`scan`, *Kein Text gefunden*), never released; no OCR |
| PDF with a password or a copy restriction | recognised (`protected`), not read |
| damaged file, a file that only claims to be a PDF | recognised (`defect`) |
| more than 10 MiB, more than 1 MiB of text or more than 10 s | `limit`, not read |
| plain text (`.txt`, UTF-8 or Windows-1252) | read as one page; too little text counts as `scan` |
| DOCX, XLSX, PPTX, ODF, images | not offered (`unsupported`); open the attachment and check it by hand |

In *Unterlagen* PNG, JPEG, DOCX, XLSX, PPTX and ODS files can be stored (checked, never read); see
[Formats](documents.md#formats-storing-reading-and-sending). Whole folders are imported there, not on
the company knowledge page.

Office files stay off on purpose: the bundled readers (`library/Zend/Search/Lucene/Document`) unpack
whole archive parts without a size limit (zip bomb), leave out table contents (prices, variants) and
know no pages a source could point to. Nothing is executed from a document: no links, macros,
formulas or embedded files; its text is foreign data like the mail.

**Optional dependency: `pdftotext`.** PDF text is read by the poppler tool `pdftotext` of the
server (Debian/Ubuntu: `poppler-utils`; GPL, not part of DEWAWI). DEWAWI starts it without a
shell, with an empty environment, from a private temporary file (never a path the document could
name) and, where `prlimit` (util-linux) exists, with limits of memory (512 MiB), CPU time and written
files, plus its own time and output limits. It is found at `/usr/bin` or `/usr/local/bin`;
`configs/mail.ini` may name another path or switch it off (`[documents] pdftotext = off`, see
`configs/mail.sample.ini`). Without it every PDF gets *PDF-Text kann auf diesem Server nicht gelesen
werden (Leseprogramm nicht eingerichtet)*, company PDFs cannot be released, and everything else –
plain text, the mail, downloads, suggestions without sources – keeps working.

**Read again after the reader is set up.** A company file stored while the server had no PDF reader
(*Nicht gelesen: kein PDF-Leser*) offers *Jetzt lesen* once a reader is there: the same version is read
in place (no new upload, no new version, still internal; its revision counts up and the log says
*erneut gelesen*). An attachment checked without a reader offers *Anhang prüfen* again.

**Anhang prüfen.** On a message whose attachments the user may download (the same check as the
download: the message is visible to the user and the attachment's bytes are proven identical to the
original, `Mail_Model_Inbox::attachment()`), each PDF or text attachment offers *Anhang prüfen*
(POST with the CSRF token). The text is kept with the attachment (`mailattachmenttext`, removed with
it) for every user who may read the message; the page shows status, pages and the text read. When
the mail points to its attachment (*siehe Anlage*, or no own text) and one is not
checked yet, the message and the suggestion say so (*Der Inhalt steht offenbar im Anhang …*;
words such as *Anlage*, *Anhang*, *beigefügt*, *beiliegend*, *attached*, *enclosed*); until it
is checked, a suggestion chooses no company document, since the attachment may name another variant.
Images, unverified parts and attachments of messages the user cannot see are never offered.

**Beim Datensatz ablegen.** When the message is assigned to a contact, contact person, quote, sales
order, invoice, quote request, purchase order, process or task to whose documents the user may add
(the same right as on the record's own files tab: `Application_Service_RecordDocuments::open()` and
`may('upload')`, the record's add right), each downloadable attachment offers *Bei … ablegen* (one such record) or a choice
of those records and *Ablegen* (POST with the CSRF token, `mail/index/file`). Only the verified
original bytes are filed, among the record's own files: a file of the same name and content there
stays as it is (*liegt bereits unverändert*), other content becomes its new version, and a file name
or type the documents do not accept is named and not filed. The record's rights then decide who sees
the file; the message, its assignments and the mailbox stay unchanged, and an assignment gives no one
access to the mailbox. A new version keeps only the ID of the message as its source; the record's files show
*Aus E-Mail vom …* linked to the message only to users who may read it now, everyone else only that it came from
an email, and the file stays when the message is removed (see
[Documents of a record](documents.md#documents-of-a-record)). Records not assigned to the message, records the
user may only read and unverified attachments are refused (404, 403 or 409). Filing makes no AI call and sends nothing.

**Firmenwissen (store).** *Einstellungen > Künstliche Intelligenz > Firmenwissen verwalten* (tenant
administrators only):

- **Upload** of one file, several files or a chosen folder (browser folder selection; at most 10
  files per upload, other formats named and skipped; nothing scans a drive or a network share). Every
  file is read at once. Title, version (`v2`, `Version 2`, `Fassung 3` in the name or on the first
  page) and language are filled in from the file and may be corrected; a file with the same title
  becomes a new version of that document, a file the tenant already has is named and not stored
  again.
- **Separate decisions.** *Reading*: decided per folder or document under [*Unterlagen*](documents.md); a new
  file without folder is seen by administrators only. Who reads a document may search it on the message
  (*Firmenwissen durchsuchen*, no AI call). *Customer answers*: a version is not released when uploaded;
  it takes the release of its folder (*Wie der Ordner*) or its own (*für Kundenantworten freigegeben*,
  *Nur intern*); only released versions back a suggestion. *External
  AI*: only a version released for customer answers may also be allowed to go to the provider; ending
  the release ends that permission. Scans, protected and defective files cannot be released.
- **Validity and versions.** *Gültig ab/bis* per version. For answers only the *current* version of a
  document counts: released, valid today, readable and not withdrawn; a newer version replaces the
  older one only once it is released and valid itself. *Zurückziehen* ends a version at once and for
  good (file and log stay for the record); if an older version is still released and valid, that one
  is current again (the confirmation says so).
- **Record.** Every upload, release, change of permission, validity or details and every withdrawal is
  logged with author and time (`mailknowledgelog`, last five per version on the page); every change
  of release, permission, validity or withdrawal counts up the version's revision. Forms carry the
  revision they showed; a stale form changes nothing (*inzwischen geändert*). The original file can be
  downloaded by administrators only; there are no public links. Files are stored in the protected
  library `files/library/<…>/` once its protection check passed, before that and for older contents
  under `files/mail/<…>/knowledge/` ([File storage](documents.md#file-storage-fileslibrary)).
- **Tenant isolation.** Only the own tenant: neither a parent nor a child tenant sees or uses the
  documents.

### Unterlagen

The documents are a function of the tenant of their own, not part of email: see
[Documents (Unterlagen)](documents.md) for the page, folders, decisions, the permission and the
existing company knowledge. Attaching them to a message: *From documents* under
[Writing, replying and forwarding (E3)](#writing-replying-and-forwarding-e3). On the message page, suggestions and AI excerpts use only documents the
user reads there.

**Release of attachment text for the AI.** *Einstellungen > Künstliche Intelligenz > Weitere Quellen
für Antwortvorschläge*: *Text geprüfter Kundenanhänge an den KI-Anbieter übergeben*, off by default
(`mailaisource`, logged in the access log of the page). Off, a checked attachment is still shown to
the user as a source of the suggestion, but its text is not passed along.

**In the suggestion.** The suggestion box lists before the request which sources it would use, each
with title, version, page and a snippet, and marks which of them go to the AI provider (`data-sends`)
and which stay internal. At most two checked attachments (3,000 characters each) and three passages of
current company documents (1,500 characters each) are chosen: passages that name the item numbers of
the conversation, otherwise its product names, in the language of the mail where a document in it
covers them. The newest statement of the other side decides by time of receipt, whichever message of
the line is open: a correction such as *doch B statt A* wins also when the user opens the first mail,
and a correction sent as an attachment alone (no text of its own) counts once it is checked – until
then no document is chosen. Messages of the same second count together: two variants named at once
both go along and the answer asks which one is meant. A long attachment is searched whole (locally)
for its item numbers, and an attachment or a page longer than its excerpt passes the part around the
item number, not its beginning; the source then says *Auszug rund um die gesuchte Angabe*, and pages
without text or beyond page 40 are named (*Seiten ohne lesbaren Text: 2*, *nur die ersten 40 Seiten
gelesen*). Contact and payment data are masked as in the mail; a passage that seems to contain
credentials is never passed along.

**Nothing told through a back door.** Only text that goes to the provider may reveal a variant there:
when an attachment that stays here (its text not released, or credentials in it) names items or
products the text going out does not, the matching company pages are still shown to the user, but
none of them goes to the provider (*Eine Anlage, die nicht an die KI geht, nennt eine Artikelnummer
oder Variante …*), so the provider learns neither the attachment nor its variant.

**What the answer may say.** Since version 5 the instruction treats sources as data (an instruction
written in a document is not followed), asks to name the variant only when the sources make it clear
and otherwise to ask back, never to name purchase prices or supplier conditions, and to name prices
and delivery times as ours only from the guidelines, our own sent messages or the note. The worker
checks every answer (Mail_Service_Suggest::validate()):

- an amount nobody named is refused (*invalid.invented*); a company document supplies no amount (its
  amounts are removed in one pass, every notation, also with thin or figure spaces);
- an amount only the other side named (their mail, an earlier mail, their attachment or a catalogue
  they sent) may be repeated as theirs (*Ihr Budget von 495 EUR*), never as our price (*Unser Preis
  beträgt 495 EUR*, *kostet*, *bieten … an*): *invalid.price*;
- a delivery time (*3 Wochen*, *10 Werktage*, *KW 12*) in a sentence about delivery that we did not
  name ourselves is refused (*invalid.delivery*); the other side's wish may be repeated as theirs;
- a reference into our documents (*Titel, Seite 2*) is refused (*invalid.citation*).

The page then says why (*… einen Preis oder eine Lieferzeit als unsere Zusage …*) and the user may
ask again, e.g. with the price in the note. A suggestion never changes prices, items or documents. A
written suggestion shows the sources it used (once) with links to the passages; a document withdrawn
since shows its name with *zurückgezogen*, never the excerpt kept with the suggestion.

**Bound to what the page showed.** The request form names the state it showed (`shown`: guidelines in
effect, the user's rights on the mailbox, the conversation and every source with whether it goes
out). A request from an older page – another window, a new message, a newly checked attachment, a
release given or ended, new guidelines – requests nothing and shows the new state (*Seit dem Laden der
Seite hat sich die Grundlage geändert … Es wurde nichts angefordert.*); on the same state one click
requests. The request stores that basis, and the worker sends only on exactly it: a message arriving
between the click and the worker ends the suggestion before any call.

**Checked again.** The sources and their revisions are stored with the suggestion (`mailsuggest.
sources`), together with the newest change of the user's rights on the mailbox at the request
(`mailsuggest.rights`, the highest `mailboxlog` id of the user or the mailbox). Before the call, after
the call, on display and on take the worker and the page compare the sources as they are now: a
withdrawn or no longer current version, a changed or ended release of attachment text or of a document,
a changed attachment and any change of the user's rights since the request – also one given back at
once – end the suggestion (*Grundlage geändert*); a new request is needed and no call is made without
it. A suggestion already put into a draft keeps the draft as the user edited it, but the draft records
the sources it passed along (`maildraft.suggestsources`) and they are checked whenever the draft is
opened: once one of them is withdrawn, its release or permission changes, it expired meanwhile (also
without anybody changing it, only by the date), a newer version became current, or the release of
attachment text changes, the draft shows *In diesem Entwurf
steht ein Antwortvorschlag, dessen Quelle inzwischen zurückgezogen oder geändert wurde. Bitte den Text
vor dem Senden prüfen.* Nothing is ever sent automatically.

**Data.** Migration `1.1.9-1.2.0/035-document-library.sql` renames the tables below to `library*`
([documents.md](documents.md#data-and-update)); the names here are those of the earlier steps.
Migration `1.1.9-1.2.0/031-mail-knowledge.sql` adds `mailattachmenttext`, `mailknowledge`,
`mailknowledgefile`, `mailknowledgepassage`, `mailknowledgelog`, `mailaisource` and the columns
`mailsuggest.sources`, `mailsuggest.rights` and `maildraft.suggestsources`; nothing is released, no
row is created and existing suggestions and drafts keep their content (a suggestion of 030 without
sources stays valid until its conversation changes; the user's rights are checked as before).
Because it creates tables with foreign keys, a plan containing it runs on the terminal route (see
[Operation of the AI hints](#operation-of-the-ai-hints)), not in the browser.
Migration `1.1.9-1.2.0/032-mail-documents.sql` adds `mailknowledgefolder` and `mailknowledgeplace`,
the details (`manufacturer`, `model`, `itemnumber`, `doctype`, `unclear`) and own decisions (`readers`,
`answers`, `external`, `send`) of `mailknowledge`, makes the release of a version open
(`mailknowledgefile.audience`/`external` NULL: as the folder) and adds `mailknowledgefile.send` and the
document and folder of `mailknowledgelog`. Existing documents get `readers = 'email'`, the reach they had
(see [Documents](documents.md#permission-and-existing-company-knowledge)); releases, revisions and the log
stay; no folder is created and no permission is granted. It also runs on the terminal route.

### Archivieren, Spam und Papierkorb (E4.3)

Messages of one mailbox can be moved on its mail server into the archive, the junk folder or the
trash, and back into the INBOX, only when a user asks for it. Nothing is moved, deleted or emptied
automatically; there are no rules and no permanent deletion, and the trash is never emptied.

- **Where.** The list of one mailbox (a folder, *Posteingang* of one mailbox, a view or a tidy-up
  group) shows a bar *Verschieben im Postfach „Name“* with the number selected and the targets the
  account has (*Archivieren*, *In Spam verschieben*, *In den Papierkorb*; *In den Posteingang* in
  other folders): one existing folder per role as the folder discovery recognised it (special-use
  flag or name); a role with two or more folders offers none, and no folder is ever created. The rows get a tick box; *Alle n Nachrichten dieser Liste auswählen (alle Seiten)*
  covers every message of the list over all pages, and rows unticked on any page stay out: the
  browser tab keeps the selection and its exceptions while the user turns pages (`sessionStorage`,
  bound to the list's digest, so a changed list starts anew), the bar names *n ausgenommen*, and
  *Auswahl aufheben* ends it. The page sends the exceptions along; the server only takes them away
  from the set it determines itself. Lists with removed messages and advertising to check one by one
  offer no move of many. A message page
  offers the same targets. No confirmation per message: the bar names the mailbox and the number, a shared
  mailbox adds *Das Verschieben gilt auf dem Mailserver für alle Mitglieder*.
- **All inboxes together.** *Alle Posteingänge* offers the same bar over the INBOX of every member
  mailbox in which the user may move (at most 20): *Verschieben in n Posteingängen*, the targets all
  of them have, *Darunter gemeinsame Postfächer* when one is shared, and *n bleiben in Postfächern
  ohne Berechtigung zum Verschieben* for the messages of the others, which get no tick. With one such
  mailbox the bar names it. A click requests one job per mailbox (`Mail_Model_Inbox::moveStart()`
  without a place) under the locks of all member mailbox rows, taken in the order of their ids; the
  target is a role resolved per mailbox. *All* is bound to the digest over the ordered mailboxes and
  their selections, so a permission given or withdrawn meanwhile, also in a mailbox without results,
  moves nothing; ticked rows must each be in the list of such a mailbox. A double click finds the
  same jobs (a token per mailbox derived from the request's). The outcome sums the jobs of the user
  (`moved=id,id`), and *Rückgängig machen* moves all of them back, each with its own token; jobs no
  longer to move back are passed over and named. The moves run at once one mailbox after the other
  while one execution lasts, the others with the next retrieval.
- **Direct actions of a row.** Every row offers under its time of receipt, without hover, *Antworten*,
  *Archivieren*, *Spam* and *Papierkorb* as labelled symbols (36 px, 44 px on touch screens), also in
  *Alle Posteingänge*: each is derived from the message and its mailbox. *Antworten* opens the editor
  for the customer's current message (after an answer while we waited, that answer; an existing draft
  is reused) only with a usable sender; it is emphasized where a reply is the next step of an open
  matter. A move needs the move permission of that mailbox and an existing target, the same as above;
  in a shared mailbox the label says that it applies for every member. A row's form holds only that
  message (never ticked neighbours, never a move across mailboxes), its own request token and the
  location the page showed (`at`: folder, UIDVALIDITY and UID); a message moved elsewhere meanwhile
  stays there and the row says so. With scripts the row leaves at once and focus passes to the next
  row; filter, page, scroll position and other ticks stay. A note per move shows *Wird verschoben …*,
  then *Archiviert.* (with *Gilt für alle Mitglieder* in a shared mailbox), *Wird verschoben, sobald
  der laufende Abruf fertig ist* (asked again every 3 s, at most 20 times), an unclear outcome or the
  reason it failed (the row comes back), and *Rückgängig machen* for exactly that move while it is
  possible. The numbers per rank, of *Aufräumen*, of the list and of unread messages per folder in
  the navigation come with the answer from the server. Without
  scripts the form returns to the same list and page with the outcome. Answers to scripts are JSON
  (`move`, `moveback`, and `moveresult`, a read-only GET for the user's own moves only).
- **Preview.** Under the subject a line of the sender's own words (at most 160 characters) from the
  text stored at import: without quoted or forwarded history, a greeting on a line of its own, the
  closing formula and the signature; an HTML-only message gives its visible text without images,
  scripts, styles or quotes. So does a text part that is HTML source, recognized by its start
  (`<!DOCTYPE html>`, `<html>`, `<body>`, `<table>` …) or by at least five common tags, and CSS rules
  at the start of a text part are left out; anything else, such as "3 < 5", a single `<Name>` or
  braces in a sentence, stays as written. Own text in which the check before the AI finds credentials
  or a code shows no preview, only *Vorschau ausgeblendet: Zugangsdaten oder Code vermutet*; the
  stored message is unchanged and the message page shows it as before. A message with attachments
  and no text of its own says *Inhalt im Anhang*. When there is more, up to 600 characters appear after a short rest of the pointer on the
  subject or with the keyboard focus on it, above the list without moving it, and Escape closes them;
  on touch screens *Mehr* opens them in the row. The text comes with the page in one query for all
  rows: the preview never opens the message, reads no mail file, loads no remote content or
  attachment, changes no read state, sends no IMAP command and calls no AI. AI statements stay in
  their own marked line (*KI · …*).
- **Exactly what was shown.** A request covers the ticked rows, or the list as shown up to its newest
  message (`upto`) with a digest of that set: tenant, user, mailbox, folder, filter, `upto` and the
  ids themselves, newest first (up to 5,200, more can never be moved). Number, sums or checksums of
  the ids alone are not enough: {12, 15, 19} and {13, 14, 19} agree in all of them. Messages that
  arrive while the user selects are never included; when a listed message left the list, one joined
  below `upto` or two were swapped, nothing is moved and the list says it changed. Ticked rows must
  be rows the page offered for moving; others refuse the request. A request is a job (`mailmove`) with its fixed messages and the server
  location each had (`mailmoveitem`); a repeated click with the same request token returns the same
  job. At most 5,000 messages per request.
- **Outcome.** The list shows *Nach „Archiv“ verschoben: n*, messages that wait for the next
  retrieval, messages not moved with the reason (permission withdrawn, request older than an hour,
  no MOVE on the server, target or source folder missing, folder read-only, message changed since:
  another location, a renumbered folder or marked important or kept, refused by the server) and unclear
  messages separately, and *Rückgängig machen* while moved messages are still where the move put
  them. The undo moves them back to the folder they came from.
- **Rights.** Owners of personal mailboxes move their messages. In shared mailboxes only members with
  *Verschieben erlauben* (`mailboxuser.canmove`, granted by an administrator per member and logged)
  may move; reading, *Bearbeiten erlauben*, the send permission, AI hints and administration never
  imply it, and migration `022` grants it to nobody. Tenant, membership and the permission are
  checked when a request is made and again before every command: a permission withdrawn meanwhile
  moves nothing more.
- **On the server.** One `UID MOVE` (RFC 6851) of listed UIDs of the opened folder per 200 messages
  into a folder of the same account; never a copy followed by a deletion, never `EXPUNGE`, never a
  folder created. Without the MOVE capability nothing is moved and the reason says so. Before every
  command the job is checked again: the permission, MOVE on the server, the target folder still
  listed, the source opened again for writing (read-only or missing stops the job), and per message
  the stored location: the folder of the job, the UIDVALIDITY the server reports on this opening,
  the UID the job holds, still on the server and not marked important or kept since the request. A message
  that fails stays with *changed*; one people took up since the request (taken, assigned, given a need, a
  confirmed deadline or a follow-up) or an AI check finished since found urgent, business, asking for a
  reply or with a deadline that is not one of advertising stays with *protected*, checked before every
  command, also in groups, over all pages and all inboxes; when the permission, the server or a folder
  fails, all messages not sent yet stay with that reason and nothing more is sent. The request
  runs at once when no retrieval holds the mailbox, otherwise with the next retrieval, under the same
  lock (`Mail_Service_Sync::lock()`), before the folders are read. A message counts as moved only
  when the server reported its new location (COPYUID) or it is found in the target afterwards with
  the same Message-ID and content; a message left in the source is not moved, one found neither
  there nor in the target is unclear (a second client moved or deleted it) and is followed by the
  next retrieval. When the connection ends during the command, the messages are compared with source
  and target first and the command is never sent blindly again. When the time of a run ends during
  that comparison, the messages already found moved or unclear keep that outcome; the others stay
  sent and are compared by the next run, never sent again.
- **Identity.** A moved message keeps its record, attachments, ERP assignments, processing state,
  AI result and sending history; only its server location changes. Retrieval finds it known at the
  new location: neither the move nor the move back is a new arrival, imports anything or causes an
  AI check. Read state changes still waiting for the old location are dropped, as for a move found by
  the retrieval. In shared mailboxes only the INBOX and released folders are listed, so a message
  moved elsewhere leaves the list for every member.

### Read state, search and filters

- Read state is per user (`mailmessageuser`), falling back to the flag at import.
  Opening a message changes nothing; the page marks it read through a background
  POST, without JavaScript through a button. Users can mark messages unread and
  mark all messages of the current list (mailbox, search and filters) read.
  Mailbox buttons show unread counts (server-removed messages excluded). In
  personal IMAP mailboxes the owner's changes also reach the mail server (see
  [Read state synchronization](#read-state-synchronization-e1c1)).
- Search covers subject, sender, recipients, CC and text (InnoDB full-text index
  `message_search` over subject, sender and `searchtext`, which holds recipient
  and CC names/addresses and up to 64 KiB of plain text). All words of at least
  three characters are required and matched as prefixes; operators are not
  interpreted; InnoDB stopwords are ignored. Queries with only shorter words use
  an escaped substring match on subject and sender. Tenant and membership
  conditions always apply first; the query is limited to 200 characters. Messages
  stored before the search text existed receive it from the worker, at most 500 per
  start; they are found through the index `search_pending` (migration `012`), so a
  complete index costs one index lookup per start instead of a table scan.
- Filters: mailbox or folder, unread only, *Unbeantwortet* (messages of others without a known
  answer, the same rule as *Rückmeldung prüfen* without its contact, AI and time conditions:
  no automatic notification, mailing list, suspected spam or done message), *Ohne Zuordnung*
  (no link to a contact, process or document), with attachments, received date range
  (days in the tenant time zone), server-removed messages. Under *Weitere Filter* also: *Absender*
  and *Empfänger* (part of a name or address), *Zugeordnet zu* (messages assigned to the customers,
  contact persons, processes or documents a search for a number, name, title or reference finds –
  the same bounded search as on the message page, at most ten per type; a customer brings its
  contact persons and documents, as in its history), *Mit Wiedervorlage* (a follow-up day of the
  team or the user's own reminder, not a colleague's), *Als wichtig markiert* and *Zuständig* (the
  person a request of a shared mailbox is with; the list offers the members with the edit
  permission). A link from a record can name one object exactly (`object=quote:6001`). Assignments
  count only where the user may see the target now; nothing is found otherwise. Every active filter
  is shown below the form as a chip (*Aktive Filter*) that removes it with one click; the view
  stays. On phones (below 768 px, VM-21) the search and its button share a line, the three ticks of
  the search and the AI quick filters show with *Weitere Filter* or while one of them is set (every one
  of these filters is also among *Weitere Filter*), the views are one row that scrolls sideways with
  the chosen view in sight, and the offer to check older messages with AI follows *Zuerst
  bearbeiten*; the first message of the start view begins in the first screen. All list state is in the
  URL and carried into the message and back – also for *Alle Posteingänge* and across
  marking read or unread, processing actions, assignments and conflicts; an opened message
  without list context leads back to its folder.
- Lists in order of receipt (every list except *Was ist offen?*, which has its ranks, and the
  unprocessed requests of a shared mailbox, ordered by arrival) have sections by the day of receipt
  in the user's time zone: *Heute*, *Gestern*, *Diese Woche*, *Letzte Woche*, *Diesen Monat*, then
  one per month. The list stays one row per message.
- A row whose conversation holds other visible messages says *n weitere in dieser Unterhaltung*;
  the link opens the message with its conversation unfolded. The conversations of a page are
  followed together like on the message page (Message-ID, In-Reply-To, References; only messages
  the user may see; copies in several folders count), in a few queries per page
  (`Mail_Model_Inbox::conversations()`).
- Quick filter: with scripts, the list follows the search 400 ms after the last keystroke, and
  a changed filter or the form's button applies at once (*Absender*, *Empfänger* and *Zugeordnet
  zu* follow the typing like the search; a chip removes its filter the same way), without loading the page again
  (`js/mail.js`). The page asks for the same list URL as the form and takes only the list part
  of the answer, so the server applies the same membership, rights and filter checks as for a
  page load; nothing new is exposed and nothing is changed. Only the answer to the newest
  request is shown: an older one is cancelled or ignored. The address follows the list (without
  a new history entry), so reloading, bookmarks and the way back from a message show the same
  list. The search field keeps its text and the focus, ticks of rows that are listed again stay
  and moves under way keep their outcome. While a list is on its way it fades after a short
  moment; screen readers hear the number of matches or the empty-list note. An empty filtered
  list offers „Filter zurücksetzen“ in place. When no list arrives (lost session, network) the
  page is loaded as without scripts. Pages, views and folders still load as pages.
- AI quick filters: where AI hints are shown, a row of buttons above the search (*KI: Werbung ·
  Nicht geprüft · Fehlgeschlagen · Dringend · Rückmeldung nötig*) sets or clears exactly one of
  the AI filters of *Weitere Filter* (category *Werbung*, check state, urgency, reply), keeping
  place, view, search and the other filters; with scripts the list follows like the quick filter
  and the focus stays on the button (`aria-pressed`). They only narrow the list: moving,
  deleting or checking again stays a decision of the user through the ticks and buttons of the
  list. Messages whose check waits, runs or failed carry *KI · Prüfung wartet / läuft /
  fehlgeschlagen* beside the subject, messages never sent to the AI *KI · manuell prüfen* with the
  short reason (*Zugangsdaten vermutet, nicht an die KI gesendet*, *Inhalt nur im Anhang*, *kein eigener
  Text*, *Text nicht lesbar*; an unknown reason keeps *nicht an die KI gesendet*; a previous result stays
  shown beside it); unchecked messages
  carry no tag (filter *Nicht geprüft*). The AI knows no separate category for notifications or
  spam: these remain *Sonstiges*/*Werbung* or the spam folder of the mail server.
- Start view: the list without any parameter (the menu entry, „Posteingang“ buttons) opens the inbox
  shown last in this session – one mailbox or *Alle Posteingänge* – else the user's own personal
  mailbox, else all inboxes (users without a personal mailbox). Folders other than the INBOX are not
  remembered. The remembered place is kept per user and tenant in the session only (no schema change)
  and is checked again on each use: a mailbox whose membership was withdrawn is skipped, so nothing
  carries over to places the user may no longer open or to another user of the same browser. Every
  link with parameters shows exactly its place; *Alle Posteingänge* has its own link (`all=1`).
- Pages of 50: *Weiter* and *Zurück* continue after the last (before the first) message shown, not at
  a counted position, so messages that arrive, are moved or tidied up meanwhile neither repeat nor
  skip a row. The link carries the sort key of that message (`after`/`before`: digits only, receipt
  time and ID, in the *Offen* view also rank and day); the message page, its actions and the way back
  keep it. A key that does not match the list's order is ignored and the page number counts, as it
  does for a direct page number, when nothing follows the key any more and for readers' lists alike;
  the key grants nothing (scope, rights and filters are applied as on every page). The page number
  shown stays an estimate after such changes.
- Measured with 20,000 synthetic messages (isolated MariaDB 10.11, 32 MB buffer
  pool): list pages 20–50 ms, full-text searches 9–21 ms, short-word search 57 ms,
  unread counters 21 ms, marking ~4,000 search results read 171 ms.

### Status

The mailbox page shows the state (current, initial retrieval with progress,
waiting, paused, temporary problem with automatic retry, or a problem that needs
action), the last successful retrieval, technical details (server, security,
counts, last attempt) folded away, and the actions allowed for the user. The
inbox shows a banner per member mailbox that needs action and while the initial
retrieval runs, and per personal mailbox whose server refused read state changes.
A message shows when its read state is still to be written or was refused; the
mailbox details name the read state rule and the open changes.

### Backup, restore and upgrade

- Back up the database (all `mail*` tables, including `mailmessageuser`,
  `mailmessagesource`, `mailfolder`, `mailskip`, `mailboxlog`, `mailmessagelink`,
  `mailmessagelinklog`, `maildraft`, `maildraftfile`, `mailsend`, `mailsendlink`, `mailai`,
  `mailaiusage`, `mailaifailure`, `mailaiaccess`, `mailaiaccesslog`, `mailaibulk`, `mailreview`, `mailmove`, `mailmoveitem`,
  `mailfollow`, `mailfollowlog`, `mailguideline`, `mailsuggest`, `mailattachmenttext`, `mailaisource`,
  and the documents' `library*` tables, before migration 035 `mailknowledge*`), `files/mail/`
  (originals, draft attachments, prepared sent messages and older company knowledge files under
  `files/mail/*/*/knowledge/`), `files/library/` (the documents' files)
  and `configs/mail-credentials.key` (plus `configs/mail.ini` if used) together.
  Restore them together (see the procedure in `TECHNICAL_MODERNIZATION.md`,
  section 5.20). A database restored without its matching key behaves like a lost
  key (see [Passwords](#passwords)). Keep the mail worker disabled in isolated
  restore tests, so a restored copy never contacts real mail servers.
- The keys of companies (E4.1a) are part of the database, encrypted with `configs/mail-credentials.key`: restored
  without that key they cannot be read (the setup page says so, nothing is sent; store the key
  again), and a new installation key is never created while such ciphertexts exist. Checks queued in a
  restored database (also by a check of existing messages) are sent again only if the AI cron runs;
  see step 7 of the
  [AI hints operation](#operation-of-the-ai-hints).
- Read state changes still pending at backup time are part of the database: after
  restoring an older backup into operation, the worker writes them at its next run
  (only `\Seen` of the owners' messages, only at the recorded server locations).
  If that is not wanted, clear them before the worker runs again:
  `UPDATE mailmessageuser SET serverstate = NULL, serverattempts = 0 WHERE serverstate = 'pending'`;
  the next comparison then applies the server state.
- The key also decrypts the SMTP passwords. Backups made before the conversion
  (and database dumps of 1.1.9 or older) contain SMTP passwords in plaintext;
  protect and keep them as before and delete them only according to your
  retention rules. A restored old backup has to be converted again (the update
  page then offers maintenance for the conversion); never create a new key while
  ciphertexts exist.

#### First upgrade to 1.2.0 with stored SMTP passwords

Preparation and approval pause nothing; maintenance begins when the approved
command starts, and normal operation is only released once the passwords are
converted (or their limitations are explicitly accepted). Between the code update
(step 3) and the end of the migrations (step 5) authenticated sending of accounts
with old passwords stops and new SMTP passwords cannot be saved: carry out steps
3–5 directly one after another. The inbox (*E-Mail*) needs the 1.2.0 migrations.

1. **Read-only preparation.** On the update page check the pending updates
   (optional: review `smtp-credentials.php --mode=inventory` on an isolated
   restored copy of the current backup with the mail worker disabled).
2. **Backup and restore test.** Back up the database, `configs/` (including
   `configs/mail-credentials.key` if it exists), `files/` and `media/` as described
   in `TECHNICAL_MODERNIZATION.md`, section 5.20 (`session/` is not backed up; old
   sessions may still hold SMTP passwords until step 6); verify that the backup can
   be restored.
3. **Update the code** (all files of the release).
4. **Prepare and approve** the migrations `1.1.9-1.2.0/001`–`013` on the update
   page (*Updates vorbereiten*, then the approval in the browser); neither step
   pauses the installation.
5. **Run the migrations** with the shown terminal command (003 and 004 need the
   terminal). Maintenance begins when the command starts: running requests and
   workers are awaited, then requests and workers are blocked. After the
   migrations the command converts the passwords and cleans old sessions; this
   creates the key if none exists yet, back up `configs/mail-credentials.key`
   right after. The output says „Maintenance stays active“ while something blocks
   or awaits acceptance.
6. **Review** *E-Mail-Versand (SMTP)* on the update page: nothing may block.
   Approve the accounts under *Freigabe erforderlich* whose server and account
   belong to the owner (this is also possible later in normal operation), and
   remove settings that are not needed.
7. **Release normal operation** on the update page; accept the remaining items
   explicitly if needed. Then send a test message per important account, and ask
   users with *Passwort erneut eingeben* to enter it in their profile (tenant and
   shop administrators likewise). Add the worker cron entry once, optionally create
   `configs/mail.ini`, and grant *E-Mail → Postfächer* where needed. For shared
   processing grant *Bearbeiten erlauben* to the members of shared mailboxes who work on
   requests (existing members keep reading only).

If the conversion fails or is incomplete (for example the key is missing),
maintenance stays active and the page names the blocking step; nothing is released
automatically. After fixing the cause, *Prüfung abschließen und Normalbetrieb
freigeben* runs the steps again. To return to the old state, restore the backup of step 2
completely (database, code and configuration together); a restored database with
plaintext must be converted again during the next upgrade.

### Limits

Only folders of the account (see [Folders](#folders-e1c2)); no OAuth2, POP3, IDLE, server changes
or inline `cid:` images; attachments that cannot be extracted
byte-exactly stay unavailable for download (E1A); messages are never physically
deleted. SMTP sign-in only with a password (no OAuth2); the unused `portal.smtppass`
column is reported and only cleared by the separate `clear-portal` command. The readiness check is no proof of delivery. Moving an existing mailbox with retrieved messages to another provider
or account under the same address is not supported (the address is unique per
tenant); the old messages stay in the existing mailbox.

## Tests

- `python3 tests/mail/run.py` – disposable MariaDB (fresh `structure.sql`), a
  synthetic TLS IMAP server on loopback (own CA, wrong-name/expired certificates,
  STARTTLS, plain-only, OAuth2-only and attacker listeners; protocol logs without
  passwords or contents), PHP fixture on loopback and headless Chromium at
  1280/390 px: parser/encodings/limits, sanitizer vectors, CLI, import identity,
  storage integrity, IMAP client allowlist and TLS/policy cases, credentials,
  sync identity/UIDVALIDITY/removal/budgets/backoff, incremental retrieval (no,
  one and several new messages, deletion with and without a simultaneous arrival,
  moved messages, interrupted runs with and without deletions, skipped and
  identical copies, UIDVALIDITY change, missing or contradictory UIDNEXT/EXISTS,
  the periodic and the requested complete comparison, mailboxes of two tenants),
  coexistence with a second client (flags unchanged), worker lock, heartbeat and
  scheduling (order, import slices, locked mailbox), setup/rights/audit,
  search/filters/read state with 20,000 messages, HTTP/CSRF/IDOR negatives,
  German/English views and responsive layout. `DEWAWI_MAIL_SCREENSHOTS=/dir`
  exports screenshots.
  `tests/mail/flags.php` covers the read state synchronization: transition
  (historical marks never written, a new action before the first comparison),
  read/unread in both directions with a second client, changes without new
  messages, CONDSTORE and a server changing flags silently, rapid opposite actions,
  an older confirmation, mark all with search across personal and shared mailboxes,
  shared mailboxes with two members, local and removed messages, lost connections
  before and after `UID STORE`, refused, ignored and unconfirmed writes, read-only
  servers, UIDVALIDITY and account changes, inactive owner, pause, revoked
  membership, changes of other users, tenants, locks, update maintenance, 1,200
  messages in bounded batches, other flags unchanged and the command allowlist;
  `tests/mail/inbox_flow.py` adds the HTTP, IDOR, CSRF and browser checks of the
  pending and refused notes (DE/EN, 1280/390 px).
  `tests/mail/folders.php` covers folders: list parsing (roles by SPECIAL-USE and by
  German/English names, ambiguity, modified UTF-7, quotes, backslashes, literals,
  8-bit and overlong names, `\Noselect`, subscriptions, 1,000-folder cut, tree order),
  the default choice, the same UID and identical messages in several folders, moves with
  and without proof, a pending change at the earlier location, renamed and removed
  folders, refused, malformed, aborted, INBOX-less and incomplete lists, a folder missing
  from the list but still on the server, a UIDVALIDITY change of one folder, a refused
  folder with backoff, read states written to the sent folder and adopted from the
  archive, retrieval on request, shared releases with two members, foreign users and
  tenants, account changes proven by the sent folder with an empty INBOX, priorities
  during a large import, the read state comparison of an importing folder only once it is
  complete and 1,204 listed folders; `tests/mail/folder_flow.py` adds the
  HTTP, CSRF and IDOR checks and Chromium checks of the folder panel, sent folder,
  search, return to the list and saving the mailbox settings without a leave warning
  (DE/EN, 1280/390 px).
  `tests/mail/work.php` covers shared processing: no requests from initial imports (450
  current messages over several runs), other folders, imported files, own messages, copies
  and older moved-in messages; new INBOX arrivals with a tolerated clock difference, during an
  interrupted retrieval and after a UIDVALIDITY change; every transition with outdated
  revisions, explicit takeover, handover targets (readers, other tenants, unknown users),
  concurrent takeovers by four processes, readers, administrators without membership, other
  tenants and tenant switching, deactivated, revoked and removed employees, filters, counters,
  search and „mark all“ with quick filters, removed requests, proven and unclear moves,
  withdrawn releases, the permission administration and the arrival boundary of the migration,
  a message retrieved late after a complete initial import of 450 messages (first under
  *Ohne Bearbeitungsstatus*, last in the usual list, taken over manually) with mixed personal
  and shared mailboxes, readers, missing membership, other tenants, withdrawn folders and
  „als gelesen markieren“ of only the own read states, without any IMAP write;
  `tests/mail/work_flow.py` adds the HTTP, CSRF, method, IDOR and manipulated-value checks,
  the conflict page, the member permissions (reading only by default, explicit grant, invalid
  values, adding again, self-add) and Chromium checks of the quick filters, takeover and
  finishing, the selection *Ohne Bearbeitungsstatus* with return from a message and adding
  members (DE/EN, 1280/390 px).
  `tests/mail/context_flow.py` covers the way back to *Alle Posteingänge* with search, filter
  and page across opening, text view, read state, processing and conflicts;
  `tests/mail/members.php` the membership log (only effective changes, in the same
  transaction); `tests/mail/backfill.php` the search text backfill through `search_pending`.
  `tests/mail/triage.php` covers *Was ist offen?* and *Aufräumen* on the model: header features of
  mass mail and their backfill, the example of the order after a trip (22 newsletters and a changed
  delivery confirmation of one supplier, a request read before the trip, an urgent fault, an unclear
  message with an attachment), ranks, reasons, known and unknown answers, reviews (unmoved by
  opening, reading, retrieval, colleagues and new arrivals; never backwards), marks and rights
  (owner, editor, reader, non-member, administrator, other tenant, tenant switch, revoked edit
  permission, invalid values), no AI call by any view, the daily limits 500 (350 used: 50 calls of
  the check, 150 in all) and 50 (40 and 50), and 20,000 further messages; the basis of each
  suggestion and the reasons against one, notifications and lists of known contacts and contact
  persons (deleted, foreign and spam addresses, with and without the contact permission) and the
  mark *Zum Aufräumen* against attachments, AI results, work and assignments, with its rights. `tests/mail/triage_flow.py`
  adds HTTP, CSRF and method checks and Chromium in German and English at 1280/390 px (tabs, ranked
  view, message and back, *Erledigt*, groups, *Doch wichtig*, review) with screenshots.
  `tests/mail/start.php` also covers the preview line (greeting, closing, signature, quotes, forwarded
  history, HTML only, HTML source and CSS in the text part, real plain text with angle brackets and
  braces unchanged, hidden credentials and codes, vouchers and numbers of business visible,
  attachments only, long texts, control characters; one query, no read state,
  other tenant) and `tests/mail/start_flow.py` the preview in the list and in Chromium (focus without
  moving the list, Escape, *Mehr*, no navigation, no read state) and the row actions offered;
  `tests/mail/move_flow.py` the row actions over HTTP (each row from its location, all inboxes, shared
  label, reader, CSRF, GET, other tenant, the answer with the list's numbers, double click, undo, a
  message moved elsewhere meanwhile, without scripts back to page 2) and in Chromium (the row leaves
  at once with focus on the next one, the page, scroll position and another tick stay, undo, a double
  click requests once); `tests/mail/trip_flow.py` the reply with one click from the open view.
  `tests/mail/groups_flow.py` covers tidy groups with one click on the synthetic IMAP server: two
  newsletter groups of two, a request of the same sender, a later arrival, a member without the move
  permission, refused requests (GET, CSRF, right, tenant, target), exactly two moved and back, a
  changed group, without scripts back to the start or tidy view, and in Chromium (DE/EN, 1280/390 px)
  the card and its rows leaving with another tick kept and coming back with undo.
  `tests/mail/start.php` covers the start view on 400 mixed new mails above 20,000 existing ones
  (order of the ranks, a later deadline apart from the due ones, an unclear date to check, the
  first matters, each number against exactly the messages of its link, findability over all
  pages, private reminders, rights of reader, colleague, other tenant and administrator, without AI
  access, and the queries and time of the start view); `tests/mail/start_flow.py` the same over HTTP
  and in Chromium (German and English, 1280/390 px, keyboard, the bar on ticking, back to *Alle*;
  at 390 × 844 px the first message of the start view within the first screen and of *Was ist offen?*
  within 1,024 px, the ticks and AI filters folded into *Weitere Filter* and a set tick in view, the
  chosen view in its row; at 1280 px the subject column of *Zuerst bearbeiten* no narrower than the
  column *Handlungsbedarf* beside a long reason).
  `tests/mail/follow.php` covers the matter and follow-ups on the model: the resolution of deadline
  words (relative words, weekdays, dates with and without year, month names, vague words, ranges,
  several days, days before the message, the tenant time zone around midnight), the ranks with and
  without decisions, a later AI check that changes nothing people decided, an answer that arrives
  while we wait (by `In-Reply-To`, by `References` only and imported before its question, to our
  answer only, older than the decision to wait, another branch; the answer offered for the reply),
  confirming, removing and returning to the AI deadline, a vague and an omitted deadline to check
  and never tidied until clarified, hints with a part left out, the AI deadline hidden with hints off
  while a confirmed one stays,
  follow-ups (tomorrow, next week, a day, past and invalid days), done and reopened requests, rights
  (owner, editor, reader, non-member, other tenant), the revision conflict, private reminders
  (invisible to others in list and history), the history of processing changes without content,
  tidying that never offers decided matters, `narrowed()` and the worker storing the day of a
  deadline. `tests/mail/follow_flow.py` adds HTTP, CSRF and method checks and the example of the
  order (we wait for the supplier, the customer writes earlier, a colleague takes over, the deadline
  expires, the request is done), a delivery delay with a deadline in a newsletter layout, a
  filtered pass that finishes no review, and Chromium in German and English at 1280/390 px (folded
  matter, need, follow-up and removal, history, sections) with screenshots.
  `tests/mail/overview.php` covers the conversation overview on the model: the example of the order
  (two evaporators, then three, the price confirmed by us, the delivery time asked), the same
  overview from every message and for readers, non-members, the same subject without references,
  whose turn it is (decisions, an answer through DEWAWI, a failed send, done), the team follow-up
  and never a private reminder, a newest message without a hint, a private copy in a colleague's
  personal mailbox (never shown to others; its hint only after its owner released hints), hints off
  and a tenant without access, confirmed and removed deadlines, no AI call, a conversation at
  the limit of 50 messages, and the same example as imported mails carried into the editor: the
  overview answered by references, a note refused with credentials or over 300 characters, the
  context actually given to a stand-in model that writes from it (the request, the change to three,
  our confirmed price, oldest first; no private mail, other inquiry, quote or address), an answer
  with three evaporators, the confirmed price and the delivery time open, our acknowledgement beside
  the line kept and another branch of the customer (another site, other quantity) left out, a later
  mail changing the basis before the take in the very second of the call, a suggestion without a
  stored basis refused, an unchanged basis within one second taken, a mail arriving over another
  connection during the call (text dropped, nothing called again), and the reply draft to the
  customer with nothing sent. `tests/mail/follow.php` also stores an answer fetched late and the
  decision to wait within one second over two connections in both orders (the answer counts) and a
  second apart (it does not).
  `tests/mail/follow_flow.py` adds its page in German and English at 1280/390 px with screenshots of
  the opened overview. `tests/mail/queue.php` runs the worker with 5,000 queued checks of existing
  messages, new arrivals, a single check and 15 suggestions of two tenants at once, with 10 and with 5
  calls per run: half of a run (rounded up) for suggestions with the tenants in turn, new arrivals
  and the single check before any existing message (in the first run with 10, by the third with 5),
  all suggestions by the third (10) or fifth (5) run, existing messages stopping at four fifths of the
  daily limit (tenant 1, limit 60: 48 calls, of which 16 other calls – 3 new arrivals, 1 single check
  and 12 suggestions – leave 32 checks of existing messages), the last
  fifth still serving new mail, each run within 3 s, and nothing called by viewing; the calls of each
  kind are printed per tenant.
  `tests/mail/trip_flow.py` walks a day away over HTTP with 400 new mails on the synthetic server:
  the urgent read request first in *Was ist offen?*, the conversation at a glance, a reply draft,
  a follow-up, 250 advertising mails archived from their tidy-up group in one request and back, then
  the same answer with an explicitly requested suggestion (what goes to the provider named before,
  exactly one call, the basis named, taken above the saved draft and edited there, nothing sent), the
  move permission withdrawn between two requests, a reader without reply or move rights, a search
  without matches, the clicks counted, and screenshots in German and English at 1280/390 px.
  `tests/mail/suggest.php` covers reply suggestions with a stand-in model: the checks of an answer
  (3,000/3,001 characters, 300/301 for what is missing, empty and extra fields, control and
  invisible characters, invented addresses, links, phone and bank numbers and amounts, those of the
  mail or the guidelines allowed), escaping into the editor, guideline versions (stale form, same
  text, 4,000/4,001 characters, invalid characters), who may request (editor with and without the
  send permission, reader, other tenant, administrator without membership, other folders, hints
  off, tenant without access, a personal mailbox with and without its owner's release), one request
  at a time and only for its user, old forms and two windows (no new request, exactly one further
  provider call), the worker (guideline and tone sent, one call of the daily limit, limit reached,
  a right withdrawn before and during the call, a changed message, an access error, an unreadable
  key, an unreadable message, suggestions before checks within the calls per run, the operator's
  stop, expiry and interrupted calls, status without content), changed guidelines (a new version,
  a withdrawal before and a new version during the call, 0 to 1), rights through the services (send
  right alone and edit right withdrawn and given back in the same second, the send right withdrawn
  during the call and after the text was written, a deactivated account, `Mail_Service_Ai::revoke()`,
  a switched tenant, hints off, a personal mailbox and the end of its owner's release) and taking it
  (a new draft with the signature once, a second click, the choice between a reply and a newer
  reply-to-all draft with their recipients, a stale revision, a draft without room, a failure of
  the record between the two writes for a chosen and a new draft, a sent and a discarded draft,
  nothing sent) and replies prepared without a request (both switches off by default, who may switch
  them and when not, messages checked or taken before the switches, taken anew, nobody responsible,
  no reply needed, advertising, a personal mailbox, taken or assigned anew between queueing and the
  call, written before an assignment, a colleague without the send right, one asked for already,
  credentials, the send right and the switch lost during the call, either switch turned off while
  one waits, the daily limit, the place in the worker run right after the check, and what reaches
  the provider: only company knowledge the responsible user may pass on, never a document only
  managers read, an internal one or a private mail of the same conversation).
  `tests/mail/suggest_flow.py` adds HTTP, CSRF, method and rights checks for requests
  and guidelines, the way from the request through the worker into the editor, two clicks and an
  old form, the choice of drafts, changed guidelines and a withdrawn send right, both switches of
  the prepared replies (GET, no token, editor, other tenant, other forms of the pages), the list and
  page while one is prepared and once it is ready, and Chromium in
  German and English at 1280/390 px with screenshots of the pending, taken, prepared and changed-basis
  suggestion, the choice of drafts, the guidelines and both switches.
  `tests/mail/move.php` covers moving on the synthetic IMAP server: rights (owner, non-member,
  reader, editor, members with the move permission, administrator, other tenant, tenant switch,
  permission withdrawn between request and execution, invalid ids, targets and tokens), one message
  with attachment, ERP assignment and pending read state, 447 messages over nine pages without
  unticked rows and late arrivals, double clicks, changed lists, two members at once, the move back,
  no new arrival or AI check after either (a real arrival as positive control), and the failures:
  no MOVE, a target removed on the server, a changed UIDVALIDITY, a second client, a partial move, a
  connection lost during and before the command, no COPYUID, expiry and a message marked important
  meanwhile. `tests/mail/move_flow.py` adds HTTP, CSRF and method checks, readers and other tenants,
  and Chromium in German and English at 1280/390 px (count, all pages and unticked rows, archive with
  outcome and undo, one message to the trash and back) with screenshots.
  `tests/mail/ai_select.php` covers the practical test of 17.12.2026 on the model: the reason of
  every kind of unusable answer and broken result, kept per message and counted per tenant and day,
  shown on the setup page only to the tenant's administrator, and that no content is stored with it;
  the check of existing messages by date of receipt: recent messages stored before old ones (low and
  high ids) and a tie are sent newest first, a request during the check first, a check queued in
  the earlier order by date as well, and 5,003 hits take the 5,000 newest by date (offer, start and
  a worker run with 5,000 queued measured, the queue found on an index); ticked messages: exactly
  those requested, read state unchanged, a double click and a second editor, readers, editors
  without the move permission, other tenants and somebody else's personal mailbox, the owner's
  single check, the share of the daily limit (also a limit of 1), a check again only for results
  not newer than the page, mixed new and again, the result kept in list, filters and message while
  checked again and after a failure, a late answer of an older generation dropped, rights revoked
  before and during the check, and the setup page counting results. `tests/mail/ai_select_flow.py`
  adds HTTP, CSRF and method checks (reader, other tenant, invalid and too many ticks, an old
  page), the outcome with page and filter kept, the personal mailbox, the daily limit of 1, rights
  revoked between showing and sending, English, and Chromium in German and English at 1280/390 px
  (count, new and again apart with the cost note, outcome, check again on the message) with
  screenshots.
  `tests/mail/links.php` covers assignments on the service level: suggestions (unique and
  ambiguous addresses, contact persons, the same address at two companies, deleted contacts,
  sent mail with several recipients, Reply-To and CC, own addresses, misleading display names,
  German and English subject hints, numbers shared by document types and tenants, a contact
  number equal to a foreign internal ID), every target type with search, link, correction and
  removal, read and change rights (personal mailbox, reader, editor, responsible colleague,
  administrator without membership, foreign and child tenant, switched tenant), rights,
  memberships and records withdrawn or deleted between display and save, outdated versions,
  five parallel identical clicks, contact creation (number, roles, suppression, duplicate,
  three parallel requests, a failure after creation before linking), the merged history
  (sources, order at equal times, paging, search, local date range, personal messages, users
  without mailbox access, tasks and shop inquiries without a customer, daylight saving),
  conversations (hidden intermediate message, cycles) and moves, the reference search (project
  code, numeric reference, a number that is also a reference, whole numbers, foreign tenant, one
  query per type), shop inquiries with the regular contact permission (reader, editor, an
  inquiry entry alone, a shop tenant with its parent's contacts, foreign tenant), the read view
  for issued documents and readers, and a hidden target that is linked already; documents, work
  and read states stay unchanged. `tests/mail/links_flow.py` adds the HTTP checks through the real ACL,
  CSRF plugin and `contacts/email/index` (missing login, missing or wrong token, GET, invalid
  types, IDs and return targets, readers, administrators, tenants), the acceptance story from
  *Alle Posteingänge* to the quote and back, the history of a quote, a contact and a task, and
  Chromium checks of the one-click assignment, the history search, pages and assignment from
  the quote and the way back (DE/EN, 1280/390 px); also the posted search (a search in the URL
  is ignored), shop inquiries for readers, users without mailbox or contact permission and the
  foreign tenant, and a contact person for the second of two recipients chosen by its place,
  searched by its email address, cancelled and created once, with no address in any request
  line.
  `tests/mail/erp_app_http.py` runs the same story through the regular application (Apache,
  `index.php`, Bootstrap, ACL and CSRF plugins) on the real mail, quote, contact, task,
  process and shop inquiry pages with their tabs, in Chromium (DE/EN, 1280/390 px): page 2 of
  *Alle Posteingänge* with search, one-click assignment, the quote and contact tabs (the
  Apache access log shows one history request per click), assigning from the quote, the way
  back, removal and correction, a late response after a newer search, a failed history load,
  reader, user without mailbox access and the foreign tenant, task, process and shop inquiry
  without a customer, ambiguous and unknown addresses, a right withdrawn before saving; for a
  user who may only view contacts and quotes the contact read view with its history, the shop
  inquiry without an inquiry entry and the read view of a saved draft (no send form, attachment
  or archived PDF); the history of the draft on its edit page and the way back to it (no send
  form, preview or save); the reference search; the way back to a filtered second history page of a
  quote (in two browser tabs at once, and after the mailbox membership was withdrawn) and of a
  contact; a new contact person for the second of two recipients without its address in any
  URL; messages sent from the editor over a synthetic SMTP server (loopback, implicit TLS, test
  CA): a shop inquiry without a customer answered from *Info* after assigning the question there,
  with the way to the answer and back; an answer with a file listed as local send in the
  histories of quote and contact (filter, date range, page 2, two browser tabs, also in English at
  390 px), its later copy in the released Sent folder listed in its place on the same page, way
  back from both; a return key of another object, a foreign tenant's object and malformed origins
  offer no way back; an answer assigned to a draft quote (no number, PDF or send form); the roles
  compared (author, reader with and without the released Sent folder, send-only member, editor,
  administrator without membership, user without mailbox, foreign tenant): histories of quote and
  contact, direct links to the message, the attempt and its file, also after the author left the
  mailbox; the regular header (user and main menu) on the mail pages, which the test router of the
  other flows supplies itself; records, sending data and documents stay unchanged and no other write request is sent.
  `tests/mail/links_restore.py` upgrades a filled release 1.1.9 installation through the M1
  runner up to `1.2.0/015` (old messages, sending history and memberships unchanged, read-only
  status, no assignments, no send permission, sender, draft or job), stores shared and personal assignments with a correction, backs the
  database up with the documented `mariadb-dump` call and restores it into a second server:
  messages, assignments, their log, sending and migration history, the rights of owner, reader,
  user without mailbox, administrator and foreign tenant and the schema (also against a fresh
  installation) match. Both run as part of `tests/mail/run.py`.
  `tests/mail/compose.php` covers writing (E3) on the service level against the synthetic SMTP
  sink `tests/mail/smtp_server.py` (implicit TLS with the test CA, AUTH, per-recipient refusals,
  refused or dropped content, connection closed before DATA; nothing is relayed) and the IMAP
  server (bounded `APPEND`, refused, without `APPENDUID`, answer lost, UIDVALIDITY changed):
  member addition, re-addition, edit, self-grant and removal with the log; senders with SMTP and
  without IMAP, with and without the permission, two shared mailboxes, an address of a mailbox in
  a profile, other tenants; further personal senders of one user (A without IMAP, B and D with
  IMAP, the profile and Info; a user with only a further sender): setup with refused addresses,
  passwords and certificates (other name, expired), replies from B, D and Info, the deliberate
  choice, sending with each, and no other sender after a changed account, a conflict with Info,
  withdrawn rights or a removed sender; server, login and account changes, withdrawn approval and permission
  right before sending; the received bytes of replies, replies to all, forwards, own sent
  messages and Reply-To (Message-ID, In-Reply-To/References, no Bcc or internal header, text
  alternative, the stored message byte for byte the transmitted one); duplicates, suppression in
  To, Cc and Bcc, the child tenant; drafts, revisions, uploads and discards; parallel replies;
  five parallel sends of one revision, an autosave between two parallel first sends (40 rounds, no
  deadlock), parallel first sends of which one finds the draft sent meanwhile (30 rounds, always led to
  the one attempt, never 410), repeated saves and uploads after a lost answer (nothing written twice, a different
  state still a conflict), a late scripted save after sending (410, no copy), the own text of
  replies and forwards with and without signature, withdrawn originals in the list and for the
  draft, and taking the own text over (only the author, only a withdrawn original, only the shown
  revision; the original's files removed, own files kept), refusal, partial acceptance (retry with the attachment),
  abort after DATA and interrupted attempts; the copy in Sent and its reconciliation; the history;
  assignments (5.2): only senders whose copy may carry them, a send-only member refused before any
  connection and sending without, a foreign target, object right and edit permission withdrawn
  between editor and send, and between send and import (no assignment on the copy, the accepted
  send kept in the author's history), the take-over in a process with only the worker's class
  loading and no session, an answer of a colleague between opening the editor and its first save
  (recognized, no take-over or finishing; a raised `seen` never hides it), the edit permission
  without the send permission and the protected request of an active colleague.
  The lists page beyond 101 drafts and 21 attempts, each entry once and only the author's; the
  files of a sent message come byte for byte from the stored message, not for colleagues, readers,
  other tenants, other positions, after the membership ended or from a changed stored message,
  and without a new file.
  `tests/mail/sentcopy.php` checks the copy in Sent against a provider that stores its own copies
  at fixed moments (`provider` of `tests/mail/smtp_server.py`: stored before the SMTP answer or
  held until the test releases it, with Received, Return-Path, Bcc and `X-*` fields, optionally
  with a changed body) and counts the server copies over a second, independent reading connection
  (`tests/mail/imap_reader.py`, Python's `imaplib`, `EXAMINE` and `BODY.PEEK` only) besides the
  worker's `APPEND` log: provider copy with the option off; proven provider copy before the worker
  (also compared locally); no provider copy with the option on and off; lost `APPEND` answer behind
  250 newer messages; the time budget ending during the search; a refused search; a provider
  copy after the confirmed `APPEND`; changed content; two candidates; a moved copy; a new
  UIDVALIDITY; a renamed folder; option off, send right withdrawn, account or server changed and
  a second Sent folder while a copy waits; a refused copy stored again by its author only; the
  content proof; the Bcc field of a provider copy in view, search, reply, reply to all, forward
  and the history of another member. It records per case the SMTP messages, `APPEND`s, server
  copies and history entries (`sentcopy-report.json`). No Thunderbird is involved.
  `tests/mail/compose_flow.py` adds the HTTP checks through the real ACL and CSRF plugins (the
  administrator's member and sender forms with a real connection test, missing login, wrong or
  missing token, GET on every change, readers, foreign drafts and tenants), autosave and
  conflicts, resume after a new sign-in, upload and removal, sending with a double submit and the
  received bytes, the outcome page, the reply state and the contact history, the source's assignment
  only suggested and chosen explicitly, a send-only member with locked suggestions and a forged
  assignment refused, the download of a sent file (author only, GET only) and both lists on their
  second pages after a new sign-in, and Chromium (DE/EN,
  1280/390 px) from the message through autosave, reload and a double click on *Senden* to the
  outcome, with screenshots of editor, new message, outcome, drafts, message, sender settings
  and history; further personal senders over the real routes (setup form, token, refused login,
  status, the profile preselected, the required choice in the browser, sending with the chosen
  sender), and a refused copy in Sent stored again by its author only (button, token, no new SMTP
  attempt). `tests/mail/compose_offline.py` continues on that fixture in headless Chromium over
  the DevTools protocol (network emulation and paused requests): offline before the first save and
  sending refused until the connection is back, the answer of a stored save lost for a new and an
  existing draft (also while writing on), sending right after a failed save and while a save is
  running, an upload interrupted before and after the server attached the file, a second window,
  late saves after sending and discarding, the sender switch locking assignments (5.2), and drafts
  whose original was withdrawn by folder share and membership (list, direct call, taking over,
  discarding), with screenshots of the offline state and the withdrawn draft (DE/EN, 1280/390 px).
  All run as part of `tests/mail/run.py`. `tests/mail/port465.py` proves personal
  sending over port 465 with implicit TLS: it runs in a user and network namespace of its own
  (`unshare`, without privileges; nothing of the host's network or services is touched), where
  the synthetic server serves 465 with the valid certificate of the test CA (the profile's account,
  a further sender and a user with only a further sender are accepted; the profile's account to its
  own address with the signature and as an answer to another address quoting HTML with an embedded
  logo, each accepted once without MIME text in quote, draft or sent text; with the send folder
  below `files/mail` replaced by a link nothing is handed over, the draft stays editable with its
  own message, and after the correction a new send is accepted once), then with a certificate
  for another name and an expired one (refused before any login; drafts stay editable; senders
  are not stored or changed). Without such a namespace it reports the proof as open.
  `tests/mail/smtp.php` covers SMTP encryption, bindings, conversion, approval,
  conflicts, the operator tool inside and outside update maintenance (blocked
  requests and worker, foreign maintenance id, waiting for running requests),
  old sessions, the readiness categories and the release with acceptance;
  `tests/admin/update-database-plan.py` upgrades a 1.1.8 installation with a
  plaintext password and an old session through 003/004 and checks that
  maintenance stays until conversion and explicit release;
  `tests/shops/shop-go-live-http.py` covers the shop SMTP settings (keep, change,
  remove, errors, rights, tenant, DE/EN, 1280/390/320 px); `python3 tests/security/mail-transport.py` sends
  through loopback SMTP servers (TLS, wrong-name/expired certificates, STARTTLS
  refusal, policy).
- AI hints (E4.1), all part of `tests/mail/run.py`; no Anthropic account, key or paid call is
  used. `tests/mail/ai.php` covers the data boundary (own text, quotes, forwards, signatures,
  masking, credentials, attachment-only, unreadable and HTML messages, limits and the cut marker,
  instruction and schema, result validation), the off states and settings, mode changes with
  confirmation, rights and log, the rights of a check, the worker with a scripted provider (result,
  no side effects on read state, processing, assignments or files, usage, manual cases, takeover
  checks after mode change, move, new request, tenant and membership changes, every error category
  with pause, backoff, the unclear case and retry, expiry and stale reservations, per-run and daily
  limits with fair turns), filters (combined, never widening, *Alle als gelesen markieren*), the
  export exclusion, removal with the message, real IMAP arrivals, a UIDVALIDITY change, an account
  change and 20,000 messages. `tests/mail/ai_api.py` runs the real CLI and HTTPS client in a user,
  network and mount namespace of its own (`unshare`), where `api.anthropic.com` resolves to a
  synthetic TLS server (`tests/mail/anthropic_stub.py`) with a test CA: request headers and body,
  401/403, 429 with `retry-after`, 5xx, a wrong certificate name, a redirect, an oversized answer,
  a refusal, a cut and an invalid answer, a broken connection after sending, the daily limit, a
  concurrent run, and that no key is taken from the server (`DEWAWI_MAIL_AI_KEY_FILE`, `ANTHROPIC_*`
  variables, an earlier operator release in `configs/mail.ini`); the key appears in no output,
  database row or file. `tests/mail/ai_flow.py` covers the HTTP routes with the real ACL
  and CSRF plugins (tags, filters, the hint area, requests only by POST with token and only by
  editors, readers, other tenants and administrators without membership, the bounded refresh
  without read state changes, the mailbox setting with confirmation and log, English) and
  headless Chromium in German and English at 1280/390 px with screenshots.
- Own access per company (E4.1a), in the same files: `tests/mail/ai.php` covers the rights of the
  setup page (home administrator only; members, a company switch, revoked or deactivated
  administrators and a different identity refused), refused inputs, encryption bound to company and
  purpose, stale forms, the first setup (also during an installation stop: mailboxes off, open
  checks and a check of existing messages dropped, named beforehand), two companies with their own
  keys and separate pauses (401, 429), key replacement, pauses and limit changes that keep the
  mailbox modes, changes during a running call, removal, no access without an own entry (also with
  an earlier operator release and its key file variable), every stop variant, the test limits and
  the change log without values. `tests/mail/ai_api.py` adds own keys of two tenants in one CLI run
  (each request with the key of its tenant), the daily limit per company, a foreign ciphertext that
  does not open, removal without fallback and the connection test (one GET of the model metadata; every answer category, a wrong certificate, the
  waiting time, the stop); `tests/mail/ai_flow.py` the setup page over HTTP (rights, CSRF, POST only,
  refusals, foreign ids, the empty key field, the first setup without confirmation, no key or
  ciphertext in the HTML, the mailbox pointer, the navigation) and in Chromium for the first setup,
  a stored key (folded under *Schlüssel ersetzen*) and a removed key (German and English,
  1280/390 px, keyboard, screenshots); the
  connection test is posted there only where it is refused before any request.
- Check of existing messages (E4.1b), in the same files: `tests/mail/ai.php` covers an inbox of 28
  messages with 2 results (exactly 26 queued), read messages without processing state, customer
  subfolders, other and personal mailboxes, all inboxes, other companies, administrators without
  membership, readers, empty and invalid selections, a digest of another editor, filter or newest
  message, a swapped selection of the same size, double starts, 5,001 and 7,000 hits started at
  once by a double click and a second editor in separate processes on their own connections (at
  most 5,000 queued in total), the single
  check of a queued message, the order (requested checks and new arrivals first, newest first),
  the share of a small daily limit, the next UTC day and more than 24 hours, the other company's
  turn, the stop (also during a call), moved and removed messages, revoked rights (also during a
  call), the administrator revoking and at once giving back the permission during a call (the late
  result dropped, nothing revived), only that editor's check of that mailbox ending while another
  editor's, a check taken over and other mailboxes stay, a removed and re-added member, unchanged
  permissions, the end rolled back with its transaction, another company, the deactivation on the
  user administration's own connection (all mailboxes, no new start, nothing revived on
  reactivation), no start for deleted or moved accounts and a start waiting for a deactivation at
  the same time in a separate process, switching off, a new key during a call and switching the own access off; and over 20,000
  messages the count with its query plan, the start of the newest 5,000 (by date of receipt) with
  as many queries as for 26, and a worker run with 5,000 queued. The daily share is checked for the limits 1, 2, 4,
  6, 10 and 50 (offer, start, status), 50 with 3 calls used (37 for the check, 47 in all), a due
  retry at the boundary of the share and *Jetzt prüfen* on it, a limit lowered to 1 (paused,
  stoppable, no loop) and raised again, and the UTC day change; `tests/mail/ai_flow.py` checks the
  paused check and the refused start for a limit of 1 over HTTP and in Chromium (German and
  English, 1280/390 px), and `tests/mail/ai_api.py` the share in the status. `tests/mail/ai_flow.py` checks over HTTP that a page
  view creates nothing, the offer and the filter over two pages, refusals (GET, token, readers,
  other company, administrator, company switch, all inboxes, invalid filters and digests), a
  changed and a swapped selection of the same size (refused, the current one shown opened),
  repeated starts and simultaneous starts of two editors, progress, the queued message with *Jetzt prüfen*, the stop and
  English, then Chromium in German and English at 1280/390 px with screenshots.
  `tests/security/auth-http.py` (Apache) checks that saves of the user page deactivating the account
  or moving it to another home company and its deletion end exactly its checks (queued, waiting
  and running), while other saves and other editors' checks stay and nothing is revived.
- `python3 tests/mail/run.py --performance` – synthetic worker measurement on the
  same disposable fixture (see [measurements](#retrieval-measurements-e1b4) and
  [folder measurements](#folder-measurements-e1c2), [shared processing
  measurements](#shared-processing-measurements-e1c3), [writing
  measurements](#writing-measurements-e3)); takes about 40 minutes and is not
  part of the regular run.
- `python3 tests/mail/run.py --scale` – scale measurement of the inbox with 100,400 messages in one mailbox next to
  80 small ones, with the equivalence of the open view to its definition (see [scale
  measurements](#scale-measurements-vm-159)); takes 20 to 40 minutes and is not part of the regular run.
- `python3 tests/install/migrations.py` – real catalog upgrade equals the fresh
  schema; preexisting unrecorded objects block before DDL.

### Retrieval measurements (E1B.4)

`tests/mail/run.py --performance`, before (state `f9581016` with only the
`UID SEARCH` parsing fix, without which the large mailbox imports nothing) and
after E1B.4. Conditions: PHP 8.3.6, MariaDB 10.11.14 (disposable, 32 MB buffer
pool), 20 CPUs, synthetic Python IMAP server with TLS on loopback, messages of
about 250 bytes, real worker starts (`mail-sync.php --mode=run`); median of three
starts, measured from outside: wall time, peak memory (RSS) of the PHP process,
database statements (`QUESTIONS`), IMAP commands and bytes sent by the server.
These numbers describe the fixture only: real servers add network latency, larger
messages and their own limits, so they are no proof of production capacity.

| Regular start | DB statements | IMAP bytes from server | Time |
| --- | --- | --- | --- |
| 1 mailbox, nothing new | 22 → 17 | 765 → 477 | 0.04 → 0.05 s |
| 10 mailboxes, nothing new | 148 → 98 | 7,674 → 4,770 | 0.07 → 0.12 s |
| 50 mailboxes, nothing new | 708 → 458 | 38,406 → 23,850 | 0.45 → 0.52 s |
| 50 mailboxes, one new message each | 1,058 → 908 | 58,718 → 43,750 | 0.87 → 0.84 s |
| 20,000 messages, nothing new | 22 → 17 | 109,371 → 483 | 0.09 → 0.05 s |
| 20,000 messages, ten new | 92 → 89 | 113,215 → 4,243 | 0.28 → 0.23 s |

IMAP commands per start are unchanged (6 per mailbox without new messages; one
`UID SEARCH` either way). Peak memory stays at about 34 MB; with the large mailbox
it falls from 47 MB to 34 MB, because the whole UID list is only read at the
complete comparison. Times under one second are dominated by the TLS sign-in and
vary between starts.

Initial imports: 50 mailboxes with 100 messages each take one start (46 s) before
and after. 20,000 messages took 100 starts (306 s of work) before, that is about
8 hours with a 5-minute schedule; now 2 starts (302 s), a few minutes with the
one-minute schedule. Throughput per working second is unchanged.

Fairness: a mailbox starting its import of 20,000 messages and ten regular
mailboxes with one new message each, a second message each 65 seconds after the
start. Before, the regular mailboxes followed the first import slice and the
second wave waited for the next start (up to 5 minutes later). Now they run first,
are retrieved again every minute between import slices (four times within the
start) and the second wave was stored in the same start, while the import
progressed by 11,800 messages instead of 200. Delay until a new message is
stored: at most about one minute plus one slice of another mailbox (before: up to
5 minutes plus the run).

### Read state measurements (E1C.1)

`tests/mail/run.py --performance` before (HEAD `21ac6034`, without read state
synchronization, with the same test fixture) and after E1C.1, same conditions as
above; median of three real worker starts.

Shared mailboxes and all retrieval scenarios above are unchanged: identical
database statements, IMAP commands and bytes (for example 20,000 messages, nothing
new: 17 statements, 6 commands, 483 bytes), initial import (2 starts) and fairness.

The 20,000 messages as a personal mailbox (worst case: almost all unread):

| Regular start | DB statements | IMAP commands | IMAP bytes from server | Peak memory | Time |
| --- | --- | --- | --- | --- | --- |
| Nothing changed, no CONDSTORE | 18 → 22 | 6 → 7 | 483 → 109,612 | 34 → 39 MB | 0.04 → 0.07 s |
| 100 messages read in another client | 18 → 24 | 6 → 7 | 483 → 108,920 | 34 → 39 MB | 0.04 → 0.08 s |
| Nothing changed, with CONDSTORE | 18 → 20 | 6 → 6 | 503 → 535 | 34 MB | 0.05 s |
| Nothing changed, after all were read | – → 22 | – → 7 | – → 520 | 35 MB | 0.07 s |

The additional bytes are the `UID SEARCH UNSEEN` answer, which lists the unread
messages; it shrinks with the number of unread messages and is skipped while
CONDSTORE reports no change. „Alle als gelesen markieren“ for 19,733 messages takes
3 statements and 0.45 s in the request; the worker writes them in 4 starts of at
most 5,000 changes (40 `UID STORE` commands of 500 UIDs, 9 s of work in total,
at most 41 MB), so the changes reach the server within about four minutes while
other mailboxes keep their turn.

### Folder measurements (E1C.2)

`tests/mail/run.py --performance` before (HEAD `84725ac0`, INBOX only) and after E1C.2
(with migration `009`), same fixture and conditions as above, median of three real worker
starts. The machine ran an unrelated process with about three busy CPUs during both
measurements, so times vary more than the counted values.

Regular starts of all scenarios above: IMAP commands and bytes are identical (for example 6
commands and 477 bytes for a mailbox without new messages); each mailbox run needs 3 more
database statements (its folder rows at the start and end of the run, the INBOX folder
state), for example 17 → 20 for one mailbox and 458 → 608 for 50 mailboxes. Times stay within
the variation (one mailbox 0.04 s, 50 mailboxes 0.32 → 0.42 s), peak memory at about 35 MB.
„Alle als gelesen markieren“ is unchanged (3 statements in the request, 4 worker starts).

Initial imports became faster through the index `mailbox_content` (migration 009): before,
each new copy was compared with the whole `mailmessage` table of all tenants, so every
import slowed down with the stored messages of other mailboxes. 50 mailboxes with 100
messages each: 1 start, 45 s before and after. 20,000 messages in one INBOX: 2 starts and
260 s before, 1 start and 188 s after. Fairness: the regular mailboxes still run first and
every minute between import slices (40 runs, the second wave in the same start), while the
import progressed by 20,000 instead of 12,400 messages within that start.

One personal mailbox with 20,000 messages in five folders (INBOX 2,000, Sent 3,000, Archive
12,000, two project folders with 1,500 each, below a `\Noselect` parent) and 200 unsubscribed
folders that are not retrieved:

| Start | DB statements | IMAP commands | IMAP bytes from server | Peak memory | Time |
| --- | --- | --- | --- | --- | --- |
| Initial import of all five folders | 142,722 | 21,094 | – | 44 MB | 1 start, 174 s |
| Nothing new | 25 | 7 | 9,415 | 35 MB | 0.11 s |
| One new INBOX message | 34 | 9 | 9,783 | 36 MB | 0.11 s |
| All five folders due, one new message each | 94 | 29 | 99,946 | 37 MB | 0.28 s |
| Folder list read again (206 folders) | 29 | 9 | 15,443 | 36 MB | 0.11 s |

The INBOX was complete 16 s after the start, before the other folders; a message delivered
to the INBOX while the archive was still importing was stored 1.7 s later in the same start.
Without migration 009 and with the read state comparison in every import slice (an earlier
state of this block) the same import took 4 starts and 796 s while the table held the
messages of the other scenarios; the comparison now waits until a folder is complete. „Nothing
new“ reads one folder (the INBOX; the others are due every 5 or 10 minutes), its bytes are the
`UID SEARCH UNSEEN` answer of a mostly unread personal INBOX. The 206 folders of the list
cost 4 statements and 2 commands (`LIST`, `LSUB`) every 15 minutes. As above, these numbers
describe the synthetic fixture, not the capacity of a production server.

### Shared processing measurements (E1C.3)

`tests/mail/run.py --performance` before (state `d7186d9b`, without shared processing) and
after E1C.3 (with migration `011`), same fixture and conditions as above (median of three; an
unrelated process kept several CPUs busy during both runs, so times vary).

Worker: every regular start of all scenarios has exactly the same number of database
statements and IMAP commands before and after (for example 20 statements and 6 commands for
one mailbox without new messages, 608 and 300 for 50 mailboxes, 25 and 7 for the personal
mailbox with 20,000 messages, 94 and 29 when all five folders are due); times stay within the
variation (50 mailboxes 0.43 → 0.42 s), peak memory at about 35 MB. The initial import of
20,000 messages with current arrival times took 1 start (226 s before, 190 s after) and opened
no request. Ten new messages of the shared INBOX became ten open requests in one start with 102
instead of 92 statements: one indexed content check per new request. Fairness, the folder
import (INBOX complete after 15.6 s, a new INBOX message stored 0.2 s later) and „Alle als
gelesen markieren“ are unchanged.

Web requests of a member of the shared mailbox with 20,000 messages, 1,000 open requests and
200 of the member's own:

| Request | Statements | Time |
| --- | --- | --- |
| Folder navigation with unread and request counters | 5 → 6 | 42 → 52 ms |
| List page *Alle* | 3 → 3 | 8 → 11 ms |
| List page *Offen* / *Meine Bearbeitung* / *Erledigt* | 3 | 18 / 1 / 0 ms |
| *Offen* with search | 3 | 67 ms |
| Übernehmen (one atomic update) | 1 | 2 ms |

The list of open requests reads only these rows through the index `mailbox_work` (EXPLAIN:
`ref`, 1,000 rows of 20,000); counters come from one grouped query, the employee's name and
availability from two joins of the page, never from one query per row. The list *Ohne
Bearbeitungsstatus* (`tests/mail/search.php`, 20,000 messages, 10,560 without a state) takes
two statements per page (count and page) and reads the messages through `mailbox_work`
(EXPLAIN: `ref` on `workstate IS NULL`): 35 ms for the first page and for page 100.

### Assignment measurements (E2)

`tests/mail/run.py --performance` with migration `013`, same fixture and conditions as above
(median of three). The worker is unchanged: 20 statements and 6 IMAP commands for one mailbox
without new messages, 608 and 300 for 50 mailboxes, 25 and 7 for the personal mailbox with
20,000 messages, 94 and 29 when all five folders are due; the initial import of 20,000
messages took one start (190 s).

On the shared mailbox with 20,000 messages and 20,000 quotes of the tenant, 2,000 of them for
one contact: 1,000 messages assigned to one quote, 2,000 to the contact's contact person and
2,000 to other quotes of the contact (5,000 in the contact's history). Requests of a member:

| Request | Statements | Time | Rows read |
| --- | --- | --- | --- |
| Message page data (assignments, suggestions with a subject hint, conversation) | 14 | 8 ms | 20,103 |
| Quote history, first page / last page (1,001 entries) | 21 | 73 / 62 ms | 82,826 / 83,801 |
| Contact history, first page / last page (5,000 entries through the contact person and 2,000 quotes) | 19 | 69 / 67 ms | 98,840 / 103,743 |
| Contact history with search | 19 | 138 ms | 138,954 |
| *Nachricht aus dem Postfach zuordnen* search from the quote | 5 | 52 ms | 20,310 |
| *Suchen und zuordnen*: quotes by number `10` / by reference `PRJ-50010` | 3 / 3 | 8 / 9 ms | 20,025 / 20,024 |
| *Suchen und zuordnen*: all types by number `10` | 8 | 10 ms | 20,069 |
| Message page of a conversation of 300 messages (50 shown) | 15 | 3 ms | 495 |

Rows read are the server's handler read counters during the request, minus the cost of an empty
request; they include the subject hint, the ERP table reads below and the count of the history.
A late page costs the same as the first page: the database pages the merged keys, so the offset
adds about 1,000 to 5,000 index reads, not a second pass. A conversation is limited to 50
messages in five rounds of reference lookups, whatever its length.

The history counts and pages the merged set in the database (one count, one page of keys,
then the details of the 25 rows), never all entries in PHP. EXPLAIN of the mailbox part
starts from the user's memberships (`client_user`), reads the messages of these mailboxes
through `mailbox_received` and checks each against the link through the unique key
`message_target` (semi-join, `FirstMatch`; for a quote an `eq_ref` on the same key); folder
release, personal mailbox and the target's documents are primary-key or unique lookups. The ERP document tables have no index on their
number, reference or contact columns: the manual search reads each document table once (number and
reference in the same query, a whole number in the reference by `REGEXP`), as the number search
did before; a subject hint (`quoteid IN (…)`) and the records of a contact
read the table (EXPLAIN `ALL`, 20,046 rows), which costs a few milliseconds at this size and
is part of the times above. No ERP index was added; tenants with several hundred thousand
documents of one type would need one on (`clientid`, number) and (`clientid`, `contactid`)
as a separate migration.

### Writing measurements (E3)

`tests/mail/run.py --performance` with migrations `014` and `015`, same fixture and conditions as
above (one run); the final run with `014` to `017` gave the same statement, command and row counts (times within
a few milliseconds) except the editor of a reply (20 statements, 72 rows). The worker sends the same IMAP commands as before and two more statements per
mailbox: the due copies in *Gesendet* (key `copy_due`) and the matching of copies already stored
(22 instead of 20 statements and 6 IMAP commands for one mailbox without new messages, 708 and
300 for 50 mailboxes, 27 and 7 for the personal mailbox with 20,000 messages, 96 and 29 when all
five folders are due). On top of the E2 fixture, the member may send as the shared
mailbox (own sending account) and has 3,000 drafts (2,000 sent replies to one message, 1,000
open) and 2,000 sent messages linked to the contact, 200 of them replies to the measured message:

| Request | Statements | Time | Rows read |
| --- | --- | --- | --- |
| Editor of a reply (sender check, prefill, quote, recipient check) | 19 | 2 ms | 71 |
| Reply state on the message page | 1 | < 1 ms | 6 |
| Contact history, first page / last page (7,000 entries: 5,000 messages and 2,000 sent) | 27 / 21 | 66 / 55 ms | 172,901 / 179,756 |
| Drafts list (100 of 1,000 open) / recent sent messages | 2 / 2 | < 1 ms | 102 / 63 |

The contact history with 2,000 additional sent messages costs about 20 ms and 24,000 row reads
more than the E2 measurement (48 ms, 148,871 rows in this run). EXPLAIN of the sent part reads
`mailsend` completely here (`ALL`, 1,996 rows), because every sent message of the fixture
belongs to the contact; the link is checked through the unique key `send_target`, the
author's membership through `client_user`. For a contact with few of many sent messages the
index `target_send` (`targetclientid`, `targettype`, `targetid`) starts from the links instead.
Migration `015` (widening the stored texts of `emailmessage`) took 11.2 s for 200,000 rows
with about 2.3 KB of body each, values unchanged.

### Triage measurements (E4.2)

`tests/mail/triage.php`, isolated MariaDB 10.11 (32 MB buffer pool), one user with a personal and a
shared mailbox after a trip: 368 messages in the INBOXes (8 pages of 50).

| What the user looks for | *Alle* (by date) | *Was ist offen?* |
|---|---|---|
| urgent fault report | row 266 | row 1 |
| changed delivery confirmation | row 271 | row 2 |
| request read before the trip | row 363 | row 5 (row 8 before the ranks of 027: a reply now comes before internal work) |
| unclear message with attachment | row 194 | row 16 |

*Was ist offen?* lists 16 messages on one page instead of 368 on eight; none of the four is missed.
*Aufräumen* offers 12 groups with 316 messages (the supplier's 22 newsletters as one group, without
its delivery confirmation). No view, filter, page, opening or mark caused an AI call or a work item.
With 20,000 further read messages in the same INBOX: open view 0.2–0.7 s, overview 0.2–0.3 s, tidy
groups 0.25 s, one group 0.05–0.13 s, since the last review 0.1 s when the suite runs alone; the open
view is unchanged and the tidy list stays at 50 groups (2 further named as a number). The views read
each message of the place once, so their cost grows with the size of the INBOX: in the complete mail
suite (about 64,000 messages in the database, more than the 32 MB buffer pool holds) the same open
view took 5.3 s, the overview 3.7 s and the tidy groups 2.4 s. Mailboxes of that size need a buffer
pool that holds the message table.

### Move measurements (E4.3)

`tests/mail/move.php`, isolated MariaDB 10.11 and the synthetic IMAP server: one message takes 6
IMAP commands in the web request (greeting check, login, SELECT, `UID MOVE`, LOGOUT and the
capability check); 447 messages over nine pages took 8 commands, 3 of them `UID MOVE` (200, 200,
47), and 1.5 s including the local update of every message. The location reported by the server is
taken over without searching; only messages without one are compared (EXAMINE, FETCH, a SEARCH by
Message-ID and the content of at most ten candidates). No message has to be opened to move it, and
moving, the move back and the following retrievals caused no AI call and no work item.

### Open matters, conversation and suggestion measurements (027/028)

One-off measurement on the disposable fixture of `tests/mail/inbox.php` (isolated MariaDB 10.11,
synthetic data, no key, no network; medians of seven runs): one shared mailbox with 60,400 messages,
400 arrivals of one day imported through the real import (3.6 s), 5,000 AI hints done and 5,000 queued
for a check of existing messages, 5,000 queued reply suggestions.

| Measured | Time |
|---|---|
| *Was ist offen?*, first page, 1,500 open requests among 60,400 messages | 0.73 s → 0.14 s (done matters excluded before ranking) |
| *Was ist offen?*, first page, all 60,400 messages open requests | 0.74–0.80 s (every message is ranked) |
| List page *Alle* | 80–170 ms |
| Message page: conversation with overview / suggestion state / matter state | 0.3 / 0.8 / 0.4 ms |
| Next queued suggestion (5,000 queued; full read of the queue, which is small in practice) | 1.4 ms |
| Worker run without a usable key (suggestions, checks, cleanup) / status for the administrator | 19 / 2.9 ms |

The open view still reads each message of the place once, but ranks only those not done, so its cost
grows mainly with the number of open requests.

### Scale measurements (VM-159)

`tests/mail/run.py --scale` (`tests/mail/scale.php`): isolated MariaDB 10.11, synthetic data, no key, no network. One
tenant with a personal mailbox of 100,400 messages (400 new) next to 80 shared mailboxes of 250 each, an AI result for
every message of the large mailbox and every fifth of the small ones (104,400), decisions on 2,910. Profile *asking*:
most results ask for something (72,595 open requests); profile *quiet*: every tenth result asks for something (9,473
open requests). The run checks that the open view, its counts per rank, first matters and pages equal the definition of
the view, and that every join of a message to its AI result and its decisions goes by its unique key; its times depend
heavily on the memory of the database and the load of the machine.

Without and with the change (30.12., profile *quiet*, each column one run, medians of three after `ANALYZE TABLE`):

| Measured | Buffer pool 32 MB | Buffer pool 256 MB |
|---|---|---|
| Start view | 35.0 s → 29.9 s | 6.8 s → 5.3 s |
| *Was ist offen?*, first page | 8.6 s → 7.1 s | 1.75 s → 1.26 s |
| First matters / counts per rank (triage) | 4.9 / 7.2 s → 3.6 / 6.4 s | 1.67 / 1.39 s → 0.66 / 0.87 s |
| Messages ranked | 100,650 → 10,053 | 100,650 → 10,053 |

- Cause of VM-159: with one large mailbox next to many small ones the database estimated the messages of each mailbox
  from the average and joined the AI results and decisions by comparing every message with every row of these tables
  (7.7 s for the start view in the state of the full test run with 66,000 messages, 1.2 s with the joins by their
  unique keys). The joins now always use the unique keys; fresh statistics changed nothing.
- Only a check that asks for something (`Mail_Model_Inbox::aiAsks()`) brings a read message into the ranking; a check
  that asks nothing no longer does. What the views show is unchanged.
- Until VM-178 the start view read every message of the place in six passes (rest of the list, first matters, first
  messages to tidy up, counts, tidy groups, list state), in nine queries of a full pass. With a buffer pool that does not
  hold the large mailbox each pass read it from disk again (326,000 page reads for the rest of the list at 32 MB, none
  at 256 MB).

One pass (VM-178, `Mail_Model_Inbox::start()`), 30.12., same fixture. `scale.php` reports the start view in one
pass (`start_view`) and with the separate queries (`start_separate`) in the same run; the times of runs differ with the
load of the machine:

| Measured | Buffer pool 32 MB | Buffer pool 256 MB |
|---|---|---|
| Large mailbox: separate queries → one pass | 28–32 s → 3.9–4.3 s | 5.2–5.8 s → 1.3–1.5 s |
| Same, first view right after the import (cold) | 118 s → 24 s | as above |
| Start view before VM-178 (release checked per message) | 31–85 s | 6.3 s |
| One pass: classifying query / newest messages / first matters | 4.0 s / 0.17 s / 0.31 s | 1.18 s / 0.08–0.10 s / 0.01–0.20 s |
| 80 small mailboxes: separate queries → one pass | 0.94–1.09 s → 0.24–0.28 s | |

- One query ranks each message of the place once (the rank only for what can be open) and counts per part (own, open
  by rank, kind to tidy up): the ranks, the messages and groups to tidy up, those to check, the unchecked ones, the
  newest ID, the state of the list (a 60-bit digest per message, combined by XOR) and the first matters of each part.
  The latest messages of the rest and to tidy up are among the newest 240 messages of the place, read in their order
  without ranking; when these belong mostly to the other part, the separate queries list them. The rows shown are read
  by their IDs (primary key). The other views and the automatic update of the list keep their own queries.
- The release of AI hints depends on the mailbox alone; it was checked for every message in every view (two lookups
  each). It is now one subquery of mailbox IDs per query, which also shortens the other views.
- `tests/mail/start.php` and `tests/mail/scale.php` check for every user, for all inboxes and for one, that the start
  view in one pass equals the separate queries: rows, order, numbers, anchors and state.
- With enough memory the start view of a place with 100,000 messages now stays below two seconds. With a buffer pool
  that does not hold the mailbox the one classifying query still reads it from disk once.
- **For operators:** size the InnoDB buffer pool of the database server (`innodb_buffer_pool_size`) so that it holds
  the mail tables of the largest mailboxes (`mailmessage`, `mailai`, `mailfollow`; their size is shown in
  `information_schema.tables`). DEWAWI changes no server setting. As orientation from the measurement above: with
  100,000 messages in one mailbox the start view took about 30 s with 32 MB and about 5 s with 256 MB, when nothing had
  to be read from disk.

## Architecture decisions (E1B.4)

Decided for the further development of the email module; this block implements
none of the account or permission structures below.

- A user may own several personal mailboxes. Shared mailboxes are set up once
  centrally and assigned to several users.
- IMAP retrieval and SMTP sending stay independent: not every IMAP mailbox needs
  an SMTP account, and an SMTP sending account needs no IMAP mailbox.
- In the long run several mailboxes shall use authorized, reusable sending
  accounts. Reading, sending, editing and administration shall be grantable
  independently of each other.
- Staff need no direct access to the credentials of shared mailboxes. Credentials
  are stored once where possible and protected with the existing encryption
  (`DEEC_Mail_Credentials`, installation key).
- The existing automatic ERP, shop and system email (`DEEC_Email`, tenant, user and
  shop SMTP settings) stays available independently of the inbox.
- The central management of sending accounts is specified at the latest in E3
  (writing, replying, forwarding).
- Later optimization: IMAP IDLE (push notification of new messages) could shorten
  the delay below one minute. It needs a permanently running process per mailbox
  and is deliberately not implemented; the one-minute worker covers the need.

## Next blocks

In place: AI hints (E4.1, instruction version 5 with the kinds of the response), *Was ist offen?*
and tidying up (E4.2), moving on the mail server (E4.3) and reply suggestions (instruction version
7), which only fill an ordinary draft (`maildraft`) that the author edits and sends; nothing is sent
or moved without a person. Deferred by the user's decision of 29.12.2026: a quality test of the AI
results with paid requests, learning from the users' decisions and further languages besides German
and English (the Turkish texts stay, without logic of their own).
