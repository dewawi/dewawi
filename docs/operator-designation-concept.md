# Designating the operator after 1.2.0/038 – concept for a simpler path

Status 2026-12-21: concept only, **not implemented**. Changing how operators are designated needs an explicit business
decision; until then the rule of [operators.md](operators.md) applies unchanged: after migration 038 the server
operator designates at least one active administrator with a database statement, and normal operation waits for it.

## Why the explicit step exists

Before 038 every active administrator of every tenant may approve the update, as in 1.1.9. Marking the approving
account, the first account or all administrators automatically would therefore let a child-tenant administrator, or
an account that only happens to come first, take over the installation. The designation must come from whoever
controls the server or its database, not from a role inside the application.

## Current friction

- The server operator needs a database client and the statement from `docs/operators.md`; in hosting panels this is
  often phpMyAdmin, where a wrong `WHERE` affects other accounts.
- Until then the whole installation, websites and shops included, answers with maintenance. Since this change set the
  update page announces this before 038 runs (`updates/operator-notice.phtml`), with the statement and the viewing
  administrator's own account number, so the step can be prepared.

## Options

1. **Terminal command (recommended first step, no rule change).** `php tools/designate-operator.php --user=<id>`
   (same configuration discovery as `tools/update-hosting.php`). It runs only in the CLI, under the account that owns
   the installation files, which is the same trust as the database statement. It
   - accepts only an existing, active, undeleted administrator (`admin = 1`) and shows its user name and tenant;
   - asks for confirmation (or `--confirm`), updates exactly that row in one transaction with a locking read, and
     prints the result; nothing else changes, in particular no `admin` flag;
   - works during the maintenance that waits for the designation (it is part of resolving it) and refuses otherwise
     only where the update gates already refuse (unknown schema, history without 038);
   - with `--list` prints the candidates (ID, user name, tenant) for the server operator only.
   The update page and the terminal message of the update would then name this command next to the SQL statement.
2. **Proof of server control from the browser (needs a business decision).** Before 038, the approving administrator
   requests “designate me”. The page shows a one-time code; the server operator places it in a file below `configs/`
   (or runs option 1 with the code). The next request verifies code, account, expiry and that the account is still an
   active administrator, then designates exactly that account. This keeps the server as the source of trust but makes
   the approving account a pre-filled candidate, so it changes the basic rule and needs approval.
3. **Rejected:** designating all administrators, the approving administrator, the first account or the lowest ID
   automatically; lifting maintenance without an operator; a designation field in the user form.

## Tests a later implementation needs

Inactive, deleted and non-administrator accounts refused; foreign or unknown IDs refused without disclosing other
tenants; exactly one row changed; maintenance ends with the next request; repeated runs are harmless; the command is
unavailable over HTTP; DE/EN messages; MariaDB 10.5 and 10.11.
