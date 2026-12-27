# DEWAWI 1.2.1 – release notes

Status: published on 2026-12-21 as the source code archives of the tag `1.2.1` (commit `11fb0f36`,
unchanged); no installation package or consolidated update is published. Both were built and verified
afterwards, on 2026-12-22, from the tag plus the snapshot reference and the version label, but are kept
locally (decision of the release owner, 2026-12-22); see [Package basis](#package-basis) and
[Release files](#release-files). Changes:
[CHANGELOG](../CHANGELOG.md). Upgrade guide: [upgrade-1.2.1.md](upgrade-1.2.1.md).

## System requirements

Unchanged from [1.2.0](release-1.2.0.md#system-requirements): PHP 8.2 or greater (64-bit), MariaDB 10.5, 10.6,
10.11 or 11.4 with the default collations. The update from 1.2.0 runs in the browser on MariaDB 10.5.29+ or
10.11.14+ (see [upgrade-1.2.1.md](upgrade-1.2.1.md#1-voraussetzungen)), otherwise in the terminal.

## Scope

Fixes, security corrections, improvements and new features since 1.2.0 (see the CHANGELOG) with one SQL
migration, `1.2.0-1.2.1/001` (`mailsuggest.notes`, `mailsuggest.previous`, no data change).

## Package basis

The tag sources keep the code label `1.2.0` and contain no snapshot reference, so the package build refuses
them and fresh installations from them receive no migration history. The release files are therefore built
from the tag plus exactly two files, in an isolated copy; nothing of the later development on `master` is
included and the tag is not moved:

| Path | Difference to tag `1.2.1` |
| --- | --- |
| `tools/migrations/snapshots/1.2.1.json` | added (SHA-256 `be63c5214e302c369442b31b4ffb2eec094a3dd450a915367daf04cf4bac054b`; 180 tables, 46 migrations up to `1.2.0-1.2.1/001`) |
| `configs/version.php` | `return '1.2.1';` instead of `return '1.2.0';` |

The snapshot was generated with `python3 tools/release/snapshot-reference.py 1.2.1` on a disposable MariaDB
10.11.14, once from a clone of the tag and once from a clone of `master` while `structure.sql`, `data.sql`, the
migration catalog and the snapshot tools on `master` were byte-identical to the tag; both results are
byte-identical. `master` received the same two files in separate commits.

To rebuild: clone the repository, `git checkout --detach 1.2.1`, add the two files above, commit them with
author and committer `kseones <remzi@dewawi.com>`, date `2026-12-22T12:00:00+01:00` and the message
`package release 1.2.1 with its snapshot reference and version label` (body, as one line without a line break:
`Package basis of release 1.2.1:
tag 1.2.1 (11fb0f36) plus tools/migrations/snapshots/1.2.1.json and the version label 1.2.1. Built only for
the release files; not part of master history.`). This gives commit `9bb2ce30be24157d127648c9babe8b905f113b67`;
then

```sh
python3 tools/release/build-package.py 9bb2ce30 /path/to/output
php tools/migrate.php --command=bundle --transition=1.2.0-1.2.1 --output=/path/to/output/update-1.2.0-1.2.1.sql
```

The build writes `dewawi-1.2.1-9bb2ce30.zip`; for publication it is named `dewawi-1.2.1.zip`. Two builds gave
byte-identical files. The package holds 8,202 files: every file of the tag except the development-only paths
of the build (`.claude`, `.gitignore`, `AGENTS.md`, `tests/` apart from the three runtime test files,
`tools/release`), the two files above and `vendor/` (1,704 files, byte-identical to the 1.2.0 package; no
Composer development packages). No database, mail or site configuration, key, `files/`, `cache/` or `logs/`
content is included. Published migrations, `update-1.1.7-1.1.8.sql`, `baseline-1.1.8.json` and the snapshot
references 1.1.9 and 1.2.0 are byte-identical to the tag.

## New installation

The source archive of the tag is not meant for new installations: it shows version 1.2.0 and records no
migration history, so later database updates are blocked and reported for the reconciliation in
[sql-migration-reconciliation.md](sql-migration-reconciliation.md). For a new installation, install 1.2.0 and
update it to the 1.2.1 code, or wait for 1.2.2. (The locally kept package registers `snapshot/1.2.1`: every
migration up to `1.2.0-1.2.1/001` is recorded as included, none as executed.)

## Upgrade from 1.2.0 and 1.1.9

See [upgrade-1.2.1.md](upgrade-1.2.1.md). The consolidated `update-1.2.0-1.2.1.sql` (migration 001) is not
published; if wanted, `php tools/migrate.php --command=bundle --transition=1.2.0-1.2.1 --output=…` generates it
from the catalog. It is used only through `php tools/migrate.php --config=… --environment=… --command=plan|apply
--bundle=update-1.2.0-1.2.1.sql`, never imported directly. It writes the same history as the single migration;
a file that differs from the catalog by a single byte is refused before any execution. From 1.1.9 the update
runs `1.1.9-1.2.0/001`–`038` and `1.2.0-1.2.1/001` in one pass in the terminal, followed by the operator
designation of 1.2.0.

## Verification

All tests ran on disposable local servers with synthetic data; no test was skipped or weakened.

| Area | Result |
| --- | --- |
| Snapshot | generated twice (tag clone and `master` clone) on MariaDB 10.11.14, byte-identical |
| Package | built twice from `9bb2ce30`, byte-identical; content compared file by file with the tag (only the two files above differ) |
| Fresh installation from the package | real browser installer via Apache without Composer: 40 checks (non-empty database refused, missing `vendor/` reported, version 1.2.1 in installer and footer, `snapshot/1.2.1` history, operator account, login, update overview current without unreleased steps, private paths refused, assets served) |
| Upgrade 1.2.0 package → 1.2.1 package | M1 terminal path on MariaDB 10.5.27, 10.6.21, 10.11.14 and 11.4.5: 206 checks each with the single migration, 221 each with `update-1.2.0-1.2.1.sql` (changed file refused for plan and apply, no repeat after a single run, nothing planned on a fresh 1.2.1 installation); ERP login, public website and mail cron afterwards, operators and accounts unchanged, data kept, schema equal to a fresh 1.2.1 installation |
| Version-dependent suites on `master` with snapshot and label 1.2.1 | `tests/admin/updates.py` 342, `tests/install/migrations.py` 604 (10.11.14), `tests/install/import-db.py` (incl. 66 UOM), `tests/admin/update-worker.py` 2,227, `tests/lists/footer-http.py` 45. `tests/admin/update-database.py` exceeded the 15 s bound of its full-catalog plan check (about 12 s, depending on load) because of the per-statement catalog reread below; with that fixed for 1.2.2 its exclusive run passed the plan check, the patch-release cases and the browser walk of the real catalog including `1.2.0-1.2.1/001` (update session) |

## Known limitations

See *Bekannte Einschränkungen* of 1.2.1 in the [CHANGELOG](../CHANGELOG.md). In addition, found after the tag
and fixed only for 1.2.2: the M1 pre-start check treats an existing column as ambiguous only for
`ADD COLUMN name`, not for `ADD name` as used by `1.2.0-1.2.1/001`. On a database that already has
`mailsuggest.notes` or `mailsuggest.previous` without M1 history, the step therefore starts, fails on the
duplicate column and stays failed for review instead of being refused before any change. Ordinary 1.2.0
installations are not affected. Also fixed only for 1.2.2: before every SQL statement the update reads the
migration catalog and all snapshot references again (about 15 ms per statement with three references). This
only slows long terminal runs (a full run from 1.1.9 takes a few seconds longer); browser plans have at most
10 statements and the terminal deadline is one hour.

## Release files

Built from the package basis `9bb2ce30` (tag `1.2.1` plus the two files above):

| File | SHA-256 |
| --- | --- |
| `dewawi-1.2.1.zip` (39,416,120 bytes, 8,202 files) | `41155423a7740efe359f270c6d29f8d6e21669aa1894371b3c951e7a39d09e75` |
| `update-1.2.0-1.2.1.sql` (998 bytes, migration 001) | `99feadb890b1d6e55f00803ec66afdc8f84cf9f17516770d3cd0a29ef03350d9` |

Not published: release 1.2.1 is distributed as the source code archives of its tag only (decision of the
release owner, 2026-12-22); the files are kept locally.
