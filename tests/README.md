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
- free loopback ports for PHP and fixture servers, and a separate browser profile in the run directory. Start Chromium with `TMPDIR` set to the run directory as well: it leaves `org.chromium.Chromium.*` directories in its temporary directory, which otherwise pile up in `/tmp`. Browsers started by chromedriver get a `scoped_dir` profile in its `TMPDIR`; end the WebDriver session (`DELETE /session/<id>`) before stopping chromedriver, otherwise the browser keeps running without a parent and its profile stays. The shared `WebDriver` of `tests/site/accessibility-http.py` starts chromedriver with its own `TMPDIR` in its own process group and removes both after the session; use it for new browser tests (`tests/run.py` also sets `TMPDIR` for both programs and stops such browsers of its run);
- cleanup of exactly these processes and files, also after failures. Never stop processes or delete files of other runs (no `pkill`, `killall` or wildcard deletions in `/tmp`).

Suites never read `configs/database.ini` of the checkout; a suite that needs one writes its own into a site copy in its run directory (for example `tests/lists/footer-http.py`). Never point a test at a configured or production database.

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

Two independent suites may run at the same time through the two test slots of `tests/run.py --pilot` (released by the user in December 2026 as a controlled pilot), see [Pilot: two parallel runs](#pilot-two-parallel-runs) and the [measurements](#measurements-december-2026). Every other run, including the `flock` line above, keeps the lock exclusively, and the suites listed there stay serial. `tests/mail/run.py` takes about 19 minutes, one core and up to 3.8 GB.

## Runner

`tests/run.py` runs one suite the way the sections above describe and is an alternative to the `flock … timeout …` line; that line stays valid:

```sh
python3 -B tests/run.py [--commit <rev> | --in <copy>] [--timeout 1800] [--log run.log] [--report runs.jsonl] -- python3 -B tests/install/migrations.py
```

- It clones `<rev>` (default `HEAD` of the shared checkout) into its own `/tmp/dewawi-run-*` directory with the `vendor` link, or runs in an existing copy given with `--in`. The clone is made before the lock is taken.
- It always takes the locks of the shared checkout and writes its run log there. Started from a test copy cloned from it (`<copy>/tests/run.py`), it follows the copy's `origin` back to the shared checkout, so a copy never runs under locks of its own; `--shared` names the checkout explicitly. Start it from the shared checkout with `--in <copy>` all the same.
- It holds `dewawi-tests.lock` exclusively for the run only; the time limit (default 3600 s) starts when the lock is held. At the limit, or when the runner gets SIGINT/SIGTERM, the suite gets SIGINT, after `--grace` seconds (default 120) SIGTERM, then SIGKILL; a second signal to the runner stops at once.
- It starts the suite in its own process session and follows every descendant, also those with a session of their own (Apache) and browsers left without parent: as subreaper of the run it becomes the parent of every descendant whose parent ended. Adopted descendants that end are collected once a second, so a long browser run does not pile up zombies; whatever of them still runs after the suite ended is stopped. Then it removes its run directory and the `/tmp/dewawi-*` directories that did not exist before the run and that one of its processes named on its command line. Nothing else is touched. `--keep`, or any `DEWAWI_*KEEP*` variable such as `DEWAWI_LIBRARY_KEEP=1`, keeps them for diagnosis.
- `chromium`, `chromium-browser` and `chromedriver` run with `TMPDIR` inside the run directory (a small wrapper first in `PATH`), unless the suite gave them a directory of their own. The suite itself keeps the system `TMPDIR`, because many harnesses accept only `/tmp/dewawi-*` sockets and directories.
- The status is printed last and is the exit code. A run passes only with exit 0, at least one line starting with `PASS` or one of the closing formats below, and no line starting with `SKIP`:

  | Status | Exit code | Meaning |
  |---|---|---|
  | `PASS` | 0 | exit 0, a `PASS` line or a closing format, no `SKIP` line |
  | `FAIL` | the suite's | the suite failed |
  | `FAIL` | 126 | the command cannot start; checked before the lock is taken (start scripts with their interpreter: `-- python3 -B tests/…`) |
  | `SKIP` | 77 | exit 0, but at least one part was skipped |
  | `NO-PASS` | 78 | exit 0 without any `PASS` line or closing format |
  | `TIMEOUT` | 124 | stopped at the time limit |
  | `INTERRUPTED` | 130 | stopped by a signal |

- Closing formats count for suites that print no `PASS` line, and only as the very end of the output (the last non-empty line); the run log notes the format as `closing`:
  - `OK (N checks)` (`checks`);
  - the summary of Python's `unittest`, a `Ran N tests in` line and `OK` as the last line (`unittest`); `OK (skipped=N)` there is a `SKIP`;
  - a closing JSON object, from its last line starting with `{` to the end, whose top level has `"status": "passed"` (`json`).

  Zero checks or tests (`OK (0 checks)`, `Ran 0 tests`, `"checks": 0`) are no pass, and a `checks` key in the JSON object must be a positive whole number. Anything else stays `NO-PASS`, for example an `OK` earlier in the output, a bare `OK` without `Ran N tests`, a JSON report without a top-level status (inventories, audits) or with another one. A suite of that kind prints a `PASS` line when it has checked something.
- It measures the lock wait, the run time, the CPU time of all processes, the peak memory (sum of PSS) and the number of processes, the bytes the run wrote, the peak disk use of its directories, and the processes, directories and browser temporary entries (`browser_tmp_left`) that the suite left behind. `--report` appends them as one JSON line; `--log` keeps the output with the seconds since the start on every line, which shows slow steps.

`python3 -B tests/infrastructure/runner.py` checks the runner itself on stub suites in a scratch repository with locks of its own (about 10 s, no test lock needed). The runner starts one suite. Steps of a chain (see [Suite chains and sub-steps](#suite-chains-and-sub-steps)) are run through their parent, not on their own.

`--steps FILE` runs several commands one after another under one ticket, for example a change, its mutant and a consumer of the same copy: one command per line, empty lines and `#` comments skipped. Each step is an ordinary run of its own, with its own temporary directory, limits, takeover decision and run log line (`chain_parent` names the chain), in the slot or exclusive lock the chain holds; a step refuses to start if its parent does not hold that lock. A line `expect-fail MARKER -- COMMAND` is a mutant step: it counts only as a FAIL whose output contains MARKER, never as a time limit, an interruption, a command that cannot start or a FAIL without the marker, and it always runs fresh. The chain ends at the first step that does not turn out as expected and names the steps after it as not run; it passes (exit 0) only if every step did. Between steps it gives its lock back and queues again whenever a waiting run would start before a new ticket of its priority, so it never holds a slot longer than single runs would. With `--pilot` it refuses serial suites, and it refuses `tests/mail/run.py`, which starts its timing suite as a run of its own (VM-15).

## Pilot: two parallel runs

Released by the user on 22 December 2026 for all sessions as a controlled pilot with two slots, on condition that every run keeps its databases, temporary directories, sockets, ports and browser profiles to itself and cleans them up. Parallelism stays limited to two larger runs unless the slot count below says otherwise. `tests/run.py --pilot` holds `dewawi-tests.lock` **shared** and one of the slot locks `dewawi-tests-slot1.lock` to `dewawi-tests-slot4.lock` exclusively and exports its number as `DEWAWI_TEST_SLOT` (1 to the slot count). So:

- a pilot run and an ordinary run (exclusive lock, also the `flock` line) never overlap;
- at most as many pilot runs overlap as there are slots (two by default); the next one waits for a free slot.
- an ordinary run of `tests/run.py` is not overtaken: it holds `dewawi-tests-gate.lock` while it waits, so no new pilot run takes the shared lock, and it starts once the pilot runs already holding it end. A pilot run takes its slot before the gate, so pilot runs waiting for a slot do not hold the shared lock. The bare `flock` line does not pass the gate and can wait for a long time while pilot runs keep coming; start exclusive runs with `tests/run.py` (without `--pilot`) during the pilot.

Suites that measure times or concurrency run without `--pilot` (ordinary, exclusive lock), so no tolerance has to be widened: the security suites `auth-http.py`, `tenant-access-http.py`, `csrf-http.py`, `session-http.py` and `route-canonical-http.py`, `tests/items/technical-data.py`, whose steps `envelope-public-db.php` and `selection-public-concurrency-db.php` have wall-clock limits, `tests/translations/acceptance-suites.py`, which runs `session-http.py` and `tenant-access-http.py`, `tests/mail/timing.py`, the wall-clock limits of `tests/mail/start.php` (5000 and 8000 ms), and `tests/admin/update-worker.py --database-only` (also when `tests/admin/update-database.py` starts it), whose catalog step runs the whole migration catalog through the CLI with a fixed limit of 15 s; it timed out beside another slot at a load of about 6 (VM-40). The other variants of `update-worker.py` keep the slots. `tests/run.py --pilot` refuses them with exit code 2 before it clones or waits.

Since 24 December 2026 a slot run of `tests/mail/run.py` leaves those limits to `tests/mail/timing.py`: under the load of other slots the start view of 20,400 mails missed 5000 ms, while alone it takes about 4.6 s. `tests/run.py --pilot` sets `DEWAWI_MAIL_TIMING=separate` for the mail suite (the variable is honoured only with exactly this value and only `tests/run.py` sets it), and when the suite passes it runs `tests/mail/timing.py` under the ordinary lock in the same copy; the call passes only if both pass, and both runs are logged. Without `--pilot` `tests/mail/run.py` checks everything itself. Evidence or a stage that asks for `tests/mail/run.py` therefore needs either the coupled `--pilot` call or the ordinary run, never the slot run alone. The split ends, and `tests/mail/timing.py` leaves the serial suites, once the start view keeps at least 30 % margin to its limits in a run beside another slot. Run a suite with `--pilot` only if its harness follows [Test runs](#test-runs); a suite that fails only beside another run goes back to the ordinary lock and is reported to the test infrastructure session. Each suite's own `--timeout` and the lock and commit rules above stay as they are; the commit lock stays exclusive.

### Queue and priority

Every run of `tests/run.py` that waits for a lock, exclusive or `--pilot`, takes a ticket in `dewawi-tests-queue.json` in the Git directory (changed only under `dewawi-tests-queue.lock`). The runs start in the order of their priority and, within it, of their arrival; only the first waiting run tries the locks, the others wait behind it, and a run that has to give way lets go of a slot or the gate it already held.

| `--priority` | For |
|---|---|
| `acceptance` | release acceptance runs, started by the release session |
| `fix` | a necessary correction of a real defect, announced to coordination and release |
| `focus` | the commit evidence of the workflows that the coordination task list names as the current priority |
| `normal` (default) | everything else |

Since 23 December 2026 each session has at most one waiting `focus` ticket, whose run bundles only the affected suites; during the function development phase the targeted functional tests before a commit go first, and broad bundles run as `normal` on free slots or at night; diagnosis and probe runs, bundles of more than 20 minutes and repeats run as `normal` or at night. A suite that passed is not run again on the same commit, except to examine a flaky result, and then announced. A failure that appears within seconds is reproduced first without the lock where it needs no database, server or browser.

A `normal` run that has waited 30 minutes (`AGING_S` in `tests/run.py`) is ordered with the `focus` runs by its arrival, so later `focus` runs do not starve it; it never moves above `focus`, and `acceptance` and `fix` still go first. The aging is written into the ticket (`priority` `focus`, `aged` true), because runners of an older version keep their own code while they wait and must see the same order; `--queue` shows such a run as `normal+`, and its run log entry has `aged_after_s`. A future change of the order has to be written into the tickets the same way, never only computed by the new runner.

`python3 -B tests/run.py --queue` shows the running runs and the waiting ones in the order they start, with priority, slot, waiting time, commit and command. A ticket whose process is gone (also after `kill -9`), and anything in the file that is no ticket, is dropped by the next run that looks at the queue; a waiting run whose ticket went missing puts it back with its arrival time; an interrupted waiting run removes its ticket. The file is written only when it changes; the next run in line looks five times a second, the ones behind it once a second. The bare `flock` line and runners of commits before the queue do not take a ticket and are not ordered by it, so they overtake every waiting run. Start every test run through the runner of the shared checkout, also for a test copy: `python3 -B <shared checkout>/tests/run.py --in <copy> -- <suite>` (or `--commit <rev>`), never the `tests/run.py` of a copy and never the bare `flock` line. A run whose turn it is but that finds a lock held by a process without a ticket notes that process in its run log entry (`untracked_holders`: PID, working directory, program, test scripts of its command line and the Claude session in their paths, nothing else of the command line or environment), and `--summary` counts them by session and directory; the holder itself is not touched.

### Observing the pilot

Every run of `tests/run.py` that held a lock, with or without `--pilot`, appends one JSON line to `dewawi-test-runs.jsonl` in the Git directory of the shared checkout: suite, commit, slot, start and end, status, time, CPU, peak PSS, bytes written, peak disk use, leftovers, and the lowest available memory and free `/tmp` space of the machine during the run. It also keeps the closing format (`closing`), the check count (`checks`: the first number of the last `PASS` line, else of the closing format), the version of the `mariadbd` the suite would start (`mariadb`: that of `DEWAWI_MARIADB_TEST_BASEDIR`, else the one in `PATH`), the values of a fixed list of variables that change what a suite tests (`env`: `ENVIRONMENT` in `tests/run.py`) and only the names of all other `DEWAWI_*` variables (`env_names`), because some of them carry passwords or key files. Runs with the `flock` line are not recorded; use the runner when the numbers matter.

```sh
python3 -B tests/run.py --summary [YYYY-MM-DD]
```

prints the median, p90 and longest lock wait of all runs and lists per suite the runs alone and beside another run, their median times, the p90 of time and lock wait, peak memory and disk, the check count of the last passing run, the MariaDB versions and the results, and names every suite that failed beside another run but passed alone. The test infrastructure session checks it regularly.

### Back to one slot

On instability (a suite that fails only beside another run, available memory or free `/tmp` space running short, or runs taking clearly longer than alone), create the switch file; waiting and new pilot runs then use slot 1 only, one after the other, without any change to code or commands:

```sh
touch "$(git rev-parse --absolute-git-dir)/dewawi-tests-single-slot"   # remove it to return to two slots
```

Report it to the release and test infrastructure sessions with the suite and the `--summary` lines.

### More slots for a measurement

`dewawi-tests-slots` in the Git directory sets the number of slots to a number from 1 to 4; without it, or with anything else in it, there are two. Only the test infrastructure session writes it, for the measurement with three and four slots approved by the user (A11), and removes it afterwards; a permanent change needs a new decision of the user. `dewawi-tests-single-slot` still wins. Each slot run logs the slot count it ran with (`slots`). The measurement stops and returns to two slots as soon as a suite fails beside other runs but passes alone, available memory falls below 8 GB, free `/tmp` space below 50 GB, the `some` I/O pressure of `/proc/pressure/io` stays above 20 % over 60 seconds, or a session reports a disturbance.

### Pilot results

| Date | Runs | Result |
|---|---|---|
| 21 Dec 2026, measurements before the release | 2× `install/migrations.py` side by side; `contacts/overview-http.py` beside `install/migrations.py`; `media/run.py` waiting for a slot | all PASS with the same checks as alone (601 for migrations), no leftovers; identical database suites about 50 % slower each, together 25 % faster than one after the other; a browser and a database suite as fast as alone |
| 22 Dec 2026, first runs after the release | `media/run.py` and `contacts/overview-http.py`, both in slot 1 | PASS, 53 s and 41 s, peak 0.5 and 1.0 GB, no leftovers |
| 22 Dec 2026, shared use by all sessions | 197 runs in the run log, never more than two at a time; lowest available memory 24 GB, lowest free `/tmp` 206 GB | no interference between the slots found. Failures that `--summary` flagged as "failed beside, passed alone" were changing code between runs (`library/run.py`), a fixed 15 s browser wait (`library/run.py`) and a sign-in race in the suite that also occurs alone (`contacts/overview-http.py`); the hint is only a lead. Exclusive runs waited for an hour behind the stream of pilot runs, fixed by the gate lock above |

## Measurements (December 2026)

Machine with 20 cores, 62 GB memory, NVMe disk; commit `7bfa678a`; each line one run with `tests/run.py --report`. The lock wait is not included in the time.

| Run | Time | CPU | Peak PSS | Written | Peak disk | Left behind |
|---|---|---|---|---|---|---|
| `install/migrations.py`, serial | 312 s | – | 347 MB | 2.4 GB | 1.4 GB | nothing |
| same, InnoDB `flush_log_at_trx_commit=2`, `doublewrite=0` | 288 s | – | 344 MB | 2.2 GB | 0.9 GB | nothing |
| same, additionally buffer pool 128 MB, log file 64 MB | 301 s | – | 445 MB | 1.8 GB | 0.9 GB | nothing |
| `contacts/overview-http.py` (Apache, chromedriver), serial | 65 s | – | 772 MB | 2.4 GB | 0.4 GB | 2 browser temporary directories |
| `media/run.py` (Chromium), serial | 37 s | 34 s | 481 MB | 0.2 GB | 0.5 GB | nothing |
| `install/migrations.py` twice at once, pilot slots 1 and 2 | 462 s / 465 s | 47 s each | 340 MB each | 2.3 GB each | 1.1 GB each | nothing |
| `contacts/overview-http.py` and `install/migrations.py` at once, pilot | 69 s and 309 s | 52 s and 44 s | 697 MB and 342 MB | 2.5 GB and 2.4 GB | 0.4 GB and 1.1 GB | 2 browser temporary directories (removed) |
| `media/run.py`, third pilot run, waited for a free slot | 44 s | 25 s | 420 MB | 0.2 GB | 0.5 GB | nothing |

Findings:

- **The lock wait dominates.** On the evening of the measurement 25–30 runs waited for `dewawi-tests.lock`; each measured run waited 5–31 minutes for a run of 0.5–8 minutes.
- **Two parallel runs are isolated.** A browser suite (Apache, chromedriver) and a database suite ran side by side as fast as alone. Two identical runs of `tests/install/migrations.py` (same prefixes, database names and checks) passed with 601 checks each, without leftovers. Each took about 50 % longer than alone, but both finished in 465 s instead of 624 s one after the other. The database suites wait on the disk, not on the CPU (47 s CPU in 462 s).
- **InnoDB settings for tests are not adopted.** Without flushing the log at every commit and without the doublewrite buffer, `tests/install/migrations.py` ran 4–8 % faster, within the variance of the runs. 243 of its 309 s are the replay of the real migration catalog with its table rebuilds, and InnoDB writes and syncs the files of rebuilt tables independently of these settings. Both settings keep transactions, locks and DDL semantics and only lose data on an operating system crash, so they would not weaken the tests; the gain does not justify changing the server options of about 50 harnesses. The current `--innodb-buffer-pool-size=32M --innodb-log-file-size=8M` stays.
- **Chromium temporary files.** A browser that ends normally leaves nothing. What piles up in `/tmp` (on 21 December 2026 about 2,700 `org.chromium.Chromium.*` directories with 18 GB, and 31 headless browsers without parent, some 9 days old) comes from browsers started by chromedriver that were not ended with their WebDriver session, and from browsers stopped by a time limit. `tests/contacts/overview-http.py` leaves two such directories per run; under `tests/run.py` they land in the run directory and are removed.

## Stopping a run and leftovers

Python entry points translate SIGTERM into `KeyboardInterrupt`, so `finally` blocks and temporary directories are cleaned up when a run is stopped with SIGINT or SIGTERM (`tests/mail/run.py` follows once its pending changes are in). SIGKILL (`kill -9`, `timeout -k` after its grace period) skips all cleanup. After a stopped run, look only for the directories and processes of your own run (the paths the harness printed, or `ps` below your own process) and remove those; leave other `/tmp/dewawi-*` directories and processes alone. Some suites keep their directory on purpose for diagnosis (for example `DEWAWI_LIBRARY_KEEP=1`).

## Test levels

A passing suite proves only what it covers. Record the commit, suites and counts, including failed, skipped and pending runs. The function development phase rule below replaces stages 1 and 2 except their migration checks. Follow [the release procedure](../AGENTS.md#release-procedure) for the timing of evidence on R.

- **Stage 1, before every commit:** `php -l` on changed PHP files, the own suite, the suites of the affected consumers (see choosing below) and the database-free static checks, including `python3 -B tests/install/catalog-static.py` (about a second, needs the release tags of a `git clone`; without them it fails with "Release tags missing"), and `python3 tools/release/github-notes.py --check` when `CHANGELOG.md` changes. Run database, HTTP and browser suites from a test copy of the commit through `tests/run.py`.
- **Stage 2, before commits to shared files and of R1 changes:** additionally the suites of all consumers and the CLI sweep: run every `tests/*/*.php` on the base and on the change and compare the exit codes. A new migration adds `tests/install/import-db.py` and `tests/install/migrations.py`; a migration eligible for the browser and changes to `tools/migrations/**` or `tools/updates/**` add `tests/admin/update-worker.py --database-only` and `--patch-only`.
- **Stage 3, nightly on the latest `master` commit and on the release candidate R:** all runnable suites of the suite list, the security block and the upgrade matrix over the supported MariaDB versions, on the existing test slots, with `--fresh`. Order- and date-dependent failures and harness drift show up here instead of in the acceptance. On an interim release run this in the background against R. Complete it before a stable release.
- **Stage 4, additionally on R:** the release checks of AGENTS.md (label, snapshot reference, published transitions and bundles, fresh installation from `git archive`, `tests/admin/updates.py`, `tests/install/migrations.py` with its catalog step `tests/install/migrations/catalog.py`, which does not run on its own, the static release checks of the update/migration session (`tests/install/catalog-static.py`), a real upgrade, the security review of all commits since the last clearance with a mechanical check that none is missing) and every suite whose fingerprint changed since the last valid evidence. Run a chain or the suites it repeats, not both (see below). For an interim release only additional suites triggered by a changed fingerprint may finish in the background. The named release checks and independent commit reviews remain due before push. Apply the existing fingerprint and fresh-run rules in both modes.
- **Function development phase (CD-01 §15.13, the normal working mode until the user orders a stable release and its stabilization phase):** before a commit only the syntax checks of the changed files (`php -l`, and `python3 tools/release/github-notes.py --check` when `CHANGELOG.md` changes) and one targeted functional test: the test cases that cover the changed behaviour, for a changed shared interface also the one flow that calls it directly, and for interfaces a short own browser check of the changed flow at 390 and 1280 px. Consumer suites, the CLI sweep, full bundles, stage 3, the security suites, performance and capacity measurements, the MariaDB matrix and mutants run after the commit, on free slots or at night, and in the stabilization phase; no commit and no integration waits for them, and work goes on while they are pending, with the frozen copy left unchanged. A defect that stops a function or corrupts data is fixed at once with a targeted regression test; everything else is recorded for the stabilization phase. Existing suites, the runner and the queue stay, nothing is weakened and no time limit changes. Unchanged: a migration needs `tests/install/import-db.py`, `tests/install/migrations.py` and, where stage 2 names them, `tests/admin/update-worker.py --database-only` and `--patch-only`, and the R1-V approvals; `configs/`, secrets, `.github`, Composer, the commit script and the permissions stay R1-V; shared files need their write window, the commit lock and the commit script.
- **Reusing a result:** a run counts as evidence for another commit only if its fingerprint is identical: the tree of its input paths and the tags, `composer.lock` and the installed vendor packages, the versions of PHP, MariaDB, Apache, Python, Chromium and chromedriver, `tests/run.py` and the recorded environment variables. A result is valid for at most seven days and never across a change of year, because date-dependent tests are not part of the fingerprint. The evidence names the reused run. Security suites are never reused on reduced input paths. `tests/run.py` does this itself: it logs the fingerprint of every run (`fingerprint` in `dewawi-test-runs.jsonl`, computed again when the run starts, so it names the tested state) and, before it queues a run, takes over the last run with the same fingerprint if that run passed, ended in the last seven days and in the same year; a later failure with the same fingerprint is never hidden. It prints the run it relies on (run id, that is its line in `dewawi-test-runs.jsonl`, time, commit, fingerprint), names the run id as `reused_run` in its closing status line and appends the takeover with `reused_run` to `dewawi-test-reused.jsonl` in the Git directory; a taken over result is no run and is not counted in `--summary`, and a report that relies on it names that run. Until `tests/suites.json` names the input paths of each suite, the fingerprint covers the whole tree of the copy, including uncommitted, untracked and ignored files such as `configs/*.ini` (without `vendor/` and Python caches) and the executable bit, the values of `PHPRC`, `PHP_INI_SCAN_DIR`, `PYTHONPATH`, `PLAYWRIGHT_BROWSERS_PATH` and `TMPDIR` and the PHP modules and ini values, so a result carries over only to a copy with exactly the same content. Only a script of the copy started by its interpreter (exactly `python3` or `php`, with `-B`, `-I`, `-u` or `-n`) is taken over, and only if no argument, also not the value of `--option=value`, names an existing path outside the copy and no variable brings in inputs beside it: `DEWAWI_TEST_OVERLAY`, `DEWAWI_TEST_ROOT`, `PYTHONPATH`, `PHPRC` and `PHP_INI_SCAN_DIR` must be unset, and no other recorded or `DEWAWI_*` value except `DEWAWI_MARIADB_TEST_BASEDIR` and `TMPDIR` may name an existing path outside the copy. The slot a pilot run got is not part of the fingerprint. Everything else runs: wrappers, bundle and mutant scripts, inline code (`-c`, `sh -c`) and suites that read inputs outside the copy (`tests/security/repo-data.py`) always run. Runs of priority `acceptance` always run, and so does stage 3 at night (`--fresh`), which is meant to show order- and date-dependent failures and drift of the harness; takeovers serve the evidence of stages 1 and 2. `--fresh` runs any suite anyway.
- **Choosing the suites of a change:** start from the changed files and find the tests that load them, for example `git grep -l -e 'Mail_Service_Folders' -e 'mail/folders' -- tests`; run each hit that is a step through its parent (below). Shared code such as `DEEC_*`, `global.js`, layouts or the bootstrap affects the suites of every module that uses it.
- **MariaDB versions:** `tests/install/migrations.py`, `tests/install/import-db.py` and `tests/admin/update-worker.py` use another server installation with `DEWAWI_MARIADB_TEST_BASEDIR=/path/to/mariadb`.

## Suite chains and sub-steps

About 250 scripts are steps of a larger suite and expect arguments such as a socket or work directory from their parent; run their parent instead. Large chains:

- `tests/mail/run.py`: starts all inbox, IMAP, compose and AI steps of `tests/mail` on one fixture; `--performance` runs only the worker measurement.
- `tests/items/technical-data.py`: technical data, selection and inquiry browser steps; `--php-only`, `--selection-storage-only`, `--envelope-revisions-only`, `--bergcold-public-only`, `--bergcold-selection-only`, `--bergcold-attributes-only`, `--article-files-only` and `--inquiry-technical-only` run single parts.
- `tests/translations/acceptance-suites.py` and `tests/ui/button-release-audit.py` repeat several existing suites. Stage 3 runs the two checks that only `tests/translations/validate.py` makes, its `php -l` sweep over the catalogues and the byte comparison of a repeated `audit.py`, as `validate.py --own`.
- `tests/admin/update-worker.py` loads the other `tests/admin/update-*.py` steps (database, storage, hosting, baseline, shop integration); they are not started on their own.

A step is recognisable by a guard at its start that demands a disposable socket, work directory or port from its parent (for example `/tmp/dewawi-mail-*`), or by reading `sys.argv[1]`/`$argv[1]` without a default; started alone it stops with that message or an `IndexError`. `grep -rl '<file name>' tests` finds its parent. In an acceptance, run a chain or the suites it repeats, not both: `tests/translations/acceptance-suites.py` and `tests/ui/button-release-audit.py` repeat suites that otherwise run on their own.

`tests/translations/acceptance.py` compares the loaded catalogues and text hashes of every page with `tests/translations/acceptance-contexts.json`. TST refreshes that file before each stage 3 run in its own R2 commit naming the commits whose keys it takes in, sends a change it cannot attribute to its owner as a finding, and reports a red result caused only by commits since the last refresh as drift with those commits, not as a product defect (VM-216).

## Suite list

`tests/suites.json` lists every tracked test script exactly once, so a full run (stage 3, an acceptance) starts every suite and no step on its own:

- `suites`: scripts that run on their own and end with a pass, a skip with a reason or a failure. Options: `exclusive` (a serial suite of `tests/run.py`, started without `--pilot`), `security` (security block), `matrix` (also runs once per supported MariaDB version), `runs` (the argument lists to start it with instead of none; every call mode that checks something of its own is a run of its own, such as `tests/items/attribute-import-db.py product-import-db.php`, `--check` or `--dashboard`, while modes that only measure, take screenshots or expect an older tree are left out; `{work}` in a call stands for a fresh directory of that call, for suites that need a directory or report file of their own, and `{tmp:dewawi-x-}` for a new path `/tmp/dewawi-x-<random>` for suites that accept only such a path; it is removed after the run), `release_runs` (further calls for stage 4 only), `requires` (an exclusive suite whose pass is part of the evidence: a pass of `tests/mail/run.py` in a slot counts only with a pass of `tests/mail/timing.py` on the same tree), `paid` (a check that costs money and never runs in stage 3 or an acceptance), `may_skip` (a suite of `tests/security` or of the security block that may skip; any other skip of such a suite counts as a failure), `local_args` (arguments added only on a developer machine, not in CI, for example the local identifier list of `tests/security/repo-data.py`), `repeats` (a chain that repeats other suites: run it or them, not both) and `release` (stage 4 only).
- `parts`: steps and loaded scripts with the script that starts or loads them; run that one instead. A chain of parts ends in a suite or in a module or helper that a suite loads. A PHP step that its Python script of the same name starts (`tests/items/pricelist-db.php` by `pricelist-db.py`) is a part of that script.
- `other`: `module` and `helper` (loaded by several scripts), `tool` (started by hand with options or a directory of its own) and `report` (prints a result for review, no pass). No script of `tests/security` is a tool or report.

Stage 3 and acceptances take their calls from this list alone (`python3 -B tests/run-all.py --commit <rev> --out <dir>`), not from a plan of their own. Every run is fresh, as stage 3 requires; `--reuse`, only for evidence of stages 1 and 2 and never for stage 3, takes over passing runs with the same fingerprint (see Reusing a result), never of a suite of `tests/security` or an HTTP suite. `--only <file>` runs a block of the plan (one run key per line, as in `results.json`), `--first <file>` starts those runs first without changing the plan, and `--manifest <file>` takes a draft list instead of the commit's; a key outside the plan is refused. A call takes the lock that `tests/run.py` would choose for it, so the serial variant `tests/admin/update-worker.py --database-only` runs exclusively while the other calls of that suite take a slot. `tests/run-all.py` counts and names skips apart from passes, and `results.json` records under `plans` what each start planned (number of runs, `--only`, `--first`, `--manifest` and its hash, `--reuse`, `--ci`, `--release`, matrix), so a partial, draft or reused result is not taken for a full stage 3 run. Until a suite names its input paths, all of the tree counts as its input (the fingerprint of `tests/run.py`); once they are named, no suite of `tests/security` and no HTTP security suite is reused on reduced input paths, whether marked `security` or not.

A new test script goes into the list in the same commit. `python3 -B tests/infrastructure/suites.py` (about 80 s, no database) checks that every script is listed once, that each part's parent names it and its chain ends in a listed script, that every module and helper is used, that `exclusive` matches the serial suites of `tests/run.py` (a serial script that is no suite, such as `tests/admin/update-database.py`, is a part of a suite whose serial variant is a listed call), that no call is listed twice, that `requires` names an exclusive suite and that the security block is marked; `python3 -B tests/infrastructure/run-all.py` checks `tests/run-all.py` on stub suites. The list decides only which scripts run; what a suite checks stays in the suite. Changes to it are R1 (AGENTS.md), because a script left out of it is no longer run.

## Commit lock

Commits of files of your own module need no write window; shared files (listed in AGENTS.md, Shared Working Copy) need one. Either way, commits in the shared checkout are made under an exclusive lock that is held from the index check to the finished commit, so no other session stages or commits in between. Review your own diff first (`git diff -- <own paths> > /tmp/own.patch`; new files do not appear there, so prepare the patch in your isolated copy with `git diff --cached` when you add or remove files), then run staging, comparison and commit as one locked step:

```sh
flock "$(git rev-parse --absolute-git-dir)/dewawi-commit.lock" sh -ec '
  git diff --cached --quiet || { echo "index not empty: coordinate first"; exit 1; }
  git apply --cached /tmp/own.patch
  git diff --cached | cmp -s - /tmp/own.patch ||
    { git apply --cached -R /tmp/own.patch; echo "staged diff differs from the reviewed patch"; exit 1; }
  git commit -q -m "<message>"
  git show --stat --format="%h %s" HEAD'
```

Staging with `git apply --cached` puts exactly the reviewed patch into the index (it must match the working tree, so take it from `git diff -- <own paths>` or, for new files, from your copy as above), and on a mismatch `git apply --cached -R` takes exactly that back; unlike `git restore --staged`, neither touches entries of other sessions. Once the user has installed it, `tools/dev/commit-reviewed.sh` performs these steps with tree comparisons instead of `cmp` ([tools/dev/README.md](../tools/dev/README.md)).

If a file also contains changes of another session, stage only your hunks (`git add -p`, or `git apply --cached` with your reviewed patch) and compare the staged diff the same way. If the index already contains changes you did not stage, do not touch them: stop and coordinate with the session that owns them.

Outside this locked step, nothing in the shared checkout writes the index, not even with `--work-tree` (AGENTS.md, Shared Working Copy). Read other revisions without the index:

```sh
git show <rev>:<path> > /tmp/<own-dir>/<file>                        # one file
git archive <rev> -- <path> | tar -x -C /tmp/<own-dir>               # a folder
GIT_INDEX_FILE=/tmp/<own-dir>/index git read-tree <rev>              # a tree comparison with an own index
GIT_INDEX_FILE=/tmp/<own-dir>/index git diff --cached --stat <other-rev>
```
