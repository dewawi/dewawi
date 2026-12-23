# DEWAWI 1.2.2 – release notes

Status: released as the source code archives of the tag `1.2.2`. No installation package or consolidated
update is published. Changes: [CHANGELOG](../CHANGELOG.md). Upgrade guide: [upgrade-1.2.2.md](upgrade-1.2.2.md).

## System requirements

These are unchanged from [1.2.0](release-1.2.0.md#system-requirements):
- PHP 8.2 or greater (64-bit);
- MariaDB 10.5, 10.6, 10.11 or 11.4 with the default collations;
- Composer 2, to install the runtime libraries from the versioned `composer.lock`.

The update runs in the browser on MariaDB 10.5.29+ or 10.11.14+; otherwise it runs in the terminal (see
[upgrade-1.2.2.md](upgrade-1.2.2.md#1-voraussetzungen)).

## Scope

1.2.2 contains the fixes, security corrections, improvements and new features made since 1.2.1 (see the CHANGELOG).

It adds four SQL migrations, `1.2.1-1.2.2/001`–`004`:
- `shop.favicon`;
- `brand`, `itemlifecyclelog` and the item columns `brandid`, `seriesid`, `lifecycle` and `discontinuedate`;
- `task.processid`;
- `libraryversion.mailmessageid`.

They only add tables and empty or defaulted columns, without position or index. Existing data is not changed.

## Source archive

Unlike 1.2.1, the tag sources carry the version label `1.2.2` and the snapshot reference
`tools/migrations/snapshots/1.2.2.json` (SHA-256 `5df797af91851aa2e48f9a2d738471c913c856a7ead4a97f67575fc847146d6f`; 182 tables, 50 migrations up to
`1.2.1-1.2.2/004`).

The archives contain no `vendor/`. After unpacking, run `composer install --no-dev` in the application
directory. It installs exactly the versions in `composer.lock` and no development packages.

The snapshot was generated with `python3 tools/release/snapshot-reference.py 1.2.2` on a disposable MariaDB
10.11.14, twice and from separate clones. Both results are byte-identical.

## New installation

Install from the source archive of the tag, then run `composer install --no-dev` and the browser installer.

The installation registers `snapshot/1.2.2`: every migration up to `1.2.1-1.2.2/004` is recorded as included and
none as executed. Later updates therefore run only the migrations that come after it.

## Upgrade from 1.2.1, 1.2.0 and 1.1.9

See [upgrade-1.2.2.md](upgrade-1.2.2.md). The update runs the single migrations through the update page or
`tools/migrate.php`; there is no consolidated SQL file.

| From | What runs |
| --- | --- |
| 1.2.1 | `1.2.1-1.2.2/001`–`004` |
| 1.2.0 | additionally `1.2.0-1.2.1/001` |
| 1.1.9 | `1.1.9-1.2.0/001`–`038`, then the two transitions above, in one pass in the terminal, followed by the operator designation of 1.2.0 |

Databases installed from the 1.2.1 tag archive have no migration history. They are not updated automatically;
the update page requires the reconciliation in [sql-migration-reconciliation.md](sql-migration-reconciliation.md).

## Verification

All tests ran on disposable local servers with synthetic data. No test was weakened to pass.

Acceptance commits, all on `master`:

| Commit | Content | Kind |
|---|---|---|
| `1705acf6` | acceptance base A | — |
| `165392b2` | calendar and contact map test fixtures load services and helpers | test only |
| `959932e0` | version 1.2.2, snapshot reference, release documentation | release |
| `d49bb4c8` | export description texts kept in both catalogues | product (translations) |
| `28090c5c` | dashboard button expectations match view and PDF actions | test only |
| `1ca4ca48` | process notes stay wide beside the next step column | product (CSS) |
| `8ee18f9b` | item status beside the title, plain title in the export | product (item list) |
| this commit | verification results | documentation |

Results:

| Check | Commit | Result |
|---|---|---|
| Full acceptance, 331 suite runs | `1705acf6` | every failure classified: real regressions fixed by the commits above; the rest exist unchanged at 1.2.1 or are suites that need a driver |
| Security block: stored output, HTML sanitizer, shop checkout, authentication, tenant access, CSRF, session, canonical routes | `165392b2` | PASS (55, 13102, 1355, 1779, 168, 138, 38, 4509 + 451 checks) |
| Snapshot `1.2.2` generated twice from separate clones | `959932e0` | identical, SHA-256 `5df797af91851aa2e48f9a2d738471c913c856a7ead4a97f67575fc847146d6f`, 182 tables, 50 migrations |
| Migrations, import, M2G database update | `8ee18f9b` | PASS on MariaDB 10.5.29, 10.6.21, 10.11.14 and 11.4.5 (652 migration checks, 66 import checks; 3290–3309 update checks) |
| Browser update, storage, hosting, configuration, shop integration, version display | `8ee18f9b` | PASS (100, 100, 100, 176, 178, 342) |
| Release-dependent UI, translations, export, items, processes, lists, configuration security | `8ee18f9b` | PASS, 31 of 37 runs; the other six are format-only results, a suite run by its driver, and the pre-existing translation harness residues |
| Fresh installation from the source archive with the real installer | `8ee18f9b` | PASS (45 checks) |
| Terminal upgrade from the 1.1.9 and 1.2.0 packages and from 1.2.0 via 1.2.1 code on four MariaDB versions, and from the local 1.2.1 package | `8ee18f9b` | 13 of 13 PASS; schema equal to a fresh installation in every run |

Pre-existing at 1.2.1 and unchanged: the translation acceptance fixture (`tests/translations/acceptance.py`), the
T2B browser stage and a direct error-handling call inside `tests/translations/acceptance-suites.py`, and the
hard-coded text classification (`tests/translations/classify-hardcodes.py`).

## Known limitations

See *Bekannte Einschränkungen* of 1.2.2 in the [CHANGELOG](../CHANGELOG.md).
