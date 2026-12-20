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
- free loopback ports for PHP and fixture servers, and a separate browser profile in the run directory. Start Chromium with `TMPDIR` set to the run directory as well: it leaves `org.chromium.Chromium.*` directories in its temporary directory, which otherwise pile up in `/tmp`;
- cleanup of exactly these processes and files, also after failures. Never stop processes or delete files of other runs (no `pkill`, `killall` or wildcard deletions in `/tmp`).

Suites that use the configured development database (`configs/database.ini`, for example `tests/lists/footer-http.py`) only read it and skip without one; do not point them at production data.

## Test lock

Large database, HTTP and browser runs are serialized with a shared lock in the Git directory of the shared checkout. It limits the load on the machine and keeps timings reproducible; the isolation above does not depend on it:

```sh
flock "$(git -C "$shared" rev-parse --absolute-git-dir)/dewawi-tests.lock" python3 -B tests/install/migrations.py
```

Hold the lock only for the run itself, never while editing or committing, and never together with the commit lock. Quick checks such as `php -l` or single unit-style PHP scripts need no lock.

Put a time limit inside the lock, so waiting for the lock does not count against it, and stop with SIGINT so the harness still cleans up:

```sh
flock "$(git -C "$shared" rev-parse --absolute-git-dir)/dewawi-tests.lock" timeout -s INT -k 120 1800 python3 -B tests/install/migrations.py
```

Running two to four independent suites at the same time is technically possible once every harness follows the isolation rules above, but it is not enabled yet; that requires a separate decision. Measured profile (December 2026, 20 cores): the database suites are I/O bound and use 0.1–0.2 cores at 250–400 MB (`tests/install/migrations.py` about 5 minutes, 2.3 GB written); browser suites need 1–2 GB with Chromium; `tests/mail/run.py` takes about 19 minutes, one core and up to 3.8 GB. Two simultaneous runs fit easily; three or four need a check of memory and disk throughput first.

## Stopping a run and leftovers

Python entry points translate SIGTERM into `KeyboardInterrupt`, so `finally` blocks and temporary directories are cleaned up when a run is stopped with SIGINT or SIGTERM (`tests/mail/run.py` follows once its pending changes are in). SIGKILL (`kill -9`, `timeout -k` after its grace period) skips all cleanup. After a stopped run, look only for the directories and processes of your own run (the paths the harness printed, or `ps` below your own process) and remove those; leave other `/tmp/dewawi-*` directories and processes alone. Some suites keep their directory on purpose for diagnosis (for example `DEWAWI_LIBRARY_KEEP=1`).

## Test levels

A passing suite proves only what it covers. Name the suites you ran; a few suites are not a full acceptance.

- **While developing:** `php -l` on changed PHP files and the no-database tests of the affected module (`php tests/<module>/<name>.php`); no lock needed.
- **Before a local commit:** additionally the isolated database, HTTP and browser suites of the affected flows from a test copy of the commit, under the test lock. Schema changes always include `tests/install/migrations.py`.
- **After integrating several sessions' commits:** rerun the suites of all touched modules on the combined commit; order- or date-dependent failures show up only there.
- **Release acceptance:** every suite of the release scope on the release commit, including migrations, package build and its runtime tests, each passed in one run. There is no single runner for this; keep the list of suites and results with the release task.
- **MariaDB versions:** `tests/install/migrations.py` and `tests/admin/update-worker.py` use another server installation with `DEWAWI_MARIADB_TEST_BASEDIR=/path/to/mariadb`.

## Suite chains and sub-steps

About 250 scripts are steps of a larger suite and expect arguments such as a socket or work directory from their parent; run their parent instead. Large chains:

- `tests/mail/run.py`: starts all inbox, IMAP, compose and AI steps of `tests/mail` on one fixture; `--performance` runs only the worker measurement.
- `tests/items/technical-data.py`: technical data, selection and inquiry browser steps; `--php-only`, `--selection-storage-only`, `--envelope-revisions-only`, `--bergcold-public-only`, `--bergcold-selection-only`, `--bergcold-attributes-only`, `--article-files-only` and `--inquiry-technical-only` run single parts.
- `tests/translations/acceptance-suites.py` and `tests/ui/button-release-audit.py` repeat several existing suites.
- `tests/admin/update-worker.py` loads the other `tests/admin/update-*.py` steps (database, storage, hosting, baseline, shop integration); they are not started on their own.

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
