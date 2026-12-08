# Invoice email and attachment CSRF regression — 2026-12-08

Development for 1.1.9; application version remains 1.1.8. All verification used
synthetic fixtures, temporary files and disposable databases or local SMTP sinks.
No installation database, production document, live session or suppression record
was inspected or changed.

## Findings and correction

The attachment iframe in both `partials/email-messages.phtml` and
`partials/downloads.phtml` loads `contacts/attachment/upload` with GET. The CSRF
plugin rejected that route with HTTP 405 before the controller could authorize
the document. The error controller then incorrectly rendered the session/tenant
CSRF message for 405 as well as 403. The regression test failed with
`Authorized attachment GET rejected by CSRF routing` before the correction.

Only the exact `contacts/attachment/upload` form route now permits GET/HEAD.
The controller still requires authorized access to the parent document and exits
before upload processing on GET. POST still requires the existing CSRF token;
upload validation, document permissions and tenant checks are unchanged. HTTP
405 now has a separate translated method error in HTML and JSON.

A separate reproducible sending defect occurs when a subject contains leading
or trailing whitespace. `DEEC_Email::prepareMessageData()` persisted that value
unchanged, while PHPMailer 7.4.1 trims it in `preSend()`. The strict comparison in
`DEEC_Emailsuppression::dispatch()` then rejected it before SMTP. The new real
transport case `invoice-subject-whitespace` failed before the correction with
`Email content does not match its stored context` and
`MESSAGES_EMAIL_BLOCKED_CONTEXT`.

Message preparation now trims the subject before saving a new message, matching
PHPMailer. The strict persisted subject/body and recipient checks remain active.
Historical message rows are not rewritten; an explicit history send creates its
usual new message through preparation. No transport or service layer was added.

The existing email helper already classifies invoices and payment reminders as
`transaction` after `DEEC_Permission::getObjectContext(..., 'send')` succeeds.
Fixtures exercise this helper and real message persistence with TO/CC/BCC,
separate sender/storage tenants and manually advertising-suppressed recipients.
They verify purpose, senderclientid, clientid, document context, subject/body,
actual envelope and accepted status. No purpose or authorization bypass was
needed. Invalid, deleted, missing and foreign documents remain rejected.

Technical suppression lookup/schema/lock/snapshot failures now have a separate
user-facing message from an actual advertising block or invalid message context.
Protection logs contain the message ID, a fixed failure stage (for example
`subject_mismatch`, `body_mismatch`, `envelope_mismatch`, `message_context`,
`suppression_schema`) and exception class. Raw exception text is omitted because
database errors can contain private values. Preparation exceptions are also
logged without their contents. New translations are available to browser code
through the existing Messages helper.

## Executed verification

PHP CLI and Apache used PHP 8.3.6. PHP 8.2 is not installed and was not tested.
Every command below completed successfully after the fixes.

| Command | Result |
| --- | --- |
| `php8.3 -l` on all 11 changed PHP files | All syntax checks passed |
| `php8.3 tests/security/csrf.php` | 304 checks |
| `python3 -B tests/security/csrf-http.py` | 138 checks, including HTML/JSON 403 versus 405 |
| `python3 tests/security/csrf-browser.py` | 42 checks each for settings, edit and denied fixtures |
| `php8.3 tests/security/attachments.php` | 293 attachment checks plus 364 included quote email checks |
| `python3 -B tests/security/attachment-http.py` | Apache and Chromium passed: both real invoice partials' iframes at 320/1024 px; GET without file mutation; valid multipart CSRF; missing/invalid CSRF; permissions, foreign tenants, existing files, traversal and symlinks |
| `python3 -B tests/security/email-suppression.py` | 99 cases; included Chromium suppression UI at 320/1024 px |
| `python3 -B tests/security/mail-transport.py` | 67 cases with actual PHPMailer, disposable MariaDB and non-relaying SMTP/TLS sinks |
| `python3 -B tests/security/email-message-status-db.py` | 31 real-schema checks |
| `php8.3 tests/security/smtp-routing.php` | 15 checks |
| `php8.3 tests/security/mailer-mime.php` | 26 checks |
| `php tests/security/permissions.php` | 453 checks |
| `python3 -B tests/security/tenant-access-http.py` | 168 Apache checks, root and subdirectory installations |
| `php8.3 tests/security/email-history.php` | 233 checks |
| `php8.3 tests/security/document-edits.php` | 7,422 checks |
| `php8.3 tests/documents/document-review-test.php` | 80 isolated PDF checks |
| `python3 -B tests/admin/update-worker.py --configuration-only` | 22 configuration and 152 error-handling cases, using its disposable database wrapper |
| `git diff --check` | Passed |

The transport suite covers valid transactions, marketing suppression on TO/CC/BCC,
shared transactions, forbidden shared marketing, IDNA, altered envelopes,
subject/body mismatches, stale contexts, TLS/authentication and byte-identical
PDF attachments. A blocked content attempt followed by an explicit valid attempt
produces exactly one SMTP connection/message; blocked cases never reach SMTP.
Existing suppression tests also cover blocked retries and concurrent suppression
changes. New keys are checked in both German and English browser catalogs.

Initial socket tests were prevented by the sandbox and were rerun successfully
with local socket access. The error-handling runner requires the existing
`--configuration-only` disposable database wrapper; it was executed through that
wrapper. No failed check remains in the final runs.

## Incident evidence and follow-up

The subject preparation defect is proven with synthetic data. It is not yet
proven to be the cause of the reported failure for production invoice 59663.
The original generic message alone cannot establish that cause or an advertising
suppression. Correlation with the original protection log's message ID and
failure reason/time is still needed; a future authorized reproduction can use
the new fixed diagnostic stages. No production log access occurred in this task.

No SQL/schema change or data repair is required by the reproduced defects.
No suppression was removed, no historical values were recalculated, and no
automatic resend was introduced. Deployment and any production verification
remain separate authorized actions. No deployment, version bump, tag or push
was performed.
