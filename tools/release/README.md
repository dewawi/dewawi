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
| Claude Code (development sessions) | completing development and integration; functional, security and regression tests; checking migrations, fresh installation and upgrades; preparing the version change and the release documentation; preparing and checking the GitHub Actions workflows; the authorized local commits; the English GitHub release notes |
| GitHub Actions (`release-draft.yml`) | automated build and release checks; building and providing the release files; checksums and provenance attestations; an unpublished release draft, coordinated with the manual publication below |
| Maintainer | approving the release candidate and the version change; push and tag; publishing the GitHub release; approving and running productive updates |

The workflow is the only way a release for a version tag is created: never create a release for the tag by hand
while the workflow runs or a draft exists. The maintainer publishes the draft the workflow prepared.

## Release draft on GitHub

`.github/workflows/release-draft.yml` runs when a version tag (`x.y.z`) is pushed. It builds the release files
on GitHub's own runners and prepares an unpublished **draft**; it never publishes or changes a published release,
pushes, tags or changes the repository. It uses only the token GitHub gives each run, no stored secrets and no paid services. Building and
the smoke test have read access only; write access and the provenance attestation are limited to the draft job. It
starts without an approval step and records no deployment; what protects it is that only you can create version tags
(tag ruleset below).

1. **Checks:**
   - the tag points to a commit on `master`;
   - `configs/version.php` equals the tag;
   - the snapshot reference and `docs/release-<version>.md` exist;
   - published migrations, snapshot references and registry transitions are unchanged since the previous release, and the published bundles are reproduced from their tags;
   - `composer validate --strict` and `composer audit` on the locked runtime libraries.
2. **Build:**
   - the consolidated update, when the release closes a transition, whose SHA-256 must be documented in `docs/release-<version>.md`;
   - the installation package, built twice with identical checksums;
   - `SHA256SUMS`.
3. **Smoke test**, in a separate job: the real installer and the migration suite against a disposable MariaDB server.
4. **Draft**: a provenance attestation of the files, then the release draft with the files, `SHA256SUMS` and the text from `github-notes.py`.
   - A re-run replaces the files of the tag's existing draft and keeps its text, which you may already have edited.
   - If the release for the tag is already published, the job fails and changes nothing.

The run summary shows the tagged commit and the checksums; compare the commit with the release commit the release
session reported. You then check the draft, translate and shorten the text, and publish it yourself.

### One-time setup on GitHub

Do this before a release tag is pushed. The draft job has no approval step, so the tag ruleset is what keeps
anyone else from starting it with a version tag or moving a published tag.

1. **GitHub Actions on:** *Settings › Actions › General* of the repository and, for the organization, *Settings ›
   Actions › General › Policies*. Without Actions, a version tag builds no files and no draft.
2. **Release immutability:** *Settings › General › Releases › Enable release immutability*. Once published, a
   release's files and tag can no longer be changed, also not by the workflow. It applies to releases published
   afterwards.
3. **Tag ruleset:** *Settings › Rules › Rulesets › New ruleset › New tag ruleset*.
   - *Ruleset name* `version tags`, *Enforcement status* *Active*.
   - *Bypass list*: only the role that you alone hold: *Organization admin* if you are the only owner of the
     organization `dewawi`, otherwise *Repository admin* if you are the only administrator of the repository.
   - *Target tags*: *Include by pattern* `[0-9]*.[0-9]*.[0-9]*`.
   - *Rules*: *Restrict creations*, *Restrict updates*, *Restrict deletions*, *Block force pushes*.
4. **Actions permissions:** *Settings › Actions › General*.
   - *Actions permissions*: allow actions created by GitHub (the workflow uses only `actions/*`, pinned to commit SHAs).
   - *Workflow permissions*: *Read repository contents and packages permissions*; leave *Allow GitHub Actions to create and approve pull requests* off. The draft job requests write access for itself only.
5. **Write access:** only your account. Check the owners and members of the organization (*People*), the repository's
   *Collaborators and teams* (nobody else with Write, Maintain or Admin), *Deploy keys* (none with write access) and
   the installed *GitHub Apps* of the organization (none with write access to contents).
6. The environment `release`, created by the 1.3.0 run, is no longer used and can be deleted
   (*Settings › Environments › release › Delete environment*).

Provenance attestations are free for public repositories; for a private repository they require a GitHub plan
that offers them, otherwise that step fails.

### Pushing a release

Push `master` before the tag, so the tagged commit is already on `master` when the workflow checks it:

```
git push origin <R>:refs/heads/master
git push origin refs/tags/<version>
```

The workflow starts with the tag push; check the draft it creates, compare its files with `SHA256SUMS`, and publish
it. Do not create the release by hand. If a check fails, nothing is drafted. A passing local
stage 4 on R makes this rare: re-run the workflow for a passing cause such as a network failure, and report
anything else to the release session. A pushed tag is never moved; a defect found after the push is fixed on
`master` for the next version.

**If the draft job fails:** nothing is published. Re-run the failed job once the cause is fixed; a re-run is
safe. If it cannot pass, report it to the release session. The files of a finished build job stay under the
run's *Artifacts* for seven days. Create a release by hand from them only after the release session confirms
that no draft for the tag exists and the workflow is not running.
