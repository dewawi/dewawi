# Database-backed administration (M2G)

Administration → System → Updates opens with the overall state (“N database
updates pending”, “up to date”, “approval required”, “review required”, …), the
open updates and the next action. Below phone/tablet width the update status comes
before the administration menu. Completed updates are summarized in a collapsed
list with completion times in the application's configured time zone (never a
guessed browser zone); technical identifiers, per-step routes, history/checksum
diagnostics and the schema-only baseline notice are in collapsed details. The
baseline notice is shown prominently only while the baseline is unregistered or
its registration is prepared. An approved terminal command, its copy button and
“Reload status” lead the page, only for the approving account in its browser
session (a tenant switch in that session keeps it).

The page separates three facts: the published application version
(`configs/version.php`), an unreleased development state in the installed catalog
(any transition ending above that version, e.g. 1.2.0 → 1.2.1 before its release, whose steps
carry an “Unreleased (1.2.1)” badge) and the database migration level (the baseline plus
every transition whose steps are all verified in the M1 history, with a partially
applied transition shown as “6 of 7 updates for 1.1.9”). A release number never
proves a schema state.

Update names come from the translation convention
`UPDATES_MIGRATION_<FILE DESCRIPTION>` (e.g. `001-mail-imap-sync.sql` →
`UPDATES_MIGRATION_MAIL_IMAP_SYNC`); without a translation the readable file
description is shown. The complete ordered plan is always prepared; there is no
selection of individual migrations or version limits.

The read-only overview already evaluates the browser/terminal route of the
complete pending plan with the same `suitability()` check that preparation and
execution apply, and shows it once with its reason. This evaluation creates no
state, job or maintenance; preparation and execution recheck it bindingly.

“Show SQL” (collapsed per pending, started or failed step, also during
maintenance) displays the original bytes of the validated catalog file with its
catalog ID and SHA-256, escaped in a read-only field with a copy button. It uses
the overview's installation-wide authorization, accepts no path and offers no
editing, upload or execution.

## Lifecycle and maintenance timing

Preparation, plan display, SQL preview, approval, the terminal command and the
wait for its start never pause the installation; ordinary requests, shops, APIs,
cron jobs and the mail worker keep running. Maintenance begins only with the
started execution and, after proven success, ends automatically:

| Phase | Installation | Request state |
| --- | --- | --- |
| Overview, “Prepare updates” | available | draft `prepared`, valid 30 minutes |
| Approval (browser) | available | `approved`, start window 10 minutes from the approval |
| Start: mark, drain, recheck | new requests paused; running ones awaited (browser ≤ 8 s, terminal ≤ 5 min) | `starting` |
| Accepted, M1 executing | paused | `running` |
| Completed and verified | available again (unless the SMTP conversion still needs maintenance) | `completed` |
| Busy start, refused start, never started | available | `approved` (retry within the window), `expired` or `cancelled` |
| Failed, interrupted, unclear after acceptance | paused, protected | `failed`, `interrupted`, `partial`, `manual_review` |

A paused installation answers like the file-based modes (see [HOSTING](HOSTING.md#maintenance-response)).

The start order is fixed: recheck the approval, operator, privileges and the exact
plan under the M1 named lock; insert the start marker (the `maintenance` row with
`job` and a drain deadline `until`, unique by primary key); take the exclusive
gate while participating requests and workers finish (repeated three-second lock
waits until the deadline); recheck identity, history, plan, preflight, approval
window, operator and the unchanged marker under the exclusive gate **and** the
M1 lock; write the durable acceptance bound to this marker; run M1; verify every
target against the history; store the result; end the own maintenance. The gate
connection stays separate and keeps its row lock across DDL implicit commits.

A start that ends before acceptance (busy gate, refusal, changed plan, expired
window, revoked operator) removes its own marker and executed nothing; the
approval stays usable within its window, so “Start in the browser now” or the
same terminal command can simply be repeated. If the process dies before
acceptance, the marker stops blocking at its drain deadline by itself (ordinary
requests check whether an `accepted:` record exists for it); the next start
removes it. The server ends a dead start's pending gate wait only at its
three-second lock timeout, and new requests queue behind it until then; a drain
starts no wait that would outlast its deadline. MariaDB 10.5 checks lock
timeouts about once per second, so there such a wait ends up to about a second
later (measured 3.0 s on 10.11.14, about 4 s on 10.5.29). Once accepted, the marker blocks until the execution is proven
complete: failures, interruptions and unclear states keep maintenance and need
review; nothing is retried automatically. A busy gate is never a database error
and never changes request evidence.

Maintenance ends automatically only when it was begun by an execution start and
every accepted execution is verified complete (also a remainder that completes
a cleanly stopped plan). Older maintenance (from an earlier version, the SMTP
conversion or a failure) is never released automatically; a new request may run
inside it and the operator then ends it with “Complete the check and release
normal operation”. Approved, never started requests block nothing: they expire,
or “Discard request without execution” cancels them without draining anything.
Once another execution has changed the migration history, an unstarted request
no longer matches its plan; it is shown as ended without execution and refused
at its start.

The drain only covers participating entry points (web requests, `index.php`
cron, `application/cli/*` and `tools/*` workers that call the gate). Direct SQL
clients, external integrations writing to the database and processes started
before the first setup created the state table do not participate; the operator
stops them for the execution, as confirmed with the approval.

Code and schema are not paused together: after a code update the new code runs
against the previous schema until the execution starts, as it did before the
preparation step could be reached. Functions that already need the new schema
can fail in that interval (for 1.2.0 for example SMTP sending, which reads the
columns added by `1.1.9-1.2.0/003` and `004`). Update the code, prepare, approve
and start in one go; where that interval must not occur, the operator blocks
access outside the application (web server) for the code update.

## Normal operation

1. An authenticated, active, undeleted administrator opens the page; it reads
   catalog/history automatically. GET and the CSRF-protected “Reload status” POST
   (offered only while a terminal run is approved or running) neither create
   tables, write approvals/history nor activate maintenance. Inspection is a
   snapshot, not full baseline verification or proof of historical backfills.
2. “Prepare updates” (“Prepare baseline registration” without a registered
   baseline) is a separate authenticated,
   CSRF-protected POST. It creates `dewawi_system_update` if needed under the
   existing named setup lock and stores a draft of the complete pending plan
   under the M1 named lock (read-only planning; the execution class is only
   loaded inside the drained gate). It activates no maintenance and waits for no
   running request. The separate step remains because the plan binds the
   installation identity created on first setup and the approval must refer to
   exactly this stored, displayed plan. No feature SQL or baseline registration
   occurs here.
   The table stores identity, exact plans, expiring session-bound approvals,
   operational references, acceptance and results, not a second schema history.
3. Without a registered baseline, M1 verifies the actual schema against the
   frozen 1.1.8 reference, including columns, indexes and constraints. Missing
   elements block registration. Registration certifies only the compatible schema,
   never execution or review of historical data transfers. The database-mode form
   does not ask for historical confirmations or references. Independent data
   reviews and their documentation retain their own scope; the baseline neither
   substitutes for them nor invalidates them. Baseline registration and feature
   execution of the complete feature plan require separate approvals.
   Administrator authority is installation-wide and reread from the user row at
   approval and before every M1 statement.
4. Review the concrete request and confirm that writers outside the application
   are stopped for the execution (application requests and workers are awaited
   and paused automatically at the start).
   The technical operator remains responsible for current backups and a working
   recovery procedure. Backup/restore references are optional, unverified notes
   in a collapsed form section. Missing, empty or whitespace-only references are
   persisted as JSON `null`, never as evidence or invented placeholder values.
   Supplied nonempty references retain their existing format/length validation.
   The CLI consumes exactly the same retained approval, including these optional
   values; older approvals with valid references remain usable without rewriting.
   New approvals store no `historical` or `historical_reference` claims, including
   when stale forms submit those retired fields. Existing saved approvals and
   historical attestations remain unchanged and readable; CLI execution consumes
   the original record without requiring those fields. They are not interpreted
   as part of the baseline's schema-verification result.
   Use the same updated code for web and CLI execution: older M2G CLI versions
   require historical attestations for baseline registration and cannot consume
   new baseline approvals without them. Older versions may also reject `null`
   backup/restore notes.
   No schema migration or rewriting of existing approvals is necessary.
5. Review the entire ordered plan. Main labels describe all included steps;
   collapsed diagnostics list their IDs, SQL checksums, application version,
   database identity and starting-history digest. One explicit approval binds the
   exact complete plan. Only a plan eligible in its entirety uses HTTP; otherwise
   the UI provides one approved command for the existing `tools/update-hosting.php`.
   All included original SQL files execute in M1 catalog/dependency order with the
   same named lock and M2G exclusive gate held throughout. Before every migration,
   M2G verifies the current catalog/version/history against the approved progress;
   M1 rechecks target objects immediately before DDL/DML and validates the complete
   registered history after each completed migration. It stops at the first error.
   Completion and maintenance release require verified M1 rows for **all** targets
   plus the durable request result. Baseline registration still executes alone.
   With no pending updates the page offers no preparation; a stale preparation
   request still creates no executable request and does not activate maintenance.
   Browser-eligible plans start with the approval (“Approve and execute the whole
   request”); terminal plans show the complete command right after approval.
   The only exception: stored SMTP passwords or eBay credentials that still need
   conversion (for example after an older backup was restored) let preparation
   activate maintenance without a plan, offered as “Activate maintenance for the
   credential conversion”.
6. **SMTP passwords (from migration 004).** Before maintenance ends (after an own
   verified execution, and in “Complete the check and release normal operation”)
   the steps that need no operator decision run inside it: plaintext passwords are
   converted (`DEEC_Mail_SmtpConversion::secure()`; without approvals, so only
   bindings of migration 003 stay usable) and sessions of earlier versions lose
   their SMTP secrets. The same step converts stored eBay credentials of earlier
   versions (`DEEC_Ebay_Credentials::secure()`, see
   [eBay credentials](../../docs/ebay-credentials.md#converting-values-of-earlier-versions)).
   The readiness checked afterwards (`DEEC_Mail_SmtpConversion::check()`) includes
   the eBay credentials: plaintext still awaiting conversion blocks (`ebay_conversion`,
   or `ebay_unavailable` without a usable key), values that the conversion keeps by
   design (`owner`: account without tenant, `inconsistent`, `too_long`) are attention
   items. A credential step that cannot run (key, lock, verification) is never
   reported as done: the readiness keeps blocking. A completed plan then ends
   maintenance only if the readiness has no blocking and no
   open attention items; otherwise maintenance stays active and the terminal
   reports “Maintenance stays active”. The page shows the summary first, then the
   release, then the accounts grouped by state and complete endpoint; the
   read-only commands (`smtp-credentials.php --mode=readiness|inventory
   --maintenance=<id>`) are secondary. “Complete the check and release normal
   operation” (the former cancel form, also used to end maintenance without
   execution) is offered when only the automatic steps are open, is refused while
   anything else blocks (`smtp_blocked`) and requires the explicit acceptance of
   exactly the shown open items (`smtp_acceptance`, digest-bound). Owner-only
   passwords are approved on the page (`/admin/updates/smtp`, operation
   `approve`), in maintenance or later in normal operation; removal of unneeded
   settings (`remove`) only during update maintenance (`maintenance_required`
   otherwise). Both need an installation operator with CSRF token and confirmation
   (in the shared mode also the update password) and run under the M1 lock while
   history and requests are settled; a selection binds the exact accounts shown
   (`selection_changed` otherwise). Outside maintenance the page lists only follow-ups
   of an update (blocking states and owner-only passwords awaiting approval); it is
   no permanent administration of SMTP or eBay accounts. Each release is retained as
   `smtp-release:<random>` (operator, time, digest, accepted items); accepted items
   need no new acceptance later. Schema state (M1 history) and data-conversion
   state (readiness) are shown and checked separately; neither implies the other.
   See the [first upgrade procedure](../../docs/mail-inbox.md#first-upgrade-to-120-with-stored-smtp-passwords).

Requests prepared since this version carry `maintenance: false` (the request
format of the execution-start flow) and a 30-minute draft validity in `expires`;
their approval holds the start window `until` (approval + 10 minutes). Older
executors compare `maintenance` with the maintenance row and refuse such a
request before any SQL; they never read a missing pause as permission. Requests
prepared by earlier versions keep their stored maintenance binding, tenant/session
context, ten-minute window and flow, including execution inside their
maintenance and its automatic end. Nothing is converted or rewritten, and a code
update never ends existing maintenance. Deploy web code and CLI together: older
web code treats any maintenance row as blocking and cannot age out an aborted
start marker.

New feature jobs carry explicit `scope=all` and `plan.m2g_scope=all` markers.
Approvals and acceptance bind the scope. The plan marker makes older M2G executors
reject a new full-plan request before SQL, instead of silently applying its first
migration. Jobs with neither marker retain their original single-step scope even
when their saved M1 pending list contains several migrations. Do not upgrade or
rewrite old jobs or their history. Deploy web, M2G adapter and M1 together.

Unrecorded target tables, columns **or indexes** block preparation and M1 execution
before the first statement of the affected migration. Existence never proves
successful execution. The development catalog includes 004 contact geocoding and
005 email suppression; see the full [inventory and reconciliation procedure](../../docs/sql-migration-reconciliation.md).

## Concurrency and interruption

The state table uses InnoDB. Every participating ordinary HTTP/cron/technical
entry takes a shared row lock on its own nonpersistent connection before
bootstrap. Only the execution start (and the SMTP data steps) takes an
exclusive row lock on that same gate; preparation and approval do not.
The gate connection is separate from the SQL connection: MySQL/MariaDB DDL
implicit commits do not release it. New requests are denied while maintenance
is set. The start repeats three-second lock waits until its drain deadline
(browser at most 8 seconds and never beyond the remaining PHP time minus the
25-second execution reserve; terminal at most five minutes, covering a mail
retrieval of up to 270 seconds); then it lifts its pause and reports `busy`.
Requests that wait for an external service keep their place in the gate, for
example the immediate AI check or reply suggestion of a message (up to about two
and a half minutes: up to 30 seconds waiting for a free slot, then at most 120
seconds): a browser start during one reports `busy`, the terminal start waits
for it. Retry the browser start a little later or use the terminal command.
Nothing is killed and nothing bypasses the gate. This cooperative fence cannot
stop direct SQL clients or old code/requests that started before the table
existed. Explicitly drain those and stop independent jobs/integrations before
starting, especially on first setup/deployment.

M1 retains its independent named database lock, immutable checksums, dependency
order and started/failed/completed history in `dewawi_schema_migration`. An
accepted request is durable before calling M1. SQL errors or termination leave
maintenance and retained state for inspection. Started/failed or invalid M1 rows
block further execution. A lost result never proves request success, even when
all M1 rows are completed.

If a full-plan process stops strictly between migrations, inspection validates the
exact starting history and completed contiguous prefix, including all row/file/
definition hashes, counters and timestamps. Only a clean proper prefix with no
unresolved history permits explicit preparation of a **new** remainder plan. That
plan excludes the completed rows and needs its own approval and new request ID.
The accepted old ID can never run again. Preparation retains a `continuation:ID`
evidence record in the existing M2G state table, binding the old prefix digest to
the newly prepared plan. This is approval evidence, not a second migration history:
its claims are checked against M1 on every use. Neither old results nor M1 rows
are rewritten. An expired or unapproved remainder cannot execute, and cancellation
cannot release the original maintenance until the remaining work completes.
No retry, SQL repair, skipping, completion marking or evidence deletion is
automatic. After a restore, reconcile state/history and actual
schema/data with backup records. Same-identity restores cannot be intrinsically
detected; do not clear records to bypass a conflict. Back up both metadata tables
with the database. A partially created state table also requires operator review.

## Hosting requirements and exceptional execution

The normal database user needs the privileges of the pending steps, derived per
statement as for the worker (see [README](README.md)): SELECT/INSERT/UPDATE for
the history, CREATE, ALTER, DROP, INDEX or DELETE as the steps require (the
complete current catalog needs SELECT, INSERT, UPDATE, CREATE, DROP and ALTER),
plus SELECT/INSERT/DELETE for the update state and CREATE while its table does
not exist yet. REFERENCES is not needed. Preparation and every start recheck them
against SHOW GRANTS: global grants and, per grantee, the one database grant MariaDB applies
(the exact, possibly escaped name before patterns; of several matching patterns
only what all of them grant). The update page and the terminal name missing
privileges. Grants of the account, of its active default roles and of PUBLIC add
up; table-only grants and roles that are not active are not recognized and are refused;
have the operator review appropriate database-scoped grants, never grant global
privileges merely to bypass a failure. Two simultaneous nonpersistent database
connections and InnoDB row/named locks are required. All writers must participate
in maintenance or be independently stopped. No new account, root or systemd is
required and no setup is performed against production by this implementation.

HTTP execution is deliberately limited to MariaDB 10.5.29+ in the 10.5 branch
and 10.11.14+ in the 10.11 branch, without Galera. It requires InnoDB as the default
engine, inspectable session limit/algorithm variables, at least 30 seconds of PHP
execution time (or no PHP limit), at most ten statements/128 KiB and at least 25
seconds remaining at execution (a start with less is refused with its own
message, code `time`; nothing is executed and the approval stays valid). The suitability check never queries a global
largest-table size. It examines all selected migrations and their aggregate SQL
size/statement count:

- Absent `CREATE TABLE` targets with ordinary InnoDB definitions may run
  regardless of unrelated table sizes. `LIKE`/`SELECT`, partitioning, `CHECK`,
  generated columns and unknown options require CLI execution.
- Such a new table may declare foreign keys in the form
  `CONSTRAINT name FOREIGN KEY (columns) REFERENCES table (columns)` with optional
  `ON DELETE`/`ON UPDATE` of `RESTRICT`, `NO ACTION`, `CASCADE` or `SET NULL`.
  Before approval (and again under the execution locks) each key is checked: the
  name is unused in the database and the plan; the referenced table is the new
  table itself, a table created earlier in the plan or an existing nonpartitioned
  InnoDB base table; corresponding columns (single or composite) are integers of
  the same type and sign; the referenced columns lead a plain index of the
  referenced table (no prefix or non-BTREE parts); `SET NULL` needs nullable,
  non-primary columns. A reference to a table created later in the plan, an
  unnamed constraint, `SET DEFAULT`, `MATCH`, other column types and every
  `ALTER TABLE … ADD CONSTRAINT`/`FOREIGN KEY` require CLI execution. Foreign key
  checks stay enabled; the engine verifies the definition again and refuses an
  inconsistent one without creating the table. Since the new table is empty, no
  rows are checked; in the measurements below the statement was neither slowed
  by the size of the referenced table nor delayed by locks held on it.
- `ALTER TABLE` statements that only add columns are eligible: one or several
  `ADD [COLUMN]` clauses, optionally positioned with `FIRST`/`AFTER`, with numeric,
  date/time, `char`/`varchar`/`text`/`mediumtext` types, optional
  `CHARACTER SET`/`COLLATE` known to the server, `NULL`/`NOT NULL` and a constant
  default. The target must be a nonpartitioned InnoDB base table in DYNAMIC, COMPACT
  or REDUNDANT row format without FULLTEXT/SPATIAL indexes, or a table created
  earlier in the same plan. Every column name and `AFTER` target is checked against
  the current (or simulated) column list. `innodb_instant_alter_column_allowed` must
  allow the addition (`add_drop_reorder` for positions, at least `add_last` for
  appended columns). Expressions, `AUTO_INCREMENT`, generated columns, keys, other
  clauses and `ALGORITHM`/`LOCK` options require CLI execution.
- HTTP sets `alter_algorithm=INSTANT` and verifies it before the acceptance: an
  operation the engine cannot perform instantly fails without changing the table
  (errors 1845/1846/4119) instead of falling back to a table copy or rebuild. An
  instant addition only changes metadata and takes constant time, so the former
  8 MiB limit for affected tables was removed for it (measurements below). See the
  [MariaDB INSTANT DDL documentation](https://mariadb.com/docs/server/server-usage/storage-engines/innodb/innodb-online-ddl/innodb-online-ddl-operations-with-the-instant-alter-algorithm)
  for engine restrictions; SQL timeouts alone do not establish DDL suitability.
- A hidden `FTS_DOC_ID` column left by a dropped FULLTEXT index prevents instant
  additions but is only visible with the PROCESS privilege. With PROCESS such a
  table uses the CLI; without it the browser attempt is refused by the engine,
  recorded as failed and blocks further steps like any failed migration (no copy,
  no change, no automatic retry). The DEWAWI catalog only replaces the FULLTEXT
  index of `mailmessage`, which keeps a visible one and therefore always uses the CLI.
- Index creation, other DDL, expressions, data conversions and all DML require
  CLI execution, even on small or empty tables. No performance estimate makes
  those generally safe for HTTP. Unknown server versions also use the CLI.

The same suitability check runs again under the execution locks. An approved
HTTP attempt that cannot reach durable acceptance (for example, insufficient
remaining PHP time) exposes the approved CLI alternative on the next status read;
it is never displayed as running or completed. Metadata and row
lock waits are limited to three seconds, SQL statements to five seconds and the
HTTP sequence to twenty seconds. Stricter existing SQL limits are preserved; PHP
limits are never raised. Server cancellation
is cooperative: these limits are not a guarantee that every storage-engine phase
can be interrupted immediately. DDL may partially commit, including on 10.5.
Failure or missing evidence always requires inspection. Real proxy/FPM/HTTP
limits and all writer entry points still need target-host acceptance.

For CLI execution, set the verified absolute PHP **CLI** interpreter path in the
private `configs/database.ini`, e.g. `systemUpdates.phpCliPath = "/usr/bin/php8.3"`.
The application does not assume that the web interpreter is a CLI executable.
No default executable or alternative configuration path is guessed. After explicit
approval it generates the complete shell-quoted command from that path, the
canonical installation root, its existing `configs/database.ini`, the active
application environment and the retained request ID. Configuration must contain
that environment and match the actual connection parameters and database mode.
Missing/contradictory prerequisites produce a specific message instead of a command.
No credentials appear in the command. The web process only constructs text; it
never starts a shell or accepts a command, configuration path or SQL from a form.

Connect by SSH as the technical operator, copy the displayed command and start
it within ten minutes of **approval** (requests prepared by earlier versions keep
ten minutes from their preparation). Status reads never extend the window. The
command prints that it waits for running requests and workers (up to five
minutes, never beyond the window); the installation is paused only from then on.
Execution rechecks the window immediately before acceptance. After durable
acceptance the controlled CLI sequence has a separate
one-hour deadline, with MariaDB SQL statement limits bounded by the remaining
runtime and any stricter existing limit. Each statement waits at most 120 seconds
for a metadata or row lock (the M1 bound); a statement that gives up made no change
and is recorded as failed with `lock_wait_timeout` for manual review. MySQL retains the existing supervised
CLI route and checks the deadline between statements; its DDL cannot be bounded
by MariaDB-specific statement limits.
It continues across the end of the start window without reauthorizing the job.
The plan, administrator, maintenance, identity and M1 gates still apply before
every statement. The one-hour budget covers the entire plan. A new remainder
after a clean interruption requires its own preparation and approval.
Expired, cancelled, accepted or changed requests cannot be started again.

After CLI completion, use “Reload status” in the original browser.
The latest request and verified completed/total counts are retained across
expiry, session changes and CLI execution. During a running CLI the page reloads
read-only status every five seconds; the reload never starts SQL. States include:
prepared, approved, starting (waiting for running requests), running, completed,
failed, interrupted, expired, cancelled or manual review, clean partial stop and
remainder prepared. Running requires the
saved execution connection to own the M1 named lock. Legacy acceptance records
without that connection cannot prove
liveness. Completion requires both the durable completed result and validated M1
history matching every selected file/definition, predecessor digest and start time.
A completed history row without a result, a result without matching history or a
lost connection never produces a success message. Status reads perform no writes
or recovery. Failed/interrupted/ambiguous jobs block preparation and cancellation;
no automatic replay, skipping or completion marking exists. A browser disconnect
alone does not cancel accepted HTTP work (`ignore_user_abort`); re-read its actual
records. Stop for technical inspection when evidence is missing.

The existing `tools/update-hosting.php --command=execute` entry consumes that persisted database approval, independently checks the saved
administrator and uses the same maintenance gate and M1 history. No new command,
SQL upload or arbitrary command/SQL from the browser is accepted. The CLI is an
exceptional alternative, not a prerequisite for short web updates. The original
`tools/migrate.php` remains available for separately reviewed emergency work;
it does not bypass active database maintenance.

## Error categories and terminal messages

Browser refusals and `tools/update-hosting.php` use the same stable categories
(`DewawiDatabaseUpdates::code()`). The CLI prints one line on standard error,
`Database update stopped [<category>]: <explanation>`, and keeps exit code 1 for
every refusal and 0 only for verified success (“Database update completed and
verified against the migration history; maintenance ended.”, or “… Maintenance
stays active: …” while the credential conversion or an explicit release is still
required). Categories raised
before durable acceptance add “This run executed no migration.”

| Category | Meaning | Next step |
| --- | --- | --- |
| `busy` | Running requests, cron jobs or a worker (e.g. mail retrieval) did not finish within the start's drain deadline, another start is draining, or the M1 named lock is taken. Nothing executed; the start lifted its pause again. | Retry within the approval's window (“Start in the browser now” or the same command); never kill other processes blindly. |
| `rights` | The database account lacks privileges the plan or the update state needs; the page and the terminal name them. | Have the operator grant the named privileges on this database. |
| `authentication` | The approving account is no longer an active administrator. | Approve again with an authorized account. |
| `confirmation` | Unknown, foreign-session, already completed or cancelled request. | Reload the page. |
| `expired` | The draft (30 minutes) or the approval's ten-minute start window passed before acceptance. Nothing executed. | Prepare again. |
| `evidence` | Approval or write-pause confirmation missing or invalid. | Approve in the browser. |
| `plan_changed` | Catalog, version, identity or history changed since approval. | Prepare a new plan. |
| `ambiguous` | Target objects of an unrecorded migration exist. | Reconciliation review; nothing is registered automatically. |
| `integrity` | Catalog, checksums or history fail validation. | Inspect the unchanged original files and history. |
| `manual_review` | Failed, interrupted or unverifiable execution. Maintenance stays active. | Do not rerun; inspect schema, history and request records. |
| `verification` | Any other failure. Success is never assumed. | Technical inspection. |
| `smtp_blocked` | The automatic conversion of SMTP passwords or eBay credentials, or the session cleanup, could not run (key missing or unusable, a session file locked or unwritable, a parallel conversion). Maintenance stays active. | Fix the named cause (restore the key from the backup, check the session file), then release again. |
| `smtp_acceptance` | Open SMTP attention items were not accepted, or changed since the page was loaded. | Reload, review and accept explicitly. |
| `maintenance_required`, `maintenance_mismatch` | A data step (SMTP conversion, removal of SMTP settings) was started without the active maintenance of this installation. | Use the commands shown on the update page. |
| `selection_changed`, `selection_invalid` | The SMTP accounts selected for approval or removal changed since the page was shown, or nothing was selected. Nothing changed. | Reload and select again. |
| `key_unavailable`, `schema_missing` | SMTP approval without the key file, or before migration 004. Nothing changed. | Restore the key from the backup, or run the pending update first. |

There are no automatic retries. A `busy` refusal leaves the approval unused and
can be retried within its start window; any refusal before acceptance also lifts
the pause the start had begun.

## Backup scope

Before approving, the operator should hold a consistent backup of:

- the complete database, including `dewawi_schema_migration` and `dewawi_system_update`
  (the update evidence of this mode);
- the installation's own files under `configs/`, as far as present: `database.ini`,
  `mail.ini`, the website settings `site.ini`, `magento.ini`, `albis.env` and the
  update storage selection `update-storage.json`/`update-storage.ready.json`;
- `configs/mail-credentials.key` — without it stored mailbox, SMTP and eBay passwords
  cannot be decrypted;
- file storage under `files/` (including `files/mail`, the document library `files/library`,
  documents and attachments; not the temporary `files/import`), the public `media/`
  and the own website themes under `templates/`. After a restore into another folder,
  repeat the [library protection check](../../docs/documents.md#file-storage-fileslibrary);
- in the hosting and worker modes also their update state directory (approvals,
  evidence, results), which lies outside the installation.

`cache/`, `logs/` and `session/` are regenerated and need no backup.

Restore database and files from the same point in time and never edit the
migration history by hand. The application neither takes nor verifies backups;
the optional backup/restore references remain unverified notes.

## Supported database versions and browser suitability

The general database support stated in the release notes (MariaDB 10.5, 10.6,
10.11, 11.4) is independent of browser execution. Browser (HTTP) execution is
additionally limited to the verified MariaDB 10.5.29+/10.11.14+ branches and to
short plans as described above; every other supported server runs the same plan
through the approved terminal command.

The route is determined for the whole plan; a terminal route names its reason
and the first step that needs it. Eligibility of the actual catalog
(`1.1.8-1.1.9/001`–`007`, `1.1.9-1.2.0/001`–`038`), each step alone, before and
after new tables with foreign keys became eligible:

| Steps | Before | Now |
| --- | --- | --- |
| 1.1.8-1.1.9/002, 003; 1.1.9-1.2.0/003, 004, 005, 008, 010, 017, 025, 026, 029, 030 | browser | browser |
| 1.1.8-1.1.9/007; 1.1.9-1.2.0/014, 018, 019, 022, 023, 027, 028, 031, 033, 037 | terminal | browser |
| 1.1.8-1.1.9/005; 1.1.9-1.2.0/007, 024, 036 | terminal | terminal (data) |
| 1.1.8-1.1.9/004, 006; 1.1.9-1.2.0/001, 002, 006, 009, 011, 012, 013, 016, 020, 021, 034, 035 | terminal | terminal (indexes or foreign keys on existing tables, FULLTEXT, `RENAME TABLE`) |
| 1.1.8-1.1.9/001; 1.1.9-1.2.0/015, 032, 038 | terminal | terminal (`MODIFY`, `DROP COLUMN`, other `ALTER` forms) |

A new plan covers all pending steps of the catalog, so the browser route needs
every one of them to be eligible; the individual eligibility above also applies
to saved single-step jobs. With the catalog through 038, every plan uses the
terminal, including the complete
upgrade: plans from step 032 or earlier because of steps such as 020, 024 or 032 (`MODIFY COLUMN`, new indexes on
existing tables and an `UPDATE`), later plans because 034 adds a foreign key to the
existing table `maildraftfile`, 035 renames the document tables, copies data
and changes their foreign keys, and 036 fills the new operator mark of `user`
from `admin` (`UPDATE`), and 038 drops that column again (`DROP COLUMN`). The new
tables of 032, 033 and 037 with their foreign keys (self-references, composite keys,
references to tables of 031 and 032, to `page`, `client` and within 037) are
themselves eligible, so a saved single-step job of 037 still runs in the browser.

### Operator of the installation after 038

036 copied the administrator flag into `user.operator`; 038 drops that column and
adds `user.systemoperator`, empty for every account, in one statement. The code
never reads `user.operator`. Until 038 has run, active administrators keep the
update page as in 1.1.9 and nobody has the other operator functions. After 038 the
approving account still finishes the job it approved (only while no operator is
designated), but normal operation is not released: the maintenance row stays,
marked as waiting for an operator (`operator_required`; the terminal command says
so). From 038 on the update page opens for designated operators only, so until the
designation administrators are refused there and every other page answers with
maintenance. This holds whichever path ran 038 (browser, terminal, worker or
`tools/migrate.php`): while the history records 038 as completed and no active
operator exists, every request except the update page, cron and the protected
technical tools (`tools/migrate.php` included, not `tools/update-hosting.php`) are
refused as maintenance. The check reads the migration history: a database without
it, or whose schema was imported by hand without recording 038, is not held in
maintenance, but its administrators still get no operator rights until one is
designated. The server operator then designates at least one active administrator with
`php tools/designate-operator.php --user=<id>` in the installation directory, or without a terminal with the
database statement in [operators](../../docs/operators.md). The command passes the maintenance gate like an ordinary
request but runs during this one maintenance (any other refuses it) and does not end it. The next request finds
the designated operator and ends this maintenance by itself; no login is needed,
which maintenance would refuse anyway. If stored SMTP passwords still need an
explicit release, maintenance is not marked: designate the account of the
approving administrator too, whose open session can then release it on the update
page.

Verified with MariaDB 10.11.14 (distribution build) and the official 10.5.29
binary build, with identical results: instant additions of several positioned
columns took 0.02–0.05 s on tables of 2, 125 and 497 MiB; index creation in the
same statement, `ROW_FORMAT=COMPRESSED`, visible or hidden FULLTEXT columns,
system versioning, `AUTO_INCREMENT`, stored generated columns and MyISAM were
refused within about 0.02 s without a change; `add_last` refused positions and
`never` every addition; a held metadata lock ended the statement after the
three-second wait (error 1205). System-versioned tables also refuse the addition
on the terminal while `system_versioning_alter_history` is `ERROR` (the default);
that remains an operator decision.

New tables with single and composite foreign keys took 0.03–0.08 s with
`foreign_key_checks=1` and `alter_algorithm=INSTANT`, also when referencing a
403 MiB table and while other sessions held open read or write transactions,
`LOCK TABLES … WRITE` or `FLUSH TABLES … WITH READ LOCK` on the referenced table.
The engine refused, without leaving a table or file behind, different integer
types or signs, referenced columns without a leading index, missing columns or
tables, MyISAM and partitioned referenced tables, duplicate constraint names and
`SET NULL` on `NOT NULL` columns. It accepted, and DEWAWI therefore keeps on the
terminal, `SET DEFAULT` and a MyISAM table whose foreign key is silently ignored.
Before the statement runs, DEWAWI refuses these cases itself
(`tests/admin/update-database-references.py`).

Other patch levels, 10.6, 11.4 and later are unverified for the browser route;
from 11.5 `alter_algorithm` no longer exists, which is one reason those versions
stay on the terminal.

## Existing M2E/M2F and worker installations

An existing statePath, M2F locator/ready pin or queuePath retains the old mode.
An explicit `systemUpdates.mode = shared` or `worker` still selects that mode.
An uninitialized GoBD provider alone no longer selects shared mode. Its derived
existing update directory is a conflict requiring review before database setup.
The old paths, identities, evidence and in-progress jobs are never imported,
overwritten, ignored to start fresh, or deleted. Missing/corrupt pins still fail
closed. A deliberate `mode = database` with legacy bindings is also blocked.
Database state and a legacy mode cannot coexist for execution. There is no
automatic conversion/mode switch. Have the operator resolve existing jobs and
design a reviewed transition; changing paths/settings is not recovery.

Legacy hosting keeps password/file-evidence checks. The separate worker keeps
its root-controlled release, account isolation and backup/global-write-fence checks.
Their technical UI is collapsed, and the normal button opens those existing
controls. These optional installation choices do not configure the new default.

Runtime setup creates only the existing M2G infrastructure table after explicit
preparation. Feature DDL/DML remains in the immutable M1 catalog and requires its
own approval. No SQL migration executes on GET or the read-only check POST.

## Authorization compatibility

`DEEC_SystemOperator::allowed()` verifies the authenticated account ID, `admin=1`,
`operator=1` (missing or NULL before migration 1.2.0/036: every administrator),
active and undeleted flags. The account is loaded again from the database at
execution and before each SQL statement; UI approval additionally requires exact
CSRF, session and user binding (requests of earlier versions also keep their
selected-tenant binding). The selected tenant does not matter for new requests:
update authority is installation-wide, a tenant switch in the same session keeps
the request, another user, session or a new login never inherits it, and a
revoked, deactivated or deleted operator is refused before acceptance and
before every statement, in the browser and in the terminal. A tenant's module permissions or
parent-child selection alone never confer update authority. Parent-child data
sharing and feature entitlements do not alter the update gate.

Migration 1.2.0/036 separates the installation operator (`user.operator`) from the
tenant administrator (`admin`, which keeps the ordinary administration of its own
tenant and its children). It copies `admin` into `operator`, so every existing
administrator keeps update authority; operators who should only administer their
tenant are set to 0 afterwards ([operators](../../docs/operators.md)). Menus,
ACL/controller, HTTP approval and the CLI statement guards apply the same rule.
