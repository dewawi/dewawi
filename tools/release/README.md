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

## Release draft on GitHub

`.github/workflows/release-draft.yml` runs when a version tag (`x.y.z`) is pushed. It builds the release files
on GitHub's own runners and prepares a **draft**; it never publishes a release, pushes, tags or changes the
repository. It uses only the token GitHub gives each run, no stored secrets and no paid services. Building and
the smoke test have read access only; write access and the provenance attestation are limited to the draft job,
which waits for your approval.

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
4. **Draft**, after your approval: a provenance attestation of the files, then the release draft with the files, `SHA256SUMS` and the text from `github-notes.py`. If a release for the tag already exists, the workflow stops and changes nothing.

The run summary shows the tagged commit and the checksums; compare the commit with the release commit the release
session reported. You then check the draft, translate and shorten the text, and publish it yourself.

### One-time setup on GitHub

Do this before the first release tag is pushed. If the environment does not exist when the workflow first runs,
GitHub creates it without protection rules, and the draft job would run without your approval.

1. **Environment:** *Settings › Environments › New environment*, name `release`.
   - *Required reviewers*: yourself; enable *Prevent self-review* only if a second maintainer approves.
   - *Deployment branches and tags*: *Selected branches and tags*, add the tag rule `[0-9]*.[0-9]*.[0-9]*`.
   - No environment secrets or variables are needed.
2. **Actions permissions:** *Settings › Actions › General*.
   - *Actions permissions*: allow actions created by GitHub (the workflow uses only `actions/*`, pinned to commit SHAs).
   - *Workflow permissions*: *Read repository contents and packages permissions*; leave *Allow GitHub Actions to create and approve pull requests* off. The draft job requests write access for itself only.
3. **Tag protection (recommended):** *Settings › Rules › Rulesets › New tag ruleset* for `[0-9]*.[0-9]*.[0-9]*`, restricting creation, update and deletion to yourself, so a published tag cannot be moved.

Provenance attestations are free for public repositories; for a private repository they require a GitHub plan
that offers them, otherwise that step fails.

### Pushing a release

Push `master` before the tag, so the tagged commit is already on `master` when the workflow checks it:

```
git push origin <R>:refs/heads/master
git push origin refs/tags/<version>
```

Then approve the waiting `draft` job under *Actions*. If a check fails, nothing is drafted. A passing local
stage 4 on R makes this rare: re-run the workflow for a passing cause such as a network failure, and report
anything else to the release session. A pushed tag is never moved; a defect found after the push is fixed on
`master` for the next version.

**First run:** the checks and builds were exercised locally, but the GitHub side (environment approval, runner
packages, provenance, draft creation) runs for the first time with the first release tag. Watch that run. If
only a GitHub-side step fails, nothing is published: the files of a finished build job are under the run's
*Artifacts*, so you can still create the release by hand, and the release session corrects the workflow on
`master` for the next tag.
