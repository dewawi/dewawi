# M2G verification and operating boundaries

## Operator designation command (1.2.2): 2026-12-21

`update-operator-tool.py` (`update-worker.py --operator-tool-only`) installs 1.1.9 with
its own installer, updates it with the code under test and runs
`tools/designate-operator.php` in the operator wait of 038: before 038 it refuses; the
listing shows only active administrators of existing tenants; malformed, repeated or
unknown arguments, inactive, deleted and non-administrator accounts, administrators of
a deleted or missing tenant and unknown numbers are refused alike without a change;
without a terminal only `--confirm` confirms, in a terminal (pty) only `yes`. Another
maintenance and a held update gate (bounded lock wait) refuse it with `Maintenance
unavailable`; a wrong database password gives the fixed message without account,
password or path. Over Apache the command answers 403 with the shipped `.htaccess` and
404 without any body when `.htaccess` is ignored (`register_argc_argv` on), without a
change. The designation changes only `systemoperator` and `modified` (tenant time zone)
of the named account, logs it, keeps the maintenance until the next request ends it,
answers a repetition with exit 4 and later designates a second operator in normal
operation. An administrator whose user name, name and tenant name carry a carriage return,
escape sequences and bidirectional controls is listed, asked for and designated with
those characters shown as `?` and the account number named alone in the prompt.

## Patch releases without SQL (U6): 2026-12-21

`update-patch.py` (also `update-worker.py --patch-only`) labels the code one and
two patch versions above the newest release snapshot. Like a patch package it uses
only the published catalog up to that release and the release tag's installation
sources; transitions already added for the next version are left out. Once a release
adds its snapshot, its transition becomes the published one; the case of the previous
release expects the operator designation only if that transition contains 038, otherwise
the installation's operator approves the update (in the browser where eligible) and the
set of operators stays unchanged (adapted with release 1.2.1). A 1.1.9 database installed by
the 1.1.9 installer runs the complete 1.2.0 transition once through approval and
terminal, waits for the operator designation of 038 and is then current; the
repeated command runs nothing. The next patch label then shows the database as
current in DE/EN, offers no step, writes no update state, pauses nothing and needs
no designation, also for an account with only SELECT/INSERT/UPDATE/DELETE. An
independent maintenance stays with an existing operator, the operator wait ends.
A fresh installation of the patch registers the matching 1.2.0 snapshot with the
installing account as operator.

## Execution-start maintenance (U2): 2026-12-14

Preparation, approval and the terminal command no longer pause the installation;
the started execution marks maintenance, drains participating requests on the
exclusive gate, rechecks and accepts. `update-database-start.py` covers the new
request format (`maintenance` false), 30-minute draft and 10-minute approval
window, unextended status reads, tenant switch, foreign session/user, revoked
operator, the previous adapter rejecting a new request before SQL, expired
approval, discard, foreign and stale start markers, busy retry, abort during the
drain and after acceptance before the first SQL, an unstarted request made
obsolete by another execution, and a legacy request prepared by the old adapter
that keeps its maintenance across the code update. The existing M2G, UI and shop
cases now assert that preparation and approval leave ordinary writes available.

The full mail catalog (007, 1.2.0/001–005) in the disposable fixture stayed
available through overview, preparation and approval; maintenance lasted 2.1 s
of a 2.2 s CLI run. Ordinary requests arriving during it waited at the gate
(at most 2.1 s, limit 3 s) instead of failing. A scratch copy of a pre-007
database showed 1.8 s maintenance for the same plan.

## Retained completed requests after later migrations: 2026-12-06

`executionProgress()` previously reconstructed starting history by removing the
saved pending list from all known current rows. A baseline plan contains only
`baseline/1.1.8` in that list, so a later completed 001 incorrectly entered its
starting-history digest. The retained baseline then became `manual_review` and
blocked the next preparation. The fix selects only catalog predecessors of the
first originally pending step. The independent validation of the entire current
history, approved starting digest, completed targets and timestamps is retained.

The regression now registers the baseline through M2G and retains its actual job,
approval, acceptance and result, executes a legacy single-step 001, then approves
and executes 002–005 as one complete plan. All three requests remain completed;
original baseline/001 history and retained request evidence remain byte-identical.
The earlier fixture seeded only M1 baseline history, without a retained M2G
baseline request, which concealed this defect. The new assertion reproduced the
failure against the unchanged Inspector before the fix.

Additional negative cases corrupt later 005 history and remove the later 002
predecessor in the disposable fixture. All retained requests then require manual
review and preparation is rejected. Exact fixture history is restored afterwards.
Existing checksum/definition, invalid history/dependency, SQL failure, clean
prefix/remainder and mid-migration termination tests remain in the M1/M2G suites.
No execution, approval, locking, maintenance, permissions or recovery gate changed.

The new negative fixture initially tried to obtain a preparation form after the
UI had correctly hidden it for corrupt history. It now uses the retained valid
CSRF token for a direct POST and verifies the server's 409 response as well.

| Validation for this correction | Result |
| --- | --- |
| `python3 -B tests/admin/update-database.py`, MariaDB 10.5.29 and 10.11.14 | Passed, 1193 M2G checks on each version, including HTTP/CLI, real interruption and DE/EN Chromium |
| `python3 -B tests/install/migrations.py`, MariaDB 10.5.29 and 10.11.14 | Passed, 361 M1 checks on each version |
| Changed Inspector PHP syntax and regression Python syntax | Passed |
| Diff whitespace and protected SQL/schema/version files | Passed, unchanged |

No migration, registry, frozen baseline, schema or version file changed. No
existing installation history or request evidence requires rewriting or resetting;
installing the code correction is sufficient for a valid retained request to be
recognized again. Persisted plan and approval formats are unchanged. Genuine
conflicts still require the existing separate review.
No production SQL, push or deployment was performed.


## Complete approved M2G plans: 2026-12-06

New feature requests bind the complete ordered M1 pending plan, application
version, SQL/definition checksums, database identity and starting history. One
approval and one generated supervised command execute the actual 001–005 catalog
through the existing M1 runner. Only a plan eligible in its entirety may run over
HTTP; aggregate SQL/time limits remain enforced. Baseline registration remains a
separate schema-only approval, with optional backup/restore notes and mandatory
writer exclusion. No migration SQL, registry, frozen baseline, version or schema
was changed. The operating contract is [DATABASE.md](../../tools/updates/DATABASE.md).

M1 validates history after each completed step; M2G rechecks the approved plan
and prefix before each next migration and verifies every target before recording
success and releasing maintenance. The UI shows the ordered plan, verified
completed/total counts and individual states. During a running request it reloads
read-only status every five seconds. This never starts SQL or updates state.

Saved single-step requests retain their original scope even when their pending
list contains several files. New full-plan scope is explicitly bound in the job,
approval and acceptance. The `plan.m2g_scope` marker also makes the earlier CLI
reject new full-plan requests before any migration SQL instead of executing only
the first file. A deployment must update web, M2G adapter and M1 together.

A deterministic test-only pause in the copied disposable runner verifies clean
interruption after the first completed migration. Its original ID cannot replay,
and maintenance cannot be cancelled. Preparation validates the exact completed
prefix and retains a bound `continuation:ID` record in the existing M2G store,
without rewriting results or M1 history. Only a new, unexpired, explicitly
approved remainder executes the remaining migration. Started/failed SQL remains
blocked for manual inspection; a late target conflict also prevents continuation.
No automatic recovery or history repair was introduced.

The expanded M2G suite covers the actual catalog with one approval/CLI command,
baseline plus already-completed 001, no pending work, old-CLI refusal and legacy
single-step completion, changed scope/order/catalog/checksums, unrecorded target
objects, multi-step HTTP, DDL/DML failure, forged completion, clean interruption,
expired/unapproved remainder, concurrency, a database binding changed while a statement
waits (the run stops before the next statement) and the existing mid-DDL termination,
rights, CSRF, tenant/session, approval, maintenance and history regressions. Native
Chromium checks DE/EN at 1280, 390 and 320 pixels. An additional browser runs during
a paused CLI and waits for the actual automatic refresh; byte-identical M2G state
and unchanged M1 rows prove that refreshing does not write or start the next step.
The step-by-step walk of the actual catalog also prepares the migrations after the newest
release snapshot as one plan over that release: the plan takes the route the page names (the
browser only if every step is eligible and the plan is not too large) and gives the schema of
the walk. Without development migrations this part is skipped and the output says so.

Validation uses disposable MariaDB 10.5.29 and 10.11.14, PHP 8.3.6 and Chromium 158,
with synthetic data only.

| Command/check | Result |
| --- | --- |
| `python3 -B tests/admin/update-database.py`, MariaDB 10.5.29 and 10.11.14 | Passed, 1174 M2G checks on each version |
| `python3 -B tests/install/migrations.py`, MariaDB 10.5.29 and 10.11.14 | Passed, 361 M1 checks on each version |
| `python3 -B tests/admin/update-worker.py` | Passed, 867 M2B/M2C/M2D + 33 M2F storage + 701 M2E + 100 M2F integration checks |
| `python3 -B tests/admin/update-worker.py --hosting-only` | Passed, 33 M2F storage + 701 M2E + 100 M2F integration checks |
| `php tests/security/system-updates.php` | Passed, 130 checks |
| `php tests/security/admin-access.php` | Passed, 68 checks |
| `php tests/security/bootstrap-auth.php` | Passed, 29 checks |
| `php tests/security/permissions.php` | Passed, 453 checks |
| `php tests/translations/runtime.php` | Passed, 157 checks |
| Seven changed PHP/PHTML syntax checks; three Python files parsed; DE/EN key parity; whitespace | Passed |

Runtime changes are limited to `tools/migrations/Inspector.php`,
`tools/migrations/Migrator.php`, `tools/updates/Database.php`, the existing admin
`updates/database.phtml` and `summary.phtml` views, `js/admin-updates.js` and the
DE/EN admin update dictionaries. The new `update-database-plan.py` cases use the
existing `update-database.py` harness; `update-baseline.py` retains the legacy
worker coverage. The operating guide and AGENTS approval wording now describe
plan approval while preserving separate baseline and legacy gates.

The legacy worker suite initially found an obsolete baseline-label expectation
from the earlier schema-only change. Only that assertion was corrected to the
existing schema-verified wording; worker evidence requirements were not changed.
A first parallel M1 bootstrap failed before tests and succeeded on rerun. A
parallel M2G Chromium process exceeded its 30-second test timeout; browser suites
were then run sequentially. These attempts are not counted as passing runs.

Actual host proxy/FPM limits, clipboard policy, independently running writers
and genuine OS multi-user worker isolation still require target-host acceptance;
the worker fixture emulates ownership. DDL may partially commit. Failed/ambiguous
execution retains maintenance and needs separately reviewed schema/data recovery.
The CLI's existing one-hour execution budget applies to the entire plan. No SQL
migration, metadata reset or manual database initialization is required for this
code change. Backup/recovery responsibility remains with the technical operator.
No production SQL, push or deployment was performed.


## Schema-only M2G baseline registration: 2026-12-06

M2G no longer requires a historical checkbox or historical free-text reference.
The UI removes both controls (including the former hidden feature-update fields)
and visibly explains before and after registration that only the schema accepted
against the frozen 1.1.8 reference is registered. It neither checks nor performs
historical data transfers. Existing independent reviews and documentation retain
their separate meaning. Earlier sections below record the previous requirements
and their historical test results; current operation is documented in
[DATABASE.md](../../tools/updates/DATABASE.md).

The exact M1 verifier, schema fingerprint, named locks, approved-plan comparison
and baseline/history writer are unchanged. M2G still requires explicit approval,
confirmed writer exclusion, active administrator rights, CSRF, session/context
binding, maintenance and an unchanged plan. New approvals omit `historical` and
`historical_reference`, even when stale forms submit them. Existing saved legacy
attestations remain readable and unchanged; CLI execution consumes the original
approval without requiring those fields. No historical success claim is inferred
from their absence or added to new approvals. No existing history is rewritten.

The expanded M2G suite registers the complete baseline schema fixture over HTTP and
CLI with no historical fields or backup notes. It rejects missing/false approval
and writer confirmation, incompatible schema before preparation and again before
HTTP/CLI execution, and a changed but still compatible schema fingerprint. It
also tests stale form fields, an old saved approval with an independent reference,
byte-identical retained approval/history after CLI and read-only status checks,
and the existing failure/interruption/replay/concurrency cases. DE/EN Chromium
runs actual initial baseline registration as well as feature execution and CLI
approval/copy at 1280, 390 and 320 pixels. It checks the visible schema-only notice,
absence of both retired inputs and absence of historical flags in saved approvals.
Baseline screenshots are saved as `/tmp/dewawi-schema-baseline-<locale>-<width>.png`.

Actual validation uses disposable MariaDB 10.11.14, PHP 8.3 and local Chromium
with synthetic users/data only. `python3 -B tests/admin/update-database.py` passed
970 M2G checks, and `python3 -B tests/install/migrations.py` passed 361 M1 checks. The administrator/ACL,
bootstrap/tenant, permissions and translation suites passed 130, 68, 29, 453 and
157 checks respectively. All five changed PHP/PHTML files passed syntax checks;
Python parsing, DE/EN key parity and diff whitespace checks passed. Other database
versions and the legacy worker/shared suites were not rerun for this change;
their separate historical evidence requirements remain unchanged.

Deploy web and CLI from the same updated revision: an older M2G CLI still requires
historical attestations for baseline registration and rejects new baseline
approvals without them. There is no SQL migration, version change, frozen-reference
change, catalog/checksum change, history initialization or data-rewriting step.
Independent historical documentation is retained. No production database was
accessed, and no push or deployment was performed.


## Optional backup/restore references: 2026-12-06

Backup and restore references are no longer approval prerequisites in database
mode. The normal dialog keeps them optional in a closed details section and shows
an explicit warning assigning backup/recovery responsibility to the technical
operator, including after approval for a CLI run. The current behavior is defined
in [DATABASE.md](../../tools/updates/DATABASE.md); the earlier reports below retain
their historical requirements and results.

Missing keys, empty strings and whitespace-only notes are stored as JSON `null`
and convey no backup/restore evidence. Supplied nonempty references retain their
format/length validation and exact contents. The existing CLI consumes the same
immutable approval and does not replace empty notes. Historical registration
still requires its own confirmation and independent reference; populated backup
notes cannot substitute for either. All other required POST fields, authorization,
CSRF/context/plan binding, maintenance, locks, SQL checksums, M1 history, ordering
and failure/replay gates remain active.

The expanded suite defaults to empty references for its existing HTTP/CLI,
interruption, SQL failure and durable-status regressions. Additional cases cover
baseline registration with entirely omitted fields over HTTP and empty fields
over CLI, individually supplied notes, whitespace, unchanged nonempty notes,
immutable approval data before/after CLI, malformed/oversized optional input,
missing/false approval and writer confirmation, and independent historical
verification even when backup references are present. DE/EN native browser
execution and terminal approval/copy run at 1280, 390 and 320 pixels without
entering backup/restore text. The final run also checks keyboard focus and
overflow with the optional section expanded, and rejects a CLI start without a
stored approval. Desktop/mobile terminal screenshots were also visually reviewed.

| Command/check run for this change | Result |
| --- | --- |
| `python3 -B tests/admin/update-database.py` | Passed, 861 M2G checks |
| `python3 -B tests/install/migrations.py` | Passed, 361 M1 checks |
| `php tests/security/system-updates.php` | Passed, 130 checks |
| `php tests/security/admin-access.php` | Passed, 68 checks |
| `php tests/security/bootstrap-auth.php` | Passed, 29 checks |
| `php tests/security/permissions.php` | Passed, 453 checks |
| `php tests/translations/runtime.php` | Passed, 157 checks |
| Changed PHP/PHTML syntax, Python parsing, DE/EN key parity and whitespace | Passed |

Database and browser runs used disposable MariaDB 10.11.14, PHP 8.3 and Chromium
with synthetic data only. Other database versions and legacy worker/shared-mode
suites were not rerun for this change; their file-evidence checks are untouched.
No version, frozen reference, historical SQL, migration 001–005/checksum or schema
changed. There is no SQL migration or data-rewriting step. Production databases
were not accessed; no push or deployment was performed.

Deploy web and CLI from the same code revision: an older CLI still rejects new
approvals containing `null` references. Existing valid approvals with nonempty
references remain usable. Backup and recovery procedures remain an operational
responsibility; removing required notes does not verify that those procedures
exist or work.


## Follow-up verification: 2026-12-06

The current operating contract is [DATABASE.md](../../tools/updates/DATABASE.md).
The sections below this follow-up describe the original 2026-11-22 acceptance.
This follow-up uses the current local catalog and disposable MariaDB 10.11.14,
PHP 8.3.6 and Chromium 158, with synthetic users and data only.

The browser policy now examines the selected migration and affected tables.
Independent CREATE TABLE and small, simple InnoDB ADD COLUMN are covered with an
unrelated table larger than 8 MiB; the same ADD on a large affected table requires
CLI. HTTP forces INSTANT rather than permitting a copy fallback. Index creation,
dependent/unknown DDL, DML, expressions, missing prerequisites and short PHP limits
select the technical route. Existing stricter SQL limits are preserved. The actual
001–005 catalog is exercised through the selected HTTP/CLI paths without changing
its SQL or checksums.

The complete approved command is parsed back into arguments and executed through
the existing CLI. Tests cover absent/unusable PHP paths, missing or mismatched
configuration, hidden commands before approval and across sessions, unexpected
form arguments, explicit evidence and safe cancellation. The PHP path is a new
optional private installation parameter, not an inferred web executable.

Durable state checks cover prepared/approved/running/completed/expired/cancelled,
SQL failure, process termination, a killed database connection, missing results,
contradictory completion timestamps and results without matching history. An
accepted CLI continues past the original start expiry, whereas expired requests
cannot start or replay. Concurrent HTTP/CLI executors, maintenance and history
failure gates remain covered. A real HTTP client disconnects after acceptance
while a metadata lock delays its ADD COLUMN; the retained result and M1 history
are read again to establish the outcome. A separately tested unstarted HTTP
approval exposes the CLI command after insufficient remaining PHP time.

DE/EN Chromium checks run native preparation/approval/execution and the terminal
approval/copy fallback at 1280, 390 and 320 pixels. They check overflow, focus,
required confirmations, auto-save exclusion, hidden diagnostics, translated
labels and absence of M1/M2G names outside diagnostics. Screenshots of the terminal
view are written to `/tmp/dewawi-updates-terminal-<locale>-<width>.png`; desktop and
mobile screenshots were also visually inspected. Clipboard permissions on the
actual target host still require acceptance; the tested fallback selects the
entire command and gives concrete manual-copy feedback.

| Actual command/check | Result |
| --- | --- |
| `python3 -B tests/admin/update-database.py` | Passed, 742 expanded M2G MariaDB/HTTP/CLI/Chromium checks |
| `python3 -B tests/install/migrations.py` | Passed, 361 M1 checks |
| `python3 -B tests/admin/updates.py` | Passed, 334 read-only/admin/browser checks |
| `python3 -B tests/admin/update-worker.py --hosting-only` | Passed, 701 M2E + 33 M2F storage + 100 M2F integration checks |
| `php tests/security/system-updates.php` | Passed, 130 identity/administrator/tenant/parent-child/ACL checks |
| `php tests/security/admin-access.php` | Passed, 68 checks |
| `php tests/security/bootstrap-auth.php` | Passed, 29 checks |
| `php tests/security/permissions.php` | Passed, 453 checks |
| `php tests/translations/runtime.php` | Passed, 157 checks |
| PHP syntax / Python parsing / DE–EN key parity / whitespace | Passed for all changed files |

MariaDB 10.5.29 was not locally available. An adapter probe verifies the policy
boundaries for 10.5.29/10.11.14, older patches, other MariaDB branches and MySQL;
that probe is not a real 10.5 execution test. MySQL CLI compatibility is preserved
in code, but no real MySQL server was available for this follow-up. Node was not
installed (`node --check` unavailable); the new jQuery script was exercised in
real Chromium. The restricted sandbox initially prevented Unix sockets; all DB
and browser runs above used separately permitted disposable local servers.
Initial test-harness naming/session assumptions and a duplicate list class found
by the browser suites were corrected before the successful runs.

No frozen baseline, historical upgrade SQL, migrations 001–005, structure.sql,
registry checksum or application version changed. No migration 006, production
SQL, deployment or push occurred. The existing global `admin=1` authority remains
unchanged; tenant module rights alone do not grant access. The product decision
and compatibility consequences of a separate installation-operator grant are
recorded in the operating guide. Set and verify `systemUpdates.phpCliPath` before
using generated terminal commands, and retain the existing backup/restore,
writer-draining and target-host acceptance procedures.


Verified locally on 2026-11-22 with PHP 8.3, MariaDB 10.11 and Chromium.
All database work used disposable servers, synthetic users/data and private test
fixtures. No production database, service, installation state or credentials were
changed. Existing unrelated shop/shipping edits were left untouched and excluded
from this change. The M1–M2F compatibility runs used a temporary exported
`d113ae69` tree plus only the M2G files, so the unrelated uncommitted migration
catalog/schema did not alter their fixed historical expectations. M2G was also
tested with the current working catalog/fresh-install schema in disposable copies.

## Implementation

The new default needs no mode/statePath setting, private update directory,
additional password, Linux account or service. Existing statePath, M2F pins,
queuePath and explicit shared/worker modes retain their old route. Existing or
broken legacy bindings and the derived GoBD update directory block a forced
database setup. A database state table blocks conflicting legacy HTTP/CLI entry.
No automatic conversion, repair, reset or archival takes place.

`DEEC_UpdateDatabase` stores immutable control, plan, approval, acceptance and
result records in one small InnoDB table; only maintenance is removed on safe
completion/cancellation. Setup is an authenticated CSRF-protected POST, serialized
with a named lock. Ordinary entry uses a shared row lease before bootstrap;
execution uses an exclusive lease on a different connection from M1's DDL.
DDL commits cannot release that gate. M1's named lock/history/checksums/order
remain authoritative. Catalog SQL cannot modify either metadata table.

`DewawiDatabaseUpdates` is an approval/transport adapter around the existing M1,
not another migration engine. It verifies the actual frozen initial schema,
binds a ten-minute exact plan to account/tenant/session and database identity,
checks the actual active administrator and grants again, and executes one step.
Baseline registration and feature execution are separate confirmations. Existing
feature tables/columns without matching history are conflicts, not evidence of
successful execution. In particular, importing a fresh structure with feature
objects but no corresponding M1 history does not automatically mark them applied
or replay their SQL; operator reconciliation is required.

The regular UI shows version, update names/status and the main action. Exact
identifiers/diagnostics and the exceptional command are collapsed. No additional
password or SQL upload exists in this path. Native forms opt out of auto-save.
Legacy detailed workflows remain behind the same collapsed details with their
original password/evidence requirements.

Changed production files are the admin UpdatesController and three update views,
DE/EN update translations, index.php, application.ini comments,
DEEC/UpdateMaintenance.php and the new DEEC/UpdateDatabase.php,
tools/updates/Database.php, tools/update-hosting.php and the two M1 entry/catalog
boundary checks in Inspector.php/Migrator.php. Operating guides and the existing
admin/security fixtures plus the new M2G suite/report complete this change.

## Actual tests

| Command / suite | Result |
| --- | --- |
| `python3 -B tests/admin/update-database.py` | 301 M2G checks passed, including native browser check/confirmation/execution in DE/EN at 1280/390/320 pixels |
| `python3 -B tests/admin/update-worker.py` | 867 M2B/M2C/M2D checks passed on the exported compatibility tree |
| `python3 -B tests/admin/update-worker.py --hosting-only` | Final 701 M2E, 33 M2F filesystem and 100 M2F integration checks passed on the compatibility tree |
| `python3 -B tests/admin/updates.py` | 334 M2A/M2C version/history/access/menu/dashboard/browser checks passed on the compatibility tree |
| `python3 -B tests/install/migrations.py` | 124 M1 checks passed |
| `python3 -B tests/install/import-db.py` | Historical/fresh schema import, failure cases and 66 UOM checks passed |
| `php tests/security/system-updates.php` | 122 administrator/identity/tenant/ACL checks passed |
| `php tests/security/admin-access.php` | 68 checks passed |
| `php tests/security/bootstrap-auth.php` | 29 checks passed |
| `php tests/security/permissions.php` | 450 checks passed |
| `python3 -B tests/admin/update-worker.py --configuration-only` | 22 configuration/environment and 152 error-handling/cron/HTTP cases passed with isolated empty databases |
| `python3 -B tests/security/configuration-http.py` | 9,264 Apache HTTP cases / 4,334 inventoried PHP/include paths passed |
| `python3 -B tests/security/session-http.py` | 25 real session/login/logout/replay cases passed |
| `php tests/ui/dashboard-buttons.php` | 3,620 assertions passed |
| `php tests/translations/runtime.php` | 157 checks passed |
| `python3 -B tests/translations/audit-test.py` | 30 tests passed |
| `php tests/translations/cleanup.php` | 86 cases passed on the compatibility tree |

The configuration and error fixtures now use empty disposable MariaDB schemas:
the early fence intentionally needs database connectivity. The PHP configuration
test starts the existing isolated harness when no fixture socket was supplied.
Its error-HTTP companion can be run through `--configuration-only`.
Legacy browser tests explicitly open their now-collapsed technical details;
M2A and M2F explicitly select the legacy shared mode they exercise. Their existing
negative assertions remain active. The harness restores every registered test
catalog file, including additional local migrations, rather than assuming one file.

M2G covers no GET setup SQL, complete/incomplete/current fresh schemas, missing
and existing history, repeated checks/execution, unrecorded existing feature
tables/columns, all unauthorized roles and cross-tenant administrator access,
CSRF/session mismatch, revoked rights, expired plans, DB identity conflicts,
missing backup acknowledgement, initial and revoked DB privileges (including CREATE without metadata write rights), refused persistent execution connections, orphaned M2F state before bootstrap, actual
parallel requests and CLI execution, held ordinary-request leases, SQL failure,
actual process termination, accepted-without-result state, maintenance retention,
legacy conflicts, corrupt control and supervised execution of the same approval.
There is no automatic retry after SQL or process interruption.

## Security impact and remaining setup

The database mode deliberately shares the existing PHP/database authority.
Backup/restore/writer/historical references are persisted administrator
attestations; unlike legacy file evidence or worker B's external release they
are not independently checked artifacts. They never prove restorability or that
external writers stopped. Actual verification remains an operational prerequisite.
Stop all nonparticipating writers and drain old requests before first setup.

Target hosting still needs suitable database-scoped privileges, InnoDB locks,
two connections and adequate execution time. Short HTTP execution is conservative
and MariaDB-only; unsupported/large changes require supervised execution of an
explicitly approved request. No root/systemd/new account or CLI is required for
eligible web updates. Test the real Apache/PHP-FPM identity, pool/HTTP limits,
all writer entry points, backups and restore procedure on the target host.
Worker B still requires its existing real multi-user OS acceptance; its test
ownership emulation is not proof of deployment isolation.

Preserve both metadata tables on backup/restore. Same-identity restores are not
intrinsically detectable and require independent reconciliation. Unresolved or
partially created metadata requires operator review. Keep an authenticated admin
session until completion/cancellation; maintenance intentionally blocks normal
login/application routes, as in the previous fence.

All 16 changed/new PHP/PHTML and six Python files passed syntax checks; DE/EN
update translation keys match. Worktree and staged whitespace checks passed.

No application version, frozen baseline, published SQL/checksum, fresh-install
schema, worker/Files implementation or unrelated shop/C4B code is changed.
Only the UI POST creates the new infrastructure table; no manual SQL import or
production activation was performed. See [DATABASE.md](../../tools/updates/DATABASE.md).
