# Operator of the installation and tenant administrators

Status 2026-12-19 (development for 1.2.0, migration `1.1.9-1.2.0/036-user-operator.sql`).

## Roles

- **Tenant administrator** (`user.admin = 1`): administers the own tenant (the tenant of the account, read for every
  request) and its child tenants in *Einstellungen*: company data, users and their permissions, websites, templates,
  master data, exports. Like the users of its tenant it can select the own tenant, its children and its parent. In the
  parent, selected for its shared data, it is no administrator: it works with its permissions like any user
  (`Bootstrap` sets the administrator flag of the request by `DEEC_SystemOperator::administers()`).
- **Operator** (`user.admin = 1` and `user.operator = 1`): additionally runs the installation (`DEEC_SystemOperator`):
  updates and database migrations, file storage (all tenants), server information (reduced `phpinfo`: version,
  configuration, extensions; never environment, request headers or variables), the global module table, creating,
  copying and deleting tenants and placing them in the hierarchy, selecting every tenant, website addresses without
  `configs/site.ini` (see [website addresses](site-domain-verification.md)). The operator has no business rights
  beyond those of an administrator in the selected tenant.
- Everything is checked on the server (`Bootstrap`, `Application_Plugin_Acl`, the controllers and the update tools);
  hidden menu entries and buttons only spare refused clicks.

## Assignment

- **Existing installations:** migration 036 marks every account that is an administrator at that moment as operator,
  so nobody who runs the installation today loses access. Until the column exists and while the update fills it, every
  administrator counts as operator; no intermediate step can lock the operators out (the update guards read the same
  rule).
- **New installations:** the first account of `install/config/data.sql` is administrator and operator.
- **New and copied accounts** are never operators. There is deliberately no field in the user form, as for the
  administrator flag itself.
- **Making an administrator a tenant administrator only** (installations with several organizations, e.g. SaaS):
  the operator runs, after a database backup,
  `UPDATE user SET operator = 0 WHERE id IN (...) AND admin = 1;`
  and keeps at least one active operator. `UPDATE user SET operator = 1 WHERE id = ... AND admin = 1;` appoints one.
  Both take effect with the next request of the account.

## Protection against lockout and takeover

- An operator account (also an inactive one) can only be opened, changed or deleted by an operator: otherwise a tenant
  administrator could set its password, activate it or move it (`MESSAGES_USER_OPERATOR_PROTECTED`). A tenant
  administrator sees it in the list of its tenant, but its form does not open and so is not locked.
- The last active operator cannot be deactivated (`MESSAGES_USER_LAST_OPERATOR`; locking read against a parallel
  change); the own account cannot be deleted. An administrator moves accounts only into tenants it administers.
- If all operators are lost anyway (e.g. by a direct database change), the next step is the same SQL statement as
  above, run by whoever administers the database.

## Open decisions

- **E7 (child tenants):** tenant administrators cannot create tenants; the operator creates them and places them in
  the hierarchy. A tenant administrator edits the company data of its tenant and its children.
- **E2 (business data of a parent):** an account of a child tenant may still select the parent for its shared data, as
  before; an administrator of the child has only its user permissions there (see Roles). Whether selecting the parent
  should be limited further (e.g. to the shared contacts and items) is a separate decision.
- **Accounts working for several tenants** (`clientuser`, S3.1 WP9) are not part of this step.
