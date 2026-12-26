# Release tools

These tools prepare the files of a release from one committed revision. None of them publishes, tags or
pushes anything, and none opens an existing database. The release procedure and its approvals are in
[AGENTS.md](../../AGENTS.md#release-procedure).

| Tool | Result |
|---|---|
| `snapshot-reference.py <version>` | `tools/migrations/snapshots/<version>.json` from a disposable MariaDB instance; never overwrites a reference |
| `build-bundle.py <commit> <from>-<to> <dir>` | `update-<from>-<to>.sql` and `.sha256` for a release that closes a transition; generated twice and compared |
| `build-package.py <commit> <dir>` | installation package `dewawi-<version>-<commit>.zip` and `.sha256`, with the runtime libraries of `composer.lock` |
| `github-notes.py [--version=<x.y.z>] [--check]` | draft of the GitHub release text from `CHANGELOG.md`; `--check` validates headings and visibility markers |

Tests: `tests/release/build-bundle.py` reproduces the published bundles from their tags,
`tests/release/github-notes.py` checks the release text.

## Responsibilities

| Who | Takes care of |
|---|---|
| Claude Code (development sessions) | completing development and integration; functional, security and regression tests; checking migrations, fresh installation and upgrades; preparing the version change and the release documentation; building the installation package, the consolidated update and `SHA256SUMS` from the release commit; the authorized local commits; the English GitHub release notes |
| GitHub Actions (`release-check.yml`) | an independent build and check of the release files after the tag push, with read access only; its checksums are compared with the prepared ones |
| Maintainer | approving the release candidate and the version change; push and tag; creating, filling and publishing the GitHub release; approving and running productive updates |

No workflow creates, changes or publishes a GitHub release.

## Release check on GitHub

`.github/workflows/release-check.yml` runs when a version tag (`x.y.z`) is pushed. It builds the release files on
GitHub's own runners and keeps them as run artifacts for seven days. It never creates or publishes a release,
pushes, tags or changes the repository. Every job has read access only; it uses only the token GitHub gives each
run, no stored secrets and no paid services.

1. **Checks:**
   - the tag points to a commit on `master`;
   - `configs/version.php` equals the tag;
   - the snapshot reference and `docs/release-<version>.md` exist;
   - published migrations, snapshot references and registry transitions are unchanged since the previous release, and the published bundles are reproduced from their tags;
   - `composer validate --strict` and `composer audit` on the locked runtime libraries.
2. **Build:**
   - the consolidated update, when the release closes a transition, whose SHA-256 must be documented in `docs/release-<version>.md`;
   - the installation package, built twice with identical checksums;
   - `SHA256SUMS` and the release text from `github-notes.py`.
3. **Smoke test**, in a separate job: the real installer and the migration suite against a disposable MariaDB server.

The run summary shows the tagged commit and `SHA256SUMS`. GitHub Actions must be allowed for the repository
(*Settings › Actions › General*, and for the organization under *Policies*); every job sets its own read-only
permissions. No other GitHub setting is needed; release immutability may be enabled voluntarily.

Once, before the first release published this way, confirm that only your account can write to the repository:
no further collaborators or teams with Write, Maintain or Admin (*Settings › Collaborators and teams*, and the
organization's *People*), no deploy key with write access (*Settings › Deploy keys*) and no GitHub App with write
access to contents (organization *Settings › GitHub Apps*). This is a check, not a setting.

## Publishing a release

The release session prepares, from the release commit R: the installation package, the consolidated update (when
the release closes a transition), `SHA256SUMS` and the English release text, and reports their checksums.

1. Push `master` before the tag, so the tagged commit is already on `master` when the check runs:

   ```
   git push origin <R>:refs/heads/master
   git push origin refs/tags/<version>
   ```

2. Wait until the *release check* run has finished with both jobs green, and compare its `SHA256SUMS` with the
   prepared one. The consolidated update must be identical. The package is identical when the runner uses the same
   Composer and zlib versions; if only the package differs, report it to the release session, which compares the
   two packages file by file: the same file list and the same content of every file; only the ZIP compression and,
   with another Composer version, the files Composer generates under `vendor/composer/` may differ, and any other
   difference stops the publication. Its written report names every differing file with its path and the reason, as
   evidence for the maintainer. Do not publish until the release session confirms they match.
3. Create the release on GitHub by hand for the existing tag, attach the files the release session prepared (not the
   run artifact) and `SHA256SUMS`, check every attached file against `SHA256SUMS`, paste the release text and
   publish it.

A pushed tag is never moved, a published release is never deleted and its files are never deleted or replaced; a
defect found after the push is fixed on `master` for the next version. A failed run publishes nothing: re-run it
for a passing cause such as a network failure, and report anything else to the release session.
