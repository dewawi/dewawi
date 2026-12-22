# Designating the operator after 1.2.0/038 – concept for a simpler path

Status 2026-12-21: option 1 is implemented for 1.2.2 as `tools/designate-operator.php` ([operators](operators.md));
the database statement stays for installations without a terminal. Options 2 and 4 are not implemented. Differences
from the sketch below: without arguments the command lists (no `--list`), it reads `configs/database.ini` like the
application and `tools/migrate.php`'s gate, and it passes the maintenance gate like an ordinary request (it runs
during the maintenance that waits for an operator, any other maintenance or an update start refuses it).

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
2. **Option of the update command (convenience on top of 1, no rule change).** The terminal command the update page
   already shows (`tools/update-hosting.php --command=execute --request=<id>`, and the worker's tick) accepts
   `--operator=<id>`. It validates the account as in option 1 before the run and, only when this run completes 038 and
   no operator exists, marks exactly that account inside the same maintenance before the release. The account is typed
   by the server operator, never pre-filled from the approving session. It covers only the first run of 038; a later
   loss of every operator (for example two operators deleting each other, fixed separately for 1.2.1) still needs
   option 1 or the statement.
3. **Rejected:** designating all administrators, the approving administrator, the first account or the lowest ID
   automatically; lifting maintenance without an operator; a designation field in the user form; any HTTP endpoint or
   recovery path for the designation; new permanent credentials.
4. **Rejected under the current constraint (no designation over HTTP or public routes): proof of server control from
   the browser.** Before 038 the approving administrator would request “designate me”, the page would show a one-time
   code, the server operator would place it below `configs/`, and the next request would designate that account. It
   keeps the server as the source of trust but adds an HTTP step and makes the approving account a pre-filled
   candidate; it could only be reconsidered if the user explicitly lifts that rule.

## Comparison (review 2026-12-21)

| | Statement (today) | 1 Terminal command | 2 Option of the update command | 4 Code from the browser (rejected) |
|---|---|---|---|---|
| Trust anchor | database access | server shell | server shell plus approved request | server file access plus browser session |
| Validates the account | no (the statement's `WHERE`) | yes | yes | yes |
| Covers later loss of all operators | yes | yes | no | yes |
| New entry point | none | CLI only | CLI option | HTTP step, excluded today |
| Steps for the server operator | open a database client | one command | none extra | copy a code |

Binding for every variant (Security review): only explicitly named accounts become operators, nothing designates
automatically, and administrator rights stay as they are. Option 1 was approved for 1.2.2 (see the status above);
option 2 needs a separate approval, and 1.2.1 does not depend on either. Installations that already
designated their operator (such as the production installation updated to 1.2.0) need none of this.

## Conditions for options 1 and 2 (Security review)

- First line `PHP_SAPI === 'cli'`, and the web server denies `tools/`; an HTTP test shows 403 or 404.
- Exactly one numeric account ID, no matching by name or pattern.
- The account must be active, not deleted and an administrator (`admin = 1`); otherwise nothing changes.
- Idempotent; a log line with account ID and time, never a password, DSN or token.
- No stored credentials; database access from the installation configuration as `tools/migrate.php` does.
- Option 2 acts only in the run that completes 038 while no operator exists: an `--operator` left in a worker cron
  line designates nothing on later ticks (test: a second tick after 038 without operator designates nobody).

## Tests a later implementation needs

Inactive, deleted and non-administrator accounts refused; foreign or unknown IDs refused without disclosing other
tenants; exactly one row changed; maintenance ends with the next request; repeated runs are harmless; the command is
unavailable over HTTP; DE/EN messages; MariaDB 10.5 and 10.11.
