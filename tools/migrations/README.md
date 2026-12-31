# Controlled SQL migrations (M1)

This is the existing migration system for development transitions starting at
**1.1.8 → 1.1.9**. The application release remains 1.1.8; the frozen baseline
reference and migrations 001–003 remain immutable. The current catalog also
contains 004 contact geocoding, 005 durable email suppression and 006 product
selection identities/revisions. Migration 006 creates empty tables and preserves
all existing data. Its foreign keys require the existing supervised technical
execution path; the bounded M2G HTTP DDL gate is unchanged. Both post-release
appendices have been removed from the historical upgrade file, which now matches
the published `1.1.8` tag byte for byte. All five catalog migrations are unchanged. See the
complete [inventory and reconciliation procedure](../../docs/sql-migration-reconciliation.md).

The default [M2G database mode](../updates/DATABASE.md) separates read-only checks,
explicit preparation, approval and actual M1 execution; maintenance begins only with
the started execution. Bounded eligible
SQL can execute through the approved HTTP path; other steps use the existing
supervised technical entry. Existing [shared hosting mode](../updates/HOSTING.md)
and separate worker installations retain their safeguards. No ordinary application
bootstrap, cron, shop or API call runs feature migrations.

The M2A–M2D sections below describe the overview and separate worker path; their
CLI-only execution and external evidence rules apply to worker mode B. Current
database-mode operation, per-migration/table HTTP suitability, approved terminal
commands, start/runtime windows and durable request status are documented in the
[M2G operating guide](../updates/DATABASE.md).

M1 and M2G share a read-only additive-object preflight before the first DDL of each
pending migration. Existing target tables, added columns (with or without
`COLUMN`), named indexes (also full-text, spatial and `CREATE INDEX`) or added
constraint names block with `ambiguous`. This is a conflict check for the catalog forms,
not a proof of schema integrity or execution, and never registers success. Started
or failed history remains blocked without retry or repair.

## Narrow compatibility and manual baseline reconciliation

The frozen 1.1.8 reference remains immutable. `verifyBaseline()` accepts only these
additional known compatible definitions: `internet.contactid(parentid)`,
`phone.contactid(parentid)` and `warehouse.active(activated)` when every index
attribute equals the missing canonical index, LONGTEXT for exactly
`user.emailsignature` when every other column attribute matches, and for the texts of
sent messages exactly the definitions of `1.1.9-1.2.0/015-email-message-text.sql`
(`emailmessage.sender`, `replyto` VARCHAR(255), `recipient`, `cc`, `bcc`, `subject` TEXT,
`body` LONGTEXT, each in utf8mb4 with the collation `utf8mb4_general_ci` and every other
attribute as frozen), so installations
and release snapshots that contain 015 still verify. Incorrect
canonical indexes and any other mismatch remain errors. No schema or data is
rewritten, and approved plan fingerprints still bind the actual definitions.

Missing tables/columns/indexes, different defaults and TEXT/nullable template IDs
require a separately approved repair. See the [baseline report, read-only operator
queries and guarded manual SQL plan](../../docs/sql-baseline-1.1.8.md).
This is not a migration or a history-repair command; no 006 is added.

## Read-only system overview (M2A)

`Administration → System → Updates` (`/admin/updates/index`) displays the
released version from the Git-versioned `configs/version.php`, shared with the
ERP footer and installer (currently **1.2.2**), independently of development
transitions and registered database migrations. No reliable build
identifier is currently shipped, so none is inferred from Git, timestamps or dates.
Missing, malformed or output-producing version files display an unknown version;
there is no hardcoded fallback.

The operator of the installation (an authenticated, active, undeleted account with
`user.admin = 1` and `user.systemoperator = 1`, see [operators](../../docs/operators.md))
may open the update overview and confirm a concrete plan. Until migration 1.2.0/038
adds `user.systemoperator`, every active administrator keeps this update page as in
1.1.9 and nothing else; the column `user.operator` of 036 is never read and 038
removes it. After 038, also when this runner applied it, normal operation (pages,
cron and this tool itself) waits until an operator is designated (see
[database updates](../updates/DATABASE.md#operator-of-the-installation-after-038)). The authenticated user ID must match the
current account. No INI or JSON user allowlist is required. The authority is
**installation-wide**, whichever tenant is selected. Ordinary users, administrators
of a tenant who are not operators, inactive/deleted accounts and mismatched
identities are denied. The left menu and central System
card use the same gate as the ACL and controller.

In mode B, execution requires the separate worker and per-request root-controlled
backup/restore and maintenance release. The worker independently checks the actual
approving account in the database before execution and again at each precondition
check; revoking admin/active status or deleting the account blocks queued work.
`systemUpdates.queuePath` and private migration credentials remain protected
technical installation settings. See the [M2B operations guide](../updates/README.md)
for setup and removal of obsolete allowlist settings.

The overview loads `Inspector.php`, the common M1 catalog/history reader. The
CLI migrator inherits the same catalog, SQL splitter and history validation;
ordinary overview GET/HEAD never include the migrator or runner. The installer SQL
splitter is extracted without changing its API or parsing behavior, so inspection
does not install the installer's error handlers. The shared inspector has no
baseline registration, SQL execution, lock/session mutation or history repair API.
It reads only catalog files and the current database's central
`dewawi_schema_migration` metadata/history. It does not initialize a missing table.
No second schema-version store or SQL migration is introduced.

This is an **unlocked snapshot**, not an approved execution plan or a live schema
certificate. Migration-completion status validates only the central history table's
engine/columns/primary key, registered row state, statement counts, ordered
dependencies, and file/definition checksums. Database-mode route hints additionally
inspect pending steps' HTTP prerequisites; they do not verify the full baseline.
Full application-schema inspection and lock acquisition belong to explicit locked
preparation/execution in database/shared mode or the separate CLI in worker mode B.
The page always says verification is required.
The shared row validation also rejects invalid/zero history timestamps instead
of displaying them as successful completion.
It cannot prove current schema integrity or past data backfills, even when every
registered checksum matches. Concurrent CLI changes can invalidate the displayed
snapshot immediately. An empty history never certifies the baseline; existing
shipping tables never certify migration 001. An invalid or unreadable history
withholds the pending count and last-success summary. Unknown IDs, raw database
exceptions, SQLSTATE values, SQL contents and private paths are never displayed.
Descriptions come only from reviewed translation strings for known catalog IDs.

GET and HEAD of `index` remain read-only. In optional mode B, M2B adds a protected
POST `approve` action, which writes an untrusted bounded request to an external
file queue. It cannot execute SQL or start a process. Without a verified worker
snapshot and safe queue configuration there is no approval form. Inherited CRUD,
export/search, baseline/apply/bundle/SQL and repair actions remain rejected.
Responses are private/no-store. DE/EN status text, native navigation, focusable
alerts and responsive migration cards support keyboard and narrow-screen use.

No per-user configuration is necessary for administrator access. The implementation
does not edit private INI configuration or change an installation database on GET.
No feature migration is required for the overview. In worker mode B, M2D checks
and registers a missing baseline through its own UI approval and CLI-worker
operation. Database/shared modes use their documented controlled admin paths;
failed or ambiguous history still needs the separately authorized recovery process.

## Controlled execution (M2B)

The [M2B operations guide](../updates/README.md) specifies the implemented worker,
external file queue, mandatory ownership separation, exact-plan approval, root-owned
per-request backup/restore release, technical write fence, service examples and
manual recovery procedure. No worker service or private configuration is installed
implicitly. The ordinary web process has no privileged credentials or shell channel.

M1's shared `executionPlan` exposes only catalog/history metadata and an opaque
installation/database identity. `applyApproved` requires the M1 lock and identical
approved/current plans, then uses the existing `apply` implementation. Its optional
precondition callback rechecks the worker release, write fence and operator before
each migration, each statement and completion recording. Ordinary M1 CLI commands
retain their existing interface and do not gain any HTTP execution path.

Worker acceptance/results and external operational releases are audit evidence,
not a second database-version history. Only `dewawi_schema_migration` records
migration success. Failed/started states remain blocked. M2D adds only the separately approved
baseline-registration worker operation described below; checksum overrides and
automatic repair remain unavailable.

## Baseline operation (M2D)

In worker mode B, administrators use **Check and register database baseline** in
the update UI. The CLI worker's `baselinePlan` reuses `verifyBaseline`, checks actual
schema under lock and binds its normalized fingerprint plus reference/catalog/history
metadata. `registerApprovedBaseline` repeats that comparison, then calls M1's
existing `baseline` with the worker's preconditions. Missing schema never becomes
a registered basis. Successful registration publishes only the next pending
feature plan; it cannot execute shipping automatically.

Historical data/backfills need separate independent root-controlled evidence in
`evidence/REQUEST.historical.json`, in addition to backup/restore/maintenance
release. Both sources are bound to the same request/plan/identity and preserved
unchanged with the worker audit. See the [M2D operations procedure](../updates/README.md#first-baseline-registration-through-the-ui-m2d).
In this worker mode, browser requests only submit approval; they do not write
schema/history, run a shell or register the baseline. Database/shared modes can
register it through their separately approved HTTP execution. Existing diagnostic/
emergency CLI commands below remain available to separately authorized technical
operators with the normal operational safeguards.

## Operator commands

M2E adds [hosting mode A](../updates/HOSTING.md): explicit authorized HTTP or
same-account CLI execution reuses this engine, executing only the next approved
feature step. The standalone migrator URL remains denied. Normal GET, ERP, shop,
API and cron requests never run migrations. CLI `baseline`, `apply` and bundle
interfaces remain compatible; default calls still apply the complete M1 plan.
The separate worker retains its original guards and CLI-only boundary.

When hosting mode A is configured, technical installation CLI entry points also
take the cooperative shared maintenance lease, including `migrate.php`. Use the
documented `update-hosting.php` consumer for an approved request during maintenance;
do not bypass its fence with an emergency CLI command.

Copy [database.sample.ini](database.sample.ini) to a private location outside the
web root; restrict filesystem access and choose the existing Zend INI section.
Use a dedicated connection without persistent connections, proxies that multiplex
connections, or external transactions. Connection errors and SQL errors never
print passwords, connection parameters, raw SQL or exception traces.

```sh
php tools/migrate.php --help
php tools/migrate.php --config=/private/migration.ini --environment=migration
php tools/migrate.php --config=/private/migration.ini --environment=migration --command=plan
php tools/migrate.php --config=/private/migration.ini --environment=migration --command=baseline
php tools/migrate.php --config=/private/migration.ini --environment=migration --command=apply
```

Default `status` and `plan` are equivalent read-only inspections. They create no
tables or history rows. They show the baseline, existing history and pending IDs.
An invalid schema, changed checksum, missing migration, dependency gap or
unresolved execution exits nonzero. For unresolved rows the error names the
migration, status and statement number; inspect its timestamps and SQLSTATE in the
central table using an authorized read-only SQL session. Plan verifies file
syntax restrictions and ordering, not whether arbitrary SQL will succeed on a
particular future schema; it never executes migration statements for validation.

`baseline` is an explicit write command. It first validates all 124 required
tables, their engines/collations, column types/nullability/defaults/extra/generated
expressions, ordered index definitions including prefixes and uniqueness, and
ordered foreign keys with update/delete rules and the referenced database. Only
then does it create the InnoDB history table `dewawi_schema_migration` for that
database installation and register `baseline/1.1.8`. The table has no client/tenant
key. A second valid invocation does nothing. `apply` requires the registered
baseline; it never registers it implicitly. History creation/registration requires
CREATE/INSERT/UPDATE plus
schema visibility; migration privileges depend on the reviewed SQL. Before `baseline`
or `apply` writes anything, the CLI compares these needs with the account's grants
(as the update modes do, see [DATABASE.md](../updates/DATABASE.md)) and stops with
`missing_privileges: …` naming them; nothing is executed and nothing is granted.

The frozen [baseline-1.1.8.json](baseline-1.1.8.json) was extracted from the released
fresh schema on isolated MariaDB 10.11.14. It records the source SQL hashes.
It is independent of later changes to `structure.sql`. Do not regenerate or edit
this reference when developing 1.1.9. Integer display widths, `utf8mb3` aliases,
MariaDB quoted defaults, column order and current AUTO_INCREMENT counters are
normalized/ignored. Required definitions must match subject to the
[narrow compatibility rules above](#narrow-compatibility-and-manual-baseline-reconciliation).
Additional indexes, columns and tables are retained, including the legitimate
historical `address.street` index. Baseline validation performs no ALTER or data repair.
The released schema contains no views, triggers, routines, events or CHECK
constraints to register. Local extras are not a certification of custom code.

An application version label proves nothing about the actual schema. Existing
installations must complete the old version transitions in order before baseline
registration. A partially applied 1.1.7 → 1.1.8 update is rejected if any required
schema element is missing or incompatible under those rules. Review and apply only
missing historical steps after checking the actual state and the authorized
backup/restore process; never rerun the non-idempotent update wholesale. Schema
inspection cannot prove that historical data backfills were performed. The operator
must verify those separately against the old upgrade SQL. `baseline/1.1.8` records the schema basis
accepted by the verifier at registration, including its narrow compatibility rules;
it proves neither execution of every old SQL statement nor historical data
transfers. It does not certify the current schema after later external changes.
No historical SQL file is silently entered as a successful migration.

## History, locking and partial failure

Each row stores the full ID, SHA-256 of the exact SQL bytes, a second checksum of
ID/file checksum/dependencies, `started_at`/`completed_at` UTC timestamps, status,
current statement number and sanitized error code (SQLSTATE or `lock_wait_timeout`). Baseline checksums
refer to the frozen reference file. Completed history must form an unbroken
prefix of the catalog, and executed definitions must still be present unchanged.
Malformed history or unresolved rows block further commands.

All M1 CLI database commands take a zero-wait MySQL/MariaDB `GET_LOCK` named by
database identity. The same connection holds it throughout validation and execution;
another updater/baseline/status command fails immediately with
`migration_lock_busy`. This coordinates cooperating CLI processes on the same
database server; it does not block application SQL or a separate multi-primary
server. Use one authoritative database server and the normal maintenance window
to control application writes. The lock is released in `finally`; losing the
connection also releases it. The standalone `tools/migrate.php` entry rejects
non-CLI requests before loading configuration; the separate worker remains CLI-only.
The shared `Migrator.php` permits HTTP use only inside the existing exclusive
database/shared maintenance boundary. The controlled admin paths above preserve
their separate preparation, approval and execution checks.

Before running any migration SQL, `started` is committed in the InnoDB history
table with autocommit enabled. The statement number is persisted before each
statement. Only a complete successful run becomes `completed`. SQL failures are
marked `failed`; a killed process or lost connection can leave `started` instead.
Both states block retry and later migrations. There is no automatic rollback,
resume, retry, mark-completed, checksum override, baseline override or repair
command. Earlier DDL and DML may remain committed. Even an interruption after the
last SQL statement but before completion recording requires manual review.

Lock waits are bounded. Each statement waits at most 120 seconds for a metadata or
row lock held by another session; a stricter session or server value is kept, and
browser runs use three seconds. A statement that reaches the bound ends with error
1205 and is recorded as `failed` with error code `lock_wait_timeout`. On isolated
MariaDB 10.5.29 and 10.11.14 such a statement left no change: column, key and
foreign-key changes (instant, in place or copying, also when only the final step
waited), `CREATE`/`DROP INDEX`, `RENAME`/`DROP TABLE` and `UPDATE`, `DELETE` and
`INSERT … SELECT` behind a row lock. Earlier statements of the migration stay
committed, so the recorded statement number names exactly where the run stopped.
The row still blocks retry and later migrations; find the session that held the
lock (a backup, report or SQL console with an open transaction), end it and follow
the recovery steps below. Ordinary application requests are paused by the update
paths before the first statement; other sessions on the database are not visible
without extra privileges, so M1 cannot probe for them and they must be stopped
before the run.

For a failure/interruption:

1. Stop competing updater/application writes. Preserve database and history,
   the exact deployed catalog/bundle, and the error and statement number.
2. Check authorized backups/restorability and compare the **actual** schema and
   affected data with every statement of that migration. The statement number
   indicates attempted execution, not proof of completion or rollback.
3. Restore the consistent pre-run database/history backup where feasible, then
   rerun only after the cause is corrected. Otherwise obtain a separately reviewed
   recovery plan for the exact partial state. Any manual completion/history
   reconciliation must be explicitly authorized and audited outside this tool;
   never just delete a started/failed row and retry or falsify success.
4. Re-run status/plan after the reviewed recovery. Keep successful migrations
   immutable and retain the incident evidence.

## Consolidated release updates

The catalog convention is in
[install/config/migrations/README.md](../../install/config/migrations/README.md).
When an actual transition exists, generate its deterministic consolidated SQL
without a database connection:

```sh
php tools/migrate.php --command=bundle --transition=1.1.8-1.1.9 --output=/private/update-1.1.8-1.1.9.sql
php tools/migrate.php --config=/private/migration.ini --environment=migration --command=plan --bundle=/private/update-1.1.8-1.1.9.sql
php tools/migrate.php --config=/private/migration.ini --environment=migration --command=apply --bundle=/private/update-1.1.8-1.1.9.sql
```

Generation refuses to overwrite a file. The bundle includes each exact SQL file,
ID, file checksum and definition checksum. Applying a bundle requires byte-for-byte
equality with the local catalog's generated bundle, including all metadata.
The CLI then uses the same per-migration execution and history as ordinary apply;
it does not send the whole bundle to the server. It applies only that transition,
requires all earlier dependencies to be completed, and skips already completed
IDs. Switching execution paths cannot run the migration twice.

The SQL starts with a deliberate SIGNAL guard so an ordinary direct SQL import
stops. Direct import (especially force/continue-on-error clients, removing the
guard or executing a selected fragment) is **not a supported update path** and
cannot maintain reliable history. Distribute individual migrations and registry
with the bundle; the bundle is not a standalone replacement for the catalog.
Release 1.1.9 published `update-1.1.8-1.1.9.sql` (migrations 001–007), release 1.2.0
`update-1.1.9-1.2.0.sql` (migrations 001–038) and release 1.3.0 `update-1.2.2-1.3.0.sql`
(migrations 001–004), each with its SHA-256 checksum; all are immutable. From 1.3.1 on a release
publishes only the source archive of its tag: the bundle of its transition is still built and
verified in the release task (1.3.1: `update-1.3.0-1.3.1.sql`, migrations 001–016, SHA-256 in the
[release notes](../../docs/release-1.3.1.md); 1.3.3: `update-1.3.1-1.3.3.sql`, migrations 001–009,
SHA-256 in the [release notes](../../docs/release-1.3.3.md)) and must be reproducible from the tag, but it is not
published. Installations update through the catalog of the sources. A bundle for a later transition
is generated only in that release's approved task.

## Fresh installations and future releases

Fresh installs use the existing `structure.sql` + `data.sql` importer and require an
empty database. A release snapshot reference `tools/migrations/snapshots/<version>.json`
freezes the complete fresh schema, per-table initial row counts, the SHA-256 of both
SQL sources and the exact catalog prefix (IDs, checksums, definitions) it contains.
Generate it only in a disposable server, never over an existing reference:

```sh
python3 tools/release/snapshot-reference.py 1.1.9
```

Directly after a successful import the browser installer registers the snapshot
when the installed `structure.sql`/`data.sql` match a reference: under the M1 lock
it requires an empty history and no `dewawi_system_update`, compares the actual
schema and initial row counts exactly, verifies the frozen 1.1.8 baseline and then
writes, in one transaction with identical timestamps, `baseline/1.1.8`, the
`snapshot/<version>` row and every covered migration with `statement_number = 0`.
These rows mean "contained in the installation", never "executed"; the update
overview labels them "Included in installation". Any mismatch stops before the
first history write and the installer reports that the installation is incomplete.
Development sources without a matching reference install without history, as before.
Existing installations, ordinary requests and the update UI never initialize a snapshot.

History validation treats the snapshot as one unit: exactly one known snapshot row,
all covered IDs plus the baseline with the same timestamps, and a reference that still
covers the catalog prefix unchanged. Missing, separately completed or "executed"
covered rows, a changed reference or an unknown snapshot are reported as invalid
history. Later migrations of the catalog are planned and executed normally.

Existing complete **1.1.8** installations use explicit baseline registration
followed by plan/apply. Real catalog tests compare the M1-upgraded schema of the
published 1.1.7 → 1.1.8 path plus 001–007 with a fresh install (excluding the history
table); the snapshot reference equals that fresh schema exactly.

The published `snapshots/1.1.9.json`, `snapshots/1.2.0.json`, `snapshots/1.2.1.json`,
`snapshots/1.2.2.json`, `snapshots/1.3.0.json`, `snapshots/1.3.1.json`, `snapshots/1.3.2.json` and `snapshots/1.3.3.json` are immutable. The transition `1.2.0` → `1.2.1`
was released with 1.2.1 (migration 001 only); its snapshot reference was added after the tag,
generated from the tag's unchanged sources ([release notes](../../docs/release-1.2.1.md)). The
transition `1.2.1` → `1.2.2` was released with 1.2.2 (migrations 001–004), whose tag carries its
snapshot reference and label ([release notes](../../docs/release-1.2.2.md)). The transition
`1.2.2` → `1.3.0` was released with 1.3.0 (migrations 001–004); its tag carries the snapshot
reference and label, and the consolidated update `update-1.2.2-1.3.0.sql` was published with it
([release notes](../../docs/release-1.3.0.md)). The transition `1.3.0` →
`1.3.1` was released with 1.3.1 (migrations 001–016); its tag carries the snapshot reference and
label; its consolidated update `update-1.3.0-1.3.1.sql` was built and verified but not published
([release notes](../../docs/release-1.3.1.md)). Release 1.3.2 contains no migration (see below). The
transition `1.3.1` → `1.3.3` was released with 1.3.3 (migrations 001–009); its tag carries the
snapshot reference and label; its consolidated update `update-1.3.1-1.3.3.sql` was built and
verified but not published ([release notes](../../docs/release-1.3.3.md)). The next transition
starts from `1.3.3` with its own migration 001 once a migration is needed; further migrations are
appended in the order of the reservation list, never as empty or placeholder steps. The release
snapshot of a transition is
generated in the approved release task; installations of the previous release then plan only the
new migrations.

A **release without SQL changes** (such as 1.3.2) needs no transition, migration or
catalog entry, only its own snapshot reference: the release check requires
`snapshots/<version>.json` for every tag. It covers the same migrations as the reference of
the release before it and records the same `structure.sql`/`data.sql`
(`tests/install/catalog-static.py` requires references of the same sources to cover the same
migrations). The next transition still starts from the end of the last one, so the
migrations after 1.3.2 form `1.3.1` → `1.3.3`. The code label in
`configs/version.php` is not stored in the database and decides no migration; only the
history does. Installations of the previous release therefore find nothing pending,
show the database as current, enter no maintenance and keep their operator. Older
installations run the registered transitions in order up to the last one. A fresh
installation of such a release registers the highest release snapshot whose sources its
unchanged `structure.sql`/`data.sql` match, so a fresh 1.3.2 records `snapshot/1.3.2`;
installations recorded with an earlier reference of the same sources stay valid. A matching
reference that is unusable or not named by a release version stops the installation.
`tests/install/catalog-static.py` refuses changed sources without a transition; a
change to either file is SQL-relevant and needs its agreed transition and
snapshot. `tests/admin/update-patch.py` covers these cases.

For every later feature migration, updating `structure.sql` for the equivalent
fresh schema is mandatory in the same development block. Keep any required
initial-data changes in sync too, and regenerate the unreleased snapshot reference
(delete the unreleased file, then regenerate). A published reference is immutable.
Test both the complete prior-release upgrade and fresh installation, including
schema equality, tenant/data invariants and already/partially applied states. Keep
the frozen 1.1.8 reference unchanged.

Snapshot verification is exact. For 1.1.9 it was verified on MariaDB 10.5, 10.6, 10.11
and 11.4 with default collations. The installer rejects servers with other default
collations (MariaDB 11.8+, MySQL) before the import; any remaining deviation stops
safely instead of registering history.

## Regression tests

```sh
python3 -B tests/install/catalog-static.py
python3 -B tests/install/migrations.py
python3 -B tests/install/import-db.py
python3 -B tests/admin/updates.py
python3 -B tests/admin/update-worker.py
```

`catalog-static.py` needs no database and takes about a second: published migrations, registry transitions,
snapshot references, the 1.1.8 baseline and the bundles of released transitions stay as their release tags published
them, and the catalog parses as M1 reads it ([details](../../tests/install/migrations.md)).

M2A coverage and concrete results are recorded in
[tests/admin/updates.md](../../tests/admin/updates.md).

The M1 runner creates its own temporary data directory, Unix socket, synthetic
databases and loopback HTTP server. MariaDB has networking disabled. It never
reads application database settings. Fixtures cover baseline/fresh/full historical
upgrade, partial schema, checksums/dependencies/order, repeated apply, shared
bundle history, failed/partial SQL, process interruption and concurrent commands,
invalid history, credential-safe errors and PHP HTTP guards. Synthetic migrations
are generated only inside its temporary source copy and are removed with it.
