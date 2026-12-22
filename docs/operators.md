# Operator of the installation and tenant administrators

Status 2026-12-21 (migrations `1.1.9-1.2.0/036-user-operator.sql` and `1.1.9-1.2.0/038-user-system-operator.sql` of
release 1.2.0; the terminal command `tools/designate-operator.php` is development for 1.2.2).

## Roles

- **Tenant administrator** (`user.admin = 1`): administers the own tenant (the tenant of the account, read for every
  request) and its child tenants in *Einstellungen*: company data, users and their permissions, websites, templates,
  master data, exports. Like the users of its tenant it can select the own tenant, its children and its parent (a main
  tenant). In the parent, selected for its shared data, it is no administrator: it works with its permissions like any
  user (`Bootstrap` sets the administrator flag of the request by `DEEC_SystemOperator::administers()`).
- **Operator** (`user.admin = 1` and `user.systemoperator = 1`, designated explicitly): additionally runs the
  installation (`DEEC_SystemOperator`): updates and database migrations, file storage (all tenants), server information
  (reduced `phpinfo`: version, configuration, extensions; never environment, request headers or variables), the global
  module table, creating, copying and deleting tenants and placing them in the hierarchy, selecting every tenant,
  website addresses without `configs/site.ini` (see [website addresses](site-domain-verification.md)). The operator has
  no business rights beyond those of an administrator in the selected tenant.
- Everything is checked on the server (`Bootstrap`, `Application_Plugin_Acl`, the controllers and the update tools);
  hidden menu entries and buttons only spare refused clicks.

## Assignment

Only explicitly designated accounts operate the installation. No account becomes operator because it is an
administrator, belongs to the first tenant or has the lowest ID, and the administrator flag itself never changes.

- **New installations:** the account the installer sets up (the first account of `install/config/data.sql`, whose
  password the installation sets) is administrator and operator.
- **Existing installations (upgrade to 1.2.0):** no account becomes operator by itself.
  - Before migration 038 the column `user.systemoperator` does not exist. Nobody is operator then; every active
    administrator may still open *Einstellungen › System › Updates* and approve the update, as in 1.1.9. The other
    installation functions are unavailable until an operator is designated.
  - Migration 036 had copied the administrator flag into a column `user.operator`. Migration 038 drops that column
    and adds `user.systemoperator` with 0 for every account, in one statement. The application never reads
    `user.operator`, so the copied marks of 036 grant nothing, also where 036 ran before 038.
  - After 038 the approved update finishes, but normal operation waits for at least one active operator, whichever
    path ran 038 (browser, terminal, worker or `tools/migrate.php`): every page, cron and the protected technical tools
    answer with maintenance, the update page opens for designated operators only, and the terminal command and the
    state of the update worker name the cause. The server operator then designates the operators once, in a terminal
    in the installation directory, as the account that owns the installation files:

    ```sh
    php tools/designate-operator.php              # lists the operators and the candidates
    php tools/designate-operator.php --user=42    # shows account 42 and asks for confirmation
    ```

    The command (`tools/designate-operator.php`) accepts exactly one account number and changes only that account,
    and only if it is an active, undeleted administrator of an existing tenant; every other account, a repeated or
    unknown argument and a missing confirmation are refused alike and change nothing. It reads the database
    connection of `configs/database.ini` (section `APPLICATION_ENV`, default `production`), asks in a terminal for
    `yes` (in scripts `--confirm`) and writes a line with the account number, the system user and the time to the PHP
    error log (in a terminal without a configured `error_log`: to stderr only); the lasting traces are `user.modified`
    and the list of operators. User names, names and tenant names are printed with control and format characters
    replaced by `?`, so a name cannot make a line show another account. Look-alike letters remain possible in names;
    the account number, which the confirmation names on its own, is what counts. Like an ordinary request
    it waits for no update: it runs during the maintenance that waits for the designation, refuses during any other
    maintenance or update start (`Maintenance unavailable`) and never ends a maintenance itself. Exit codes: 0
    designated (or listed), 1 refused by maintenance, 2 refused, 3 database not usable, 4 already operator. Over the
    web it does not run (the web server denies `tools/`, and the script ends outside the terminal).

    Without a terminal (for example with only a database client of the hosting panel), after a database backup:

    ```sql
    -- Candidates: active administrators with their home tenant.
    SELECT id, username, name, clientid FROM user WHERE admin = 1 AND activated = 1 AND deleted = 0;
    -- Designate the chosen accounts.
    UPDATE user SET systemoperator = 1 WHERE id IN (...) AND admin = 1 AND activated = 1 AND deleted = 0;
    ```

    The next request ends that maintenance by itself (see
    [database updates](../tools/updates/DATABASE.md#operator-of-the-installation-after-038)); no further release is
    needed.
- **Further operators** are designated deliberately the same way, by whoever runs the server or administers the
  database. There is no field in the user form, as for the administrator flag itself; new and copied accounts are
  never operators.
- **Withdrawing the role:** `UPDATE user SET systemoperator = 0 WHERE id IN (...);` keeping at least one active
  operator (otherwise the installation goes into maintenance, see below). Every change takes effect with the next
  request of the account.

## Protection against lockout and takeover

- An operator account (also an inactive one) can only be opened, changed or deleted by an operator: otherwise a tenant
  administrator could set its password, activate it or move it (`MESSAGES_USER_OPERATOR_PROTECTED`). A tenant
  administrator sees it in the list of its tenant, but its form does not open and so is not locked.
- The last active operator cannot be deactivated (`MESSAGES_USER_LAST_OPERATOR`; locking read against a parallel
  change); the own account cannot be deleted. An administrator moves accounts only into tenants it administers.
- If all operators are lost anyway (e.g. by a direct database change), the whole installation, websites and shops
  included, answers with maintenance until the server operator designates one with the command or the statement above;
  the next request then ends it. This holds where the migration history records 038; a database without that record
  (no history, or a schema imported by hand) stays in operation, and its administrators get no operator rights until
  one is designated (`DEEC_UpdateDatabase::operatorReady()`, [database updates](../tools/updates/DATABASE.md#operator-of-the-installation-after-038)).

## Tenant hierarchy

- Two levels: main tenants (`client.parentid = 0`) and their child tenants. A child shares the contacts and items of its
  parent (`Application_Model_DbTable_Client::modules()`); sales, purchases, processes and statistics stay its own.
- Only the operator places tenants (*Einstellungen › Mandanten*, field *Übergeordneter Mandant*: none or a main tenant,
  chosen by name). The server accepts an existing, undeleted main tenant other than the tenant itself, and only for a
  tenant without children of its own; the checks read the rows with locks in the transaction of the save, so two
  parallel changes cannot form a loop. An unchanged parent is not checked again (`Admin_Model_DbTable_Client`).
- Older installations may have deeper or otherwise invalid assignments. Nothing changes them automatically: such a tenant
  stays editable and shows its current parent, cannot be copied below it, and the operator corrects it by choosing a
  main tenant or none. To find them, read-only:
  `SELECT c.id, c.company, c.parentid FROM client c JOIN client p ON p.id = c.parentid WHERE c.deleted = 0 AND (p.parentid <> 0 OR p.deleted = 1);`
  and tenants pointing to a missing parent:
  `SELECT c.id, c.company, c.parentid FROM client c LEFT JOIN client p ON p.id = c.parentid WHERE c.deleted = 0 AND c.parentid <> 0 AND p.id IS NULL;`
- Such assignments grant no additional rights: an administrator administers its home tenant and the children of it
  (`DEEC_SystemOperator::administers()`); a selected child tenant shows itself only in the tenant administration, not
  children an older assignment gave it (`Admin_Model_DbTable_Client::scopeColumns()`); and an account selects the parent
  of its tenant only if that parent is a main tenant, so it never reaches the data a child parent shares from its own
  parent (`Application_Model_DbTable_Client::getSwitchableClients()`).

## Open decisions

- **E7 (child tenants):** tenant administrators cannot create tenants; the operator creates them and places them in
  the hierarchy. A tenant administrator edits the company data of its tenant and its children.
- **E2 (business data of a parent):** an account of a child tenant may still select the parent for its shared data, as
  before; an administrator of the child has only its user permissions there (see Roles). Whether selecting the parent
  should be limited further (e.g. to the shared contacts and items) is a separate decision.
- **Deactivated tenants:** `client.activated` (switched by the operator) does not stop the login or the selection of the
  tenant; only the shop readiness reads it. Whether a deactivated tenant should lock out its users is a separate decision.
- **Accounts working for several tenants** (`clientuser`, S3.1 WP9) are not part of this step.
