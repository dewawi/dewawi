# Release tools

These tools prepare and check a release from one committed revision. None of them publishes, tags or pushes
anything, and none opens an existing database. A release is published only as the source code archive of its tag;
operators run `composer install --no-dev` after unpacking. There is no installation package and no attached file. The release procedure and its approvals are in
[AGENTS.md](../../AGENTS.md#release-procedure).

| Tool | Result |
|---|---|
| `snapshot-reference.py <version>` | `tools/migrations/snapshots/<version>.json` from a disposable MariaDB instance; never overwrites a reference |
| `build-bundle.py <commit> <from>-<to> <dir>` | `update-<from>-<to>.sql` and `.sha256` for a release that closes a transition; generated twice and compared; checked internally, not published |
| `check-source.py <commit>` | checks the source code archive of `<commit>`: no private files, links, submodules or `vendor/`; Composer without scripts, repositories or plugins and with a current lock; `composer install --no-dev` from the archive; snapshot reference matching the installation sources; referenced runtime files present |
| `github-notes.py [--version=<x.y.z>] [--check]` | draft of the GitHub release text from `CHANGELOG.md`; `--check` validates headings and visibility markers |

Tests: `tests/release/build-bundle.py` reproduces the published bundles from their tags,
`tests/release/github-notes.py` checks the release text.

## Responsibilities

| Who | Takes care of |
|---|---|
| Claude Code (development sessions) | completing development and integration; functional, security and regression tests; checking migrations, fresh installation and upgrades; preparing the version change and the release documentation; checking the source archive and building the consolidated update from the release commit; the authorized local commits; the English GitHub release notes |
| GitHub Actions (`release-check.yml`) | an independent check of the tagged source archive after the tag push, with read access only |
| Maintainer | approving the release candidate and the version change; push and tag; creating, filling and publishing the GitHub release; approving and running productive updates |

No workflow creates, changes or publishes a GitHub release.

## Release check on GitHub

`.github/workflows/release-check.yml` runs when a version tag (`x.y.z`) is pushed. It checks the tag on GitHub's own
runners and keeps the drafted release text as a run artifact for seven days. It never creates or publishes a release,
pushes, tags or changes the repository. Every job has read access only; it uses only the token GitHub gives each
run, no stored secrets and no paid services.

1. **Checks:**
   - the tag points to a commit on `master`;
   - `configs/version.php` equals the tag;
   - the snapshot reference and `docs/release-<version>.md` exist;
   - published migrations, snapshot references and registry transitions are unchanged since the previous release, the catalog checks of `tests/install/catalog-static.py` pass and the published bundles are reproduced from their tags;
   - `check-source.py` on the tagged commit and the repository rules of `tests/security/repo-data.py` (part A);
   - `composer validate --strict` and `composer audit` on the locked runtime libraries;
   - the consolidated update, when the release closes a transition, is built and its SHA-256 must be documented in `docs/release-<version>.md`; it is not published;
   - the release text from `github-notes.py`.
2. **Smoke test**, in a separate job: the source code archive of the tag with `composer install --no-dev`, the real
   installer and the migration suite against a disposable MariaDB server.

The run summary shows the tagged commit. GitHub Actions must be allowed for the repository
(*Settings › Actions › General*, and for the organization under *Policies*); every job sets its own read-only
permissions. No other GitHub setting is needed; release immutability may be enabled voluntarily.

Once, before the first release published this way, confirm that only your account can write to the repository:
no further collaborators or teams with Write, Maintain or Admin (*Settings › Collaborators and teams*, and the
organization's *People*), no deploy key with write access (*Settings › Deploy keys*) and no GitHub App with write
access to contents (organization *Settings › GitHub Apps*). This is a check, not a setting.

## Publishing a release

The release session checks the release commit R (`check-source.py`, the consolidated update when the release closes
a transition) and prepares the English release text.

1. Push `master` before the tag, so the tagged commit is already on `master` when the check runs:

   ```
   git push origin <R>:refs/heads/master
   git push origin refs/tags/<version>
   ```

2. Wait until the *release check* run has finished with both jobs green. A red run stops the publication; report it
   to the release session.
3. Create the release on GitHub by hand for the existing tag, paste the release text and publish it. Attach no
   files: GitHub adds the source code archives of the tag itself.

A pushed tag is never moved and a published release is never deleted; a
defect found after the push is fixed on `master` for the next version. A failed run publishes nothing: re-run it
for a passing cause such as a network failure, and report anything else to the release session.
