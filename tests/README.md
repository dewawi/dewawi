# Running tests in a shared working copy

Test suites live in the module folders below `tests/`; each folder or script documents its own command. This page covers what all of them share when several agent sessions use one checkout. The binding rules are in [AGENTS.md](../AGENTS.md).

## Isolated test copy

Run tests from a disposable copy of the commit under test, not from the shared working copy, so other sessions' unfinished edits neither break nor pass your run:

```sh
shared=/path/to/shared/checkout
copy=$(mktemp -d)/dewawi
git clone -q --no-checkout "$shared" "$copy"
git -C "$copy" checkout -q --detach <commit>
ln -s "$shared/vendor" "$copy/vendor"   # Composer packages are not versioned
```

A plain clone keeps the tags and history that several suites read with `git show` (for example `git show 1.1.8:install/config/structure.sql`). A file export such as `git archive` lacks them and is not a complete test copy. Do not create branches or permanent worktrees in the shared checkout for testing. Remove only your own copy when you are done.

## Test runs

Each run that starts services keeps them to itself:

- a temporary directory created for the run (`tempfile.mkdtemp`/`TemporaryDirectory`);
- a MariaDB server with its own data directory, socket, PID file and log in that directory, `--skip-networking`, and `--tmpdir` pointing into that directory for both `mariadb-install-db` and `mariadbd`. Both programs remove the temporary table files (`#sql*`) they find in their tmpdir when they start, so a shared tmpdir such as `/tmp` destroys the temporary tables of other running servers;
- free loopback ports for PHP and fixture servers, and a separate browser profile in the run directory;
- cleanup of exactly these processes and files, also after failures. Never stop processes or delete files of other runs (no `pkill`, `killall` or wildcard deletions in `/tmp`).

Suites that use the configured development database (`configs/database.ini`, for example `tests/lists/footer-http.py`) only read it and skip without one; do not point them at production data.

## Test lock

Large database, HTTP and browser runs are serialized with a shared lock in the Git directory of the shared checkout. It limits the load on the machine and keeps timings reproducible; the isolation above does not depend on it:

```sh
flock "$(git -C "$shared" rev-parse --absolute-git-dir)/dewawi-tests.lock" python3 -B tests/install/migrations.py
```

Hold the lock only for the run itself, never while editing or committing, and never together with the commit lock. Quick checks such as `php -l` or single unit-style PHP scripts need no lock.

Running two to four independent suites at the same time is technically possible once every harness follows the isolation rules above, but it is not enabled yet; that requires a separate decision.

## Commit lock

Commits in the shared checkout are made under an exclusive lock that is held from the index check to the finished commit, so no other session stages or commits in between. Review your own diff first (`git diff -- <own paths> > /tmp/own.patch`; new files do not appear there, so prepare the patch in your isolated copy with `git diff --cached` when you add or remove files), then run staging, comparison and commit as one locked step:

```sh
flock "$(git rev-parse --absolute-git-dir)/dewawi-commit.lock" sh -ec '
  git diff --cached --quiet || { echo "index not empty: coordinate first"; exit 1; }
  git add -- <own paths>
  git diff --cached | cmp -s - /tmp/own.patch ||
    { git restore --staged -- <own paths>; echo "staged diff differs from the reviewed patch"; exit 1; }
  git commit -q -m "<message>"
  git show --stat --format="%h %s" HEAD'
```

If a file also contains changes of another session, stage only your hunks (`git add -p`, or `git apply --cached` with your reviewed patch) and compare the staged diff the same way. If the index already contains changes you did not stage, do not touch them: stop and coordinate with the session that owns them.
