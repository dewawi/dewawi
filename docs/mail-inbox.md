# Inbound email (E1A)

E1A is the foundation of the integrated email workspace: inbound messages are
stored per mailbox and tenant and can be read in DEWAWI (`/mail`). IMAP sync,
sending, contact/process assignment and AI features are separate later blocks.
Thunderbird and the existing IMAP/SMTP servers stay unchanged.

## Components

| Part | Responsibility |
| --- | --- |
| `library/DEEC/Mail/Parser.php` | Bounded RFC 5322/MIME reader. Multipart splitting and header field parsing reuse `Zend_Mime_Decode`; RFC 2047 words use `iconv_mime_decode`, charsets `mbstring`/`iconv`. No new dependency. |
| `library/DEEC/Mail/Access.php` | Selected tenant/user context and the navigation check (`hasMailbox`). |
| `library/DEEC/Mail/Html.php` | DOM allowlist sanitizer and the sandbox document for HTML bodies. |
| `application/modules/mail/services/Import.php` | Stores one source for an explicitly chosen mailbox (idempotent). |
| `application/modules/mail/models/Inbox.php` | All reads; enforces tenant and mailbox membership. |
| `application/modules/mail/controllers/IndexController.php` | `index` (list), `message` (detail), `attachment` (download). |
| `tools/mail-import.php` | Local operator CLI: `mailbox-add`, `grant`, `revoke`, `list`, `import`. |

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
- The ACL plugin allows only `mail/index/{index,message,attachment}`; the open
  default for modules without permission column does not apply. Generic delete and
  object-context endpoints do not know the module.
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

## Tests

- `python3 tests/mail/run.py` – disposable MariaDB (fresh `structure.sql`), PHP
  fixture on loopback, headless Chromium at 1280/390 px: parser/encodings/limits,
  sanitizer vectors, CLI, idempotent and concurrent import, IMAP identity,
  storage integrity, tenant/member/administrator/child-tenant negatives, ACL,
  HTTP downloads, German/English views, responsive layout, no network requests
  from message content, unchanged outgoing tables. `DEWAWI_MAIL_SCREENSHOTS=/dir`
  exports screenshots.
- `python3 tests/install/migrations.py` – real 001–007 catalog upgrade equals the
  fresh schema; preexisting unrecorded 007 objects block before DDL.

## Connection point for E1B (IMAP)

E1B adds per-mailbox IMAP settings with protected credentials and a sync worker
(outside normal web requests) that fetches messages read-only and calls
`Mail_Service_Import::import($clientId, $mailboxId, $raw, ['type' => 'imap',
'folder' => ..., 'uidvalidity' => ..., 'uid' => ...])`. A UIDVALIDITY change yields
new identities; the existing `mailbox_folder_uid` index supports incremental sync
state. `Zend_Mail_Storage_Imap`/`Zend_Mail_Protocol_Imap` are available in the
bundled library. Reconciling an earlier `.eml` import with the IMAP copy (e.g. via
`rawsha256`) is a decision for E1B.
