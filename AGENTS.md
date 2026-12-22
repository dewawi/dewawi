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
- Reuse existing controllers, models, services, helpers, forms, partials and rendering conventions. No new layers, frameworks, dependencies or parallel implementations without a demonstrated need; in the UI this includes competing client-side systems besides the current jQuery/event/`data-*` conventions.
- Use Composer as a development and build tool only; `composer.json`/`composer.lock` are versioned, `vendor/` is not. Release packages must contain all runtime libraries so end users can install DEWAWI without Composer.
- Preserve established public interfaces, routes, SQL relationships and user workflows unless the task explicitly requires a change.
- Fix the underlying cause with the smallest complete change, not a symptom-only workaround. Keep unrelated refactoring separate.
- Keep code concise, readable and maintainable; avoid unnecessary fallbacks, wrappers, defensive branches and duplicated logic.
- Follow formatting and naming conventions in nearby code. Keep short function declarations/calls on one line where practical. Avoid unrelated formatting.
- Keep logic generic and reusable across tenants; avoid tenant-specific shortcuts.
- Name shared product selection/sizing components independently of manufacturers; keep historical method and hash identities compatible.
- Register calculation methods in reviewed server code with explicit parameter, unit, output and version contracts. Never execute class names, SQL or formulas from user configuration.
- Reuse the existing technical data/archive services. Keep technical sources, selection methods and publication state separate; use the standard database for durable configuration without unnecessary installation-specific server settings.

### Language

- Source code comments and commit messages are English. Only comment when useful.
- Continue each existing document in its current language (for example, `CHANGELOG.md` is German). Do not translate existing documents in bulk.
- Maintain user-facing texts in every supported language (`languages/de_DE`, `languages/en_US`).

## Working Process

1. Inspect `git status` and relevant local files first; local code may be newer than GitHub. Protect existing uncommitted changes.
2. Trace the complete affected flow before editing, including server-side checks, UI, callers and tests.
3. Implement only the authorized task. Split larger work into coherent testable blocks; do not silently widen scope.
4. Verify behavior, run appropriate tests and review diffs before committing.
5. Report results, risks and local commits. Do not automatically begin another task.

- Do not ask for permission at every implementation step or before permitted local commits.
- For major changes, explain the chosen approach and relevant compatibility risks concisely.
- Ask only when essential information cannot be determined from the repository, when business decisions are genuinely ambiguous, or when an action requires explicit approval.
- Never overwrite, discard or stage unrelated local work. Do not perform destructive filesystem or Git operations.

## Shared Working Copy

Several agent sessions may work in the same checkout. Use the existing cross-session messages to coordinate; no additional tooling is needed.

- Any number of sessions may read, analyze and test in isolated copies (see [tests/README.md](tests/README.md)) at the same time.
- Only one session writes at a time. Announce the start of a write window with the files or areas involved, and announce its end with the resulting commits. Simultaneous writing is an explicitly agreed exception with separate, named files or areas.
- Before changing a file another session owns or is working on (test harnesses, shared CSS/JS, `CHANGELOG.md`, catalogs), inform that session.
- Never reset, discard, stage or commit another session's uncommitted or staged changes. If they block your work, ask the owning session.
- Agree new migration numbers with the update/migration session before using them.

## Functional Compatibility and Regression Risks

- Preserve existing values of finalized/issued documents; do not silently recalculate historical values.
- For relevant changes, trace connected workflows: forms and auto-save; customer/document and email attachments; offer/inquiry calculations and PDF; products/categories, search, shops and CMS; slug routing and redirects; image layouts and responsive behavior.
- Do not break established default selections or existing document-sending workflows without an explicit requirement.

## User Experience and Interface Design

- Treat usability, simplicity and efficient workflows as mandatory quality requirements, not optional improvements after implementation. Design from the perspective of the actual user and their business objective rather than exposing the internal technical implementation.
- Keep common workflows as simple and direct as possible. Minimize unnecessary clicks, manual inputs, confirmations, navigation steps and configuration requirements. Do not introduce new options or mandatory fields without a demonstrated user or business need.
- Reuse existing, authoritative and appropriately authorized data. Automatically derive, populate and validate information whenever this can be done reliably. Never ask users to re-enter information already available to the system. Never invent missing business data or silently assume ambiguous values.
- Use progressive disclosure: show essential information and primary actions first. Group related information logically. Keep advanced settings, technical details, diagnostics, identifiers, revision history and uncommon options accessible when needed without overwhelming the normal workflow.
- Use sensible, safe and context-appropriate defaults. Show conditional fields only when relevant. Avoid forcing users to configure technical implementation details that the application can determine itself. Preserve meaningful user control and authorized advanced configuration.
- Perform technical validation and prerequisite checks automatically wherever reliable and permitted. Ask for confirmation only where a genuine decision, material risk, legal requirement or necessary external verification exists; prefer undo or a clear result over a routine confirmation dialog. Never weaken existing authorization, approval, backup, restoration, migration, publication or integrity safeguards for convenience. Never fabricate evidence of successful checks.
- Use concise, understandable and actionable user-facing language. Clearly explain what happened, what is missing and what the user should do next. Keep internal codes, raw exceptions, database identifiers and implementation terminology (for example table names or internal component names) out of ordinary interfaces; where a technical term is unavoidable, explain it in plain words. Provide technical diagnostic details separately to authorized users.
- Establish a clear visual hierarchy. Emphasize important results, current status and primary actions. Avoid excessive cards, repetitive status messages, oversized forms, unnecessary explanatory text and unstructured lists. Use compact tables, meaningful summaries, search and filters where appropriate.
- For public websites, shops and selection tools, prioritize information relevant to customers and purchasing decisions. Present meaningful product data, units, operating conditions, limitations and clear next actions. Do not expose internal technical details unnecessarily or hide material limitations.
- Reuse established DEWAWI rendering, form, navigation, table, button and styling conventions. Maintain consistent behavior across modules, responsive layouts, accessible labels, keyboard operation and readable visual states.
- Simplicity must reduce user effort without sacrificing correctness, security, existing data, business rules or necessary transparency.

## Database and Versioned SQL Migrations

### Versioning

- DEWAWI uses one continuous development line on `master`. The next release is `1.2.2`; it contains every fix, security correction, optimization, improvement and feature that is completed, integrated and sufficiently verified at release acceptance. This deliberately departs from strict Semantic Versioning (no separation of patch and minor releases); version numbers still increase monotonically, and incompatible changes still require a major version.
- `1.3.0` remains a later, larger development milestone; it is not the target of current work unless the user assigns it.
- The last published release is `1.2.1` (`2026-12-21`, tag `1.2.1` on commit `11fb0f36`). Its tag sources kept the code version label `1.2.0` and contain no snapshot reference; the snapshot reference `tools/migrations/snapshots/1.2.1.json` and the label `1.2.1` were added on `master` afterwards (2026-12-22), and the 1.2.1 installation package and consolidated update were built from the tag plus exactly these two files and verified, but not published: 1.2.1 is released only as the source code archive of its tag (see `docs/release-1.2.1.md`). The tag is never moved. `configs/version.php` stays `1.2.1` until a version change is explicitly approved; an installation running later `master` commits shows `1.2.1`.
- Distinguish the published release, the next release, the code version label and each installation's actual schema/migration state. An application version alone does not prove which SQL changes have been applied.
- Version changes, publication, tags and deployment each require separate explicit authorization. Local release preparation authorizes none of them; only the user pushes.

### Changes and release scope

- All sessions develop on `master`. No release branches, cherry-picks or duplicate maintenance of the same change.
- Commit completed changes in traceable single commits. Keep fixes and features in separate commits, with a subject that names the corrected or added behavior.
- Record each change that reaches a release (application, package, installer, upgrade or documented behavior) under `Unreleased` in `CHANGELOG.md`, with fixes, security corrections, improvements and new features under their own headings. Test-only changes need no entry.
- Only completed, integrated and verified changes go into a release; the single development line does not relax this. Unfinished work and changes with open security or data-integrity problems stay out of the release.
- Release acceptance runs on one defined, integrated `master` commit, agreed with all sessions before the acceptance tests start.

### Published transitions

The transitions below are published and immutable, including file identities, content, order, dependencies, checksums, snapshot references and consolidated bundles. Never append to a published transition.

- `1.1.7 → 1.1.8`: the published baseline is Git tag `1.1.8`; the immutable M1 reference is `tools/migrations/baseline-1.1.8.json`; the current development `structure.sql` is not that frozen baseline. `install/config/update-1.1.7-1.1.8.sql` must match tag `1.1.8` byte for byte; never append to it. The post-release geocoding and email-suppression blocks belong exclusively to migrations `004-contact-geocoding.sql` and `005-email-suppression.sql`. Previously imported appendices require separate reconciliation; never replay them or infer M1 history.
- `1.1.8 → 1.1.9`: release `1.1.9` contains migrations `1.1.8-1.1.9/001`–`007`, the snapshot reference `tools/migrations/snapshots/1.1.9.json` and the consolidated bundle `update-1.1.8-1.1.9.sql`.
- `1.1.9 → 1.2.0`: release `1.2.0` contains migrations `1.1.9-1.2.0/001`–`038`, the snapshot reference `tools/migrations/snapshots/1.2.0.json` and the consolidated bundle `update-1.1.9-1.2.0.sql` (SHA-256 `07cddde5ad0fef8e0f4dc60c75c904c07456f4afbb77fb852e3fbfcaa4c67185`). Never add `039` or any later step to it.
- `1.2.0 → 1.2.1`: release `1.2.1` contains migration `1.2.0-1.2.1/001`; its snapshot reference `tools/migrations/snapshots/1.2.1.json` was added on `master` after the tag, and the consolidated bundle `update-1.2.0-1.2.1.sql` (SHA-256 `99feadb890b1d6e55f00803ec66afdc8f84cf9f17516770d3cd0a29ef03350d9`) was built but not published. There is no published installation package; fresh installations from the tag's source archive receive no migration history (see `docs/upgrade-1.2.2.md`). Never add `002` or any later step to it.

### Migration system after 1.2.0 (M1/M2G)

- The open development transition is `1.2.1-1.2.2`, opened by the update/migration session together with its first real migrations; that session assigns the numbers and the order of further migrations of the development line.
- Never create a transition in advance, empty migrations or placeholder catalog entries. Transitions form one consecutive chain.
- Use the existing M1 runner and `registry.json`. No parallel updater or new migration framework.
- Append consecutively numbered SQL files under the version-specific directory. Read current migrations and dependencies from `registry.json`; maintain catalog descriptions at the [existing catalog documentation](install/config/migrations/README.md). A catalog transition is not an application release.
- Keep executed files, identifiers, order, dependencies and checksums immutable. Never modify an old migration to accommodate an existing installation.
- Use M1-supported ordinary SQL, without dynamic SET/PREPARE/EXECUTE, session manipulation or direct metadata/history changes. Keep `install/config/structure.sql` synchronized for fresh installations.
- Central execution history for each database installation is `dewawi_schema_migration`. M2G approval/maintenance state is `dewawi_system_update`, not a second schema history. These infrastructure tables are created by their existing controlled setup paths, not feature migrations.
- Ordinary application, shop, API and cron calls never run migrations. M2G database mode permits bounded eligible SQL through authenticated, CSRF-protected, separately approved HTTP execution. Other steps require the existing supervised technical execution. Legacy shared/worker installations retain their own gates. See the [M1 workflow](tools/migrations/README.md) and [M2G operating guide](tools/updates/DATABASE.md) for execution paths and current limits.
- Update inspection is read-only. Explicit preparation may initialize state and stores a draft plan; preparation and approval activate no maintenance. Maintenance begins only with the started execution (start marker, bounded drain on the exclusive gate, rechecks, durable acceptance) and ends automatically only after verified success of an execution start; older, foreign, failed or unclear maintenance stays. Baseline registration and each bound update plan require separate approval. New M2G plans may cover all ordered pending migrations; preserve the scope of saved single-step jobs and the separate legacy release gates. Preserve maintenance, request draining, privileges, identity, plan expiry, named locks and failure gates.
- Preexisting target objects without matching M1 history are ambiguous, even when apparently complete. Do not infer execution, replay, repair, reset or invent history. See `docs/sql-migration-reconciliation.md` for the separately approved reconciliation process.
- DDL may commit partially. Started/failed migrations block subsequent execution and automatic retries. Preserve evidence and inspect the actual schema/data before any separately authorized recovery.
- Fresh installations of release sources register the matching verified snapshot reference. Fresh development schemas with unreleased changes receive no automatic feature-history initialization. A new release snapshot (e.g. `snapshot/1.2.2`) is generated only within an approved release task; never regenerate a published snapshot.
- A consolidated release update must be generated through the existing M1 bundle path and use the same history as individual migrations, only within an approved release task.

### Existing installations and upgrade paths

- Continue supporting historical version transitions and apply multi-step upgrades in the correct order.
- `baseline/1.1.8` records the schema basis accepted by the existing verifier against the frozen reference, including its narrow compatibility rules. It does not retrospectively prove execution of every historical SQL statement or historical data transfers; those require separate evidence. It is not a migration-success entry for the `1.1.7 → 1.1.8` SQL file. See the [baseline semantics and compatibility rules](tools/migrations/README.md#narrow-compatibility-and-manual-baseline-reconciliation).
- Do not automatically resume partially executed historical migrations without checking their actual state and determining the missing steps.
- Preserve existing data, document history and backward compatibility throughout upgrades.
- Inspect current tables, columns, indexes, constraints and related SQL before editing. Validate schema changes with the existing installation and migration tests for fresh and existing installations, including already executed, partially executed and failed migrations; for M1/M2G verify execution order, checksums, repeatability without duplicate execution and concurrency protection.
- Before explicitly authorized production database updates, verify backups, restorability and the actual migration state.

### Release documentation

- `CHANGELOG.md` records every published version: version number, publication date, short description, new features, improvements, bug fixes, security changes, SQL/schema changes, upgrade instructions and known limitations.
- Summarize each change by its benefit and essential effect in a few lines and link the detailed documentation; put extensive operating and implementation details in `docs/` or the relevant README, not in the changelog. Never drop upgrade prerequisites, security changes or known limitations.
- Base release notes on changes actually included and verified results. Leave the entries of published versions unchanged.
- At an approved version change, synchronize version references in the application, installer, documentation and relevant tests.

## Security and Data Integrity

- Maintain tenant isolation, authorized parent-child sharing, user permissions and SaaS feature entitlements. Apply tenant scoping and server-side authorization to all relevant reads and writes.
- Keep user permissions distinct from subscribed SaaS feature entitlements.
- Validate state changes and use parameterized SQL.
- Preserve transaction boundaries and consistency for related document/business operations.
- Never touch production databases, production services or customer data, and never run destructive database commands, without an explicit task authorizing that specific action. Never disclose secrets or production customer data; never use production data for tests.
- For security-relevant changes, cover unauthorized access, invalid inputs and cross-tenant negative cases.

## Testing and Verification

- Run PHP syntax checks on changed PHP files.
- Reuse and extend existing test suites; add targeted regression tests for defects where practical.
- Run appropriate unit/integration, controller/HTTP, SQL migration, security or Chromium/browser checks depending on the changed flow.
- For user-facing changes, verify the complete common workflow from the perspective of the intended user, including relevant desktop and mobile layouts, loading, empty, success, validation and error states. Check information hierarchy, unnecessary inputs and confirmations, appropriate defaults and consistency with existing DEWAWI interfaces. Use real browser checks and visual inspection where appropriate, at least once through the real front controller (`index.php` with bootstrap); passing technical tests alone does not establish good usability.
- Verify old behavior as well as the requested behavior; do not rewrite tests merely to make a change appear successful.
- Fix regressions introduced by the task before committing. If a pre-existing failure or unavailable environment prevents a check, describe the exact limitation and do not claim success.
- Run tests only in disposable local environments. Each run uses its own temporary directory, database server (data directory, `--tmpdir`, socket, PID file, no network) and free ports, and cleans up only its own processes and files. Follow [tests/README.md](tests/README.md) for isolated test copies and the shared test lock.

## Git – Local Commits Allowed, Pushes Forbidden

- Agents may independently stage and **locally commit** implementation work explicitly assigned by the user or by an authorized agent task.
- Group closely related changes into one commit. Use separate local commits for independently reviewable technical/functional blocks when useful; no additional confirmation needed.
- Commit messages: a short English subject in lowercase, ideally no longer than about 72 characters, without Conventional Commit prefixes, AI attribution, co-author trailers or session links. Put further technical explanation in the message body when needed.
- Commit only your own assigned changes. In a shared working copy, hold the commit lock across staging, staged-diff review and commit (see [tests/README.md](tests/README.md#commit-lock)):
  - Check `HEAD` and the index first. If the index holds anything you did not stage, stop and coordinate; never unstage or overwrite it.
  - Stage explicit paths, or only your own hunks (`git add -p`) when a file also contains other changes. If safe separation is not possible, report the blocker.
  - Review `git diff --cached` and confirm that it contains exactly your changes, then commit. `git commit -- <paths>` commits the whole working-tree state of those paths, including other sessions' unstaged edits, so it is no substitute for this check.
- **NEVER push. Only the user pushes to remote repositories.**
- No merges, tags, deployments or rewriting Git history without separate explicit user instruction. No `reset --hard`, destructive clean or similar loss-of-work operations. Do not amend already created commits unless explicitly requested.

## Completion Report

After implementation, respond concisely with:

1. Root cause or implementation goal; what changed and why.
2. Relevant changed files.
3. Tests actually run, results, and any omitted/failed checks.
4. For user-facing changes: usability impact and the UI checks actually performed (browser, layouts, states).
5. Local commits: short hashes and exact messages (or why no commit was created).
6. Compatibility risks, open issues and required manual steps.
7. Database migration/manual follow-up, if applicable.
8. Explicit confirmation: **no push performed**.

Do not automatically start another task.
