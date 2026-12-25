# DEWAWI 1.3.0 – release notes

Status: released as the source code archives of the tag `1.3.0`, with the consolidated update
`update-1.2.2-1.3.0.sql` (SHA-256 `7413038f261aca14e7dd43185922f93c778e8dec8efa495aadcfa8570f0e908d`). No installation package is published; installation packages remain the
target of a later version. Changes: [CHANGELOG](../CHANGELOG.md). Upgrade guide: [upgrade-1.3.0.md](upgrade-1.3.0.md).

## System requirements

These are unchanged from [1.2.0](release-1.2.0.md#system-requirements):
- PHP 8.2 or greater (64-bit);
- MariaDB 10.5, 10.6, 10.11 or 11.4 with the default collations;
- Composer 2, to install the runtime libraries from the versioned `composer.lock`.

An upgrade from 1.2.2 runs in the terminal, because `1.2.2-1.3.0/001` and `002` rebuild `mailmessage`. Later single steps
without a table rebuild can run in the browser on MariaDB 10.5.29+ or 10.11.14+ (see
[upgrade-1.3.0.md](upgrade-1.3.0.md#1-voraussetzungen)).

## Scope

1.3.0 contains the fixes, security corrections, improvements and new features made since 1.2.2 (see the CHANGELOG):
the e-mail inbox (open matters, unfolding, answering, tidy-up and moving across inboxes, filters), item relations
and successors on archive pages, the stock ledger with transfers, a non-negative stock rule and stocktake, and the
product data import and export.

It adds four SQL migrations, `1.2.2-1.3.0/001`–`004`:
- `mailmessage.filecount` and `mailworker.filecursor`;
- `mailmessage.serverdeleted` and `mailfolder.deletedsync`;
- `item.archivepublic`;
- the table `itemrelation`.

They only add one table and empty or defaulted columns, without position or index. Existing data is not changed.

## Source archive

The tag sources carry the version label `1.3.0` and the snapshot reference `tools/migrations/snapshots/1.3.0.json`
(SHA-256 `6fa28f95377b91e61aa19176cafe6f13122da92643ec0dfa6b188c00b54ab114`; 183 tables, 54 migrations up to `1.2.2-1.3.0/004`).

The archives contain no `vendor/`. After unpacking, run `composer install --no-dev` in the application
directory. It installs exactly the versions in `composer.lock` and no development packages.

The snapshot was generated with `python3 tools/release/snapshot-reference.py 1.3.0` on a disposable MariaDB
10.11.14, twice and from separate clones. Both results are byte-identical.

## New installation

Install from the source archive of the tag, then run `composer install --no-dev` and the browser installer.

The installation registers `snapshot/1.3.0`: every migration up to `1.2.2-1.3.0/004` is recorded as included and none as
executed. Later updates therefore run only the migrations that come after it.

## Upgrade from 1.2.2, 1.2.1, 1.2.0 and 1.1.9

See [upgrade-1.3.0.md](upgrade-1.3.0.md).

| From | What runs |
| --- | --- |
| 1.2.2 | `1.2.2-1.3.0/001`–`004` |
| 1.2.1 | additionally `1.2.1-1.2.2/001`–`004` first |
| 1.2.0 | additionally `1.2.0-1.2.1/001` first |
| 1.1.9 | `1.1.9-1.2.0/001`–`038`, then the transitions above, in one pass in the terminal, followed by the operator designation of 1.2.0 |

Installations that already run a development state of `master` with `1.2.2-1.3.0/001` and `002` applied run only
the pending `003` and `004` through the regular update.

## Verification

All tests ran on disposable local servers with synthetic data. No test was weakened; omissions are listed below.

Acceptance commits, all on `master`:

| Commit | Content | Kind |
|---|---|---|
| `066afdfb` | integration stop, acceptance base | — |
| `b59d75a1` | mail state flow mutant check | test only |
| `a77f8bca` | terminal update route outside the browser server versions | test only |
| `ff188894` | quote option configuration in the document format check | test only |
| `3eba9b56` | button page fixture statement advances on each fetch | test only |
| `05221ed4` | deletion fixture stock for the ledger receipt it takes back | test only |
| `f7817425` | version 1.3.0, snapshot reference, release documentation | release |
| this commit | verification results | documentation |

Results:

| Check | Commit | Result |
|---|---|---|
| Full acceptance, 355 suite runs | `066afdfb` | 312 PASS; every other run classified: real regressions fixed by the test-only commits above, the rest unchanged at 1.2.2, outputs checked by content, or helper scripts that only run through their calling suite |
| Changed-path rerun, 233 runs (layout, version, install, update, mail, security, UI, translations) | release tree | 208 PASS, 2 terminal route verified; no new product defect; the fixture fixes `ff188894`, `3eba9b56` and `05221ed4` turned document format, button pages and deletion cascades green on the later trees |
| Security block, all 86 runs of `tests/security/**` and the exclusive authentication, CSRF, session, tenant access and canonical route suites, pre-run | `1b096c88` (tree) | 83 PASS, 3 checked by content without failure |
| Security block, fresh on the tagged commit | this commit | run before the tag; the result is part of the release evidence |
| Snapshot `1.3.0` generated twice from separate clones | `b59d75a1` | identical, SHA-256 `6fa28f95377b91e61aa19176cafe6f13122da92643ec0dfa6b188c00b54ab114`, 183 tables, 54 migrations |
| Consolidated bundle `update-1.2.2-1.3.0.sql` | release tree | reproduced, SHA-256 `7413038f261aca14e7dd43185922f93c778e8dec8efa495aadcfa8570f0e908d`; published bundles reproduced from their tags (26 checks); catalog checks PASS (212) |
| Published transitions, snapshots, baseline and `update-1.1.7-1.1.8.sql` | release tree | byte-identical to tag `1.2.2` |
| Browser update overview and version display; patch update `1.2.2 -> 1.3.1 -> 1.3.2` | release tree | PASS (342, 56) |
| Fresh installation from `git archive` and real upgrade from the 1.2.2 archive (single steps, bundle, altered bundle refused, installation that already ran `001`/`002`) | release tree | PASS on MariaDB 10.5.29, 10.6.21, 10.11.14 and 11.4.5 (46 checks each); schema equal to a fresh installation |
| Migrations, import, M2G database update | release tree | PASS on MariaDB 10.5.29, 10.6.21, 10.11.14 and 11.4.5; browser update on 10.5.29 and 10.11.14, terminal route on 10.6.21 and 11.4.5 |
| Security review of all commits since `1.2.2` | `e18a3ea5..f7817425` | 176 commits cleared, none missing |

Omissions:
- the paid AI review is excluded from the nightly and release runs;
- suites without layout or version reference were taken over from `066afdfb` by a documented, security-reviewed narrowing by changed paths;
- MariaDB 11.8 is outside the tested matrix;
- a PHP notice for an undefined variable in the installer database template (`install/templates/database.php`),
  unchanged since 1.2.2, appears in the cleanup report; it changes no installation result;
- known test faults, unchanged since 1.2.2 or before: the Firefox run of the button release audit stops at the AJAX
  chip refresh of the turnover statistics at 320 px, and its standard-areas mode stops at the shop edit page because
  its fixture lacks the selection configuration;
- the browser update runs only on MariaDB 10.5.29+ and 10.11.14+; other versions use the terminal update, which is tested;
- the browser execution of `003`/`004` from an installation that already ran `001`/`002` is covered by its route decision and the database update suite, not as a separate case;
- two runs (the hosting update on MariaDB 11.4.5 and the migrations on 11.4.5) failed once because the test
  database did not start in time under load, and passed on repeat; their time limits are unchanged.

## Known limitations

See *Bekannte Einschränkungen* of 1.3.0 in the [CHANGELOG](../CHANGELOG.md).
