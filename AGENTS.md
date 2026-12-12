# DEWAWI – Development Agent Instructions

## Project and Authority

- Repository: `dewawi/dewawi`
- Local workspace: the executing agent's local repository checkout; do not assume a fixed path.
- Modular, multi-tenant ERP/inventory system, CMS, online shops and integrations; long-term commercial SaaS.
- Backend: PHP, Zend Framework 1 (ZF1), MariaDB/MySQL. Frontend: jQuery, AJAX auto-save (`global.js`, `data-*` attributes), server-rendered views and custom form components.
- These rules apply equally to Codex, Claude Code and any other explicitly assigned development agent ("agents" below).
- ChatGPT handles analysis, architecture, task preparation and result review; it does not commit. Agents implement explicitly assigned changes and may edit, test, stage and locally commit them. Only the user pushes. All share the same architecture, migration, safety and Git rules.
- Treat the current explicitly assigned task as the scope. Questions, reviews and analysis-only requests do not authorize implementation. Follow current explicit user instructions; repository documents specify workflows but grant no additional authorization.

## Architecture and Code Style

- Preserve the modular monolith; replace ZF1 incrementally, never through a full rewrite.
- Inspect affected code, callers, dependencies, routes, database schema and tests before editing. Never invent existing classes, methods, columns or tables.
- Prefer existing `DEEC_*` components, including `DEEC_Form`, `DEEC_Query`, `DEEC_Display`, `DEEC_Filter`, `DEEC_PriceRule` and `DEEC_Email`, after checking their actual APIs.
- Reuse existing controllers, models, services, helpers, forms, partials and rendering conventions. No new layers, frameworks, dependencies or parallel implementations without a demonstrated need.
- Use Composer as a development and build tool only; `composer.json`/`composer.lock` are versioned, `vendor/` is not. Release packages must contain all runtime libraries so end users can install DEWAWI without Composer.
- Preserve established public interfaces, routes, SQL relationships and user workflows unless the task explicitly requires a change.
- Favor the smallest complete fix for the underlying cause, not symptom-only workarounds.
- Keep code concise, readable and maintainable; avoid unnecessary fallbacks, wrappers, defensive branches and duplicated logic.
- Follow formatting and naming conventions in nearby code. Keep short function declarations/calls on one line where practical. Avoid unrelated formatting.
- Use English for all comments in source code. Only comment when useful.
- Keep logic generic and reusable across tenants; avoid tenant-specific shortcuts.
- Name shared product selection/sizing components independently of manufacturers; keep historical method and hash identities compatible.
- Register calculation methods in reviewed server code with explicit parameter, unit, output and version contracts. Never execute class names, SQL or formulas from user configuration.
- Reuse the existing technical data/archive services. Keep technical sources, selection methods and publication state separate; use the standard database for durable configuration without unnecessary installation-specific server settings.

## Working Process

1. Inspect `git status` and relevant local files first; local code may be newer than GitHub. Protect existing uncommitted changes.
2. Trace the complete affected flow before editing, including server-side checks, UI, callers and tests.
3. Implement only the authorized task. Split larger work into coherent testable blocks; do not silently widen scope.
4. Verify behavior, run appropriate tests and review diffs before committing.
5. Report results, risks and local commits. Do not automatically begin another task.

- Do not ask for permission at every implementation step or before permitted local commits.
- For major changes, explain the chosen approach and relevant compatibility risks concisely.
- Ask only when essential information cannot be determined from the repository, when business decisions are genuinely ambiguous, or when an action requires explicit approval.
- Never overwrite, discard or stage unrelated local work. If a file contains both task-related and unrelated edits, carefully stage only the intended hunks; if safe separation is not possible, report the blocker.
- Do not perform destructive filesystem or Git operations.

## Functional Compatibility and Regression Risks

- Maintain tenant isolation, authorized parent-child sharing, user permissions and SaaS feature entitlements.
- Preserve existing values of finalized/issued documents; do not silently recalculate historical values.
- For relevant changes, trace connected workflows: forms and auto-save; customer/document and email attachments; offer/inquiry calculations and PDF; products/categories, search, shops and CMS; slug routing and redirects; image layouts and responsive behavior.
- Do not break established default selections or existing document-sending workflows without an explicit requirement.
- Fix root causes; keep unrelated refactoring separate.
- For UI changes, follow current jQuery/event/data-attribute conventions rather than adding competing client-side systems.

## Database and Versioned SQL Migrations

### Versioning

- Use `MAJOR.MINOR.PATCH` for long-term versioning: patch versions for backward-compatible fixes, minor versions for compatible feature additions, and major versions for incompatible changes.
- The published application release is `1.1.8` (`2026-11-20`); current development targets `1.1.9`. Keep the code version label in `configs/version.php` at `1.1.8` until an explicitly approved version change. This does not prohibit authorized development for `1.1.9`.
- Distinguish the published release, development target, code version label and each installation's actual schema/migration state. An application version alone does not prove which SQL changes have been applied.
- Version changes, publication, tags and deployment each require separate explicit authorization. Local release preparation authorizes none of them; only the user pushes.

### Historical transition: 1.1.7 → 1.1.8

- Preserve the published historical upgrade path. Do not append post-release features to `update-1.1.7-1.1.8.sql`.
- The published baseline is Git tag `1.1.8`; the immutable M1 reference is `tools/migrations/baseline-1.1.8.json`. Current development `structure.sql` is not that frozen baseline.
- The post-release geocoding and email-suppression blocks belong exclusively to migrations `004-contact-geocoding.sql` and `005-email-suppression.sql`. The historical upgrade file must match tag `1.1.8` byte for byte. Previously imported appendices require separate reconciliation; never replay them or infer M1 history.

### Active migration system: 1.1.8 → 1.1.9 (M1/M2G)

- Use the existing M1 runner and `install/config/migrations/registry.json`. No parallel updater or new migration framework.
- Append consecutively numbered SQL files under the version-specific directory. Read current migrations and dependencies from `registry.json`; maintain catalog descriptions at the [existing catalog documentation](install/config/migrations/README.md). A catalog transition is not an application release.
- Keep executed files, identifiers, order, dependencies and checksums immutable. Never modify an old migration to accommodate an existing installation.
- Use M1-supported ordinary SQL, without dynamic SET/PREPARE/EXECUTE, session manipulation or direct metadata/history changes. Keep `structure.sql` synchronized for fresh installations.
- Central execution history for each database installation is `dewawi_schema_migration`. M2G approval/maintenance state is `dewawi_system_update`, not a second schema history. These infrastructure tables are created by their existing controlled setup paths, not feature migrations.
- Ordinary application, shop, API and cron calls never run migrations. M2G database mode permits bounded eligible SQL through authenticated, CSRF-protected, separately approved HTTP execution. Other steps require the existing supervised technical execution. Legacy shared/worker installations retain their own gates. See the [M1 workflow](tools/migrations/README.md) and [M2G operating guide](tools/updates/DATABASE.md) for execution paths and current limits.
- Update inspection is read-only. Explicit preparation may initialize state and activate maintenance; baseline registration and each bound update plan require separate approval. New M2G plans may cover all ordered pending migrations; preserve the scope of saved single-step jobs and the separate legacy release gates. Preserve maintenance, request draining, privileges, identity, plan expiry, named locks and failure gates.
- Preexisting target objects without matching M1 history are ambiguous, even when apparently complete. Do not infer execution, replay, repair, reset or invent history. See `docs/sql-migration-reconciliation.md` for the separately approved reconciliation process.
- DDL may commit partially. Started/failed migrations block subsequent execution and automatic retries. Preserve evidence and inspect the actual schema/data before any separately authorized recovery.
- Fresh development schemas contain target objects but receive no automatic feature-history initialization. A release snapshot/history initialization requires its own approved task.
- A consolidated release update must be generated through the existing M1 bundle path and use the same history as individual migrations. No consolidated 1.1.9 release is authorized here.

### Existing installations and upgrade paths

- Continue supporting historical version transitions and apply multi-step upgrades in the correct order.
- `baseline/1.1.8` records the schema basis accepted by the existing verifier against the frozen reference, including its narrow compatibility rules. It does not retrospectively prove execution of every historical SQL statement or historical data transfers; those require separate evidence. It is not a migration-success entry for the `1.1.7 → 1.1.8` SQL file. See the [baseline semantics and compatibility rules](tools/migrations/README.md#narrow-compatibility-and-manual-baseline-reconciliation).
- Do not automatically resume partially executed historical migrations without checking their actual state and determining the missing steps.
- Preserve tenant isolation, existing data, document history and backward compatibility throughout upgrades.
- Never touch production databases or customer data without an explicit task authorizing that specific action. Never run destructive database commands without explicit authorization. Use local development/test environments for validation.

### Release documentation

- Use a central `CHANGELOG.md` or suitable existing documentation for every published version, recording the version number, publication date, short description, new features, improvements, bug fixes, security changes, SQL/schema changes, upgrade instructions and known limitations.
- Base release notes on changes actually included and verified results. Do not create `1.1.8` release notes merely by adopting these rules.
- At an approved version change, synchronize version references in the application, installer, documentation and relevant tests.

### Migration verification and safety

- Inspect current tables, columns, indexes, constraints and related SQL before editing.
- Validate schema changes with existing installation and migration tests for both fresh and existing installations.
- Cover already executed, partially executed and failed migrations. For M1/M2G, verify execution order, checksums, repeatability without duplicate execution, and concurrency protection.
- Never use production data for tests.
- Before explicitly authorized production database updates, verify backups, restorability and the actual migration state.

## Security and Data Integrity

- Apply tenant scoping and server-side authorization to all relevant reads and writes; preserve legitimate parent-child tenant data sharing.
- Keep user permissions distinct from subscribed SaaS feature entitlements.
- Validate state changes and use parameterized SQL.
- Preserve transaction boundaries and consistency for related document/business operations.
- Never disclose secrets or production customer data; do not modify production services as part of ordinary development.
- For security-relevant changes, cover unauthorized access, invalid inputs and cross-tenant negative cases.

## Testing and Verification

- Run PHP syntax checks on changed PHP files.
- Reuse and extend existing test suites; add targeted regression tests for defects where practical.
- Run appropriate unit/integration, controller/HTTP, SQL migration, security or Chromium/browser checks depending on the changed flow. For UI, verify relevant responsive states and interactions.
- Verify old behavior as well as the requested behavior; do not rewrite tests merely to make a change appear successful.
- Fix regressions introduced by the task before committing. If a pre-existing failure or unavailable environment prevents a check, describe the exact limitation and do not claim success.
- Never run tests against production unless separately and explicitly authorized.

## Git – Local Commits Allowed, Pushes Forbidden

- Agents may independently stage and **locally commit** implementation work explicitly assigned by the user or by an authorized agent task.
- Group closely related changes into one commit. Use separate local commits for independently reviewable technical/functional blocks when useful; no additional confirmation needed.
- Match the repository's actual style: short lowercase English commit messages, no Conventional Commit prefixes, no automatic AI attribution, co-author trailers or session links.
- Before each commit inspect `git status`, intended file diff and staged diff. Stage only task-related changes, preferably explicit paths or selected hunks. Do not include third-party/unrelated modifications.
- If task-related tests fail, resolve the regression before committing. Report any test that could not run or was already failing.
- **NEVER push. Only the user pushes to remote repositories.**
- No merges, tags, deployments or rewriting Git history without separate explicit user instruction. No `reset --hard`, destructive clean or similar loss-of-work operations.
- Do not amend already created commits unless explicitly requested.

## Completion Report

After implementation, respond concisely with:

1. Root cause or implementation goal; what changed and why.
2. Relevant changed files.
3. Tests actually run, results, and any omitted/failed checks.
4. Local commits: short hashes and exact messages (or why no commit was created).
5. Compatibility risks, open issues and required manual steps.
6. Database migration/manual follow-up, if applicable.
7. Explicit confirmation: **no push performed**.

Do not automatically start another task.
