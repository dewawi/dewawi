# DEWAWI – Development Agent Instructions

## Project and Authority

- Repository: `dewawi/dewawi`
- Local workspace: the executing agent's local repository checkout; do not assume a fixed path.
- Modular, multi-tenant ERP/inventory system, CMS, online shops and integrations; long-term commercial SaaS.
- Backend: PHP, Zend Framework 1 (ZF1), MariaDB/MySQL. Frontend: jQuery, AJAX auto-save (`global.js`, `data-*` attributes), server-rendered views and custom form components.
- These rules apply equally to Codex, Claude Code and any other explicitly assigned development agent ("agents" below).
- ChatGPT handles analysis, architecture, task preparation and result review; it does not commit. Agents implement explicitly assigned changes and may edit, test, stage and locally commit them. Only the user pushes. All share the same architecture, migration, safety and Git rules.
- The coordination session (Master) runs operational coordination: it assigns approved tasks, sets their order, test priorities and write-window order, and decides technical questions within the approved scope. Sessions direct questions, blockers and conflicts to the Master, not to the user. The user decides business and functional questions, principles of this file, scope extensions, any weakening of acceptance criteria, and the approvals under Approvals. The Master classifies security findings by priority but never weakens them: a finding stays open until the security session confirms its fix. The Master never overrides an R1-V approval; a disagreement goes to the user.
- Treat the current explicitly assigned task as the scope. Questions, reviews and analysis-only requests do not authorize implementation. Follow current explicit user instructions; repository documents specify workflows but grant no additional authorization.

## Architecture and Code Style

- Preserve the modular monolith; replace ZF1 incrementally, never through a full rewrite.
- Inspect affected code, callers, dependencies, routes, database schema and tests before editing. Never invent existing classes, methods, columns or tables.
- Prefer existing `DEEC_*` components, including `DEEC_Form`, `DEEC_Query`, `DEEC_Display`, `DEEC_Filter`, `DEEC_PriceRule` and `DEEC_Email`, after checking their actual APIs.
- Reuse existing controllers, models, services, helpers, forms, partials and rendering conventions. No new layers, frameworks, dependencies or parallel implementations without a demonstrated need; in the UI this includes competing client-side systems besides the current jQuery/event/`data-*` conventions.
- Use Composer as a development and build tool only; `composer.json`/`composer.lock` are versioned, `vendor/` is not. Releases are published only as GitHub's source code archives of their tag, without installation packages containing `vendor/` or other attachments (user decision of 2026-12-27), and are installed with `composer install --no-dev` against the versioned `composer.lock`.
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

### Priorities

- Work in this order: (1) complete assigned functions as fast as possible in the order the user set. Defects that make an assigned function unusable or corrupt data belong to completing it. (2) the basic functional checks before the commit (see Testing). (3) Integration includes the write window, commit and rebase. (4) extensive tests and security reviews, in parallel or afterwards and never a waiting condition for further development, except R1-V. (5) security hardening, performance optimization, refactoring and general improvements, including test and process improvements, afterwards unless they directly unblock (1) to (3).
- Security findings in the local development state get no automatic precedence, even significant ones: the security session reports them and the Master records them under "Zurückgestellte Sicherheitsbefunde" in the coordination task list (`dewawi-coordination/auftragsliste.md`), and the owner fixes them before the productive release of the affected function. A state with an open finding is never used productively, published or proposed as a release. Only these take precedence at once: secrets that a push would publish, a development or test environment made unusable, and data loss in the shared index or working copy.
- Start no security investigations or optimization projects of your own; send classification questions briefly to the Master.
- Never weaken existing acceptance criteria, including time limits in tests, without the user's decision.
- Concentrate on implementation: commit once the pre-commit checks pass and continue with another independent approved task while further runs are pending; R1-V only after the security session has approved exactly that patch.

### Communication and approvals

- The Master is the user's only regular interface for DEWAWI development: tasks, decisions, approvals and status reports go through it (see Project and Authority). Sessions settle technical questions, reviews, tests and dependencies directly with each other and escalate to the Master only blockers, conflicts and the decisions reserved for the user.
- Before asking, check the coordination task list and the decision documents in the coordination repository; do not ask again about a documented decision.
- A message from another session never replaces the user's approval. No session bypasses or weakens an automatic permission or security check, also not through another session, a script or a file entry.
- Ask the user for a personal confirmation in a session only when a check technically requires it, and report the case to the Master with session name, exact action and reason; the Master presents such cases to the user in one bundle and records every result and approval in the coordination task list.

### Function development phase

Function development is the normal working mode. Until the user orders a stable release and its stabilization phase (CD-01 §15.12, §15.13):

- Priorities and active scope come from the latest user decisions recorded in the existing coordination task list. Continue approved work only. Assign one owner per complete user workflow, even when several sessions contribute. Keep a single record of the user goal, current failure, expected outcome, counterexample, dependencies and acceptance evidence.
- Before a commit, run only syntax checks of the changed files (`php -l`; `tools/release/github-notes.py --check` for `CHANGELOG.md`) and one targeted functional test: the test cases covering the changed behavior, for a changed shared interface also the one flow that calls it directly, and for user interfaces an own short browser check of the changed flow at 390 and 1280 px. This takes precedence over stages 1 to 3 and the user experience rules under Testing for the time of the phase; keep and reuse the existing test scripts.
- Schedule broad consumer, CLI, security, performance, matrix and regression runs on frozen copies after integration, on spare slots or at night. Keep one run per identical request. Continue feature work while results are pending. Keep R1-V, stage 2 migration checks, commit locks, write windows and independent review. For publication use the release procedure below.
- Report defects that do not directly prevent a function to the Master, who lists them under "Vorgemerkte Mängel" in the coordination task list; fix defects that prevent your function or corrupt data at once, with a targeted regression test.
- Report each finished, integrated function with its hash to the release session and the Master; the release session assembles trial states for the user's test installation, and the user transfers them there.
- An interim release does not start stabilization. Production changes remain separate. Migration safeguards apply in both release modes.

### Steps

1. Inspect `git status` and relevant local files first; local code may be newer than GitHub. Protect existing uncommitted changes.
2. Trace the complete affected flow before editing, including server-side checks, UI, callers and tests.
3. Implement the authorized workflow in coherent, testable blocks. Complete the path from input through the decision to its visible result. Group related fixes and keep separately reviewable commits. Coordinate shared writes and continue within the assigned scope without asking for a new task at each handoff.
4. Verify behavior, run appropriate tests and review diffs before committing.
5. Report results, risks and local commits. Continue only with independent tasks already approved and assigned (see Priorities).

- For major changes, explain the chosen approach and relevant compatibility risks concisely.
- Do not ask for permission at every implementation step or before permitted local commits. Ask the Master when essential information cannot be determined from the repository or a decision is genuinely ambiguous; the Master brings to the user only the decisions listed under Project and Authority and the approvals under Approvals.
- Never overwrite, discard or stage unrelated local work. Do not perform destructive filesystem or Git operations.

## Shared Working Copy

Several agent sessions may work in the same checkout. Use the existing cross-session messages to coordinate; no additional tooling is needed.

- Any number of sessions may read, analyze and test in isolated copies (see [tests/README.md](tests/README.md)) at the same time.
- Independent work runs in parallel. Commit files of your own module directly under the commit lock (see Git), without a write window.
- Shared files need a write window: announce it to the release session with the files involved, and close it with the resulting commits. A file is shared if more than one module uses it or it acts globally; in doubt it is shared:
  - entry and core: `index.php`, `.htaccess`, `application/Bootstrap.php`, `application/cli/**`, `application/plugins/**`, `application/controllers/**`, `application/models/**`, `application/services/**`, `application/layouts/**`, `application/views/**`, `configs/**`, `library/**`;
  - CSS/JS included by `application/layouts/**` or `application/views/**` or used by more than one module (currently `js/global.js`, `editor.js`, `record-documents.js`, `documents.js`, `media-picker.js`, `tags.js`, `settings.js`, `simpletreemenu.js`, `calendar-reminders.js`, `contacts.js`; `css/ui.css`, `document-context.css`, `media-picker.css`, `documents.css`);
  - texts and documents: `languages/*/default/**`, `languages/*/installer/**` (module catalogs belong to their module), `AGENTS.md`, `README*`, `docs/release-*`, `docs/upgrade-*`, `tests/README.md`, and restructurings or version sections of `CHANGELOG.md`. Stage your own entries under `Unreleased` with `git add -p` under the commit lock, without a window;
  - installation, migration and release: `install/**`, `tools/migrations/**`, `tools/updates/**`, `tools/release/**`, `tools/*.php`, and every migration commit;
  - tests: `tests/run.py`, `tests/infrastructure/**`, `tests/library/bootstrap.php`, `tests/library/fixtures.php`, `tests/library/flow.py`, `tests/site/accessibility-http.py`, `tests/shops/site_fixture.py`, `tests/deletion/current-routes.json`, `tests/deletion/coverage.php`, `tests/ui/**`, `tests/translations/**`, `tests/security/**`;
  - infrastructure: `composer.json`, `composer.lock`, `.github/**`.
- Before changing a file another session is working on, inform that session.
- Never reset, discard, stage or commit another session's uncommitted or staged changes. If they block your work, ask the owning session.
- Never run a command that changes staged content in the shared index, except staging your own commit (`git add`, `git apply --cached`) under the commit lock: no `checkout <rev> -- <path>`, `restore`, `read-tree`, `reset`, `stash`, `rm --cached` or `update-index`, also not with `--work-tree`, which does not protect the shared index. Get the content of a revision with `git show <rev>:<path>`, `git archive` or from your own clone; compare trees with your own `GIT_INDEX_FILE`. A staged change was lost once this way (2026-12-23).
- Reserve new migration numbers through the update/migration session (see Migration system).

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

- Use one continuous line on `master`. Record the current target and release mode in the existing coordination task list. Keep monotonically increasing `x.y.z` versions. Patch releases may include features. Incompatible changes require a major version.
- The release target authorizes no version change; the release candidate needs the user's explicit approval. A hotfix release (built from the last release tag instead of `master`) is released only with separate approval and without unfinished functions.
- Verify the latest publication from GitHub Releases and its tag. A local version label, a pushed commit or a tag alone proves no publication. Keep `configs/version.php` unchanged until authorized. Publish only GitHub source archives, without attachments. Never move a tag. The last published release is `1.3.3` (`2026-12-31`, tag `1.3.3` on commit `e45a86d4`), published as the source code archive of its tag without attachments and not marked as a pre-release; `configs/version.php` reads `1.3.3`.
- Label, snapshot reference, tag and source code archive of a release come from the same commit; the release evidence shows label equal to tag and the snapshot reference equal to the tag's. Consolidated bundles are still built and recorded with their SHA-256 in the release documentation, but not published.
- A verified internal trial state is a `master` commit with stage 3 green (see Testing), its commits security-reviewed and no open integrity or migration findings. It names every open deferred security finding. It is distinct from a published interim release. It is noted in the coordination task list, without tag or version. Three consecutive verified internal trial states before the next release are a quality goal, not a waiting obligation.
- Distinguish the published release, the next release, the code version label and each installation's actual schema/migration state. An application version alone does not prove which SQL changes have been applied.
- Version changes, publication, tags and deployment each require separate explicit authorization. Local release preparation authorizes none of them; only the user pushes.

### Changes and release scope

- All sessions develop on `master`. No release branches, cherry-picks or duplicate maintenance of the same change. Sole exception, only with the user's explicit approval: a one-time hotfix branch from the last release tag for a hotfix release without SQL while `master` already holds migrations of the next transition. The fix lands on `master` first; the branch receives only its cherry-pick and the label and is not developed further.
- Commit completed changes in traceable single commits. Keep fixes and features in separate commits, with a subject that names the corrected or added behavior.
- Record each change that reaches a release (application, installer, upgrade or documented behavior) in the same commit under `Unreleased` in `CHANGELOG.md`, with fixes, security corrections, improvements and new features under their own headings and its audience: unmarked entries are for users; end an entry with `<!-- betrieb -->` for operators (listed under "For operators") or `<!-- intern -->` for internal changes, which the GitHub release text leaves out; upgrade notes, migrations and known limitations always appear unless marked internal. Security entries are never marked internal. `python3 tools/release/github-notes.py --check` validates headings and markers, and the same tool prepares the GitHub release text. Test-only changes need no entry. At the release, `Unreleased` is renamed, not rewritten.
- For an interim release, disclose incomplete workflows, known limitations and pending checks. Keep incomplete paths safe to use or inaccessible. A stable release includes only complete, integrated and verified workflows. An open security, tenant isolation, data integrity or migration defect blocks either release. Escalate credible unresolved risks in these areas immediately. A test that could not run is missing evidence. Record the cause, scope and owner, and distinguish a test setup issue from a product defect.

### Release procedure

1. The release session creates the release commit R on the current `master` for the version the user named, recording its exact SHA and the requested mode: version label, snapshot reference (generated twice and compared), the renamed `Unreleased` section, release documentation and, for a release that closes a transition, its consolidated bundle with SHA-256, built through the M1 bundle path with `tools/release/build-bundle.py` and kept internal. Limit the global write stop to preparing R. Test that immutable revision in isolated copies.
2. From R until the tag, a path lock applies to `install/**`, `tools/migrations/**`, `tools/updates/**`, `tools/release/**`, `tools/migrate.php`, `tools/update-worker.php`, `tools/update-hosting.php`, `configs/version.php`, `composer.json`, `composer.lock`, the version section of `CHANGELOG.md`, `docs/release-*`, `docs/upgrade-*`, `languages/*/installer/**`, the `UPDATES_MIGRATION_*` texts, `tests/release/**` and `tests/admin/updates.py`, `tests/admin/update-patch.py`, `tests/install/migrations/catalog.py`. No new migrations are committed. Other approved commits continue under the applicable pre-commit rules, including the function development phase rules. Later commits stay outside R.
3. Apply the following timing to the checks listed under Testing and Verification.

   - **Interim release (default when the user requests a cut).** Before push, REL confirms the explicit stage 4 release checks and the independent review of all included commits and the public text. Include installation, a real upgrade from the preceding release, and the required migration and integrity checks. Use existing evidence on R. Do not wait for the broad stage 3 run, the remaining changed suites or SEC's final assessment of those runs. Run these in the background on R, even if development has moved on. This is not full acceptance.
   - **Stable release (explicit user decision).** Before push, complete stages 3 and 4 on R, independent security and data integrity acceptance, and verification of the supported upgrade path from the preceding stable version through intervening transitions. Resolve outstanding release blockers and account for gaps from interim releases.
   - **Both modes.** Record what passed, failed, was skipped or is pending, tied to R, in the existing release record. Keep failed runs visible. Publish accurate limitations and verification status. Do not treat a skipped or failed run as a pass. Escalate later critical findings immediately for a user decision on notice and correction. Fix ordinary defects on the active development line. Never rewrite published history.
4. Before the tag, fix a blocking finding by a normal commit on `master`. With the user's approval, prepare R′ on the new HEAD and account for all intervening changes. If any of those affect a locked path, rebuild the full release with a new snapshot reference while unpublished. Otherwise prepare a documentation commit. Repeat affected checks under the selected mode. Review every intervening commit before push, with R1-V approval before its commit. Keep the path lock during corrections. A broader stop requires a specific integration conflict and ends when it is resolved.
5. Tags go only on R or R′ (for an approved hotfix branch: on its label commit). The user tags and pushes, preferably with `git push origin <R|R′>:refs/heads/master`, so later local commits stay local, and waits for both tag workflow jobs to pass before creating the GitHub release by hand on the tag with the prepared English text and without attachments. Identify interim releases explicitly in the public text. Recommend the GitHub pre-release flag and keep the numeric tag. The path lock ends after the user's push, once the tag on `origin` has been verified to point to R or R′ (`git ls-remote origin refs/tags/<version>`).

### Approvals

- Always the user's explicit single approval: version changes; tags, pushes, publication and GitHub release texts; deployment, production databases, production imports and IMAP interventions; a hotfix branch or a hotfix release; external infrastructure and `.github` (approved so far: a release check by GitHub Actions that checks a pushed version tag with read-only permissions (tag, commit and version label, Composer, published migrations and snapshots, SQL integrity, private files and symbolic links, a fresh installation from the source code with Composer); it builds no package and creates, attaches and publishes nothing, as push, tag, release creation and publication are the user's alone; no paid services or new credentials; never use `pull_request_target`, pin actions by SHA and use no secrets or personal tokens; pull request automation is deferred); changes of principles in this file; history rewrites; more than two test slots (a measurement with three and four slots is approved; a permanent increase needs a new approval).
- Pre-approved by the user (2026-12-23) as local, reversible and recorded routine steps: noting verified internal trial states; preparing R locally for a target version the user named; R′ after a security-cleared fix; lifting the path lock after a completed release; nightly test runs; removing your own test leftovers; removal of proven orphaned test processes and temporary test files by the test infrastructure session, named by PID and path and checked again immediately before that no running session, active runner lock or living parent process is affected; maintaining the migration number reservation list.
- Pre-approved by the user (2026-12-24): regular local commits of assigned changes with their pre-commit checks green within approved tasks through the reviewed commit script installed by the user (`tools/dev/README.md`), without a per-session user confirmation; R1-V changes only with the security session's approval of exactly the committed patch, its SHA-256 named (a conflict-free `CHANGELOG.md` rebase follows the R1-V rule under Security and Data Integrity).

### Published transitions

The transitions below are published and immutable, including file identities, content, order, dependencies, checksums, snapshot references and consolidated bundles. Never append to a published transition.

- `1.1.7 → 1.1.8`: the published baseline is Git tag `1.1.8`; the immutable M1 reference is `tools/migrations/baseline-1.1.8.json`; the current development `structure.sql` is not that frozen baseline. `install/config/update-1.1.7-1.1.8.sql` must match tag `1.1.8` byte for byte; never append to it. The post-release geocoding and email-suppression blocks belong exclusively to migrations `004-contact-geocoding.sql` and `005-email-suppression.sql`. Previously imported appendices require separate reconciliation; never replay them or infer M1 history.
- `1.1.8 → 1.1.9`: release `1.1.9` contains migrations `1.1.8-1.1.9/001`–`007`, the snapshot reference `tools/migrations/snapshots/1.1.9.json` and the consolidated bundle `update-1.1.8-1.1.9.sql` (SHA-256 `73b9a3c714e4da4362007c05dd5c1d3692d33ce4371b6c59f10ce9e009e6de5f`, reproduced from the tag).
- `1.1.9 → 1.2.0`: release `1.2.0` contains migrations `1.1.9-1.2.0/001`–`038`, the snapshot reference `tools/migrations/snapshots/1.2.0.json` and the consolidated bundle `update-1.1.9-1.2.0.sql` (SHA-256 `07cddde5ad0fef8e0f4dc60c75c904c07456f4afbb77fb852e3fbfcaa4c67185`). Never add `039` or any later step to it.
- `1.2.0 → 1.2.1`: release `1.2.1` contains migration `1.2.0-1.2.1/001`; its snapshot reference `tools/migrations/snapshots/1.2.1.json` was added on `master` after the tag, and the consolidated bundle `update-1.2.0-1.2.1.sql` (SHA-256 `99feadb890b1d6e55f00803ec66afdc8f84cf9f17516770d3cd0a29ef03350d9`) was built but not published. There is no published installation package; fresh installations from the tag's source archive receive no migration history (see `docs/upgrade-1.2.2.md`). Never add `002` or any later step to it.
- `1.2.1 → 1.2.2`: release `1.2.2` contains migrations `1.2.1-1.2.2/001`–`004` and the snapshot reference `tools/migrations/snapshots/1.2.2.json` (SHA-256 `5df797af91851aa2e48f9a2d738471c913c856a7ead4a97f67575fc847146d6f`), both in the tag sources; it is published as the source code archive of its tag, without installation package; its consolidated bundle is reproducible from the tag (SHA-256 `080319440c7621bf1d6e97c787cfb18a6ae8fbe3a081febf89ffc2c2aa12d775`) but not published. Never add `005` or any later step to it.
- `1.2.2 → 1.3.0`: release `1.3.0` contains migrations `1.2.2-1.3.0/001`–`004`, the snapshot reference `tools/migrations/snapshots/1.3.0.json` (SHA-256 `6fa28f95377b91e61aa19176cafe6f13122da92643ec0dfa6b188c00b54ab114`) and the consolidated bundle `update-1.2.2-1.3.0.sql` (SHA-256 `7413038f261aca14e7dd43185922f93c778e8dec8efa495aadcfa8570f0e908d`), published with the source code archive of its tag. Never add `005` or any later step to it.
- `1.3.0 → 1.3.1`: release `1.3.1` contains migrations `1.3.0-1.3.1/001`–`016` and the snapshot reference `tools/migrations/snapshots/1.3.1.json` (SHA-256 `94bbdc8c17eb3974ae2f980a9a02bf779536774e087c14fc015ac451fc949134`), both in the tag sources; it is published as the source code archive of its tag, without attachments; its consolidated bundle `update-1.3.0-1.3.1.sql` (SHA-256 `80bfa8c2e6cb1de9bda5768f47088d7f750583b80a87bb886612edb78f81bc19`) is reproducible from the tag but not published. Never add `017` or any later step to it.
- `1.3.1 → 1.3.3`: release `1.3.2` (`2026-12-28`) contains no migration; its snapshot reference `tools/migrations/snapshots/1.3.2.json` (SHA-256 `44980cf78aa4b5a9cbddcc5888a1eacfbd341e67ad4854703c17edb2b0a9f71e`) covers the same migrations and sources as `tools/migrations/snapshots/1.3.1.json`. Release `1.3.3` contains migrations `1.3.1-1.3.3/001`–`009` and the snapshot reference `tools/migrations/snapshots/1.3.3.json` (SHA-256 `4ecc08eb05f6645a14896bbe1c94747be946a35600bd3ebede7db87d62e7bc14`), both in the tag sources; it is published as the source code archive of its tag, without attachments; its consolidated bundle `update-1.3.1-1.3.3.sql` (SHA-256 `3ff11e8eaadbbffdbdd5f3146a65db68f52e3b58e125e234bfd05b205066fb62`) is reproducible from the tag but not published. Never add `010` or any later step to it.

### Migration system after 1.2.0 (M1/M2G)

- Determine the active transition from the registry, published tags and the reservation list. For historical context, `1.3.2` had no migration and its snapshot covers the same migrations and sources as `1.3.1`. The transition `1.3.1-1.3.3` began with `001-source-processing.sql` after tag `1.3.2`. Every published transition, including one in an interim release, is immutable. Keep each upgrade step available to installations that skip interim releases. Since release 1.3.3 no transition is open; the next one opens with its first migration.
- Never create a transition in advance, empty migrations or placeholder catalog entries. Transitions form one consecutive chain.
- Reserve the next free migration number in the reservation list of the update/migration session. Commit in number order; whoever commits later renumbers the unpublished file in their own copy first. A reservation without commit lapses after about five working days. The update/migration session keeps the list and assigns numbers and order.
- Before a migration is committed, the update/migration session has approved its content and the security session has reviewed it (R1-V). The migration commit is one unit in a write window: the migration, `registry.json`, `structure.sql` (and `data.sql`), the `UPDATES_MIGRATION_*` texts in every language, the catalog README entry and the `CHANGELOG.md` database entry. The first migration of a transition also opens it: its `registry.json` transition and the notes on the open transition in this file and in `tools/migrations/README.md` belong to the same commit.
- Use the existing M1 runner and `registry.json`. No parallel updater or new migration framework.
- Append consecutively numbered SQL files under the version-specific directory. Read current migrations and dependencies from `registry.json`; maintain catalog descriptions at the [existing catalog documentation](install/config/migrations/README.md). A catalog transition is not an application release.
- A migration is immutable from its commit on `master`, also in development databases: keep its file, identifier, order, dependencies and checksum, and never rename, move or duplicate it in a parallel transition. Never modify an old migration to accommodate an existing installation.
- Persistent development or staging databases are installed from the last release (which registers its snapshot) and updated through M1/M2G; a fresh installation from development sources has no history and cannot be updated later.
- Use M1-supported ordinary SQL, without dynamic SET/PREPARE/EXECUTE, session manipulation or direct metadata/history changes. Keep `install/config/structure.sql` synchronized for fresh installations.
- Central execution history for each database installation is `dewawi_schema_migration`. M2G approval/maintenance state is `dewawi_system_update`, not a second schema history. These infrastructure tables are created by their existing controlled setup paths, not feature migrations.
- Ordinary application, shop, API and cron calls never run migrations. M2G database mode permits bounded eligible SQL through authenticated, CSRF-protected, separately approved HTTP execution. Other steps require the existing supervised technical execution. Legacy shared/worker installations retain their own gates. See the [M1 workflow](tools/migrations/README.md) and [M2G operating guide](tools/updates/DATABASE.md) for execution paths and current limits.
- Update inspection is read-only. Explicit preparation may initialize state and stores a draft plan; preparation and approval activate no maintenance. Maintenance begins only with the started execution (start marker, bounded drain on the exclusive gate, rechecks, durable acceptance) and ends automatically only after verified success of an execution start; older, foreign, failed or unclear maintenance stays. Baseline registration and each bound update plan require separate approval. New M2G plans may cover all ordered pending migrations; preserve the scope of saved single-step jobs and the separate legacy release gates. Preserve maintenance, request draining, privileges, identity, plan expiry, named locks and failure gates.
- Preexisting target objects without matching M1 history are ambiguous, even when apparently complete. Do not infer execution, replay, repair, reset or invent history. See `docs/sql-migration-reconciliation.md` for the separately approved reconciliation process.
- DDL may commit partially. Started/failed migrations block subsequent execution and automatic retries. Preserve evidence and inspect the actual schema/data before any separately authorized recovery.
- Fresh installations of release sources register the matching verified snapshot reference. Fresh development schemas with unreleased changes receive no automatic feature-history initialization. A new release snapshot (e.g. `snapshot/1.3.0`) is generated only within an approved release task; never regenerate a published snapshot.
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
- Name the review class of a change with its window or commit; in doubt it is R1:
  - **R1, reviewed in parallel:** send the patch to the security session with the commit and commit without waiting; the security session reviews the commit with priority in its daily review, and findings follow the deferred-findings rule under Priorities.
  - **R1-V, reviewed before the commit:** every migration (with the update/migration session's content approval), credentials, keys and other secrets, every change in `configs/`, `.github`, Composer, the commit script and the permission setup (`tools/dev/**`, `tests/dev/**`). Send the patch to the security session and commit only after its approval. Commit exactly the reviewed patch and name its SHA-256 with the commit; any later change other than a conflict-free rebase needs a new review. A rebase whose only conflict is in `CHANGELOG.md` counts as conflict-free when the reviewed code diff stays identical (same `git diff --no-ext-diff --no-textconv <base> <commit> -- . ':!CHANGELOG.md' | git patch-id --verbatim` as the reviewed patch on its base), no relevant dependency or review context changed and no `CHANGELOG.md` content is lost; name both SHA-256 values and the patch ID with the commit. The other Git and test checks still apply, and the security session checks the integrated commit afterwards.
  - R1, including R1-V, covers authentication, sessions and CSRF, roles, operators, parent-child sharing, ACL and tenant scoping; SQL; uploads, downloads, file delivery and paths; migrations, updater, maintenance and operator tools; public routes, public output and sanitizers; unescaped view output and JS that inserts HTML from data; mail, AI and IMAP writes; import, export and new endpoints; credentials, keys and `configs/`; `.github` and Composer; `tests/security/**`, the isolation checks of `tests/run.py` and the input-path manifests for reusing test results (`tests/suites.json`, the coverage map).
  - **R2, reviewed daily on a fixed commit without waiting:** escaped view output, JS without endpoints or HTML insertion from data, CSS, translations and other tests. Findings become fix commits.
  - **R3, reviewed before a release:** security and release statements (the security section of `CHANGELOG.md`, release notes, GitHub release text) and the remaining documentation.

## Testing and Verification

- Run PHP syntax checks on changed PHP files.
- Reuse and extend existing test suites; add targeted regression tests for defects where practical.
- Run appropriate unit/integration, controller/HTTP, SQL migration, security or Chromium/browser checks depending on the changed flow.
- For user-facing changes, verify the complete common workflow from the perspective of the intended user, including relevant desktop and mobile layouts (usability at 390 px width is an acceptance criterion), loading, empty, success, validation and error states. Check information hierarchy, unnecessary inputs and confirmations, appropriate defaults and consistency with existing DEWAWI interfaces. Use real browser checks and visual inspection where appropriate, at least once through the real front controller (`index.php` with bootstrap); passing technical tests alone does not establish good usability.
- Verify old behavior as well as the requested behavior; do not rewrite tests merely to make a change appear successful.
- Fix regressions introduced by the task before committing (during the function development phase: those that prevent a function or corrupt data). If a pre-existing failure or unavailable environment prevents a check, describe the exact limitation and do not claim success.
- Test in four stages (details in [tests/README.md](tests/README.md#test-levels)). During function development its pre-commit rule replaces stages 1 and 2 except migration checks. The release procedure determines when the results on R are required.
  1. before every commit: `php -l`, the own suite, the suites of direct consumers and the database-free static checks, including `tests/install/catalog-static.py` (needs the release tags, as in a `git clone` of the checkout), and `python3 tools/release/github-notes.py --check` when `CHANGELOG.md` changes;
  2. additionally before commits to shared files: the write window and, for `library/**` and `application/{models,services,plugins}/**`, the local CLI sweep with exit codes compared against the base; new migrations add `tests/install/import-db.py` and `tests/install/migrations.py`, migrations eligible for the browser and changes to `tools/migrations/**` or `tools/updates/**` add `tests/admin/update-worker.py --database-only` and `--patch-only`;
  3. nightly or on free slots on the latest `master` commit, and on R: all runnable suites of the suite list, the remaining consumers named by the test infrastructure session's dependency data, the security block with the security suites of each R1 category (`tests/security/**` and the HTTP security suites), mutants outside the own suite and the upgrade matrix;
  4. additionally on R: label equal to tag, snapshot reference consistent with registry and `structure.sql`, published transitions and snapshots byte-identical to their tags and bundles reproduced against their documented SHA-256, a fresh installation from `git archive` of R with `composer install --no-dev`, the tag tree free of private configuration files, keys and symbolic links, and `composer.json` without scripts or plugins, `tests/admin/updates.py`, `tests/install/migrations.py` and the static release checks of the update/migration session (`tests/install/catalog-static.py`), a real upgrade from the last published release, the security review of all commits since the last clearance, with a mechanical check that none is missing, and every suite whose fingerprint changed since the last valid evidence. For interim releases only this last group of additional suite runs may finish after publication. Explicitly required release checks listed earlier in this item still apply before push. Verify the actual remote tag against R once pushed.
- Outside the function development phase, run only the checks of stages 1 and 2 before a commit. Everything in stage 3, as well as broad regression, translation acceptance and performance or capacity measurements, is no commit precondition. A red stage 3 result that breaks a function is fixed by its owner as part of completing it (priority 1); a security finding follows the deferred-findings rule; no revert without the user's decision.
- The test infrastructure session organises extensive runs, merges identical requests, reuses valid results under the fingerprint rule below (the security session reviews every reduction of input sets) and reports results; the security session remains the independent security review; the Master and the release session coordinate integration.
- Keep checks from blocking development: one frozen clone per run, the shared runner and queue, no additional branches, worktrees or infrastructure without a demonstrated need. Suites with fixed real-time limits run exclusively; their limits stay unchanged.
- A result counts as evidence for a later commit only with an identical fingerprint (tests/README.md), for at most seven days and never across a change of year; the evidence names the reused run. Security suites are never reused on reduced input paths. The fingerprint covers changed test prerequisites; the time limits cover date-dependent tests. Until the result file of the test infrastructure exists, run the suites again.
- Run tests only in disposable local environments. Each run uses its own temporary directory, database server (data directory, `--tmpdir`, socket, PID file, no network) and free ports, and cleans up only its own processes and files. Follow [tests/README.md](tests/README.md) for isolated test copies and the shared test lock.

## Git – Local Commits Allowed, Pushes Forbidden

- Agents may independently stage and **locally commit** implementation work explicitly assigned by the user or by an authorized agent task.
- Group closely related changes into one commit. Use separate local commits for independently reviewable technical/functional blocks when useful; no additional confirmation needed.
- Commit messages: a short English subject in lowercase, ideally no longer than about 72 characters, without Conventional Commit prefixes, AI attribution, co-author trailers or session links. Put further technical explanation in the message body when needed.
- Commit only your own assigned changes; shared files need a write window (see Shared Working Copy). In a shared working copy, hold the commit lock across staging, staged-diff review and commit (see [tests/README.md](tests/README.md#commit-lock)):
  - Check `HEAD` and the index first. If the index holds anything you did not stage, stop and coordinate; never unstage or overwrite it.
  - Stage explicit paths, or only your own hunks (`git add -p`) when a file also contains other changes. If safe separation is not possible, report the blocker.
  - Review `git diff --cached` and confirm that it contains exactly your changes, then commit. `git commit -- <paths>` commits the whole working-tree state of those paths, including other sessions' unstaged edits, so it is no substitute for this check.
- **NEVER push. Only the user pushes to remote repositories.**
- No merges, tags, deployments or rewriting Git history without separate explicit user instruction. No `reset --hard`, destructive clean or similar loss-of-work operations. Do not amend already created commits unless explicitly requested.

## Completion Report

Keep the following evidence in the existing coordination records. The Master reports completed workflows to the user with the integrated revision, UI path, observable before-and-after result on the same case, limitations and any decision needed. Individual commits and test counts alone do not establish usability.

1. Root cause or implementation goal; what changed and why.
2. Relevant changed files.
3. Tests actually run, results, and any omitted/failed checks.
4. For user-facing changes: usability impact and the UI checks actually performed (browser, layouts, states).
5. Local commits: short hashes and exact messages (or why no commit was created).
6. Compatibility risks, open issues and required manual steps.
7. Database migration/manual follow-up, if applicable.
8. Explicit confirmation: **no push performed**.

Do not start another task unless it is already approved and assigned.
