# Inbound email (E1A, E1B)

E1A is the foundation of the integrated email workspace: inbound messages are
stored per mailbox and tenant and can be read in DEWAWI (`/mail`). E1B adds
read-only IMAP retrieval of the INBOX, mailbox setup, per-user read state,
search and filters (see [IMAP mailboxes](#imap-mailboxes-e1b)). Sending,
contact/process assignment, threads and AI features are separate later blocks.
Thunderbird and the existing IMAP/SMTP servers stay unchanged.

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
| `library/DEEC/Mail/Imap.php` | Minimal read-only IMAP client (E1B): TLS/STARTTLS, `LOGIN`/`AUTHENTICATE PLAIN`, `EXAMINE`, `UID SEARCH`, `UID FETCH … BODY.PEEK[]`; every command passes an allowlist. |
| `library/DEEC/Mail/NetworkPolicy.php` | Which servers may be contacted and which may receive a stored sending password (`configs/mail.ini`). |
| `library/DEEC/Mail/Credentials.php` | Encrypts stored IMAP passwords with the installation key `configs/mail-credentials.key`. |
| `application/modules/mail/services/{Mailbox,Account,Sync}.php` | Setup and rights, password source and reuse authorization, synchronization. |
| `application/modules/mail/controllers/MailboxController.php` | Mailbox overview, setup, status, retrieval actions, members, audit trail. |
| `application/cli/mail-sync.php` | The installation-wide worker (cron, every 5 minutes). |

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
  Other web servers must deny `files/mail` equivalently.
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
  reading messages. Tenant switching grants no setup or administration.
- Removing a mailbox hides it and stops retrieval; stored messages are kept.
  Setting it up again with the same address restores it. An inactive owner stops
  retrieval of a personal mailbox (`owner_inactive`).
- A mailbox stays bound to its email account. Password, name, port and transport
  changes keep it. A changed IMAP host or account name (also when restoring a
  removed or paused mailbox) is accepted only if the connection test proves the
  same account: same UIDVALIDITY and, for up to five of the newest retrieved
  messages, identical size and SHA-256 at the same UID (fetched read-only with
  `BODY.PEEK[]`). Otherwise the change is refused (`MAIL_SETUP_ACCOUNT_CHANGED`) and
  messages, members and read states stay with the previous account. A mailbox
  without retrieved IMAP messages (e.g. E1A imports only) may change freely; its
  folder state and skip marks are reset. Account changes wait for the retrieval
  lock (`MAIL_SETUP_BUSY` after 5 s), so a running worker never mixes accounts.
- `mailboxlog` records creation, changes, connection settings, authorizations,
  pause/resume, removal and membership changes with actor and UTC time; it never
  contains passwords or message content.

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
  provably bound to its server: saving the password in the profile or in the
  tenant settings records `smtpbinding`, a hash of owner (user or tenant), SMTP
  host, port, transport and exact account name. Host names alone prove nothing:
  an SMTP host, port, transport or account changed without entering the password
  again breaks the binding, and the password is no longer offered, sent or used
  by the worker. With a valid binding it is reused only for exactly the same host
  name and account name (compared exactly, never case-folded), or for a server
  pair listed in `configs/mail.ini` (`[trust] map[]`), and only after the
  owner/administrator authorized it. Any change of the SMTP host, SMTP user or
  IMAP endpoint suspends retrieval with „Bitte Zugangsdaten bestätigen“ until it
  is authorized again; a changed password of the same account stays authorized.
  Otherwise the form asks: „Für diesen Server bitte das Passwort des Postfachs
  eingeben.“ Sending passwords stored before migration `1.1.9-1.2.0/003` are
  unbound until they are saved again; until then the mailbox password is needed.
- The SMTP passwords themselves remain stored as before (outgoing mail code is
  unchanged); encrypting them is a separate task.
- The key file is created on the first stored password (mode 0600). It is ignored
  by Git, never part of release packages and denied over HTTP with the rest of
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
  ```

### Network policy (`configs/mail.ini`)

Without the optional file DEWAWI connects only to public addresses on ports 993
and 143 and trusts the system CA store. Loopback, private, link-local, metadata,
multicast and reserved ranges are refused for every resolved address. Operators
may allow internal ranges, extra ports, an extra CA file and SMTP→IMAP trust
mappings; see `configs/mail.sample.ini`. The web interface cannot change it.

### Worker

Schedule exactly one worker per installation:

```sh
*/5 * * * * php /path/to/dewawi/application/cli/mail-sync.php --mode=run
```

`--mode=status` (default) prints the state without network access. The worker
uses `configs/database.ini` (`APPLICATION_ENV`, default production), takes a
named database lock (a second instance exits), honors update maintenance, writes
a heartbeat and processes due mailboxes newest message first within budgets
(200 messages, 200 MiB per mailbox and run, 120 s per mailbox). Temporary errors
retry with backoff from 5 minutes to 6 hours; permanent errors (sign-in,
certificate, TLS, OAuth2-only, policy, missing read-only access) stop retrieval
until someone selects „Erneut versuchen“ or changes the settings. „Jetzt abrufen“
queues a retrieval for the next run. Without a heartbeat for 15 minutes the
interface shows that retrieval is not running: users get plain guidance,
administrators a hint, and only the system operator the command above. The
worker also fills the search text of messages stored before E1B.

### Synchronization rules

- Read-only: the mailbox is opened with `EXAMINE`, messages are fetched with
  `BODY.PEEK[]`; no flag, folder or message is ever changed on the server, so
  Thunderbird and other clients keep their state.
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
- Messages removed or moved on the server are kept and marked `serverremoved`;
  the list hides them unless „Auf dem Server gelöschte Nachrichten einbeziehen“ is
  selected. Messages over 20 MiB or unreadable are skipped and counted.
- The initial read state is the server's `\Seen` flag at import.

### Read state, search and filters

- Read state is per user (`mailmessageuser`), falling back to the flag at import.
  Opening a message changes nothing; the page marks it read through a background
  POST, without JavaScript through a button. Users can mark messages unread and
  mark all messages of the current list (mailbox, search and filters) read.
  Mailbox buttons show unread counts (server-removed messages excluded).
- Search covers subject, sender, recipients, CC and text (InnoDB full-text index
  `message_search` over subject, sender and `searchtext`, which holds recipient
  and CC names/addresses and up to 64 KiB of plain text). All words of at least
  three characters are required and matched as prefixes; operators are not
  interpreted; InnoDB stopwords are ignored. Queries with only shorter words use
  an escaped substring match on subject and sender. Tenant and membership
  conditions always apply first; the query is limited to 200 characters.
- Filters: mailbox, unread only, with attachments, received date range (days in
  the tenant time zone), server-removed messages. All list state is in the URL.
- Measured with 20,000 synthetic messages (isolated MariaDB 10.11, 32 MB buffer
  pool): list pages 20–50 ms, full-text searches 9–21 ms, short-word search 57 ms,
  unread counters 21 ms, marking ~4,000 search results read 171 ms.

### Status

The mailbox page shows the state (current, initial retrieval with progress,
waiting, paused, temporary problem with automatic retry, or a problem that needs
action), the last successful retrieval, technical details (server, security,
counts, last attempt) folded away, and the actions allowed for the user. The
inbox shows a banner per member mailbox that needs action and while the initial
retrieval runs.

### Backup, restore and upgrade

- Back up the database (all `mail*` tables, including `mailmessageuser`,
  `mailmessagesource`, `mailfolder`, `mailskip`, `mailboxlog`), `files/mail/`
  and `configs/mail-credentials.key` (plus `configs/mail.ini` if used) together.
  Restore them together (see the procedure in `TECHNICAL_MODERNIZATION.md`,
  section 5.20). A database restored without its matching key behaves like a lost
  key (see [Passwords](#passwords)). Keep the mail worker disabled in isolated
  restore tests, so a restored copy never contacts real mail servers.
- Upgrade from 1.1.9: apply the pending migrations `1.1.9-1.2.0/001` to `003` through the
  normal M1/M2G process, add the worker cron entry once, optionally create
  `configs/mail.ini`, and grant *E-Mail → Postfächer* to users who may set up
  personal mailboxes. Existing mailboxes become shared mailboxes without IMAP.

### Limits

Only the INBOX; no OAuth2, POP3, IDLE, sending, server changes, contact
assignment, threads or inline `cid:` images; attachments that cannot be extracted
byte-exactly stay unavailable for download (E1A); messages are never physically
deleted. Moving an existing mailbox with retrieved messages to another provider
or account under the same address is not supported (the address is unique per
tenant); the old messages stay in the existing mailbox.

## Tests

- `python3 tests/mail/run.py` – disposable MariaDB (fresh `structure.sql`), a
  synthetic TLS IMAP server on loopback (own CA, wrong-name/expired certificates,
  STARTTLS, plain-only, OAuth2-only and attacker listeners; protocol logs without
  passwords or contents), PHP fixture on loopback and headless Chromium at
  1280/390 px: parser/encodings/limits, sanitizer vectors, CLI, import identity,
  storage integrity, IMAP client allowlist and TLS/policy cases, credentials,
  sync identity/UIDVALIDITY/removal/budgets/backoff, coexistence with a second
  client (flags unchanged), worker lock and heartbeat, setup/rights/audit,
  search/filters/read state with 20,000 messages, HTTP/CSRF/IDOR negatives,
  German/English views and responsive layout. `DEWAWI_MAIL_SCREENSHOTS=/dir`
  exports screenshots.
- `python3 tests/install/migrations.py` – real catalog upgrade equals the fresh
  schema; preexisting unrecorded objects block before DDL.

## Next block (E1C)

E1C can build on: per-mailbox identities and `mailmessagesource`, stored
`messageid`/`inreplyto`/`threadreferences` for threading, per-user read state,
the search index and the audit log. Contact/process assignment needs a new
explicit link table with tenant keys; sending replies must reuse the existing
outgoing email path (`DEEC_Email`) and its suppression rules.
