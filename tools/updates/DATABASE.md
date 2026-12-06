# Database-backed administration (M2G)

Administration → System → Updates shows application version, installed catalog
updates and their status, the registered baseline and the latest durable request.
Every pending step shows its route, separate approval and any technical reason.
Technical identifiers and history/checksum diagnostics are in collapsed details.
An approved terminal command and concrete operating instructions are shown directly
with the request, only in its original account/tenant/session context. The
application release remains 1.1.8; a release number never proves a schema state.

## Normal operation

1. An authenticated, active, undeleted administrator chooses “Check updates”.
   GET and this CSRF-protected POST read catalog/history only; neither creates
   tables, writes approvals/history nor activates maintenance. Inspection is a
   snapshot, not full baseline verification or proof of historical backfills.
2. “Activate maintenance and prepare next step” is a separate authenticated,
   CSRF-protected POST. It creates `dewawi_system_update` if needed under the
   existing named setup lock, drains participating requests and activates
   maintenance when a pending step can be prepared. Its label/notice explicitly
   explain these changes. No feature SQL or baseline registration occurs here.
   The table stores identity, exact plans, expiring session-bound approvals,
   operational references, acceptance and results, not a second schema history.
3. Without a registered baseline, M1 verifies the actual schema against the
   frozen 1.1.8 reference, including columns, indexes and constraints. Missing
   elements block registration. Registration certifies only the compatible schema,
   never execution or review of historical data transfers. The database-mode form
   does not ask for historical confirmations or references. Independent data
   reviews and their documentation retain their own scope; the baseline neither
   substitutes for them nor invalidates them. Baseline registration and feature
   execution require separate approvals. Administrator authority is installation-
   wide and reread from the user row at approval and before every M1 statement.
4. Review the next concrete step and confirm that all other writers have stopped.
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
5. “Approve and execute verified step” executes exactly one short eligible catalog
   migration through M1, or only registers the verified baseline. Other SQL needs
   approval for the existing supervised technical execution. Successful completion
   removes maintenance. Prepare and approve each subsequent step separately.
   Safe cancellation removes maintenance only when no accepted unresolved request
   or M1 history exists; it preserves identity, history, approvals and results.

Unrecorded target tables, columns **or indexes** block preparation and M1 execution
before the first statement of the affected migration. Existence never proves
successful execution. The development catalog includes 004 contact geocoding and
005 email suppression; see the full [inventory and reconciliation procedure](../../docs/sql-migration-reconciliation.md).

## Concurrency and interruption

The state table uses InnoDB. Every participating ordinary HTTP/cron/technical
entry takes a shared row lock on its own nonpersistent connection before
bootstrap. Preparation/execution uses an exclusive row lock on that same gate.
The gate connection is separate from the SQL connection: MySQL/MariaDB DDL
implicit commits do not release it. New requests are denied while maintenance
is set. A three-second lock wait fails safely if existing requests cannot drain.
This cooperative fence cannot stop direct SQL clients or old code/requests that
started before the table existed. Explicitly drain those and stop independent
jobs/integrations before confirming, especially on first setup/deployment.

M1 retains its independent named database lock, immutable checksums, dependency
order and started/failed/completed history in `dewawi_schema_migration`. An
accepted request is durable before calling M1. SQL errors or termination leave
maintenance and unresolved state for inspection. No retry, repair, ID regeneration
or deletion is automatic. After a restore, reconcile state/history and actual
schema/data with backup records. Same-identity restores cannot be intrinsically
detected; do not clear records to bypass a conflict. Back up both metadata tables
with the database. A partially created state table also requires operator review.

## Hosting requirements and exceptional execution

The normal database user needs SELECT/CREATE/INSERT/UPDATE/DELETE for setup and
metadata. Feature execution additionally requires ALTER/INDEX/DROP/REFERENCES.
Role/table-only grants not recognized by the conservative grant check are refused;
have the operator review appropriate database-scoped grants, never grant global
privileges merely to bypass a failure. Two simultaneous nonpersistent database
connections and InnoDB row/named locks are required. All writers must participate
in maintenance or be independently stopped. No new account, root or systemd is
required and no setup is performed against production by this implementation.

HTTP execution is deliberately limited to MariaDB 10.5.29+ in the 10.5 branch
and 10.11.14+ in the 10.11 branch, without Galera. It requires InnoDB as the default
engine, inspectable session limit/algorithm variables, at least 25 seconds of PHP
execution time (or no PHP limit), at most ten statements/128 KiB and at least 25
seconds remaining at execution. The suitability check never queries a global
largest-table size. It examines the next migration only:

- Independent, absent `CREATE TABLE` targets with ordinary InnoDB definitions may
  run regardless of unrelated table sizes. Dependencies, `LIKE`/`SELECT`, foreign
  keys, partitioning and unknown options require CLI execution.
- A single simple `ADD COLUMN` per statement is eligible only on an existing
  nonpartitioned InnoDB table in a supported row format, without FULLTEXT/SPATIAL
  indexes and with known data+index size at most 8 MiB. That limit applies to each
  affected existing table. HTTP sets `alter_algorithm=INSTANT`: an unsupported
  instant operation fails instead of silently falling back to a table copy.
  See the [MariaDB INSTANT DDL documentation](https://mariadb.com/docs/server/server-usage/storage-engines/innodb/innodb-online-ddl/innodb-online-ddl-operations-with-the-instant-alter-algorithm)
  for engine restrictions; SQL timeouts alone do not establish DDL suitability.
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
it within ten minutes of **preparation**. This is the start window, not a renewed
lease from approval. Execution rechecks expiry after preflight immediately before
acceptance. After durable acceptance the controlled CLI sequence has a separate
one-hour deadline, with MariaDB SQL statement limits bounded by the remaining
runtime and any stricter existing limit. MySQL retains the existing supervised
CLI route and checks the deadline between statements; its DDL cannot be bounded
by MariaDB-specific statement limits.
It continues across the original ten-minute expiry without reauthorizing the job.
The plan, administrator, maintenance, identity and M1 gates still apply before
every statement. Each subsequent step requires its own preparation and approval.
Expired, cancelled, accepted or changed requests cannot be started again.

After CLI completion, use “Reload status and updates” in the original browser.
The latest request is retained across expiry, session changes and CLI execution:
prepared, approved, running, completed, failed, interrupted, expired, cancelled or
manual review. Running requires the saved execution connection to own the M1
named lock. Legacy acceptance records without that connection cannot prove
liveness. Completion requires both the durable completed result and validated M1
history matching the approved file/definition, predecessor digest and start time.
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
active and undeleted flags. The account is loaded again from the database at
execution and before each SQL statement; UI approval additionally requires exact
CSRF, session, user and selected-tenant binding. A tenant's module permissions or
parent-child selection alone never confer update authority. Parent-child data
sharing and feature entitlements do not alter the update gate.

The existing `admin` flag also bypasses ordinary admin-module ACL checks; it is
not separated into “tenant administrator” and “installation operator” in this
product. This task preserves that established authority, including cross-tenant
operation, and introduces no new role or entitlement. If the product must prevent
some current `admin=1` accounts from managing updates, a separate installation
operator grant with explicit assignment/revocation and upgrade provisioning must
be approved. It must cover menus, ACL/controller, HTTP approval and CLI statement
guards together. Making that grant default-deny would remove existing operator
access until provisioned; copying all existing administrators would retain today's
scope. No implicit migration of authority is performed here.
